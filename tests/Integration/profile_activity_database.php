<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use TeampassClasses\Language\Language;

$root = dirname(__DIR__, 2);
$database = (string) getenv('TEAMPASS_TEST_DB');
$settingsFile = $root . '/app/config/settings.php';
if (PHP_SAPI !== 'cli' || !preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database) || file_exists($settingsFile)) {
    throw new RuntimeException('Use a clean checkout and a disposable teampass_test_* database.');
}

define('TEAMPASS_FUNCTIONS_ONLY', true);
define('DB_HOST', getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1');
define('DB_PORT', (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306));
define('DB_USER', getenv('TEAMPASS_TEST_USER') ?: 'root');
define('DB_PASSWD_CLEAR', (string) getenv('TEAMPASS_TEST_PASSWORD'));
define('DB_NAME', $database);
define('DB_ENCODING', 'utf8mb4');
define('DB_SSL', []);
define('DB_CONNECT_OPTIONS', []);
define('DB_PREFIX', 'profile_' . bin2hex(random_bytes(4)) . '_');
require $root . '/app/vendor/autoload.php';
require $root . '/app/config/include.php';
require $root . '/app/sources/main.functions.php';
require $root . '/app/sources/profile_activity.php';

/** Fail even when PHP assertions are disabled. */
function profileExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// loadClasses() requires this file. Keep all connection settings in this process.
$placeholder = fopen($settingsFile, 'x');
profileExpect($placeholder !== false, 'Could not create an empty settings file.');
fclose($placeholder);
$tables = [];
try {
    loadClasses('DB');
    // The two journals can have different collations on an upgraded instance.
    foreach ([
        'log_system' => 'id INT PRIMARY KEY, date VARCHAR(30), type VARCHAR(20), label TEXT, qui VARCHAR(255), field_1 TEXT',
        'log_items' => 'increment_id INT PRIMARY KEY, date VARCHAR(50), id_user INT, action VARCHAR(250), id_item INT, raison TEXT, old_value TEXT',
        'items' => 'id INT PRIMARY KEY, label VARCHAR(100), id_tree INT, restricted_to TEXT, inactif INT, deleted_at INT, created_at VARCHAR(30)',
        'users' => 'id INT, personal_folder INT, admin INT, read_only INT',
        'users_groups' => 'user_id INT, group_id INT',
        'users_groups_forbidden' => 'user_id INT, group_id INT',
        'users_roles' => 'user_id INT, role_id INT',
        'roles_values' => 'role_id INT, folder_id INT, type VARCHAR(8)',
        'restriction_to_roles' => 'item_id INT, role_id INT',
        'nested_tree' => 'id INT, parent_id INT, title VARCHAR(30), personal_folder INT, nleft INT, nright INT',
        'misc' => 'type VARCHAR(20), intitule VARCHAR(50), valeur TEXT',
    ] as $table => $columns) {
        $collation = $table === 'log_items' ? 'utf8mb4_general_ci' : 'utf8mb4_unicode_ci';
        // The access checks reference the same table twice, which MySQL disallows for temporary tables.
        DB::query('CREATE TABLE ' . prefixTable($table) . ' (' . $columns . ') ENGINE=InnoDB COLLATE ' . $collation);
        $tables[] = $table;
    }
    DB::query("INSERT INTO %b VALUES ('admin','enable_pf_feature','1')", prefixTable('misc'));
    DB::query('INSERT INTO %b VALUES (42,1,0,1), (43,0,1,0)', prefixTable('users'));
    DB::query("INSERT INTO %b VALUES (1,0,'Shared',0,1,2), (2,0,'Denied',0,3,4),
        (3,0,'42',1,5,6), (4,0,'43',1,7,8)", prefixTable('nested_tree'));
    DB::query('INSERT INTO %b VALUES (42,2), (42,4)', prefixTable('users_groups'));
    DB::query('INSERT INTO %b VALUES (42,2)', prefixTable('users_groups_forbidden'));
    DB::query('INSERT INTO %b VALUES (42,5)', prefixTable('users_roles'));
    DB::query("INSERT INTO %b VALUES (5,1,'R')", prefixTable('roles_values'));
    DB::query('INSERT INTO %b VALUES (5,6)', prefixTable('restriction_to_roles'));
    DB::query("INSERT INTO %b (id, label, id_tree, restricted_to, inactif, deleted_at) VALUES
        (1,'R&amp;D O&#039;Brien &quot;&lt;app&gt;&quot;',1,'',0,NULL), (2,'Denied',2,'',0,NULL),
        (3,'Personal',3,'',0,NULL), (4,'Other owner',4,'',0,NULL), (5,'Restricted role',1,'',0,NULL),
        (6,'Restricted user',1,'43',0,NULL), (7,'Inactive',1,'',1,NULL), (8,'Deleted',1,'',0,123)", prefixTable('items'));
    DB::query("INSERT INTO %b VALUES (1,'1600000000','user_connection','connection','42',''),
        (2,'1800000000','user_connection','connection','43','')", prefixTable('log_system'));
    foreach (['at_shown' => 'view', 'at_creation' => 'create', 'at_modification' => 'edit', 'at_access' => 'request'] as $action => $kind) {
        $filter = match ($kind) {
            'view' => 'views',
            'request' => 'all',
            default => 'edits',
        };
        DB::query("INSERT INTO %b SELECT id, '1700000000', 42, %s, id, 'private detail', 'previous value' FROM %b",
            prefixTable('log_items'), $action, prefixTable('items'));
        DB::query("UPDATE %b SET raison = 'private detail | tp_src=api' WHERE increment_id IN (1, 8)", prefixTable('log_items'));
        DB::query("INSERT INTO %b VALUES (9,'1800000000',43,%s,1,'tp_src=api','')", prefixTable('log_items'), $action);
        $lang = new Language('english');
        $groups = profileActivityTimeline(42, $lang, [], $filter);
        profileExpect(count($groups) === ($filter === 'all' ? 2 : 1) && array_column($groups[0]['entries'], 'item') === [
            '', '', '', '', '', 'Personal', '', 'R&D O\'Brien "<app>"',
        ], 'Only currently readable titles should be present.');
        profileExpect(array_column($groups[0]['entries'], 'channel') === [
            'api', 'web', 'web', 'web', 'web', 'web', 'web', 'api',
        ], 'An item source must remain visible independently of title access.');
        $payload = json_encode($groups, JSON_THROW_ON_ERROR);
        profileExpect(!str_contains($payload, 'private detail') && !str_contains($payload, 'previous value')
            && !str_contains($payload, 'tp_src'), 'Journal detail reached the page.');
        $admin = profileActivityTimeline(43, $lang, []);
        profileExpect(count($admin) === 1 && array_column($admin[0]['entries'], 'kind') === [
            $kind, 'connection',
        ], 'Events from both journals must stay scoped and ordered.');
        profileExpect($admin[0]['entries'][0]['item'] === '', 'An administrator without a folder grant saw a title.');
        profileExpect(array_column($admin[0]['entries'], 'channel') === ['api', 'web'], 'Item and sign-in sources were mixed.');
        DB::query("UPDATE %b SET restricted_to = '43' WHERE id = 1", prefixTable('items'));
        $restricted = profileActivityTimeline(42, $lang, [], $filter);
        profileExpect($restricted[0]['entries'][7]['item'] === '', 'A new restriction must hide a previously readable title.');
        profileExpect($restricted[0]['entries'][7]['channel'] === 'api', 'Losing access changed the source of the event.');
        DB::query("UPDATE %b SET restricted_to = '' WHERE id = 1", prefixTable('items'));
        DB::query('DELETE FROM %b', prefixTable('log_items'));
    }
    // Same user, item and second. An API marker must be a complete part of the reason.
    DB::query("INSERT INTO %b VALUES
        (1,'1700000000',42,'at_shown',1,'tp_src=api',''),
        (2,'1700000000',42,'at_shown',1,NULL,''),
        (3,'1700000000',42,'at_modification',1,'private detail | tp_src=api',''),
        (4,'1700000000',42,'at_modification',1,'at_label : tp_src=api-example',''),
        (5,'1700000000',42,'at_access',1,'','')", prefixTable('log_items'));
    $events = profileActivityTimeline(42, new Language('french'), []);
    profileExpect(array_column($events[0]['entries'], 'channel') === ['web', 'web', 'api', 'web', 'api'],
        'Each action on the same item must keep its own source.');
    profileExpect($events[1]['entries'][0]['channel'] === 'web', 'An item log ID shadowed a sign-in with the same ID.');

    // Both web interfaces open the details after a save. An API creation needs no subsequent read.
    DB::query('DELETE FROM %b', prefixTable('log_items'));
    DB::query("UPDATE %b SET created_at = '1700000000'", prefixTable('items'));
    DB::query("INSERT INTO %b VALUES
        (1,'1700000000',42,'at_creation',1,'',''),
        (2,'1700000000',42,'at_creation',2,'tp_src=api',''),
        (3,'1700000000',42,'at_shown',1,'','')", prefixTable('log_items'));
    $lang = new Language('french');
    foreach (['all', 'edits'] as $filter) {
        $entries = profileActivityTimeline(42, $lang, [], $filter)[0]['entries'];
        profileExpect(array_column($entries, 'text') === ['Élément créé', 'Élément créé'], 'Creation was missing or shown as a view.');
        profileExpect(array_column($entries, 'channel') === ['api', 'web'], 'Creation sources were mixed.');
        profileExpect(array_column($entries, 'item') === ['', 'R&D O\'Brien "<app>"'], 'Creation bypassed current title access.');
    }
    profileExpect(profileActivityTimeline(42, $lang, [], 'views') === [], 'The automatic opening counted as a separate view.');
    DB::query("INSERT INTO %b VALUES
        (4,'1700000000',42,'at_shown',1,'',''),
        (5,'1700000000',42,'at_shown',2,'',''),
        (6,'1700000000',42,'at_creation',3,'',''),
        (7,'1700000000',42,'at_shown',3,'tp_src=api',''),
        (8,'1700000000',43,'at_shown',3,'',''),
        (9,'1700000000',42,'at_creation',4,'',''),
        (10,'1700000020',42,'at_shown',4,'',''),
        (11,'1700000021',42,'at_modification',1,'tp_src=api',''),
        (12,'1700000000',42,'at_creation',5,'tp_src=api',''),
        (13,'1700000000',42,'at_shown',5,'tp_src=api','')", prefixTable('log_items'));
    $views = profileActivityTimeline(42, $lang, [], 'views')[0]['entries'];
    profileExpect(array_column($views, 'channel') === ['web', 'api', 'api', 'web', 'web'], 'A later, repeated or API view was hidden.');
    profileExpect(profileActivityTimeline(43, $lang, [], 'views')[0]['entries'][0]['kind'] === 'view', 'Another user lost a view.');
    $changes = profileActivityTimeline(42, $lang, [], 'edits')[0]['entries'];
    profileExpect(array_column($changes, 'kind') === ['edit', 'create', 'create', 'create', 'create', 'create'], 'The changes filter mixed up creations and edits.');
    profileExpect((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('log_items')) === 13, 'The audit log was changed.');
    echo "Profile activity scope and item titles passed.\n";
} finally {
    unlink($settingsFile);
    foreach ($tables as $table) {
        DB::query('DROP TABLE ' . prefixTable($table));
    }
}
