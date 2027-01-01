<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Compare the list with the single-folder evaluator in the disposable HTTP fixture. */
function checkWritableFolders(string $base, string $writer, string $readOnly): void
{
    require_once TEAMPASS_ROOT . '/app/api/Model/FolderAccessModel.php';
    $access = new FolderAccessModel();
    $route = '/api/index.php/v1/folder/writableFolders';
    $list = static function (string $token) use ($base, $route): array {
        [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', $route, $token), 'Folder list');
        return array_column(json_decode($body, true, 512, JSON_THROW_ON_ERROR), null, 'id');
    };

    DB::insert(prefixTable('users_roles'), ['user_id' => 41, 'role_id' => 2, 'source' => 'ad']);
    DB::insert(prefixTable('roles_values'), ['role_id' => 1, 'folder_id' => 21, 'type' => 'ND']);
    DB::insert(prefixTable('roles_values'), ['role_id' => 2, 'folder_id' => 21, 'type' => 'NE']);
    DB::insert(prefixTable('users_groups'), ['user_id' => 45, 'group_id' => 10]);
    DB::insert(prefixTable('misc'), ['type' => 'complex', 'intitule' => '10', 'valeur' => '60']);
    try {
        $ids = [10, 20, 21, 30];
        foreach ([41, 42, 43, 45] as $user) {
            $levels = $access->getVisibleFolderAccessLevels($ids, $user);
            foreach ($ids as $id) {
                attachmentCheck($levels[$id] === $access->getFolderAccessLevelForUser($id, $user),
                    'Batch folder permissions differ from single folder');
            }
        }
        $rows = $list($writer);
        attachmentCheck(array_keys($rows) === [10, 20, 21] && $rows[10]['complexity'] === 60
            && $rows[21]['access_type'] === 'NDNE' && !$rows[21]['can_edit'] && !$rows[21]['can_delete'],
            'Tree order, complexity or combined role restrictions changed');
        $rows = $list($readOnly);
        attachmentCheck($rows[10]['is_readonly'] && !$rows[10]['can_create'] && !$rows[30]['is_readonly']
            && !isset($rows[20]), 'Direct grant overrode account restrictions or personal isolation');

        DB::insert(prefixTable('users_groups'), ['user_id' => 41, 'group_id' => 21]);
        attachmentCheck($list($writer)[21]['access_type'] === 'W', 'Direct grant lost precedence');

        $queries = 0;
        $hook = DB::addHook('pre_run', static function () use (&$queries): void {
            ++$queries;
        });
        try {
            $levels = $access->getVisibleFolderAccessLevels(range(1, 1000), 41);
            attachmentCheck(count($levels) === 1000 && $queries <= 4, 'Folder access queries grew with the list');
        } finally {
            DB::removeHook('pre_run', $hook);
        }
    } finally {
        DB::delete(prefixTable('misc'), 'type = %s AND intitule = %s', 'complex', '10');
        DB::delete(prefixTable('users_groups'), '(user_id = 45 AND group_id = 10) OR (user_id = 41 AND group_id = 21)');
        DB::delete(prefixTable('roles_values'), 'folder_id = 21 AND role_id IN (1, 2)');
        DB::delete(prefixTable('users_roles'), 'user_id = 41 AND role_id = 2');
    }
    echo "Batched writable folder permissions and query count passed.\n";
}
