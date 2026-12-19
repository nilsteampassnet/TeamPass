<?php

declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Exercise the lease protocol with the shared HTTP fixture and two independent PHP processes. */
function checkItemLeases(
    string $base,
    string $secondBase,
    string $writer,
    string $reader,
    string $readOnly,
    string $admin,
    string $signingKey,
    array $file,
    string $generation
): void {
    foreach ([116, 117] as $id) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => 10, 'label' => 'Lease fixture']);
        DB::insert(prefixTable('cache'), ['id' => $id]);
    }
    $second = attachmentToken(41, $signingKey, '10,20,21');
    $route = '/api/index.php/v1/item/lease?id=116';
    $update = '/api/index.php/v1/item/update';
    $edit = ['content_type' => 'application/json', 'body' => json_encode(['id' => 116, 'label' => 'Saved', 'revision' => 0])];
    $request = static function (int $status, string $method, string $jwt, ?string $token = null) use ($base, $route): array {
        [, $body, $headers] = attachmentExpect($status, attachmentRequest($base, $method, $route, $jwt, lease: $token),
            $method . ' lease');
        if ($status === 200) {
            attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'A reservation response was cacheable');
        }
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    };
    $request(403, 'POST', $admin);
    $request(403, 'POST', $readOnly);
    $request(403, 'POST', $reader);
    $request(400, 'PUT', $writer);
    $request(405, 'GET', $writer);
    $webGuard = EditionLockGuard::acquire('items_edition', 116);
    attachmentCheck($webGuard !== null, 'Cannot start a concurrent web request');
    $request(409, 'POST', $writer);
    unset($webGuard);
    $personal = '/api/index.php/v1/item/lease?id=103';
    attachmentExpect(404, attachmentRequest($base, 'POST', $personal, $reader), 'Foreign personal item');
    DB::update(prefixTable('roles_values'), ['type' => 'W'], 'role_id = %i', 2);
    DB::insert(prefixTable('items_edition'), ['item_id' => 116, 'timestamp' => time(), 'user_id' => 42]);
    $request(423, 'POST', $writer);
    $request(423, 'POST', $reader);
    DB::insert(prefixTable('webauthn_credentials'), ['id' => 999, 'item_id' => 116, 'rp_id' => 'example.test']);
    attachmentExpect(423, attachmentRequest($base, 'DELETE', '/api/index.php/v1/webauthn/delete?id=999', $writer),
        'Passkey removal during web edit');
    attachmentCheck((int) DB::queryFirstField('SELECT item_id FROM %b WHERE id = 999',
        prefixTable('webauthn_credentials')) === 116, 'A refused deletion removed a passkey');
    DB::delete(prefixTable('items_edition'), 'item_id = %i', 116);

    // Both servers share MariaDB. Neither client has a WebSocket subscription.
    $multi = curl_multi_init();
    $handles = [attachmentRequest($base, 'POST', $route, $writer), attachmentRequest($secondBase, 'POST', $route, $reader)];
    foreach ($handles as $handle) {
        curl_multi_add_handle($multi, $handle);
    }
    do {
        curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 0.1);
        }
    } while ($running);
    $statuses = [];
    foreach ($handles as $handle) {
        $statuses[] = attachmentResult($handle, curl_multi_getcontent($handle))[0];
        curl_multi_remove_handle($multi, $handle);
    }
    sort($statuses);
    attachmentCheck($statuses === [200, 423], 'Exactly one concurrent acquisition must succeed');
    // Simulate a lost response. Neither client can assume ownership without the returned token.
    $request(423, 'POST', $writer);
    $request(423, 'POST', $reader);
    DB::update(prefixTable('items_edition'), ['timestamp' => time() - 600], 'item_id = %i', 116);
    $lease = $request(200, 'POST', $writer);
    $token = $lease['token'];
    attachmentCheck(strlen($token) === 64 && $lease['revision'] === 0 && $lease['expires_at'] > time(),
        'Missing opaque token, revision or expiry');
    $row = DB::queryFirstRow('SELECT * FROM %b WHERE item_id = 116', prefixTable('items_edition'));
    attachmentCheck(hash_equals(hash('sha256', $token), $row['api_token_hash']), 'Token digest mismatch');
    attachmentCheck(webEditorBlocked(116, 41) && webEditorBlocked(116, 42), 'A web editor can take an API lease');
    attachmentCheck(!renewEditionLock('items_edition', 'item_id', 116, 41, (int) $row['increment_id'])
        && !releaseEditorLease('items_edition', 'item_id', 116, 41, (int) $row['increment_id']),
        'The web protocol changed an API lease');
    $request(423, 'PUT', $second, $token);
    $request(423, 'DELETE', $reader, $token);
    $request(423, 'DELETE', $writer, str_repeat('0', 64));
    $request(200, 'PUT', $writer, $token);
    $upload = '/api/index.php/v1/item/attachments?id=116';
    $deadline = time() + 59;
    DB::update(prefixTable('api_sessions'), ['expires_at' => $deadline], 'id = %i', $row['api_session_id']);
    $beforeUpload = time();
    [, , $headers] = attachmentExpect(423, attachmentRequest($base, 'POST', $upload,
        $second, 'competing-upload', $file, $generation), 'Competing upload');
    attachmentCheck(preg_match('/^Retry-After: (\d+)\r?$/mi', $headers, $delay) === 1
        && (int) $delay[1] >= $deadline - time() && (int) $delay[1] <= $deadline - $beforeUpload,
        'Upload retry delay must respect the session deadline');
    DB::update(prefixTable('api_sessions'), ['expires_at' => time() + 1800], 'id = %i', $row['api_session_id']);
    foreach ([$second, $writer] as $client) {
        [, , $headers] = attachmentExpect(423, attachmentRequest($base, 'POST', $upload, $client,
            'invalid-upload', $file, $generation, $client === $second ? $token : str_repeat('0', 64)), 'Invalid lease');
        attachmentCheck(stripos($headers, 'Retry-After:') === false, 'Invalid token suggested retry');
    }
    attachmentCheck(!DB::queryFirstField('SELECT 1 FROM %b WHERE id_item = 116', prefixTable('files')),
        'A refused upload persisted an attachment');
    attachmentExpect(423, attachmentRequest($base, 'PUT', $update, $second, null, $edit, lease: $token), 'Other session');
    attachmentExpect(423, attachmentRequest($base, 'PUT', $update, $writer, null, $edit), 'Missing reservation');
    $other = ['content_type' => 'application/json', 'body' => json_encode(['id' => 117, 'label' => 'Other'])];
    attachmentExpect(423, attachmentRequest($base, 'PUT', $update, $writer, null, $other, lease: $token), 'Wrong item');
    attachmentExpect(200, attachmentRequest($base, 'PUT', $update, $writer, null, $other), 'Independent item');
    // A post-save cleanup failure must not invite the client to repeat a completed update.
    [, $reservation] = attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/item/lease?id=117',
        $writer), 'Reserve independent item');
    $reserved = json_decode($reservation, true, 512, JSON_THROW_ON_ERROR);
    $change = ['content_type' => 'application/json', 'body' => json_encode([
        'id' => 117, 'label' => 'Committed', 'revision' => $reserved['revision'],
    ])];
    $trigger = prefixTable('lease_release_fault');
    DB::query("CREATE TRIGGER %b BEFORE DELETE ON %b FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'release fault'",
        $trigger, prefixTable('items_edition'));
    try {
        [, $saved] = attachmentExpect(200, attachmentRequest($base, 'PUT', $update, $writer, null,
            $change, lease: $reserved['token']), 'Committed update despite lease release failure');
    } finally {
        DB::query('DROP TRIGGER %b', $trigger);
    }
    $result = json_decode($saved, true, 512, JSON_THROW_ON_ERROR);
    $stored = DB::queryFirstRow('SELECT label, revision FROM %b WHERE id = 117', prefixTable('items'));
    attachmentCheck($result['error'] === false && $stored['label'] === 'Committed'
        && (int) $stored['revision'] === (int) $result['revision'] && $result['revision'] > $reserved['revision']
        && !str_contains($saved, 'release fault'), 'Update did not return the saved revision');
    attachmentExpect(423, attachmentRequest($base, 'PUT', $update, $second, null, $change), 'Lease still held');
    DB::update(prefixTable('items_edition'), ['timestamp' => time() - 600], 'item_id = %i', 117);
    attachmentExpect(409, attachmentRequest($base, 'PUT', $update, $second, null, $change), 'Stale after cleanup timeout');

    $request(200, 'DELETE', $writer, $token);
    attachmentExpect(423, attachmentRequest($base, 'PUT', $update, $writer, null, $edit, lease: $token), 'Released lease');
    $token = $request(200, 'POST', $writer)['token'];
    attachmentExpect(200, attachmentRequest($base, 'PUT', $update, $writer, null, $edit, lease: $token), 'Owner save');
    attachmentExpect(409, attachmentRequest($base, 'PUT', $update, $writer, null, $edit), 'Stale after save');
    $token = $request(200, 'POST', $writer)['token'];
    attachmentExpect(409, attachmentRequest($base, 'PUT', $update, $writer, null, $edit, lease: $token), 'Stale under lease');
    $request(200, 'PUT', $writer, $token);
    attachmentExpect(201, attachmentRequest($base, 'POST', '/api/index.php/v1/item/attachments?id=116',
        $writer, 'reserved-upload', $file, $generation, $token), 'Reserved upload');
    $token = $request(200, 'POST', $reader)['token'];
    [, , $replayHeaders] = attachmentExpect(201, attachmentRequest($base, 'POST', '/api/index.php/v1/item/attachments?id=116',
        $writer, 'reserved-upload', $file, $generation), 'Replay completed upload during another edit');
    attachmentCheck(stripos($replayHeaders, 'Idempotency-Replayed: true') !== false, 'Upload replay did not use the journal');
    $request(200, 'PUT', $reader, $token);
    DB::update(prefixTable('roles_values'), ['type' => 'NE'], 'role_id = %i', 2);
    $request(403, 'PUT', $reader, $token);
    attachmentCheck(!DB::queryFirstField('SELECT 1 FROM %b WHERE item_id = 116', prefixTable('items_edition')),
        'A revoked editor retained the lease');
    $token = $request(200, 'POST', $second)['token'];
    attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/auth/logout', $second), 'Logout');
    $request(401, 'PUT', $second, $token);
    attachmentCheck(!DB::queryFirstField('SELECT 1 FROM %b WHERE item_id = 116', prefixTable('items_edition')),
        'Logout left a reservation');
    $token = $request(200, 'POST', $writer)['token'];
    DB::update(prefixTable('items_edition'), ['timestamp' => time() - 600], 'item_id = %i', 116);
    $request(423, 'PUT', $writer, $token);
    [, , $headers] = attachmentExpect(423, attachmentRequest($base, 'POST', $upload, $writer,
        'expired-upload', $file, $generation, $token), 'Expired lease');
    attachmentCheck(stripos($headers, 'Retry-After:') === false, 'Expired token suggested retry');
    $token = $request(200, 'POST', $writer)['token'];
    DB::update(prefixTable('api'), ['allowed_to_delete' => 1], 'user_id = %i', 41);
    $delete = '/api/index.php/v1/item/delete?id=116';
    attachmentExpect(200, attachmentRequest($base, 'DELETE', $delete, $writer, 'lease-delete', lease: $token), 'Reserved delete');
    attachmentExpect(200, attachmentRequest($base, 'DELETE', $delete, $writer, 'lease-delete', lease: $token), 'Replay delete');
    attachmentCheck(!DB::queryFirstField('SELECT 1 FROM %b WHERE item_id = 116', prefixTable('items_edition')),
        'Delete left a reservation');
    $events = DB::queryFirstColumn('SELECT payload FROM %b WHERE event_type IN %ls', prefixTable('websocket_events'),
        ['item_edition_started', 'item_edition_stopped']);
    attachmentCheck(count($events) >= 8 && !str_contains(implode('', $events), $token), 'Missing or unsafe editor events');
}

