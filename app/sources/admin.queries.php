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
 * @file      admin.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\NestedTree\NestedTree;
use Duo\DuoUniversal\Client;
use Duo\DuoUniversal\DuoException;
use TeampassClasses\EmailService\EmailSettings;
use TeampassClasses\EmailService\EmailService;
use TeampassClasses\OAuth2Controller\OAuth2Controller;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/api_access_logic.php';
require_once __DIR__ . '/licence.functions.php';
require_once __DIR__ . '/pilot.functions.php';
require_once __DIR__ . '/storage_folder_logic.php';
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
loadClasses('DB');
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
// Most actions below carry no role check of their own and rely on this gate, so it also
// requires an authenticated session explicitly instead of trusting the page check alone:
// an empty identity must never reach them (GHSA-988j-pf6f-2m2r).
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('admin') === false
    || (int) ($session->get('user-id') ?? 0) <= 0
    || empty($session->get('key')) === true
) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// --------------------------------- //


// Load tree
$tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

// Prepare POST variables
$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
// Read raw, like an encrypted payload: each field is sanitized after decoding.
// FILTER_SANITIZE_FULL_SPECIAL_CHARS acts as htmlentities() and stored "é" as "&eacute;".
$post_data = filter_input(INPUT_POST, 'data', FILTER_UNSAFE_RAW);
$post_key = filter_input(INPUT_POST, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_id = filter_input(INPUT_POST, 'id', FILTER_SANITIZE_NUMBER_INT);
$post_status = filter_input(INPUT_POST, 'status', FILTER_SANITIZE_NUMBER_INT);
$post_label = filter_input(INPUT_POST, 'label', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_action = filter_input(INPUT_POST, 'action', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_cpt = filter_input(INPUT_POST, 'cpt', FILTER_SANITIZE_NUMBER_INT);
$post_object = filter_input(INPUT_POST, 'object', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_start = filter_input(INPUT_POST, 'start', FILTER_SANITIZE_NUMBER_INT);
$post_length = filter_input(INPUT_POST, 'length', FILTER_SANITIZE_NUMBER_INT);
$post_option = filter_input(INPUT_POST, 'option', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_nbItems = filter_input(INPUT_POST, 'nbItems', FILTER_SANITIZE_NUMBER_INT);
$post_counter = filter_input(INPUT_POST, 'counter', FILTER_SANITIZE_NUMBER_INT);
$post_list = filter_input(INPUT_POST, 'list', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

switch ($post_type) {
        /*
    * LAPR — list users eligible for the can_manage_lapr flag (non-admin only)
    */
    case 'lapr_list_users':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }
        $laprUsers = DB::query(
            'SELECT id, login, name, lastname, can_manage_lapr
             FROM ' . prefixTable('users') . '
             WHERE admin = 0 AND deleted_at IS NULL
             ORDER BY login ASC'
        );
        $laprData = [];
        foreach ($laprUsers as $u) {
            $laprData[] = [
                'id' => (int) $u['id'],
                'login' => $u['login'],
                'name' => trim(((string) ($u['name'] ?? '')) . ' ' . ((string) ($u['lastname'] ?? ''))),
                'can_manage_lapr' => (int) $u['can_manage_lapr'],
            ];
        }
        echo prepareExchangedData(['error' => false, 'data' => $laprData], 'encode');
        break;

        /*
    * LAPR — grant/revoke the can_manage_lapr flag for a non-admin user
    */
    case 'set_user_lapr_permission':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }
        $laprPermData = prepareExchangedData($post_data, 'decode');
        $laprTargetId = (int) ($laprPermData['user_id'] ?? 0);
        $laprGranted = (int) ($laprPermData['granted'] ?? 0) === 1 ? 1 : 0;

        // Only non-admin, non-deleted users can receive operational LAPR access.
        // Administrators configure the module through admin_lapr instead.
        $laprTarget = DB::queryFirstRow(
            'SELECT id, admin FROM ' . prefixTable('users') . ' WHERE id = %i AND deleted_at IS NULL',
            $laprTargetId
        );
        if ($laprTarget === null || (int) $laprTarget['admin'] === 1) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }

        DB::update(prefixTable('users'), ['can_manage_lapr' => $laprGranted], 'id = %i', $laprTargetId);
        echo prepareExchangedData(['error' => false, 'granted' => $laprGranted], 'encode');
        break;

        /*
    * Test the email configuraiton
    */
    case 'admin_email_test_configuration':
        // Check KEY
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // User has an email set?
        if (empty($session->get('user-email')) === true) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('no_email_set'),
                ),
                'encode'
            );
        } else {
            require_once TEAMPASS_APP . '/sources/main.functions.php';

            //send email
            $emailSettings = new EmailSettings($SETTINGS);
            // This is an interactive check: fail fast instead of letting an
            // unreachable relay hold the request until a proxy answers a 504.
            $emailSettings->timeout = EmailSettings::TEST_TIMEOUT;
            $emailService = new EmailService();
            // $silent = false so the debug level chosen by the administrator is
            // honoured; the trace is captured by EmailService, never echoed.
            $emailService->sendMail(
                $lang->get('admin_email_test_subject'),
                $lang->get('admin_email_test_body'),
                $session->get('user-email'),
                $emailSettings,
                '',
                false
            );
            $sendError = $emailService->getLastError();

            echo prepareExchangedData(
                array(
                    'error' => $sendError !== '',
                    'message' => $sendError,
                    'email' => (string) $session->get('user-email'),
                    'debug' => $emailService->getDebugOutput(),
                ),
                'encode'
            );
        }
        break;

        /*
    * Send emails in backlog
    */
    case 'admin_email_send_backlog':
        // Check KEY
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        include_once TEAMPASS_APP . '/sources/main.functions.php';
        $emailSettings = new EmailSettings($SETTINGS);
        $emailService = new EmailService();

        $rows = DB::query(
            'SELECT *
            FROM ' . prefixTable('emails') . '
            WHERE status = %s OR status = %s',
            'not_sent',
            ''
        );
        $counter = DB::count();
        $error = false;
        $message = '';

        if ($counter > 0) {
            // Only treat first email
            foreach ($rows as $record) {
                //send email
                $email = $emailService->sendMail(
                    $record['subject'],
                    $record['body'],
                    $record['receivers'],
                    $emailSettings
                );
                $ret = json_decode(
                    $email,
                    true
                );

                if (empty($ret['error']) === false) {
                    //update item_id in files table
                    DB::update(
                        prefixTable('emails'),
                        array(
                            'status' => 'not_sent',
                        ),
                        'timestamp = %s',
                        $record['timestamp']
                    );

                    $error = true;
                    $message = $ret['message'];
                } else {
                    //delete from DB
                    DB::delete(
                        prefixTable('emails'),
                        'timestamp = %s',
                        $record['timestamp']
                    );

                    //update LOG
                    logEvents(
                        $SETTINGS,
                        'admin_action',
                        'Emails backlog',
                        (string) $session->get('user-id'),
                        $session->get('user-login')
                    );
                }

                // Exit loop
                break;
            }
        }

        echo prepareExchangedData(
            array(
                'error' => $error,
                'message' => $message,
                'counter' => $counter,
            ),
            'encode'
        );
        break;

        /*
    * Send emails in backlog
    */
    case 'admin_email_send_backlog_old':
        // Check KEY
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        include_once TEAMPASS_APP . '/sources/main.functions.php';

        // Instatiate email settings and service
        $emailSettings = new EmailSettings($SETTINGS);
        $emailService = new EmailService();

        $rows = DB::query('SELECT * FROM ' . prefixTable('emails') . ' WHERE status = %s OR status = %s', 'not_sent', '');
        foreach ($rows as $record) {
            //send email
            $email = $emailService->sendMail(
                $record['subject'],
                $record['body'],
                $record['receivers'],
                $emailSettings
            );
            $ret = json_decode(
                $email,
                true
            );

            if (empty($ret['error']) === false) {
                //update item_id in files table
                DB::update(
                    prefixTable('emails'),
                    array(
                        'status' => 'not_sent',
                    ),
                    'timestamp = %s',
                    $record['timestamp']
                );
            } else {
                //delete from DB
                DB::delete(prefixTable('emails'), 'timestamp = %s', $record['timestamp']);
            }
        }

        //update LOG
        logEvents($SETTINGS, 'admin_action', 'Emails backlog', (string) $session->get('user-id'), $session->get('user-login'));

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
            ),
            'encode'
        );
        break;

    case 'save_api_status':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        $timestamp = time();

        // Save API status
        DB::query(
            'SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
            'admin',
            'api'
        );
        $counter = DB::count();

        if ($counter === 0) {
            DB::insert(
                prefixTable('misc'),
                array(
                    'type' => 'admin',
                    'intitule' => 'api',
                    'valeur' => $post_status,
                    'created_at' => $timestamp,
                )
            );
        } else {
            DB::update(
                prefixTable('misc'),
                array(
                    'valeur' => $post_status,
                    'updated_at' => $timestamp,
                ),
                'type = %s AND intitule = %s',
                'admin',
                'api'
            );
        }

        $SETTINGS['api'] = (string) $post_status;

        // Silent default save of browser extension FQDN on first API activation
        if ((int) $post_status === 1) {
            $currentBrowserExtensionFqdn = isset($SETTINGS['browser_extension_fqdn']) === true
                ? trim((string) $SETTINGS['browser_extension_fqdn'])
                : '';

            if ($currentBrowserExtensionFqdn === '') {
                $cpassmanUrl = isset($SETTINGS['cpassman_url']) === true
                    ? trim((string) $SETTINGS['cpassman_url'])
                    : '';

                if ($cpassmanUrl === '') {
                    $detectedBrowserExtensionFqdn = 'localhost';
                } else {
                    if (strpos($cpassmanUrl, 'http') !== 0 && strpos($cpassmanUrl, '//') !== 0) {
                        $cpassmanUrl = 'http://' . $cpassmanUrl;
                    }

                    $parsedUrl = parse_url($cpassmanUrl);
                    $host = isset($parsedUrl['host']) === true
                        ? strtolower(trim((string) $parsedUrl['host'], '.'))
                        : 'localhost';

                    // Same localhost behaviour as pages/api.php
                    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) === true) {
                        $path = isset($parsedUrl['path']) === true
                            ? trim((string) $parsedUrl['path'], '/')
                            : '';

                        if ($path !== '') {
                            $segments = explode('/', $path);
                            if (
                                $segments[0] !== ''
                                && strpos((string) $segments[0], '.php') === false
                            ) {
                                $host = (string) $segments[0];
                            }
                        }
                    }

                    $detectedBrowserExtensionFqdn = $host;
                }

                DB::query(
                    'SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
                    'admin',
                    'browser_extension_fqdn'
                );
                $browserExtensionFqdnExists = DB::count();

                if ($browserExtensionFqdnExists === 0) {
                    DB::insert(
                        prefixTable('misc'),
                        array(
                            'type' => 'admin',
                            'intitule' => 'browser_extension_fqdn',
                            'valeur' => $detectedBrowserExtensionFqdn,
                            'created_at' => $timestamp,
                        )
                    );
                } else {
                    DB::update(
                        prefixTable('misc'),
                        array(
                            'valeur' => $detectedBrowserExtensionFqdn,
                            'updated_at' => $timestamp,
                        ),
                        'type = %s AND intitule = %s',
                        'admin',
                        'browser_extension_fqdn'
                    );
                }

                $SETTINGS['browser_extension_fqdn'] = $detectedBrowserExtensionFqdn;
            }
        }

        ConfigManager::invalidateCache();
        break;

    case 'run_duo_config_check':
        //Libraries call
        require_once TEAMPASS_APP . '/sources/main.functions.php';
        // Check KEY
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );

        // The keys are no longer sent to the browser: a blank one is the one stored
        foreach (['duo_ikey', 'duo_skey'] as $duoKey) {
            if (empty($dataReceived[$duoKey]) === true) {
                $dataReceived[$duoKey] = tpGetSecretSetting($SETTINGS, $duoKey);
            }
        }

        // Check if we have what we need first
        if (empty($dataReceived['duo_ikey']) || empty($dataReceived['duo_skey']) || empty($dataReceived['duo_host'])) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('data_are_missing'),
                ),
                'encode'
            );
            break;
        }

        // Run Duo Config Check
        try {
            $duo_client = new Client(
                $dataReceived['duo_ikey'],
                $dataReceived['duo_skey'],
                $dataReceived['duo_host'],
                $SETTINGS['cpassman_url'].'/'.DUO_CALLBACK
            );
        } catch (DuoException $e) {
            if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                error_log('TEAMPASS Error - duo config - '.$e->getMessage());
            }
            // deepcode ignore ServerLeak: Data is encrypted before being sent
            echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('duo_config_error'),
                    ),
                    'encode'
            );
            break;
        }

        // Run healthcheck against Duo with the config
        try {
            $duo_client->healthCheck();
        } catch (DuoException $e) {
            if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                error_log('TEAMPASS Error - duo config - '.$e->getMessage());
            }
            // deepcode ignore ServerLeak: Data is encrypted before being sent
            echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('duo_error_check_config'),
                    ),
                    'encode'
            );
            break;
        }

        // send data
        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
            ),
            'encode'
        );
        break;

    case 'save_agses_options':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }
        // decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );

        // agses_hosted_url
        if (!is_null($dataReceived['agses_hosted_url'])) {
            DB::query('SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'agses_hosted_url');
            $counter = DB::count();
            if ($counter === 0) {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'type' => 'admin',
                        'intitule' => 'agses_hosted_url',
                        'valeur' => htmlspecialchars_decode($dataReceived['agses_hosted_url']),
                        'created_at' => time(),
                    )
                );
            } else {
                DB::update(
                    prefixTable('misc'),
                    array(
                        'valeur' => htmlspecialchars_decode($dataReceived['agses_hosted_url']),
                        'updated_at' => time(),
                    ),
                    'type = %s AND intitule = %s',
                    'admin',
                    'agses_hosted_url'
                );
            }
            $SETTINGS['agses_hosted_url'] = htmlspecialchars_decode($dataReceived['agses_hosted_url']);
        } else {
            $SETTINGS['agses_hosted_url'] = '';
        }

        // agses_hosted_id
        if (!is_null($dataReceived['agses_hosted_id'])) {
            DB::query('SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'agses_hosted_id');
            $counter = DB::count();
            if ($counter === 0) {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'type' => 'admin',
                        'intitule' => 'agses_hosted_id',
                        'valeur' => htmlspecialchars_decode($dataReceived['agses_hosted_id']),
                        'created_at' => time(),
                    )
                );
            } else {
                DB::update(
                    prefixTable('misc'),
                    array(
                        'valeur' => htmlspecialchars_decode($dataReceived['agses_hosted_id']),
                        'updated_at' => time(),
                    ),
                    'type = %s AND intitule = %s',
                    'admin',
                    'agses_hosted_id'
                );
            }
            $SETTINGS['agses_hosted_id'] = htmlspecialchars_decode($dataReceived['agses_hosted_id']);
        } else {
            $SETTINGS['agses_hosted_id'] = '';
        }

        // agses_hosted_apikey
        if (!is_null($dataReceived['agses_hosted_apikey'])) {
            DB::query('SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'agses_hosted_apikey');
            $counter = DB::count();
            if ($counter === 0) {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'type' => 'admin',
                        'intitule' => 'agses_hosted_apikey',
                        'valeur' => htmlspecialchars_decode($dataReceived['agses_hosted_apikey']),
                        'created_at' => time(),
                    )
                );
            } else {
                DB::update(
                    prefixTable('misc'),
                    array(
                        'valeur' => htmlspecialchars_decode($dataReceived['agses_hosted_apikey']),
                        'updated_at' => time(),
                    ),
                    'type = %s AND intitule = %s',
                    'admin',
                    'agses_hosted_apikey'
                );
            }
            $SETTINGS['agses_hosted_apikey'] = htmlspecialchars_decode($dataReceived['agses_hosted_apikey']);
        } else {
            $SETTINGS['agses_hosted_apikey'] = '';
        }

        // send data
        echo '[{"result" : "' . addslashes($lang->get('done')) . '" , "error" : ""}]';
        break;



    case 'health_logs_get_settings':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'result' => [
                    'settings' => [
                        'health_logs_mode' => tpHealthNormalizeLogsModeForAdmin((string) ($SETTINGS['health_logs_mode'] ?? 'auto')),
                        'health_webserver_log_path' => tpHealthSanitizeManualLogPathForAdmin((string) ($SETTINGS['health_webserver_log_path'] ?? '')),
                        'health_webserver_access_log_path' => tpHealthSanitizeManualLogPathForAdmin((string) ($SETTINGS['health_webserver_access_log_path'] ?? '')),
                        'health_teampass_log_path' => tpHealthSanitizeManualLogPathForAdmin((string) ($SETTINGS['health_teampass_log_path'] ?? '')),
                        'health_php_fpm_log_path' => tpHealthSanitizeManualLogPathForAdmin((string) ($SETTINGS['health_php_fpm_log_path'] ?? '')),
                    ],
                ],
            ],
            'encode'
        );
        break;

    case 'health_logs_save_settings':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $healthLogsMode = tpHealthNormalizeLogsModeForAdmin((string) ($dataReceived['health_logs_mode'] ?? 'auto'));
        $healthWebserverLogPath = tpHealthSanitizeManualLogPathForAdmin((string) ($dataReceived['health_webserver_log_path'] ?? ''));
        $healthWebserverAccessLogPath = tpHealthSanitizeManualLogPathForAdmin((string) ($dataReceived['health_webserver_access_log_path'] ?? ''));
        $healthTeampassLogPath = tpHealthSanitizeManualLogPathForAdmin((string) ($dataReceived['health_teampass_log_path'] ?? ''));
        $healthPhpFpmLogPath = tpHealthSanitizeManualLogPathForAdmin((string) ($dataReceived['health_php_fpm_log_path'] ?? ''));

        if ($healthLogsMode !== 'manual') {
            $healthWebserverLogPath = '';
            $healthWebserverAccessLogPath = '';
            $healthTeampassLogPath = '';
            $healthPhpFpmLogPath = '';
        }

        if ($healthWebserverLogPath !== '' && tpHealthIsAbsolutePathForAdmin($healthWebserverLogPath) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => sprintf(
                        $lang->get('health_log_path_must_be_absolute_fmt'),
                        $lang->get('health_webserver_log_path')
                    ),
                ],
                'encode'
            );
            break;
        }

        if ($healthWebserverAccessLogPath !== '' && tpHealthIsAbsolutePathForAdmin($healthWebserverAccessLogPath) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => sprintf(
                        $lang->get('health_log_path_must_be_absolute_fmt'),
                        $lang->get('health_webserver_access_log_path')
                    ),
                ],
                'encode'
            );
            break;
        }

        if ($healthTeampassLogPath !== '' && tpHealthIsAbsolutePathForAdmin($healthTeampassLogPath) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => sprintf(
                        $lang->get('health_log_path_must_be_absolute_fmt'),
                        $lang->get('health_teampass_log_path')
                    ),
                ],
                'encode'
            );
            break;
        }

        if ($healthPhpFpmLogPath !== '' && tpHealthIsAbsolutePathForAdmin($healthPhpFpmLogPath) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => sprintf(
                        $lang->get('health_log_path_must_be_absolute_fmt'),
                        $lang->get('health_php_fpm_log_path')
                    ),
                ],
                'encode'
            );
            break;
        }

        teampassSaveAdminSetting('health_logs_mode', $healthLogsMode);
        teampassSaveAdminSetting('health_webserver_log_path', $healthWebserverLogPath);
        teampassSaveAdminSetting('health_webserver_access_log_path', $healthWebserverAccessLogPath);
        teampassSaveAdminSetting('health_teampass_log_path', $healthTeampassLogPath);
        teampassSaveAdminSetting('health_php_fpm_log_path', $healthPhpFpmLogPath);

        ConfigManager::invalidateCache();

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'settings' => [
                        'health_logs_mode' => $healthLogsMode,
                        'health_webserver_log_path' => $healthWebserverLogPath,
                        'health_webserver_access_log_path' => $healthWebserverAccessLogPath,
                        'health_teampass_log_path' => $healthTeampassLogPath,
                        'health_php_fpm_log_path' => $healthPhpFpmLogPath,
                    ],
                ],
            ],
            'encode'
        );
        break;

    case 'network_get_rules':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        // Is admin?
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                    'settings' => [
                        'network_blacklist_enabled' => (int) ($SETTINGS['network_blacklist_enabled'] ?? 0),
                        'network_whitelist_enabled' => (int) ($SETTINGS['network_whitelist_enabled'] ?? 0),
                        'network_security_mode' => (string) ($SETTINGS['network_security_mode'] ?? 'direct'),
                        'network_security_header' => (string) ($SETTINGS['network_security_header'] ?? 'x-forwarded-for'),
                        'network_trusted_proxies' => (string) ($SETTINGS['network_trusted_proxies'] ?? ''),
                    ],
                ],
            ],
            'encode'
        );
        break;

    case 'network_save_settings':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        // Is admin?
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $blacklistEnabled = isset($dataReceived['network_blacklist_enabled']) === true && (int) $dataReceived['network_blacklist_enabled'] === 1 ? '1' : '0';
        $whitelistEnabled = isset($dataReceived['network_whitelist_enabled']) === true && (int) $dataReceived['network_whitelist_enabled'] === 1 ? '1' : '0';
        $securityMode = (string) ($dataReceived['network_security_mode'] ?? 'direct');
        $securityHeader = strtolower(trim((string) ($dataReceived['network_security_header'] ?? 'x-forwarded-for')));
        $trustedProxies = trim((string) ($dataReceived['network_trusted_proxies'] ?? ''));

        if (in_array($securityMode, ['direct', 'reverse_proxy'], true) === false) {
            $securityMode = 'direct';
        }
        if (in_array($securityHeader, ['x-forwarded-for', 'x-real-ip'], true) === false) {
            $securityHeader = 'x-forwarded-for';
        }

        teampassSaveAdminSetting('network_blacklist_enabled', $blacklistEnabled);
        teampassSaveAdminSetting('network_whitelist_enabled', $whitelistEnabled);
        teampassSaveAdminSetting('network_security_mode', $securityMode);
        teampassSaveAdminSetting('network_security_header', $securityHeader);
        teampassSaveAdminSetting('network_trusted_proxies', $trustedProxies);

        $SETTINGS['network_blacklist_enabled'] = $blacklistEnabled;
        $SETTINGS['network_whitelist_enabled'] = $whitelistEnabled;
        $SETTINGS['network_security_mode'] = $securityMode;
        $SETTINGS['network_security_header'] = $securityHeader;
        $SETTINGS['network_trusted_proxies'] = $trustedProxies;

        if ($whitelistEnabled === '1') {
            $networkContext = teampassGetClientIpForSecurity($SETTINGS);
            $currentIp = isset($networkContext['detected_ip']) === true ? (string) $networkContext['detected_ip'] : '';
            $serverIp = isset($networkContext['server_ip']) === true ? (string) $networkContext['server_ip'] : '';
            $userId = (int) ($session->get('user-id') ?? 0);

            if ($currentIp !== '') {
                teampassEnsureNetworkAclRule('whitelist', $currentIp, (string) $lang->get('network_security_auto_comment_current_ip'), $userId);
            }
            if ($serverIp !== '') {
                teampassEnsureNetworkAclRule('whitelist', $serverIp, (string) $lang->get('network_security_auto_comment_server_ip'), $userId);
            }
        }

        ConfigManager::invalidateCache();

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                    'settings' => [
                        'network_blacklist_enabled' => (int) $blacklistEnabled,
                        'network_whitelist_enabled' => (int) $whitelistEnabled,
                        'network_security_mode' => $securityMode,
                        'network_security_header' => $securityHeader,
                        'network_trusted_proxies' => $trustedProxies,
                    ],
                ],
            ],
            'encode'
        );
        break;

    case 'network_save_rule':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        // Is admin?
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $ruleId = isset($dataReceived['id']) === true ? (int) $dataReceived['id'] : 0;
        $listType = (string) ($dataReceived['list_type'] ?? '');
        $ruleDefinition = teampassNormalizeIpv4Rule((string) ($dataReceived['rule_definition'] ?? ''));
        $comment = trim((string) ($dataReceived['comment'] ?? ''));
        $enabled = isset($dataReceived['enabled']) === true && (int) $dataReceived['enabled'] === 1 ? 1 : 0;
        $userId = (int) ($session->get('user-id') ?? 0);

        if (teampassNetworkAclTableExists() === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('network_security_table_missing'),
                ],
                'encode'
            );
            break;
        }
        if (in_array($listType, ['whitelist', 'blacklist'], true) === false || $ruleDefinition === null) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('network_security_invalid_rule'),
                ],
                'encode'
            );
            break;
        }

        if ($ruleId > 0) {
            DB::update(
                prefixTable('network_acl'),
                [
                    'type' => $listType,
                    'rule_definition' => $ruleDefinition,
                    'comment' => $comment,
                    'enabled' => $enabled,
                    'updated_at' => time(),
                    'updated_by' => $userId,
                ],
                'id = %i',
                $ruleId
            );
        } else {
            DB::insert(
                prefixTable('network_acl'),
                [
                    'type' => $listType,
                    'rule_definition' => $ruleDefinition,
                    'comment' => $comment,
                    'enabled' => $enabled,
                    'created_at' => time(),
                    'updated_at' => time(),
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]
            );
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                ],
            ],
            'encode'
        );
        break;

    case 'network_delete_rule':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        // Is admin?
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $ruleId = isset($dataReceived['id']) === true ? (int) $dataReceived['id'] : 0;
        if ($ruleId > 0 && teampassNetworkAclTableExists() === true) {
            DB::delete(prefixTable('network_acl'), 'id = %i', $ruleId);
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                ],
            ],
            'encode'
        );
        break;

    case 'network_toggle_rule':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        // Is admin?
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $ruleId = isset($dataReceived['id']) === true ? (int) $dataReceived['id'] : 0;
        $enabled = isset($dataReceived['enabled']) === true && (int) $dataReceived['enabled'] === 1 ? 1 : 0;
        $userId = (int) ($session->get('user-id') ?? 0);
        if ($ruleId > 0 && teampassNetworkAclTableExists() === true) {
            DB::update(
                prefixTable('network_acl'),
                [
                    'enabled' => $enabled,
                    'updated_at' => time(),
                    'updated_by' => $userId,
                ],
                'id = %i',
                $ruleId
            );
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                ],
            ],
            'encode'
        );
        break;

    case 'network_add_special_rule':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        // Is admin?
        if ($session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $source = (string) ($dataReceived['source'] ?? '');
        $networkContext = teampassGetClientIpForSecurity($SETTINGS);
        $userId = (int) ($session->get('user-id') ?? 0);
        $ruleValue = '';
        $comment = '';

        if ($source === 'current_ip') {
            $ruleValue = (string) ($networkContext['detected_ip'] ?? '');
            $comment = (string) $lang->get('network_security_auto_comment_current_ip');
        } elseif ($source === 'server_ip') {
            $ruleValue = (string) ($networkContext['server_ip'] ?? '');
            $comment = (string) $lang->get('network_security_auto_comment_server_ip');
        }

        if ($ruleValue === '' || teampassEnsureNetworkAclRule('whitelist', $ruleValue, $comment, $userId) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('network_security_invalid_rule'),
                ],
                'encode'
            );
            break;
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                ],
            ],
            'encode'
        );
        break;

    case 'network_blacklist_ip':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        if ((int) $session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $ruleValue = teampassNormalizeIpv4Rule((string) ($dataReceived['ip'] ?? ''));
        $userId = (int) ($session->get('user-id') ?? 0);

        if ($ruleValue === null || teampassEnsureNetworkAclRule('blacklist', $ruleValue, (string) $lang->get('network_security_auto_comment_failed_login_ip'), $userId) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('network_security_invalid_rule'),
                ],
                'encode'
            );
            break;
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $lang->get('done'),
                'result' => [
                    'context' => teampassGetNetworkContextForAdmin($SETTINGS),
                    'rules' => teampassLoadNetworkAclRules(false),
                    'ip' => $ruleValue,
                ],
            ],
            'encode'
        );
        break;

    case 'authentication_lockout_remove':
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ],
                'encode'
            );
            break;
        }
        if ((int) ($session->get('user-admin') ?? 0) !== 1) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ],
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        if (is_array($dataReceived) === false) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('authentication_lockout_invalid_target'),
                ],
                'encode'
            );
            break;
        }
        $source = trim((string) ($dataReceived['source'] ?? ''));
        $value = trim((string) ($dataReceived['value'] ?? ''));
        $validSource = in_array($source, ['login', 'remote_ip'], true);
        $validValue = $value !== ''
            && mb_strlen($value, 'UTF-8') <= 500
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;

        // An IP scope normally carries a real address, but getClientIpServer() falls back to the
        // literal 'UNKNOWN' when no header yields a valid IP, and that value does get locked.
        // Such a row would otherwise be listed and never removable, so a target failing the IP
        // check is still accepted when it exactly matches a stored lockout - which is the real
        // precondition of the deletion anyway.
        $knownTarget = false;
        if (
            $validSource === true
            && $validValue === true
            && $source === 'remote_ip'
            && filter_var($value, FILTER_VALIDATE_IP) === false
        ) {
            $knownTarget = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('auth_failures') . ' WHERE source = %s AND value = %s',
                $source,
                $value
            ) > 0;
        }

        if (
            $validSource === false
            || $validValue === false
            || (
                $source === 'remote_ip'
                && filter_var($value, FILTER_VALIDATE_IP) === false
                && $knownTarget === false
            )
        ) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    'message' => $lang->get('authentication_lockout_invalid_target'),
                ],
                'encode'
            );
            break;
        }

        DB::delete(
            prefixTable('auth_failures'),
            'source = %s AND value = %s',
            $source,
            $value
        );
        $deletedCount = DB::affectedRows();

        if ($deletedCount > 0) {
            logEvents(
                $SETTINGS,
                'admin_action',
                'authentication_lockout_removed',
                (string) ($session->get('user-id') ?? ''),
                (string) ($session->get('user-login') ?? ''),
                'source=' . $source . '; value=' . $value . '; deleted=' . $deletedCount
            );
        }

        echo prepareExchangedData(
            [
                'error' => false,
                'message' => $deletedCount > 0
                    ? $lang->get('authentication_lockout_removed_success')
                    : $lang->get('authentication_lockout_not_found'),
                'deleted_count' => $deletedCount,
            ],
            'encode'
        );
        break;

    case 'save_option_change':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }
        
        // decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );

        require_once __DIR__ . '/emails_transport_logic.php';
        if (in_array($dataReceived['field'] ?? '', emailTransportSettingNames(), true)) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('email_profile_save_required')], 'encode');
            break;
        }

        // Diagnostics are independent of the transport revision and OAuth consent.
        if (($dataReceived['field'] ?? null) === 'email_debug_level'
            && !in_array($dataReceived['value'] ?? null, ['0', '1', '2', '3', '4', 0, 1, 2, 3, 4], true)
        ) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('email_transport_error_configuration')], 'encode');
            break;
        }
        
        if (($dataReceived['field'] ?? null) === 'device_pairing_token_lifetime_days') {
            require_once __DIR__ . '/api_device_logic.php';
            try {
                $dataReceived['value'] = (string) apiDeviceValidateLifetime($dataReceived['value'] ?? null);
            } catch (InvalidArgumentException $e) {
                echo prepareExchangedData(['error' => true, 'message' => $lang->get('device_pairing_lifetime_invalid')], 'encode');
                break;
            }
        }

        // Username claim and allowed e-mail domains of a generic OpenID Connect provider
        if (in_array($dataReceived['field'] ?? null, ['oauth2_username_claim', 'oauth2_allowed_email_domains'], true)) {
            require_once __DIR__ . '/oauth2_username_claim_logic.php';
            try {
                $dataReceived['value'] = tpOauth2UsernameSettingValue(
                    (string) $dataReceived['field'],
                    $dataReceived['value'] ?? null,
                    $SETTINGS
                );
            } catch (InvalidArgumentException $e) {
                echo prepareExchangedData(['error' => true, 'message' => $lang->get($e->getMessage())], 'encode');
                break;
            }
        }

        // Maintenance task schedules are read by the command-line scheduler
        require_once __DIR__ . '/maintenance_task_schedule.php';
        if (in_array($dataReceived['field'] ?? null, maintenanceTaskSettingNames(), true)
            && maintenanceTaskScheduleIsAcceptable($dataReceived['value'] ?? null) === false
        ) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('task_schedule_invalid')], 'encode');
            break;
        }

        // Validate destructive retention policy before generic HTML sanitization
        // can coerce arrays, booleans or floats into a different value.
        if (($dataReceived['field'] ?? null) === 'secure_send_audit_retention_days') {
            require_once __DIR__ . '/secure_send_retention.php';
            try {
                $dataReceived['value'] = (string) secureSendAuditRetentionDays($dataReceived['value'] ?? null);
            } catch (InvalidArgumentException $e) {
                echo prepareExchangedData(['error' => true, 'message' => $lang->get('secure_send_audit_retention_invalid')], 'encode');
                break;
            }
        }

        // prepare data
        // HTML special characters are escaped; accented letters are kept as typed, not stored
        // as named entities (FILTER_SANITIZE_FULL_SPECIAL_CHARS turned "é" into "&eacute;").
        require_once __DIR__ . '/setting_value_logic.php';
        $post_value = tpEncodeSettingValue($dataReceived['value']);
        $post_field = filter_var($dataReceived['field'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $post_translate = isset($dataReceived['translate']) === true ? filter_var($dataReceived['translate'], FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '';

        if ($post_field === 'otv_subdomain') {
            require_once __DIR__ . '/secure_send_url.php';
            $post_value = trim($post_value);
            try {
                if ($post_value !== '') {
                    secureSendBaseUrl(array_replace($SETTINGS, ['otv_subdomain' => $post_value]), true);
                }
            } catch (InvalidArgumentException $e) {
                echo prepareExchangedData(['error' => true, 'message' => $lang->get('secure_send_invalid_public_url')], 'encode');
                break;
            }
        }

        if (in_array($post_field, ['nb_bad_authentication', 'nb_bad_authentication_by_ip', 'api_rate_limit_per_minute'], true) === true) {
            $post_value = (string) max(0, (int) $post_value);
        }
        // Offline synchronization window. 0 means no limit; a negative value is meaningless.
        if ($post_field === 'offline_sync_window_days') {
            $post_value = (string) max(0, (int) $post_value);
        }
        // Offline vault of the browser extension: the same bounds the policy publishes.
        if ($post_field === 'offline_vault_max_retention_days') {
            require_once __DIR__ . '/offline_vault_api_logic.php';
            $post_value = (string) offlineVaultRetentionDays($post_value);
        }
        if ($post_field === 'offline_vault_min_sync_minutes') {
            require_once __DIR__ . '/offline_vault_api_logic.php';
            $post_value = (string) offlineVaultMinSyncMinutes($post_value);
        }
        if ($post_field === 'bruteforce_lock_duration') {
            $intValue = (int) $post_value;
            $post_value = (string) max(1, $intValue === 0 ? 10 : $intValue);
        }
        if ($post_field === 'secure_send_max_views') {
            $post_value = (string) max(1, (int) $post_value);
        }
        if ($post_field === 'public_entity_name') {
            $post_value = htmlspecialchars(
                brandingPublicEntityName((string) $post_value),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
        }
        // Quick access panel: keep the list short enough to stay scannable and
        // never larger than the history kept per user.
        if ($post_field === 'max_latest_items') {
            $post_value = (string) min(QUICK_ACCESS_HISTORY_SIZE, max(1, (int) $post_value));
        }
        // Background handler drain window: same bounds as drainTaskPool().
        if ($post_field === 'tasks_max_drain_time') {
            $post_value = (string) min(3600, max(10, (int) $post_value));
        }
        if ($post_field === 'lapr_endpoint_check_interval_minutes') {
            $post_value = (string) min(525600, max(5, (int) $post_value));
        }
        // Every background task is run by it, and the crontab holds it
        if ($post_field === 'cli_php_binary_path') {
            $post_value = trim($post_value);
            if ($post_value !== '' && phpBinaryIsAcceptable($post_value, phpBinaryFoldersKeptOut($SETTINGS, TEAMPASS_ROOT)) === false) {
                echo prepareExchangedData(['error' => true, 'message' => $lang->get('pilot_php_refused')], 'encode');
                break;
            }
        }
        // Sign-in passkeys: 0 disabled, 1 second factor, 2 passwordless
        if ($post_field === 'webauthn_login_mode') {
            $post_value = (string) min(2, max(0, (int) $post_value));
        }
        // Rights of users holding several roles: anything but 'permissive' is the restrictive default
        if ($post_field === 'roles_access_resolution') {
            $post_value = roleAccessNormalizeMode($post_value);
        }
        // Relying party ID: the host of the TeamPass URL or a parent domain of it. Any other value
        // would be ignored until the URL changes, then suddenly orphan every sign-in passkey.
        if ($post_field === 'webauthn_rp_id') {
            require_once __DIR__ . '/webauthn_login_logic.php';
            $post_value = strtolower(trim(html_entity_decode((string) $post_value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $teampassHost = webauthnLoginHostOf((string) ($SETTINGS['cpassman_url'] ?? ''));
            if ($post_value !== '' && webauthnLoginRpIdIsValidFor($post_value, $teampassHost) === false) {
                echo prepareExchangedData(
                    [
                        'error' => true,
                        // Shown as text (escapeHtml in admin.js.php)
                        'message' => sprintf($lang->get('webauthn_rp_id_invalid'), $teampassHost),
                    ],
                    'encode'
                );
                break;
            }
        }
        // Storage folders: uploads are written there, so they must stay out of the web root
        // where the web server would serve and execute them (GHSA-988j-pf6f-2m2r).
        if (in_array($post_field, storageFolderSettingNames(), true) === true
            && storageFolderIsInsideWebRoot((string) $post_value, TEAMPASS_ROOT . '/public') === true
        ) {
            echo prepareExchangedData(
                [
                    'error' => true,
                    // Shown as text (escapeHtml in admin.js.php)
                    'message' => $lang->get('admin_storage_folder_inside_web_root'),
                ],
                'encode'
            );
            break;
        }

        require_once 'main.functions.php';

        // Credentials are taken as typed, never HTML-encoded: they are not rendered back into a
        // page. They are stored encrypted with the instance key, and a blank value keeps the
        // stored one because the settings pages no longer send it to the browser.
        $postFieldIsSecret = in_array($post_field, tpSecretSettingNames(), true);
        if ($postFieldIsSecret === true) {
            $clearSecret = is_string($dataReceived['value'] ?? null) === true ? $dataReceived['value'] : '';
            if ($clearSecret === '') {
                echo prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => '',
                    ),
                    'encode'
                );
                break;
            }

            $encryptedSecret = cryption($clearSecret, '', 'encrypt', $SETTINGS);
            unset($clearSecret);
            if (($encryptedSecret['error'] ?? false) !== false || (string) ($encryptedSecret['string'] ?? '') === '') {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error'),
                    ),
                    'encode'
                );
                break;
            }
            $post_value = (string) $encryptedSecret['string'];
        }

        // In case of backup script key, then normalize, archive the previous state and encrypt it.
        if ($post_field === 'bck_script_passkey') {
            require_once 'backup.functions.php';

            $clearBackupScriptPasskey = trim((string) $post_value);
            if ($clearBackupScriptPasskey === '') {
                $clearBackupScriptPasskey = tpGenerateBackupScriptPasskey();
            }

            $storedBackupScriptPasskey = tpStoreBackupScriptPasskey($clearBackupScriptPasskey, $SETTINGS, true);
            if (!empty($storedBackupScriptPasskey['success'])) {
                $post_value = (string) $storedBackupScriptPasskey['encrypted_key'];
            } else {
                $fallbackEncryptedBackupScriptPasskey = cryption(
                    $clearBackupScriptPasskey,
                    '',
                    'encrypt',
                    $SETTINGS
                )['string'];

                $post_value = $fallbackEncryptedBackupScriptPasskey !== ''
                    ? $fallbackEncryptedBackupScriptPasskey
                    : $clearBackupScriptPasskey;
            }
        }

        $guardMfa = in_array($post_field, ADMIN_MFA_SETTINGS, true);
        if ($guardMfa) {
            DB::startTransaction();
            $refusal = adminMfaRefusal(
                [$post_field => (string) $post_value],
                (int) $session->get('user-id'),
                ($dataReceived['confirm_mfa'] ?? false) === true
            );
            if ($refusal !== '') {
                DB::rollback();
                echo prepareExchangedData([
                    'error' => true,
                    'message' => $lang->get($refusal),
                    'confirm_mfa' => $refusal === 'mfa_admin_confirm',
                ], 'encode');
                break;
            }
        }

        $timestamp = time();

        // Check if setting is already in DB. If NO then insert, if YES then update.
        $data = DB::query(
            'SELECT * FROM ' . prefixTable('misc') . '
            WHERE type = %s AND intitule = %s',
            'admin',
            $post_field
        );
        $counter = DB::count();
        if ($counter === 0) {
            DB::insert(
                prefixTable('misc'),
                array_merge(
                    array(
                        'valeur' => $post_value,
                        'type' => 'admin',
                        'intitule' => $post_field,
                        'created_at' => $timestamp,
                    ),
                    $postFieldIsSecret === true ? array('is_encrypted' => 1) : array()
                )
            );
            // in case of stats enabled, add the actual time
            if ($post_field === 'send_stats') {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'valeur' => $timestamp,
                        'type' => 'admin',
                        'intitule' => $post_field . '_time',
                        'updated_at' => $timestamp,
                    )
                );
            }
        } else {
            // Update DB settings
            DB::update(
                prefixTable('misc'),
                array_merge(
                    array(
                        'valeur' => $post_value,
                        'updated_at' => $timestamp,
                    ),
                    $postFieldIsSecret === true ? array('is_encrypted' => 1) : array()
                ),
                'type = %s AND intitule = %s',
                'admin',
                $post_field
            );

            // in case of stats enabled, update the actual time
            if ($post_field === 'send_stats') {
                // Check if previous time exists, if not them insert this value in DB
                DB::query(
                    'SELECT * FROM ' . prefixTable('misc') . '
                    WHERE type = %s AND intitule = %s',
                    'admin',
                    $post_field . '_time'
                );
                $counter = DB::count();
                if ($counter === 0) {
                    DB::insert(
                        prefixTable('misc'),
                        array(
                            'valeur' => 0,
                            'type' => 'admin',
                            'intitule' => $post_field . '_time',
                            'created_at' => $timestamp,
                        )
                    );
                } else {
                    DB::update(
                        prefixTable('misc'),
                        array(
                            'valeur' => 0,
                            'updated_at' => $timestamp,
                        ),
                        'type = %s AND intitule = %s',
                        'admin',
                        $post_field . '_time'
                    );
                }
            }
        }

        if ($post_field === 'enable_local_password_recovery') {
            $legacyField = 'disable_show_forgot_pwd_link';
            $legacyValue = (string) ((int) $post_value === 1 ? 0 : 1);
            $legacyExists = DB::queryFirstField(
                'SELECT COUNT(*)
                FROM ' . prefixTable('misc') . '
                WHERE type = %s AND intitule = %s',
                'admin',
                $legacyField
            );

            if ((int) $legacyExists === 0) {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'valeur' => $legacyValue,
                        'type' => 'admin',
                        'intitule' => $legacyField,
                        'created_at' => $timestamp,
                    )
                );
            } else {
                DB::update(
                    prefixTable('misc'),
                    array(
                        'valeur' => $legacyValue,
                        'updated_at' => $timestamp,
                    ),
                    'type = %s AND intitule = %s',
                    'admin',
                    $legacyField
                );
            }
        }

        // A disabled LAPR module must not leave interactive or scheduled work
        // waiting to run later. Pending tasks are completed with a neutral,
        // explicit result; a worker already running performs its own fresh
        // switch check immediately before any remote password mutation.
        if ($post_field === 'lapr_enabled' && (int) $post_value !== 1) {
            DB::update(
                prefixTable('background_tasks'),
                [
                    'is_in_progress' => -1,
                    'finished_at' => $timestamp,
                    'updated_at' => $timestamp,
                    // Closed without ever running: not a success, not a failure.
                    // 'failed' would raise a LAPR Health alert for an administrator
                    // action, 'completed' would show up as a success on the Tasks page.
                    'status' => 'cancelled',
                    'output' => json_encode([
                        'success' => false,
                        'error_code' => 'ERR_LAPR_DISABLED',
                        'message' => 'LAPR_DISABLED',
                    ], JSON_UNESCAPED_SLASHES),
                ],
                'process_type IN %ls
                 AND is_in_progress = 0
                 AND (finished_at IS NULL OR finished_at = %s OR finished_at = %s)',
                ['lapr_ssh_test', 'lapr_discover', 'lapr_rotation'],
                '',
                '0'
            );
        }

        // Requiring PRF refuses the copies of a private key the server opens alone: those made
        // before are deleted, not merely refused. Their passkeys stay second factors.
        if ($post_field === 'webauthn_login_require_prf' && (int) $post_value === 1) {
            require_once __DIR__ . '/webauthn_login.functions.php';
            webauthnLoginDropServerCopies($SETTINGS);
        }

        // What the setting held, so that an administrator can tell what changed
        pilotJournal(
            bin2hex(random_bytes(16)),
            (int) $session->get('user-id'),
            'settings',
            '',
            (string) $post_field,
            isset($data[0]['valeur']) ? (string) $data[0]['valeur'] : null,
            (string) $post_value
        );

        if ($guardMfa) {
            DB::commit();
        }

        // Keep local settings array aligned with the saved value
        $SETTINGS[$post_field] = $post_value;
        if (in_array($post_field, ['cpassman_url', 'cpassman_dir', 'path_to_files_folder', 'path_to_upload_folder'], true)) {
            require_once __DIR__ . '/recovery_package_state.functions.php';
            tpRecoveryPackageSettingsChanged($SETTINGS);
        }
        if ($post_field === 'enable_local_password_recovery') {
            $SETTINGS['disable_show_forgot_pwd_link'] = (string) ((int) $post_value === 1 ? 0 : 1);
        }

        // Silent default save of browser extension FQDN on first API activation
        if ($post_field === 'api' && (int) $post_value === 1) {
            $currentBrowserExtensionFqdn = isset($SETTINGS['browser_extension_fqdn']) === true
                ? trim((string) $SETTINGS['browser_extension_fqdn'])
                : '';

            if ($currentBrowserExtensionFqdn === '') {
                $cpassmanUrl = isset($SETTINGS['cpassman_url']) === true
                    ? trim((string) $SETTINGS['cpassman_url'])
                    : '';

                if ($cpassmanUrl === '') {
                    $detectedBrowserExtensionFqdn = 'localhost';
                } else {
                    if (strpos($cpassmanUrl, 'http') !== 0 && strpos($cpassmanUrl, '//') !== 0) {
                        $cpassmanUrl = 'http://' . $cpassmanUrl;
                    }

                    $parsedUrl = parse_url($cpassmanUrl);
                    $host = isset($parsedUrl['host']) === true
                        ? strtolower(trim((string) $parsedUrl['host'], '.'))
                        : 'localhost';

                    // Same localhost behaviour as pages/api.php
                    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) === true) {
                        $path = isset($parsedUrl['path']) === true
                            ? trim((string) $parsedUrl['path'], '/')
                            : '';

                        if ($path !== '') {
                            $segments = explode('/', $path);
                            if (
                                $segments[0] !== ''
                                && strpos((string) $segments[0], '.php') === false
                            ) {
                                $host = (string) $segments[0];
                            }
                        }
                    }

                    $detectedBrowserExtensionFqdn = $host;
                }

                // Sanitize before storage
                $detectedBrowserExtensionFqdn = htmlspecialchars(
                    $detectedBrowserExtensionFqdn,
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );

                $fqdnRow = DB::queryFirstRow(
                    'SELECT valeur
                    FROM ' . prefixTable('misc') . '
                    WHERE type = %s AND intitule = %s',
                    'admin',
                    'browser_extension_fqdn'
                );

                if ($fqdnRow === null) {
                    DB::insert(
                        prefixTable('misc'),
                        array(
                            'type' => 'admin',
                            'intitule' => 'browser_extension_fqdn',
                            'valeur' => $detectedBrowserExtensionFqdn,
                            'created_at' => $timestamp,
                        )
                    );
                    $SETTINGS['browser_extension_fqdn'] = $detectedBrowserExtensionFqdn;
                } elseif (trim((string) $fqdnRow['valeur']) === '') {
                    DB::update(
                        prefixTable('misc'),
                        array(
                            'valeur' => $detectedBrowserExtensionFqdn,
                            'updated_at' => $timestamp,
                        ),
                        'type = %s AND intitule = %s',
                        'admin',
                        'browser_extension_fqdn'
                    );
                    $SETTINGS['browser_extension_fqdn'] = $detectedBrowserExtensionFqdn;
                }
            }
        }

        // special Cases
        // cpassman_url needs no csrfp.config.php rewrite: public/index.php derives
        // csrfProtector::$config['jsUrl'] from the request on every page load.
        if ($post_field === 'restricted_to_input' && (int) $post_value === 0) {
            DB::update(
                prefixTable('misc'),
                array(
                    'valeur' => 0,
                    'updated_at' => $timestamp,
                ),
                'type = %s AND intitule = %s',
                'admin',
                'restricted_to_roles'
            );
        }

        // Invalidate APCu settings cache so the next request re-reads from DB
        ConfigManager::invalidateCache();

        // The cached trees carry the read-only flags, which depend on the multi-role rule. Drop them
        // after the settings cache, or a tree rebuilt in between would keep the former rule.
        if ($post_field === 'roles_access_resolution') {
            invalidateUserFolderCache(DB::queryFirstColumn('SELECT user_id FROM ' . prefixTable('cache_tree')));
            DB::update(
                prefixTable('misc'),
                array(
                    'valeur' => time(),
                    'updated_at' => time(),
                ),
                'type = %s AND intitule = %s',
                'timestamp',
                'last_folder_change'
            );
        }

        // Encrypt data to return
        echo prepareExchangedData(
            array(
                'error' => false,
                'misc' => $counter . ' ; ' . ($SETTINGS[$post_field] ?? $post_value),
                'message' => empty($post_translate) === false ? $lang->get($post_translate) : '',
            ),
            'encode'
        );
        break;

    case 'get_values_for_statistics':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Encrypt data to return
        echo prepareExchangedData(
            getStatisticsData($SETTINGS),
            'encode'
        );

        break;



