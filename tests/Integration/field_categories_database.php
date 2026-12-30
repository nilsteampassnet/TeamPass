<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 *
 * This file is part of TeamPass, distributed under the GNU General Public
 * License, version 3. See https://www.gnu.org/licenses/gpl-3.0.html.
 *
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

$root = dirname(__DIR__, 2);
$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database) || is_file($root . '/app/config/settings.php')) {
    throw new RuntimeException('Use a clean checkout and a disposable teampass_test_* database.');
}

require $root . '/app/vendor/autoload.php';
define('TEAMPASS_FUNCTIONS_ONLY', true);
define('DB_PREFIX', 'fields_' . bin2hex(random_bytes(4)) . '_');
define('TP_PW_COMPLEXITY', [38 => [38, 'Medium']]);
require $root . '/app/config/include.php';
require $root . '/app/sources/main.functions.php';
require $root . '/app/sources/field_categories.php';

DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
DB::$encoding = 'utf8mb4';

/** Fail even when assertions are disabled. */
function categoryCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** Keep duplicate rows observable. */
function categoryFolders(int $category): array
{
    return array_map('intval', DB::queryFirstColumn(
        'SELECT id_folder FROM ' . prefixTable('categories_folders') . ' WHERE id_category = %i ORDER BY id_folder',
        $category
    ));
}

/** Return a decoded folder cache. */
function categoryCache(int $folder): array
{
    return json_decode(DB::queryFirstField(
        'SELECT categories FROM ' . prefixTable('nested_tree') . ' WHERE id = %i',
        $folder
    ), true, 512, JSON_THROW_ON_ERROR);
}

DB::query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY'");
foreach ([
    'categories' => 'id INT PRIMARY KEY AUTO_INCREMENT, parent_id INT, level INT, title VARCHAR(255),
        `order` INT, type TEXT, encrypted_data INT, masked INT, role_visibility TEXT, is_mandatory INT',
    'categories_folders' => 'increment_id INT PRIMARY KEY AUTO_INCREMENT, id_category INT, id_folder INT',
    'nested_tree' => 'id INT PRIMARY KEY, parent_id INT, personal_folder INT DEFAULT 0, categories MEDIUMTEXT',
    'misc' => 'type VARCHAR(20), intitule VARCHAR(20), valeur VARCHAR(20)',
    'roles_values' => 'role_id INT, folder_id INT',
    'roles_title' => 'id INT, title TEXT',
    'categories_items' => 'id INT, field_id INT, data TEXT',
    'sharekeys_fields' => 'increment_id INT, object_id INT, share_key TEXT',
] as $table => $columns) {
    DB::query('CREATE TEMPORARY TABLE ' . prefixTable($table) . ' (' . $columns . ') ENGINE=InnoDB');
}
// Upgrade an existing association, then replay after opt-in. Use the actual upgrade block.
categoryCheck(tpSchemaUpgradeRequired(time(), '1798122107', (int) UPGRADE_MIN_DATE),
    'An installation on the 3.2.5.2 schema must be prompted to upgrade');
categoryCheck(tpSchemaUpgradeRequired(time(), '1798530068', (int) UPGRADE_MIN_DATE),
    'An installation on the 3.2.5.3 schema must be prompted to upgrade');
categoryCheck(!tpSchemaUpgradeRequired(time(), (string) UPGRADE_MIN_DATE, (int) UPGRADE_MIN_DATE),
    'The upgraded schema must not trigger a second upgrade');
require_once $root . '/public/install/tp.functions.php';
require_once $root . '/app/sources/field_category_inheritance.php';
$db_link = DB::get();
$pre = DB_PREFIX;
$table = prefixTable('categories_folders');
DB::query("INSERT INTO $table (id_category,id_folder) VALUES (42,43)");
$upgrade = (string) file_get_contents($root . '/public/install/upgrade_run_3.2.5.php');
$start = strpos($upgrade, "if (addColumnIfNotExist(\$pre . 'categories_folders'");
$end = strpos($upgrade, "\n}", $start);
$step = substr($upgrade, $start, $end + 2 - $start);
eval($step);
categoryCheck((int) DB::queryFirstField("SELECT inherit_subfolders FROM $table") === 0, 'Legacy link must be off');
DB::query("UPDATE $table SET inherit_subfolders = 1");
eval($step);
categoryCheck((int) DB::queryFirstField("SELECT inherit_subfolders FROM $table") === 1
    && count(DB::query("SHOW INDEX FROM $table WHERE Key_name = 'idx_category_inheritance'")) === 3,
    'Replay changed the rule or index');
