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
 * @file      bootstrap.php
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

use TeampassClasses\ConfigManager\ConfigManager;

define('API_ROOT_PATH', __DIR__ . '/..');

// Application root paths — API entry point is public/api/index.php; bootstrap is in app/api/inc/
if (!defined('TEAMPASS_ROOT')) {
    define('TEAMPASS_ROOT', dirname(__DIR__, 3)); // app/api/inc/ → app/api/ → app/ → TeamPass/
}
if (!defined('TEAMPASS_APP')) {
    define('TEAMPASS_APP', TEAMPASS_ROOT . '/app');
}
if (!defined('TEAMPASS_STORAGE')) {
    define('TEAMPASS_STORAGE', TEAMPASS_ROOT . '/storage');
}

// include main configuration file
require TEAMPASS_APP . '/sources/main.functions.php';

// include the base controller file
require API_ROOT_PATH . "/Controller/Api/BaseController.php";

// include the use model file
require API_ROOT_PATH . "/Model/UserModel.php";
require API_ROOT_PATH . "/Model/ApiIdempotencyModel.php";
require API_ROOT_PATH . "/Model/ItemModel.php";
require API_ROOT_PATH . "/Model/FolderModel.php";
require API_ROOT_PATH . "/Model/FolderAccessModel.php";

/**
 * Launch expected action for ITEM
 *
 * @param array $actions
 * @param array $userData
 * @param array $settings Current request configuration
 * @return void
 */
function itemAction(array $actions, array $userData, array $settings): void
{
    $isAttachmentAction = in_array($actions[0], ['attachments', 'attachment'], true);
    if (($isAttachmentAction || in_array($actions[0], ['summaries', 'lease'], true)) && count($actions) !== 1) {
        errorHdl('HTTP/1.1 404 Not Found', json_encode(['error' => 'Unknown route']));
        return;
    }

    // Administrators manage the vault but never access item content, as on the web: their
    // folder list is a visibility list, and holding a sharekey is not an authorization.
    if ((int) ($userData['is_admin'] ?? 0) === 1) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'Access denied: administrators have no access to items'])
        );
        return;
    }

    // Attachment methods check API read for GET and update for both POST and DELETE.
    $permission = $actions[0] === 'lease' ? 'update' : $actions[0];
    if (!$isAttachmentAction && checkUSerCRUDRights($userData, $permission) === false) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'Access denied: insufficient permissions for this action'])
        );
        return;
    }
    // Perform the action
    require API_ROOT_PATH . "/Controller/Api/ItemController.php";
    $includeFavorite = false;
    if (in_array($actions[0], ['summaries', 'get', 'inFolders', 'findByUrl'], true)) {
        require_once API_ROOT_PATH . '/Model/UserFavoritesModel.php';
        try {
            $includeFavorite = UserFavoritesModel::requested((string) ($_SERVER['QUERY_STRING'] ?? ''));
            if ($includeFavorite) {
                header('Cache-Control: no-store');
                $settings = UserFavoritesModel::authorize($userData) + $settings;
            }
        } catch (AccessScopeRefusal $e) {
            errorHdl('HTTP/1.1 ' . $e->getCode() . ' ' . BaseController::HTTP_REASONS[$e->getCode()],
                json_encode(['error' => $e->getMessage()]));
            return;
        } catch (Throwable $e) {
            error_log('[API] Favorite authorization failed (' . get_class($e) . ')');
            errorHdl('HTTP/1.1 500 Internal Server Error', json_encode(['error' => 'An internal error occurred.']));
            return;
        }
    }
    $objFeedController = new ItemController($settings, $includeFavorite);
    $strMethodName = $actions[0] . 'Action';
    $objFeedController->{$strMethodName}($userData);
}

/**
 * Launch expected action for FOLDER
 *
 * @param array $actions
 * @param array $userData
 * @return void
 */
function folderAction(array $actions, array $userData): void
{
    // Check if user has rights to perform the action
    if (checkUSerCRUDRights($userData, $actions[0]) === false) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'Access denied: insufficient permissions for this action'])
        );
        return;
    }
    // Perform the action
    require API_ROOT_PATH . "/Controller/Api/FolderController.php";
    $objFeedController = new FolderController();
    $strMethodName = $actions[0] . 'Action';
    $objFeedController->{$strMethodName}($userData);
}

/**
 * Launch expected action for WEBAUTHN (vault passkeys driven by the browser extension)
 *
 * @param array $actions
 * @param array $userData
 * @return void
 */
function webauthnAction(array $actions, array $userData): void
{
    $configManager = new ConfigManager();
    $SETTINGS = $configManager->getAllSettings();
    if ((int) ($SETTINGS['webauthn_provider_enabled'] ?? 0) !== 1) {
        errorHdl(
            'HTTP/1.1 503 Service Unavailable',
            json_encode(['error' => 'Passkey support is disabled'])
        );
        return;
    }

    if (checkWebauthnCRUDRights($userData, $actions[0]) === false) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'Access denied: insufficient permissions for this action'])
        );
        return;
    }

    require API_ROOT_PATH . "/Controller/Api/WebauthnController.php";
    $objFeedController = new WebauthnController();
    $strMethodName = $actions[0] . 'Action';
    $objFeedController->{$strMethodName}($userData);
}