case 'get_operational_statistics':
    // Check KEY and rights
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }

    // We want to avoid throwing a 500 on any unexpected DB/runtime error.
    // Return a readable message to the admin UI and log details in a temp file.
    try {
        // decrypt and retrieve data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );

        // Some callers may send JSON string; normalize to array.
        if (is_string($dataReceived) === true) {
            $tmp = json_decode($dataReceived, true);
            if (is_array($tmp) === true) {
                $dataReceived = $tmp;
            }
        }

        if (is_array($dataReceived) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('ops_stats_bad_request'),
                ),
                'encode'
            );
            break;
        }

        $period = isset($dataReceived['period']) ? (string) $dataReceived['period'] : '24h';
        if (in_array($period, array('24h', 'current_week', 'current_month', '7d', '30d', '90d'), true) === false) {
            $period = '24h';
        }

        $includePersonal = isset($dataReceived['include_personal']) ? (int) $dataReceived['include_personal'] : 1;
        $includeApi = isset($dataReceived['include_api']) ? (int) $dataReceived['include_api'] : 1;

        $topUsersLimit = 5;
        $topRolesLimit = isset($dataReceived['top_roles_limit']) ? (int) $dataReceived['top_roles_limit'] : 15;
        $topItemsLimit = isset($dataReceived['top_items_limit']) ? (int) $dataReceived['top_items_limit'] : 20;

        // hard limits (safety)
        $topRolesLimit = min(max($topRolesLimit, 5), 50);
        $topItemsLimit = min(max($topItemsLimit, 5), 50);

        // Period range and chart granularity. Calendar periods are resolved in the timezone
        // already applied at the top of this file.
        $nowTs = time();
        $periodRange = opsStatsResolvePeriodRange($period, $nowTs);
        $fromTs = $periodRange['from'];
        $granularity = $periodRange['granularity'];

        // Common filters (do not assume deleted_at is always filled)
        $usersNotDeletedSql = "(u.deleted_at IS NULL OR u.deleted_at = '' OR u.deleted_at = '0')";
        $systemUserIds = implode(
            ',',
            array_map('intval', array(TP_USER_ID, OTV_USER_ID, API_USER_ID, SSH_USER_ID))
        );
        $usersOperationalSql = "{$usersNotDeletedSql} AND u.id NOT IN ({$systemUserIds})";
        $itemsNotDeletedSql = "(i.deleted_at IS NULL OR i.deleted_at = '' OR i.deleted_at = '0')";

        // Marker for API logs
        $tpApiLike = '%tp_src=api%';
        $tpImportLike = '%at_import%';
        $hibpIntervalDays = max(1, (int) ($SETTINGS['hibp_check_interval_days'] ?? 7));
        $hibpStaleTs = $nowTs - ($hibpIntervalDays * 24 * 3600);

        $passwordHealthSql = securityPasswordHealthSql();
        $flagWeakSql = $passwordHealthSql['weak'];
        $flagUnassessedSql = $passwordHealthSql['unassessed'];
        $passwordNonEmptySql = "(NOT (COALESCE(i.pw, '') = ''"
            . " AND (i.pw_len IS NULL OR CAST(i.pw_len AS SIGNED) = 0)))";
        $passwordMinLength = securityPostureMinPasswordLength();
        // Indexed by complexity level; -1 is the "never assessed" bucket.
        $complexityLabels = array(
            -1 => $lang->get('ops_label_unknown'),
            (int) TP_PW_STRENGTH_1 => $lang->get('complex_level1'),
            (int) TP_PW_STRENGTH_2 => $lang->get('complex_level2'),
            (int) TP_PW_STRENGTH_3 => $lang->get('complex_level3'),
            (int) TP_PW_STRENGTH_4 => $lang->get('complex_level4'),
            (int) TP_PW_STRENGTH_5 => $lang->get('complex_level5'),
        );

        // ---- USERS (inventory / status)
        $totalUsers = intval(DB::queryFirstField(
            "SELECT COUNT(*) FROM " . prefixTable('users') . " u WHERE {$usersOperationalSql}"
        ));
        $disabledUsers = intval(DB::queryFirstField(
            "SELECT COUNT(*) FROM " . prefixTable('users') . " u WHERE {$usersOperationalSql} AND u.disabled = 1"
        ));
        $enabledUsers = max(0, $totalUsers - $disabledUsers);

        // Users active in period (based on items logs + connections)
        $activeUsers = intval(DB::queryFirstField(
            "SELECT COUNT(DISTINCT t.user_id) AS c
            FROM (
                SELECT li.id_user AS user_id
                FROM " . prefixTable('log_items') . " li
                INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
                WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
                  AND {$itemsNotDeletedSql}
                  AND (%i = 1 OR i.perso = 0)
                  AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
                UNION
                SELECT CAST(ls.qui AS UNSIGNED) AS user_id
                FROM " . prefixTable('log_system') . " ls
                WHERE ls.type = 'user_connection'
                  AND CAST(ls.date AS UNSIGNED) BETWEEN %i AND %i
                  AND (%i = 1 OR ls.field_1 IS NULL OR (ls.field_1 <> 'api' AND ls.field_1 NOT LIKE %s))
            ) t
            INNER JOIN " . prefixTable('users') . " u ON (u.id = t.user_id)
            WHERE {$usersOperationalSql} AND u.disabled = 0",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike,
            $fromTs,
            $nowTs,
            $includeApi,
            $tpApiLike
        ));
        $inactiveUsers = max(0, $enabledUsers - $activeUsers);

        // Connections web vs api (filtered depending on include_api)
        $connections = DB::queryFirstRow(
            "SELECT
                SUM(CASE WHEN is_api = 1 THEN 1 ELSE 0 END) AS api,
                SUM(CASE WHEN is_api = 1 THEN 0 ELSE 1 END) AS web,
                COUNT(*) AS total
            FROM (
                SELECT CASE WHEN (ls.field_1 = 'api' OR ls.field_1 LIKE %s) THEN 1 ELSE 0 END AS is_api
                FROM " . prefixTable('log_system') . " ls
                WHERE ls.type = 'user_connection'
                  AND CAST(ls.date AS UNSIGNED) BETWEEN %i AND %i
                  AND (%i = 1 OR ls.field_1 IS NULL OR (ls.field_1 <> 'api' AND ls.field_1 NOT LIKE %s))
            ) x",
            $tpApiLike,
            $fromTs,
            $nowTs,
            $includeApi,
            $tpApiLike
        );

        // Actions totals (items)
        $actions = DB::queryFirstRow(
            "SELECT
                SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END) AS views,
                SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END) AS copies,
                SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END) AS pw_shown,
                SUM(CASE WHEN li.action = 'at_creation' THEN 1 ELSE 0 END) AS created,
                SUM(CASE WHEN li.action = 'at_modification' THEN 1 ELSE 0 END) AS modified,
                SUM(CASE WHEN li.action = 'at_shown' AND li.raison LIKE %s THEN 1 ELSE 0 END) AS api_views
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)",
            $tpApiLike,
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike
        );

        // Time series (activity)
        if ($granularity === 'hour') {
            $groupExpr = "CONCAT(DATE(FROM_UNIXTIME(CAST(li.date AS UNSIGNED))), ' ', LPAD(HOUR(FROM_UNIXTIME(CAST(li.date AS UNSIGNED))), 2, '0'), ':00')";
        } else {
            $groupExpr = "DATE(FROM_UNIXTIME(CAST(li.date AS UNSIGNED)))";
        }

        $seriesRows = DB::query(
            "SELECT
                {$groupExpr} AS g,
                SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END) AS views,
                SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END) AS copies,
                SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END) AS pw_shown,
                SUM(CASE WHEN li.action = 'at_creation' THEN 1 ELSE 0 END) AS created
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
            GROUP BY g
            ORDER BY g ASC",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike
        );

        $series = array('labels' => array(), 'views' => array(), 'copies' => array(), 'pw_shown' => array(), 'created' => array());
        foreach ($seriesRows as $r) {
            $series['labels'][] = strval($r['g']);
            $series['views'][] = intval($r['views']);
            $series['copies'][] = intval($r['copies']);
            $series['pw_shown'][] = intval($r['pw_shown']);
            $series['created'][] = intval($r['created']);
        }

        // User rankings. Aggregate once, then build true top-five lists for each activity metric.
        $userActivityRows = DB::query(
            "SELECT
                u.id,
                u.login,
                u.name,
                u.lastname,
                SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END) AS views,
                SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END) AS copies,
                SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END) AS pw_shown,
                SUM(CASE WHEN li.action = 'at_creation' THEN 1 ELSE 0 END) AS created,
                SUM(CASE WHEN li.action = 'at_modification' THEN 1 ELSE 0 END) AS modified,
                COUNT(DISTINCT li.id_item) AS items_unique,
                COUNT(DISTINCT i.id_tree) AS folders_unique,
                MAX(CAST(li.date AS UNSIGNED)) AS last_activity,
                SUM(CASE WHEN li.action = 'at_shown' AND li.raison LIKE %s THEN 1 ELSE 0 END) AS api_views,
                (
                    SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END)
                    + (3 * SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END))
                    + (2 * SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END))
                    + SUM(CASE WHEN li.action = 'at_creation' THEN 1 ELSE 0 END)
                    + SUM(CASE WHEN li.action = 'at_modification' THEN 1 ELSE 0 END)
                ) AS score,
                SUM(CASE WHEN li.action IN (
                    'at_password_copied',
                    'at_copy',
                    'at_password_shown',
                    'at_password_shown_edit_form'
                ) THEN 1 ELSE 0 END) AS password_actions,
                SUM(CASE WHEN li.action IN (
                    'at_shown',
                    'at_password_copied',
                    'at_copy',
                    'at_password_shown',
                    'at_password_shown_edit_form',
                    'at_creation',
                    'at_modification'
                ) THEN 1 ELSE 0 END) AS activity_total
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('users') . " u ON (u.id = li.id_user)
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$usersOperationalSql}
              AND u.disabled = 0
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
            GROUP BY u.id, u.login, u.name, u.lastname
            HAVING activity_total > 0
            ORDER BY activity_total DESC, last_activity DESC
            LIMIT %i",
            $tpApiLike,
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike,
            OPS_STATS_RANKING_CANDIDATES
        );
        $userRankings = array(
            'overall' => opsStatsBuildUserRanking($userActivityRows, 'activity_total', $topUsersLimit),
            'views' => opsStatsBuildUserRanking($userActivityRows, 'views', $topUsersLimit),
            'created' => opsStatsBuildUserRanking($userActivityRows, 'created', $topUsersLimit),
            'modified' => opsStatsBuildUserRanking($userActivityRows, 'modified', $topUsersLimit),
            'password_actions' => opsStatsBuildUserRanking($userActivityRows, 'password_actions', $topUsersLimit),
        );
        $topUsers = $userRankings['overall'];

        // Independent audit history: personal-item/API filters cannot reconstruct provenance.
        require_once __DIR__ . '/secure_send_statistics.php';
        $secureSendStatistics = secureSendBuildOperationalStatistics(
            $fromTs,
            $nowTs,
            $SETTINGS,
            array(TP_USER_ID, OTV_USER_ID, API_USER_ID, SSH_USER_ID)
        );

        // Current usable links are independent of the selected activity period.
        $secureSendActive = ['enabled' => (int) ($SETTINGS['otv_is_enabled'] ?? 0) === 1, 'count' => null];
        if ($secureSendActive['enabled']) {
            try {
                require_once __DIR__ . '/secure_send_active.php';
                $secureSendActive['count'] = secureSendCountActiveLinks($SETTINGS, null, null, $nowTs);
            } catch (Throwable $e) {
                error_log('TEAMPASS Secure Send active count failed (' . get_class($e) . ')');
            }
        }

        // ---- ROLES
        $rolesTotal = intval(DB::queryFirstField("SELECT COUNT(*) FROM " . prefixTable('roles_title')));

        // Users total per role (excluding deleted users and service accounts)
        $roleUsersTotalRows = DB::query(
            "SELECT ur.role_id, COUNT(DISTINCT ur.user_id) AS c
             FROM " . prefixTable('users_roles') . " ur
             INNER JOIN " . prefixTable('users') . " u ON (u.id = ur.user_id)
             WHERE {$usersOperationalSql}
             GROUP BY ur.role_id"
        );
        $roleUsersTotal = array();
        foreach ($roleUsersTotalRows as $r) {
            $roleUsersTotal[intval($r['role_id'])] = intval($r['c']);
        }

        // Items accessible per role (nested set inheritance) - roles only apply to shared items
        $roleItemsAccessibleRows = DB::query(
            "SELECT rv.role_id, COUNT(DISTINCT i.id) AS c
             FROM " . prefixTable('roles_values') . " rv
             INNER JOIN " . prefixTable('nested_tree') . " rf ON (rf.id = rv.folder_id)
             INNER JOIN " . prefixTable('nested_tree') . " itf ON (itf.nleft BETWEEN rf.nleft AND rf.nright)
             INNER JOIN " . prefixTable('items') . " i ON (CAST(i.id_tree AS UNSIGNED) = itf.id)
             WHERE {$itemsNotDeletedSql}
               AND i.perso = 0
             GROUP BY rv.role_id"
        );
        $roleItemsAccessible = array();
        foreach ($roleItemsAccessibleRows as $r) {
            $roleItemsAccessible[intval($r['role_id'])] = intval($r['c']);
        }

        // Activity per role (based on user membership; folder access is evaluated separately)
        $topRoles = DB::query(
            "SELECT
                ur.role_id,
                rt.title,
                COUNT(DISTINCT li.id_user) AS users_active,
                SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END) AS views,
                SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END) AS copies,
                SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END) AS pw_shown,
                COUNT(DISTINCT li.id_item) AS items_unique,
                MAX(CAST(li.date AS UNSIGNED)) AS last_activity,
                (
                    SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END)
                    + (3 * SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END))
                    + (2 * SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END))
                ) AS score
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            INNER JOIN " . prefixTable('users_roles') . " ur ON (ur.user_id = li.id_user)
            INNER JOIN " . prefixTable('roles_title') . " rt ON (rt.id = ur.role_id)
            INNER JOIN " . prefixTable('users') . " u ON (u.id = li.id_user)
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$usersOperationalSql}
              AND u.disabled = 0
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
            GROUP BY ur.role_id, rt.title
            ORDER BY score DESC, last_activity DESC
            LIMIT %i",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike,
            $topRolesLimit
        );

        $rolesActive = count($topRoles);

        // Global KPIs for roles tab (distinct users/items across role membership)
        $rolesKpis = DB::queryFirstRow(
            "SELECT
                COUNT(DISTINCT li.id_user) AS users_active,
                COUNT(DISTINCT li.id_item) AS items_unique
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            INNER JOIN " . prefixTable('users_roles') . " ur ON (ur.user_id = li.id_user)
            INNER JOIN " . prefixTable('users') . " u ON (u.id = li.id_user)
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$usersOperationalSql}
              AND u.disabled = 0
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike
        );


        // Enrich roles rows
        foreach ($topRoles as $k => $r) {
            $rid = intval($r['role_id']);
            $topRoles[$k]['items_accessible'] = isset($roleItemsAccessible[$rid]) ? (int) $roleItemsAccessible[$rid] : 0;
            $topRoles[$k]['users_total'] = isset($roleUsersTotal[$rid]) ? (int) $roleUsersTotal[$rid] : 0;
        }

        // ---- ITEMS (inventory)
        $stale90Ts = $nowTs - (90 * 24 * 3600);
        $itemsInventory = DB::queryFirstRow(
            "SELECT
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) THEN 1 ELSE 0 END) AS total_active,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND i.perso = 1 AND %i = 1 THEN 1 ELSE 0 END) AS personal_active,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND i.perso = 0 THEN 1 ELSE 0 END) AS shared_active,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.inactif = 1 THEN 1 ELSE 0 END) AS inactive_active,
                SUM(CASE WHEN ({$itemsNotDeletedSql}) THEN 0 ELSE 1 END) AS deleted,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.restricted_to IS NOT NULL AND i.restricted_to <> '' THEN 1 ELSE 0 END) AS restricted,
                AVG(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.complexity_level IS NOT NULL AND i.complexity_level <> '' AND i.complexity_level <> '-1' THEN CAST(i.complexity_level AS SIGNED) ELSE NULL END) AS avg_complexity,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND (i.complexity_level IS NULL OR i.complexity_level = '' OR i.complexity_level = '-1') THEN 1 ELSE 0 END) AS unknown_complexity,
                AVG(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.pw_len > 0 THEN i.pw_len ELSE NULL END) AS avg_pw_len,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND CAST(i.updated_at AS UNSIGNED) > 0 AND CAST(i.updated_at AS UNSIGNED) < %i THEN 1 ELSE 0 END) AS stale_90
            FROM " . prefixTable('items') . " i",
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $stale90Ts
        );

        // ---- ITEMS (password health, aligned with Security Posture)
        $passwordSecurityRow = DB::queryFirstRow(
            "SELECT
                COUNT(DISTINCT CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0)
                    AND {$passwordNonEmptySql}
                    AND {$flagUnassessedSql} = 1
                    THEN i.id ELSE NULL END) AS unknown,
                COUNT(DISTINCT CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0)
                    AND {$passwordNonEmptySql}
                    AND {$flagUnassessedSql} = 0
                    THEN i.id ELSE NULL END) AS assessed_total,
                COUNT(DISTINCT CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0)
                    AND {$passwordNonEmptySql}
                    AND {$flagUnassessedSql} = 0
                    AND {$flagWeakSql} = 0
                    THEN i.id ELSE NULL END) AS compliant,
                COUNT(DISTINCT CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0)
                    AND {$flagWeakSql} = 1
                    THEN i.id ELSE NULL END) AS non_compliant
            FROM " . prefixTable('items') . " i",
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal
        );

        $pwAssessedTotal = intval($passwordSecurityRow['assessed_total'] ?? 0);
        $pwCompliant = intval($passwordSecurityRow['compliant'] ?? 0);
        $pwUnknown = intval($passwordSecurityRow['unknown'] ?? 0);
        $pwNonCompliant = intval($passwordSecurityRow['non_compliant'] ?? 0);
        $pwSecureScore = $pwAssessedTotal > 0 ? (int) round(($pwCompliant / $pwAssessedTotal) * 100) : null;
        if ($pwSecureScore !== null) {
            $pwSecureScore = min(max($pwSecureScore, 0), 100);
        }

        // Complexity distribution (for chart)
        $complexityDist = DB::query(
            "SELECT i.complexity_level, COUNT(*) AS c
             FROM " . prefixTable('items') . " i
             WHERE {$itemsNotDeletedSql}
               AND (%i = 1 OR i.perso = 0)
             GROUP BY i.complexity_level
             ORDER BY CAST(i.complexity_level AS SIGNED) ASC",
            $includePersonal
        );
        $complexity = opsStatsFormatComplexityDistribution($complexityDist, $complexityLabels);

        // Created items in selected period. Password quality reflects current item metadata.
        $createdItems = DB::queryFirstRow(
            "SELECT
                COUNT(DISTINCT i.id) AS total,
                COUNT(DISTINCT CASE WHEN li.raison LIKE %s AND li.raison NOT LIKE %s THEN i.id ELSE NULL END) AS api,
                COUNT(DISTINCT CASE WHEN li.raison IS NULL OR (li.raison NOT LIKE %s AND li.raison NOT LIKE %s) THEN i.id ELSE NULL END) AS web,
                COUNT(DISTINCT CASE WHEN li.raison LIKE %s THEN i.id ELSE NULL END) AS imported,
                COUNT(DISTINCT CASE WHEN i.perso = 1 THEN i.id ELSE NULL END) AS personal,
                COUNT(DISTINCT CASE WHEN i.perso = 0 THEN i.id ELSE NULL END) AS shared,
                AVG(CASE WHEN i.pw_len > 0 AND i.complexity_level IS NOT NULL AND i.complexity_level <> '' AND i.complexity_level <> '-1' THEN CAST(i.complexity_level AS SIGNED) ELSE NULL END) AS avg_complexity,
                AVG(CASE WHEN i.pw_len > 0 THEN i.pw_len ELSE NULL END) AS avg_pw_len,
                COUNT(DISTINCT CASE WHEN {$passwordNonEmptySql} AND {$flagUnassessedSql} = 1 THEN i.id ELSE NULL END) AS unknown_complexity,
                COUNT(DISTINCT CASE WHEN {$flagWeakSql} = 1 THEN i.id ELSE NULL END) AS weak_complexity,
                COUNT(DISTINCT CASE WHEN i.hibp_status = 2 THEN i.id ELSE NULL END) AS hibp_pwned,
                COUNT(DISTINCT CASE WHEN i.hibp_status = 1 THEN i.id ELSE NULL END) AS hibp_safe,
                COUNT(DISTINCT CASE WHEN i.hibp_status IS NULL OR i.hibp_status = 0 THEN i.id ELSE NULL END) AS hibp_unknown,
                COUNT(DISTINCT CASE WHEN i.hibp_status IN (1, 2)
                    AND (i.hibp_checked_at IS NULL OR i.hibp_checked_at = '' OR CAST(i.hibp_checked_at AS UNSIGNED) < %i)
                    THEN i.id ELSE NULL END) AS hibp_stale
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            WHERE li.action = 'at_creation'
              AND CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)",
            $tpApiLike,
            $tpImportLike,
            $tpApiLike,
            $tpImportLike,
            $tpImportLike,
            $hibpStaleTs,
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike
        );

        $createdComplexityRows = DB::query(
            "SELECT i.complexity_level, COUNT(DISTINCT i.id) AS c
             FROM " . prefixTable('log_items') . " li
             INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
             WHERE li.action = 'at_creation'
               AND CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
               AND {$itemsNotDeletedSql}
               AND (%i = 1 OR i.perso = 0)
               AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
             GROUP BY i.complexity_level
             ORDER BY CAST(i.complexity_level AS SIGNED) ASC",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike
        );
        $createdComplexity = opsStatsFormatComplexityDistribution($createdComplexityRows, $complexityLabels);

        $hibpRow = DB::queryFirstRow(
            "SELECT
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) THEN 1 ELSE 0 END) AS total,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.hibp_status = 1 THEN 1 ELSE 0 END) AS safe,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.hibp_status = 2 THEN 1 ELSE 0 END) AS pwned,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND (i.hibp_status IS NULL OR i.hibp_status = 0) THEN 1 ELSE 0 END) AS unknown,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.hibp_status IN (1, 2)
                    AND (i.hibp_checked_at IS NULL OR i.hibp_checked_at = '' OR CAST(i.hibp_checked_at AS UNSIGNED) < %i)
                    THEN 1 ELSE 0 END) AS stale,
                SUM(CASE WHEN {$itemsNotDeletedSql} AND (%i = 1 OR i.perso = 0) AND i.hibp_status = 2 THEN COALESCE(i.hibp_count, 0) ELSE 0 END) AS pwned_occurrences
            FROM " . prefixTable('items') . " i",
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $includePersonal,
            $hibpStaleTs,
            $includePersonal
        );
        $hibpTotal = intval($hibpRow['total'] ?? 0);
        $hibpSafe = intval($hibpRow['safe'] ?? 0);
        $hibpPwned = intval($hibpRow['pwned'] ?? 0);
        $hibpUnknown = intval($hibpRow['unknown'] ?? 0);
        $hibpKnown = $hibpSafe + $hibpPwned;
        $hibpCoverage = $hibpTotal > 0 ? (int) round(($hibpKnown / $hibpTotal) * 100) : 0;

        // Usage by personal/shared (period)
        $usageByPersoRows = DB::query(
            "SELECT
                i.perso,
                SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END) AS views,
                SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END) AS copies,
                SUM(CASE WHEN li.action IN ('at_password_shown','at_password_shown_edit_form') THEN 1 ELSE 0 END) AS pw_shown
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
            GROUP BY i.perso",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike
        );
        $usageByPerso = array(
            'personal' => array('views' => 0, 'copies' => 0, 'pw_shown' => 0),
            'shared' => array('views' => 0, 'copies' => 0, 'pw_shown' => 0),
        );
        foreach ($usageByPersoRows as $r) {
            if (intval($r['perso']) === 1) {
                $usageByPerso['personal'] = array('views' => intval($r['views']), 'copies' => intval($r['copies']), 'pw_shown' => intval($r['pw_shown']));
            } else {
                $usageByPerso['shared'] = array('views' => intval($r['views']), 'copies' => intval($r['copies']), 'pw_shown' => intval($r['pw_shown']));
            }
        }

        // Top copied items
        $topItemsCopied = DB::query(
            "SELECT
                i.id,
                i.label,
                i.perso,
                nt.title AS folder_title,
                SUM(CASE WHEN li.action IN ('at_password_copied','at_copy') THEN 1 ELSE 0 END) AS copies,
                SUM(CASE WHEN li.action = 'at_shown' THEN 1 ELSE 0 END) AS views,
                COUNT(DISTINCT li.id_user) AS users_unique,
                MAX(CAST(li.date AS UNSIGNED)) AS last_activity
            FROM " . prefixTable('log_items') . " li
            INNER JOIN " . prefixTable('items') . " i ON (i.id = li.id_item)
            LEFT JOIN " . prefixTable('nested_tree') . " nt ON (nt.id = CAST(i.id_tree AS UNSIGNED))
            WHERE CAST(li.date AS UNSIGNED) BETWEEN %i AND %i
              AND li.action IN ('at_password_copied','at_copy','at_shown')
              AND {$itemsNotDeletedSql}
              AND (%i = 1 OR i.perso = 0)
              AND (%i = 1 OR li.raison IS NULL OR li.raison NOT LIKE %s)
            GROUP BY i.id, i.label, i.perso, folder_title
            ORDER BY copies DESC, views DESC, last_activity DESC
            LIMIT %i",
            $fromTs,
            $nowTs,
            $includePersonal,
            $includeApi,
            $tpApiLike,
            $topItemsLimit
        );

        // Loaded here only: the LAPR reporting helpers are ~1400 lines of function
        // definitions that no other admin action needs.
        require_once __DIR__ . '/lapr.functions.php';
        require_once __DIR__ . '/lapr.monitoring.functions.php';

        try {
            $laprStatistics = laprBuildOperationalStatistics(
                $SETTINGS,
                $lang,
                $fromTs,
                $nowTs,
                $granularity
            );
        } catch (Throwable $e) {
            error_log('LAPR operational statistics failed: ' . $e->getMessage());
            $laprStatistics = laprMonitoringEmptySnapshot(
                (int) ($SETTINGS['lapr_enabled'] ?? 0) === 1,
                'query_failed'
            );
            $laprStatistics['error'] = true;
            $laprStatistics['overall']['status'] = 'danger';
            $laprStatistics['overall']['reason'] = 'query_failed';
        }

        // Prepare response
        $response = array(
            'error' => false,
            'secure_send_active' => $secureSendActive,
            'meta' => array(
                'period' => $period,
                'from' => $fromTs,
                'to' => $nowTs,
                'granularity' => $granularity,
                'include_personal' => (int) $includePersonal,
                'include_api' => (int) $includeApi,
            ),
            'users' => array(
                'total_users' => $totalUsers,
                'enabled_users' => $enabledUsers,
                'disabled_users' => $disabledUsers,
                'active_users' => $activeUsers,
                'inactive_users' => $inactiveUsers,
                'connections' => array(
                    'api' => intval($connections['api'] ?? 0),
                    'web' => intval($connections['web'] ?? 0),
                    'total' => intval($connections['total'] ?? 0),
                ),
                'actions' => array(
                    'views' => intval($actions['views'] ?? 0),
                    'copies' => intval($actions['copies'] ?? 0),
                    'pw_shown' => intval($actions['pw_shown'] ?? 0),
                    'created' => intval($actions['created'] ?? 0),
                    'modified' => intval($actions['modified'] ?? 0),
                    'api_views' => intval($actions['api_views'] ?? 0),
                ),
                'series' => $series,
                'top' => $topUsers,
                'rankings' => $userRankings,
                'secure_send' => $secureSendStatistics,
            ),
            'roles' => array(
                'total' => $rolesTotal,
                'active' => $rolesActive,
                'kpis' => array(
                    'users_active' => intval($rolesKpis['users_active'] ?? 0),
                    'items_unique' => intval($rolesKpis['items_unique'] ?? 0),
                ),
                'top' => $topRoles,
            ),
            'items' => array(
                'password_security' => array(
                    'secure_score' => $pwSecureScore,
                    'assessed_total' => $pwAssessedTotal,
                    'compliant' => $pwCompliant,
                    'non_compliant' => $pwNonCompliant,
                    'unknown' => $pwUnknown,
                    'policy' => array(
                        'basis' => 'security_posture',
                        'min_len' => $passwordMinLength,
                        'min_complexity' => TP_PW_STRENGTH_3,
                        // Human label of the threshold, so the page does not display a raw score.
                        'min_complexity_label' => $complexityLabels[(int) TP_PW_STRENGTH_3],
                    ),
                ),
                'inventory' => array(
                    'total_active' => intval($itemsInventory['total_active'] ?? 0),
                    'personal_active' => intval($itemsInventory['personal_active'] ?? 0),
                    'shared_active' => intval($itemsInventory['shared_active'] ?? 0),
                    'inactive_active' => intval($itemsInventory['inactive_active'] ?? 0),
                    'deleted' => intval($itemsInventory['deleted'] ?? 0),
                    'restricted' => intval($itemsInventory['restricted'] ?? 0),
                    'avg_complexity' => ($itemsInventory['avg_complexity'] ?? null) !== null ? round(floatval($itemsInventory['avg_complexity']), 1) : null,
                    'unknown_complexity' => intval($itemsInventory['unknown_complexity'] ?? 0),
                    'avg_pw_len' => ($itemsInventory['avg_pw_len'] ?? null) !== null ? round(floatval($itemsInventory['avg_pw_len']), 1) : null,
                    'stale_90' => intval($itemsInventory['stale_90'] ?? 0),
                ),
                'complexity' => $complexity,
                'created' => array(
                    'total' => intval($createdItems['total'] ?? 0),
                    'web' => intval($createdItems['web'] ?? 0),
                    'api' => intval($createdItems['api'] ?? 0),
                    'imported' => intval($createdItems['imported'] ?? 0),
                    'personal' => intval($createdItems['personal'] ?? 0),
                    'shared' => intval($createdItems['shared'] ?? 0),
                    'avg_complexity' => ($createdItems['avg_complexity'] ?? null) !== null ? round(floatval($createdItems['avg_complexity']), 1) : null,
                    'avg_pw_len' => ($createdItems['avg_pw_len'] ?? null) !== null ? round(floatval($createdItems['avg_pw_len']), 1) : null,
                    'unknown_complexity' => intval($createdItems['unknown_complexity'] ?? 0),
                    'weak_complexity' => intval($createdItems['weak_complexity'] ?? 0),
                    'hibp' => array(
                        'pwned' => intval($createdItems['hibp_pwned'] ?? 0),
                        'safe' => intval($createdItems['hibp_safe'] ?? 0),
                        'unknown' => intval($createdItems['hibp_unknown'] ?? 0),
                        'stale' => intval($createdItems['hibp_stale'] ?? 0),
                    ),
                ),
                'created_complexity' => $createdComplexity,
                'hibp' => array(
                    'enabled' => isset($SETTINGS['hibp_enabled']) ? (int) $SETTINGS['hibp_enabled'] : 0,
                    'interval_days' => $hibpIntervalDays,
                    'total' => $hibpTotal,
                    'safe' => $hibpSafe,
                    'pwned' => $hibpPwned,
                    'unknown' => $hibpUnknown,
                    'stale' => intval($hibpRow['stale'] ?? 0),
                    'coverage_pct' => $hibpCoverage,
                    'pwned_occurrences' => intval($hibpRow['pwned_occurrences'] ?? 0),
                ),
                'usage_by_perso' => $usageByPerso,
                'top_copied' => $topItemsCopied,
            ),
            'lapr' => $laprStatistics,
        );

        echo prepareExchangedData($response, 'encode');
    } catch (Throwable $e) {
        $traceId = bin2hex(random_bytes(6));
        $msg = '[TP OPS STATS][' . $traceId . '] ' . $e->getMessage();

        // Log to system log if configured
        error_log($msg);

        // Also log to a temporary file (useful when php/apache logs are not wired)
        @file_put_contents(sys_get_temp_dir() . '/teampass_ops_stats.log', date('c') . ' ' . $msg . "\n" . $e->getTraceAsString() . "\n\n", FILE_APPEND);

        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('ops_stats_db_error') . ' [' . $traceId . ']',
            ),
            'encode'
        );
    }
    break;



