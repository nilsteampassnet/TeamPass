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
 * The right to create root folders opens no folder the account cannot access.
 * Runs in the disposable HTTP fixture of api_item_attachments_http.php, where account 41 has a
 * write role on shared folder 10. No role covers folder 90.
 */
function checkRootFolderRight(string $base, string $signingKey): void
{
    // A successful move rebuilds the whole tree: put the bounds of the shared fixture back afterwards.
    $bounds = DB::query('SELECT id, nleft, nright, nlevel FROM %b', prefixTable('nested_tree'));
    foreach ([[90, 0, 'closed', 101, 102], [91, 0, 'movable', 103, 104]] as $folder) {
        DB::insert(prefixTable('nested_tree'), array_combine(['id', 'parent_id', 'title', 'nleft', 'nright'], $folder));
    }
    DB::insert(prefixTable('roles_values'), ['role_id' => 1, 'folder_id' => 91, 'type' => 'W']);
    $claims = (array) JWT::decode(attachmentToken(41, $signingKey, '10,20,21,91'), new Key($signingKey, 'HS256'));
    $token = JWT::encode(['user_can_create_root_folder' => 1, 'user_can_manage_all_users' => 0, 'roles' => '1'] + $claims,
        $signingKey, 'HS256');

    $send = static function (string $method, string $route, array $body) use ($base, $token): array {
        $request = attachmentRequest($base, $method, '/api/index.php/v1/' . $route, $token, null,
            ['content_type' => 'application/json', 'body' => json_encode($body, JSON_THROW_ON_ERROR)]);
        return attachmentResult($request, curl_exec($request));
    };
    $item = ['label' => 'Planted', 'password' => 'Synthetic-1', 'login' => '', 'email' => '', 'url' => '',
        'tags' => '', 'anyone_can_modify' => 0];

    $accepted = [];
    foreach ([
        'item create' => ['POST', 'item/create', $item + ['folder_id' => 90]],
        'folder move' => ['PUT', 'folder/update', ['id' => 91, 'parent_id' => 90]],
        'folder create' => ['POST', 'folder/create', ['title' => 'Planted', 'complexity' => 0, 'parent_id' => 90]],
    ] as $operation => [$method, $route, $body]) {
        [$status] = $send($method, $route, $body);
        // The folder manager reports a closed parent as a validation error.
        if ($status !== ($operation === 'folder create' ? 422 : 403)) {
            $accepted[] = $operation . ' (HTTP ' . $status . ')';
        }
    }
    attachmentCheck($accepted === [], 'The root folder right opened a closed folder: ' . implode(', ', $accepted));
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_tree = 90', prefixTable('items')) === 0
        && (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE parent_id = 90', prefixTable('nested_tree')) === 0,
        'A refused request wrote into the closed folder');

    // Accessible targets stay open. The fixture schema is too small to store the item itself.
    [$status] = $send('POST', 'item/create', $item + ['folder_id' => 10]);
    attachmentCheck($status !== 403, 'An accessible folder no longer accepts items');
    foreach ([10, 0] as $parent) {
        [$status, $body] = $send('PUT', 'folder/update', ['id' => 91, 'parent_id' => $parent]);
        attachmentCheck($status === 200, 'Move to accessible parent ' . $parent . ' returned HTTP ' . $status . ': ' . $body);
    }

    DB::query('DELETE FROM %b WHERE id IN (90, 91)', prefixTable('nested_tree'));
    foreach ($bounds as $row) {
        DB::update(prefixTable('nested_tree'), array_diff_key($row, ['id' => 0]), 'id = %i', $row['id']);
    }
    DB::query('DELETE FROM %b WHERE event_type LIKE "folder%%"', prefixTable('websocket_events'));
    DB::delete(prefixTable('roles_values'), 'folder_id = %i', 91);
    echo "Root folder right refusals passed.\n";
}
