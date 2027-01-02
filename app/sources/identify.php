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
 * @file      identify.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use voku\helper\AntiXSS;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\PasswordManager\PasswordManager;
use Duo\DuoUniversal\Client;
use Duo\DuoUniversal\DuoException;
use RobThree\Auth\TwoFactorAuth;
use TeampassClasses\OAuth2Controller\OAuth2Controller;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/api_access_logic.php';
require_once __DIR__ . '/http_request_login_logic.php';
require_once __DIR__ . '/webauthn_login.functions.php';
require_once __DIR__ . '/oauth2_identity_logic.php';
require_once __DIR__ . '/oauth2_self_register_logic.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
error_reporting(E_ERROR);

// --------------------------------- //

// Prepare POST variables
$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_login = filter_input(INPUT_POST, 'login', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
// Read raw, like an encrypted payload: each field is sanitized after decoding.
// FILTER_SANITIZE_FULL_SPECIAL_CHARS acts as htmlentities() and stored "é" as "&eacute;".
$post_data = filter_input(INPUT_POST, 'data', FILTER_UNSAFE_RAW);

if ($post_type === 'identify_user') {
    //--------
    // NORMAL IDENTICATION STEP
    //--------

    // Ensure Complexity levels are translated
    defineComplexity();

    // Identify the user through Teampass process
    identifyUser($post_data, $SETTINGS);

    // ---
    // ---
    // ---
} elseif ($post_type === 'webauthn_login_options') {
    //--------
    // PASSWORDLESS SIGN-IN WITH A PASSKEY: the challenge
    //--------
    echo prepareExchangedData(webauthnLoginPasswordlessLoginOptions($SETTINGS, $lang), 'encode');
    return false;

    // ---
    // ---
    // ---
} elseif ($post_type === 'webauthn_login_verify') {
    //--------
    // PASSWORDLESS SIGN-IN WITH A PASSKEY: the assertion, then the session
    //--------
    defineComplexity();
    identifyUserWithPasskey((string) ($post_data ?? ''), $SETTINGS);

    // ---
    // ---
    // ---
} elseif ($post_type === 'refresh_session_key') {
    //--------
    // RENEW THE PAGE ENCRYPTION KEY
    //--------
    // The login page embeds the session encryption key at render time. When the
    // server-side session is garbage-collected while the page stays open, that
    // key is gone and the credentials sent by the form cannot be decoded any
    // more. Handing a fresh key back lets the page recover without a reload.
    // Nothing is disclosed: this key is already rendered in clear in the page,
    // and the answer is only readable by the calling session (same-origin).
    if ($session->get('key') === null) {
        $session->set('key', bin2hex(random_bytes(16)));
    }
    // Set by index.php only: without it a brand new session reads the encrypted
    // credentials as plain JSON, and the replayed submission fails again.
    $session->set('encryptClientServer', (int) ($SETTINGS['encryptClientServer'] ?? 1));

    echo json_encode([
        'error' => false,
        'key' => $session->get('key'),
    ]);
    return false;

    // ---
    // ---
    // ---
} elseif ($post_type === 'is_session_key_valid') {
    //--------
    // CHECK THE PAGE ENCRYPTION KEY IS STILL THE CURRENT ONE
    //--------
    // Answers a boolean only - the caller already owns the key it submits, so
    // no secret is returned. Used by the login page when the tab comes back to
    // the foreground, to repair itself before the user submits his credentials.
    $post_key = filter_input(INPUT_POST, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    $currentSessionKey = $session->get('key');

    echo json_encode([
        'error' => false,
        'valid' => empty($currentSessionKey) === false
            && is_string($post_key) === true
            && hash_equals((string) $currentSessionKey, $post_key) === true,
    ]);
    return false;

    // ---
    // ---
    // ---
} elseif ($post_type === 'get2FAMethods') {
    //--------
    // Get MFA methods
    //--------
    //

    // Encrypt data to return
    echo json_encode([
        'ret' => prepareExchangedData(
            [
                'agses' => isKeyExistingAndEqual('agses_authentication_enabled', 1, $SETTINGS) === true ? true : false,
                'google' => isKeyExistingAndEqual('google_authentication', 1, $SETTINGS) === true ? true : false,
                'yubico' => isKeyExistingAndEqual('yubico_authentication', 1, $SETTINGS) === true ? true : false,
                'duo' => isKeyExistingAndEqual('duo', 1, $SETTINGS) === true ? true : false,
                'webauthn' => webauthnLoginMode($SETTINGS) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED,
            ],
            'encode'
        ),
        'key' => $session->get('key'),
    ]);
    return false;
} elseif ($post_type === 'get2FAMethodsForUser') {
    //--------
    // Get MFA methods required for a specific user after primary auth succeeded
    //--------
    //

    $login = empty($post_login) === false ? $post_login : '';
    $validatedPrimaryLogin = $session->get('mfa_primary_login_validated') ?? [];
    $canReturnUserMfaMethods = is_array($validatedPrimaryLogin) === true
        && empty($login) === false
        && hash_equals((string) ($validatedPrimaryLogin['login'] ?? ''), $login) === true
        && time() - (int) ($validatedPrimaryLogin['created_at'] ?? 0) <= 300;

    echo json_encode([
        'ret' => prepareExchangedData(
            $canReturnUserMfaMethods === true
                ? getMfaMethodsForLogin($SETTINGS, $login)
                : buildMfaMethodsResponse($SETTINGS, false),
            'encode'
        ),
        'key' => $session->get('key'),
    ]);
    return false;
} elseif ($post_type === 'initiateSSOLogin') {
    //--------
    // Do initiateSSOLogin
    //--------
    //

    // Création d'une instance du contrôleur
    $OAuth2 = new OAuth2Controller($SETTINGS);

    // Redirection vers Azure pour l'authentification
    $OAuth2->redirect();

    // Encrypt data to return
    echo json_encode([
        'key' => $session->get('key'),
    ]);
    return false;
} elseif ($post_type === 'request_forgot_local_password') {
    //--------
    // Local password recovery request
    //--------
    echo prepareExchangedData(
        requestForgotLocalPassword(
            (string) ($post_data ?? ''),
            $SETTINGS
        ),
        'encode'
    );
    return false;
}

/**
 * Return the MFA methods that can be used for the current request.
 *
 * @param array<string, mixed> $SETTINGS
 * @param bool                 $needsMfa   Whether a second factor is required
 * @param bool                 $hasPasskey Whether the account has a sign-in passkey
 */
function buildMfaMethodsResponse(array $SETTINGS, bool $needsMfa, bool $hasPasskey = false): array
{
    return [
        'mfa_required' => $needsMfa,
        'agses'  => $needsMfa === true && isKeyExistingAndEqual('agses_authentication_enabled', 1, $SETTINGS) === true,
        'google' => $needsMfa === true && isKeyExistingAndEqual('google_authentication', 1, $SETTINGS) === true,
        'yubico' => $needsMfa === true && isKeyExistingAndEqual('yubico_authentication', 1, $SETTINGS) === true,
        'duo'    => $needsMfa === true && isKeyExistingAndEqual('duo', 1, $SETTINGS) === true,
        // Only offered to an account that has a passkey: there is no enrolment at sign-in
        'webauthn' => $needsMfa === true && $hasPasskey === true
            && webauthnLoginMode($SETTINGS) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED,
    ];
}

/**
 * Determine if a user must complete MFA after primary authentication succeeds.
 *
 * @param array<string, mixed> $SETTINGS
 * @param array<string, mixed> $userInfo
 * @param bool                 $hasPasskey Whether the account has a sign-in passkey
 */
function userNeedsMfa(array $SETTINGS, array $userInfo, bool $hasPasskey = false): bool
{
    // A registered passkey is an opt-in second factor, whatever the other methods impose
    if (webauthnLoginIsSecondFactor($SETTINGS, (int) ($userInfo['mfa_enabled'] ?? 0), $hasPasskey) === true) {
        return true;
    }

    if (
        isOneVarOfArrayEqualToValue(
            [
                (int) ($SETTINGS['yubico_authentication'] ?? 0),
                (int) ($SETTINGS['google_authentication'] ?? 0),
                (int) ($SETTINGS['duo'] ?? 0),
            ],
            1
        ) !== true
    ) {
        return false;
    }

    $isAdmin = (int) ($userInfo['admin'] ?? 0) === 1;
    if ($isAdmin === true) {
        return isKeyExistingAndEqual('admin_2fa_required', 1, $SETTINGS) === true;
    }

    if ((int) ($userInfo['mfa_enabled'] ?? 0) !== 1) {
        return false;
    }

    if (array_key_exists('mfa_auth_requested_roles', $userInfo) === true) {
        return filter_var($userInfo['mfa_auth_requested_roles'], FILTER_VALIDATE_BOOLEAN) === true;
    }

    return userMfaRequestedByRoles($SETTINGS, $userInfo);
}

/**
 * Determine if the "MFA is requested for users in Roles" setting applies to a user.
 *
 * Both role sources count: the roles assigned manually (fonction_id) and the roles
 * inherited from the AD/LDAP or OAuth2 groups (roles_from_ad_groups). Reading the manual
 * roles alone let a user holding the MFA role only through AD skip MFA.
 *
 * @param array<string, mixed> $SETTINGS
 * @param array<string, mixed> $userInfo
 */
function userMfaRequestedByRoles(array $SETTINGS, array $userInfo): bool
{
    $roleIds = (string) ($userInfo['fonction_id'] ?? '');
    if (empty($userInfo['roles_from_ad_groups']) === false) {
        $roleIds = empty($roleIds) === true
            ? (string) $userInfo['roles_from_ad_groups']
            : $roleIds . ';' . (string) $userInfo['roles_from_ad_groups'];
    }

    return mfa_auth_requested_roles(
        $roleIds,
        is_null($SETTINGS['mfa_for_roles'] ?? null) === true ? '' : (string) $SETTINGS['mfa_for_roles']
    );
}

/**
 * Return MFA methods for an authenticated primary-login attempt.
 *
 * @param array<string, mixed> $SETTINGS
 * @param array<string, mixed> $userInfo
 */
function getMfaMethodsForUserInfo(array $SETTINGS, array $userInfo): array
{
    $hasPasskey = webauthnLoginMode($SETTINGS) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED
        && webauthnLoginUserHasPasskey((int) ($userInfo['id'] ?? 0), webauthnLoginRpId($SETTINGS));

    return buildMfaMethodsResponse($SETTINGS, userNeedsMfa($SETTINGS, $userInfo, $hasPasskey), $hasPasskey);
}

/**
 * Return MFA methods for a login after primary authentication was confirmed.
 *
 * @param array<string, mixed> $SETTINGS
 */
function getMfaMethodsForLogin(array $SETTINGS, string $login): array
{
    $userInfo = DB::queryFirstRow(
        'SELECT u.id, u.admin, u.mfa_enabled,
            GROUP_CONCAT(DISTINCT CASE WHEN ur.source = "manual" THEN ur.role_id END SEPARATOR ";") AS fonction_id,
            GROUP_CONCAT(DISTINCT CASE WHEN ur.source IN ("ad", "oauth2") THEN ur.role_id END SEPARATOR ";") AS roles_from_ad_groups
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('users_roles') . ' AS ur ON (u.id = ur.user_id)
        WHERE u.login=%s AND u.disabled=0 AND u.deleted_at IS NULL
        GROUP BY u.id',
        $login
    );

    if (is_array($userInfo) === false) {
        return buildMfaMethodsResponse($SETTINGS, false);
    }

    return getMfaMethodsForUserInfo($SETTINGS, $userInfo);
}

/**
 * Count enabled MFA methods returned to the login form.
 *
 * @param array<string, mixed> $mfaMethods
 */
function countEnabledMfaMethods(array $mfaMethods): int
{
    return (int) (($mfaMethods['agses'] ?? false) === true)
        + (int) (($mfaMethods['google'] ?? false) === true)
        + (int) (($mfaMethods['yubico'] ?? false) === true)
        + (int) (($mfaMethods['duo'] ?? false) === true)
        + (int) (($mfaMethods['webauthn'] ?? false) === true);
}

/**
 * Determine if Google MFA has enough data to challenge the user.
 *
 * @param array<string, mixed> $userInfo
 */
function googleMfaSecretExists(array $userInfo): bool
{
    return trim((string) ($userInfo['ga'] ?? '')) !== '';
}

/**
 * Start the first Google MFA enrollment after primary authentication succeeds.
 *
 * @param array<string, mixed> $SETTINGS
 * @param array<string, mixed> $userInfo
 */
function initializeGoogleMfaEnrollment(
    array $SETTINGS,
    array $userInfo,
    string $username,
    Language $lang
): array
{
    if (googleMfaSecretExists($userInfo) === true) {
        return [
            'error' => false,
            'started' => false,
        ];
    }

    if (empty($userInfo['email']) === true) {
        return [
            'error' => true,
            'message' => $lang->get('no_email_set'),
        ];
    }

    $tfa = new TwoFactorAuth($SETTINGS['ga_website_name']);
    $gaSecretKey = $tfa->createSecret();
    $gaTemporaryCode = GenerateCryptKey(12, false, true, true, false, true);

    DB::update(
        prefixTable('users'),
        [
            'ga' => $gaSecretKey,
            'ga_temporary_code' => $gaTemporaryCode,
        ],
        'id = %i',
        $userInfo['id']
    );

    logEvents(
        $SETTINGS,
        'user_connection',
        'at_2fa_google_code_send_by_email',
        (string) $userInfo['id'],
        stripslashes($username),
        stripslashes($username)
    );

    prepareSendingEmail(
        $lang->get('email_ga_subject'),
        str_replace(
            '#2FACode#',
            $gaTemporaryCode,
            $lang->get('email_ga_text')
        ),
        $userInfo['email']
    );

    return [
        'error' => false,
        'started' => true,
        'message' => $lang->get('mfa_code_send_by_email'),
        'email_result' => str_replace(
            '#email#',
            '<b>' . obfuscateEmail($userInfo['email']) . '</b>',
            addslashes($lang->get('admin_email_result_ok'))
        ),
    ];
}

/**
 * Complete authentication of user through Teampass
 *
 * @param string $sentData Credentials
 * @param array $SETTINGS Teampass settings
 *
 * @return bool
 */
function identifyUser(string $sentData, array $SETTINGS): bool
{
    $session = SessionManager::getSession();
    $request = SymfonyRequest::createFromGlobals();
    $lang = new Language($session->get('user-language') ?? 'english');

    // Prepare GET variables
    $sessionAdmin = $session->get('user-admin');
    $sessionPwdAttempts = $session->get('pwd_attempts');
    $sessionUrl = $session->get('user-initial_url');
    $server = [];
    $server['PHP_AUTH_USER'] =  $request->getUser();
    $server['PHP_AUTH_PW'] = $request->getPassword();
    
    // decrypt and retreive data in JSON format
    if ($session->get('key') === null) {
        $dataReceived = $sentData;
    } else {
        $dataReceived = prepareExchangedData(
            $sentData,
            'decode',
            $session->get('key')
        );
    }

    // When the login page has been idle long enough for the server-side
    // session to be garbage-collected, the encryption key is gone and the
    // exchanged data cannot be decoded (it stays a raw/undecodable string).
    // Emit the session-expired marker so the client shows the "log in again"
    // dialog instead of hitting a fatal TypeError in sanitizeData().
    if (is_array($dataReceived) === false) {
        echo 'ERROR SESSION EXPIRED';
        return false;
    }

    // Sanitize input data
    $toClean = [
        'login' => 'trim|escape',
    ];
    $dataReceived = sanitizeData($dataReceived, $toClean);

    // Base64 decode sensitive data
    if (isset($dataReceived['pw'])) {
        $dataReceived['pw'] = teampassDecodeTransportSecret((string) $dataReceived['pw'], true);
    }
    
    // Check if Duo auth is in progress and pass the pw and login back to the standard login process
    if(
        isKeyExistingAndEqual('duo', 1, $SETTINGS) === true
        && $dataReceived['user_2fa_selection'] === 'duo'
        && $session->get('user-duo_status') === 'IN_PROGRESS'
        && !empty($dataReceived['duo_state'])
    ){
        $key = hash('sha256', $dataReceived['duo_state']);
        $iv = substr(hash('sha256', $dataReceived['duo_state']), 0, 16);
        $duo_data_dec = openssl_decrypt(base64_decode($session->get('user-duo_data')), 'AES-256-CBC', $key, 0, $iv);
        // Clear the data from the Duo process to continue clean with the standard login process
        $session->set('user-duo_data','');
        // The data is an array of two strings: no object is ever rebuilt from it
        $duo_data = $duo_data_dec === false ? false : unserialize($duo_data_dec, ['allowed_classes' => false]);
        if (is_array($duo_data) === false
            || is_string($duo_data['duo_pwd'] ?? null) === false
            || is_string($duo_data['duo_login'] ?? null) === false
        ) {
            // Add failed authentication log
            addFailedAuthentication(filter_var($dataReceived['login'], FILTER_SANITIZE_FULL_SPECIAL_CHARS), getClientIpServer(), $SETTINGS);

            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('duo_error_decrypt'),
                ],
                'encode'
            );
            return false;
        }
        $dataReceived['pw'] = $duo_data['duo_pwd'];
        $dataReceived['login'] = $duo_data['duo_login'];
    }

    if(isset($dataReceived['pw']) === false || isset($dataReceived['login']) === false) {
        echo json_encode([
            'data' => prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('ga_enter_credentials'),
                ],
                'encode'
            ),
            'key' => $session->get('key')
        ]);
        return false;
    }

    if (empty($dataReceived['user_2fa_selection']) === true) {
        $session->remove('mfa_primary_login_validated');
    }
    
    // prepare variables
    // IMPORTANT: Do NOT sanitize passwords - they should be treated as opaque binary data
    // Sanitization was removed to fix authentication issues (see upgrade 3.1.5.10)
    $userCredentials = identifyGetUserCredentials(
        $SETTINGS,
        (string) $server['PHP_AUTH_USER'],
        (string) $server['PHP_AUTH_PW'],
        (string) $dataReceived['pw'], // No more sanitization
        (string) filter_var($dataReceived['login'], FILTER_SANITIZE_FULL_SPECIAL_CHARS)
    );
    $username = $userCredentials['username'];
    $passwordClear = $userCredentials['passwordClear'];
    
    // DO initial checks
    $userInitialData = identifyDoInitialChecks(
        $SETTINGS,
        (int) $sessionPwdAttempts,
        (string) $username,
        (int) $sessionAdmin,
        (string) $sessionUrl,
        (string) filter_var($dataReceived['user_2fa_selection'], FILTER_SANITIZE_FULL_SPECIAL_CHARS)
    );

    // if user doesn't exist in Teampass then return error
    if ($userInitialData['error'] === true) {
        // Add log on error unless skip_anti_bruteforce flag is set to true
        if (empty($userInitialData['skip_anti_bruteforce'])) {

            // Add failed authentication log
            addFailedAuthentication($username, getClientIpServer(), $SETTINGS);
        }

        echo prepareExchangedData(
            $userInitialData['array'],
            'encode'
        );
        return false;
    }

    $userInfo = $userInitialData['userInfo'] + $dataReceived;
    $return = '';

    // Check if LDAP is enabled and user is in AD
    $userLdap = identifyDoLDAPChecks(
        $SETTINGS,
        $userInfo,
        (string) $username,
        (string) $passwordClear,
        (int) $sessionAdmin,
        (string) $sessionUrl,
        (int) $sessionPwdAttempts
    );
    if ($userLdap['error'] === true) {
        $session->remove('mfa_primary_login_validated');
        // Log LDAP/AD failed authentication into teampass_log_system
        logEvents(
            $SETTINGS,
            'failed_auth',
            'password_is_not_correct',
            '',
            stripslashes($username),
            stripslashes($username)
        );

        // Anti-bruteforce log
        addFailedAuthentication($username, getClientIpServer(), $SETTINGS);

        echo prepareExchangedData(
            $userLdap['array'],
            'encode'
        );
        return false;
    }

    // Reload userInfo from database after LDAP checks
    // This is critical because identifyDoLDAPChecks() may have called
    // attemptTransparentRecovery() which updates private_key in the database.
    // Without this reload, prepareUserEncryptionKeys() would use a stale
    // private_key and trigger a redundant second attemptTransparentRecovery() call.
    if ($userLdap['error'] === false) {
        $userInfo = identifyReloadUserInfo((string) $username, $dataReceived, $SETTINGS) ?? $userInfo;
    }

    if (isset($userLdap['retLDAP']['user_info']['has_been_created']) === true
        && (int) $userLdap['retLDAP']['user_info']['has_been_created'] === 1
    ) {
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => '',
                'extra' => 'ad_user_created',
            ],
            'encode'
        );
        return false;
    }
    
    // Is oauth2 user exists?
    $userOauth2 = checkOauth2User(
        (array) $SETTINGS,
        (array) $userInfo,
        (string) $username,
        (string) $passwordClear,
        (int) $userLdap['user_info']['has_been_created']
    );
    if ($userOauth2['error'] === true) {
        $session->remove('mfa_primary_login_validated');
        $session->set('userOauth2Info', '');

        // Add failed authentication log
        if (($userOauth2['no_log_event'] ?? false) !== true) {
            addFailedAuthentication($username, getClientIpServer(), $SETTINGS);
        }

        // deepcode ignore ServerLeak: File and path are secured directly inside the function decryptFile()
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => $lang->get($userOauth2['message']),
                'extra' => 'oauth2_user_not_found',
                'primary_auth_failed' => true,
            ],
            'encode'
        );
        return false;
    }

    // If a new OAuth2 user was just created, stop here and wait for async key generation
    // (mirrors the same early-return logic used for LDAP user creation above)
    if (isset($userOauth2['retExternalAD']['has_been_created']) === true
        && (int) $userOauth2['retExternalAD']['has_been_created'] === 1
    ) {
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => '',
                'extra' => 'ad_user_created',
            ],
            'encode'
        );
        return false;
    }

    // Roles follow the groups of the provider at every OAuth2 sign-in, before MFA is evaluated:
    // mfa_for_roles must see the current roles
    if (($userOauth2['oauth2Connection'] ?? false) === true && $userOauth2['userPasswordVerified'] === true) {
        $userInfo = oauth2SyncUserRoles($userInfo, (string) $username, $SETTINGS);
        $userInfo['mfa_auth_requested_roles'] = userMfaRequestedByRoles($SETTINGS, $userInfo);
    }

    // Check user and password
    // Imported OAuth2 accounts still have a provisioning hash. Do not migrate that hash
    // through the local-password path, which can replace the pair before MFA is complete.
    $authResult = $userOauth2['userPasswordVerified'] === true && oauth2ImportedKeySetupPending($userInfo)
        ? ['authenticated' => false]
        : checkCredentials($passwordClear, $userInfo);
    if ($userLdap['userPasswordVerified'] === false && $userOauth2['userPasswordVerified'] === false && $authResult['authenticated'] !== true) {
        $session->remove('mfa_primary_login_validated');
        // Log failure (wrong password on existing account) into teampass_log_system
        logEvents($SETTINGS, 'failed_auth', 'password_is_not_correct', '', stripslashes($username), stripslashes($username));
        // Add failed authentication log
        addFailedAuthentication($username, getClientIpServer(), $SETTINGS);
        // Only drives the display of the "forgot password" link: the recovery request is
        // authorized by the emailed token alone, never by anything left in this session.
        $forgotLocalPasswordContext = getForgotLocalPasswordContext($userInfo, $SETTINGS);
        echo prepareExchangedData(
            [
                'value' => '',
                'error' => true,
                'message' => $lang->get('error_bad_credentials'),
                'forgot_password_available' => $forgotLocalPasswordContext['available'],
                'primary_auth_failed' => true,
            ],
            'encode'
        );
        return false;
    }
    
    // A legacy password migration regenerated the user's keys: reload them, otherwise the
    // session would be built on the previous private key (and special flag) (issue #5389)
    if (($authResult['user_keys_regenerated'] ?? false) === true) {
        $userInfo = identifyReloadUserInfo((string) $username, $dataReceived, $SETTINGS) ?? $userInfo;
    }

    // If password was migrated, then update private key
    if (($authResult['password_migrated'] ?? false) === true) {
        $userInfo['private_key'] = $authResult['private_key_reencrypted'];
    }
    
    $mfaMethods = getMfaMethodsForUserInfo($SETTINGS, $userInfo);

    // Check if MFA is required after the primary authentication factor is valid.
    if ($mfaMethods['mfa_required'] === true) {
        if (empty($dataReceived['user_2fa_selection']) === true) {
            $mfaEnrollment = [
                'error' => false,
                'started' => false,
            ];

            if ($mfaMethods['google'] === true && countEnabledMfaMethods($mfaMethods) === 1) {
                $mfaEnrollment = initializeGoogleMfaEnrollment(
                    $SETTINGS,
                    $userInfo,
                    (string) $username,
                    $lang
                );

                if ($mfaEnrollment['error'] === true) {
                    echo prepareExchangedData(
                        [
                            'error' => true,
                            'message' => $mfaEnrollment['message'],
                            'mfa_setup_error' => true,
                        ],
                        'encode'
                    );
                    return false;
                }
            }

            $session->set('mfa_primary_login_validated', [
                'login' => $username,
                'created_at' => time(),
            ]);

            echo prepareExchangedData(
                [
                    'value' => '2fa_not_set',
                    'user_admin' => isset($sessionAdmin) ? (int) $sessionAdmin : 0,
                    'initial_url' => isset($sessionUrl) === true ? $sessionUrl : '',
                    'pwd_attempts' => (int) $sessionPwdAttempts,
                    'error' => '2fa_not_set',
                    'message' => $lang->get('select_valid_2fa_credentials'),
                    'mfa_methods' => $mfaMethods,
                    'mfa_enrollment_started' => $mfaEnrollment['started'],
                    'mfa_enrollment_message' => $mfaEnrollment['message'] ?? '',
                    'email_result' => $mfaEnrollment['email_result'] ?? '',
                ] + $mfaMethods,
                'encode'
            );
            return false;
        }

        // Check user against MFA method if selected
        $userMfa = identifyDoMFAChecks(
            $SETTINGS,
            $userInfo,
            $dataReceived,
            $userInitialData,
            (string) $username
        );
        if ($userMfa['error'] === true) {
            // Add failed authentication log
            if (($userMfa['mfaData']['mfa_setup_error'] ?? false) !== true) {
                addFailedAuthentication($username, getClientIpServer(), $SETTINGS);
            }

            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $userMfa['mfaData']['message'],
                    'mfaStatus' => $userMfa['mfaData']['mfaStatus'] ?? '',
                    'ga_bad_code' => $userMfa['mfaData']['ga_bad_code'] ?? false,
                    'mfa_error' => true,
                    'mfa_setup_error' => $userMfa['mfaData']['mfa_setup_error'] ?? false,
                ],
                'encode'
            );
            return false;
        } elseif (($userMfa['webauthn_options'] ?? null) !== null) {
            // Passkey as a second factor: the browser signs this challenge, then the same
            // submission is replayed with the assertion
            echo prepareExchangedData(
                [
                    'user_admin' => isset($sessionAdmin) ? (int) $sessionAdmin : 0,
                    'initial_url' => isset($sessionUrl) === true ? $sessionUrl : '',
                    'pwd_attempts' => (int) $sessionPwdAttempts,
                    'error' => false,
                    'message' => '',
                    'mfaStatus' => 'webauthn_challenge',
                    'webauthn_options' => $userMfa['webauthn_options'],
                ],
                'encode'
            );
            return false;
        } elseif ($userMfa['mfaQRCodeInfos'] === true) {
            // Case where user has initiated Google Auth
            // Return QR code
            echo prepareExchangedData(
                [
                    'value' => $userMfa['mfaData']['value'],
                    'qr_text' => $userMfa['mfaData']['qr_text'] ?? '',
                    'user_admin' => isset($sessionAdmin) ? (int) $sessionAdmin : 0,
                    'initial_url' => isset($sessionUrl) === true ? $sessionUrl : '',
                    'pwd_attempts' => (int) $sessionPwdAttempts,
                    'error' => false,
                    'message' => $userMfa['mfaData']['message'],
                    'mfaStatus' => $userMfa['mfaData']['mfaStatus'],
                ],
                'encode'
            );
            return false;
        } elseif ($userMfa['duo_url_ready'] === true) {
            // Case where user has initiated Duo Auth
            // Return the DUO redirect URL
            echo prepareExchangedData(
                [
                    'user_admin' => isset($sessionAdmin) ? (int) $sessionAdmin : 0,
                    'initial_url' => isset($sessionUrl) === true ? $sessionUrl : '',
                    'pwd_attempts' => (int) $sessionPwdAttempts,
                    'error' => false,
                    'message' => $userMfa['mfaData']['message'],
                    'duo_url_ready' => $userMfa['mfaData']['duo_url_ready'],
                    'duo_redirect_url' => $userMfa['mfaData']['duo_redirect_url'],
                    'mfaStatus' => $userMfa['mfaData']['mfaStatus'],
                ],
                'encode'
            );
            return false;
        }
    }
    $session->remove('mfa_primary_login_validated');

    return identifyFinishLogin(
        $SETTINGS,
        $userInfo,
        (string) $username,
        (string) $passwordClear,
        $dataReceived,
        (string) $sessionUrl,
        (int) $sessionPwdAttempts,
        $userLdap['ldapConnection'],
        $userLdap['user_initial_creation_through_external_ad'] === true
            || $userOauth2['retExternalAD']['has_been_created'] === 1
    );
}