case 'save_sending_statistics':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // send statistics
        if (null !== $post_status) {
            DB::query('SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'send_stats');
            $counter = DB::count();
            if ($counter === 0) {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'type' => 'admin',
                        'intitule' => 'send_stats',
                        'valeur' => $post_status,
                        'created_at' => time(),
                    )
                );
            } else {
                DB::update(
                    prefixTable('misc'),
                    array(
                        'valeur' => $post_status,
                        'updated_at' => time(),
                    ),
                    'type = %s AND intitule = %s',
                    'admin',
                    'send_stats'
                );
            }
            $SETTINGS['send_stats'] = $post_status;
        } else {
            $SETTINGS['send_stats'] = '0';
        }

        // send statistics items
        if (null !== $post_list) {
            DB::query('SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'send_statistics_items');
            $counter = DB::count();
            if ($counter === 0) {
                DB::insert(
                    prefixTable('misc'),
                    array(
                        'type' => 'admin',
                        'intitule' => 'send_statistics_items',
                        'valeur' => $post_list,
                        'created_at' => time(),
                    )
                );
            } else {
                DB::update(
                    prefixTable('misc'),
                    array(
                        'valeur' => $post_list,
                        'updated_at' => time(),
                    ),
                    'type = %s AND intitule = %s',
                    'admin',
                    'send_statistics_items'
                );
            }
            $SETTINGS['send_statistics_items'] = $post_list;
        } else {
            $SETTINGS['send_statistics_items'] = '';
        }

        // send data
        echo '[{"error" : false}]';
        break;

    case 'is_backup_table_existing':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        if (DB::query("SHOW TABLES LIKE '" . prefixTable('sk_reencrypt_backup') . "'")) {
            if (DB::count() === 1) {
                echo 1;
            } else {
                echo 0;
            }
        } else {
            echo 0;
        }

        break;

    case 'get_list_of_roles':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );

        // prepare data
        $sourcePage = filter_var($dataReceived['source_page'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if ($sourcePage === 'ldap') {
            $selected_administrated_by = isset($SETTINGS['ldap_new_user_is_administrated_by']) && $SETTINGS['ldap_new_user_is_administrated_by'] === '0' ? 1 : 0;
            $selected_new_user_role = isset($SETTINGS['ldap_new_user_role']) && $SETTINGS['ldap_new_user_role'] === '0' ? 1 : 0;
        } elseif ($sourcePage === 'oauth') {
            $selected_administrated_by = isset($SETTINGS['oauth_new_user_is_administrated_by']) && $SETTINGS['oauth_new_user_is_administrated_by'] === '0' ? 1 : 0;
            $selected_new_user_role = isset($SETTINGS['oauth_selfregistered_user_belongs_to_role']) && $SETTINGS['oauth_selfregistered_user_belongs_to_role'] === '0' ? 1 : '';
        } else {
            echo prepareExchangedData(
                [], 
                'encode'
            );
    
            break;
        }

        $json = array();
        array_push(
            $json,
            array(
                'id' => '0',
                'title' => $lang->get('god'),
                'selected_administrated_by' => $selected_administrated_by,
                'selected_role' => $selected_new_user_role,
            )
        );

        $rows = DB::query(
            'SELECT id, title
                FROM ' . prefixTable('roles_title') . '
                ORDER BY title ASC'
        );
        foreach ($rows as $record) {
            if ($sourcePage === 'ldap') {
                $selected_administrated_by = isset($SETTINGS['ldap_new_user_is_administrated_by']) && $SETTINGS['ldap_new_user_is_administrated_by'] === $record['id'] ? 1 : 0;
                $selected_new_user_role = isset($SETTINGS['ldap_new_user_role']) && $SETTINGS['ldap_new_user_role'] === $record['id'] ? 1 : 0;
            } elseif ($sourcePage === 'oauth') {
                $selected_administrated_by = isset($SETTINGS['oauth_new_user_is_administrated_by']) && $SETTINGS['oauth_new_user_is_administrated_by'] === $record['id'] ? 1 : 0;
                $selected_new_user_role = isset($SETTINGS['oauth_selfregistered_user_belongs_to_role']) && $SETTINGS['oauth_selfregistered_user_belongs_to_role'] === $record['id'] ? 1 : 0;
            }
            array_push(
                $json,
                array(
                    'id' => $record['id'],
                    'title' => addslashes($record['title']),
                    'selected_administrated_by' => $selected_administrated_by,
                    'selected_role' => $selected_new_user_role,
                )
            );
        }

        echo prepareExchangedData(
            $json, 
            'encode'
        );

        break;

    /*
     * OAuth page: what the next SSO sign-in of a Microsoft Entra ID user would do
     */
    case 'oauth2_test_user':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }
        if ((int) $session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ),
                'encode'
            );
            break;
        }

        // decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );
        $dataReceived = is_array($dataReceived) === true ? $dataReceived : [];

        echo prepareExchangedData(
            oauth2TestUserReport(
                $SETTINGS,
                $lang,
                mb_substr(trim((string) ($dataReceived['login'] ?? '')), 0, 256),
                (string) ($dataReceived['groups'] ?? '')
            ),
            'encode'
        );

        break;

    /*
     * OAuth page: what Microsoft Entra ID answers for each allowed group of the self-registration
     */
    case 'oauth2_check_groups':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }
        if ((int) $session->get('user-admin') !== 1) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ),
                'encode'
            );
            break;
        }

        // decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );
        $dataReceived = is_array($dataReceived) === true ? $dataReceived : [];

        echo prepareExchangedData(
            oauth2CheckGroupsReport($SETTINGS, $lang, (string) ($dataReceived['groups'] ?? '')),
            'encode'
        );

        break;

    case 'save_user_change':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // decrypt and retrieve data in JSON format
        $dataReceived = prepareExchangedData(
            $post_data,
            'decode'
        );

        $post_increment_id = isset($dataReceived['increment_id']) === true ? filter_var($dataReceived['increment_id'], FILTER_SANITIZE_NUMBER_INT) : '';
        $post_field = filter_var($dataReceived['field'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $post_value = filter_var($dataReceived['value'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if (is_numeric($post_increment_id) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('no_user'),
                ),
                'encode'
            );
            break;
        }

        // SECURITY (GHSA-x8jf-9g87-j232): the column name comes from the request, so restrict it to
        // the toggle fields exposed by the API users table. This page is admin-only, but the
        // allow-list prevents any arbitrary column from being written into the api table.
        $writableApiFields = ['enabled', 'allowed_to_create', 'allowed_to_read', 'allowed_to_update', 'allowed_to_delete', 'extension_pin_required'];
        if (in_array($post_field, $writableApiFields, true) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ),
                'encode'
            );
            break;
        }

        // Same accounts as the ones listed in Settings > API > Users: never an administrator,
        // who has no access to items.
        DB::query(
            'UPDATE ' . prefixTable('api') . ' AS a
            INNER JOIN ' . prefixTable('users') . ' AS u ON a.user_id = u.id
            SET a.%l = %s
            WHERE a.increment_id = %i AND u.admin = %i',
            $post_field,
            $post_value,
            (int) $post_increment_id,
            0
        );
        //log
        logEvents($SETTINGS, 'system', 'api_user_readonly', (string) $session->get('user-id'), $session->get('user-login'));

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
            ),
            'encode'
        );

        break;
    
    case "tablesIntegrityCheck":
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        $ret = tablesIntegrityCheck();
        
        echo prepareExchangedData(
            array(
                'error' => $ret['error'],
                'message' => $ret['message'],
                'tables' => json_encode($ret['array'], JSON_FORCE_OBJECT),
            ),
            'encode'
        );

        break;

    case "performSimulateUserKeyChangeDuration":
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }
        
        // Get some TP USER info
        $userInfo = DB::queryFirstRow(
            'SELECT u.id, u.public_key, pk.private_key, u.pw
            FROM ' . prefixTable('users') . ' AS u
            LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
            WHERE u.id = %i',
            TP_USER_ID,
        );

        // decrypt owner password
        $decryptedData = cryption($userInfo['pw'], '', 'decrypt', $SETTINGS);
        $pwd = $decryptedData['string'] ?? '';
        $userInfo['private_key'] = decryptPrivateKey($pwd, $userInfo['private_key']);

        $duration = (simulateUserKeyChangeDuration($userInfo));
        $durationWithMargin = $duration * 1.10; // add 10% margin

        // Evaluate if current setting is sufficient or not
        $isCurrentSettingSufficient = ($durationWithMargin <= (int) $SETTINGS['task_maximum_run_time']);
        $proposedDuration = $isCurrentSettingSufficient ? 0 : ceil($durationWithMargin / 10) * 10;
        $session->set('background_task_duration_proposed', $proposedDuration);

        echo prepareExchangedData(
            array(
                'estimatedTime' => round($duration, 0), // Estimated time in seconds
                'proposedDuration' => $proposedDuration, // New proposed value if current setting is not sufficient
                'currentDuration' => (int) $SETTINGS['task_maximum_run_time'], // Current setting
                'setupProposal' => $isCurrentSettingSufficient, // true if current setting is sufficient, false otherwise
                'error' => false,
            ),
            'encode'
        );

        break;

    case 'save_users_api_access_bulk':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        $dataReceived = prepareExchangedData($post_data, 'decode');
        $change = apiBulkAccessChange($dataReceived['field'] ?? null, $dataReceived['value'] ?? null);
        if ($change === null) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ),
                'encode'
            );
            break;
        }

        // Same accounts as the ones listed in Settings > API > Users
        DB::query(
            'UPDATE ' . prefixTable('api') . ' AS a
            INNER JOIN ' . prefixTable('users') . ' AS u ON a.user_id = u.id
            SET a.%l = %i
            WHERE a.type = %s AND u.disabled = %i AND u.deleted_at IS NULL AND u.id NOT IN %li AND u.admin = %i',
            $change['field'],
            $change['value'],
            'user',
            0,
            [API_USER_ID, SSH_USER_ID, TP_USER_ID],
            0
        );
        $countUpdatedUsers = (int) DB::affectedRows();

        logEvents(
            $SETTINGS,
            'system',
            'api_users_bulk_change',
            (string) $session->get('user-id'),
            $session->get('user-login'),
            $change['field'] . '=' . $change['value'] . ' (' . $countUpdatedUsers . ')'
        );

        echo prepareExchangedData(
            array(
                'error' => false,
                'countUpdatedUsers' => $countUpdatedUsers,
            ),
            'encode'
        );

        break;

    case 'admin_action_refresh-users-api':
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        $users = DB::query(
            'SELECT u.id, u.public_key, a.increment_id
            FROM ' . prefixTable('users') . ' AS u
            LEFT JOIN ' . prefixTable('api') . ' AS a 
                ON a.user_id = u.id AND a.type = %s
            WHERE u.disabled = %i AND u.deleted_at IS NULL AND u.public_key IS NOT NULL AND u.admin = %i
            ORDER BY u.login ASC',
            'user',
            0,
            0
        );
        $countUpdatedUsers = 0;
        foreach ($users as $user) {
            // Check if user has an api key
            // If not then create one
            if (is_null($user['increment_id'])) {
                // Create the API key
                DB::insert(
                    prefixTable('api'),
                    array(
                        'type' => 'user',
                        'user_id' => $user['id'],
                        'value' => encryptUserObjectKey(base64_encode(base64_encode(uniqidReal(39))), $user['public_key']),
                        'timestamp' => time(),
                        // API access is never granted implicitly: an administrator enables it per user
                        'enabled' => 0,
                    )
                );

                $countUpdatedUsers++;
            }
        }

        // Encrypt data to return
        echo prepareExchangedData(
            array(
                'countUpdatedUsers' => $countUpdatedUsers,
                'error' => false,
            ),
            'encode'
        );

        break;

    case "transparentRecoveryCheck":
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        $stats = getTransparentRecoveryStats($SETTINGS);
        
        echo prepareExchangedData(
            array(
                'error' => false,
                'stats' => $stats,
            ),
            'encode'
        );

        break;

    case "personalItemsMigrationCheck":
        // Check KEY and rights
        if ($post_key !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        $stats = getPersonalItemsMigrationStats($SETTINGS);
        
        echo prepareExchangedData(
            array(
                'error' => false,
                'stats' => $stats,
            ),
            'encode'
        );

        break;
        
    case 'get_dashboard_stats':
    /**
     * Get dashboard statistics
     * Returns: users, items, folders, and logs statistics
     * 
     * @return array {
     *   users: {active: int, online: int, api_online: int, blocked: int, warned: int, passkeys: int|null},
     *   items: {total: int, shared: int, personal: int},
     *   folders: {total: int, public: int, personal: int},
     *   logs: {actions: int, accesses: int, errors: int}
     * }
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }
    
    // Users statistics
    // Exclude TeamPass system accounts (TP / OTV / API)
    $usersBaseWhere = "deleted_at IS NULL AND LOWER(login) NOT IN ('tp','otv','api')";

    $usersActive = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . " 
        WHERE disabled = %i AND $usersBaseWhere",
        0
    );

    $usersOnline = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . " 
        WHERE session_end > %i AND disabled = %i AND $usersBaseWhere",
        time(),
        0
    );

    $usersApiOnline = DB::queryFirstField(
        "SELECT COUNT(DISTINCT aps.user_id)
        FROM " . prefixTable('api_sessions') . " AS aps
        INNER JOIN " . prefixTable('users') . " AS u ON (u.id = aps.user_id)
        WHERE aps.revoked_at IS NULL
        AND aps.expires_at >= %i
        AND u.disabled = %i
        AND u.deleted_at IS NULL
        AND LOWER(u.login) NOT IN ('tp','otv','api')",
        time(),
        0
    );

    $usersDisabled = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . " 
        WHERE disabled = %i AND $usersBaseWhere",
        1
    );

    $usersBruteforceLocked = DB::queryFirstField(
        "SELECT COUNT(DISTINCT u.id)
        FROM " . prefixTable('users') . " AS u
        INNER JOIN " . prefixTable('auth_failures') . " AS af ON (af.value = u.login)
        WHERE af.source = %s
        AND af.unlock_at > %s
        AND u.disabled = %i
        AND u.deleted_at IS NULL
        AND LOWER(u.login) NOT IN ('tp','otv','api')",
        'login',
        date('Y-m-d H:i:s', time()),
        0
    );

    $usersBlocked = (int) $usersDisabled + (int) $usersBruteforceLocked;

    // Adoption of sign-in passkeys: active accounts holding one, null while the feature is off
    require_once __DIR__ . '/webauthn_login.functions.php';
    $usersWithPasskey = webauthnLoginMode($SETTINGS) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED
        ? webauthnLoginAccountsWithPasskey(webauthnLoginRpId($SETTINGS))
        : null;

    // Inactive users warned (as per Inactive Users Management)
    $usersWarned = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . " 
        WHERE $usersBaseWhere
        AND disabled = %i
        AND admin = %i
        AND special = %s
        AND inactivity_warned_at IS NOT NULL
        AND inactivity_warned_at <> ''
        AND inactivity_warned_at <> '0'",
        0,
        0,
        'none'
    );


// Items statistics
    $itemsTotal = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('items') . ' 
        WHERE inactif = %i AND deleted_at IS NULL',
        0
    );
    
    $itemsShared = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('items') . ' 
        WHERE inactif = %i AND perso = %i AND deleted_at IS NULL',
        0,
        0
    );
    
    $itemsPersonal = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('items') . ' 
        WHERE inactif = %i AND perso = %i AND deleted_at IS NULL',
        0,
        1
    );
    
    // Folders statistics
    $foldersTotal = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('nested_tree')
    );
    
    $foldersPublic = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('nested_tree') . ' 
        WHERE personal_folder = %i',
        0
    );
    
    $foldersPersonal = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('nested_tree') . ' 
        WHERE personal_folder = %i',
        1
    );
    
    // Logs statistics (last 24 hours)
    $timestamp24h = time() - 86400;
    
    $logsActions = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_items') . ' 
        WHERE date > %i',
        $timestamp24h
    );
    
    $logsAccesses = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_items') . ' 
        WHERE date > %i AND action = %s',
        $timestamp24h,
        'at_shown'
    );
    
    $logsErrors = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . ' 
        WHERE date > %i AND type = %s',
        $timestamp24h,
        'error'
    );
    
    echo prepareExchangedData(
        array(
            'error' => false,
            'users' => array(
                'active' => intval($usersActive),
                'online' => intval($usersOnline),
                'api_online' => intval($usersApiOnline),
                'blocked' => intval($usersBlocked),
                'warned' => intval($usersWarned),
                'passkeys' => $usersWithPasskey,
            ),
            'items' => array(
                'total' => intval($itemsTotal),
                'shared' => intval($itemsShared),
                'personal' => intval($itemsPersonal),
            ),
            'folders' => array(
                'total' => intval($foldersTotal),
                'public' => intval($foldersPublic),
                'personal' => intval($foldersPersonal),
            ),
            'logs' => array(
                'actions' => intval($logsActions),
                'accesses' => intval($logsAccesses),
                'errors' => intval($logsErrors),
            ),
        ),
        'encode'
    );
    break;

// ========================================
// LIVE ACTIVITY ENDPOINT
// ========================================

case 'get_live_activity':
    if (!is_string($post_key) || !hash_equals((string) $session->get('key'), $post_key)) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
        break;
    }
    require_once __DIR__ . '/admin_activity_logic.php';
    try {
        $input = prepareExchangedData($post_data, 'decode');
        if (!is_array($input)) {
            throw new InvalidArgumentException('Invalid activity options');
        }
        $options = adminActivityOptions($input, time(), (int) ($SETTINGS['enable_kb'] ?? 0) === 1);
        [$union, $values] = adminActivityQuery($options, [
            'log_items' => prefixTable('log_items'), 'log_system' => prefixTable('log_system'),
            'users' => prefixTable('users'), 'items' => prefixTable('items'), 'misc' => prefixTable('misc'),
        ]);
        $rows = [];
        $newCount = 0;
        if ($union !== '') {
            $pageWhere = '';
            $pageValues = $values;
            if ($options['before'] !== null) {
                [$predicate, $cursorValues] = adminActivityCursorPredicate($options['before']);
                $pageWhere = ' WHERE ' . $predicate;
                array_push($pageValues, ...$cursorValues);
            }
            $rows = DB::query('SELECT * FROM (' . $union . ') activity' . $pageWhere
                . ' ORDER BY timestamp DESC, source_rank DESC, event_id DESC LIMIT %i',
                ...array_merge($pageValues, [$options['limit'] + 1]));
            if ($options['after'] !== null && $options['before'] === null) {
                [$predicate, $cursorValues] = adminActivityCursorPredicate($options['after'], true);
                $newCount = (int) DB::queryFirstField('SELECT COUNT(*) FROM (' . $union . ') activity WHERE ' . $predicate,
                    ...array_merge($values, $cursorValues));
            }
        }
        $hasMore = count($rows) > $options['limit'];
        $rows = array_slice($rows, 0, $options['limit']);
        $activities = array_map(static fn (array $row): array => adminActivityFormat($row,
            static fn (string $key): string => $lang->get($key)), $rows);
        $failedCount = $options['before'] === null && in_array('failed', $options['categories'], true)
            ? (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('log_system')
                . ' WHERE type = %s AND CAST(date AS SIGNED) > %i AND CAST(date AS SIGNED) <= %i', 'failed_auth', $options['since'], $options['until']) : 0;
        echo prepareExchangedData([
            'error' => false, 'activities' => $activities, 'has_more' => $hasMore,
            'next_cursor' => $activities !== [] ? $activities[count($activities) - 1]['cursor'] : null,
            'failed_count' => $failedCount, 'new_count' => $newCount,
            'since' => $options['since'], 'until' => $options['until'],
        ], 'encode');
    } catch (InvalidArgumentException $e) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_occurred')], 'encode');
    }
    break;

// ========================================
// SYSTEM STATUS ENDPOINT
// ========================================

case 'get_system_status':
    /**
     * Get system status (tasks queue)
     * 
     * @return array {
     *   tasks_queue: int,
     *   last_cron: string
     * }
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }
        
    // Tasks queue count
    $tasksQueue = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . ' 
        WHERE finished_at IS NULL OR finished_at = 0'
    );
    
    // Last cron execution
    $lastCronLog = DB::queryFirstRow(
        'SELECT created_at FROM ' . prefixTable('background_tasks_logs') . ' 
        ORDER BY created_at DESC 
        LIMIT 1'
    );
    
    $lastCronText = $lang->get('never');
    if ($lastCronLog && isset($lastCronLog['created_at'])) {
        $timeDiff = time() - intval($lastCronLog['created_at']);
        if ($timeDiff < 60) {
            $lastCronText = $timeDiff . 's ' . $lang->get('ago');
        } elseif ($timeDiff < 3600) {
            $lastCronText = floor($timeDiff / 60) . 'm ' . $lang->get('ago');
        } elseif ($timeDiff < 86400) {
            $lastCronText = floor($timeDiff / 3600) . 'h ' . $lang->get('ago');
        } else {
            $lastCronText = floor($timeDiff / 86400) . 'd ' . $lang->get('ago');
        }
    }
    
    echo prepareExchangedData(
        array(
            'error' => false,
            'tasks_queue' => intval($tasksQueue),
            'last_cron' => $lastCronText,
        ),
        'encode'
    );
    break;

// ========================================
// SYSTEM HEALTH ENDPOINT
// ========================================

case 'get_system_health':
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }

    $systemHealth = teampassGetSystemHealthOverview($SETTINGS, $lang);
    echo prepareExchangedData(
        array_merge(array('error' => false), $systemHealth),
        'encode'
    );
    break;

// ========================================
// DASHBOARD: LIFT MAINTENANCE MODE
// ========================================

case 'admin_dashboard_disable_maintenance':
    if (!is_string($post_key) || !hash_equals((string) $session->get('key'), $post_key)) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
        break;
    }
    if ((int) $session->get('user-admin') !== 1) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        break;
    }
    require_once __DIR__ . '/admin_dashboard.functions.php';
    // A restore, its verifications or a running backup impose maintenance: checked here,
    // not only by the disabled button of the page.
    if (adminDashboardMaintenanceState()['lock'] !== '') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('admin_dashboard_maintenance_refused')], 'encode');
        break;
    }
    DB::update(
        prefixTable('misc'),
        ['valeur' => '0', 'updated_at' => time()],
        'type = %s AND intitule = %s',
        'admin',
        'maintenance_mode'
    );
    ConfigManager::invalidateCache();
    logEvents(
        $SETTINGS,
        'admin_action',
        'maintenance_mode_disabled',
        (string) $session->get('user-id'),
        (string) $session->get('user-login')
    );
    echo prepareExchangedData(['error' => false], 'encode');
    break;

// ========================================
// BROWSER EXTENSION LICENCE STATUS
// ========================================

case 'get_extension_licence_info':
    /**
     * Licence state for the admin dashboard widget and the Statistics → Licence tab.
     *
     * Kept for backward compatibility: the response keys the widget has always read are
     * unchanged, and the trial keys are additive. The transport, the caching and the
     * signature verification now live in licence.functions.php, so this handler and the
     * Licence tab share a single network path and a single rate budget.
     *
     * @return array {
     *   error: bool, server_online: bool, server_version: string,
     *   licence_status: string, expiration_date: string, expiration_display: string,
     *   consumed: int, max_users: int,
     *   trial: bool, days_left: int|null, trial_expiring_soon: bool,
     *   refused: int, history: array{days: int, today: string, first_snapshot: string, points: array}
     * }
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('key_is_not_correct')],
            'encode'
        );
        break;
    }

    $licenceInfo = licenceFetchInfo($SETTINGS);

    if ($licenceInfo['no_licence_key'] === true) {
        echo prepareExchangedData(['error' => true, 'message' => 'no_licence_key'], 'encode');
        break;
    }

    $licenceExtension = $licenceInfo['info']['extension'];
    $licenceDaysLeft = licenceTrialDaysLeft((string) $licenceExtension['expiration_date'], time());
    // A cache written before info.php 1.2.4 has neither key, and is served as-is.
    $licenceRefused = (int) ($licenceExtension['refused'] ?? 0);
    $licenceHistory = licenceTrialNormalizeHistory($licenceExtension['history'] ?? null);

    echo prepareExchangedData(
        [
            'error' => false,
            'server_online' => (bool) $licenceInfo['server_online'],
            'server_version' => (string) $licenceInfo['server_version'],
            'licence_status' => (string) $licenceExtension['status'],
            'expiration_date' => (string) $licenceExtension['expiration_date'],
            'expiration_display' => licenceTrialFormatServerDay(
                (string) $licenceExtension['expiration_date'],
                (string) ($SETTINGS['date_format'] ?? 'd/m/Y')
            ),
            'consumed' => (int) $licenceExtension['consumed'],
            'max_users' => (int) $licenceExtension['max_users'],
            'trial' => (bool) $licenceExtension['trial'],
            'days_left' => $licenceDaysLeft,
            'trial_expiring_soon' => (bool) $licenceExtension['trial']
                && $licenceDaysLeft !== null
                && $licenceDaysLeft <= LICENCE_TRIAL_EXPIRY_WARNING_DAYS,
            'refused' => $licenceRefused,
            'history' => $licenceHistory,
        ],
        'encode'
    );
    break;

// ========================================
// LICENCE TAB - SELF-SERVICE TRIAL
// ========================================

case 'get_licence_panel':
    /**
     * Everything the Licence tab renders, in one object.
     *
     * Performs a network call only when a cache is stale and the hourly budget allows it.
     *
     * @return array The view model, or an error envelope.
     */
    if ($post_key !== $session->get('key') || (int) $session->get('user-admin') !== 1) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
        break;
    }

    echo prepareExchangedData(
        [
            'error' => false,
            'panel' => licenceBuildPanelViewModel(
                $SETTINGS,
                (string) $session->get('user-email')
            ),
        ],
        'encode'
    );
    break;

