<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      web_sessions.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2027 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;

require_once __DIR__ . '/web_sessions_logic.php';

// Registry of the web sessions of shared accounts. For such an account users.key_tempo holds an
// epoch shared by everybody signed in, and each session has its own row here. Clearing
// users.key_tempo, as every "disconnect" of TeamPass does, still ends all of them at once.
//
// Also loaded by the WebSocket daemon: no session access outside tpWebSessionCurrentId(), and
// the switch is read from the database at each call, never from a cache.

/** Setting concurrent_web_sessions_enabled, as it is now. */
function tpConcurrentWebSessionsEnabled(): bool
{
    return (string) DB::queryFirstField(
        'SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
        'admin',
        'concurrent_web_sessions_enabled'
    ) === '1';
}

/**
 * Whether several people may be signed in at once with this account.
 *
 * An account without the flag never reads the setting: the others pay nothing.
 *
 * @param array<string,mixed> $userRow Columns of TP_WEB_SESSION_USER_COLUMNS
 */
function tpWebSessionConcurrencyAllowedForRow(array $userRow): bool
{
    if ((int) ($userRow['allow_concurrent_sessions'] ?? 0) !== 1) {
        return false;
    }

    return webSessionConcurrencyAllowed($userRow, tpConcurrentWebSessionsEnabled());
}

/**
 * Does this session key still open the account?
 *
 * The key of a single-session account is users.key_tempo itself. A shared account is looked up
 * in the registry; once it is no longer eligible it falls back to the comparison, which an
 * epoch never passes.
 *
 * @param int                 $userId     Account
 * @param string              $sessionKey Key held by the PHP session
 * @param array<string,mixed> $userRow    key_tempo and the columns of TP_WEB_SESSION_USER_COLUMNS
 */
function tpWebSessionKeyMatches(int $userId, string $sessionKey, array $userRow): bool
{
    $marker = (string) ($userRow['key_tempo'] ?? '');
    if ($sessionKey === '' || $marker === '') {
        return false;
    }
    if (tpWebSessionConcurrencyAllowedForRow($userRow) === false) {
        return hash_equals($marker, $sessionKey);
    }

    $row = DB::queryFirstRow(
        'SELECT id, epoch_hash, expires_at, revoked_at, last_seen_at
        FROM ' . prefixTable('web_sessions') . '
        WHERE key_hash = %s AND user_id = %i',
        webSessionKeyHash($sessionKey),
        $userId
    );
    $now = time();
    if (webSessionRowIsLive($row, $marker, $now) === false) {
        return false;
    }
    if (webSessionShouldTouch(isset($row['last_seen_at']) ? (int) $row['last_seen_at'] : null, $now) === true) {
        DB::update(prefixTable('web_sessions'), ['last_seen_at' => $now], 'id = %i', (int) $row['id']);
    }

    return true;
}

/**
 * Sessions open now on a shared account, the most recent first.
 *
 * @param int $userId Account
 *
 * @return array<int, array{id:int, since:int, seen:int, ends:int, ip:string, agent:string}>
 */
function tpWebSessionList(int $userId): array
{
    $marker = (string) DB::queryFirstField('SELECT key_tempo FROM ' . prefixTable('users') . ' WHERE id = %i', $userId);
    if (webSessionMarkerIsEpoch($marker) === false) {
        return [];
    }

    return array_map(static fn (array $row): array => [
        'id' => (int) $row['id'],
        'since' => (int) $row['created_at'],
        'seen' => (int) ($row['last_seen_at'] ?? $row['created_at']),
        'ends' => (int) $row['expires_at'],
        'ip' => (string) $row['ip_address'],
        'agent' => (string) $row['user_agent'],
    ], DB::query(
        'SELECT id, created_at, last_seen_at, expires_at, ip_address, user_agent
        FROM ' . prefixTable('web_sessions') . '
        WHERE user_id = %i AND revoked_at IS NULL AND expires_at > %i AND epoch_hash = %s
        ORDER BY created_at DESC, id DESC',
        $userId,
        time(),
        webSessionKeyHash($marker)
    ));
}

/**
 * Registry row of a session key, whatever its state: the caller checks that it is still open.
 *
 * @param int    $userId     Account
 * @param string $sessionKey Key held by the PHP session
 */
function tpWebSessionIdOfKey(int $userId, string $sessionKey): ?int
{
    $id = DB::queryFirstField(
        'SELECT id FROM ' . prefixTable('web_sessions') . ' WHERE key_hash = %s AND user_id = %i',
        webSessionKeyHash($sessionKey),
        $userId
    );

    return $id === null ? null : (int) $id;
}

