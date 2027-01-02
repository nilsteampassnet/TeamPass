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
 * Recognition of the browsers an account signs in from, without any database access.
 *
 * A browser is recognised by a long-lived cookie holding a random value. Only the SHA-256 of that
 * value is stored, per user. The cookie gives no right: whoever holds it only avoids the alert.
 *
 * @file      new_device_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2027 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/** Name of the cookie that identifies a browser. */
const NEW_DEVICE_COOKIE = 'teampass_device';

/** A browser not seen for this many days is forgotten, and the cookie lives as long. */
const NEW_DEVICE_KEEP_DAYS = 180;

/** Browsers remembered for one account; the least recently seen go first. */
const NEW_DEVICE_MAX_PER_USER = 20;

/**
 * Tell whether a cookie value has the shape of a value TeamPass generated.
 *
 * @param mixed $token Raw cookie value
 *
 * @return bool
 */
function newDeviceTokenIsValid(mixed $token): bool
{
    return is_string($token) === true && preg_match('/^[a-f0-9]{64}\z/', $token) === 1;
}

/**
 * Value stored in the database for a cookie value.
 *
 * @param string $token Cookie value
 *
 * @return string 64 hexadecimal characters
 */
function newDeviceHash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * What a successful sign-in means for the browser it comes from.
 *
 * An account that has no browser yet gets its first one without an alert: otherwise every user
 * would be alerted at the first sign-in after the feature arrives.
 *
 * @param bool $isKnown    The browser is already recorded for this account
 * @param int  $knownCount Number of browsers recorded for this account
 *
 * @return string 'known', 'first' or 'new' (the only one that alerts)
 */
function newDeviceDecision(bool $isKnown, int $knownCount): string
{
    if ($isKnown === true) {
        return 'known';
    }

    return $knownCount > 0 ? 'new' : 'first';
}

/**
 * Rows to delete for one account: browsers not seen for NEW_DEVICE_KEEP_DAYS, then the least
 * recently seen beyond NEW_DEVICE_MAX_PER_USER.
 *
 * The most recently seen browser is always kept, whatever its age: an account left with no row
 * would get its next browser as a first one, without an alert.
 *
 * @param array<int, array{increment_id: int|string, last_seen_at: int|string}> $devices Rows of one account
 * @param int $now Current timestamp
 * @param int $max Browsers kept: more for an account several people share
 *
 * @return array<int, int> increment_id of the rows to delete
 */
function newDeviceIdsToForget(array $devices, int $now, int $max = NEW_DEVICE_MAX_PER_USER): array
{
    usort(
        $devices,
        static fn(array $a, array $b): int => [(int) $b['last_seen_at'], (int) $b['increment_id']]
            <=> [(int) $a['last_seen_at'], (int) $a['increment_id']]
    );

    $oldest = $now - NEW_DEVICE_KEEP_DAYS * 86400;
    $forget = [];
    foreach ($devices as $rank => $device) {
        if ($rank === 0) {
            continue;
        }
        if ($rank >= $max || (int) $device['last_seen_at'] < $oldest) {
            $forget[] = (int) $device['increment_id'];
        }
    }

    return $forget;
}

/**
 * Name the browser and the system of a User-Agent header, for the alert.
 *
 * Deliberately coarse: the header is sent by the client and is only shown to the account owner
 * as a hint. An unknown part comes back empty and the caller shows "unknown".
 *
 * @param string $userAgent User-Agent header
 *
 * @return array{browser: string, system: string}
 */
function newDeviceDescribeUserAgent(string $userAgent): array
{
    // Order matters: Edge and Opera also say Chrome, Chrome also says Safari.
    $browsers = [
        'Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox',
        'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari',
    ];
    // iPhone and iPad also say "Mac OS X", Android also says Linux.
    $systems = [
        'iPhone' => 'iOS', 'iPad' => 'iOS', 'Android' => 'Android', 'Windows' => 'Windows',
        'Mac OS X' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux',
    ];

    $found = ['browser' => '', 'system' => ''];
    foreach (['browser' => $browsers, 'system' => $systems] as $part => $names) {
        foreach ($names as $marker => $name) {
            if (str_contains($userAgent, $marker) === true) {
                $found[$part] = $name;
                break;
            }
        }
    }

    return $found;
}

/**
 * Options of the cookie, renewed at every sign-in.
 *
 * @param int  $now      Current timestamp
 * @param bool $isSecure The request came over HTTPS
 *
 * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string}
 */
function newDeviceCookieOptions(int $now, bool $isSecure): array
{
    return [
        'expires' => $now + NEW_DEVICE_KEEP_DAYS * 86400,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/**
 * Statement that creates the table of the known browsers.
 *
 * @param string $table Prefixed table name, built by the caller
 *
 * @return string
 */
function newDeviceSchemaSql(string $table): string
{
    if (preg_match('/^[A-Za-z0-9_]+\z/', $table) !== 1) {
        throw new InvalidArgumentException('Invalid table name');
    }

    return 'CREATE TABLE IF NOT EXISTS `' . $table . "` (
        `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
        `user_id` INT(12) NOT NULL,
        `device_hash` CHAR(64) NOT NULL,
        `created_at` INT(12) NOT NULL DEFAULT 0,
        `last_seen_at` INT(12) NOT NULL DEFAULT 0,
        `last_ip` VARCHAR(45) NOT NULL DEFAULT '',
        `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
        PRIMARY KEY (`increment_id`),
        UNIQUE KEY `uk_user_device` (`user_id`, `device_hash`),
        KEY `idx_user_last_seen` (`user_id`, `last_seen_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}