case 'refresh_licence_status':
    /**
     * Forced refresh of the licence fact sheet, behind the shared hourly budget.
     *
     * This is what the "I have confirmed - check" button calls. When the budget is spent no
     * request is made at all: the answer carries retry_after so the interface can say when
     * checking again is possible instead of burning the quota the confirmation flow needs.
     *
     * @return array The refreshed view model.
     */
    if ($post_key !== $session->get('key') || (int) $session->get('user-admin') !== 1) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
        break;
    }

    echo prepareExchangedData(
        [
            'error' => false,
            'panel' => licenceBuildPanelViewModel(
                $SETTINGS,
                (string) $session->get('user-email'),
                true
            ),
        ],
        'encode'
    );
    break;

case 'request_licence_trial':
    /**
     * Ask the licence server for a 30-day trial, or resend the confirmation message.
     *
     * A trial is granted once per (FQDN, product) and the registry survives the deletion of
     * the licence, so everything that can be checked locally is checked before the request
     * leaves: an unusable FQDN would spend the only trial this instance will ever get.
     *
     * @return array {error, message, panel}
     */
    if ($post_key !== $session->get('key') || (int) $session->get('user-admin') !== 1) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
        break;
    }

    $trialInput = $post_data !== '' && $post_data !== null
        ? prepareExchangedData($post_data, 'decode')
        : [];
    if (is_array($trialInput) === false) {
        $trialInput = [];
    }

    $trialProduct = (string) ($trialInput['product'] ?? LICENCE_TRIAL_DEFAULT_PRODUCT);
    $trialEmail = trim((string) ($trialInput['contact_email'] ?? ''));
    $trialFqdn = licenceTrialNormalizeFqdn((string) ($SETTINGS['browser_extension_fqdn'] ?? ''));
    $trialToken = (string) ($SETTINGS['browser_extension_key'] ?? '');

    if (in_array($trialProduct, LICENCE_TRIAL_PRODUCTS, true) === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
        break;
    }

    if (licenceTrialIsValidFqdn($trialFqdn) === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_fqdn')],
            'encode'
        );
        break;
    }

    if (licenceTrialIsValidToken($trialToken) === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_token')],
            'encode'
        );
        break;
    }

    if (filter_var($trialEmail, FILTER_VALIDATE_EMAIL) === false || strlen($trialEmail) > 255) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_email')],
            'encode'
        );
        break;
    }

    // Trials may be closed on the licence server; the route to call is what discovery says.
    $trialDiscovery = licenceDiscover($SETTINGS);
    if ($trialDiscovery['server_online'] === true && $trialDiscovery['trial_available'] === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_disabled')],
            'encode'
        );
        break;
    }

    $trialResult = licenceRequestTrial(
        $SETTINGS,
        $trialProduct,
        $trialEmail,
        $trialDiscovery['trial_url'] !== '' ? $trialDiscovery['trial_url'] : LICENCE_TRIAL_DEFAULT_PATH
    );

    licenceWriteTrialState(
        licenceTrialNextState(
            licenceReadTrialState($SETTINGS),
            $trialProduct,
            $trialResult,
            time(),
            $trialFqdn,
            $trialEmail
        )
    );

    // The audit trail records that a trial was asked for and for which product. The licence
    // key is a secret and is never written to the logs.
    logEvents(
        $SETTINGS,
        'admin_action',
        $trialResult['outcome'] === LICENCE_OUTCOME_GRANTED
            ? 'at_licence_trial_activated'
            : 'at_licence_trial_requested',
        (string) $session->get('user-id'),
        (string) $session->get('user-login'),
        $trialProduct . ' / ' . $trialResult['status']
    );

    // Settings were rewritten by the state save; re-read them so the panel reflects the
    // request that just happened rather than the state it had on entry.
    $SETTINGS = (new ConfigManager())->getAllSettings();

    echo prepareExchangedData(
        [
            'error' => in_array(
                $trialResult['outcome'],
                [LICENCE_OUTCOME_GRANTED, LICENCE_OUTCOME_PENDING],
                true
            ) === false,
            'outcome' => $trialResult['outcome'],
            'status' => $trialResult['status'],
            'message' => $lang->get($trialResult['message_key']),
            'errors' => $trialResult['errors'],
            'retry_after' => $trialResult['retry_after'],
            'panel' => licenceBuildPanelViewModel(
                $SETTINGS,
                (string) $session->get('user-email'),
                $trialResult['outcome'] === LICENCE_OUTCOME_GRANTED,
                $trialProduct
            ),
        ],
        'encode'
    );
    break;

