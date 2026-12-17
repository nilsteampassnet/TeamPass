<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Exercise item reads in the disposable HTTP fixture of api_item_attachments_http.php. */
function checkItemReads(string $base, string $reader): void
{
    $password = bin2hex(random_bytes(12));
    // Fit the fixture's short RSA keys.
    $cipher = doDataEncryption($password, bin2hex(random_bytes(16)));
    $public = DB::queryFirstField('SELECT public_key FROM %b WHERE id = 42', prefixTable('users'));
    DB::insert(prefixTable('items'), [
        'id' => 201, 'id_tree' => 10, 'label' => 'Mailbox', 'revision' => 7,
        'pw' => $cipher['encrypted'], 'pw_iv' => $cipher['meta'],
    ]);
    DB::insert(prefixTable('sharekeys_items'), [
        'object_id' => 201, 'user_id' => 42, 'share_key' => encryptUserObjectKey($cipher['objectKey'], $public),
    ]);

    $open = static function () use ($base, $reader): array {
        [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', '/api/index.php/v1/item/get?id=201', $reader), 'Open item');
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    };
    // The signed folder list and the sharekey both survive the change.
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    attachmentCheck($open() === [], 'Explicit denial ignored on item/get');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = 42 AND group_id = 10');
    DB::delete(prefixTable('users_roles'), 'user_id = 42 AND role_id = 2');
    attachmentCheck($open() === [], 'Removed role still grants access on item/get');
    DB::insert(prefixTable('users_roles'), ['user_id' => 42, 'role_id' => 2, 'source' => 'ad']);
    attachmentCheck(!DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 201', prefixTable('log_items')),
        'A denied read was audited as a disclosure');
    attachmentCheck(($open()[0]['pwd'] ?? null) === $password, 'Authorized detail must still decrypt');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 201 AND action = %s',
        prefixTable('log_items'), 'at_shown') === 1, 'Missing detail audit');

    DB::delete(prefixTable('log_items'), 'id_item = 201');
    DB::delete(prefixTable('sharekeys_items'), 'object_id = 201');
    DB::delete(prefixTable('items'), 'id = 201');
    echo "Item read authorization and audit checks passed.\n";
}
