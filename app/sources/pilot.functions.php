<?php

declare(strict_types=1);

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
 * Data and actions of the control centre of the administrators (app/core/admin_v2.php). The rules are in
 * pilot_logic.php, the indicators in pilot_gauges_logic.php.
 *
 * @file      pilot.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_logic.php';
require_once __DIR__ . '/mfa_settings.functions.php';
require_once __DIR__ . '/pilot_pages.functions.php';
require_once __DIR__ . '/pilot_views_logic.php';
require_once __DIR__ . '/pilot_gauges_logic.php';
require_once __DIR__ . '/secret_settings_logic.php';
require_once __DIR__ . '/server_info.functions.php';

/** Seconds during which what the logs say is not read again. */
const PILOT_USE_LIFETIME = 900;
/** Displays of passwords read at most. */
const PILOT_MOST_SHOWN = 20000;
/** Settings the journal never holds, besides tpSecretSettingNames(). */
const PILOT_KEPT_OUT = ['bck_script_passkey', 'browser_extension_key', 'duo_ikey', 'duo_skey'];
/** Pages of the administration by group, as in the menu of public/index.php: page => language key. */
const PILOT_PAGES = [
    'menu_access' => ['users' => 'users', 'roles' => 'roles', 'folders' => 'folders'],
    'menu_governance' => ['reviews' => 'access_reviews', 'reports' => 'compliance_reports'],
    'menu_configuration' => ['options' => 'options', 'fields' => 'fields', 'emails' => 'emails', 'emails_templates' => 'emails_templates', 'uploads' => 'uploads'],
    'menu_authentication' => ['2fa' => 'mfa_short', 'ldap' => 'ldap', 'oauth' => 'oauth', 'api' => 'api'],
    'menu_operations' => ['tasks' => 'tasks', 'backups' => 'backups', 'utilities.database' => 'database', 'import' => 'import', 'utilities.deletion' => 'deletion', 'admin_lapr' => 'lapr_admin'],
    'menu_supervision' => ['statistics' => 'statistics', 'utilities.logs' => 'logs', 'utilities.health' => 'system_health', 'tools' => 'tools'],
];

/**
 * Statements creating the tables of the control centre, run by the installer and by the upgrade.
 *
 * settings_journal: what a setting held before, who changed it. pilot_state: choices of an administrator
 * (user_id) and what the instance shares (user_id 0).
 *
 * @param string $prefix Prefix of the tables
 *
 * @return array{settings_journal: string, pilot_state: string}
 */
function pilotSchemaSql(string $prefix): array
{
    return [
        'settings_journal' => 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'settings_journal` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `batch` varchar(32) NOT NULL,
            `created_at` int(10) unsigned NOT NULL,
            `user_id` int(10) unsigned NOT NULL,
            `source` varchar(20) NOT NULL,
            `subject` varchar(60) NOT NULL DEFAULT \'\',
            `field` varchar(100) NOT NULL,
            `old_value` mediumtext DEFAULT NULL,
            `new_value` mediumtext DEFAULT NULL,
            `undone_at` int(10) unsigned DEFAULT NULL,
            `undone_by` int(10) unsigned DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_settings_journal_batch` (`batch`),
            KEY `idx_settings_journal_created` (`created_at`)
        ) CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'pilot_state' => 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'pilot_state` (
            `user_id` int(10) unsigned NOT NULL DEFAULT 0,
            `name` varchar(30) NOT NULL,
            `value` mediumtext NOT NULL,
            `updated_at` int(10) unsigned NOT NULL,
            PRIMARY KEY (`user_id`, `name`)
        ) CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ];
}

/**
 * Tell whether the tables exist: files can be updated before the database.
 *
 * @return bool
 */
function pilotIsInstalled(): bool
{
    return (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN %ls',
        [prefixTable('settings_journal'), prefixTable('pilot_state')]
    ) === 2;
}

/**
 * Something kept for an administrator, or for the instance.
 *
 * @param int    $userId Administrator, 0 for the instance
 * @param string $name   Name of the value
 *
 * @return array<string, mixed>
 */
function pilotRemembered(int $userId, string $name): array
{
    $value = json_decode((string) DB::queryFirstField(
        'SELECT value FROM ' . prefixTable('pilot_state') . ' WHERE user_id = %i AND name = %s',
        $userId,
        $name
    ), true);

    return is_array($value) === true ? $value : [];
}

/**
 * Keeps something for an administrator, or for the instance.
 *
 * @param int                  $userId Administrator, 0 for the instance
 * @param string               $name   Name of the value
 * @param array<string, mixed> $value  Forgotten when empty
 */
function pilotRemember(int $userId, string $name, array $value): void
{
    if ($value === []) {
        DB::delete(prefixTable('pilot_state'), 'user_id = %i AND name = %s', $userId, $name);
        return;
    }
    DB::replace(prefixTable('pilot_state'), [
        'user_id' => $userId,
        'name' => $name,
        'value' => (string) json_encode($value),
        'updated_at' => time(),
    ]);
}

/**
 * Writes in the journal what a setting held. Never a secret, and never at the price of the change itself.
 *
 * @param string      $batch   Changes made together
 * @param int         $userId  Who
 * @param string      $source  'settings', 'pilot'
 * @param string      $subject What it was about: a decision, or empty
 * @param string      $field   Setting, or an action starting with @
 * @param string|null $old     Value before, null when there was none
 * @param string|null $new     Value after
 */
function pilotJournal(string $batch, int $userId, string $source, string $subject, string $field, ?string $old, ?string $new): void
{
    if ($old === $new || in_array($field, array_merge(tpSecretSettingNames(), PILOT_KEPT_OUT), true) === true) {
        return;
    }
    try {
        DB::insert(prefixTable('settings_journal'), [
            'batch' => $batch,
            'created_at' => time(),
            'user_id' => $userId,
            'source' => $source,
            'subject' => mb_substr($subject, 0, 60),
            'field' => mb_substr($field, 0, 100),
            'old_value' => $old,
            'new_value' => $new,
        ]);
    } catch (Throwable) {
        // The table comes with the upgrade of the database
    }
}

/**
 * Value of a setting as stored, null when it does not exist.
 *
 * @param string $field Setting
 *
 * @return string|null
 */
function pilotStoredSetting(string $field): ?string
{
    $row = DB::queryFirstRow('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', pilotSettingType($field), $field);

    return $row === null ? null : (string) $row['valeur'];
}

/**
 * Settings of TeamPass, with the ones of the background tasks as these read them.
 *
 * @return array<string, mixed>
 */
function pilotSettings(): array
{
    $settings = (new ConfigManager())->getAllSettings();
    // The installer also stores some of them with the others, where nothing reads them
    $settings = array_filter($settings, static fn (int|string $field): bool => pilotSettingType((string) $field) === 'admin', ARRAY_FILTER_USE_KEY);
    foreach (DB::query('SELECT intitule, valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule IN %ls', 'settings', array_merge(PILOT_SETTINGS, PILOT_ONLY_READ)) as $row) {
        $settings[(string) $row['intitule']] = (string) $row['valeur'];
    }

    return $settings;
}

/**
 * Writes a setting, or removes it when it did not exist before.
 *
 * @param string      $field Setting of PILOT_SETTINGS
 * @param string|null $value Value
 */
