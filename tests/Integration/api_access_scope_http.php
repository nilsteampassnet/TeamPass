<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Fetch the live projection through the production router. */
function accessStateRequest(string $base, string $token, string $query = ''): array
{
    [, $body, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET',
        '/api/index.php/v1/sync/state' . $query, $token), 'Sync state');
    attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'Cacheable scope');
    return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
}

/** Check permissions independently from item revisions, warm caches and event delivery. */
function checkAccessScopeState(
    string $base,
    string $reader,
    string $writer,
    string $admin,
    string $readOnly,
    string $signingKey
): void {
    $route = '/api/index.php/v1/sync/state';
    attachmentExpect(401, attachmentRequest($base, 'GET', $route), 'Anonymous scope');
    attachmentExpect(403, attachmentRequest($base, 'GET', $route, $admin), 'Admin scope');
    attachmentExpect(405, attachmentRequest($base, 'POST', $route, $reader), 'Scope method');
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '/extra', $reader), 'Scope extra path');
    foreach (['include=items', 'previous=bad', 'include[]=folders', 'include=folders&%69nclude=folders'] as $bad) {
        attachmentExpect(400, attachmentRequest($base, 'GET', $route . '?' . $bad, $reader), 'Ambiguous state');
    }
    $initial = accessStateRequest($base, $reader);
    attachmentCheck(array_keys($initial) === ['state_version', 'generation', 'permissions_tag', 'folders_tag',
        'state_tag', 'reconciliation_required'] && $initial['reconciliation_required'], 'Unexpected state');
    $query = '?include=folders&previous=' . $initial['state_tag'];
    $state = static fn () => accessStateRequest($base, $reader, $query);
    $first = $state();
    attachmentCheck(!$first['reconciliation_required'] && array_column($first['folders'], 'id') === [10]
        && $first['folders'][0]['access_type'] === 'NE', 'Initial folder grant');
    $own = accessStateRequest($base, $writer, $query);
    attachmentCheck(array_column($own['folders'], 'id') === [10, 20, 21] && $own['folders'][2]['is_personal']
        && $own['folders'][1]['is_personal_root'] && $own['reconciliation_required'], 'Own personal subtree');
    attachmentCheck(array_column(accessStateRequest($base, $readOnly, $query)['folders'], 'id') === [10, 30],
        'Read-only personal scope');
    $limited = attachmentToken(41, $signingKey, '21');
    $child = accessStateRequest($base, $limited, $query)['folders'];
    attachmentCheck(count($child) === 1 && $child[0]['id'] === 21 && $child[0]['parent_id'] === null,
        'Ancestor outside signed scope');
    DB::update(prefixTable('nested_tree'), ['title' => 'Private'], 'id = 21');
    attachmentCheck($state() === $first, 'Unrelated personal edit changed state');
    DB::update(prefixTable('nested_tree'), ['title' => 'child'], 'id = 21');
    DB::update(prefixTable('roles_values'), ['type' => 'R'], 'role_id = 2');
    $changed = $state();
    attachmentCheck($changed['reconciliation_required'] && $changed['folders'][0]['access_type'] === 'R'
        && $changed['permissions_tag'] !== $first['permissions_tag'], 'Role change missed');
    DB::insert(prefixTable('users_groups'), ['user_id' => 42, 'group_id' => 10]);
    attachmentCheck($state()['folders'][0]['access_type'] === 'W', 'Direct grant priority');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    attachmentCheck($state()['folders'] === [], 'Denial lost');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 42');
    DB::delete(prefixTable('users_groups'), 'user_id = 42');
    DB::update(prefixTable('roles_values'), ['type' => 'NE'], 'role_id = 2');
    DB::update(prefixTable('api'), ['allowed_to_update' => 0], 'user_id = 42');
    attachmentCheck($state()['reconciliation_required'], 'API write revocation missed');
    DB::update(prefixTable('api'), ['allowed_to_update' => 1, 'allowed_to_read' => 0], 'user_id = 42');
    attachmentExpect(403, attachmentRequest($base, 'GET', $route, $reader), 'Lost API read');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = 42');
    attachmentCheck($state() === $first, 'State drift after restoring rights');
    echo "Access state, personal isolation and live folder permissions passed.\n";
}
