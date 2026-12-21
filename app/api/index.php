<?php
/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This library is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * ---
 *
 * @project   Teampass
 * @version    API
 *
 * @file      index.php
 * ---
 *
 * @author    Nils Laumaillé (nils@teampass.net)
 *
 * @copyright 2009-2026 Teampass.net
 *
 * @license   https://spdx.org/licenses/GPL-3.0-only.html#licenseText GPL-3.0
 * ---
 *
 * @see       https://www.teampass.net
 */

require __DIR__ . "/inc/bootstrap.php";

if (!isset($SETTINGS) || is_array($SETTINGS) === false) {
    $configManager = new \TeampassClasses\ConfigManager\ConfigManager();
    $SETTINGS = $configManager->getAllSettings();
}

// CORS — behaviour depends on api_cors_origins setting:
//   empty (default) → allow all origins (Access-Control-Allow-Origin: *)
//   populated       → restrict to the listed origins only
$requestOrigin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$corsOriginsRaw = trim((string) ($SETTINGS['api_cors_origins'] ?? ''));

if ($corsOriginsRaw === '') {
    // No restriction configured — open to all origins (JWT is the auth layer)
    header('Access-Control-Allow-Origin: *');
} else {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $sameHostOrigin = $protocol . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

    $allowedOrigins = [$sameHostOrigin];
    foreach (explode(',', $corsOriginsRaw) as $corsOrigin) {
        $corsOrigin = trim($corsOrigin);
        if ($corsOrigin !== '') {
            $allowedOrigins[] = $corsOrigin;
        }
    }

    if ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $requestOrigin);
        header('Vary: Origin');
    } elseif ($requestOrigin === '') {
        header('Access-Control-Allow-Origin: ' . $sameHostOrigin);
    }
    // Origin not in whitelist → no header → browser blocks the request
}

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Methods: POST, GET, PUT, DELETE');
header('Access-Control-Max-Age: 3600');
header('Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, Idempotency-Key, X-TeamPass-Item-Lease, X-Attachment-Name, X-TeamPass-Recovery-Generation');
header('Access-Control-Expose-Headers: X-Api-Version, X-Total-Count, Location, Allow, Idempotency-Replayed, Retry-After, Content-Disposition, X-TeamPass-Recovery-Generation, X-TeamPass-Favorites-Tag');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Api-Version: ' . BaseController::API_VERSION);
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

// Handle CORS preflight — browsers send OPTIONS before PUT/DELETE cross-origin requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$apiLanguage = 'english';
$acceptLanguage = strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
if (preg_match('/(^|,)\s*fr([-_][a-z]{2})?(\s*;|,|$)/i', $acceptLanguage) === 1) {
    $apiLanguage = 'french';
}
$lang = new \TeampassClasses\Language\Language($apiLanguage);

// Enforce HTTPS when api_require_https is enabled (default on new installations).
// Credentials (/authorize*) and bearer tokens must never travel unencrypted.
// X-Forwarded-Proto is honoured for TLS-terminating reverse proxies.
if ((int) ($SETTINGS['api_require_https'] ?? 0) === 1) {
    $isRequestSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if ($isRequestSecure === false) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'HTTPS is required for API requests (api_require_https is enabled)'])
        );
        exit;
    }
}

// Network access was enforced by the shared runtime bootstrap, including OPTIONS.
$networkAccessContext = teampassGetClientIpForSecurity($SETTINGS);

// sanitize url segments
$base = new BaseController();
$uri = $base->getUriSegments();
if (!is_array($uri)) {
    $uri = [$uri];  // ensure $uril is table
}

// Cover attachment failures that occur before controller dispatch, including rate limiting.
if (($uri[0] ?? '') === 'item' && strcasecmp($uri[1] ?? '', 'attachment') === 0) {
    header('Cache-Control: no-store');
}