function pilotStoreSetting(string $field, ?string $value): void
{
    if (in_array($field, PILOT_SETTINGS, true) === false) {
        throw new InvalidArgumentException('Setting out of reach of the control centre: ' . $field);
    }
    if ($value === null) {
        DB::delete(prefixTable('misc'), 'type = %s AND intitule = %s', pilotSettingType($field), $field);
    } elseif (pilotStoredSetting($field) === null) {
        DB::insert(prefixTable('misc'), ['type' => pilotSettingType($field), 'intitule' => $field, 'valeur' => $value, 'created_at' => time()]);
    } else {
        DB::update(prefixTable('misc'), ['valeur' => $value, 'updated_at' => time()], 'type = %s AND intitule = %s', pilotSettingType($field), $field);
    }
    if (preg_match('/^(inactive_users_mgmt|bck_scheduled|bck_externalized)_/', $field, $schedule) === 1) {
        // The scheduler computes its next run again
        DB::update(prefixTable('misc'), ['valeur' => '0', 'updated_at' => time()], 'type = %s AND intitule = %s', 'settings', $schedule[1] . '_next_run_at');
    }
    if ($field === 'lapr_enabled' && $value !== '1') {
        // Nothing waits to run once the module is off, as in save_option_change (admin.queries.php)
        DB::update(prefixTable('background_tasks'), [
            'is_in_progress' => -1, 'finished_at' => time(), 'updated_at' => time(), 'status' => 'cancelled',
            'output' => (string) json_encode(['success' => false, 'error_code' => 'ERR_LAPR_DISABLED', 'message' => 'LAPR_DISABLED']),
        ], 'process_type IN %ls AND is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls)', ['lapr_ssh_test', 'lapr_discover', 'lapr_rotation'], ['', '0']);
    }
    if ($field === 'browser_extension_fqdn') {
        // What the licence server said was about the former name
        teampassSaveAdminSetting('extension_licence_cache_at', '0');
    }
    if ($field === 'webauthn_login_require_prf' && $value === '1') {
        // The copies the server opens alone are deleted, not merely refused (save_option_change, admin.queries.php)
        require_once __DIR__ . '/webauthn_login.functions.php';
        webauthnLoginDropServerCopies(pilotSettings());
    }
    if (in_array($field, ['cpassman_url', 'cpassman_dir', 'path_to_files_folder', 'path_to_upload_folder'], true)) {
        // The recovery package holds them (save_option_change, admin.queries.php)
        require_once __DIR__ . '/recovery_package_state.functions.php';
        tpRecoveryPackageSettingsChanged([$field => $value] + pilotSettings());
    }
    if ($field === 'roles_access_resolution') {
        // The cached trees hold the rights resolved with the former rule (save_option_change, admin.queries.php)
        ConfigManager::invalidateCache();
        invalidateCacheForFolderUsers(0, DB::queryFirstColumn('SELECT user_id FROM ' . prefixTable('cache_tree')));
    }
}

/**
 * Texts in the language of the administrator. `#name#` is replaced by the value of `name`.
 *
 * @param Language $lang Language
 *
 * @return callable(string, array<string, string|int>=): string
 */
function pilotSay(Language $lang): callable
{
    return static function (string $key, array $values = []) use ($lang): string {
        $marks = [];
        foreach ($values as $name => $value) {
            $marks['#' . $name . '#'] = (string) $value;
        }

        return strtr((string) $lang->get($key), $marks);
    };
}

/**
 * What the logs say of the last days, by account id. Read again every quarter of an hour at most.
 *
 * @param int $now Current time
 *
 * @return array<string, mixed>
 */
function pilotUse(int $now): array
{
    $kept = pilotRemembered(0, 'use');
    if (isset($kept['past']) && (int) ($kept['at'] ?? 0) > $now - PILOT_USE_LIFETIME && (int) ($kept['at'] ?? 0) <= $now) {
        return $kept;
    }
    $from = $now - PILOT_DAYS * 86400;
    $use = ['at' => $now, 'api' => [], 'prints' => [], 'opened' => []];

    $first = (int) DB::queryFirstField('SELECT MIN(CAST(date AS UNSIGNED)) FROM ' . prefixTable('log_system') . ' WHERE CAST(date AS UNSIGNED) > 0');
    $use['first'] = $first;
    $use['covered'] = $first === 0 ? 0 : min(PILOT_DAYS, (int) ceil(($now - $first) / 86400));

    foreach (DB::query(
        'SELECT qui, type, COUNT(*) AS times, MAX(CAST(date AS UNSIGNED)) AS last
        FROM ' . prefixTable('log_system') . '
        WHERE CAST(date AS UNSIGNED) >= %i AND ((type = %s AND field_1 LIKE %s) OR type = %s)
        GROUP BY qui, type',
        $from,
        'user_connection',
        '%tp_src=api%',
        'pdf_export'
    ) as $row) {
        if ($row['type'] === 'pdf_export') {
            $use['prints'][(int) $row['qui']] = (int) $row['times'];
        } else {
            $use['api'][(int) $row['qui']] = (int) $row['last'];
        }
    }
    // An export writes a line for each item, all at the same time
    foreach (DB::query(
        'SELECT id_user,
            COUNT(DISTINCT CASE WHEN action = %s THEN date END) AS prints,
            MAX(CASE WHEN raison LIKE %s THEN CAST(date AS UNSIGNED) ELSE 0 END) AS api,
            COUNT(DISTINCT CASE WHEN action IN %ls THEN id_item END) AS opened
        FROM ' . prefixTable('log_items') . '
        WHERE CAST(date AS UNSIGNED) >= %i
        GROUP BY id_user',
        'at_export',
        '%tp_src=api%',
        ['at_password_shown', 'at_password_shown_edit_form', 'at_password_copied'],
        $from
    ) as $row) {
        $id = (int) $row['id_user'];
        $use['prints'][$id] = max($use['prints'][$id] ?? 0, (int) $row['prints']);
        $use['api'][$id] = max($use['api'][$id] ?? 0, (int) $row['api']);
        $use['opened'][$id] = (int) $row['opened'];
    }
    foreach (DB::query('SELECT user_id, MAX(COALESCE(last_used_at, created_at)) AS last FROM ' . prefixTable('api_sessions') . ' WHERE COALESCE(last_used_at, created_at) >= %i GROUP BY user_id', $from) as $row) {
        $use['api'][(int) $row['user_id']] = max($use['api'][(int) $row['user_id']] ?? 0, (int) $row['last']);
    }
    $use['api'] = array_filter($use['api']);
    $use['prints'] = array_filter($use['prints']);

    $use['links'] = array_map(static fn (array $row): array => [
        'person' => (int) $row['originator'],
        'at' => (int) $row['created'],
        'hours' => $row['revealed'] === null ? null : round(max(0, (int) $row['revealed'] - (int) $row['created']) / 3600, 2),
        'closed' => (int) $row['closed'] === 1,
    ], DB::query(
        'SELECT originator, created_at AS created,
            MIN(CASE WHEN event = %s THEN occurred_at END) AS revealed,
            MAX(CASE WHEN event IN %ls THEN 1 ELSE 0 END) AS closed
        FROM ' . prefixTable('secure_send_audit') . '
        WHERE created_at >= %i
        GROUP BY send_id, originator, created_at',
        'revealed',
        ['revoked', 'invalidated', 'expired'],
        $from
    ));

    // The most recent ones, then put back in order
    $use['shown'] = pilotShownChains(array_map(static fn (array $row): array => [
        'person' => (int) $row['id_user'],
        'item' => (int) $row['id_item'],
        'at' => (int) $row['at'],
    ], DB::query(
        'SELECT id_user, id_item, at FROM (
            SELECT id_user, id_item, CAST(date AS UNSIGNED) AS at
            FROM ' . prefixTable('log_items') . '
            WHERE action IN %ls AND CAST(date AS UNSIGNED) >= %i AND (raison IS NULL OR raison NOT LIKE %s)
            ORDER BY increment_id DESC
            LIMIT %i
        ) AS recent
        ORDER BY id_user, id_item, at',
        ['at_password_shown', 'at_password_shown_edit_form'],
        $from,
        '%tp_src=api%',
        PILOT_MOST_SHOWN
    )));
    $use += pilotItemsToImprove($now) + ['past' => pilotPastOfTheLogs($now)];
    pilotRemember(0, 'use', $use);

    return $use;
}

/**
 * Shared items whose password is weak, or past its renewal date. Same counts as the compliance report
 * (report_posture_summary, reports.queries.php): no password is opened.
 *
 * @param int $now Current time
 *
 * @return array{shared: int, weak: int, expired: int}
 */
function pilotItemsToImprove(int $now): array
{
    $SETTINGS = pilotSettings();
    $days = renewalApplicablePeriodSql($SETTINGS);
    $changed = renewalBaseDateSql();
    $personal = getPersonalFolderIdsWithDescendants();
    $row = DB::queryFirstRow(
        'SELECT COUNT(*) AS shared,
            SUM(' . securityPasswordHealthSql()['weak'] . ') AS weak,
            SUM(CASE WHEN ' . $days . ' > 0 AND ' . $changed . ' > 0 AND (' . $changed . ' + ' . $days . ' * 86400) <= %i THEN 1 ELSE 0 END) AS expired
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON n.id = i.id_tree
        LEFT JOIN (
            SELECT id_item, MAX(CAST(date AS UNSIGNED)) AS last_relevant_date
            FROM ' . prefixTable('log_items') . '
            WHERE action = %s OR (action = %s AND raison LIKE %s)
            GROUP BY id_item
        ) AS l ON l.id_item = i.id
        WHERE i.inactif = 0 AND i.deleted_at IS NULL AND i.perso = 0 AND n.personal_folder = 0 AND n.id NOT IN %li',
        $now,
        'at_creation',
        'at_modification',
        'at_pw%',
        $personal === [] ? [0] : $personal
    ) ?? [];

    return ['shared' => (int) ($row['shared'] ?? 0), 'weak' => (int) ($row['weak'] ?? 0), 'expired' => (int) ($row['expired'] ?? 0)];
}

