<?php
declare(strict_types=1);

namespace TeampassWebSocket;

use TeampassClasses\ConfigManager\ConfigManager;

/**
 * Validates WebSocket connection authentication
 *
 * Supports two authentication methods:
 * - Session-based (for web browser clients)
 * - JWT-based (for API clients)
 */
class AuthValidator
{
    /**
     * Path to TeamPass root directory
     */
    private string $rootPath;

    /**
     * @param string $rootPath Path to TeamPass installation root
     */
    public function __construct(string $rootPath)
    {
        $this->rootPath = $rootPath;
    }

    /**
     * Load JWT key from TeamPass configuration
     */
    private function loadJwtKey(): ?string
    {
        $key = \DB::queryFirstField(
            'SELECT valeur FROM %l WHERE type = %s AND intitule = %s',
            \prefixTable('misc'),
            'admin',
            'api_jwt_secret'
        );
        return is_string($key) && strlen($key) >= 32 ? $key : null;
    }

    /**
     * Validate authentication from a PHP session ID
     *
     * Note: This requires the session to be accessible from the WebSocket process.
     * The session data is read directly from the session storage.
     *
     * @param string $sessionId PHP session ID from cookie
     * @return array|null User data if valid, null otherwise
     */
    public function validateFromSession(string $sessionId): ?array
    {
        // Validate session ID format (prevent path traversal)
        if (!preg_match('/^[a-zA-Z0-9,-]{22,256}$/', $sessionId)) {
            return null;
        }

        // Get session save path
        $sessionPath = session_save_path();
        if (empty($sessionPath)) {
            $sessionPath = sys_get_temp_dir();
        }

        $sessionFile = $sessionPath . '/sess_' . $sessionId;

        if (!file_exists($sessionFile)) {
            return null;
        }

        // Read and parse session data
        $sessionData = file_get_contents($sessionFile);
        if ($sessionData === false) {
            return null;
        }

        $userData = $this->parseSessionData($sessionData);

        if ($userData === null) {
            return null;
        }

        // Verify session is not expired
        if (isset($userData['user-session_duration'])) {
            if (time() > (int) $userData['user-session_duration']) {
                return null;
            }
        }

        $userId = (int) ($userData['user-id'] ?? 0);
        $key = $userData['key'] ?? null;
        $user = $userId > 0 ? \webSocketActiveHttpUser($userId) : null;
        if ($user === null || !is_string($key) || \tpWebSessionKeyMatches($userId, $key, $user) === false) {
            return null;
        }
        // A shared account: the socket stands on the session of this person, not on the account
        $user = \webSocketHttpSession($userId, (int) $user['allow_concurrent_sessions'] === 1 ? \tpWebSessionIdOfKey($userId, $key) : null);
        if ($user === null) {
            return null;
        }

        $formatted = $this->formatUserData($userData);
        if ($formatted !== null) {
            // The marker of the account, as every recheck compares it: the key of the session
            // for one person, the epoch of the account when several people share it. The
            // session itself is then rechecked through web_session_id.
            $formatted['session_fingerprint'] = hash('sha256', (string) $user['key_tempo']);
            $formatted['is_admin'] = (int) $user['admin'] === 1;
            $formatted['web_session_id'] = $user['web_session_id'];
            $formatted['shared_account'] = $user['web_session_id'] !== null;
        }
        return $formatted;
    }

