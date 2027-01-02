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
 * @file      main.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PasswordManager\PasswordManager;
use TeampassClasses\PasswordGeneratorService\PasswordGeneratorService;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use Hackzilla\PasswordGenerator\Generator\ComputerPasswordGenerator;
use Hackzilla\PasswordGenerator\RandomGenerator\Php7RandomGenerator;
use RobThree\Auth\TwoFactorAuth;
use EZimuel\PHPSecureSession;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\EmailService\EmailService;
use TeampassClasses\EmailService\EmailSettings;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/main_queries_logic.php';

loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
// Instantiate the class with posted data
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
// Handle the case
echo $checkUserAccess->caseHandler();
if (
    ($checkUserAccess->userAccessPage('home') === false ||
    $checkUserAccess->checkSession() === false)
    && in_array(filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS), ['get_teampass_settings', 'ga_generate_qr']) === false
) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');
set_time_limit(600);

// DO CHECKS
$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
if (
    isset($post_type) === true
    && ($post_type === 'ga_generate_qr'
        || $post_type === 'get_teampass_settings')
) {
    // continue
    mainQuery($SETTINGS);
} elseif (
    $session->has('user-id') && null !== $session->get('user-id')
    && $checkUserAccess->userAccessPage('home') === false
) {
    $session->set('system-error_code', ERR_NOT_ALLOWED); //not allowed page
    include TEAMPASS_ROOT . '/public/error.php';
    exit();
} elseif (
    $session->has('user-id') && null !== $session->get('user-id')
    && $session->get('key') !== null
) {
    // Reaching the handlers requires an authenticated session holding a key.
    // This branch also used to accept any request that simply carried a POST
    // 'data' field, whatever the session state - the pre-authentication bypass
    // reported as GHSA-m56v-2qvj-8c2j. The guard above already exits before
    // this point since 3.1.1, so the alternative was dead code; it is removed
    // so the bypass cannot come back if that guard is ever refactored.
    mainQuery($SETTINGS);
} else {
    $session->set('system-error_code', ERR_NOT_ALLOWED); //not allowed page
    include TEAMPASS_ROOT . '/public/error.php';
    exit();
}

// Includes
include_once __DIR__.'/../sources/main.functions.php';

/**
 * Undocumented function.
 */
function mainQuery(array $SETTINGS)
{
    header('Content-type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    error_reporting(E_ERROR);

    // Load libraries
    loadClasses('DB');

    // User's language loading
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    $request = SymfonyRequest::createFromGlobals();

    // Prepare POST variables
    $inputData = dataSanitizer(
        [
            'type' => $request->request->filter('type', '', FILTER_SANITIZE_SPECIAL_CHARS),
            'data' => $request->request->filter('data', '', FILTER_SANITIZE_SPECIAL_CHARS),
            'key' => $request->request->filter('key', '', FILTER_SANITIZE_SPECIAL_CHARS),
            'type_category' => $request->request->filter('type_category', '', FILTER_SANITIZE_SPECIAL_CHARS),
        ],
        [
            'type' => 'trim|escape',
            'data' => 'trim|escape',
            'key' => 'trim|escape',
            'type_category' => 'trim|escape',
        ]
    );
    
    // Check KEY
    if (isValueSetNullEmpty($inputData['key']) === true) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode',
            $inputData['key']
        );
        return false;
    }
    // decrypt and retreive data in JSON format
    $dataReceived = empty($inputData['data']) === false ? prepareExchangedData(
        $inputData['data'],
        'decode'
    ) : '';

    // Every handler below reads $dataReceived as an array. A missing payload, a failed
    // decryption or a JSON value that is not an object must never reach them: accessing
    // an offset on a string is a fatal TypeError in PHP 8. Normalize once, here, so that
    // no handler has to guard each of its own accesses.
    $dataReceived = mainQueryNormalizeReceivedData($dataReceived);

    // The handlers must act on the very account their guard checked
    if (receivedUserIdIsUnambiguous($dataReceived) === false) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_not_allowed_to'),
            ),
            'encode'
        );
        return false;
    }

    switch ($inputData['type_category']) {
        case 'action_password':
            echo passwordHandler($inputData['type'], $dataReceived, $SETTINGS);
            break;

        case 'action_user':
            echo userHandler($inputData['type'], $dataReceived, $SETTINGS, $inputData['key']);
            break;

        case 'action_mail':
            echo mailHandler($inputData['type'], $dataReceived, $SETTINGS);
            break;

        case 'action_key':
            // deepcode ignore ServerLeak: All cases handled by keyHandler return an encrypted string that is sent back to the client
            echo keyHandler($inputData['type'], $dataReceived, $SETTINGS);
            break;

        case 'action_system':
            echo systemHandler($inputData['type'], $dataReceived, $SETTINGS);
            break;

        case 'action_utils':
            echo utilsHandler($inputData['type'], $dataReceived, $SETTINGS);
            break;
    }
    
}

/**
 * Password a request sends for the signed-in user.
 *
 * When the browser sets `oauth2_derived_password` for an OAuth2 session, the password is
 * the one derived from the provider subject held in the session, not the posted field:
 * the browser no longer knows that subject once signed in (oauth2KeyPasswordFromSession()).
 *
 * @param array<array-key, mixed> $dataReceived Decoded request payload.
 * @param string                  $field        Payload field carrying the typed password.
 * @return string
 */
function requestedUserPassword(array $dataReceived, string $field): string
{
    $session = SessionManager::getSession();

    if (filter_var($dataReceived['oauth2_derived_password'] ?? false, FILTER_VALIDATE_BOOLEAN) === true
        && $session->get('user-auth_type') === 'oauth2'
    ) {
        return oauth2KeyPasswordFromSession(
            $session->get('userOauth2Info'),
            (string) $session->get('user-login')
        );
    }

    // IMPORTANT: Passwords should NOT be sanitized (fix 3.1.5.10)
    return (string) ($dataReceived[$field] ?? '');
}

/**
 * Handler for all password tasks
 *
 * @param string $post_type
 * @param array<array-key, mixed> $dataReceived
 * @param array $SETTINGS
 * @return string
 */