case 'send_licence_trial_link':
    /**
     * E-mail the offline trial request link to the administrator.
     *
     * For an instance with no outbound Internet access. trial.php is POST-only JSON, so a
     * link cannot call it: the link opens a page ON the licence server, which performs the
     * POST behind a captcha once the administrator confirms. Nothing is requested here — this
     * only carries the link out of an isolated machine, using the SMTP relay such a server
     * almost always still has.
     *
     * @return array {error, message, panel}
     */
    if ($post_key !== $session->get('key') || (int) $session->get('user-admin') !== 1) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
        break;
    }

    $offlineInput = $post_data !== '' && $post_data !== null
        ? prepareExchangedData($post_data, 'decode')
        : [];
    if (is_array($offlineInput) === false) {
        $offlineInput = [];
    }

    $offlineProduct = (string) ($offlineInput['product'] ?? LICENCE_TRIAL_DEFAULT_PRODUCT);
    $offlineEmail = trim((string) ($offlineInput['contact_email'] ?? ''));
    $offlineRecipient = trim((string) ($offlineInput['send_to'] ?? ''));
    $offlineFqdn = licenceTrialNormalizeFqdn((string) ($SETTINGS['browser_extension_fqdn'] ?? ''));
    $offlineToken = (string) ($SETTINGS['browser_extension_key'] ?? '');

    if ($offlineRecipient === '') {
        $offlineRecipient = $offlineEmail;
    }

    if (in_array($offlineProduct, LICENCE_TRIAL_PRODUCTS, true) === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
            'encode'
        );
        break;
    }

    // The same guards as a live request. The link ends up on the licence server, so an FQDN
    // that would spend the one and only trial on a garbage name must not be put in it.
    if (licenceTrialIsValidFqdn($offlineFqdn) === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_fqdn')],
            'encode'
        );
        break;
    }

    if (licenceTrialIsValidToken($offlineToken) === false) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_token')],
            'encode'
        );
        break;
    }

    if (filter_var($offlineEmail, FILTER_VALIDATE_EMAIL) === false || strlen($offlineEmail) > 255
        || filter_var($offlineRecipient, FILTER_VALIDATE_EMAIL) === false || strlen($offlineRecipient) > 255
    ) {
        echo prepareExchangedData(
            ['error' => true, 'message' => $lang->get('licence_trial_error_email')],
            'encode'
        );
        break;
    }

    $offlineUrl = licenceTrialOfflineRequestUrl(
        $SETTINGS,
        $offlineFqdn,
        $offlineEmail,
        $offlineToken,
        $offlineProduct
    );

    // sendMailToUser() strips newlines from the body, so the layout is made of <br> tags.
    sendMailToUser(
        $offlineRecipient,
        $lang->get('licence_trial_offline_email_body'),
        $lang->get('licence_trial_offline_email_subject'),
        [
            '#tp_fqdn#' => $offlineFqdn,
            '#tp_contact_email#' => $offlineEmail,
            '#tp_trial_link#' => $offlineUrl,
        ],
        false
    );

    licenceMarkOfflineLinkSent($SETTINGS, $offlineProduct, $offlineRecipient, time());

    // The audit trail records that the link left the instance and where it went. The licence
    // key travels in the link and is never written to the logs.
    logEvents(
        $SETTINGS,
        'admin_action',
        'at_licence_trial_link_sent',
        (string) $session->get('user-id'),
        (string) $session->get('user-login'),
        $offlineProduct . ' / ' . $offlineRecipient
    );

    // The state was just rewritten; re-read so the panel shows the trace.
    $SETTINGS = (new ConfigManager())->getAllSettings();

    echo prepareExchangedData(
        [
            'error' => false,
            'message' => $lang->get('licence_trial_offline_email_sent'),
            'panel' => licenceBuildPanelViewModel(
                $SETTINGS,
                (string) $session->get('user-email'),
                false,
                $offlineProduct
            ),
        ],
        'encode'
    );
    break;