DB::query("DROP TEMPORARY TABLE $table");

// Execute the fresh installer definition as a temporary table on this connection.
$installer = (string) file_get_contents($root . '/public/install/install-steps/run.step5.php');
$start = strpos($installer, "categories_folders` (");
$end = strpos($installer, "ENGINE=InnoDB", $start);
DB::query('CREATE TEMPORARY TABLE `' . $pre . substr($installer, $start, $end - $start) . 'ENGINE=InnoDB');
categoryCheck(count(DB::query("SHOW INDEX FROM $table WHERE Key_name = 'idx_category_inheritance'")) === 3,
    'Missing fresh-install index');

DB::query('INSERT INTO ' . prefixTable('nested_tree') . ' (id, parent_id, personal_folder)
    VALUES (1,0,0), (2,1,0), (3,2,0), (4,0,0), (5,4,0), (6,1,1), (7,6,0), (8,0,0)');
DB::query('INSERT INTO ' . prefixTable('misc') . " VALUES ('complex','2','38')");
DB::query('INSERT INTO ' . prefixTable('roles_values') . ' VALUES (9,2)');
DB::query('INSERT INTO ' . prefixTable('roles_title') . " VALUES (9,'Support')");
$label = str_repeat('Équipe ', 12) . 'R&D "O\'Brien" <site>';
saveFieldCategory(['label' => $label, 'folders' => ['1', 1, 4], 'position' => 'top'], false);
categoryCheck(categoryFolders(1) === [1, 4], 'Only explicit links on creation');
categoryCheck(html_entity_decode(DB::queryFirstField(
    'SELECT title FROM ' . prefixTable('categories') . ' WHERE id = 1'
), ENT_QUOTES | ENT_HTML5, 'UTF-8') === $label, 'Round-trip category title');
DB::query('INSERT INTO ' . prefixTable('categories') . ' (id,parent_id,level,title,encrypted_data,role_visibility,is_mandatory)
    VALUES (10,1,1,"Optional",0,"all",0), (11,1,1,"Required",1,"9",1)');
DB::query('INSERT INTO ' . prefixTable('categories_items') . ' VALUES (1,10,"plain"), (2,11,"opaque")');
DB::query('INSERT INTO ' . prefixTable('sharekeys_fields') . ' VALUES (1,2,"placeholder")');
DB::query('INSERT INTO ' . prefixTable('categories_folders') . ' (id_category,id_folder) VALUES (1,8),(1,99)');
$edit = ['label' => $label, 'categoryId' => 1, 'position' => 'bottom'];
$change = $edit + ['folders' => [1, 2], 'originalFolders' => [1, 4]];
saveFieldCategory($change, true);
saveFieldCategory($change, true);
categoryCheck(categoryFolders(1) === [1, 2, 8, 99], 'Keep concurrent and recycled links, honor removals');
$cache = categoryCache(2);
categoryCheck((int) $cache['categories'][11]['is_mandatory'] === 1
    && (int) $cache['categories'][11]['encrypted_data'] === 1 && $cache['categories'][11]['role_visibility'] === '9'
    && (int) $cache['categories'][10]['is_mandatory'] === 0 && (int) $cache['categories'][10]['encrypted_data'] === 0
    && $cache['complexity']['text'] === 'Medium' && $cache['visibilityRoles'] === 'Support',
    'Preserve field metadata, complexity and roles');
categoryCheck(categoryCache(4)['categories'] === [], 'Clear the removed folder cache');

foreach ([['folders' => [6]], ['folders' => [7]], ['folders' => [999]], ['folders' => ['1x']], ['folders' => [true]],
    ['folders' => [], 'categoryId' => 10], ['folders' => null]] as $invalid) {
    try {
        saveFieldCategory($invalid + $edit, true);
        throw new RuntimeException('Invalid category or folder accepted');
    } catch (InvalidArgumentException $expected) {
        categoryCheck(categoryFolders(1) === [1, 2, 8, 99], 'Invalid input changed links');
    }
}

// Simulate a failure after writing the category and its links.
DB::addHook('pre_run', static function (array $statement): void {
    if (str_starts_with($statement['query'], 'UPDATE ' . prefixTable('nested_tree') . ' SET categories')) {
        throw new RuntimeException('Cache write failed');
    }
});
try {
    saveFieldCategory(['label' => 'Rollback', 'folders' => [5]], false);
    throw new RuntimeException('Expected rollback');
} catch (RuntimeException $error) {
    categoryCheck($error->getMessage() === 'Cache write failed', 'Wrong error');
}
DB::removeHooks('pre_run');
categoryCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('categories')) === 3
    && categoryFolders(1) === [1, 2, 8, 99]
    && (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('categories_folders')) === 4,
    'Category or links survived rollback');

