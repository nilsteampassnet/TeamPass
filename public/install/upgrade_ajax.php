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
 * @file      upgrade_ajax.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */
use TiBeN\CrontabManager\CrontabJob;
use TiBeN\CrontabManager\CrontabAdapter;
use TiBeN\CrontabManager\CrontabRepository;
use TeampassClasses\SuperGlobal\SuperGlobal;
use TeampassClasses\Language\Language;
use TeampassClasses\PasswordManager\PasswordManager;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\SessionManager\SessionManager;


// Buffer the whole answer. Any stray byte emitted before the session is started
// (a BOM, a warning displayed by a permissive php.ini, output coming from an
// included file) would otherwise make session_start() fail with "headers already
// sent" and turn the answer into an HTML fatal error the wizard cannot read.
ob_start();

/**
 * Answer with the JSON envelope expected by upgrade.php when PHP dies.
 *
 * Every case of this script answers with `[{"error": "...", "index": ""}]`. On a
 * fatal error PHP would instead return an HTML error page, which the wizard
 * cannot parse: it would stay stuck on its progress spinner with no message.
 * Registered as a shutdown function so the contract is honoured in every case.
 *
 * @return void
 */
function upgradeAjaxShutdownHandler(): void
{
    $error = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

    if ($error === null || in_array($error['type'], $fatalTypes, true) === false) {
        return;
    }

    // Drop what was buffered: it is either stray output or a partial answer.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $message = upgradeAjaxDiagnosticExcerpt(explode('Stack trace:', $error['message'], 2)[0]);
    error_log('TeamPass upgrade PHP failure in ' . basename($error['file']) . ':' . $error['line'] . ': ' . $message);
    http_response_code(500);
    $response = ['error' => 'The upgrade request failed. Check the PHP error log.', 'index' => ''];
    $token = $_SESSION['upgrade_csrf'] ?? '';
    $submitted = $_POST['upgrade_csrf'] ?? '';
    if (($_SESSION['user_granted'] ?? '') === '1' && is_string($token) && $token !== ''
        && is_string($submitted) && hash_equals($token, $submitted)) {
        $response['diagnostic'] = $message;
    }
    echo json_encode([$response], JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Bound diagnostic output and omit likely credentials, tokens or PHP source. */
function upgradeAjaxDiagnosticExcerpt(string $text): string
{
    $text = preg_split('/\[\s*\{/', $text, 2)[0];
    if (preg_match('/<\?php|-----BEGIN .*PRIVATE KEY-----|\b(?:authorization|password|db_passwd|upgrade_csrf|session_salt|secret|token)\s*[:=]/i', $text) === 1) {
        return '[sensitive output omitted]';
    }
    $text = preg_replace('/[a-z0-9+\/=_.-]{48,}/i', '[redacted]', $text) ?? '';

    return substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text) ?? ''), 0, 400);
}

register_shutdown_function('upgradeAjaxShutdownHandler');

$_SESSION = [];

function settingsConsistencyCheck(): array
{
    $settingsFile = __DIR__.'/../../app/config/settings.php';
    require_once $settingsFile;
    require_once __DIR__.'/tp.functions.php';

    if (defined('DB_PASSWD') === false && isset($pass) === true) {
        // We need to convert settings.php file from V2 to V3 format
        
        //Do a copy of the existing file
        if (!copy(
            $settingsFile,
            $settingsFile . '.' . date(
                'Y_m_d_H_i_s',
                mktime((int) date('H'), (int) date('i'), (int) date('s'), (int) date('m'), (int) date('d'), (int) date('y'))
            )
        )) {
            $error = error_get_last();
            $errorMessage = isset($error['message']) ? $error['message'] : 'Unknown error.';
            return [
                'error' => '[{
                    "error" : "Error: '.$errorMessage.'. Please do it by yourself and click on button Launch.",
                    "index" : ""
                }]',
                'value' => false
            ];
        }


        // Handle teampass-seckey.txt file
        if (file_exists(TEAMPASS_SECRETS.'/teampass-seckey.txt')) {
            // do a copy
            if (!copy(
                TEAMPASS_SECRETS.'/teampass-seckey.txt',
                TEAMPASS_SECRETS.'/teampass-seckey.txt' . '.' . date(
                    'Y_m_d_H_i_s',
                    mktime((int) date('H'), (int) date('i'), (int) date('s'), (int) date('m'), (int) date('d'), (int) date('y'))
                )
            )) {
                $error = error_get_last();
                $errorMessage = isset($error['message']) ? $error['message'] : 'Unknown error.';
                return [
                    'error' => '[{
                        "error" : "Error: '.$errorMessage.'. Please do it by yourself and click on button Launch.",
                        "index" : ""
                    }]',
                    'value' => false
                ];
            }

            // prepare new file
            $filesecure = generateRandomKey();
            define('SECUREFILE', $filesecure);
        } else {
            return [
                'error' => '[{
                    "error" : "'.TEAMPASS_SECRETS.'/teampass-seckey.txt file does not exist. Please recover it and click on button Launch.",
                    "index" : ""
                }]',
                'value' => false
            ];
        }


        // Ensure DB is read as UTF8
        if (defined('DB_ENCODING') === false) {
            define('DB_ENCODING', "utf8");
        }

        // Delete olf file
        unlink($settingsFile);
        // Now create new file
        $file_handled = fopen($settingsFile, 'w');

        // @phpstan-ignore function.impossibleType (DB_SSL may be false or array depending on SSL configuration)
        $dbSslData = is_array(DB_SSL) ? DB_SSL : ['key' => '', 'cert' => '', 'ca_cert' => '', 'ca_path' => '', 'cipher' => ''];

        $settingsTxt = '<?php
// DATABASE connexion parameters
define("DB_HOST", "' . DB_HOST . '");
define("DB_USER", "' . DB_USER . '");
define("DB_PASSWD", "' . DB_PASSWD . '");
define("DB_NAME", "' . DB_NAME . '");
define("DB_PREFIX", "' . DB_PREFIX . '");
define("DB_PORT", "' . DB_PORT . '");
define("DB_ENCODING", "' . DB_ENCODING . '");
define("DB_SSL", false); // if DB over SSL then comment this line
// if DB over SSL then uncomment the following lines
define("DB_SSL", array(
    "key" => "' . $dbSslData['key'] . '",
    "cert" => "' . $dbSslData['cert'] . '",
    "ca_cert" => "' . $dbSslData['ca_cert'] . '",
    "ca_path" => "' . $dbSslData['ca_path'] . '",
    "cipher" => "' . $dbSslData['cipher'] . '"
));
define("DB_CONNECT_OPTIONS", array(
    MYSQLI_OPT_CONNECT_TIMEOUT => 10
));
// TEAMPASS_SECRETS is now a constant defined in app/config/include.php (TEAMPASS_ROOT/secrets)
define("SECUREFILE", "' . SECUREFILE. '");';

		if (defined('IKEY') === true) $settingsTxt .= '
define("IKEY", "' . IKEY . '");';
		else $settingsTxt .= '
define("IKEY", "");';
		if (defined('SKEY') === true) $settingsTxt .= '