function passwordHandler(string $post_type, array $dataReceived, array $SETTINGS): string
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    switch ($post_type) {
        case 'change_pw'://action_password
            return changePassword(
                (string) filter_var($dataReceived['new_pw'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                isset($dataReceived['current_pw']) === true ? (string) filter_var($dataReceived['current_pw'], FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '',
                (int) filter_var($dataReceived['complexity'], FILTER_SANITIZE_NUMBER_INT),
                (string) filter_var($dataReceived['change_request'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (int) $session->get('user-id'),
                $SETTINGS
            );

        /*
         * Change user's authentication password
         */
        case 'change_user_auth_password'://action_password

            // Check new password and confirm match server side
            if ($dataReceived['new_password'] !== $dataReceived['new_password_confirm']) {
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_bad_credentials'),
                    ),
                    'encode'
                );
            }

            // Check if new password is strong
            if (!isPasswordStrong($dataReceived['new_password'])) {
                // The refusal has several causes: the message states the whole rule
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('password_policy_not_met'),
                    ),
                    'encode'
                );
            }

            // IMPORTANT: Passwords should NOT be sanitized (fix 3.1.5.10)
            return changeUserAuthenticationPassword(
                (int) $session->get('user-id'),
                (string) $dataReceived['old_password'],
                (string) $dataReceived['new_password'],
                $SETTINGS
            );

        /*
         * User's authentication password in LDAP has changed
         */
        case 'change_user_ldap_auth_password'://action_password
            // If user cannot provide their old password, give up the personal items still on the
            // previous key pair, exactly like the personal-items recovery dialog does. Only offered
            // while personal items wait for that password: in any other state, clearing the flag
            // would leave an undecryptable private key behind.
            if (isset($dataReceived['no_password_provided']) && $dataReceived['no_password_provided'] === 1) {
                $userSpecial = DB::queryFirstField(
                    'SELECT special FROM ' . prefixTable('users') . ' WHERE id = %i',
                    (int) $session->get('user-id')
                );
                if ($userSpecial !== 'encrypt_personal_items') {
                    return prepareExchangedData(
                        ['error' => true, 'message' => $lang->get('error_no_user')],
                        'encode'
                    );
                }

                return setUserOnlyPersonalItemsEncryption('', '', true, (int) $session->get('user-id'));
            }

            // IMPORTANT: Passwords should NOT be sanitized (fix 3.1.5.10)
            $userPassword = $dataReceived['current_password'];

            // Verify the new LDAP password against the stored hash.
            // handleExternalPasswordChange() already updated pw to the new LDAP password hash
            // when it set special='recrypt-private-key', so this check succeeds when correct.
            $userHash = DB::queryFirstRow(
                'SELECT pw FROM ' . prefixTable('users') . ' WHERE id = %i',
                $session->get('user-id')
            )['pw'];

            $passwordManager = new PasswordManager();
            if ($passwordManager->verifyPassword($userHash, $userPassword) === false) {
                return prepareExchangedData(
                    [
                        'error' => true,
                        'message' => $lang->get('error_bad_credentials'),
                    ],
                    'encode'
                );
            }

            return changeUserLDAPAuthenticationPassword(
                (int) $session->get('user-id'),
                $dataReceived['previous_password'],
                $userPassword,
                $SETTINGS
            );

        /*
         * test_current_user_password_is_correct
         */
        case 'test_current_user_password_is_correct'://action_password
            // IMPORTANT: Passwords should NOT be sanitized (fix 3.1.5.10)
            return isUserPasswordCorrect(
                (int) $session->get('user-id'),
                requestedUserPassword($dataReceived, 'password'),
                (string) filter_var($dataReceived['otp'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                $SETTINGS
            );

        /*
         * Default case
         */
        default :
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
    }
}

/**
 * Handler for all user tasks
 *
 * @param string $post_type
 * @param array<array-key, mixed> $dataReceived
 * @param array $SETTINGS
 * @param string $post_key
 * @return string
 */
function userHandler(string $post_type, array $dataReceived, array $SETTINGS, string $post_key): string
{
    $session = SessionManager::getSession();

    // List of post types allowed to all users
    $all_users_can_access = [
        'get_user_info',
        'increase_session_time',
        'generate_password',
        'generate_smart_password',
        'refresh_list_items_seen',
        'ga_generate_qr',
        'user_get_session_time',
        'save_user_location',
        'notifications_list',
        'notifications_mark_read'
    ];

    // Default values
    $filtered_user_id = (int) $session->get('user-id');
    // Tells if the current session is allowed to administrate the user targeted
    // by the payload. Stays false for an anonymous caller, and for a standard
    // user even when the payload targets their own account. Never derive this
    // from a client provided value.
    $sessionCanManageTargetUser = false;

    // User can't manage users and requested type is administrative.
    if ((int) $session->get('user-admin') !== 1 &&
        (int) $session->get('user-manager') !== 1 &&
        (int) $session->get('user-can_manage_all_users') !== 1 &&
        !in_array($post_type, $all_users_can_access)) {

        return prepareExchangedData(
            array(
                'error' => true,
            ),
            'encode'
        );
    }

    if (isset($dataReceived['user_id'])) {
        // Get info about user to modify
        $targetUserInfos = DB::queryFirstRow(
            'SELECT admin, gestionnaire, can_manage_all_users, isAdministratedByRole FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $dataReceived['user_id']
        );

        if (
            // Administrator user
            (int) $session->get('user-admin') === 1
            // Manager of basic/ro users in this role
            || ((int) $session->get('user-manager') === 1
                && in_array($targetUserInfos['isAdministratedByRole'], $session->get('user-roles_array'))
                && (int) $targetUserInfos['admin'] !== 1
                && (int) $targetUserInfos['can_manage_all_users'] !== 1
                && (int) $targetUserInfos['gestionnaire'] !== 1)
            // Manager of all basic/ro users
            || ((int) $session->get('user-can_manage_all_users') === 1
                && (int) $targetUserInfos['admin'] !== 1
                && (int) $targetUserInfos['can_manage_all_users'] !== 1
                && (int) $targetUserInfos['gestionnaire'] !== 1)
        ) {
            // This user is allowed to modify other users.
            $filtered_user_id = (int) $dataReceived['user_id'];
            $sessionCanManageTargetUser = true;
        }
    }

    switch ($post_type) {
        /*
        * Get info 
        */
        case 'get_user_info'://action_user
            return getUserInfo(
                (int) $filtered_user_id,
                $SETTINGS
            );

        /*
        * Notification centre (D2) — list the user's inbox
        */
        case 'notifications_list'://action_user
            return notificationsListForUser((int) $session->get('user-id'), $SETTINGS);

        /*
        * Notification centre (D2) — mark notifications as read
        */
        case 'notifications_mark_read'://action_user
            return notificationsMarkRead((int) $session->get('user-id'), $dataReceived, $SETTINGS);

        /*
        * Increase the session time of User
        */
        case 'increase_session_time'://action_user
            return increaseSessionDuration(
                (int) filter_input(INPUT_POST, 'duration', FILTER_SANITIZE_NUMBER_INT),
                webSessionEffectiveMaxMinutes(
                    isset($SETTINGS['maximum_session_expiration_time']) === true ? (int) $SETTINGS['maximum_session_expiration_time'] : 60,
                    (int) $session->get('user-max_session_duration')
                )
            );

        /*
        * Generate a password generic
        */
        case 'generate_password'://action_user
            return generateGenericPassword(
                (int) filter_input(INPUT_POST, 'size', FILTER_SANITIZE_NUMBER_INT),
                (bool) filter_input(INPUT_POST, 'secure_pwd', FILTER_VALIDATE_BOOLEAN),
                (bool) filter_input(INPUT_POST, 'lowercase', FILTER_VALIDATE_BOOLEAN),
                (bool) filter_input(INPUT_POST, 'capitalize', FILTER_VALIDATE_BOOLEAN),
                (bool) filter_input(INPUT_POST, 'numerals', FILTER_VALIDATE_BOOLEAN),
                (bool) filter_input(INPUT_POST, 'symbols', FILTER_VALIDATE_BOOLEAN),
                $SETTINGS
            );

        /*
        * Generate a password meeting the folder's minimum complexity requirement
        */
        case 'generate_smart_password'://action_user
            $securePwd = (bool) filter_input(INPUT_POST, 'secure_pwd', FILTER_VALIDATE_BOOLEAN);
            return prepareExchangedData(
                (new PasswordGeneratorService())->generateForFolder(
                    (int) filter_input(INPUT_POST, 'folder_id', FILTER_SANITIZE_NUMBER_INT),
                    (int) filter_input(INPUT_POST, 'size', FILTER_SANITIZE_NUMBER_INT),
                    $securePwd || (bool) filter_input(INPUT_POST, 'lowercase', FILTER_VALIDATE_BOOLEAN),
                    $securePwd || (bool) filter_input(INPUT_POST, 'capitalize', FILTER_VALIDATE_BOOLEAN),
                    $securePwd || (bool) filter_input(INPUT_POST, 'numerals', FILTER_VALIDATE_BOOLEAN),
                    $securePwd || (bool) filter_input(INPUT_POST, 'symbols', FILTER_VALIDATE_BOOLEAN),
                    (int) ($SETTINGS['pwd_maximum_length'] ?? 0)
                ),
                'encode'
            );

        /*
        * Refresh one tab of the Quick access panel (recent / frequent / starred)
        */
        case 'refresh_list_items_seen'://action_user
            if ($session->has('user-id')) {
                return refreshUserItemsSeenList(
                    $SETTINGS,
                    (string) ($dataReceived['scope'] ?? 'recent')
                );

            } else {
                return json_encode(
                    array(
                        'error' => '',
                        'scope' => 'recent',
                        'starred_available' => false,
                        'html_json' => '',
                    ),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                );
            }

        /*
        * This will generate the QR Google Authenticator
        */
        case 'ga_generate_qr'://action_user
            // This action is reachable without a session (first MFA enrollment from
            // the login page). The administrative flavour, which resets someone
            // else's MFA without knowing their password, is granted by the session
            // only, never by a value taken from the payload.
            return generateQRCode(
                (int) $filtered_user_id,
                $sessionCanManageTargetUser,
                (string) filter_var($dataReceived['send_email'] ?? '', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (string) filter_var($dataReceived['login'] ?? '', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                // Never sanitized: verified as typed, like the sign-in does
                teampassDecodeTransportSecret(
                    (string) ($dataReceived['pwd'] ?? ''),
                    (int) ($dataReceived['pwd_is_b64'] ?? 0) === 1
                ),
                (string) filter_var($dataReceived['token'] ?? '', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                $SETTINGS
            );

        /*
        * This will set the user ready
        */
        case 'user_is_ready'://action_user
            return userIsReady(
                (int) $filtered_user_id
            );

        /*
        * This post type is used to check if the user session is still valid
        */
        case 'user_get_session_time'://action_user
            return userGetSessionTime(
                (int) $session->get('user-id'),
                webSessionEffectiveMaxMinutes(
                    (int) $SETTINGS['maximum_session_expiration_time'],
                    (int) $session->get('user-max_session_duration')
                ),
            );

        case 'save_user_location'://action_user
            if (
                isSaveUserLocationRequestValid(
                    $dataReceived,
                    $post_key,
                    (string) $session->get('key')
                ) === false
            ) {
                http_response_code(400);

                return prepareExchangedData(
                    array(
                        'error' => true,
                    ),
                    'encode'
                );
            }

            return userSaveIp(
                (int) $session->get('user-id')
            );

        /*
        * Default case
        */
        default :
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
    }
}

/**
 * Handler for all mail tasks
 *
 * @param string $post_type
 * @param array<array-key, mixed> $dataReceived
 * @param array $SETTINGS
 * @return string
 */
function mailHandler(string $post_type, array $dataReceived, array $SETTINGS): string
{
    $session = SessionManager::getSession();

    switch ($post_type) {
        /*
         * CASE
         * Send email
         */
        case 'mail_me'://action_mail
            // Get info about user to send email
            $data_user = DB::queryFirstRow(
                'SELECT admin, gestionnaire, can_manage_all_users, isAdministratedByRole, user_language FROM ' . prefixTable('users') . '
                WHERE email = %s',
                filter_var($dataReceived['receipt'], FILTER_SANITIZE_FULL_SPECIAL_CHARS)
            );

            // Unknown email address
            if (!$data_user) {
                return prepareExchangedData(
                    array(
                        'error' => true,
                    ),
                    'encode'
                );
            }

            // The subject and the body are NEVER taken from the request: only an
            // identifier from the email templates catalog is accepted, and the text
            // is resolved server-side. Before that, a manager could mail arbitrary
            // content to the users they administrate.
            $mailCatalog = emailTemplatesCatalog();
            $mailTemplateId = (string) filter_var($dataReceived['template'] ?? '', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            if (isset($mailCatalog[$mailTemplateId]) === false
                || empty($mailCatalog[$mailTemplateId]['subject_key']) === true
            ) {
                return prepareExchangedData(
                    array(
                        'error' => true,
                    ),
                    'encode'
                );
            }
            $mailTemplate = $mailCatalog[$mailTemplateId];

            // Resolved in the RECIPIENT's language, not the sender's, and through
            // Language::get() so an administrator customization applies.
            $recipientLanguageName = trim((string) ($data_user['user_language'] ?? ''));
            if ($recipientLanguageName === '' || $recipientLanguageName === '0') {
                $recipientLanguageName = (string) ($SETTINGS['default_language'] ?? 'english');
            }
            $recipientLanguage = new Language($recipientLanguageName);

            $mailSubject = getEmailTemplateSubject($mailTemplateId, $recipientLanguage);
            $mailBody = $recipientLanguage->get((string) $mailTemplate['body_key']);

            // Only the placeholders this template declares may be substituted
            $mailReplace = [];
            foreach ((array) filter_var_array((array) ($dataReceived['pre_replace'] ?? []), FILTER_SANITIZE_FULL_SPECIAL_CHARS) as $token => $value) {
                if (in_array($token, (array) $mailTemplate['tokens'], true) === true) {
                    $mailReplace[$token] = (string) $value;
                }
            }

            // Only administrators and managers can send mails
            if (
                // Administrator user
                (int) $session->get('user-admin') === 1
                // Manager of basic/ro users in this role
                || ((int) $session->get('user-manager') === 1
                    && in_array($data_user['isAdministratedByRole'], $session->get('user-roles_array'))
                    && (int) $data_user['admin'] !== 1
                    && (int) $data_user['can_manage_all_users'] !== 1
                    && (int) $data_user['gestionnaire'] !== 1)
                // Manager of all basic/ro users
                || ((int) $session->get('user-can_manage_all_users') === 1
                    && (int) $data_user['admin'] !== 1
                    && (int) $data_user['can_manage_all_users'] !== 1
                    && (int) $data_user['gestionnaire'] !== 1)
            ) {
                return sendMailToUser(
                    filter_var($dataReceived['receipt'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                    $mailBody,
                    $mailSubject,
                    $mailReplace,
                    true
                );
            }

            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
        /*
        * Send emails not sent
        */
        case 'send_waiting_emails'://mail
            // Administrative task
            if ((int) $session->get('user-admin') !== 1) {
                return prepareExchangedData(
                    array(
                        'error' => true,
                    ),
                    'encode'
                );
            }

            sendEmailsNotSent(
                $SETTINGS
            );
            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => 'mail_sent',
                ),
                'encode'
            );

        /*
        * Default case
        */
        default :
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
    }
}

/**
 * Handler for all key related tasks
 *
 * @param string $post_type
 * @param array<array-key, mixed> $dataReceived
 * @param array $SETTINGS
 * @return string
 */
function keyHandler(string $post_type, array $dataReceived, array $SETTINGS): string
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    // List of post types allowed to all users
    $all_users_can_access = [
        'change_private_key_encryption_password',
        'user_new_keys_generation',
        'generate_temporary_encryption_key'
    ];

    $individual_user_can_perform = [
        'user_psk_reencryption',
        'change_private_key_encryption_password',
        'user_only_personal_items_encryption'
    ];

    // Default values
    $filtered_user_id = $session->get('user-id');

    if (isset($dataReceived['user_id'])) {
        // Get info about user to modify
        $targetUserInfos = DB::queryFirstRow(
            'SELECT admin, gestionnaire, can_manage_all_users, isAdministratedByRole FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $dataReceived['user_id']
        );
        
        if (
            (
                (
                    // Administrator user
                    (int) $session->get('user-admin') === 1
                    // Manager of basic/ro users in this role
                    || ((int) $session->get('user-manager') === 1
                        && in_array($targetUserInfos['isAdministratedByRole'], $session->get('user-roles_array'))
                        && (int) $targetUserInfos['admin'] !== 1
                        && (int) $targetUserInfos['can_manage_all_users'] !== 1
                        && (int) $targetUserInfos['gestionnaire'] !== 1)
                    // Manager of all basic/ro users
                    || ((int) $session->get('user-can_manage_all_users') === 1
                        && (int) $targetUserInfos['admin'] !== 1
                        && (int) $targetUserInfos['can_manage_all_users'] !== 1
                        && (int) $targetUserInfos['gestionnaire'] !== 1)
                ) && in_array($post_type, $all_users_can_access)
            )
            || (in_array($post_type, $individual_user_can_perform) && $dataReceived['user_id'] === $session->get('user-id'))
        ) {
            // This user is allowed to modify other users.
            // Or this user is allowed to perform an action on his account.
            $filtered_user_id = $dataReceived['user_id'];
        } else {
            // User can't manage users and requested type is administrative.
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            ); 
        }
    }

    switch ($post_type) {
        /*
         * Generate a temporary encryption key for user
         */
        case 'generate_temporary_encryption_key'://action_key
            return generateOneTimeCode(
                (int) filter_var($filtered_user_id, FILTER_SANITIZE_NUMBER_INT)
            );

        /*
         * user_sharekeys_reencryption_next
         */
        case 'user_sharekeys_reencryption_next'://action_key
            return continueReEncryptingUserSharekeys(
                (int) filter_var($filtered_user_id, FILTER_SANITIZE_NUMBER_INT),
                (bool) filter_var($dataReceived['self_change'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (string) filter_var($dataReceived['action'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (int) filter_var($dataReceived['start'], FILTER_SANITIZE_NUMBER_INT),
                (int) filter_var($dataReceived['length'], FILTER_SANITIZE_NUMBER_INT),
                $SETTINGS
            );

        /*
         * user_psk_reencryption
         */
        case 'user_psk_reencryption'://action_key
            return migrateTo3_DoUserPersonalItemsEncryption(
                (int) filter_var($filtered_user_id, FILTER_SANITIZE_NUMBER_INT),
                (int) filter_var($dataReceived['start'], FILTER_SANITIZE_NUMBER_INT),
                (int) filter_var($dataReceived['length'], FILTER_SANITIZE_NUMBER_INT),
                (int) filter_var($dataReceived['lastId'] ?? 0, FILTER_SANITIZE_NUMBER_INT),
                // A saltkey is a secret: never sanitized, compared as typed
                is_string($dataReceived['userPsk'] ?? null) === true ? $dataReceived['userPsk'] : '',
                $SETTINGS
            );

        /*
         * User's public/private keys change
         */
        case 'change_private_key_encryption_password'://action_key

            // IMPORTANT: Passwords should NOT be sanitized (fix 3.1.5.10)
            $newPassword = requestedUserPassword($dataReceived, 'new_code');

            // Get current user hash
            $userHash = DB::queryFirstRow(
                "SELECT pw FROM " . prefixtable('users') . " WHERE id = %d;",
                $session->get('user-id')
            )['pw'];

            $passwordManager = new PasswordManager();

            // Verify provided user password
            if (!$passwordManager->verifyPassword($userHash, $newPassword)) {
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_bad_credentials'),
                    ),
                    'encode'
                );
            }

            return changePrivateKeyEncryptionPassword(
                (int) filter_var($filtered_user_id, FILTER_SANITIZE_NUMBER_INT),
                (string) $dataReceived['current_code'],
                (string) $newPassword,
                (string) filter_var($dataReceived['action_type'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                $SETTINGS
            );

        /*
         * Launch user keys change on his demand
         */
        case 'user_new_keys_generation'://action_key

            // A generated password is returned in clear: only for another account the caller
            // manages, never for the caller's own one (GHSA-p84q-3h9h-qvh6).
            $keysTargetUserId = (int) filter_var($filtered_user_id, FILTER_SANITIZE_NUMBER_INT);
            $keysForAnotherUser = isset($dataReceived['user_id']) === true
                && $keysTargetUserId !== (int) $session->get('user-id');

            // The caller's own password; for another account the field is not the target's password
            $userPassword = $keysForAnotherUser === false
                ? requestedUserPassword($dataReceived, 'user_pwd')
                : $dataReceived['user_pwd'];
            $generateUserNewPassword = userKeysGenerationMayGeneratePassword(
                isset($dataReceived['user_id']) === true,
                $keysTargetUserId,
                (int) $session->get('user-id'),
                isset($dataReceived['generate_user_new_password']) === true
                    && filter_var($dataReceived['generate_user_new_password'], FILTER_VALIDATE_BOOLEAN) === true
            );

            // Don't generate new user password -> verify it
            if ($generateUserNewPassword === false) {

                // Get current user hash
                $userHash = DB::queryFirstRow(
                    "SELECT pw FROM " . prefixtable('users') . " WHERE id = %d;",
                    $session->get('user-id')
                )['pw'];

                $passwordManager = new PasswordManager();

                // Verify provided user password
                if (!$passwordManager->verifyPassword($userHash, $userPassword)) {
                    return prepareExchangedData(
                        array(
                            'error' => true,
                            'message' => $lang->get('error_bad_credentials'),
                        ),
                        'encode'
                    );
                }
            }

            $keysResult = handleUserKeys(
                $keysTargetUserId,
                (string) $userPassword,
                isset($SETTINGS['maximum_number_of_items_to_treat']) === true ? (int) $SETTINGS['maximum_number_of_items_to_treat'] : NUMBER_ITEMS_IN_BATCH,
                (string) filter_var($dataReceived['encryption_key'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (bool) filter_var($dataReceived['delete_existing_keys'], FILTER_VALIDATE_BOOLEAN),
                (bool) filter_var($dataReceived['send_email_to_user'], FILTER_VALIDATE_BOOLEAN),
                (bool) filter_var($dataReceived['encrypt_with_user_pwd'], FILTER_VALIDATE_BOOLEAN),
                $generateUserNewPassword,
                (string) filter_var($dataReceived['email_body'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (bool) filter_var($dataReceived['user_self_change'], FILTER_VALIDATE_BOOLEAN),
                (string) filter_var($dataReceived['recovery_public_key'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (string) filter_var($dataReceived['recovery_private_key'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (bool) isset($dataReceived['user_has_to_encrypt_personal_items_after']) === true ? filter_var($dataReceived['user_has_to_encrypt_personal_items_after'], FILTER_VALIDATE_BOOLEAN) : false,
            );

            // The other account now has a new password and key pair: end its open sessions,
            // as an administrator disconnect does (GHSA-p84q-3h9h-qvh6).
            if ($keysForAnotherUser === true) {
                $keysOutcome = prepareExchangedData($keysResult, 'decode');
                if (is_array($keysOutcome) === true && ($keysOutcome['error'] ?? true) === false) {
                    tpRevokeUserSessions($keysTargetUserId);
                }
            }

            return $keysResult;

        case 'user_only_personal_items_encryption': //action_key
            // IMPORTANT: Passwords should NOT be sanitized (fix 3.1.5.10)
            // The target is always the resolved user, never the "userId" sent by the browser:
            // the guard above only inspects "user_id" (GHSA-6rq2-hf9c-cxh2).
            return setUserOnlyPersonalItemsEncryption(
                (string) ($dataReceived['userPreviousPwd'] ?? ''),
                (string) ($dataReceived['userCurrentPwd'] ?? ''),
                (bool) filter_var($dataReceived['skipPasswordChange'] ?? false, FILTER_VALIDATE_BOOLEAN),
                (int) filter_var($filtered_user_id, FILTER_SANITIZE_NUMBER_INT),
            );

        /*
         * Default case
         */
        default :
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
    }
}

/**
 * Handler for all system tasks
 *
 * @param string $post_type
 * @param array<array-key, mixed> $dataReceived
 * @param array $SETTINGS
 * @return string
 */
function systemHandler(string $post_type, array $dataReceived, array $SETTINGS): string
{
    $session = SessionManager::getSession();
    switch ($post_type) {
        /*
        * How many items for this user
        */
        case 'get_number_of_items_to_treat'://action_system
            // Always the caller: a posted "user_id" would reveal the sharekey count
            // of any account (GHSA-g5pv-mpf4-9855).
            return getNumberOfItemsToTreat(
                (int) $session->get('user-id'),
                $SETTINGS
            );

        /*
         * Sending statistics
         */
        case 'sending_statistics'://action_system
            sendingStatistics(
                $SETTINGS
            );
            return prepareExchangedData(
                array(
                    'error' => false,
                ),
                'encode'
            );

         /*
         * Generate BUG report
         */
        case 'generate_bug_report'://action_system

            // Only administrators can see this confidential informations.
            if ((int) $session->get('user-admin') !== 1) {
                return prepareExchangedData(
                    array(
                        'error' => false,
                    ),
                    'encode'
                );
            }

            return generateBugReport(
                (array) $dataReceived,
                $SETTINGS
            );

        /*
         * get_teampass_settings
         */
        case 'get_teampass_settings'://action_system

            // Encrypt data to return
            return prepareExchangedData(
                array_intersect_key(
                    $SETTINGS, 
                    array(
                        'ldap_user_attribute' => '',
                        'enable_pf_feature' => '',
                        'clipboard_life_duration' => '',
                        'enable_favourites' => '',
                        'copy_to_clipboard_small_icons' => '',
                        'enable_attachment_encryption' => '',
                        'google_authentication' => '',
                        'agses_authentication_enabled' => '',
                        'yubico_authentication' => '',
                        'duo' => '',
                        'personal_saltkey_security_level' => '',
                        'enable_tasks_manager' => '',
                        'insert_manual_entry_item_history' => '',
                        'show_item_data' => '',
                    )
                ),
                'encode'
            );

        /*
         * Get online users status for footer indicator / drawer
         */
        case 'get_online_users_status'://action_system
            $includeUsers = isset($dataReceived['include_users']) === true
                ? (int) filter_var($dataReceived['include_users'], FILTER_SANITIZE_NUMBER_INT)
                : 0;

            $canViewList = isset($SETTINGS['show_online_users_list']) === true
                && (int) $SETTINGS['show_online_users_list'] === 1;

            if ($includeUsers === 1 && $canViewList === true) {
                $onlineUsers = DB::query(
                    'SELECT id, login, name, lastname, avatar
                    FROM ' . prefixTable('users') . "
                    WHERE session_end > %i
                      AND disabled = %i
                      AND deleted_at IS NULL
                      AND LOWER(login) NOT IN ('tp', 'otv', 'api')
                    ORDER BY
                        CASE WHEN lastname IS NULL OR lastname = '' THEN 1 ELSE 0 END ASC,
                        lastname ASC,
                        name ASC,
                        login ASC",
                    time(),
                    0
                );

                $onlineUsersList = [];
                foreach ($onlineUsers as $user) {
                    $onlineUsersList[] = array(
                        'id' => (int) $user['id'],
                        'login' => isset($user['login']) === true ? (string) $user['login'] : '',
                        'name' => isset($user['name']) === true ? (string) $user['name'] : '',
                        'lastname' => isset($user['lastname']) === true ? (string) $user['lastname'] : '',
                        'avatar_url' => (empty(isset($user['avatar']) === true ? trim((string) $user['avatar']) : '') === true
                            ? (string) $SETTINGS['cpassman_url'] . '/assets/images/photo.jpg'
                            : (string) $SETTINGS['cpassman_url'] . '/assets/avatars/' . rawurlencode(trim((string) $user['avatar']))),
                    );
                }

                return prepareExchangedData(
                    array(
                        'error' => false,
                        'count' => count($onlineUsersList),
                        'can_view_list' => true,
                        'users' => $onlineUsersList,
                    ),
                    'encode'
                );
            }

            $onlineUsersCount = (int) DB::queryFirstField(
                'SELECT COUNT(*)
                FROM ' . prefixTable('users') . "
                WHERE session_end > %i
                  AND disabled = %i
                  AND deleted_at IS NULL
                  AND LOWER(login) NOT IN ('tp', 'otv', 'api')",
                time(),
                0
            );

            return prepareExchangedData(
                array(
                    'error' => false,
                    'count' => $onlineUsersCount,
                    'can_view_list' => $canViewList,
                    'users' => array(),
                ),
                'encode'
            );

        /*
         * Generates a TOKEN with CRYPT
         */
        case 'save_token'://action_system
            $token = GenerateCryptKey(
                null !== filter_input(INPUT_POST, 'size', FILTER_SANITIZE_NUMBER_INT) ? (int) filter_input(INPUT_POST, 'size', FILTER_SANITIZE_NUMBER_INT) : 20,
                null !== filter_input(INPUT_POST, 'secure', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'secure', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'numeric', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'numeric', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'capital', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'capital', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'symbols', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'symbols', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'lowercase', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'lowercase', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false
            );
            
            // store in DB
            DB::insert(
                prefixTable('tokens'),
                array(
                    'user_id' => (int) $session->get('user-id'),
                    'token' => $token,
                    'reason' => filter_input(INPUT_POST, 'reason', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                    'creation_timestamp' => time(),
                    'end_timestamp' => time() + filter_input(INPUT_POST, 'duration', FILTER_SANITIZE_NUMBER_INT), // in secs
                )
            );

            return '[{"token" : "' . $token . '"}]';
        

        /*
         * Generates a TOKEN
         */
        case 'generate_token'://action_system
            $token = GenerateCryptKey(
                null !== filter_input(INPUT_POST, 'size', FILTER_SANITIZE_NUMBER_INT) ? (int) filter_input(INPUT_POST, 'size', FILTER_SANITIZE_NUMBER_INT) : 20,
                null !== filter_input(INPUT_POST, 'secure', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'secure', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'numeric', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'numeric', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'capital', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'capital', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'symbols', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'symbols', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false,
                null !== filter_input(INPUT_POST, 'lowercase', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ? filter_input(INPUT_POST, 'lowercase', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : false
            );

            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                    'token' => $token,
                ),
                'encode'
            );

        /*
        * Default case
        */
        default :
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
    }
}

/**
 * Handler for all utility tasks
 *
 * @param string $post_type
 * @param array<array-key, mixed> $dataReceived
 * @param array $SETTINGS
 * @return string
 */
function utilsHandler(string $post_type, array $dataReceived, array $SETTINGS): string
{
    switch ($post_type) {
        /*
         * generate_an_otp
         */
        case 'generate_an_otp'://action_utils
            return generateAnOTP(
                (string) filter_var($dataReceived['label'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                (bool) filter_var($dataReceived['with_qrcode'], FILTER_VALIDATE_BOOLEAN),
                (string) filter_var($dataReceived['secret_key'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            );

        /*
         * Icons offered by the icon picker (item and folder icons)
         */
        case 'get_icon_catalog'://action_utils
            require_once __DIR__ . '/icon_catalog_logic.php';
            $iconCatalog = iconCatalogLoad(TEAMPASS_ROOT . '/public/plugins/fontawesome-free/metadata/icons.json');
            return prepareExchangedData(
                $iconCatalog === null ? ['error' => true] : ['error' => false] + $iconCatalog,
                'encode'
            );


        /*
         * Default case
         */
        default :
            return prepareExchangedData(
                array(
                    'error' => true,
                ),
                'encode'
            );
    }
}

/**
 * Permits to set the user ready
 *
 * @param integer $userid
 * @return string
 */
function userIsReady(int $userid): string
{
    DB::update(
        prefixTable('users'),
        array(
            'is_ready_for_usage' => 1,
        ),
        'id = %i',
        $userid
    );

    // Send back
    return prepareExchangedData(
        array(
            'error' => false,
        ),
        'encode'
    ); 
}


/**
 * Permits to set the user ready
 *
 * @param integer $userid
 * @return string
 */
function userGetSessionTime(int $userid, int $maximum_session_expiration_time): string
{
    $session = SessionManager::getSession();
    // Send back
    return prepareExchangedData(
        array(
            'error' => false,
            'timestamp' => $session->get('user-session_duration'),
            'max_time_to_add' => intdiv((($maximum_session_expiration_time*60) - ((int) $session->get('user-session_duration') - time())), 60),
            'max_session_duration' => $maximum_session_expiration_time,
        ),
        'encode'
    ); 
}

/**
 * Save the user's IP
 *
 * The caller is responsible for validating the request: this function always writes.
 *
 * @param integer $userID
 * @return string
 */
function userSaveIp(int $userID): string
{
    DB::update(
        prefixTable('users'),
        array(
            'user_ip' => getClientIpServer(),
            'user_ip_lastdate' => time(),
        ),
        'id = %i',
        $userID
    );

    return prepareExchangedData(
        array(
            'error' => false,
        ),
        'encode'
    );
}

/**
 * Provides the number of items
 *
 * @param int   $userId     User ID
 * @param array $SETTINGS   TeampassSettings
 *
 * @return string
 */
function getNumberOfItemsToTreat(
    int $userId,
    array $SETTINGS
): string
{
    // get number of items
    DB::queryFirstRow(
        'SELECT increment_id
        FROM ' . prefixTable('sharekeys_items') .
        ' WHERE user_id = %i',
        $userId
    );

    // Send back
    return prepareExchangedData(
        array(
            'error' => false,
            'nbItems' => DB::count(),
        ),
        'encode'
    );
}


/**
 * 
 */
function changePassword(
    string $post_new_password,
    string $post_current_password,
    int $post_password_complexity,
    string $post_change_request,
    int $post_user_id,
    array $SETTINGS
): string
{
    $session = SessionManager::getSession();
    
    // Create password hash
    $passwordManager = new PasswordManager();
    $post_new_password_hashed = $passwordManager->hashPassword($post_new_password);

    // Load user's language
    $lang = new Language($session->get('user-language') ?? 'english');

    // User has decided to change is PW
    if ($post_change_request === 'reset_user_password_expected'
        || $post_change_request === 'user_decides_to_change_password'
    ) {
        // Check that current user is correct
        if ((int) $post_user_id !== (int) $session->get('user-id')) {
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ),
                'encode'
            );
        }

        // check if expected security level is reached
        $dataUser = DB::queryFirstRow(
            'SELECT u.*, pk.private_key AS private_key
            FROM ' . prefixTable('users') . ' AS u
            LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
            WHERE u.id = %i',
            $post_user_id
        );

        // The current password is the proof of ownership: without it, whoever holds the
        // session would set a password of their choice (GHSA-p84q-3h9h-qvh6).
        if (is_array($dataUser) === false
            || $post_current_password === ''
            || $passwordManager->verifyPassword((string) $dataUser['pw'], $post_current_password) === false
        ) {
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_bad_credentials'),
                ),
                'encode'
            );
        }

        // check if badly written
        $dataUser['fonction_id'] = array_filter(
            explode(',', str_replace(';', ',', $dataUser['fonction_id']))
        );
        $dataUser['fonction_id'] = implode(',', $dataUser['fonction_id']);
        DB::update(
            prefixTable('users'),
            array(
                'fonction_id' => $dataUser['fonction_id'],
            ),
            'id = %i',
            $post_user_id
        );

        if (empty($dataUser['fonction_id']) === false) {
            $data = DB::queryFirstRow(
                'SELECT complexity
                FROM ' . prefixTable('roles_title') . '
                WHERE id IN (' . $dataUser['fonction_id'] . ')
                ORDER BY complexity DESC'
            );
        } else {
            // In case user has no roles yet
            $data = array();
            $data['complexity'] = 0;
        }

        if ((int) $post_password_complexity < (int) $data['complexity']) {
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => '<div style="margin:10px 0 10px 15px;">' . $lang->get('complexity_level_not_reached') . '.<br>' .
                        $lang->get('expected_complexity_level') . ': <b>' . TP_PW_COMPLEXITY[$data['complexity']][1] . '</b></div>',
                ),
                'encode'
            );
        }

        // Check that the 2 passwords are differents
        if ($post_current_password === $post_new_password) {
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('password_already_used'),
                ),
                'encode'
            );
        }

        // BEfore updating, check that the pwd is correct
        if ($passwordManager->verifyPassword($post_new_password_hashed, $post_new_password) === true && empty($dataUser['private_key']) === false) {
            $special_action = 'none';
            $privateKeyClear = (string) $session->get('user-private_key');
            if ($post_change_request === 'reset_user_password_expected') {
                $privateKeyClear = decryptPrivateKey($post_current_password, $dataUser['private_key']);
            }

            // Never re-encrypt an empty private key: it would replace the user's real key and lock them out
            if ($privateKeyClear === '') {
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('private_key_decryption_failed'),
                    ),
                    'encode'
                );
            }

            $newEncryptedPrivateKey = encryptPrivateKey($post_new_password, $privateKeyClear);

            // update sessions, only once the change is certain
            $session->set('user-private_key', $privateKeyClear);
            $session->set('user-last_pw_change', mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('y')));
            $session->set('user-validite_pw', 1);

            // update DB
            DB::update(
                prefixTable('users'),
                array(
                    'pw' => $post_new_password_hashed,
                    'last_pw_change' => mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('y')),
                    'special' => $special_action,
                    'private_key' => $newEncryptedPrivateKey,
                ),
                'id = %i',
                $post_user_id
            );

            // Store private key in dedicated table
            insertPrivateKeyWithCurrentFlag($post_user_id, $newEncryptedPrivateKey);

            // update LOG
            logEvents($SETTINGS, 'user_mngt', 'at_user_pwd_changed', (string) $session->get('user-id'), $session->get('user-login'), (string) $post_user_id);

            // Whoever shares this session (a stolen cookie) must not outlive the change
            tpRenewSessionAfterPasswordChange($post_user_id);

            // Send back
            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                ),
                'encode'
            );
        }
        // Send back
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('pw_hash_not_correct'),
            ),
            'encode'
        );
    }
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_not_allowed_to'),
        ),
        'encode'
    );
}

/**
 * Generate a new MFA secret and temporary code for a user.
 *
 * Two callers are supported:
 *  - self service enrollment from the login page, without any session: the user
 *    proves ownership of the account with their password;
 *  - administrative reset from the users management page: the session already
 *    proved it may administrate the target user, so no password is required.
 *
 * @param int    $post_id        Target user id, resolved server side (0 when unauthenticated).
 * @param bool   $isAdminDemand  True only when the session may administrate the target user.
 * @param string $post_send_mail Send the temporary code by email when equal to 1.
 * @param string $post_login     Login provided by the caller (self service only).
 * @param string $post_pwd       Password provided by the caller (self service only).
 * @param string $post_token     Anti replay token.
 * @param array  $SETTINGS       Teampass settings.
 *
 * @return string Encoded answer.
 */
function generateQRCode(
    $post_id,
    bool $isAdminDemand,
    $post_send_mail,
    $post_login,
    $post_pwd,
    $post_token,
    array $SETTINGS
): string
{
    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    // This action is reachable without a session, so a self service demand must be
    // throttled exactly like a login attempt. The lock is checked before looking
    // the user up, otherwise an unknown login would never be slowed down and the
    // whole user base could be enumerated at full speed.
    if ($isAdminDemand === false
        && getAuthenticationLockUntil((string) $post_login, getClientIpServer()) !== null
    ) {
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('bruteforce_account_locked'),
            ),
            'encode'
        );
    }

    // Check if user exists
    if (isValueSetNullEmpty($post_id) === true) {
        // Get data about user
        $dataUser = DB::queryFirstRow(
            'SELECT id, email, pw, ga, ga_temporary_code
            FROM ' . prefixTable('users') . '
            WHERE login = %s',
            $post_login
        );
    } else {
        $dataUser = DB::queryFirstRow(
            'SELECT id, login, email, pw, ga, ga_temporary_code
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $post_id
        );
        $post_login = $dataUser['login'] ?? $post_login;
    }
    // Get number of returned users
    $counter = DB::count();

    // Do treatment
    if ($counter === 0) {
        // Not a registered user !
        logEvents($SETTINGS, 'failed_auth', 'user_not_exists', '', stripslashes((string) $post_login), stripslashes((string) $post_login));
        if ($isAdminDemand === false) {
            addFailedAuthentication((string) $post_login, getClientIpServer(), $SETTINGS);
        }
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('no_user'),
            ),
            'encode'
        );
    }

    // The password is the only credential proving the caller owns this account,
    // so it is mandatory for every non administrative demand. It is checked in
    // positive logic: a missing password, or a user row without any password,
    // must never let the check be skipped.
    if ($isAdminDemand === false) {
        $passwordManager = new PasswordManager();
        if (
            isValueSetNullEmpty($post_pwd) === true
            || isValueSetNullEmpty($dataUser['pw']) === true
            || $passwordManager->verifyPassword($dataUser['pw'], $post_pwd) === false
        ) {
            // checked the given password
            logEvents($SETTINGS, 'failed_auth', 'password_is_not_correct', '', stripslashes((string) $post_login), stripslashes((string) $post_login));
            addFailedAuthentication((string) $post_login, getClientIpServer(), $SETTINGS);
            // Answer strictly identical to the unknown login one: this action must
            // not tell an anonymous caller whether a login exists.
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('no_user'),
                ),
                'encode'
            );
        }
    }

    // A user who has already completed MFA enrollment can only regenerate a
    // code by themselves when the admin allows it (ga_reset_by_user). First
    // time enrollment (no secret yet, or temporary code still pending) is
    // always permitted, otherwise the user could never set up MFA. The admin
    // "users management" path is always allowed.
    $userAlreadyEnrolled = empty($dataUser['ga']) === false
        && (string) $dataUser['ga_temporary_code'] === 'done';
    if (isKeyExistingAndEqual('ga_reset_by_user', 0, $SETTINGS) === true
        && $isAdminDemand === false
        && $userAlreadyEnrolled === true
    ) {
        // User is not allowed to reset an existing code by themselves
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('ga_reset_blocked_by_admin'),
            ),
            'encode'
        );
    }

    if (empty($dataUser['email']) === true) {
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('no_email_set'),
            ),
            'encode'
        );
    }

    // Check if token already used
    $dataToken = DB::queryFirstRow(
        'SELECT end_timestamp, reason
        FROM ' . prefixTable('tokens') . '
        WHERE token = %s AND user_id = %i',
        $post_token,
        $dataUser['id']
    );
    $tokenId = '';
    if (DB::count() > 0 && is_null($dataToken['end_timestamp']) === false && $dataToken['reason'] === 'auth_qr_code') {
        // This token has already been used
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => 'TOKEN already used',//$lang->get('no_email_set'),
            ),
            'encode'
        );
    } elseif(DB::count() === 0) {
        // Store token for this action
        DB::insert(
            prefixTable('tokens'),
            array(
                'user_id' => (int) $dataUser['id'],
                'token' => $post_token,
                'reason' => 'auth_qr_code',
                'creation_timestamp' => time(),
            )
        );
        $tokenId = DB::insertId();
    }
    
    // generate new GA user code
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
        $dataUser['id']
    );

    // Log event
    logEvents($SETTINGS, 'user_connection', 'at_2fa_google_code_send_by_email', (string) $dataUser['id'], stripslashes($post_login), stripslashes($post_login));

    // Update token status
    DB::update(
        prefixTable('tokens'),
        [
            'end_timestamp' => time(),
        ],
        'id = %i',
        $tokenId
    );

    // send mail?
    if ((int) $post_send_mail === 1) {
        $queued = prepareSendingEmail(
            $lang->get('email_ga_subject'),
            str_replace(
                '#2FACode#',
                $gaTemporaryCode,
                $lang->get('email_ga_text')
            ),
            $dataUser['email']
        );
        if ($queued === false) {
            return prepareExchangedData([
                'error' => true,
                'message' => $lang->get('email_queue_failed'),
            ], 'encode');
        }

        // send back
        return prepareExchangedData(
            array(
                'error' => false,
                'message' => $post_send_mail,
                'email' => $dataUser['email'],
                'email_result' => str_replace(
                    '#email#',
                    '<b>' . obfuscateEmail($dataUser['email']) . '</b>',
                    addslashes($lang->get('admin_email_result_ok'))
                ),
            ),
            'encode'
        );
    }
    
    // send back
    return prepareExchangedData(
        array(
            'error' => false,
            'message' => '',
            'email' => $dataUser['email'],
            'email_result' => str_replace(
                '#email#',
                '<b>' . obfuscateEmail($dataUser['email']) . '</b>',
                addslashes($lang->get('admin_email_result_ok'))
            ),
        ),
        'encode'
    );
}