/** A shared account already holds as many sessions as it may. */
function tpWebSessionLimitReached(int $userId): bool
{
    return count(tpWebSessionList($userId)) >= TP_WEB_SESSION_MAX_PER_ACCOUNT;
}

/**
 * Records the session a sign-in has just opened on a shared account.
 *
 * It writes users.key_tempo and users.session_end for that account: the caller must not.
 *
 * @param int    $userId     Account
 * @param string $sessionKey Key held by the PHP session
 * @param int    $expiresAt  End of this session
 * @param string $ipAddress  Address the sign-in comes from
 * @param string $userAgent  Browser, as it names itself
 *
 * @return array{id:int, session_end:int}
 * @throws \Throwable On a database failure: the caller falls back to a single session
 */
function tpWebSessionRegister(int $userId, string $sessionKey, int $expiresAt, string $ipAddress, string $userAgent): array
{
    $now = time();
    DB::startTransaction();
    try {
        // The row lock serializes two sign-ins, and a sign-in with the last sign-out
        $user = DB::queryFirstRow(
            'SELECT key_tempo, session_end FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE',
            $userId
        );
        $marker = (string) ($user['key_tempo'] ?? '');
        $accountEnd = (int) ($user['session_end'] ?? 0);
        $reuse = webSessionShouldReuseEpoch($marker, $accountEnd, $now);
        $epoch = $reuse === true ? $marker : webSessionNewEpoch();

        DB::insert(prefixTable('web_sessions'), [
            'user_id' => $userId,
            'key_hash' => webSessionKeyHash($sessionKey),
            'epoch_hash' => webSessionKeyHash($epoch),
            'ip_address' => mb_substr($ipAddress, 0, 45),
            'user_agent' => mb_substr($userAgent, 0, 255),
            'created_at' => $now,
            'expires_at' => $expiresAt,
            'last_seen_at' => $now,
        ]);
        $id = (int) DB::insertId();

        $sessionEnd = $reuse === true ? max($accountEnd, $expiresAt) : $expiresAt;
        DB::update(
            prefixTable('users'),
            ['key_tempo' => $epoch, 'session_end' => $sessionEnd],
            'id = %i',
            $userId
        );
        DB::commit();
    } catch (\Throwable $e) {
        DB::rollback();
        throw $e;
    }

    return ['id' => $id, 'session_end' => $sessionEnd];
}

/**
 * Sets users.session_end to the latest end among the sessions still open, and takes the account
 * offline when none is left. The caller holds the lock on the users row.
 *
 * Nothing is written unless the marker is an epoch: a session of a former epoch that comes back
 * to close itself must not sign out the person who holds the account alone since then.
 */
function tpWebSessionSyncAccount(int $userId, string $marker, int $now): void
{
    if (webSessionMarkerIsEpoch($marker) === false) {
        return;
    }
    $end = webSessionAccountEnd(array_map('intval', DB::queryFirstColumn(
        'SELECT expires_at FROM ' . prefixTable('web_sessions') . '
        WHERE user_id = %i AND revoked_at IS NULL AND expires_at > %i AND epoch_hash = %s',
        $userId,
        $now,
        webSessionKeyHash($marker)
    )));
    DB::update(
        prefixTable('users'),
        $end === null ? ['key_tempo' => '', 'timestamp' => '', 'session_end' => ''] : ['session_end' => $end],
        'id = %i',
        $userId
    );
}

/**
 * Changes one row of the registry, then brings the account in line with what is left.
 *
 * @param int                 $userId Account
 * @param string              $where  Condition that selects the row, besides the account and being open
 * @param array<int,mixed>    $args   Its arguments
 * @param array<string,mixed> $change Columns to write
 *
 * @return bool A row was changed
 */
function tpWebSessionChange(int $userId, string $where, array $args, array $change): bool
{
    $now = time();
    DB::startTransaction();
    try {
        $marker = (string) DB::queryFirstField(
            'SELECT key_tempo FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE',
            $userId
        );
        DB::update(
            prefixTable('web_sessions'),
            $change,
            $where . ' AND user_id = %i AND revoked_at IS NULL',
            ...[...$args, $userId]
        );
        $changed = DB::affectedRows() > 0;
        tpWebSessionSyncAccount($userId, $marker, $now);
        DB::commit();

        return $changed;
    } catch (\Throwable $e) {
        DB::rollback();
        error_log('TeamPass - web session update failed for user ' . $userId . ': ' . $e->getMessage());

        return false;
    }
}

