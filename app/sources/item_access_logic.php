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
 * DB-free decisions used by the web item access checks.
 *
 * @file      item_access_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Tell whether a folder belongs to the user's resolved item access scope.
 *
 * The scope is the one identifyUserRights() stores in session: accessible folders
 * (roles, direct grants, read-only folders) and the user's own personal folders,
 * minus explicit denials and other users' personal folders. A folder the tree only
 * shows as the blocked ancestor of an accessible folder is not part of it.
 *
 * @param int   $folderId        Folder holding the item
 * @param array $accessible      Session user-accessible_folders
 * @param array $personal        Session user-personal_folders
 * @param array $denied          Session user-no_access_folders
 * @param array $foreignPersonal Session user-forbiden_personal_folders
 *
 * @return bool True when the folder may authorize access to its items
 */
function itemAccessFolderIsInScope(
    int $folderId,
    array $accessible,
    array $personal,
    array $denied,
    array $foreignPersonal
): bool {
    if ($folderId <= 0) {
        return false;
    }

    // Session arrays mix string and integer IDs
    $contains = static fn (array $ids): bool => in_array($folderId, array_map('intval', $ids), true);

    if ($contains($denied) || $contains($foreignPersonal)) {
        return false;
    }

    return $contains($accessible) || $contains($personal);
}

/**
 * List the folder IDs of the user's resolved item access scope.
 *
 * Same scope as itemAccessFolderIsInScope(), as a list usable in an SQL IN clause:
 * accessible folders and the user's own personal folders, minus explicit denials
 * and other users' personal folders.
 *
 * @param array $accessible      Session user-accessible_folders
 * @param array $personal        Session user-personal_folders
 * @param array $denied          Session user-no_access_folders
 * @param array $foreignPersonal Session user-forbiden_personal_folders
 *
 * @return array<int, int> Distinct positive folder IDs, in input order
 */
function itemAccessScopeFolderIds(
    array $accessible,
    array $personal,
    array $denied,
    array $foreignPersonal
): array {
    // Session arrays mix string and integer IDs
    $excluded = array_map('intval', array_merge($denied, $foreignPersonal));

    $scope = [];
    foreach (array_merge($accessible, $personal) as $folderId) {
        $folderId = (int) $folderId;
        if ($folderId > 0 && in_array($folderId, $excluded, true) === false) {
            $scope[$folderId] = $folderId;
        }
    }

    return array_values($scope);
}

/**
 * Keep the folder IDs of a client-supplied list that belong to the user's scope.
 *
 * Anything that is not a plain number is dropped, so the result is safe to use as
 * an integer list in a query.
 *
 * @param mixed           $requested      Decoded request value, expected to be a list of IDs
 * @param array<int, int> $scopeFolderIds Result of itemAccessScopeFolderIds()
 *
 * @return array<int, int> Distinct folder IDs in scope, in request order
 */
function itemAccessFilterFolderIds(mixed $requested, array $scopeFolderIds): array
{
    if (is_array($requested) === false) {
        return [];
    }

    $folderIds = array_map('intval', array_filter($requested, 'is_numeric'));

    return array_values(array_unique(array_intersect($folderIds, $scopeFolderIds)));
}

/**
 * Tell whether a resolved folder context permits item deletion.
 *
 * Direct grants and the user's own personal folders grant deletion. Otherwise,
 * the resolved role access type must permit deletion: W and NE do, while R,
 * ND, NDNE, missing rights and unknown values do not.
 *
 * @param bool  $folderInScope       Whether the folder belongs to the user's resolved scope
 * @param bool  $isAdministrator     Whether the current user is an administrator
 * @param bool  $isReadOnlyContext   Whether the account or folder is read-only
 * @param bool  $hasDirectGrant      Whether the user has a direct folder grant
 * @param bool  $isOwnPersonalFolder Whether the folder is personal to the user
 * @param string $accessType         Effective role access type for the folder
 *
 * @return bool True when item deletion may be offered for this folder
 */
function itemAccessFolderAllowsDelete(
    bool $folderInScope,
    bool $isAdministrator,
    bool $isReadOnlyContext,
    bool $hasDirectGrant,
    bool $isOwnPersonalFolder,
    string $accessType
): bool {
    if ($folderInScope === false || $isAdministrator || $isReadOnlyContext) {
        return false;
    }

    if ($hasDirectGrant || $isOwnPersonalFolder) {
        return true;
    }

    return in_array($accessType, ['W', 'NE'], true);
}
