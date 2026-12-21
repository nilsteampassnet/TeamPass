<?php

declare(strict_types=1);

/**
 * HTTP coverage for removal of a single confirmed TeamPass attachment.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

/** Exercise the real router and return the deleted URL for the recovery test. */
function checkAttachmentDeletion(
    string $base,
    string $secondBase,
    string $writer,
    string $reauthorized,
    string $reader,
    string $readOnly,
    string $limited,
    string $admin,
    array $file,
    string $uploadDir,
    string $work
): string {
    DB::insert(prefixTable('items'), ['id' => 125, 'id_tree' => 10, 'label' => 'Keep this item']);
    $list = '/api/index.php/v1/item/attachments?id=125';
    $path = '/api/index.php/v1/item/attachment';
    $upload = static function (string $key) use ($base, $list, $writer, $file): int {
        [, $body] = attachmentExpect(201, attachmentRequest($base, 'POST', $list, $writer, $key, $file, 'initial'), 'Upload');
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR)['id'];
    };
    $id = $upload('remove-one');
    $keep = $upload('keep-one');
    $target = $path . '?id=125&file_id=' . $id;
    $kept = $path . '?id=125&file_id=' . $keep;
    $stored = DB::queryFirstField('SELECT file FROM %b WHERE id = %i', prefixTable('files'), $id);
    $blob = $uploadDir . '/' . TP_FILE_PREFIX . base64_decode($stored, true);
    $pendingPath = $uploadDir . '/' . TP_FILE_PREFIX . 'pending-125';
    file_put_contents($pendingPath, 'unfinished');
    DB::insert(prefixTable('files'), ['id_item' => 125, 'file' => 'pending-125', 'confirmed' => 0, 'name' => 'pending']);
    $pending = (int) DB::insertId();
    DB::insert(prefixTable('sharekeys_files'), ['object_id' => $pending, 'user_id' => 41, 'share_key' => 'fixture']);
    $remove = static fn (string $url, string $key = 'remove-one'): CurlHandle =>
        attachmentRequest($base, 'DELETE', $url, $writer, $key, null, 'initial');
    $countKeys = static fn (int $fileId): int => (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM %b WHERE object_id = %i', prefixTable('sharekeys_files'), $fileId
    );
    $history = static fn (): array => DB::query(
        'SELECT * FROM %b WHERE id_item = 125 ORDER BY increment_id', prefixTable('log_items')
    );
    $before = $history();
    $lastEvent = (int) DB::queryFirstField('SELECT MAX(increment_id) FROM %b', prefixTable('websocket_events'));
    $keepKeys = $countKeys($keep);
    $removedKeys = $countKeys($id);
    attachmentCheck(count($before) === 2 && $removedKeys > 0 && $keepKeys > 0 && is_file($blob), 'Incomplete delete fixture');
    [, $initial, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $list, $writer), 'List before removal');
    attachmentCheck(array_column(json_decode($initial, true), 'id') === [$id, $keep]
        && stripos($headers, 'X-TeamPass-Recovery-Generation: initial') !== false, 'Wrong initial file set or generation');

    [, , $headers] = attachmentExpect(405, attachmentRequest($base, 'POST', $target, $writer), 'Unsupported single-file method');
    attachmentCheck(preg_match('/^Allow: GET, DELETE\r?$/mi', $headers) === 1, 'Wrong methods for a single file');
    foreach (['id=125', 'file_id=1', 'id=125&file_id=0', 'id=125&file_id=-1', 'id=125&file_id=2147483648',
        'id=125&file_id=1.0', 'id=125&file_id%5B%5D=1', 'id=125&file_id=1&file_id=2',
        'id=%2B125&file_id=1', 'id=125&file_id=1%20', 'id=125&file.id=1', 'id=125&id=125&file_id=1',
        'id=125&file_id=1&file%5Fid=1', 'id=125&id[]=125&file_id=1', 'id=125&file_id=000', 'id=125&name=x'] as $query) {
        attachmentExpect(400, $remove($path . '?' . $query), 'Malformed attachment query');
    }
    foreach ([[null, 'initial', null], ['bad key', 'initial', null], ['test', null, null],
        ['test', 'invalid', null], ['test', 'initial', '{}']] as [$key, $generation, $body]) {
        attachmentExpect(400, attachmentRequest($base, 'DELETE', $target, $writer, $key, $body, $generation), 'Invalid removal');
    }
    foreach ([[null, 401], ['invalid', 401], [$admin, 403], [$reader, 403], [$readOnly, 403], [$limited, 404]] as [$token, $status]) {
        attachmentExpect($status, attachmentRequest($base, 'DELETE', $target, $token, 'denied', null, 'initial'), 'Denied removal');
    }
    [, $missing] = attachmentExpect(404, $remove($path . '?id=125&file_id=2147483647'), 'Missing file');
    foreach (['?id=104&file_id=' . $id, '?id=125&file_id=' . $pending] as $query) {
        [, $hidden] = attachmentExpect(404, $remove($path . $query), 'Wrong parent or pending file');
        attachmentCheck($hidden === $missing, 'Different error for foreign or pending file');
    }
    foreach (['inactif' => 1, 'deleted_at' => time(), 'restricted_to' => '42'] as $field => $value) {
        DB::update(prefixTable('items'), [$field => $value], 'id = 125');
        attachmentExpect(404, $remove($target), 'Inactive or restricted parent');
        DB::update(prefixTable('items'), [$field => $field === 'restricted_to' ? '' : 0], 'id = 125');
    }
    DB::insert(prefixTable('items_edition'), ['item_id' => 125, 'user_id' => 41, 'timestamp' => time()]);
    [, $problem, $headers] = attachmentExpect(423, $remove($target), 'Browser reservation');
    attachmentCheck(json_decode($problem, true)['code'] === 'item_locked' && stripos($headers, 'Retry-After:') !== false,
        'Missing reservation diagnostic');
    DB::delete(prefixTable('items_edition'), 'item_id = 125');
    DB::insert(prefixTable('background_tasks'), ['item_id' => 125, 'finished_at' => null]);
    [, , $headers] = attachmentExpect(409, $remove($target), 'Background processing');
    attachmentCheck(stripos($headers, 'Retry-After:') !== false, 'No delay for item processing');
    DB::delete(prefixTable('background_tasks'), 'item_id = 125');
    DB::query('DELETE FROM %b', prefixTable('api_rate_limit'));
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'api_rate_limit_per_minute', 'valeur' => '1']);
    attachmentExpect(200, attachmentRequest($base, 'GET', $list, $writer), 'Use rate budget');
    [, , $headers] = attachmentExpect(429, $remove($target), 'Removal rate limit');
    attachmentCheck(stripos($headers, 'Retry-After:') !== false && stripos($headers, 'Cache-Control: no-store') !== false,
        'Rate limit headers missing');
    DB::delete(prefixTable('misc'), 'intitule = %s', 'api_rate_limit_per_minute');

    $revoked = attachmentRace($work, 'revoke-delete', 125, 41, static function (): void {
        DB::query('UPDATE %b SET revoked_at = %i WHERE user_id = 41 ORDER BY id DESC LIMIT 1', prefixTable('api_sessions'), time());
    });
    attachmentCheck($revoked['status'] === 401, 'Revoked session accepted after the lock wait');
    $revoked = attachmentRace($work, 'revoke-delete', 125, 41, static function (): void {
        DB::update(prefixTable('api'), ['allowed_to_update' => 0], 'user_id = 41');
    });
    attachmentCheck($revoked['status'] === 403, 'The edit grant was not rechecked under lock');
    DB::update(prefixTable('api'), ['allowed_to_update' => 1, 'allowed_to_delete' => 0], 'user_id = 41');
    DB::update(prefixTable('roles_values'), ['type' => 'ND'], 'role_id = 1 AND folder_id = 10');

    $journal = new ApiIdempotencyModel();
    $reservation = $journal->reserve(41, ApiIdempotencyModel::OPERATION_ITEM_ATTACHMENT_DELETE, 'remove-one',
        ['item_id' => 125, 'file_id' => $id, 'generation' => 'initial']);
    [, , $headers] = attachmentExpect(409, $remove($target), 'Concurrent duplicate');
    attachmentCheck(stripos($headers, 'Retry-After:') !== false, 'Missing retry hint for a processing key');
    $journal->releaseReservation($reservation);

    // Fail at completion, after the audit, revision and event have all been written.
    $trigger = prefixTable('delete_fault');
    DB::query("CREATE TRIGGER %b BEFORE UPDATE ON %b FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rollback'",
        $trigger, prefixTable('api_idempotency'));
    try {
        attachmentExpect(500, $remove($target), 'Removal rollback');
    } finally {
        DB::query('DROP TRIGGER %b', $trigger);
    }
    [, $received] = attachmentExpect(200, attachmentRequest($base, 'GET', $target, $writer), 'Download after rollback');
    attachmentCheck($received === file_get_contents($file['path']) && $history() === $before && $countKeys($id) === $removedKeys,
        'Rollback lost bytes, keys or history');

    $decorated = $path . '?file_id=00' . $id . '&&_=123&id=0125&';
    [, $body, $headers] = attachmentExpect(200, $remove($decorated), 'Update without item deletion rights');
    attachmentCheck(json_decode($body, true) === ['item_id' => 125, 'id' => $id, 'deleted' => true]
        && stripos($headers, 'Idempotency-Replayed:') === false && stripos($headers, 'Cache-Control: no-store') !== false
        && stripos($headers, 'X-TeamPass-Recovery-Generation: initial') !== false, 'Unsafe or incomplete removal response');
    clearstatcache();
    attachmentCheck(!file_exists($blob) && $countKeys($id) === 0 && $countKeys($keep) === $keepKeys && $countKeys($pending) === 1
        && file_get_contents($pendingPath) === 'unfinished'
        && (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id = %i AND id_item = 125 AND confirmed = 0',
            prefixTable('files'), $pending) === 1, 'Wrong rows, keys or bytes removed');
    [, $after] = attachmentExpect(200, attachmentRequest($base, 'GET', $list, $writer), 'List after removal');
    attachmentCheck(json_decode($after, true) === [json_decode($initial, true)[1]], 'Other attachment metadata changed');
    attachmentExpect(404, attachmentRequest($base, 'GET', $target, $writer), 'Removed download');
    [, $other] = attachmentExpect(200, attachmentRequest($base, 'GET', $kept, $writer), 'Surviving download');
    attachmentCheck($other === $received, 'Surviving bytes changed');
    attachmentExpect(404, attachmentRequest($base, 'POST', $list, $writer, 'remove-one', $file, 'initial'), 'Replay old upload');
    attachmentExpect(404, $remove($target, 'fresh'), 'New removal of an absent file');
    attachmentExpect(409, $remove($kept), 'Key reused for another file');
    attachmentExpect(409, $remove($path . '?id=104&file_id=' . $id), 'Key reused for another item');
    DB::update(prefixTable('api'), ['allowed_to_update' => 0], 'user_id = 41');
    attachmentExpect(403, $remove($target), 'Replay without update grant');
    DB::update(prefixTable('api'), ['allowed_to_update' => 1], 'user_id = 41');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 41, 'group_id' => 10]);
    attachmentExpect(404, $remove($target), 'Replay after losing folder access');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 41 AND group_id = 10');
    DB::update(prefixTable('roles_values'), ['type' => 'W'], 'role_id = 1 AND folder_id = 10');
    $events = DB::query('SELECT event_type, payload FROM %b WHERE increment_id > %i', prefixTable('websocket_events'), $lastEvent);
    $item = DB::queryFirstRow('SELECT * FROM %b WHERE id = 125', prefixTable('items'));
    $revisions = DB::query('SELECT revision, action FROM %b WHERE item_id = 125 ORDER BY revision', prefixTable('items_revisions'));
    attachmentCheck(count($events) === 1 && $events[0]['event_type'] === 'folder_items_changed'
        && array_keys(json_decode($events[0]['payload'], true)) === ['folder_id', 'server_timestamp']
        && $item['label'] === 'Keep this item' && count($revisions) === 3 && $revisions[2]['action'] === 'updated'
        && $item['revision'] === $revisions[2]['revision'], 'Wrong sync event, item state or revision count');
    $replacement = $upload('same-name');
    [, $again, $headers] = attachmentExpect(200, attachmentRequest($secondBase, 'DELETE', str_replace('/v1/', '/', $target),
        $reauthorized, 'remove-one', null, 'initial'), 'Lost response after reconnecting');
    attachmentCheck($again === $body && stripos($headers, 'Idempotency-Replayed: true') !== false, 'Different replay');
    $logs = $history();
    attachmentCheck(count($logs) === 4 && array_slice($logs, 0, 2) === $before
        && $logs[2]['raison'] === 'at_del_file : ' . attachmentEncodeFilename($file['name']) . ' | tp_src=api',
        'Wrong removal history');
    $entry = parseItemLogReasonSource($logs[2]['raison']);
    $historyName = trim(explode(':', $entry['reason'], 2)[1]);
    attachmentCheck($entry['is_api'] && attachmentDecodeFilename($historyName) === $file['name'],
        'Item history did not recover the removed attachment name and source');
    checkConcurrentAttachmentDeletes($base, $secondBase, $writer, $path . '?id=125&file_id=' . $replacement);
    checkAttachmentCleanupFailure($base, $writer, $file, $uploadDir);
    return $target;
}