define("SKEY", "' . SKEY . '");';
		else $settingsTxt .= '
define("SKEY", "");';
		if (defined('HOST') === true) $settingsTxt .= '
define("HOST", "' . HOST . '");';
		else $settingsTxt .= '
define("HOST", "");';


        $settingsTxt .= '

if (isset($_SESSION[\'settings\'][\'timezone\']) === true) {
    date_default_timezone_set($_SESSION[\'settings\'][\'timezone\']);
}
';

        $fileCreation = fwrite(
            $file_handled,
            $settingsTxt
        );

        fclose($file_handled);
        if ($fileCreation === false) {
            return [
                'error' => '[{
                    "error" : "Setting.php file could not be created in /app/config/ folder. Please check the path and the rights.",
                    "index" : ""
                }]',
                'value' => false
            ];
        }

        return [
            'error' => '',
            'value' => true
        ];
    }

    // No need to create new settings.php file
    return [
        'error' => '',
        'value' => false
    ];
}

// Check and build if necessary the new settings.php file
$check = settingsConsistencyCheck();
$settingsFileNewlyCreated = $check['value'];

// Load functions
require_once __DIR__.'/../../app/sources/main.functions.php';

// init
loadClasses('DB');
// Resume the encrypted session opened by upgrade.php.
// SessionManager registers the EncryptedSessionProxy handler; a bare session_start()
// would read unintelligible encrypted bytes and return an empty $_SESSION.
SessionManager::getSession();

// Everything above must be silent. Anything buffered at this point is stray
// output that would corrupt the JSON answer, so log it and drop it.
if (ob_get_length() > 0) {
    error_log('TeamPass upgrade: unexpected output before the JSON answer: ' . upgradeAjaxDiagnosticExcerpt((string) ob_get_contents()));
    ob_clean();
}

$superGlobal = new SuperGlobal();
$lang = new Language();

error_reporting(E_ERROR | E_PARSE);

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

require_once TEAMPASS_ROOT . '/app/includes/language/english.php';
require_once TEAMPASS_ROOT . '/app/config/include.php';
require_once TEAMPASS_ROOT . '/app/config/settings.php';
require_once 'tp.functions.php';

