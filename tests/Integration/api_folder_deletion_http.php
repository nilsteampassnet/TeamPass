<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Deleting a folder takes its subfolders: each of them must be writable by the caller.
 * Runs in the disposable HTTP fixture of api_item_attachments_http.php, where account 41 has the
 * write role 1.
 */
function checkFolderDeletion(string $base, string $signingKey): void
{
    // A deletion rebuilds the whole tree: put the bounds of the shared fixture back afterwards.
    $bounds = DB::query('SELECT id, nleft, nright, nlevel FROM %b', prefixTable('nested_tree'));
    $folders = [[80, 0, 'parent', 201, 206], [81, 80, 'child', 202, 205], [82, 81, 'grandchild', 203, 204]];
    foreach ($folders as $folder) {
        DB::insert(prefixTable('nested_tree'), array_combine(['id', 'parent_id', 'title', 'nleft', 'nright'], $folder));
    }
    DB::insert(prefixTable('items'), ['id' => 801, 'id_tree' => 82, 'label' => 'Kept item']);
    foreach ([80, 81] as $id) {
        DB::insert(prefixTable('roles_values'), ['role_id' => 1, 'folder_id' => $id, 'type' => 'W']);
    }

    $token = static function (string $accessible) use ($signingKey): string {
        $claims = (array) JWT::decode(attachmentToken(41, $signingKey, $accessible), new Key($signingKey, 'HS256'));
        return JWT::encode(['user_can_create_root_folder' => 0, 'user_can_manage_all_users' => 0, 'is_manager' => 1,
            'user_manager' => 1, 'gestionnaire' => 1, 'allowed_to_delete' => 1, 'roles' => '1'] + $claims, $signingKey, 'HS256');
    };
    DB::update(prefixTable('users'), ['gestionnaire' => 1], 'id = 41');
    DB::update(prefixTable('api'), ['allowed_to_delete' => 1], 'user_id = 41');
    $delete = static fn (string $jwt): CurlHandle => attachmentRequest($base, 'DELETE', '/api/index.php/v1/folder/delete?id=80', $jwt);
    $kept = static fn (): bool => (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id IN (80, 81, 82)', prefixTable('nested_tree')) === 3
        && (int) DB::queryFirstField('SELECT inactif FROM %b WHERE id = 801', prefixTable('items')) === 0;

    attachmentExpect(403, $delete($token('10,20,21,80,81')), 'Deletion over an inaccessible subfolder');
    attachmentCheck($kept(), 'A refused deletion removed an inaccessible subfolder');

    DB::insert(prefixTable('roles_values'), ['role_id' => 1, 'folder_id' => 82, 'type' => 'R']);
    attachmentExpect(403, $delete($token('10,20,21,80,81,82')), 'Deletion over a read-only subfolder');
    attachmentCheck($kept(), 'A refused deletion removed a read-only subfolder');

    DB::update(prefixTable('roles_values'), ['type' => 'W'], 'role_id = 1 AND folder_id = 82');
    $writer = $token('10,20,21,80,81,82');
    [, $body] = attachmentExpect(200, $delete($writer), 'Deletion of a fully writable subtree');
    attachmentCheck((int) json_decode($body, true)['deleted_items_count'] === 1 && !$kept(), 'The subtree was not deleted');

    DB::delete(prefixTable('items'), 'id = 801');
    DB::delete(prefixTable('roles_values'), 'folder_id IN (80, 81, 82)');
    DB::delete(prefixTable('misc'), 'type = "folder_deleted"');
    DB::delete(prefixTable('log_items'), 'id_item = 801');
    DB::delete(prefixTable('items_revisions'), 'item_id = 801');
    DB::update(prefixTable('users'), ['gestionnaire' => 0], 'id = 41');
    DB::update(prefixTable('api'), ['allowed_to_delete' => 0], 'user_id = 41');
    foreach ($bounds as $row) {
        DB::update(prefixTable('nested_tree'), array_diff_key($row, ['id' => 0]), 'id = %i', $row['id']);
    }
    DB::query('DELETE FROM %b WHERE event_type LIKE "folder%%" OR target_id = 801', prefixTable('websocket_events'));
    echo "Folder deletion scope passed.\n";
}