function sendEmailsNotSent(
    array $SETTINGS
)
{
    $emailSettings = new EmailSettings($SETTINGS);
    $emailService = new EmailService();

    if (isKeyExistingAndEqual('enable_send_email_on_user_login', 1, $SETTINGS) === true) {
        $row = DB::queryFirstRow(
            'SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
            'cron',
            'sending_emails'
        );

        if ((int) (time() - $row['valeur']) >= 300 || (int) $row['valeur'] === 0) {
            $rows = DB::query(
                'SELECT *
                FROM ' . prefixTable('emails') .
                ' WHERE status != %s',
                'sent'
            );
            foreach ($rows as $record) {
                // Send email
                $ret = json_decode(
                    $emailService->sendMail(
                        $record['subject'],
                        $record['body'],
                        $record['receivers'],
                        $emailSettings
                    ),
                    true
                );

                // update item_id in files table
                DB::update(
                    prefixTable('emails'),
                    array(
                        // sendMail() reports a failure as a boolean 'error', never as
                        // the string this used to compare against, so every email was
                        // flagged as sent even when the relay refused it.
                        'status' => empty($ret['error']) === false ? 'not_sent' : 'sent',
                    ),
                    'timestamp = %s',
                    $record['timestamp']
                );
            }
        }
        // update cron time
        DB::update(
            prefixTable('misc'),
            array(
                'valeur' => time(),
                'updated_at' => time(),
            ),
            'intitule = %s AND type = %s',
            'sending_emails',
            'cron'
        );
    }
}


