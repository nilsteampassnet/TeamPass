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
 * @param string $secondBase Independent HTTP worker sharing the same database
 * @param string $signingKey Fixture JWT verification key
 * @param string $resource Readable item route
 * @param string $independentSession Independent API session for the same user
 * @return void
 */
function checkExtensionTokens(string $base, string $secondBase, string $signingKey, string $resource, string $independentSession): void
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
        $login = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        attachmentCheck($login['teampass_version'] === TP_VERSION . '.' . TP_VERSION_MINOR
            && $login['teampass_version_major'] === TP_VERSION && $login['teampass_version_minor'] === TP_VERSION_MINOR,
            'Extension login version changed');
        $jwt = $login['token'];
        $claims = JWT::decode($jwt, new Key($signingKey, 'HS256'));
        attachmentCheck(($claims->extension_token_id ?? null) === $id && !isset($claims->source_token_id),
            'Extension login did not identify its PAT or issued a device JWT');
        attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $jwt), 'Active extension PAT');
        return $jwt;
    };

    // Installations without device pairing revoke an extension PAT by deleting its row.
    [$id, $token] = $createPat();
    $jwt = $login($id, $token);
    $discovery = '/api/index.php/v1/misc/capabilities';
    $refresh = '/api/index.php/v1/misc/refreshExtensionSettings';
    [, $original] = attachmentExpect(200, attachmentRequest($base, 'GET', $refresh, $jwt), 'Extension settings');
    [, $body] = attachmentExpect(200, attachmentRequest($base, 'GET', $discovery, $jwt), 'Extension discovery');
    [, $refreshed] = attachmentExpect(200, attachmentRequest($base, 'POST', $refresh, $jwt), 'Extension refresh');
    $extension = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
    $capabilities = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck($original === $refreshed && isset($extension['extension_key'], $extension['extension_fqdn'], $extension['extension_url'])
        && $extension['teampass_version'] === $capabilities['teampass_version']
        && !isset($capabilities['extension_key']), 'Extension configuration contract changed');
    // Both catalogues must recheck the issuing PAT after waiting, even with a valid JWT and session.
    $urls = [];
    foreach (['summary' => $base, 'scope' => $secondBase] as $mode => $worker) {
        $route = '/api/index.php/v1/item/changes?mode=' . $mode;
        [, $page] = attachmentExpect(200, attachmentRequest($worker, 'GET', $route, $jwt), 'Extension catalogue');
        $cursor = json_decode($page, true, 512, JSON_THROW_ON_ERROR)['cursor'];
        $urls[$mode] = $route . '&cursor=' . $cursor;
    }
    $polls = static fn (string $session): array => [
        attachmentRequest($base, 'GET', $urls['summary'], $session),
        attachmentRequest($secondBase, 'GET', $urls['scope'], $session),
    ];
    $receipts = static fn (): array => DB::query('SELECT id, cursor_hash, next_hash FROM %b WHERE user_id = 43 ORDER BY id',
        prefixTable('api_catalogues'));
    $before = $receipts();
    concurrentCataloguePoll(43, $polls($jwt), static function () use ($id): void {
        DB::update(prefixTable('api_tokens'), ['expires_at' => time() - 1], 'id = %i', $id);
    }, 401);
    attachmentCheck($receipts() === $before, 'Expired PAT acknowledged a catalogue page');
    concurrentCataloguePoll(43, $polls($independentSession), static function (): void {
        DB::update(prefixTable('misc'), ['valeur' => '0'], 'type = %s AND intitule = %s', 'admin', 'api');
    }, 503);
    DB::update(prefixTable('misc'), ['valeur' => '1'], 'type = %s AND intitule = %s', 'admin', 'api');
    attachmentCheck($receipts() === $before, 'Disabled API acknowledged a catalogue page');
    attachmentCheck(apiExtensionRevokeToken(43, $id, []), 'Legacy PAT deletion failed');
    attachmentExpect(401, attachmentRequest($base, 'GET', $discovery, $jwt), 'Discovery after PAT deletion');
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
        attachmentExpect(401, attachmentRequest($base, 'GET', $discovery, $revoked), 'Discovery after PAT revocation');
        attachmentExpect(401, attachmentRequest($base, 'GET', $resource, $revoked), 'Revoked extension session');
    }
    attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $other), 'Independent extension PAT');
    attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/auth/logout', $other), 'Extension logout');
    attachmentExpect(401, attachmentRequest($base, 'GET', $discovery, $other), 'Discovery after logout');
    attachmentExpect(200, attachmentRequest($base, 'GET', $discovery, $independentSession), 'Independent discovery session');
    attachmentExpect(200, attachmentRequest($base, 'GET', $resource, $independentSession), 'Independent password session');
}