$recursive = ['applyToSubfolders' => true];
saveFieldCategory($recursive + $edit + ['folders' => [1, 4], 'originalFolders' => [1, 2]], true);
categoryCheck(categoryFolders(1) === [1, 3, 4, 5, 8, 99], 'Deselect a child, keep eligible grandchildren');
categoryCheck(categoryCache(2)['categories'] === [] && isset(categoryCache(3)['categories'][11]),
    'Refresh removed and newly linked folders');
$overlap = $recursive + $edit + ['folders' => [1, '2', 1, 8, 4]];
saveFieldCategory($overlap, true);
saveFieldCategory($overlap, true);
categoryCheck(categoryFolders(1) === [1, 2, 3, 4, 5, 8, 99], 'Overlapping roots and a leaf, no personal folders');
DB::query('INSERT INTO ' . prefixTable('nested_tree') . ' (id, parent_id) VALUES (9,3)');
categoryCheck(!in_array(9, categoryFolders(1), true), 'One-time assignment created a rule');
saveFieldCategory($recursive + ['label' => 'New', 'folders' => [1, 3]], false);
$created = (int) DB::queryFirstField('SELECT id FROM ' . prefixTable('categories') . ' WHERE title = %s', 'New');
categoryCheck(categoryFolders($created) === [1, 2, 3, 9], 'Recursive category creation');
try {
    saveFieldCategory(['applyToSubfolders' => 'false'] + $overlap, true);
    throw new RuntimeException('Unexpected option accepted');
} catch (InvalidArgumentException $expected) {
    categoryCheck(!in_array(9, categoryFolders(1), true), 'Invalid option expanded selection');
}

categoryCheck(DB::queryFirstColumn('SELECT data FROM ' . prefixTable('categories_items') . ' ORDER BY id') === ['plain', 'opaque']
    && DB::queryFirstColumn('SELECT share_key FROM ' . prefixTable('sharekeys_fields')) === ['placeholder'],
    'Existing values and keys must stay unchanged');

// Enabling a root does not opt excluded subfolders back into the category.
$roots = ['folders' => [1, 4], 'inheritFolders' => [1]];
saveFieldCategory($roots + $edit, true);
categoryCheck(categoryFolders(1) === [1, 4, 99], 'Enabling a rule changed existing descendants');
try {
    saveFieldCategory(['inheritFolders' => [3]] + $roots + $edit, true);
    throw new RuntimeException('Unexpected root accepted');
} catch (InvalidArgumentException $expected) {
    categoryCheck(categoryFolders(1) === [1, 4, 99], 'Invalid rule changed links');
}
$batch = new FieldCategoryInheritance();
$create = static function (int $id, int $parent, array $copied = []) use (&$batch): void {
    DB::query('INSERT INTO ' . prefixTable('nested_tree') . ' (id, parent_id) VALUES (%i, %i)', $id, $parent);
    $batch->assign($parent, $id, $copied);
};
$create(32, 3);
$create(33, 32);
categoryCheck(categoryFolders(1) === [1, 4, 99], 'A direct parent without the category must stop inheritance');

// An ordinary link on the parent and an active ancestor rule are both required.
saveFieldCategory(['folders' => [1, 3, 4, 5]] + $roots + $edit, true);
$batch = new FieldCategoryInheritance();
$create(21, 3);
$create(22, 21);
$create(23, 4);
$create(31, 7);
categoryCheck(categoryFolders(1) === [1, 3, 4, 5, 21, 22, 99] && isset(categoryCache(22)['categories'][11]),
    'Future descendants must inherit only under the checked root');