// Prepare POST variables
$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_data = filter_input(INPUT_POST, 'data', FILTER_SANITIZE_FULL_SPECIAL_CHARS, FILTER_FLAG_NO_ENCODE_QUOTES);
$post_index = filter_input(INPUT_POST, 'index', FILTER_SANITIZE_NUMBER_INT);
$post_multiple = filter_input(INPUT_POST, 'multiple', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_login = filter_input(INPUT_POST, 'login', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_pwd = filter_input(INPUT_POST, 'pwd', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_fullurl = filter_input(INPUT_POST, 'fullurl', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_abspath = filter_input(INPUT_POST, 'abspath', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_no_previous_sk = filter_input(INPUT_POST, 'no_previous_sk', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_session_salt = filter_input(INPUT_POST, 'session_salt', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_previous_sk = filter_input(INPUT_POST, 'previous_sk', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_no_maintenance_mode = filter_input(INPUT_POST, 'no_maintenance_mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_prefix_before_convert = filter_input(INPUT_POST, 'prefix_before_convert', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_sk_path = filter_input(INPUT_POST, 'sk_path', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_url_path = filter_input(INPUT_POST, 'url_path', FILTER_SANITIZE_FULL_SPECIAL_CHARS);


// Test DB connexion
$pass = defuse_return_decrypted(DB_PASSWD);
$server = DB_HOST;
$pre = DB_PREFIX;
$database = DB_NAME;
$port = intval(DB_PORT);
$user = DB_USER;

try {
    $db_link = mysqli_connect(
        $server,
        $user,
        $pass,
        $database,
        $port
    );
    $res = 'Connection is successful';
    $db_link->set_charset(DB_ENCODING);
} catch (Exception $e) {
    echo '[{
        "error" : "Impossible to get connected to server. Ensure that file includes/config/settings.php exists and is correct.",
        "index" : ""
    }]';
    exit;
}

// Set Session
$superGlobal->put('CPM', 1, 'SESSION');
$superGlobal->put('db_encoding', 'utf8', 'SESSION');
$_SESSION['settings']['loaded'] = '';
if (empty($post_fullurl) === false) {
    $superGlobal->put('fullurl', $post_fullurl, 'SESSION');
}
if (empty($abspath) === false) {
    $superGlobal->put('abspath', $abspath, 'SESSION');
}

// Get Sessions
$session_url_path = $superGlobal->get('url_path', 'SESSION');

require_once TEAMPASS_ROOT . '/app/sources/upgrade_wizard.php';
require_once TEAMPASS_ROOT . '/app/sources/install_security_logic.php';

if (isset($post_type)) {
    switch ($post_type) {
        case 'step0':
            // Erase the session content and issue a new session identifier.
            // session_destroy() must not be used here: it closes the session, so the
            // upgrade grant stored below would be written to a dead session and lost.
            // The next steps would then find no grant at all. Regenerating keeps the
            // session usable and renews the identifier right after the credentials
            // check, which is also the expected protection against session fixation.
            $_SESSION = array();
            setcookie('pma_end_session');
            session_regenerate_id(true);

            require_once './libs/aesctr.php';
            
            // Check that the secrets directory and Defuse key file exist
            // TEAMPASS_SECRETS is now always defined in app/config/include.php as TEAMPASS_ROOT/secrets
            if (!is_dir(TEAMPASS_SECRETS)) {
                echo '[{'.
                    '"error" : "Secrets directory does not exist: ' . TEAMPASS_SECRETS . '. Please check your installation.",'.
                    '"index" : ""'.
                '}]';
                break;
            }
            if (defined('SECUREFILE') === true && !file_exists(TEAMPASS_SECRETS . '/' . SECUREFILE)) {
                echo '[{'.
                    '"error" : "Encryption key file not found in ' . TEAMPASS_SECRETS . '. Please check your installation.",'.
                    '"index" : ""'.
                '}]';
                break;
            }
            
            $_SESSION['settings']['cpassman_dir'] = '..';
            $passwordManager = new PasswordManager();

            // Connect to db and check user is granted
            $user_info = mysqli_fetch_array(
                mysqli_query(
                    $db_link,
                    'SELECT id, pw, admin FROM ' . $pre . "users
                    WHERE login='" . mysqli_escape_string($db_link, stripslashes($post_login)) . "'"
                )
            );
            
            if (empty($user_info['pw'])) {
                echo '[{'.
                    '"error" : "User is not allowed",'.
                    '"index" : ""'.
                '}]';
                $superGlobal->put('user_granted', '0', 'SESSION');
            } else {
                if ($passwordManager->verifyPassword($user_info['pw'], Encryption\Crypt\aesctr::decrypt(base64_decode($post_pwd), 'cpm', 128)) === true && $user_info['admin'] === '1') {
                    // The grant is stored as a string: every step compares it strictly
                    // against '1'. The administrator password is deliberately not kept
                    // in the session, it is never read back from there.
                    $superGlobal->put('user_granted', '1', 'SESSION');
                    $superGlobal->put('user_login', mysqli_escape_string($db_link, stripslashes($post_login)), 'SESSION');
                    $superGlobal->put('user_id', $user_info['id'], 'SESSION');
                    // The new assistant stays on the same page: it receives its tokens here
                    $_SESSION['upgrade_csrf'] = bin2hex(random_bytes(32));
                    echo '[{'.
                        '"error" : "",'.
                        '"index" : 1,'.
                        '"csrf" : "' . $_SESSION['upgrade_csrf'] . '",'.
                        '"proof" : "' . UpgradeWizardCheckpoint::statusProof() . '",'.
                        // Paths of the server: never in the page, which anyone can open
                        '"root" : ' . json_encode(TEAMPASS_ROOT, JSON_INVALID_UTF8_SUBSTITUTE) . ','.
                        '"secrets" : ' . json_encode(TEAMPASS_SECRETS, JSON_INVALID_UTF8_SUBSTITUTE) . ','.
                        '"info" : "' . base64_encode(json_encode(
                            array(mysqli_escape_string($db_link, stripslashes($post_login)), $post_pwd, $user_info['id'])
                        )) . '"'.
                    '}]';
                } else {
                    $superGlobal->put('user_granted', '0', 'SESSION');
                    echo '[{'.
                        '"error" : "User is not allowed",'.
                        '"index" : ""'.
                    '}]';
                }
            }

            break;

        case 'step1':
            $session_user_granted = $superGlobal->get('user_granted', 'SESSION');

            if (intval($session_user_granted) !== 1) {
                echo '[{'.
                    '"error" : "User not connected anymore",'.
                    '"index" : ""'.
                '}]';
                break;
            }

            $abspath = str_replace('\\', '/', $post_abspath);
            if (substr($abspath, strlen($abspath) - 1) == '/') {
                $abspath = substr($abspath, 0, strlen($abspath) - 1);
            }
            $okWritable            = true;
            $okExtensions          = true;
            $okTasksManager        = true;
            $okTUsersPasswordsSymfony = true;
            $okEncryptKey          = true;
            $okEngines             = true;
            $checks                = [];

            // ── Directories ──────────────────────────────────────────────
            $dirChecks = [
                '/app/config/settings.php'            => ['id' => 'upg-chk-settings',   'optional' => false, 'fix' => 'chown www-data:www-data app/config/settings.php && chmod 0640 app/config/settings.php'],
                '/app/config/'                         => ['id' => 'upg-chk-config',     'optional' => false, 'fix' => 'chown www-data:www-data app/config && chmod 0750 app/config'],
                '/app/includes/libraries/csrfp/libs/' => ['id' => 'upg-chk-csrfp-libs', 'optional' => false, 'fix' => 'chown www-data:www-data app/includes/libraries/csrfp/libs && chmod 0750 app/includes/libraries/csrfp/libs'],
                '/app/includes/libraries/csrfp/log/'  => ['id' => 'upg-chk-csrfp-log',  'optional' => false, 'fix' => 'chown www-data:www-data app/includes/libraries/csrfp/log && chmod 0750 app/includes/libraries/csrfp/log'],
                '/public/assets/avatars/'              => ['id' => 'upg-chk-avatars',    'optional' => true,  'fix' => 'chown www-data:www-data public/assets/avatars && chmod 0750 public/assets/avatars'],
                '/storage/files/'                      => ['id' => 'upg-chk-files',      'optional' => false, 'fix' => 'chown www-data:www-data storage/files && chmod 0750 storage/files'],
                '/storage/upload/'                     => ['id' => 'upg-chk-upload',     'optional' => true,  'fix' => 'chown www-data:www-data storage/upload && chmod 0750 storage/upload'],
                '/storage/backups/'                    => ['id' => 'upg-chk-backups',    'optional' => true,  'fix' => 'chown www-data:www-data storage/backups && chmod 0750 storage/backups'],
            ];

            $tab = array(
                $abspath . '/app/config/settings.php',
                $abspath . '/app/config/',
                $abspath . '/app/includes/libraries/csrfp/libs/',
                $abspath . '/app/includes/libraries/csrfp/log/',
                $abspath . '/public/assets/avatars/',
                $abspath . '/storage/files/',
                $abspath . '/storage/upload/',
                $abspath . '/storage/backups/',
            );
            foreach ($tab as $elem) {
                if (substr($elem, -1) === '/' && !is_dir($elem)) {
                    mkdir($elem, 0750, true);
                }
                $suffix = str_replace($abspath, '', $elem);
                $meta   = $dirChecks[$suffix] ?? ['id' => 'upg-chk-unknown', 'optional' => false, 'fix' => ''];
                $ok     = is_writable($elem);
                if (!$ok && !$meta['optional']) {
                    $okWritable = false;
                }
                $checks[] = [
                    'id'       => $meta['id'],
                    'status'   => $ok ? 'ok' : ($meta['optional'] ? 'warning' : 'error'),
                    'fix'      => $ok ? '' : $meta['fix'],
                    'found'    => $ok ? '' : setupAccessReason($elem, $abspath),
                ];
            }

            // ── Top-level directory security posture ─────────────────────
            // /storage/ must be writable (PHP may create sub-directories at runtime)
            $storageWritable = is_writable($abspath . '/storage');
            if (!$storageWritable) {
                $okWritable = false;
            }
            $checks[] = [
                'id'     => 'upg-chk-storage-writable',
                'status' => $storageWritable ? 'ok' : 'error',
                'fix'    => $storageWritable ? '' : 'chown www-data:www-data storage && chmod 0750 storage',
                'found'  => $storageWritable ? '' : setupAccessReason($abspath . '/storage', $abspath),
            ];

            // /secrets/ must be readable by the web server (encryption key access)
            $secretsReadable = is_readable(TEAMPASS_SECRETS);
            if (!$secretsReadable) {
                $okWritable = false;
            }
            $checks[] = [
                'id'     => 'upg-chk-secrets-readable',
                'status' => $secretsReadable ? 'ok' : 'error',
                'fix'    => $secretsReadable ? '' : 'chmod 0750 secrets && chown www-data:www-data secrets',
                'found'  => $secretsReadable ? '' : setupAccessReason(TEAMPASS_SECRETS, dirname(TEAMPASS_SECRETS)),
            ];

            // /app/ must NOT be writable by the web server (security: protect source code)
            $appWritable = is_writable($abspath . '/app');
            $checks[] = [
                'id'     => 'upg-chk-app-safe',
                'status' => $appWritable ? 'warning' : 'ok',
                'fix'    => $appWritable ? 'chown root:www-data app && chmod g-w,o-w app' : '',
                'found'  => $appWritable ? setupAccessReason($abspath . '/app', $abspath) : '',
            ];

            // /public/ must NOT be writable by the web server (security: protect webroot)
            $publicWritable = is_writable($abspath . '/public');
            $checks[] = [
                'id'     => 'upg-chk-public-safe',
                'status' => $publicWritable ? 'warning' : 'ok',
                'fix'    => $publicWritable ? 'chown root:www-data public && chmod g-w,o-w public' : '',
                'found'  => $publicWritable ? setupAccessReason($abspath . '/public', $abspath) : '',
            ];

            // ── PHP extensions ────────────────────────────────────────────
            foreach (['openssl', 'mbstring', 'bcmath', 'xml', 'curl'] as $ext) {
                $ok = extension_loaded($ext);
                if (!$ok) {
                    $okExtensions = false;
                }
                $checks[] = ['id' => 'upg-chk-' . $ext, 'status' => $ok ? 'ok' : 'error', 'fix' => ''];
            }

            // max_execution_time (0 means no limit)
            $current = (int) ini_get('max_execution_time');
            $ok = $current === 0 || $current >= 30;
            if (!$ok) {
                $okExtensions = false;
            }
            $checks[] = ['id' => 'upg-chk-exec-time', 'status' => $ok ? 'ok' : 'error', 'fix' => '', 'found' => $current === 0 ? 'no limit' : $current . ' seconds'];

            // PHP version
            $ok = version_compare(phpversion(), MIN_PHP_VERSION, '>=');
            if (!$ok) {
                $okExtensions = false;
            }
            $checks[] = ['id' => 'upg-chk-php-version', 'status' => $ok ? 'ok' : 'error', 'fix' => '', 'found' => 'PHP ' . PHP_VERSION . ($ok ? '' : ', ' . MIN_PHP_VERSION . ' or later is required')];

            // MySQL / MariaDB version
            $mysqlOk   = version_compare((string) $db_link->server_version, MIN_MYSQL_VERSION, '>=');
            $mariadbOk = version_compare((string) $db_link->server_version, MIN_MARIADB_VERSION, '>=');
            $ok = $mysqlOk || $mariadbOk;
            if (!$ok) {
                $okExtensions = false;
            }
            $checks[] = ['id' => 'upg-chk-mysql-version', 'status' => $ok ? 'ok' : 'error', 'fix' => '', 'found' => $db_link->server_info . ($ok ? '' : ', MySQL ' . MIN_MYSQL_VERSION . ' or MariaDB ' . MIN_MARIADB_VERSION . ' is required')];

            // Database storage engine — every TeamPass table must be InnoDB.
            // MyISAM caps an index key at 1000 bytes while the upgrade scripts create
            // indexes sized for InnoDB's 3072-byte prefix limit; on a legacy MyISAM
            // install the migration aborts with "Specified key was too long" (issue #5268).
            $badEngineTables = [];
            $engineRes = mysqli_query(
                $db_link,
                "SELECT TABLE_NAME, ENGINE
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = '" . mysqli_real_escape_string($db_link, $database) . "'
                   AND TABLE_NAME LIKE '" . mysqli_real_escape_string($db_link, $pre) . "%'
                   AND ENGINE IS NOT NULL
                   AND ENGINE <> 'InnoDB'"
            );
            if ($engineRes !== false) {
                while ($engineRow = mysqli_fetch_assoc($engineRes)) {
                    $badEngineTables[] = $engineRow['TABLE_NAME'] . ' (' . $engineRow['ENGINE'] . ')';
                }
                mysqli_free_result($engineRes);
            }
            $okEngines = count($badEngineTables) === 0;
            $checks[] = [
                'id'     => 'upg-chk-db-engine',
                'status' => $okEngines ? 'ok' : 'error',
                'fix'    => $okEngines ? '' : implode(', ', $badEngineTables),
            ];

            // Encryption key — check that the key file actually exists and is readable
            $okEncryptKey = file_exists(TEAMPASS_SECRETS.'/'.SECUREFILE) && is_readable(TEAMPASS_SECRETS.'/'.SECUREFILE);
            $checks[] = ['id' => 'upg-chk-encrypt-key', 'status' => $okEncryptKey ? 'ok' : 'error', 'fix' => ''];

            // Tasks manager. Only a running task blocks: the handler starts none between the copy of
            // the new files and the upgrade, so a waiting one could never leave the queue.
            $tasks = upgradeUnfinishedTasks($db_link, $pre);
            $okTasksManager = $tasks['running'] === 0;
            $checks[] = [
                'id'     => 'upg-chk-tasks',
                'status' => $okTasksManager ? 'ok' : 'error',
                'fix'    => '',
                'found'  => $okTasksManager === false
                    ? $tasks['running'] . ' running'
                    : ($tasks['waiting'] > 0 ? $tasks['waiting'] . ' waiting, for after the upgrade' : ''),
            ];

            // User password hashes
            @mysqli_query($db_link, "SELECT * FROM `" . $pre . "users` WHERE pw LIKE '\$2y\$10\$%'");
            $oldHashCount = @mysqli_affected_rows($db_link);
            if ($oldHashCount > 0 && TP_VERSION === '3.2.0') {
                //$okTUsersPasswordsSymfony = false;    // TODO
            }
            $checks[] = [
                'id'     => 'upg-chk-passwords',
                'status' => ($oldHashCount === 0) ? 'ok' : 'warning',
                'fix'    => ($oldHashCount > 0 ? $oldHashCount : ''),
                'found'  => ($oldHashCount > 0 ? $oldHashCount . ($oldHashCount === 1 ? ' account' : ' accounts') : ''),
            ];

            // ── Optional extensions ───────────────────────────────────────
            // posix / pcntl (CLI only)
            $cliModules = [];
            if (function_exists('exec')) {
                exec('php -m 2>/dev/null', $cliModules);
            }
            foreach (['posix', 'pcntl'] as $cliExt) {
                $ok = in_array($cliExt, $cliModules, true);
                $checks[] = ['id' => 'upg-chk-' . $cliExt, 'status' => $ok ? 'ok' : 'warning', 'fix' => ''];
            }

            // OPcache
            $opcacheMemMb = 0;
            $opcacheEnabled = extension_loaded('Zend OPcache') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
            if ($opcacheEnabled) {
                $opcacheMemMb = (int) ini_get('opcache.memory_consumption');
                $opcacheStatus = ($opcacheMemMb > 0 && $opcacheMemMb < 128) ? 'warning' : 'ok';
            } else {
                $opcacheStatus = 'warning';
            }
            $checks[] = ['id' => 'upg-chk-opcache', 'status' => $opcacheStatus, 'fix' => '', 'found' => $opcacheEnabled ? $opcacheMemMb . ' MB' : 'missing or turned off'];

            // PHP-FPM
            $checks[] = ['id' => 'upg-chk-fpm', 'status' => PHP_SAPI === 'fpm-fcgi' ? 'ok' : 'info', 'fix' => ''];

            // APCu
            $apcuEnabled = extension_loaded('apcu') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN);
            $checks[] = ['id' => 'upg-chk-apcu', 'status' => $apcuEnabled ? 'ok' : 'warning', 'fix' => '', 'found' => $apcuEnabled ? '' : 'missing or turned off'];

            // redis
            $checks[] = ['id' => 'upg-chk-redis', 'status' => extension_loaded('redis') ? 'ok' : 'info', 'fix' => ''];

            // ── Final error state ─────────────────────────────────────────
            if ($okWritable && $okExtensions && $okEncryptKey && $okTasksManager && $okTUsersPasswordsSymfony && $okEngines) {
                $error    = '';
                $nextStep = 2;
            } else {
                $error    = 'Some requirements are not met. Please check the list above.';
                $nextStep = 1;
            }

            echo '[{"error":"' . $error . '","index":"' . ($error === '' ? '' : $nextStep) . '","checks":' . json_encode($checks) . ',"infos":"' . $okWritable . ';' . $okExtensions . ';' . $okEncryptKey . ';' . $okTasksManager . '"}]';
            break;

            //==========================
        case 'wizard_restart':
        case 'step2':
            $wizard = UpgradeWizardCheckpoint::connectAuthorized();
            $res = '';
            if (!$wizard->acquire()) {
                UpgradeWizardCheckpoint::stop(409, 'An upgrade or database restore is in progress.');
            }
            require_once TEAMPASS_ROOT . '/app/sources/upgrade_cli.functions.php';
            if (tpUpgradeCliFindUnfinishedRun() !== null) {
                UpgradeWizardCheckpoint::stop(409, 'A command-line upgrade is unfinished. Resume or revert it from the command line first.');
            }
            $checkpoint = $wizard->read();
            $restart = $post_type === 'wizard_restart';
            $preservedMaintenance = null;
            $restartLegacy = false;
            if ($restart) {
                $revision = $_POST['revision'] ?? '';
                if ($checkpoint === null) {
                    UpgradeWizardCheckpoint::stop(409, 'The upgrade checkpoint changed. Check its status before restarting.');
                }
                $restartRevision = $wizard->status($checkpoint)['restartRevision'];
                if ($restartRevision === '' || !is_string($revision) || !hash_equals($restartRevision, $revision)) {
                    UpgradeWizardCheckpoint::stop(409, 'The upgrade checkpoint changed. Check its status before restarting.');
                }
                if ($checkpoint['phase'] !== 'complete') {
                    $preservedMaintenance = $checkpoint['maintenance'];
                    $restartLegacy = $checkpoint['session'] !== '';
                }
            } elseif ($checkpoint !== null && ($checkpoint['phase'] !== 'complete' || $wizard->compatible($checkpoint))) {
                if ($checkpoint['phase'] !== 'prepare' || !$wizard->compatible($checkpoint)) {
                    $resume = $wizard->status($checkpoint);
                    if ($resume['phase'] === 'complete' && $resume['state'] === 'ready') {
                        $_SESSION['setup_permissions_ready'] = 'upgrade';
                    }
                    $_SESSION['upgrade_needs_conversion'] = $resume['phase'] === 'conversion';
                    echo json_encode([['error' => '', 'index' => '', 'info' => 'The existing upgrade checkpoint was found.', 'checkpoint' => $resume]], JSON_THROW_ON_ERROR);
                    break;
                }
            }
            $dbVersion = (string) (mysqli_fetch_row(mysqli_query(
                $db_link,
                "SELECT valeur FROM `" . $pre . "misc` WHERE type = 'admin' AND intitule = 'teampass_version'"
            ))[0] ?? '');
            if ($restart || $checkpoint === null || $checkpoint['phase'] === 'complete') {
                $maintenance = $preservedMaintenance ?? '';
                if ($preservedMaintenance === null && (int) $post_no_maintenance_mode !== 1) {
                    $maintenance = (string) (mysqli_fetch_row(mysqli_query(
                        $db_link,
                        "SELECT valeur FROM `" . $pre . "misc` WHERE type = 'admin' AND intitule = 'maintenance_mode'"
                    ))[0] ?? '0') === '1' ? '1' : '0';
                }
                $previous = $checkpoint;
                $checkpoint = $wizard->prepare($maintenance, $restartLegacy || version_compare($dbVersion, '3.2.2', '<'));
                $wizard->save($checkpoint, $previous === null);
            }
            unset($_SESSION['setup_permissions_ready'], $_SESSION['setup_permissions_csrf']);
            //decrypt the password
            // AES Counter Mode implementation
            require_once './libs/aesctr.php';

            // Save the full URL confirmed in step 1. This runs before the version
            // scripts so that settings they rebuild from cpassman_url get the new
            // value. An instance moved to another path keeps the former URL
            // otherwise, and every absolute URL built from it answers 404.
            $siteUrl = refreshStoredSiteUrl(
                $db_link,
                $pre,
                empty($post_fullurl) === false ? (string) $post_fullurl : (string) $superGlobal->get('fullurl', 'SESSION')
            );
            if ($siteUrl['updated'] === true) {
                $res .= $siteUrl['previous'] === ''
                    ? 'Site URL saved: ' . $siteUrl['current']
                    : 'Site URL updated from ' . $siteUrl['previous'] . ' to ' . $siteUrl['current'];
            }

            //Get some infos from DB
            $cpmIsUTF8[0] = 0;
            if (@mysqli_fetch_row(
                mysqli_query(
                    $db_link,
                    'SELECT valeur FROM ' . $pre . "misc
                    WHERE type='admin' AND intitule = 'utf8_enabled'"
                )
            )) {
                $cpmIsUTF8 = mysqli_fetch_row(
                    mysqli_query(
                        $db_link,
                        'SELECT valeur FROM ' . $pre . "misc
                        WHERE type='admin' AND intitule = 'utf8_enabled'"
                    )
                );
            }
            $superGlobal->put('utf8_enabled', $cpmIsUTF8[0], 'SESSION');

            // Retrying preparation preserves the maintenance value captured before its first write.
            if ($checkpoint['maintenance'] !== '') {
                $maintenanceRow = mysqli_fetch_row(mysqli_query(
                    $db_link,
                    "SELECT valeur FROM `" . $pre . "misc` WHERE type = 'admin' AND intitule = 'maintenance_mode'"
                ));
                $maintenanceUpdate = mysqli_query(
                    $db_link,
                    is_array($maintenanceRow) === true
                        ? "UPDATE `" . $pre . "misc` SET `valeur` = '1' WHERE type = 'admin' AND intitule = 'maintenance_mode'"
                        : "INSERT INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`) VALUES ('admin', 'maintenance_mode', '1')"
                );
                if ($maintenanceUpdate === false) {
                    throw new RuntimeException('Could not enable maintenance mode: ' . mysqli_error($db_link));
                }
            }

            $_SESSION['upgrade_needs_conversion'] = (int) $cpmIsUTF8[0] !== 1 && version_compare($dbVersion, '2.1.26', '<');
            $checkpoint = $wizard->advance($checkpoint, $_SESSION['upgrade_needs_conversion'] ? 'conversion' : 'manifest');
            echo json_encode([['error' => '', 'index' => '', 'info' => $res, 'checkpoint' => $wizard->status($checkpoint)]], JSON_THROW_ON_ERROR);
            break;

            //==========================
        case 'step3':
            $wizard = UpgradeWizardCheckpoint::connectAuthorized();
            $wizard->track($wizard->claim('upgrade_ajax.php', 'step3'), 'manifest');

            //rename tables
            if (isset($post_prefix_before_convert) && $post_prefix_before_convert == 'true') {
                $tables = mysqli_query($db_link, 'SHOW TABLES');
                while ($table = mysqli_fetch_row($tables)) {
                    if (tableExists('old_' . $table[0]) != 1 && substr($table[0], 0, 4) != 'old_') {
                        mysqli_query($db_link, 'CREATE TABLE old_' . $table[0] . ' LIKE ' . $table[0]);
                        mysqli_query($db_link, 'INSERT INTO old_' . $table[0] . ' SELECT * FROM ' . $table[0]);
                    }
                }
            }

            // Quote identifiers as a whole: a database name may contain a dot (e.g. "my.teampass")
            $quotedDatabase = '`' . str_replace('`', '``', $database) . '`';

            //convert database
            mysqli_query(
                $db_link,
                'ALTER DATABASE ' . $quotedDatabase . '
                DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );

            //convert tables
            $res = mysqli_query($db_link, 'SHOW TABLES FROM ' . $quotedDatabase);
            while ($table = mysqli_fetch_row($res)) {
                if (substr($table[0], 0, 4) != 'old_') {
                    $quotedTable = $quotedDatabase . '.`' . str_replace('`', '``', $table[0]) . '`';
                    mysqli_query(
                        $db_link,
                        'ALTER TABLE ' . $quotedTable . '
                        CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                    );
                    mysqli_query(
                        $db_link,
                        'ALTER TABLE ' . $quotedTable . '
                        DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                    );
                }
            }

            echo '[{'.
                '"error" : "",'.
                '"index" : ""'.
            '}]';

            mysqli_close($db_link);
            break;

            //==========================

            //=============================
        case 'step5':
            $wizard = UpgradeWizardCheckpoint::connectAuthorized();
            $checkpoint = $wizard->claim('upgrade_ajax.php', 'step5');
            $wizard->track($checkpoint, 'complete');

            $returnStatus = array();
            // If settings.php file doesn't contain DB_HOST then regenerate it
            $settingsFile = TEAMPASS_ROOT . '/app/config/settings.php';
            include_once $settingsFile;
            $usesModernSettings = defined('DB_SSL');

            if (!$usesModernSettings) {
                //Do a copy of the existing file
                if (!copy(
                    $settingsFile,
                    $settingsFile . '.' . date(
                        'Y_m_d_H_i_s',
                        mktime((int) date('H'), (int) date('i'), (int) date('s'), (int) date('m'), (int) date('d'), (int) date('y'))
                    )
                )) {
                    echo '[{'.
                        '"error" : "Setting.php file already exists and cannot be renamed. Please do it by yourself and click on button Launch",'.
                        '"index" : ""'.
                    '}]';
                    break;
                } else {
                    unlink($settingsFile);
                }

                // CHeck if old sk.php exists.
                // If yes then get keys to database and delete it
                if (empty($post_sk_path) === false || defined('TEAMPASS_SECRETS') === true) {
                    $filename = (empty($post_sk_path) === false ? $post_sk_path : TEAMPASS_SECRETS) . '/sk.php';
                    if (file_exists($filename)) {
                        include_once $filename;
                        unlink($filename);

                        $filesecure = generateRandomKey();
                        define('SECUREFILE', $filesecure);

                        // Using the new Duo Web SDK akey is deprecated, not keeping track of it.
                        // SKEY
                        $tmp = mysqli_query(
                            $db_link,
                            "SELECT * FROM `" . $pre . "misc`
                            WHERE type = 'admin' AND intitule = 'duo_skey'"
                        );
                        if ($tmp) {
                            mysqli_query(
                                $db_link,
                                "UPDATE `" . $pre . "misc`
                                set valeur = '" . SKEY . "', type = 'admin', intitule = 'duo_skey'"
                            );
                        } else {
                            mysqli_query(
                                $db_link,
                                "INSERT INTO `" . $pre . "misc`
                                (`valeur`, `type`, `intitule`)
                                VALUES ('" . SKEY . "', 'admin', 'duo_skey')"
                            );
                        }

                        // IKEY
                        $tmp = mysqli_query(
                            $db_link,
                            "SELECT * FROM `" . $pre . "misc`
                            WHERE type = 'admin' AND intitule = 'duo_ikey'"
                        );
                        if ($tmp) {
                            mysqli_query(
                                $db_link,
                                "UPDATE `" . $pre . "misc`
                                set valeur = '" . IKEY . "', type = 'admin', intitule = 'duo_ikey'"
                            );
                        } else {
                            mysqli_query(
                                $db_link,
                                "INSERT INTO `" . $pre . "misc`
                                (`valeur`, `type`, `intitule`)
                                VALUES ('" . IKEY . "', 'admin', 'duo_ikey')"
                            );
                        }

                        // HOST
                        $tmp = mysqli_query(
                            $db_link,
                            "SELECT * FROM `" . $pre . "misc`
                            WHERE type = 'admin' AND intitule = 'duo_host'"
                        );
                        if ($tmp) {
                            mysqli_query(
                                $db_link,
                                "UPDATE `" . $pre . "misc`
                                set valeur = '" . HOST . "', type = 'admin', intitule = 'duo_host'"
                            );
                        } else {
                            mysqli_query(
                                $db_link,
                                "INSERT INTO `" . $pre . "misc`
                                (`valeur`, `type`, `intitule`)
                                VALUES ('" . HOST . "', 'admin', 'duo_host')"
                            );
                        }
                    }
                }

                // Ensure DB is read as UTF8
                if (DB_ENCODING === "") {
                    define('DB_ENCODING', "utf8");
                }

                // Now create new file
                $file_handled = fopen($settingsFile, 'w');

                $fileCreation = fwrite(
                    $file_handled,
                    '<?php
    // DATABASE connexion parameters
    define("DB_HOST", "' . DB_HOST . '");
    define("DB_USER", "' . DB_USER . '");
    define("DB_PASSWD", "' . defuse_return_decrypted(DB_PASSWD) . '");
    define("DB_NAME", "' . DB_NAME . '");
    define("DB_PREFIX", "' . DB_PREFIX . '");
    define("DB_PORT", "' . DB_PORT . '");
    define("DB_ENCODING", "' . DB_ENCODING . '");
    define("DB_SSL", false); // if DB over SSL then comment this line
    // if DB over SSL then uncomment the following lines
    //define("DB_SSL", array(
    //    "key" => "",
    //    "cert" => "",
    //    "ca_cert" => "",
    //    "ca_path" => "",
    //    "cipher" => ""
    //));
    define("DB_CONNECT_OPTIONS", array(
        MYSQLI_OPT_CONNECT_TIMEOUT => 10
    ));
    // TEAMPASS_SECRETS is now a constant defined in app/config/include.php (TEAMPASS_ROOT/secrets)

    if (isset($_SESSION[\'settings\'][\'timezone\']) === true) {
    date_default_timezone_set($_SESSION[\'settings\'][\'timezone\']);
    }
    '
                );

                fclose($file_handled);
                if ($fileCreation === false || $fileCreation === 0) {
                    UpgradeWizardCheckpoint::stop(500, 'Could not write the TeamPass settings file.');
                }
                $returnStatus[] = ['id' => 'step5_settingFile', 'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2"></i>'];
                // reload the file
                include TEAMPASS_ROOT . '/app/config/settings.php';

                // ensure the new constant is set
                define("DB_SSL", false);
                define("DB_CONNECT_OPTIONS", array(
                    MYSQLI_OPT_CONNECT_TIMEOUT => 10
                ));
            }

            // Manage saltkey.txt file
            if (empty($post_sk_path) === false || defined('TEAMPASS_SECRETS') === true) {
                array_push(
                    $returnStatus, 
                    array(
                        'id' => 'step5_saltkeyFile', 
                        'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2 mr-2"></i><span class="text-info font-italic">Nothing done</span>',
                    )
                );
            } else {
                array_push(
                    $returnStatus, 
                    array(
                        'id' => 'step5_saltkeyFile', 
                        'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2 mr-2"></i><span class="text-info font-italic">Nothing done</span>',
                    )
                );
            }

            $csrfDirectory = TEAMPASS_ROOT . '/app/includes/libraries/csrfp/libs';
            $csrfSample = $csrfDirectory . '/csrfp.config.sample.php';
            if (is_file($csrfSample)) {
                $csrfFailure = static function (string $message) use ($wizard, $checkpoint, $usesModernSettings): never {
                    error_log('TeamPass upgrade: ' . $message);
                    // Modern settings and the active CSRF path are unchanged, and version writes
                    // have not started. The lock is still held.
                    if ($usesModernSettings) {
                        $wizard->advance($checkpoint, 'finalize');
                    }
                    UpgradeWizardCheckpoint::stop(500, $message, 'csrf_configuration');
                };
                $data = @file_get_contents($csrfSample);
                if ($data === false) {
                    $csrfFailure('Could not read the CSRF configuration template.');
                }
                $newdata = str_replace('"CSRFP_TOKEN" => ""', '"CSRFP_TOKEN" => "' . bin2hex(openssl_random_pseudo_bytes(25)) . '"', $data);
                $newdata = str_replace('"tokenLength" => "25"', '"tokenLength" => "50"', $newdata);
                // Written between double quotes in a PHP file: "${...}" would be executed
                $jsUrl = installSanitizeSettingsValue($post_url_path . '/assets/lib/csrfp/csrfprotector.js');
                $newdata = str_replace('"jsUrl" => ""', '"jsUrl" => "' . $jsUrl . '"', $newdata);
                $newdata = str_replace('"verifyGetFor" => array()', '"verifyGetFor" => array("*page=items&type=duo_check*")', $newdata);
                $csrfFile = $csrfDirectory . '/csrfp.config.php';
                if (is_file($csrfFile)) {
                    $original = @file_get_contents($csrfFile);
                    $backup = $csrfFile . '.' . date('Y_m_d_H_i_s') . '.' . bin2hex(random_bytes(4));
                    if ($original === false || !writeUpgradeCsrfConfiguration($backup, $original)) {
                        $csrfFailure('Could not back up the CSRF configuration.');
                    }
                }
                if (!writeUpgradeCsrfConfiguration($csrfFile, $newdata)) {
                    $csrfFailure('Could not replace the CSRF configuration.');
                }
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($csrfFile, true);
                }

                array_push(
                    $returnStatus, 
                    array(
                        'id' => 'step5_csrfpFile', 
                        'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2 mr-2"></i>',
                    )
                );
            } else {
                array_push(
                    $returnStatus, 
                    array(
                        'id' => 'step5_csrfpFile', 
                        'html' => '<i class=\"fa-solid fa-circle-check fa-lg text-success ml-2 mr-2\"></i><span class=\"text-info font-italic\">Nothing done</span>',
                    )
                );
            }

            // update with correct version
            // 1st - check if teampass_version exists
            $data = mysqli_fetch_row(mysqli_query($db_link, "SELECT COUNT(*) FROM ".$pre . "misc WHERE type = 'admin' AND intitule = 'teampass_version';"));
            if ((int) $data[0] === 0) {
                // change variable name and put version
                mysqli_query(
                    $db_link,
                    "UPDATE `" . $pre . "misc`
                    SET `valeur` = '".TP_VERSION."', `intitule` = 'teampass_version'
                    WHERE intitule = 'cpassman_version' AND type = 'admin';"
                );
            } else {
                mysqli_query(
                    $db_link,
                    "UPDATE `" . $pre . "misc`
                    SET `valeur` = '".TP_VERSION."'
                    WHERE intitule = 'teampass_version' AND type = 'admin';"
                );
            }
            // teampass_version holds TP_VERSION only: record the complete release as well
            $data = mysqli_fetch_row(mysqli_query($db_link, "SELECT COUNT(*) FROM ".$pre . "misc WHERE type = 'admin' AND intitule = 'teampass_version_full';"));
            if ((int) $data[0] === 0) {
                mysqli_query(
                    $db_link,
                    "INSERT INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
                    VALUES ('admin', 'teampass_version_full', '".TP_VERSION.".".TP_VERSION_MINOR."');"
                );
            } else {
                mysqli_query(
                    $db_link,
                    "UPDATE `" . $pre . "misc`
                    SET `valeur` = '".TP_VERSION.".".TP_VERSION_MINOR."'
                    WHERE intitule = 'teampass_version_full' AND type = 'admin';"
                );
            }
            // ...and the schema level of these files, which the command-line upgrade stamps on its
            // pre-upgrade backup (files deployed later no longer tell which schema the data has).
            $data = mysqli_fetch_row(mysqli_query($db_link, "SELECT COUNT(*) FROM ".$pre . "misc WHERE type = 'admin' AND intitule = 'teampass_schema_level';"));
            mysqli_query(
                $db_link,
                (int) $data[0] === 0
                    ? "INSERT INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`) VALUES ('admin', 'teampass_schema_level', '" . (int) UPGRADE_MIN_DATE . "');"
                    : "UPDATE `" . $pre . "misc` SET `valeur` = '" . (int) UPGRADE_MIN_DATE . "' WHERE intitule = 'teampass_schema_level' AND type = 'admin';"
            );
            //<-- Add cronjob if not exist
            // get php location
            require_once 'tp.functions.php';
            $phpLocation = findPhpBinary();
            if (function_exists('exec') === false) {
                // exec() is disabled (e.g. Docker hardening). The crontab manager
                // relies on exec(), and in such environments the scheduler cron is
                // already provided by the host (system crontab / supervisord), so
                // skip the in-app crontab setup gracefully instead of crashing.
                array_push(
                    $returnStatus,
                    array(
                        'id' => 'step5_cronJob',
                        'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2 mr-2"></i><span class="text-info font-italic">Skipped — cron managed by the host</span>',
                    )
                );
            } elseif ($phpLocation['error'] === false) {
                // Instantiate the adapter and repository
                try {
                    $crontabAdapter = new CrontabAdapter();
                    $crontabRepository = new CrontabRepository($crontabAdapter);
                    $results = $crontabRepository->findJobByRegex('/Teampass\ scheduler/');
                    if (count($results) === 0) {
                        // Add the job
                        $crontabJob = new CrontabJob();
                        $crontabJob
                            ->setMinutes('*')
                            ->setHours('*')
                            ->setDayOfMonth('*')
                            ->setMonths('*')
                            ->setDayOfWeek('*')
                            ->setTaskCommandLine($phpLocation['path'] . ' ' . $SETTINGS['cpassman_dir'] . '/app/sources/scheduler.php')
                            ->setComments('Teampass scheduler');
                        
                        $crontabRepository->addJob($crontabJob);
                        $crontabRepository->persist();

                        array_push(
                            $returnStatus, 
                            array(
                                'id' => 'step5_cronJob', 
                                'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2 mr-2"></i> <b>If you had manually defined a job in crontab then you should remove it now.</b>',
                            )
                        );
                    } else {
                        array_push(
                            $returnStatus, 
                            array(
                                'id' => 'step5_cronJob', 
                                'html' => '<i class="fa-solid fa-circle-check fa-lg text-success ml-2 mr-2"></i><span class="text-info font-italic">Nothing done</span>',
                            )
                        );
                    }
                } catch (\Throwable $e) {
                    // Swallow any failure (including a disabled-function Error)
                    // so the crontab step can never abort the upgrade response.
                }
            } else {
                array_push(
                    $returnStatus, 
                    array(
                        'id' => 'step5_cronJob', 
                        'html' => '<i class="fa-solid fa-times-circle fa-lg text-danger ml-2 mr-2"></i> <b>The PHP path could not be found, please create manually the cron job (see documentation).</b>',
                    )
                );
            }

            
            //-->

            echo '[{'.
                '"error" : "",'.
                '"info" : "'.base64_encode(json_encode($returnStatus)).'",'.
                '"index" : ""'.
            '}]';

            break;

        case 'perform_database_dump':
            UpgradeWizardCheckpoint::authorize();
            $filename = '../../app/config/settings.php';

            include_once '../../app/sources/main.functions.php';
            $pass = defuse_return_decrypted($pass);

            $mtables = array();

            $mysqli = new mysqli($server, $user, $pass, $database, $port);
            if ($mysqli->connect_error) {
                die('Error : (' . $mysqli->connect_errno . ') ' . $mysqli->connect_error);
            }

            $results = $mysqli->query('SHOW TABLES');

            while ($row = $results->fetch_array()) {
                $mtables[] = $row[0];
            }

            // Prepare file
            $backup_file_name = 'sql-backup-' . date('d-m-Y--h-i-s') . '.sql';
            $fp = fopen('../../storage/files/' . $backup_file_name, 'a');

            foreach ($mtables as $table) {
                $contents = '-- Table `' . $table . "` --\n";
                if (fwrite($fp, $contents) === false) {
                    echo '[{'.
                        '"error" : "Backup fails - please do it manually",'.
                        '"index" : ""'.
                    '}]';
                    fclose($fp);
                    return false;
                }

                $results = $mysqli->query('SHOW CREATE TABLE ' . $table);
                while ($row = $results->fetch_array()) {
                    $contents = $row[1] . ";\n\n";
                    if (fwrite($fp, $contents) === false) {
                        echo '[{'.
                            '"error" : "Backup fails - please do it manually",'.
                            '"index" : ""'.
                        '}]';
                        fclose($fp);
                        return false;
                    }
                }

                $results = $mysqli->query('SELECT * FROM ' . $table);
                $row_count = $results->num_rows;
                $fields = $results->fetch_fields();
                $fields_count = count($fields);

                $insert_head = 'INSERT INTO `' . $table . '` (';
                for ($i = 0; $i < $fields_count; ++$i) {
                    $insert_head .= '`' . $fields[$i]->name . '`';
                    if ($i < $fields_count - 1) {
                        $insert_head .= ', ';
                    }
                }
                $insert_head .= ')';
                $insert_head .= " VALUES\n";

                if ($row_count > 0) {
                    $r = 0;
                    while ($row = $results->fetch_array()) {
                        if (($r % 400) == 0) {
                            //$contents .= $insert_head;
                            if (fwrite($fp, $insert_head) === false) {
                                echo '[{'.
                                    '"error" : "Backup fails - please do it manually",'.
                                    '"index" : ""'.
                                '}]';
                                fclose($fp);
                                return false;
                            }
                        }
                        //$contents .= '(';
                        if (fwrite($fp, '(') === false) {
                            echo '[{'.
                                '"error" : "Backup fails - please do it manually",'.
                                '"index" : ""'.
                            '}]';
                            fclose($fp);
                            return false;
                        }
                        for ($i = 0; $i < $fields_count; ++$i) {
                            $row_content = str_replace("\n", '\\n', $mysqli->real_escape_string($row[$i]));

                            switch ($fields[$i]->type) {
                                case 8:
                                case 3:
                                    //$contents .= $row_content;
                                    if (fwrite($fp, $row_content) === false) {
                                        echo '[{'.
                                            '"error" : "Backup fails - please do it manually",'.
                                            '"index" : ""'.
                                        '}]';
                                        fclose($fp);
                                        return false;
                                    }
                                    break;
                                default:
                                    //$contents .= "'".$row_content."'";
                                    if (fwrite($fp, "'" . $row_content . "'") === false) {
                                        echo '[{'.
                                            '"error" : "Backup fails - please do it manually",'.
                                            '"index" : ""'.
                                        '}]';
                                        fclose($fp);
                                        return false;
                                    }
                            }
                            if ($i < $fields_count - 1) {
                                //$contents .= ', ';
                                if (fwrite($fp, ', ') === false) {
                                    echo '[{'.
                                        '"error" : "Backup fails - please do it manually",'.
                                        '"index" : ""'.
                                    '}]';
                                    fclose($fp);
                                    return false;
                                }
                            }
                        }
                        if (($r + 1) == $row_count || ($r % 400) == 399) {
                            //$contents .= ");\n\n";
                            if (fwrite($fp, ");\n\n") === false) {
                                echo '[{'.
                                    '"error" : "Backup fails - please do it manually",'.
                                    '"index" : ""'.
                                '}]';
                                fclose($fp);
                                return false;
                            }
                        } else {
                            //$contents .= "),\n";
                            if (fwrite($fp, "),\n") === false) {
                                echo '[{'.
                                    '"error" : "Backup fails - please do it manually",'.
                                    '"index" : ""'.
                                '}]';
                                fclose($fp);
                                return false;
                            }
                        }
                        ++$r;
                    }
                }
            }

            fclose($fp);
			
            echo '[{'.
                '"error" : "",'.
                '"filename" : "'.$backup_file_name.'",'.
                '"index" : ""'.
            '}]';

            break;

        case 'perform_nestedtree_categories_population_3.0.0.18':
            $wizard = UpgradeWizardCheckpoint::connectAuthorized();
            $wizard->track($wizard->claim('upgrade_ajax.php', UpgradeWizardCheckpoint::CATEGORY_OPERATION), 'users');
            include_once 'upgrade_operations.php';
            installHandleFoldersCategories(
                [],
                $pre
            );

            echo '[{"error" : ""}]';

            break;

        case 'wizard_users_done':
            $wizard = UpgradeWizardCheckpoint::connectAuthorized();
            $checkpoint = $wizard->claim(UpgradeWizardCheckpoint::USERS_SCRIPT, 'user migration', true);
            $checkpoint = $wizard->advance($checkpoint, 'finalize');
            echo json_encode([['error' => '', 'checkpoint' => $wizard->status($checkpoint)]], JSON_THROW_ON_ERROR);
            break;
    
    }
}
//