/**
 * What the logs say of some indicators for each of the last days, the oldest first. A day is 24 hours
 * counted back from now; null when the logs do not reach it.
 *
 * @param int $now Current time
 *
 * @return array<string, array<int, float|int|null>>
 */
function pilotPastOfTheLogs(int $now): array
{
    $from = $now - PILOT_DAYS * 86400;
    $past = array_fill_keys(['active', 'refused', 'links', 'backup', 'wait', 'failed'], array_fill(0, PILOT_DAYS, null));
    $first = (int) DB::queryFirstField('SELECT MIN(CAST(date AS UNSIGNED)) FROM ' . prefixTable('log_system') . ' WHERE CAST(date AS UNSIGNED) > 0') ?: $now;
    $firstTask = (int) DB::queryFirstField('SELECT MIN(CAST(created_at AS UNSIGNED)) FROM ' . prefixTable('background_tasks') . ' WHERE CAST(created_at AS UNSIGNED) > 0') ?: $now;

    $refused = array_column(DB::query(
        'SELECT FLOOR((%i - CAST(date AS SIGNED)) / 86400) AS ago, COUNT(*) AS times FROM ' . prefixTable('log_system') . '
        WHERE type = %s AND CAST(date AS UNSIGNED) > %i AND CAST(date AS UNSIGNED) <= %i GROUP BY ago',
        $now,
        'failed_auth',
        $from,
        $now
    ), 'times', 'ago');
    // One line for each account, whatever its number of sign-ins: a bit for each day
    $signed = array_map('intval', DB::queryFirstColumn(
        'SELECT BIT_OR(1 << FLOOR((%i - CAST(date AS SIGNED)) / 86400)) AS days FROM ' . prefixTable('log_system') . '
        WHERE type = %s AND label NOT LIKE %s AND CAST(date AS UNSIGNED) > %i AND CAST(date AS UNSIGNED) <= %i GROUP BY qui',
        $now,
        'user_connection',
        '%disconnect%',
        $now - 2 * PILOT_DAYS * 86400,
        $now
    ));
    $tasks = array_column(DB::query(
        'SELECT FLOOR((%i - CAST(created_at AS SIGNED)) / 86400) AS ago,
            AVG(CASE WHEN next_attempt_at = 0 AND CAST(started_at AS UNSIGNED) > 0 THEN GREATEST(0, CAST(started_at AS SIGNED) - CAST(created_at AS SIGNED)) END) AS wait
        FROM ' . prefixTable('background_tasks') . '
        WHERE CAST(created_at AS UNSIGNED) > %i AND CAST(created_at AS UNSIGNED) <= %i GROUP BY ago',
        $now,
        $from,
        $now
    ), 'wait', 'ago');
    $failed = array_column(DB::query(
        'SELECT FLOOR((%i - CAST(finished_at AS SIGNED)) / 86400) AS ago, COUNT(*) AS times FROM ' . prefixTable('background_tasks') . '
        WHERE status = %s AND CAST(finished_at AS UNSIGNED) > %i AND CAST(finished_at AS UNSIGNED) <= %i GROUP BY ago',
        $now,
        'failed',
        $from,
        $now
    ), 'times', 'ago');
    $backups = array_map('intval', DB::queryFirstColumn(
        'SELECT CAST(finished_at AS UNSIGNED) AS at FROM ' . prefixTable('background_tasks') . '
        WHERE process_type = %s AND status = %s AND CAST(finished_at AS UNSIGNED) > 0 ORDER BY at',
        'database_backup',
        'completed'
    ));
    $links = DB::query(
        'SELECT created_at AS created, MAX(expires_at) AS expires, MIN(CASE WHEN event <> %s THEN occurred_at END) AS ended
        FROM ' . prefixTable('secure_send_audit') . '
        WHERE expires_at > %i
        GROUP BY send_id, originator, created_at',
        'created',
        $from
    );

    for ($day = 0; $day < PILOT_DAYS; ++$day) {
        $ago = PILOT_DAYS - 1 - $day;
        $end = $now - $ago * 86400;
        if ($first < $end) {
            $past['refused'][$day] = (int) ($refused[$ago] ?? 0);
            $past['links'][$day] = count(array_filter($links, static fn (array $link): bool => (int) $link['created'] <= $end - PILOT_UNREAD_DAYS * 86400
                && (int) $link['expires'] > $end && ($link['ended'] === null || (int) $link['ended'] > $end)));
        }
        if ($first <= $end - PILOT_DAYS * 86400) {
            $month = ((1 << PILOT_DAYS) - 1) << $ago;
            $past['active'][$day] = count(array_filter($signed, static fn (int $days): bool => ($days & $month) !== 0));
        }
        if ($firstTask < $end) {
            $past['failed'][$day] = (int) ($failed[$ago] ?? 0);
            $past['wait'][$day] = isset($tasks[$ago]) ? (int) round((float) $tasks[$ago]) : null;
        }
        $before = array_filter($backups, static fn (int $at): bool => $at <= $end);
        $past['backup'][$day] = $before === [] ? null : intdiv($end - max($before), 3600);
    }

    return $past;
}

/**
 * Sign-ins, refusals and events of the last 24 hours, by hour.
 *
 * @param int                                                  $now Current time
 * @param callable(string, array<string, string|int>=): string $say Text of a language key
 *
 * @return array{hours: array<int, array<string, mixed>>, signed: int, signedApi: int, refused: int}
 */
function pilotLastDay(int $now, callable $say): array
{
    $start = (int) strtotime(date('Y-m-d H:00:00', $now)) - 23 * 3600;
    $hours = [];
    for ($index = 0; $index < 24; ++$index) {
        $hours[$index] = ['hour' => (int) date('G', $start + $index * 3600), 'ok' => 0, 'refused' => 0, 'events' => []];
    }
    $day = ['signed' => 0, 'signedApi' => 0, 'refused' => 0];
    foreach (DB::query(
        'SELECT FLOOR((CAST(date AS SIGNED) - %i) / 3600) AS slot, type, (field_1 LIKE %s) AS api, COUNT(*) AS times
        FROM ' . prefixTable('log_system') . '
        WHERE CAST(date AS UNSIGNED) >= %i AND CAST(date AS UNSIGNED) <= %i
            AND (type = %s OR (type = %s AND label NOT LIKE %s))
        GROUP BY slot, type, api',
        $start,
        '%tp_src=api%',
        $start,
        $now,
        'failed_auth',
        'user_connection',
        '%disconnect%'
    ) as $row) {
        $slot = min(23, max(0, (int) $row['slot']));
        $times = (int) $row['times'];
        if ($row['type'] === 'failed_auth') {
            $hours[$slot]['refused'] += $times;
            $day['refused'] += $times;
            continue;
        }
        $hours[$slot]['ok'] += $times;
        $day['signed'] += $times;
        $day['signedApi'] += (int) $row['api'] === 1 ? $times : 0;
    }
    $icons = [
        'database_backup' => ['archive', 'pilot_event_backup'],
        'externalized_backup' => ['cloud-upload', 'pilot_event_copy'],
        'file_integrity_scan' => ['file-check', 'pilot_event_files'],
        'inactive_users_housekeeping' => ['moon', 'pilot_event_away'],
        'lapr_rotation' => ['server-cog', 'pilot_event_rotation'],
        'create_user_keys' => ['key-round', 'pilot_event_keys'],
    ];
    foreach (DB::query(
        'SELECT process_type, CAST(finished_at AS UNSIGNED) AS at, status FROM ' . prefixTable('background_tasks') . '
        WHERE process_type IN %ls AND CAST(finished_at AS UNSIGNED) >= %i AND CAST(finished_at AS UNSIGNED) <= %i
        ORDER BY increment_id DESC LIMIT 200',
        array_keys($icons),
        $start,
        $now
    ) as $row) {
        [$icon, $text] = $icons[$row['process_type']];
        $failed = $row['status'] === 'failed';
        $event = ['icon' => 'i-lucide-' . ($failed ? 'triangle-alert' : $icon), 'text' => $say($text . ($failed ? '_failed' : ''))];
        $slot = min(23, max(0, intdiv((int) $row['at'] - $start, 3600)));
        if (in_array($event, $hours[$slot]['events'], true) === false) {
            $hours[$slot]['events'][] = $event;
        }
    }

    return ['hours' => $hours] + $day;
}