/**
 * Tells if the Starred tab of the Quick access panel is available.
 *
 * Mirrors the gate of the Favorites page (app/pages/favourites.php): the feature
 * must be enabled and administrators are excluded, so the panel never offers a
 * tab that leads to a page the user cannot open.
 *
 * @param array $SETTINGS Teampass settings
 * @return bool
 */
function quickAccessStarredIsAvailable(array $SETTINGS): bool
{
    $session = SessionManager::getSession();

    return (int) ($SETTINGS['enable_favourites'] ?? 0) === 1
        && (int) ($session->get('user-admin') ?? 0) !== 1;
}

/**
 * Normalize a stored item string for display in the Quick access panel.
 *
 * Labels, logins and folder titles saved by older versions carry HTML entities
 * ("acc&egrave;s"). htmlspecialchars_decode() only knows the five XML entities and
 * leaves those untouched, so re-escaping turned them into a literal "acc&egrave;s"
 * on screen. Decoding the full HTML5 set fixes the accents; the client escapes the
 * result again before inserting it, so markup stored in a label stays inert.
 *
 * @param string|null $value Raw column value
 * @return string Plain text
 */
function quickAccessPlainText(?string $value): string
{
    return html_entity_decode(stripslashes((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Build one tab of the Quick access panel (right control sidebar).
 *
 * The three scopes read from tables that are maintained elsewhere:
 *  - recent   → users_latest_items.accessed_at  (fed by updateUserLatestItems())
 *  - frequent → users_latest_items.access_count (idem)
 *  - starred  → users_favorites                 (fed by the Favorites page)
 *
 * Every scope is re-authorized with securityPostureItemAccessSql(), so an item
 * whose folder rights were revoked disappears from the panel instead of failing
 * when clicked - and its label is never sent to the browser.
 *
 * @param string $scope    One of 'recent', 'frequent', 'starred'
 * @param array  $SETTINGS Teampass settings
 * @return string JSON payload
 */
function refreshUserItemsSeenList(
    array $SETTINGS,
    string $scope = 'recent'
): string
{
    $session = SessionManager::getSession();
    $userId = (int) $session->get('user-id');
    $userLogin = (string) $session->get('user-login');

    // Unknown scope falls back to the default tab rather than returning an error:
    // the panel must always render something.
    if (in_array($scope, ['recent', 'frequent', 'starred'], true) === false) {
        $scope = 'recent';
    }
    if ($scope === 'starred' && quickAccessStarredIsAvailable($SETTINGS) === false) {
        $scope = 'recent';
    }

    // Number of rows displayed. Historically seeded as max_latest_items.
    $maxItems = (int) ($SETTINGS['max_latest_items'] ?? 10);
    if ($maxItems <= 0) {
        $maxItems = 10;
    }

    $accessClause = securityPostureItemAccessSql($userId, 'i');

    // The scope only changes the source table, the metric and the ordering; the
    // item columns and the authorization predicate are common to the three.
    if ($scope === 'starred') {
        $sourceJoin = prefixTable('users_favorites') . ' AS src ON (src.item_id = i.id)';
        $metricColumn = 'UNIX_TIMESTAMP(src.created_at) AS metric';
        $accessClause .= ' AND i.deleted_at IS NULL';
        $orderBy = 'src.created_at DESC, src.increment_id DESC';
    } else {
        $sourceJoin = prefixTable('users_latest_items') . ' AS src ON (src.item_id = i.id)';
        $metricColumn = $scope === 'frequent'
            ? 'src.access_count AS metric'
            : 'UNIX_TIMESTAMP(src.accessed_at) AS metric';
        $orderBy = $scope === 'frequent'
            ? 'src.access_count DESC, src.accessed_at DESC'
            : 'src.accessed_at DESC';
    }

    $rows = DB::query(
        'SELECT i.id AS id, i.label AS label, i.id_tree AS id_tree, i.perso AS perso,
            i.restricted_to AS restricted, i.login AS login, i.fa_icon AS fa_icon,
            ' . $metricColumn . ',
            c.folder AS folder_path, nt.title AS folder_title
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . $sourceJoin . '
        LEFT JOIN ' . prefixTable('cache') . ' AS c ON (c.id = i.id)
        LEFT JOIN ' . prefixTable('nested_tree') . ' AS nt ON (nt.id = i.id_tree)
        WHERE src.user_id = %i AND i.inactif = %i AND ' . $accessClause . '
        ORDER BY ' . $orderBy . '
        LIMIT %i',
        $userId,
        0,
        $maxItems
    );

    $arr_html = array();
    foreach ($rows as $record) {
        // The cache holds the readable path with personal folder ids already
        // resolved to logins. Fall back to the folder title when the cache row
        // has not been built yet.
        $folderPath = trim((string) ($record['folder_path'] ?? ''));
        if ($folderPath === '') {
            $folderTitle = (string) ($record['folder_title'] ?? '');
            $folderPath = ($folderTitle === (string) $userId) ? $userLogin : $folderTitle;
        }

        // Every string below leaves as plain text: the client escapes each one at
        // insertion time (tpEscapeHtml), so nothing here may be pre-encoded.
        array_push(
            $arr_html,
            array(
                'id' => (int) $record['id'],
                'label' => quickAccessPlainText($record['label']),
                'tree_id' => (int) $record['id_tree'],
                'perso' => (int) $record['perso'],
                'restricted' => $record['restricted'],
                'login' => quickAccessPlainText($record['login'] ?? ''),
                'folder' => quickAccessPlainText($folderPath),
                'icon' => (string) ($record['fa_icon'] ?? ''),
                'metric' => (int) $record['metric'],
            )
        );
    }

    return json_encode(
        array(
            'error' => '',
            'scope' => $scope,
            'starred_available' => quickAccessStarredIsAvailable($SETTINGS),
            'html_json' => $arr_html,
        ),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    );
}

function sendingStatistics(
    array $SETTINGS
): void
{
    $session = SessionManager::getSession();
    if (
        isSetArrayOfValues([$SETTINGS['send_statistics_items'], $SETTINGS['send_stats_time']]) === true
        && isKeyExistingAndEqual('send_stats', 1, $SETTINGS) === true
        && (int) ($SETTINGS['send_stats_time'] + TP_ONE_DAY_SECONDS) > time()
    ) {
        // get statistics data
        $stats_data = getStatisticsData($SETTINGS);

        // get statistics items to share
        $statsToSend = [];
        $statsToSend['ip'] = $_SERVER['SERVER_ADDR'];
        $statsToSend['timestamp'] = time();
        foreach (array_filter(explode(';', $SETTINGS['send_statistics_items'])) as $data) {
            if ($data === 'stat_languages') {
                $tmp = '';
                foreach ($stats_data[$data] as $key => $value) {
                    $tmp .= $tmp === '' ? $key . '-' . $value : ',' . $key . '-' . $value;
                }
                $statsToSend[$data] = $tmp;
            } elseif ($data === 'stat_country') {
                $tmp = '';
                foreach ($stats_data[$data] as $key => $value) {
                    $tmp .= $tmp === '' ? $key . '-' . $value : ',' . $key . '-' . $value;
                }
                $statsToSend[$data] = $tmp;
            } else {
                $statsToSend[$data] = $stats_data[$data];
            }
        }

        // connect to Teampass Statistics database
        $link2 = new MeekroDB(
            'teampass.pw',
            'teampass_user',
            'ZMlEfRzKzFLZNzie',
            'teampass_followup',
            '3306',
            'utf8'
        );

        $link2->insert(
            'statistics',
            $statsToSend
        );

        // update table misc with current timestamp
        DB::update(
            prefixTable('misc'),
            array(
                'valeur' => time(),
                'updated_at' => time(),
            ),
            'type = %s AND intitule = %s',
            'admin',
            'send_stats_time'
        );

        //permits to test only once by session
        $session->set('system-send_stats_done', 1);
        $SETTINGS['send_stats_time'] = time();
    }
}

function generateBugReport(
    array $data,
    array $SETTINGS
): string
{
    $config_exclude_vars = array_merge(tpSecretSettingNames(), array(
        'bck_script_passkey',
        'browser_extension_key',
        // Carries the administrator address used for the licence trial request.
        'licence_trial_state',
        'email_smtp_server',
        'email_auth_username',
        'email_auth_pwd',
        'email_from',
        'email_microsoft_tenant_id',
        'email_microsoft_client_id',
        'email_microsoft_client_secret',
        'email_microsoft_mailbox',
        'email_google_client_id',
        'email_google_client_secret',
        'email_google_sender',
        'onthefly-restore-key',
        'onthefly-backup-key',
        'ldap_password',
        'ldap_hosts',
        'proxy_ip',
        'ldap_bind_passwd',
        'syslog_host',
        'duo_akey',
        'duo_ikey',
        'duo_skey',
        'duo_host',
        'oauth2_client_id',
        'oauth2_tenant_id',
        'oauth2_client_secret',
        'oauth2_client_token',
        'oauth2_client_endpoint',
        'oauth2_endpoint',
        'oauth2_token',
        'restore_items_master_keys_id',
        'statistics_auth_token',
        'statistics_instance_id'
    ));

    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    // Read config file
    $list_of_options = '';
    $url_found = '';
    $anonym_url = '';
    $sortedSettings = $SETTINGS;
    ksort($sortedSettings);

    foreach ($sortedSettings as $key => $value) {
        // Identify url to anonymize it
        if ($key === 'cpassman_url' && empty($url_found) === true) {
            $url_found = $value;
            if (empty($url_found) === false) {
                $tmp = parse_url($url_found);
                if (is_array($tmp) && isset($tmp['scheme'])) {
                    $anonym_url = $tmp['scheme'] . '://<anonym_url>' . (isset($tmp['path']) === true ? $tmp['path'] : '');
                } else {
                    $anonym_url = '<anonym_url>';
                }
                $value = $anonym_url;
            } else {
                $value = '';
            }
        }

        // Anonymize all urls
        if (empty($anonym_url) === false) {
            $value = str_replace($url_found, $anonym_url, (string) $value);
        }

        // Clear some vars
        if (in_array($key, $config_exclude_vars, true)) {
            $value = '<removed>';
        }

        // Complete line to display
        $list_of_options .= "'$key' => '$value'\n";
    }

    // Get error
    $err = error_get_last();

    // Prepare last PHP error line (avoid undefined indexes)
    $php_last_error = $lang->get('none');
    if (is_array($err) === true) {
        $php_last_error = $err['message'] . ' - ' . $err['file'] . ' (' . $err['line'] . ')';
    }

    // Get 10 latest errors in Teampass
    $teampass_errors = '';
    $rows = DB::query(
        'SELECT label, date AS error_date
        FROM ' . prefixTable('log_system') . "
        WHERE `type` LIKE 'error'
        ORDER BY `date` DESC
        LIMIT 0, 10"
    );
    if (DB::count() > 0) {
        foreach ($rows as $record) {
            $teampass_errors .= ' * ' . date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], (int) $record['error_date']) . ' - ' . $record['label'] . "\n";
        }
    }

    if (defined('DB_PASSWD_CLEAR') === false) {
        define('DB_PASSWD_CLEAR', defuseReturnDecrypted(DB_PASSWD));
    }
    $link = mysqli_connect(DB_HOST, DB_USER, DB_PASSWD_CLEAR, DB_NAME, (int) DB_PORT, null);
    $dbVersion = ($link === false) ? $lang->get('undefined') : mysqli_get_server_info($link);
    if ($link !== false) {
        mysqli_close($link);
    }

    // Now prepare text
    $txt = '## Page on which it happened
' . $data['current_page'] . '

## Steps to reproduce

1.
2.
3.

## Expected behaviour

Tell us what should happen

## Actual behaviour

Tell us what happens instead

## Server configuration

| | |
|---|---|
| **Operating system** | ' . php_uname() . ' |
| **Web server** | ' . ($_SERVER['SERVER_SOFTWARE'] ?? 'unknown') . ' |
| **Database** | ' . $dbVersion . ' |
| **PHP version** | ' . PHP_VERSION . ' |
| **TeamPass version** | ' . TP_VERSION . '.' . TP_VERSION_MINOR . ' |
| **Install type** | Fresh install / Updated from x.x.x |
| **Deployment** | Standard / Docker / other |

## TeamPass configuration variables

<details>
<summary>Configuration variables (click to expand)</summary>

```
' . $list_of_options . '
```

</details>

## Important informations

| | |
|---|---|
| **Updated from an older Teampass or fresh install** | Fresh install / Updated from what release |
| **Using Docker** | Yes / No |

## Client configuration

| | |
|---|---|
| **Browser** | ' . $data['browser_name'] . ' - ' . $data['browser_version'] . ' |
| **Operating system** | ' . $data['os'] . ' - ' . $data['os_archi'] . 'bits |

## Logs

### Web server error log

```
' . $php_last_error . '
```

### TeamPass 10 last system errors

```
' . $teampass_errors . '
```

### Browser developer console (F12 > Console + Network)

```
Insert the relevant console/network errors here and especially the answer of the query that failed.
```
';

    return prepareExchangedData(
        array(
            'text' => $txt,
            'html' => $txt,
            'error' => '',
        ),
        'encode'
    );
}

/**
 * Check that the user password is valid
 *
 * @param integer $post_user_id
 * @param string $post_user_password
 * @param string $post_user_otp
 * @param array $SETTINGS
 * @return string
 */
function isUserPasswordCorrect(
    int $post_user_id,
    string $post_user_password,
    string $post_user_otp,
    array $SETTINGS
): string
{
    $session = SessionManager::getSession();
    // Load user's language
    $lang = new Language($session->get('user-language') ?? 'english');
    
    if (isUserIdValid($post_user_id) === true) {
        // Check if user exists
        $userInfo = DB::queryFirstRow(
            'SELECT u.public_key, pk.private_key, u.pw, u.auth_type
            FROM ' . prefixTable('users') . ' AS u
            LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
            WHERE u.id = %i',
            $post_user_id
        );
        if (DB::count() > 0 && empty($userInfo['private_key']) === false) {
            // Get itemKey from current user
            // Get one item
            $currentUserKey = DB::queryFirstRow(
                'SELECT object_id, share_key, increment_id
                FROM ' . prefixTable('sharekeys_items') . ' AS si
                INNER JOIN ' . prefixTable('items') . ' AS i ON  (i.id = si.object_id)
                INNER JOIN ' . prefixTable('nested_tree') . ' AS nt ON  (i.id_tree = nt.id)
                WHERE user_id = %i AND nt.personal_folder = %i',
                $post_user_id,
                0
            );
            
            if (DB::count() === 0) {
                // This user has no items
                // let's consider no items in DB
                return prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => '',
                        'debug' => '',
                    ),
                    'encode'
                );
            }
            
            if ($currentUserKey !== null) {
                // Decrypt itemkey with user key
                // use old password to decrypt private_key
                $possibleKeys = [
                    $post_user_password,
                    $post_user_otp,
                ];

                $privateKeyDecrypted = null;

                foreach ($possibleKeys as $key) {
                    $result = decryptPrivateKey($key, $userInfo['private_key']);
                    
                    // If decryption is ok
                    if ($result !== '') {
                        $privateKeyDecrypted = $result;
                        break;
                    }
                }

                if ($privateKeyDecrypted === null) {
                    // No key is ok
                    return prepareExchangedData(
                        array(
                            'error' => true,
                            'message' => $lang->get('password_is_not_correct'),
                        ),
                        'encode'
                    );
                }

                $session->set('user-private_key', $privateKeyDecrypted);
                $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $privateKeyDecrypted);

                if (empty(base64_decode($itemKey)) === false) {
                    // GOOD password
                    return prepareExchangedData(
                        array(
                            'error' => false,
                            'message' => '',
                            'debug' => '',
                        ),
                        'encode'
                    );
                }
            }

            // use the password check
            $passwordManager = new PasswordManager();
            if ($passwordManager->verifyPassword($userInfo['pw'], $post_user_password) === true) {
                // GOOD password
                return prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => '',
                        'debug' => '',
                    ),
                    'encode'
                );
            }
        }
    }

    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('password_is_not_correct'),
        ),
        'encode'
    );
}

