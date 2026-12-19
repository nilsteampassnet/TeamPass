<?php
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
 * @version    API
 *
 * @file      AuthModel.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PasswordManager\PasswordManager;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\ConfigManager\ConfigManager;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class AuthModel
{


    /**
     * Is the user allowed
     *
     * @param string $login
     * @param string $password
     * @param string $apikey
     * @return array
     */
    public function getUserAuth(string $login, string $password, string $apikey): array
    {
        // Sanitize
        // IMPORTANT: Password should NOT be escaped/sanitized - treat as opaque binary data
        // Only trim whitespace which is safe and expected (fix 3.1.5.10)
        include_once API_ROOT_PATH . '/../sources/main.functions.php';
        $inputData = dataSanitizer(
            [
                'login' => $login,
                'password' => $password,
                'apikey' => $apikey,
            ],
            [
                'login' => 'trim|escape|strip_tags',
                'password' => 'trim', // Only trim, NO escape/sanitization
                'apikey' => 'trim|escape|strip_tags',
            ]
        );

        // Load config early — needed for bruteforce settings and logging
        $configManager = new ConfigManager();
        $SETTINGS = $configManager->getAllSettings();

        // Check apikey and credentials
        if (empty($inputData['login']) === true || empty($inputData['apikey']) === true || empty($inputData['password']) === true) {
            return ["error" => "Login failed.", "info" => "Missing credentials"];
        }

        $clientIp = $this->getClientIp($SETTINGS);

        // Anti-bruteforce: check for active lock before any DB lookup
        $lockUntil = $this->checkBruteforceProtection($inputData['login'], $clientIp);
        if ($lockUntil !== null) {
            logEvents($SETTINGS, 'failed_auth', 'bruteforce_account_locked', '', $inputData['login'], $inputData['login'] . ' | tp_src=api');
            return ["error" => "Login failed.", "info" => "Account temporarily locked"];
        }

        // case where it is a user api key
        // Check if user exists
        $userInfo = getUserCompleteData($inputData['login']);

        $refusalReason = apiAuthAccountRefusalReason($userInfo, false, false);
        if ($refusalReason !== '') {
            return $this->refuseApiAuth($refusalReason, $inputData['login'], $clientIp, $SETTINGS);
        }

        // Check password
        $passwordManager = new PasswordManager();
        if ($passwordManager->verifyPassword($userInfo['pw'], $inputData['password']) === true) {
            // Correct credentials
            // get user keys
            $privateKeyClear = decryptPrivateKey($inputData['password'], (string) $userInfo['private_key']);

            // The password matches but does not open the private key (typically a directory
            // password change awaiting re-encryption): the API key cannot even be checked.
            if ($privateKeyClear === '') {
                return $this->refuseApiAuth(
                    apiAuthPrivateKeyUnavailableReason((string) ($userInfo['special'] ?? '')),
                    $inputData['login'],
                    $clientIp,
                    $SETTINGS
                );
            }

            // check API key — timing-safe comparison to prevent timing attacks
            $expectedApiKey = base64_decode(decryptUserObjectKey($userInfo['api_key'], $privateKeyClear));
            if (hash_equals($expectedApiKey, $inputData['apikey']) === false) {
                return $this->refuseApiAuth('api_invalid_apikey', $inputData['login'], $clientIp, $SETTINGS);
            }

                // Correct credentials — issue the JWT (shared with the token auth path)
                return $this->issueJwtForUser($userInfo, $privateKeyClear, (string) $inputData['login'], $SETTINGS);
        } else {
            return $this->refuseApiAuth(
                apiAuthPasswordMismatchReason((string) ($userInfo['auth_type'] ?? '')),
                $inputData['login'],
                $clientIp,
                $SETTINGS
            );
        }
    }
    //end getUserAuth

    /**
     * Authenticate an API/extension client using a Personal Access Token (PAT).
     *
     * Primarily for OAuth2/SSO users, who have no usable cleartext password (their stored
     * pw is a hash of the non-secret Azure object id). The token unwraps a server-stored
     * copy of the user's private key — re-wrapped at generation time under a key derived
     * from the token (HKDF-SHA256) — then the standard JWT is issued.
     *
     * Gated by oauth2_api_enabled (OAuth2 users only) OR extension_token_all_auth_types
     * (any auth type, powering the browser-extension auto-configuration flow). When neither
     * toggle is enabled, token authentication is rejected and users keep the password + API
     * key path, which is left untouched.
     *
     * @param string $login Username
     * @param string $token Extension token (64 hex chars) generated in the web profile
     * @return array{token:string,teampass_version:string,teampass_version_major:string,teampass_version_minor:string,extension_pin_required:bool}|array{error:string,info:string}
     */
    public function getUserAuthByToken(string $login, string $token): array
    {
        include_once API_ROOT_PATH . '/../sources/main.functions.php';

        $inputData = dataSanitizer(
            ['login' => $login, 'token' => $token],
            ['login' => 'trim|escape|strip_tags', 'token' => 'trim'] // token is opaque
        );

        // Load config early — needed for the feature gate, bruteforce settings and logging.
        $configManager = new ConfigManager();
        $SETTINGS = $configManager->getAllSettings();

        if (empty($inputData['login']) === true || empty($inputData['token']) === true) {
            return ["error" => "Login failed.", "info" => "Missing credentials"];
        }

        // Token must be exactly 64 hex chars (bin2hex(random_bytes(32))).
        if (preg_match('/^[a-f0-9]{64}$/', $inputData['token']) !== 1) {
            return ["error" => "Login failed.", "info" => "Invalid credentials"];
        }

        $clientIp = $this->getClientIp($SETTINGS);

        // Anti-bruteforce: same table/thresholds as the password path.
        $lockUntil = $this->checkBruteforceProtection($inputData['login'], $clientIp);
        if ($lockUntil !== null) {
            logEvents($SETTINGS, 'failed_auth', 'bruteforce_account_locked', '', $inputData['login'], $inputData['login'] . ' | tp_src=api');
            return ["error" => "Login failed.", "info" => "Account temporarily locked"];
        }

        $userInfo = getUserCompleteData($inputData['login']);

        loadClasses('DB');
        require_once __DIR__ . '/../../sources/api_device_credentials.php';
        $SETTINGS = apiDeviceCurrentSettings($SETTINGS);
        $row = DB::queryFirstRow(
            'SELECT id, user_id, wrapped_private_key, salt, expires_at'
            . (apiDeviceSchemaReady($SETTINGS) ? ', purpose, revoked_at' : '') . '
             FROM ' . prefixTable('api_tokens') . ' WHERE token_hash = %s',
            hash('sha256', $inputData['token'])
        );

        // Classify only from server-owned credential metadata. External devices use their
        // own opt-in; legacy extension PATs retain their existing authentication policy.
        $deviceToken = ($row['purpose'] ?? '') === 'external_device';
        $refusalReason = $deviceToken
            ? apiAuthAccountRefusalReason($userInfo, false, false)
            : apiExtensionTokenRefusalReason($userInfo, $SETTINGS);
        if ($refusalReason === 'api_extension_tokens_disabled') {
            return ["error" => "Login failed.", "info" => "OAuth2 API access is disabled"];
        }
        if ($refusalReason !== '') {
            return $this->refuseApiAuth($refusalReason, $inputData['login'], $clientIp, $SETTINGS);
        }

        $tokenValid = (
            $row !== null
            && ($row['revoked_at'] ?? null) === null
            && (int) $row['user_id'] === (int) $userInfo['id']
            && ($row['expires_at'] === null || (int) $row['expires_at'] > time())
        );

        if ($tokenValid === false) {
            return $this->refuseApiAuth('api_invalid_token', $inputData['login'], $clientIp, $SETTINGS);
        }

        try {
            if (($row['purpose'] ?? '') === 'external_device') {
                if (!apiDeviceIsHttps($_SERVER, $SETTINGS)) {
                    return $this->refuseApiAuth('api_invalid_token', $inputData['login'], $clientIp, $SETTINGS);
                }
                $result = apiDeviceAuthenticate(
                    (int) $userInfo['id'], (int) $row['id'], $SETTINGS,
                    function (array $lockedToken, array $freshUser) use ($inputData, $SETTINGS): array {
                        return $this->authenticateTokenRow($lockedToken, $freshUser, $inputData['token'], $SETTINGS, (int) $lockedToken['id']);
                    }
                );
                return $result ?? $this->refuseApiAuth('api_invalid_token', $inputData['login'], $clientIp, $SETTINGS);
            }
            return $this->authenticateTokenRow($row, $userInfo, $inputData['token'], $SETTINGS);
        } catch (ApiTokenKeyException $e) {
            // The source transaction has rolled back. Counting/logging inside it would be undone.
            return $this->refuseApiAuth($e->getMessage(), $inputData['login'], $clientIp, $SETTINGS);
        }
    }

    /**
     * Unwrap an already-validated PAT and issue a source-linked JWT for external devices.
     * @return array{token:string,teampass_version:string,teampass_version_major:string,teampass_version_minor:string,extension_pin_required:bool}|array{error:string,info:string}
     */
    private function authenticateTokenRow(array $row, array $userInfo, string $token, array $SETTINGS, ?int $sourceTokenId = null): array
    {
        // Derive the wrapping key from the token and unwrap the private key.
        require_once API_ROOT_PATH . '/inc/encryption_utils.php';
        $wrappingKey = hash_hkdf('sha256', $token, 32, 'teampass-extension-token-v1', (string) hex2bin((string) $row['salt']));
        $privateKeyClear = decrypt_with_session_key((string) $row['wrapped_private_key'], $wrappingKey);

        if ($privateKeyClear === false || $privateKeyClear === '') {
            throw new ApiTokenKeyException('api_token_decrypt_failed');
        }

        // The token carries the private key it was issued with. After the user's keys were
        // regenerated it unwraps an obsolete key: refuse it rather than issue a JWT that can
        // decrypt nothing.
        if ($this->privateKeyMatchesPublicKey($privateKeyClear, (string) ($userInfo['public_key'] ?? '')) === false) {
            throw new ApiTokenKeyException('api_token_key_outdated');
        }

        DB::update(prefixTable('api_tokens'), ['last_used_at' => time()], 'id = %i', (int) $row['id']);

        return $this->issueJwtForUser(
            $userInfo, $privateKeyClear, (string) $userInfo['login'], $SETTINGS, $sourceTokenId,
            $sourceTokenId === null ? (int) $row['id'] : null
        );
    }
    //end getUserAuthByToken

    /**
     * Issue the API JWT for an already-authenticated user.
     *
     * Rotates key_tempo, re-wraps the cleartext private key under a fresh server-side
     * session_aes_key (stored in teampass_api, never in the JWT), refreshes the folders
     * cache, logs the connection and returns the signed JWT. Shared by the password and
     * the Personal Access Token authentication paths.
     *
     * @param array<string,mixed> $userInfo        Row from getUserCompleteData()
     * @param string              $privateKeyClear Cleartext RSA private key
     * @param string              $loginForJwt     Login to embed in the JWT username claim
     * @param array<string,mixed> $SETTINGS        Application settings
     * @param int|null $sourceTokenId External device credential, if applicable
     * @param int|null $extensionTokenId Extension PAT, if applicable
     * @return array{token:string,teampass_version:string,teampass_version_major:string,teampass_version_minor:string,extension_pin_required:bool}|array{error:string,info:string}
     */
    private function issueJwtForUser(
        array $userInfo,
        string $privateKeyClear,
        string $loginForJwt,
        array $SETTINGS,
        ?int $sourceTokenId = null,
        ?int $extensionTokenId = null
    ): array
    {
        // Device JWTs own their API session key. Rotating the user's web key here would
        // disconnect the browser that is waiting for pairing completion after an hour.
        $keyTempo = $sourceTokenId === null
            ? getOrRotateKeyTempo($userInfo['id'], 3600)
            : bin2hex(random_bytes(16));

        // Generate a unique session key for this API session (256 bits / 32 bytes).
        $sessionKey = random_bytes(32);
        $sessionKeySalt = bin2hex(random_bytes(16));

        // Encrypt the decrypted private key with the session key so it can be stored
        // securely server-side without ever being exposed in the JWT.
        require_once API_ROOT_PATH . '/inc/encryption_utils.php';
        $encryptedPrivateKey = encrypt_with_session_key($privateKeyClear, $sessionKey);

        if ($encryptedPrivateKey === false) {
            return ["error" => "Login failed.", "info" => "Failed to encrypt private key"];
        }

        // Store the ENCRYPTED private key and the AES session key server-side.
        // The session_aes_key never leaves the server (not embedded in JWT),
        // so a stolen JWT alone cannot decrypt the private key.
        DB::update(
            prefixTable('api'),
            [
                'encrypted_private_key' => $encryptedPrivateKey,
                'session_key_salt' => $sessionKeySalt,
                'session_key' => $keyTempo,
                'session_aes_key' => base64_encode($sessionKey),
                'timestamp' => time(),
            ],
            'user_id = %i',
            $userInfo['id']
        );

        // One API session per issued token, keyed by the jti claim — enables
        // concurrent clients on the same account, per-token revocation (logout)
        // and the "active API sessions" list in the user profile. The single-row
        // teampass_api session above is kept as a fallback for tokens issued
        // before this table existed (accepted until they expire).
        $issuedAt = time();
        $jti = bin2hex(random_bytes(16));
        $expiresAt = $issuedAt + min(max((int) ($SETTINGS['api_token_duration'] ?? 60), 1), 1440) * 60;
        $apiSession = [
            'user_id' => (int) $userInfo['id'],
            'jti' => $jti,
            'key_tempo' => (string) $keyTempo,
            'encrypted_private_key' => $encryptedPrivateKey,
            'session_aes_key' => base64_encode($sessionKey),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'created_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ];
        if ($extensionTokenId !== null && apiDeviceSchemaReady($SETTINGS)) {
            // Share the database link only. The JWT keeps the extension policy.
            if (!apiExtensionStoreSession($apiSession, $extensionTokenId)) {
                throw new ApiTokenKeyException('api_invalid_token');
            }
        } else {
            if ($sourceTokenId !== null) {
                $apiSession['source_token_id'] = $sourceTokenId;
            }
            DB::insert(prefixTable('api_sessions'), $apiSession);
        }

        // Opportunistic cleanup: drop sessions expired for more than 24 hours
        DB::delete(prefixTable('api_sessions'), 'expires_at < %i', $issuedAt - 86400);

        // Capture invalidation before reading the permissions used by this cache build.
        $folderCacheBuild = beginUserFolderCacheBuild((int) $userInfo['id']);
        $folderUserInfo = getUserCompleteData($loginForJwt);
        $ret = $folderUserInfo === null ? ['folders' => []] : $this->buildUserFoldersList($folderUserInfo);
        $this->storeFoldersCache((int) $userInfo['id'], $ret['folders'], $folderCacheBuild);

        // Roles carried by the token: manual + AD/LDAP, exactly like the web session
        // (identify.php appends roles_from_ad_groups to fonction_id before storing
        // user-roles). Used downstream for folder permissions and cache refresh.
        $userRolesForJwt = implode(';', array_unique(array_filter(array_merge(
            explode(';', (string) ($userInfo['fonction_id'] ?? '')),
            explode(';', (string) ($userInfo['roles_from_ad_groups'] ?? ''))
        ))));

        // Log user (API / browser extension).
        // Prevent duplicate entries when the client retries within a very short window.
        loadClasses('DB');
        // Mark API-originated connections so they can be distinguished in logs UI
        $originForDb = 'api | tp_src=api';

        try {
            // qui and date are VARCHAR columns: compare them with strings, otherwise MySQL casts
            // every row and cannot use idx_log_api_user_connection (full table scan, #5466).
            // %ss adds the surrounding wildcards itself and escapes any '%' in its argument.
            $recentCount = (int) DB::queryFirstField(
                'SELECT COUNT(*)
                FROM ' . prefixTable('log_system') . '
                WHERE type = %s AND label = %s AND qui = %s AND field_1 LIKE %ss AND date > %s',
                'user_connection',
                'user_connection',
                (string) $userInfo['id'],
                'tp_src=api',
                (string) (time() - 2)
            );
        } catch (\Throwable $e) {
            // Logging checks must never break API auth
            $recentCount = 0;
        }

        if ($recentCount === 0) {
            logEvents(
                $SETTINGS,
                'user_connection',
                'user_connection',
                (string) $userInfo['id'],
                stripslashes($userInfo['login']),
                $originForDb
            );
        }

        // create JWT (session_aes_key is stored server-side, not in the token)
        $jwt = $this->createUserJWT(
            $jti,
            $issuedAt,
            $expiresAt,
            (int) $userInfo['id'],
            $loginForJwt,
            (string) $userInfo['email'],
            (int) $userInfo['personal_folder'],
            '', // folders_list — kept empty, extension uses writableFolders endpoint
            '', // restricted_items_list — kept empty, no longer computed at auth time
            (string) $keyTempo,
            (int) $userInfo['admin'],
            (int) $userInfo['gestionnaire'],
            // The user's own flag or one granted by a role (#5513)
            getEffectiveRootFolderRight($userInfo['can_create_root_folder'], explode(';', $userRolesForJwt)),
            (int) $userInfo['can_manage_all_users'],
            $userRolesForJwt,
            (string) $userInfo['api_allowed_folders'],
            (int) $userInfo['api_allowed_to_create'],
            (int) $userInfo['api_allowed_to_read'],
            (int) $userInfo['api_allowed_to_update'],
            (int) $userInfo['api_allowed_to_delete'],
            (int) ($SETTINGS['api_token_duration'] ?? 60),
            (int) ($SETTINGS['pwd_maximum_length'] ?? 60),
            (int) ($SETTINGS['maintenance_mode'] ?? 0),
            $sourceTokenId,
            $extensionTokenId,
        );

        // Expose the server version to API clients (the browser extension forwards it
        // to the licence server). Returned in the response body rather than as a JWT
        // claim: the token stays a pure credential, and an instance upgraded during the
        // life of a token reports its new version at the next authentication.
        return array_merge($jwt, [
            'teampass_version' => TP_VERSION . '.' . TP_VERSION_MINOR,
            'teampass_version_major' => TP_VERSION,
            'teampass_version_minor' => TP_VERSION_MINOR,
            // Same reason: the extension must learn a change at its next authentication.
            'extension_pin_required' => $this->isExtensionPinRequired((int) $userInfo['id']),
        ]);
    }
    //end issueJwtForUser

    /**
     * Must this user protect the browser extension with a PIN (Settings > API > Users)?
     *
     * The extension applies it: the PIN never leaves the computer, so the server cannot check it.
     *
     * @param int $userId User id
     * @return bool
     */
    private function isExtensionPinRequired(int $userId): bool
    {
        // SELECT *: the column is missing until the database upgrade has run, and API
        // authentication must keep working meanwhile.
        $row = DB::queryFirstRow('SELECT * FROM ' . prefixTable('api') . ' WHERE user_id = %i', $userId);

        return (int) ($row['extension_pin_required'] ?? 0) === 1;
    }

    /**
     * Return the client IP address for bruteforce tracking.
     *
     * Forwarded headers (X-Forwarded-For, ...) are only honoured when the request
     * comes from a configured trusted proxy (network_security_mode = reverse_proxy),
     * via teampassGetClientIpForSecurity(). Trusting them blindly would let an
     * attacker bypass the per-IP lock or lock out arbitrary victim IPs.
     *
     * @param array $SETTINGS Application settings
     * @return string
     */
    private function getClientIp(array $SETTINGS): string
    {
        $context = teampassGetClientIpForSecurity($SETTINGS);

        if (!empty($context['detected_ip'])) {
            return (string) $context['detected_ip'];
        }

        // Fallback: REMOTE_ADDR is set by the webserver and cannot be spoofed (e.g. IPv6 clients)
        $remoteAddr = (string) ($context['remote_addr'] ?? '');
        if ($remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false) {
            return $remoteAddr;
        }

        return '0.0.0.0';
    }

    /**
     * Check if the login or IP is currently locked by anti-bruteforce.
     * Uses the same teampass_auth_failures table as the web interface.
     *
     * @param string $login
     * @param string $ip
     * @return string|null unlock_at timestamp if locked, null if OK
     */
    private function checkBruteforceProtection(string $login, string $ip): ?string
    {
        $unlockAt = DB::queryFirstField(
            'SELECT MAX(unlock_at)
             FROM ' . prefixTable('auth_failures') . '
             WHERE unlock_at > %s
             AND ((source = %s AND value = %s) OR (source = %s AND value = %s))',
            date('Y-m-d H:i:s', time()),
            'login',
            $login,
            'remote_ip',
            $ip
        );

        return $unlockAt ?: null;
    }

    /**
     * Tell whether a cleartext private key belongs to the given public key.
     *
     * One RSA round trip on a random probe: encrypted with the public key, it only decrypts
     * back with the matching private key.
     *
     * @param string $privateKeyClear Cleartext private key, as stored in session
     * @param string $publicKey       User's current public key
     * @return bool
     */
    private function privateKeyMatchesPublicKey(string $privateKeyClear, string $publicKey): bool
    {
        if ($publicKey === '') {
            return false;
        }

        $probe = base64_encode(random_bytes(32));
        try {
            $encryptedProbe = encryptUserObjectKey($probe, $publicKey);
        } catch (\RuntimeException $e) {
            return false;
        }

        return hash_equals($probe, decryptUserObjectKey($encryptedProbe, $privateKeyClear));
    }

    /**
     * Refuse an API authentication: count the failure, log its exact cause, answer uniformly.
     *
     * The answer never depends on the cause, so a client cannot tell an unknown login from a
     * wrong password or a closed account. Only the log label, read by administrators, names it.
     * The failure is counted whatever the cause: skipping it for a correct password would let
     * the lockout reveal which password is correct.
     *
     * @param string              $reason   One of apiAuthFailureLabels()
     * @param string              $login    Submitted login
     * @param string              $clientIp Client address
     * @param array<string,mixed> $SETTINGS Application settings
     * @return array{error:string,info:string}
     */
    private function refuseApiAuth(string $reason, string $login, string $clientIp, array $SETTINGS): array
    {
        $this->recordFailedAttempt($login, $clientIp, $SETTINGS);
        logEvents($SETTINGS, 'failed_auth', $reason, '', $login, $login . ' | tp_src=api');

        return ["error" => "Login failed.", "info" => "Invalid credentials"];
    }

    /**
     * Record a failed authentication attempt in teampass_auth_failures.
     * Mirrors the web interface logic (same table, same thresholds from settings).
     *
     * @param string $login
     * @param string $ip
     * @param array  $SETTINGS
     */
    private function recordFailedAttempt(string $login, string $ip, array $SETTINGS): void
    {
        $userLimit = max(0, (int) ($SETTINGS['nb_bad_authentication'] ?? 10));
        $ipLimit   = max(0, (int) ($SETTINGS['nb_bad_authentication_by_ip'] ?? 30));
        $lockMin   = max(1, (int) ($SETTINGS['bruteforce_lock_duration'] ?? 10));

        if ($userLimit > 0 && !empty($login)) {
            $this->insertAuthFailure('login', $login, $userLimit, $lockMin);
        }
        if ($ipLimit > 0 && !empty($ip) && $ip !== '0.0.0.0') {
            $this->insertAuthFailure('remote_ip', $ip, $ipLimit, $lockMin);
        }

        // Purge stale unlocked entries to keep the table lean
        DB::delete(
            prefixTable('auth_failures'),
            'date < %s AND (unlock_at < %s OR unlock_at IS NULL)',
            date('Y-m-d H:i:s', time() - (24 * 3600)),
            date('Y-m-d H:i:s', time())
        );
    }

    /**
     * Insert one failure row and set a lock when the threshold is reached.
     *
     * @param string $source 'login' or 'remote_ip'
     * @param string $value  The login or IP
     * @param int    $limit  Failure threshold
     * @param int    $lockMin Lock duration in minutes
     */
    private function insertAuthFailure(string $source, string $value, int $limit, int $lockMin): void
    {
        $count = (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('auth_failures') . ' WHERE source = %s AND value = %s',
            $source,
            $value
        );
        $count++;
        $unlockAt = $count >= $limit ? date('Y-m-d H:i:s', time() + ($lockMin * 60)) : null;

        DB::insert(prefixTable('auth_failures'), [
            'source'      => $source,
            'value'       => $value,
            'unlock_at'   => $unlockAt,
            'unlock_code' => null,
        ]);
    }

    /**
     * Create a JWT
     *
     * The private key is encrypted with a per-session AES key (session_aes_key) stored
     * server-side in teampass_api. The JWT carries only key_tempo (a reference used to
     * validate the session and locate the row). The AES key never leaves the server,
     * so a stolen JWT alone cannot be used to decrypt the private key.
     *
     * @param string $jti       Unique token id, matches the api_sessions row
     * @param integer $issuedAt
     * @param integer $expiresAt
     * @param integer $id
     * @param string $login
     * @param string $email
     * @param integer $pf_enabled
     * @param string $folders
     * @param string $items
     * @param string $keyTempo
     * @param integer $admin
     * @param integer $manager
     * @param integer $can_create_root_folder
     * @param integer $can_manage_all_users
     * @param string $roles
     * @param string $allowed_folders
     * @param integer $allowed_to_create
     * @param integer $allowed_to_read
     * @param integer $allowed_to_update
     * @param integer $allowed_to_delete
     * @param integer $api_token_duration
     * @param integer $pwd_maximum_length
     * @param integer $maintenance_mode
     * @param int|null $sourceTokenId External device credential, if applicable
     * @param int|null $extensionTokenId Extension PAT, if applicable
     * @return array{token: string}
     */
    private function createUserJWT(
        string $jti,
        int $issuedAt,
        int $expiresAt,
        int $id,
        string $login,
        string $email,
        int $pf_enabled,
        string $folders,
        string $items,
        string $keyTempo,
        int $admin,
        int $manager,
        int $can_create_root_folder,
        int $can_manage_all_users,
        string $roles,
        string $allowed_folders,
        int $allowed_to_create,
        int $allowed_to_read,
        int $allowed_to_update,
        int $allowed_to_delete,
        int $api_token_duration,
        int $pwd_maximum_length,
        int $maintenance_mode,
        ?int $sourceTokenId = null,
        ?int $extensionTokenId = null
    ): array
    {
        // Load config
        $configManager = new ConfigManager();
        $SETTINGS = $configManager->getAllSettings();

        include_once API_ROOT_PATH . '/inc/jwt_utils.php';

		$payload = [
            // Standard claims (RFC 7519 / RFC 8725): issuer, audience, issued-at,
            // not-before and a unique token id. The jti and exp are computed by the
            // caller (issueJwtForUser) so they match the stored api_sessions row
            // (api_token_duration clamped to [1, 1440] minutes — 24h cap).
            'iss' => rtrim((string) ($SETTINGS['cpassman_url'] ?? ''), '/'),
            'aud' => TEAMPASS_API_JWT_AUDIENCE,
            'iat' => $issuedAt,
            'nbf' => $issuedAt,
            'jti' => $jti,
            'username' => $login,
            'id' => $id,
            'exp' => $expiresAt,
            'pf_enabled' => $pf_enabled,
            'folders_list' => $folders,
            'restricted_items_list' => $items,
            'key_tempo' => $keyTempo,
            'is_admin' => $admin,
            'is_manager' => $manager,
            'user_can_create_root_folder' => $can_create_root_folder,
            'user_can_manage_all_users' => $can_manage_all_users,
            'roles' => $roles,
            'allowed_folders' => $allowed_folders,
            'allowed_to_create' => $allowed_to_create,
            'allowed_to_read' => $allowed_to_read,
            'allowed_to_update' => $allowed_to_update,
            'allowed_to_delete' => $allowed_to_delete,
            'email' => $email,
            'api_token_duration' => $api_token_duration,
            'pwd_maximum_length' => $pwd_maximum_length,
            'maintenance_mode' => $maintenance_mode,
        ];

        if ($sourceTokenId !== null) {
            // A source-bound JWT must never fall back to a historical single-row session.
            $payload['source_token_id'] = $sourceTokenId;
        } elseif ($extensionTokenId !== null) {
            $payload['extension_token_id'] = $extensionTokenId;
        }

        include_once API_ROOT_PATH . '/inc/jwt_utils.php';
        return ['token' => JWT::encode($payload, getApiJwtSigningKey(), 'HS256')];
    }

    //end createUserJWT


    /**
     * Permit to build the list of folders the user can access.
     *
     * Parity with the web session build (identifyUserRights() in main.functions.php):
     *  - an administrator sees every shared folder (identAdmin()), plus their own
     *    personal tree, and is not subject to the per-user forbidden list;
     *  - roles of BOTH sources are merged (manual + AD/LDAP groups), like core.php does;
     *  - folders explicitly denied to the user (users_groups_forbidden) are subtracted
     *    last — a denial has absolute priority over any grant (identUserGetPFList()).
     *
     * Note: this list is a visibility list only. Whether a visible folder is writable is
     * resolved per folder by FolderAccessModel::getFolderAccessLevelForUser().
     *
     * @param array $userInfo Row exposing at least: id, groupes_visibles, fonction_id,
     *                        and optionally admin, roles_from_ad_groups, groupes_interdits
     * @return array{folders: array<int>}
     */
    public function buildUserFoldersList(array $userInfo): array
    {
        //Build tree
        $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

        $userId = (int) $userInfo['id'];
        $isAdmin = (int) ($userInfo['admin'] ?? 0) === 1;

        // Start by adding the manually added folders (direct per-user grants)
        $allowedFolders = array_map('intval', explode(";", (string) ($userInfo['groupes_visibles'] ?? '')));
        $allowedFoldersByRoles = [];
        $personalFolders = [];

        if ($isAdmin === true) {
            // Administrator: every shared folder is accessible (mirrors identAdmin())
            $rows = DB::query(
                'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = %i',
                0
            );
            foreach ($rows as $record) {
                array_push($allowedFolders, (int) $record['id']);
            }
        } else {
            // Merge roles from both sources — the web session does the same (core.php)
            $userFunctionId = array_filter(array_map(
                'intval',
                array_merge(
                    explode(";", (string) ($userInfo['fonction_id'] ?? '')),
                    explode(";", (string) ($userInfo['roles_from_ad_groups'] ?? ''))
                )
            ));

            // Get folders from the roles
            if (empty($userFunctionId) === false) {
                $rows = DB::query(
                    'SELECT DISTINCT folder_id
                    FROM ' . prefixTable('roles_values') . '
                    WHERE role_id IN %li  AND type IN ("W", "ND", "NE", "NDNE", "R")',
                    array_values($userFunctionId)
                );
                foreach ($rows as $record) {
                    array_push($allowedFoldersByRoles, (int) $record['folder_id']);
                }
                $allowedFoldersByRoles = array_unique($allowedFoldersByRoles);
            }
        }

        // Add all personal folders
        $rows = DB::queryFirstRow(
            'SELECT id
            FROM ' . prefixTable('nested_tree') . '
            WHERE title = %i AND personal_folder = 1',
            $userId
        );
        if (empty($rows['id']) === false) {
            array_push($personalFolders, (int) $rows['id']);
            // get all descendants
            $ids = $tree->getDescendants($rows['id'], false, false, true);
            foreach ($ids as $id) {
                array_push($personalFolders, (int) $id);
            }
        }

        $accessibleFolders = array_values(array_unique(
            array_filter(
                array_merge(
                    $allowedFolders,
                    $allowedFoldersByRoles,
                    $personalFolders
                )
            )
        ));

        // A folder explicitly denied to the user wins over every grant. Administrators
        // are exempt: identAdmin() resets user-no_access_folders to an empty list.
        if ($isAdmin === false) {
            $forbiddenFolders = array_filter(array_map(
                'intval',
                explode(";", (string) ($userInfo['groupes_interdits'] ?? ''))
            ));
            if (empty($forbiddenFolders) === false) {
                $accessibleFolders = array_values(array_diff($accessibleFolders, $forbiddenFolders));
            }
        }

        $folderAccessModel = new FolderAccessModel();

        // All accessible folders
        return [
            'folders' => $folderAccessModel->filterFoldersForUser($accessibleFolders, $userId),
        ];
    }
    //end buildUserFoldersList

    /**
     * Store the accessible folders list in cache_tree for API use.
     * Called at authentication time so the list is ready for subsequent API requests.
     *
     * @param int   $userId
     * @param array $folders Array of integer folder IDs
     * @param array{cache_id: int, started_at: int, invalidated_at: int, built_at: int} $build Cache identity captured before the rights read
     * @return void
     */
    private function storeFoldersCache(int $userId, array $folders, array $build): void
    {
        // Partial API writes share the web guard and never reset invalidated_at.
        cacheTreeUserHandler($userId, json_encode($folders), [], 'folders', '', $build);
    }
    //end storeFoldersCache
}
