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

if (isset($argv[2])) {
    $directory = $argv[2];
    $connectionId = (string) DB::queryFirstField('SELECT CONNECTION_ID()');
    file_put_contents($directory . DIRECTORY_SEPARATOR . 'worker-ready', $connectionId);
    discardPendingItemAttachment(4, 42, 99, $directory);
    exit;
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $GLOBALS['attachment_test_prefix'];
check(mkdir($directory, 0700), 'Could not create fixture directory');
$files = prefixTable('files');
$keys = prefixTable('sharekeys_files');
$logs = prefixTable('log_items');
$worker = null;
$pipes = [];
try {
    DB::query("CREATE TABLE $files (id INT PRIMARY KEY, id_item INT, file VARCHAR(50), confirmed INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $keys (object_id INT, user_id INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $logs (id_item INT, id_user INT, action VARCHAR(32), raison VARCHAR(100)) ENGINE=InnoDB");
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

    // A racing discard must recheck confirmed after the save transaction releases the row.
    DB::startTransaction();
    confirmPendingItemAttachments($pending, 42, [4]);
    $command = [PHP_BINARY];
    if (php_ini_loaded_file() !== false) {
        array_push($command, '-c', php_ini_loaded_file());
    }
    array_push($command, __FILE__, $GLOBALS['attachment_test_prefix'], $directory);
    $worker = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($worker), 'Could not start concurrent discard');
    $ready = $directory . DIRECTORY_SEPARATOR . 'worker-ready';
    $deadline = microtime(true) + 5;
    $waiting = false;
    do {
        usleep(10000);
        clearstatcache(true, $ready);
        if (is_file($ready)) {
            $waiting = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS lock_wait
                INNER JOIN information_schema.INNODB_TRX trx ON trx.trx_id = lock_wait.requesting_trx_id
                WHERE trx.trx_mysql_thread_id = %i',
                (int) file_get_contents($ready)
            ) > 0;
        }
    } while (!$waiting && microtime(true) < $deadline);
    check($waiting, 'Discard did not wait on the attachment row locked by confirmation');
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
} finally {
    if (DB::transactionDepth() > 0) {
        DB::rollback();
    }
    if (is_resource($worker)) {
        proc_terminate($worker);
        proc_close($worker);
    }
    foreach ([$files, $keys, $logs] as $table) {
        DB::query("DROP TABLE IF EXISTS $table");
    }
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($directory);
}
