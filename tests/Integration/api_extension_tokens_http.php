<?php

declare(strict_types=1);

/**
 * Extension PAT login and revocation through the shared HTTP integration fixture.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Exercise the real issuer against a disposable account with an existing API session.
 *
 * @param string $base Local fixture server
 * @param string $signingKey Fixture JWT verification key
 * @param string $resource Readable item route
 * @param string $independentSession Independent API session for the same user
 * @return void
 */
function checkExtensionTokens(string $base, string $signingKey, string $resource, string $independentSession): void
{
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'extension_token_all_auth_types', 'valeur' => 1]);
    $createPat = static function (): array {
        $pair = attachmentKeyPair(43);
        $credential = apiDevicePrepareToken($pair['privatekey'], $pair['publickey']);
        $token = $credential['token'];
        unset($credential['token']);
        DB::insert(prefixTable('api_tokens'), ['user_id' => 43] + $credential);
        return [(int) DB::insertId(), $token];
    };
    $login = static function (int $id, string $token) use ($base, $signingKey, $resource): string {
        [, $response] = attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/authorizeToken', null, null, [
            'content_type' => 'application/json',
            'body' => json_encode(['login' => 'attachment-test-43', 'token' => $token], JSON_THROW_ON_ERROR),
        ]), 'Extension PAT login');
        $jwt = json_decode($response, true, 512, JSON_THROW_ON_ERROR)['token'];
        $claims = JWT::decode($jwt, new Key($signingKey, 'HS256'));
        attachmentCheck(($claims->extension_token_id ?? null) === $id && !isset($claims->source_token_id),
            'Extension login did not identify its PAT or issued a device JWT');
        attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $jwt), 'Active extension PAT');
        return $jwt;
    };

    // Installations without device pairing revoke an extension PAT by deleting its row.
    [$id, $token] = $createPat();
    $jwt = $login($id, $token);
    attachmentCheck(apiExtensionRevokeToken(43, $id, []), 'Legacy PAT deletion failed');
    attachmentExpect(401, attachmentRequest($base, 'GET', $resource, $jwt), 'Deleted extension PAT');

    // On the current schema the profile can close every session issued by one PAT.
    DB::query("ALTER TABLE %b ADD purpose VARCHAR(32) DEFAULT 'legacy', ADD revoked_at INT NULL", prefixTable('api_tokens'));
    DB::query('ALTER TABLE %b ADD source_token_id INT NULL', prefixTable('api_sessions'));
    $settings = ['device_pairing_schema' => 3];
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'device_pairing_schema', 'valeur' => 3]);
    [$id, $token] = $createPat();
    $first = $login($id, $token);
    $second = $login($id, $token);
    $other = $login(...$createPat());
    $active = static fn (): int => (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM %b WHERE user_id = %i AND source_token_id = %i AND revoked_at IS NULL AND expires_at >= %i',
        prefixTable('api_sessions'), 43, $id, time()
    );
    attachmentCheck($active() === 2, 'The issued sessions were not linked to the extension PAT');
    attachmentCheck(!apiExtensionRevokeToken(41, $id, $settings) && $active() === 2, 'Another user revoked the PAT');
    attachmentCheck(apiExtensionRevokeToken(43, $id, $settings) && $active() === 0, 'Revoked PAT sessions stayed active');
    foreach ([$first, $second] as $revoked) {
        attachmentExpect(401, attachmentRequest($base, 'GET', $resource, $revoked), 'Revoked extension session');
    }
    attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $other), 'Independent extension PAT');
    attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $independentSession), 'Independent password session');
}
