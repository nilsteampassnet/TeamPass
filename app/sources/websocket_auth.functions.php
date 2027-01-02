<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// An account several people share is checked against the web sessions registry
require_once __DIR__ . '/web_sessions.functions.php';

/** Load the same live HTTP session markers used by authenticated controllers. */
function webSocketActiveHttpUser(int $userId): ?array
{
    return DB::queryFirstRow(
        'SELECT id, login, name, lastname, key_tempo, session_end, ' . TP_WEB_SESSION_USER_COLUMNS . ' FROM %l'
        . ' WHERE id = %i AND disabled = 0 AND deleted_at IS NULL AND session_end > %i AND key_tempo <> %s',
        prefixTable('users'),
        $userId,
        time(),
        ''
    );
}

/**
 * The HTTP sessions a WebSocket may stand on, for one account.
 *
 * One for an account a single person uses: the account itself. For an account several people
 * share, one per session open now, each with its own end: a socket, and the credential it
 * reconnects with, belong to one of them and die with it, not with the account.
 *
 * @return array<int, array<string, mixed>> Rows of webSocketActiveHttpUser(), with `web_session_id` (null unless shared)
 */
function webSocketHttpSessions(int $userId): array
{
    $user = webSocketActiveHttpUser($userId);
    if ($user === null) {
        return [];
    }
    if (tpWebSessionConcurrencyAllowedForRow($user) === false) {
        // An epoch left on an account that may no longer be shared opens nothing, as over HTTP
        return webSessionMarkerIsEpoch((string) $user['key_tempo']) ? [] : [$user + ['web_session_id' => null]];
    }

    return array_map(
        static fn (array $open): array => ['session_end' => $open['ends'], 'web_session_id' => $open['id']] + $user,
        tpWebSessionList($userId)
    );
}

/**
 * The HTTP session a socket stands on, if it is still open.
 *
 * @param int      $userId       Account
 * @param int|null $webSessionId Its session in the registry, for a shared account
 */
function webSocketHttpSession(int $userId, ?int $webSessionId): ?array
{
    foreach (webSocketHttpSessions($userId) as $session) {
        if ($session['web_session_id'] === null || $session['web_session_id'] === $webSessionId) {
            return $session;
        }
    }

    return null;
}

/** Secret that keys the stored verifier of a credential: the marker of the account, and the session when it is shared. */
function webSocketTokenSecret(array $session): string
{
    return (string) $session['key_tempo'] . (isset($session['web_session_id']) ? '|' . (int) $session['web_session_id'] : '');
}

/** Issue an opaque 64-character credential tied to one current HTTP login, as webSocketHttpSession() returns it. */
function issueWebSocketSessionToken(array $user, int $validitySeconds): ?string
{
    $userId = (int) $user['id'];
    $validitySeconds = min($validitySeconds, (int) $user['session_end'] - time());
    if ($validitySeconds <= 0 || $userId <= 0 || $userId > 0xffffffff || empty($user['key_tempo'])) {
        return null;
    }

    // The prefix locates the HTTP principal. The database stores only the
    // keyed verifier, so changing the HTTP session key invalidates every token.
    $token = sprintf('%08x', $userId) . bin2hex(random_bytes(28));
    DB::query(
        'INSERT INTO %l (user_id, token, expires_at, used) VALUES (%i, %s, DATE_ADD(NOW(), INTERVAL %i SECOND), 0)',
        prefixTable('websocket_tokens'),
        $userId,
        hash_hmac('sha256', $token, webSocketTokenSecret($user)),
        $validitySeconds
    );
    return $token;
}

/** Resolve a valid WebSocket credential to its current HTTP principal. */
function resolveWebSocketSessionToken(string $token): ?array
{
    if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
        return null;
    }
    $userId = (int) hexdec(substr($token, 0, 8));
    // One candidate, or one per person signed in with a shared account: the verifier tells which
    $sessions = [];
    foreach ($userId > 0 ? webSocketHttpSessions($userId) : [] as $session) {
        $sessions[hash_hmac('sha256', $token, webSocketTokenSecret($session))] = $session;
    }
    if ($sessions === []) {
        return null;
    }

    $verifier = DB::queryFirstField(
        'SELECT token FROM %l WHERE user_id = %i AND token IN %ls AND used = 0 AND expires_at > NOW()',
        prefixTable('websocket_tokens'),
        $userId,
        array_map('strval', array_keys($sessions))
    );

    return $verifier === null ? null : $sessions[(string) $verifier];
}