/**
 * Sign in with a passkey alone (passwordless mode, local accounts).
 *
 * The account is the one the verified passkey belongs to, never one the browser names. The
 * passkey's copy of the private key replaces the password to unlock it; from there the gates of
 * a password sign-in apply unchanged (lockout, account state, maintenance mode) and the session
 * is opened by the same code.
 *
 * @param string $sentData Encrypted payload: credential, prf_output, randomstring, duree_session...
 * @param array  $SETTINGS Teampass settings
 *
 * @return bool
 */
function identifyUserWithPasskey(string $sentData, array $SETTINGS): bool
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    $sessionAdmin = $session->get('user-admin');
    $sessionPwdAttempts = $session->get('pwd_attempts');
    $sessionUrl = $session->get('user-initial_url');

    // Same session-expiry marker as identifyUser(): the login page renews its key and retries
    $dataReceived = $session->get('key') === null
        ? null
        : prepareExchangedData($sentData, 'decode', $session->get('key'));
    if (is_array($dataReceived) === false) {
        echo 'ERROR SESSION EXPIRED';
        return false;
    }

    $check = webauthnLoginPasswordlessLoginVerify(
        $SETTINGS,
        $dataReceived['credential'] ?? null,
        $dataReceived['prf_output'] ?? '',
        $lang
    );
    if ($check['state'] !== 'verified') {
        // A wrong or unknown passkey counts like a wrong password; a refusal of a verified
        // passkey (feature off, directory account, copy to re-create) does not.
        if (($check['counted'] ?? false) === true) {
            $failedLogin = stripslashes((string) ($check['login'] ?? ''));
            logEvents($SETTINGS, 'failed_auth', 'webauthn_login_passwordless_failed', '', $failedLogin, $failedLogin);
            addFailedAuthentication($failedLogin, getClientIpServer(), $SETTINGS);
        }
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => (string) ($check['message'] ?? $lang->get('webauthn_login_verification_failed')),
                // The browser then tells the user's passkey manager to stop offering it
                'unknown_credential' => ($check['unknown'] ?? false) === true,
            ],
            'encode'
        );
        return false;
    }

    $username = (string) $check['login'];
    $userInitialData = identifyDoInitialChecks(
        $SETTINGS,
        (int) $sessionPwdAttempts,
        $username,
        (int) $sessionAdmin,
        (string) $sessionUrl,
        ''
    );
    if ($userInitialData['error'] === true) {
        echo prepareExchangedData($userInitialData['array'], 'encode');
        return false;
    }

    $userInfo = getUserCompleteData($username);
    if (is_array($userInfo) === false || (int) ($userInfo['id'] ?? 0) !== (int) $check['user_id']) {
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => $lang->get('webauthn_login_verification_failed'),
            ],
            'encode'
        );
        return false;
    }
    $userInfo['mfa_auth_requested_roles'] = userMfaRequestedByRoles($SETTINGS, $userInfo);

    // Another second factor imposed on this account, which the administrator does not consider
    // satisfied by the passkey: only a password sign-in can go through it.
    if (webauthnLoginPasswordlessBlockedByMfa($SETTINGS, userNeedsMfa($SETTINGS, $userInfo, false)) === true) {
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => $lang->get('webauthn_login_passwordless_mfa_required'),
            ],
            'encode'
        );
        return false;
    }

    return identifyFinishLogin(
        $SETTINGS,
        $userInfo,
        $username,
        '',
        $dataReceived,
        (string) $sessionUrl,
        (int) $sessionPwdAttempts,
        false,
        false,
        (string) $check['private_key'],
        (int) ($check['passkey_id'] ?? 0)
    );
}

/**
 * Open the session of an authenticated user: the part of a sign-in that follows the checks of
 * the factors, shared by the password path and the passwordless passkey path.
 *
 * @param array<string, mixed> $SETTINGS           Settings
 * @param array<string, mixed> $userInfo           Complete user data
 * @param string               $username           Login
 * @param string               $passwordClear      Password, '' for a passwordless sign-in
 * @param array<string, mixed> $dataReceived       Submitted data (session duration, nonce, screen)
 * @param string               $sessionUrl         Page requested before signing in
 * @param int                  $sessionPwdAttempts Attempts counter of the login page
 * @param mixed                $ldapConnection     Whether the directory accepted the password
 * @param bool                 $isNewExternalUser  Whether the account was just created from LDAP/OAuth2
 * @param string|null          $privateKeyClear    Private key a passkey already unlocked, null to
 *                                                 unlock it with the password
 * @param int                  $passkeyId          Passkey that signed in alone, 0 for a password sign-in
 *
 * @return bool
 */
function identifyFinishLogin(
    array $SETTINGS,
    array $userInfo,
    string $username,
    string $passwordClear,
    array $dataReceived,
    string $sessionUrl,
    int $sessionPwdAttempts,
    $ldapConnection,
    bool $isNewExternalUser,
    ?string $privateKeyClear = null,
    int $passkeyId = 0
): bool {
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    $return = '';

    // Can connect if
    // 1- no LDAP mode + user enabled + pw ok
    // 2- LDAP mode + user enabled + ldap connection ok + user is not admin
    // 3- LDAP mode + user enabled + pw ok + usre is admin
    // This in order to allow admin by default to connect even if LDAP is activated
    if (canUserGetLog(
            $SETTINGS,
            (int) $userInfo['disabled'],
            $username,
            $ldapConnection
        ) === true
    ) {
        if ($privateKeyClear === null && oauth2ImportedKeySetupPending($userInfo)) {
            $passwordClear = oauth2KeyPasswordFromSession($session->get('userOauth2Info'), $username);
            $completedSetup = completeImportedOauth2KeySetup($userInfo, $username, $passwordClear, $SETTINGS);
            $distributionPending = (int) ($completedSetup['ongoing_process_id'] ?? 0) > 0;
            if ($completedSetup === null || $distributionPending) {
                if ($distributionPending) {
                    triggerBackgroundHandler();
                }
                echo prepareExchangedData([
                    'error' => true,
                    'message' => $lang->get($distributionPending ? 'oauth2_vault_preparing' : 'oauth2_vault_setup_failed'),
                ], 'encode');
                return false;
            }
            $userInfo = array_replace($userInfo, $completedSetup);
        }

        $session->set('pwd_attempts', 0);

        // A shared account holds a limited number of sessions at once. Refused before the
        // connection is logged: nobody signed in.
        $isSharedAccount = tpWebSessionConcurrencyAllowedForRow($userInfo);
        if ($isSharedAccount === true && tpWebSessionLimitReached((int) $userInfo['id']) === true) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('shared_account_sessions_limit'),
                ],
                'encode'
            );
            return false;
        }

        // Check if any unsuccessfull login tries exist
        handleLoginAttempts(
            $userInfo['id'],
            $userInfo['login'],
            $userInfo['last_connexion'],
            $username,
            $SETTINGS,
            $passkeyId > 0 ? webauthnLoginConnectionMarker($passkeyId) : null,
        );

        // Avoid unlimited session: the general maximum, lowered by the account's own when it has one.
        $max_time = webSessionEffectiveMaxMinutes(
            isset($SETTINGS['maximum_session_expiration_time']) ? (int) $SETTINGS['maximum_session_expiration_time'] : 60,
            isset($userInfo['max_session_duration']) ? (int) $userInfo['max_session_duration'] : null
        );
        $lifetime = webSessionLoginEnd(time(), (int) $dataReceived['duree_session'], $max_time);

        // Build user session - Extracted to separate function for readability
        $sessionData = buildUserSession($session, $userInfo, $username, $passwordClear, $SETTINGS, $lifetime, $privateKeyClear);
        if (isset($sessionData['error']) && $sessionData['error'] === true) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('private_key_decryption_failed'),
                ],
                'encode'
            );
            return false;
        }
        $old_key = $sessionData['old_key'];
        $returnKeys = $sessionData['returnKeys'];
        // Extending the session is held to the same maximum as opening it
        $session->set('user-max_session_duration', (int) ($userInfo['max_session_duration'] ?? 0));
        // Opening the keys may have put the account in a new state (#5494)
        $userInfo['special'] = $session->get('user-special');

        // The sign-in has succeeded (MFA included): bind an OAuth2 account to its identity
        oauth2PersistSessionIdentity($SETTINGS, (int) $userInfo['id'], $username);
        
        // Setup user roles and permissions - Extracted to separate function for readability
        $rolesDbUpdateData = setupUserRolesAndPermissions($session, $userInfo, $SETTINGS);
        
        // Perform post-login tasks - Extracted to separate function for readability
        // Merge roles DB update into returnKeys for performPostLoginTasks
        $returnKeys['roles_db_update'] = $rolesDbUpdateData;
        
        performPostLoginTasks(
            $session,
            $userInfo,
            $passwordClear,
            $SETTINGS,
            $dataReceived,
            $returnKeys,
            $isNewExternalUser
        );
        
        // send back the random key
        $return = $dataReceived['randomstring'];
        
        // Ensure Complexity levels are translated
        defineComplexity();
        echo prepareExchangedData(
            buildAuthResponse(
                $session,
                (string) $sessionUrl,
                (int) $sessionPwdAttempts,
                (string) $return,
                (array) $userInfo,
                true  // success
            ),
            'encode',
            $old_key
        );
    
        return true;

    } elseif ((int) $userInfo['disabled'] === 1) {
        // User and password is okay but account is locked
        echo prepareExchangedData(
            buildAuthResponse(
                $session,
                (string) $sessionUrl,
                0,
                (string) $return,
                (array) $userInfo,
                false,  // not success
                'user_is_locked',
                $lang->get('account_is_locked')
            ),
            'encode'
        );
        return false;
    }

    echo prepareExchangedData(
        buildAuthResponse(
            $session,
            (string) $sessionUrl,
            (int) $sessionPwdAttempts,
            (string) $return,
            (array) $userInfo,
            false,  // not success
            true,
            $lang->get('error_not_allowed_to_authenticate')
        ),
        'encode'
    );
    return false;
}

/**
 * Build authentication response array
 * Unified function to avoid code duplication in identifyUser()
 *
 * @param SessionManager $session
 * @param string $sessionUrl
 * @param int $sessionPwdAttempts
 * @param string $returnValue
 * @param array $userInfo
 * @param bool $success
 * @param string|bool $errorType
 * @param string $errorMessage
 * @return array
 */
function buildAuthResponse(
    $session,
    string $sessionUrl,
    int $sessionPwdAttempts,
    string $returnValue,
    array $userInfo,
    bool $success = true,
    $errorType = false,
    string $errorMessage = ''
): array {
    $antiXss = new AntiXSS();
    $session = SessionManager::getSession();
    
    // Base response (common to all responses)
    $response = [
        'value' => $returnValue,
        'user_id' => $session->get('user-id') !== null ? (int) $session->get('user-id') : '',
        'user_admin' => null !== $session->get('user-admin') ? (int) $session->get('user-admin') : 0,
        'initial_url' => $success ? $antiXss->xss_clean($sessionUrl) : $sessionUrl,
        'pwd_attempts' => $success ? 0 : $sessionPwdAttempts,
        'first_connection' => $session->get('user-validite_pw') === 0 ? true : false,
        'password_complexity' => TP_PW_COMPLEXITY[$session->get('user-pw_complexity')][1],
        'password_change_expected' => ($userInfo['special'] ?? '') === 'password_change_expected' ? true : false,
        'private_key_conform' => $session->get('user-id') !== null
            && empty($session->get('user-private_key')) === false
            && $session->get('user-private_key') !== 'none' ? true : false,
        'session_key' => $session->get('key'),
        'can_create_root_folder' => null !== $session->get('user-can_create_root_folder') ? (int) $session->get('user-can_create_root_folder') : '',
    ];

    // Add error or success specific fields
    if (!$success) {
        $response['error'] = true;
        $response['error_type'] = $errorType;
        $response['message'] = $errorMessage;
    } else {
        // Success-specific fields
        $response['error'] = false;
        $response['message'] = $session->has('user-upgrade_needed') 
            && (int) $session->get('user-upgrade_needed') 
            && (int) $session->get('user-upgrade_needed') === 1 
                ? 'ask_for_otc' 
                : '';
        $response['upgrade_needed'] = isset($userInfo['upgrade_needed']) === true ? (int) $userInfo['upgrade_needed'] : 0;
        $response['special'] = $userInfo['special'] ?? '';
        $response['split_view_mode'] = isset($userInfo['split_view_mode']) === true ? (int) $userInfo['split_view_mode'] : 0;
        $response['show_subfolders'] = isset($userInfo['show_subfolders']) === true ? (int) $userInfo['show_subfolders'] : 0;
        $response['validite_pw'] = $session->get('user-validite_pw') !== null ? $session->get('user-validite_pw') : '';
        $response['num_days_before_exp'] = $session->get('user-num_days_before_exp') !== null ? (int) $session->get('user-num_days_before_exp') : '';
    }

    return $response;
}

/**
 * Build and configure user session variables
 * Extracts session configuration logic from identifyUser()
 *
 * @param SessionManager $session
 * @param array $userInfo
 * @param string $username
 * @param string $passwordClear
 * @param array $SETTINGS
 * @param int $lifetime
 * @param string|null $privateKeyClear Private key a passkey already unlocked, null to unlock it with the password
 * @return array Returns encryption keys data
 */