function changePrivateKeyEncryptionPassword(
    int $post_user_id,
    string $post_current_code,
    string $post_new_code,
    string $post_action_type,
    array $SETTINGS
): string
{
    $session = SessionManager::getSession();
    // Load user's language
    $lang = new Language($session->get('user-language') ?? 'english');
    //error_log($post_current_code." -- ".$post_new_code);
    if (empty($post_new_code) === true) {
        // no user password
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_bad_credentials'),
                'debug' => '',
            ),
            'encode'
        );
    }

    if (isUserIdValid($post_user_id) === true) {
        // Get user info
        $userData = DB::queryFirstRow(
            'SELECT pk.private_key
            FROM ' . prefixTable('users') . ' AS u
            LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
            WHERE u.id = %i',
            $post_user_id
        );
        if (DB::count() > 0 && empty($userData['private_key']) === false) {
            // Here the user has his private key encrypted with an OTC.
            // We need to encrypt it with his real password
            $privateKey = decryptPrivateKey($post_current_code, $userData['private_key']);
            if (strlen($privateKey) === 0) {
                $privateKey = decryptPrivateKey($post_new_code, $userData['private_key']);
                if (strlen($privateKey) === 0) {
                    // IT's ok
                    return prepareExchangedData(
                        array(
                            'error' => false,
                            'message' => '',
                        ),
                        'encode'
                    );
                }
            }

            // Encrypt only once the key is known: the v2 encryption of an empty key passes the length check below
            $hashedPrivateKey = encryptPrivateKey($post_new_code, $privateKey);

            // Should fail here to avoid break user private key.
            if (strlen($hashedPrivateKey) < 30) {
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log("Error reencrypt user private key. User ID: {$post_user_id}, Given OTP: '{$post_current_code}'");
                }
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_otp_secret'),
                        'debug' => '',
                    ),
                    'encode'
                );
            }

            // Update user account
            DB::update(
                prefixTable('users'),
                array(
                    'private_key' => $hashedPrivateKey,
                    'special' => 'none',
                    'otp_provided' => 1,
                ),
                'id = %i',
                $post_user_id
            );

            // Update the table user_private_key
            insertPrivateKeyWithCurrentFlag($post_user_id, $hashedPrivateKey);

            $session->set('user-private_key', $privateKey);
        }

        // Return
        return prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
            ),
            'encode'
        );
    }
    
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
            'debug' => '',
        ),
        'encode'
    );
}

function initializeUserPassword(
    int $post_user_id,
    string $post_special,
    string $post_user_password,
    bool $post_self_change,
    array $SETTINGS
): string
{
    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    
    if (isUserIdValid($post_user_id) === true) {
        // Get user info
        $userData = DB::queryFirstRow(
            'SELECT email, auth_type, login
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $post_user_id
        );
        if (DB::count() > 0 && empty($userData['email']) === false) {
            // If user pwd is empty then generate a new one and send it to user
            if (empty($post_user_password) === true) {
                // Generate new password
                $post_user_password = generateQuickPassword();
            }

            // If LDAP enabled, then
            // check that this password is correct
            $continue = true;
            if ($userData['auth_type'] === 'ldap' && (int) $SETTINGS['ldap_mode'] === 1) {
                $continue = ldapCheckUserPassword(
                    $userData['login'],
                    $post_user_password,
                    $SETTINGS
                );
            }

            if ($continue === true) {
                // Only change if email is successfull
                $passwordManager = new PasswordManager();
                // Generate new keys
                $userKeys = generateUserKeys($post_user_password, $SETTINGS);

                // Update user account
                $updateData = array(
                    'special' => $post_special,
                    'pw' => $passwordManager->hashPassword($post_user_password),
                    'public_key' => $userKeys['public_key'],
                    'private_key' => $userKeys['private_key'],
                    'last_pw_change' => time(),
                );

                // Include transparent recovery data if available
                if (isset($userKeys['user_seed'])) {
                    $updateData['user_derivation_seed'] = $userKeys['user_seed'];
                    $updateData['private_key_backup'] = $userKeys['private_key_backup'];
                    $updateData['key_integrity_hash'] = $userKeys['key_integrity_hash'];
                }

                DB::update(
                    prefixTable('users'),
                    $updateData,
                    'id = %i',
                    $post_user_id
                );

                // Store private key in dedicated table
                insertPrivateKeyWithCurrentFlag($post_user_id, $userKeys['private_key']);
                // New key pair: passkey copies of the old private key are obsolete
                invalidateUserPasskeyWraps((int) $post_user_id);

                // Return
                return prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => '',
                        'user_pwd' => $post_user_password,
                        'user_email' => $userData['email'],
                    ),
                    'encode'
                );
            }
            // Return error
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('no_email_set'),
                    'debug' => '',
                    'self_change' => $post_self_change,
                ),
                'encode'
            );
        }

        // Error
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('no_email_set'),
                'debug' => '',
            ),
            'encode'
        );
    }
    
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
            'debug' => '',
        ),
        'encode'
    );
}

function generateOneTimeCode(
    int $userId
): string
{
    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    if (isUserIdValid($userId) === true) {
        // Get user info
        $userData = DB::queryFirstRow(
            'SELECT email, auth_type, login
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $userId
        );
        if (DB::count() > 0 && empty($userData['email']) === false) {
            // Generate pwd
            $password = generateQuickPassword();

            // Generate new keys
            $userKeys = generateUserKeys($password, null);

            // Update users table first (must happen BEFORE insertPrivateKeyWithCurrentFlag to avoid desync)
            $updateData = array(
                'public_key' => $userKeys['public_key'],
                'private_key' => $userKeys['private_key'],
                'last_pw_change' => time(),
            );

            // Include transparent recovery data if available
            if (isset($userKeys['user_seed'])) {
                $updateData['user_derivation_seed'] = $userKeys['user_seed'];
                $updateData['private_key_backup'] = $userKeys['private_key_backup'];
                $updateData['key_integrity_hash'] = $userKeys['key_integrity_hash'];
            }

            DB::update(
                prefixTable('users'),
                $updateData,
                'id = %i',
                $userId
            );

            // Store private key in dedicated table (after users table update to prevent desync)
            insertPrivateKeyWithCurrentFlag(
                $userId,
                $userKeys['private_key'],
            );
            // New key pair: passkey copies of the old private key are obsolete
            invalidateUserPasskeyWraps($userId);

            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                    'code' => $password,
                ),
                'encode'
            );
        }
        
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('no_email_set'),
            ),
            'encode'
        );
    }
        
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
        ),
        'encode'
    );
}

function startReEncryptingUserSharekeys(
    int $post_user_id,
    bool $post_self_change,
    array $SETTINGS
): string
{
    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    
    if (isUserIdValid($post_user_id) === true) {
        // Check if user exists
        DB::queryFirstRow(
            'SELECT *
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $post_user_id
        );
        if (DB::count() > 0) {
            // CLear old sharekeys
            if ($post_self_change === false) {
                deleteUserObjetsKeys($post_user_id, $SETTINGS);
            }

            // Continu with next step
            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                    'step' => 'step1',
                    'userId' => $post_user_id,
                    'start' => 0,
                    'self_change' => $post_self_change,
                ),
                'encode'
            );
        }
        // Nothing to do
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_no_user'),
            ),
            'encode'
        );
    }

    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
        ),
        'encode'
    );
}

/**
 * Permits to encrypt user's keys
 *
 * @param integer $post_user_id
 * @param boolean $post_self_change
 * @param string $post_action
 * @param integer $post_start
 * @param integer $post_length
 * @param array $SETTINGS
 * @return string
 */
function continueReEncryptingUserSharekeys(
    int     $post_user_id,
    bool    $post_self_change,
    string  $post_action,
    int     $post_start,
    int     $post_length,
    array   $SETTINGS
): string
{
    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    
    if (isUserIdValid($post_user_id) === true) {
        // Check if user exists
        $userInfo = DB::queryFirstRow(
            'SELECT public_key
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $post_user_id
        );
        if (isset($userInfo['public_key']) === true) {
            $return = [];

            // WHAT STEP TO PERFORM?
            if ($post_action === 'step0') {
                // CLear old sharekeys
                if ($post_self_change === false) {
                    deleteUserObjetsKeys($post_user_id, $SETTINGS);
                }

                $return['post_action'] = 'step10';
            }
            
            // STEP 1 - ITEMS
            elseif ($post_action === 'step10') {
                $return = continueReEncryptingUserSharekeysStep10(
                    $post_user_id,
                    $post_self_change,
                    $post_action,
                    $post_start,
                    $post_length,
                    $userInfo['public_key'],
                    $SETTINGS
                );
            }

            // STEP 2 - LOGS
            elseif ($post_action === 'step20') {
                $return = continueReEncryptingUserSharekeysStep20(
                    $post_user_id,
                    $post_self_change,
                    $post_action,
                    $post_start,
                    $post_length,
                    $userInfo['public_key'],
                    $SETTINGS
                );
            }

            // STEP 3 - FIELDS
            elseif ($post_action === 'step30') {
                $return = continueReEncryptingUserSharekeysStep30(
                    $post_user_id,
                    $post_self_change,
                    $post_action,
                    $post_start,
                    $post_length,
                    $userInfo['public_key'],
                    $SETTINGS
                );
            }
            
            // STEP 4 - SUGGESTIONS
            elseif ($post_action === 'step40') {
                $return = continueReEncryptingUserSharekeysStep40(
                    $post_user_id,
                    $post_self_change,
                    $post_action,
                    $post_start,
                    $post_length,
                    $userInfo['public_key'],
                    $SETTINGS
                );
            }
            
            // STEP 5 - FILES
            elseif ($post_action === 'step50') {
                $return = continueReEncryptingUserSharekeysStep50(
                    $post_user_id,
                    $post_self_change,
                    $post_action,
                    $post_start,
                    $post_length,
                    $userInfo['public_key'],
                    $SETTINGS
                );
            }
            
            // STEP 6 - PERSONAL ITEMS
            elseif ($post_action === 'step60') {
                $return = continueReEncryptingUserSharekeysStep60(
                    $post_user_id,
                    $post_self_change,
                    $post_action,
                    $post_start,
                    $post_length,
                    $userInfo['public_key'],
                    $SETTINGS
                );
            }
            
            // Continu with next step
            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                    'step' => isset($return['post_action']) === true ? $return['post_action'] : '',
                    'start' => isset($return['next_start']) === true ? $return['next_start'] : 0,
                    'userId' => $post_user_id,
                    'self_change' => $post_self_change,
                ),
                'encode'
            );
        }
        
        // Nothing to do
        return prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
                'step' => 'finished',
                'start' => 0,
                'userId' => $post_user_id,
                'self_change' => $post_self_change,
            ),
            'encode'
        );
    }
    
    // Nothing to do
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
            'extra' => $post_user_id,
        ),
        'encode'
    );
}

