<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Load the same live HTTP session markers used by authenticated controllers. */
function webSocketActiveHttpUser(int $userId): ?array
{
    return DB::queryFirstRow(
        'SELECT id, login, name, lastname, admin, read_only, key_tempo, session_end FROM %l'
        . ' WHERE id = %i AND disabled = 0 AND deleted_at IS NULL AND session_end > %i AND key_tempo <> %s',
        prefixTable('users'),
        $userId,
        time(),
        ''
    );
}

/** Issue an opaque 64-character credential tied to one current HTTP login. */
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
        hash_hmac('sha256', $token, (string) $user['key_tempo']),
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
    $user = $userId > 0 ? webSocketActiveHttpUser($userId) : null;
    if ($user === null) {
        return null;
    }

    $tokenId = DB::queryFirstField(
        'SELECT id FROM %l WHERE user_id = %i AND token = %s AND used = 0 AND expires_at > NOW()',
        prefixTable('websocket_tokens'),
        $userId,
        hash_hmac('sha256', $token, (string) $user['key_tempo'])
    );

    return $tokenId === null ? null : $user;
}