function buildUserSession(
    $session,
    array $userInfo,
    string $username,
    string $passwordClear,
    array $SETTINGS,
    int $lifetime,
    ?string $privateKeyClear = null
): array {
    $session = SessionManager::getSession();

    // Save old key for response encryption
    $old_key = $session->get('key');
    // Session as it was before the sign-in, put back if the user's keys cannot be opened
    $attributesBeforeSignIn = $session->all();

    // Good practice: reset PHPSESSID and key after successful authentication
    $session->migrate();
    $session->set('key', bin2hex(random_bytes(16)));

    // Save account in SESSION - Basic user info
    $session->set('user-login', stripslashes($username));
    $session->set('user-name', empty($userInfo['name']) === false ? stripslashes($userInfo['name']) : '');
    $session->set('user-lastname', empty($userInfo['lastname']) === false ? stripslashes($userInfo['lastname']) : '');
    $session->set('user-id', (int) $userInfo['id']);
    $session->set('user-admin', (int) $userInfo['admin']);
    $session->set('user-manager', (int) $userInfo['gestionnaire']);
    $session->set('user-can_manage_all_users', $userInfo['can_manage_all_users']);
    $session->set('user-can_manage_lapr', (int) ($userInfo['can_manage_lapr'] ?? 0));
    $session->set('user-read_only', $userInfo['read_only']);
    $session->set('user-last_pw_change', $userInfo['last_pw_change']);
    $session->set('user-force_relog', $userInfo['force-relog']);
    $session->set('user-can_create_root_folder', $userInfo['can_create_root_folder']);
    $session->set('user-email', $userInfo['email']);
    $session->set('user-avatar', $userInfo['avatar']);
    $session->set('user-avatar_thumb', $userInfo['avatar_thumb']);
    $session->set('user-upgrade_needed', $userInfo['upgrade_needed']);
    $session->set('user-is_ready_for_usage', $userInfo['is_ready_for_usage']);
    // F12 onboarding wizard: completion flag + genuine first-connection signal.
    // $userInfo still holds the pre-login row here, so an empty last_connexion means
    // this is the user's very first login (it is set to time() later in finalUpdateData).
    $session->set('user-onboarding_completed', (int) ($userInfo['onboarding_completed'] ?? 0));
    $session->set('user-first_connection', empty($userInfo['last_connexion']));
    $session->set('user-personal_folder_enabled', $userInfo['personal_folder']);
    // Global setting (teampass_misc) cached in session so item create/update can
    // honor it without a DB read on every request.
    $session->set(
        'user-create_item_without_password',
        isset($SETTINGS['create_item_without_password']) === true ? (int) $SETTINGS['create_item_without_password'] : 0
    );
    $session->set(
        'user-tree_load_strategy',
        (isset($userInfo['treeloadstrategy']) === false || empty($userInfo['treeloadstrategy']) === true) ? 'full' : $userInfo['treeloadstrategy']
    );
    $session->set(
        'user-split_view_mode',
        (isset($userInfo['split_view_mode']) === false || empty($userInfo['split_view_mode']) === true) ? 0 : (int) $userInfo['split_view_mode']
    );
    $session->set(
        'user-show_subfolders',
        (isset($userInfo['show_subfolders']) === false || empty($userInfo['show_subfolders']) === true) ? 0 : (int) $userInfo['show_subfolders']
    );
    // New interface unless the account chose the classic one (index.php?ui=)
    $session->set('ui-classic', (int) ($userInfo['new_design'] ?? 1) === 1 ? 0 : 1);
    $session->set('user-language', $userInfo['user_language']);
    $session->set('user-timezone', $userInfo['usertimezone']);
    $session->set('user-keys_recovery_time', $userInfo['keys_recovery_time']);

    // Manage session expiration
    $session->set('user-session_duration', (int) $lifetime);
    // When this session proved who it is: adding a sign-in passkey asks for a recent proof
    $session->set('user-authenticated_at', time());

    // User signature keys
    if ($privateKeyClear !== null) {
        // Passwordless sign-in: the passkey unlocked the key. Nothing that needs the password
        // (key re-encryption, migrations) can run; it runs at the next password sign-in.
        $returnKeys = [
            'public_key' => $userInfo['public_key'],
            'private_key_clear' => $privateKeyClear,
            'update_keys_in_db' => [],
        ];
    } else {
        try {
            $returnKeys = prepareUserEncryptionKeys($userInfo, $passwordClear, $SETTINGS);
        } catch (Exception $e) {
            // The sign-in stops here. Without this, the error is encrypted with the new key, which
            // the page does not have ("Malformed UTF-8 data"), and the account data stored above
            // stays in the session (#5494).
            $session->replace($attributesBeforeSignIn);
            return [
                'error' => true,
                'message' => $e->getMessage(),
            ];
        }
    }
    $session->set('user-public_key', $returnKeys['public_key']);
    
    // Did user has his AD password changed
    if (null !== $session->get('user-private_key_recovered') && $session->get('user-private_key_recovered') === true) {
        $session->set('user-private_key', $session->get('user-private_key'));
    } else {
        $session->set('user-private_key', $returnKeys['private_key_clear']);
    }

    // API key - use recovered private key from session if available, otherwise from returnKeys
    $privateKeyForApiDecrypt = !empty($returnKeys['private_key_clear']) ? $returnKeys['private_key_clear'] : $session->get('user-private_key');
    $session->set(
        'user-api_key',
        empty($userInfo['api_key']) === false && !empty($privateKeyForApiDecrypt) ? base64_decode(decryptUserObjectKey($userInfo['api_key'], $privateKeyForApiDecrypt)) : '',
    );
    
    // Opening the keys may have put the account in a new state (#5494)
    $session->set('user-special', $returnKeys['update_keys_in_db']['special'] ?? $userInfo['special']);
    $session->set('user-auth_type', $userInfo['auth_type']);

    // Check feedback regarding user password validity
    $return = checkUserPasswordValidity(
        $userInfo,
        (int) $session->get('user-num_days_before_exp'),
        (int) $session->get('user-last_pw_change'),
        $SETTINGS
    );
    $session->set('user-validite_pw', $return['validite_pw']);
    $session->set('user-last_pw_change', $return['last_pw_change']);
    $session->set('user-num_days_before_exp', $return['numDaysBeforePwExpiration']);
    $session->set('user-force_relog', $return['user_force_relog']);
    
    $session->set('user-last_connection', empty($userInfo['last_connexion']) === false ? (int) $userInfo['last_connexion'] : (int) time());
    $session->set('user-latest_items', empty($userInfo['latest_items']) === false ? explode(';', $userInfo['latest_items']) : []);
    $session->set('user-no_access_folders', empty($userInfo['groupes_interdits']) === false ? explode(';', $userInfo['groupes_interdits']) : []);

    return [
        'old_key' => $old_key,
        'returnKeys' => $returnKeys,
    ];
}

/**
 * Perform post-login tasks
 * Handles migration, DB updates, rights configuration, cache and email notifications
 *
 * @param SessionManager $session
 * @param array $userInfo
 * @param string $passwordClear
 * @param array $SETTINGS
 * @param array $dataReceived
 * @param array $returnKeys
 * @param bool $isNewExternalUser
 * @return void
 */
function performPostLoginTasks(
    $session,
    array $userInfo,
    string $passwordClear,
    array $SETTINGS,
    array $dataReceived,
    array $returnKeys,
    bool $isNewExternalUser
): void {
    $session = SessionManager::getSession();

    // Both migrations need the password: a passwordless sign-in leaves them to the next
    // password sign-in.
    if ($passwordClear !== '') {
        // Version 3.1.5 - Migrate personal items password to similar encryption protocol as public ones.
        checkAndMigratePersonalItems($session->get('user-id'), $session->get('user-private_key'), $passwordClear);

        // Version 3.1.6 - Trigger forced phpseclib v3 migration if enabled
        triggerPhpseclibV3MigrationOnLogin(
            (int) $session->get('user-id'),
            $session->get('user-private_key'),
            $passwordClear
        );
    }

    // Set some settings
    $SETTINGS['update_needed'] = '';

    // Update table - Final user update in database
    $finalUpdateData = [
        'key_tempo' => $session->get('key'),
        'key_tempo_created_at' => time(),
        'last_connexion' => time(),
        'timestamp' => time(),
        'disabled' => 0,
        'session_end' => $session->get('user-session_duration'),
        'user_ip' => getClientIpServer(),
    ];

    // Shared account: the users row holds the epoch of the account, not the key of this session,
    // and session_end is the latest end among the people signed in (web sessions registry).
    $session->remove('user-web_session_id');
    $isSharedAccount = tpWebSessionConcurrencyAllowedForRow($userInfo);
    if ($isSharedAccount === true) {
        try {
            $registered = tpWebSessionRegister(
                (int) $userInfo['id'],
                (string) $session->get('key'),
                (int) $session->get('user-session_duration'),
                getClientIpServer(),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            );
            $session->set('user-web_session_id', $registered['id']);
            unset($finalUpdateData['key_tempo'], $finalUpdateData['key_tempo_created_at'], $finalUpdateData['session_end']);
        } catch (Throwable $e) {
            // Back to a single session, which signs the others out: never to an unchecked one
            $isSharedAccount = false;
            error_log('TEAMPASS web session registration failed for user ' . (int) $userInfo['id'] . ': ' . $e->getMessage());
        }
    }

    // Merge encryption keys update if needed
    if (!empty($returnKeys['update_keys_in_db'])) {
        $finalUpdateData = array_merge($finalUpdateData, $returnKeys['update_keys_in_db']);
    }
    
    // Merge role-based permissions update if needed
    if (!empty($returnKeys['roles_db_update'])) {
        $finalUpdateData = array_merge($finalUpdateData, $returnKeys['roles_db_update']);
    }

    DB::update(
        prefixTable('users'),
        $finalUpdateData,
        'id=%i',
        $userInfo['id']
    );

    // Store private key in dedicated table if it was generated/updated
    if (!empty($returnKeys['update_keys_in_db']['private_key'])) {
        insertPrivateKeyWithCurrentFlag(
            (int) $userInfo['id'],
            $returnKeys['update_keys_in_db']['private_key']
        );
    }

    // Get user's rights
    if ($isNewExternalUser) {
        // is new LDAP/OAuth2 user. Show only his personal folder
        if ($SETTINGS['enable_pf_feature'] === '1') {
            $session->set('user-personal_visible_folders', [$userInfo['id']]);
            $session->set('user-personal_folders', [$userInfo['id']]);
        } else {
            $session->set('user-personal_visible_folders', []);
            $session->set('user-personal_folders', []);
        }
        $session->set('user-roles_array', []);
        $session->set('user-read_only_folders', []);
        $session->set('system-list_folders_editable_by_role', []);
        $session->set('user-nb_folders', 1);
        $session->set('user-nb_roles', 1);
    } else {
        identifyUserRights(
            $session->get('user-no_access_folders'),
            $userInfo['admin'],
            $userInfo['fonction_id'],
            $SETTINGS
        );
    }
    
    // Get some more elements
    $session->set('system-screen_height', $dataReceived['screenHeight']);

    // Get cache tree metadata without loading the full visible_folders payload into session.
    $cacheTreeData = DB::queryFirstRow(
        'SELECT increment_id, timestamp, IFNULL(invalidated_at, 0) AS invalidated_at,
            COALESCE(CHAR_LENGTH(visible_folders), 0) AS visible_folders_size
        FROM ' . prefixTable('cache_tree') . '
        WHERE user_id=%i ORDER BY increment_id LIMIT 1',
        (int) $session->get('user-id')
    );

    // Drop the legacy heavy session entry if it exists; cache_tree remains the server-side source.
    $session->remove('user-cache_tree');
    // Lightweight diagnostic metadata — not a cache; used to correlate login state with DB cache.
    $session->set('user-cache_tree_meta', [
        'cache_id' => (int) ($cacheTreeData['increment_id'] ?? 0),
        'timestamp' => (int) ($cacheTreeData['timestamp'] ?? 0),
        'invalidated_at' => (int) ($cacheTreeData['invalidated_at'] ?? 0),
        'visible_folders_size' => (int) ($cacheTreeData['visible_folders_size'] ?? 0),
    ]);

    // Send email notification if enabled
    $lang = new Language($session->get('user-language') ?? 'english');
    if (isKeyExistingAndEqual('enable_send_email_on_user_login', 1, $SETTINGS) === true) {
        // Notify the first active administrator, never an internal account
        $val = teampassGetActiveAdministrators()[0] ?? null;
        if ($val !== null) {
            // Add email to table
            prepareSendingEmail(
                $lang->get('email_subject_on_user_login'),
                str_replace(
                    [
                        '#tp_user#',
                        '#tp_date#',
                        '#tp_time#',
                    ],
                    [
                        ' ' . $session->get('user-login') . ' (IP: ' . getClientIpServer() . ')',
                        date($SETTINGS['date_format'], (int) time()),
                        date($SETTINGS['time_format'], (int) time()),
                    ],
                    $lang->get('email_body_on_user_login')
                ),
                $val['email'],
                $lang->get('administrator')
            );
        }
    }

    // Tell the account owner when the sign-in comes from a browser never seen for this account
    try {
        registerSignInDevice(
            (int) $session->get('user-id'),
            (string) $session->get('user-login'),
            (string) ($userInfo['email'] ?? ''),
            SymfonyRequest::createFromGlobals()->isSecure(),
            $SETTINGS,
            $lang,
            $isSharedAccount
        );
    } catch (Throwable $e) {
        // Never blocking: the sign-in has succeeded
        error_log('TEAMPASS new device alert: ' . $e->getMessage());
    }
}

/**
 * Determine if user permissions should be adjusted based on role names
 * Logic: Users with ID >= 1000000 get permissions from role "needles" in titles
 *
 * @param int $userId
 * @param string $userLogin
 * @param array $SETTINGS
 * @return bool
 */
function shouldAdjustPermissionsFromRoleNames(int $userId, string $userLogin, array $SETTINGS): bool
{
    if ($userId < 1000000) {
        return false;
    }

    $excludeUser = isset($SETTINGS['exclude_user']) ? str_contains($userLogin, $SETTINGS['exclude_user']) : false;
    if ($excludeUser) {
        return false;
    }

    return isset($SETTINGS['admin_needle']) 
        || isset($SETTINGS['manager_needle']) 
        || isset($SETTINGS['tp_manager_needle']) 
        || isset($SETTINGS['read_only_needle']);
}

/**
 * Apply role-based permissions using "needle" detection in role titles
 * 
 * @param array $role
 * @param array $currentPermissions
 * @param array $SETTINGS
 * @return array Updated permissions
 */
function applyRoleNeedlePermissions(array $role, array $currentPermissions, array $SETTINGS): array
{
    $needleConfig = [
        'admin_needle' => [
            'admin' => 1,
            'gestionnaire' => 0,
            'can_manage_all_users' => 0,
            'read_only' => 0,
        ],
        'manager_needle' => [
            'admin' => 0,
            'gestionnaire' => 1,
            'can_manage_all_users' => 0,
            'read_only' => 0,
        ],
        'tp_manager_needle' => [
            'admin' => 0,
            'gestionnaire' => 0,
            'can_manage_all_users' => 1,
            'read_only' => 0,
        ],
        'read_only_needle' => [
            'admin' => 0,
            'gestionnaire' => 0,
            'can_manage_all_users' => 0,
            'read_only' => 1,
        ],
    ];

    foreach ($needleConfig as $needleSetting => $permissions) {
        if (isset($SETTINGS[$needleSetting]) && str_contains($role['title'], $SETTINGS[$needleSetting])) {
            return $permissions;
        }
    }

    return $currentPermissions;
}

/**
 * Setup user roles and permissions
 * Handles role conversion, AD groups merge, and permission calculation
 *
 * @param SessionManager $session
 * @param array $userInfo (passed by reference to allow modifications)
 * @param array $SETTINGS
 * @return array DB update data if permissions were adjusted
 */
function setupUserRolesAndPermissions($session, array &$userInfo, array $SETTINGS): array
{
    $session = SessionManager::getSession();

    // User's roles - Convert , to ; if needed
    if (strpos($userInfo['fonction_id'] !== NULL ? (string) $userInfo['fonction_id'] : '', ',') !== false) {
        $userInfo['fonction_id'] = str_replace(',', ';', (string) $userInfo['fonction_id']);
    }
    
    // Append with roles from AD groups
    if (is_null($userInfo['roles_from_ad_groups']) === false) {
        $userInfo['fonction_id'] = empty($userInfo['fonction_id']) === true 
            ? $userInfo['roles_from_ad_groups'] 
            : $userInfo['fonction_id'] . ';' . $userInfo['roles_from_ad_groups'];
    }
    
    // Store roles in session
    $session->set('user-roles', $userInfo['fonction_id']);
    $session->set('user-roles_array', array_unique(array_filter(explode(';', $userInfo['fonction_id']))));
    
    // Build array of roles and calculate permissions
    $session->set('user-pw_complexity', 0);
    $session->set('system-array_roles', []);
    
    $dbUpdateData = [];
    
    if (count($session->get('user-roles_array')) > 0) {
        // Get roles from database
        $rolesList = DB::query(
            'SELECT id, title, complexity
            FROM ' . prefixTable('roles_title') . '
            WHERE id IN %li',
            $session->get('user-roles_array')
        );
        
        // Check if we should adjust permissions based on role names
        $adjustPermissions = shouldAdjustPermissionsFromRoleNames(
            $session->get('user-id'),
            $session->get('user-login'),
            $SETTINGS
        );
        
        if ($adjustPermissions) {
            // Reset all permissions initially
            $userInfo['admin'] = $userInfo['gestionnaire'] = $userInfo['can_manage_all_users'] = $userInfo['read_only'] = 0;
        }
        
        // Process each role
        foreach ($rolesList as $role) {
            // Add to session roles array
            SessionManager::addRemoveFromSessionAssociativeArray(
                'system-array_roles',
                [
                    'id' => $role['id'],
                    'title' => $role['title'],
                ],
                'add'
            );
            
            // Adjust permissions based on role title "needles"
            if ($adjustPermissions) {
                $newPermissions = applyRoleNeedlePermissions($role, [
                    'admin' => $userInfo['admin'],
                    'gestionnaire' => $userInfo['gestionnaire'],
                    'can_manage_all_users' => $userInfo['can_manage_all_users'],
                    'read_only' => $userInfo['read_only'],
                ], $SETTINGS);
                
                $userInfo['admin'] = $newPermissions['admin'];
                $userInfo['gestionnaire'] = $newPermissions['gestionnaire'];
                $userInfo['can_manage_all_users'] = $newPermissions['can_manage_all_users'];
                $userInfo['read_only'] = $newPermissions['read_only'];
            }

            // Get highest complexity
            if ($session->get('user-pw_complexity') < (int) $role['complexity']) {
                $session->set('user-pw_complexity', (int) $role['complexity']);
            }
        }

        // Root-level folder creation may also be granted by a role (#5513)
        $session->set('user-can_create_root_folder', getEffectiveRootFolderRight(
            $userInfo['can_create_root_folder'] ?? 0,
            $session->get('user-roles_array')
        ));

        // If permissions were adjusted, update session and prepare DB update
        if ($adjustPermissions) {
            $session->set('user-admin', (int) $userInfo['admin']);
            $session->set('user-manager', (int) $userInfo['gestionnaire']);
            $session->set('user-can_manage_all_users', (int) $userInfo['can_manage_all_users']);
            $session->set('user-read_only', (int) $userInfo['read_only']);
            
            $dbUpdateData = [
                'admin' => $userInfo['admin'],
                'gestionnaire' => $userInfo['gestionnaire'],
                'can_manage_all_users' => $userInfo['can_manage_all_users'],
                'read_only' => $userInfo['read_only'],
            ];
        }
    }
    
    return $dbUpdateData;
}

/**
 * Check if any unsuccessfull login tries exist
 *
 * @param int       $userInfoId
 * @param string    $userInfoLogin
 * @param string    $userInfoLastConnection
 * @param string    $username
 * @param array     $SETTINGS
 * @param string|null $signInMethod Marker kept with the connection log, null for a password sign-in
 * @return array
 */
function handleLoginAttempts(
    $userInfoId,
    $userInfoLogin,
    $userInfoLastConnection,
    $username,
    $SETTINGS,
    ?string $signInMethod = null
) : array
{
    $rows = DB::query(
        'SELECT date
        FROM ' . prefixTable('log_system') . "
        WHERE field_1 = %s
        AND type = 'failed_auth'
        AND label = 'password_is_not_correct'
        AND date >= %s AND date < %s",
        $userInfoLogin,
        $userInfoLastConnection,
        time()
    );
    $arrAttempts = [];
    if (DB::count() > 0) {
        foreach ($rows as $record) {
            array_push(
                $arrAttempts,
                date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], (int) $record['date'])
            );
        }
    }
    

    // Log into DB the user's connection
    if (isKeyExistingAndEqual('log_connections', 1, $SETTINGS) === true) {
        logEvents($SETTINGS, 'user_connection', 'connection', (string) $userInfoId, stripslashes($username), $signInMethod);
    }

    return [
        'attemptsList' => $arrAttempts,
        'attemptsCount' => count($rows),
    ];
}


