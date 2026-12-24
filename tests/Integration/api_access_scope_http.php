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
    string $signingKey,
    string $serverLog
): void {
    $route = '/api/index.php/v1/sync/state';
    $changes = '/api/index.php/v1/item/changes?mode=scope';
    foreach ([$route, $changes] as $path) {
        attachmentExpect(401, attachmentRequest($base, 'GET', $path), 'Anonymous scope');
        attachmentExpect(403, attachmentRequest($base, 'GET', $path, $admin), 'Admin scope');
        attachmentExpect(405, attachmentRequest($base, 'POST', $path, $reader), 'Scope method');
        attachmentExpect(400, attachmentRequest($base, 'GET', $path, $reader, null, '{}'), 'Scope request body');
        DB::update(prefixTable('api'), ['enabled' => 0], 'user_id = 42');
        attachmentExpect(401, attachmentRequest($base, 'GET', $path, $reader), 'Account API disabled');
        DB::update(prefixTable('api'), ['enabled' => 1], 'user_id = 42');
    }
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('api_catalogues')),
        'Rejected request allocated a catalogue');
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '/extra', $reader), 'Scope extra path');
    foreach (['include=items', 'previous=bad', 'include[]=folders', 'include=folders&%69nclude=folders'] as $bad) {
        attachmentExpect(400, attachmentRequest($base, 'GET', $route . '?' . $bad, $reader), 'Ambiguous state');
    }
    $initial = accessStateRequest($base, $reader);
    $mixedCase = '/api/index.php/v1/sync/StAtE';
    [, $body, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $mixedCase, $reader), 'Mixed-case state');
    attachmentCheck(json_decode($body, true, 512, JSON_THROW_ON_ERROR) === $initial
        && stripos($headers, 'Cache-Control: no-store') !== false, 'Mixed-case state changed the response');
    [, , $headers] = attachmentExpect(404, attachmentRequest($base, 'GET', $mixedCase . '/extra', $reader),
        'Mixed-case extra path');
    attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'Cacheable mixed-case error');
    attachmentCheck(array_keys($initial) === ['state_version', 'generation', 'permissions_tag', 'folders_tag',
        'state_tag', 'reconciliation_required'] && $initial['reconciliation_required'], 'Unexpected state');
    $query = '?include=folders&previous=' . $initial['state_tag'];
    $state = static fn () => accessStateRequest($base, $reader, $query);
    $first = $state();
    attachmentCheck(!$first['reconciliation_required'] && array_column($first['folders'], 'id') === [10]
        && $first['folders'][0]['access_type'] === 'NE', 'Initial folder grant');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'offline_vault_enabled', 'valeur' => '1']);
    $policy = $state();
    attachmentCheck($policy['permissions_tag'] !== $first['permissions_tag']
        && $policy['folders_tag'] === $first['folders_tag'], 'Policy change missed');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'offline_vault_enabled');
    $own = accessStateRequest($base, $writer, $query);
    attachmentCheck(array_column($own['folders'], 'id') === [10, 20, 21] && $own['folders'][2]['is_personal']
        && $own['folders'][1]['is_personal_root'] && $own['reconciliation_required'], 'Own personal subtree');
    attachmentCheck(array_column(accessStateRequest($base, $readOnly, $query)['folders'], 'id') === [10, 30],
        'Read-only personal scope');
    $limited = attachmentToken(41, $signingKey, '21');
    $child = accessStateRequest($base, $limited, $query)['folders'];
    attachmentCheck(count($child) === 1 && $child[0]['id'] === 21 && $child[0]['parent_id'] === null,
        'Ancestor outside signed scope');
    DB::insert(prefixTable('nested_tree'), ['id' => 22, 'parent_id' => 0, 'title' => '42',
        'nleft' => 3, 'nright' => 6, 'personal_folder' => 1]);
    attachmentCheck(array_column(accessStateRequest($base, $writer, $query)['folders'], 'id') === [10]
        && accessStateRequest($base, $limited, $query)['folders'] === [], 'Ambiguous personal ownership');
    DB::delete(prefixTable('nested_tree'), 'id = 22');
    DB::update(prefixTable('users'), ['personal_folder' => 0], 'id = 41');
    attachmentCheck(array_column(accessStateRequest($base, $writer, $query)['folders'], 'id') === [10],
        'Personal access disabled');
    DB::update(prefixTable('users'), ['personal_folder' => 1], 'id = 41');
    DB::update(prefixTable('nested_tree'), ['title' => 'Private'], 'id = 21');
    attachmentCheck($state() === $first, 'Unrelated personal edit changed state');
    DB::update(prefixTable('nested_tree'), ['title' => 'child'], 'id = 21');
    $other = accessStateRequest($base, $readOnly);
    DB::update(prefixTable('roles_values'), ['type' => 'R'], 'role_id = 1');
    attachmentCheck(accessStateRequest($base, $writer)['permissions_tag'] !== $own['permissions_tag']
        && accessStateRequest($base, $readOnly)['permissions_tag'] !== $other['permissions_tag']
        && $state() === $first, 'Shared role change was not isolated to its members');
    DB::update(prefixTable('roles_values'), ['type' => 'W'], 'role_id = 1');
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
    DB::update(prefixTable('users'), ['gestionnaire' => 1], 'id = 42');
    $manager = $state();
    attachmentCheck($manager['reconciliation_required'] && $manager['folders'] === $first['folders'],
        'Manager flag granted unrelated folders');
    DB::update(prefixTable('users'), ['gestionnaire' => 0], 'id = 42');
    attachmentCheck($state() === $first, 'State drift after restoring rights');
    // Simulate an incomplete upgrade. Only the server should see the failing column.
    DB::query('ALTER TABLE %b RENAME COLUMN deletion_protected TO saved_protection', prefixTable('nested_tree'));
    try {
        [, $body] = attachmentExpect(500, attachmentRequest($base, 'GET', $route . $query, $reader), 'Scope schema error');
        $problem = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck($problem['detail'] === 'Could not read synchronization state.'
            && !str_contains($body, 'deletion_protected'), 'Scope diagnostic reached the client');
        attachmentCheck(preg_match('/SyncController::stateAction failed: .*Unknown column .*deletion_protected.*$/mi',
            file_get_contents($serverLog), $match) === 1, 'Missing scope schema diagnostic');
        attachmentCheck(!str_contains($match[0], $reader) && !str_contains($match[0], $initial['state_tag'])
            && !str_contains($match[0], 'SELECT '), 'Scope diagnostic logged request or SQL data');
    } finally {
        DB::query('ALTER TABLE %b RENAME COLUMN saved_protection TO deletion_protected', prefixTable('nested_tree'));
    }
    echo "Access state, personal isolation and live folder permissions passed.\n";
}