function continueReEncryptingUserSharekeysStep10(
    int $post_user_id,
    bool $post_self_change,
    string $post_action,
    int $post_start,
    int $post_length,
    string $user_public_key,
    array $SETTINGS
): array 
{
    $session = SessionManager::getSession();
    // Loop on items
    $rows = DB::query(
        'SELECT id, pw
        FROM ' . prefixTable('items') . '
        WHERE perso = 0
        LIMIT ' . $post_start . ', ' . $post_length
    );
    foreach ($rows as $record) {
        // Get itemKey from current user
        $currentUserKey = DB::queryFirstRow(
            'SELECT share_key, increment_id
            FROM ' . prefixTable('sharekeys_items') . '
            WHERE object_id = %i AND user_id = %i',
            $record['id'],
            $session->get('user-id')
        );

        // do we have any input? (#3481)
        if ($currentUserKey === null || count($currentUserKey) === 0) {
            continue;
        }

        // Decrypt itemkey with admin key
        $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $session->get('user-private_key'));
        
        // Encrypt Item key
        $share_key_for_item = encryptUserObjectKey($itemKey, $user_public_key);
        
        // Save the key in DB
        if ($post_self_change === false) {
            insertOrUpdateSharekey(
                prefixTable('sharekeys_items'),
                (int) $record['id'],
                (int) $post_user_id,
                $share_key_for_item
            );
        } else {
            // Get itemIncrement from selected user
            if ((int) $post_user_id !== (int) $session->get('user-id')) {
                $currentUserKey = DB::queryFirstRow(
                    'SELECT increment_id
                    FROM ' . prefixTable('sharekeys_items') . '
                    WHERE object_id = %i AND user_id = %i',
                    $record['id'],
                    $post_user_id
                );

                if (DB::count() > 0) {
                    // NOw update
                    DB::update(
                        prefixTable('sharekeys_items'),
                        array(
                            'share_key' => $share_key_for_item,
                        ),
                        'increment_id = %i',
                        $currentUserKey['increment_id']
                    );
                } else {
                    insertOrUpdateSharekey(
                        prefixTable('sharekeys_items'),
                        (int) $record['id'],
                        (int) $post_user_id,
                        $share_key_for_item
                    );
                }
            }
        }
    }

    // SHould we change step?
    DB::query(
        'SELECT *
        FROM ' . prefixTable('items') . '
        WHERE perso = 0'
    );

    $next_start = (int) $post_start + (int) $post_length;
    return [
        'next_start' => $next_start > DB::count() ? 0 : $next_start,
        'post_action' => $next_start > DB::count() ? 'step20' : 'step10',
    ];
}

function continueReEncryptingUserSharekeysStep20(
    int $post_user_id,
    bool $post_self_change,
    string $post_action,
    int $post_start,
    int $post_length,
    string $user_public_key,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    // Loop on logs
    $rows = DB::query(
        'SELECT increment_id
        FROM ' . prefixTable('log_items') . '
        WHERE raison LIKE "at_pw :%" AND encryption_type = "teampass_aes"
        LIMIT ' . $post_start . ', ' . $post_length
    );
    foreach ($rows as $record) {
        // Get itemKey from current user
        $currentUserKey = DB::queryFirstRow(
            'SELECT share_key
            FROM ' . prefixTable('sharekeys_logs') . '
            WHERE object_id = %i AND user_id = %i',
            $record['increment_id'],
            $session->get('user-id')
        );

        // do we have any input? (#3481)
        if ($currentUserKey === null || count($currentUserKey) === 0) {
            continue;
        }

        // Decrypt itemkey with admin key
        $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $session->get('user-private_key'));

        // Encrypt Item key
        $share_key_for_item = encryptUserObjectKey($itemKey, $user_public_key);

        // Save the key in DB
        if ($post_self_change === false) {
            insertOrUpdateSharekey(
                prefixTable('sharekeys_logs'),
                (int) $record['increment_id'],
                (int) $post_user_id,
                $share_key_for_item
            );
        } else {
            // Get itemIncrement from selected user
            if ((int) $post_user_id !== (int) $session->get('user-id')) {
                $currentUserKey = DB::queryFirstRow(
                    'SELECT increment_id
                    FROM ' . prefixTable('sharekeys_items') . '
                    WHERE object_id = %i AND user_id = %i',
                    $record['id'],
                    $post_user_id
                );
            }

            // NOw update
            DB::update(
                prefixTable('sharekeys_logs'),
                array(
                    'share_key' => $share_key_for_item,
                ),
                'increment_id = %i',
                $currentUserKey['increment_id']
            );
        }
    }

    // SHould we change step?
    DB::query(
        'SELECT increment_id
        FROM ' . prefixTable('log_items') . '
        WHERE raison LIKE "at_pw :%" AND encryption_type = "teampass_aes"'
    );

    $next_start = (int) $post_start + (int) $post_length;
    return [
        'next_start' => $next_start > DB::count() ? 0 : $next_start,
        'post_action' => $next_start > DB::count() ? 'step30' : 'step20',
    ];
}

function continueReEncryptingUserSharekeysStep30(
    int $post_user_id,
    bool $post_self_change,
    string $post_action,
    int $post_start,
    int $post_length,
    string $user_public_key,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    // Loop on fields
    $rows = DB::query(
        'SELECT id
        FROM ' . prefixTable('categories_items') . '
        WHERE encryption_type = "teampass_aes"
        LIMIT ' . $post_start . ', ' . $post_length
    );
    foreach ($rows as $record) {
        // Get itemKey from current user
        $currentUserKey = DB::queryFirstRow(
            'SELECT share_key
            FROM ' . prefixTable('sharekeys_fields') . '
            WHERE object_id = %i AND user_id = %i',
            $record['id'],
            $session->get('user-id')
        );

        // do we have any input? (#3481)
        if ($currentUserKey === null || count($currentUserKey) === 0) {
            continue;
        }

        // Decrypt itemkey with admin key
        $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $session->get('user-private_key'));

        // Encrypt Item key
        $share_key_for_item = encryptUserObjectKey($itemKey, $user_public_key);

        // Save the key in DB
        if ($post_self_change === false) {
            insertOrUpdateSharekey(
                prefixTable('sharekeys_fields'),
                (int) $record['id'],
                (int) $post_user_id,
                $share_key_for_item
            );
        } else {
            // Get itemIncrement from selected user
            if ((int) $post_user_id !== (int) $session->get('user-id')) {
                $currentUserKey = DB::queryFirstRow(
                    'SELECT increment_id
                    FROM ' . prefixTable('sharekeys_items') . '
                    WHERE object_id = %i AND user_id = %i',
                    $record['id'],
                    $post_user_id
                );
            }

            // NOw update
            DB::update(
                prefixTable('sharekeys_fields'),
                array(
                    'share_key' => $share_key_for_item,
                ),
                'increment_id = %i',
                $currentUserKey['increment_id']
            );
        }
    }

    // SHould we change step?
    DB::query(
        'SELECT *
        FROM ' . prefixTable('categories_items') . '
        WHERE encryption_type = "teampass_aes"'
    );

    $next_start = (int) $post_start + (int) $post_length;
    return [
        'next_start' => $next_start > DB::count() ? 0 : $next_start,
        'post_action' => $next_start > DB::count() ? 'step40' : 'step30',
    ];
}

function continueReEncryptingUserSharekeysStep40(
    int $post_user_id,
    bool $post_self_change,
    string $post_action,
    int $post_start,
    int $post_length,
    string $user_public_key,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    // Loop on suggestions
    $rows = DB::query(
        'SELECT id
        FROM ' . prefixTable('suggestion') . '
        LIMIT ' . $post_start . ', ' . $post_length
    );
    foreach ($rows as $record) {
        // Get itemKey from current user
        $currentUserKey = DB::queryFirstRow(
            'SELECT share_key
            FROM ' . prefixTable('sharekeys_suggestions') . '
            WHERE object_id = %i AND user_id = %i',
            $record['id'],
            $session->get('user-id')
        );

        // do we have any input? (#3481)
        if ($currentUserKey === null || count($currentUserKey) === 0) {
            continue;
        }

        // Decrypt itemkey with admin key
        $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $session->get('user-private_key'));

        // Encrypt Item key
        $share_key_for_item = encryptUserObjectKey($itemKey, $user_public_key);

        // Save the key in DB
        if ($post_self_change === false) {
            insertOrUpdateSharekey(
                prefixTable('sharekeys_suggestions'),
                (int) $record['id'],
                (int) $post_user_id,
                $share_key_for_item
            );
        } else {
            // Get itemIncrement from selected user
            if ((int) $post_user_id !== (int) $session->get('user-id')) {
                $currentUserKey = DB::queryFirstRow(
                    'SELECT increment_id
                    FROM ' . prefixTable('sharekeys_items') . '
                    WHERE object_id = %i AND user_id = %i',
                    $record['id'],
                    $post_user_id
                );
            }

            // NOw update
            DB::update(
                prefixTable('sharekeys_suggestions'),
                array(
                    'share_key' => $share_key_for_item,
                ),
                'increment_id = %i',
                $currentUserKey['increment_id']
            );
        }
    }

    // SHould we change step?
    DB::query(
        'SELECT *
        FROM ' . prefixTable('suggestion')
    );

    $next_start = (int) $post_start + (int) $post_length;
    return [
        'next_start' => $next_start > DB::count() ? 0 : $next_start,
        'post_action' => $next_start > DB::count() ? 'step50' : 'step40',
    ];
}

function continueReEncryptingUserSharekeysStep50(
    int $post_user_id,
    bool $post_self_change,
    string $post_action,
    int $post_start,
    int $post_length,
    string $user_public_key,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    // Loop on files
    $rows = DB::query(
        'SELECT id
        FROM ' . prefixTable('files') . '
        WHERE status = "' . TP_ENCRYPTION_NAME . '"
        LIMIT ' . $post_start . ', ' . $post_length
    ); //aes_encryption
    foreach ($rows as $record) {
        // Get itemKey from current user
        $currentUserKey = DB::queryFirstRow(
            'SELECT share_key
            FROM ' . prefixTable('sharekeys_files') . '
            WHERE object_id = %i AND user_id = %i',
            $record['id'],
            $session->get('user-id')
        );

        // do we have any input? (#3481)
        if ($currentUserKey === null || count($currentUserKey) === 0) {
            continue;
        }

        // Decrypt itemkey with admin key
        $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $session->get('user-private_key'));

        // Encrypt Item key
        $share_key_for_item = encryptUserObjectKey($itemKey, $user_public_key);

        // Save the key in DB
        if ($post_self_change === false) {
            insertOrUpdateSharekey(
                prefixTable('sharekeys_files'),
                (int) $record['id'],
                (int) $post_user_id,
                $share_key_for_item
            );
        } else {
            // Get itemIncrement from selected user
            if ((int) $post_user_id !== (int) $session->get('user-id')) {
                $currentUserKey = DB::queryFirstRow(
                    'SELECT increment_id
                    FROM ' . prefixTable('sharekeys_items') . '
                    WHERE object_id = %i AND user_id = %i',
                    $record['id'],
                    $post_user_id
                );
            }

            // NOw update
            DB::update(
                prefixTable('sharekeys_files'),
                array(
                    'share_key' => $share_key_for_item,
                ),
                'increment_id = %i',
                $currentUserKey['increment_id']
            );
        }
    }

    // SHould we change step?
    DB::query(
        'SELECT *
        FROM ' . prefixTable('files') . '
        WHERE status = "' . TP_ENCRYPTION_NAME . '"'
    );

    $next_start = (int) $post_start + (int) $post_length;
    return [
        'next_start' => $next_start > DB::count() ? 0 : $next_start,
        'post_action' => $next_start > DB::count() ? 'step60' : 'step50',
    ];
}

function continueReEncryptingUserSharekeysStep60(
    int $post_user_id,
    bool $post_self_change,
    string $post_action,
    int $post_start,
    int $post_length,
    string $user_public_key,
    array $SETTINGS
): array
{
    $session = SessionManager::getSession();
    // IF USER IS NOT THE SAME
    if ((int) $post_user_id === (int) $session->get('user-id')) {
        return [
            'next_start' => 0,
            'post_action' => 'finished',
        ];
    }
    
    // Loop on persoanl items
    if (count($session->get('user-personal_folders')) > 0) {
        $rows = DB::query(
            'SELECT id, pw
            FROM ' . prefixTable('items') . '
            WHERE perso = 1 AND id_tree IN %ls AND encryption_type = %s
            LIMIT ' . $post_start . ', ' . $post_length,
            $session->get('user-personal_folders'),
            "defuse"
        );
        foreach ($rows as $record) {
            // Get itemKey from current user
            $currentUserKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_items') . '
                WHERE object_id = %i AND user_id = %i',
                $record['id'],
                $session->get('user-id')
            );

            // Decrypt itemkey with admin key
            $itemKey = decryptUserObjectKey($currentUserKey['share_key'], $session->get('user-private_key'));

            // Encrypt Item key
            $share_key_for_item = encryptUserObjectKey($itemKey, $user_public_key);

            // Save the key in DB
            if ($post_self_change === false) {
                insertOrUpdateSharekey(
                    prefixTable('sharekeys_items'),
                    (int) $record['id'],
                    (int) $post_user_id,
                    $share_key_for_item
                );
            } else {
                // Get itemIncrement from selected user
                if ((int) $post_user_id !== (int) $session->get('user-id')) {
                    $currentUserKey = DB::queryFirstRow(
                        'SELECT increment_id
                        FROM ' . prefixTable('sharekeys_items') . '
                        WHERE object_id = %i AND user_id = %i',
                        $record['id'],
                        $post_user_id
                    );
                }

                // NOw update
                DB::update(
                    prefixTable('sharekeys_items'),
                    array(
                        'share_key' => $share_key_for_item,
                    ),
                    'increment_id = %i',
                    $currentUserKey['increment_id']
                );
            }
        }
    }

    // SHould we change step?
    DB::query(
        'SELECT *
        FROM ' . prefixTable('items') . '
        WHERE perso = 0'
    );

    $next_start = (int) $post_start + (int) $post_length;
    return [
        'next_start' => $next_start > DB::count() ? 0 : $next_start,
        'post_action' => $next_start > DB::count() ? 'finished' : 'step60',
    ];
}

/**
 * Re-encrypt one batch of the current user's TeamPass 2.x personal items.
 *
 * Items are read in id order after $post_last_id, so an item that cannot be decrypted is
 * attempted once and never blocks the next batches. Such an item keeps its 2.x ciphertext,
 * and the saltkey is erased only once no personal item is left to re-encrypt.
 *
 * @param int    $post_user_id  User whose personal items are re-encrypted
 * @param int    $post_start    Number of items already read, for the progress display
 * @param int    $post_length   Maximum number of items per batch
 * @param int    $post_last_id  Highest item id read by the previous batch, 0 for the first one
 * @param string $post_user_psk Personal saltkey, as typed by the user
 * @param array  $SETTINGS      TeamPass settings
 *
 * @return string|array
 */
