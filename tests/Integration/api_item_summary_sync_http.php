<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Exercise the real router and two independent HTTP processes sharing the same database. */
function checkItemSummarySync(
    string $base,
    string $secondBase,
    string $reader,
    string $writer,
    string $administrator,
    string $readOnly,
    string $signingKey
): void {
    $route = '/api/index.php/v1/item/changes?mode=summary';
    $page = static function (?string $cursor = null, int $limit = 200, ?string $token = null) use ($route, $base, $reader): array {
        $url = $route . '&limit=' . $limit . ($cursor === null ? '' : '&cursor=' . $cursor);
        [, $body, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $url, $token ?? $reader), 'Catalogue');
        attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'Cacheable catalogue');
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck(array_keys($data) === ['mode', 'phase', 'cursor', 'has_more', 'full_sync_required', 'changed', 'removed']
            && $data['mode'] === 'summary' && count($data['changed']) + count($data['removed']) <= $limit, 'Unexpected envelope');
        foreach ($data['changed'] as $entry) {
            attachmentCheck(array_keys($entry) === ['id', 'folder_id', 'label', 'revision', 'revision_changed_at'],
                'Unexpected item fields');
        }
        foreach ($data['removed'] as $entry) {
            attachmentCheck(array_keys($entry) === ['id'], 'Excess removal information');
        }
        if ($data['full_sync_required']) {
            attachmentCheck($data['cursor'] === null && !$data['has_more'] && !$data['removed'] && !$data['changed'], 'Unsafe reset');
        } else {
            attachmentCheck(preg_match('/^sc1_[a-f0-9]{64}$/D', $data['cursor']) === 1, 'Invalid cursor');
        }
        return $data;
    };
    $drain = static function (array &$cache, ?string $cursor = null, int $size = 2) use ($page): string {
        for ($count = 0; $count < 30; ++$count) {
            $result = $page($cursor, $size);
            attachmentCheck(!$result['full_sync_required'], 'Unexpected reset');
            foreach ($result['changed'] as $row) {
                $cache[$row['id']] = $row;
            }
            foreach ($result['removed'] as $drop) {
                attachmentCheck(isset($cache[$drop['id']]), 'Unknown item removed');
                unset($cache[$drop['id']]);
            }
            $cursor = $result['cursor'];
            if (!$result['has_more']) {
                ksort($cache);
                return $cursor;
            }
        }
        throw new RuntimeException('Catalogue did not converge');
    };

    foreach (['&since=0', '&generation=', '&limit=0', '&%6dode=summary', '&limit[]=1', '&cursor=123', '&folders=10'] as $bad) {
        attachmentExpect(400, attachmentRequest($base, 'GET', $route . $bad, $reader), 'Invalid summary options');
    }
    attachmentExpect(400, attachmentRequest($base, 'GET', $route, $reader, null,
        ['content_type' => 'application/json', 'body' => '{"since":0}']), 'Body replaced metadata mode');
    attachmentExpect(405, attachmentRequest($base, 'POST', $route, $reader), 'Unsupported sync method');
    attachmentExpect(400, attachmentRequest($base, 'GET', '/api/index.php/v1/item/changes?cursor=unknown', $reader),
        'Missing mode and since');
    attachmentExpect(400, attachmentRequest($base, 'GET', '/api/index.php/v1/item/changes?mode=unknown&since=0', $reader),
        'Unknown mode selected the historical feed');
    attachmentExpect(401, attachmentRequest($base, 'GET', $route), 'Anonymous sync');
    attachmentExpect(403, attachmentRequest($base, 'GET', $route, $administrator), 'Admin sync');
    DB::update(prefixTable('api'), ['allowed_to_read' => 0], 'user_id = 42');
    attachmentExpect(403, attachmentRequest($base, 'GET', $route, $reader), 'Read right lost');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = 42');
    $empty = $page();
    attachmentCheck(!$empty['has_more'] && !$page($empty['cursor'])['full_sync_required'], 'Empty journal reset loop');

    $add = static function (int $id, int $folder = 10, string $restricted = '', bool $ready = true): void {
        DB::insert(prefixTable('items'), [
            'id' => $id, 'label' => 'R&amp;D &lt;O&#039;Brien&gt; &quot;QA&quot;', 'id_tree' => $folder,
            'pw' => 'unreadable', 'restricted_to' => $restricted, 'revision_changed_at' => null,
        ]);
        if ($ready) {
            foreach ([41, 42, 45] as $actor) {
                DB::insert(prefixTable('sharekeys_items'), [
                    'object_id' => $id, 'user_id' => $actor, 'share_key' => 'unreadable', 'encryption_version' => 1,
                ]);
            }
        }
    };
    $change = static function (int $id, array $update, string $action = 'updated', int $source = 0): int {
        DB::update(prefixTable('items'), $update, 'id = %i', $id);
        resetItemRevisionMemo();
        $revision = bumpItemRevision($id, $action, 41, null, $source);
        attachmentCheck($revision > 0, 'Missing fixture revision');
        return $revision;
    };

    $sessionKey = DB::queryFirstField('SELECT encrypted_private_key FROM %b WHERE user_id = 42', prefixTable('api_sessions'));
    DB::update(prefixTable('api_sessions'), ['encrypted_private_key' => null], 'user_id = 42');
    foreach ([501, 502, 503] as $id) {
        $add($id);
    }
    $add(504, 10, '41');
    $add(505, 21);
    $add(506, 10, '', false);
    $add(507, 30);
    DB::insert(prefixTable('items_otp'), ['item_id' => 501, 'secret' => 'unreadable']);
    DB::insert(prefixTable('categories_items'), ['id' => 501, 'item_id' => 501, 'encryption_type' => 'encrypted']);
    $first = $page(null, 2);
    attachmentCheck($first['phase'] === 'initial' && $first['has_more'] && array_column($first['changed'], 'id') === [501, 502]
        && $first['changed'][0]['label'] === 'R&D <O\'Brien> "QA"' && $first['changed'][0]['revision_changed_at'] === null,
        'Initial projection, order or personal scope');
    attachmentCheck(in_array(505, array_column($page(null, 200, $writer)['changed'], 'id'), true), 'Owner personal folder missing');
    attachmentCheck(in_array(507, array_column($page(null, 200, $readOnly)['changed'], 'id'), true), 'Read-only catalogue');
    attachmentCheck($page($first['cursor'], 2, $writer)['full_sync_required'], 'Cross-account cursor accepted');
    // Fail after the membership insert but before the next cursor can be committed.
    $trigger = prefixTable('fail_catalogue_update');
    DB::query("CREATE TRIGGER %b BEFORE UPDATE ON %b FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'catalogue rollback'",
        $trigger, prefixTable('api_catalogues'));
    try {
        [, $failure] = attachmentExpect(500, attachmentRequest($base, 'GET', $route . '&cursor=' . $first['cursor'], $reader),
            'Failed page acknowledgement');
        attachmentCheck(!str_contains($failure, 'catalogue rollback') && !str_contains($failure, $first['cursor']),
            'Database details leaked on failure');
        attachmentCheck(!(int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('api_catalogue_items')),
            'Failed acknowledgement advanced membership');
    } finally {
        DB::query('DROP TRIGGER %b', $trigger);
    }
    $independent = [];
    $otherCursor = $drain($independent);
    $cache = array_column($first['changed'], null, 'id');
    $change(501, ['label' => 'Last']);
    $change(502, ['deleted_at' => time(), 'inactif' => 1], 'deleted');
    $add(508);
    $change(508, ['label' => 'First'], 'created');
    $cursor = $drain($cache, $first['cursor']);
    attachmentCheck(array_keys($cache) === [501, 503, 508] && $cache[501]['label'] === 'Last', 'Concurrent initial changes lost');
    $drain($independent, $otherCursor);
    attachmentCheck($independent === $cache, 'Independent catalogues diverged');

    $change(502, ['deleted_at' => null, 'inactif' => 0], 'restored');
    $change(503, ['id_tree' => 21], 'moved', 10);
    $change(504, ['deleted_at' => time()], 'deleted');
    $change(501, ['label' => 'Earlier']);
    $latest = $change(501, ['label' => 'Later']);
    $retry = $page($cursor, 2);
    attachmentCheck($retry === $page($cursor, 2) && $retry['phase'] === 'delta', 'Lost response retry changed');
    $cursor = $drain($cache, $cursor);
    attachmentCheck(array_keys($cache) === [501, 502, 508] && $cache[501]['revision'] === $latest
        && $cache[501]['revision_changed_at'] > 0 && $cache[501]['label'] === 'Later', 'Incorrect paginated delta');
    $change(502, ['inactif' => 1], 'purged');
    DB::delete(prefixTable('items'), 'id = 502');
    DB::insert(prefixTable('sharekeys_items'), ['user_id' => 42, 'object_id' => 506, 'share_key' => 'delayed']);
    $cursor = $drain($cache, $cursor);
    attachmentCheck(array_keys($cache) === [501, 506, 508], 'Purge or late key missed');

    // No item writes or cache invalidation for any of these permission changes.
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    $cursor = $drain($cache, $cursor);
    attachmentCheck($cache === [], 'Denied folder still cached');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 42');
    DB::delete(prefixTable('users_roles'), 'user_id = 42');
    DB::insert(prefixTable('users_groups'), ['user_id' => 42, 'group_id' => 10]);
    DB::insert(prefixTable('restriction_to_roles'), ['role_id' => 2, 'item_id' => 506]);
    DB::update(prefixTable('users'), ['gestionnaire' => 1], 'id = 42');
    $cursor = $drain($cache, $cursor);
    attachmentCheck(array_keys($cache) === [501, 508], 'Manager bypassed a role restriction');
    DB::update(prefixTable('users'), ['gestionnaire' => 0], 'id = 42');
    DB::delete(prefixTable('users_groups'), 'user_id = 42');
    DB::insert(prefixTable('users_roles'), ['user_id' => 42, 'role_id' => 2, 'source' => 'ad']);
    $cursor = $drain($cache, $cursor);
    attachmentCheck(array_keys($cache) === [501, 506, 508], 'Role grant not discovered');
    $change(501, ['label' => 'Pending']);
    $offer = $page($cursor);
    DB::update(prefixTable('items'), ['restricted_to' => '41'], 'id = 501');
    $replacement = $page($cursor);
    attachmentCheck(!$replacement['changed'] && $replacement['removed'] === [['id' => 501]]
        && $page($offer['cursor'])['full_sync_required'], 'Stale page survived revocation');
    $cursor = $drain($cache, $cursor);

    $url = $route . '&cursor=' . $cursor;
    $handles = [attachmentRequest($base, 'GET', $url, $reader), attachmentRequest($secondBase, 'GET', $url, $reader)];
    $multi = curl_multi_init();
    DB::startTransaction();
    try {
        DB::query('SELECT id FROM %b WHERE user_id = 42 FOR UPDATE', prefixTable('api_catalogues'));
        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        $deadline = microtime(true) + 0.2;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.01);
        } while ($running && microtime(true) < $deadline);
        attachmentCheck($running === 2, 'A request bypassed the catalogue lock');
    } finally {
        DB::rollback();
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
        attachmentCheck($status === 200, 'Concurrent page failed');
        $responses[] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        curl_multi_remove_handle($multi, $handle);
    }
    attachmentCheck($responses[0] === $responses[1] && !$responses[0]['full_sync_required'], 'Concurrent retry diverged');
    $cursor = $responses[0]['cursor'];

    // The change with the lower sequence commits after a client has passed the
    // higher one. A journal-only scan would never get another chance to see it.
    $late = new mysqli(DB_HOST, DB_USER, DB_PASSWD, DB_NAME, DB_PORT);
    $late->begin_transaction();
    try {
        $late->query("INSERT INTO " . prefixTable('items_revisions') . "
            (item_id, folder_id, previous_folder_id, action, changed_at) VALUES (508, 10, 0, 'updated', 123456)");
        $earlier = (int) $late->insert_id;
        $late->execute_query("UPDATE " . prefixTable('items') . " SET label = 'Late', revision = ?,
            revision_changed_at = 123456 WHERE id = 508", [$earlier]);
        attachmentCheck($change(506, ['label' => 'Committed first']) > $earlier, 'Unexpected sequence order');
        $cursor = $drain($cache, $cursor);
        attachmentCheck($cache[508]['label'] !== 'Late', 'Uncommitted change was visible');
        $late->commit();
    } finally {
        $late->close();
    }
    $cursor = $drain($cache, $cursor);
    attachmentCheck($cache[508]['label'] === 'Late' && $cache[508]['revision'] === $earlier, 'Missed late commit');

    // The router still has folder 10 in cache. An old untouched item becomes
    // readable in another folder without a journal entry or cache invalidation.
    DB::insert(prefixTable('nested_tree'), ['id' => 80, 'parent_id' => 0, 'title' => 'Grant', 'nleft' => 9, 'nright' => 10]);
    $add(509, 80);
    $add(510, 80);
    $add(511, 80);
    DB::insert(prefixTable('users_groups'), ['user_id' => 42, 'group_id' => 80]);
    $grant = $page($cursor, 2);
    attachmentCheck(array_column($grant['changed'], 'id') === [509, 510] && $grant['has_more'],
        'New folder hidden behind a warm cache');
    foreach ($grant['changed'] as $entry) {
        $cache[$entry['id']] = $entry;
    }
    // Both changes are behind the keyset of the next page, with no journal row.
    DB::update(prefixTable('items'), ['label' => 'Behind'], 'id = 509');
    DB::update(prefixTable('items'), ['restricted_to' => '41'], 'id = 510');
    $cursor = $drain($cache, $grant['cursor']);
    attachmentCheck($cache[509]['label'] === 'Behind' && !isset($cache[510]) && isset($cache[511]),
        'Final verification missed a concurrent change behind the seek position');
    $change(506, ['id_tree' => 80], 'moved', 10);
    $cursor = $drain($cache, $cursor);
    attachmentCheck($cache[506]['folder_id'] === 80, 'Visible move missed');
    DB::delete(prefixTable('users_groups'), 'user_id = 42 AND group_id = 80');
    $cursor = $drain($cache, $cursor);
    attachmentCheck(!isset($cache[509]) && !isset($cache[506]), 'Grant removal missed');
    DB::delete(prefixTable('nested_tree'), 'id = 80');

    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item >= 501', prefixTable('log_items')),
        'Catalogue audited an opening');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE object_id >= 501 AND encryption_version <> 1 AND object_id <> 506',
        prefixTable('sharekeys_items')), 'Catalogue migrated a key');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id >= 501 AND viewed_no <> 0', prefixTable('items')),
        'Catalogue modified a view counter');
    DB::update(prefixTable('api_sessions'), ['encrypted_private_key' => $sessionKey], 'user_id = 42');
    $renewed = attachmentToken(42, $signingKey, '');
    $cursor = $page($cursor, 200, $renewed)['cursor'];
    attachmentCheck(is_string($cursor), 'Reauthentication lost the catalogue');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'recovery_generation', 'valeur' => str_repeat('a', 32)]);
    attachmentCheck($page($cursor)['full_sync_required'], 'Recovery did not reset the catalogue');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'recovery_generation');
    DB::update(prefixTable('api_catalogues'), ['touched_at' => 1], 'user_id = 42');
    attachmentCheck($page($cursor)['full_sync_required'], 'Expired catalogue reused');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'offline_sync_window_days', 'valeur' => '0']);
    attachmentCheck(!$page($cursor)['full_sync_required'], 'Unlimited window rejected an established catalogue');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'offline_sync_window_days');
    $change(508, ['label' => 'Pruned']);
    $retained = $change(508, ['label' => 'Retained']);
    DB::delete(prefixTable('items_revisions'), 'item_id >= 501 AND revision < %i', $retained);
    attachmentCheck($page($cursor)['full_sync_required'], 'Pruned journal gap accepted');
    $oldest = $page()['cursor'];
    for ($i = 0; $i < 17; ++$i) {
        $page();
    }
    attachmentCheck($page($oldest)['full_sync_required'], 'Evicted catalogue reused');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE user_id = 42',
        prefixTable('api_catalogues')) === 16, 'Unbounded catalogue allocation');

    DB::delete(prefixTable('api_catalogues'), 'id > 0');
    DB::delete(prefixTable('restriction_to_roles'), 'item_id >= 501');
    DB::delete(prefixTable('items_revisions'), 'item_id >= 501');
    DB::delete(prefixTable('items_otp'), 'item_id >= 501');
    DB::delete(prefixTable('categories_items'), 'item_id >= 501');
    DB::delete(prefixTable('sharekeys_items'), 'object_id >= 501');
    DB::delete(prefixTable('items'), 'id >= 501');
    echo "Catalogue initialization, journal, permissions, replay, concurrency and recovery checks passed.\n";
}
