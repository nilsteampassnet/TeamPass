<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/../../sources/access_scope_logic.php';
require_once __DIR__ . '/../../sources/stored_text_search.php';
require_once __DIR__ . '/../../sources/offline_vault_api_logic.php';

/** A refusal whose message is safe for the API caller. */
final class AccessScopeRefusal extends RuntimeException
{
}

/** Resolve the same live state in a standalone read or a locked catalogue snapshot. */
final class AccessScopeModel
{
    private const SETTINGS = [
        'api', 'recovery_generation', 'enable_pf_feature', 'enable_user_can_create_folders',
        'roles_access_resolution', 'offline_vault_enabled', 'offline_vault_roles',
        'offline_vault_max_retention_days', 'offline_vault_totp_allowed',
        'offline_vault_personal_folders', 'offline_vault_min_sync_minutes',
    ];

    /** Read no items, catalogue rows or session encryption material. */
    public function state(array $user, array $query): array
    {
        DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::startTransaction();
        try {
            $account = $this->checkSession($user);
            $state = $this->snapshot($user, $account, $query['folders'], $this->accountKey((int) $user['id']));
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
        $state['reconciliation_required'] = $query['previous'] === null
            || !hash_equals($state['state_tag'], $query['previous']);
        return $state;
    }

    /** Recheck after any lock wait, before reading grants or acknowledging a page. */
    public function checkSession(array $user): array
    {
        $id = (int) $user['id'];
        $row = DB::queryFirstRow(
            'SELECT s.key_tempo, u.admin, u.login, u.gestionnaire, u.read_only, u.personal_folder,
                    u.can_create_root_folder, u.can_manage_all_users, a.allowed_to_read,
                    a.allowed_to_create, a.allowed_to_update, a.allowed_to_delete
             FROM %b s INNER JOIN %b u ON u.id = s.user_id INNER JOIN %b a ON a.user_id = u.id
             WHERE s.jti = %s AND s.user_id = %i AND s.revoked_at IS NULL AND s.expires_at >= %i
               AND u.disabled = 0 AND u.deleted_at IS NULL AND a.enabled = 1',
            prefixTable('api_sessions'), prefixTable('users'), prefixTable('api'),
            (string) ($user['jti'] ?? ''), $id, time()
        );
        if (!$row || empty($row['key_tempo']) || !hash_equals((string) $row['key_tempo'], (string) ($user['key_tempo'] ?? ''))
            || (int) ($user['exp'] ?? 0) <= time()
            || (isset($user['extension_token_id']) && !apiExtensionSessionSourceAllowed($id, (int) $user['extension_token_id']))
            || (isset($user['source_token_id']) && (!apiDeviceSessionSourceAllowed($id, (int) $user['source_token_id'], [])
                || (int) DB::queryFirstField('SELECT source_token_id FROM %b WHERE jti = %s AND user_id = %i',
                    prefixTable('api_sessions'), $user['jti'], $id) !== (int) $user['source_token_id']))) {
            throw new AccessScopeRefusal('Invalid or expired API session.', 401);
        }
        if ((int) $row['admin'] === 1 || (int) ($user['is_admin'] ?? 0) === 1 || (int) $row['allowed_to_read'] !== 1) {
            throw new AccessScopeRefusal('Item read access denied.', 403);
        }
        unset($row['key_tempo']);
        return $row;
    }

    /** Derive a dedicated per-account key, stable across session renewal. */
    public function accountKey(int $id): string
    {
        $secret = @file_get_contents(TEAMPASS_SECRETS . '/' . SECUREFILE);
        if ($secret === false || $secret === '') {
            throw new RuntimeException('Scope key unavailable.');
        }
        return hash_hmac('sha256', 'teampass-api-scope-v1:' . $id, $secret, true);
    }

    /** Compute tags from current grants in the caller's consistent read transaction. */
    public function snapshot(array $user, array $account, bool $includeFolders, string $key): array
    {
        $id = (int) $user['id'];
        $settings = array_column(DB::query(
            'SELECT intitule, valeur FROM %b WHERE type = %s AND intitule IN %ls',
            prefixTable('misc'), 'admin', self::SETTINGS
        ), 'valeur', 'intitule');
        if ((int) ($settings['api'] ?? 0) !== 1) {
            throw new AccessScopeRefusal('API usage is not allowed.', 503);
        }
        $scope = securityPostureReadFolderScope($id, $settings);
        $access = new FolderAccessModel();
        $ids = $scope['folders'];
        if (!($user['folders_from_cache'] ?? false)) {
            $ids = array_values(array_intersect($ids, $access->normalizeFolderIds($user['folders_list'] ?? '')));
        }
        // Use the same ownership check as the item query even for overlapping personal roots.
        $rows = $ids === [] ? [] : DB::query(
            'SELECT f.id, f.parent_id, f.title, f.deletion_protected FROM %b f
             WHERE f.id IN %li' . $access->getItemFolderSqlConstraint('f.id', $id) . ' ORDER BY f.nleft, f.id',
            prefixTable('nested_tree'), $ids
        );
        $ids = array_map('intval', array_column($rows, 'id'));
        $roles = array_values(array_unique(securityPostureUserRoleIds($id, true)));
        sort($roles, SORT_NUMERIC);
        $direct = array_values(array_intersect($ids, getUserGroups($id)));
        sort($direct, SORT_NUMERIC);
        $mode = roleAccessNormalizeMode($settings['roles_access_resolution'] ?? null);
        $levels = resolveFolderAccessTypesByFolder($ids, $roles, $direct, $mode);
        $folders = accessScopeFolders($rows, $scope['personal'], $levels, (string) $account['login']);

        $rights = [];
        foreach ($folders as $folder) {
            $rights[$folder['id']] = [$folder['access_type'], $folder['is_personal'], $folder['deletion_protected']];
        }
        ksort($rights, SORT_NUMERIC);
        $policy = offlineVaultApiPolicy($settings, ['is_admin' => 0, 'roles' => implode(';', $roles)]);
        $permissions = accessScopeTag($key, 'permissions', [
            $roles, $direct, $rights, $mode, $policy,
            (int) $account['read_only'], (int) $account['gestionnaire'], (int) $account['can_manage_all_users'],
            getEffectiveRootFolderRight($account['can_create_root_folder'], $roles),
            (int) ($settings['enable_user_can_create_folders'] ?? 0),
            (int) ($settings['enable_pf_feature'] ?? 0) && (int) $account['personal_folder'],
            (int) $account['allowed_to_create'], (int) $account['allowed_to_update'], (int) $account['allowed_to_delete'],
        ]);
        $tree = accessScopeTag($key, 'folders', $folders);
        $generation = accessScopeTag($key, 'generation', [(string) ($settings['recovery_generation'] ?? '')]);
        $state = [
            'state_version' => 1,
            'generation' => $generation,
            'permissions_tag' => $permissions,
            'folders_tag' => $tree,
            'state_tag' => accessScopeTag($key, 'state', [$generation, $permissions, $tree]),
        ];
        if ($includeFolders) {
            $state['folders'] = $folders;
        }
        return $state;
    }
}