/**
 * Can you user get logged into main page
 *
 * @param array     $SETTINGS
 * @param int       $userInfoDisabled
 * @param string    $username
 * @param bool      $ldapConnection
 *
 * @return boolean
 */
function canUserGetLog(
    $SETTINGS,
    $userInfoDisabled,
    $username,
    $ldapConnection
) : bool
{
    include_once TEAMPASS_APP . '/sources/main.functions.php';

    if ((int) $userInfoDisabled === 1) {
        return false;
    }

    if (isKeyExistingAndEqual('ldap_mode', 0, $SETTINGS) === true) {
        return true;
    }
    
    if (isKeyExistingAndEqual('ldap_mode', 1, $SETTINGS) === true 
        && (
            ($ldapConnection === true && $username !== 'admin')
            || $username === 'admin'
        )
    ) {
        return true;
    }

    if (isKeyExistingAndEqual('ldap_and_local_authentication', 1, $SETTINGS) === true
        && isset($SETTINGS['ldap_mode']) === true && in_array($SETTINGS['ldap_mode'], ['1', '2']) === true
    ) {
        return true;
    }

    return false;
}

/**
 * 
 * Prepare user keys
 * 
 * @param array $userInfo   User account information
 * @param string $passwordClear
 *
 * @return array
 */
function prepareUserEncryptionKeys($userInfo, $passwordClear, array $SETTINGS = []) : array
{
    $updateData = [];
    if (is_null($userInfo['private_key']) === true || empty($userInfo['private_key']) === true || $userInfo['private_key'] === 'none') {
        // No keys have been generated yet
        // Create them
        $userKeys = generateUserKeys($passwordClear, $SETTINGS);

        $updateData = [
            'public_key' => $userKeys['public_key'],
            'private_key' => $userKeys['private_key'],
        ];

        // Add transparent recovery data if available
        if (isset($userKeys['user_seed'])) {
            $updateData['user_derivation_seed'] = $userKeys['user_seed'];
            $updateData['private_key_backup'] = $userKeys['private_key_backup'];
            $updateData['key_integrity_hash'] = $userKeys['key_integrity_hash'];
            $updateData['last_pw_change'] = time();
        }

        return [
            'public_key' => $userKeys['public_key'],
            'private_key_clear' => $userKeys['private_key_clear'],
            'update_keys_in_db' => $updateData,
        ];
    }

    if ($userInfo['special'] === 'generate-keys') {
        return [
            'public_key' => $userInfo['public_key'],
            'private_key_clear' => '',
            'update_keys_in_db' => [],
        ];
    }

    // User must provide their old LDAP password via the re-encryption modal.
    // Allow login to proceed with an empty private key so the modal is displayed.
    if ($userInfo['special'] === 'recrypt-private-key') {
        return [
            'public_key' => $userInfo['public_key'],
            'private_key_clear' => '',
            'update_keys_in_db' => [],
        ];
    }

    // Don't perform this in case of special login action
    if ($userInfo['special'] === 'otc_is_required_on_next_login' || $userInfo['special'] === 'user_added_from_ad') {
        return [
            'public_key' => $userInfo['public_key'],
            'private_key_clear' => '',
            'update_keys_in_db' => [],
        ];
    }

    // Get encryption version (default to 1 if not set)
    $encryptionVersion = isset($userInfo['encryption_version']) ? (int) $userInfo['encryption_version'] : 1;
    
    // Try to decrypt private key with migration support
    $decryptResult = decryptPrivateKeyWithMigration(
        $passwordClear,
        $userInfo['private_key'],
        (int) $userInfo['id'],
        $encryptionVersion
    );

    // Check for migration errors
    if ($decryptResult['migration_error'] === true) {
        // Decryption failed - try transparent recovery as fallback
        if (!empty($userInfo['user_derivation_seed'])
            && !empty($userInfo['private_key_backup'])) {

            $recovery = attemptTransparentRecovery($userInfo, $passwordClear, $SETTINGS);

            if ($recovery['success']) {
                return [
                    'public_key' => $userInfo['public_key'],
                    'private_key_clear' => $recovery['private_key_clear'],
                    'update_keys_in_db' => [],
                ];
            }
        }

        // A directory account: the directory has just verified this password, so the key is
        // still encrypted with an earlier one. Sign in without the key and ask for that earlier
        // password in the re-encryption dialog, as handleExternalPasswordChange() does after a
        // password change. Throwing left the account with no way out (#5494).
        if (($userInfo['auth_type'] ?? '') === 'ldap') {
            logEvents(
                $SETTINGS,
                'user_connection',
                'ldap_private_key_not_opening',
                (string) $userInfo['id'],
                'User: ' . $userInfo['login'] . ' - manual re-encryption required via modal'
            );

            return [
                'public_key' => $userInfo['public_key'],
                'private_key_clear' => '',
                'update_keys_in_db' => ['special' => 'recrypt-private-key'],
            ];
        }

        // No recovery possible - throw exception to trigger normal error handling
        throw new Exception('Failed to decrypt private key');
    }

    // What phpseclib version is used?
    if ($encryptionVersion !== $decryptResult['version_used']) {
        $updateData['encryption_version'] = $decryptResult['version_used'];
    }

    $privateKeyClear = $decryptResult['private_key_clear'];

    $migrationSuccess = false; // tracks v1→v3 (SHA-1→SHA-256) migration success

    // If migration is needed, perform it now
    if ($decryptResult['needs_migration'] === true) {
        $migrationSuccess = migrateAllUserKeysToV3(
            (int) $userInfo['id'],
            $passwordClear,
            $privateKeyClear,
            $userInfo
        );

        if ($migrationSuccess) {
            // Migration successful - encryption_version updated in DB by migrateAllUserKeysToV3
        }
        // Migration failed but decryption worked, so continue with v1
    }

    // Handle XSS migration: re-encrypt private key with raw password when it was
    // historically encrypted with xss_clean($password) instead of the raw password.
    // When needs_migration is ALSO true, migrateAllUserKeysToV3() above already used
    // the raw $passwordClear + SHA-256, so both issues are fixed in one pass.
    $xssMigrationDone = false;
    if ($decryptResult['needs_xss_migration'] === false) {
        // Key confirmed to use raw password already — nothing to do
        $xssMigrationDone = true;
    } elseif ($decryptResult['needs_xss_migration'] === true && $decryptResult['needs_migration'] === false) {
        // Key uses xss_clean'd password but SHA-256 — re-encrypt with raw password
        try {
            $reEncrypted = \TeampassClasses\CryptoManager\CryptoManager::aesEncrypt(
                base64_decode($privateKeyClear),
                $passwordClear,
                'cbc',
                'sha256'
            );
            $updateData['private_key'] = base64_encode($reEncrypted);
            $xssMigrationDone = true;
        } catch (Exception $e) {
            // Log but do not block login — two-pass decryption will still work next time
            error_log('TEAMPASS XSS Migration Error - User ' . $userInfo['id'] . ' re-encryption failed: ' . $e->getMessage());
        }
    } elseif ($decryptResult['needs_xss_migration'] === true && $decryptResult['needs_migration'] === true) {
        // Both migrations needed — migrateAllUserKeysToV3() above handled both with raw password + SHA-256
        $xssMigrationDone = $migrationSuccess;
    }

    // Update DB flag once key is confirmed to use raw password in AES key derivation.
    // NULL = not yet verified; 1 = confirmed (key uses raw password, xss_clean removed).
    if ($xssMigrationDone) {
        $updateData['private_key_xss_migration'] = 1;
    }

    // AES v2 migration: when authenticated GCM writes are enabled, transparently
    // upgrade a legacy (AES-CBC) private key to the v2 format using the cleartext
    // password available at login. The backup copy stays in the legacy CBC format
    // (attemptTransparentRecovery decrypts it as CBC) and the RSA sharekey layer is
    // unaffected. Routed through update_keys_in_db so the single caller write also
    // refreshes user_private_keys via insertPrivateKeyWithCurrentFlag().
    if (aesV2WriteEnabled() === true
        && $privateKeyClear !== ''
        && strncmp((string) $userInfo['private_key'], 'v2:', 3) !== 0
    ) {
        try {
            $v2PrivateKey = encryptPrivateKey($passwordClear, $privateKeyClear);
            if (strncmp($v2PrivateKey, 'v2:', 3) === 0) {
                $updateData['private_key'] = $v2PrivateKey;
                $updateData['encryption_version'] = 3;
            }
        } catch (RuntimeException $e) {
            // The legacy key stays in place: the migration is retried at the next sign-in
        }
    }

    try {
        // If user has seed but no backup, create it on first successful login
        if (!empty($userInfo['user_derivation_seed']) && empty($userInfo['private_key_backup'])) {
            // Encrypt private key backup (use v3 if migration happened, otherwise v1)
            $backupHashAlgorithm = ($decryptResult['needs_migration'] === true) ? 'sha256' : 'sha1';
            $privateKeyBackup = encryptPrivateKeyBackup(
                base64_decode($privateKeyClear),
                $userInfo['user_derivation_seed'],
                $userInfo['public_key'],
                $SETTINGS,
                $backupHashAlgorithm
            );

            // Generate integrity hash
            $serverSecret = getServerSecret();
            $integrityHash = generateKeyIntegrityHash($userInfo['user_derivation_seed'], $userInfo['public_key'], $serverSecret);

            $updateData['private_key_backup'] = $privateKeyBackup;
            $updateData['key_integrity_hash'] = $integrityHash;
            $updateData['last_pw_change'] = time();
        }

        return [
            'public_key' => $userInfo['public_key'],
            'private_key_clear' => $privateKeyClear,
            'update_keys_in_db' => $updateData,
        ];
    } catch (Exception $e) {
        // Exception during backup creation - log but don't fail login
        error_log('TEAMPASS Error - prepareUserEncryptionKeys backup creation failed: ' . $e->getMessage());
        return [
            'public_key' => $userInfo['public_key'],
            'private_key_clear' => $privateKeyClear,
            'update_keys_in_db' => [],
        ];
    }
}


/**
 * CHECK PASSWORD VALIDITY
 * Don't take into consideration if LDAP in use
 * 
 * @param array $userInfo User account information
 * @param int $numDaysBeforePwExpiration Number of days before password expiration
 * @param int $lastPwChange Last password change
 * @param array $SETTINGS Teampass settings
 *
 * @return array
 */
function checkUserPasswordValidity(array $userInfo, int $numDaysBeforePwExpiration, int $lastPwChange, array $SETTINGS)
{
    if (isKeyExistingAndEqual('ldap_mode', 1, $SETTINGS) === true && $userInfo['auth_type'] !== 'local') {
        return [
            'validite_pw' => true,
            'last_pw_change' => $userInfo['last_pw_change'],
            'user_force_relog' => '',
            'numDaysBeforePwExpiration' => '',
        ];
    }
    
    if (isset($userInfo['last_pw_change']) === true) {
        if ((int) $SETTINGS['pw_life_duration'] === 0) {
            return [
                'validite_pw' => true,
                'last_pw_change' => '',
                'user_force_relog' => 'infinite',
                'numDaysBeforePwExpiration' => '',
            ];
        } elseif ((int) $SETTINGS['pw_life_duration'] > 0) {
            $numDaysBeforePwExpiration = (int) $SETTINGS['pw_life_duration'] - round(
                (mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('y')) - $userInfo['last_pw_change']) / (24 * 60 * 60)
            );
            return [
                'validite_pw' => $numDaysBeforePwExpiration <= 0 ? false : true,
                'last_pw_change' => $userInfo['last_pw_change'],
                'user_force_relog' => 'infinite',
                'numDaysBeforePwExpiration' => (int) $numDaysBeforePwExpiration,
            ];
        } else {
            return [
                'validite_pw' => false,
                'last_pw_change' => '',
                'user_force_relog' => '',
                'numDaysBeforePwExpiration' => '',
            ];
        }
    } else {
        return [
            'validite_pw' => false,
            'last_pw_change' => '',
            'user_force_relog' => '',
            'numDaysBeforePwExpiration' => '',
        ];
    }
}


/**
 * Authenticate a user through AD/LDAP.
 *
 * @param string $username      Username
 * @param array $userInfo       User account information
 * @param string $passwordClear Password
 * @param array $SETTINGS       Teampass settings
 *
 * @return array
 */
function authenticateThroughAD(string $username, array $userInfo, string $passwordClear, array $SETTINGS): array
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    
    try {
        // Get LDAP connection and handler
        $ldapHandler = initializeLdapConnection($SETTINGS);
        
        // Authenticate user
        $authResult = authenticateUser($username, $passwordClear, $ldapHandler, $SETTINGS, $lang);
        if ($authResult['error']) {
            return $authResult;
        }
        
        $userADInfos = $authResult['user_info'];
        
        // Verify account expiration
        if (isAccountExpired($userADInfos)) {
            return [
                'error' => true,
                'message' => $lang->get('error_ad_user_expired'),
            ];
        }

        // Check if login is restricted to a specific LDAP group.
        // Shared with the LDAP page test (ldap.functions.php) so both answer the same way.
        if (ldapUserIsInAllowedLoginGroup($userADInfos, $ldapHandler, $SETTINGS, $username) === false) {
            return [
                'error'   => true,
                'message' => $lang->get('ldap_not_in_allowed_group'),
            ];
        }

        // A known account without a key pair (written into the users table by a directory
        // synchronization, never signed in) is keyed like a new account (#5451). A locked
        // account is refused later in the login: nothing is queued for it.
        $keyPairToGenerate = empty($userInfo['ldap_user_to_be_created']) === true
            && empty($userInfo['id']) === false
            && (int) ($userInfo['disabled'] ?? 0) !== 1
            && userHasNoKeyPair($userInfo) === true;

        // Handle user creation if needed
        if ($userInfo['ldap_user_to_be_created']) {
            $userInfo = handleNewUser($username, $passwordClear, $userADInfos, $userInfo, $SETTINGS, $lang);
        }
        
        // Get and handle user groups.
        // A failed lookup must not be read as "this user has no group": handleUserADGroups()
        // would remove every AD role and silently strip the user's folder access.
        $userGroupsData = getUserADGroups($userADInfos, $ldapHandler, $SETTINGS, $username);
        if ($userGroupsData['error'] === false) {
            handleUserADGroups($username, $userInfo, $userGroupsData['userGroups'], $SETTINGS);
        } else {
            error_log('TEAMPASS LDAP: group membership lookup failed for ' . $username
                . ' — AD roles left unchanged. ' . $userGroupsData['message']);
        }
        
        // Generated once the AD roles are set. The login then stops as for a new account and the
        // user signs in again when the keys are ready. If the generation cannot be queued, the
        // login goes on and prepareUserEncryptionKeys() generates a key pair without sharekeys.
        if ($keyPairToGenerate === true
            && generateKeyPairForLdapUserWithoutKeys((int) $userInfo['id'], $passwordClear, $SETTINGS) === true
        ) {
            $userInfo['has_been_created'] = 1;
            return [
                'error' => false,
                'message' => '',
                'user_info' => $userInfo,
            ];
        }

        // Finalize authentication
        finalizeAuthentication($userInfo, $passwordClear, $SETTINGS);
        
        return [
            'error' => false,
            'message' => '',
            'user_info' => $userInfo,
        ];
        
    } catch (Exception $e) {
        return [
            'error' => true,
            'message' => "Error: " . $e->getMessage(),
        ];
    }
}

/**
 * Handle creation of new user
 * 
 * @param string $username Username
 * @param string $passwordClear Password
 * @param array $userADInfos User AD information
 * @param array $userInfo User information
 * @param array $SETTINGS Teampass settings
 * @param Language $lang Language instance
 * @return array User information
 */
function handleNewUser(string $username, string $passwordClear, array $userADInfos, array $userInfo, array $SETTINGS, Language $lang): array
{
    $userInfo = externalAdCreateUser(
        $username,
        $passwordClear,
        $userADInfos['mail'][0] ?? '',
        $userADInfos['givenname'][0],
        $userADInfos['sn'][0],
        'ldap',
        [],
        $SETTINGS
    );

    handleUserKeys(
        (int) $userInfo['id'],
        $passwordClear,
        (int) ($SETTINGS['maximum_number_of_items_to_treat'] ?? NUMBER_ITEMS_IN_BATCH),
        uniqidReal(20),
        true,
        true,
        true,
        false,
        // Pass the language KEY, not the translated text: the notification is sent later
        // by the background worker, which resolves the TARGET user's language. Translating
        // here would freeze the body in the language of the login page instead.
        'email_body_user_config_2'
    );

    $userInfo['has_been_created'] = 1;
    return $userInfo;
}

/**
 * Generate the keys of an existing LDAP account that has no key pair, as for a new account.
 *
 * Such an account was written into the users table without keys (directory synchronization,
 * legacy 'none' placeholder). A key pair generated alone at login would open nothing: item
 * sharekeys are only distributed to accounts holding a public key, so this account has none.
 * The create_user_keys task builds them, then makes the account usable (#5451).
 *
 * @param int    $userId        Account ID
 * @param string $passwordClear LDAP password, just verified by the bind
 * @param array  $SETTINGS      Teampass settings
 *
 * @return bool True when the generation is queued
 */
function generateKeyPairForLdapUserWithoutKeys(int $userId, string $passwordClear, array $SETTINGS): bool
{
    // Same arguments as handleNewUser()
    $result = prepareExchangedData(
        handleUserKeys(
            $userId,
            $passwordClear,
            (int) ($SETTINGS['maximum_number_of_items_to_treat'] ?? NUMBER_ITEMS_IN_BATCH),
            uniqidReal(20),
            true,
            true,
            true,
            false,
            'email_body_user_config_2'
        ),
        'decode'
    );

    if (is_array($result) === false || ($result['error'] ?? true) !== false) {
        error_log('TEAMPASS LDAP: keys of user ' . $userId . ' (no key pair) not generated: '
            . (is_array($result) === true ? (string) ($result['message'] ?? '') : 'unreadable answer'));
        return false;
    }

    return true;
}

/**
 * Permits to update the user's AD groups with mapping roles
 *
 * @param string $username
 * @param array $userInfo
 * @param array $groups
 * @param array $SETTINGS
 * @return void
 */
function handleUserADGroups(string $username, array $userInfo, array $groups, array $SETTINGS): void
{
    $previousAdRoles = getUserRoles((int) $userInfo['id'], 'ad');

    if (isset($SETTINGS['enable_ad_users_with_ad_groups']) === true && (int) $SETTINGS['enable_ad_users_with_ad_groups'] === 1) {
        // Get user groups from AD
        $user_ad_groups = [];
        
        foreach($groups as $group) {
            // Skip invalid/corrupted group data
            if (empty($group) || !mb_check_encoding($group, 'UTF-8') || !preg_match('/^[\x20-\x7E\x80-\xFF]+$/u', $group)) {
                if (WIP === true) error_log('DEBUG TeamPass - LDAP: Invalid group data detected and skipped: ' . bin2hex($group));
                continue;
            }
            
            // Clean the group string
            $group = trim($group);
            
            // get relation role id for AD group
            $role = DB::queryFirstRow(
                'SELECT lgr.role_id
                FROM ' . prefixTable('ldap_groups_roles') . ' AS lgr
                WHERE lgr.ldap_group_id = %s',
                $group
            );
            if (DB::count() > 0) {
                array_push($user_ad_groups, (int) $role['role_id']); 
            }
        }
        
        // Save AD roles in users_roles table with source='ad'
        if (count($user_ad_groups) > 0) {
            setUserRoles((int) $userInfo['id'], $user_ad_groups, 'ad');
            
            // Update userInfo array for session (format with semicolons for compatibility)
            $userInfo['roles_from_ad_groups'] = implode(';', $user_ad_groups);
        } else {
            // Remove all AD roles
            removeUserRolesBySource((int) $userInfo['id'], 'ad');
            
            $userInfo['roles_from_ad_groups'] = '';
        }
    } else {
        // Delete all user's AD roles
        removeUserRolesBySource((int) $userInfo['id'], 'ad');
        
        $userInfo['roles_from_ad_groups'] = '';
    }

    // The folder tree follows the roles. This runs at every login: keep the cache when nothing changed.
    if (folderCacheSameIds($previousAdRoles, getUserRoles((int) $userInfo['id'], 'ad')) === false) {
        invalidateUserFolderCache([(int) $userInfo['id']]);
    }
}


/**
 * Permits to finalize the authentication process.
 *
 * @param array $userInfo
 * @param string $passwordClear
 * @param array $SETTINGS
 */
function finalizeAuthentication(
    array $userInfo,
    string $passwordClear,
    array $SETTINGS
): void
{
    $passwordManager = new PasswordManager();

    // Migrate password if needed
    $result = $passwordManager->migratePassword(
        $userInfo['pw'],
        $passwordClear,
        (int) $userInfo['id']
    );

    // Check if password in Teampass needs to be synchronized with AD
    // Covers: first login (empty pw), new AD user, or AD password change
    $hashedPassword = $result['hashedPassword'];
    $passwordNeedsSync = empty($userInfo['pw']) === true
        || $userInfo['special'] === 'user_added_from_ad'
        || $passwordManager->verifyPassword($hashedPassword, $passwordClear) === false;

    if ($passwordNeedsSync) {
        // Try transparent recovery to re-encrypt private key with new password
        $recoveryResult = handleExternalPasswordChange(
            (int) $userInfo['id'],
            $passwordClear,
            $userInfo,
            $SETTINGS
        );

        // Update pw hash only on full success. Otherwise it was already updated inside
        // handleExternalPasswordChange(), so the re-encryption modal can verify the new LDAP
        // password against the stored hash.
        if ($recoveryResult['success'] === true) {
            DB::update(
                prefixTable('users'),
                [
                    'pw' => $passwordManager->hashPassword($passwordClear),
                    'otp_provided' => 1,
                    'special' => 'none',
                ],
                'id = %i',
                $userInfo['id']
            );
        }
    }
}

