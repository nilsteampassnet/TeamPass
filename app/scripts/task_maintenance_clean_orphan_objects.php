<?php
/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 * 
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 * 
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * 
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      task_maintenance_clean_orphan_objects.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\ConfigManager\ConfigManager;

// Load functions
require_once __DIR__.'/../sources/main.functions.php';
require_once __DIR__.'/../sources/secure_send_retention.php';
require_once __DIR__.'/../sources/secure_send_storage.php';
require_once __DIR__.'/../sources/device_pairing.functions.php';

// init
loadClasses('DB');
// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
error_reporting(E_ERROR);
// increase the maximum amount of time a script is allowed to run
set_time_limit($SETTINGS['task_maximum_run_time']);

// --------------------------------- //

require_once __DIR__.'/background_tasks___functions.php';

// log start
$logLabel = 'do_maintenance - items-integrity-scan';
$logID = doLog('ongoing', $logLabel, 1);

// Perform maintenance tasks
$integritySummary = cleanOrphanObjectsAndScanIntegrity();

// Trim the item change journal to the offline synchronization window. Entries for purged
// items are deliberately kept until they age out: they are the only trace telling a
// synchronizing client the item is gone.
$prunedRevisions = pruneItemRevisionsJournal(
    offlineSyncResolveWindowDays($SETTINGS['offline_sync_window_days'] ?? null)
);
$prunedIdempotencyRecords = pruneApiIdempotencyRecords();

// Drop inactive catalogues in bounded batches. Their membership rows cascade.
$catalogueCutoff = offlineSyncPruneCutoff(offlineSyncResolveWindowDays($SETTINGS['offline_sync_window_days'] ?? null), time());
if ($catalogueCutoff !== null) {
    try {
        DB::query('DELETE FROM ' . prefixTable('api_catalogues') . ' WHERE touched_at < %i ORDER BY touched_at LIMIT 100', $catalogueCutoff);
    } catch (Throwable $e) {
        error_log('[Maintenance] API catalogue cleanup failed');
    }
}

try {
    devicePairingPurge($SETTINGS);
} catch (Throwable $e) {
    // Expiry is also enforced on every use; a failed batch cannot leave a usable handoff.
    error_log('[Device pairing] Maintenance failed');
}

try {
    secureSendPurgeExpiredLinks($SETTINGS);
} catch (Throwable $e) {
    error_log('TEAMPASS Secure Send scheduled expiry failed (' . get_class($e) . ')');
    secureSendPruneAttachments($SETTINGS);
}

$prunedSecureSendEvents = 0;
$secureSendRetentionFailed = false;
try {
    $prunedSecureSendEvents = secureSendPruneAuditHistory($SETTINGS);
} catch (Throwable $e) {
    $secureSendRetentionFailed = true;
    error_log(secureSendRetentionFailureDiagnostic($e));
}

// log end
doLog($secureSendRetentionFailed ? 'error' : 'completed', '', 1, $logID);

echo sprintf(
    'Items integrity scan completed: %d active corrupted item(s). %d journal entry(ies) pruned. %d API idempotency record(s) pruned. %d Secure Send audit event(s) pruned.%s',
    (int) ($integritySummary['count'] ?? 0),
    $prunedRevisions,
    $prunedIdempotencyRecords,
    $prunedSecureSendEvents,
    $secureSendRetentionFailed ? ' Secure Send retention failed; no audit batch was committed.' : ''
);

/**
 * Delete orphan objects from DB and refresh corrupted items integrity state.
 *
 * @return array<string, mixed>
 */
function cleanOrphanObjectsAndScanIntegrity(): array
{
    // Delete all item keys for which no user exist
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_items') . ' k
        LEFT JOIN ' . prefixTable('users') . ' u ON k.user_id = u.id
        WHERE u.id IS NULL'
    );

    // Delete all item keys for which no item exist
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_items') . ' k
        LEFT JOIN ' . prefixTable('items') . ' i ON k.object_id = i.id
        WHERE i.id IS NULL'
    );

    // Delete all files keys for which no file exist or file is linked to a missing item
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_files') . ' k
        LEFT JOIN ' . prefixTable('files') . ' f ON k.object_id = f.id
        LEFT JOIN ' . prefixTable('items') . ' i ON f.id_item = i.id
        WHERE f.id IS NULL OR i.id IS NULL'
    );

    // Delete all fields keys for which no item exist
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_fields') . ' k
        LEFT JOIN ' . prefixTable('categories_items') . ' c ON k.object_id = c.id
        LEFT JOIN ' . prefixTable('items') . ' i ON c.item_id = i.id
        WHERE c.id IS NULL OR i.id IS NULL'
    );

    // Delete all passkeys whose item no longer exists, then the keys left without a passkey
    DB::query(
        'DELETE w.* FROM ' . prefixTable('webauthn_credentials') . ' w
        LEFT JOIN ' . prefixTable('items') . ' i ON w.item_id = i.id
        WHERE i.id IS NULL'
    );
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_webauthn') . ' k
        LEFT JOIN ' . prefixTable('webauthn_credentials') . ' w ON k.object_id = w.id
        LEFT JOIN ' . prefixTable('users') . ' u ON k.user_id = u.id
        WHERE w.id IS NULL OR u.id IS NULL'
    );

    // Delete all item logs for which no user exist
    DB::query(
        'DELETE l.* FROM ' . prefixTable('log_items') . ' l
        LEFT JOIN ' . prefixTable('items') . ' i ON l.id_item = i.id
        WHERE i.id IS NULL'
    );

    // The other sharekeys tables also keep the keys of deleted accounts, deleted log entries and
    // deleted suggestions. The Health page counts them as orphans, and nothing else removes them.
    foreach (['sharekeys_files', 'sharekeys_fields', 'sharekeys_logs', 'sharekeys_suggestions'] as $sharekeysTable) {
        DB::query(
            'DELETE k.* FROM ' . prefixTable($sharekeysTable) . ' k
            LEFT JOIN ' . prefixTable('users') . ' u ON k.user_id = u.id
            WHERE u.id IS NULL'
        );
    }

    // Log keys reference log_items.increment_id, never an item id
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_logs') . ' k
        LEFT JOIN ' . prefixTable('log_items') . ' l ON k.object_id = l.increment_id
        WHERE l.increment_id IS NULL'
    );

    // Delete all suggestion keys for which no suggestion exist
    DB::query(
        'DELETE k.* FROM ' . prefixTable('sharekeys_suggestions') . ' k
        LEFT JOIN ' . prefixTable('suggestion') . ' s ON k.object_id = s.id
        WHERE s.id IS NULL'
    );

    // Delete all system logs for which no user exist
    DB::query(
        'DELETE l.* FROM ' . prefixTable('log_system') . ' l
        LEFT JOIN ' . prefixTable('users') . ' u ON l.qui = u.id
        WHERE u.id IS NULL'
    );

    require_once __DIR__ . '/../sources/secure_send_email.php';
    secureSendEmailPruneMetadata(time());

    // Update CACHE table
    updateCacheTable('reload', null);

    $scanPayload = teampassCorruptedItemsRunScan(2000);

    return is_array($scanPayload['summary'] ?? null) === true
        ? $scanPayload['summary']
        : teampassCorruptedItemsSummaryDefault();
}