/**
 * Address that failed to sign in the most since yesterday. An address somebody signed in from is never named:
 * behind a proxy, it is everybody's.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param int                  $now      Current time
 *
 * @return array{ip: string, tries: int, logins: int}|null
 */
function pilotAttacker(array $SETTINGS, int $now): ?array
{
    $rules = teampassLoadNetworkAclRules(true);
    foreach (DB::query(
        'SELECT qui, COUNT(*) AS tries, COUNT(DISTINCT field_1) AS logins FROM ' . prefixTable('log_system') . '
        WHERE type = %s AND CAST(date AS UNSIGNED) >= %i
        GROUP BY qui HAVING COUNT(*) >= %i ORDER BY tries DESC LIMIT 10',
        'failed_auth',
        $now - 86400,
        PILOT_MIN_REFUSED
    ) as $row) {
        $ip = (string) $row['qui'];
        if (teampassIsValidIpv4($ip) === false || $ip === getClientIpServer()) {
            continue;
        }
        $known = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE user_ip = %s', $ip) > 0;
        foreach (array_merge($rules['whitelist'], $rules['blacklist']) as $rule) {
            $known = $known || teampassIpv4MatchesRule($ip, (string) $rule['rule_definition']);
        }
        if ($known === false) {
            return ['ip' => $ip, 'tries' => (int) $row['tries'], 'logins' => (int) $row['logins']];
        }
    }

    return null;
}

/**
 * Closed account whose shared passwords were not marked to be changed.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param int                  $now      Current time
 *
 * @return array{id: int, name: string, items: int, flagged: int, ids: array<int, int>}|null
 */
function pilotLeaver(array $SETTINGS, int $now): ?array
{
    if ((int) ($SETTINGS['leaver_risk_enabled'] ?? 0) !== 1) {
        return null;
    }
    require_once __DIR__ . '/leaver.functions.php';
    foreach (DB::query(
        'SELECT id, name, lastname, login FROM ' . prefixTable('users') . '
        WHERE disabled = 1 AND deleted_at IS NULL AND admin = 0 AND CAST(updated_at AS UNSIGNED) >= %i AND id NOT IN %li
        ORDER BY CAST(updated_at AS UNSIGNED) DESC LIMIT 5',
        $now - 60 * 86400,
        teampassGetSystemAccountIds()
    ) as $row) {
        $items = leaverRiskSharedItems((int) $row['id']);
        $left = array_filter($items, static fn (array $item): bool => empty($item['flagged_at']) === true);
        if ($left !== []) {
            return [
                'id' => (int) $row['id'], 'name' => pilotPersonName($row), 'items' => count($left), 'flagged' => count($items) - count($left),
                'ids' => array_values(array_map(static fn (array $item): int => (int) $item['item_id'], $left)),
            ];
        }
    }

    return null;
}

/**
 * Name of an account as plain text: the table holds it escaped.
 *
 * @param array<string, mixed> $row name, lastname, login
 *
 * @return string
 */
