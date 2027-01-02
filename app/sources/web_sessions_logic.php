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
 * @file      web_sessions_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2027 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

// Shared accounts: several people signed in at once with one account. DB-free decisions of the
// web sessions registry (web_sessions.functions.php holds the queries).

/** Rights that make an account ineligible: a shared account is never a privileged one. */
const TP_WEB_SESSION_PRIVILEGE_COLUMNS = ['admin', 'gestionnaire', 'can_manage_all_users', 'can_manage_lapr'];

/** Columns of users a session check needs, besides key_tempo. */
const TP_WEB_SESSION_USER_COLUMNS = 'allow_concurrent_sessions, admin, gestionnaire, can_manage_all_users, can_manage_lapr, read_only';

/** Prefix that marks users.key_tempo as an account epoch rather than a session key. */
const TP_WEB_SESSION_EPOCH_PREFIX = 'ep_';

/** Sessions one shared account may hold at once; also its WebSocket connection limit. */
const TP_WEB_SESSION_MAX_PER_ACCOUNT = 50;

/** Browsers remembered for a shared account by the new-browser alert (20 for the others). */
const TP_WEB_SESSION_KNOWN_BROWSERS = 200;

/**
 * Why several people cannot be signed in at once with this account ('' when they can).
 *
 * Two people editing one item would overwrite each other, and the item history could not tell
 * them apart: the account must be read-only.
 *
 * @param array<string,mixed> $userRow Privilege columns and read_only
 *
 * @return string '', 'privileged_account' or 'not_read_only'
 */
function webSessionConcurrencyRefusalReason(array $userRow): string
{
    foreach (TP_WEB_SESSION_PRIVILEGE_COLUMNS as $column) {
        if ((int) ($userRow[$column] ?? 0) === 1) {
            return 'privileged_account';
        }
    }

    return (int) ($userRow['read_only'] ?? 0) === 1 ? '' : 'not_read_only';
}

/**
 * Whether an account may hold several web sessions at once.
 *
 * @param array<string,mixed> $userRow        allow_concurrent_sessions, read_only and the privilege columns
 * @param bool                $featureEnabled Setting concurrent_web_sessions_enabled
 */
function webSessionConcurrencyAllowed(array $userRow, bool $featureEnabled): bool
{
    return $featureEnabled === true
        && (int) ($userRow['allow_concurrent_sessions'] ?? 0) === 1
        && webSessionConcurrencyRefusalReason($userRow) === '';
}

/**
 * Longest session of an account, in minutes: the general maximum, lowered by its own.
 *
 * @param int      $globalMaxMinutes Setting maximum_session_expiration_time
 * @param int|null $userMaxMinutes   users.max_session_duration, null or 0 for none
 */
function webSessionEffectiveMaxMinutes(int $globalMaxMinutes, ?int $userMaxMinutes): int
{
    $global = max(1, $globalMaxMinutes);

    return $userMaxMinutes === null || $userMaxMinutes <= 0 ? $global : min($global, $userMaxMinutes);
}

/**
 * Own maximum of an account as an administrator asks for it.
 *
 * @param int $askedMinutes     0 or less to follow the general maximum
 * @param int $globalMaxMinutes Setting maximum_session_expiration_time
 *
 * @return int 0 for none, else minutes within the general maximum
 */
function webSessionCapAsked(int $askedMinutes, int $globalMaxMinutes): int
{
    return $askedMinutes <= 0 ? 0 : min($askedMinutes, max(1, $globalMaxMinutes));
}

/** End of a session opened now. */
function webSessionLoginEnd(int $now, int $requestedMinutes, int $maxMinutes): int
{
    return $now + max(1, min($requestedMinutes, $maxMinutes)) * 60;
}

/** What the registry keeps of a session key or of an epoch: never the value itself. */
function webSessionKeyHash(string $value): string
{
    return hash('sha256', $value);
}

/** A new account epoch: what users.key_tempo holds while a shared account is online. */
function webSessionNewEpoch(): string
{
    return TP_WEB_SESSION_EPOCH_PREFIX . bin2hex(random_bytes(16));
}