// ========================================
// TEAMPASS LATEST RELEASE BADGE
// ========================================

case 'get_teampass_latest_release':
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ],
            'encode'
        );
        break;
    }

    if ((int) $session->get('user-admin') !== 1) {
        echo prepareExchangedData(
            [
                'error' => true,
                'message' => $lang->get('error_not_allowed_to'),
            ],
            'encode'
        );
        break;
    }

    $currentVersion = TP_VERSION . '.' . TP_VERSION_MINOR;

    // Read cache from $SETTINGS (already loaded in memory by ConfigManager — no extra DB query)
    $cacheRaw = $SETTINGS['teampass_latest_release_cache'] ?? '';
    $cacheAt  = (int) ($SETTINGS['teampass_latest_release_cache_at'] ?? 0);

    $cachedResult = is_string($cacheRaw) && $cacheRaw !== '' ? json_decode($cacheRaw, true) : null;
    $cacheIsValid = is_array($cachedResult);
    $cacheTtl = $cacheIsValid === true && ($cachedResult['error'] ?? false) === false ? 43200 : 3600;

    // The verdict is recomputed locally on every emit, never replayed from the cache.
    // The cache holds what GitHub answered (latest_version, release_url); the running
    // version can change underneath it. A container upgrade swaps the code while the
    // database volume - and therefore this cache - survives, so echoing the stored
    // has_update kept announcing an update to an instance that had just installed it.
    $refreshVerdict = static function (array $result) use ($currentVersion): array {
        $cachedLatest = isset($result['latest_version']) === true && is_string($result['latest_version']) === true
            ? trim($result['latest_version'])
            : '';

        $result['current_version'] = $currentVersion;
        $result['has_update'] = $cachedLatest !== ''
            && version_compare($currentVersion, $cachedLatest, '<');

        return $result;
    };

    if ($cacheIsValid === true && (time() - $cacheAt) < $cacheTtl) {
        echo prepareExchangedData($refreshVerdict($cachedResult), 'encode');
        break;
    }

    $storeLatestReleaseCache = static function (array $result): void {
        DB::query(
            'INSERT INTO ' . prefixTable('misc') . ' (type, intitule, valeur) VALUES (%s, %s, %s)
             ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)',
            'admin',
            'teampass_latest_release_cache',
            (string) json_encode($result, JSON_UNESCAPED_SLASHES)
        );

        DB::query(
            'INSERT INTO ' . prefixTable('misc') . ' (type, intitule, valeur) VALUES (%s, %s, %s)
             ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)',
            'admin',
            'teampass_latest_release_cache_at',
            (string) time()
        );

        // Invalidate APCu so the next ConfigManager read picks up the new cache values
        ConfigManager::invalidateCache();
    };

    $fallbackResult = [
        'error' => false,
        'has_update' => false,
        'current_version' => $currentVersion,
        'latest_version' => '',
        'release_url' => '',
    ];

    // Skip entirely if cURL is unavailable
    if (function_exists('curl_init') === false) {
        if ($cacheIsValid === true) {
            echo prepareExchangedData($refreshVerdict($cachedResult), 'encode');
            break;
        }

        $storeLatestReleaseCache($fallbackResult);
        echo prepareExchangedData($fallbackResult, 'encode');
        break;
    }

    // Skip entirely if the server has no outbound internet access (fast DNS pre-flight check)
    if (checkdnsrr('api.github.com', 'A') === false) {
        if ($cacheIsValid === true) {
            echo prepareExchangedData($refreshVerdict($cachedResult), 'encode');
            break;
        }

        $storeLatestReleaseCache($fallbackResult);
        echo prepareExchangedData($fallbackResult, 'encode');
        break;
    }

    $curlHandle = curl_init('https://api.github.com/repos/nilsteampassnet/TeamPass/releases/latest');
    if ($curlHandle === false) {
        if ($cacheIsValid === true) {
            echo prepareExchangedData($refreshVerdict($cachedResult), 'encode');
            break;
        }

        $storeLatestReleaseCache($fallbackResult);
        echo prepareExchangedData($fallbackResult, 'encode');
        break;
    }

    curl_setopt_array($curlHandle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HTTPHEADER => [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: TeamPass/' . $currentVersion,
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FAILONERROR => false,
    ]);

    $responseBody = curl_exec($curlHandle);
    $httpCode = (int) curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);
    curl_close($curlHandle);

    if ($responseBody === false || $httpCode !== 200) {
        if ($cacheIsValid === true) {
            echo prepareExchangedData($refreshVerdict($cachedResult), 'encode');
            break;
        }

        $storeLatestReleaseCache($fallbackResult);
        echo prepareExchangedData($fallbackResult, 'encode');
        break;
    }

    $releaseData = json_decode($responseBody, true);
    if (is_array($releaseData) === false) {
        if ($cacheIsValid === true) {
            echo prepareExchangedData($refreshVerdict($cachedResult), 'encode');
            break;
        }

        $storeLatestReleaseCache($fallbackResult);
        echo prepareExchangedData($fallbackResult, 'encode');
        break;
    }

    $tagName = isset($releaseData['tag_name']) && is_string($releaseData['tag_name']) === true
        ? trim($releaseData['tag_name'])
        : '';
    $latestVersion = $tagName !== '' ? preg_replace('/^v/i', '', $tagName) : '';
    $latestVersion = is_string($latestVersion) === true ? trim($latestVersion) : '';

    $releaseUrl = isset($releaseData['html_url']) && is_string($releaseData['html_url']) === true
        ? trim($releaseData['html_url'])
        : '';

    if ($releaseUrl === '' && $tagName !== '') {
        $releaseUrl = 'https://github.com/nilsteampassnet/TeamPass/releases/tag/' . rawurlencode($tagName);
    }

    $result = [
        'error' => false,
        'has_update' => $latestVersion !== '' && version_compare($currentVersion, $latestVersion, '<'),
        'current_version' => $currentVersion,
        'latest_version' => $latestVersion,
        'release_url' => $releaseUrl,
    ];

    $storeLatestReleaseCache($result);
    echo prepareExchangedData($result, 'encode');
    break;

