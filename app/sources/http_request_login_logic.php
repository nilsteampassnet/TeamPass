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
 * Sign-in with the credentials the web server received (setting enable_http_request_login).
 * DB-free: the login page and identify.php must decide in the same way.
 *
 * @file      http_request_login_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Login held by the user name of an HTTP authentication: user, user@domain or DOMAIN\user.
 *
 * @param string|null $authUser User name of the request, null without HTTP authentication
 *
 * @return string '' when there is none
 */
function httpRequestLoginUsername(?string $authUser): string
{
    $authUser = (string) $authUser;
    if (str_contains($authUser, '@') === true) {
        return explode('@', $authUser)[0];
    }
    if (str_contains($authUser, '\\') === true) {
        return explode('\\', $authUser)[1];
    }

    return $authUser;
}

/**
 * Tell whether this request signs in with its HTTP credentials. The form is kept during a
 * maintenance, so that an administrator can sign in with another account.
 *
 * @param array<string, mixed> $SETTINGS     TeamPass settings
 * @param string|null          $authUser     User name of the request
 * @param string|null          $authPassword Password of the request
 *
 * @return bool
 */
function httpRequestLoginIsActive(array $SETTINGS, ?string $authUser, ?string $authPassword): bool
{
    return (int) ($SETTINGS['enable_http_request_login'] ?? 0) === 1
        && (int) ($SETTINGS['maintenance_mode'] ?? 0) !== 1
        && httpRequestLoginUsername($authUser) !== ''
        && (string) $authPassword !== '';
}