/** Revocation must clean up exactly the affected editors, within the caller's transaction. */
function checkLeaseRevocation(string $base, string $signingKey): void
{
    $leases = prefixTable('items_edition');
    $sessions = prefixTable('api_sessions');
    $events = prefixTable('websocket_events');
    $start = (int) DB::queryFirstField('SELECT MAX(increment_id) FROM %b', $events);
    $stopped = static function () use ($events, $start): array {
        $payloads = DB::queryFirstColumn('SELECT payload FROM %b WHERE event_type = %s AND increment_id > %i',
            $events, 'item_edition_stopped', $start);
        $ids = array_map(static fn ($payload) => json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['item_id'], $payloads);
        sort($ids);
        return array_values(array_intersect($ids, range(118, 124)));
    };
    $remaining = static fn (): array => array_map('intval', DB::queryFirstColumn(
        'SELECT item_id FROM %b WHERE item_id BETWEEN 118 AND 124 ORDER BY item_id', $leases
    ));
    foreach ([118 => 51, 119 => 51, 120 => 52, 121 => null, 122 => 53, 123 => 53] as $id => $source) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => 10, 'label' => 'Revocation fixture']);
        $jwt = attachmentToken(41, $signingKey, '10');
        attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/item/lease?id=' . $id, $jwt),
            'Acquire before revocation');
        $sessionId = DB::queryFirstField('SELECT api_session_id FROM %b WHERE item_id = %i', $leases, $id);
        DB::update($sessions, ['source_token_id' => $source], 'id = %i', $sessionId);
    }
    DB::insert($leases, ['item_id' => 124, 'user_id' => 41, 'timestamp' => time()]);
    DB::startTransaction();
    apiRevokeTokenSessions(41, 51);
    attachmentCheck($remaining() === [120, 121, 122, 123, 124] && $stopped() === [118, 119], 'Wrong credential scope');
    DB::rollback();
    attachmentCheck($remaining() === range(118, 124) && $stopped() === [], 'Rollback lost editors or emitted events');
    apiRevokeTokenSessions(41, 51);
    apiRevokeTokenSessions(41, 51);
    attachmentCheck($remaining() === [120, 121, 122, 123, 124] && $stopped() === [118, 119], 'Duplicate release events');

    // One failed cleanup must not undo the revocation or skip the other editor.
    $trigger = prefixTable('revoke_fault');
    DB::query("CREATE TRIGGER %b BEFORE DELETE ON %b FOR EACH ROW BEGIN IF OLD.item_id = 122 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cleanup fault'; END IF; END", $trigger, $leases);
    try {
        DB::startTransaction();
        apiRevokeTokenSessions(41, 53);
        DB::commit();
    } finally {
        DB::query('DROP TRIGGER %b', $trigger);
    }
    attachmentCheck(!DB::queryFirstField('SELECT 1 FROM %b WHERE source_token_id = 53 AND revoked_at IS NULL', $sessions)
        && $remaining() === [120, 121, 122, 124] && $stopped() === [118, 119, 123], 'Cleanup failure affected credential revocation');
    attachmentExpect(401, attachmentRequest($base, 'POST', '/api/index.php/v1/item/lease?id=123', $jwt), 'Revoked session');

    // A competing save owns its mutex on a different connection. Cleanup must not wait for it.
    $other = new MeekroDB();
    $mutex = 'tp-edition-' . substr(hash('sha256', DB::$dbName . ':' . $leases . ':120'), 0, 48);
    attachmentCheck((int) $other->queryFirstField('SELECT GET_LOCK(%s, 0)', $mutex) === 1, 'Cannot lock competing save');
    try {
        attachmentCheck(EditionLockGuard::acquire('items_edition', 120) === null, 'The fixture used a different mutex');
        tpInvalidateUserApiSession(41);
        attachmentCheck($remaining() === [120, 124] && $stopped() === [118, 119, 121, 122, 123], 'Account revocation ignored mutex or browser');
    } finally {
        $other->queryFirstField('SELECT RELEASE_LOCK(%s)', $mutex);
    }
    attachmentCheck(!webEditorBlocked(120, 42) && $remaining() === [124] && $stopped() === range(118, 123),
        'A busy revoked lease survived the next access');
}
