<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 *
 * Background maintenance must keep every active editing lease. One account holds
 * one lease per open editor, so several rows for the same object are legitimate.
 */

require_once __DIR__ . '/../../app/vendor/sergeytsalkov/meekrodb/db.class.php';

$database = (string) getenv('TEAMPASS_TEST_DB');
if (preg_match('/^teampass_test_[a-z0-9_]+$/', $database) !== 1) {
    throw new RuntimeException('A disposable teampass_test_* database is required.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
$prefix = 'lease_cleanup_' . bin2hex(random_bytes(4)) . '_';
$stopped = [];

/** Bind the real handler's queries to this run's disposable tables. */
function prefixTable(string $table): string
{
    return $GLOBALS['prefix'] . $table;
}

/** Record the item badges the maintenance clears. */
function emitEditionLockEvent(string $action, int $itemId, int $folderId, string $login, int $userId): void
{
    $GLOBALS['stopped'][] = $action . ':item:' . $itemId;
}

/** Record the article badges the maintenance clears. */
function emitKbEditionLockEvent(string $action, int $kbId, string $login, int $userId): void
{
    $GLOBALS['stopped'][] = $action . ':kb:' . $kbId;
}

/** Report a regression even when PHP assertions are disabled. */
function leaseCleanupExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Load the production class without its installation bootstrap or CLI entry point.
$source = (string) file_get_contents(__DIR__ . '/../../app/scripts/background_tasks___handler.php');
$start = strpos($source, 'class BackgroundTasksHandler ');
$end = strpos($source, '// Main execution');
leaseCleanupExpect($start !== false && $end !== false, 'Missing handler class');
eval(substr($source, (int) $start, (int) $end - (int) $start));

$objects = ['items_edition' => 'item_id', 'kb_edition' => 'kb_id'];
try {
    DB::query('CREATE TABLE %b (id INT PRIMARY KEY, id_tree INT, label VARCHAR(50))', prefixTable('items'));
    DB::query('CREATE TABLE %b (id INT PRIMARY KEY, login VARCHAR(50))', prefixTable('users'));
    DB::insert(prefixTable('users'), ['id' => 1, 'login' => 'editor']);
    $now = time();
    foreach ([1, 2, 3] as $id) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => 5, 'label' => 'item']);
    }
    foreach ($objects as $table => $column) {
        DB::query('CREATE TABLE %b (increment_id INT PRIMARY KEY AUTO_INCREMENT, %b INT, user_id INT, timestamp INT)',
            prefixTable($table), $column);
        foreach ([
            [1, $now - 40], [1, $now - 5],  // Two open editors.
            [2, $now - 900], [2, $now - 5], // A crashed editor, then a new one.
            [3, $now - 900],                // Nobody is editing any more.
        ] as [$id, $timestamp]) {
            DB::insert(prefixTable($table), [$column => $id, 'user_id' => 1, 'timestamp' => $timestamp]);
        }
    }

    $reflection = new ReflectionClass('BackgroundTasksHandler');
    $handler = $reflection->newInstanceWithoutConstructor();
    // Run the lease steps in the order the real maintenance declares them.
    $body = substr($source, (int) strpos($source, 'private function performMaintenanceTasks'));
    preg_match_all('/\$this->(\w*(?:Edition|TokensExpiration))\(\)/', substr($body, 0, (int) strpos($body, '}')), $steps);
    leaseCleanupExpect(count($steps[1]) >= 2, 'The maintenance no longer expires editing leases.');
    foreach ($steps[1] as $step) {
        (new ReflectionMethod($handler, $step))->invoke($handler);
    }

    foreach ($objects as $table => $column) {
        $remaining = array_map('intval', DB::queryFirstColumn('SELECT increment_id FROM %b ORDER BY increment_id', prefixTable($table)));
        leaseCleanupExpect($remaining === [1, 2, 4], $table . ': an active lease was removed or a stale one kept.');
    }
    leaseCleanupExpect($stopped === ['stopped:item:3', 'stopped:kb:3'], 'A badge was cleared while an editor is still open.');
    echo "Maintenance keeps every active editing lease.\n";
} finally {
    foreach (['items', 'users', 'items_edition', 'kb_edition'] as $table) {
        DB::query('DROP TABLE IF EXISTS %b', prefixTable($table));
    }
}