function migrateTo3_DoUserPersonalItemsEncryption(
    int $post_user_id,
    int $post_start,
    int $post_length,
    int $post_last_id,
    string $post_user_psk,
    array $SETTINGS
) {
    $next_step = 'psk';
    
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    
    if (isUserIdValid($post_user_id) === true) {
        // Check if user exists
        $userInfo = DB::queryFirstRow(
            'SELECT public_key, encrypted_psk
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $post_user_id
        );
        if (DB::count() > 0) {
            // check if psk is correct.
            if (empty($userInfo['encrypted_psk']) === false) {
                // TeamPass 2.x protected the key with an encoded form of the saltkey
                $user_key_encoded = 'Error - The saltkey is not the correct one.';
                $validatedPsk = '';
                foreach (legacyPersonalSaltkeyCandidates($post_user_psk) as $pskCandidate) {
                    $user_key_encoded = defuse_validate_personal_key($pskCandidate, $userInfo['encrypted_psk']);
                    if (strpos($user_key_encoded, 'Error ') === false) {
                        $validatedPsk = $pskCandidate;
                        break;
                    }
                }

                if (strpos($user_key_encoded, "Error ") !== false) {
                    return prepareExchangedData(
                        array(
                            'error' => true,
                            'message' => $lang->get('bad_psk'),
                        ),
                        'encode'
                    );
                }

                // Loop on personal items not re-encrypted yet, after those read by the previous batch
                $post_length = max(1, $post_length);
                $rows = DB::query(
                    'SELECT id, pw
                    FROM ' . prefixTable('items') . '
                    WHERE perso = 1 AND id_tree IN %ls AND encryption_type != %s AND id > %i
                    ORDER BY id ASC
                    LIMIT %i',
                    $session->get('user-personal_folders'),
                    'teampass_aes',
                    $post_last_id,
                    $post_length
                );
                foreach ($rows as $record) {
                    $post_last_id = (int) $record['id'];

                    // Decrypt with Defuse. An item that does not decrypt keeps its ciphertext:
                    // re-encrypting the empty result would destroy its password.
                    $passwd = ['string' => '', 'error' => false];
                    if ((string) $record['pw'] !== '') {
                        $passwd = cryption(
                            (string) $record['pw'],
                            $user_key_encoded,
                            'decrypt',
                            $SETTINGS
                        );
                    }
                    if ($passwd['error'] !== false) {
                        error_log('TEAMPASS Error - personal item ' . $record['id'] . ' does not decrypt with the saltkey of user ' . $post_user_id . ': ' . $passwd['error']);
                        continue;
                    }

                    // Encrypt with Object Key
                    $cryptedStuff = doDataEncryption(html_entity_decode($passwd['string']));

                    // Store the new password with its sharekeys (owner + TP_USER, like any
                    // personal item) at once, or leave the item untouched
                    try {
                        DB::startTransaction();
                        DB::update(
                            prefixTable('items'),
                            array(
                                'pw' => $cryptedStuff['encrypted'],
                                'pw_iv' => $cryptedStuff['meta'],
                                'encryption_type' => 'teampass_aes',
                            ),
                            'id = %i',
                            $record['id']
                        );
                        // A leftover key holds another object key: it can only mislead the check below
                        DB::delete(prefixTable('sharekeys_items'), 'object_id = %i', $record['id']);
                        storeUsersShareKey(
                            'sharekeys_items',
                            1,
                            (int) $record['id'],
                            $cryptedStuff['objectKey'],
                            true,
                            true,
                            [],
                            -1,
                            $post_user_id
                        );
                        // storeUsersShareKey() logs and skips a failed recipient
                        $ownerSharekeys = (int) DB::queryFirstField(
                            'SELECT COUNT(*)
                            FROM ' . prefixTable('sharekeys_items') . '
                            WHERE object_id = %i AND user_id = %i',
                            $record['id'],
                            $post_user_id
                        );
                        if ($ownerSharekeys === 0) {
                            throw new RuntimeException('no sharekey could be created for the owner');
                        }
                        DB::commit();
                    } catch (Throwable $e) {
                        DB::rollback();
                        error_log('TEAMPASS Error - personal item ' . $record['id'] . ' could not be re-encrypted: ' . $e->getMessage());
                        continue;
                    }

                    // Does this item has Files?
                    // Loop on files
                    $fileRows = DB::query(
                        'SELECT id, file
                        FROM ' . prefixTable('files') . '
                        WHERE status != %s
                        AND id_item = %i',
                        TP_ENCRYPTION_NAME,
                        $record['id']
                    );
                    //aes_encryption
                    foreach ($fileRows as $record2) {
                        // Now decrypt the file
                        prepareFileWithDefuse(
                            'decrypt',
                            $SETTINGS['path_to_upload_folder'] . '/' . $record2['file'],
                            $SETTINGS['path_to_upload_folder'] . '/' . $record2['file'] . '.delete',
                            $validatedPsk
                        );

                        // Encrypt the file
                        $encryptedFile = encryptFile($record2['file'] . '.delete', $SETTINGS['path_to_upload_folder']);

                        DB::update(
                            prefixTable('files'),
                            array(
                                'file' => $encryptedFile['fileHash'],
                                'status' => TP_ENCRYPTION_NAME,
                            ),
                            'id = %i',
                            $record2['id']
                        );

                        // Save key, for the owner and TP_USER like any personal object
                        storeUsersShareKey(
                            'sharekeys_files',
                            1,
                            (int) $record2['id'],
                            $encryptedFile['objectKey'],
                            true,
                            true,
                            [],
                            -1,
                            $post_user_id
                        );

                        // Unlink original file
                        unlink($SETTINGS['path_to_upload_folder'] . '/' . $record2['file']);
                    }
                }

                // SHould we change step? Items that did not decrypt are still counted
                $remainingItems = (int) DB::queryFirstField(
                    'SELECT COUNT(*)
                    FROM ' . prefixTable('items') . '
                    WHERE perso = 1 AND id_tree IN %ls AND encryption_type != %s',
                    $session->get('user-personal_folders'),
                    'teampass_aes'
                );
                $outcome = personalItemsReencryptionOutcome(count($rows), $post_length, $remainingItems);
                $message = '';
                if ($outcome['clear_saltkey'] === true) {
                    // Now update user
                    DB::update(
                        prefixTable('users'),
                        array(
                            'special' => 'none',
                            'upgrade_needed' => 0,
                            'encrypted_psk' => '',
                        ),
                        'id = %i',
                        $post_user_id
                    );
                } elseif ($outcome['finished'] === true) {
                    $message = str_replace('#nb#', (string) $remainingItems, $lang->get('personal_items_not_reencrypted'));
                }
                if ($outcome['finished'] === true) {
                    $next_step = 'finished';
                }

                // Continu with next step
                return prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => $message,
                        'step' => $next_step,
                        'start' => $post_start + count($rows),
                        'lastId' => $post_last_id,
                        'userId' => $post_user_id
                    ),
                    'encode'
                );
            }
        }
        
        // Nothing to do
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_no_user'),
            ),
            'encode'
        );
    }
    
    // Nothing to do
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
        ),
        'encode'
    );
}


function getUserInfo(
    int $post_user_id,
    array $SETTINGS
)
{
    // Load user's language
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    
    if (isUserIdValid($post_user_id) === true) {
        // Get user info
        $userData = DB::queryFirstRow(
            'SELECT special, auth_type, is_ready_for_usage, ongoing_process_id, otp_provided, personal_items_migrated
            FROM ' . prefixTable('users') . '
            WHERE id = %i',
            $post_user_id
        );
        if (DB::count() > 0) {
            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                    'queryResults' => $userData,
                ),
                'encode'
            );
        }
    }
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
        ),
        'encode'
    );
}

/**
 * Change user auth password
 *
 * @param integer $post_user_id
 * @param string $post_current_pwd
 * @param string $post_new_pwd
 * @param array $SETTINGS
 * @return string
 */
function changeUserAuthenticationPassword(
    int $post_user_id,
    string $post_current_pwd,
    string $post_new_pwd,
    array $SETTINGS
)
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    if (isUserIdValid($post_user_id) === true) {
        // Get user info including transparent recovery fields
        $userData = DB::queryFirstRow(
            'SELECT u.auth_type, u.login, u.public_key, u.user_derivation_seed, pk.private_key
            FROM ' . prefixTable('users') . ' AS u
            INNER JOIN ' . prefixTable('user_private_keys') . ' AS pk ON pk.user_id = u.id AND pk.is_current = 1
            WHERE u.id = %i',
            $post_user_id
        );
        if (DB::count() > 0 && empty($userData['private_key']) === false) {
            // Now check if current password is correct
            // For this, just check if it is possible to decrypt the privatekey
            // And compare it to the one in session
            try {
                $privateKey = decryptPrivateKey($post_current_pwd, $userData['private_key']);
            } catch (Exception $e) {
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('bad_password'),
                    ),
                    'encode'
                );
            }

            // decryptPrivateKey() returns '' instead of throwing when the password does not open the key.
            // Without this check an empty session key compares equal and an empty key is saved for the user.
            if ($privateKey === '') {
                return prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('bad_password'),
                    ),
                    'encode'
                );
            }

            if ($session->get('user-private_key') === $privateKey) {
                // Encrypt it with new password
                $hashedPrivateKey = encryptPrivateKey($post_new_pwd, $privateKey);

                // Generate new hash for auth password
                $passwordManager = new PasswordManager();
                $newPw = $passwordManager->hashPassword($post_new_pwd);

                // Prepare update data
                $updateData = array(
                    'private_key' => $hashedPrivateKey,
                    'pw' => $newPw,
                    'special' => 'none',
                    'last_pw_change' => time(),
                );

                // Update transparent recovery backup with new password context
                if (!empty($userData['user_derivation_seed']) && !empty($userData['public_key'])) {
                    // Re-encrypt private key backup
                    $privateKeyBackup = encryptPrivateKeyBackup(
                        base64_decode($privateKey),
                        $userData['user_derivation_seed'],
                        $userData['public_key'],
                        $SETTINGS
                    );

                    // Recalculate integrity hash
                    $serverSecret = getServerSecret();
                    $integrityHash = generateKeyIntegrityHash(
                        $userData['user_derivation_seed'],
                        $userData['public_key'],
                        $serverSecret
                    );

                    $updateData['private_key_backup'] = $privateKeyBackup;
                    $updateData['key_integrity_hash'] = $integrityHash;
                }

                // Update user account (must happen BEFORE insertPrivateKeyWithCurrentFlag to avoid desync)
                DB::update(
                    prefixTable('users'),
                    $updateData,
                    'id = %i',
                    $post_user_id
                );

                // Store private key in dedicated table (after users table update to prevent desync)
                insertPrivateKeyWithCurrentFlag(
                    $post_user_id,
                    $hashedPrivateKey,
                );

                $session->set('user-private_key', $privateKey);

                // Whoever shares this session (a stolen cookie) must not outlive the change
                tpRenewSessionAfterPasswordChange($post_user_id);

                return prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => $lang->get('done'),
                    ),
                    'encode'
                );
            }

            // ERROR
            return prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('bad_password'),
                ),
                'encode'
            );
        }
    }

    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('error_no_user'),
        ),
        'encode'
    );
}

/**
 * Change user LDAP auth password
 *
 * @param int    $post_user_id      User ID
 * @param string $post_previous_pwd  Previous (old) LDAP password used to decrypt the stored private key
 * @param string $post_current_pwd   Current (new) LDAP password used to re-encrypt the private key
 * @param array  $SETTINGS           Teampass settings (recovery backup key derivation)
 *
 * @return string JSON-encoded response
 */
function changeUserLDAPAuthenticationPassword(
    int $post_user_id,
    string $post_previous_pwd,
    string $post_current_pwd,
    array $SETTINGS
): string {
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    if ((bool) isUserIdValid($post_user_id) === false) {
        return prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_no_user')],
            'encode'
        );
    }

    // Read private key and public key directly from the users table.
    // The private key stored here is still encrypted with the OLD LDAP password,
    // which is exactly what we need to decrypt with $post_previous_pwd. It may also be an
    // empty one saved by 3.1.5: see openPrivateKeyWithPreviousPassword().
    $userData = DB::queryFirstRow(
        'SELECT auth_type, login, private_key, public_key, special
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $post_user_id
    );

    if (DB::count() === 0) {
        return prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_no_user')],
            'encode'
        );
    }

    if ($userData['auth_type'] === 'ldap'
        && $userData['special'] === 'recrypt-private-key'
    ) {
        // Decrypt the private key using the user's previous (old) LDAP password.
        // decryptPrivateKey() validates the RSA PEM structure, so an empty result
        // means the password is wrong.
        $privateKey = openPrivateKeyWithPreviousPassword(
            $post_user_id,
            $post_previous_pwd,
            (string) $userData['private_key'],
            (string) $userData['public_key']
        );
        if (empty($privateKey)) {
            return prepareExchangedData(
                ['error' => true, 'message' => $lang->get('password_is_not_correct')],
                'encode'
            );
        }

        // Re-encrypt the private key with the new (current) LDAP password
        $hashedPrivateKey = encryptPrivateKey($post_current_pwd, $privateKey);

        // Generate transparent recovery data so future LDAP password changes
        // are handled automatically without requiring the modal again.
        // NOTE: $privateKey is base64_encode(PEM) — we must decode it to raw PEM bytes
        // before encrypting, consistent with how backups are created everywhere else.
        $userSeed        = bin2hex(openssl_random_pseudo_bytes(32));
        // With the settings: the iteration count is configurable, and the sign-in derives with it
        $privateKeyBackup = encryptPrivateKeyBackup(base64_decode($privateKey), $userSeed, $userData['public_key'], $SETTINGS);
        $serverSecret   = getServerSecret();
        $integrityHash  = generateKeyIntegrityHash($userSeed, $userData['public_key'], $serverSecret);

        $passwordManager = new PasswordManager();
        DB::update(
            prefixTable('users'),
            [
                'private_key'        => $hashedPrivateKey,
                'pw'                 => $passwordManager->hashPassword($post_current_pwd),
                'special'            => 'none',
                'disabled'           => 0,
                'last_pw_change'     => time(),
                'user_derivation_seed' => $userSeed,
                'private_key_backup' => $privateKeyBackup,
                'key_integrity_hash' => $integrityHash,
            ],
            'id = %i',
            $post_user_id
        );

        // Store in the private key history table
        insertPrivateKeyWithCurrentFlag($post_user_id, $hashedPrivateKey);

        // Make the decrypted private key available in the session immediately
        $session->set('user-private_key', $privateKey);

        // The API key and the special flag were read at sign-in, when the key could not be
        // decrypted: refresh them, otherwise the profile shows an empty API key (inviting the
        // user to regenerate it) and a pending re-encryption warning until the next sign-in.
        $session->set('user-special', 'none');
        $apiKeyValue = DB::queryFirstField(
            'SELECT value FROM ' . prefixTable('api') . ' WHERE user_id = %i',
            $post_user_id
        );
        if (empty($apiKeyValue) === false) {
            $session->set('user-api_key', base64_decode(decryptUserObjectKey((string) $apiKeyValue, $privateKey)));
        }

        return prepareExchangedData(
            ['error' => false, 'message' => $lang->get('done')],
            'encode'
        );
    } elseif ($userData['special'] === 'encrypt_personal_items') {
        // We need to find a valid previous private key
        $validPreviousKey = findValidPreviousPrivateKey(
            $post_previous_pwd,
            $post_user_id,
            (string) $session->get('user-private_key')
        );

        if ($validPreviousKey !== null) {
            // Re-key the personal items from this previous key
            queuePersonalItemsRecoveryTask($post_user_id, $post_current_pwd, $validPreviousKey['private_key']);

            return prepareExchangedData(
                array(
                    'error' => false,
                    'message' => $lang->get('done'),
                ),
                'encode'
            );
        }
        return prepareExchangedData(
            [
                'error' => true,
                'message' => $lang->get('no_previous_valide_private_key'),
            ],
            'encode'
        );
    }

    // No matching special status
    return prepareExchangedData(
        ['error' => true, 'message' => $lang->get('error_no_user')],
        'encode'
    );
}

