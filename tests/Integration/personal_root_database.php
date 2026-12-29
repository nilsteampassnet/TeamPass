<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/**
 * A personal root folder is only found at the root of the tree, and the upgrade gives back the
 * personal items stored in a folder of another tree. The comparisons depend on the collation, so
 * this runs on MySQL or MariaDB, only against a database named teampass_test_* (see quality.yml).
 */

use TeampassClasses\NestedTree\NestedTree;

$root = dirname(__DIR__, 2);
$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/^teampass_test_[a-z0-9_]+$/', $database)) {
    fwrite(STDERR, "Set TEAMPASS_TEST_DB to a disposable teampass_test_* database.\n");
    exit(1);
}
define('TEAMPASS_FUNCTIONS_ONLY', true);
define('DB_HOST', getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1');
define('DB_PORT', (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306));
define('DB_USER', getenv('TEAMPASS_TEST_USER') ?: 'root');
define('DB_PASSWD', (string) getenv('TEAMPASS_TEST_PASSWORD'));
define('DB_PASSWD_CLEAR', DB_PASSWD);
define('DB_NAME', $database);
define('DB_ENCODING', 'utf8mb4');
define('DB_SSL', []);
define('DB_CONNECT_OPTIONS', []);
define('DB_PREFIX', 'personal_root_' . bin2hex(random_bytes(4)) . '_');
require $root . '/app/vendor/autoload.php';
require $root . '/app/config/include.php';
require $root . '/app/sources/main.functions.php';

DB::$host = DB_HOST;
DB::$port = DB_PORT;
DB::$user = DB_USER;
DB::$password = DB_PASSWD;
DB::$dbName = DB_NAME;
DB::$encoding = DB_ENCODING;

/** Fail explicitly even when PHP's assertions are disabled. */
function rootExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rootFolder(int $id, int $parentId, string $title, int $personal = 1): void
{
    DB::insert(prefixTable('nested_tree'), [
        'id' => $id, 'parent_id' => $parentId, 'title' => $title, 'personal_folder' => $personal, 'categories' => '',
    ]);
}

/** @param list<int> $holders Users holding a key on the item */
function rootItem(int $id, int $folderId, int $creatorId, array $holders): void
{
    DB::insert(prefixTable('items'), [
        'id' => $id, 'label' => 'Item ' . $id, 'description' => '', 'pw' => 'x', 'id_tree' => $folderId, 'perso' => 1,
    ]);
    DB::insert(prefixTable('log_items'), [
        'id_item' => $id, 'date' => (string) time(), 'id_user' => $creatorId, 'action' => 'at_creation',
    ]);
    foreach ($holders as $userId) {
        DB::insert(prefixTable('sharekeys_items'), ['object_id' => $id, 'user_id' => $userId, 'share_key' => 'key']);
    }
}

/** @return array{allowedFolders: array, personalFolders: array, noAccessPersonalFolders: array} */
function rootAccess(int $userId, NestedTree $tree): array
{
    $access = identUserGetPFList(1, [], $userId, [], [], [], [], [], 1, $tree);

    return array_map(static function (array $ids): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }, $access);
}

