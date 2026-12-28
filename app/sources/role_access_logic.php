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
 * DB-free decisions combining the folder access types of a user holding several roles.
 *
 * @file      role_access_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Tell whether a stored roles_values type is one of the five folder access types.
 *
 * @param string $type Stored type
 *
 * @return bool
 */
function roleAccessIsKnownType(string $type): bool
{
    return in_array($type, ['W', 'ND', 'NE', 'NDNE', 'R'], true);
}

/**
 * Tell whether a folder access type gives nothing more than another one.
 * ND and NE restrict different rights: neither is within the other.
 *
 * @param string $type Type to compare, '' for no access
 * @param string $own  Type it must not exceed, '' when unknown: only reading is then within it
 *
 * @return bool
 */
function roleAccessIsWithin(string $type, string $own): bool
{
    $rights = [
        'W' => ['create', 'edit', 'delete'],
        'ND' => ['create', 'edit'],
        'NE' => ['create', 'delete'],
        'NDNE' => ['create'],
    ];

    return array_diff($rights[$type] ?? [], $rights[$own] ?? []) === [];
}

/**
 * Normalize the multi-role resolution mode. Anything but 'permissive' is restrictive.
 *
 * @param mixed $value Raw setting value
 *
 * @return string 'restrictive' or 'permissive'
 */
function roleAccessNormalizeMode(mixed $value): string
{
    return $value === 'permissive' ? 'permissive' : 'restrictive';
}

/**
 * Resolve the access types the roles of a user define on one folder.
 *
 * Restrictive: the most restrictive type wins (R > NDNE > {ND, NE} > W).
 * Permissive: the most permissive type wins (W > {ND, NE} > NDNE > R).
 * In both modes ND and NE together give NDNE: they restrict different rights, both apply.
 *
 * The result depends on the SET of types only. Never fold it pairwise: the permissive rule is
 * not associative, so the order of the roles would change the result.
 *
 * @param array<int, mixed> $types Types from roles_values; unknown or empty ones are ignored
 * @param string            $mode  'restrictive' or 'permissive'
 *
 * @return string Resolved type, '' when no known type
 */
function roleAccessResolveTypes(array $types, string $mode): string
{
    $present = [];
    foreach ($types as $type) {
        if (roleAccessIsKnownType((string) $type) === true) {
            $present[(string) $type] = true;
        }
    }
    if (isset($present['ND'], $present['NE']) === true) {
        unset($present['ND'], $present['NE']);
        $present['NDNE'] = true;
    }

    $priority = roleAccessNormalizeMode($mode) === 'permissive'
        ? ['W', 'ND', 'NE', 'NDNE', 'R']
        : ['R', 'NDNE', 'ND', 'NE', 'W'];
    foreach ($priority as $type) {
        if (isset($present[$type]) === true) {
            return $type;
        }
    }

    return '';
}

/**
 * Score sent to the client for a resolved type: 10 hides the "New item" button, 30 is full write.
 *
 * NE scores 15, not 10: it forbids editing existing items, never creating new ones.
 *
 * @param string $type                   Resolved type
 * @param bool   $forceItemEditPrivilege Whether a role of the user has allow_pw_change
 *
 * @return int
 */
function roleAccessListScore(string $type, bool $forceItemEditPrivilege = false): int
{
    switch ($type) {
        case 'W':    return 30;
        case 'ND':   return 20;
        case 'NDNE': return $forceItemEditPrivilege === true ? 20 : 15;
        case 'NE':   return 15;
        case 'R':    return 10;
        default:     return 0;
    }
}

/**
 * Level of access to several folders, as given with their items by do_items_list_in_folder.
 * Only the folders that are not at 30 (full write) are returned: most of them are.
 *
 * @param array<int, int>    $folderIds              Shared folders the user can open
 * @param array<int, string> $types                  Resolved type by folder, '' for an unknown one
 * @param bool               $hasRoles               Whether the user has a role
 * @param bool               $forceItemEditPrivilege Whether a role of the user has allow_pw_change
 *
 * @return array<int, int> Folder id => level
 */
function roleAccessFolderLevels(array $folderIds, array $types, bool $hasRoles, bool $forceItemEditPrivilege): array
{
    $levels = [];
    foreach ($folderIds as $folderId) {
        if (isset($types[$folderId]) === false) {
            $level = $hasRoles === true ? 50 : 20;
        } else {
            $level = $types[$folderId] === '' ? 30 : roleAccessListScore($types[$folderId], $forceItemEditPrivilege);
        }
        if ($level !== 30) {
            $levels[$folderId] = $level;
        }
    }

    return $levels;
}