/**
 * Open the private key of an account with its previous directory password.
 *
 * The key of the users table comes first. TeamPass 3.1.5 could replace it with an empty one, when it
 * recovered the account from an empty backup after a directory password change: the key is then only
 * in user_private_keys, encrypted with the password of that time (#5494). The history also holds keys
 * of replaced pairs, so one taken from there must belong to the account's public key.
 *
 * @param int    $userId              User id
 * @param string $previousPassword    Previous password as typed by the user
 * @param string $encryptedPrivateKey Private key of the users table
 * @param string $publicKey           Public key of the account
 *
 * @return string Private key as base64 encoded PEM, empty string when the password opens none
 */
function openPrivateKeyWithPreviousPassword(
    int $userId,
    string $previousPassword,
    string $encryptedPrivateKey,
    string $publicKey
): string {
    $privateKey = decryptPrivateKeyWithPreviousPassword($previousPassword, $encryptedPrivateKey);
    if ($privateKey !== '') {
        return $privateKey;
    }

    $history = DB::queryFirstColumn(
        'SELECT private_key
        FROM ' . prefixTable('user_private_keys') . '
        WHERE user_id = %i
        ORDER BY is_current DESC, id DESC',
        $userId
    );
    foreach ($history as $encryptedKey) {
        $privateKey = decryptPrivateKeyWithPreviousPassword($previousPassword, (string) $encryptedKey);
        if ($privateKey !== '' && privateKeyMatchesPublicKey($privateKey, $publicKey) === true) {
            return $privateKey;
        }
    }

    return '';
}

/**
 * Decrypt a private key with a previous password typed by the user, also trying the form
 * under which TeamPass 3.0.x encrypted it (#5389).
 *
 * @param string $previousPassword    Previous password as typed by the user
 * @param string $encryptedPrivateKey Encrypted private key
 *
 * @return string The private key in clear, or '' when no form of the password decrypts it
 */
function decryptPrivateKeyWithPreviousPassword(string $previousPassword, string $encryptedPrivateKey): string
{
    foreach (legacyPreviousPasswordCandidates($previousPassword) as $candidate) {
        $privateKey = decryptPrivateKey($candidate, $encryptedPrivateKey);
        if ($privateKey !== '') {
            return $privateKey;
        }
    }

    return '';
}

/**
 * Try to find a valid previous private key by testing all previous keys
 * until one is able to decrypt the share_key of one personal item
 * @param string $previousPassword
 * @param int $userId
 * @param string $currentPrivateKey User's current private key, in clear ('' when unknown)
 * @return array{private_key: string}|null
 */
function findValidPreviousPrivateKey(string $previousPassword, int $userId, string $currentPrivateKey = ''): ?array
{
    // Retrieve the user's previous private keys in descending order (most recent first).
    // The current key pair is left out: when the password did not change it opens with the
    // same password, and it decrypts every item already re-keyed through TP_USER. It is also
    // compared in clear below, because an LDAP password change stores the same key pair
    // again under the new password (changeUserLDAPAuthenticationPassword()).
    $privateKeys = DB::query(
        'SELECT private_key
        FROM ' . prefixTable('user_private_keys') . '
        WHERE user_id = %i AND COALESCE(is_current, 0) = 0
        ORDER BY created_at DESC, id DESC',
        $userId
    );
    if (empty($privateKeys)) {
        return null;
    }

    // Sharekeys to test the candidates on: the personal items without a TP_USER recovery
    // sharekey come first, because the key generation could not re-key them and they are
    // still on the previous key pair. The others are on the current one and reject every
    // candidate, hence a few of them rather than a single random pick.
    $testShareKeys = DB::queryFirstColumn(
        'SELECT si.share_key
        FROM ' . prefixTable('sharekeys_items') . ' AS si
        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = si.object_id
        LEFT JOIN ' . prefixTable('sharekeys_items') . ' AS tp
            ON (tp.object_id = si.object_id AND tp.user_id = %i AND tp.share_key != "")
        WHERE si.user_id = %i AND i.perso = 1 AND si.share_key != ""
        ORDER BY (tp.increment_id IS NULL) DESC, si.increment_id DESC
        LIMIT 5',
        TP_USER_ID,
        $userId
    );
    if (empty($testShareKeys)) {
        return null;
    }

    // Loop through the previous private keys
    foreach ($privateKeys as $row) {
        // Attempt to decrypt the private key with the previous password
        $privateKey = decryptPrivateKeyWithPreviousPassword($previousPassword, (string) $row['private_key']);
        if ($privateKey === ''
            || ($currentPrivateKey !== '' && hash_equals($currentPrivateKey, $privateKey) === true)
        ) {
            continue;
        }

        foreach ($testShareKeys as $shareKey) {
            $itemKey = decryptUserObjectKey((string) $shareKey, $privateKey);
            if (empty(base64_decode($itemKey)) === false) {
                return [
                    'private_key' => $privateKey
                ];
            }
        }
    }

    return null;
}

/**
 * Queue the recovery of the user's personal items from a previous key pair (#5392).
 * The background task runs in "only_personal_items" mode: the user's own sharekeys are
 * opened with the previous private key and encrypted again with the current public key.
 *
 * @param int    $userId             User ID
 * @param string $currentPassword    User's current password
 * @param string $previousPrivateKey Previous private key, in clear
 * @return void
 */
function queuePersonalItemsRecoveryTask(int $userId, string $currentPassword, string $previousPrivateKey): void
{
    DB::startTransaction();
    try {
        $publicKey = (string) DB::queryFirstField(
            'SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE',
            $userId
        );
        DB::insert(
            prefixTable('background_tasks'),
            array(
                'created_at' => time(),
                'process_type' => 'create_user_keys',
                'arguments' => json_encode([
                    'new_user_id' => $userId,
                    'target_public_key_hash' => hash('sha256', $publicKey),
                    'new_user_pwd' => cryption($currentPassword, '', 'encrypt')['string'],
                    'new_user_private_key' => cryption($previousPrivateKey, '', 'encrypt')['string'],
                    'send_email' => 0,
                    'otp_provided_new_value' => 0,
                    'user_self_change' => 1,
                    'only_personal_items' => 1,
                ]),
            )
        );
        $processId = DB::insertId();

        // Create tasks
        createUserTasks($processId, NUMBER_ITEMS_IN_BATCH);

        // update user's new status
        DB::update(
            prefixTable('users'),
            [
                'is_ready_for_usage' => 1,
                'otp_provided' => 1,
                'ongoing_process_id' => $processId,
                'special' => 'none',
            ],
            'id=%i',
            $userId
        );
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }

    // Trigger background handler
    triggerBackgroundHandler();
}

/**
 * Extend the user's session
 *
 * @param int $duration Duration in seconds to add
 * @param int $maximumSessionMinutes Longest session of this account, in minutes
 * @return string
 */
function increaseSessionDuration(
    int $duration,
    int $maximumSessionMinutes
): string
{
    $session = SessionManager::getSession();
    // check if session is not already expired.
    if ($session->get('user-session_duration') > time()) {
        // Calculate end of session: never beyond the maximum duration counted from now
        $session->set(
            'user-session_duration',
            sessionExtensionEnd((int) $session->get('user-session_duration'), $duration, time(), $maximumSessionMinutes)
        );
        // Update table
        if ($session->has('user-web_session_id') === true) {
            // Shared account: the registry keeps the end of each session, and of the account
            tpWebSessionExtend((int) $session->get('user-id'), (string) $session->get('key'), (int) $session->get('user-session_duration'));
        } else {
            DB::update(
                prefixTable('users'),
                array(
                    'session_end' => $session->get('user-session_duration'),
                ),
                'id = %i',
                $session->get('user-id')
            );
        }
        // Return data
        return '[{"new_value":"' . $session->get('user-session_duration') . '"}]';
    }

    return '[{"new_value":"expired"}]';
}

/**
 * Generate an OTP secret and QR code
 * @param string $label
 * @param bool $with_qrcode
 * @param string $secretKey
 * @return string
 */
function generateAnOTP(string $label, bool $with_qrcode = false, string $secretKey = ''): string
{
    // generate new secret
    $tfa = new TwoFactorAuth();
    if ($secretKey === '') {
        $secretKey = $tfa->createSecret();
    }

    // Build the otpauth:// provisioning URI. The QR image is rendered
    // client-side (offline) - no external web service is contacted.
    $qrText = '';
    if ($with_qrcode === true) {
        $qrText = $tfa->getQRText(
            $label,
            $secretKey
        );
    }

    return prepareExchangedData(
        array(
            'error' => false,
            'message' => '',
            'secret' => $secretKey,
            'qrcode' => '',
            'qr_text' => $qrText,
        ),
        'encode'
    );
}

/**
 * Set user only personal items encryption
 * @param string $userPreviousPwd
 * @param string $userCurrentPwd
 * @param bool $skipPasswordChange
 * @param int $userId
 * @return string
 */
function setUserOnlyPersonalItemsEncryption(string $userPreviousPwd, string $userCurrentPwd, bool $skipPasswordChange, int $userId): string
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    // In case where user doesn't know the previous password
    // Then reset the status and remove sharekeys.
    // Only the sharekeys still on the previous key pair are removed: those of objects without
    // a TP_USER recovery sharekey, which the key generation could not re-key. The others were
    // re-keyed through TP_USER and are readable, removing them would lose them for nothing.
    if ($skipPasswordChange === true) {
        // Remove the sharekeys for personal items
        DB::query(
            'UPDATE ' . prefixTable('sharekeys_items') . ' AS ski
            INNER JOIN ' . prefixTable('items') . ' AS i ON ski.object_id = i.id
            LEFT JOIN ' . prefixTable('sharekeys_items') . ' AS tp
                ON (tp.object_id = ski.object_id AND tp.user_id = %i AND tp.share_key != "")
            SET ski.share_key = ""
            WHERE i.perso = 1
            AND ski.user_id = %i
            AND tp.increment_id IS NULL',
            TP_USER_ID,
            $userId
        );

        // Remove the sharekeys for personal files (object_id is a files id)
        DB::query(
            'UPDATE ' . prefixTable('sharekeys_files') . ' AS skf
            INNER JOIN ' . prefixTable('files') . ' AS f ON skf.object_id = f.id
            INNER JOIN ' . prefixTable('items') . ' AS i ON f.id_item = i.id
            LEFT JOIN ' . prefixTable('sharekeys_files') . ' AS tp
                ON (tp.object_id = skf.object_id AND tp.user_id = %i AND tp.share_key != "")
            SET skf.share_key = ""
            WHERE i.perso = 1
            AND skf.user_id = %i
            AND tp.increment_id IS NULL',
            TP_USER_ID,
            $userId
        );

        // Remove the sharekeys for personal fields (object_id is a categories_items id)
        DB::query(
            'UPDATE ' . prefixTable('sharekeys_fields') . ' AS skf
            INNER JOIN ' . prefixTable('categories_items') . ' AS c ON skf.object_id = c.id
            INNER JOIN ' . prefixTable('items') . ' AS i ON c.item_id = i.id
            LEFT JOIN ' . prefixTable('sharekeys_fields') . ' AS tp
                ON (tp.object_id = skf.object_id AND tp.user_id = %i AND tp.share_key != "")
            SET skf.share_key = ""
            WHERE i.perso = 1
            AND skf.user_id = %i
            AND tp.increment_id IS NULL',
            TP_USER_ID,
            $userId
        );

        // Remove all sharekeys for personal passkeys
        DB::query(
            'UPDATE ' . prefixTable('sharekeys_webauthn') . ' AS skw
            INNER JOIN ' . prefixTable('webauthn_credentials') . ' AS w ON skw.object_id = w.id
            INNER JOIN ' . prefixTable('items') . ' AS i ON w.item_id = i.id
            SET skw.share_key = ""
            WHERE i.perso = 1
            AND skw.user_id = %i',
            $userId
        );

        // Set user as ready for usage
        DB::update(
            prefixTable('users'),
            array(
                'ongoing_process_id' => NULL,
                'special' => 'none',
                'updated_at' => time(),
            ),
            'id = %i',
            $userId
        );

        return prepareExchangedData(
            array(
                'error' => false,
                'message' => $lang->get('done'),
            ),
            'encode'
        );
    }

    // We need to find a valid previous private key
    $validPreviousKey = findValidPreviousPrivateKey(
        $userPreviousPwd,
        $userId,
        (string) $session->get('user-private_key')
    );

    if ($validPreviousKey !== null) {
        // Re-key the personal items from this previous key
        queuePersonalItemsRecoveryTask($userId, $userCurrentPwd, $validPreviousKey['private_key']);

        return prepareExchangedData(
            array(
                'error' => false,
                'message' => $lang->get('done'),
            ),
            'encode'
        );
    }
    return prepareExchangedData(
        array(
            'error' => true,
            'message' => $lang->get('no_previous_valide_private_key'),
        ),
        'encode'
    );
}

/**
 * Notification centre (D2) — return the user's inbox + unread count.
 *
 * @param int   $userId   Session user id
 * @param array $SETTINGS Teampass settings
 * @return string Encrypted JSON {error, rows, unread}
 */
function notificationsListForUser(int $userId, array $SETTINGS): string
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    require_once __DIR__ . '/notifications.functions.php';

    if ((int) ($SETTINGS['notification_center_enabled'] ?? 0) !== 1) {
        return prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
    }

    $records = DB::query(
        'SELECT increment_id, event_type, payload, created_at, is_read
        FROM ' . prefixTable('user_notifications') . '
        WHERE user_id = %i
        ORDER BY increment_id DESC
        LIMIT 30',
        $userId
    );
    $unread = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('user_notifications') . '
        WHERE user_id = %i AND is_read = 0',
        $userId
    );

    return prepareExchangedData(
        [
            'error' => false,
            'rows' => notificationShapeRows($records),
            'unread' => $unread,
        ],
        'encode'
    );
}

/**
 * Notification centre (D2) — mark notifications as read for the session user.
 *
 * Expects $dataReceived['ids'] (array of ids) or $dataReceived['all'] = true.
 * Only the session user's own rows are ever touched.
 *
 * @param int               $userId       Session user id
 * @param array|null|string $dataReceived Decoded client payload
 * @param array             $SETTINGS     Teampass settings
 * @return string Encrypted JSON {error, unread}
 */
function notificationsMarkRead(int $userId, array|null|string $dataReceived, array $SETTINGS): string
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    require_once __DIR__ . '/notifications.functions.php';

    if ((int) ($SETTINGS['notification_center_enabled'] ?? 0) !== 1) {
        return prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
    }

    $nowTs = time();
    if (is_array($dataReceived) === true && filter_var($dataReceived['all'] ?? false, FILTER_VALIDATE_BOOLEAN) === true) {
        DB::query(
            'UPDATE ' . prefixTable('user_notifications') . '
            SET is_read = 1, read_at = %i
            WHERE user_id = %i AND is_read = 0',
            $nowTs,
            $userId
        );
    } else {
        $ids = notificationSanitizeIds(is_array($dataReceived) === true ? ($dataReceived['ids'] ?? []) : []);
        if (count($ids) > 0) {
            DB::query(
                'UPDATE ' . prefixTable('user_notifications') . '
                SET is_read = 1, read_at = %i
                WHERE user_id = %i AND is_read = 0 AND increment_id IN %li',
                $nowTs,
                $userId,
                $ids
            );
        }
    }

    $unread = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('user_notifications') . '
        WHERE user_id = %i AND is_read = 0',
        $userId
    );

    return prepareExchangedData(
        ['error' => false, 'unread' => $unread],
        'encode'
    );
}