// Match the case-insensitive PHP action dispatch, including on error paths.
$isDiscovery = ($uri[0] ?? '') === 'misc' && strcasecmp($uri[1] ?? '', 'capabilities') === 0;
$isFavorites = ($uri[0] ?? '') === 'user' && strcasecmp($uri[1] ?? '', 'favorites') === 0;
$isSyncState = ($uri[0] ?? '') === 'sync' && strcasecmp($uri[1] ?? '', 'state') === 0;
$isChanges = ($uri[0] ?? '') === 'item' && strcasecmp($uri[1] ?? '', 'changes') === 0;
$isScopeSync = $isChanges && ($_GET['mode'] ?? null) === 'scope';
if ($isDiscovery || $isSyncState || $isChanges || $isFavorites) {
    header('Cache-Control: no-store');
}

// Prepare DB password
if (defined('DB_PASSWD_CLEAR') === false) {
    define('DB_PASSWD_CLEAR', cryption(DB_PASSWD, '', 'decrypt', $SETTINGS)['string']);
}

// Do initial checks
$apiStatus = json_decode(apiIsEnabled(), true);
$jwtStatus = json_decode(verifyAuth(), true);

// Machine-readable API contract (OpenAPI 3.1) — no JWT required, gated by the api setting
if (isset($uri[0]) && $uri[0] === 'openapi.json') {
    if ($apiStatus['error'] === false) {
        header('Content-Type: application/json; charset=UTF-8');
        readfile(API_ROOT_PATH . '/openapi.json');
    } else {
        errorHdl(
            $apiStatus['error_header'],
            json_encode(['error' => $apiStatus['error_message']])
        );
    }
    exit;
}