saveFieldCategory(['folders' => [1, 3, 4, 5, 21], 'inheritFolders' => [1, 21], 'originalFolders' => [1, 3, 4, 5]] + $edit, true);
$batch = new FieldCategoryInheritance();
$create(24, 22, [1, 1]);
categoryCheck(categoryFolders(1) === [1, 3, 4, 5, 21, 22, 24, 99], 'Copy plus two ancestors must produce one link');
categoryCheck(array_map('intval', DB::queryFirstColumn(
    "SELECT id_folder FROM $table WHERE inherit_subfolders = 1 ORDER BY id_folder"
)) === [1, 21], 'Propagated or copied links became rules');

// Simulate the parent change performed by the folder editor before a new request.
DB::update(prefixTable('nested_tree'), ['parent_id' => 4], 'id = 2');
DB::update(prefixTable('nested_tree'), ['parent_id' => 1], 'id = 5');
$batch = new FieldCategoryInheritance();
$create(25, 3);
$create(26, 5);
$create(27, 21);
categoryCheck(categoryFolders(1) === [1, 3, 4, 5, 21, 22, 24, 26, 27, 99], 'Move changed old links or lost a local rule');

saveFieldCategory(['folders' => [1, 4], 'inheritFolders' => [], 'originalFolders' => [1, 3, 4, 5, 21]] + $edit, true);
$batch = new FieldCategoryInheritance();
$create(28, 26);
$create(29, 21);
categoryCheck(categoryFolders(1) === [1, 4, 22, 24, 26, 27, 99], 'Disabling or unlinking removed independent links');
saveFieldCategory(['label' => 'Second', 'folders' => [4], 'inheritFolders' => [4]], false);
$second = (int) DB::queryFirstField('SELECT id FROM ' . prefixTable('categories') . ' WHERE title = %s', 'Second');
$batch = new FieldCategoryInheritance();
$copy = $batch->copySources([4, 7, 26]);
ksort($copy);
sort($copy[4]);
categoryCheck($copy === [4 => [1, $second], 26 => [1]], 'Copy only shared assignments');
$create(30, 4, $copy[4]);
categoryCheck(categoryFolders($second) === [4, 30] && in_array(30, categoryFolders(1), true),
    'Copy must combine the source links with the new destination rules');
categoryCheck(DB::queryFirstColumn('SELECT data FROM ' . prefixTable('categories_items') . ' ORDER BY id') === ['plain', 'opaque']
    && DB::queryFirstColumn('SELECT share_key FROM ' . prefixTable('sharekeys_fields')) === ['placeholder'],
    'Moves and inheritance must not change values or keys');

// The control centre and the classic editor must agree on each rule.
require_once $root . '/app/sources/pilot_shape.functions.php';
require_once $root . '/app/sources/pilot_pages_logic.php';

/** Limit the control centre fixture to the shared folders available to its editor. */
function pilotFolderSheets(): array
{
    return [
        ['id' => 4, 'name' => 'Clients', 'depth' => 0],
        ['id' => 5, 'name' => 'Internal', 'depth' => 0],
        ['id' => 30, 'name' => 'Archive', 'depth' => 1],
    ];
}

/** Role choices are independent of category assignment. */
function pilotRoleSheets(): array { return []; }

/** Supply settings labels without loading the rest of the administration controller. */
function pilotSay(TeampassClasses\Language\Language $lang): callable { return $lang->get(...); }

/** Read the rules as sent to the control centre. */
function groupRules(int $id): array
{
    $page = pilotFieldsPage([], new TeampassClasses\Language\Language('english'));
    $groups = array_column($page['groups'], null, 'id');
    return $groups[$id]['inheritFolders'];
}

