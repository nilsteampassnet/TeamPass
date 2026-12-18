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
    $pair = attachmentKeyPair(43);
    $credential = apiDevicePrepareToken($pair['privatekey'], $pair['publickey']);
    $token = $credential['token'];
    unset($credential['token']);
    DB::insert(prefixTable('api_tokens'), ['user_id' => 43] + $credential);
    $id = (int) DB::insertId();
    [, $response] = attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/authorizeToken', null, null, [
        'content_type' => 'application/json',
        'body' => json_encode(['login' => 'attachment-test-43', 'token' => $token], JSON_THROW_ON_ERROR),
    ]), 'Extension PAT login');
    $jwt = json_decode($response, true, 512, JSON_THROW_ON_ERROR)['token'];
    $claims = JWT::decode($jwt, new Key($signingKey, 'HS256'));
    attachmentCheck(($claims->extension_token_id ?? null) === $id && !isset($claims->source_token_id),
        'Extension login did not identify its PAT or issued a device JWT');
    attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $jwt), 'Active extension PAT');

    // Installations without device pairing revoke an extension PAT by deleting its row.
    DB::delete(prefixTable('api_tokens'), 'id = %i', $id);
    attachmentExpect(401, attachmentRequest($base, 'GET', $resource, $jwt), 'Deleted extension PAT');
    attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $independentSession), 'Independent password session');
}
