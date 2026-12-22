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
 * ---
 * @file      item_pending_attachments_database.php
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/../../app/vendor/autoload.php';
require_once __DIR__ . '/../../app/config/include.php';
require_once __DIR__ . '/../../app/sources/attachment_pending_logic.php';
require_once __DIR__ . '/../../app/sources/attachment_pending_storage.php';
require_once __DIR__ . '/../../app/sources/attachment_purge.php';

$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database)) {
    throw new RuntimeException('Use a disposable teampass_test_* database.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
$GLOBALS['attachment_test_prefix'] = $argv[1] ?? ('pending_' . bin2hex(random_bytes(5)) . '_');
if (!preg_match('/\Apending_[a-f0-9]{10}_\z/', $GLOBALS['attachment_test_prefix'])) {
    throw new RuntimeException('Invalid fixture prefix.');
}

/** Prefix the fixture tables to isolate this run. */
function prefixTable(string $name): string
{
    return $GLOBALS['attachment_test_prefix'] . $name;
}

/** Fail the integration run with the case that regressed. */
function check(bool $condition, string $failure): void
{
    if (!$condition) {
        throw new RuntimeException($failure);
    }
}

/** Record a removal and revision on the same connection as the attachment transaction. */
function logItems(
    array $settings,
    int $itemId,
    string $label,
    int $userId,
    string $action,
    string $login,
    string $reason,
    bool $emitSyslog,
    bool $failOnDatabaseError
): void {
    check(DB::transactionDepth() > 0 && !$emitSyslog && $failOnDatabaseError, 'Attachment audit must be transactional');
    if ($label === ($GLOBALS['attachment_test_fail_audit'] ?? null)) {
        throw new RuntimeException('fixture audit failure');
    }
    DB::insert(prefixTable('log_items'), [
        'id_item' => $itemId, 'id_user' => $userId, 'action' => $action, 'raison' => $reason,
    ]);
    bumpItemRevision($itemId, 'updated', $userId);
}

/** Update the fixture item's revision as part of the current transaction. */
function bumpItemRevision(int $itemId, string $action, int $userId): int
{
    DB::query('UPDATE ' . prefixTable('items') . ' SET revision = revision + 1 WHERE id = %i', $itemId);
    return (int) DB::queryFirstField('SELECT revision FROM ' . prefixTable('items') . ' WHERE id = %i', $itemId);
}

/** Verify the external event is emitted only after its database transaction commits. */
function emitItemSyslog(array $settings, int $itemId, string $label, string $action, string $login, string $reason): void
{
    check(DB::transactionDepth() === 0, 'Attachment audit emitted before commit');
    $GLOBALS['attachment_test_emitted'][] = $reason;
}

/** Find the lock-wait view available on the test database, with a connection ID filter. */
function attachmentLockWaitQuery(MeekroDB $observer): ?string
{
    $queries = [
        'SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS lock_wait
         INNER JOIN information_schema.INNODB_TRX trx ON trx.trx_id = lock_wait.requesting_trx_id
         WHERE trx.trx_mysql_thread_id = %i',
        'SELECT COUNT(*) FROM performance_schema.data_lock_waits lock_wait
         INNER JOIN performance_schema.threads thread ON thread.THREAD_ID = lock_wait.REQUESTING_THREAD_ID
         WHERE @@performance_schema = 1 AND thread.PROCESSLIST_ID = %i',
    ];
    foreach ($queries as $index => $query) {
        if ($index === 1 && (int) $observer->queryFirstField('SELECT @@performance_schema') !== 1) {
            break;
        }
        try {
            $observer->queryFirstField($query, 0);
            return $query;
        } catch (MeekroDBException $e) {
            // The installed engine or the fixture account may not expose this view.
        }
    }
    return null;
}

if (isset($argv[2])) {
    $directory = $argv[2];
    $connectionId = (string) DB::queryFirstField('SELECT CONNECTION_ID()');
    file_put_contents($directory . DIRECTORY_SEPARATOR . 'worker-ready', $connectionId);
    discardPendingItemAttachment(4, 42, null, $directory, time() - 86400);
    exit;
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $GLOBALS['attachment_test_prefix'];
check(mkdir($directory, 0700), 'Could not create fixture directory');
$files = prefixTable('files');
$keys = prefixTable('sharekeys_files');
$logs = prefixTable('log_items');
$items = prefixTable('items');
$worker = null;
$pipes = [];
try {
    DB::query("CREATE TABLE $items (id INT PRIMARY KEY, revision INT NOT NULL DEFAULT 0, id_tree INT, perso INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $files (id INT PRIMARY KEY, id_item INT, name VARCHAR(100), file VARCHAR(50), confirmed INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $keys (object_id INT, user_id INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $logs (id_item INT, id_user INT, date INT, action VARCHAR(32), raison VARCHAR(100)) ENGINE=InnoDB");
    $paths = [];
    foreach ([1 => 42, 2 => 42, 3 => 42, 4 => 42, 5 => 777] as $fileId => $targetId) {
        $storedName = uniqid('', true);
        $paths[$fileId] = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $storedName;
        file_put_contents($paths[$fileId], 'synthetic ciphertext');
        DB::insert($files, ['id' => $fileId, 'id_item' => $targetId, 'file' => base64_encode($storedName), 'confirmed' => 0]);
        DB::insert($keys, ['object_id' => $fileId, 'user_id' => 99]);
        DB::insert($logs, ['id_item' => $targetId, 'id_user' => 99, 'action' => 'at_modification', 'raison' => 'at_add_file : test.txt:' . $fileId]);
    }

    $pending = [1 => 42, 2 => 42, 4 => 42, 5 => 777];
    foreach (attachmentPendingFileIds($pending, 42, [1, 3, 5]) as $fileId) {
        discardPendingItemAttachment($fileId, 42, 99, $directory);
    }
    // Replaying the same removal after its response was lost must succeed.
    discardPendingItemAttachment(1, 42, 99, $directory);
    check(!file_exists($paths[1]) && is_file($paths[2]) && is_file($paths[3]) && is_file($paths[5]), 'Removal touched a sibling or another target');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $files") === 4, 'File metadata was not removed');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $keys WHERE object_id = 1") === 0, 'Sharekeys were retained');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $logs WHERE raison = %s", 'at_add_file : test.txt:1') === 0, 'Draft history was retained');

    $confirmation = confirmPendingItemAttachments($pending, 42, [1, 2, 3, 5]);
    $pending = $confirmation['pending'];
    check($confirmation['confirmed'], 'Confirmation did not report the newly published file');
    check($pending === [4 => 42, 5 => 777], 'Confirmation forgot uploads from another form');
    check(array_map('intval', DB::queryFirstColumn("SELECT id FROM $files WHERE confirmed = 1 ORDER BY id")) === [2], 'Confirmation published an unselected file');

    try {
        discardPendingItemAttachment(5, 777, 99, $directory . DIRECTORY_SEPARATOR . 'missing');
        throw new LogicException('Removal accepted a missing storage directory');
    } catch (RuntimeException $error) {
        check(is_file($paths[5]) && (int) DB::queryFirstField("SELECT COUNT(*) FROM $keys WHERE object_id = 5") === 1,
            'Storage failure lost a retryable draft');
    }
    discardPendingItemAttachment(5, 777, 99, $directory);
    check(!file_exists($paths[5]), 'Discarding an attachment from a new item failed');

    $old = time() - 90000;
    touch($paths[4], $old);
    DB::update($logs, ['date' => $old], 'raison = %s', 'at_add_file : test.txt:4');

    // A racing maintenance discard must recheck confirmed after the save releases the row.
    $observer = new MeekroDB();
    $lockWaitQuery = attachmentLockWaitQuery($observer);
    DB::startTransaction();
    confirmPendingItemAttachments($pending, 42, [4]);
    check(DB::affectedRows() === 1, 'Confirmation did not take the fixture row lock');
    $command = [PHP_BINARY];
    if (php_ini_loaded_file() !== false) {
        array_push($command, '-c', php_ini_loaded_file());
    }
    array_push($command, __FILE__, $GLOBALS['attachment_test_prefix'], $directory);
    $worker = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($worker), 'Could not start concurrent discard');
    $ready = $directory . DIRECTORY_SEPARATOR . 'worker-ready';
    $deadline = microtime(true) + 10;
    $waiting = false;
    do {
        usleep(100000);
        clearstatcache(true, $ready);
        if (is_file($ready)) {
            if ($lockWaitQuery === null) {
                echo "SKIP: the database does not expose a lock-wait view to the fixture account\n";
                break;
            }
            $waiting = (int) $observer->queryFirstField($lockWaitQuery, (int) file_get_contents($ready)) > 0;
        }
    } while (!$waiting && microtime(true) < $deadline);
    if (!is_file($ready) || (!$waiting && $lockWaitQuery !== null)) {
        stream_set_blocking($pipes[2], false);
        $workerError = stream_get_contents($pipes[2]);
        check(is_file($ready), 'Concurrent discard did not connect: ' . $workerError);
        check($waiting, 'Concurrent discard did not wait for confirmation: ' . $workerError);
    }
    DB::commit();
    $errors = stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    check(proc_close($worker) === 0, 'Concurrent discard failed: ' . $errors);
    $worker = null;
    check(is_file($paths[4]) && (int) DB::queryFirstField("SELECT confirmed FROM $files WHERE id = 4") === 1,
        'Concurrent discard removed a confirmed attachment');
    echo "OK: pending attachment removal, retry, confirmation and row locking\n";

    foreach ([42, 43] as $itemId) {
        DB::insert($items, ['id' => $itemId]);
    }
    foreach ([[6, 42, true], [7, 42, true], [8, 43, true], [9, 42, false], [10, 42, false]] as [$fileId, $itemId, $confirmed]) {
        $storedName = 'face' . dechex($fileId);
        $paths[$fileId] = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $storedName;
        file_put_contents($paths[$fileId], 'synthetic ciphertext');
        DB::insert($files, [
            'id' => $fileId, 'id_item' => $itemId, 'name' => "$fileId.pdf",
            'file' => $fileId === 7 ? $storedName : base64_encode($storedName), 'confirmed' => (int) $confirmed,
        ]);
        DB::insert($keys, ['object_id' => $fileId, 'user_id' => 99]);
    }
    $settings = ['path_to_upload_folder' => $directory];
    $pending = [9 => 42, 10 => 42];
    $removeIds = [6, 7, 8, 10];
    $GLOBALS['attachment_test_fail_audit'] = '7.pdf';
    try {
        saveItemAttachments($settings, 42, 99, 'fixture', $pending, [9], $removeIds);
        throw new LogicException('A failed audit still committed the removal');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'fixture audit failure', 'Unexpected attachment save failure');
    }
    check(is_file($paths[6]) && is_file($paths[7]), 'A rolled-back removal lost its files');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $keys WHERE object_id IN (6, 7)") === 2, 'A rolled-back removal lost keys');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $logs WHERE raison LIKE 'at_del_file%'") === 0, 'A rolled-back removal kept audit rows');
    check((int) DB::queryFirstField("SELECT revision FROM $items WHERE id = 42") === 0, 'A rolled-back removal changed the item revision');
    check((int) DB::queryFirstField("SELECT confirmed FROM $files WHERE id = 9") === 0, 'A rolled-back save published an upload');
    check(empty($GLOBALS['attachment_test_emitted']), 'A rolled-back removal was emitted externally');

    unset($GLOBALS['attachment_test_fail_audit']);
    $changes = saveItemAttachments($settings, 42, 99, 'fixture', $pending, [9], $removeIds);
    check($changes === ['pending' => [10 => 42], 'removed' => 2], 'Save did not apply exactly the selected attachment changes');
    check(!file_exists($paths[6]) && !file_exists($paths[7]) && is_file($paths[8]) && is_file($paths[10]),
        'Save touched files outside the confirmed selection');
    check((int) DB::queryFirstField("SELECT confirmed FROM $files WHERE id = 9") === 1, 'Save did not confirm the companion upload');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $keys WHERE object_id IN (6, 7)") === 0, 'Removed attachments retained sharekeys');
    check((int) DB::queryFirstField("SELECT revision FROM $items WHERE id = 42") > 0, 'Committed removal did not change the item revision');
    check(($GLOBALS['attachment_test_emitted'] ?? []) === ['at_del_file : 6.pdf', 'at_del_file : 7.pdf'], 'Committed removal emitted the wrong history');
    $replay = saveItemAttachments($settings, 42, 99, 'fixture', $changes['pending'], [], $removeIds);
    check($replay['removed'] === 0 && count($GLOBALS['attachment_test_emitted']) === 2, 'Replayed removal generated duplicate history');
    // Both storage formats can refer to the same bytes, even from a different item.
    deleteRemovedItemAttachmentFile('face8', $directory);
    deleteRemovedItemAttachmentFile('facea', $directory);
    check(is_file($paths[8]) && is_file($paths[10]), 'Cleanup removed referenced bytes');
    echo "OK: saved removals, same-item scope, audit rollback, retry and companion upload\n";

    foreach ([[11, 42, $old], [12, 777, null], [13, 42, time()]] as [$fileId, $itemId, $loggedAt]) {
        $storedName = dechex($fileId);
        $paths[$fileId] = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $storedName;
        file_put_contents($paths[$fileId], 'synthetic ciphertext');
        touch($paths[$fileId], $old);
        DB::insert($files, ['id' => $fileId, 'id_item' => $itemId, 'file' => base64_encode($storedName), 'confirmed' => 0]);
        DB::insert($keys, ['object_id' => $fileId, 'user_id' => 99]);
        if ($loggedAt !== null) {
            DB::insert($logs, [
                'id_item' => $itemId, 'id_user' => 99, 'date' => $loggedAt,
                'action' => 'at_modification', 'raison' => 'at_add_file : test.txt:' . $fileId,
            ]);
        }
    }
    // Keep an unrelated history entry even when its reason ends with the same file ID.
    DB::insert($logs, [
        'id_item' => 43, 'id_user' => 99, 'date' => $old,
        'action' => 'at_modification', 'raison' => 'at_add_file : test.txt:11',
    ]);
    purgeAbandonedItemAttachments($directory, time() - 86400);
    check(!is_file($paths[11]) && !is_file($paths[12]), 'Maintenance kept an abandoned upload');
    check(is_file($paths[4]) && is_file($paths[13]), 'Maintenance removed a confirmed or active upload');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $files WHERE id IN (11, 12)") === 0, 'Maintenance kept stale files');
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $keys WHERE object_id IN (11, 12)") === 0, 'Maintenance kept stale sharekeys');
    check(array_map('intval', DB::queryFirstColumn("SELECT id_item FROM $logs WHERE raison = %s", 'at_add_file : test.txt:11')) === [43],
        'Maintenance did not scope removal of the upload history to its item');
    echo "OK: abandoned existing and new item uploads expire without touching recent or confirmed files\n";

    DB::insert($items, ['id' => 80, 'id_tree' => 70, 'perso' => 1]);
    DB::insert($items, ['id' => 81, 'id_tree' => 70, 'perso' => 0]);
    $shared = 'api-82-0123456789abcdef';
    foreach ([80 => 'deadbeef.12', 81 => 'deadbeef.13', 82 => $shared, 83 => $shared] as $id => $token) {
        $paths[$id] = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $token;
        file_put_contents($paths[$id], 'synthetic ciphertext');
        DB::insert($files, [
            'id' => $id, 'id_item' => $id === 83 ? 81 : 80,
            'file' => $id === 83 ? $token : base64_encode($token), 'confirmed' => (int) ($id !== 81),
        ]);
        DB::insert($keys, ['object_id' => $id, 'user_id' => 99]);
    }

    DB::startTransaction();
    $tokens = purgePersonalFolderItems(70, 0);
    check(count($tokens) === 3 && is_file($paths[80]) && is_file($paths[81]), 'Files removed before commit');
    DB::rollback();
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $files WHERE id_item = 80") === 3
        && (int) DB::queryFirstField("SELECT COUNT(*) FROM $keys WHERE object_id >= 80") === 4,
        'Rollback lost attachment records');

    DB::startTransaction();
    $tokens = purgePersonalFolderItems(70, 0);
    DB::commit();
    cleanupPurgedItemAttachments($tokens, $directory);
    check(!file_exists($paths[80]) && !file_exists($paths[81]) && is_file($paths[83]),
        'Personal purge missed a draft or removed a shared file');
    check(array_map('intval', DB::queryFirstColumn("SELECT id FROM $items WHERE id >= 80")) === [81]
        && array_map('intval', DB::queryFirstColumn("SELECT object_id FROM $keys WHERE object_id >= 80")) === [83],
        'Personal purge changed the wrong item or keys');

    DB::startTransaction();
    DB::queryFirstField("SELECT id FROM $items WHERE id = 81 FOR UPDATE");
    $tokens = purgeItemAttachmentRows(81);
    DB::commit();
    cleanupPurgedItemAttachments($tokens, $directory);
    check(!file_exists($paths[83]), 'The last reference did not release storage');
    echo "OK: permanent attachment purge, rollback, drafts and last reference\n";
} finally {
    if (DB::transactionDepth() > 0) {
        DB::rollback();
    }
    if (is_resource($worker)) {
        proc_terminate($worker);
        proc_close($worker);
    }
    foreach ([$files, $keys, $logs, $items] as $table) {
        DB::query("DROP TABLE IF EXISTS $table");
    }
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($directory);
}