/** Reconcile a catalogue through two independent HTTP processes and a live database. */
function checkScopeCatalogue(string $base, string $secondBase, string $reader, string $writer, string $signingKey): void
{
    $route = '/api/index.php/v1/item/changes?mode=scope';
    $page = static function (?string $cursor = null, int $limit = 200, ?string $token = null) use ($route, $reader, $base): array {
        $url = $route . '&limit=' . $limit . ($cursor === null ? '' : '&cursor=' . $cursor);
        [, $body, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $url, $token ?? $reader), 'Scope sync');
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false && $data['mode'] === 'scope'
            && count($data['changed']) + count($data['removed']) <= $limit, 'Invalid scope envelope');
        foreach ($data['changed'] as $entry) {
            attachmentCheck(array_keys($entry) === ['id', 'folder_id', 'label', 'revision', 'revision_changed_at', 'ref']
                && preg_match('/^[a-f0-9]{64}$/D', $entry['ref']), 'Unexpected scoped fields');
        }
        foreach ($data['removed'] as $entry) {
            attachmentCheck(array_keys($entry) === ['ref'], 'Disclosed an inaccessible ID');
        }
        if ($data['full_sync_required']) {
            attachmentCheck($data['cursor'] === null && !$data['changed'] && !$data['removed']
                && !$data['has_more'] && $data['state'] === null, 'Unsafe scope reset');
        } else {
            attachmentCheck(str_starts_with($data['cursor'], 'ac1_')
                && $data['has_more'] === ($data['state'] === null), 'Premature scope result');
        }
        return $data;
    };
    DB::insert(prefixTable('nested_tree'), [
        'id' => 80, 'parent_id' => 0, 'title' => 'Empty', 'nleft' => 9, 'nright' => 10,
    ]);
    foreach ([601, 602, 603, 604] as $id) {
        DB::insert(prefixTable('items'), [
            'id' => $id, 'label' => 'Entry ' . $id, 'id_tree' => $id === 604 ? 80 : 10,
            'pw' => 'unreadable', 'restricted_to' => $id === 603 ? '41' : '',
        ]);
        if ($id !== 604) {
            DB::insert(prefixTable('sharekeys_items'), ['user_id' => 42, 'object_id' => $id, 'share_key' => 'unreadable']);
        }
    }
    // Neither endpoint may populate a cold folder cache or record an item opening.
    DB::delete(prefixTable('cache_tree'), 'user_id = 42');
    $first = $page(null, 1);
    $retry = $route . '&limit=1&cursor=' . $first['cursor'];
    DB::update(prefixTable('api'), ['allowed_to_read' => 0], 'user_id = 42');
    [, $body, $headers] = attachmentExpect(403, attachmentRequest($base, 'GET', $retry, $reader), 'Lost read access');
    attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false && !str_contains($body, 'Entry ')
        && !DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('api_catalogue_items')),
        'Denied poll exposed metadata or acknowledged a pending page');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = 42');
    $second = $page($first['cursor'], 1);
    attachmentCheck(array_column($first['changed'], 'id') === [601] && array_column($second['changed'], 'id') === [602],
        'Initial scope leaked a restricted item');
    $ref = $first['changed'][0]['ref'];
    attachmentCheck($page()['changed'][0]['ref'] !== $ref, 'Reference shared between catalogues');
    attachmentCheck($page($second['cursor'], 10, $writer)['full_sync_required'], 'Foreign cursor accepted');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE user_id = 42', prefixTable('cache_tree')),
        'Initial scope pages populated the folder cache');
    // The historical routes below still run their own folder cache initialization.
    attachmentExpect(400, attachmentRequest($base, 'GET',
        '/api/index.php/v1/item/changes?mode=summary&cursor=' . $second['cursor'], $reader), 'Mode switch');
    attachmentExpect(400, attachmentRequest($base, 'GET',
        '/api/index.php/v1/item/changes?since=0&cursor=' . $second['cursor'], $reader), 'Missing mode');
    attachmentExpect(404, attachmentRequest($base, 'GET',
        '/api/index.php/v1/item/changes/extra?mode=scope', $reader), 'Scope extra path');
    attachmentExpect(400, attachmentRequest($base, 'GET', $route . '&filter=1', $reader), 'Unknown scope option');
    DB::delete(prefixTable('cache_tree'), 'user_id = 42');
    $initial = $page($second['cursor']);
    $state = $initial['state'];
    attachmentCheck($state['scope_changed'] && $state['state_tag'] === accessStateRequest($base, $reader)['state_tag'],
        'Inconsistent initial state');
    $idle = $page($initial['cursor']);
    attachmentCheck(!$idle['state']['scope_changed'] && $state['access_scope'] === $idle['state']['access_scope'],
        'Quiet poll advanced scope');
    DB::update(prefixTable('items'), ['label' => 'Updated'], 'id = 601');
    resetItemRevisionMemo();
    bumpItemRevision(601, 'updated', 41);
    $edit = $page($idle['cursor'], 1);
    attachmentCheck($edit['changed'][0]['ref'] === $ref && $edit['has_more'], 'Journal update lost reference');
    $afterEdit = $page($edit['cursor']);
    attachmentCheck(!$afterEdit['state']['scope_changed'], 'Content change altered scope');

    // Drop an unacknowledged offer after an individual restriction changes.
    DB::update(prefixTable('items'), ['label' => 'Lost response'], 'id = 601');
    $lost = $page($afterEdit['cursor']);
    DB::update(prefixTable('items'), ['restricted_to' => '41'], 'id = 601');
    $drop = $page($afterEdit['cursor']);
    attachmentCheck($drop['removed'] === [['ref' => $ref]] && !$drop['changed'] && $drop['state']['scope_changed']
        && $drop['state']['state_tag'] === $state['state_tag'] && $drop === $page($afterEdit['cursor']),
        'Individual loss or retry failed');
    attachmentCheck($page($lost['cursor'])['full_sync_required'], 'Obsolete offer accepted');
    DB::insert(prefixTable('restriction_to_roles'), ['role_id' => 3, 'item_id' => 601]);
    setUserRoles(42, [3], 'oauth2');
    $oauth = $page($drop['cursor']);
    attachmentCheck($oauth['state']['scope_changed'] && array_column($oauth['changed'], 'id') === [601],
        'OAuth2 role did not restore existing item');
    removeUserRolesBySource(42, 'oauth2');
    $revoke = $page($oauth['cursor']);
    attachmentCheck($revoke['removed'] === [['ref' => $ref]], 'OAuth2 role removal missed');
    DB::update(prefixTable('items'), ['restricted_to' => ''], 'id = 601');
    DB::delete(prefixTable('restriction_to_roles'), 'item_id = 601');
    $again = $page($revoke['cursor']);
    attachmentCheck(array_column($again['changed'], 'id') === [601], 'Last restriction removal missed');

    DB::insert(prefixTable('users_groups'), ['user_id' => 42, 'group_id' => 80]);
    $empty = $page($again['cursor']);
    attachmentCheck(!$empty['changed'] && $empty['state']['scope_changed'], 'Empty folder grant missed');
    DB::update(prefixTable('nested_tree'), ['title' => 'Renamed'], 'id = 80');
    $tree = $page($empty['cursor']);
    attachmentCheck($tree['state']['folders_tag'] !== $empty['state']['folders_tag']
        && $tree['state']['permissions_tag'] === $empty['state']['permissions_tag'], 'Tree-only update');
    DB::insert(prefixTable('sharekeys_items'), ['user_id' => 42, 'object_id' => 604, 'share_key' => 'ready']);
    $late = $page($tree['cursor']);
    attachmentCheck(array_column($late['changed'], 'id') === [604] && $late['state']['scope_changed'], 'Late key');
    $renewed = attachmentToken(42, $signingKey, '');
    $resumed = $page($late['cursor'], 200, $renewed);
    attachmentCheck(!$resumed['state']['scope_changed'] && !$resumed['full_sync_required'], 'Session renewal');

    // Both polls must observe a role revocation committed during their lock wait.
    DB::insert(prefixTable('restriction_to_roles'), ['role_id' => 3, 'item_id' => 603]);
    setUserRoles(42, [3], 'oauth2');
    $granted = $page($resumed['cursor']);
    attachmentCheck(array_column($granted['changed'], 'id') === [603], 'Missing role-based item');
    $url = $route . '&cursor=' . $granted['cursor'];
    $result = concurrentCataloguePoll(42, [
        attachmentRequest($base, 'GET', $url, $reader),
        attachmentRequest($secondBase, 'GET', $url, $reader),
    ], static function (): void {
        DB::delete(prefixTable('users_roles'), 'user_id = 42 AND source = %s', 'oauth2');
    }, 200);
    attachmentCheck($result['state']['scope_changed'] && !$result['changed']
        && $result['removed'] === [['ref' => $granted['changed'][0]['ref']]]
        && $result['state']['permissions_tag'] === $resumed['state']['permissions_tag'], 'Stale post-lock rights');
    DB::delete(prefixTable('restriction_to_roles'), 'item_id = 603');
    removeUserRolesBySource(42, 'ad');
    $revoked = $page($result['cursor'], 1);
    attachmentCheck($revoked['has_more'] && $revoked['removed'] === [['ref' => $ref]], 'First denied item');
    $revoked = $page($revoked['cursor']);
    attachmentCheck($revoked['removed'] === [['ref' => $second['changed'][0]['ref']]], 'Second denied item');
    $done = $page($revoked['cursor']);
    attachmentCheck($done['state']['scope_changed'] && !$done['has_more'], 'Paged loss forgotten');
    setUserRoles(42, [2], 'ad');
    $restored = $page($done['cursor']);
    attachmentCheck(array_column($restored['changed'], 'id') === [601, 602], 'Directory role restore missed');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE user_id = 42', prefixTable('cache_tree')),
        'Scope polling populated the folder cache');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item >= 601', prefixTable('log_items'))
        && !DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id >= 601 AND viewed_no <> 0', prefixTable('items')),
        'Scope polling recorded an item opening');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE item_id >= 601', prefixTable('items_revisions')) === 1,
        'Expected only the explicit content edit in the journal');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'recovery_generation', 'valeur' => str_repeat('c', 32)]);
    attachmentCheck($page($restored['cursor'])['full_sync_required']
        && accessStateRequest($base, $reader)['generation'] !== $state['generation'], 'Recovery did not reset scope');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'recovery_generation');
    // Replace the journal and reuse a sequence number before the next poll.
    $revision = (int) DB::queryFirstField('SELECT MAX(revision) FROM %b', prefixTable('items_revisions'));
    attachmentCheck($revision > 0, 'Missing journal fixture');
    DB::delete(prefixTable('items_revisions'), 'item_id = 601');
    attachmentCheck($page($restored['cursor'])['full_sync_required'], 'Journal rollback missed');
    foreach ([$revision, $revision + 1] as $number) {
        DB::insert(prefixTable('items_revisions'), [
            'revision' => $number, 'item_id' => 603, 'folder_id' => 10, 'previous_folder_id' => 0,
            'action' => 'created', 'changed_by' => 41, 'changed_at' => time(),
        ]);
    }
    attachmentCheck($page($restored['cursor'])['full_sync_required'], 'Reused journal sequence missed');
    DB::delete(prefixTable('items_revisions'), 'revision = %i', $revision);
    attachmentCheck(!$page($restored['cursor'])['full_sync_required'], 'Valid pruning boundary rejected');
    DB::update(prefixTable('roles_values'), ['type' => 'NE'], 'role_id = 2');
    DB::delete(prefixTable('users_groups'), 'user_id = 42 AND group_id = 80');
    DB::delete(prefixTable('nested_tree'), 'id = 80');
    DB::delete(prefixTable('api_catalogues'), 'id > 0');
    DB::delete(prefixTable('items_revisions'), 'item_id >= 601');
    DB::delete(prefixTable('sharekeys_items'), 'object_id >= 601');
    DB::delete(prefixTable('items'), 'id >= 601');
    echo "Scope sync, grants, restrictions, replay, concurrency and recovery passed.\n";
}

