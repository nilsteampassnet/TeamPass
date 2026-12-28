<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/**
 * A TOTP code is no longer served once its item is in the recycle bin.
 * Runs in the disposable HTTP fixture of api_item_attachments_http.php.
 */
function checkDeletedItemOtp(string $base, string $signingKey): void
{
    DB::insert(prefixTable('items'), ['id' => 802, 'id_tree' => 10, 'label' => 'TOTP item']);
    DB::insert(prefixTable('items_otp'), ['item_id' => 802, 'secret' => cryption('JBSWY3DPEHPK3PXP', '', 'encrypt')['string'],
        'algorithm' => 'sha1', 'digits' => 6, 'period' => 30, 'enabled' => 1]);
    $otp = static fn (): CurlHandle => attachmentRequest(
        $base,
        'GET',
        '/api/index.php/v1/item/getOtp?id=802',
        attachmentToken(41, $signingKey, '10')
    );

    attachmentExpect(200, $otp(), 'TOTP code of an active item');
    DB::update(prefixTable('items'), ['inactif' => 1, 'deleted_at' => time()], 'id = 802');
    attachmentExpect(404, $otp(), 'TOTP code of a deleted item');

    DB::delete(prefixTable('items'), 'id = 802');
    DB::delete(prefixTable('items_otp'), 'item_id = 802');
    echo "Deleted item TOTP passed.\n";
}
