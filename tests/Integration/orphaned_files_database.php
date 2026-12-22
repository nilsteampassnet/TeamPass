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

define('FIXTURE_PREFIX', 'history_' . bin2hex(random_bytes(6)) . '_');
require_once __DIR__ . '/../../app/config/include.php';
require_once __DIR__ . '/../../app/sources/orphaned_files.php';

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . FIXTURE_PREFIX;
$uploads = $root . '/upload';
$avatars = $root . '/avatars';
$pending = $uploads . '/.api-item-attachments';
check(mkdir($pending, 0700, true) && mkdir($avatars, 0700), 'Could not create fixture directories');
$files = prefixTable('files');
$keys = prefixTable('sharekeys_files');
$items = prefixTable('items');
$users = prefixTable('users');
$old = time() - 8 * 86400;
try {
    DB::query("CREATE TABLE $items (id INT PRIMARY KEY, inactif INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $files (id INT PRIMARY KEY, id_item INT, confirmed INT, file VARCHAR(120)) ENGINE=InnoDB");
    DB::query("CREATE TABLE $keys (object_id INT) ENGINE=InnoDB");
    DB::query("CREATE TABLE $users (id INT PRIMARY KEY, deleted_at INT, avatar VARCHAR(80), avatar_thumb VARCHAR(80)) ENGINE=InnoDB");

    $active = str_repeat('a', 32);
    $recycled = 'api-2-0123456789abcdef';
    $draft = str_repeat('b', 32);
    $orphan = uniqid('', true);
    $recent = str_repeat('c', 32);
    $unlinked = str_repeat('d', 32);
    $publishing = 'api-7-0123456789abcdef';
    $link = str_repeat('e', 32);
    $current = str_repeat('1', 32);
    $retired = str_repeat('2', 32);
    $path = static fn (string $token): string => $uploads . '/' . TP_FILE_PREFIX . $token;

    DB::insert($items, ['id' => 1, 'inactif' => 0]);
    DB::insert($items, ['id' => 2, 'inactif' => 1]);
    DB::insert($users, ['id' => 1, 'deleted_at' => 1, 'avatar' => "$current.jpg", 'avatar_thumb' => $current . '_thumb.jpg']);
    foreach ([$active, $recycled, $draft, $orphan, $recent, $unlinked, $publishing] as $token) {
        file_put_contents($path($token), 'data');
        touch($path($token), $token === $recent ? time() : $old);
    }
    foreach (["$current.jpg", $current . '_thumb.jpg', "$retired.png", $retired . '_thumb.png', 'custom.png'] as $name) {
        file_put_contents($avatars . '/' . $name, 'data');
        touch($avatars . '/' . $name, $old);
    }
    touch($pending . '/' . $publishing . '.pending');
    touch($uploads . '/.htaccess', $old);
    if (DIRECTORY_SEPARATOR === '/') {
        check(symlink($path($active), $path($link)), 'Cannot create link fixture');
    }

    foreach ([
        [1, 1, 1, $active],
        [2, 2, 1, rtrim(base64_encode($recycled), '=')],
        [3, 73, 0, base64_encode($draft)],
        [4, 74, 1, base64_encode($orphan)],
        [5, 75, 1, $recent],
        [6, 76, 1, base64_encode($active)],
        [7, 77, 1, $publishing],
        [8, 78, 1, str_repeat('0', 32)],
    ] as [$id, $item, $confirmed, $reference]) {
        DB::insert($files, ['id' => $id, 'id_item' => $item, 'confirmed' => $confirmed, 'file' => $reference]);
        DB::insert($keys, ['object_id' => $id]);
    }

    $expected = ['attachment_rows' => 2, 'attachments' => 2, 'avatars' => 2, 'bytes' => 16, 'errors' => 0];
    $report = cleanupOrphanedFiles($uploads, $avatars, false);
    check($report === $expected, 'Unexpected inventory: ' . json_encode($report));
    check(is_file($path($orphan)) && is_file($path($unlinked)) && is_file("$avatars/$retired.png")
        && (int) DB::queryFirstField("SELECT COUNT(*) FROM $files") === 8, 'Report changed storage');

    $other = new MeekroDB();
    $lock = tpBackupDatabaseLockName();
    check((int) $other->queryFirstField('SELECT GET_LOCK(%s, 0)', $lock) === 1, 'Could not simulate backup');
    try {
        cleanupOrphanedFiles($uploads, $avatars, true);
        throw new RuntimeException('Cleanup ignored the backup lock');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'Storage maintenance is busy', 'Unexpected lock error');
    } finally {
        $other->queryFirstField('SELECT RELEASE_LOCK(%s)', $lock);
    }

    // Failure after the key deletion must leave both the file and its key available for a retry.
    $trigger = prefixTable('fail_delete');
    DB::query("CREATE TRIGGER $trigger BEFORE DELETE ON $files FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated failure'");
    try {
        cleanupOrphanedFiles($uploads, $avatars, true);
        throw new RuntimeException('Cleanup ignored a failed delete');
    } catch (MeekroDBException $error) {
        check(str_contains($error->getMessage(), 'simulated failure'), 'Unexpected database error');
    } finally {
        DB::query("DROP TRIGGER $trigger");
    }
    check((int) DB::queryFirstField("SELECT COUNT(*) FROM $keys") === 8
        && (int) DB::queryFirstField("SELECT COUNT(*) FROM $files") === 8
        && is_file($path($orphan)) && is_file($path($unlinked)), 'Cleanup broke rollback');
    check((int) $other->queryFirstField('SELECT IS_FREE_LOCK(%s)', $lock) === 1, 'Cleanup retained the lock');

    // A restore between inventory and removal must win.
    $row = DB::queryFirstRow("SELECT * FROM $files WHERE id = 4");
    DB::insert($items, ['id' => 74, 'inactif' => 1]);
    check(!orphanedFileDetachRow($row), 'A restored item lost its row');
    DB::delete($items, 'id = %i', 74);
    check(cleanupOrphanedFiles($uploads, $avatars, true) === $expected, 'Cleanup did not match the inventory');
    foreach ([$active, $recycled, $recent, $publishing, $draft] as $token) {
        check(is_file($path($token)), 'A protected file disappeared');
    }
    check(!is_file($path($orphan)) && !is_file($path($unlinked)) && !is_file("$avatars/$retired.png")
        && !is_file($avatars . '/' . $retired . '_thumb.png'), 'An orphan survived');
    check(is_file("$avatars/$current.jpg") && is_file($avatars . '/' . $current . '_thumb.jpg')
        && is_file("$avatars/custom.png") && is_file("$uploads/.htaccess")
        && (DIRECTORY_SEPARATOR !== '/' || is_link($path($link))), 'Cleanup touched unrelated storage');
    foreach ([$files => 'id', $keys => 'object_id'] as $table => $column) {
        check(array_map('intval', DB::queryFirstColumn("SELECT $column FROM $table ORDER BY $column")) === [1, 2, 3, 5, 7, 8],
            'Unexpected metadata or key removal');
    }
    check(array_sum(cleanupOrphanedFiles($uploads, $avatars, true)) === 0, 'A retry changed storage');
    echo "OK: orphan inventory, guarded cleanup, restoration, backup lock and retry\n";
} finally {
    foreach ([$files, $keys, $items, $users] as $table) {
        DB::query("DROP TABLE IF EXISTS $table");
    }
    foreach ([$pending, $uploads, $avatars, $root] as $directory) {
        foreach (new FilesystemIterator($directory) as $entry) {
            if ($entry->isFile() || $entry->isLink()) {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
