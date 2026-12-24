<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * This file is part of TeamPass, distributed under the GNU General Public
 * License version 3. See https://www.gnu.org/licenses/gpl-3.0.html.
 *
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

require_once __DIR__ . '/../../app/vendor/autoload.php';

$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database)) {
    throw new RuntimeException('Use a disposable teampass_test_* database.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;

/** Keep all statements within this test's private tables. */
function prefixTable(string $name): string
{
    return FIXTURE_PREFIX . $name;
}

/** Fail on the first invalid state. */
function check(bool $valid, string $reason): void
{
    if (!$valid) {
        throw new RuntimeException($reason);
    }
}

$prefix = $argv[1] ?? ('avatar_' . bin2hex(random_bytes(6)) . '_');
check(preg_match('/\Aavatar_[a-f0-9]{12}_\z/', $prefix) === 1, 'Invalid fixture prefix');
define('FIXTURE_PREFIX', $prefix);
define('TEAMPASS_ROOT', sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix);
require_once __DIR__ . '/../../app/sources/avatar_storage.php';

$directory = TEAMPASS_ROOT . '/public/assets/avatars';
$table = prefixTable('users');
if (isset($argv[2])) {
    check(in_array($argv[2], ['first', 'second'], true), 'Invalid worker');
    replaceUserAvatar(1, $argv[2] . '.png', $argv[2] . '_thumb.png');
    exit;
}

check(mkdir($directory, 0700, true), 'Cannot create avatar directory');
$workers = [];
try {
    DB::query("CREATE TABLE $table (id INT PRIMARY KEY, deleted_at INT NULL,
        avatar VARCHAR(80), avatar_thumb VARCHAR(80)) ENGINE=InnoDB");
    DB::insert($table, ['id' => 1, 'avatar' => 'before.jpg', 'avatar_thumb' => 'before_thumb.jpg']);
    DB::insert($table, ['id' => 2, 'avatar' => 'before.jpg', 'deleted_at' => 1]);
    foreach (['before.jpg', 'before_thumb.jpg', 'first.png', 'first_thumb.png', 'second.png', 'second_thumb.png'] as $name) {
        file_put_contents($directory . '/' . $name, 'fixture');
    }

    // Both replacers must be waiting on the same row before either can finish.
    DB::startTransaction();
    DB::queryFirstField("SELECT id FROM $table WHERE id = 1 FOR UPDATE");
    foreach (['first', 'second'] as $worker) {
        $command = [PHP_BINARY, __FILE__, $prefix, $worker];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        check(is_resource($process), 'Cannot start avatar worker');
        $workers[] = [$process, $pipes];
    }
    $observer = new MeekroDB();
    $deadline = microtime(true) + 10;
    do {
        usleep(50000);
        $waiting = (int) $observer->queryFirstField(
            'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO LIKE %s',
            "SELECT avatar, avatar_thumb FROM $table%FOR UPDATE"
        );
    } while ($waiting < 2 && microtime(true) < $deadline);
    check($waiting === 2, 'Both writers must lock before reading the previous avatar');
    DB::commit();
    foreach ($workers as [$process, $pipes]) {
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0, 'Avatar worker failed: ' . $errors);
    }
    $workers = [];

    $current = DB::queryFirstRow("SELECT avatar, avatar_thumb FROM $table WHERE id = 1");
    $kept = array_map('basename', glob($directory . '/*'));
    $expected = ['before.jpg', $current['avatar'], $current['avatar_thumb']];
    sort($expected);
    check($kept === $expected, 'A stale pair survived or a referenced file disappeared');

    file_put_contents($directory . '/failed.jpg', 'fixture');
    file_put_contents($directory . '/failed_thumb.jpg', 'fixture');
    DB::query("CREATE TRIGGER " . prefixTable('fail') . " BEFORE UPDATE ON $table
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'");
    try {
        replaceUserAvatar(1, 'failed.jpg', 'failed_thumb.jpg');
        throw new RuntimeException('Expected an update failure');
    } catch (MeekroDBException $e) {
        check(str_contains($e->getMessage(), 'fixture rollback'), 'Unexpected update failure');
    }
    DB::query('DROP TRIGGER ' . prefixTable('fail'));
    check($kept === array_map('basename', glob($directory . '/*')), 'Rollback left the wrong files');
    replaceUserAvatar(1);
    check(glob($directory . '/*') === [$directory . '/before.jpg'], 'Explicit removal affected another account');

    DB::startTransaction();
    $removed = deleteAccountCollectAvatars(2);
    DB::rollback();
    check(is_file($directory . '/before.jpg'), 'Account rollback removed the image');
    DB::startTransaction();
    $removed = deleteAccountCollectAvatars(2);
    DB::commit();
    cleanupUserAvatars($removed);
    check(glob($directory . '/*') === [], 'Account purge retained its image');
    echo "OK: concurrent profile changes, shared image, rollback, removal and account purge\n";
} finally {
    if (DB::transactionDepth() > 0) {
        DB::rollback();
    }
    foreach ($workers as [$process, $pipes]) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    DB::query("DROP TABLE IF EXISTS $table");
    foreach (glob($directory . '/*') ?: [] as $path) {
        unlink($path);
    }
    rmdir($directory);
    rmdir(dirname($directory));
    rmdir(dirname($directory, 2));
    rmdir(TEAMPASS_ROOT);
}
