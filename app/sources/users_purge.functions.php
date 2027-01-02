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
 * @file      users_purge.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/attachment_purge.php';

if (function_exists('loadClasses') && !class_exists('DB')) {
    loadClasses('DB');
}

require_once __DIR__ . '/avatar_storage.php';

/**
 * Hard-delete a previously soft-deleted user.
 *
 * The user MUST already be soft-deleted (deleted_at > 0).
 * The worker passes its configured attachment directory for post-commit cleanup.
 *
 * @return array{error:bool, message_key:string, debug?:string}
 */
function tpPurgeDeletedUserById(int $userId, string $uploadDirectory): array
{
    // Ensure DB is loaded (for workers)
    if (function_exists('loadClasses') && !class_exists('DB')) {
        loadClasses('DB');
    }

    DB::startTransaction();
    try {
        if (!lockDeletedAccountForPurge($userId)) {
            DB::rollback();
            return ['error' => true, 'message_key' => 'user_not_found_or_not_deleted'];
        }
        // Delete private keys
        DB::delete(prefixTable('user_private_keys'), 'user_id = %i', $userId);

        // Delete user api
        DB::delete(prefixTable('api'), 'user_id = %i', $userId);

        // Delete extension tokens and API sessions: both hold a wrapped copy of the private key
        DB::delete(prefixTable('api_tokens'), 'user_id = %i', $userId);
        DB::delete(prefixTable('api_sessions'), 'user_id = %i', $userId);
        // Sign-in passkeys, some holding a copy of the private key
        DB::delete(prefixTable('user_webauthn_credentials'), 'user_id = %i', $userId);

        // Browsers the account signed in from
        DB::delete(prefixTable('users_known_devices'), 'user_id = %i', $userId);

        // Sessions of a shared account, and what tied the item history to them
        tpWebSessionsForget($userId);

        // Delete cache
        DB::delete(prefixTable('cache'), 'author = %i', $userId);

        // Delete cache_tree
        DB::delete(prefixTable('cache_tree'), 'user_id = %i', $userId);

        // Delete tokens
        DB::delete(prefixTable('tokens'), 'user_id = %i', $userId);

        $purgedAttachments = [];
        // Delete personal folder and subfolders
        $personalRootId = personalRootFolderId($userId);

        if ($personalRootId > 0) {
            $tree = new \TeampassClasses\NestedTree\NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
            $folders = $tree->getDescendants($personalRootId, true);
            foreach ($folders as $folder) {
                // delete folder
                DB::delete(prefixTable('nested_tree'), 'id = %i AND personal_folder = %i', (int) $folder->id, 1);

                array_push($purgedAttachments, ...purgePersonalFolderItems((int) $folder->id, 0));
            }

            // rebuild tree
            $tree = new \TeampassClasses\NestedTree\NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
            $tree->rebuild();
        }

        // Delete objects keys (function exists in main.functions.php)
        deleteUserObjetsKeys($userId);

        // Delete any process related to user
        $processes = DB::query(
            'SELECT increment_id
            FROM ' . prefixTable('background_tasks') . '
            WHERE JSON_EXTRACT(arguments, "$.new_user_id") = %i',
            $userId
        );
        $processId = -1;
        foreach ($processes as $process) {
            DB::delete(prefixTable('background_subtasks'), 'task_id = %i', (int) $process['increment_id']);
            $processId = (int) $process['increment_id'];
        }
        if ($processId > -1) {
            DB::delete(prefixTable('background_tasks'), 'increment_id = %i', $processId);
        }

        // Delete Roles
        DB::delete(prefixTable('users_roles'), 'user_id = %i', $userId);

        // Delete Groups
        DB::delete(prefixTable('users_groups'), 'user_id = %i', $userId);
        DB::delete(prefixTable('users_groups_forbidden'), 'user_id = %i', $userId);

        // Delete Latest items
        DB::delete(prefixTable('users_latest_items'), 'user_id = %i', $userId);

        // Delete favorites
        DB::delete(prefixTable('users_favorites'), 'user_id = %i', $userId);

        $deletedAvatars = deleteAccountCollectAvatars($userId);

        DB::commit();
        cleanupPurgedItemAttachments($purgedAttachments, $uploadDirectory);

        cleanupUserAvatars($deletedAvatars);
        return [
            'error' => false,
            'message_key' => 'user_purged_successfully',
        ];
    } catch (Throwable $e) {
        DB::rollback();
        return [
            'error' => true,
            'message_key' => 'an_error_occurred',
            'debug' => $e->getMessage(),
        ];
    }
}