/**
 * Undocumented function.
 *
 * @param string $login          Login
 * @param string $passwordClear  User password in clear
 * @param string $userEmail      User email
 * @param string $userName       User name
 * @param string $userLastname   User lastname
 * @param string $authType       Authentication type
 * @param array  $userGroups     User groups
 * @param array  $SETTINGS       Teampass settings
 * @param string|null $oauth2Identity users.oauth2_identity of an OAuth2 account (ignored otherwise)
 *
 * @return array
 */
function externalAdCreateUser(
    string $login,
    string $passwordClear,
    string $userEmail,
    string $userName,
    string $userLastname,
    string $authType,
    array $userGroups,
    array $SETTINGS,
    ?string $oauth2Identity = null
): array
{
    $session = SessionManager::getSession();

    // Generate user keys pair with transparent recovery support
    $userKeys = generateUserKeys($passwordClear, $SETTINGS);
    
    // Create password hash
    $passwordManager = new PasswordManager();
    $hashedPassword = $passwordManager->hashPassword($passwordClear);
    
    // If any groups provided, add user to them
    $groupIds = oauth2MatchRoleIds($userGroups);
    // Synchronized roles are kept apart from the manual ones, so that a later sign-in can revoke them
    $rolesSource = $authType === 'oauth2' && $groupIds !== [] && (int) ($SETTINGS['oauth2_sync_roles'] ?? 0) === 1
        ? 'oauth2'
        : 'manual';

    // No directory group matched an existing Teampass role: fall back to the role the
    // administrator configured for self-registered OAuth2 users.
    //
    // The test is on the resolved role ids, not on the raw directory groups: a user can
    // belong to groups that simply have no counterpart in Teampass, and that is exactly
    // the case the setting exists for.
    //
    // LDAP must not enter here: it has no equivalent setting and gets its roles from
    // ldap_groups_roles under source 'ad', while handleNewUser() always passes an empty
    // group list — without the guard every LDAP account would inherit the OAuth2 role.
    if ($authType === 'oauth2'
        && empty($groupIds)
        && !empty($SETTINGS['oauth_selfregistered_user_belongs_to_role'])
    ) {
        $groupIds[] = (int) $SETTINGS['oauth_selfregistered_user_belongs_to_role'];
    }
    
    // Mail, name and lastname come straight from the directory and are rendered in the
    // admin screens, so they are neutralized before being stored.
    //
    // htmlspecialchars() rather than FILTER_SANITIZE_FULL_SPECIAL_CHARS: both neutralize
    // the five characters that matter (< > & " '), but the filter also turns every
    // character above U+007F into a named entity, so "Jérôme" would be stored as
    // "J&eacute;r&ocirc;me" and read back literally outside an HTML context (mail bodies,
    // CSV exports). Directory names are full of accents, so fidelity wins here.
    //
    // $login is deliberately left untouched: it already went through
    // FILTER_SANITIZE_FULL_SPECIAL_CHARS in identifyUser() before reaching here, and it is
    // the value getUserCompleteData() matches on at every later login — filtering it a
    // second time would double-encode it and lock the account out.
    $userEmail = (string) filter_var($userEmail, FILTER_SANITIZE_EMAIL);
    $userName = htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    $userLastname = htmlspecialchars($userLastname, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

    // Prepare user data
    $userData = [
        'login' => (string) $login,
        'pw' => (string) $hashedPassword,
        'email' => $userEmail,
        'name' => $userName,
        'lastname' => $userLastname,
        'admin' => '0',
        'gestionnaire' => '0',
        'can_manage_all_users' => '0',
        'personal_folder' => $SETTINGS['enable_pf_feature'] === '1' ? '1' : '0',
        'user_language' => (string) $SETTINGS['default_language'],
        'encrypted_psk' => '',
        'isAdministratedByRole' => $authType === 'ldap' ?
            (isset($SETTINGS['ldap_new_user_is_administrated_by']) === true && empty($SETTINGS['ldap_new_user_is_administrated_by']) === false ? $SETTINGS['ldap_new_user_is_administrated_by'] : 0)
            : (
                $authType === 'oauth2' ?
                (isset($SETTINGS['oauth_new_user_is_administrated_by']) === true && empty($SETTINGS['oauth_new_user_is_administrated_by']) === false ? $SETTINGS['oauth_new_user_is_administrated_by'] : 0)
                : 0
            ),
        'public_key' => $userKeys['public_key'],
        'private_key' => $userKeys['private_key'],
        'special' => 'none',
        'auth_type' => $authType,
        'otp_provided' => '1',
        'is_ready_for_usage' => '0',
        'created_at' => time(),
        'personal_items_migrated' => 1,
        'encryption_version' => 3,
        'phpseclibv3_migration_completed' => 1,
    ];

    // OAuth2 account: bound to the provider identity it was created for
    if ($authType === 'oauth2' && $oauth2Identity !== null && $oauth2Identity !== '') {
        $userData['oauth2_identity'] = $oauth2Identity;
    }

    // Add transparent recovery fields if available
    if (isset($userKeys['user_seed'])) {
        $userData['user_derivation_seed'] = $userKeys['user_seed'];
        $userData['private_key_backup'] = $userKeys['private_key_backup'];
        $userData['key_integrity_hash'] = $userKeys['key_integrity_hash'];
        $userData['last_pw_change'] = time();
    }
    // Insert user in DB
    DB::insert(prefixTable('users'), $userData);
    $newUserId = DB::insertId();

    // Store private key in dedicated table
    insertPrivateKeyWithCurrentFlag($newUserId, $userKeys['private_key']);

    // Add Groups and Roles
    setUserRoles($newUserId, $groupIds, $rolesSource);

    // Create the API key
    DB::insert(
        prefixTable('api'),
        array(
            'type' => 'user',
            'user_id' => $newUserId,
            'value' => encryptUserObjectKey(base64_encode(base64_encode(uniqidReal(39))), $userKeys['public_key']),
            'timestamp' => time(),
            'allowed_folders' => '',
        // Closed unless the administrator opted in for new accounts
        ) + apiNewUserAccess($SETTINGS)
    );

    // Create personnal folder
    if (isKeyExistingAndEqual('enable_pf_feature', 1, $SETTINGS) === true) {
        DB::insert(
            prefixTable('nested_tree'),
            [
                'parent_id' => '0',
                'title' => $newUserId,
                'bloquer_creation' => '0',
                'bloquer_modification' => '0',
                'personal_folder' => '1',
                'categories' => '',
            ]
        );
        // Rebuild tree
        $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
        $tree->rebuild();
    }

    // Prevent PhpSeclibv3 migration on next login
    $session->set('phpseclibv3_migration_started', false);
    $session->set('phpseclibv3_migration_in_progress', false);

    return [
        'error' => false,
        'message' => '',
        'proceedIdentification' => true,
        'user_initial_creation_through_external_ad' => true,
        'id' => $newUserId,
        'oauth2_login_ongoing' => true,
        'pw' => $hashedPassword
    ];
}

/**
 * Undocumented function.
 *
 * @param string                $username     Username
 * @param array                 $userInfo     Result of query
 * @param string|array|resource $dataReceived DataReceived
 * @param array                 $SETTINGS     Teampass settings
 *
 * @return array
 */
function googleMFACheck(string $username, array $userInfo, $dataReceived, array $SETTINGS): array
{
    $session = SessionManager::getSession();    
    $lang = new Language($session->get('user-language') ?? 'english');

    if (
        isset($dataReceived['GACode']) === true
        && empty($dataReceived['GACode']) === false
    ) {
        $sessionAdmin = $session->get('user-admin');
        $sessionUrl = $session->get('user-initial_url');
        $sessionPwdAttempts = $session->get('pwd_attempts');
        // create new instance
        $tfa = new TwoFactorAuth($SETTINGS['ga_website_name']);
        // Init
        $firstTime = [];
        $gaSecret = trim((string) ($userInfo['ga'] ?? ''));
        $gaTemporaryCode = trim((string) ($userInfo['ga_temporary_code'] ?? ''));

        if ($gaSecret === '') {
            return [
                'error' => true,
                'message' => $lang->get('i_need_to_generate_new_ga_code'),
                'proceedIdentification' => false,
                'ga_bad_code' => false,
                'mfa_setup_error' => true,
                'firstTime' => $firstTime,
            ];
        }

        // 2FA enrollment is a small state machine driven by ga_temporary_code:
        //   <temp code>          : the e-mailed code has not been entered yet
        //   'pending_validation' : QR shown, waiting for the first valid TOTP
        //   'done' / 'none'      : enrolled, normal TOTP verification
        if ($gaTemporaryCode !== '' && $gaTemporaryCode !== 'none'
            && $gaTemporaryCode !== 'done' && $gaTemporaryCode !== 'pending_validation'
        ) {
            // STATE 1 - the user must first enter the e-mailed temporary code
            if (hash_equals($gaTemporaryCode, (string) $dataReceived['GACode']) === false) {
                return [
                    'error' => true,
                    'message' => $lang->get('ga_bad_code'),
                    'proceedIdentification' => false,
                    'ga_bad_code' => true,
                    'firstTime' => $firstTime,
                ];
            }

            // Temporary code is correct: display the QR and move to the
            // "pending_validation" state. Enrollment is NOT completed yet - it
            // is finished only once a valid TOTP has been verified (STATE 2).
            // Keeping the user out of the 'done' state until then means the QR
            // can always be re-issued (login-page link / admin), so a failed
            // or missed scan can never lock the user out.
            $proceedIdentification = false;

            // Build the otpauth:// provisioning URI. The QR image is rendered
            // client-side (offline) - no external web service is contacted.
            $new_2fa_qr_text = $tfa->getQRText(
                'Teampass - ' . $username,
                $gaSecret
            );
            DB::update(
                prefixTable('users'),
                [
                    'ga_temporary_code' => 'pending_validation',
                ],
                'id=%i',
                $userInfo['id']
            );
            $firstTime = [
                'value' => '',
                'qr_text' => $new_2fa_qr_text,
                'user_admin' => isset($sessionAdmin) ? (int) $sessionAdmin : '',
                'initial_url' => isset($sessionUrl) === true ? $sessionUrl : '',
                'pwd_attempts' => (int) $sessionPwdAttempts,
                'message' => $lang->get('ga_flash_qr_and_login'),
                'mfaStatus' => 'ga_temporary_code_correct',
            ];
        } elseif ($gaTemporaryCode === 'pending_validation') {
            // STATE 2 - QR has been shown, complete enrollment on the first
            // valid TOTP. While here the user is not yet 'done', so the
            // login-page reset link remains available if the scan failed.
            if ($tfa->verifyCode($gaSecret, (string) $dataReceived['GACode'])) {
                DB::update(
                    prefixTable('users'),
                    [
                        'ga_temporary_code' => 'done',
                    ],
                    'id=%i',
                    $userInfo['id']
                );
                $proceedIdentification = true;
            } else {
                return [
                    'error' => true,
                    'message' => $lang->get('ga_bad_code'),
                    'proceedIdentification' => false,
                    'ga_bad_code' => true,
                    'firstTime' => $firstTime,
                ];
            }
        } else {
            // STATE 3 - 'done' / 'none': normal TOTP verification
            if ($tfa->verifyCode($gaSecret, $dataReceived['GACode'])) {
                $proceedIdentification = true;
            } else {
                return [
                    'error' => true,
                    'message' => $lang->get('ga_bad_code'),
                    'proceedIdentification' => false,
                    'ga_bad_code' => true,
                    'firstTime' => $firstTime,
                ];
            }
        }
    } else {
        return [
            'error' => true,
            'message' => $lang->get('ga_bad_code'),
            'proceedIdentification' => false,
            'ga_bad_code' => true,
            'firstTime' => [],
        ];
    }

    return [
        'error' => false,
        'message' => '',
        'proceedIdentification' => $proceedIdentification,
        'firstTime' => $firstTime,
    ];
}


/**
 * Perform DUO checks
 *
 * @param string $username
 * @param string|array|resource $dataReceived
 * @param array $SETTINGS
 * @return array
 */
function duoMFACheck(
    string $username,
    $dataReceived,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    $sessionPwdAttempts = $session->get('pwd_attempts');
    $saved_state = null !== $session->get('user-duo_state') ? $session->get('user-duo_state') : '';
    $duo_status = null !== $session->get('user-duo_status') ? $session->get('user-duo_status') : '';

    // Ensure state and login are set
    if (
        (empty($saved_state) || empty($dataReceived['login']) || !isset($dataReceived['duo_state']) || empty($dataReceived['duo_state']))
        && $duo_status === 'IN_PROGRESS'
        && $dataReceived['duo_status'] !== 'start_duo_auth'
    ) {
        return [
            'error' => true,
            'message' => $lang->get('duo_no_data'),
            'pwd_attempts' => (int) $sessionPwdAttempts,
            'proceedIdentification' => false,
        ];
    }

    // Ensure state matches from initial request
    if ($duo_status === 'IN_PROGRESS' && $dataReceived['duo_state'] !== $saved_state) {
        $session->set('user-duo_state', '');
        $session->set('user-duo_status', '');

        // We did not received a proper Duo state
        return [
            'error' => true,
            'message' => $lang->get('duo_error_state'),
            'pwd_attempts' => (int) $sessionPwdAttempts,
            'proceedIdentification' => false,
        ];
    }

    return [
        'error' => false,
        'pwd_attempts' => (int) $sessionPwdAttempts,
        'saved_state' => $saved_state,
        'duo_status' => $duo_status,
    ];
}


/**
 * Create the redirect URL or check if the DUO Universal prompt was completed successfully.
 *
 * @param string                $username               Username
 * @param string|array|resource $dataReceived           DataReceived
 * @param int                   $sessionPwdAttempts     Nb of pwd attempts
 * @param string                $saved_state            Saved state
 * @param string                $duo_status             Duo status
 * @param array                 $SETTINGS               Teampass settings
 *
 * @return array
 */
function duoMFAPerform(
    string $username,
    $dataReceived,
    int $sessionPwdAttempts,
    string $saved_state,
    string $duo_status,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    try {
        $duo_client = new Client(
            tpGetSecretSetting($SETTINGS, 'duo_ikey'),
            tpGetSecretSetting($SETTINGS, 'duo_skey'),
            $SETTINGS['duo_host'],
            $SETTINGS['cpassman_url'].'/'.DUO_CALLBACK
        );
    } catch (DuoException $e) {
        return [
            'error' => true,
            'message' => $lang->get('duo_config_error'),
            'debug_message' => $e->getMessage(),
            'pwd_attempts' => (int) $sessionPwdAttempts,
            'proceedIdentification' => false,
        ];
    }
        
    try {
        $duo_error = $lang->get('duo_error_secure');
        $duo_failmode = "none";
        $duo_client->healthCheck();
    } catch (DuoException $e) {
        //Not implemented Duo Failmode in case the Duo services are not available
        /*if ($SETTINGS['duo_failmode'] == "safe") {
            # If we're failing open, errors in 2FA still allow for success
            $duo_error = $lang->get('duo_error_failopen');
            $duo_failmode = "safe";
        } else {
            # Duo has failed and is unavailable, redirect user to the login page
            $duo_error = $lang->get('duo_error_secure');
            $duo_failmode = "secure";
        }*/
        return [
            'error' => true,
            'message' => $duo_error . $lang->get('duo_error_check_config'),
            'pwd_attempts' => (int) $sessionPwdAttempts,
            'debug_message' => $e->getMessage(),
            'proceedIdentification' => false,
        ];
    }
    
    // Check if no one played with the javascript
    if ($duo_status !== 'IN_PROGRESS' && $dataReceived['duo_status'] === 'start_duo_auth') {
        # Create the Duo URL to send the user to
        try {
            $duo_state = $duo_client->generateState();
            $duo_redirect_url = $duo_client->createAuthUrl($username, $duo_state);
        } catch (DuoException $e) {
            return [
                'error' => true,
                'message' => $duo_error . $lang->get('duo_error_url'),
                'pwd_attempts' => (int) $sessionPwdAttempts,
                'debug_message' => $e->getMessage(),
                'proceedIdentification' => false,
            ];
        }
        
        // Somethimes Duo return success but fail to return a URL, double check if the URL has been created
        if (!empty($duo_redirect_url) && filter_var($duo_redirect_url,FILTER_SANITIZE_URL)) {
            // Since Duo Universal requires a redirect, let's store some info when the user get's back after completing the Duo prompt
            $key = hash('sha256', $duo_state);
            $iv = substr(hash('sha256', $duo_state), 0, 16);
            $duo_data = serialize([
                'duo_login' => $username,
                'duo_pwd' => $dataReceived['pw'],
            ]);
            $duo_data_enc = openssl_encrypt($duo_data, 'AES-256-CBC', $key, 0, $iv);
            $session->set('user-duo_state', $duo_state);
            $session->set('user-duo_data', base64_encode($duo_data_enc));
            $session->set('user-duo_status', 'IN_PROGRESS');
            $session->set('user-login', $username);
            
            // If we got here we can reset the password attempts
            $session->set('pwd_attempts', 0);
            
            return [
                'error' => false,
                'message' => '',
                'proceedIdentification' => false,
                'duo_url_ready' => true,
                'duo_redirect_url' => $duo_redirect_url,
                'duo_failmode' => $duo_failmode,
            ];
        } else {
            return [
                'error' => true,
                'message' => $duo_error . $lang->get('duo_error_url'),
                'pwd_attempts' => (int) $sessionPwdAttempts,
                'proceedIdentification' => false,
            ];
        }
    } elseif ($duo_status === 'IN_PROGRESS' && $dataReceived['duo_code'] !== '') {
        try {
            // Check if the Duo code received is valid
            $decoded_token = $duo_client->exchangeAuthorizationCodeFor2FAResult($dataReceived['duo_code'], $username);
        } catch (DuoException $e) {
            return [
                'error' => true,
                'message' => $lang->get('duo_error_decoding'),
                'pwd_attempts' => (int) $sessionPwdAttempts,
                'debug_message' => $e->getMessage(),
                'proceedIdentification' => false,
            ];
        }
        // return the response (which should be the user name)
        if ($decoded_token['preferred_username'] === $username) {
            $session->set('user-duo_status', 'COMPLET');
            $session->set('user-duo_state','');
            $session->set('user-duo_data','');
            $session->set('user-login', $username);

            return [
                'error' => false,
                'message' => '',
                'proceedIdentification' => true,
                'authenticated_username' => $decoded_token['preferred_username']
            ];
        } else {
            // Something wrong, username from the original Duo request is different than the one received now
            $session->set('user-duo_status','');
            $session->set('user-duo_state','');
            $session->set('user-duo_data','');

            return [
                'error' => true,
                'message' => $lang->get('duo_login_mismatch'),
                'pwd_attempts' => (int) $sessionPwdAttempts,
                'proceedIdentification' => false,
            ];
        }
    }
    // If we are here something wrong
    $session->set('user-duo_status','');
    $session->set('user-duo_state','');
    $session->set('user-duo_data','');
    return [
        'error' => true,
        'message' => $lang->get('duo_login_mismatch'),
        'pwd_attempts' => (int) $sessionPwdAttempts,
        'proceedIdentification' => false,
    ];
}

/**
 * Undocumented function.
 *
 * @param string                $passwordClear Password in clear
 * @param array|string          $userInfo      Array of user data
 *
 * @return array
 */
function checkCredentials($passwordClear, $userInfo): array
{
    $passwordManager = new PasswordManager();
    $passwordSanitized = (string) filter_var($passwordClear, FILTER_SANITIZE_FULL_SPECIAL_CHARS);

    // Strategy 1: Try with raw password (new behavior, correct way)
    // Migrate password if needed. A legacy bcrypt hash is also matched on its 3.0.x
    // sanitized form, and is always re-hashed with the raw password (issue #5389).
    $result = $passwordManager->migratePassword(
        $userInfo['pw'],
        $passwordClear,
        (int) $userInfo['id'],
        (bool) $userInfo['admin']
    );

    if ($result['status'] === true && $passwordManager->verifyPassword($result['hashedPassword'], $passwordClear) === true) {
        if ($result['migratedUser'] === false) {
            // Password is correct with raw password (new behavior)
            return [
                'authenticated' => true,
            ];
        }

        // Non-admins received a new key pair from handleUserKeys(), protected by the raw
        // password: the user data loaded by the caller no longer matches the database.
        if ((bool) $userInfo['admin'] === false) {
            return [
                'authenticated' => true,
                'user_keys_regenerated' => true,
            ];
        }

        // Admins keep their key pair, still encrypted with the 3.0.x sanitized password
        if ($result['legacySanitized'] === true) {
            return migratePrivateKeyFromSanitizedPassword($passwordClear, $passwordSanitized, $userInfo);
        }

        return [
            'authenticated' => true,
        ];
    }

    // Strategy 2: Try with sanitized password (legacy behavior for backward compatibility)
    // This handles users who registered before fix 3.1.5.10

    // Only try sanitized version if it's different from the raw password
    if ($passwordSanitized !== $passwordClear) {
        $resultSanitized = $passwordManager->migratePassword(
            $userInfo['pw'],
            $passwordSanitized,
            (int) $userInfo['id'],
            (bool) $userInfo['admin']
        );

        if ($resultSanitized['status'] === true && $passwordManager->verifyPassword($resultSanitized['hashedPassword'], $passwordSanitized) === true) {
            // Password is correct with sanitized password (legacy behavior)
            // This means the user's hash in DB was created with the sanitized version
            // We need to MIGRATE: re-hash the RAW password and save it
            DB::update(
                prefixTable('users'),
                [
                    'pw' => $passwordManager->hashPassword($passwordClear),
                ],
                'id = %i',
                $userInfo['id']
            );

            return migratePrivateKeyFromSanitizedPassword($passwordClear, $passwordSanitized, $userInfo);
        }
    }

    // Password is not correct with either method
    return [
        'authenticated' => false,
    ];
}

/**
 * Finish the migration of a user whose password was hashed in its sanitized form:
 * re-encrypt the private key with the raw password, which every later login will send.
 *
 * The key is written to user_private_keys too: the login reads it from there, so a key
 * re-encrypted in the users table only would fail again on the next login.
 *
 * @param string $passwordClear     Raw password supplied at login
 * @param string $passwordSanitized FILTER_SANITIZE_FULL_SPECIAL_CHARS form of the password
 * @param array  $userInfo          User data, as loaded before the migration
 *
 * @return array Same shape as checkCredentials(); private_key_reencrypted only when a key was re-encrypted
 */
function migratePrivateKeyFromSanitizedPassword(string $passwordClear, string $passwordSanitized, array $userInfo): array
{
    $configManager = new ConfigManager();
    logEvents(
        $configManager->getAllSettings(),
        'user_password',
        'password_migrated_from_sanitized',
        (string) $userInfo['id'],
        stripslashes($userInfo['login'] ?? ''),
        ''
    );

    // No key yet: prepareUserEncryptionKeys() generates one with the raw password
    $privateKey = (string) ($userInfo['private_key'] ?? '');
    if ($privateKey === '' || $privateKey === 'none') {
        return [
            'authenticated' => true,
        ];
    }

    // Never write a key that could not be decrypted: it would replace the only copy
    $privateKeyClear = decryptPrivateKey($passwordSanitized, $privateKey);
    if ($privateKeyClear === '') {
        return [
            'authenticated' => true,
        ];
    }

    // Write only a key that opens again with the new password
    try {
        $newUserPrivateKey = encryptPrivateKey($passwordClear, $privateKeyClear);
    } catch (RuntimeException $e) {
        return [
            'authenticated' => true,
        ];
    }
    if (decryptPrivateKey($passwordClear, $newUserPrivateKey) !== $privateKeyClear) {
        return [
            'authenticated' => true,
        ];
    }

    DB::update(
        prefixTable('users'),
        [
            'private_key' => $newUserPrivateKey,
        ],
        'id = %i',
        $userInfo['id']
    );
    insertPrivateKeyWithCurrentFlag((int) $userInfo['id'], $newUserPrivateKey);

    return [
        'authenticated' => true,
        'password_migrated' => true,
        'private_key_reencrypted' => $newUserPrivateKey,
    ];
}

/**
 * Reload the user data from the database during the login, with the values
 * getUserCompleteData() does not return.
 *
 * @param string $username     User login
 * @param array  $dataReceived Data posted by the login form
 * @param array  $SETTINGS     Teampass settings
 *
 * @return array|null The refreshed user data, or null when the user could not be reloaded
 */
function identifyReloadUserInfo(string $username, array $dataReceived, array $SETTINGS): ?array
{
    $refreshedUserInfo = getUserCompleteData($username);
    if ($refreshedUserInfo === null || empty($refreshedUserInfo)) {
        return null;
    }

    $userInfo = $refreshedUserInfo + $dataReceived;
    // Re-compute mfa_auth_requested_roles in case it was updated during the LDAP checks
    // (the AD group mapping has just been synchronized into roles_from_ad_groups)
    $userInfo['mfa_auth_requested_roles'] = userMfaRequestedByRoles($SETTINGS, $userInfo);
    // Re-add session-derived flags that getUserCompleteData() does not return.
    // oauth2_login_ongoing is computed from the PHP session (not stored in DB), so it
    // must be re-injected after every DB reload; otherwise shouldUserAuthWithOauth2()
    // treats the request as a plain-password attempt and returns error_bad_credentials
    // for any user whose auth_type is 'oauth2'.
    // The flag is honored only when the submitted login matches the authenticated
    // OAuth2 subject stored in session, otherwise it could be replayed against any
    // account (GHSA-2mvr-v9w8-34c7).
    $userInfo['oauth2_login_ongoing'] = isOauth2LoginBoundToUser($username);

    return $userInfo;
}

/**
 * Undocumented function.
 *
 * @param bool   $enabled text1
 * @param string $dbgFile text2
 * @param string $text    text3
 */
function debugIdentify(bool $enabled, string $dbgFile, string $text): void
{
    if ($enabled === true) {
        $fp = fopen($dbgFile, 'a');
        if ($fp !== false) {
            fwrite(
                $fp,
                $text
            );
        }
    }
}



/**
 * Credentials to verify: those of the form or, when it sent no password and the setting allows
 * it, those the web server received.
 *
 * @param array<string, mixed> $SETTINGS          TeamPass settings
 * @param string               $serverPHPAuthUser User name of the HTTP authentication
 * @param string               $serverPHPAuthPw   Password of the HTTP authentication
 * @param string               $userPassword      Password sent by the login page
 * @param string               $userLogin         Login sent by the login page
 *
 * @return array{username: string, passwordClear: string}
 */
function identifyGetUserCredentials(
    array $SETTINGS,
    string $serverPHPAuthUser,
    string $serverPHPAuthPw,
    string $userPassword,
    string $userLogin
): array
{
    if ($userPassword === ''
        && httpRequestLoginIsActive($SETTINGS, $serverPHPAuthUser, $serverPHPAuthPw) === true
    ) {
        return [
            'username' => (string) filter_var(httpRequestLoginUsername($serverPHPAuthUser), FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'passwordClear' => $serverPHPAuthPw
        ];
    }

    return [
        'username' => $userLogin,
        'passwordClear' => $userPassword
    ];
}


class initialChecks {
    // Properties
    public $login;

    /**
     * Check if the user or his IP address is blocked due to a high number of
     * failed attempts.
     * 
     * @param string $username - The login tried to login.
     * @param string $ip - The remote address of the user.
     */
    public function isTooManyPasswordAttempts($username, $ip) {

        // Check for existing lock
        $unlock_at = getAuthenticationLockUntil((string) $username, (string) $ip);

        // Account or remote address locked
        if ($unlock_at !== null) {
            throw new Exception($unlock_at);
        }
    }

    public function getUserInfo($login, $enable_ad_user_auto_creation, $oauth2_enabled) {
        $session = SessionManager::getSession();
    
        // Get user info from DB with all related data
        $data = getUserCompleteData($login);
        
        $dataUserCount = DB::count();
        
        // User doesn't exist then return error
        // Except if user creation from LDAP is enabled
        if (
            $dataUserCount === 0
            && !filter_var($enable_ad_user_auto_creation, FILTER_VALIDATE_BOOLEAN) 
            && !filter_var($oauth2_enabled, FILTER_VALIDATE_BOOLEAN)
        ) {
            throw new Exception("error");
        }

        // A deleted account kept under "<login>_deleted_<time>" explains why the login is
        // unknown, and stops LDAP or OAuth2 from creating a new account in its place. It says
        // nothing about an active account holding the login again (re-created by an
        // administrator; restore_user refuses to restore over it), which must still sign in.
        if ($dataUserCount === 0) {
            DB::queryFirstRow(
                'SELECT id, login
                FROM ' . prefixTable('users') . '
                WHERE login LIKE %s AND deleted_at IS NOT NULL',
                $login . '_deleted_%'
            );

            if (DB::count() > 0) {
                throw new Exception("error_user_deleted_exists");
            }
        }

        // We cannot create a user with LDAP if the OAuth2 login is ongoing.
        // The flag is honored only when the submitted login matches the authenticated
        // OAuth2 subject stored in session, otherwise it could be replayed against any
        // account or drive an unintended user creation (GHSA-2mvr-v9w8-34c7).
        $data['oauth2_login_ongoing'] = isOauth2LoginBoundToUser((string) $login);
    
        $data['ldap_user_to_be_created'] = (
            filter_var($enable_ad_user_auto_creation, FILTER_VALIDATE_BOOLEAN) &&
            $dataUserCount === 0 &&
            !$data['oauth2_login_ongoing']
        );
        $data['oauth2_user_not_exists'] = (
            filter_var($oauth2_enabled, FILTER_VALIDATE_BOOLEAN) &&
            $dataUserCount === 0 &&
            $data['oauth2_login_ongoing']
        );

        // For a new OAuth2 user, inject profile fields (name, email, groups) from the
        // OAuth2 session into $data so that externalAdCreateUser() can store them.
        // Without this, name/lastname/email remain empty in teampass_users and the
        // confirmation email is never sent (UserHandlerTrait checks !empty(email)).
        if ($data['oauth2_user_not_exists'] === true) {
            $oauth2SessionInfo = $session->get('userOauth2Info') ?? [];
            foreach (['mail', 'givenName', 'givenname', 'surname', 'displayName', 'groups', 'userPrincipalName'] as $field) {
                if (isset($oauth2SessionInfo[$field])) {
                    $data[$field] = $oauth2SessionInfo[$field];
                }
            }
            // Azure AD sometimes returns null for 'mail' (accounts without a dedicated mailbox).
            // Fall back to userPrincipalName so the confirmation email can still be sent.
            if (empty($data['mail']) && !empty($data['userPrincipalName'])) {
                $data['mail'] = $data['userPrincipalName'];
            }
        }

        return $data;
    }

    public function isMaintenanceModeEnabled($maintenance_mode, $user_admin) {
        if ((int) $maintenance_mode === 1 && (int) $user_admin === 0) {
            throw new Exception(
                "error" 
            );
        }
    }

    public function is2faCodeRequired(
        $yubico,
        $ga,
        $duo,
        $admin,
        $adminMfaRequired,
        $mfa,
        $userMfaSelection,
        $userMfaEnabled
    ) {
        if (
            (empty($userMfaSelection) === true &&
            isOneVarOfArrayEqualToValue(
                [
                    (int) $yubico,
                    (int) $ga,
                    (int) $duo
                ],
                1
            ) === true)
            && (((int) $admin !== 1 && (int) $userMfaEnabled === 1) || ((int) $adminMfaRequired === 1 && (int) $admin === 1))
            && $mfa === true
        ) {
            throw new Exception(
                "error" 
            );
        }
    }

    public function isInstallFolderPresent($admin, $install_folder) {
        if ((int) $admin === 1 && is_dir($install_folder) === true) {
            throw new Exception(
                "error" 
            );
        }
    }
}


/**
 * Permit to get info about user before auth step
 *
 * @param array $SETTINGS
 * @param integer $sessionPwdAttempts
 * @param string $username
 * @param integer $sessionAdmin
 * @param string $sessionUrl
 * @param string $user2faSelection
 * @return array
 */
function identifyDoInitialChecks(
    $SETTINGS,
    int $sessionPwdAttempts,
    string $username,
    int $sessionAdmin,
    string $sessionUrl,
    string $user2faSelection
): array
{
    $session = SessionManager::getSession();
    $checks = new initialChecks();
    $enableAdUserAutoCreation = $SETTINGS['enable_ad_user_auto_creation'] ?? false;
    $oauth2Enabled = $SETTINGS['oauth2_enabled'] ?? false;
    $lang = new Language($session->get('user-language') ?? 'english');

    // Pending database upgrade: refuse every sign-in path (form, OAuth2, passkey) before
    // anything reads tables whose schema may not match the code yet. The login page only
    // disables its own button, which the OAuth2 callback and the passkey button never use.
    if (upgradeRequired() === true) {
        return [
            'error' => true,
            'skip_anti_bruteforce' => true,
            'array' => [
                'value' => '',
                'error' => true,
                'message' => $lang->get('upgrade_requested') . ' ' . $lang->get('upgrade_requested_more'),
            ]
        ];
    }

    // Brute force management
    try {
        $checks->isTooManyPasswordAttempts($username, getClientIpServer());
    } catch (Exception $e) {
        $session->set('userOauth2Info', '');
        logEvents($SETTINGS, 'failed_auth', 'bruteforce_account_locked', '', stripslashes($username), stripslashes($username));
        return [
            'error' => true,
            'skip_anti_bruteforce' => true,
            'array' => [
                'value' => 'bruteforce_wait',
                'error' => true,
                'message' => $lang->get('bruteforce_wait') . (string) $e->getMessage(),
            ]
        ];
    }

    // Check if user exists
    try {
        $userInfo = $checks->getUserInfo($username, $enableAdUserAutoCreation, $oauth2Enabled);
    } catch (Exception $e) {
        logEvents($SETTINGS, 'failed_auth', 'user_not_exists', '', stripslashes($username), stripslashes($username));
        return [
            'error' => true,
            'array' => [
                'error' => true,
                'message' => $e->getMessage() === 'error_user_deleted_exists' ? $lang->get('error_user_deleted_exists') : $lang->get('error_bad_credentials'),
            ]
        ];
    }

    // Manage Maintenance mode
    try {
        $checks->isMaintenanceModeEnabled(
            $SETTINGS['maintenance_mode'],
            $userInfo['admin']
        );
    } catch (Exception $e) {
        return [
            'error' => true,
            'skip_anti_bruteforce' => true,
            'array' => [
                'value' => '',
                'error' => 'maintenance_mode_enabled',
                'message' => '',
            ]
        ];
    }
    
    // user should use MFA?
    $userInfo['mfa_auth_requested_roles'] = userMfaRequestedByRoles($SETTINGS, $userInfo);

    // If admin user then check if folder install exists
    // if yes then refuse connection
    try {
        $checks->isInstallFolderPresent(
            $userInfo['admin'],
            '../install'
        );
    } catch (Exception $e) {
        return [
            'error' => true,
            'array' => [
                'value' => '',
                'user_admin' => $sessionAdmin,
                'initial_url' => $sessionUrl,
                'pwd_attempts' => (int) $sessionPwdAttempts,
                'error' => true,
                'message' => $lang->get('remove_install_folder'),
            ]
        ];
    }

    // Check if  migration of password hash has previously failed
    //cleanFailedAuthRecords($userInfo);

    // Return some usefull information about user
    return [
        'error' => false,
        'user_mfa_mode' => $user2faSelection,
        'userInfo' => $userInfo,
    ];
}

function cleanFailedAuthRecords(array $userInfo) : void
{
    // Clean previous failed attempts
    $failedTasks = DB::query(
        'SELECT increment_id
        FROM ' . prefixTable('background_tasks') . '
        WHERE process_type = %s
        AND JSON_EXTRACT(arguments, "$.new_user_id") = %i
        AND status = %s',
        'create_user_keys',
        $userInfo['id'],
        'failed'
    );

    // Supprimer chaque tâche échouée et ses sous-tâches
    foreach ($failedTasks as $task) {
        $incrementId = $task['increment_id'];

        // Supprimer les sous-tâches associées
        DB::delete(
            prefixTable('background_subtasks'),
            'sub_task_in_progress = %i',
            $incrementId
        );

        // Supprimer la tâche principale
        DB::delete(
            prefixTable('background_tasks'),
            'increment_id = %i',
            $incrementId
        );
    }
}

function identifyDoLDAPChecks(
    $SETTINGS,
    $userInfo,
    string $username,
    string $passwordClear,
    int $sessionAdmin,
    string $sessionUrl,
    int $sessionPwdAttempts
): array
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    // Prepare LDAP connection if set up
    if ((int) $SETTINGS['ldap_mode'] === 1
        && $username !== 'admin'
        && ((string) $userInfo['auth_type'] === 'ldap' || $userInfo['ldap_user_to_be_created'] === true)
    ) {
        $retLDAP = authenticateThroughAD(
            $username,
            $userInfo,
            $passwordClear,
            $SETTINGS
        );
        if ($retLDAP['error'] === true) {
            // Use specific message if available (e.g. private key decryption failure)
            $errorMessage = !empty($retLDAP['message']) && strpos($retLDAP['message'], 'Failed to decrypt private key') !== false
                ? $lang->get('private_key_decryption_failed')
                : $lang->get('error_bad_credentials');
            return [
                'error' => true,
                'array' => [
                    'value' => '',
                    'user_admin' => $sessionAdmin,
                    'initial_url' => $sessionUrl,
                    'pwd_attempts' => (int) $sessionPwdAttempts,
                    'error' => true,
                    'message' => $errorMessage,
                    'primary_auth_failed' => true,
                ]
            ];
        }
        return [
            'error' => false,
            'retLDAP' => $retLDAP,
            'ldapConnection' => true,
            'userPasswordVerified' => true,
        ];
    }

    // return if no addmin
    return [
        'error' => false,
        'retLDAP' => [],
        'ldapConnection' => false,
        'userPasswordVerified' => false,
    ];
}


/**
 * Return the TeamPass login bound to the current OAuth2 session subject.
 *
 * The authenticated OAuth2 identity is asserted by the provider (not the client)
 * and stored in the PHP session as 'userPrincipalName'. TeamPass derives the local
 * login from the part before '@', mirroring includes/core/login.php. Returns an
 * empty string when no OAuth2 round-trip is in progress or no subject is available.
 *
 * @return string Canonical login of the OAuth2 subject, or '' when none.
 */
function oauth2SessionSubjectLogin(): string
{
    $session = SessionManager::getSession();
    $oauth2Info = $session->get('userOauth2Info');

    if (is_array($oauth2Info) === false
        || filter_var($oauth2Info['oauth2LoginOngoing'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true
    ) {
        return '';
    }

    $subject = (string) ($oauth2Info['userPrincipalName'] ?? '');
    if ($subject === '') {
        return '';
    }

    // Use the local part before '@' when present (Azure UPN / email),
    // otherwise the full identifier (e.g. Keycloak preferred_username).
    $localPart = strstr($subject, '@', true);
    return $localPart === false ? $subject : $localPart;
}

/**
 * Check that the submitted login matches the authenticated OAuth2 session subject.
 *
 * Prevents an attacker who completed an OAuth2 round-trip as themselves from
 * replaying the 'oauth2LoginOngoing' session flag against another user's login
 * (GHSA-2mvr-v9w8-34c7). The 'oauth2_login_ongoing' flag must only ever be honored
 * when its authenticated subject is the very account being authenticated.
 * Comparison is case-insensitive and trimmed.
 *
 * @param string $submittedLogin Login submitted on the primary login form.
 * @return bool True only when an OAuth2 round-trip is in progress AND its subject
 *              matches the submitted login.
 */
function isOauth2LoginBoundToUser(string $submittedLogin): bool
{
    $subjectLogin = oauth2SessionSubjectLogin();
    if ($subjectLogin === '') {
        return false;
    }

    return strcasecmp(trim($submittedLogin), trim($subjectLogin)) === 0;
}

/**
 * Return the fingerprint of the identity the OAuth2 provider asserted in this session.
 *
 * Computed from identityIssuer/identitySubject, which OAuth2Controller::callback() wrote
 * from the provider answer: the browser never supplies them.
 *
 * @return string users.oauth2_identity value, or '' when no OAuth2 round-trip is in progress
 */
function oauth2SessionIdentity(): string
{
    $oauth2Info = SessionManager::getSession()->get('userOauth2Info');
    if (is_array($oauth2Info) === false
        || filter_var($oauth2Info['oauth2LoginOngoing'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true
    ) {
        return '';
    }

    return oauth2IdentityFromSessionInfo($oauth2Info);
}

/**
 * Return the groups the OAuth2 provider sent for the user signing in.
 *
 * Read from the provider answer OAuth2Controller::callback() stored in the session, never from
 * the login form: the browser posts the same answer back and could add groups to it.
 *
 * @return array<int, mixed> {id, displayName} entries; [] when no OAuth2 round-trip is in progress
 */
function oauth2SessionGroups(): array
{
    $oauth2Info = SessionManager::getSession()->get('userOauth2Info');
    if (is_array($oauth2Info) === false
        || filter_var($oauth2Info['oauth2LoginOngoing'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true
        || is_array($oauth2Info['groups'] ?? null) === false
    ) {
        return [];
    }

    return array_values($oauth2Info['groups']);
}

/**
 * Roles named after the groups of a provider answer.
 *
 * @param array<int, mixed> $groups {id, displayName} entries
 *
 * @return array<int, int> Role ids, without duplicates
 */
function oauth2MatchRoleIds(array $groups): array
{
    $roleIds = [];
    foreach ($groups as $group) {
        // Role titles are stored entity-encoded: look up the encoded name as well
        $titles = oauth2RoleTitleCandidates(is_array($group) === true ? ($group['displayName'] ?? null) : null);
        if ($titles === []) {
            continue;
        }

        $roleId = DB::queryFirstField(
            'SELECT id
            FROM ' . prefixTable('roles_title') . '
            WHERE title IN %ls',
            $titles
        );
        if ($roleId !== null) {
            $roleIds[] = (int) $roleId;
        }
    }

    return array_values(array_unique($roleIds));
}

/**
 * Take the groups of the provider answer out of the session, so that they are used only once.
 *
 * The rest of the answer is kept: the key password is derived from it after the sign-in.
 *
 * @return array<int, mixed>|null See oauth2FreshGroups()
 */
function oauth2TakeSessionGroups(): ?array
{
    $session = SessionManager::getSession();
    $oauth2Info = $session->get('userOauth2Info');
    $groups = oauth2FreshGroups($oauth2Info, time());
    if (is_array($oauth2Info) === true) {
        unset($oauth2Info['groups']);
        $session->set('userOauth2Info', $oauth2Info);
    }

    return $groups;
}

/**
 * Align the roles of source 'oauth2' with the groups the provider just returned (#5518).
 *
 * Called only once the provider authenticated the user and the account is known to be theirs.
 * Manual and LDAP roles are never touched. See oauth2SyncedRoleIds() for the rule.
 *
 * @param array  $userInfo Account signing in
 * @param string $username Submitted login
 * @param array  $SETTINGS Teampass settings
 *
 * @return array $userInfo with its current roles_from_ad_groups
 */
function oauth2SyncUserRoles(array $userInfo, string $username, array $SETTINGS): array
{
    $userId = (int) ($userInfo['id'] ?? 0);
    if ($userId === 0 || isOauth2LoginBoundToUser($username) === false) {
        return $userInfo;
    }

    $syncEnabled = (int) ($SETTINGS['oauth2_sync_roles'] ?? 0) === 1;
    $groups = oauth2TakeSessionGroups();
    if ($groups === null) {
        // Already used (MFA step of the same sign-in) or too old: the stored roles stay as they are
        if ($syncEnabled === true) {
            return $userInfo;
        }
        $groups = [];
    }
    $groupsReadable = oauth2GroupNamesAreReadable($groups);
    if ($syncEnabled === true && $groupsReadable === false) {
        error_log('TEAMPASS OAuth2 - some groups of user ' . $userId . ' have no readable name (Group.Read.All permission?): no role revoked');
    }

    $currentRoleIds = getUserRoles($userId, 'oauth2');
    $roleIds = oauth2SyncedRoleIds(
        $syncEnabled,
        $currentRoleIds,
        $syncEnabled === true
            ? oauth2MatchRoleIds(oauth2GroupsForRoleMatching(
                oauth2ParseAllowedGroups((string) ($SETTINGS['oauth_self_register_groups'] ?? '')),
                $groups
            ))
            : [],
        $groupsReadable
    );

    // This runs at every sign-in: nothing is written when nothing changed
    if (folderCacheSameIds($currentRoleIds, $roleIds) === true) {
        return $userInfo;
    }

    setUserRoles($userId, $roleIds, 'oauth2');
    invalidateUserFolderCache([$userId]);
    logEvents($SETTINGS, 'user_mngt', 'at_user_oauth2_roles_synced', (string) $userId, stripslashes($username), (string) $userId);

    $userInfo['roles_from_ad_groups'] = implode(';', array_unique(array_merge(getUserRoles($userId, 'ad'), $roleIds)));

    return $userInfo;
}

/**
 * Return the login of the account, other than $exceptUserId, already bound to an identity.
 *
 * Deleted accounts count: restoring one must give it back its identity.
 *
 * @param string $identity     users.oauth2_identity value
 * @param int    $exceptUserId Account being signed in (0 for an account to create)
 *
 * @return string The login of the other account, or '' when none holds the identity
 */
function oauth2IdentityBoundElsewhere(string $identity, int $exceptUserId): string
{
    $other = DB::queryFirstRow(
        'SELECT login FROM ' . prefixTable('users') . ' WHERE oauth2_identity = %s AND id <> %i',
        $identity,
        $exceptUserId
    );

    return is_array($other) === true ? (string) $other['login'] : '';
}

/**
 * Check the account an OAuth2 sign-in matched by login against the provider identity.
 *
 * Read-only: an account that is not bound yet is bound by oauth2PersistSessionIdentity()
 * once the whole sign-in (MFA included) has succeeded, so a sign-in stopped by MFA leaves
 * no binding behind. Every refusal is written to the system log with its reason.
 *
 * @param array  $SETTINGS Teampass settings
 * @param array  $userInfo Users row of the account (auth_type, oauth2_identity, id)
 * @param string $username Submitted login
 *
 * @return string '' when the sign-in may go on, else the language key explaining the refusal
 */
function oauth2CheckAccountIdentity(array $SETTINGS, array $userInfo, string $username): string
{
    $sessionIdentity = oauth2SessionIdentity();
    $decision = oauth2IdentityDecision(
        $userInfo,
        $sessionIdentity,
        (int) ($SETTINGS['oauth2_link_existing_accounts'] ?? 0) === 1
    );

    $refusalKey = oauth2IdentityRefusalKey($decision);
    $logDetail = stripslashes($username);
    if ($refusalKey === '' && $decision === 'bind') {
        // The identity may already belong to another account (e.g. its UPN was renamed)
        $boundLogin = oauth2IdentityBoundElsewhere($sessionIdentity, (int) $userInfo['id']);
        if ($boundLogin !== '') {
            $refusalKey = 'oauth2_identity_already_bound';
            $logDetail .= ' | bound to: ' . $boundLogin;
        }
    }

    if ($refusalKey !== '') {
        // log_system.field_1 is a VARCHAR(250)
        logEvents($SETTINGS, 'failed_auth', $refusalKey, '', stripslashes($username), mb_substr($logDetail, 0, 250));
    }

    return $refusalKey;
}

/**
 * Bind the account to the OAuth2 identity of this session, once the sign-in has succeeded.
 *
 * Only an OAuth2 account that is not bound yet is written: oauth2CheckAccountIdentity()
 * already refused every other case earlier in the same sign-in. A concurrent sign-in that
 * bound the identity first makes the UNIQUE key reject the write; the account then stays
 * unbound and the next sign-in decides again.
 *
 * @param array  $SETTINGS Teampass settings
 * @param int    $userId   Account signed in
 * @param string $username Submitted login
 *
 * @return void
 */
function oauth2PersistSessionIdentity(array $SETTINGS, int $userId, string $username): void
{
    if ($username === 'admin' || isOauth2LoginBoundToUser($username) === false) {
        return;
    }

    $identity = oauth2SessionIdentity();
    if ($identity === '') {
        return;
    }

    try {
        DB::update(
            prefixTable('users'),
            ['oauth2_identity' => $identity],
            'id = %i AND oauth2_identity IS NULL AND auth_type = %s',
            $userId,
            'oauth2'
        );
        $bound = DB::affectedRows() > 0;
    } catch (Exception $e) {
        error_log('TEAMPASS OAuth2 - identity binding of user ' . $userId . ' failed: ' . $e->getMessage());
        $bound = false;
    }

    if ($bound === true) {
        logEvents($SETTINGS, 'user_mngt', 'at_user_oauth2_identity_bound', (string) $userId, stripslashes($username), (string) $userId);
    }
}

/**
 * Finish key setup for an imported OAuth2 account once sign-in, including MFA, succeeds.
 *
 * Keep the RSA pair so that the sharekeys already distributed by the import remain valid.
 * Recheck the account under a lock to serialize two first sign-ins and avoid racing a reset.
 *
 * @param array<string, mixed> $userInfo Account loaded and authenticated by the sign-in
 * @param string $username Login bound to the provider session
 * @param string $passwordClear Key password derived from the authenticated provider session
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @return array<string, mixed>|null Updated account fields, including a pending task ID if
 *                                 distribution must finish before sign-in, or null on failure
 */
function completeImportedOauth2KeySetup(array $userInfo, string $username, string $passwordClear, array $SETTINGS): ?array
{
    $identity = oauth2SessionIdentity();
    if ($passwordClear === '' || $identity === '' || (int) ($SETTINGS['oauth2_enabled'] ?? 0) !== 1
        || isOauth2LoginBoundToUser($username) === false
    ) {
        return null;
    }

    $userId = (int) $userInfo['id'];
    $rewrapped = false;
    $integrityFailed = false;
    DB::startTransaction();
    try {
        $account = DB::queryFirstRow(
            'SELECT * FROM ' . prefixTable('users') . ' WHERE id = %i AND deleted_at IS NULL FOR UPDATE',
            $userId
        );
        if ($account === null || (int) $account['disabled'] === 1
            || $account['auth_type'] !== 'oauth2' || $account['login'] !== $userInfo['login']
            || oauth2AccountIsReserved($username, $account, teampassGetSystemAccountIds())
        ) {
            DB::rollback();
            return null;
        }

        $decision = oauth2IdentityDecision($account, $identity, false);
        $boundLogin = $decision === 'bind' ? oauth2IdentityBoundElsewhere($identity, $userId) : '';
        $refusalKey = $boundLogin !== '' ? 'oauth2_identity_already_bound' : oauth2IdentityRefusalKey($decision);
        if ($refusalKey !== '') {
            DB::rollback();
            $logDetail = stripslashes($username) . ($boundLogin !== '' ? ' | bound to: ' . $boundLogin : '');
            logEvents($SETTINGS, 'failed_auth', $refusalKey, '', stripslashes($username), mb_substr($logDetail, 0, 250));
            return null;
        }
        $activeTaskId = (int) ($account['ongoing_process_id'] ?? 0);
        // These states still require distribution when their task was never queued or was purged.
        $needsDistribution = in_array($account['special'], ['user_added_from_ad', 'generate-keys'], true);
        if ($activeTaskId > 0) {
            $activeTask = DB::queryFirstRow(
                'SELECT process_type, status FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i FOR UPDATE',
                $activeTaskId
            );
            if (!oauth2KeyDistributionNeedsReplacement($activeTask)) {
                DB::rollback();
                return ['ongoing_process_id' => $activeTaskId];
            }
            $needsDistribution = true;
        }

        $privateKey = getCurrentPrivateKey($userId) ?? '';
        $keyIsOpen = $privateKey !== '' && decryptPrivateKey($passwordClear, $privateKey) !== '';
        if (oauth2ImportedKeySetupPending($account)) {
            if ($keyIsOpen === false) {
                if (empty($account['private_key_backup']) || empty($account['user_derivation_seed']) || empty($account['public_key'])) {
                    throw new RuntimeException('The imported key backup is unavailable.');
                }
                $integrityFailed = verifyKeyIntegrity($account, getServerSecret()) === false;
                if ($integrityFailed) {
                    throw new RuntimeException('The imported key backup failed its integrity check.');
                }
                $key = decryptPrivateKeyBackup(
                    $account['private_key_backup'],
                    $account['user_derivation_seed'],
                    $account['public_key'],
                    $SETTINGS
                );
                $privateKey = $key === '' ? '' : encryptPrivateKey($passwordClear, base64_encode($key));
                if ($privateKey === '') {
                    throw new RuntimeException('The imported private key could not be protected.');
                }
                insertPrivateKeyWithCurrentFlag($userId, $privateKey);
                $rewrapped = true;
            }

            oauth2PersistSessionIdentity($SETTINGS, $userId, $username);
            $boundIdentity = DB::queryFirstField(
                'SELECT oauth2_identity FROM ' . prefixTable('users') . ' WHERE id = %i',
                $userId
            );
            if (hash_equals($identity, (string) $boundIdentity) === false) {
                throw new RuntimeException('The imported account could not be bound to the provider identity.');
            }

            $updates = [
                'private_key' => $privateKey,
                'pw' => (new PasswordManager())->hashPassword($passwordClear),
                'last_pw_change' => time(),
                'special' => 'none',
                'otp_provided' => 1,
                'is_ready_for_usage' => 1,
            ];
            if ($needsDistribution) {
                // Rebuild distribution for the same pair, now protected by the provider session.
                $tpKeyStatus = tpUserKeyDiagnosis($SETTINGS)['status'];
                if ($tpKeyStatus !== 'ok') {
                    throw new RuntimeException('The internal TeamPass key cannot be opened (' . $tpKeyStatus . ').');
                }
                $updates['ongoing_process_id'] = queueImportedOauth2KeyDistribution($userId, $passwordClear, $SETTINGS, true);
                $updates['special'] = 'generate-keys';
                $updates['otp_provided'] = 0;
                $updates['is_ready_for_usage'] = 0;
            }
            DB::update(prefixTable('users'), $updates, 'id = %i', $userId);
        } elseif ($keyIsOpen && hash_equals($identity, (string) $account['oauth2_identity'])) {
            // Another sign-in completed setup while this one was waiting for the row.
            $updates = array_intersect_key($account, array_flip([
                'pw', 'last_pw_change', 'special', 'otp_provided', 'is_ready_for_usage',
            ]));
            $updates['private_key'] = $privateKey;
            $updates['public_key'] = $account['public_key'];
        } else {
            DB::rollback();
            return null;
        }

        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        logDirectoryKeySetupException('could not complete OAuth2 vault setup for user ' . $userId, $e);
        logEvents(
            $SETTINGS,
            'security_alert',
            $integrityFailed ? 'key_integrity_check_failed' : 'auto_reencryption_failed',
            (string) $userId,
            'User: ' . stripslashes($username)
        );
        return null;
    }

    if ($rewrapped) {
        logEvents($SETTINGS, 'user_connection', 'auto_reencryption_success', (string) $userId, 'User: ' . stripslashes($username));
    }
    if ($activeTaskId > 0 && isset($updates['ongoing_process_id'])) {
        error_log('TEAMPASS OAuth2 - replaced unavailable distribution task ' . $activeTaskId . ' for user ' . $userId . '.');
    }
    return $updates;
}

/**
 * Retry an OAuth2 distribution using the account's existing private-key protection.
 *
 * @param array<string, mixed> $userInfo Account authenticated by the OAuth2 provider
 * @param int $taskId Failed task observed for that account
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @return bool Whether distribution was queued or another request already advanced it
 */
function retryOauth2KeyDistribution(array $userInfo, int $taskId, array $SETTINGS): bool
{
    $userId = (int) $userInfo['id'];
    DB::startTransaction();
    try {
        $account = DB::queryFirstRow(
            'SELECT login, auth_type, oauth2_identity, disabled, ongoing_process_id, special, otp_provided, public_key
            FROM ' . prefixTable('users') . ' WHERE id = %i AND deleted_at IS NULL FOR UPDATE',
            $userId
        );
        if ($account === null || $account['login'] !== $userInfo['login'] || $account['auth_type'] !== 'oauth2'
            || (int) $account['disabled'] === 1
        ) {
            DB::rollback();
            return false;
        }
        $identity = oauth2SessionIdentity();
        $decision = oauth2IdentityDecision($account, $identity, false);
        if (oauth2IdentityRefusalKey($decision) !== ''
            || ($decision === 'bind' && oauth2IdentityBoundElsewhere($identity, $userId) !== '')
        ) {
            DB::rollback();
            return false;
        }
        if ((int) $account['ongoing_process_id'] !== $taskId || !oauth2ImportedKeySetupPending($account)) {
            DB::rollback();
            return true;
        }

        $task = DB::queryFirstRow(
            'SELECT process_type, status, arguments FROM ' . prefixTable('background_tasks') . '
            WHERE increment_id = %i FOR UPDATE',
            $taskId
        );
        if ($task === null || $task['process_type'] !== 'create_user_keys') {
            throw new RuntimeException('The failed OAuth2 distribution task is unavailable.');
        }
        if ($task['status'] !== 'failed') {
            DB::rollback();
            return true;
        }

        $arguments = json_decode((string) $task['arguments'], true);
        if (!is_array($arguments) || (int) ($arguments['new_user_id'] ?? 0) !== $userId
            || (empty($arguments['new_user_pwd']) && empty($arguments['new_user_code']))
            || (int) ($arguments['owner_id'] ?? TP_USER_ID) !== (int) TP_USER_ID
            || (isset($arguments['target_public_key_hash'])
                && !hash_equals((string) $arguments['target_public_key_hash'], hash('sha256', (string) $account['public_key'])))
        ) {
            throw new RuntimeException('The failed task does not contain reusable OAuth2 distribution arguments.');
        }

        $tpKeyStatus = tpUserKeyDiagnosis($SETTINGS)['status'];
        if ($tpKeyStatus !== 'ok') {
            throw new RuntimeException('The internal TeamPass key cannot be opened (' . $tpKeyStatus . ').');
        }
        $tpPassword = DB::queryFirstField('SELECT pw FROM ' . prefixTable('users') . ' WHERE id = %i', TP_USER_ID);
        if (empty($tpPassword)) {
            throw new RuntimeException('The internal TeamPass account has no key password.');
        }

        $retryTaskId = $taskId;
        if (userKeysTaskIsResumable($task, $userId)
            && hash_equals((string) $tpPassword, (string) $arguments['creator_pwd'])
            && DB::queryFirstField(
                'SELECT 1 FROM ' . prefixTable('background_subtasks') . '
                WHERE task_id = %i AND (is_in_progress IN (0, 1) OR status = %s) LIMIT 1',
                $taskId,
                'failed'
            ) !== null
        ) {
            requeueUserKeysTask($taskId);
        } else {
            // Rebuild batches with the original encrypted target credential. Keep already
            // distributed sharekeys and use the internal account's current protection.
            $arguments['owner_id'] = (int) TP_USER_ID;
            $arguments['creator_pwd'] = $tpPassword;
            $arguments['user_self_change'] = 1;
            $retryTaskId = enqueueOauth2KeyDistribution($arguments, $SETTINGS);
        }
        DB::update(prefixTable('users'), [
            'ongoing_process_id' => $retryTaskId,
            'special' => 'generate-keys',
            'otp_provided' => 0,
            'is_ready_for_usage' => 0,
        ], 'id = %i', $userId);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        logDirectoryKeySetupException('could not retry OAuth2 distribution task ' . $taskId . ' for user ' . $userId, $e);
        return false;
    }

    error_log('TEAMPASS OAuth2 - retried key distribution for user ' . $userId . ' (task ' . $taskId . ' -> ' . $retryTaskId . ').');
    return true;
}

/**
 * Tell whether the account a sign-in located is one that SSO must never sign in to.
 *
 * The built-in administrator and the internal accounts (TP, OTV, SSH, API) are local accounts
 * holding the administrator flag. An OAuth2 sign-in that reached one of them would convert it
 * to OAuth2, rewrite its password (for TP, the instance-encrypted password the server opens its
 * private key with) and open an administrator session. The submitted login cannot tell on its
 * own: the users table compares logins through its collation, which ignores case, accents and
 * trailing spaces, so "Admin", "tp" or "Api" locate these accounts too. The account row decides.
 *
 * @param string     $username         Submitted login
 * @param array      $userInfo         Users row the login located
 * @param array<int> $systemAccountIds teampassGetSystemAccountIds()
 *
 * @return bool
 */
function oauth2AccountIsReserved(string $username, array $userInfo, array $systemAccountIds): bool
{
    return $username === 'admin'
        || (string) ($userInfo['login'] ?? '') === 'admin'
        || in_array((int) ($userInfo['id'] ?? 0), $systemAccountIds, true);
}

function shouldUserAuthWithOauth2(
    array $SETTINGS,
    array $userInfo,
    string $username
): array
{
    // Defense in depth (GHSA-2mvr-v9w8-34c7): never honor the OAuth2 "login ongoing"
    // flag for a login that does not match the authenticated OAuth2 subject. This
    // guards the persistent auth_type change and the userPasswordVerified grant below
    // even if an upstream caller passes an unbound flag.
    if (filter_var($userInfo['oauth2_login_ongoing'] ?? false, FILTER_VALIDATE_BOOLEAN) === true
        && isOauth2LoginBoundToUser($username) === false
    ) {
        $userInfo['oauth2_login_ongoing'] = false;
    }

    // Security issue without this return if an user auth_type == oauth2 and
    // oauth2 disabled : we can login as a valid user by using hashUserId(username)
    // as password in the login the form.
    if ((int) $SETTINGS['oauth2_enabled'] !== 1 && filter_var($userInfo['oauth2_login_ongoing'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true) {
        return [
            'error' => true,
            'message' => 'user_not_allowed_to_auth_to_teampass_app',
            'oauth2Connection' => false,
            'userPasswordVerified' => false,
        ];
    }

    // The built-in administrator and the internal accounts never sign in through SSO,
    // whatever the case of the login that located them
    $reservedAccount = oauth2AccountIsReserved($username, $userInfo, teampassGetSystemAccountIds());
    if ($reservedAccount === true && (bool) $userInfo['oauth2_login_ongoing'] === true) {
        logEvents($SETTINGS, 'failed_auth', 'user_not_allowed_to_auth_to_teampass_app', '', stripslashes($username), stripslashes($username));

        return [
            'error' => true,
            'message' => 'user_not_allowed_to_auth_to_teampass_app',
            'oauth2Connection' => false,
            'userPasswordVerified' => false,
        ];
    }

    // Prepare Oauth2 connection if set up
    if ($reservedAccount === false) {
        // User has started to auth with oauth2
        if ((bool) $userInfo['oauth2_login_ongoing'] === true) {
            // The login only located the account: it must belong to the identity the provider
            // asserted, never to whoever holds the same name at the provider
            $identityRefusal = oauth2CheckAccountIdentity($SETTINGS, $userInfo, $username);
            if ($identityRefusal !== '') {
                return [
                    'error' => true,
                    'message' => $identityRefusal,
                    'oauth2Connection' => false,
                    'userPasswordVerified' => false,
                ];
            }

            // Case where user exists in Teampass password login type
            if ((string) $userInfo['auth_type'] === 'ldap' || (string) $userInfo['auth_type'] === 'local') {
                // Add transparent recovery data if available
                /*if (isset($userKeys['user_seed'])) {
                    // Recrypt user private key with oauth2
                    recryptUserPrivateKeyWithOauth2(
                        (int) $userInfo['id'],
                        $userKeys['user_seed'],
                        $userKeys['public_key']
                    );
                }*/
                
                // Update user in database:
                DB::update(
                    prefixTable('users'),
                    array(
                        //'special' => 'recrypt-private-key',
                        'auth_type' => 'oauth2',
                    ),
                    'id = %i',
                    $userInfo['id']
                );
                // Update session auth type
                $session = SessionManager::getSession();
                $session->set('user-auth_type', 'oauth2');
                // Accept login request
                return [
                    'error' => false,
                    'message' => '',
                    'oauth2Connection' => true,
                    'userPasswordVerified' => true,
                ];
            } elseif ((string) $userInfo['auth_type'] === 'oauth2' || $userInfo['oauth2_login_ongoing'] === true) {
                // OAuth2 login request on OAuth2 user account.
                return [
                    'error' => false,
                    'message' => '',
                    'oauth2Connection' => true,
                    'userPasswordVerified' => true,
                ];
            } else {
                // Case where auth_type is not managed
                return [
                    'error' => true,
                    'message' => 'user_not_allowed_to_auth_to_teampass_app',
                    'oauth2Connection' => false,
                    'userPasswordVerified' => false,
                ];
            }
        } else {
            // User has started to auth the normal way
            if ((string) $userInfo['auth_type'] === 'oauth2') {
                // Case where user exists in Teampass but not allowed to auth with Oauth2
                return [
                    'error' => true,
                    'message' => 'error_bad_credentials',
                    'oauth2Connection' => false,
                    'userPasswordVerified' => false,
                ];
            }
        }
    }

    // return if no addmin
    return [
        'error' => false,
        'message' => '',
        'oauth2Connection' => false,
        'userPasswordVerified' => false,
    ];
}

function checkOauth2User(
    array $SETTINGS,
    array $userInfo,
    string $username,
    string $passwordClear,
    int $userLdapHasBeenCreated
): array
{
    // Is oauth2 user in Teampass?
    if ((int) $SETTINGS['oauth2_enabled'] === 1
        && $username !== 'admin'
        && filter_var($userInfo['oauth2_user_not_exists'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
        && (int) $userLdapHasBeenCreated === 0
    ) {
        // Is allowed to self register with oauth2? Only the members of a listed group are,
        // or everybody with '*'; an empty list disables the self-registration.
        // The user is authenticated by the provider at this point, so naming the cause
        // discloses nothing; the groups received are logged for the administrator.
        $oauth2Groups = oauth2SessionGroups();
        if (oauth2UserMayRegister(
            oauth2ParseAllowedGroups((string) ($SETTINGS['oauth_self_register_groups'] ?? '')),
            $oauth2Groups
        ) === false) {
            logEvents(
                $SETTINGS,
                'failed_auth',
                'oauth2_self_register_refused',
                '',
                stripslashes($username),
                oauth2SelfRegisterLogDetail(stripslashes($username), $oauth2Groups)
            );

            return [
                'error' => true,
                'message' => 'oauth2_self_register_refused',
            ];
        }

        // Self registration is allowed
        // Create user in Teampass
        $userInfo['oauth2_user_to_be_created'] = true;
        return createOauth2User(
            $SETTINGS,
            $userInfo,
            $username,
            $passwordClear,
            true
        );
    
    } elseif (isset($userInfo['id']) === true && empty($userInfo['id']) === false) {
        $importedKeySetup = oauth2ImportedKeySetupPending($userInfo);
        $processId = (int) ($userInfo['ongoing_process_id'] ?? 0);
        // User is in construction, please wait for email
        if ($processId > 0 && ($importedKeySetup || (int) ($userInfo['is_ready_for_usage'] ?? 1) !== 1)) {
            if ($importedKeySetup) {
                $authentication = shouldUserAuthWithOauth2($SETTINGS, $userInfo, $username);
                if ($authentication['error'] || !$authentication['oauth2Connection']) {
                    return [
                        'error' => true,
                        'message' => $authentication['message'] ?: 'error_bad_credentials',
                    ];
                }
            }

            // The account points at its own key generation (or at a personal items migration)
            $keysTask = DB::queryFirstRow(
                'SELECT increment_id, process_type, status, arguments
                FROM ' . prefixTable('background_tasks') . '
                WHERE increment_id = %i',
                $processId
            );

            if ($importedKeySetup && $keysTask !== null
                && $keysTask['process_type'] === 'create_user_keys' && $keysTask['status'] === 'failed'
            ) {
                $retryQueued = retryOauth2KeyDistribution($userInfo, $processId, $SETTINGS);
                if ($retryQueued) {
                    triggerBackgroundHandler();
                }
                return [
                    'error' => true,
                    'message' => $retryQueued ? 'oauth2_vault_preparing' : 'oauth2_vault_setup_failed',
                    'no_log_event' => true,
                ];
            }

            // A failed generation is resumed where it stopped: the account keeps its key pair
            // and every batch already done, so a time-limited generation ends up completing
            // instead of starting again from scratch at each sign-in
            if (userKeysTaskIsResumable($keysTask, (int) $userInfo['id']) === true) {
                requeueUserKeysTask((int) $keysTask['increment_id']);
                triggerBackgroundHandler();

                return [
                    'error' => true,
                    'message' => $importedKeySetup ? 'oauth2_vault_preparing' : 'account_in_construction_please_wait_email',
                    'no_log_event' => true
                ];
            }

            // A failed key generation that cannot be resumed: generate the keys again
            if ($keysTask !== null
                && (string) $keysTask['process_type'] === 'create_user_keys'
                && (string) $keysTask['status'] === 'failed'
            ) {
                $errorMessage = "The creation of user keys for user ID {$userInfo['id']} failed. Please contact your administrator to check the background tasks log for more details.";

                // Refresh user info to permit retry
                DB::update(
                    prefixTable('users'),
                    array(
                        'is_ready_for_usage' => 1,
                        'otp_provided' => 1,
                        'ongoing_process_id' => NULL,
                        'special' => 'none',
                    ),
                    'id = %i',
                    $userInfo['id']
                );

                // Prepare task to create user keys again
                handleUserKeys(
                    (int) $userInfo['id'],
                    (string) $passwordClear,
                    (int) ($SETTINGS['maximum_number_of_items_to_treat'] ?? NUMBER_ITEMS_IN_BATCH),
                    '',
                    true,
                    true,
                    true,
                    false,
                    'email_body_user_config_4',
                    true,
                    '',
                    '',
                );

                // Return error message
                return [
                    'error' => true,
                    'message' => $errorMessage,
                    'no_log_event' => true
                ];
            } elseif (!$importedKeySetup || !oauth2KeyDistributionNeedsReplacement($keysTask)) {
                return [
                    'error' => true,
                    'message' => $importedKeySetup ? 'oauth2_vault_preparing' : 'account_in_construction_please_wait_email',
                    'no_log_event' => true
                ];
            }
        }

        // CCheck if user should use oauth2
        $ret = shouldUserAuthWithOauth2(
            $SETTINGS,
            $userInfo,
            $username
        );
        if ($ret['error'] === true) {
            return [
                'error' => true,
                'message' => $ret['message'],
            ];
        }

        // login/password attempt on a local account:
        // Return to avoid overwrite of user password that can allow a user
        // to steal a local account.
        if (!$ret['oauth2Connection'] || !$ret['userPasswordVerified']) {
            return [
                'error' => false,
                'message' => $ret['message'],
                'ldapConnection' => false,
                'userPasswordVerified' => false,        
            ];
        }

        // Oauth2 user already exists and authenticated
        $userInfo['has_been_created'] = 0;
        $passwordManager = new PasswordManager();

        // Update user hash un database if needed
        if (!$importedKeySetup && !$passwordManager->verifyPassword($userInfo['pw'], $passwordClear)) {
            DB::update(
                prefixTable('users'),
                [
                    'pw' => $passwordManager->hashPassword($passwordClear),
                ],
                'id = %i',
                $userInfo['id']
            );

            // Transparent recovery: handle external OAuth2 password change
            handleExternalPasswordChange(
                (int) $userInfo['id'],
                $passwordClear,
                $userInfo,
                $SETTINGS
            );
        }

        return [
            'error' => false,
            'retExternalAD' => $userInfo,
            'oauth2Connection' => $ret['oauth2Connection'],
            'userPasswordVerified' => $ret['userPasswordVerified'],
        ];
    }

    // return if no admin
    return [
        'error' => false,
        'retLDAP' => [],
        'ldapConnection' => false,
        'userPasswordVerified' => false,
    ];
}

/* * Create the user in Teampass
 *
 * @param array $SETTINGS
 * @param array $userInfo
 * @param string $username
 * @param string $passwordClear
 *
 * @return array
 */
function createOauth2User(
    array $SETTINGS,
    array $userInfo,
    string $username,
    string $passwordClear,
    bool $userSelfRegister = false
): array
{
    // Prepare creating the new oauth2 user in Teampass
    if ((int) $SETTINGS['oauth2_enabled'] === 1
        && $username !== 'admin'
        && filter_var($userInfo['oauth2_user_to_be_created'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
    ) {
        $session = SessionManager::getSession();    
        $lang = new Language($session->get('user-language') ?? 'english');

        // The new account is bound to the provider identity from the start. That identity may
        // already own an account under another login (UPN renamed at the provider): creating a
        // second account would hit the UNIQUE key, and the administrator renames the login instead.
        $oauth2Identity = oauth2SessionIdentity();
        $boundLogin = $oauth2Identity === '' ? '' : oauth2IdentityBoundElsewhere($oauth2Identity, 0);
        $identityRefusal = $oauth2Identity === ''
            ? 'oauth2_identity_missing'
            : ($boundLogin !== '' ? 'oauth2_identity_already_bound' : '');
        if ($identityRefusal !== '') {
            $logDetail = stripslashes($username) . ($boundLogin !== '' ? ' | bound to: ' . $boundLogin : '');
            logEvents($SETTINGS, 'failed_auth', $identityRefusal, '', stripslashes($username), mb_substr($logDetail, 0, 250));

            return [
                'error' => true,
                'message' => $identityRefusal,
            ];
        }

        // Groups matched against the role titles: those of the provider answer, without the
        // groups that only allowed the self-registration
        $userInfo['groups'] = oauth2SessionGroups();
        if ($userSelfRegister === true) {
            $userInfo['groups'] = oauth2GroupsForRoleMatching(
                oauth2ParseAllowedGroups((string) ($SETTINGS['oauth_self_register_groups'] ?? '')),
                $userInfo['groups']
            );
        }

        // Create Oauth2 user if not exists and tasks enabled
        $ret = externalAdCreateUser(
            $username,
            $passwordClear,
            $userInfo['mail'] ?? '',
            is_null($userInfo['givenname']) ? (is_null($userInfo['givenName']) ? '' : $userInfo['givenName']) : $userInfo['givenname'],
            is_null($userInfo['surname']) ? '' : $userInfo['surname'],
            'oauth2',
            $userInfo['groups'],
            $SETTINGS,
            $oauth2Identity
        );
        $userInfo = array_merge($userInfo, $ret);

        // prepapre background tasks for item keys generation  
        handleUserKeys(
            (int) $userInfo['id'],
            (string) $passwordClear,
            (int) (isset($SETTINGS['maximum_number_of_items_to_treat']) === true ? $SETTINGS['maximum_number_of_items_to_treat'] : NUMBER_ITEMS_IN_BATCH),
            uniqidReal(20),
            true,
            true,
            true,
            false,
            // Language KEY, resolved against the target user's language by the worker.
            'email_body_user_config_2',
        );

        // Complete $userInfo
        $userInfo['has_been_created'] = 1;

        if (WIP === true) error_log("--- USER CREATED ---");

        return [
            'error' => false,
            'retExternalAD' => $userInfo,
            'oauth2Connection' => true,
            'userPasswordVerified' => true,
        ];
    
    } elseif (isset($userInfo['id']) === true && empty($userInfo['id']) === false) {
        // CHeck if user should use oauth2
        $ret = shouldUserAuthWithOauth2(
            $SETTINGS,
            $userInfo,
            $username
        );
        if ($ret['error'] === true) {
            return [
                'error' => true,
                'message' => $ret['message'],
            ];
        }

        // login/password attempt on a local account:
        // Return to avoid overwrite of user password that can allow a user
        // to steal a local account.
        if (!$ret['oauth2Connection'] || !$ret['userPasswordVerified']) {
            return [
                'error' => false,
                'message' => $ret['message'],
                'ldapConnection' => false,
                'userPasswordVerified' => false,        
            ];
        }

        // Oauth2 user already exists and authenticated
        if (WIP === true) error_log("--- USER AUTHENTICATED ---");
        $userInfo['has_been_created'] = 0;

        $passwordManager = new PasswordManager();

        // Update user hash un database if needed
        if (!$passwordManager->verifyPassword($userInfo['pw'], $passwordClear)) {
            DB::update(
                prefixTable('users'),
                [
                    'pw' => $passwordManager->hashPassword($passwordClear),
                ],
                'id = %i',
                $userInfo['id']
            );
        }

        return [
            'error' => false,
            'retExternalAD' => $userInfo,
            'oauth2Connection' => $ret['oauth2Connection'],
            'userPasswordVerified' => $ret['userPasswordVerified'],
        ];
    }

    // return if no admin
    return [
        'error' => false,
        'retLDAP' => [],
        'ldapConnection' => false,
        'userPasswordVerified' => false,
    ];
}

function identifyDoMFAChecks(
    $SETTINGS,
    $userInfo,
    $dataReceived,
    $userInitialData,
    string $username
): array
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    switch ($userInitialData['user_mfa_mode']) {
        case 'google':
            $ret = googleMFACheck(
                $username,
                $userInfo,
                $dataReceived,
                $SETTINGS
            );
            if ($ret['error'] !== false) {
                if (($ret['mfa_setup_error'] ?? false) !== true) {
                    logEvents($SETTINGS, 'failed_auth', 'wrong_mfa_code', '', stripslashes($username), stripslashes($username));
                }
                return [
                    'error' => true,
                    'mfaData' => $ret,
                    'mfaQRCodeInfos' => false,
                ];
            }

            return [
                'error' => false,
                'mfaData' => $ret['firstTime'],
                'mfaQRCodeInfos' => $userInitialData['user_mfa_mode'] === 'google'
                && count($ret['firstTime']) > 0 ? true : false,
            ];
        
        case 'duo':
            // Prepare Duo connection if set up
            $checks = duoMFACheck(
                $username,
                $dataReceived,
                $SETTINGS
            );

            if ($checks['error'] === true) {
                return [
                    'error' => true,
                    'mfaData' => $checks,
                    'mfaQRCodeInfos' => false,
                ];
            }

            // If we are here
            // Do DUO authentication
            $ret = duoMFAPerform(
                $username,
                $dataReceived,
                $checks['pwd_attempts'],
                $checks['saved_state'],
                $checks['duo_status'],
                $SETTINGS
            );

            if ($ret['error'] !== false) {
                logEvents($SETTINGS, 'failed_auth', 'bad_duo_mfa', '', stripslashes($username), stripslashes($username));
                $session->set('user-duo_status','');
                $session->set('user-duo_state','');
                $session->set('user-duo_data','');
                return [
                    'error' => true,
                    'mfaData' => $ret,
                    'mfaQRCodeInfos' => false,
                ];
            } else if ($ret['duo_url_ready'] === true){
                return [
                    'error' => false,
                    'mfaData' => $ret,
                    'duo_url_ready' => true,
                    'mfaQRCodeInfos' => false,
                ];
            } else {
                return [
                    'error' => false,
                    'mfaData' => $ret,
                    'mfaQRCodeInfos' => false,
                ];
            }

        case 'webauthn':
            $ret = webauthnLoginSecondFactor(
                $SETTINGS,
                (int) $userInfo['id'],
                $dataReceived['webauthn_assertion'] ?? null,
                $lang
            );
            if ($ret['state'] === 'failed') {
                if (($ret['setup_error'] ?? false) !== true) {
                    logEvents($SETTINGS, 'failed_auth', 'webauthn_login_2fa_failed', '', stripslashes($username), stripslashes($username));
                }
                return [
                    'error' => true,
                    'mfaData' => [
                        'message' => $ret['message'] ?? $lang->get('webauthn_login_verification_failed'),
                        'mfa_setup_error' => $ret['setup_error'] ?? false,
                    ],
                    'mfaQRCodeInfos' => false,
                ];
            }

            return [
                'error' => false,
                'mfaData' => [],
                'mfaQRCodeInfos' => false,
                'webauthn_options' => $ret['state'] === 'challenge' ? $ret['options'] : null,
            ];

        default:
            logEvents($SETTINGS, 'failed_auth', 'wrong_mfa_code', '', stripslashes($username), stripslashes($username));
            return [
                'error' => true,
                'mfaData' => ['message' => $lang->get('wrong_mfa_code')],
                'mfaQRCodeInfos' => false,
            ];
    }
}

function identifyDoAzureChecks(
    array $SETTINGS,
    $userInfo,
    string $username
): array
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    logEvents($SETTINGS, 'failed_auth', 'wrong_mfa_code', '', stripslashes($username), stripslashes($username));
    return [
        'error' => true,
        'mfaData' => ['message' => $lang->get('wrong_mfa_code')],
        'mfaQRCodeInfos' => false,
    ];
}

/**
 * Processes a local password recovery request.
 *
 * SECURITY (GHSA-cm5h-m2xm-5pxr): this handler is reachable without any authentication, so it
 * must never change anything on the target account. It only emails a single-use link to the
 * address registered on the account; the reset itself happens in reset-password.php, once the
 * caller proved they control that mailbox by opening the link. The previous implementation
 * authorized the request against a value the same unauthenticated caller had planted in their
 * own session during a failed login, which proved nothing and let anybody knowing a login force
 * a key reset and wipe the account's bruteforce counters.
 *
 * The answer is deliberately uniform: an unauthenticated caller must not learn whether a login
 * exists, is local, or is eligible for recovery.
 *
 * @param string               $sentData  Raw POST data field
 * @param array<string,mixed>  $SETTINGS
 * @return array{error: bool, message: string}
 */
function requestForgotLocalPassword(string $sentData, array $SETTINGS): array
{
    $session = SessionManager::getSession();
    $lang    = new Language($session->get('user-language') ?? 'english');
    $uniformAnswer = ['error' => false, 'message' => $lang->get('forgot_local_password_email_sent')];

    $dataReceived = $session->get('key') === null
        ? $sentData
        : prepareExchangedData($sentData, 'decode', $session->get('key'));
    if (is_array($dataReceived) !== true) {
        $dataReceived = [];
    }
    $dataReceived = sanitizeData($dataReceived, ['login' => 'trim|escape']);

    $login = trim((string) ($dataReceived['login'] ?? ''));
    if ($login === '') {
        return $uniformAnswer;
    }

    $userInfo = getUserCompleteData($login);
    if (getForgotLocalPasswordContext($userInfo, $SETTINGS)['available'] !== true) {
        return $uniformAnswer;
    }

    // One recovery email per account and per TP_FORGOT_PWD_TOKEN_THROTTLE seconds, so the
    // endpoint cannot be used to flood the mailbox of an account whose login is known.
    $pendingToken = DB::queryFirstRow(
        'SELECT creation_timestamp
        FROM ' . prefixTable('tokens') . '
        WHERE user_id = %i AND reason = %s',
        (int) $userInfo['id'],
        TP_FORGOT_PWD_TOKEN_REASON
    );
    if (DB::count() > 0
        && is_array($pendingToken) === true
        && (time() - (int) $pendingToken['creation_timestamp']) < TP_FORGOT_PWD_TOKEN_THROTTLE
    ) {
        return $uniformAnswer;
    }

    $token = createForgotLocalPasswordToken((int) $userInfo['id']);

    $userLanguageName = trim((string) ($userInfo['user_language'] ?? ''));
    if ($userLanguageName === '' || $userLanguageName === '0') {
        $userLanguageName = (string) ($SETTINGS['default_language'] ?? 'english');
    }
    $userLanguage = new Language($userLanguageName);
    sendMailToUser(
        (string) $userInfo['email'],
        $userLanguage->get('forgot_local_password_confirm_email_body'),
        $userLanguage->get('forgot_local_password_confirm_email_subject'),
        [
            '#login#' => (string) $userInfo['login'],
            '#name#' => (string) ($userInfo['name'] ?? ''),
            '#lastname#' => (string) ($userInfo['lastname'] ?? ''),
            '#reset_url#' => rtrim((string) ($SETTINGS['cpassman_url'] ?? ''), '/')
                . '/reset-password.php?token=' . $token,
        ],
        false
    );

    logEvents(
        $SETTINGS,
        'user_mngt',
        'at_user_forgot_local_password_requested',
        (string) $userInfo['id'],
        (string) $userInfo['login'],
        (string) $userInfo['id']
    );

    return $uniformAnswer;
}