// ========================================
// WEBSOCKET STATUS & CONTROL
// ========================================

case 'websocket_status':
    /**
     * Get detailed WebSocket server status
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }

    $wsEnabled = $SETTINGS['websocket_enabled'] ?? '0';
    $wsHost = $SETTINGS['websocket_host'] ?? '127.0.0.1';
    $wsPort = (int) ($SETTINGS['websocket_port'] ?? 8080);

    if ($wsEnabled !== '1') {
        echo prepareExchangedData(
            array(
                'error' => false,
                'running' => false,
                'enabled' => false,
                'status' => 'disabled',
                'text' => 'WebSocket is disabled',
            ),
            'encode'
        );
        break;
    }

    // Check if port is open
    $socket = @fsockopen($wsHost, $wsPort, $errno, $errstr, 2);
    $running = false;
    if ($socket) {
        fclose($socket);
        $running = true;
    }

    // Get process info using port-based lookup (reliable, no self-matching issue)
    $pid = null;
    $uptime = null;
    if ($running) {
        // lsof finds the PID of the process listening on this port
        $pidOutput = @exec(sprintf('lsof -ti tcp:%d -sTCP:LISTEN 2>/dev/null | head -1', $wsPort));
        if (!empty($pidOutput)) {
            $pid = (int) trim($pidOutput);
            // Get process start time from /proc
            $statOutput = @exec('stat -c %Y /proc/' . $pid . ' 2>/dev/null');
            if (!empty($statOutput)) {
                $startTime = (int) trim($statOutput);
                $uptimeSec = time() - $startTime;
                if ($uptimeSec < 60) {
                    $uptime = $uptimeSec . 's';
                } elseif ($uptimeSec < 3600) {
                    $uptime = floor($uptimeSec / 60) . 'm ' . ($uptimeSec % 60) . 's';
                } elseif ($uptimeSec < 86400) {
                    $uptime = floor($uptimeSec / 3600) . 'h ' . floor(($uptimeSec % 3600) / 60) . 'm';
                } else {
                    $uptime = floor($uptimeSec / 86400) . 'j ' . floor(($uptimeSec % 86400) / 3600) . 'h';
                }
            }
        }
    }

    // Get active connections count from websocket server (live query)
    $connections = null;
    if ($running) {
        $wsStats = queryWebSocketStats($wsHost, $wsPort, (int) $session->get('user-id'));
        if ($wsStats !== null) {
            $connections = $wsStats['total_connections'] ?? null;
        }
    }

    echo prepareExchangedData(
        array(
            'error' => false,
            'running' => $running,
            'enabled' => true,
            'status' => $running ? 'success' : 'danger',
            'text' => $running ? $lang->get('ws_status_running') : $lang->get('ws_status_stopped'),
            'pid' => $pid,
            'uptime' => $uptime,
            'connections' => $connections,
            'host' => $wsHost,
            'port' => $wsPort,
        ),
        'encode'
    );
    break;

case 'websocket_start':
    /**
     * Start the WebSocket server process
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }

    if (PHP_OS_FAMILY === 'Windows') {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => 'WebSocket service management is not supported on Windows.',
            ),
            'encode'
        );
        break;
    }

    $wsEnabled = $SETTINGS['websocket_enabled'] ?? '0';

    if ($wsEnabled !== '1') {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('ws_not_enabled'),
            ),
            'encode'
        );
        break;
    }

    // Check if already running
    $wsHost = $SETTINGS['websocket_host'] ?? '127.0.0.1';
    $wsPort = (int) ($SETTINGS['websocket_port'] ?? 8080);
    $socket = @fsockopen($wsHost, $wsPort, $errno, $errstr, 2);
    if ($socket) {
        fclose($socket);
        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => $lang->get('ws_already_running'),
                'already_running' => true,
            ),
            'encode'
        );
        break;
    }

    // Detect if the service is managed by systemd
    // 'not-found' means systemd doesn't know about this service at all
    $sysOut = [];
    @exec('systemctl is-active teampass-websocket 2>/dev/null', $sysOut, $sysRet);
    $sysState = trim($sysOut[0] ?? '');
    $systemdManaged = ($sysState !== '' && $sysState !== 'not-found');

    if ($systemdManaged) {
        // Use systemctl to start. Needs the sudoers rule of docs/install/websocket.md; -n never waits for a password
        $startOut = [];
        @exec('sudo -n systemctl start teampass-websocket 2>&1', $startOut, $startRet);
        if ($startRet !== 0) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('ws_systemd_sudo_required'),
                    'systemd_managed' => true,
                ),
                'encode'
            );
            break;
        }
        usleep(500000);
        $socket = @fsockopen($wsHost, $wsPort, $errno, $errstr, 3);
        $started = false;
        if ($socket) {
            fclose($socket);
            $started = true;
        }
        echo prepareExchangedData(
            array(
                'error' => !$started,
                'message' => $started ? $lang->get('ws_server_started') : $lang->get('ws_server_start_failed'),
                'started' => $started,
            ),
            'encode'
        );
        break;
    }

    // Not systemd-managed: start directly in background
    $serverScript = dirname(__DIR__) . '/websocket/bin/server.php';
    if (!file_exists($serverScript)) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('ws_server_script_not_found') . ': ' . $serverScript,
            ),
            'encode'
        );
        break;
    }

    $logFile = dirname(__DIR__) . '/websocket/logs/websocket.log';
    $cmd = sprintf(
        '%s %s >> %s 2>&1 &',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($serverScript),
        escapeshellarg($logFile)
    );
    exec($cmd);

    // Wait briefly and check if it started
    usleep(500000); // 500ms
    $socket = @fsockopen($wsHost, $wsPort, $errno, $errstr, 3);
    $started = false;
    if ($socket) {
        fclose($socket);
        $started = true;
    }

    echo prepareExchangedData(
        array(
            'error' => !$started,
            'message' => $started ? $lang->get('ws_server_started') : $lang->get('ws_server_start_failed'),
            'started' => $started,
        ),
        'encode'
    );
    break;

case 'websocket_stop':
    /**
     * Stop the WebSocket server process.
     * When managed by systemd (Restart=always), a raw SIGTERM is immediately overridden
     * by the service manager. We must use systemctl in that case.
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }

    if (PHP_OS_FAMILY === 'Windows') {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => 'WebSocket service management is not supported on Windows.',
            ),
            'encode'
        );
        break;
    }

    $wsHost = $SETTINGS['websocket_host'] ?? '127.0.0.1';
    $wsPort = (int) ($SETTINGS['websocket_port'] ?? 8080);

    // Detect if the service is managed by systemd
    $sysOut = [];
    @exec('systemctl is-active teampass-websocket 2>/dev/null', $sysOut, $sysRet);
    $sysState = trim($sysOut[0] ?? '');
    $systemdManaged = in_array($sysState, ['active', 'activating', 'deactivating'], true);

    if ($systemdManaged) {
        // Must stop via systemctl – a direct SIGTERM would be overridden by Restart=always
        // Needs the sudoers rule of docs/install/websocket.md; -n never waits for a password
        $stopOut = [];
        @exec('sudo -n systemctl stop teampass-websocket 2>&1', $stopOut, $stopRet);
        if ($stopRet !== 0) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('ws_systemd_sudo_required'),
                    'systemd_managed' => true,
                ),
                'encode'
            );
            break;
        }
        usleep(800000);
        $socket = @fsockopen($wsHost, $wsPort, $errno, $errstr, 2);
        $stillRunning = false;
        if ($socket) {
            fclose($socket);
            $stillRunning = true;
        }
        echo prepareExchangedData(
            array(
                'error' => $stillRunning,
                'message' => !$stillRunning ? $lang->get('ws_server_stopped') : $lang->get('ws_server_stop_failed'),
                'stopped' => !$stillRunning,
            ),
            'encode'
        );
        break;
    }

    // Not systemd-managed: find PID via port and send SIGTERM
    $pidOutput = @exec(sprintf('lsof -ti tcp:%d -sTCP:LISTEN 2>/dev/null | head -1', $wsPort));
    if (empty($pidOutput)) {
        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => $lang->get('ws_server_not_running_msg'),
                'already_stopped' => true,
            ),
            'encode'
        );
        break;
    }

    $pid = (int) trim($pidOutput);
    posix_kill($pid, 15); // SIGTERM

    usleep(800000); // 800ms
    $socket = @fsockopen($wsHost, $wsPort, $errno, $errstr, 2);
    $stillRunning = false;
    if ($socket) {
        fclose($socket);
        $stillRunning = true;
    }

    echo prepareExchangedData(
        array(
            'error' => $stillRunning,
            'message' => !$stillRunning ? $lang->get('ws_server_stopped') : $lang->get('ws_server_stop_failed') . ' (PID: ' . $pid . ')',
            'stopped' => !$stillRunning,
        ),
        'encode'
    );
    break;

// ========================================
// QUICK ACTIONS - CLEAN OLD LOGS
// ========================================

case 'clean_old_logs':
    /**
     * Clean logs older than 90 days
     * 
     * @return array {
     *   error: bool,
     *   message: string,
     *   deleted_count: int
     * }
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }
    
    $threshold = time() - (90 * 86400); // 90 days ago
    
    // Delete old log_items entries
    DB::delete(
        prefixTable('log_items'),
        'date < %i',
        $threshold
    );
    
    $deletedItems = DB::affectedRows();
    
    // Delete old log_system entries
    DB::delete(
        prefixTable('log_system'),
        'date < %i',
        $threshold
    );
    
    $deletedSystem = DB::affectedRows();
    
    $totalDeleted = $deletedItems + $deletedSystem;
    
    // Log the action
    logEvents(
        $SETTINGS,
        'admin_action',
        'clean_old_logs',
        (string) $session->get('user-id'),
        $session->get('user-login'),
        'Cleaned ' . $totalDeleted . ' old log entries'
    );
    
    echo prepareExchangedData(
        array(
            'error' => false,
            'message' => $lang->get('admin_logs_cleaned_success'),
            'deleted_count' => $totalDeleted,
        ),
        'encode'
    );
    break;

// ========================================
// QUICK ACTIONS - TEST ENCRYPTION (KEPT FOR COMPATIBILITY)
// ========================================

case 'test_encryption':
    /**
     * Test encryption system integrity
     * 
     * @return array {
     *   error: bool,
     *   message: string
     * }
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }
    
    try {
        // Test string
        $testString = 'TeamPass Encryption Test ' . time();
        
        // Get encryption key
        $key = file_get_contents($SETTINGS['TEAMPASS_SECRETS'] . DIRECTORY_SEPARATOR . $SETTINGS['securefile']);
        
        if ($key === false) {
            throw new Exception($lang->get('admin_encryption_key_not_found'));
        }
        
        // Use Defuse encryption (TeamPass's current encryption method)
        require_once TEAMPASS_APP . '/vendor/defuse/php-encryption/src/Exception/EnvironmentIsBrokenException.php';
        require_once TEAMPASS_APP . '/vendor/defuse/php-encryption/src/Exception/BadFormatException.php';
        require_once TEAMPASS_APP . '/vendor/defuse/php-encryption/src/Exception/WrongKeyOrModifiedCiphertextException.php';
        require_once TEAMPASS_APP . '/vendor/defuse/php-encryption/src/Crypto.php';
        require_once TEAMPASS_APP . '/vendor/defuse/php-encryption/src/Key.php';
        
        $encryptionKey = \Defuse\Crypto\Key::loadFromAsciiSafeString($key);
        
        // Encrypt test string
        $encrypted = \Defuse\Crypto\Crypto::encrypt($testString, $encryptionKey);
        
        // Decrypt test string
        $decrypted = \Defuse\Crypto\Crypto::decrypt($encrypted, $encryptionKey);
        
        // Verify
        if ($decrypted !== $testString) {
            throw new Exception($lang->get('admin_encryption_test_failed'));
        }
        
        // Log the test
        logEvents(
            $SETTINGS,
            'admin_action',
            'test_encryption',
            (string) $session->get('user-id'),
            $session->get('user-login'),
            'Encryption test successful'
        );
        
        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => $lang->get('admin_encryption_test_success'),
            ),
            'encode'
        );
        
    } catch (Exception $e) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $e->getMessage(),
            ),
            'encode'
        );
    }
    break;

// ========================================
// QUICK ACTIONS - EXPORT STATISTICS
// ========================================

case 'export_statistics':
    /**
     * Export statistics as CSV file
     * 
     * @return void (file download)
     */
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    }
    
    // Set headers for CSV download
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="teampass_statistics_' . date('Y-m-d_H-i-s') . '.csv"');
    
    // Create output stream
    $output = fopen('php://output', 'w');
    
    // Write CSV headers
    fputcsv($output, array(
        $lang->get('admin_export_metric'),
        $lang->get('admin_export_value'),
    ));
    
    // Gather statistics
    $stats = array(
        $lang->get('active_users') => DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE disabled = 0'),
        $lang->get('total_items') => DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('items') . ' WHERE inactif = 0'),
        $lang->get('total_folders') => DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('nested_tree')),
        $lang->get('logs_24h') => DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('log_items') . ' WHERE date > ' . (time() - 86400)),
    );
    
    // Write statistics
    foreach ($stats as $metric => $value) {
        fputcsv($output, array($metric, $value));
    }
    
    fclose($output);
    
    // Log the export
    logEvents(
        $SETTINGS,
        'admin_action',
        'export_statistics',
        (string) $session->get('user-id'),
        $session->get('user-login'),
        'Statistics exported'
    );
    
    exit;

}

/**
 * Gets personal items migration statistics for monitoring.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return array Statistics data
 */
function getPersonalItemsMigrationStats(array $SETTINGS): array
{
    // Get migration statistics
    $stats = DB::query(
        "SELECT 
            COUNT(*) as total_users,
            SUM(CASE WHEN personal_items_migrated = 1 THEN 1 ELSE 0 END) as migrated_users,
            SUM(CASE WHEN personal_items_migrated = 0 THEN 1 ELSE 0 END) as pending_users
        FROM " . prefixTable('users') . "
        WHERE disabled = 0 AND deleted_at IS NULL AND id NOT IN %li",
        [TP_USER_ID, API_USER_ID, OTV_USER_ID,SSH_USER_ID]
    );

    $progressPercent = intval($stats[0]['total_users']) > 0 ? (intval($stats[0]['migrated_users']) / intval($stats[0]['total_users'])) * 100 : 0;

    // Get users pending migration
    $pendingUsers = DB::query(
        "SELECT id, login, email, last_connexion
        FROM " . prefixTable('users') . "
        WHERE personal_items_migrated = 0
        AND disabled = 0 AND deleted_at IS NULL AND id NOT IN %li
        ORDER BY last_connexion DESC",
        [TP_USER_ID, API_USER_ID, OTV_USER_ID,SSH_USER_ID]
    );

    // Get users ready
    $doneUsers = DB::query(
        "SELECT id, login, email, last_connexion
        FROM " . prefixTable('users') . "
        WHERE personal_items_migrated = 1
        AND disabled = 0 AND deleted_at IS NULL AND id NOT IN %li
        ORDER BY last_connexion DESC",
        [TP_USER_ID, API_USER_ID, OTV_USER_ID,SSH_USER_ID]
    );

    return [
        'progressPercent' => $progressPercent,
        'pendingUsers' => $pendingUsers,
        'doneUsers' => $doneUsers,
        'totalUsers' => $stats[0]['total_users'],
    ];
}



/**
 * Gets transparent recovery statistics for monitoring.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return array Statistics data
 */
function getTransparentRecoveryStats(array $SETTINGS): array
{
    // Count auto-recoveries in last 24h
    $autoRecoveriesLast24h = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
         WHERE label = %s
         AND date > %i',
        'auto_reencryption_success',
        time() - 86400
    );

    // Count failed recoveries (all time)
    $failedRecoveries = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
         WHERE label = %s',
        'auto_reencryption_failed'
    );

    // Count critical failures (all time)
    $criticalFailures = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
         WHERE label = %s',
        'auto_reencryption_critical_failure'
    );

    // Count users with transparent recovery enabled (have seed and backup)
    $usersMigrated = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . '
         WHERE user_derivation_seed IS NOT NULL
         AND private_key_backup IS NOT NULL
         AND disabled = 0'
    );

    // Count total active users (with a current private key in user_private_keys)
    $totalUsers = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . ' AS u
         WHERE u.disabled = 0
         AND EXISTS (SELECT 1 FROM ' . prefixTable('user_private_keys') . ' AS pk WHERE pk.user_id = u.id AND pk.is_current = 1)'
    );

    // Get recent recovery events (last 10)
    $recentEvents = DB::query(
        'SELECT l.date, l.label, l.qui, u.login
         FROM ' . prefixTable('log_system') . ' AS l
         INNER JOIN ' . prefixTable('users') . ' AS u ON u.id = l.qui
         WHERE l.label IN %ls
         ORDER BY l.date DESC
         LIMIT 10',
        ['auto_reencryption_success', 'auto_reencryption_failed', 'auto_reencryption_critical_failure']
    );

    // Calculate migration percentage
    $migrationPercentage = intval($totalUsers) > 0 ? round((intval($usersMigrated) / intval($totalUsers)) * 100, 2) : 0;

    // Calculate failure rate (last 30 days)
    $totalAttempts30d = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
         WHERE label IN %ls
         AND date > %i',
        ['auto_reencryption_success', 'auto_reencryption_failed'],
        time() - (30 * 86400)
    );

    $failures30d = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
         WHERE label = %s
         AND date > %i',
        'auto_reencryption_failed',
        time() - (30 * 86400)
    );

    $failureRate = intval($totalAttempts30d) > 0 ? round((intval($failures30d) / intval($totalAttempts30d)) * 100, 2) : 0;

    return [
        'auto_recoveries_last_24h' => intval($autoRecoveriesLast24h),
        'failed_recoveries_total' => intval($failedRecoveries),
        'critical_failures_total' => intval($criticalFailures),
        'users_migrated' => intval($usersMigrated),
        'total_users' => intval($totalUsers),
        'migration_percentage' => $migrationPercentage,
        'failure_rate_30d' => $failureRate,
        'recent_events' => $recentEvents,
    ];
}

