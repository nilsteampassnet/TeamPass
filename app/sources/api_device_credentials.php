<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      api_device_credentials.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/api_device_logic.php';
require_once __DIR__ . '/edition_lock.functions.php';

/**
 * Validate a signed JWT against its live session, also after a lock wait or on replay.
 * Only legacy routes accept a missing session row, never for a source-bound JWT.
 * Device requests refresh the caller's settings before checking transport and policy.
 */
function apiSessionIsValid(array $claims, array &$settings, bool $allowLegacy = false): bool
{
    $userId = (int) ($claims['id'] ?? 0);
    $jti = (string) ($claims['jti'] ?? '');
    $device = isset($claims['source_token_id']);
    $extension = isset($claims['extension_token_id']);
    if ($userId <= 0 || ($device && $extension) || (int) ($claims['exp'] ?? 0) <= time()) {
        return false;
    }
    if ($device) {
        $settings = apiDeviceCurrentSettings($settings);
        if (!apiDeviceSchemaReady($settings) || !apiDeviceIsHttps($_SERVER, $settings)) {
            return false;
        }
    }

    // Installations predating device pairing do not have the source column.
    $session = $jti === '' ? null : DB::queryFirstRow(
        'SELECT revoked_at, expires_at, key_tempo' . ($device ? ', source_token_id' : '')
        . ' FROM ' . prefixTable('api_sessions') . ' WHERE jti = %s AND user_id = %i',
        $jti, $userId
    );
    if ($session === null) {
        return $allowLegacy && !$device && !$extension;
    }
    if ($session['revoked_at'] !== null || (int) $session['expires_at'] <= time()
        || empty($session['key_tempo']) || !hash_equals((string) $session['key_tempo'], (string) ($claims['key_tempo'] ?? ''))) {
        return false;
    }
    if ($device) {
        $sourceId = (int) $claims['source_token_id'];
        return (int) $session['source_token_id'] === $sourceId && apiDeviceSessionSourceAllowed($userId, $sourceId, $settings);
    }
    return !$extension || apiExtensionSessionSourceAllowed($userId, (int) $claims['extension_token_id']);
}

/**
 * Recheck the originating extension PAT without reading the token or wrapped key.
 *
 * @param int $userId Authenticated user
 * @param int $tokenId Issuing extension PAT
 * @return bool Whether the session still has an active source
 */
function apiExtensionSessionSourceAllowed(int $userId, int $tokenId): bool
{
    $settings = apiDeviceCurrentSettings([]);
    if ($tokenId <= 0 || (int) $settings['api'] !== 1) {
        return false;
    }
    // Older installations revoke an extension PAT by deleting its row.
    $source = DB::queryFirstRow(
        'SELECT u.auth_type, u.disabled, a.enabled AS api_enabled, t.expires_at
         FROM ' . prefixTable('api_tokens') . ' t
         INNER JOIN ' . prefixTable('users') . ' u ON u.id = t.user_id
         INNER JOIN ' . prefixTable('api') . ' a ON a.user_id = u.id
         WHERE t.id = %i AND t.user_id = %i AND u.deleted_at IS NULL'
        . (apiDeviceSchemaReady($settings) ? " AND t.purpose = 'legacy' AND t.revoked_at IS NULL" : ''),
        $tokenId, $userId
    );
    return $source !== null
        && ($source['expires_at'] === null || (int) $source['expires_at'] > time())
        && apiExtensionTokenRefusalReason($source, $settings) === '';
}

/**
 * Serialize the session insert with PAT deletion, without holding locks during key unwrap.
 *
 * @param array<string,mixed> $session New API session
 * @param int $tokenId Issuing extension PAT
 * @return bool Whether the PAT was still active when the session was stored
 */