/** Loss of the upload directory after commit must not turn a successful removal into a second mutation. */
function checkAttachmentCleanupFailure(string $base, string $writer, array $file, string $uploadDir): void
{
    $item = 126;
    DB::insert(prefixTable('items'), ['id' => $item, 'id_tree' => 21, 'perso' => 1, 'label' => 'Personal']);
    [, $body] = attachmentExpect(201, attachmentRequest($base, 'POST', '/api/index.php/item/attachments?id=126',
        $writer, 'private-upload', $file, 'initial'), 'Personal upload');
    $id = json_decode($body, true)['id'];
    $target = '/api/index.php/item/attachment?file_id=' . $id . '&id=126';
    $stored = DB::queryFirstField('SELECT file FROM %b WHERE id = %i', prefixTable('files'), $id);
    $blob = $uploadDir . '/' . TP_FILE_PREFIX . base64_decode($stored, true);
    [, $lease] = attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/item/lease?id=126', $writer), 'Reserve');
    $token = json_decode($lease, true)['token'];
    attachmentExpect(423, attachmentRequest($base, 'DELETE', $target, $writer, 'private', null, 'initial'), 'Missing lease');
    DB::update(prefixTable('misc'), ['valeur' => $uploadDir . '/missing'], 'intitule = %s', 'path_to_upload_folder');
    try {
        [, $deleted] = attachmentExpect(200, attachmentRequest($base, 'DELETE', $target, $writer, 'private', null, 'initial', $token),
            'Removal with unavailable storage');
    } finally {
        DB::update(prefixTable('misc'), ['valeur' => $uploadDir], 'intitule = %s', 'path_to_upload_folder');
    }
    [, $replay, $headers] = attachmentExpect(200, attachmentRequest($base, 'DELETE', $target, $writer, 'private', null, 'initial', $token),
        'Replay after lease consumption');
    attachmentCheck($replay === $deleted && stripos($headers, 'Idempotency-Replayed: true') !== false && is_file($blob)
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE id = %i', prefixTable('files'), $id)
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE item_id = 126', prefixTable('items_edition')),
        'Cleanup failure changed the outcome or left a reservation');
    deleteRemovedItemAttachmentFile($stored, $uploadDir);
    clearstatcache();
    attachmentCheck(!file_exists($blob), 'Cleanup retry left the unreferenced blob');
}