/**
 * Ends one session (sign-out, expiry) and leaves the other people of the account signed in.
 *
 * @param int    $userId     Account
 * @param string $sessionKey Key held by the PHP session
 * @param string $reason     'logout' or 'expired'
 */
function tpWebSessionRelease(int $userId, string $sessionKey, string $reason): void
{
    tpWebSessionChange($userId, 'key_hash = %s', [webSessionKeyHash($sessionKey)], ['revoked_at' => time(), 'revoke_reason' => $reason]);
}

/**
 * Ends one session from the outside: an administrator closes it.
 *
 * @param int $userId    Account
 * @param int $sessionId Registry row
 *
 * @return bool False when that session was no longer open
 */
function tpWebSessionClose(int $userId, int $sessionId): bool
{
    return tpWebSessionChange($userId, 'id = %i', [$sessionId], ['revoked_at' => time(), 'revoke_reason' => 'closed']);
}

/**
 * Moves the end of one session; the caller has already kept it within the maximum.
 *
 * @param int    $userId     Account
 * @param string $sessionKey Key held by the PHP session
 * @param int    $newEnd     New end
 */
function tpWebSessionExtend(int $userId, string $sessionKey, int $newEnd): void
{
    tpWebSessionChange($userId, 'key_hash = %s', [webSessionKeyHash($sessionKey)], ['expires_at' => $newEnd]);
}

/**
 * Registry row of the session behind this request, to sign what it writes in the item history.
 *
 * @param int $actorId Account the history line is written for
 *
 * @return int|null Null outside a browser request, through the API, or for somebody else
 */
function tpWebSessionCurrentId(int $actorId): ?int
{
    if (PHP_SAPI === 'cli' || defined('API_ROOT_PATH') === true) {
        return null;
    }
    $session = SessionManager::getSession();
    if ((int) $session->get('user-id') !== $actorId) {
        return null;
    }
    $id = (int) ($session->get('user-web_session_id') ?? 0);

    return $id > 0 ? $id : null;
}

/**
 * Ties a line of the item history to the session that wrote it. Never blocking.
 *
 * @param int $logId   log_items.increment_id
 * @param int $actorId Account the line is written for
 */
function tpWebSessionSignLog(int $logId, int $actorId): void
{
    try {
        $sessionId = tpWebSessionCurrentId($actorId);
        if ($sessionId !== null && $logId > 0) {
            DB::insertIgnore(prefixTable('log_items_web_sessions'), ['log_increment_id' => $logId, 'web_session_id' => $sessionId]);
        }
    } catch (\Throwable $e) {
        // The history line is written: its signature is a help, not a condition
    }
}

/**
 * A session in a few words, to tell apart the people who share an account.
 *
 * @param string $ipAddress Address the sign-in came from
 * @param string $userAgent Browser, as it named itself
 *
 * @return string Such as "192.0.2.10, Firefox, Windows"
 */
function tpWebSessionLabel(string $ipAddress, string $userAgent): string
{
    require_once __DIR__ . '/new_device_logic.php';

    return implode(', ', array_filter([$ipAddress, ...array_values(newDeviceDescribeUserAgent($userAgent))], static fn (string $part): bool => $part !== ''));
}

/**
 * Sessions that wrote some lines of the item history.
 *
 * @param array<int,int> $logIds log_items.increment_id
 *
 * @return array<int,string> Session in a few words, by line; a line nobody signed is left out
 */
function tpWebSessionsOfLogs(array $logIds): array
{
    $signed = [];
    foreach ($logIds === [] ? [] : DB::query(
        'SELECT l.log_increment_id, s.ip_address, s.user_agent
        FROM ' . prefixTable('log_items_web_sessions') . ' AS l
        INNER JOIN ' . prefixTable('web_sessions') . ' AS s ON s.id = l.web_session_id
        WHERE l.log_increment_id IN %li',
        $logIds
    ) as $row) {
        $signed[(int) $row['log_increment_id']] = tpWebSessionLabel((string) $row['ip_address'], (string) $row['user_agent']);
    }

    return $signed;
}

/** Forgets the sessions of an account that is purged, and what tied the history to them. */
function tpWebSessionsForget(int $userId): void
{
    DB::query(
        'DELETE l FROM ' . prefixTable('log_items_web_sessions') . ' AS l
        INNER JOIN ' . prefixTable('web_sessions') . ' AS s ON s.id = l.web_session_id
        WHERE s.user_id = %i',
        $userId
    );
    DB::delete(prefixTable('web_sessions'), 'user_id = %i', $userId);
}
