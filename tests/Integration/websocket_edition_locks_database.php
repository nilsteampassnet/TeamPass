<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use TeampassWebSocket\AuthValidator;
use TeampassWebSocket\ConnectionInterface;
use TeampassWebSocket\ConnectionManager;
use TeampassWebSocket\Logger;
use TeampassWebSocket\MessageHandler;
use TeampassWebSocket\RateLimiter;
use TeampassWebSocket\WebSocketServer;

require_once __DIR__ . '/../../app/vendor/autoload.php';
require_once __DIR__ . '/../../app/sources/edition_lock.functions.php';

$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database)) {
    throw new RuntimeException('Use a disposable teampass_test_* database.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
define('DB_PREFIX', 'ws_lease_' . bin2hex(random_bytes(5)) . '_');

/** Prefix the fixture tables to isolate this run. */
function prefixTable(string $name): string
{
    return DB_PREFIX . $name;
}

/** Fail the integration run with the case that regressed. */
function check(bool $condition, string $failure): void
{
    if (!$condition) {
        throw new RuntimeException($failure);
    }
}

final class EditionLockSocket implements ConnectionInterface
{
    public int $resourceId = 1;
    public array $userData = ['user_id' => 1, 'user_login' => 'editor'];

    /** Consume application messages without logging the payload. */
    public function send(string $data): ConnectionInterface
    {
        return $this;
    }

    /** The fixture invokes the close hook directly. */
    public function close(int $code = 1000): void {}
}

$tables = ['items', 'items_edition', 'kb_edition', 'misc'];
try {
    DB::query('CREATE TABLE %l (id INT PRIMARY KEY, id_tree INT NOT NULL)', prefixTable('items'));
    DB::query('CREATE TABLE %l (increment_id INT PRIMARY KEY AUTO_INCREMENT, item_id INT, user_id INT, timestamp INT)', prefixTable('items_edition'));
    DB::query('CREATE TABLE %l (increment_id INT PRIMARY KEY AUTO_INCREMENT, kb_id INT, user_id INT, timestamp INT)', prefixTable('kb_edition'));
    DB::query('CREATE TABLE %l (intitule VARCHAR(100), valeur VARCHAR(100))', prefixTable('misc'));
    DB::insert(prefixTable('items'), ['id' => 11, 'id_tree' => 21]);
    DB::insert(prefixTable('items_edition'), ['item_id' => 11, 'user_id' => 1, 'timestamp' => time()]);
    DB::insert(prefixTable('kb_edition'), ['kb_id' => 31, 'user_id' => 1, 'timestamp' => time()]);
    DB::insert(prefixTable('misc'), ['intitule' => 'websocket_enabled', 'valeur' => '0']);

    $connections = new ConnectionManager();
    $auth = new AuthValidator(__DIR__);
    $limiter = new RateLimiter();
    $logger = new Logger('/dev/null', 'error');
    $handler = new MessageHandler($connections, $limiter, $logger, $auth);
    $server = new WebSocketServer($connections, $auth, $handler, $limiter, $logger, []);
    $socket = new EditionLockSocket();
    $connections->addConnection(1, $socket);
    $connections->startItemView($socket, 21, 11);
    $connections->startKbView($socket, 31);
    $server->onClose($socket);

    check((int) DB::queryFirstField('SELECT COUNT(*) FROM %l', prefixTable('items_edition')) === 1, 'A transport close released an item editing lease.');
    check((int) DB::queryFirstField('SELECT COUNT(*) FROM %l', prefixTable('kb_edition')) === 1, 'A transport close released a knowledge base editing lease.');
    check($connections->getConnectionCount() === 0, 'The closed transport was retained.');
    check($connections->getItemViewers(21, 11) === [], 'The closed item view was retained.');
    check($connections->getKbViewers(31) === [], 'The closed knowledge base view was retained.');
    check(renewEditionLock('items_edition', 'item_id', 11, 1) === true, 'An active item lease could not be renewed.');
    check(renewEditionLock('kb_edition', 'kb_id', 31, 1) === true, 'An active knowledge base lease could not be renewed.');
    check(renewEditionLock('items_edition', 'item_id', 11, 2) === false, 'An editor without the lease renewed it.');
    DB::update(prefixTable('items_edition'), ['timestamp' => time() - 600], 'item_id = %i', 11);
    check(renewEditionLock('items_edition', 'item_id', 11, 1) === false, 'Renewal revived an expired lease.');
    DB::insert(prefixTable('kb_edition'), ['kb_id' => 31, 'user_id' => 2, 'timestamp' => time()]);
    check(renewEditionLock('kb_edition', 'kb_id', 31, 1) === false, 'Renewal continued despite conflicting active rows.');

    $other = new MeekroDB(DB::$host, DB::$user, DB::$password, DB::$dbName, DB::$port);
    $mutex = 'tp-edition-' . substr(hash('sha256', $database . ':' . prefixTable('items_edition') . ':11'), 0, 48);
    check((int) $other->queryFirstField('SELECT GET_LOCK(%s, 0)', $mutex) === 1, 'The fixture could not acquire the second connection mutex.');
    try {
        check(renewEditionLock('items_edition', 'item_id', 11, 1) === null, 'Renewal did not defer to a concurrent operation.');
        check(EditionLockGuard::acquire('kb_edition', 31) !== null, 'The item mutex blocked an unrelated article.');
    } finally {
        $other->queryFirstField('SELECT RELEASE_LOCK(%s)', $mutex);
    }
    check(EditionLockGuard::acquire('items_edition', 11) !== null, 'The object mutex was unavailable after release.');

    $saving = EditionLockGuard::acquire('items_edition', 11);
    check($saving !== null, 'The saver could not acquire the object mutex.');
    check((int) $other->queryFirstField('SELECT GET_LOCK(%s, 0)', $mutex) === 0, 'A competing editor could enter during the save.');
    unset($saving);
    check((int) $other->queryFirstField('SELECT GET_LOCK(%s, 0)', $mutex) === 1, 'A competing editor could not acquire the object after the save.');
    $other->queryFirstField('SELECT RELEASE_LOCK(%s)', $mutex);

    foreach (['items_edition' => 'item_id', 'kb_edition' => 'kb_id'] as $table => $column) {
        DB::insert(prefixTable($table), [$column => 100, 'user_id' => 1, 'timestamp' => time()]);
        $firstLease = (int) DB::insertId();
        DB::insert(prefixTable($table), [$column => 100, 'user_id' => 1, 'timestamp' => time()]);
        $secondLease = (int) DB::insertId();
        $guard = EditionLockGuard::acquire($table, 100);
        check($guard !== null, 'The fixture could not guard the two editors.');
        check(!releaseEditorLease($table, $column, 100, 1, 0), 'An ambiguous release claimed the object was free.');
        check(count(activeEditionLocks($table, $column, 100)) === 2, 'An ambiguous release removed an editor.');
        check(!releaseEditorLease($table, $column, 100, 2, $firstLease), 'Another account released the object.');
        check(!releaseEditorLease($table, $column, 100, 1, $firstLease), 'Closing one editor claimed the object was free.');
        check(renewEditionLock($table, $column, 100, 1, $firstLease) === false, 'The closed editor could renew.');
        check(renewEditionLock($table, $column, 100, 1, $secondLease) === true, 'The open editor lost its lease.');
        check(!releaseEditorLease($table, $column, 100, 1, $firstLease), 'A late release affected the open editor.');
        check(!releaseEditorLease($table, $column, 100, 1, 0), 'A legacy release removed the surviving editor.');
        check(releaseEditorLease($table, $column, 100, 1, $secondLease), 'Closing the last editor did not free the object.');
        unset($guard);
    }
    echo "WebSocket closure, lease expiry, ownership and concurrent edit guards passed.\n";
} finally {
    foreach ($tables as $table) {
        DB::query('DROP TABLE IF EXISTS %l', prefixTable($table));
    }
}
