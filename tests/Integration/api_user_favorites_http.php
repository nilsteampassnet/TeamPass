<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Send two authenticated writes from distinct HTTP workers while the account lock is held. */
function favoriteRace(array $requests, callable $duringWait): array
{
    $multi = curl_multi_init();
    DB::startTransaction();
    try {
        DB::queryFirstField('SELECT id FROM %b WHERE id = 42 FOR UPDATE', prefixTable('users'));
        foreach ($requests as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        $deadline = microtime(true) + 5;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.02);
            $waiting = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE()
                 AND ID <> CONNECTION_ID() AND INFO LIKE %s',
                '%FROM ' . prefixTable('users') . ' WHERE id = 42%FOR UPDATE%'
            );
        } while ($waiting < 2 && microtime(true) < $deadline);
        attachmentCheck($waiting === 2, 'Both bookmark writers must wait on the same account');
        $duringWait();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.05);
    } while ($running);
    $statuses = [];
    foreach ($requests as $handle) {
        $statuses[] = attachmentResult($handle, curl_multi_getcontent($handle))[0];
        curl_multi_remove_handle($multi, $handle);
    }
    return $statuses;
}

/** Test the installed routes against the same disposable InnoDB fixture as catalogue sync. */
function checkUserFavorites(
    string $base, string $secondBase, string $reader, string $writer, string $admin, string $readOnly, string $signingKey
): void {
    $path = '/api/index.php/v1/user/favorites';
    $call = static function (int $status, string $method, string $query, ?string $token) use ($base, $path): array {
        [, $body, $headers] = attachmentExpect($status, attachmentRequest($base, $method, $path . $query, $token), 'Favorites ' . $method);
        attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'Favorites must not be cached');
        if ($status >= 400) {
            attachmentCheck(str_contains($headers, 'application/problem+json'), 'Expected problem details');
        }
        if ($status === 204) {
            attachmentCheck($body === '', 'Removal leaked state');
        }
        return [$body === '' ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR), $headers];
    };
    $page = static function (string $token, int $total, string $query = '') use ($call): array {
        [$rows, $headers] = $call(200, 'GET', $query, $token);
        attachmentCheck(preg_match('/^X-Total-Count: ' . $total . '\r?$/mi', $headers) === 1, 'Wrong favorite total');
        attachmentCheck(preg_match('/^X-TeamPass-Favorites-Tag: ([a-f0-9]{64})\r?$/mi', $headers, $matches) === 1, 'No tag');
        return [$rows, $matches[1]];
    };
    $call(401, 'GET', '', null);
    $call(403, 'GET', '', $reader);
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'enable_favourites', 'valeur' => '1']);
    $call(405, 'POST', '', $reader);
    $call(404, 'GET', '/extra', $reader);
    $call(400, 'GET', '?user_id=41', $reader);
    $call(400, 'PUT', '?id=601&%69d=602', $reader);
    attachmentExpect(400, attachmentRequest($base, 'PUT', $path . '?id=601', $reader, null,
        ['content_type' => 'application/json', 'body' => '{"user_id":41}']), 'Body rejected');
    foreach (['GET', 'PUT', 'DELETE'] as $method) {
        $call(403, $method, $method === 'GET' ? '' : '?id=601', $admin);
    }
    $second = attachmentToken(42, $signingKey, '');
    $savedKeys = DB::query('SELECT id, encrypted_private_key FROM %b WHERE user_id = 42', prefixTable('api_sessions'));
    DB::update(prefixTable('api_sessions'), ['encrypted_private_key' => null], 'user_id = 42');
    foreach ([601 => 10, 602 => 10, 603 => 21, 604 => 30, 605 => 10] as $id => $folder) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => $folder, 'perso' => (int) ($folder !== 10),
            'label' => 'R&amp;D &lt;QA&gt;', 'revision' => 17, 'pw' => 'opaque',
            'login' => 'example', 'url' => 'https://example.org/', 'fa_icon' => 'fas fa-key',
            'favicon_url' => 'https://example.org/favicon.ico']);
        foreach ([41, 42, 45] as $user) {
            DB::insert(prefixTable('sharekeys_items'), ['user_id' => $user, 'object_id' => $id,
                'share_key' => $id === 605 ? '' : 'opaque', 'encryption_version' => 1]);
        }
    }
    DB::insert(prefixTable('items_edition'), ['item_id' => 601, 'user_id' => 41, 'timestamp' => time()]);
    $before = DB::query('SELECT * FROM %b WHERE item_id = 601', prefixTable('items_edition'));
    [$empty, $emptyTag] = $page($reader, 0);
    attachmentCheck($empty === [], 'Initial favorites');
    $lastEvent = (int) DB::queryFirstField('SELECT MAX(increment_id) FROM %b', prefixTable('websocket_events'));
    $requests = [
        attachmentRequest($base, 'PUT', $path . '?id=601', $reader),
        attachmentRequest($secondBase, 'PUT', $path . '?id=601', $second),
    ];
    attachmentCheck(favoriteRace($requests, static function (): void {}) === [200, 200], 'Concurrent additions failed');
    [$rows, $firstTag] = $page($reader, 1);
    attachmentCheck($firstTag !== $emptyTag && is_int($rows[0]['added_at']) && $rows === [[
        'id' => 601, 'folder_id' => 10, 'label' => 'R&D <QA>', 'revision' => 17, 'added_at' => $rows[0]['added_at'],
    ]], 'Unexpected favorite projection');
    attachmentCheck($call(200, 'PUT', '?id=601', $reader)[0] === ['id' => 601, 'is_favorite' => true], 'Wrong preference');
    attachmentCheck($page($second, 1) === [$rows, $firstTag], 'Retry changed the bookmark');
    $events = DB::query('SELECT target_type, target_id, payload FROM %b WHERE increment_id > %i AND event_type = %s',
        prefixTable('websocket_events'), $lastEvent, 'user_favorites_changed');
    attachmentCheck(count($events) === 1 && $events[0]['target_type'] === 'user' && (int) $events[0]['target_id'] === 42
        && array_keys(json_decode($events[0]['payload'], true, 512, JSON_THROW_ON_ERROR)) === ['server_timestamp'],
        'Expected one private invalidation with no object details');
    $page($writer, 0);
    $call(200, 'PUT', '?id=601', $writer);
    $call(200, 'PUT', '?id=603', $writer);
    $call(200, 'PUT', '?id=604', $readOnly);
    $page($readOnly, 1);
    $call(204, 'DELETE', '?id=604', $readOnly);
    foreach ([603, 604, 605, 999] as $unreadable) {
        $call(404, 'PUT', '?id=' . $unreadable, $reader);
    }
    attachmentCheck(changeWebFavorite(42, 602, true) === true, 'Web insertion failed');
    [$head, $tag] = $page($reader, 2, '?limit=1');
    [$tail, $same] = $page($reader, 2, '?limit=1&offset=1');
    attachmentCheck($head[0]['id'] === 602 && $tail === $rows && $tag === $same, 'Inconsistent pages');
    attachmentCheck(webFavoriteSnapshot(42) === ['ids' => [602, 601], 'total' => 2], 'Web and REST disagree');
    foreach (['inactif' => 1, 'deleted_at' => 123, 'restricted_to' => '41', 'pw' => ''] as $field => $value) {
        $original = DB::queryFirstRow('SELECT * FROM %b WHERE id = 601', prefixTable('items'));
        DB::update(prefixTable('items'), [$field => $value], 'id = 601');
        attachmentCheck($page($reader, 1)[0] === $head, 'Unavailable favorite disclosed');
        if ($field !== 'pw') {
            attachmentCheck(webFavoriteSnapshot(42) === ['ids' => [602], 'total' => 2], 'Unavailable web star');
        }
        $call(404, 'PUT', '?id=601', $reader);
        DB::update(prefixTable('items'), [$field => $original[$field]], 'id = 601');
        attachmentCheck($page($reader, 2)[1] === $tag, 'Preference lost on restoration');
    }
    DB::insert(prefixTable('restriction_to_roles'), ['item_id' => 601, 'role_id' => 1]);
    $page($reader, 1);
    DB::insert(prefixTable('restriction_to_roles'), ['item_id' => 601, 'role_id' => 2]);
    $page($reader, 2);
    DB::delete(prefixTable('restriction_to_roles'), 'item_id = 601');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    attachmentCheck($page($reader, 0)[1] === $emptyTag, 'Hidden preferences affected tag');
    $call(204, 'DELETE', '?id=601', $reader);
    $call(204, 'DELETE', '?id=601', $reader);
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 42 AND group_id = 10');
    attachmentCheck($page($reader, 1)[0] === $head, 'Lost another favorite');
    $page($writer, 2);
    attachmentCheck(favoriteRace($requests, static function (): void {
        DB::update(prefixTable('api'), ['allowed_to_read' => 0], 'user_id = 42');
    }) === [403, 403], 'Permission revocation during lock wait missed');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = 42');
    attachmentCheck(favoriteRace($requests, static function (): void {
        DB::update(prefixTable('api_sessions'), ['expires_at' => time()], 'user_id = 42');
    }) === [401, 401], 'Session expiry during lock wait missed');
    DB::update(prefixTable('api_sessions'), ['expires_at' => time() + 1800], 'user_id = 42');
    attachmentCheck($page($reader, 1)[0] === $head, 'Expired writes changed favorites');
    DB::update(prefixTable('api_sessions'), ['revoked_at' => time()], 'user_id = 42');
    $call(401, 'GET', '', $reader);
    DB::update(prefixTable('api_sessions'), ['revoked_at' => null, 'expires_at' => time() - 10], 'user_id = 42');
    $call(401, 'DELETE', '?id=602', $reader);
    DB::update(prefixTable('api_sessions'), ['expires_at' => time() + 1800], 'user_id = 42');
    foreach ($savedKeys as $row) {
        DB::update(prefixTable('api_sessions'), ['encrypted_private_key' => $row['encrypted_private_key']], 'id = %i', $row['id']);
    }
    attachmentCheck($before === DB::query('SELECT * FROM %b WHERE item_id = 601', prefixTable('items_edition')),
        'Bookmark changed a lease');
    foreach (['items' => 'id >= 601 AND (viewed_no <> 0 OR revision <> 17)', 'log_items' => 'id_item >= 601',
        'items_revisions' => 'item_id >= 601', 'users_latest_items' => 'item_id >= 601',
        'sharekeys_items' => 'object_id >= 601 AND encryption_version <> 1'] as $table => $predicate) {
        attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE ' . $predicate, prefixTable($table)), 'Unexpected change to ' . $table);
    }
    DB::update(prefixTable('items'), ['inactif' => 1], 'id = 602');
    attachmentCheck(cleanUnavailableFavorites(42) === true && cleanUnavailableFavorites(42) === false, 'Web cleanup');
    $page($reader, 0);
    $page($writer, 2);
    DB::delete(prefixTable('items_edition'), 'item_id = 601');
    DB::delete(prefixTable('users_favorites'), 'item_id >= 601');
    DB::delete(prefixTable('websocket_events'), 'event_type = %s', 'user_favorites_changed');
    DB::delete(prefixTable('sharekeys_items'), 'object_id >= 601');
    DB::delete(prefixTable('items'), 'id >= 601');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'enable_favourites');
    echo "Favorite visibility, retries, concurrent writers, web cleanup and side effects passed.\n";
}