function apiExtensionStoreSession(array $session, int $tokenId): bool
{
    DB::startTransaction();
    try {
        $source = DB::queryFirstRow(
            'SELECT expires_at FROM ' . prefixTable('api_tokens') . '
             WHERE id = %i AND user_id = %i AND purpose = %s AND revoked_at IS NULL FOR UPDATE',
            $tokenId, $session['user_id'], 'legacy'
        );
        if ($source === null || ($source['expires_at'] !== null && (int) $source['expires_at'] <= time())) {
            DB::rollback();
            return false;
        }
        $session['source_token_id'] = $tokenId;
        DB::insert(prefixTable('api_sessions'), $session);
        DB::commit();
        return true;
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
}

/**
 * Delete an owned extension PAT and close its linked sessions together.
 *
 * @param int $userId Current user
 * @param int $tokenId Extension PAT to revoke
 * @param array<string,mixed> $settings Installation settings
 * @return bool Whether an owned PAT was deleted
 */
function apiExtensionRevokeToken(int $userId, int $tokenId, array $settings): bool
{
    $linked = apiDeviceSchemaReady($settings);
    DB::startTransaction();
    try {
        DB::delete(prefixTable('api_tokens'),
            'id = %i AND user_id = %i' . ($linked ? " AND purpose = 'legacy'" : ''),
            $tokenId, $userId);
        $deleted = DB::affectedRows() === 1;
        if ($deleted && $linked) {
            apiRevokeTokenSessions($userId, $tokenId);
        }
        DB::commit();
        return $deleted;
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
}

/** Read decisive policy without the shared configuration cache. */
function apiDeviceCurrentSettings(array $settings): array
{
    $settings['device_pairing_token_lifetime_days'] = 90;
    $settings = array_replace($settings, array_fill_keys(
        ['api', 'device_pairing_enabled', 'device_pairing_schema', 'oauth2_api_enabled', 'extension_token_all_auth_types'], 0
    ));
    foreach (DB::query(
        'SELECT intitule, valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule IN %ls',
        'admin', ['api', 'device_pairing_enabled', 'device_pairing_schema', 'oauth2_api_enabled', 'extension_token_all_auth_types', 'cpassman_url', 'device_pairing_token_lifetime_days']
    ) as $row) {
        $settings[(string) $row['intitule']] = $row['valeur'];
    }
    return $settings;
}

/**
 * Serialize device authentication with revocation. Lock order: user, then credential.
 * The callback must issue the JWT and its source-linked session on this connection.
 *
 * @param callable(array,array):(array{token:string,teampass_version:string,teampass_version_major:string,teampass_version_minor:string,extension_pin_required:bool}|array{error:string,info:string}) $issue JWT issuer
 * @return array{token:string,teampass_version:string,teampass_version_major:string,teampass_version_minor:string,extension_pin_required:bool}|array{error:string,info:string}|null Authentication result
 */
function apiDeviceAuthenticate(int $userId, int $tokenId, array $settings, callable $issue): ?array
{
    DB::startTransaction();
    try {
        $user = DB::queryFirstRow('SELECT id, login FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE', $userId);
        $token = DB::queryFirstRow('SELECT * FROM ' . prefixTable('api_tokens') . ' WHERE id = %i AND user_id = %i FOR UPDATE', $tokenId, $userId);
        $account = $user === null ? null : getUserCompleteData((string) $user['login']);
        $settings = apiDeviceCurrentSettings($settings);
        if ($token === null || ($token['purpose'] ?? '') !== 'external_device'
            || ($token['revoked_at'] ?? null) !== null
            || ($token['expires_at'] !== null && (int) $token['expires_at'] <= time())
            || apiDeviceAccountAllowed($settings, $account) === false
        ) {
            DB::rollback();
            return null;
        }
        if (!empty($token['pairing_id'])) {
            require_once __DIR__ . '/device_pairing.functions.php';
            if (!devicePairingConfirmCredential($token, $account, $settings)) {
                DB::rollback();
                return null;
            }
        }
        $result = $issue($token, $account);
        if (isset($result['token']) === false) {
            DB::rollback();
            return $result;
        }
        DB::commit();
        return $result;
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
}

/**
 * Revoke an owned device credential and all its JWTs, retaining session tombstones.
 * Available even when the API or pairing feature has subsequently been disabled.
 */
function apiDeviceRevokeCredential(int $userId, int $tokenId, ?int $actorId = null): bool
{
    $actorId ??= $userId;
    DB::startTransaction();
    try {
        DB::queryFirstRow('SELECT id FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE', $userId);
        $actor = DB::queryFirstRow('SELECT id, admin, disabled, deleted_at FROM ' . prefixTable('users') . ' WHERE id = %i', $actorId);
        if (!apiDeviceCanManageCredentials($actor, $userId)) {
            DB::rollback();
            return false;
        }
        $token = DB::queryFirstRow(
            'SELECT id FROM ' . prefixTable('api_tokens') . ' WHERE id = %i AND user_id = %i AND purpose = %s AND revoked_at IS NULL FOR UPDATE',
            $tokenId, $userId, 'external_device'
        );
        if ($token === null) {
            DB::rollback();
            return false;
        }
        apiDeviceRevokeLockedCredential($userId, $tokenId);
        DB::insert(prefixTable('log_system'), [
            'type' => 'user_mngt', 'date' => time(), 'label' => 'at_device_credential_revoked',
            'qui' => (string) $actorId,
            'field_1' => json_encode(['credential_id' => $tokenId, 'user_id' => $userId], JSON_THROW_ON_ERROR),
        ]);
        DB::commit();
        return true;
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
}

/** Return a bounded metadata page to a freshly verified administrator; never select credential material. */
function apiDeviceAdminList(int $actorId, int $ownerId = 0, int $offset = 0, string $search = ''): array
{
    require_once __DIR__ . '/device_pairing_logic.php';
    $actor = DB::queryFirstRow('SELECT id, admin, disabled, deleted_at FROM ' . prefixTable('users') . ' WHERE id = %i', $actorId);
    if ($actor === null || (int) $actor['admin'] !== 1 || (int) $actor['disabled'] !== 0 || $actor['deleted_at'] !== null) {
        throw new DevicePairingException('forbidden', 403);
    }
    if ($ownerId < 0 || $offset < 0 || $offset > 1000000
        || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search, 'UTF-8') > 200
    ) {
        throw new DevicePairingException('invalid_request');
    }
    $search = trim($search);
    $query = 'SELECT t.id, t.user_id, t.label, t.created_at, t.last_used_at, t.expires_at, u.login, u.name, u.lastname
        FROM ' . prefixTable('api_tokens') . ' t INNER JOIN ' . prefixTable('users') . ' u ON u.id = t.user_id
        WHERE t.purpose = %s AND t.pairing_id IS NULL AND t.revoked_at IS NULL';
    $parameters = ['external_device'];
    if ($ownerId > 0) {
        $query .= ' AND t.user_id = %i';
        $parameters[] = $ownerId;
    }
    if ($search !== '') {
        $matchingOwners = [];
        foreach (DB::query('SELECT id, login, name, lastname FROM ' . prefixTable('users')) as $owner) {
            $names = html_entity_decode(implode("\n", [$owner['login'], $owner['name'] . ' ' . $owner['lastname'], $owner['lastname'] . ' ' . $owner['name']]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (mb_stripos($names, $search, 0, 'UTF-8') !== false) {
                $matchingOwners[] = (int) $owner['id'];
            }
        }
        // Labels are stored as raw text; LOCATE keeps percent and underscore literal.
        $query .= ' AND (LOCATE(LOWER(%s), LOWER(t.label)) > 0';
        $parameters[] = $search;
        if ($matchingOwners !== []) {
            $query .= ' OR t.user_id IN %li';
            $parameters[] = $matchingOwners;
        }
        $query .= ')';
    }
    $query .= ' ORDER BY t.created_at DESC, t.id DESC LIMIT 31 OFFSET %i';
    $parameters[] = $offset;
    $rows = DB::query($query, ...$parameters);
    $hasMore = count($rows) > 30;
    if ($hasMore) {
        array_pop($rows);
    }
    foreach ($rows as &$row) {
        foreach (['login', 'name', 'lastname'] as $field) {
            $row[$field] = html_entity_decode((string) $row[$field], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    unset($row);
    return ['devices' => $rows, 'has_more' => $hasMore];
}

/**
 * Close API sessions while the caller holds the originating credential lock.
 *
 * @param int $userId Credential owner
 * @param int $tokenId Originating credential
 * @return void
 */
function apiRevokeTokenSessions(int $userId, int $tokenId): void
{
    DB::update(prefixTable('api_sessions'), ['revoked_at' => time()],
        'user_id = %i AND source_token_id = %i AND revoked_at IS NULL', $userId, $tokenId);
    releaseApiSessionLeases($userId, sourceTokenId: $tokenId);
}

/** Revoke inside the caller's transaction, after locking the user and credential. */
function apiDeviceRevokeLockedCredential(int $userId, int $tokenId): void
{
    apiRevokeTokenSessions($userId, $tokenId);
    // Keep the hash as a possession-proof tombstone, while destroying provisioning material.
    DB::update(prefixTable('api_tokens'), ['revoked_at' => time(), 'wrapped_private_key' => '', 'salt' => '', 'pairing_id' => null],
        'id = %i AND user_id = %i AND purpose = %s AND revoked_at IS NULL', $tokenId, $userId, 'external_device');
}

/** Revalidate an external-device JWT's source, independently of the encrypted-key read path. */
function apiDeviceSessionSourceAllowed(int $userId, int $tokenId, array $settings): bool
{
    $settings = apiDeviceCurrentSettings($settings);
    if ((int) ($settings['device_pairing_schema'] ?? 0) < 3) {
        return false;
    }
    $source = DB::queryFirstRow(
        'SELECT t.user_id, t.purpose, t.expires_at, t.revoked_at, u.disabled, u.deleted_at, u.auth_type, a.enabled AS api_enabled
         FROM ' . prefixTable('api_tokens') . ' t
         INNER JOIN ' . prefixTable('users') . ' u ON u.id = t.user_id
         LEFT JOIN ' . prefixTable('api') . ' a ON a.user_id = u.id
         WHERE t.id = %i AND t.user_id = %i', $tokenId, $userId
    );
    return apiDeviceSourceIsValid($settings, $source, $userId, time());
}

/**
 * Return credential state only to the holder of its exact high-entropy PAT, including after revocation.
 * Unknown proofs remain indistinguishable. This is independent of API/pairing enablement so a
 * client can learn a definitive loss of authorization without treating a generic 401 as a wipe signal.
 */
function apiDeviceCredentialStatus(string $proof, array $settings): ?array
{
    require_once __DIR__ . '/device_pairing.functions.php';
    if (preg_match('/^[a-f0-9]{64}$/', $proof) !== 1) {
        return null;
    }
    $identity = DB::queryFirstRow('SELECT id, user_id FROM ' . prefixTable('api_tokens')
        . ' WHERE token_hash = %s AND purpose = %s', hash('sha256', $proof), 'external_device');
    if ($identity === null) {
        return null;
    }
    DB::startTransaction();
    try {
        $user = devicePairingAccount((int) $identity['user_id'], true);
        $token = DB::queryFirstRow('SELECT * FROM ' . prefixTable('api_tokens') . ' WHERE id = %i FOR UPDATE', (int) $identity['id']);
        if ($token === null || !hash_equals((string) $token['token_hash'], hash('sha256', $proof))) {
            DB::rollback();
            return null;
        }
        $settings = apiDeviceCurrentSettings($settings);
        $reason = null;
        if ($token['revoked_at'] !== null) {
            $reason = 'revoked';
        } elseif ($token['expires_at'] !== null && (int) $token['expires_at'] <= time()) {
            $reason = 'expired';
        } elseif (!apiDeviceAccountAllowed($settings, $user)) {
            $reason = 'access_removed';
        } elseif (!empty($token['pairing_id'])) {
            // An unconfirmed handoff is not an established offline authorization.
            $reason = 'not_confirmed';
        } else {
            $salt = (string) $token['salt'];
            $key = preg_match('/^[a-f0-9]{32}$/', $salt) === 1
                ? hash_hkdf('sha256', $proof, 32, 'teampass-extension-token-v1', (string) hex2bin($salt)) : '';
            $privateKey = $key === '' ? false : decrypt_with_session_key((string) $token['wrapped_private_key'], $key);
            if (!is_string($privateKey) || !apiDevicePrivateKeyMatches($privateKey, (string) ($user['public_key'] ?? ''))) {
                $reason = 'keys_changed';
            }
        }
        $state = match ($reason) {
            null => 'active',
            'not_confirmed' => 'pending',
            'access_removed' => 'suspended',
            default => 'invalidated',
        };
        $result = ['credential_id' => (int) $token['id'], 'state' => $state,
            'reason' => $reason, 'expires_at' => $token['expires_at'] === null ? null : (int) $token['expires_at'],
            'server_time' => time(), 'server_url' => devicePairingServerUrl($settings)];
        DB::commit();
        return $result;
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
}
