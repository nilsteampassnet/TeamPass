<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Exercise item reads in the disposable HTTP fixture of api_item_attachments_http.php. */
function checkItemReads(
    string $base,
    string $reader,
    string $writer,
    string $readOnly,
    string $administrator,
    string $serverLog
): void {
    $password = bin2hex(random_bytes(12));
    // Fit the fixture's short RSA keys.
    $cipher = doDataEncryption($password, bin2hex(random_bytes(16)));
    $public = DB::queryFirstField('SELECT public_key FROM %b WHERE id = 42', prefixTable('users'));
    DB::insert(prefixTable('items'), [
        'id' => 201, 'id_tree' => 10, 'label' => 'Mailbox', 'revision' => 7,
        'pw' => $cipher['encrypted'], 'pw_iv' => $cipher['meta'], 'description' => 'Demo inbox',
    ]);
    DB::insert(prefixTable('sharekeys_items'), [
        'object_id' => 201, 'user_id' => 42, 'share_key' => encryptUserObjectKey($cipher['objectKey'], $public),
    ]);

    $route = '/api/index.php/v1/item/summaries';
    $list = static function (string $token, string $query, int $total) use ($base, $route): array {
        [, $body, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '?' . $query, $token), 'Browse');
        attachmentCheck(preg_match('/^X-Total-Count: ' . $total . '\r?$/mi', $headers) === 1, 'Wrong visible count');
        attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'Labels must not be cached');
        $rows = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck(array_is_list($rows), 'Expected a JSON array');
        foreach ($rows as $row) {
            attachmentCheck(array_keys($row) === ['id', 'folder_id', 'label', 'revision', 'login', 'url', 'has_otp',
                'favicon_url', 'fa_icon', 'tags'],
                'Unexpected summary fields');
        }
        return $rows;
    };
    $target = $route . '?folders=10';
    attachmentExpect(401, attachmentRequest($base, 'GET', $target), 'Anonymous browse');
    attachmentExpect(405, attachmentRequest($base, 'POST', $target, $reader), 'Unsupported method');
    $override = attachmentRequest($base, 'POST', $target, $reader);
    curl_setopt($override, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $reader, 'X-HTTP-Method-Override: GET']);
    [, , $headers] = attachmentExpect(405, $override, 'POST with method override');
    attachmentCheck(preg_match('/^Allow: GET\r?$/mi', $headers) === 1, 'Missing allowed method');
    attachmentExpect(400, attachmentRequest($base, 'GET', $target, $reader, null,
        ['content_type' => 'application/json', 'body' => '{"label":"no matches"}']), 'Ignored body filter');
    attachmentExpect(400, attachmentRequest($base, 'GET', $target . '&%66olders=30', $reader), 'Repeated filter');
    attachmentExpect(400, attachmentRequest($base, 'GET', $target . ',bad&label=Mailbox', $reader), 'Invalid folder filter');
    DB::update(prefixTable('api'), ['allowed_to_read' => 0], 'user_id = 42');
    attachmentExpect(403, attachmentRequest($base, 'GET', $target, $reader), 'Read permission revoked');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = 42');
    DB::update(prefixTable('api_sessions'), ['revoked_at' => time()], 'user_id = 42');
    attachmentExpect(401, attachmentRequest($base, 'GET', $target, $reader), 'Revoked session');
    DB::update(prefixTable('api_sessions'), ['revoked_at' => null, 'expires_at' => time() - 10], 'user_id = 42');
    attachmentExpect(401, attachmentRequest($base, 'GET', $target, $reader), 'Expired session');
    $discovery = '/api/index.php/v1/misc/capabilities';
    attachmentExpect(401, attachmentRequest($base, 'GET', $discovery, $reader), 'Expired discovery session');
    DB::update(prefixTable('api_sessions'), ['expires_at' => time() + 1800], 'user_id = 42');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'api_rate_limit_per_minute', 'valeur' => '1']);
    $list($reader, 'folders=10', 1);
    [, , $headers] = attachmentExpect(429, attachmentRequest($base, 'GET', $target, $reader), 'Rate limit');
    attachmentCheck(stripos($headers, 'Retry-After:') !== false, 'Missing retry delay');
    [, , $headers] = attachmentExpect(429, attachmentRequest($base, 'GET', $discovery, $reader), 'Shared discovery quota');
    attachmentCheck(stripos($headers, 'Retry-After:') !== false, 'Missing discovery retry delay');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'api_rate_limit_per_minute');

    $sessionKey = DB::queryFirstField('SELECT encrypted_private_key FROM %b WHERE user_id = 42', prefixTable('api_sessions'));
    DB::update(prefixTable('api_sessions'), ['encrypted_private_key' => null], 'user_id = 42');
    attachmentExpect(200, attachmentRequest($base, 'GET', $discovery, $reader), 'Discovery without private key');
    $expected = [['id' => 201, 'folder_id' => 10, 'label' => 'Mailbox', 'revision' => 7,
        'login' => '', 'url' => '', 'has_otp' => 0, 'favicon_url' => '', 'fa_icon' => '', 'tags' => '']];
    attachmentCheck($list($reader, 'folders=10&&_=123&label=mail&', 1) === $expected, 'Cache buster changed the result');
    attachmentCheck($list($reader, 'folders=10,30,999&label=mail', 1) === $expected, 'Mixed folder intersection');
    attachmentCheck($list($reader, 'folders=30,999&label=mail', 0) === [], 'Denied filter widened');
    DB::update(prefixTable('api_sessions'), ['encrypted_private_key' => $sessionKey], 'user_id = 42');

    $open = static function () use ($base, $reader): array {
        [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', '/api/index.php/v1/item/get?id=201', $reader), 'Open item');
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    };
    $fullReads = ['inFolders?folders=10', 'get?label=Mailbox', 'get?description=inbox&like=1'];
    foreach (['inFolders?folders[]=10', 'get?id[]=201', 'get?label[]=Mailbox', 'get?description[]=inbox'] as $invalid) {
        attachmentExpect(400, attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $invalid, $reader),
            'Unexpected array filter');
    }
    // The cached folder list and the sharekey both survive the change.
    $cached = DB::queryFirstField(
        'SELECT folders FROM %b WHERE user_id = 42 AND COALESCE(invalidated_at, 0) <= timestamp',
        prefixTable('cache_tree')
    );
    attachmentCheck(json_decode($cached, true) === [10], 'Expected a populated folder cache');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    attachmentCheck($open() === [], 'Explicit denial ignored on item/get');
    attachmentCheck($list($reader, 'label=mail', 0) === [], 'Denied folder still visible');
    foreach ($fullReads as $fullRead) {
        [, $body, $headers] = attachmentExpect(200,
            attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $fullRead, $reader), 'Recheck cached access');
        attachmentCheck($body === '[]' && preg_match('/^X-Total-Count: 0\r?$/mi', $headers) === 1,
            'Full read or total did not respect current permissions');
    }
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 42 AND group_id = 10');
    DB::delete(prefixTable('users_roles'), 'user_id = 42 AND role_id = 2');
    attachmentCheck($open() === [], 'Removed role still grants access on item/get');
    attachmentCheck($list($reader, 'folders=10', 0) === [], 'Removed role still counted');
    // Control case: the router must also exclude the item after a cache rebuild.
    DB::update(prefixTable('cache_tree'), ['timestamp' => 1, 'invalidated_at' => 2], 'user_id = 42');
    attachmentCheck($open() === [], 'Removed role still grants access after invalidation');
    DB::delete(prefixTable('cache_tree'), 'user_id = 42');
    DB::insert(prefixTable('users_roles'), ['user_id' => 42, 'role_id' => 2, 'source' => 'ad']);
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 201', prefixTable('log_items')),
        'A denied read was audited as a disclosure');
    attachmentCheck(($open()[0]['pwd'] ?? null) === $password, 'Authorized detail must still decrypt');
    attachmentCheck(($open()[0]['pwd'] ?? null) === $password, 'Repeated detail must still decrypt');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 201 AND action = %s',
        prefixTable('log_items'), 'at_shown') === 1, 'Missing detail audit');
    foreach ($fullReads as $fullRead) {
        DB::delete(prefixTable('log_items'), 'id_item = 201');
        [, $body] = attachmentExpect(200,
            attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $fullRead, $reader), 'Legacy full read');
        // The folder also holds the fixture's items without a password.
        attachmentCheck((array_column(json_decode($body, true), 'pwd', 'id')[201] ?? null) === $password, 'Legacy read lost its password');
        attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 201 AND action = %s',
            prefixTable('log_items'), 'at_shown') === 1, 'Legacy read lost its disclosure audit');
    }

    // The historical changes path must still open and audit a delivered item.
    DB::delete(prefixTable('log_items'), 'id_item = 201');
    DB::insert(prefixTable('items_revisions'), [
        'revision' => 7, 'item_id' => 201, 'folder_id' => 10, 'previous_folder_id' => 0,
        'action' => 'updated', 'changed_at' => 123456,
    ]);
    $changes = '/api/index.php/v1/item/changes?since=';
    [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', $changes . '0', $reader), 'Initial full sync');
    $initial = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck($initial['full_sync_required'] && $initial['cursor'] === 7 && !$initial['changed'], 'Historical baseline changed');
    [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', $changes . '6&limit=1&cursor=ignored', $reader), 'Full changes');
    $delta = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck(($delta['changed'][0]['pwd'] ?? null) === $password && $delta['changed'][0]['revision_changed_at'] === 123456
        && $delta['has_more'] && $delta['cursor'] === 7 && !$delta['full_sync_required'] && !isset($delta['mode']),
        'Historical delta behavior changed');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 201 AND action = %s',
        prefixTable('log_items'), 'at_shown') === 1, 'Historical changes lost its audit');

    // Use v2: the legacy CBC reader itself checks UTF-8 before JSON encoding.
    $writePassword = static function (string $text) use ($cipher): void {
        $value = \TeampassClasses\CryptoManager\CryptoManager::aesGcmEncrypt(
            $text, base64_decode($cipher['objectKey'], true)
        );
        DB::update(prefixTable('items'), [
            'pw' => base64_encode($value['ciphertext']), 'pw_iv' => base64_encode($value['meta']),
        ], 'id = 201');
    };
    try {
        $text = "Café e\u{0301} 🔐 <tag>\n";
        $writePassword($text);
        attachmentCheck($open()[0]['pwd'] === $text, 'Valid UTF-8 changed on read');
        $writePassword($password . "\xC3\x28");
        foreach (['get?id=201', 'get?label=Mailbox', 'inFolders?folders=10', 'changes?since=6'] as $query) {
            [, $body, $headers] = attachmentExpect(500,
                attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $query, $reader), 'Unencodable ' . $query);
            $problem = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            attachmentCheck(($problem['status'] ?? null) === 500 && !array_key_exists('cursor', $problem)
                && stripos($headers, 'application/problem+json') !== false
                && stripos($headers, 'X-Total-Count:') === false
                && !str_contains($body, $password) && !str_contains($body, 'Mailbox'),
                'Failed encoding leaked a value or a success marker');
        }
        attachmentCheck(!str_contains(file_get_contents($serverLog), $password), 'Encoding failure logged a value');
    } finally {
        DB::update(prefixTable('items'), ['pw' => $cipher['encrypted'], 'pw_iv' => $cipher['meta']], 'id = 201');
    }

    DB::delete(prefixTable('items_revisions'), 'item_id = 201');

    // Clearing a password deletes the sharekeys: the item is complete, not waiting for a key.
    // A password whose sharekey is missing still holds the cursor back.
    DB::insert(prefixTable('items'), [
        'id' => 202, 'id_tree' => 10, 'label' => 'No password', 'revision' => 8,
        'pw' => '', 'pw_iv' => '', 'description' => '',
    ]);
    DB::insert(prefixTable('items'), [
        'id' => 203, 'id_tree' => 10, 'label' => 'Key on its way', 'revision' => 9,
        'pw' => $cipher['encrypted'], 'pw_iv' => $cipher['meta'], 'description' => '',
    ]);
    foreach ([202 => 8, 203 => 9] as $itemId => $revision) {
        DB::insert(prefixTable('items_revisions'), [
            'revision' => $revision, 'item_id' => $itemId, 'folder_id' => 10, 'previous_folder_id' => 0,
            'action' => 'updated', 'changed_at' => 123456,
        ]);
    }
    $read = static function (string $query) use ($base, $reader): array {
        [, $body] = attachmentExpect(200,
            attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $query, $reader), 'Read ' . $query);
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    };
    $delta = $read('changes?since=7');
    attachmentCheck(array_column($delta['changed'], 'pwd', 'id') === [202 => ''],
        'An item without a password must be delivered, one without its sharekey must not');
    attachmentCheck($delta['cursor'] === 8 && $delta['has_more'],
        'The cursor must pass the item without a password and wait for the missing sharekey');
    attachmentCheck(array_column($read('get?id=202'), 'pwd', 'id') === [202 => ''], 'Item without a password not opened');
    attachmentCheck($read('get?id=203') === [], 'Item opened without its sharekey');
    $folder = array_column($read('inFolders?folders=10'), 'pwd', 'id');
    attachmentCheck(($folder[201] ?? null) === $password && ($folder[202] ?? null) === '' && !isset($folder[203]),
        'Folder read without the item that has no password');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 202 AND action = %s',
        prefixTable('log_items'), 'at_shown') >= 1, 'Item without a password not audited');
    // No sharekey to fail on: the restriction and the folder scope alone must refuse it.
    DB::update(prefixTable('items'), ['restricted_to' => '999'], 'id = 202');
    attachmentCheck($read('get?id=202') === [] && !in_array(202, array_column($read('inFolders?folders=10'), 'id'), true),
        'Restricted item without a password disclosed');
    $delta = $read('changes?since=7');
    attachmentCheck($delta['changed'] === [] && array_column($delta['removed'], 'reason', 'id') === [202 => 'out_of_scope'],
        'Restricted item without a password must leave the copy');
    DB::update(prefixTable('items'), ['restricted_to' => ''], 'id = 202');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    attachmentCheck($read('get?id=202') === [], 'Item without a password disclosed in a denied folder');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 42 AND group_id = 10');
    DB::delete(prefixTable('items_revisions'), 'item_id IN (202, 203)');
    DB::delete(prefixTable('log_items'), 'id_item IN (202, 203)');
    DB::delete(prefixTable('items'), 'id IN (202, 203)');

    // The browser encodes the whole URL once, including any escapes in its path or query.
    $storedUrl = 'https://mail.example.test/été/a+b/%2B/%20/%25/%252B/a_b?next=b%26c%3Dd&x=a+b';
    DB::update(prefixTable('items'), ['url' => $storedUrl], 'id = 201');
    $find = '/api/index.php/v1/item/findByUrl?url=';
    foreach ([$storedUrl, '/a+b/', '/%2B/', '/%20/', '/%25/', '/%252B/', '0', 'a_b?next=b%26c%3Dd&x=a+b'] as $term) {
        [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', $find . rawurlencode($term), $reader),
            'Find a literal URL fragment');
        $matches = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck(array_column($matches, 'id') === [201] && $matches[0]['url'] === $storedUrl
            && !array_key_exists('pwd', $matches[0]), 'URL match or projection changed');
    }
    foreach (['/a%2Bb/', '/a b/', '/a\\+b/', '/a%b?', '/a_b/', '/a%_?'] as $term) {
        [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', $find . rawurlencode($term), $reader),
            'Reject a different URL fragment');
        attachmentCheck($body === '[]', 'Matched a decoded fragment or a LIKE wildcard');
    }
    attachmentExpect(400, attachmentRequest($base, 'GET', '/api/index.php/v1/item/findByUrl?url[]=mail', $reader),
        'Reject an array URL');

    // Both projections are served by the same four legacy routes.
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'enable_favourites', 'valeur' => '1']);
    foreach (['include_favorite=0', 'include_favorite=true', 'include_favorite=1&include_favorite=1'] as $invalid) {
        attachmentExpect(400, attachmentRequest($base, 'GET', $route . '?folders=10&' . $invalid, $reader),
            'Invalid favorite projection');
    }
    foreach ([false, true] as $starred) {
        if ($starred) {
            attachmentCheck(changeWebFavorite(42, 201, true) === true, 'Web favorite missing');
        }
        foreach (['summaries?folders=10', 'get?id=201', 'get?label=Mailbox', 'inFolders?folders=10',
            'findByUrl?url=mail.example.test', 'findByUrl?url=' . rawurlencode($storedUrl)] as $projection) {
            $url = '/api/index.php/v1/item/' . $projection;
            [, $plain] = attachmentExpect(200, attachmentRequest($base, 'GET', $url, $reader), 'Original projection');
            [, $enriched] = attachmentExpect(200, attachmentRequest($base, 'GET', $url . '&include_favorite=1', $reader),
                'Favorite projection');
            $items = json_decode($enriched, true, 512, JSON_THROW_ON_ERROR);
            attachmentCheck((array_column($items, 'is_favorite', 'id')[201] ?? null) === $starred, 'Favorite state for ' . $projection);
            foreach ($items as &$item) {
                unset($item['is_favorite']);
            }
            unset($item);
            attachmentCheck($items === json_decode($plain, true, 512, JSON_THROW_ON_ERROR), 'Projection changed existing fields');
        }
    }
    removeUserFavorite(42, 201);
    DB::delete(prefixTable('misc'), 'intitule = %s', 'enable_favourites');
    attachmentExpect(403, attachmentRequest($base, 'GET', $route . '?folders=10&include_favorite=1', $reader), 'Disabled flag');

    // Simulate an incomplete schema upgrade on the disposable database only.
    DB::query('ALTER TABLE %b RENAME COLUMN revision TO saved_revision', prefixTable('items'));
    try {
        foreach (['get' => 'label=Mailbox', 'inFolders' => 'folders=10', 'summaries' => 'folders=10'] as $action => $query) {
            [, $body] = attachmentExpect(500,
                attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $action . '?' . $query, $reader), 'Schema error');
            attachmentCheck(!str_contains($body, 'revision') && !str_contains($body, 'Mailbox'),
                'Internal diagnostic reached the client');
            $log = file_get_contents($serverLog);
            attachmentCheck(preg_match('/ItemController::' . $action . 'Action failed: .*Unknown column .*revision.*$/mi',
                $log, $match) === 1, 'Missing server diagnostic for ' . $action);
            attachmentCheck(!str_contains($match[0], 'Mailbox') && !str_contains($match[0], $password),
                'Read failure logged item data');
        }
    } finally {
        DB::query('ALTER TABLE %b RENAME COLUMN saved_revision TO revision', prefixTable('items'));
    }

    // Deliberately unreadable ciphertext and legacy key material. No summary may attempt recovery.
    $add = static function (int $id, string $label, int $folder, array $users, array $extra = []): void {
        DB::insert(prefixTable('items'), $extra + [
            'id' => $id, 'label' => $label, 'id_tree' => $folder, 'pw' => 'opaque', 'description' => 'hidden-note',
        ]);
        foreach ($users as $user) {
            DB::insert(prefixTable('sharekeys_items'), [
                'object_id' => $id, 'user_id' => $user, 'share_key' => 'opaque-key', 'encryption_version' => 1,
            ]);
        }
    };
    $add(202, 'R&amp;D O&#039;Brien &quot;&lt;100%_&gt;&quot; R&eacute;sum&eacute;', 10, [42, 45],
        ['login' => 'o&#039;brien', 'url' => 'https://example.test/?a=1&amp;b=2',
            'favicon_url' => 'https://example.test/i.png', 'fa_icon' => 'fa-solid fa-key']);
    $add(203, 'Mailbox', 10, [42], ['restricted_to' => '41']);
    $add(204, 'Mailbox', 10, [42], ['deleted_at' => time()]);
    $add(205, 'Mailbox', 10, [42], ['inactif' => 1]);
    $add(206, 'Mailbox', 10, []);
    $add(207, 'Mailbox', 21, [41, 42], ['perso' => 1]);
    $add(208, 'Mailbox', 10, [42], ['perso' => 1]);
    $add(209, 'Mailbox', 10, [42, 45], ['restricted_to' => '45']);
    $add(211, 'Mailbox', 10, [42], ['pw' => '']);
    DB::insert(prefixTable('restriction_to_roles'), ['item_id' => 209, 'role_id' => 2]);
    DB::insert(prefixTable('tags'), ['item_id' => 202, 'tag' => 'r&amp;d']);
    DB::insert(prefixTable('tags'), ['item_id' => 202, 'tag' => 'o&#039;brien']);
    DB::insert(prefixTable('items_otp'), ['item_id' => 202, 'secret' => 'opaque', 'enabled' => 1]);
    DB::insert(prefixTable('items_otp'), ['item_id' => 209, 'secret' => 'opaque', 'enabled' => 0]);
    DB::insert(prefixTable('categories_items'), ['id' => 202, 'item_id' => 202, 'encryption_type' => 'encrypted']);
    attachmentCheck(array_column($list($reader, 'folders=10&limit=2&offset=1', 3), 'id') === [209, 202],
        'The page must use display order and skip hidden rows');
    foreach (['R&D', "O'Brien", '"<100%_>"', 'resume', '%', '_'] as $term) {
        $rows = $list($reader, 'label=' . rawurlencode($term), 1);
        attachmentCheck($rows[0]['label'] === 'R&D O\'Brien "<100%_>" Résumé', 'Decoded label mismatch');
    }
    attachmentCheck(array_slice(array_values($rows[0]), 4)
        === ["o'brien", 'https://example.test/?a=1&b=2', 1, 'https://example.test/i.png', 'fa-solid fa-key', 'o\'brien, r&d'],
        'Wrong card metadata');
    $disabled = array_column($list($reader, 'label=mail', 2), null, 'id')[209];
    attachmentCheck([$disabled['login'], $disabled['url'], $disabled['has_otp']] === ['', '', 0],
        'Missing metadata or a disabled one-time code');
    foreach (['amp', 'quot', 'eacute', 'hidden-note', 'example.test'] as $term) {
        attachmentCheck($list($reader, 'label=' . $term, 0) === [], 'Matched hidden text');
    }
    attachmentCheck(array_column($list($reader, 'label=mail', 2), 'id') === [201, 209], 'Role restriction');
    attachmentCheck(array_column($list($readOnly, 'label=mail', 1), 'id') === [209], 'Read-only user restriction');
    attachmentCheck($list($writer, 'folders=20', 0) === [], 'Implicit personal recursion');
    attachmentCheck(array_column($list($writer, 'folders=21', 1), 'id') === [207], 'Personal descendant');
    DB::update(prefixTable('users'), ['personal_folder' => 0], 'id = 41');
    attachmentCheck($list($writer, 'folders=21', 0) === [], 'Disabled personal tree still accessible');
    DB::update(prefixTable('users'), ['personal_folder' => 1], 'id = 41');
    DB::update(prefixTable('users'), ['gestionnaire' => 1], 'id = 42');
    attachmentCheck(array_column($list($reader, 'label=mail', 2), 'id') === [201, 209], 'Manager bypassed a restriction');
    DB::update(prefixTable('users'), ['gestionnaire' => 0], 'id = 42');
    $add(210, 'Admin', 10, [44]);
    DB::delete(prefixTable('users_roles'), 'user_id = 44');
    attachmentExpect(403, attachmentRequest($base, 'GET', $target, $administrator), 'Administrator browse');
    DB::insert(prefixTable('users_roles'), ['user_id' => 44, 'role_id' => 1]);

    foreach (range(301, 380) as $id) {
        $add($id, 'Repeated', 10, [42]);
    }
    $first = $list($reader, 'folders=%5B10,10%5D&label=Repeated', 80);
    $last = $list($reader, 'label=Repeated&offset=50', 80);
    attachmentCheck(count($first) === 50 && count($last) === 30
        && array_column(array_merge($first, $last), 'id') === range(301, 380), 'Unstable or duplicate page');
    attachmentCheck($list($reader, 'label=Repeated&offset=80', 80) === [], 'Past last page');

    // The only match for both terms comes after the first page of the broader search.
    $add(381, 'Repeated Orbit', 10, [42]);
    $add(382, 'Orbit Demo', 10, [42]);
    $add(383, 'Démo Orbit', 10, [42]);
    $add(384, 'Orbit Sample', 10, [42], ['login' => 'Demo', 'url' => 'https://demo.example.test']);
    $add(385, 'Orbit Demo', 10, [42]);
    attachmentCheck(array_column($list($reader, 'label=Repeated+orbi&label_mode=all', 1), 'id') === [381],
        'Terms were applied after paging');
    attachmentCheck($list($reader, 'label=orbi+demo', 0) === [], 'Default substring search changed');
    foreach (['orbi demo', 'DÉMO   orbi', "orbi\u{00A0}De\u{0301}mo"] as $label) {
        $query = 'folders=10&label_mode=all&label=' . rawurlencode($label);
        attachmentCheck(array_column($list($reader, $query, 3), 'id') === [383, 382, 385], 'Wrong label matches');
        attachmentCheck(array_column($list($reader, $query . '&offset=1&limit=1', 3), 'id') === [382],
            'Unstable label page');
    }
    attachmentCheck(array_column($list($reader, 'label_mode=all&label=resume+R%26D+%25_', 1), 'id') === [202],
        'Expected literal terms in the displayed label');
    attachmentCheck($list($reader, 'label_mode=all&label=resume+amp', 0) === [], 'Matched an encoded entity');
    attachmentCheck(array_column($list($reader, 'label_mode=all&label=box+mail', 2), 'id') === [201, 209],
        'Hidden results changed the count');
    attachmentCheck(array_column($list($readOnly, 'label_mode=all&label=box+mail', 1), 'id') === [209],
        'Read-only visibility changed');
    attachmentCheck($list($reader, 'folders=30&label_mode=all&label=orbi+demo', 0) === [], 'Folder filter widened');
    attachmentExpect(400, attachmentRequest($base, 'GET', $target . '&label_mode=all', $reader), 'Missing label');

    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item > 201', prefixTable('log_items')),
        'Browsing created disclosure events');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id > 201 AND (revision <> 0 OR viewed_no <> 0)',
        prefixTable('items')), 'Browsing mutated a revision or view count');
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE object_id > 201 AND (share_key <> %s OR encryption_version <> 1)',
        prefixTable('sharekeys_items'), 'opaque-key'), 'Browsing migrated a sharekey');

    // The folder reads also audited the fixture's items without a password.
    DB::query('DELETE FROM %b', prefixTable('log_items'));
    DB::delete(prefixTable('items_otp'), 'item_id IN (202, 209)');
    DB::delete(prefixTable('tags'), 'item_id = 202');
    DB::delete(prefixTable('categories_items'), 'item_id = 202');
    DB::delete(prefixTable('restriction_to_roles'), 'item_id = 209');
    DB::delete(prefixTable('sharekeys_items'), 'object_id >= 201');
    DB::delete(prefixTable('items'), 'id >= 201');
    echo "Item summary, pagination, read authorization and audit checks passed.\n";
}
