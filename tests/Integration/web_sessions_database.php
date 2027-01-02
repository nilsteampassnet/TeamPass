<?php

declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Shared accounts against a real database: the registry DDL of the installer, the epoch of the
// account, one session leaving without the others, the "disconnect everybody" paths and the
// fallback of an account that is no longer eligible.
require_once __DIR__ . '/../../app/vendor/autoload.php';
require_once __DIR__ . '/../../app/sources/web_sessions.functions.php';
require_once __DIR__ . '/../../app/sources/websocket_auth.functions.php';

use TeampassWebSocket\AuthValidator;

$database = (string) getenv('TEAMPASS_TEST_DB');
if (preg_match('/^teampass_test_[a-z0-9_]+$/', $database) !== 1) {
    throw new RuntimeException('Use a disposable teampass_test_* database.');
}
DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
$GLOBALS['web_sessions_test_prefix'] = 'websessions_' . bin2hex(random_bytes(4)) . '_';

/** Isolate every fixture table from every other test or installation. */
function prefixTable(string $table): string
{
    return $GLOBALS['web_sessions_test_prefix'] . $table;
}

function sharedCheck(bool $condition, string $message): void
{
    if ($condition === false) {
        throw new RuntimeException($message);
    }
}

/** The users row as PerformChecks and core.php read it. */
function sharedAccount(int $id = 7): array
{
    return (array) DB::queryFirstRow(
        'SELECT key_tempo, session_end, ' . TP_WEB_SESSION_USER_COLUMNS . ' FROM ' . prefixTable('users') . ' WHERE id = %i',
        $id
    );
}

function sharedOpens(string $key, int $id = 7): bool
{
    return tpWebSessionKeyMatches($id, $key, sharedAccount($id));
}