// Device pairing has its own short-lived proofs and never accepts a web cookie as authorization.
if (($uri[0] ?? '') === 'devicePairing') {
    header('Cache-Control: no-store');
    header_remove('Access-Control-Allow-Origin');
    // A proven invalidation check must still work when the administrator disables API access.
    if ($apiStatus['error'] !== false && ($uri[1] ?? '') !== 'credentialStatus') {
        errorHdl($apiStatus['error_header'], json_encode(['error' => $apiStatus['error_message']]));
    } elseif (count($uri) !== 2 || !in_array($uri[1], ['capabilities', 'claim', 'status', 'consume', 'credentialStatus'], true)) {
        errorHdl('HTTP/1.1 404 Not Found', json_encode(['error' => 'Unknown route']));
    } else {
        require_once API_ROOT_PATH . '/Controller/Api/DevicePairingController.php';
        $controller = new DevicePairingController();
        $method = $uri[1] . 'Action';
        $controller->{$method}();
    }
} elseif (isset($uri[0]) && ($uri[0] === 'authorize' || $uri[0] === 'authorizeToken')) {
    // Is API enabled in Teampass settings
    if ($apiStatus['error'] === false) {
        require API_ROOT_PATH . "/Controller/Api/AuthController.php";
        $objFeedController = new AuthController();
        $strMethodName = $uri[0] . 'Action';   // authorizeAction | authorizeTokenAction
        $objFeedController->{$strMethodName}();
    } else {
        // Error management
        errorHdl(
            $apiStatus['error_header'],
            json_encode(['error' => $apiStatus['error_message']])
        );
    }
} elseif ($jwtStatus['error'] === false) {
    // Payload comes from the signature-verified token (single decode in verifyAuth)
    $userData = ['data' => $jwtStatus['data'], 'error' => false];

    // Re-validate user status and CRUD rights on every request — JWT claims are a
    // snapshot at issuance: a user disabled or whose API rights were revoked must
    // lose access immediately, not at token expiry.
    $jwtUserId = (int) ($userData['data']['id'] ?? 0);
    $freshUser = $jwtUserId > 0 ? DB::queryFirstRow(
        'SELECT u.disabled, u.admin, u.gestionnaire, u.read_only,
            a.enabled AS api_enabled,
            a.allowed_to_create, a.allowed_to_read, a.allowed_to_update, a.allowed_to_delete
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('api') . ' AS a ON (a.user_id = u.id)
        WHERE u.id = %i AND u.deleted_at IS NULL',
        $jwtUserId
    ) : null;

    if ($freshUser === null
        || (int) $freshUser['disabled'] === 1
        || (int) $freshUser['api_enabled'] !== 1
    ) {
        errorHdl(
            'HTTP/1.1 401 Unauthorized',
            json_encode(['error' => 'Invalid or expired token'])
        );
        exit;
    }

    // Override the stale JWT claims with the fresh values
    $userData['data']['is_admin'] = (int) $freshUser['admin'];
    $userData['data']['is_manager'] = (int) $freshUser['gestionnaire'];
    $userData['data']['allowed_to_create'] = (int) $freshUser['allowed_to_create'];
    $userData['data']['allowed_to_read'] = (int) $freshUser['allowed_to_read'];
    $userData['data']['allowed_to_update'] = (int) $freshUser['allowed_to_update'];
    $userData['data']['allowed_to_delete'] = (int) $freshUser['allowed_to_delete'];
    // Not a JWT claim: read per request so a read-only restriction applies immediately.
    $userData['data']['is_read_only'] = (int) $freshUser['read_only'];

    // Rate limiting (sliding window, per user AND per IP) — applied to all
    // authenticated endpoints. 0 (default on upgraded instances) disables it.
    $rateLimitPerMinute = (int) ($SETTINGS['api_rate_limit_per_minute'] ?? 0);
    if ($rateLimitPerMinute > 0) {
        $rateLimitState = teampassApiRateLimitCheck(
            $jwtUserId,
            (string) ($networkAccessContext['detected_ip'] ?? ''),
            $rateLimitPerMinute
        );
        if ($rateLimitState['allowed'] === false) {
            header('Retry-After: ' . $rateLimitState['retry_after']);
            errorHdl(
                'HTTP/1.1 429 Too Many Requests',
                json_encode(['error' => 'Rate limit exceeded — retry in ' . $rateLimitState['retry_after'] . ' seconds'])
            );
            exit;
        }
    }

    // Per-token revocation: a token logged out via /auth/logout (or revoked from
    // the profile) is rejected on EVERY endpoint, not only key-needing ones.
    // Tokens issued before the api_sessions table existed have no row — they are
    // tolerated until expiry (legacy fallback, max 24h).
    $jwtJti = (string) ($userData['data']['jti'] ?? '');
    if ($jwtJti !== '') {
        $apiSession = DB::queryFirstRow(
            'SELECT revoked_at, expires_at FROM ' . prefixTable('api_sessions') . ' WHERE jti = %s AND user_id = %i',
            $jwtJti,
            $jwtUserId
        );
        if ($apiSession !== null
            && ($apiSession['revoked_at'] !== null || (int) $apiSession['expires_at'] < time())
        ) {
            errorHdl(
                'HTTP/1.1 401 Unauthorized',
                json_encode(['error' => 'Invalid or expired token'])
            );
            exit;
        }
    }

    if (isset($userData['data']['extension_token_id'])) {
        require_once __DIR__ . '/../sources/api_device_credentials.php';
        if (!isset($apiSession) || isset($userData['data']['source_token_id'])
            || !apiExtensionSessionSourceAllowed($jwtUserId, (int) $userData['data']['extension_token_id'])
        ) {
            errorHdl('HTTP/1.1 401 Unauthorized', json_encode(['error' => 'Invalid or expired token']));
            exit;
        }
    }

    if (isset($userData['data']['source_token_id'])) {
        require_once __DIR__ . '/../sources/api_device_credentials.php';
        $SETTINGS = apiDeviceCurrentSettings($SETTINGS);
        $sourceTokenId = (int) $userData['data']['source_token_id'];
        $linkedSession = apiDeviceSchemaReady($SETTINGS) ? DB::queryFirstRow(
            'SELECT source_token_id FROM ' . prefixTable('api_sessions') . ' WHERE jti = %s AND user_id = %i',
            $jwtJti, $jwtUserId
        ) : null;
        if (!apiDeviceIsHttps($_SERVER, $SETTINGS)
            || $linkedSession === null || (int) $linkedSession['source_token_id'] !== $sourceTokenId
            || apiDeviceSessionSourceAllowed($jwtUserId, $sourceTokenId, $SETTINGS) === false
        ) {
            errorHdl('HTTP/1.1 401 Unauthorized', json_encode(['error' => 'Invalid or expired token']));
            exit;
        }
    }

    // Discovery, scope and favorites reads use live grants. Keep signed limits separate from the cache.
    $userData['data']['folders_from_cache'] = empty($userData['data']['folders_list'])
        && empty($userData['data']['restricted_items_list']);
    if ($isDiscovery || $isSyncState || $isScopeSync || $isFavorites) {
        if (count($uri) !== 2) {
            errorHdl('HTTP/1.1 404 Not Found', json_encode(['error' => 'Unknown route']));
        } elseif ($apiStatus['error'] !== false || (int) ($SETTINGS['api'] ?? 0) !== 1) {
            errorHdl('HTTP/1.1 503 Service Unavailable', json_encode(['error' => 'API usage is not allowed']));
        } elseif (!isset($apiSession)) {
            errorHdl('HTTP/1.1 401 Unauthorized', json_encode(['error' => 'Invalid or expired token']));
        } elseif ($isScopeSync) {
            itemAction(array_slice($uri, 1), $userData['data'], $SETTINGS);
        } elseif ($isFavorites) {
            require_once API_ROOT_PATH . '/Controller/Api/UserController.php';
            (new UserController())->favoritesAction($userData['data']);
        } elseif ($isDiscovery) {
            require_once API_ROOT_PATH . '/Controller/Api/MiscController.php';
            (new MiscController())->capabilitiesAction($userData['data'], $SETTINGS);
        } else {
            require_once API_ROOT_PATH . '/Controller/Api/SyncController.php';
            (new SyncController())->stateAction($userData['data']);
        }
        exit;
    }

    // Pin the cache before any permission read or filtering that may write it.
    $folderCacheBuild = beginUserFolderCacheBuild((int) ($userData['data']['id'] ?? 0));
    // Populate folders_list from cache_tree (was removed from JWT to reduce token size).
    // On cache miss or invalidation, rebuild from DB and refresh the cache.
    if (empty($userData['data']['folders_list'])) {
        $userId = (int) ($userData['data']['id'] ?? 0);
        if ($userId > 0) {
            $cacheRow = DB::queryFirstRow(
                'SELECT folders, IFNULL(invalidated_at, 0) AS invalidated_at, timestamp
                FROM ' . prefixTable('cache_tree') . '
                WHERE user_id = %i ORDER BY increment_id LIMIT 1',
                $userId
            );

            $cacheValid = (
                $cacheRow !== null
                && !empty($cacheRow['folders'])
                && $cacheRow['folders'] !== '[]'
                && (int) $cacheRow['invalidated_at'] <= (int) $cacheRow['timestamp']
            );

            if ($cacheValid) {
                $folderIds = json_decode($cacheRow['folders'], true);
                if (is_array($folderIds) && count($folderIds) > 0) {
                    $userData['data']['folders_list'] = implode(',', array_map('intval', $folderIds));
                }
            } else {
                // Rebuild: recompute from DB and refresh cache_tree.folders
                // groupes_visibles was migrated from teampass_users to teampass_users_groups in v3.1.5
                // admin / roles_from_ad_groups / groupes_interdits are required so the rebuild
                // resolves exactly like the /authorize path (getUserCompleteData) and the web.
                $userRow = DB::queryFirstRow(
                    'SELECT u.id, u.admin,
                    GROUP_CONCAT(DISTINCT ug.group_id ORDER BY ug.group_id SEPARATOR ";") AS groupes_visibles,
                    GROUP_CONCAT(DISTINCT ugf.group_id ORDER BY ugf.group_id SEPARATOR ";") AS groupes_interdits,
                    GROUP_CONCAT(DISTINCT CASE WHEN ur.source = "manual" THEN ur.role_id END ORDER BY ur.role_id SEPARATOR ";") AS fonction_id,
                    GROUP_CONCAT(DISTINCT CASE WHEN ur.source IN ("ad", "oauth2") THEN ur.role_id END ORDER BY ur.role_id SEPARATOR ";") AS roles_from_ad_groups
                    FROM ' . prefixTable('users') . ' AS u
                    LEFT JOIN ' . prefixTable('users_groups') . ' AS ug ON (u.id = ug.user_id)
                    LEFT JOIN ' . prefixTable('users_groups_forbidden') . ' AS ugf ON (u.id = ugf.user_id)
                    LEFT JOIN ' . prefixTable('users_roles') . ' AS ur ON (u.id = ur.user_id)
                    WHERE u.id = %i
                    GROUP BY u.id, u.admin',
                    $userId
                );
                if ($userRow !== null) {
                    require_once API_ROOT_PATH . "/Model/AuthModel.php";
                    $authModel = new AuthModel();
                    $ret = $authModel->buildUserFoldersList($userRow);
                    $foldersJson = json_encode($ret['folders']);

                    cacheTreeUserHandler($userId, $foldersJson, $SETTINGS, 'folders', '', $folderCacheBuild);
                    if (!empty($ret['folders'])) {
                        $userData['data']['folders_list'] = implode(',', array_map('intval', $ret['folders']));
                    }
                }
            }
        }
    }

    $userId = (int) ($userData['data']['id'] ?? 0);
    if ($userId > 0) {
        $folderAccessModel = new FolderAccessModel();
        $currentFolders = $folderAccessModel->normalizeFolderIds($userData['data']['folders_list'] ?? '');
        $filteredFolders = $folderAccessModel->filterFoldersForUser($currentFolders, $userId);

        if ($filteredFolders !== $currentFolders) {
            cacheTreeUserHandler($userId, json_encode($filteredFolders), $SETTINGS, 'folders', '', $folderCacheBuild);
        }

        $userData['data']['folders_list'] = implode(',', $filteredFolders);
    }



    // Only the digest crosses the transport boundary. An explicit stale header must fail closed.
    $userData['data']['item_lease_hash'] = isset($_SERVER['HTTP_X_TEAMPASS_ITEM_LEASE'])
        ? hash('sha256', (string) $_SERVER['HTTP_X_TEAMPASS_ITEM_LEASE'])
        : null;

    // define the position of controller in $uri
    $controller = $uri[0] ?? '';
    $action = $uri[1] ?? '';

    if ($controller === '' || $action === '') {
        errorHdl(
            "HTTP/1.1 404 Not Found",
            json_encode(['error' => 'Unknown route'])
        );

    // action related to USER
    } elseif ($controller === 'user') {
        require API_ROOT_PATH . "/Controller/Api/UserController.php";
        $objFeedController = new UserController();
        $strMethodName = (string) $action . 'Action';
        $objFeedController->{$strMethodName}($userData['data']);

    // action related to ITEM
    } elseif ($controller === 'item') {
        // Manage requested action
        itemAction(
            array_slice($uri, 1),
            $userData['data'],
            $SETTINGS
        ); 

    // action related to FOLDER
    } elseif ($controller === 'folder') {
        // Manage requested action
        folderAction(
            array_slice($uri, 1),
            $userData['data']
        );

    // action related to WEBAUTHN (vault passkeys)
    } elseif ($controller === 'webauthn') {
        webauthnAction(
            array_slice($uri, 1),
            $userData['data']
        );

    // action related to SECURE SEND (one-time view links created by API clients)
    } elseif ($controller === 'secureSend') {
        secureSendAction(
            array_slice($uri, 1),
            $userData['data']
        );

    // action related to the OFFLINE VAULT of the browser extension (its policy)
    } elseif ($controller === 'offlineVault') {
        offlineVaultAction(
            array_slice($uri, 1),
            $userData['data']
        );

    // action related to MISC
    } elseif ($controller === 'misc') {
        require API_ROOT_PATH . "/Controller/Api/MiscController.php";
        $objFeedController = new MiscController();
        $strMethodName = (string) $action . 'Action';
        $objFeedController->{$strMethodName}();

    // action related to AUTH session lifecycle — only the logout action is routed
    // here (token issuance stays on the unauthenticated /authorize* routes above)
    } elseif ($controller === 'auth' && $action === 'logout') {
        require API_ROOT_PATH . "/Controller/Api/AuthController.php";
        $objFeedController = new AuthController();
        $objFeedController->logoutAction($userData['data']);
    } else {
        errorHdl(
            "HTTP/1.1 404 Not Found",
            json_encode(['error' => 'Unknown route'])
        );
    }
// manage error case
} else {
    if ($jwtStatus['error'] === true) {
        errorHdl(
            $jwtStatus['error_header'],
            json_encode(['error' => $jwtStatus['error_message']])
        );
    } else {
        errorHdl(
            "HTTP/1.1 404 Not Found",
            json_encode(['error' => 'Access denied'])
        );
    }
}