DB::query('ALTER TABLE ' . prefixTable('categories') . ' ADD regex TEXT');
DB::query('ALTER TABLE ' . prefixTable('categories_items') . ' ADD item_id INT');
DB::insert($table, ['id_category' => $second, 'id_folder' => 99]);
$group = ['id' => $second, 'name' => 'Renamed'];
categoryCheck(groupRules($second) === [4], 'Missing rule from the classic editor');
categoryCheck(pilotWriteGroup($group + ['folders' => [4, 30]], 'Admin') === '', 'Legacy control centre rename failed');
categoryCheck((int) DB::queryFirstField(
    "SELECT inherit_subfolders FROM $table WHERE id_category = %i AND id_folder = 4", $second
) === 1, 'Renaming a group in the control centre disabled its rule');
categoryCheck(pilotWriteGroup($group + ['folders' => [5, 30], 'inheritFolders' => []], 'Admin') === '', 'Control centre edit failed');
categoryCheck(categoryFolders($second) === [5, 30, 99]
    && (int) DB::queryFirstField("SELECT SUM(inherit_subfolders) FROM $table WHERE id_category = %i", $second) === 0,
    'Removing the root must remove its rule and preserve links outside the editor');
categoryCheck(pilotWriteGroup($group + ['folders' => [4, 5, 30], 'inheritFolders' => []], 'Admin') === ''
    && categoryFolders($second) === [4, 5, 30, 99]
    && (int) DB::queryFirstField("SELECT SUM(inherit_subfolders) FROM $table WHERE id_category = %i", $second) === 0,
    'Selecting a former root again must not restore its rule');

foreach ([[5], [99], ['4x'], [true], null] as $invalidRule) {
    categoryCheck(pilotWriteGroup($group + ['folders' => [4], 'inheritFolders' => $invalidRule], 'Admin') === 'pilot_field_refused'
        && categoryFolders($second) === [4, 5, 30, 99] && groupRules($second) === [],
        'An invalid or unselected rule changed the group');
}
categoryCheck(pilotWriteGroup($group + ['folders' => [4, 5], 'originalFolders' => [4, 5], 'inheritFolders' => [5]], 'Admin') === ''
    && categoryFolders($second) === [4, 5, 30, 99] && groupRules($second) === [5],
    'Switching a rule changed a concurrent or unavailable link');
categoryCheck(pilotWriteGroup($group + ['folders' => [4, 5, 30], 'inheritFolders' => []], 'Admin') === ''
    && categoryFolders($second) === [4, 5, 30, 99] && groupRules($second) === [],
    'Disabling a rule removed ordinary assignments');
categoryCheck(pilotWriteGroup(['id' => 0, 'name' => 'New group', 'folders' => [4, 5], 'inheritFolders' => [4]], 'Admin') === '',
    'Creating a group with a rule failed');
$newGroup = (int) DB::queryFirstField('SELECT id FROM ' . prefixTable('categories') . ' WHERE title = %s', 'New group');
categoryCheck(groupRules($newGroup) === [4], 'New rule was not returned to the control centre');
$batch = new FieldCategoryInheritance();
$create(34, 4);
$create(35, 5);
categoryCheck(categoryFolders($newGroup) === [4, 5, 34], 'New rule applied to the wrong parent');

// Categories keep their place, whatever gaps or ties earlier versions left in the numbers.
DB::query('DELETE FROM ' . prefixTable('categories'));
DB::query('INSERT INTO ' . prefixTable('categories') . ' (id,parent_id,level,title,`order`)
    VALUES (101,0,0,"D",1), (102,0,0,"C",2), (103,0,0,"B",2), (104,0,0,"A",7)');
foreach ([
    [103, 104, [101, 102, 103, 104]],
    [103, 103, [101, 102, 103, 104]],
    [101, 104, [102, 103, 101, 104]],
    [104, 103, [102, 104, 103, 101]],
    [102, 'bottom', [104, 103, 101, 102]],
    [101, 'top', [101, 104, 103, 102]],
] as [$moved, $position, $expected]) {
    saveFieldCategory(['label' => 'Moved', 'categoryId' => $moved, 'folders' => [1], 'position' => $position], true);
    $orders = DB::query('SELECT id, `order` AS place FROM ' . prefixTable('categories') . ' ORDER BY `order`');
    categoryCheck(array_map('intval', array_column($orders, 'id')) === $expected
        && array_map('intval', array_column($orders, 'place')) === [1, 2, 3, 4], 'Wrong place for category ' . $moved);
}
echo "Field category assignments passed.\n";