/** Hold the shared web mutex until both independent HTTP servers have reserved a different key. */
function checkConcurrentAttachmentDeletes(string $base, string $secondBase, string $writer, string $target): void
{
    $guard = EditionLockGuard::acquire('items_edition', 125);
    attachmentCheck($guard !== null, 'Cannot hold the fixture mutex');
    $multi = curl_multi_init();
    $handles = [attachmentRequest($base, 'DELETE', $target, $writer, 'first', null, 'initial'),
        attachmentRequest($secondBase, 'DELETE', $target, $writer, 'second', null, 'initial')];
    foreach ($handles as $handle) {
        curl_multi_add_handle($multi, $handle);
    }
    $deadline = microtime(true) + 1.8;
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.01);
        $waiting = (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE operation = %s AND status = %s',
            prefixTable('api_idempotency'), ApiIdempotencyModel::OPERATION_ITEM_ATTACHMENT_DELETE, 'processing');
    } while ($running === 2 && $waiting !== 2 && microtime(true) < $deadline);
    unset($guard);
    attachmentCheck($waiting === 2, 'The two deletes did not overlap at the item mutex');
    do {
        curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 0.1);
        }
    } while ($running > 0);
    $statuses = [];
    foreach ($handles as $handle) {
        $statuses[] = attachmentResult($handle, curl_multi_getcontent($handle))[0];
        curl_multi_remove_handle($multi, $handle);
    }
    curl_multi_close($multi);
    sort($statuses);
    attachmentCheck($statuses === [200, 404]
        && (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE item_id = 125', prefixTable('items_revisions')) === 5
        && (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 125', prefixTable('log_items')) === 5,
        'Concurrent removals must have exactly one winner');
}
