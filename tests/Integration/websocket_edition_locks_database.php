<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Ratchet\ConnectionInterface;
use TeampassWebSocket\AuthValidator;
use TeampassWebSocket\ConnectionManager;
use TeampassWebSocket\Logger;
use TeampassWebSocket\MessageHandler;
use TeampassWebSocket\RateLimiter;
use TeampassWebSocket\WebSocketServer;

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
    public function send($data) {}

    /** The fixture invokes the close hook directly. */
    public function close() {}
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
    echo "WebSocket closure retained both editing leases and cleared both viewing presences.\n";
} finally {
    foreach ($tables as $table) {
        DB::query('DROP TABLE IF EXISTS %l', prefixTable($table));
    }
}
