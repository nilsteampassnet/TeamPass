<?php

declare(strict_types=1);

/**
 * TeamPass item attachment authorization.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

require_once __DIR__ . '/item_access_logic.php';
require_once __DIR__ . '/item_restriction_logic.php';

/**
 * Resolve the live item permissions without using a Web session or the JWT folder cache.
 *
 * The caller must read the active item first. Upload callers repeat this check with the
 * item row locked so a concurrent item move cannot change the storage/key scope.
 *
 * @return array{read: bool, edit: bool, personal: bool}
 */
function itemAttachmentAccess(array $item, int $userId, array $settings): array
{
    $denied = ['read' => false, 'edit' => false, 'personal' => false];
    $account = DB::queryFirstRow(
        'SELECT admin, read_only, personal_folder FROM ' . prefixTable('users') . '
        WHERE id = %i AND disabled = 0 AND deleted_at IS NULL',
        $userId
    );
    if ($account === null || (int) $account['admin'] === 1) {
        return $denied;
    }

    $folderId = (int) $item['id_tree'];
    $folder = getFolderIdentityWithPersonalFlag($folderId);
    if ($folder === null) {
        return $denied;
    }
    // Both containment and the legacy item flag are safety signals. A personal
    // flag without a resolvable owning tree must never authorize shared fan-out.
    $personal = $folder['personal_folder'] === 1;
    $roots = $personal ? DB::queryFirstColumn(
        'SELECT personal_root.title FROM ' . prefixTable('nested_tree') . ' AS folder
        INNER JOIN ' . prefixTable('nested_tree') . ' AS personal_root
            ON personal_root.personal_folder = 1 AND personal_root.parent_id = 0
            AND folder.nleft >= personal_root.nleft AND folder.nright <= personal_root.nright
        WHERE folder.id = %i',
        $folderId
    ) : [];
    $own = $roots === [(string) $userId] && (int) ($settings['enable_pf_feature'] ?? 0) === 1
        && (int) $account['personal_folder'] === 1;
    if (($personal || (int) $item['perso'] === 1) && !$own) {
        return $denied;
    }

    $roleIds = array_map('intval', DB::queryFirstColumn(
        'SELECT membership.role_id FROM ' . prefixTable('users_roles') . ' AS membership
        INNER JOIN ' . prefixTable('roles_title') . ' AS role ON role.id = membership.role_id
        WHERE membership.user_id = %i AND membership.source IN %ls',
        $userId,
        ['manual', 'ad']
    ));
    $roleType = '';
    if ($roleIds !== []) {
        $types = DB::queryFirstColumn(
            'SELECT DISTINCT type FROM ' . prefixTable('roles_values') . '
            WHERE role_id IN %li AND folder_id = %i AND type IN %ls',
            $roleIds, $folderId, ['W', 'ND', 'NE', 'NDNE', 'R']
        );
        foreach ($types as $type) {
            $roleType = evaluateFolderAccesLevel((string) $type, $roleType);
        }
    }
    $direct = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users_groups') . ' WHERE user_id = %i AND group_id = %i',
        $userId, $folderId
    ) > 0;
    $explicitlyDenied = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users_groups_forbidden') . ' WHERE user_id = %i AND group_id = %i',
        $userId, $folderId
    ) > 0;
    if (!itemAccessFolderIsInScope(
        $folderId,
        $direct || $roleType !== '' ? [$folderId] : [],
        $own ? [$folderId] : [],
        $explicitlyDenied ? [$folderId] : [],
        []
    )) {
        return $denied;
    }

    $restrictedRoles = DB::queryFirstColumn(
        'SELECT role_id FROM ' . prefixTable('restriction_to_roles') . ' WHERE item_id = %i',
        (int) $item['id']
    );
    if (!itemRestrictionAllows($item['restricted_to'], $restrictedRoles, $userId, $roleIds)) {
        return $denied;
    }

    // Direct grants override role R. A read-only account keeps its personal folder.
    [$roleEdit] = itemAccessRoleCapabilities($roleType);
    $edit = ((int) $account['read_only'] !== 1 || $own)
        && ($direct || ($roleType !== 'R' && ($own || $roleEdit)));
    return ['read' => true, 'edit' => $edit, 'personal' => $personal];
}