// loadClasses() requires the settings file, absent from a checkout. The constants above win over
// those of a local installation.
$settingsFile = $root . '/app/config/settings.php';
$ownSettings = file_exists($settingsFile) === false;
if ($ownSettings) {
    file_put_contents($settingsFile, "<?php\n");
}
$tables = ['nested_tree', 'items', 'log_items', 'sharekeys_items', 'cache', 'cache_tree', 'tags', 'items_revisions', 'users'];
try {
    // The tables of a new installation
    $installer = (string) file_get_contents($root . '/public/install/install-steps/run.step5.php');
    foreach ($tables as $table) {
        rootExpect(
            preg_match('/CREATE TABLE IF NOT EXISTS `?[\'"] \. \$this->inputData\[\'tablePrefix\'\] \. [\'"]' . $table . '`? ?(\(.*?);?[\'"]\s*\);/s', $installer, $match) === 1,
            'No definition of table ' . $table
        );
        DB::query('CREATE TABLE ' . prefixTable($table) . ' ' . str_replace('%', '%%', $match[1]));
    }
    DB::query("SET SESSION sql_mode = ''");
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

    // Every way a folder of the tree of user 10 could be taken for the root of user 11, 12 or 13
    rootFolder(1, 0, '10');
    rootFolder(2, 1, '11');
    rootFolder(3, 1, '12abc');
    rootFolder(4, 1, "\u{FF11}3");
    rootFolder(5, 1, "1\u{200B}3");
    rootFolder(6, 2, 'Sub-folder');
    rootFolder(11, 0, '11');
    rootFolder(12, 0, '12');
    rootFolder(13, 0, '13');
    rootFolder(20, 0, '14', 0);
    rootFolder(21, 0, "1\u{200B}5");
    $tree->rebuild();
    foreach ([10 => 1, 11 => 11, 12 => 12, 13 => 13, 14 => 0, 15 => 0, 0 => 0] as $userId => $folderId) {
        rootExpect(personalRootFolderId($userId) === $folderId, 'Wrong personal root of user ' . $userId);
    }
    $access = rootAccess(11, $tree);
    rootExpect($access['personalFolders'] === [11], 'User 11 was given a folder of another tree');
    rootExpect(array_diff([1, 2, 3, 4, 5, 6, 12, 13], $access['noAccessPersonalFolders']) === [], 'A foreign personal folder is not refused');
    rootExpect(rootAccess(10, $tree)['personalFolders'] === [1, 2, 3, 4, 5, 6], 'User 10 lost folders of its own tree');

    // Whole folder: only items of user 11, one of them in a sub-folder
    rootItem(101, 2, 11, [11, TP_USER_ID]);
    rootItem(102, 6, 11, [11, TP_USER_ID]);
    // Mixed folder: the item of user 12 leaves, the one of user 10 stays
    rootItem(103, 3, 12, [12, TP_USER_ID]);
    rootItem(104, 3, 10, [10, TP_USER_ID]);
    // Created by user 13 but readable by the owner of the tree (moved there): not touched
    rootItem(105, 4, 13, [13, 10, TP_USER_ID]);
    // Created by user 13 who holds no key any more: not touched
    rootItem(106, 5, 13, [TP_USER_ID]);
    // Same situation outside a folder titled after the creator: not touched
    rootFolder(7, 1, 'Ordinary');
    rootItem(107, 7, 11, [11, TP_USER_ID]);
    // User 16 never had a personal root
    rootFolder(8, 1, '16');
    rootItem(108, 8, 16, [16, TP_USER_ID]);
    $tree->rebuild();

    $restored = restoreMisplacedPersonalItems();
    $owners = personalFolderOwnersMap();
    $place = static fn (int $itemId): int => (int) DB::queryFirstField('SELECT id_tree FROM ' . prefixTable('items') . ' WHERE id = %i', $itemId);
    foreach ([101 => 11, 102 => 11, 103 => 12, 104 => 10, 105 => 10, 106 => 10, 107 => 10, 108 => 16] as $itemId => $ownerId) {
        rootExpect(($owners[$place($itemId)] ?? 0) === $ownerId, 'Item ' . $itemId . ' is not in the tree of user ' . $ownerId);
    }
    rootExpect($place(101) === 2 && $place(102) === 6, 'The sub-folders were not kept');
    rootExpect(rootAccess(10, $tree)['personalFolders'] === [1, 3, 4, 5, 7], 'User 10 still reaches the restored folders');
    rootExpect(rootAccess(11, $tree)['personalFolders'] === [2, 6, 11], 'User 11 does not reach the restored folder');
    rootExpect(count($restored) === 3, 'Unexpected number of restored folders');
    rootExpect((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('sharekeys_items')) === 16, 'A sharekey was changed');
    rootExpect((int) DB::queryFirstField('SELECT previous_folder_id FROM ' . prefixTable('items_revisions') . ' WHERE item_id = 103') === 3, 'The move has no revision');
    rootExpect(restoreMisplacedPersonalItems() === [], 'A replay found something left to do');

    // The title check must refuse what the database takes for a number
    $bypass = [];
    for ($code = 1; $code < 0x20000; $code++) {
        if ($code >= 0xD800 && $code <= 0xDFFF) {
            continue;
        }
        $title = '1' . mb_chr($code, 'UTF-8') . '2';
        if (folderTitleIsNumeric($title) === false) {
            $bypass[] = "('" . addslashes($title) . "')";
        }
    }
    DB::query('CREATE TABLE ' . prefixTable('titles') . ' (title VARCHAR(20)) DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci');
    foreach (array_chunk($bypass, 5000) as $chunk) {
        DB::query('INSERT INTO ' . prefixTable('titles') . ' VALUES ' . str_replace('%', '%%', implode(',', $chunk)));
    }
    rootExpect((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('titles') . ' WHERE title = %s', '12') === 0, 'An accepted title equals a number');
    echo "Personal root folders passed.\n";
} finally {
    if ($ownSettings) {
        unlink($settingsFile);
    }
    foreach (array_merge($tables, ['titles']) as $table) {
        DB::query('DROP TABLE IF EXISTS ' . prefixTable($table));
    }
}