/**
 * Map a passkey action to the API right it needs.
 *
 * Adding or deleting a passkey modifies the item it is attached to, so both need the update
 * right; listing and signing only use it, like reading a password.
 *
 * @param array  $userData
 * @param string $actionToPerform
 * @return bool
 */
function checkWebauthnCRUDRights(array $userData, string $actionToPerform): bool
{
    if (in_array($actionToPerform, ['list', 'assert'], true) === true) {
        return (int) $userData['allowed_to_read'] === 1;
    }
    if (in_array($actionToPerform, ['create', 'delete'], true) === true) {
        return (int) $userData['allowed_to_update'] === 1;
    }

    return false;
}

/**
 * Launch expected action for SECURE SEND.
 *
 * The feature gate lives in the controller so that the policy can answer enabled:false.
 *
 * @param array $actions
 * @param array $userData
 * @return void
 */
function secureSendAction(array $actions, array $userData): void
{
    if (checkSecureSendCRUDRights($userData, (string) ($actions[0] ?? '')) === false) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'Access denied: insufficient permissions for this action'])
        );
        return;
    }

    require API_ROOT_PATH . "/Controller/Api/SecureSendController.php";
    $objFeedController = new SecureSendController();
    $strMethodName = $actions[0] . 'Action';
    $objFeedController->{$strMethodName}($userData);
}

/**
 * Map a Secure Send action to the API right it needs.
 *
 * A link discloses what item/get already returns to the same caller, hence the read right.
 * Listing and revoking the caller's own links only show or narrow that exposure: whoever may
 * create a link may list and revoke it.
 *
 * @param array  $userData
 * @param string $actionToPerform
 * @return bool
 */
function checkSecureSendCRUDRights(array $userData, string $actionToPerform): bool
{
    if (in_array($actionToPerform, ['policy', 'create', 'list', 'revoke'], true) === true) {
        return (int) ($userData['allowed_to_read'] ?? 0) === 1;
    }

    return false;
}

/**
 * Launch the offline vault action (the extension's local copy policy).
 *
 * The feature gate lives in the controller so that the policy can answer allowed:false —
 * which is what makes the extension erase its copy.
 *
 * @param array $actions
 * @param array $userData
 * @return void
 */
function offlineVaultAction(array $actions, array $userData): void
{
    if (checkOfflineVaultRights($userData, (string) ($actions[0] ?? '')) === false) {
        errorHdl(
            'HTTP/1.1 403 Forbidden',
            json_encode(['error' => 'Access denied: insufficient permissions for this action'])
        );
        return;
    }

    require API_ROOT_PATH . "/Controller/Api/OfflineVaultController.php";
    $objFeedController = new OfflineVaultController();
    $strMethodName = $actions[0] . 'Action';
    $objFeedController->{$strMethodName}($userData);
}

/**
 * Map an offline vault action to the API right it needs.
 *
 * The copy is read through item/inFolders and item/changes, which need the read right; a
 * policy for a caller who cannot read anything would describe nothing.
 *
 * @param array  $userData
 * @param string $actionToPerform
 * @return bool
 */
function checkOfflineVaultRights(array $userData, string $actionToPerform): bool
{
    if ($actionToPerform === 'policy') {
        return (int) ($userData['allowed_to_read'] ?? 0) === 1;
    }

    return false;
}

function checkUSerCRUDRights($userData, $actionToPerform): bool
{
    if ($actionToPerform === 'create' && $userData['allowed_to_create'] === 1) {
        return true;
    } elseif (in_array($actionToPerform, ['read', 'get', 'inFolders', 'summaries', 'findByUrl', 'getOtp', 'allTags', 'changes', 'listFolders', 'writableFolders']) === true && $userData['allowed_to_read'] === 1) {
        return true;
    } elseif ($actionToPerform === 'update' && $userData['allowed_to_update'] === 1) {
        return true;
    } elseif ($actionToPerform === 'delete' && $userData['allowed_to_delete'] === 1) {
        return true;
    } else {
        return false;
    }
}

/**
 * Check if API usage is allowed in Teampass settings
 *
 * @return string
 */
function apiIsEnabled(): string
{
    // Load config
    $configManager = new ConfigManager();
    $SETTINGS = $configManager->getAllSettings();

    if (isset($SETTINGS) === true && isset($SETTINGS['api']) === true && (int) $SETTINGS['api'] === 1) {
        return json_encode(
            [
                'error' => false,
                'error_message' => '',
                'error_header' => '',
            ]
        );
    } else {
        return json_encode(
            [
                'error' => true,
                'error_message' => 'API usage is not allowed',
                'error_header' => 'HTTP/1.1 503 Service Unavailable',
            ]
        );
    }
}


