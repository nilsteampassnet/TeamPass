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
 * DB-free decisions naming why an API authentication is refused.
 *
 * The API always answers a refusal with the same "Invalid credentials" message, so the client
 * cannot enumerate accounts. The exact cause only goes to log_system, for administrators: these
 * functions choose that log label.
 *
 * @file      api_access_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * API rights of the `api` row of a NEW account.
 *
 * Closed unless an administrator opted in (Settings > API > Users). Only the account creation
 * paths use it: rebuilding a missing row of an existing account never grants anything.
 * Delete is never granted by default. An administrator account is never opened: administrators
 * have no access to items.
 *
 * The PIN of the browser extension is a restriction, not a right: it is set even when the access
 * stays closed, so that it already applies the day an administrator opens it.
 *
 * @param array<string, mixed> $SETTINGS Teampass settings
 * @param bool                 $isAdmin  The new account is an administrator
 *
 * @return array{enabled: int, allowed_to_read: int, allowed_to_create: int, allowed_to_update: int, extension_pin_required: int}
 */
function apiNewUserAccess(array $SETTINGS, bool $isAdmin = false): array
{
    $isOn = static function (string $name) use ($SETTINGS): bool {
        return (int) ($SETTINGS[$name] ?? 0) === 1;
    };
    $enabled = $isAdmin === false && $isOn('api_enabled_for_new_users');

    return [
        'enabled' => (int) $enabled,
        'allowed_to_read' => 1,
        'allowed_to_create' => (int) ($enabled && $isOn('api_new_users_can_create')),
        'allowed_to_update' => (int) ($enabled && $isOn('api_new_users_can_update')),
        'extension_pin_required' => (int) $isOn('api_new_users_pin_required'),
    ];
}

/**
 * Validate a change applied to every user of the API users table.
 *
 * The column name ends up in the query: only these columns may be changed in bulk.
 *
 * @param mixed $field Requested column
 * @param mixed $value Requested value
 *
 * @return array{field: string, value: int}|null Null when the request is refused
 */
function apiBulkAccessChange($field, $value): ?array
{
    if (in_array($field, ['enabled', 'allowed_to_create', 'allowed_to_update', 'extension_pin_required'], true) === false
        || in_array($value, [0, 1, '0', '1'], true) === false
    ) {
        return null;
    }

    return ['field' => (string) $field, 'value' => (int) $value];
}
