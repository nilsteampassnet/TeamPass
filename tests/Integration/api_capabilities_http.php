<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use Firebase\JWT\JWT;

/** Exercise discovery through the production router and the disposable vault fixture. */
function checkApiCapabilities(string $base, string $signingKey, string $writer, string $admin, string $readOnly): void
{
    $route = '/api/index.php/v1/misc/capabilities';
    $get = static function (string $token) use ($base, $route): array {
        [, $body, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $route, $token), 'Discovery');
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck(stripos($headers, 'Cache-Control: no-store') !== false, 'Discovery must not be cached');
        attachmentCheck(stripos($headers, 'X-Api-Version: ' . $data['api_version']) !== false, 'REST version mismatch');
        attachmentCheck(!str_contains($body, 'fixture-private') && !str_contains($body, 'attachment-test-')
            && !str_contains($body, $token), 'Discovery included private data');
        return $data;
    };
    $summary = '/api/index.php/v1/item/summaries?folders=10';
    $expired = JWT::encode(['id' => 41, 'exp' => time() - 300, 'aud' => 'teampass-api'], $signingKey, 'HS256');
    $missing = JWT::encode(['id' => 41, 'exp' => time() + 300, 'aud' => 'teampass-api', 'jti' => 'absent'], $signingKey, 'HS256');
    foreach ([null, $expired, $missing] as $token) {
        [, $error] = attachmentExpect(401, attachmentRequest($base, 'GET', $route, $token), 'Invalid session');
        attachmentCheck(!str_contains($error, 'permissions'), 'Error disclosed capabilities');
    }
    [, , $headers] = attachmentExpect(405, attachmentRequest($base, 'POST', $route, $writer), 'GET only');
    attachmentCheck(stripos($headers, 'Allow: GET') !== false, 'Missing Allow header');
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '/extra', $writer), 'Extra path');
    $before = $get($writer);
    [, $document] = attachmentExpect(200, attachmentRequest($base, 'GET', '/api/index.php/v1/openapi.json'), 'Published API');
    $paths = json_decode($document, true, 512, JSON_THROW_ON_ERROR)['paths'];
    attachmentCheck($before['supported']['item_leases'] === isset($paths['/item/lease']['post'])
        && $before['permissions']['item_leases']['acquire'] === $before['supported']['item_leases'],
        'Reservation support differs from the installed API');
    [, $legacy] = attachmentExpect(200, attachmentRequest($base, 'GET', '/api/index.php/misc/capabilities', $writer), 'Legacy URL');
    attachmentCheck(json_decode($legacy, true, 512, JSON_THROW_ON_ERROR) === $before, 'Legacy URL drift');
    attachmentCheck($before['permissions']['items']['summaries'] && !$before['enabled']['custom_fields']
        && $before['limits']['attachment_max_bytes'] === 1048576, 'Unexpected initial capabilities');
    attachmentExpect(200, attachmentRequest($base, 'GET', $summary, $writer), 'Reader can browse');
    attachmentCheck(!$get($admin)['permissions']['items']['summaries'], 'Administrator offered item browsing');
    attachmentExpect(403, attachmentRequest($base, 'GET', $summary, $admin), 'Administrator cannot browse');
    attachmentCheck(isset($paths['/item/attachment']['delete']) && $before['supported']['attachment_delete']
        && $before['policies']['attachment_delete_idempotency'] && $before['permissions']['attachments']['delete']
        && !$before['permissions']['items']['delete'] && !$get($admin)['permissions']['attachments']['delete'],
        'Attachment removal must advertise update access independently of item deletion');
    DB::update(prefixTable('api'), ['allowed_to_update' => 0, 'allowed_to_delete' => 1], 'user_id = 41');
    $withoutUpdate = $get($writer);
    attachmentCheck($withoutUpdate['supported']['attachment_delete'] && !$withoutUpdate['permissions']['attachments']['delete']
        && $withoutUpdate['permissions']['items']['delete'], 'Removal permission did not follow the current update grant');
    DB::update(prefixTable('api'), ['allowed_to_update' => 1, 'allowed_to_delete' => 0], 'user_id = 41');

    $settings = ['browser_extension_key' => 'fixture-private',
        'offline_vault_enabled' => '1', 'item_extra_fields' => '1', 'offline_sync_window_days' => '0'];
    if (!$before['enabled']['passkeys']) {
        $settings['webauthn_provider_enabled'] = '1';
    }
    foreach ($settings as $name => $value) {
        DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => $name, 'valeur' => $value]);
    }
    $after = $get($writer);
    attachmentCheck($after['supported'] === $before['supported'] && $after['permissions']['passkeys']['create']
        && $after['permissions']['custom_fields']['read'] && $after['limits']['sync_window_days'] === 0,
        'Settings did not refresh on the same JWT');
    [, $policy] = attachmentExpect(200, attachmentRequest($base, 'GET', '/api/index.php/v1/offlineVault/policy', $readOnly), 'Offline policy');
    attachmentCheck($get($readOnly)['permissions']['offline_vault']['allowed'] === json_decode($policy, true)['allowed'],
        'Read-only offline policy mismatch');

    DB::update(prefixTable('users'), ['gestionnaire' => 1], 'id = %i', 41);
    DB::update(prefixTable('api'), ['allowed_to_read' => 0], 'user_id = %i', 41);
    $manager = $get($writer);
    attachmentCheck(!$manager['permissions']['items']['summaries'] && $manager['permissions']['items']['update']
        && !$manager['permissions']['synchronization']['changes'] && !$manager['permissions']['websocket']['item_events'],
        'Manager status overrode current API rights');
    attachmentExpect(403, attachmentRequest($base, 'GET', $summary, $writer), 'Read revoked');
    DB::update(prefixTable('users'), ['gestionnaire' => 0], 'id = %i', 41);
    DB::update(prefixTable('api'), ['allowed_to_read' => 1, 'enabled' => 0], 'user_id = %i', 41);
    attachmentExpect(401, attachmentRequest($base, 'GET', $route, $writer), 'Account API disabled');
    DB::update(prefixTable('api'), ['enabled' => 1], 'user_id = %i', 41);
    DB::update(prefixTable('users'), ['disabled' => 1], 'id = %i', 41);
    attachmentExpect(401, attachmentRequest($base, 'GET', $route, $writer), 'Account disabled');
    DB::update(prefixTable('users'), ['disabled' => 0], 'id = %i', 41);
    DB::update(prefixTable('misc'), ['valeur' => '0'], 'intitule = %s', 'api');
    attachmentExpect(503, attachmentRequest($base, 'GET', $route, $writer), 'API disabled');
    DB::update(prefixTable('misc'), ['valeur' => '1'], 'intitule = %s', 'api');
    DB::delete(prefixTable('misc'), 'intitule IN %ls', array_keys($settings));
    attachmentCheck($get($writer) === $before, 'Initial capabilities not restored');
}