/**
 * Check if connection is authorized.
 *
 * Single verified decode: on success the signature-checked JWT payload is
 * returned in 'data' — callers must use it instead of re-parsing the token.
 *
 * @return string
 */
function verifyAuth(): string
{
    include_once API_ROOT_PATH . '/inc/jwt_utils.php';
    $bearer_token = get_bearer_token();

    if (empty($bearer_token) === true) {
        return json_encode([
            'error' => true,
            'error_message' => 'Missing Authorization header',
            'error_header' => 'HTTP/1.1 401 Unauthorized',
        ]);
    }

    $payload = validate_and_get_jwt_payload($bearer_token);
    if ($payload === null) {
        return json_encode([
            'error' => true,
            'error_message' => 'Invalid or expired token',
            'error_header' => 'HTTP/1.1 401 Unauthorized',
        ]);
    }

    return json_encode([
        'data' => $payload,
        'error' => false,
        'error_message' => '',
        'error_header' => '',
    ]);
}


/**
 * Sliding-window rate limit check (per user id AND per client IP).
 *
 * Uses the api_rate_limit table with the classic two-bucket sliding-window
 * counter: rate = previous-minute hits weighted by the remaining overlap +
 * current-minute hits. Counters are upserted atomically; buckets older than
 * 3 minutes are dropped opportunistically.
 *
 * @param int    $userId         Authenticated user id (0 to skip the user scope)
 * @param string $clientIp       Trusted client IP ('' to skip the IP scope)
 * @param int    $limitPerMinute Allowed requests per minute (<= 0 disables the check)
 * @return array{allowed: bool, retry_after: int}
 */
function teampassApiRateLimitCheck(int $userId, string $clientIp, int $limitPerMinute): array
{
    if ($limitPerMinute <= 0) {
        return ['allowed' => true, 'retry_after' => 0];
    }

    $now = time();
    $windowStart = $now - ($now % 60);
    $elapsed = $now - $windowStart;

    $scopes = [];
    if ($userId > 0) {
        $scopes[] = 'u:' . $userId;
    }
    if ($clientIp !== '') {
        $scopes[] = 'ip:' . $clientIp;
    }

    $allowed = true;
    foreach ($scopes as $scopeKey) {
        DB::query(
            'INSERT INTO ' . prefixTable('api_rate_limit') . ' (scope_key, window_start, hits)
            VALUES (%s, %i, 1)
            ON DUPLICATE KEY UPDATE hits = hits + 1',
            $scopeKey,
            $windowStart
        );

        $buckets = DB::query(
            'SELECT window_start, hits FROM ' . prefixTable('api_rate_limit') . '
            WHERE scope_key = %s AND window_start >= %i',
            $scopeKey,
            $windowStart - 60
        );

        $currentHits = $previousHits = 0;
        foreach ($buckets as $bucket) {
            if ((int) $bucket['window_start'] === $windowStart) {
                $currentHits = (int) $bucket['hits'];
            } else {
                $previousHits = (int) $bucket['hits'];
            }
        }

        $effectiveRate = $previousHits * ((60 - $elapsed) / 60) + $currentHits;
        if ($effectiveRate > $limitPerMinute) {
            $allowed = false;
        }
    }

    // Opportunistic cleanup of stale buckets (~2% of requests)
    if (random_int(1, 50) === 1) {
        DB::delete(prefixTable('api_rate_limit'), 'window_start < %i', $windowStart - 180);
    }

    return [
        'allowed' => $allowed,
        'retry_after' => $allowed ? 0 : (60 - $elapsed),
    ];
}

/**
 * Send error output as RFC 9457 application/problem+json.
 *
 * Accepts the legacy (status line, json body) pair used across the router and
 * rebuilds a problem document; the legacy 'error' member is kept alongside
 * 'title'/'detail' for backward compatibility.
 *
 * @param string $errorHeader Legacy status line, e.g. 'HTTP/1.1 403 Forbidden'
 * @param string $errorValues Legacy JSON body, e.g. '{"error":"..."}'
 * @return void
 */
function errorHdl(string $errorHeader, string $errorValues)
{
    header_remove('Set-Cookie');

    $status = preg_match('/\b([1-5]\d{2})\b/', $errorHeader, $matches) === 1
        ? (int) $matches[1]
        : 500;
    $title = BaseController::HTTP_REASONS[$status] ?? 'Error';

    $decoded = json_decode($errorValues, true);
    $detail = is_array($decoded) && isset($decoded['error'])
        ? (string) $decoded['error']
        : $errorValues;

    header('HTTP/1.1 ' . $status . ' ' . $title);
    header('Content-Type: application/problem+json; charset=UTF-8');

    echo json_encode([
        'type' => 'about:blank',
        'title' => $title,
        'status' => $status,
        'detail' => $detail,
        'error' => $detail,
    ]);
}