function pilotPersonName(array $row): string
{
    $name = trim($row['name'] . ' ' . $row['lastname']);

    return html_entity_decode($name === '' ? (string) $row['login'] : $name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * State of the server and of what works around TeamPass.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 * @param int                  $now      Current time
 *
 * @return array<string, mixed>
 */
function pilotServer(array $SETTINGS, Language $lang, int $now): array
{
    require_once __DIR__ . '/admin_dashboard.functions.php';
    require_once __DIR__ . '/emails_transport_logic.php';
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    $health = teampassGetSystemHealthOverview($SETTINGS, $lang);
    $number = static fn (float $value, int $decimals): string => rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    $bytes = static fn (float $mega): string => $mega >= 1024 ? $number($mega / 1024, 1) . ' GB' : $number($mega, 0) . ' MB';

    $cron = (int) DB::queryFirstField('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'last_cron_exec');
    $backup = adminDashboardLastBackupTime();
    $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
    $memory = tpGetMemInfo();
    $disk = tpGetDiskInfo([TEAMPASS_ROOT])[0] ?? null;

    $start = microtime(true);
    $version = (string) DB::queryFirstField('SELECT VERSION()');
    $latency = (microtime(true) - $start) * 1000;
    $size = (float) DB::queryFirstField('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()');

    $tasks = DB::queryFirstRow(
        'SELECT
            SUM(CASE WHEN is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls) THEN 1 ELSE 0 END) AS waiting,
            SUM(CASE WHEN is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls) AND process_type IN %ls THEN 1 ELSE 0 END) AS mails,
            SUM(CASE WHEN status = %s AND CAST(finished_at AS UNSIGNED) >= %i THEN 1 ELSE 0 END) AS failed,
            SUM(CASE WHEN CAST(created_at AS UNSIGNED) >= %i AND CAST(started_at AS UNSIGNED) > CAST(created_at AS UNSIGNED) + 180 AND next_attempt_at = 0 THEN 1 ELSE 0 END) AS waited
        FROM ' . prefixTable('background_tasks'),
        ['', '0'],
        ['', '0'],
        ['send_email', 'secure_send_email'],
        'failed',
        $now - 86400,
        $now - 7 * 86400
    ) ?? [];

    $linux = null;
    $linuxFailed = 0;
    if ($isOn('lapr_enabled') === true) {
        $linux = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . ' WHERE status = %s', 'active');
        $linuxFailed = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . ' WHERE status <> %s AND last_rotation_status = %s', 'deleted', 'failure');
    }

    $files = $health['file_integrity'];
    $directories = pilotDirectoryStates($SETTINGS);
    $pause = adminDashboardMaintenanceState();

    return [
        // Null when TeamPass is open, otherwise what forbids to open it again, '' when nothing does
        'pause' => $pause['enabled'] ? $pause['lock'] : null,
        // The files of a former version are not altered ones
        'altered' => $files['has_result'] && $files['stale'] === false && $files['running'] === false
            ? (int) ($files['counts']['modified'] ?? 0) + (int) ($files['counts']['missing'] ?? 0)
            : 0,
        'online' => (int) $health['sessions']['count'],
        'keyIsFine' => $health['encryption']['status'] !== 'danger',
        // What keeps the internal account from opening its own key, '' when it opens
        'innerKey' => str_starts_with($health['encryption']['reason'], 'tp_key_') ? substr($health['encryption']['reason'], 7) : '',
        'cronAge' => $cron > 0 ? max(0, $now - $cron) : null,
        'backupAt' => $backup,
        'backupDays' => adminDashboardBackupAge($backup, $now)['days'],
        'backupDate' => $backup > 0 ? date(($SETTINGS['date_format'] ?? 'd/m/Y') . ' H:i', $backup) : '',
        'backupPlanned' => (int) DB::queryFirstField('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'settings', 'bck_scheduled_enabled') === 1,
        'cores' => tpGetCpuCores(),
        'load' => $load === false ? '–' : $number((float) $load[0], 2),
        'memory' => $bytes((float) $memory['total_mb']),
        'disk' => $disk === null ? '–' : $bytes((float) $disk['free_gb'] * 1024),
        'diskAll' => $disk === null ? '–' : $bytes((float) $disk['total_gb'] * 1024),
        'freeGb' => $disk === null || (float) $disk['total_gb'] <= 0 ? null : (float) $disk['free_gb'],
        'base' => (stripos($version, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . (preg_match('/^\d+\.\d+/', $version, $short) === 1 ? $short[0] : ''),
        'latency' => $number($latency, 1) . ' ms',
        'size' => $bytes($size / 1048576),
        'parallel' => max(1, (int) ($SETTINGS['max_parallel_tasks'] ?? 2)),
        'queue' => (int) ($tasks['waiting'] ?? 0),
        'failed' => (int) ($tasks['failed'] ?? 0),
        'waited' => (int) ($tasks['waited'] ?? 0),
        'mail' => emailTransportIsConfigured($SETTINGS) ? (['smtp' => 'SMTP', 'microsoft_graph' => 'Microsoft Graph', 'gmail_api' => 'Gmail'][(string) ($SETTINGS['email_transport'] ?? 'smtp')] ?? '') : '',
        'mailWaiting' => (int) ($tasks['mails'] ?? 0),
        'directory' => implode(', ', array_filter([$isOn('ldap_mode') ? 'LDAP' : '', $isOn('oauth2_enabled') ? 'OAuth2' : ''])),
        // Those that no longer accept TeamPass => why
        'directoryDown' => array_column(array_filter(array_map(static fn (string $kind, array $state): array => ['kind' => $kind] + $state, array_keys($directories), $directories), static fn (array $state): bool => $state['state'] === 'down'), 'why', 'kind'),
        'api' => $isOn('api'),
        'apiHttps' => $isOn('api_require_https'),
        'linux' => $linux,
        'linuxFailed' => $linuxFailed,
        'live' => $health['websocket']['enabled'] === false ? 'off' : ($health['websocket']['status'] === 'success' ? 'on' : 'down'),
        'liveAddress' => ($SETTINGS['websocket_host'] ?? '127.0.0.1') . ':' . ($SETTINGS['websocket_port'] ?? '8080'),
        'redis' => pilotRedisState($SETTINGS),
        'redisAddress' => ($SETTINGS['redis_host'] ?? '127.0.0.1') . ':' . ($SETTINGS['redis_port'] ?? '6379'),
        'gcm' => in_array('aes-256-gcm', openssl_get_cipher_methods(), true),
        'written' => $isOn('aes_v2_write_enabled'),
        'syslog' => $isOn('syslog_enable'),
    ];
}

/**
 * What Redis is to this instance. It must answer without a password: SessionManager sends none.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string 'absent', 'ready' (answers, unused), 'on' or 'down' (chosen, no answer)
 */
function pilotRedisState(array $SETTINGS): string
{
    $chosen = (int) ($SETTINGS['redis_session_enabled'] ?? 0) === 1;
    $answers = false;
    if (extension_loaded('redis') === true) {
        try {
            $redis = new Redis();
            $answers = @$redis->connect((string) ($SETTINGS['redis_host'] ?? '127.0.0.1'), (int) ($SETTINGS['redis_port'] ?? 6379), 0.5)
                && in_array($redis->ping(), [true, '+PONG', 'PONG'], true);
            $redis->close();
        } catch (Throwable) {
            $answers = false;
        }
    }

    return $chosen ? ($answers ? 'on' : 'down') : ($answers ? 'ready' : 'absent');
}

/**
 * Accounts that can sign in, with what they use.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<string, mixed> $use      From pilotUse()
 * @param array<int, string>   $roles    Title of each role
 * @param int                  $now      Current time
 *
 * @return array<int, array<string, mixed>>
 */
function pilotPeople(array $SETTINGS, array $use, array $roles, int $now, bool $closed = false): array
{
    require_once __DIR__ . '/webauthn_login_logic.php';
    $held = [];
    foreach (DB::query('SELECT DISTINCT user_id, role_id FROM ' . prefixTable('users_roles')) as $row) {
        if (isset($roles[(int) $row['role_id']])) {
            $held[(int) $row['user_id']][] = (int) $row['role_id'];
        }
    }
    $passkeys = webauthnLoginMode($SETTINGS) === TP_WEBAUTHN_LOGIN_MODE_DISABLED
        ? []
        : array_map('intval', DB::queryFirstColumn(
            'SELECT DISTINCT user_id FROM ' . prefixTable('user_webauthn_credentials') . ' WHERE rp_id IS NULL OR rp_id = %s',
            webauthnLoginRpId($SETTINGS)
        ));
    $allowed = array_map('intval', DB::queryFirstColumn('SELECT user_id FROM ' . prefixTable('api') . ' WHERE type = %s AND enabled = 1 AND user_id IS NOT NULL', 'user'));

    $people = [];
    foreach (DB::query(
        'SELECT id, name, lastname, login, email, admin, gestionnaire, can_manage_all_users, read_only, disabled, deleted_at, mfa_enabled, last_connexion, created_at, auth_type,
            (TRIM(COALESCE(ga, "")) <> "" AND TRIM(COALESCE(ga_temporary_code, "")) IN ("done", "none", "")) AS has_otp,
            COALESCE(yubico_user_id, "") NOT IN ("", "none") AS has_yubico
        FROM ' . prefixTable('users') . '
        WHERE id NOT IN %li' . ($closed ? '' : ' AND disabled = 0 AND deleted_at IS NULL') . '
        ORDER BY id',
        teampassGetSystemAccountIds()
    ) as $row) {
        $id = (int) $row['id'];
        $seen = max((int) $row['last_connexion'], $use['api'][$id] ?? 0) ?: (int) $row['created_at'];
        $people[$id] = [
            'id' => $id,
            'name' => pilotPersonName($row),
            'login' => (string) $row['login'],
            'roles' => $held[$id] ?? [],
            'admin' => (int) $row['admin'] === 1,
            'mfa' => (int) $row['mfa_enabled'] === 1,
            'factor' => in_array($id, $passkeys, true)
                || ((int) ($SETTINGS['google_authentication'] ?? 0) === 1 && (int) $row['has_otp'] === 1)
                || ((int) ($SETTINGS['yubico_authentication'] ?? 0) === 1 && (int) $row['has_yubico'] === 1),
            // Unknown when the account has no date at all
            'away' => $seen > 0 ? max(0, intdiv($now - $seen, 86400)) : 0,
            'auth' => (string) ($row['auth_type'] ?? '') === '' ? 'local' : (string) $row['auth_type'],
            'api' => isset($use['api'][$id]),
            'apiAllowed' => in_array($id, $allowed, true) && (int) $row['admin'] !== 1,
            'prints' => $use['prints'][$id] ?? 0,
        ];
        if ($closed) {
            $people[$id]['login'] = pilotLoginBeforeTrash((string) $row['login']);
            $people[$id] += [
                'mail' => html_entity_decode((string) $row['email'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'state' => $row['deleted_at'] !== null ? 'trash' : ((int) $row['disabled'] === 1 ? 'off' : 'open'),
                'manager' => (int) $row['gestionnaire'] === 1 || (int) $row['can_manage_all_users'] === 1,
                'readOnly' => (int) $row['read_only'] === 1,
                'came' => (int) $row['last_connexion'] > 0 || isset($use['api'][$id]),
            ];
        }
    }

    return $people;
}

/**
 * Accounts closed after too many failed sign-ins.
 *
 * @param array<int, array<string, mixed>> $people From pilotPeople()
 *
 * @return array<int, array{login: string, name: string}>
 */
function pilotLocked(array $people): array
{
    $locked = [];
    foreach (DB::queryFirstColumn('SELECT DISTINCT value FROM ' . prefixTable('auth_failures') . ' WHERE source = %s AND unlock_at > NOW()', 'login') as $login) {
        foreach ($people as $person) {
            if (strcasecmp($person['login'], (string) $login) === 0) {
                $locked[] = ['login' => (string) $login, 'name' => $person['name']];
            }
        }
    }

    return $locked;
}

/**
 * Figures the logs do not keep: one line a day is written for them, see pilotKeepDay().
 *
 * @param array<int, array<string, mixed>> $people From pilotPeople()
 * @param int                              $locked Accounts closed after too many failed sign-ins
 * @param array<string, mixed>             $use    From pilotUse()
 * @param float|null                       $freeGb Free space of the disk of TeamPass
 *
 * @return array<string, int|null>
 */
function pilotDailyFigures(array $people, int $locked, array $use, ?float $freeGb): array
{
    return [
        'locked' => $locked,
        'asleep' => count(pilotSleeping(['people' => $people], PILOT_AWAY_DAYS)),
        'factor' => $people === [] ? 0 : (int) floor(count(array_filter($people, static fn (array $person): bool => $person['factor'])) / count($people) * 100),
        'weak' => (int) ($use['weak'] ?? 0),
        'expired' => (int) ($use['expired'] ?? 0),
        'disk' => $freeGb === null ? null : (int) floor($freeGb),
    ];
}

/**
 * Keeps the figures of the day, once a day.
 *
 * @param array<string, int|null> $figures From pilotDailyFigures()
 * @param int                     $now     Current time
 */
function pilotKeepDay(array $figures, int $now): void
{
    $days = pilotRemembered(0, 'days');
    $today = date('Y-m-d', $now);
    if (isset($days[$today]) === true) {
        return;
    }
    $days[$today] = $figures;
    ksort($days);
    pilotRemember(0, 'days', array_slice($days, -PILOT_DAYS, null, true));
}

/**
 * Keeps the figures of the day without anybody opening the control centre: run by the background tasks.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 */
function pilotWatchTheDay(array $SETTINGS): void
{
    $now = time();
    if (pilotIsInstalled() === false || isset(pilotRemembered(0, 'days')[date('Y-m-d', $now)])) {
        return;
    }
    $use = pilotUse($now);
    $people = pilotPeople($SETTINGS, $use, [], $now);
    $disk = tpGetDiskInfo([TEAMPASS_ROOT])[0] ?? null;
    pilotKeepDay(pilotDailyFigures($people, count(pilotLocked($people)), $use, $disk === null || (float) $disk['total_gb'] <= 0 ? null : (float) $disk['free_gb']), $now);
}

/**
 * Indicators: today's figures, then what each of the last days was, the oldest first.
 *
 * @param array<string, mixed>             $SETTINGS TeamPass settings
 * @param array<string, mixed>             $use      From pilotUse()
 * @param array<int, array<string, mixed>> $people   From pilotPeople()
 * @param int                              $locked   Accounts closed after too many failed sign-ins
 * @param array<string, mixed>             $server   From pilotServer()
 * @param int                              $now      Current time
 *
 * @return array{figures: array<string, mixed>, past: array<string, array<int, float|int|null>>}
 */
function pilotFigures(array $SETTINGS, array $use, array $people, int $locked, array $server, int $now): array
{
    $daily = pilotDailyFigures($people, $locked, $use, $server['freeGb']);
    pilotKeepDay($daily, $now);

    $past = $use['past'];
    $days = pilotRemembered(0, 'days');
    foreach (array_keys($daily) as $id) {
        for ($day = 0; $day < PILOT_DAYS; ++$day) {
            $past[$id][$day] = $days[date('Y-m-d', $now - (PILOT_DAYS - 1 - $day) * 86400)][$id] ?? null;
        }
    }
    $new = DB::queryFirstRow(
        'SELECT COUNT(*) AS created, SUM(CASE WHEN is_ready_for_usage = 1 THEN 1 ELSE 0 END) AS ready FROM ' . prefixTable('users') . '
        WHERE disabled = 0 AND deleted_at IS NULL AND CAST(created_at AS UNSIGNED) >= %i AND id NOT IN %li',
        $now - 7 * 86400,
        teampassGetSystemAccountIds()
    ) ?? [];
    $reviewed = (int) ($SETTINGS['access_reviews_enabled'] ?? 0) !== 1 ? null : (int) DB::queryFirstField('SELECT MAX(closed_at) FROM ' . prefixTable('access_reviews') . ' WHERE closed_at IS NOT NULL');
    $born = (int) DB::queryFirstField('SELECT MIN(CAST(created_at AS UNSIGNED)) FROM ' . prefixTable('users') . ' WHERE CAST(created_at AS UNSIGNED) > 0');
    $days = static fn (int $from): int => $from > 0 ? max(0, intdiv($now - $from, 86400)) : 0;

    return [
        'figures' => $daily + [
            'shared' => (int) $use['shared'],
            'active' => count(array_filter($people, static fn (array $person): bool => $person['away'] < PILOT_DAYS)),
            'created' => (int) ($new['created'] ?? 0),
            'ready' => (int) ($new['ready'] ?? 0),
            'links' => (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('otv') . ' WHERE views = 0 AND CAST(timestamp AS UNSIGNED) <= %i AND CAST(time_limit AS UNSIGNED) > %i',
                $now - PILOT_UNREAD_DAYS * 86400,
                $now
            ),
            'backup' => $server['backupAt'] > 0 ? max(0, intdiv($now - $server['backupAt'], 3600)) : null,
            // Days since the last review was closed, null without any, false when the reviews are not used
            'reviewed' => $reviewed === null ? false : ($reviewed > 0 ? $days($reviewed) : null),
            'logged' => $days((int) $use['first']),
            'loggedFrom' => (int) $use['first'] > 0 ? date($SETTINGS['date_format'] ?? 'd/m/Y', (int) $use['first']) : '',
            'born' => max($days($born), $days((int) $use['first'])),
        ],
        'past' => $past,
    ];
}

/**
 * Everything the rules rest on.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotFacts(array $SETTINGS, Language $lang): array
{
    require_once __DIR__ . '/admin_notices.functions.php';
    $now = time();
    $use = pilotUse($now);

    $roles = [];
    foreach (DB::query('SELECT id, title FROM ' . prefixTable('roles_title') . ' ORDER BY title') as $row) {
        $roles[(int) $row['id']] = html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $people = pilotPeople($SETTINGS, $use, $roles, $now);

    // The roles whose members opened the most passwords
    $opened = [];
    foreach ($people as $id => $person) {
        foreach ($person['roles'] as $role) {
            $opened[$role] = ($opened[$role] ?? 0) + ($use['opened'][$id] ?? 0);
        }
    }
    arsort($opened);

    $locked = pilotLocked($people);
    $server = pilotServer($SETTINGS, $lang, $now);

    $review = (int) ($SETTINGS['access_reviews_enabled'] ?? 0) !== 1 ? null : DB::queryFirstRow(
        'SELECT r.label, COUNT(i.id) AS total, SUM(CASE WHEN i.decision = %s THEN 1 ELSE 0 END) AS pending
        FROM ' . prefixTable('access_reviews') . ' AS r
        INNER JOIN ' . prefixTable('access_review_items') . ' AS i ON i.review_id = r.id
        WHERE r.status = %s
        GROUP BY r.id, r.label
        HAVING pending > 0
        ORDER BY r.id DESC LIMIT 1',
        'pending',
        'open'
    );
    $known = static fn (array $entry): bool => isset($people[$entry['person']]);

    return [
        'now' => $now,
        'readAt' => (int) $use['at'],
        'covered' => (int) $use['covered'],
        'people' => $people,
        'roles' => $roles,
        'sensitiveRoles' => array_slice(array_keys(array_filter($opened)), 0, 2),
        'links' => array_values(array_filter($use['links'], $known)),
        'shown' => array_values(array_filter($use['shown'], $known)),
        'locked' => $locked,
        'attacker' => pilotAttacker($SETTINGS, $now),
        'leaver' => pilotLeaver($SETTINGS, $now),
        'review' => $review === null ? null : [
            'label' => html_entity_decode((string) $review['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'total' => (int) $review['total'],
            'pending' => (int) $review['pending'],
        ],
        // What an administrator has to finish. The advice for a new instance is deduced here from its use.
        'chores' => array_values(array_map(
            static fn (array $notice): string => html_entity_decode(strip_tags((string) $notice['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            adminNoticesCollectMaintenance($SETTINGS, $lang)
        )),
        'server' => $server,
        'items' => (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('items') . ' WHERE inactif = 0 AND deleted_at IS NULL'),
    ] + pilotFigures($SETTINGS, $use, $people, count($locked), $server, $now) + pilotLastDay($now, pilotSay($lang));
}

/**
 * Apply regular settings and encrypted credentials in one transaction.
 *
 * @param array<string, array<string, mixed>> $steps      Chosen rules or page fields with optional sealedSecrets
 * @param array<string, mixed>                $facts      What pilotFacts() read
 * @param int                                 $userId     Administrator
 * @param string                              $subject    Decision it comes from, 'bench' otherwise
 * @param bool                                $confirmMfa Administrator acknowledged the MFA warning
 * @param string                              $refusal    Reason for refusing the batch
 *
 * @return string Batch in the journal, empty when the change would shut the administrator out
 */
function pilotApplySteps(
    array $steps,
    array $facts,
    int $userId,
    string $subject,
    bool $confirmMfa = false,
    string &$refusal = ''
): string
{
    $batch = bin2hex(random_bytes(16));
    DB::startTransaction();
    try {
        $changes = array_merge(...array_column($steps, 'settings'));
        $secrets = array_merge(...array_column($steps, 'sealedSecrets'));
        $refusal = adminMfaRefusal($changes + $secrets, $userId, $confirmMfa);
        if ($refusal !== '') {
            DB::rollback();
            return '';
        }

        // Nobody closes the door behind them: the address in use enters the white list first
        if (($steps['blocks']['settings']['network_whitelist_enabled'] ?? '') === '1') {
            $mine = (string) (teampassGetClientIpForSecurity($steps['blocks']['settings'] + pilotNetworkSettings())['detected_ip'] ?? '');
            $before = pilotReadDoors('@network', ['whitelist:' . $mine]);
            if ($mine !== '' && ($before['whitelist:' . $mine]['on'] ?? 0) !== 1) {
                $after = ['whitelist:' . $mine => ['note' => $before['whitelist:' . $mine]['note'] ?? '', 'on' => 1]];
                pilotWriteDoors('@network', $after, $userId);
                pilotJournal($batch, $userId, 'pilot', $subject, '@network', (string) json_encode($before), (string) json_encode($after));
            }
        }
        foreach ($steps as $rule => $step) {
            foreach ($step['settings'] as $field => $value) {
                $old = pilotStoredSetting((string) $field);
                pilotStoreSetting((string) $field, (string) $value);
                pilotJournal($batch, $userId, 'pilot', $subject, (string) $field, $old, (string) $value);
            }
            if ($rule === 'api' && $step['id'] === 'used') {
                $unused = array_values(array_column(array_filter(
                    $facts['people'],
                    static fn (array $person): bool => $person['apiAllowed'] && $person['api'] === false
                ), 'id'));
                if ($unused !== []) {
                    DB::update(prefixTable('api'), ['enabled' => 0], 'type = %s AND user_id IN %li', 'user', $unused);
                    pilotJournal($batch, $userId, 'pilot', $subject, '@api_access', (string) json_encode($unused), '');
                }
            }
        }
        foreach ($secrets as $field => $value) {
            if (!in_array($field, tpSecretSettingNames(), true) || !tpIsInstanceKeyCiphertext($value)) {
                throw new InvalidArgumentException('Invalid encrypted setting.');
            }
            $data = ['valeur' => $value, 'is_encrypted' => 1];
            if (pilotStoredSetting($field) === null) {
                DB::insert(prefixTable('misc'), $data + ['type' => 'admin', 'intitule' => $field, 'created_at' => time()]);
            } else {
                DB::update(prefixTable('misc'), $data + ['updated_at' => time()], 'type = %s AND intitule = %s', 'admin', $field);
            }
            // Record only the field name, outside the undo batch.
            pilotJournal(bin2hex(random_bytes(16)), $userId, 'pilot', $subject, '@secret', '', $field);
        }
        if (isset($steps['blocks']) && pilotIsShutOut()) {
            $refusal = 'pilot_shut_out';
            DB::rollback();

            return '';
        }
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }
    ConfigManager::invalidateCache();

    return $batch;
}

/**
 * Settles a decision that is not a rule of the bench.
 *
 * @param string               $action   What the decision does
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<string, mixed> $facts    What pilotFacts() read
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param Language             $lang     Language
 *
 * @return string|null Batch in the journal, null when nothing could be done
 */
function pilotAct(string $action, array $SETTINGS, array $facts, int $userId, string $login, Language $lang): ?string
{
    $settings = [
        'tasks' => ['max_parallel_tasks' => (string) pilotParallelTasks($facts['server']['cores'], $facts['server']['parallel'], $facts['server']['waited'])],
        'redis' => ['redis_session_enabled' => '1'],
        'crypto' => ['aes_v2_write_enabled' => '1'],
        'pause' => ['maintenance_mode' => '0'],
    ];
    // A maintenance held by an operation under way is not for this page to end
    if ($action === 'pause' && $facts['server']['pause'] !== '') {
        return null;
    }
    if (isset($settings[$action])) {
        return pilotApplySteps([$action => ['id' => $action, 'settings' => $settings[$action]]], $facts, $userId, $action);
    }

    $batch = bin2hex(random_bytes(16));
    if ($action === 'block' && $facts['attacker'] !== null) {
        $ip = $facts['attacker']['ip'];
        if (teampassEnsureNetworkAclRule('blacklist', $ip, (string) $lang->get('network_security_auto_comment_failed_login_ip'), $userId) === false) {
            return null;
        }
        pilotJournal($batch, $userId, 'pilot', 'ip', '@blacklist', '', $ip);

        return $batch;
    }
    if ($action === 'unlock' && $facts['locked'] !== []) {
        foreach ($facts['locked'] as $account) {
            DB::delete(prefixTable('auth_failures'), 'source = %s AND value = %s', 'login', $account['login']);
            // Same line as authentication_lockout_remove (admin.queries.php)
            logEvents($SETTINGS, 'admin_action', 'authentication_lockout_removed', (string) $userId, $login, 'source=login; value=' . $account['login'] . '; deleted=' . (int) DB::affectedRows());
        }
        pilotJournal($batch, $userId, 'pilot', 'unlock', '@unlock', '', implode(', ', array_column($facts['locked'], 'login')));

        return $batch;
    }
    if ($action === 'leaver' && $facts['leaver'] !== null) {
        $count = leaverRiskFlagItems($facts['leaver']['ids'], $facts['leaver']['id'], $userId);
        logEvents($SETTINGS, 'user_mngt', 'at_leaver_items_flagged', (string) $userId, $login, (string) $facts['leaver']['id']);
        pilotJournal($batch, $userId, 'pilot', 'leaver', '@leaver', '', (string) $count);

        return $batch;
    }

    return null;
}

/**
 * Brings back what some changes made together replaced. Refused when one of the settings changed since.
 *
 * @param string               $batch      Changes made together
 * @param int                  $userId     Administrator
 * @param string               $login      Administrator login
 * @param array<string, mixed> $SETTINGS   TeamPass settings
 * @param bool                 $confirmMfa Administrator acknowledged the MFA warning
 *
 * @return string '' when done, otherwise the language key of the refusal
 */
function pilotUndo(string $batch, int $userId, string $login, array $SETTINGS, bool $confirmMfa = false): string
{
    DB::startTransaction();
    try {
        $rows = DB::query('SELECT * FROM ' . prefixTable('settings_journal') . ' WHERE batch = %s AND undone_at IS NULL ORDER BY id DESC FOR UPDATE', $batch);
        $refusal = $rows === [] ? 'pilot_undo_gone' : '';
        if ($refusal === '') {
            $refusal = adminMfaRefusal(array_column($rows, 'old_value', 'field'), $userId, $confirmMfa);
        }
        foreach ($rows as $row) {
            if (pilotCanUndo((string) $row['field']) === false) {
                $refusal = 'pilot_undo_never';
            } elseif ($row['field'][0] !== '@' && pilotStoredSetting((string) $row['field']) !== $row['new_value']) {
                $refusal = 'pilot_undo_changed';
            } elseif ($row['field'] === 'browser_extension_fqdn' && pilotServerNameIsFixed($SETTINGS)) {
                $refusal = 'pilot_server_name_fixed';
            } elseif (in_array($row['field'], PILOT_LISTS, true) === true) {
                $written = (array) json_decode((string) $row['new_value'], true);
                $now = pilotReadList((string) $row['field'], array_map('strval', array_keys($written)));
                // Only a part of a card is written
                $now = $row['field'] === '@people_card' ? pilotCardsLike($now, $written) : $now;
                // Same pairs, whatever their order
                $refusal = $now == $written ? $refusal : 'pilot_undo_changed';
            }
        }
        if ($refusal !== '') {
            DB::rollback();
            return $refusal;
        }
        foreach ($rows as $row) {
            if (in_array($row['field'], PILOT_LISTS, true) === true) {
                $refusal = pilotWriteList((string) $row['field'], (array) json_decode((string) $row['old_value'], true), $userId, $login, $SETTINGS);
                if ($refusal !== '') {
                    DB::rollback();
                    return $refusal;
                }
            } elseif ($row['field'] === '@api_access') {
                $ids = array_map('intval', json_decode((string) $row['old_value'], true) ?: [0]);
                DB::update(prefixTable('api'), ['enabled' => 1], 'type = %s AND user_id IN %li', 'user', $ids);
            } elseif ($row['field'] === '@blacklist') {
                DB::update(prefixTable('network_acl'), ['enabled' => 0, 'updated_at' => time(), 'updated_by' => $userId], 'type = %s AND rule_definition = %s', 'blacklist', $row['new_value']);
            } else {
                pilotStoreSetting((string) $row['field'], $row['old_value'] === null ? null : (string) $row['old_value']);
            }
        }
        if (array_filter($rows, static fn (array $row): bool => $row['field'] === '@network' || str_starts_with((string) $row['field'], 'network_')) !== [] && pilotIsShutOut()) {
            DB::rollback();
            return 'pilot_shut_out';
        }
        DB::update(prefixTable('settings_journal'), ['undone_at' => time(), 'undone_by' => $userId], 'batch = %s', $batch);
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }
    ConfigManager::invalidateCache();

    return '';
}

/**
 * Last changes, the ones made together as one entry.
 *
 * @param Language $lang Language
 *
 * @return array<int, array<string, mixed>>
 */
function pilotJournalEntries(Language $lang): array
{
    $say = pilotSay($lang);
    $roles = [];
    foreach (DB::query('SELECT id, title FROM ' . prefixTable('roles_title')) as $row) {
        $roles[(int) $row['id']] = html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $entries = [];
    foreach (DB::query(
        'SELECT j.*, u.name, u.lastname, u.login FROM ' . prefixTable('settings_journal') . ' AS j
        LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = j.user_id
        ORDER BY j.id DESC LIMIT 200'
    ) as $row) {
        $batch = (string) $row['batch'];
        if (isset($entries[$batch]) === false && count($entries) >= 30) {
            break;
        }
        $field = (string) $row['field'];
        $entries[$batch] ??= [
            'batch' => $batch,
            'at' => (int) $row['created_at'],
            'who' => $row['login'] === null ? '' : pilotPersonName($row),
            'source' => (string) $row['source'],
            'subject' => (string) $row['subject'],
            'undone' => $row['undone_at'] !== null,
            'canUndo' => true,
            'changes' => [],
        ];
        $entries[$batch]['canUndo'] = $entries[$batch]['canUndo'] && pilotCanUndo($field);
        if (in_array($field, PILOT_LISTS, true) === true) {
            $entries[$batch]['changes'][] = pilotReadableList($row, $roles, $say);
            continue;
        }
        if ($field === '@secret') {
            $entries[$batch]['changes'][] = ['name' => $say('pilot_change_secret'), 'from' => '', 'to' => $say('pilot_secret_' . $row['new_value'])];
            continue;
        }
        if ($field[0] === '@') {
            $entries[$batch]['changes'][] = ['name' => $say('pilot_change_' . substr($field, 1)), 'from' => '', 'to' => $field === '@api_access' ? (string) count(json_decode((string) $row['old_value'], true) ?: []) : (string) $row['new_value']];
            continue;
        }
        $entries[$batch]['changes'][] = [
            'name' => pilotSettingName($field, $lang),
            'from' => pilotReadableValue($field, (string) $row['old_value'], $roles, $say),
            'to' => pilotReadableValue($field, (string) $row['new_value'], $roles, $say),
        ];
    }

    return array_values($entries);
}

/**
 * Name of a setting, as an administrator reads it.
 *
 * @param string   $field Setting
 * @param Language $lang  Language
 *
 * @return string
 */
function pilotSettingName(string $field, Language $lang): string
{
    foreach (['pilot_setting_' . $field, $field, 'settings_' . $field] as $key) {
        $text = trim(strip_tags((string) $lang->get($key)));
        // A key without a text is given back as it is
        if ($text !== '' && $text !== $key) {
            return $text;
        }
    }

    return $field;
}

/**
 * Tell whether a change of the journal can be brought back.
 *
 * @param string $field Setting, or an action starting with @
 *
 * @return bool
 */
function pilotCanUndo(string $field): bool
{
    return in_array($field, PILOT_SETTINGS, true) || in_array($field, array_merge(['@api_access', '@blacklist'], PILOT_LISTS), true);
}

/**
 * Pages of the administration by group, as in the menu of public/index.php.
 *
 * @param Language $lang Language
 *
 * @return array<int, array{label: string, pages: array<int, array{page: string, label: string}>}>
 */
function pilotPages(Language $lang): array
{
    $groups = [];
    foreach (PILOT_PAGES as $group => $pages) {
        $groups[] = [
            'label' => (string) $lang->get($group),
            'pages' => array_map(static fn (string $page, string $key): array => ['page' => (string) $page, 'label' => (string) $lang->get($key)], array_map('strval', array_keys($pages)), $pages),
        ];
    }

    return $groups;
}

/**
 * Everything the page shows.
 *
 * @param array<string, mixed> $SETTINGS  TeamPass settings
 * @param Language             $lang      Language
 * @param int                  $userId    Administrator
 * @param bool                 $withNames Names of the people on the bench
 *
 * @return array<string, mixed>
 */
function pilotPage(array $SETTINGS, Language $lang, int $userId, bool $withNames): array
{
    $say = pilotSay($lang);
    $facts = pilotFacts($SETTINGS, $lang);
    $faders = pilotFaders($SETTINGS, $facts, $say);
    $decisions = pilotDecisions($SETTINGS, $facts, $faders, $say);
    if ($facts['attacker'] !== null && (int) ($SETTINGS['network_blacklist_enabled'] ?? 0) !== 1) {
        // Turning the list on can shut people out: this is settled on its page
        unset($decisions['ip']['do'], $decisions['ip']['chart']);
        $decisions['ip'] = ['page' => 'options', 'action' => $say('pilot_ip_open'), 'effect' => $say('pilot_ip_off'), 'from' => '', 'to' => ''] + $decisions['ip'];
    }

    $watch = pilotWatch();
    if ($watch !== null && $watch['until'] <= $facts['now']) {
        $decisions['watch'] = [
            'id' => 'watch', 'icon' => 'i-lucide-eye', 'tone' => 'primary', 'kind' => 'decide', 'title' => $say('pilot_watch_title'),
            'why' => $say('pilot_watch_why'), 'effect' => $say('pilot_watch_effect'), 'source' => $say('pilot_watch_source'),
            'action' => $say('pilot_watch_action'), 'from' => '', 'to' => '', 'minutes' => 2, 'bench' => $watch['chosen'],
        ];
    }

    $later = array_filter(pilotRemembered($userId, 'later'), static fn (mixed $until): bool => (int) $until > $facts['now']);
    $waiting = array_diff_key($decisions, $later);
    $details = pilotDetails($facts, $say);
    foreach ($waiting as $id => $decision) {
        $waiting[$id]['topic'] = pilotTopicOf((string) $id);
    }
    $waiting = array_replace(array_intersect_key(array_flip(PILOT_ORDER), $waiting), $waiting);

    $pages = pilotPages($lang);
    $titles = [];
    foreach ($pages as $group) {
        $titles += array_column($group['pages'], 'label', 'page');
    }
    $topics = [];
    foreach (PILOT_TOPICS as $id => $topic) {
        $topics[] = ['id' => $id, 'pages' => array_map(static fn (string $page): array => ['page' => $page, 'label' => $titles[$page] ?? $page], array_map('strval', $topic['pages']))];
    }

    // People are numbers for the browser, unless their names were asked for
    $numbers = array_flip(array_keys($facts['people']));
    $crowd = [];
    foreach ($facts['people'] as $person) {
        $crowd[] = [
            'roles' => $person['roles'], 'admin' => $person['admin'], 'mfa' => $person['mfa'], 'factor' => $person['factor'], 'away' => $person['away'],
            'api' => $person['api'], 'apiAllowed' => $person['apiAllowed'], 'prints' => $person['prints'],
        ] + ($withNames ? ['name' => $person['name']] : []);
    }
    $number = static fn (array $entry): array => ['person' => $numbers[$entry['person']]] + $entry;

    return [
        'now' => $facts['now'],
        'covered' => $facts['covered'],
        'start' => (string) (pilotRemembered($userId, 'start')['id'] ?? 'today'),
        'text' => pilotBriefing($facts, array_keys($waiting), array_keys($details), $say),
        'topics' => $topics,
        'gauges' => pilotGauges($SETTINGS, $facts, array_keys($waiting), $titles, $say),
        'decisions' => array_values($waiting),
        'later' => count(array_intersect_key($decisions, $later)),
        'details' => $details,
        'hours' => $facts['hours'],
        'items' => $facts['items'],
        'organs' => pilotOrgans($facts, $titles, $say),
        'directories' => pilotDirectoryStates($SETTINGS),
        'bench' => [
            'people' => $crowd,
            'roles' => $facts['roles'],
            'links' => array_map($number, $facts['links']),
            'shown' => array_map($number, $facts['shown']),
            'faders' => array_values(array_map(static fn (array $fader): array => array_merge($fader, [
                'steps' => array_map(static fn (array $step): array => array_diff_key($step, ['settings' => 1]), $fader['steps']),
            ]), $faders)),
            'watch' => $watch,
            'named' => $withNames,
        ],
        'journal' => pilotJournalEntries($lang),
    ];
}

/**
 * Observation in progress: rules whose effect is counted without being applied.
 *
 * @return array{at: int, until: int, chosen: array<string, string>}|null
 */
function pilotWatch(): ?array
{
    $watch = pilotRemembered(0, 'watch');

    return isset($watch['at'], $watch['until'], $watch['chosen']) && is_array($watch['chosen'])
        ? ['at' => (int) $watch['at'], 'until' => (int) $watch['until'], 'chosen' => array_map('strval', $watch['chosen'])]
        : null;
}