    /**
     * Parse PHP session data string
     *
     * @param string $sessionData Raw session data
     * @return array|null Parsed session data
     */
    private function parseSessionData(string $sessionData): ?array
    {
        // TeamPass uses encrypted sessions, try to decode
        // First, try standard PHP session format
        $result = [];

        // Handle Symfony session format (serialized)
        if (strpos($sessionData, '_sf2_attributes') !== false) {
            // Symfony session format
            $offset = 0;
            while ($offset < strlen($sessionData)) {
                if (!strstr(substr($sessionData, $offset), '|')) {
                    break;
                }
                $pos = strpos($sessionData, '|', $offset);
                $name = substr($sessionData, $offset, $pos - $offset);
                $offset = $pos + 1;
                $data = @unserialize(substr($sessionData, $offset), ['allowed_classes' => false]);
                if ($data !== false) {
                    $result[$name] = $data;
                }
                $offset += strlen(serialize($data));
            }

            // Extract from Symfony structure
            if (isset($result['_sf2_attributes'])) {
                return $result['_sf2_attributes'];
            }
        }

        // session_decode() requires an active session; in the WebSocket daemon
        // no session_start() is ever called, so skip this path entirely.
        // TeamPass sessions are also encrypted at rest, making decode useless anyway.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }

        // Try standard PHP session decode
        $oldSession = $_SESSION ?? [];
        session_decode($sessionData);
        $result = $_SESSION;
        $_SESSION = $oldSession;

        return !empty($result) ? $result : null;
    }

    /**
     * Validate authentication from a WebSocket token
     *
     * This is the primary authentication method for web clients.
     * The token is generated by PHP when the page loads and stored in the database.
     *
     * @param string $token WebSocket authentication token
     * @return array|null User data if valid, null otherwise
     */
    public function validateFromToken(string $token): ?array
    {
        $tokenData = \resolveWebSocketSessionToken($token);
        if (!$tokenData) {
            return null;
        }
        $userId = (int) $tokenData['id'];

        // The reconnect credential never outlives the HTTP login that issued it.
        $reconnectToken = \issueWebSocketSessionToken($tokenData, (int) $tokenData['session_end'] - time());

        $userLogin = (string) $tokenData['login'];

        return [
            'user_id' => $userId,
            'user_login' => $userLogin,
            'user_display_name' => $this->buildUserDisplayName(
                (string) ($tokenData['name'] ?? ''),
                (string) ($tokenData['lastname'] ?? ''),
                $userLogin
            ),
            'is_admin' => (int) $tokenData['admin'] === 1,
            'auth_method' => 'ws_token',
            'web_session_id' => $tokenData['web_session_id'],
            'shared_account' => $tokenData['web_session_id'] !== null,
            'session_fingerprint' => hash('sha256', (string) $tokenData['key_tempo']),
            'reconnect_token' => $reconnectToken,
            'reconnect_session_end' => (int) $tokenData['session_end'],
            // Reflect the user's actual API permissions instead of granting full CRUD blindly
            'permissions' => [
                'read'   => (int) ($tokenData['api_allowed_to_read']   ?? 1) === 1,
                'create' => (int) ($tokenData['api_allowed_to_create'] ?? 0) === 1,
                'update' => (int) ($tokenData['api_allowed_to_update'] ?? 0) === 1,
                'delete' => (int) ($tokenData['api_allowed_to_delete'] ?? 0) === 1,
            ],
        ];
    }

    /**
     * Validate authentication from a JWT token
     *
     * @param string $token JWT token
     * @return array|null User data if valid, null otherwise
     */
    public function validateFromJwt(string $token): ?array
    {
        if (substr_count($token, '.') !== 2) {
            return null;
        }
        $key = $this->loadJwtKey();
        if ($key === null) {
            return null;
        }

        require_once $this->rootPath . '/app/api/inc/jwt_utils.php';
        $decoded = \validate_and_get_jwt_payload($token, $key);
        $userId = (int) ($decoded['id'] ?? $decoded['sub'] ?? 0);
        $sessionKey = $decoded['key_tempo'] ?? null;
        if ($userId <= 0 || !is_string($sessionKey) || $sessionKey === '') {
            return null;
        }

        $user = $this->loadApiUser($userId);
        if ($user === null) {
            return null;
        }

        $userLogin = (string) $user['login'];
        $data = [
            'user_id' => $userId,
            'user_login' => $userLogin,
            'user_display_name' => $this->buildUserDisplayName((string) $user['name'], (string) $user['lastname'], $userLogin),
            'is_admin' => (int) $user['admin'] === 1,
            'auth_method' => 'jwt',
            'session_fingerprint' => hash('sha256', $sessionKey),
            'jwt_signing_fingerprint' => hash('sha256', $key),
            'jwt_expires_at' => (int) $decoded['exp'],
            'jwt_id' => (string) ($decoded['jti'] ?? ''),
            'source_token_id' => isset($decoded['source_token_id']) ? (int) $decoded['source_token_id'] : null,
            'extension_token_id' => isset($decoded['extension_token_id']) ? (int) $decoded['extension_token_id'] : null,
            'permissions' => [
                'read' => (int) $user['allowed_to_read'] === 1,
                'create' => (int) $user['allowed_to_create'] === 1,
                'update' => (int) $user['allowed_to_update'] === 1,
                'delete' => (int) $user['allowed_to_delete'] === 1,
            ],
        ];

        return $this->isApiSessionActive($data, (string) $user['session_key']) ? $data : null;
    }