/** Change authorization only after both HTTP workers have reached their catalogue locks. */
function concurrentCataloguePoll(int $userId, array $handles, callable $change, int $expectedStatus): array
{
    $multi = curl_multi_init();
    DB::startTransaction();
    try {
        DB::query('SELECT id FROM %b WHERE user_id = %i FOR UPDATE', prefixTable('api_catalogues'), $userId);
        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        $deadline = microtime(true) + 5;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.01);
            // Only count this fixture account's reads on the disposable catalogue.
            $waiting = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND DB = DATABASE() AND INFO LIKE %s',
                '%' . prefixTable('api_catalogues') . '%FOR UPDATE%'
            );
        } while ($running === 2 && $waiting !== 2 && microtime(true) < $deadline);
        attachmentCheck($waiting === 2, 'Expected both polls to reach the catalogue lock');
        $change();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
    do {
        curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 0.05);
        }
    } while ($running);
    $responses = [];
    foreach ($handles as $handle) {
        [$status, $body] = attachmentResult($handle, curl_multi_getcontent($handle));
        attachmentCheck($status === $expectedStatus, 'Unexpected catalogue poll status ' . $status);
        $responses[] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        curl_multi_remove_handle($multi, $handle);
    }
    attachmentCheck($responses[0] === $responses[1], 'Concurrent catalogue replies diverged');
    return $responses[0];
}
