<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Exercise the fixture's authorized item at revision 7, with a client cursor at 6. */
function checkItemDecryption(
    string $base,
    string $reader,
    array $cipher,
    string $password,
    string $public,
    string $serverLog
): void {
    $request = static function (string $path, int $status = 200) use ($base, $reader, $password): array {
        [, $body, $headers] = attachmentExpect($status,
            attachmentRequest($base, 'GET', '/api/index.php/v1/item/' . $path, $reader), 'Decrypt ' . $path);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if ($status === 500) {
            attachmentCheck(($data['status'] ?? null) === 500 && !array_key_exists('cursor', $data)
                && !isset($data['changed']) && stripos($headers, 'X-Total-Count:') === false
                && !str_contains($body, $password) && !str_contains($body, 'Mailbox'),
                'Unreadable item produced data or an advanced cursor');
        }
        return $data;
    };
    $delta = 'changes?since=6';
    $detail = 'get?id=201';
    $key = DB::queryFirstRow('SELECT * FROM %b WHERE object_id = 201 AND user_id = 42', prefixTable('sharekeys_items'));
    DB::delete(prefixTable('sharekeys_items'), 'object_id = 201 AND user_id = 42');
    $held = $request($delta);
    attachmentCheck($held['has_more'] && $held['cursor'] === 6 && $held['changed'] === [],
        'A pending sharekey no longer holds the cursor');
    DB::insert(prefixTable('sharekeys_items'), ['share_key' => ''] + $key);
    foreach ([$detail, 'get?label=Mailbox', 'inFolders?folders=10', $delta] as $path) {
        $request($path, 500);
    }
    DB::update(prefixTable('sharekeys_items'), ['share_key' => 'unusable'], 'increment_id = %i', $key['increment_id']);
    $request($delta, 500);
    DB::update(prefixTable('sharekeys_items'), ['share_key' => $key['share_key']], 'increment_id = %i', $key['increment_id']);
    DB::update(prefixTable('items'), ['pw_iv' => 'invalid'], 'id = 201');
    $request($detail, 500);
    $empty = doDataEncryption('', base64_decode($cipher['objectKey'], true));
    DB::update(prefixTable('items'), ['pw' => $empty['encrypted'], 'pw_iv' => $empty['meta']], 'id = 201');
    attachmentCheck($request($detail)[0]['pwd'] === '', 'An encrypted empty password is valid');
    DB::update(prefixTable('items'), ['pw' => $cipher['encrypted'], 'pw_iv' => $cipher['meta']], 'id = 201');

    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'item_extra_fields', 'valeur' => '1']);
    DB::insert(prefixTable('categories_folders'), ['id_category' => 80, 'id_folder' => 10]);
    DB::insert(prefixTable('categories'), ['id' => 81, 'parent_id' => 80, 'role_visibility' => 'all',
        'title' => 'Extra', 'type' => 'text', 'encrypted_data' => 1]);
    DB::insert(prefixTable('categories_items'), ['id' => 81, 'item_id' => 201, 'field_id' => 81,
        'data' => $empty['encrypted'], 'data_iv' => $empty['meta'], 'encryption_type' => 'encrypted']);
    DB::insert(prefixTable('sharekeys_fields'), ['increment_id' => 81, 'object_id' => 81,
        'user_id' => 42, 'share_key' => '']);
    try {
        $request($detail, 500);
        $request($delta, 500);
        DB::update(prefixTable('categories'), ['role_visibility' => '1'], 'id = 81');
        attachmentCheck($request($detail)[0]['fields'] === [], 'Hidden encrypted field was processed');
        DB::update(prefixTable('categories'), ['role_visibility' => 'all'], 'id = 81');
        DB::update(prefixTable('sharekeys_fields'), ['share_key' => encryptUserObjectKey($empty['objectKey'], $public)],
            'increment_id = 81');
        $retry = $request($delta);
        attachmentCheck($retry['cursor'] === 7 && $retry['changed'][0]['pwd'] === $password
            && $retry['changed'][0]['fields'][0]['value'] === '', 'Retry after key recovery lost the original revision');
        attachmentCheck(!str_contains(file_get_contents($serverLog), $password), 'Read failure logged item data');
    } finally {
        DB::delete(prefixTable('sharekeys_fields'), 'increment_id = 81');
        DB::delete(prefixTable('categories_items'), 'id = 81');
        DB::delete(prefixTable('categories'), 'id = 81');
        DB::delete(prefixTable('categories_folders'), 'id_category = 80');
        DB::delete(prefixTable('misc'), 'intitule = %s', 'item_extra_fields');
    }
    echo "Decryption failure, pending sharekey and cursor recovery passed.\n";
}
