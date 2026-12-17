<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Request;
use React\EventLoop\Loop;
use TeampassWebSocket\AuthValidator;
use TeampassWebSocket\ConnectionInterface;
use TeampassWebSocket\ConnectionManager;
use TeampassWebSocket\EventBroadcaster;
use TeampassWebSocket\Logger;
use TeampassWebSocket\MessageHandler;
use TeampassWebSocket\RateLimiter;
use TeampassWebSocket\WebSocketServer;

require_once __DIR__ . '/../../app/vendor/autoload.php';
require_once __DIR__ . '/../../app/sources/websocket_auth.functions.php';
require_once __DIR__ . '/../../app/sources/item_access_logic.php';
require_once __DIR__ . '/../../app/sources/item_restriction_logic.php';
require_once __DIR__ . '/../../app/sources/security_posture_logic.php';
require_once __DIR__ . '/../../app/sources/folder_cache_logic.php';
require_once __DIR__ . '/../../app/sources/role_access_logic.php';

$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database)) {
    throw new RuntimeException('Use a disposable teampass_test_* database.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
define('DB_HOST', ''); // ConfigManager must not read the settings of a local installation
define('DB_PREFIX', 'ws_auth_' . bin2hex(random_bytes(5)) . '_');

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

/** The fixture already owns a configured throwaway database connection. */
function loadClasses(string $className): void {}

/** Load the real shared folder queries without booting an HTTP installation. */
function loadFolderScopeQueries(): void
{
    $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/main.functions.php'));
    foreach (['securityPostureUserRoleIds', 'securityPostureAuthorizedFolderIds', 'securityPostureEditableFolderIds',
        'resolveFolderAccessTypes', 'resolveFolderAccessTypesByFolder',
        'getOwnPersonalFolderIds', 'getPersonalFolderIdsWithDescendants'] as $name) {
        $start = strpos($source, 'function ' . $name . '(');
        check($start !== false, 'A shared folder scope query is missing.');
        $end = strpos($source, "\n}", $start);
        check($end !== false, 'Could not load a shared folder scope query.');
        eval(substr($source, $start, $end + 2 - $start));
    }
}

final class AuthorizationTestSocket implements ConnectionInterface
{
    public int $resourceId = 1;
    public array $messages = [];
    public bool $closed = false;
    public ?Closure $onSend = null;
    public ?string $closeCause = null;
    public ?int $connectedAt = null;
    public ?int $lastPong = null;
    public string $remoteAddress = '127.0.0.1';
    public array $subscriptions = [];
    public Request $httpRequest;

    /** Keep only the test's authenticated identity in memory. */
    public function __construct(public array $userData) {}

    /** Capture dispatched metadata for assertions. */
    public function send(string $data): self
    {
        $this->messages[] = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
        return $this;
    }

    /** Record a server-initiated close. */
    public function close(int $code = 1000): void
    {
        $this->closed = true;
    }
}

$schema = [
    'users' => 'id INT PRIMARY KEY, login VARCHAR(100), name VARCHAR(100), lastname VARCHAR(100), admin TINYINT,
        read_only TINYINT DEFAULT 0, disabled TINYINT DEFAULT 0, personal_folder TINYINT DEFAULT 0, auth_type VARCHAR(16) DEFAULT "local",
        deleted_at INT NULL, key_tempo VARCHAR(100), session_end INT',
    'websocket_tokens' => 'id INT PRIMARY KEY AUTO_INCREMENT, user_id INT, token VARCHAR(64) UNIQUE, expires_at DATETIME, used TINYINT',
    'users_groups' => 'user_id INT, group_id INT',
    'users_roles' => 'user_id INT, role_id INT',
    'users_groups_forbidden' => 'user_id INT, group_id INT',
    'roles_values' => 'role_id INT, folder_id INT, type VARCHAR(10)',
    'nested_tree' => 'id INT PRIMARY KEY, title VARCHAR(100), parent_id INT, personal_folder TINYINT, nleft INT, nright INT',
    'items' => 'id INT PRIMARY KEY, id_tree INT, restricted_to VARCHAR(100)',
    'restriction_to_roles' => 'item_id INT, role_id INT',
    'items_edition' => 'item_id INT, user_id INT, timestamp INT',
    'misc' => 'type VARCHAR(100), intitule VARCHAR(100), valeur VARCHAR(100)',
    'api' => 'user_id INT, session_key VARCHAR(100), enabled TINYINT, allowed_folders TEXT, allowed_to_read TINYINT,
        allowed_to_create TINYINT, allowed_to_update TINYINT, allowed_to_delete TINYINT',
    'api_sessions' => 'jti VARCHAR(100), user_id INT, key_tempo VARCHAR(100), expires_at INT, revoked_at INT NULL',
    'api_tokens' => 'id INT PRIMARY KEY, user_id INT, expires_at INT NULL, purpose VARCHAR(32), revoked_at INT NULL',
    'kb' => 'id INT PRIMARY KEY, author_id INT, anyone_can_modify TINYINT, deleted_at INT NULL',
    'websocket_events' => 'id INT PRIMARY KEY AUTO_INCREMENT, event_type VARCHAR(32), target_type VARCHAR(32),
        target_id INT, payload TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        processed TINYINT DEFAULT 0, processed_at TIMESTAMP NULL, INDEX (processed, created_at)',
];

$testLog = tempnam(sys_get_temp_dir(), 'tp-ws-');
check(is_string($testLog), 'Could not create a temporary daemon log.');
try {
    foreach ($schema as $table => $columns) {
        DB::query('CREATE TABLE %l (' . $columns . ')', prefixTable($table));
    }
    loadFolderScopeQueries();
    $signingKey = bin2hex(random_bytes(32));
    $shortLogin = 'fixture-web-login';
    $apiLogin = 'fixture-api-login';
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'api_jwt_secret', 'valeur' => $signingKey]);
    DB::insert(prefixTable('users'), [
        'id' => 6, 'login' => 'fixture', 'name' => 'Test', 'lastname' => 'Editor', 'admin' => 0, 'personal_folder' => 1,
        'key_tempo' => $shortLogin, 'session_end' => time() + 180,
    ]);
    DB::insert(prefixTable('users'), ['id' => 7, 'login' => 'other', 'name' => 'Other', 'lastname' => 'Editor', 'admin' => 0]);
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'enable_pf_feature', 'valeur' => '1']);
    DB::insert(prefixTable('users_groups'), [['user_id' => 6, 'group_id' => 21], ['user_id' => 6, 'group_id' => 22]]);
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 6, 'group_id' => 22]);
    DB::insert(prefixTable('users_roles'), ['user_id' => 6, 'role_id' => 8]);
    DB::insert(prefixTable('roles_values'), [
        ['role_id' => 8, 'folder_id' => 23, 'type' => 'R'],
        ['role_id' => 8, 'folder_id' => 26, 'type' => 'W'],
    ]);
    DB::insert(prefixTable('nested_tree'), [
        ['id' => 24, 'title' => '7', 'parent_id' => 0, 'personal_folder' => 1, 'nleft' => 10, 'nright' => 13],
        ['id' => 26, 'title' => 'Nested', 'parent_id' => 24, 'personal_folder' => 0, 'nleft' => 11, 'nright' => 12],
        ['id' => 25, 'title' => '6', 'parent_id' => 0, 'personal_folder' => 1, 'nleft' => 14, 'nright' => 15],
    ]);
    DB::insert(prefixTable('items'), [
        ['id' => 11, 'id_tree' => 21, 'restricted_to' => ''],
        ['id' => 12, 'id_tree' => 21, 'restricted_to' => '7'],
    ]);
    DB::insert(prefixTable('items_edition'), [
        ['item_id' => 11, 'user_id' => 7, 'timestamp' => time()],
        ['item_id' => 12, 'user_id' => 7, 'timestamp' => time()],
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

    $folders = $auth->accessibleFolderIds($webSocketUser);
    sort($folders);
    check($folders === [21, 23, 25], 'Direct grants, role reads, personal containment or denials differ from HTTP.');
    $connections = new ConnectionManager($auth);
    $limiter = new RateLimiter();
    $logger = new Logger($testLog, 'error');
    $handler = new MessageHandler($connections, $limiter, $logger, $auth);
    $server = new WebSocketServer($connections, $auth, $handler, $limiter, $logger, []);
    $socket = new AuthorizationTestSocket($webSocketUser);
    $connections->addConnection(6, $socket);
    $snapshot = $handler->handle($socket, ['action' => 'subscribe', 'channel' => 'folder', 'data' => ['folder_id' => 21]]);
    check(array_column($snapshot['locked_items'], 'item_id') === [11], 'The lock snapshot exposed a restricted item.');
    $restrictedView = $handler->handle($socket, ['action' => 'start_item_view', 'data' => ['item_id' => 12]]);
    check($restrictedView['error_code'] === 'forbidden', 'A restricted item allowed consultation presence.');
    check($connections->broadcastToFolder(21, ['event' => 'item_updated', 'data' => ['item_id' => 11]]) === 1, 'A permitted item event was missed.');
    check($connections->broadcastToFolder(21, ['event' => 'item_updated', 'data' => ['item_id' => 12]]) === 0, 'A restricted item event was delivered.');
    check($auth->canRenewItemLock($webSocketUser, 11), 'The editor cannot renew an allowed item lease.');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'enable_kb', 'valeur' => '1']);
    DB::insert(prefixTable('kb'), ['id' => 31, 'author_id' => 6, 'anyone_can_modify' => 0]);
    check($auth->canRenewKbLock($webSocketUser, 31), 'A knowledge base author cannot renew their lease.');

    $extraSockets = [];
    for ($i = 2; $i <= 5; $i++) {
        $extra = new AuthorizationTestSocket($webSocketUser);
        $extra->resourceId = $i;
        $connections->addConnection(6, $extra);
        $connections->subscribeToFolder(6, 21, $extra);
        $extraSockets[] = $extra;
    }
    $event = ['event_type' => 'item_updated', 'target_type' => 'folder', 'target_id' => 21,
        'payload' => json_encode(['item_id' => 11, 'folder_id' => 21], JSON_THROW_ON_ERROR)];
    DB::insert(prefixTable('websocket_events'), array_fill(0, 20, $event));
    $producer = new MeekroDB(DB::$host, DB::$user, DB::$password, $database, DB::$port);
    $producer->query('SET SESSION innodb_lock_wait_timeout = 1');
    $socket->onSend = static function () use ($socket, $producer, $event): void {
        $socket->onSend = null;
        $producer->insert(prefixTable('websocket_events'), $event);
    };
    $queryCount = 0;
    $hook = DB::addHook('post_run', static function () use (&$queryCount): void {
        $queryCount++;
    });
    $broadcaster = new EventBroadcaster($connections, $logger, Loop::get(), []);
    $broadcaster->pollAndBroadcast();
    DB::removeHook('post_run', $hook);
    check($queryCount < 40, 'Permission queries scaled with the number of events or browser tabs.');
    foreach ($extraSockets as $extra) {
        check(count($extra->messages) === 20, 'The full batch did not reach a subscribed browser tab.');
        $connections->removeConnection($extra);
    }
    check((int) DB::queryFirstField('SELECT COUNT(*) FROM %l WHERE processed = 0', prefixTable('websocket_events')) === 1,
        'The concurrent producer could not enqueue during delivery, or its new event was already marked processed.');

    DB::query('DELETE FROM %l', prefixTable('websocket_events'));
    $failureAuth = new class(dirname(__DIR__, 2)) extends AuthValidator {
        public bool $fail = true;

        /** Simulate a retryable statement failure while the daemon still owns the queue mutex. */
        public function isConnectionAuthorized(array $data, ?array &$httpUser = null): bool
        {
            if ($this->fail && ($data['fixture_check_timed_out'] ?? false)) {
                throw new MeekroDBException('A controlled query failure', '', 1205);
            }
            return true;
        }
    };
    $delivery = new ConnectionManager($failureAuth);
    $healthy = new AuthorizationTestSocket(['user_id' => 6]);
    $healthy->resourceId = 51;
    $firstRecipient = new AuthorizationTestSocket(['user_id' => 7]);
    $firstRecipient->resourceId = 52;
    $delayedRecipient = new AuthorizationTestSocket(['user_id' => 7, 'fixture_check_timed_out' => true]);
    $delayedRecipient->resourceId = 53;
    $delivery->addConnection(6, $healthy);
    $delivery->addConnection(7, $firstRecipient);
    $delivery->addConnection(7, $delayedRecipient);
    foreach ([6, 7, 6] as $position => $target) {
        DB::insert(prefixTable('websocket_events'), [
            'event_type' => 'task_completed', 'target_type' => 'user', 'target_id' => $target,
            'payload' => json_encode(['position' => $position], JSON_THROW_ON_ERROR),
        ]);
    }
    $retryBroadcaster = new EventBroadcaster($delivery, $logger, Loop::get(), []);
    $retryBroadcaster->pollAndBroadcast();
    $retryBroadcaster->pollAndBroadcast();
    check(array_column(array_column($healthy->messages, 'data'), 'position') === [0, 2],
        'A failed authorization lookup repeated a sent event or blocked a later event.');
    check($firstRecipient->messages === [] && $delayedRecipient->messages === [],
        'Part of an event was sent before all its authorization checks succeeded.');
    check((int) DB::queryFirstField(
        'SELECT COUNT(*) FROM %l WHERE processed = 0 AND processed_at > NOW()', prefixTable('websocket_events')
    ) === 1, 'The failed event was not deferred.');
    $failureAuth->fail = false;
    DB::query('UPDATE %l SET processed_at = NOW() WHERE processed = 0', prefixTable('websocket_events'));
    $retryBroadcaster->pollAndBroadcast();
    check(count($firstRecipient->messages) === 1 && count($delayedRecipient->messages) === 1,
        'The deferred event did not reach each recipient once after the authorization check recovered.');
    check(count($healthy->messages) === 2, 'The retry repeated an already processed event.');

    $connectionId = (int) DB::queryFirstField('SELECT CONNECTION_ID()');
    $producer->query('KILL CONNECTION %i', $connectionId);
    $incoming = new AuthorizationTestSocket([]);
    $incoming->httpRequest = new Request('GET', 'http://localhost/ws?token=' . rawurlencode($reconnectToken));
    $server->onOpen($incoming);
    check($incoming->closed && $incoming->messages[0]['error_code'] === 'auth_unavailable',
        'A client opening a valid session during a database interruption received a permanent refusal.');
    $connectionId = (int) DB::queryFirstField('SELECT CONNECTION_ID()');
    $producer->query('KILL CONNECTION %i', $connectionId);
    check($server->recheckConnection($socket) === null && !$socket->closed, 'A lost database connection revoked a valid session.');
    check($server->recheckConnection($socket) === true, 'The same socket did not recover on a new database connection.');
    DB::update(prefixTable('users'), ['session_end' => time() + 600], 'id = %i', 6);
    check($server->recheckConnection($socket) === true, 'The extended HTTP session was refused.');
    $refresh = $socket->messages[array_key_last($socket->messages)];
    check($refresh['type'] === 'connected' && resolveWebSocketSessionToken($refresh['reconnect_token']) !== null,
        'The active socket did not receive a valid replacement credential.');
    DB::query('UPDATE %l SET expires_at = NOW() WHERE token = %s', prefixTable('websocket_tokens'),
        hash_hmac('sha256', $reconnectToken, $shortLogin));
    check(resolveWebSocketSessionToken($reconnectToken) === null && $auth->validateFromToken($refresh['reconnect_token']) !== null,
        'The replacement fails once the original reconnect credential expires.');

    // The daemon outlives a settings change: the multi-role rule must come from the settings it passes.
    DB::insert(prefixTable('users_roles'), ['user_id' => 6, 'role_id' => 10]);
    DB::insert(prefixTable('roles_values'), ['role_id' => 10, 'folder_id' => 23, 'type' => 'W']);
    check(!in_array(23, securityPostureEditableFolderIds(6, []), true), 'The restrictive multi-role rule was not applied.');
    check(in_array(23, securityPostureEditableFolderIds(6, ['roles_access_resolution' => 'permissive']), true),
        'A changed multi-role rule was ignored by a running process.');
    DB::delete(prefixTable('users_roles'), 'user_id = %i AND role_id = %i', 6, 10);

    $connections->startItemView($socket, 21, 11);
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 6, 'group_id' => 21]);
    $connections->refreshUserFolderAccess(6);
    check($connections->getFolderSubscribers(21) === [], 'Revoked folder access retained an active subscription.');
    check($connections->getItemViewers(21, 11) === [], 'Revoked folder access retained consultation presence.');
    DB::update(prefixTable('users'), ['read_only' => 1], 'id = %i', 6);
    check($auth->canAccessFolder($webSocketUser, 23), 'A read-only account lost its collaboration read scope.');
    check(!$auth->canRenewItemLock($webSocketUser, 11), 'A read-only account could renew an editing lease.');
    check(!$auth->canRenewKbLock($webSocketUser, 31), 'A read-only account could renew a knowledge base lease.');
    DB::update(prefixTable('users'), ['admin' => 1], 'id = %i', 6);
    check($auth->accessibleFolderIds($webSocketUser) === [], 'An administrator was assigned vault folder access.');
    check($handler->handle($socket, ['action' => 'get_stats'])['type'] === 'stats', 'An active administrator could not read daemon statistics.');
    DB::update(prefixTable('users'), ['admin' => 0], 'id = %i', 6);
    check($handler->handle($socket, ['action' => 'get_stats'])['error_code'] === 'forbidden', 'A demoted account retained daemon statistics access.');

    DB::update(prefixTable('users'), ['key_tempo' => '', 'session_end' => 0], 'id = %i', 6);
    check(!$auth->isConnectionAuthorized($webSocketUser), 'Logout did not invalidate the registered web principal.');
    check(resolveWebSocketSessionToken($reconnectToken) === null, 'Logout did not invalidate the reconnect credential.');
    check($connections->broadcastToUser(6, ['event' => 'task_completed']) === 0, 'A logged-out socket received a targeted event.');
    DB::update(prefixTable('users'), ['key_tempo' => 'fixture-next-login', 'session_end' => time() + 180], 'id = %i', 6);
    check(resolveWebSocketSessionToken($token) === null, 'A later web login revived an earlier credential.');

    $jwt = JWT::encode(['id' => 6, 'aud' => 'teampass-api', 'jti' => 'fixture', 'exp' => time() + 180, 'key_tempo' => $apiLogin], $signingKey, 'HS256');
    $apiSocketUser = $auth->validateFromJwt($jwt);
    check($apiSocketUser !== null && $auth->isConnectionAuthorized($apiSocketUser), 'A current REST JWT could not establish a socket.');
    check($auth->accessibleFolderIds($apiSocketUser) === [], 'Missing folder scope granted access.');
    $claims = ['id' => 6, 'aud' => 'teampass-api', 'jti' => 'fixture', 'exp' => time() + 180, 'key_tempo' => $apiLogin];
    $login = static fn (mixed $scope) => $auth->validateFromJwt(
        JWT::encode($claims + ['allowed_folders' => $scope], $signingKey, 'HS256')
    );
    $apiSocketUser = $login('');
    $bearer = JWT::encode($claims + ['allowed_folders' => '23'], $signingKey, 'HS256');
    $headerSocket = new AuthorizationTestSocket([]);
    $headerSocket->resourceId = 19;
    $headerSocket->httpRequest = new Request('GET', 'https://localhost/ws', ['Authorization' => 'Bearer ' . $bearer]);
    $server->onOpen($headerSocket);
    check(!$headerSocket->closed && $headerSocket->messages[0]['type'] === 'connected'
        && $auth->accessibleFolderIds($headerSocket->userData) === [23]
        && !$headerSocket->httpRequest->hasHeader('Authorization'), 'Bearer handshake lost its scope or retained credentials.');
    $server->onClose($headerSocket);
    $ambiguous = new AuthorizationTestSocket([]);
    $ambiguous->httpRequest = new Request('GET', 'https://localhost/ws?token=' . $bearer, ['Authorization' => 'Bearer invalid']);
    $server->onOpen($ambiguous);
    check($ambiguous->closed && $ambiguous->messages[0]['error_code'] === 'auth_failed', 'Mixed credentials were accepted.');
    foreach (['api' => 1, 'device_pairing_schema' => 3, 'extension_token_all_auth_types' => 1] as $setting => $value) {
        DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => $setting, 'valeur' => $value]);
    }
    DB::insert(prefixTable('api_tokens'), ['id' => 91, 'user_id' => 6, 'purpose' => 'legacy']);
    $patJwt = JWT::encode($claims + ['allowed_folders' => '23', 'extension_token_id' => 91], $signingKey, 'HS256');
    $pat = $auth->validateFromJwt($patJwt);
    check($pat !== null && $auth->accessibleFolderIds($pat) === [23], 'Extension PAT scope was lost.');
    DB::update(prefixTable('api_tokens'), ['expires_at' => time()], 'id = %i', 91);
    check(!$auth->isConnectionAuthorized($pat), 'An expired PAT retained delivery.');
    DB::delete(prefixTable('api_tokens'), 'id = %i', 91);
    check($auth->validateFromJwt($patJwt) === null && !$auth->isConnectionAuthorized($pat), 'A deleted PAT retained access.');
    check($auth->isConnectionAuthorized($apiSocketUser), 'Deleting a PAT revoked an unrelated key login.');
    $apiSocket = new AuthorizationTestSocket($apiSocketUser);
    $apiSocket->resourceId = 20;
    $limited = new AuthorizationTestSocket($login('23'));
    $limited->resourceId = 21;
    $apiConnections = new ConnectionManager($auth);
    $apiHandler = new MessageHandler($apiConnections, new RateLimiter(), $logger, $auth);
    $subscribe = static fn ($client, int $folder) => $apiHandler->handle($client, [
        'action' => 'subscribe', 'channel' => 'folder', 'data' => ['folder_id' => $folder],
    ]);
    foreach ([$apiSocket, $limited] as $client) {
        $apiConnections->addConnection(6, $client);
        check($subscribe($client, 23)['status'] === 'success', 'A role-granted shared folder was refused.');
    }
    check($subscribe($apiSocket, 25)['status'] === 'success', 'The personal root was refused.');
    foreach ([21, 22, 24, 26] as $denied) {
        check($subscribe($apiSocket, $denied)['error_code'] === 'forbidden', 'A denied or foreign folder was exposed.');
    }
    check($subscribe($limited, 25)['error_code'] === 'forbidden', 'A signed limit was ignored.');
    DB::update(prefixTable('items'), ['id_tree' => 23], 'id = %i', 11);
    $update = ['event' => 'item_updated', 'data' => ['item_id' => 11, 'folder_id' => 23]];
    check($apiConnections->broadcastToFolder(23, $update) === 2, 'Authorized API recipients missed an update.');
    check($apiConnections->broadcastToFolder(23, ['event' => 'item_moved', 'data' => [
        'item_id' => 11, 'from_folder_id' => 22, 'to_folder_id' => 23,
    ]]) === 0, 'A move disclosed a denied source folder.');
    DB::update(prefixTable('items'), ['id_tree' => 25], 'id = %i', 11);
    $apiConnections->beginDeliveryBatch([11]);
    check($apiConnections->broadcastToFolder(23, $update) === 1 && count($limited->messages) === 1,
        'A stale event disclosed an item moved beyond the second JWT scope.');
    $apiConnections->endDeliveryBatch();
    DB::update(prefixTable('items'), ['id_tree' => 23], 'id = %i', 11);
    $apiConnections->broadcastToFolder(23, ['event' => 'item_copied', 'data' => ['new_item_id' => 11, 'item_id' => 12]]);
    check(end($limited->messages)['data'] === ['new_item_id' => 11], 'The copied item exposed its source.');
    $apiConnections->broadcastToUser(6, ['event' => 'folder_permission_changed', 'data' => ['folders' => [22, 23]]]);
    check(end($limited->messages)['data'] === [], 'A role edit disclosed folders beyond the token scope.');
    DB::update(prefixTable('api'), ['allowed_folders' => '25'], 'user_id = %i', 6);
    check($apiConnections->broadcastToFolder(23, $update) === 0, 'A live API limit was ignored.');
    check($auth->accessibleFolderIds($limited->userData) === [], 'Disjoint limits granted access.');
    DB::update(prefixTable('api'), ['allowed_folders' => '', 'allowed_to_read' => 0], 'user_id = %i', 6);
    check($apiConnections->broadcastToFolder(23, $update) === 0, 'A revoked read right retained delivery.');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = %i', 6);
    DB::delete(prefixTable('users_roles'), 'user_id = %i', 6);
    check($apiConnections->broadcastToFolder(23, $update) === 0, 'A removed role retained delivery.');
    DB::update(prefixTable('api_sessions'), ['expires_at' => time()], 'jti = %s', 'fixture');
    check(!$auth->isConnectionAuthorized($apiSocketUser), 'An expired API session remained active.');
    DB::update(prefixTable('api_sessions'), ['expires_at' => time() + 180], 'jti = %s', 'fixture');
    DB::update(prefixTable('api_sessions'), ['revoked_at' => time()], 'jti = %s', 'fixture');
    check(!$auth->isConnectionAuthorized($apiSocketUser), 'A revoked JWT remained valid for a registered socket.');
    check($auth->validateFromJwt($jwt) === null, 'A revoked JWT could establish a new socket.');

    echo "WebSocket session recovery, renewal, access and presence checks passed ($queryCount queries for 20 events and 5 tabs).\n";
} finally {
    unlink($testLog);
    foreach (array_keys($schema) as $table) {
        DB::query('DROP TABLE IF EXISTS %l', prefixTable($table));
    }
}