    /**
     * Recheck a registered socket against its current HTTP or API session.
     * Database errors propagate so a temporary failure cannot be treated as revocation.
     */
    public function isConnectionAuthorized(array $data, ?array &$httpUser = null): bool
    {
        $userId = (int) ($data['user_id'] ?? 0);
        $fingerprint = $data['session_fingerprint'] ?? '';
        if ($userId <= 0 || !is_string($fingerprint) || $fingerprint === '') {
            return false;
        }
        if (($data['auth_method'] ?? null) === 'jwt') {
            $key = $this->loadJwtKey();
            if ($key === null || !hash_equals(hash('sha256', $key), (string) $data['jwt_signing_fingerprint'])) {
                return false;
            }
            $user = $this->loadApiUser($userId);
            return $user !== null && $this->isApiSessionActive($data, (string) $user['session_key']);
        }
        // For a shared account, the session of this socket only: closing it closes the socket
        $webSessionId = $data['web_session_id'] ?? null;
        $httpUser = \webSocketHttpSession($userId, is_int($webSessionId) ? $webSessionId : null);
        return $httpUser !== null && hash_equals(hash('sha256', (string) $httpUser['key_tempo']), $fingerprint);
    }

    /** Load live status and API permissions, without reading any encryption keys. */
    private function loadApiUser(int $userId): ?array
    {
        return \DB::queryFirstRow(
            'SELECT u.login, u.name, u.lastname, u.admin, u.read_only, a.session_key,
                a.allowed_to_create, a.allowed_to_read, a.allowed_to_update, a.allowed_to_delete
             FROM %l AS u JOIN %l AS a ON a.user_id = u.id
             WHERE u.id = %i AND u.disabled = 0 AND u.deleted_at IS NULL AND a.enabled = 1',
            \prefixTable('users'),
            \prefixTable('api'),
            $userId
        );
    }

    /** Match the presentation to its API login without decrypting an API private key. */
    private function isApiSessionActive(array $data, string $legacyKey): bool
    {
        if ((int) $data['jwt_expires_at'] <= time()) {
            return false;
        }

        if ($data['jwt_id'] !== '') {
            $session = \DB::queryFirstRow(
                'SELECT revoked_at, expires_at, key_tempo FROM %l WHERE jti = %s AND user_id = %i',
                \prefixTable('api_sessions'),
                $data['jwt_id'],
                (int) $data['user_id']
            );
            if ($session !== null) {
                if ($session['revoked_at'] !== null || (int) $session['expires_at'] <= time() ||
                    !hash_equals(hash('sha256', (string) $session['key_tempo']), $data['session_fingerprint'])) {
                    return false;
                }
                if (isset($data['extension_token_id'])) {
                    require_once $this->rootPath . '/app/sources/api_device_credentials.php';
                    return $data['source_token_id'] === null
                        && \apiExtensionSessionSourceAllowed((int) $data['user_id'], $data['extension_token_id']);
                }
                if ($data['source_token_id'] !== null) {
                    require_once $this->rootPath . '/app/sources/api_device_credentials.php';
                    $settings = \apiDeviceCurrentSettings((new ConfigManager())->getAllSettings());
                    if (!\apiDeviceSchemaReady($settings)) {
                        return false;
                    }
                    $sourceToken = \DB::queryFirstField(
                        'SELECT source_token_id FROM %l WHERE jti = %s AND user_id = %i',
                        \prefixTable('api_sessions'),
                        $data['jwt_id'],
                        (int) $data['user_id']
                    );
                    return (int) $sourceToken === $data['source_token_id']
                        && \apiDeviceSessionSourceAllowed((int) $data['user_id'], $data['source_token_id'], $settings);
                }
                return true;
            }
        }

        return $data['source_token_id'] === null && !isset($data['extension_token_id']) && $legacyKey !== ''
            && hash_equals(hash('sha256', $legacyKey), $data['session_fingerprint']);
    }

