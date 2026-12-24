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
 * A read-only account changes nothing in shared folders, whatever its API rights and roles.
 * Runs in the disposable HTTP fixture of api_item_attachments_http.php, where account 45 is
 * read-only, holds a write role on shared folder 10 and owns personal folder 30.
 */
function checkReadOnlyAccount(string $base, string $signingKey, string $readOnly, string $writer): void
{
    // The most favourable account: every API right, a manager flag and root folder creation.
    DB::update(prefixTable('users'), ['gestionnaire' => 1], 'id = %i', 45);
    // Set explicitly: the fixture changes rights along the way, and a missing one would hide the bug.
    DB::update(prefixTable('api'), ['allowed_to_create' => 1, 'allowed_to_read' => 1, 'allowed_to_update' => 1,
        'allowed_to_delete' => 1], 'user_id = %i', 45);
    $claims = (array) JWT::decode($readOnly, new Key($signingKey, 'HS256'));
    $token = JWT::encode(['user_can_create_root_folder' => 1, 'user_can_manage_all_users' => 0, 'roles' => '1'] + $claims, $signingKey, 'HS256');
    foreach ([[301, 10], [302, 30], [303, 10]] as [$id, $folder]) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => $folder, 'label' => 'Before', 'perso' => $folder === 30 ? 1 : 0]);
        DB::insert(prefixTable('cache'), ['id' => $id]);
    }

    $send = static function (string $method, string $route, array $body, string $jwt) use ($base): array {
        $request = attachmentRequest($base, $method, '/api/index.php/v1/' . $route, $jwt, null,
            ['content_type' => 'application/json', 'body' => json_encode($body, JSON_THROW_ON_ERROR)]);
        return attachmentResult($request, curl_exec($request));
    };
    $newItem = ['label' => 'Created', 'password' => 'Synthetic-1', 'login' => '', 'email' => '', 'url' => '',
        'tags' => '', 'anyone_can_modify' => 0];
    $newFolder = ['title' => 'Created', 'complexity' => 0];

    // Report every accepted write at once: each one is a separate way around the account flag.
    $accepted = [];
    foreach ([
        'item update' => ['PUT', 'item/update', ['id' => 301, 'label' => 'After']],
        'item move out of a personal folder' => ['PUT', 'item/update', ['id' => 302, 'folder_id' => 10]],
        'item delete' => ['DELETE', 'item/delete', ['id' => 303]],
        'item create' => ['POST', 'item/create', $newItem + ['folder_id' => 10]],
        'folder create' => ['POST', 'folder/create', $newFolder + ['parent_id' => 10]],
        'root folder create' => ['POST', 'folder/create', $newFolder + ['parent_id' => 0]],
        'folder update' => ['PUT', 'folder/update', ['id' => 10, 'title' => 'Renamed']],
        'folder delete' => ['DELETE', 'folder/delete', ['id' => 10]],
    ] as $operation => [$method, $route, $body]) {
        [$status] = $send($method, $route, $body, $token);
        if ($status !== 403) {
            $accepted[] = $operation . ' (HTTP ' . $status . ')';
        }
    }
    attachmentCheck($accepted === [], 'A read-only account was not refused: ' . implode(', ', $accepted));
    attachmentCheck(DB::queryFirstField('SELECT label FROM %b WHERE id = 301', prefixTable('items')) === 'Before'
        && (int) DB::queryFirstField('SELECT id_tree FROM %b WHERE id = 302', prefixTable('items')) === 30
        && DB::queryFirstField('SELECT deleted_at FROM %b WHERE id = 303', prefixTable('items')) === null,
        'A refused request changed an item');

    // A direct folder grant does not lift the account flag either.
    DB::insert(prefixTable('users_groups'), ['user_id' => 45, 'group_id' => 10]);
    [$status] = $send('PUT', 'item/update', ['id' => 301, 'label' => 'After'], $token);
    attachmentCheck($status === 403, 'A direct grant made a read-only account write (HTTP ' . $status . ')');
    DB::delete(prefixTable('users_groups'), 'user_id = %i AND group_id = %i', 45, 10);

    // Its own personal folder stays writable, and the same shared write stays open to others.
    [$status] = $send('PUT', 'item/update', ['id' => 302, 'label' => 'After'], $token);
    attachmentCheck($status === 200, 'A read-only account lost its personal folder (HTTP ' . $status . ')');
    [$status] = $send('PUT', 'item/update', ['id' => 301, 'label' => 'After'], $writer);
    attachmentCheck($status === 200, 'A regular account can no longer edit (HTTP ' . $status . ')');

    DB::query('DELETE FROM %b WHERE id IN (301, 302, 303)', prefixTable('items'));
    DB::query('DELETE FROM %b WHERE id IN (301, 302, 303)', prefixTable('cache'));
    DB::update(prefixTable('users'), ['gestionnaire' => 0], 'id = %i', 45);
    DB::update(prefixTable('api'), ['allowed_to_delete' => 0], 'user_id = %i', 45);
    echo "Read-only account write refusals passed.\n";
}