$tables = ['users', 'misc', 'web_sessions', 'log_items_web_sessions', 'websocket_tokens'];
try {
    DB::query('CREATE TABLE ' . prefixTable('websocket_tokens') . ' (id INT PRIMARY KEY AUTO_INCREMENT, user_id INT, token VARCHAR(64) UNIQUE,
        expires_at DATETIME, used TINYINT) ENGINE=InnoDB');
    DB::query('CREATE TABLE ' . prefixTable('users') . ' (id INT PRIMARY KEY, login VARCHAR(50) DEFAULT "shared", name VARCHAR(50) DEFAULT "",
        lastname VARCHAR(50) DEFAULT "", disabled INT DEFAULT 0, deleted_at INT NULL, key_tempo VARCHAR(100), timestamp VARCHAR(30),
        session_end VARCHAR(30), admin INT DEFAULT 0, gestionnaire INT DEFAULT 0, can_manage_all_users INT DEFAULT 0,
        can_manage_lapr INT DEFAULT 0, read_only INT DEFAULT 0, allow_concurrent_sessions INT DEFAULT 0) ENGINE=InnoDB');
    DB::query('CREATE TABLE ' . prefixTable('misc') . ' (type VARCHAR(32), intitule VARCHAR(64), valeur TEXT) ENGINE=InnoDB');
    DB::query(webSessionsSchemaSql(prefixTable('web_sessions')));
    DB::query(webSessionsLogLinkSchemaSql(prefixTable('log_items_web_sessions')));
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'concurrent_web_sessions_enabled', 'valeur' => '1']);
    DB::insert(prefixTable('users'), ['id' => 7, 'key_tempo' => '', 'session_end' => '', 'read_only' => 1, 'allow_concurrent_sessions' => 1]);
    DB::insert(prefixTable('users'), ['id' => 8, 'key_tempo' => 'single-key', 'session_end' => (string) (time() + 600)]);
    $now = time();

    // An account one person uses at a time keeps the plain comparison, and never reads the registry
    sharedCheck(sharedOpens('single-key', 8), 'A single-session account lost its session');
    sharedCheck(sharedOpens('other-key', 8) === false, 'A single-session account accepted a foreign key');

    // Two people sign in: one epoch, two rows, the account ends with the later of them
    $a = tpWebSessionRegister(7, 'key-a', $now + 600, '192.0.2.10', 'Mozilla/5.0 (Windows NT 10.0) Firefox/140.0');
    $epoch = sharedAccount()['key_tempo'];
    sharedCheck(webSessionMarkerIsEpoch((string) $epoch), 'The account does not hold an epoch');
    $b = tpWebSessionRegister(7, 'key-b', $now + 1200, '192.0.2.11', 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0 Safari/537.36');
    sharedCheck(sharedAccount()['key_tempo'] === $epoch, 'A second sign-in changed the epoch: the first person is signed out');
    sharedCheck((int) sharedAccount()['session_end'] === $now + 1200, 'The account does not end with its latest session');
    sharedCheck(sharedOpens('key-a') && sharedOpens('key-b'), 'Two people cannot be signed in at once');
    sharedCheck(sharedOpens('key-c') === false && sharedOpens((string) $epoch) === false, 'An unknown key, or the epoch itself, opened the account');
    sharedCheck(count(tpWebSessionList(7)) === 2 && tpWebSessionList(7)[0]['id'] === $b['id'], 'Open sessions are not listed, the most recent first');
    sharedCheck(strpos((string) json_encode(DB::query('SELECT * FROM ' . prefixTable('web_sessions'))), 'key-a') === false, 'The registry stores a session key');

    // The history line of each person is signed by their own session
    DB::insert(prefixTable('log_items_web_sessions'), ['log_increment_id' => 501, 'web_session_id' => $a['id']]);
    DB::insert(prefixTable('log_items_web_sessions'), ['log_increment_id' => 502, 'web_session_id' => $b['id']]);
    $signed = tpWebSessionsOfLogs([501, 502, 503]);
    sharedCheck($signed === [501 => '192.0.2.10, Firefox, Windows', 502 => '192.0.2.11, Chrome, Linux'], 'History lines are not told apart by session');

    // Extending one session moves its own end, and the end of the account with it
    tpWebSessionExtend(7, 'key-a', $now + 1800);
    sharedCheck((int) sharedAccount()['session_end'] === $now + 1800, 'Extending a session did not move the end of the account');

    // One person leaves: the other stays, the account ends with who is left
    tpWebSessionRelease(7, 'key-a', 'logout');
    sharedCheck(sharedOpens('key-a') === false && sharedOpens('key-b'), 'A sign-out signed the other person out, or nobody');
    sharedCheck((int) sharedAccount()['session_end'] === $now + 1200 && sharedAccount()['key_tempo'] === $epoch, 'The account did not fall back on the session left');

    // An administrator closes one session by its id; a second time is told apart
    $c = tpWebSessionRegister(7, 'key-c', $now + 900, '192.0.2.12', '');
    sharedCheck(tpWebSessionClose(7, $c['id']) === true && tpWebSessionClose(7, $c['id']) === false, 'Closing one session is not reported once');
    sharedCheck(tpWebSessionClose(8, $b['id']) === false && sharedOpens('key-b'), 'A session was closed through another account');
    sharedCheck(sharedOpens('key-c') === false && sharedOpens('key-b'), 'Closing one session closed another');

    // The last person leaves: the account is offline, the next sign-in starts a new epoch
    tpWebSessionRelease(7, 'key-b', 'expired');
    sharedCheck(sharedAccount()['key_tempo'] === '' && sharedAccount()['session_end'] === '', 'The account stayed online with nobody signed in');
    tpWebSessionRegister(7, 'key-d', $now + 600, '192.0.2.13', '');
    $second = sharedAccount()['key_tempo'];
    sharedCheck($second !== $epoch && sharedOpens('key-d') && sharedOpens('key-b') === false, 'A new epoch revived a former session');

    // "Disconnect everybody" clears the marker, as everywhere in TeamPass: nobody is left, for good
    tpWebSessionRegister(7, 'key-e', $now + 600, '192.0.2.14', '');
    DB::update(prefixTable('users'), ['key_tempo' => '', 'timestamp' => '', 'session_end' => ''], 'id = %i', 7);
    sharedCheck(sharedOpens('key-d') === false && sharedOpens('key-e') === false, 'Clearing the marker left a session open');
    tpWebSessionRegister(7, 'key-f', $now + 600, '192.0.2.15', '');
    sharedCheck(sharedOpens('key-f') && sharedOpens('key-d') === false && sharedOpens('key-e') === false, 'A disconnected session came back with the next sign-in');

    // A session of a former epoch closing itself does not touch who holds the account since
    tpWebSessionRelease(7, 'key-e', 'expired');
    sharedCheck(sharedOpens('key-f'), 'A former session signed the current one out');

    // No longer eligible (rule off, not read-only, promoted): back to the comparison, which an epoch never passes
    DB::update(prefixTable('misc'), ['valeur' => '0'], 'intitule = %s', 'concurrent_web_sessions_enabled');
    sharedCheck(sharedOpens('key-f') === false, 'Turning the rule off left a shared session open');
    DB::update(prefixTable('misc'), ['valeur' => '1'], 'intitule = %s', 'concurrent_web_sessions_enabled');
    sharedCheck(sharedOpens('key-f'), 'The rule back on did not restore the session');
    foreach (['read_only' => 0, 'gestionnaire' => 1, 'admin' => 1] as $column => $value) {
        DB::update(prefixTable('users'), [$column => $value], 'id = %i', 7);
        sharedCheck(sharedOpens('key-f') === false && tpWebSessionConcurrencyAllowedForRow(sharedAccount()) === false, 'An ineligible account kept several sessions: ' . $column);
        DB::update(prefixTable('users'), [$column => $column === 'read_only' ? 1 : 0], 'id = %i', 7);
    }

    // The account then used by one person: a former shared session closing itself leaves it alone
    DB::update(prefixTable('users'), ['allow_concurrent_sessions' => 0, 'key_tempo' => 'plain-key', 'session_end' => (string) ($now + 600)], 'id = %i', 7);
    tpWebSessionRelease(7, 'key-f', 'expired');
    sharedCheck(sharedAccount()['key_tempo'] === 'plain-key' && sharedOpens('plain-key'), 'A former shared session signed the single session out');
    DB::update(prefixTable('users'), ['allow_concurrent_sessions' => 1, 'key_tempo' => '', 'session_end' => ''], 'id = %i', 7);

    // An expired row no longer opens anything, and no longer holds the account online
    tpWebSessionRegister(7, 'key-g', $now + 600, '192.0.2.16', '');
    DB::update(prefixTable('web_sessions'), ['expires_at' => $now - 1], 'key_hash = %s', webSessionKeyHash('key-g'));
    sharedCheck(sharedOpens('key-g') === false && tpWebSessionList(7) === [], 'An expired session is still open');

    // WebSocket: a credential and a socket stand on the session of one person, and end with it alone
    $wa = tpWebSessionRegister(7, 'ws-a', $now + 300, '192.0.2.30', '');
    $wb = tpWebSessionRegister(7, 'ws-b', $now + 900, '192.0.2.31', '');
    $sessionA = webSocketHttpSession(7, $wa['id']);
    $sessionB = webSocketHttpSession(7, $wb['id']);
    sharedCheck($sessionA !== null && $sessionB !== null && (int) $sessionA['session_end'] === $now + 300, 'A socket does not end with its own session');
    sharedCheck(webSocketHttpSession(7, null) === null && webSocketHttpSession(7, $c['id']) === null, 'A socket stood on no session, or on a closed one');
    $tokenA = (string) issueWebSocketSessionToken($sessionA, 300);
    $tokenB = (string) issueWebSocketSessionToken($sessionB, 300);
    sharedCheck(resolveWebSocketSessionToken($tokenA)['web_session_id'] === $wa['id'] && resolveWebSocketSessionToken($tokenB)['web_session_id'] === $wb['id'], 'A credential does not name its session');
    $auth = new AuthValidator(dirname(__DIR__, 2));
    $socketA = $auth->validateFromToken($tokenA);
    $socketB = $auth->validateFromToken($tokenB);
    sharedCheck($socketA['web_session_id'] === $wa['id'] && $socketA['shared_account'] === true && $socketA['reconnect_session_end'] === $now + 300, 'A socket does not carry its session');
    sharedCheck($auth->isConnectionAuthorized($socketA) && $auth->isConnectionAuthorized($socketB), 'Two people of a shared account cannot both hold a socket');
    $unbound = (string) issueWebSocketSessionToken(webSocketActiveHttpUser(7), 300);
    sharedCheck(resolveWebSocketSessionToken($unbound) === null, 'A credential bound to no session opened a shared account');
    tpWebSessionClose(7, $wa['id']);
    sharedCheck($auth->isConnectionAuthorized($socketA) === false, 'Closing a session left its socket open');
    sharedCheck(resolveWebSocketSessionToken($tokenA) === null && resolveWebSocketSessionToken((string) $socketA['reconnect_token']) === null, 'Closing a session left its credentials valid');
    sharedCheck($auth->isConnectionAuthorized($socketB) && resolveWebSocketSessionToken((string) $socketB['reconnect_token']) !== null, 'Closing a session closed the socket of somebody else');
    DB::update(prefixTable('users'), ['read_only' => 0], 'id = %i', 7);
    sharedCheck($auth->isConnectionAuthorized($socketB) === false, 'An account that may no longer be shared kept its sockets');
    DB::update(prefixTable('users'), ['read_only' => 1], 'id = %i', 7);
    DB::update(prefixTable('users'), ['key_tempo' => '', 'timestamp' => '', 'session_end' => ''], 'id = %i', 7);
    sharedCheck($auth->isConnectionAuthorized($socketB) === false && resolveWebSocketSessionToken($tokenB) === null, 'Disconnecting everybody left a socket open');

    // The limit counts the sessions open now
    for ($i = 0; $i < TP_WEB_SESSION_MAX_PER_ACCOUNT; $i++) {
        sharedCheck(tpWebSessionLimitReached(7) === false, 'The limit was reached too early');
        tpWebSessionRegister(7, 'key-many-' . $i, $now + 600, '192.0.2.20', '');
    }
    sharedCheck(tpWebSessionLimitReached(7) === true, 'The limit of sessions is not enforced');

    // Purging the account forgets its sessions and what tied the history to them
    tpWebSessionsForget(7);
    sharedCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('web_sessions')) === 0
        && (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('log_items_web_sessions')) === 0, 'A purged account left sessions behind');

    echo "OK: shared account epoch, single sign-out, administrator close, sockets per session, disconnect-all, fallback, limit and purge\n";
} finally {
    foreach ($tables as $table) {
        DB::query('DROP TABLE IF EXISTS ' . prefixTable($table));
    }
}