    /**
     * Format user data from session into standard structure
     *
     * @param array $sessionData Raw session data
     * @return array|null Formatted user data
     */
    private function formatUserData(array $sessionData): ?array
    {
        if (!isset($sessionData['user-id'])) {
            return null;
        }

        $userLogin = (string) ($sessionData['user-login'] ?? 'unknown');

        return [
            'user_id' => (int) $sessionData['user-id'],
            'user_login' => $userLogin,
            'user_display_name' => $this->buildUserDisplayName(
                (string) ($sessionData['user-name'] ?? ''),
                (string) ($sessionData['user-lastname'] ?? ''),
                $userLogin
            ),
            'is_admin' => ($sessionData['user-admin'] ?? '0') === '1',
            'auth_method' => 'session',
            'permissions' => [
                'read' => true,
                'create' => true,
                'update' => true,
                'delete' => true,
            ],
        ];
    }

    /**
     * Build a friendly user display name, falling back to the TeamPass login.
     */
    private function buildUserDisplayName(string $name, string $lastname, string $fallbackLogin): string
    {
        $displayName = trim(trim($name) . ' ' . trim($lastname));
        $displayName = preg_replace('/\s+/', ' ', $displayName) ?? '';

        return $displayName !== '' ? $displayName : $fallbackLogin;
    }

    /**
     * Validate user has access to a specific folder
     *
     * @param array $userData User data from authentication
     * @param int $folderId Folder ID to check
     * @return bool True if user has access
     */
    public function canAccessFolder(array $userData, int $folderId): bool
    {
        return in_array($folderId, $this->accessibleFolderIds($userData), true);
    }

    /** Resolve live folder grants and denials using the existing HTTP item scope. */
    public function accessibleFolderIds(array $userData): array
    {
        if (!$this->canReadCollaboration($userData)) {
            return [];
        }
        $userId = (int) $userData['user_id'];
        $personalFoldersEnabled = \DB::queryFirstField(
            'SELECT valeur FROM %l WHERE intitule = %s',
            \prefixTable('misc'),
            'enable_pf_feature'
        );
        return \securityPostureAuthorizedFolderIds($userId, ['enable_pf_feature' => $personalFoldersEnabled]);
    }

    /** Filter item IDs against the same user and role restrictions used by the item APIs. */
    public function accessibleItemIds(array $userData, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $userId = (int) ($userData['user_id'] ?? 0);
        if ($userId <= 0) {
            return [];
        }
        $predicate = \itemRestrictionSqlPredicate(
            $userId,
            \securityPostureUserRoleIds($userId, true),
            'i',
            \prefixTable('restriction_to_roles')
        );
        return array_map('intval', \DB::queryFirstColumn(
            'SELECT i.id FROM %l AS i WHERE i.id IN %li AND ' . $predicate,
            \prefixTable('items'),
            $itemIds
        ));
    }