/**
 * Check the integrity of the tables
 * 
 * @return array
 */
function tablesIntegrityCheck(): array
{
    // Get integrity tables file
    $integrityTablesFile = TEAMPASS_APP . '/includes/tables_integrity.json';
    if (file_exists($integrityTablesFile) === false) {
        return [
            'error' => true,
            'message' => "Integrity file has not been found.",
            'array' => [],
        ];
    }
    // Convert json to array
    $integrityTables = json_decode(file_get_contents($integrityTablesFile), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return [
            'error' => true,
            'message' => "Integrity file is corrupted",
            'array' => [],
        ];
    }
    // Get all tables
    $tables = [];
    foreach (DB::queryFirstColumn("SHOW TABLES") as $table) {
        $tables[] = str_replace(DB_PREFIX, "", $table);;
    }
    // Prepare the integrity check
    $tablesInError = [];
    // Check if the tables are in the integrity file
    foreach ($tables as $table) {
        $tableFound = false;
        $tableHash = "";
        foreach ($integrityTables as $integrityTable) {
            if ($integrityTable["table_name"] === $table) {
                $tableFound = true;
                $tableHash = $integrityTable["structure_hash"];
                break; // Sortir de la boucle si la table est trouvée
            }
        }

        if ($tableFound === true) {
            $createTable = DB::queryFirstRow("SHOW CREATE TABLE ".DB_PREFIX."$table");
            $currentHash = hash('sha256', $createTable['Create Table']);
            if ($currentHash !== $tableHash) {
                $tablesInError[] = DB_PREFIX.$table;
            }            
        }
    }
    return [
        'error' => false,
        'array' => $tablesInError,
        'message' => ""
    ];
}

/**
 * Simulate user key change duration
 * 
 * This function simulates the process of changing a user's encryption key by re-encrypting
 * a single item's share key. It estimates the total time required to re-encrypt all items
 * for the user based on the time taken for this single operation.
 * 
 * @param array $userInfo Associative array containing user information:
 *                        - 'id': User ID
 *                        - 'public_key': User's public key
 *                        - 'private_key': User's private key
 * @return float Estimated time in seconds to re-encrypt all items, or 0 if no items found
 */
function simulateUserKeyChangeDuration($userInfo): float
{
    $startTime = microtime(true);
    $timeExecutionEstimation = null;
    
    // Loop on items
    $item = DB::queryFirstRow(
        'SELECT i.id, i.pw, s.share_key, s.increment_id
        FROM ' . prefixTable('items') . ' i
        INNER JOIN ' . prefixTable('sharekeys_items') . ' s ON i.id = s.object_id
        WHERE i.perso = %i
            AND s.user_id = %i
        ORDER BY RAND()
        LIMIT 1',
        0,
        TP_USER_ID
    );

    if ($item !== null) {
        // Decrypt itemkey with admin key
        $itemKey = decryptUserObjectKey(
            $item['share_key'],
            $userInfo['private_key']
        );
        
        // Prevent to change key if its key is empty
        if (empty($itemKey) === true) {
            $share_key_for_item = '';
        } else {
            // Encrypt Item key
            $share_key_for_item = encryptUserObjectKey($itemKey, $userInfo['public_key']);
        }

        $duration = microtime(true) - $startTime;

        // Get all items in database
        $rows = DB::queryFirstRow(
            'SELECT count(*) as counter
            FROM ' . prefixTable('sharekeys_items') . ' s
            WHERE s.user_id = %i',
            TP_USER_ID
        );
        
        $timeExecutionEstimation = round($duration * intval($rows['counter']), 0);
        
        // Update variable
        DB::update(
            prefixTable('misc'),
            array(
                'valeur' => $timeExecutionEstimation,
                'updated_at' => time(),
            ),
            'type = %s AND intitule = %s',
            'admin',
            'task_duration_estimation'
        );
    }

    return $timeExecutionEstimation ?? 0;
}

/**
 * Query the WebSocket server for live stats via the WebSocket protocol.
 *
 * Opens a short-lived TCP connection, performs the WS handshake with a
 * temporary admin token, sends {"action":"get_stats"}, and returns the
 * stats array from the response.
 *
 * @param string $host WebSocket server host
 * @param int    $port WebSocket server port
 * @param int    $userId Current admin user ID (for token generation)
 *
 * @return array|null Stats array on success, null on any failure
 */
function queryWebSocketStats(string $host, int $port, int $userId): ?array
{
    try {
        // Generate a short-lived token (30 seconds) for this stats query
        $token = generateWebSocketToken($userId, 30);
        if ($token === null) {
            return null;
        }

        // Open TCP connection with 2-second timeout
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errno,
            $errstr,
            2,
            STREAM_CLIENT_CONNECT
        );
        if ($socket === false) {
            return null;
        }

        // Set read/write timeout
        stream_set_timeout($socket, 2);

        // Perform WebSocket upgrade handshake
        $wsKey = base64_encode(random_bytes(16));
        $path = '/?token=' . urlencode($token);
        $handshake = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$wsKey}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n";

        fwrite($socket, $handshake);

        // Read the upgrade response (read up to 2KB, should be plenty)
        $response = '';
        while (($line = fgets($socket, 2048)) !== false) {
            $response .= $line;
            // End of HTTP headers
            if (trim($line) === '') {
                break;
            }
        }

        // Verify 101 Switching Protocols
        if (strpos($response, '101') === false) {
            fclose($socket);
            return null;
        }

        // The server may send initial messages (e.g. auth_success)
        // Read and discard them until we get our stats response
        // First, send the get_stats request
        $payload = json_encode(['action' => 'get_stats']);
        fwrite($socket, wsEncodeFrame($payload));

        // Read response frames (try up to 5 frames to find our stats response)
        $stats = null;
        for ($i = 0; $i < 5; $i++) {
            $frame = wsReadFrame($socket);
            if ($frame === null) {
                break;
            }

            $data = json_decode($frame, true);
            if ($data !== null && ($data['type'] ?? '') === 'stats') {
                $stats = $data['stats'] ?? null;
                break;
            }
        }

        // Send close frame and clean up (server may have already closed the connection)
        @fwrite($socket, wsEncodeFrame('', 0x88));
        fclose($socket);

        return $stats;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Encode a payload into a WebSocket frame (client-side, masked).
 *
 * @param string $payload Data to send
 * @param int    $opcode  Frame opcode (0x01=text, 0x88=close)
 *
 * @return string Binary WebSocket frame
 */
function wsEncodeFrame(string $payload, int $opcode = 0x01): string
{
    $length = strlen($payload);
    $frame = chr(0x80 | $opcode); // FIN + opcode

    // Mask bit is always set for client frames
    if ($length < 126) {
        $frame .= chr(0x80 | $length);
    } elseif ($length < 65536) {
        $frame .= chr(0x80 | 126) . pack('n', $length);
    } else {
        $frame .= chr(0x80 | 127) . pack('J', $length);
    }

    // 4-byte masking key
    $mask = random_bytes(4);
    $frame .= $mask;

    // Apply mask to payload
    for ($i = 0; $i < $length; $i++) {
        $frame .= $payload[$i] ^ $mask[$i % 4];
    }

    return $frame;
}

/**
 * Read a single WebSocket frame from the socket.
 *
 * @param resource $socket TCP stream
 *
 * @return string|null Decoded payload or null on failure
 */
function wsReadFrame($socket): ?string
{
    // Read first 2 bytes (FIN/opcode + mask/length)
    $header = fread($socket, 2);
    if ($header === false || strlen($header) < 2) {
        return null;
    }

    $byte1 = ord($header[0]);
    $byte2 = ord($header[1]);
    $opcode = $byte1 & 0x0F;
    $masked = ($byte2 & 0x80) !== 0;
    $length = $byte2 & 0x7F;

    // Connection close frame
    if ($opcode === 0x08) {
        return null;
    }

    // Extended payload length
    if ($length === 126) {
        $ext = fread($socket, 2);
        if ($ext === false || strlen($ext) < 2) {
            return null;
        }
        $length = unpack('n', $ext)[1];
    } elseif ($length === 127) {
        $ext = fread($socket, 8);
        if ($ext === false || strlen($ext) < 8) {
            return null;
        }
        $length = unpack('J', $ext)[1];
    }

    // Read masking key if present (server frames are typically unmasked)
    $mask = null;
    if ($masked) {
        $mask = fread($socket, 4);
        if ($mask === false || strlen($mask) < 4) {
            return null;
        }
    }

    // Read payload
    $payload = '';
    $remaining = $length;
    while ($remaining > 0) {
        $chunk = fread($socket, $remaining);
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $payload .= $chunk;
        $remaining -= strlen($chunk);
    }

    // Unmask if needed
    if ($masked) {
        for ($i = 0; $i < $length; $i++) {
            $payload[$i] = $payload[$i] ^ $mask[$i % 4];
        }
    }

    return $payload;
}


function tpHealthNormalizeLogsModeForAdmin(string $mode): string
{
    $mode = trim(strtolower($mode));

    return in_array($mode, ['auto', 'manual'], true) === true ? $mode : 'auto';
}

function tpHealthSanitizeManualLogPathForAdmin(string $path): string
{
    return trim(str_replace("\0", '', $path));
}

function tpHealthIsAbsolutePathForAdmin(string $path): bool
{
    if ($path === '' || !str_starts_with($path, '/')) {
        return false;
    }

    // Resolve symlinks and ../ sequences via the parent directory
    // (the file itself need not exist yet).
    $dir = realpath(dirname($path));
    if ($dir === false) {
        return false;
    }

    // Rebuild resolved path and verify it still points inside the filesystem root.
    $resolved = $dir . '/' . basename($path);

    return str_starts_with($resolved, '/');
}

/**
 * Call Microsoft Graph for the "Test a user" check of the OAuth page.
 *
 * Only Microsoft Entra ID can be queried: OpenID Connect has no standard API to read the
 * groups of another user. A Graph refusal (403) is completed with the permissions to grant.
 *
 * @param array    $SETTINGS Teampass settings
 * @param Language $lang     Language of the administrator
 * @param callable $call     fn (OAuth2Controller): array, returning an {error, message, code} envelope
 *
 * @return array<string, mixed> The answer of $call, or {error: true, message} (HTML-escaped)
 */
function oauth2TestCallDirectory(array $SETTINGS, Language $lang, callable $call): array
{
    if (OAuth2Controller::isEntraEndpoint((string) ($SETTINGS['oauth2_client_endpoint'] ?? '')) === false) {
        return ['error' => true, 'message' => $lang->get('oauth2_test_generic_provider')];
    }

    try {
        // The constructor throws on an invalid configuration (multi-tenant)
        $answer = $call(new OAuth2Controller($SETTINGS));
    } catch (Throwable $e) {
        $answer = ['error' => true, 'message' => $e->getMessage(), 'code' => 0];
    }

    if ($answer['error'] === true) {
        error_log('TEAMPASS OAuth2 - test a user: ' . $answer['message']);
        $message = htmlspecialchars((string) $answer['message'], ENT_QUOTES, 'UTF-8');
        if ((int) ($answer['code'] ?? 0) === 403) {
            $message .= '<br>' . $lang->get('oauth2_test_graph_permissions');
        }

        return ['error' => true, 'message' => $message];
    }

    return $answer;
}

/**
 * Report of the "Test a user" check: for each directory user who signs in with the login,
 * what the next SSO sign-in would do, and what it reads.
 *
 * Read-only. Follows the sign-in (identify.php) through oauth2TestSignInOutcome(), on the
 * groups the sign-in reads (OAuth2Controller::entraUserGroups()).
 *
 * @param array    $SETTINGS      Teampass settings
 * @param Language $lang          Language of the administrator
 * @param string   $loginOrUpn    TeamPass login or UPN typed by the administrator
 * @param string   $groupsSetting Allowed groups for self-registration, as the page shows them
 *
 * @return array<string, mixed> {error, message} or {error: false, notice, users}
 */
function oauth2TestUserReport(array $SETTINGS, Language $lang, string $loginOrUpn, string $groupsSetting): array
{
    require_once __DIR__ . '/oauth2_self_register_logic.php';
    require_once __DIR__ . '/oauth2_test_user_logic.php';

    $login = oauth2LoginFromPrincipalName($loginOrUpn);
    if ($login === '') {
        return ['error' => true, 'message' => $lang->get('error_field_is_mandatory')];
    }

    $answer = oauth2TestCallDirectory(
        $SETTINGS,
        $lang,
        static fn (OAuth2Controller $controller): array => $controller->describeDirectoryUsers($loginOrUpn)
    );
    if ($answer['error'] === true) {
        return $answer;
    }

    $directoryUsers = is_array($answer['users'] ?? null) ? $answer['users'] : [];
    $report = ['error' => false, 'notice' => '', 'users' => []];
    if ($directoryUsers === []) {
        $report['notice'] = oauth2TestText($lang->get('oauth2_test_no_directory_user'), ['#login#' => $login]);

        return $report;
    }
    if (count($directoryUsers) > 1) {
        $report['notice'] = oauth2TestText(
            $lang->get('oauth2_test_homonyms'),
            ['#count#' => (string) count($directoryUsers), '#login#' => $login]
        );
    }

    $allowedGroups = oauth2ParseAllowedGroups($groupsSetting);
    $systemAccountIds = teampassGetSystemAccountIds();

    foreach ($directoryUsers as $directoryUser) {
        $userLogin = oauth2LoginFromPrincipalName((string) $directoryUser['userPrincipalName']);
        $groups = is_array($directoryUser['groups'] ?? null) ? $directoryUser['groups'] : [];

        // The account the login locates, as initialChecks::getUserInfo() reads it
        $account = DB::queryFirstRow(
            'SELECT id, login, auth_type, oauth2_identity, disabled
            FROM ' . prefixTable('users') . '
            WHERE login = %s AND deleted_at IS NULL',
            $userLogin
        );
        $account = is_array($account) === true ? $account : null;

        // Identity the sign-in binds the account to (OAuth2Controller::callback())
        $identityParts = OAuth2Controller::entraIdentity(['id' => $directoryUser['id']]);
        $identity = oauth2IdentityHash($identityParts['identityIssuer'], $identityParts['identitySubject']);
        $boundElsewhere = $identity === '' ? '' : (string) DB::queryFirstField(
            'SELECT login FROM ' . prefixTable('users') . ' WHERE oauth2_identity = %s AND id <> %i',
            $identity,
            (int) ($account['id'] ?? 0)
        );

        $outcome = oauth2TestSignInOutcome([
            'oauth2_enabled' => (int) ($SETTINGS['oauth2_enabled'] ?? 0) === 1,
            'directory_enabled' => is_bool($directoryUser['accountEnabled'] ?? null) ? $directoryUser['accountEnabled'] : null,
            'login' => $userLogin,
            'account' => $account,
            // The built-in administrator and the internal accounts, whatever the case of the login
            'reserved_account' => $account !== null && (
                $userLogin === 'admin'
                || (string) $account['login'] === 'admin'
                || in_array((int) $account['id'], $systemAccountIds, true)
            ),
            'identity' => $identity,
            'bound_elsewhere' => $boundElsewhere,
            'link_existing_accounts' => (int) ($SETTINGS['oauth2_link_existing_accounts'] ?? 0) === 1,
            'ldap_mode' => (int) ($SETTINGS['ldap_mode'] ?? 0) === 1,
            'deleted_homonym' => $account === null && (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE login LIKE %s AND deleted_at IS NOT NULL',
                $userLogin . '_deleted_%'
            ) > 0,
            'may_register' => oauth2UserMayRegister($allowedGroups, $groups),
        ]);

        // Roles of an account created at this sign-in, as externalAdCreateUser() resolves them
        $roles = null;
        $fallbackRole = false;
        if ($outcome['key'] === 'oauth2_test_create') {
            $roles = [];
            foreach (oauth2GroupsForRoleMatching($allowedGroups, $groups) as $group) {
                $titles = oauth2RoleTitleCandidates($group['displayName'] ?? null);
                if ($titles === []) {
                    continue;
                }
                $title = DB::queryFirstField(
                    'SELECT title FROM ' . prefixTable('roles_title') . ' WHERE title IN %ls',
                    $titles
                );
                if ($title !== null) {
                    $roles[] = oauth2RoleTitleAsGroupName((string) $title);
                }
            }
            if ($roles === [] && empty($SETTINGS['oauth_selfregistered_user_belongs_to_role']) === false) {
                $title = DB::queryFirstField(
                    'SELECT title FROM ' . prefixTable('roles_title') . ' WHERE id = %i',
                    (int) $SETTINGS['oauth_selfregistered_user_belongs_to_role']
                );
                if ($title !== null) {
                    $roles[] = oauth2RoleTitleAsGroupName((string) $title);
                    $fallbackRole = true;
                }
            }
            $roles = array_values(array_unique($roles));
        }

        $groupsView = [];
        foreach ($groups as $group) {
            $name = is_array($group) === true ? ($group['displayName'] ?? null) : null;
            $groupsView[] = [
                'name' => is_string($name) === true ? trim($name) : '',
                'id' => is_array($group) === true ? (string) ($group['id'] ?? '') : '',
                'allowed' => oauth2GroupIsAllowed($allowedGroups, $group),
            ];
        }

        $report['users'][] = [
            'userPrincipalName' => (string) $directoryUser['userPrincipalName'],
            'displayName' => (string) ($directoryUser['displayName'] ?? ''),
            'accepted' => $outcome['accepted'],
            'outcome' => oauth2TestText($lang->get($outcome['key']), $outcome['tokens']),
            'groups' => $groupsView,
            'roles' => $roles,
            'fallbackRole' => $fallbackRole,
        ];
    }

    return $report;
}

/**
 * Report of the "Check the allowed groups" button: what Microsoft Entra ID answers for each
 * entry of the self-registration list, to catch a typo or a name several groups share.
 *
 * @param array    $SETTINGS      Teampass settings
 * @param Language $lang          Language of the administrator
 * @param string   $groupsSetting Allowed groups for self-registration, as the page shows them
 *
 * @return array<string, mixed> {error, message} or {error: false, notice, groups}
 */
function oauth2CheckGroupsReport(array $SETTINGS, Language $lang, string $groupsSetting): array
{
    require_once __DIR__ . '/oauth2_self_register_logic.php';
    require_once __DIR__ . '/oauth2_test_user_logic.php';

    $allowedGroups = oauth2ParseAllowedGroups($groupsSetting);
    if ($allowedGroups === []) {
        return ['error' => false, 'notice' => $lang->get('oauth2_test_group_list_empty'), 'groups' => []];
    }

    $entries = array_values(array_filter(
        $allowedGroups,
        static fn (string $entry): bool => $entry !== OAUTH2_SELF_REGISTER_ANYONE
    ));
    $notice = count($entries) < count($allowedGroups) ? $lang->get('oauth2_test_group_anyone') : '';
    if ($entries === []) {
        return ['error' => false, 'notice' => $notice, 'groups' => []];
    }

    $answer = oauth2TestCallDirectory(
        $SETTINGS,
        $lang,
        static fn (OAuth2Controller $controller): array => $controller->checkGroupNames($entries)
    );
    if ($answer['error'] === true) {
        return $answer;
    }

    $groups = [];
    foreach (is_array($answer['groups'] ?? null) ? $answer['groups'] : [] as $entry) {
        $matches = is_array($entry['matches'] ?? null) ? $entry['matches'] : [];
        $key = oauth2TestGroupEntryKey($matches);
        $groups[] = [
            'entry' => (string) $entry['entry'],
            'found' => $matches !== [],
            'message' => $key === '' ? '' : oauth2TestText($lang->get($key), ['#count#' => (string) count($matches)]),
            'matches' => array_map(
                static fn ($group): array => [
                    'id' => is_array($group) === true ? (string) ($group['id'] ?? '') : '',
                    'name' => is_array($group) === true && is_string($group['displayName'] ?? null) ? $group['displayName'] : '',
                ],
                $matches
            ),
        ];
    }

    return ['error' => false, 'notice' => $notice, 'groups' => $groups];
}
