<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Firebase\JWT\JWT;
use TeampassWebSocket\AuthValidator;

require_once __DIR__ . '/../../app/vendor/autoload.php';
require_once __DIR__ . '/../../app/sources/websocket_auth.functions.php';

$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database)) {
    throw new RuntimeException('Use a disposable teampass_test_* database.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
define('DB_PREFIX', 'ws_auth_' . bin2hex(random_bytes(5)) . '_');

/** Prefix the fixture tables to isolate this run. */
function prefixTable(string $name): string
{
    return DB_PREFIX . $name;
}

/** Fail the integration run with the case that regressed. */
function check(bool $condition, string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}

$schema = [
    'users' => 'id INT PRIMARY KEY, login VARCHAR(100), name VARCHAR(100), lastname VARCHAR(100), admin TINYINT,
        read_only TINYINT DEFAULT 0, disabled TINYINT DEFAULT 0, deleted_at INT NULL, key_tempo VARCHAR(100), session_end INT',
    'websocket_tokens' => 'id INT PRIMARY KEY AUTO_INCREMENT, user_id INT, token VARCHAR(64) UNIQUE, expires_at DATETIME, used TINYINT',
    'users_groups' => 'user_id INT, group_id INT',
    'users_roles' => 'user_id INT, role_id INT',
    'roles_values' => 'role_id INT, folder_id INT',
    'misc' => 'type VARCHAR(100), intitule VARCHAR(100), valeur VARCHAR(100)',
    'api' => 'user_id INT, session_key VARCHAR(100), enabled TINYINT, allowed_to_read TINYINT,
        allowed_to_create TINYINT, allowed_to_update TINYINT, allowed_to_delete TINYINT',
    'api_sessions' => 'jti VARCHAR(100), user_id INT, key_tempo VARCHAR(100), expires_at INT, revoked_at INT NULL',
];

try {
    foreach ($schema as $table => $columns) {
        DB::query('CREATE TABLE %l (' . $columns . ')', prefixTable($table));
    }
    $signingKey = bin2hex(random_bytes(32));
    $shortLogin = 'fixture-web-login';
    $apiLogin = 'fixture-api-login';
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'api_jwt_secret', 'valeur' => $signingKey]);
    DB::insert(prefixTable('users'), [
        'id' => 6, 'login' => 'fixture', 'name' => 'Test', 'lastname' => 'Editor', 'admin' => 0,
        'key_tempo' => $shortLogin, 'session_end' => time() + 180,
    ]);
    DB::insert(prefixTable('api'), ['user_id' => 6, 'enabled' => 1, 'allowed_to_read' => 1]);
    DB::insert(prefixTable('api_sessions'), ['jti' => 'fixture', 'user_id' => 6, 'key_tempo' => $apiLogin, 'expires_at' => time() + 180]);
    $auth = new AuthValidator(dirname(__DIR__, 2));

    $user = webSocketActiveHttpUser(6);
    check($user !== null, 'The fixture HTTP session should be usable.');
    $token = issueWebSocketSessionToken($user, 1000);
    check($token !== null, 'A current HTTP session should get a WebSocket bootstrap credential.');
    $stored = DB::queryFirstField('SELECT token FROM %l WHERE user_id = %i', prefixTable('websocket_tokens'), 6);
    check(is_string($stored) && $stored !== $token, 'A recoverable bearer credential was stored.');
    $webSocketUser = $auth->validateFromToken($token);
    check($webSocketUser !== null && $auth->isConnectionAuthorized($webSocketUser), 'A valid web login could not establish a socket.');
    $reconnectToken = $webSocketUser['reconnect_token'];
    check(is_string($reconnectToken) && resolveWebSocketSessionToken($reconnectToken) !== null, 'The current web session cannot reconnect.');

    DB::update(prefixTable('users'), ['key_tempo' => '', 'session_end' => 0], 'id = %i', 6);
    check(!$auth->isConnectionAuthorized($webSocketUser), 'Logout did not invalidate the registered web principal.');
    check(resolveWebSocketSessionToken($reconnectToken) === null, 'Logout did not invalidate the reconnect credential.');
    DB::update(prefixTable('users'), ['key_tempo' => 'fixture-next-login', 'session_end' => time() + 180], 'id = %i', 6);
    check(resolveWebSocketSessionToken($token) === null, 'A later web login revived an earlier credential.');

    $jwt = JWT::encode(['id' => 6, 'aud' => 'teampass-api', 'jti' => 'fixture', 'exp' => time() + 180, 'key_tempo' => $apiLogin], $signingKey, 'HS256');
    $apiSocketUser = $auth->validateFromJwt($jwt);
    check($apiSocketUser !== null && $auth->isConnectionAuthorized($apiSocketUser), 'A current REST JWT could not establish a socket.');
    DB::update(prefixTable('api_sessions'), ['revoked_at' => time()], 'jti = %s', 'fixture');
    check(!$auth->isConnectionAuthorized($apiSocketUser), 'A revoked JWT remained valid for a registered socket.');
    check($auth->validateFromJwt($jwt) === null, 'A revoked JWT could establish a new socket.');

    echo "HTTP and API WebSocket session issuance, logout, rotation and revocation checks passed.\n";
} finally {
    foreach (array_keys($schema) as $table) {
        DB::query('DROP TABLE IF EXISTS %l', prefixTable($table));
    }
}