/** The marker of the account is an epoch, not the key of a single session. */
function webSessionMarkerIsEpoch(string $marker): bool
{
    return str_starts_with($marker, TP_WEB_SESSION_EPOCH_PREFIX);
}

/** A sign-in joins the epoch only while the account is online; a session key is never adopted. */
function webSessionShouldReuseEpoch(string $marker, int $accountEnd, int $now): bool
{
    return webSessionMarkerIsEpoch($marker) && $accountEnd > $now;
}

/**
 * Is a registry row a live session of the current epoch of its account?
 *
 * @param array<string,mixed>|null $row    Registry row, null when the key is unknown
 * @param string                   $marker users.key_tempo
 */
function webSessionRowIsLive(?array $row, string $marker, int $now): bool
{
    if ($row === null || $marker === '' || $row['revoked_at'] !== null || (int) $row['expires_at'] <= $now) {
        return false;
    }

    return hash_equals((string) $row['epoch_hash'], webSessionKeyHash($marker));
}

/**
 * End of the account once a session has left; null when nobody is left.
 *
 * @param array<int,int> $liveExpiries Ends of the sessions still open
 */
function webSessionAccountEnd(array $liveExpiries): ?int
{
    return $liveExpiries === [] ? null : max($liveExpiries);
}

/** last_seen_at is written once a minute at most. */
function webSessionShouldTouch(?int $lastSeenAt, int $now): bool
{
    return $lastSeenAt === null || $now - $lastSeenAt >= 60;
}

/**
 * Columns added to the users table.
 *
 * @return array<string,string> Definition by column name
 */
function webSessionUserColumns(): array
{
    return [
        'allow_concurrent_sessions' => "TINYINT(1) NOT NULL DEFAULT '0' COMMENT 'Several web sessions may be open at once (shared account). 0=no, 1=yes'",
        'max_session_duration' => "INT(6) NULL DEFAULT NULL COMMENT 'Own session maximum in minutes; NULL = maximum_session_expiration_time'",
    ];
}

/**
 * Registry table: one row per web session of a shared account.
 *
 * @param string $table Prefixed table name
 */
function webSessionsSchemaSql(string $table): string
{
    if (preg_match('/^[A-Za-z0-9_]+\z/', $table) !== 1) {
        throw new InvalidArgumentException('Invalid table name');
    }

    return 'CREATE TABLE IF NOT EXISTS `' . $table . "` (
        `id` INT(12) NOT NULL AUTO_INCREMENT,
        `user_id` INT(12) NOT NULL,
        `key_hash` CHAR(64) NOT NULL COMMENT 'sha256 of the session key, never the key itself',
        `epoch_hash` CHAR(64) NOT NULL COMMENT 'sha256 of users.key_tempo when the session was opened',
        `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
        `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
        `created_at` INT(12) NOT NULL,
        `expires_at` INT(12) NOT NULL,
        `last_seen_at` INT(12) NULL DEFAULT NULL,
        `revoked_at` INT(12) NULL DEFAULT NULL,
        `revoke_reason` VARCHAR(30) NULL DEFAULT NULL COMMENT 'logout|expired|closed',
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_key_hash` (`key_hash`),
        KEY `idx_user_live` (`user_id`, `revoked_at`, `expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}

/**
 * Link table: the web session that wrote a line of the item history.
 *
 * A side table rather than a column: log_items is the largest table of most installations.
 *
 * @param string $table Prefixed table name
 */
function webSessionsLogLinkSchemaSql(string $table): string
{
    if (preg_match('/^[A-Za-z0-9_]+\z/', $table) !== 1) {
        throw new InvalidArgumentException('Invalid table name');
    }

    return 'CREATE TABLE IF NOT EXISTS `' . $table . "` (
        `log_increment_id` INT(12) NOT NULL COMMENT 'log_items.increment_id',
        `web_session_id` INT(12) NOT NULL COMMENT 'web_sessions.id',
        PRIMARY KEY (`log_increment_id`),
        KEY `idx_web_session` (`web_session_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}