    /** Apply live item, folder and account edit rules to the legacy lock action. */
    public function canRenewItemLock(array $userData, int $itemId): bool
    {
        if ($itemId <= 0 || !$this->canWriteCollaboration($userData)) {
            return false;
        }
        $folder = \DB::queryFirstField('SELECT id_tree FROM %l WHERE id = %i', \prefixTable('items'), $itemId);
        if ($folder === null || !$this->canAccessFolder($userData, (int) $folder)) {
            return false;
        }
        $settings = (new ConfigManager())->getAllSettings();
        return in_array((int) $folder, \securityPostureEditableFolderIds((int) $userData['user_id'], $settings), true)
            && $this->accessibleItemIds($userData, [$itemId]) !== [];
    }

    /** Apply the article editor's owner and shared-edit rules to the legacy lock action. */
    public function canRenewKbLock(array $userData, int $kbId): bool
    {
        if ($kbId <= 0 || !$this->canAccessKnowledgeBase($userData) || !$this->canWriteCollaboration($userData)) {
            return false;
        }
        $row = \DB::queryFirstRow(
            'SELECT author_id, anyone_can_modify FROM %l WHERE id = %i AND deleted_at IS NULL',
            \prefixTable('kb'),
            $kbId
        );
        return $row !== null && ((int) $row['author_id'] === (int) $userData['user_id'] || (int) $row['anyone_can_modify'] === 1);
    }

    private function canWriteCollaboration(array $userData): bool
    {
        $userId = (int) ($userData['user_id'] ?? 0);
        if (($userData['auth_method'] ?? null) === 'jwt') {
            $user = $this->loadApiUser($userId);
            if ($user === null || (int) $user['allowed_to_update'] !== 1) {
                return false;
            }
        } else {
            $user = \webSocketActiveHttpUser($userId);
        }
        return $user !== null && (int) $user['admin'] === 0 && (int) $user['read_only'] === 0;
    }

    /** Restrict daemon statistics to a currently active administrator. */
    public function canAccessStatistics(array $userData): bool
    {
        $userId = (int) ($userData['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $user = ($userData['auth_method'] ?? null) === 'jwt'
            ? $this->loadApiUser($userId)
            : \webSocketActiveHttpUser($userId);
        return $user !== null && (int) $user['admin'] === 1;
    }

    /** A bookmark invalidation needs current read eligibility even without an item or folder ID. */
    public function canReceiveFavorites(array $userData): bool
    {
        if (!$this->canReadCollaboration($userData)) {
            return false;
        }
        $settings = array_column(\DB::query(
            'SELECT intitule, valeur FROM %b WHERE type = %s AND intitule IN %ls',
            \prefixTable('misc'), 'admin', ['enable_favourites', 'api']
        ), 'valeur', 'intitule');
        if ((int) ($settings['enable_favourites'] ?? 0) !== 1) {
            return false;
        }
        if (($userData['auth_method'] ?? null) !== 'jwt') {
            return true;
        }
        // Exclude the legacy single-session fallback accepted by other channels.
        return (int) ($settings['api'] ?? 0) === 1 && !empty($userData['jwt_id'])
            && $this->isApiSessionActive($userData, '');
    }

    /** Consult the current account and API read status before exposing collaboration data. */
    private function canReadCollaboration(array $userData): bool
    {
        $userId = (int) ($userData['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        if (($userData['auth_method'] ?? null) === 'jwt') {
            $user = $this->loadApiUser($userId);
            return $user !== null && (int) $user['admin'] === 0 && (int) $user['allowed_to_read'] === 1;
        }
        $user = \webSocketActiveHttpUser($userId);
        return $user !== null && (int) $user['admin'] === 0;
    }

    /**
     * Validate user has access to the knowledge base channel.
     */
    public function canAccessKnowledgeBase(array $userData): bool
    {
        if (!$this->canReadCollaboration($userData)) {
            return false;
        }
        return (int) \DB::queryFirstField(
            'SELECT valeur FROM %l WHERE intitule = %s',
            \prefixTable('misc'),
            'enable_kb'
        ) === 1;
    }

    /**
     * Check if JWT authentication is available
     */
    public function isJwtAvailable(): bool
    {
        return $this->loadJwtKey() !== null;
    }
}
