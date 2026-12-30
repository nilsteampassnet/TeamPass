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
 * @file      upgrade.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;

header('X-XSS-Protection: 1; mode=block');
header('X-Frame-Options: SameOrigin');

// **PREVENTING SESSION HIJACKING**
// Prevents javascript XSS attacks aimed to steal the session ID
ini_set('session.cookie_httponly', 1);

// **PREVENTING SESSION FIXATION**
// Session ID cannot be passed through URLs
ini_set('session.use_only_cookies', 1);

// Uses a secure connection (HTTPS) if possible
ini_set('session.cookie_secure', 0);

require_once './libs/SecureHandler.php';

// Without read access to app/config/, or without settings.php (loadClasses()
// requires it), the wizard dies with a bare HTTP 500; name the problem instead.
require_once dirname(__DIR__, 2) . '/app/sources/config_access_logic.php';
$configState = teampassConfigState(dirname(__DIR__, 2) . '/app/config');
if ($configState === 'unreadable') {
    teampassSendConfigAccessError(dirname(__DIR__, 2) . '/app/config');
    exit;
}
if ($configState === 'not_installed') {
    teampassSendMissingSettingsError(dirname(__DIR__, 2) . '/app/config');
    exit;
}

// Before loading any application code, check that all of it was replaced: an outdated
// file otherwise shows up later as an undefined constant or function. Landing page only.
if ($_POST === [] && !isset($_GET['step']) && !isset($_GET['skip_file_check'])) {
    require_once dirname(__DIR__, 2) . '/app/sources/upgrade_files_check.php';
    $filesCheck = tpUpgradeFilesCheckLines(tpUpgradeFilesCheck(dirname(__DIR__, 2)));
    if ($filesCheck !== []) {
        http_response_code(409);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>TeamPass Upgrade</title></head><body>'
            . '<h2>The upgrade cannot start: some files are not those of this release</h2>'
            . '<p>Copy the files of the release again, restart PHP (OPcache), then reload this page. '
            . 'With a git deployment, also run <code>git checkout HEAD -- public/install</code>.</p><ul>';
        foreach ($filesCheck as $line) {
            echo '<li><code>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</code></li>';
        }
        echo '</ul><p>If you changed these files on purpose, '
            . '<a href="upgrade.php?skip_file_check=1">continue anyway</a>.</p></body></html>';
        exit;
    }
}

require_once __DIR__.'/../../app/config/include.php';
require_once '../sources/main.functions.php';

// init
loadClasses();
$session = SessionManager::getSession();

// Prepare POST variables
$post_root_url = filter_input(INPUT_POST, 'root_url', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_step = filter_input(INPUT_POST, 'step', FILTER_SANITIZE_NUMBER_INT);
$post_actual_cpm_version = filter_input(INPUT_POST, 'actual_cpm_version', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_cpm_isUTF8 = filter_input(INPUT_POST, 'cpm_isUTF8', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_session_salt = filter_input(INPUT_POST, 'session_salt', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_url_path = filter_input(INPUT_POST, 'url_path', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_infotmp = filter_input(INPUT_POST, 'infotmp', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
if (($_SESSION['user_granted'] ?? '') === '1' && empty($_SESSION['upgrade_csrf'])) {
    $_SESSION['upgrade_csrf'] = bin2hex(random_bytes(32));
}
require_once TEAMPASS_ROOT . '/app/sources/upgrade_wizard.php';
$statusProof = UpgradeWizardCheckpoint::statusProof();
$showPermissionsReview = ($post_step ?? ($_GET['step'] ?? null)) === '6'
    && ($_SESSION['user_granted'] ?? '') === '1';
$showRestartControls = in_array((int) $post_step, [2, 3, 4, 5], true)
    && ($_SESSION['user_granted'] ?? '') === '1';

//###############
//# Function permits to get the value from a line
//###############
/**
 * @param string $val
 */
function getSettingValue($val)
{
    $val = trim(strstr($val, '='));

    return trim(str_replace('"', '', substr($val, 1, strpos($val, ';') - 1)));
}

//get infos from SETTINGS.PHP file
$filename = '../app/config/settings.php';
$events = '';

// Load settings (TEAMPASS_SECRETS is now defined in app/config/include.php, not in settings.php)
if (file_exists($filename)) {
    include_once $filename;
}

// Pre-flight: read the DB version to detect whether migrate_3.2.x.php needs to run.
// Only attempted when DB credentials are available (settings.php was loaded).
$dbVersion = null;
$dbVersionFull = null;
$needsMigration320 = false;
if (defined('DB_HOST') && defined('DB_USER') && defined('DB_PASSWD') && defined('DB_NAME') && defined('DB_PORT')) {
    try {
        $dbPassClear = defuseReturnDecrypted(DB_PASSWD);
        $dbLinkCheck = @mysqli_connect(DB_HOST, DB_USER, $dbPassClear, DB_NAME, (int) DB_PORT);
        if ($dbLinkCheck !== false) {
            $versionRow = mysqli_fetch_row(
                mysqli_query(
                    $dbLinkCheck,
                    "SELECT valeur FROM `" . DB_PREFIX . "misc` WHERE type='admin' AND intitule='teampass_version'"
                )
            );
            if (is_array($versionRow) && isset($versionRow[0])) {
                $dbVersion = $versionRow[0];
            }
            // teampass_version holds TP_VERSION only; the complete release that recorded it
            // is kept apart, and only by releases that know about it.
            $fullVersionRow = mysqli_fetch_row(
                mysqli_query(
                    $dbLinkCheck,
                    "SELECT valeur FROM `" . DB_PREFIX . "misc` WHERE type='admin' AND intitule='teampass_version_full'"
                )
            );
            if (is_array($fullVersionRow) && isset($fullVersionRow[0])) {
                $dbVersionFull = $fullVersionRow[0];
            }
            mysqli_close($dbLinkCheck);
        }
    } catch (Throwable $e) {
        // DB not yet configured or unreachable — silently skip
    }
}
// Starting version shown to the administrator: the complete release when it belongs to the
// recorded version (a stopped upgrade can leave an older release behind).
$dbVersionLabel = $dbVersion === null ? null : (string) $dbVersion;
if ($dbVersionFull !== null && $dbVersion !== null && str_starts_with((string) $dbVersionFull, $dbVersion . '.')) {
    $dbVersionLabel = (string) $dbVersionFull;
}
if ($dbVersion !== null
    && version_compare(TP_VERSION, '3.2.0', '>=')
    && version_compare($dbVersion, '3.2.0', '<')
) {
    $needsMigration320 = true;
}

// Check that at least PHP version is correct
if (version_compare(PHP_VERSION, MIN_PHP_VERSION, '>=')) {
    $phpVersionisOkay = true;
} else {
    $phpVersionisOkay = false;
}

// The new assistant does everything from one page: a posted step comes from the classic one
require_once TEAMPASS_ROOT . '/app/sources/ui_v2_logic.php';
if ($post_step === null
    && uiV2RequestedInterface($_GET['ui'] ?? '') !== 'classic'
    && uiV2IsForcedClassic() === false
    && uiV2IsBuilt('setup', TEAMPASS_ROOT . '/public/dist') === true
) {
    require TEAMPASS_ROOT . '/app/core/upgrade_v2.php';
    exit;
}

?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="en" lang="en">
    <head>
        <title>TeamPass Upgrade</title>
        
        <meta http-equiv='Content-Type' content='text/html;charset=utf-8' />
        <meta name="viewport" content="width=device-width, initial-scale=1"/>
        <meta http-equiv="x-ua-compatible" content="ie=edge"/>

        <link rel="stylesheet" href="css/install.css" type="text/css" />
        <link rel="stylesheet" href="../plugins/fontawesome-free/css/all.css">
        
        <!-- Theme style -->
        <link rel="stylesheet" href="../plugins/adminlte/css/adminlte.min.css">
        <link rel="stylesheet" href="../plugins/alertifyjs/css/alertify.min.css"/>
        <link rel="stylesheet" href="../plugins/alertifyjs/css/themes/bootstrap.min.css"/>
        
        
    </head>
    
    <body>
<?php
require_once TEAMPASS_ROOT . '/app/includes/language/english.php';
require_once TEAMPASS_ROOT . '/app/config/include.php';

if (empty($post_root_url) === false) {
    $_SESSION['fullurl'] = $post_root_url;
}

// In the new public/app/storage structure, DOCUMENT_ROOT points to public/ not the app root.
// TEAMPASS_ROOT is defined in include.php as dirname(dirname(__DIR__)) and always resolves
// to the application root regardless of where the webroot is located.
$abs_path = TEAMPASS_ROOT;
if (isset($_SERVER['HTTPS'])) {
    $protocol = 'https://';
} else {
    $protocol = 'http://';
}

$conversion_utf8 = false;

// HEADER
echo '
    <div id="top" class="center-screen">
        <div id="logo" class="lcol"><img src="../assets/images/teampass-logo2-home.png" /></div>
        <div class="lcol">
            <span class="header-title">'.strtoupper(TP_TOOL_NAME).'</span>
            <!--<span class="header-title-small"> v'.TP_VERSION.'</span>-->
        </div>
    <div id="content">
        <form name="install" method="post" action="">
        <div class="card card-default color-palette-box">
            <div class="card-header">
                <h3 class="card-title">
                    <i class="fas fa-people-carry mr-2"></i>Teampass upgrade
                </h3>
            </div>
            <div class="card-body">';

//HIDDEN THINGS
echo '
                <input type="hidden" id="step" name="step" value="', isset($post_step) ? $post_step : '', '" />
                <input type="hidden" id="actual_cpm_version" name="actual_cpm_version" value="', isset($post_actual_cpm_version) ? $post_actual_cpm_version : '', '" />
                <input type="hidden" id="cpm_isUTF8" name="cpm_isUTF8" value="', isset($post_cpm_isUTF8) ? $post_cpm_isUTF8 : '', '" />
                <input type="hidden" name="menu_action" id="menu_action" value="" />
                <input type="hidden" name="infotmp" id="infotmp" value="', isset($post_infotmp) ? $post_infotmp : '', '" />
                <input type="hidden" id="upgrade_csrf" value="', $_SESSION['upgrade_csrf'] ?? '', '" />
                <input type="hidden" id="upgrade_status_proof" value="', $statusProof, '" />
                <input type="hidden" id="wizard_revision" value="" />
                <input type="hidden" name="url_path" id="url_path" value="'.$protocol.$_SERVER['HTTP_HOST'].substr($_SERVER['PHP_SELF'], 0, strrpos($_SERVER['PHP_SELF'], '/') - 8).'" />
                <input type="hidden" name="session_salt" id="session_salt" value="', (isset($post_session_salt) && !empty($post_session_salt)) ? $post_session_salt : @$_SESSION['encrypt_key'], '" />';

if (!isset($_GET['step']) && !isset($post_step)) {
    //ETAPE O
    echo '
                <div class="row">';

    // Show a blocking warning when the filesystem migration has not been performed yet
    if ($needsMigration320 === true) {
        echo '
                    <div class="callout callout-danger col-12">
                        <h5><i class="fas fa-exclamation-circle mr-2"></i>Migration script required — do not proceed yet</h5>
                        <p>
                            Your database is at version <code>' . htmlspecialchars((string) $dbVersion) . '</code>
                            but the TeamPass code is at version <code>' . TP_VERSION . '</code>.
                        </p>
                        <p>
                            TeamPass 3.2.0 introduced a new directory layout (<code>app/</code>, <code>public/</code>, <code>storage/</code>).
                            Before running this upgrade wizard you must execute the migration script from the command line:
                        </p>
                        <pre class="bg-dark text-white p-2 rounded">php migrate_3.2.x.php</pre>
                        <p>
                            Once the script completes successfully, refresh this page and then proceed with the upgrade.<br>
                            See the <a href="https://documentation.teampass.net/#/install/upgrade" target="_blank" class="text-info">upgrade documentation</a> for full instructions.
                        </p>
                        <p class="mb-0"><strong>Do not click START until this step has been completed.</strong></p>
                    </div>';
    }

    echo '
                    <div class="callout callout-warning col-12">
                        <h5><i class="fas fa-info-circle mr-2"></i>Before you start</h5>
                        <p>
                            This wizard will upgrade your Teampass installation' . ($dbVersionLabel !== null
                                ? ' from version <code>' . htmlspecialchars($dbVersionLabel) . '</code>'
                                : '') . ' to version
                            <code>' . TP_VERSION . '.' . TP_VERSION_MINOR . '</code>.
                            The process may take several minutes depending on your data volume and server performance.
                        </p>
                        <p>
                            If you are upgrading from version 3.0.x or earlier, a One-Time Code will be generated
                            for every user and sent by email. Make sure all user accounts have a valid email address
                            before proceeding.
                        </p>
                    </div>

                    <div class="callout callout-info col-12">
                        <h5>Backup checklist — please complete all items before clicking START:</h5>
                        <p>
                        <ul>
                            <li><i class="fas fa-exclamation-circle mr-2 text-danger"></i>Clear your browser cache (<kbd>Ctrl + F5</kbd>)</li>
                            <li><i class="fas fa-exclamation-triangle mr-2 text-warning"></i>Create a dump of your database</li>
                            <li><i class="fas fa-exclamation-triangle mr-2 text-warning"></i>Create a zip archive of the current Teampass folder</li>
                            <li><i class="fas fa-info-circle mr-2 text-success"></i>Read the <a href="https://documentation.teampass.net" target="_blank" class="text-info">upgrade documentation</a></li>
                        </ul>
                        </p>';
    if ($phpVersionisOkay === false) {
        echo '
                        <div class="alert alert-danger mt-2 mb-0">
                            <i class="fas fa-exclamation-triangle mr-2"></i>
                            Minimum PHP version required is <code>' . MIN_PHP_VERSION . '</code>.
                            Your server is running <code>' . PHP_VERSION . '</code>.
                            Please upgrade PHP before proceeding.
                        </div>';
    }
    echo '
                    </div>
                </div>

                <div class="row card card-primary">
                    <div class="card-body col-12">
                        <div class="form-group">
                            <label>Administrator Login</label>
                            <input type="text" class="form-control" id="user_login" placeholder="Enter admin login">
                        </div>
                        <div class="form-group">
                            <label>Password</label>
                            <input type="password" class="form-control" id="user_pwd" placeholder="Enter admin password">
                        </div>
                        <div class="alert alert-warning hidden" id="res_step0"></div>
                    </div>
                </div>


                <input type="hidden" id="step0" name="step0" value="" />

            </div>';
// STEP1
} elseif (((isset($post_step) && $post_step == 1)
    || (isset($_GET['step']) && $_GET['step'] == 1))
    && ($_SESSION['user_granted'] ?? '') === '1'
) {
    //ETAPE 1
    echo '
            <div class="row">
                <div class="col-12">
                    <div class="card card-primary">
                        <div class="card-header">
                            <h5>Server information</h5>
                        </div>
                        <div class="card-body">
                            <div class="form-group">
                                <label>Absolute path to TeamPass folder</label>
                                <input type="text" class="form-control" id="root_path" value="'.$abs_path.'">
                            </div>
                            <div class="form-group">
                                <label>Full URL to TeamPass</label>
                                <input type="text" class="form-control" id="root_url" value="'.$protocol.$_SERVER['HTTP_HOST'].substr($_SERVER['PHP_SELF'], 0, strrpos($_SERVER['PHP_SELF'], '/') - 8).'">
                                <small class="form-text text-muted">
                                    This URL is saved in the settings and used to build every absolute URL of the application.
                                    Adjust it if TeamPass is reached through a different address than the one detected.
                                </small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-12">
                    <div class="card card-primary">
                        <div class="card-header">
                            <h5>Requirements check</h5>
                        </div>
                        <div class="card-body">

                            <div id="res_step1">
                            <div class="alert alert-info mb-3">
                                <i class="fa-solid fa-circle-info mr-1"></i>
                                The following items will be verified when you click <strong>Start</strong>.
                                For detailed explanations and remediation commands, see the
                                <a href="https://documentation.teampass.net/#/install/file-permissions" target="_blank" rel="noopener"><strong>file permissions documentation</strong></a>.
                            </div>

                            <p class="font-weight-bold mb-1">Writable directories</p>
                            <ul class="list-unstyled mb-3">
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div class="">
                                        <code>app/config/settings.php</code> <span class="badge badge-secondary">required</span>
                                        <span id="upg-chk-settings" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Settings file storing encrypted database credentials.</div>
                                        <div id="upg-chk-settings-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data app/config/settings.php &amp;&amp; chmod 0640 app/config/settings.php</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>app/config/</code> <span class="badge badge-secondary">required</span>
                                        <span id="upg-chk-config" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Configuration directory — written during upgrades only.</div>
                                        <div id="upg-chk-config-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data app/config &amp;&amp; chmod 0750 app/config</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>app/includes/libraries/csrfp/libs/</code> <span class="badge badge-secondary">required</span>
                                        <span id="upg-chk-csrfp-libs" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Stores <code>csrfp.config.php</code> (CSRF token). May be rewritten during upgrade.</div>
                                        <div id="upg-chk-csrfp-libs-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data app/includes/libraries/csrfp/libs &amp;&amp; chmod 0750 app/includes/libraries/csrfp/libs</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>app/includes/libraries/csrfp/log/</code> <span class="badge badge-secondary">required</span>
                                        <span id="upg-chk-csrfp-log" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">CSRF protection audit log written during normal operation.</div>
                                        <div id="upg-chk-csrfp-log-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data app/includes/libraries/csrfp/log &amp;&amp; chmod 0750 app/includes/libraries/csrfp/log</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>public/assets/avatars/</code> <span class="badge badge-light border">optional</span>
                                        <span id="upg-chk-avatars" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">User avatar images — only needed if avatar upload is enabled.</div>
                                        <div id="upg-chk-avatars-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data public/assets/avatars &amp;&amp; chmod 0750 public/assets/avatars</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>storage/files/</code> <span class="badge badge-secondary">required</span>
                                        <span id="upg-chk-files" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Background task trigger/lock files and restore logs.</div>
                                        <div id="upg-chk-files-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data storage/files &amp;&amp; chmod 0750 storage/files</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>storage/upload/</code> <span class="badge badge-light border">optional</span>
                                        <span id="upg-chk-upload" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Encrypted file attachments — only needed if file upload is enabled.</div>
                                        <div id="upg-chk-upload-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data storage/upload &amp;&amp; chmod 0750 storage/upload</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>storage/backups/</code> <span class="badge badge-light border">optional</span>
                                        <span id="upg-chk-backups" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">SQL backup files generated before schema migrations.</div>
                                        <div id="upg-chk-backups-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data storage/backups &amp;&amp; chmod 0750 storage/backups</code></div>
                                    </div>
                                </div>
                            </li>
                            </ul>

                            <p class="font-weight-bold mb-1">Directory security posture</p>
                            <ul class="list-unstyled mb-3">
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>storage/</code> <span class="badge badge-secondary">required — writable</span>
                                        <span id="upg-chk-storage-writable" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Parent runtime directory — must be writable so PHP can create sub-directories at runtime.</div>
                                        <div id="upg-chk-storage-writable-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown www-data:www-data storage &amp;&amp; chmod 0750 storage</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>secrets/</code> <span class="badge badge-secondary">required — readable</span>
                                        <span id="upg-chk-secrets-readable" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Encryption key directory — must be readable by the web server. Must not be web-accessible (outside webroot).</div>
                                        <div id="upg-chk-secrets-readable-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chmod 0750 secrets &amp;&amp; chown www-data:www-data secrets</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>app/</code> <span class="badge badge-warning">must not be writable</span>
                                        <span id="upg-chk-app-safe" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Application source code — must not be writable by the web server to prevent code tampering. Own it with a non-web-server account so PHP has read-only access (<code>0755</code> alone does not help if the web server owns the folder).</div>
                                        <div id="upg-chk-app-safe-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown root:www-data app &amp;&amp; chmod g-w,o-w app</code></div>
                                    </div>
                                </div>
                            </li>
                            <li class="mb-2">
                                <div class="d-flex align-items-start ml-3">
                                    <div>
                                        <code>public/</code> <span class="badge badge-warning">must not be writable</span>
                                        <span id="upg-chk-public-safe" style="min-width:20px" class="ml-2"></span>
                                        <div class="text-muted small">Webroot — must not be writable by the web server to prevent unauthorized file uploads into the web-accessible directory. Own it with a non-web-server account so PHP has read-only access (<code>0755</code> alone does not help if the web server owns the folder).</div>
                                        <div id="upg-chk-public-safe-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench"></i>Fix: <code>chown root:www-data public &amp;&amp; chmod g-w,o-w public</code></div>
                                    </div>
                                </div>
                            </li>
                            </ul>

                            <p class="font-weight-bold mb-1">PHP extensions &amp; environment</p>
                            <ul class="list-unstyled mb-0">
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>openssl</code></span> <span class="badge badge-secondary">required</span><span id="upg-chk-openssl" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"></span><span class="text-muted">PHP extension <code>mbstring</code></span> <span class="badge badge-secondary">required</span><span id="upg-chk-mbstring" style="min-width:20px" class="ml-2"></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>bcmath</code></span> <span class="badge badge-secondary">required</span><span id="upg-chk-bcmath" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"></span><span class="text-muted">PHP extension <code>xml</code></span> <span class="badge badge-secondary">required</span><span id="upg-chk-xml" style="min-width:20px" class="ml-2"></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>curl</code></span> <span class="badge badge-secondary">required</span><span id="upg-chk-curl" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"></span><span class="text-muted">PHP max_execution_time &ge; 30&thinsp;s</span> <span class="badge badge-secondary">required</span><span id="upg-chk-exec-time" style="min-width:20px" class="ml-2"></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP version &ge; '.MIN_PHP_VERSION.'</span> <span class="badge badge-secondary">required</span><span id="upg-chk-php-version" style="min-width:20px" class="ml-2"></span>'
                                . (version_compare(PHP_VERSION, NEXT_MIN_PHP_VERSION, '<')
                                    ? '<div class="text-warning small"><i class="fas fa-exclamation-triangle mr-1"></i>TeamPass releases published from ' . NEXT_MIN_PHP_VERSION_FROM . ' will require PHP <code>' . NEXT_MIN_PHP_VERSION . '</code> or later; this server runs <code>' . PHP_VERSION . '</code>.</div>'
                                    : '') . '</li>
                                <li class="mb-1 ml-3"></span><span class="text-muted">MySQL &ge; '.MIN_MYSQL_VERSION.' / MariaDB &ge; '.MIN_MARIADB_VERSION.'</span> <span class="badge badge-secondary">required</span><span id="upg-chk-mysql-version" style="min-width:20px" class="ml-2"></li>
                                <li class="mb-1 ml-3"><span class="text-muted">Database storage engine (all tables on <code>InnoDB</code>)</span> <span class="badge badge-secondary">required</span><span id="upg-chk-db-engine" style="min-width:20px" class="ml-2"></span><div id="upg-chk-db-engine-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench mr-1"></i>The following tables use an unsupported engine: <code id="upg-chk-db-engine-list"></code>. Convert each one with <code>ALTER TABLE &lt;table&gt; ENGINE=InnoDB;</code> before upgrading.</div></li>
                                <li class="mb-1 ml-3"></span><span class="text-muted">Encryption key (TEAMPASS_SECRETS)</span> <span class="badge badge-secondary">required</span><span id="upg-chk-encrypt-key" style="min-width:20px" class="ml-2"></li>
                                <li class="mb-1 ml-3"><span class="text-muted">No background task is running</span> <span class="badge badge-secondary">required</span><span id="upg-chk-tasks" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"><span class="text-muted">User password hashes compatibility</span> <span class="badge badge-light border">verified</span><span id="upg-chk-passwords" style="min-width:20px" class="ml-2"></span><div id="upg-chk-passwords-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench mr-1"></i><code>Some users still have their password hashed with the old algorithm. They need to log in to have their password automatically updated.</code></div></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>posix</code></span> <span class="badge badge-light border">optional &mdash; WebSocket</span><span id="upg-chk-posix" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>pcntl</code></span> <span class="badge badge-light border">optional &mdash; WebSocket</span><span id="upg-chk-pcntl" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"><span class="text-muted">Zend OPcache</span> <span class="badge badge-light border">optional &mdash; strongly recommended</span><span id="upg-chk-opcache" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP-FPM (fpm-fcgi)</span> <span class="badge badge-light border">optional &mdash; high-load</span><span id="upg-chk-fpm" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>APCu</code></span> <span class="badge badge-light border">optional &mdash; settings cache</span><span id="upg-chk-apcu" style="min-width:20px" class="ml-2"></span></li>
                                <li class="mb-1 ml-3"><span class="text-muted">PHP extension <code>redis</code></span> <span class="badge badge-light border">optional &mdash; Redis sessions</span><span id="upg-chk-redis" style="min-width:20px" class="ml-2"></span></li>
                            </ul>
                            </div>
                        
                        </div>
                    </div>
                </div>
            </div>
            <input type="hidden" id="step1" name="step1" value="" />';
// STEP2
} elseif (((isset($post_step) && $post_step == 2)
    || (isset($_GET['step']) && $_GET['step'] == 2))
    && ($_SESSION['user_granted'] ?? '') === '1'
) {
    // Do we have all database settings
    if (defined('DB_HOST')
        && defined('DB_USER')
        && defined('DB_PASSWD')
        && defined('DB_NAME')
        && defined('DB_PREFIX')
        && defined('DB_PORT')
    ) {
        $dbSettings = true;
    } else {
        $dbSettings = false;
    }
    require_once '../sources/main.functions.php';
    if (defined('DB_PASSWD_CLEAR') === false) {
        define('DB_PASSWD_CLEAR', defuseReturnDecrypted(DB_PASSWD));
    }
    //ETAPE 2
    echo '
        <div class="row">
            <div class="col-12">
                <div class="card card-',$dbSettings === true ? 'primary' : 'warning','">
                    <div class="card-header">
                        <h5>DataBase Informations</h5>
                    </div>
                    <div class="card-body">
                        <!--<div class="form-group">
                            <label>Host</label>
                            <input type="text" class="form-control" name="db_host" id="db_host" class="ui-widget" value="'.DB_HOST.'">
                        </div>
                        
                        <div class="form-group">
                            <label>Database name</label>
                            <input type="text" class="form-control" name="db_name" id="db_name" class="ui-widget" value="'.DB_NAME.'">
                        </div>
                        
                        <div class="form-group">
                            <label>Login</label>
                            <input type="text" class="form-control" name="db_user" id="db_user" class="ui-widget" value="'.DB_USER.'">
                        </div>
                        
                        <div class="form-group">
                            <label>Password</label>
                            <input type="password" class="form-control" name="db_pw" id="db_pw" class="ui-widget" value="'.DB_PASSWD_CLEAR.'">
                        </div>
                        
                        <div class="form-group">
                            <label>Prefix</label>
                            <input type="text" class="form-control" name="db_prefix" id="db_prefix" class="ui-widget" value="'.DB_PREFIX.'">
                        </div>
                        
                        <div class="form-group">
                            <label>Port</label>
                            <input type="text" class="form-control" name="db_port" id="db_port" class="ui-widget" value="'.DB_PORT.'">
                        </div>-->';

    // check if all database  info are available
    if ($dbSettings === true) {
        echo '
                        <div>
                        Database settings has been retreived.<br>
                        If you need to change them, please edit file `/app/config/settings.php` and relaunch the upgrade process.
                        </div>';
    } else {
        echo '
                        <div>
                        The database information has not been retreived from the settings file.<br>
                        You need to adapt the file `/app/config/settings.php` and relaunch the upgrade process.
                        </div>';
    }

    echo '
                        <a href="'.$protocol.$_SERVER['HTTP_HOST'].substr($_SERVER['PHP_SELF'], 0, strrpos($_SERVER['PHP_SELF'], '/') - 8).'/install/upgrade.php">Restart upgrade process</a>
                    </div>
                </div>

                <div class="card card-primary">
                    <div class="card-header">
                        <h5>Maintenance Mode</h5>
                    </div>
                    <div class="card-body">
                        <div>
                            <input type="checkbox" class="mr-2" id="no_maintenance_mode">
                            <label for="no_maintenance_mode">Don\'t activate the Maintenance mode</label>
                        </div>
                        <small class="form-text text-muted">
                            By default, the maintenance mode is enabled when an Update is performed. This prevents the use of TeamPass while the scripts are running.<br />
                            However, some administrators may prefer to warn the users in another way. Nevertheless, keep in mind that the update process may fail or even be corrupted due to parallel queries.
                        </small>
                    </div>
                </div>

                <div class="card card-primary">
                    <div class="card-header">
                        <h5>Database dump</h5>
                    </div>
                    <div class="card-body">
                        <div>
                            If you have NOT performed a dump of your database, please considere to create one now.
                        </div>
                        <div>
                            <a href="#" onclick="launch_database_dump(); return false;">Launch a new database dump</a>
                        </div>
                        <div>
                            <span id="dump_result" style="margin-top:4px;" class="card card-info"></span>
                        </div>
                    </div>
                </div>

                <!-- teampass_version = 2.1.27 and no encrypt_key in db -->
                <div class="callout card-warning hidden" id="no_encrypt_key">
                    <div class="card-header">
                        <h5>Database Origine</h5>
                    </div>
                    <div class="card-body">
                        <div>
                            Please select:&nbsp;<select id="no_key_selection">
                            <option value="false">-- select --</option>
                            <option value="no_previous_sk_sel">We have never used Teampass in an older version than 2.1.27(.x)</option>
                            <option value="previous_sk_sel">We have used Teampass in an older version (example: 2.1.26)</option>
                        </select>
                        <div id="previous_sk_div" style="display:none;">
                            <p>Please use the next field to enter the saltkey you used in previous version of Teampass. It can be retrieved by editing sk.php file (in case you are upgrading from a version older than 2.1.27) or a sk.php backup file (in case you are upgrading from 2.1.27).<br>
                            </p>
                            <label for="previous_sk">Previous SaltKey:&nbsp</label>
                            <input type="text" id="previous_sk" size="100px" value="'.@$_SESSION['encrypt_key'].'" />
                        </div>
                        </div>
                    </div>
                </div>

                <div style="margin-top:20px;font-weight:bold;text-align:center;min-height:27px;" id="res_step2"></div>
                <input type="hidden" id="step2" name="step2" value="">

            </div>
        </div>';


// STEP3
} elseif ((isset($post_step) && $post_step == 3 || isset($_GET['step']) && $_GET['step'] == 3)
    && isset($post_actual_cpm_version)
    && ($_SESSION['user_granted'] ?? '') === '1'
) {
    $conversion_utf8 = ($_SESSION['upgrade_needs_conversion'] ?? false) === true;
    echo '
        <div class="card card-primary">
            <div class="card-header">
                <h5>Converting database to UTF-8</h5>
            </div>
            <div class="card-body">
                <div>
                ', $conversion_utf8 === true ?
                'Notice that TeamPass is now only using UTF-8 charset.
                This step will convert the database to this charset.
                <div>
                <input type="checkbox" id="prefix_before_convert" class="mr-2"><label for="prefix_before_convert">Save previous tables before converting (prefix "old_" will be used)</label>
                </div>' :
                'The database is currently using UTF-8 charset <i class="fas fa-check-circle fa-lg text-success ml-3"></i>', '
                </div>
                <div class="alert alert-info mt-4 hidden" id="res_step3"></div>
            </div>
        </div>';
// STEP4
} elseif (((isset($post_step) && $post_step == 4)
    || (isset($_GET['step']) && $_GET['step'] == 4))
    && ($_SESSION['user_granted'] ?? '') === '1'
) {
    echo '
        <div class="card card-primary">
            <div class="card-header">
                <h5>Database updates</h5>
            </div>
            <div class="card-body">
                <small class="form-text text-muted">
                    The database needs to be adapted. This step can take a very long time depending on the data volume and server performance.
                </small>
                <div class="progress mt-2" style="height: 22px;">
                    <div class="progress-bar progress-bar-striped bg-primary"
                         id="step4_progress_bar"
                         role="progressbar"
                         style="width: 0%; transition: width 0.4s ease;"
                         aria-valuenow="0" aria-valuemin="0" aria-valuemax="100">
                    </div>
                </div>
                <div id="step4_progress_label" class="text-muted small mt-1 mb-1"></div>

                <div class="row card card-primary mt-2">
                    <div class="card-body col-12 font-weight-light" id="step4_progress" style="overflow-y: scroll; height:400px;">
                        Please click the button START.
                    </div>
                </div>

                <div class="hidden" id="change_pw_encryption">
                    <br />
                    <p><b>Encryption protocol of existing passwords now has to be started. It may take a very long time depending on the data volume and server performance.</b></p>
                    <p>
                        <div style="display:none;" id="change_pw_encryption_progress"></div>
                    </p>
                    <input type="button" value="Click to continue" id="but_encrypt_continu" onclick="newEncryptPw(0);" />
                    <input type="hidden" id="change_pw_encryption_start" value="" />
                    <input type="hidden" id="change_pw_encryption_total" value="" />
                </div>

                <div style="margin-top:20px;font-weight:bold;text-align:center;height:27px;" id="res_step4"></div>
                <input type="hidden" id="step4" name="step4" value="">
            </div>
        </div>';
// STEP5
} elseif (((isset($post_step) && $post_step == 5)
    || (isset($_GET['step']) && $_GET['step'] == 5))
    && ($_SESSION['user_granted'] ?? '') === '1'
) {
    //STEP 5
    echo '
        <h4>Finalization</h4>
        <div>
            <ul>
            <li>Regenerate settings.php file <span id="step5_settingFile"></span></li>
            <li>Anonymize saltkey file <span id="step5_saltkeyFile"></span></li>
            <li>Generate CSRFP config file <span id="step5_csrfpFile"></span></li>
            <li>Add new cron job <span id="step5_cronJob"></span></li>	
            </ul>
        </div>';

    echo '
        <div class="card card-primary">
            <div class="card-header">
                <h5>Encryption key</h5>
            </div>
            <div class="card-body">
                <small class="form-text text-muted">
                The encryption key is stored in <code>', TEAMPASS_SECRETS, '</code> (fixed path, no configuration needed).
                </small>
            </div>
        </div>';

    echo '
        <div class="alert alert-info mt-4 hidden" id="res_step5"></div>';
} elseif ($showPermissionsReview) {
    // STEP 6
    $permissionsFlow = 'upgrade';
    $upgradeComplete = false;
    try {
        $wizard = UpgradeWizardCheckpoint::connect();
        $checkpoint = $wizard->read();
        $upgradeComplete = $checkpoint !== null && $checkpoint['phase'] === 'complete'
            && !$checkpoint['pending'] && $wizard->compatible($checkpoint);
    } catch (Throwable $error) {
        error_log('TeamPass could not verify completion for the permission review: ' . get_class($error) . ': ' . $error->getMessage());
    }
    if ($upgradeComplete && ($_SESSION['setup_permissions_ready'] ?? '') !== $permissionsFlow) {
        // Rebuild the grant in the active wizard session when returning to the final page.
        unset($_SESSION['setup_permissions_csrf']);
        $_SESSION['setup_permissions_ready'] = $permissionsFlow;
    } elseif (!$upgradeComplete && ($_SESSION['setup_permissions_ready'] ?? '') === $permissionsFlow) {
        unset($_SESSION['setup_permissions_ready'], $_SESSION['setup_permissions_csrf']);
    }

    $homeUrl = ((isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] == 'on' || $_SERVER['HTTPS'] == 1) || isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https') ? 'https' : 'http').'://'.$_SERVER['HTTP_HOST'].substr($_SERVER['PHP_SELF'], 0, strrpos($_SERVER['PHP_SELF'], '/') - 8).'/index.php';
    echo '
        <h4>' . ($upgradeComplete ? 'Database upgrade completed — review file permissions' : 'Database upgrade — review file permissions') . '</h4>
        <div class="callout callout-info mt-4">
            <div>
                For news, help and information, visit <a href="https://teampass.net" target="_blank" class="text-info">TeamPass website</a>
            </div>
        </div>
        <div class="card card-outline card-warning mt-4">
            <div class="card-body d-flex flex-wrap align-items-center">
                <i class="fas fa-star text-warning fa-2x mr-3" aria-hidden="true"></i>
                <div class="flex-grow-1 mr-3">
                    <strong>Enjoying TeamPass ' . TP_VERSION . '.' . TP_VERSION_MINOR . '?</strong><br>
                    <span class="text-muted">If it serves your team well, a GitHub star takes a few seconds and helps other administrators find it.</span>
                </div>
                <a href="https://github.com/nilsteampassnet/TeamPass" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary mr-3">
                    <i class="fas fa-star mr-1"></i>Star on GitHub
                </a>
                <a href="https://alternativeto.net/software/teampass/about/" target="_blank" rel="noopener noreferrer">Like it on AlternativeTo</a>
            </div>
        </div>
        <div class="alert alert-primary mt-4">
            <i class="far fa-lightbulb text-warning mr-2 fa-lg"></i>It is recommended to clean the cache of your Web Browser before trying to log in.
        </div>
        ';
    require __DIR__ . '/permissions.view.php';
    if (!$upgradeComplete) {
        echo '<p><a href="upgrade.php">Return to the upgrade wizard</a></p>';
    }
} else {
    // A step was requested but the upgrade was never granted, or the session expired
    // before it could be used. Without this branch the page would simply show an empty
    // step with no explanation.
    echo '
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle mr-2"></i>Your upgrade session is not valid anymore.
            Please <a href="upgrade.php">start again</a> and confirm your administrator credentials.
        </div>';
}

echo '
            <div class="card-footer">
                <div class="d-flex flex-column flex-sm-row align-items-start align-items-sm-center justify-content-between">
                    <div>';
//buttons
if ($showPermissionsReview) {
    // The permission review has its own controls.
} elseif (!isset($post_step)) {
    echo '
            <input type="button" id="but_launch" data-step="step0" class="btn btn-primary" value="START">
            <input type="button" id="but_next" data-target="1" style="" class="btn btn-primary" value="NEXT" disabled="disabled">';
} elseif (intVal($post_step) === 3 && $conversion_utf8 === false && ($_SESSION['user_granted'] ?? null) === '1') {
    echo '
            <input type="button" id="but_next" data-target="4" class="btn btn-primary" value="NEXT">';
} elseif (intVal($post_step) === 3 && $conversion_utf8 === true && ($_SESSION['user_granted'] ?? null) === '1') {
    echo '
            <input type="button" id="but_launch" data-step="step'.$post_step.'" class="btn btn-primary" value="START">
            <input type="button" id="but_next" data-target="'.(intval($post_step) + 1).'" class="btn btn-primary" value="NEXT" disabled="disabled">';
} else {
    echo '
            <input type="button" id="but_launch" data-step="step'.$post_step.'" class="btn btn-primary" value="START" />
            <input type="button" id="but_next" data-target="'.(intval($post_step) + 1).'" class="btn btn-primary" value="NEXT" disabled="disabled">';
}

echo '</div>';
if ($showRestartControls) {
    echo '
                <button type="button" id="wizard_restart" class="btn btn-outline-secondary mt-3 mt-sm-0 d-none"
                    aria-haspopup="dialog" data-toggle="modal" data-target="#wizard_restart_modal" disabled>
                    <i class="fas fa-redo mr-1" aria-hidden="true"></i>
                    Restart from the first script
                </button>';
}
echo '
                </div>
            </div>
        </div>
        </form>
    </div>';
if ($showRestartControls) {
    echo '
    <div class="modal fade" id="wizard_restart_modal" tabindex="-1" role="dialog"
        aria-labelledby="wizard_restart_title" aria-describedby="wizard_restart_description" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title" id="wizard_restart_title">
                        <i class="fas fa-exclamation-triangle mr-2" aria-hidden="true"></i>Restart the upgrade?
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body" id="wizard_restart_description">
                    <p>Restarting clears the saved progress and reruns the migration scripts from the beginning.</p>
                    <p class="mb-0">Make sure you have a usable pre-upgrade backup and have addressed the cause of any previous failure.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" id="wizard_restart_cancel" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="button" id="wizard_restart_confirm" class="btn btn-warning">Restart upgrade</button>
                </div>
            </div>
        </div>
    </div>';
}
//FOOTER
echo '
    <div id="footer">
        <div style="width:500px; font-size:16px;">
            '.TP_TOOL_NAME.' '.TP_VERSION.' &#169; copyright 2009-'.date("Y").'
        </div>
        <div style="float:right;margin-top:-15px;">
        </div>
    </div>';
?>
    </div>

</body>
</html>


<script type="text/javascript" src="js/aes.min.js"></script>
<!-- jQuery -->
<script src="../plugins/jquery/jquery.min.js"></script>
<!-- jQuery -->
<script src="../plugins/jqueryUI/jquery-ui.min.js"></script>
<!-- Popper -->
<script src="../plugins/popper/umd/popper.min.js"></script>
<!-- Bootstrap -->
<script src="../plugins/bootstrap/js/bootstrap.bundle.min.js"></script>
<!-- AdminLTE -->
<script src="../plugins/adminlte/js/adminlte.min.js"></script>
<!-- Altertify -->
<script type="text/javascript" src="../plugins/alertifyjs/alertify.min.js"></script>




<script type="text/javascript">
var wizardStatusChecks = 0;
var wizardWriteRetries = 0;


$(function(){
    $('#wizard_restart_modal')
        .on('show.bs.modal', function() {
            alertify.dismissAll();
        })
        .on('shown.bs.modal', function() {
            document.getElementById('wizard_restart_cancel').focus({ preventScroll: true });
        });
    $('#wizard_restart_confirm').on('click', restartWizardUpgrade);

    // click on button NEXT
    $("#but_next").click(function(event) {
        $("#step").val($(this).data("target"));
        document.install.submit();
    });

    $("#dump_done").click(function(event) {
        if($("#dump_done").is(':checked')) {
            $("#but_next").prop("disabled", false);
        } else {
            $("#but_next").prop("disabled", true);
        }
    });

    $("#no_key_selection").change(function() {
        if ($("#no_key_selection").val() === "no_previous_sk_sel") {
            $("#previous_sk_div").hide();
            $("#previous_sk").val("");
        } else if ($("#no_key_selection").val() === "previous_sk_sel") {
            $("#previous_sk_div").show();
        }
    });

    // click on button START
    $('#but_launch').click(function() {
        var currentStep = $(this).data('step'),
            postData = '';
        offerWizardRestart(null);
        // STEP 0
        if (currentStep === 'step0') {
            $("#res_step0").html("").addClass("hidden");
            if ($("#user_login").val() === "" || $("#user_pwd").val() === "") {
                alertify
                    .error('<i class="fas fa-ban mr-2">[ERROR] You must provide credentials</i>', 10)
                    .dismissOthers();
                return false;
            }

            postData = {
                type : currentStep,
                login : $("#user_login").val(),
                pwd : window.btoa(aesEncrypt($("#user_pwd").val()))
            }
            
        } else if (currentStep === 'step1') {
            postData = {
                type : currentStep,
                abspath : $("#root_path").val(),
                fullurl : $("#root_url").val()
            }
        } else if (currentStep === 'step2') {
            postData = {
                type : currentStep,
                abspath : $("#root_path").val(),
                fullurl : $("#root_url").val(),
                no_maintenance_mode : $('#no_maintenance_mode').prop('checked') === true ? 1 : 0
            }
        } else if (currentStep === 'step3') {
            postData = {
                type : currentStep,
                abspath : $("#root_path").val(),
                fullurl : $("#root_url").val(),
                prefix_before_convert : $('#prefix_before_convert').prop("checked")
            }

        } else if (currentStep === "step4") {
            $('#but_launch').prop('disabled', true);
            wizardStatusChecks = 0;
            wizardWriteRetries = 0;
            manageUpgradeScripts();
            return false;

        } else if (currentStep === "step5") {
            postData = {
                type : currentStep,
                url_path : $("#url_path").val()
            }
        }

        postData.upgrade_csrf = $('#upgrade_csrf').val();

        alertify
            .message('<i class="fas fa-cog fa-spin fa-2x"></i>', 0)
            .dismissOthers();
        if (currentStep === 'step1') {
            // For step1, keep the pre-built HTML structure; just reset icon spans and hide hints
            $('#res_step1 [id^="upg-chk-"]').not('[id$="-hint"]').html('')
            $('#res_step1 [id$="-hint"]').addClass('d-none')
            $('#res_step1').addClass('hidden')
        } else {
            $("#res_"+currentStep).html("").addClass("hidden");
        }

        const upgradeRequest = {
            url: "upgrade_ajax.php",
            type : "POST",
            dataType : "json",
            data : postData,
            success : function(response, status, jqXHR){
                $('#but_launch').prop('disabled', false);
                const data = upgradeParseAjaxResponse(response);
                if (data === false || typeof data.error !== 'string') {
                    upgradeAjaxFailure(jqXHR, 'parsererror', '#res_' + currentStep, 'upgrade_ajax.php (' + currentStep + ')');
                    return;
                }
                // manage error
                if (data.error !== "") {
                    const errorText = $('<div>').text(data.error).html();
                    $('#but_next').prop('disabled', true);

                    if (currentStep === 'step1' && data.checks) {
                        var iconMapErr = {
                            'ok':      '<i class="fa-solid fa-circle-check text-success"></i>',
                            'warning': '<i class="fa-solid fa-triangle-exclamation text-warning"></i>',
                            'error':   '<i class="fa-solid fa-circle-minus text-danger"></i>',
                            'info':    '<i class="fa-solid fa-circle-info text-info"></i>'
                        }
                        $.each(data.checks, function(i, chk) {
                            $('#' + chk.id).html(iconMapErr[chk.status] || '')
                            if (chk.fix && chk.status !== 'ok') {
                                $('#' + chk.id + '-hint').removeClass('d-none')
                                if ($('#' + chk.id + '-list').length) {
                                    $('#' + chk.id + '-list').text(chk.fix)
                                }
                            }
                        })
                        $('#res_step1').removeClass('hidden')
                    } else if (data.info !== "") {
                        $('#res_'+currentStep).html(data.info).removeClass("hidden");
                    }
                    alertify
                        .error('<i class="fas fa-exclamation-triangle mr-2"></i>  '+errorText, 5)
                        .dismissOthers();

                    if (currentStep === 'step0') {
                        $("#res_step0").html('<i class="fa-solid fa-exclamation-triangle mr-2"></i>'+errorText).removeClass("hidden");
                    }
                } else {
                    if (currentStep === 'step5' && (!data.checkpoint || data.checkpoint.phase !== 'complete')) {
                        showWizardBlocked(data.checkpoint, '#res_step5');
                        return;
                    }
                    $("#step").val(data.index);
                    $('#but_next').prop('disabled', false);

                    // Special
                    if (currentStep === 'step0') {
                        $("#infotmp").val(data.info);
                    } else if (currentStep === 'step1') {
                        if (data.checks) {
                            var iconMap = {
                                'ok':      '<i class="fa-solid fa-circle-check text-success"></i>',
                                'warning': '<i class="fa-solid fa-triangle-exclamation text-warning"></i>',
                                'error':   '<i class="fa-solid fa-circle-minus text-danger"></i>',
                                'info':    '<i class="fa-solid fa-circle-info text-info"></i>'
                            }
                            $.each(data.checks, function(i, chk) {
                                $('#' + chk.id).html(iconMap[chk.status] || '')
                                if (chk.fix && chk.status !== 'ok') {
                                    $('#' + chk.id + '-hint').removeClass('d-none')
                                    if ($('#' + chk.id + '-list').length) {
                                        $('#' + chk.id + '-list').text(chk.fix)
                                    }
                                }
                            })
                        }
                        $('#res_step1').removeClass('hidden');
                    } else if (currentStep === 'step2') {

                        $('#res_step2').text(data.info).removeClass('hidden');
                        const checkpoint = data.checkpoint;
                        if (!checkpoint || checkpoint.state !== 'ready') {
                            showWizardBlocked(checkpoint, '#res_step2');
                            return;
                        }
                        const nextStep = { conversion: 3, finalize: 5, complete: 6 }[checkpoint.phase] || 4;
                        $('#but_next').data('target', nextStep);
                        offerWizardRestart(checkpoint, '#res_step2');
                    } else if (currentStep === 'step3') {
                        if (!data.checkpoint || data.checkpoint.phase !== 'manifest') {
                            showWizardBlocked(data.checkpoint, '#res_step3');
                            return;
                        }
                    } else if (currentStep === 'step5') {
                        $("#res_step5").html("Operations are successfully completed.").removeClass("hidden");

                        // The detailed report is base64 encoded JSON. It only refines the
                        // display, so a malformed payload must not throw here: the spinner
                        // is dismissed further down and would otherwise run forever.
                        var res = null;
                        try {
                            res = JSON.parse(atob(data.info));
                        } catch (e) {
                            res = null;
                        }

                        if (res !== null) {
                            $.each(res, function(index, value) {
                                $('#'+value.id).html(value.html);
                            });
                        }
                    }

                    // Display
                    alertify
                        .success('<i class="fas fa-thumbs-up mr-2">  Done</i>', 5)
                        .dismissOthers();
                }
            },
            error : function(jqXHR, textStatus) {
                $('#but_launch').prop('disabled', false);
                upgradeAjaxFailure(jqXHR, textStatus, '#res_' + currentStep, 'upgrade_ajax.php (' + currentStep + ')');
            }
        };

        function sendUpgradeStep() {
            $('#but_launch').prop('disabled', true);
            return $.ajax(upgradeRequest);
        }

        if (currentStep === 'step3' || currentStep === 'step5') {
            $('#but_launch').prop('disabled', true);
            const readyPhase = currentStep === 'step3' ? 'conversion' : 'finalize';
            const completedPhase = currentStep === 'step3' ? 'manifest' : 'complete';
            const resultContainer = '#res_' + currentStep;
            return requestWizardCheckpoint(function(checkpoint) {
                if (checkpoint.state === 'ready' && checkpoint.phase === completedPhase) {
                    $(resultContainer).text('The server confirmed that this step completed.').removeClass('hidden');
                    $('#but_next').prop('disabled', false);
                    alertify.success('Step completed', 5).dismissOthers();
                } else if (checkpoint.state === 'ready' && checkpoint.phase === readyPhase) {
                    postData.revision = checkpoint.revision;
                    sendUpgradeStep();
                } else {
                    showWizardBlocked(checkpoint, resultContainer);
                }
            }, null, resultContainer);
        }
        return sendUpgradeStep();
    });

});

function aesEncrypt(text)
{
    return Aes.Ctr.encrypt(text, "cpm", 128);
}


function updateProgressBar(current, total)
{
    if (total <= 0) return;
    var pct = Math.round((current / total) * 100);
    $('#step4_progress_bar')
        .css('width', pct + '%')
        .attr('aria-valuenow', pct)
        .text(pct + '%');
    $('#step4_progress_label').text('Script ' + current + ' / ' + total);
}

function requestWizardCheckpoint(onSuccess, onFailure, container = '#res_step5') {
    return $.ajax({
        url: 'upgrade_scripts_manager.php',
        type: 'POST',
        dataType: 'json',
        timeout: 5000,
        data: { upgrade_csrf: $('#upgrade_csrf').val(), upgrade_status_proof: $('#upgrade_status_proof').val() },
    }).done(function(response, status, jqXHR) {
        const checkpoint = upgradeParseAjaxResponse(response);
        if (checkpoint && ['ready', 'busy', 'idle', 'review'].includes(checkpoint.state)) {
            onSuccess(checkpoint);
        } else {
            (onFailure || defaultFailure)(jqXHR, 'parsererror');
        }
    }).fail(onFailure || defaultFailure);

    function defaultFailure(jqXHR, textStatus) {
        $('#but_launch').prop('disabled', false);
        upgradeAjaxFailure(jqXHR, textStatus, container, 'upgrade_scripts_manager.php (status)');
    }
}

function showWizardBlocked(checkpoint, container) {
    $('#but_next').prop('disabled', true);
    $('#but_launch').prop('disabled', false);
    if (container === '#step4_progress' || container === '#res_step3' || container === '#res_step5') {
        $('#but_launch').val('Check upgrade status');
    }
    let message = 'The server could not confirm a safe next step. Check the upgrade and PHP logs before proceeding.';
    if (checkpoint && checkpoint.state === 'busy') {
        message = 'An upgrade request is still running. Check the status again in a moment.';
    } else if (checkpoint && checkpoint.state === 'review') {
        const context = checkpoint.file ? checkpoint.file + ' (' + checkpoint.operation + ', batch ' + checkpoint.batch + ')' : checkpoint.operation;
        message = 'Review required for ' + context + '. The step was not replayed.';
    } else if (checkpoint && checkpoint.state === 'idle') {
        message = 'No upgrade checkpoint was found. Complete the preparation step first.';
    }
    $(container).prepend($('<div>').addClass('text-danger').text(message)).removeClass('hidden');
    offerWizardRestart(checkpoint, container);
    alertify.error('Upgrade paused', 5).dismissOthers();
}

function offerWizardRestart(checkpoint, container) {
    const action = checkpoint && /^[0-9a-f]{32}$/.test(checkpoint.restartRevision)
        ? { revision: checkpoint.restartRevision, container: container } : null;
    $('#wizard_restart').data('action', action).toggleClass('d-none', !action).prop('disabled', !action);
}

function restartWizardUpgrade() {
    const button = $('#wizard_restart');
    const action = button.data('action');
    if (!action) {
        return;
    }
    button.data('action', null).prop('disabled', true);
    $('#but_launch, #but_next').prop('disabled', true);
    $('#wizard_restart_modal').modal('hide');
    $.post('upgrade_ajax.php', {
        type: 'wizard_restart',
        upgrade_csrf: $('#upgrade_csrf').val(),
        revision: action.revision,
        no_maintenance_mode: $('#no_maintenance_mode').prop('checked') === true ? 1 : 0,
    }, function(response, status, jqXHR) {
        const result = upgradeParseAjaxResponse(response);
        const next = result && result.checkpoint;
        if (result && result.error === '' && next && next.state === 'ready'
            && ['conversion', 'manifest'].includes(next.phase)) {
            $('#step').val(next.phase === 'conversion' ? 3 : 4);
            document.install.submit();
            return;
        }
        showRestartFailure(jqXHR, result && result.error ? 'applicationerror' : 'parsererror');
    }, 'json').fail(showRestartFailure);

    function showRestartFailure(jqXHR, textStatus) {
        $('#but_launch').prop('disabled', false).trigger('focus');
        upgradeAjaxFailure(jqXHR, textStatus, action.container, 'upgrade_ajax.php (restart)');
    }
}

function manageUpgradeScripts(previous) {
    requestWizardCheckpoint(function(checkpoint) {
        wizardStatusChecks = 0;
        if (checkpoint.state === 'busy') {
            if ($('#wizard_waiting').length === 0) {
                $('#step4_progress').append($('<div>', { id: 'wizard_waiting' }).text('Waiting for the running upgrade request to finish.'));
            }
            setTimeout(function() { manageUpgradeScripts(previous); }, 2000);
            return;
        }
        $('#wizard_waiting').remove();
        if (checkpoint.state !== 'ready') {
            showWizardBlocked(checkpoint, '#step4_progress');
        } else if (previous && previous.revision === checkpoint.revision && wizardWriteRetries++ >= 1) {
            showWizardBlocked(checkpoint, '#step4_progress');
        } else {
            if (previous && previous.revision !== checkpoint.revision) {
                wizardStatusChecks = 0;
                wizardWriteRetries = 0;
            }
            continueUpgrade(checkpoint);
        }
    }, function(jqXHR, textStatus) {
        if (previous && jqXHR.status !== 403 && wizardStatusChecks++ < 5) {
            setTimeout(function() { manageUpgradeScripts(previous); }, 2000);
        } else {
            $('#wizard_waiting').remove();
            $('#but_launch').prop('disabled', false);
            upgradeAjaxFailure(jqXHR, textStatus, '#step4_progress', 'upgrade_scripts_manager.php (status)', true);
        }
    });
}

function continueUpgrade(checkpoint) {
    if (!checkpoint || checkpoint.state !== 'ready' || !/^[0-9a-f]{32}$/.test(checkpoint.revision)) {
        showWizardBlocked(checkpoint, '#step4_progress');
        return;
    }
    $('#wizard_revision').val(checkpoint.revision);
    if (checkpoint.phase === 'manifest' || checkpoint.phase === 'categories') {
        updateProgressBar(Math.min(checkpoint.index, checkpoint.total - 1), checkpoint.total);
        runUpdate(checkpoint);
    } else if (checkpoint.phase === 'users') {
        updateProgressBar(checkpoint.total, checkpoint.total);
        migrateUsersToV3('step1', '', 'init', createRandomId(), 0, false, 0);
    } else if (['prepare', 'conversion', 'finalize', 'complete'].includes(checkpoint.phase)) {
        const step = { prepare: 2, conversion: 3, finalize: 5, complete: 6 }[checkpoint.phase];
        $('#but_next').data('target', step).prop('disabled', false);
        offerWizardRestart(checkpoint, '#step4_progress');
        alertify.success('The server confirmed the migration checkpoint.', 5).dismissOthers();
    } else {
        showWizardBlocked(checkpoint, '#step4_progress');
    }
}

var usersList = [],
    previousStep = '',
    usersRestList = [];
/**
    * We need to migrate all users
    * This will change the users encryption and generate a OTC
    *
    * @return void
    */
function migrateUsersToV3(step, data, number, rand_number, loop_start, loop_finished, tp_user_done)
{
    const count_in_loop = <?php echo (int) NUMBER_ITEMS_IN_BATCH;?>;
    let userSteps = {};


    // Decode data
    var newData = '';
    if (data !== '' && step === 'step1') {
        newData = JSON.parse(window.atob(data));
    }

    if (step === 'step1') {
        userInfo = '';
        // Show progress to user
        $("#user_"+rand_number).html("User id " + newData.id + " done <i class=\"fas fa-thumbs-up\" style=\"color:green\"></i>");

        if (newData !== '') {
            usersList.push(newData);
        }
        
        if (usersRestList.length > 0) {
            number = usersRestList[0];
            usersRestList.shift();
        } else if (number !== 'init') {
            number = 'end';
        }
        //console.log('List of next users');
        //console.log(JSON.stringify(usersRestList) + " ; Number = "+number)
        
        rand_number = createRandomId();
        $("#step4_progress").html("<div>" + getTime() + " - <span id='user_"+rand_number+"'>Treating User account ... <i class=\"fas fa-cog fa-spin\" style=\"color:orange\"></i></span></div>"+ $("#step4_progress").html());
        // --
        // --
    } else {
        // Prepare array                
        if (usersList[number] !== undefined) {
            userSteps = {
                'step1' : {
                    'text' : 'Users public / private keys were generated if needed',
                    'number' : 0,
                    'start' : 0
                },
                'step2' : {
                    'text' : 'User '+usersList[number].id+' - All ITEMS keys generated',
                    'number' : 0,
                    'start' : 0
                },
                'step3' : {
                    'text' : 'User '+usersList[number].id+' - All LOGS keys generated',
                    'number' : number,
                    'start' : 0
                },
                'step4' : {
                    'text' : 'User '+usersList[number].id+' - All FIELDS keys generated',
                    'number' : number,
                    'start' : 0
                },
                'step5' : {
                    'text' : 'User '+usersList[number].id+' - All SUGGESTIONS keys generated',
                    'number' : number,
                    'start' : 0
                },
                'step6' : {
                    'text' : 'User '+usersList[number].id+' - All FILES keys generated',
                    'number' : number,
                    'start' : 0
                },
                'nextUser' : {
                    'number' : parseInt(number) + 1,
                    'start' : 0
                }
            };
        }

        // What strategy to have for next treatment
        if (previousStep === 'step1') {
            $("#user_"+rand_number).html("Users public / private keys were generated if needed <i class=\"fas fa-thumbs-up\" style=\"color:green\"></i>");

            number = 0;
            loop_start = 0;
            // --
        } else if (previousStep === step) {
            // IF we are in the same step and we continue
            $("#user_"+rand_number).html(userSteps[previousStep].text + " until " + (loop_start + count_in_loop) + " done <i class=\"fas fa-thumbs-up\" style=\"color:green\"></i>");

            loop_start += count_in_loop;
            // --
        } else if (step !== 'nextUser' && loop_finished === "true") {
            // The loop on current topic is finished but still with same user
            $("#user_"+rand_number).html(userSteps[previousStep].text + " <i class=\"fas fa-thumbs-up\" style=\"color:green\"></i>");

            number = userSteps[step].number;
            loop_start = userSteps[step].start;
            // --
        } else if (step === 'nextUser') {
            // The treatment of current user is finished
            // Select next user
            $("#user_"+rand_number)
                .html(userSteps[previousStep].text + " <i class=\"fas fa-thumbs-up\" style=\"color:green\"></i>");

            $("#user_"+rand_number).parent()
                .prepend('<div>' + getTime() +' - User ' + usersList[number].id + ' fully treated <i class="fas fa-thumbs-up" style="color:green"></i></div>');                    

            // Have we handled all users
            // If not then restart at step2 for next user
            if ((parseInt(number)+1) < usersList.length) {
                number = userSteps[step].number;
                loop_start = userSteps[step].start;
                step = 'step2';
            } else {
                // Prepare list of users to be displayed
                if (usersList.length === 1 && usersList[0].login === 'TP') {
                    // do nothing and finish
                    sendPwdToUsers(usersList, true, 0, usersList.length);
                } else {
                    var htmlUsersList = '<i class="fas fa-info-circle mr-2"></i>You could provide those unique codes to users by your own.<br><ul>';
                    $.each(usersList, function(index, user) {
                        htmlUsersList += '<li>User: '+user.name+' '+user.lastname+' (login: '+user.login+') ; OneTime code: '+user.otp+'</li>'
                    });
                    htmlUsersList += '</ul>';

                    // Done
                    $("#user_"+rand_number).parent()
                        .prepend(
                            '<div>' + getTime() +' - All keys have been generated for users <i class="fas fa-thumbs-up" style="color:green"></i>'+
                            '<br>'+
                            '<div type="button" class="btn btn-primary btn-sm" id="buttonListOfUsers">Show/Hide list of users</div>'+
                            '<div class="hidden alert alert-secondary mt-2" id="htmlListOfUsers" role="alert">'+htmlUsersList+'</div>'+
                            '</div>'
                        );

                    // Act on button click
                    $(document).on('click', '#buttonListOfUsers', function() { 
                        if ($('#htmlListOfUsers').hasClass('hidden') === true) {
                            $('#htmlListOfUsers').removeClass('hidden');
                        } else {
                            $('#htmlListOfUsers').addClass('hidden');
                        }
                    });

                    sendPwdToUsers(usersList, true, 0, usersList.length);
                }

                return;
            }
        }
        
        if (usersList.length === 0 && step === 'step2' && loop_finished === 'true' && number === 0 && loop_start === 0) {
            finishWizardUsers();
            return;
        } else {
            // Show progress
            rand_number = createRandomId();
            $("#step4_progress").html("<div>" + getTime() +" - <span id='user_"+rand_number+"'>User "+usersList[number].id+" - Creating keys until "+(loop_start + count_in_loop)+" ... <i class=\"fas fa-cog fa-spin\" style=\"color:orange\"></i></span></div>"+ $("#step4_progress").html());

            // Prepare user information                
            userInfo = {
                'id' : usersList[number].id,
                'otp' : usersList[number].otp,
                'public_key' : usersList[number].public_key,
                'private_key' : usersList[number].private_key,
                'login' : usersList[number].login,
                'name' : encode_utf8(usersList[number].name),
                'lastname' : encode_utf8(usersList[number].lastname),
            };
        }
    }
    // Migrate if needed all account to new AES encryption
    //console.log('Posting number = '+number);
    $.post(
        "upgrade_run_3.0.0_users.php",
        {
            upgrade_csrf : $('#upgrade_csrf').val(),
            revision : $('#wizard_revision').val(),
            step : step,
            number : number === 'init' ? '' : number,
            userInfo : window.btoa(unescape(encodeURIComponent(JSON.stringify(userInfo)))),
            start : loop_start,
            count_in_loop : count_in_loop,
            info : $('#infotmp').val(),
            extra : number === 'end' ? 'all_users_created' : '',
            tp_user_done : tp_user_done,
        },
        function(data, status, jqXHR) {
            const result = upgradeParseAjaxResponse(data);
            if (result === false || result.error !== '' || !['0', '1'].includes(result.finish) || !acceptWizardUserCheckpoint(result)) {
                $('#user_' + rand_number).text('User migration interrupted');
                upgradeAjaxFailure(jqXHR, result && result.error ? 'applicationerror' : 'parsererror', '#step4_progress', 'upgrade_run_3.0.0_users.php (' + step + ')', true);
                return;
            }
            //console.log(JSON.parse(window.atob(data[0].rest)));
            //console.log(JSON.parse(window.atob(data[0].data)));
            previousStep = step;

            if (data[0].finish !== "1") {
                // Manage list of users that is provide on number = 0
                if (number === 'init' && step === 'step1') {
                    if (data[0].rest !== '') {
                        usersRestList = JSON.parse(window.atob(data[0].rest));
                    }else {
                        usersRestList = '';
                    }
                }

                // loop
                migrateUsersToV3(
                    data[0].next,
                    data[0].data,
                    data[0].number,
                    rand_number,
                    loop_start,
                    data[0].loop_finished,
                    1
                );
            } else {
                finishWizardUsers();
            }
        },
        "json"
    ).fail(function(jqXHR, textStatus) {
        $('#user_' + rand_number).text('User migration interrupted');
        upgradeAjaxFailure(jqXHR, textStatus, '#step4_progress', 'upgrade_run_3.0.0_users.php (' + step + ')', true);
        $('#but_launch').prop('disabled', false);
    });
}

/**
* 
 */
function sendPwdToUsers(usersList, init, cpt, total)
{
    var d = new Date();

    // Inform
    if (init === true) {
        rand_number = createRandomId();
        $("#step4_progress").html("<div>" + getTime() +" - <span id='user_"+rand_number+"'>Now sending new users password by email ... " +
            "<i class=\"fas fa-cog fa-spin\" style=\"color:orange\"></i><span id='sending_emails_pct' class='ml-3'>0%</span></div>"+ $("#step4_progress").html());
    }
    
    // Prepare user data to be sent
    userInfo = {
        'id' : usersList[0].id,
        'otp' : usersList[0].otp,
    };
    //console.log('Envoi email pour : ');
    //console.log(userInfo);

    // Remove user from list
    usersList.shift();

    // Send email for each user
    $.post(
        "upgrade_run_3.0.0_users.php",
        {
            upgrade_csrf : $('#upgrade_csrf').val(),
            revision : $('#wizard_revision').val(),
            step : 'send_pwd_by_email',
            userInfo : window.btoa(JSON.stringify(userInfo))
        },
        function(data, status, jqXHR) {
            const result = upgradeParseAjaxResponse(data);
            if (result === false || result.error !== '' || result.finish !== '1' || !acceptWizardUserCheckpoint(result)) {
                upgradeAjaxFailure(jqXHR, result && result.error ? 'applicationerror' : 'parsererror', '#step4_progress', 'upgrade_run_3.0.0_users.php (send_pwd_by_email)', true);
                return;
            }
            // Done with sending the user email
            if (usersList.length === 0) {
                // all users have received their email
                $("#user_"+rand_number)
                    .html("Emails were sent <i class=\"fas fa-thumbs-up\" style=\"color:green\"></i>");

                finishWizardUsers();
                
            } else {
                // current user received his email
                // Send to the next one
                $("#sending_emails_pct").text(Math.round((cpt / total) * 100) + "%");

                sendPwdToUsers(usersList, false, cpt + 1, total);
            }
        },
        "json"
    ).fail(function(jqXHR, textStatus) {
        upgradeAjaxFailure(jqXHR, textStatus, '#step4_progress', 'upgrade_run_3.0.0_users.php (send_pwd_by_email)', true);
        $('#but_launch').prop('disabled', false);
    });
}

function acceptWizardUserCheckpoint(result) {
    const checkpoint = result.checkpoint;
    if (!checkpoint || checkpoint.phase !== 'users_active' || !/^[0-9a-f]{32}$/.test(checkpoint.revision)) {
        $('#but_launch').prop('disabled', false);
        return false;
    }
    $('#wizard_revision').val(checkpoint.revision);
    return true;
}

function finishWizardUsers() {
    $.post('upgrade_ajax.php', {
        type: 'wizard_users_done',
        upgrade_csrf: $('#upgrade_csrf').val(),
        revision: $('#wizard_revision').val(),
    }, function(response, status, jqXHR) {
        const result = upgradeParseAjaxResponse(response);
        if (result && result.error === '' && result.checkpoint && result.checkpoint.phase === 'finalize') {
            continueUpgrade(result.checkpoint);
        } else {
            upgradeAjaxFailure(jqXHR, 'parsererror', '#step4_progress', 'upgrade_ajax.php (user migration confirmation)', true);
            $('#but_launch').prop('disabled', false);
        }
    }, 'json').fail(function(jqXHR, textStatus) {
        upgradeAjaxFailure(jqXHR, textStatus, '#step4_progress', 'upgrade_ajax.php (user migration confirmation)', true);
        $('#but_launch').prop('disabled', false);
    });
}

function runUpdate(checkpoint) {
    const context = checkpoint.file + ' (' + checkpoint.operation + ', batch ' + checkpoint.batch + ')';
    const progress = $('<span>').text('Running');
    $('#step4_progress').prepend($('<div>').text(getTime() + ' - ' + context + ' ').append(progress));

    $.post(checkpoint.file, {
        type: checkpoint.operation,
        start: checkpoint.start,
        total: checkpoint.start,
        nb: 1000,
        session_salt: $('#session_salt').val(),
        info: checkpoint.operation === 'user_id' ? $('#infotmp').val() : '',
        upgrade_csrf: $('#upgrade_csrf').val(),
        revision: checkpoint.revision,
    }, function(response, status, jqXHR) {
        const result = upgradeParseAjaxResponse(response);
        if (!result || typeof result.error !== 'string' || (result.error === '' && !result.checkpoint)) {
            interrupted(jqXHR, 'parsererror');
        } else if (result.error !== '') {
            interrupted(jqXHR, 'applicationerror');
        } else {
            progress.text('Done').addClass('text-success');
            wizardStatusChecks = 0;
            wizardWriteRetries = 0;
            continueUpgrade(result.checkpoint);
        }
    }, 'json').fail(interrupted);

    function interrupted(jqXHR, textStatus) {
        progress.text('Interrupted').addClass('text-danger');
        upgradeAjaxFailure(jqXHR, textStatus, '#step4_progress', context, true);
        if (textStatus === 'timeout' || textStatus === 'parsererror'
            || (textStatus !== 'abort' && [0, 502, 503, 504].includes(jqXHR.status))) {
            manageUpgradeScripts(checkpoint);
        } else {
            $('#but_launch').prop('disabled', false);
            $('#but_launch').val('Check upgrade status');
        }
    }
}

function newEncryptPw(suggestion)
{
    var nb = 20;
    var start = 0;

    if ($("#change_pw_encryption_start").val() != "") {
        start = $("#change_pw_encryption_start").val();
    } else {
        $("#change_pw_encryption_progress").html('Progress: 0% <i class="fas fa-cog fa-spin fa-2x"></i>');
    }
    var request = $.post("upgrade_ajax.php",
        {
            type        : "new_encryption_of_pw",
            start       : start,
            total       : $("#change_pw_encryption_total").val(),
            suggestion  : suggestion,
            nb          : nb
        },
        function(data) {
            if (data[0].finish != 1 && data[0].finish != "suggestion") {
                // handle re-encryption of passwords in Items table
                $("#change_pw_encryption_start").val(data[0].next);
                $("#change_pw_encryption_progress").html('Progress: '+data[0].progress+'% <i class="fas fa-cog fa-spin fa-2x"></i>');
                if (parseInt(start) < parseInt($("#change_pw_encryption_total").val())) {
                    newEncryptPw("0");
                }
            } else if (data[0].finish == "suggestion") {
                // handle the re-encryption of passwords in suggestion table
                newEncryptPw("1");
            } else {
                // handle finishing
                $("#change_pw_encryption_progress").html("Done");
                $("#but_encrypt_continu").hide();
                /* Unlock this step */
                document.getElementById("but_next").disabled = "";
                document.getElementById("but_launch").disabled = "disabled";
                document.getElementById("res_step4").innerHTML = "dataBase has been populated";
                document.getElementById("loader").style.display = "none";
            }
        },
        "json"
    ).fail(function(jqXHR, textStatus) {
        $("#change_pw_encryption_progress").html("Failed");
        upgradeAjaxFailure(jqXHR, textStatus, '#res_step4', 'upgrade_ajax.php (password encryption)');
    });

}

function launch_database_dump() {
    alertify
        .message('<i class="fas fa-cog fa-spin fa-2x"></i>', 0)
        .dismissOthers();

    request = $.post(
        "upgrade_ajax.php",
        {
            type      : "perform_database_dump",
            upgrade_csrf : $('#upgrade_csrf').val()
        },
        function(data) {
            console.log(data)
            if (data[0].error !== "") {
                // ERROR
                $("#dump_result").html(data[0].error);

                alertify
                    .error('Error', 5)
                    .dismissOthers();
            } else {
                // DONE
                $("#dump_result").html('<div class="alert alert-info mt-2">Dump is successfull. File stored in file <b>' + data[0].filename + '</b></div>');
                $('#but_next').attr("disabled", false);
                alertify
                    .success('Success', 1)
                    .dismissOthers();
            }
        },
        "json"
    ).fail(function(jqXHR, textStatus) {
        upgradeAjaxFailure(jqXHR, textStatus, '#dump_result', 'upgrade_ajax.php (database dump)');
    });
}

/**
 * Parse the JSON envelope returned by an upgrade AJAX endpoint.
 *
 * Every upgrade endpoint answers with `[{"error": "...", ...}]`. When PHP fails
 * before reaching that echo (fatal error, 500 page, stray output sent before the
 * JSON) the body is not parsable and the caller must not blow up: an uncaught
 * exception in a jQuery callback leaves the alertify spinner - opened with a `0`
 * timeout - running forever and the wizard looks frozen (issue #5329).
 *
 * @param {*} parsed Decoded response of the completed request
 * @returns {object|boolean} the first element of the envelope, or false
 */
function upgradeParseAjaxResponse(parsed)
{
    if (!Array.isArray(parsed) || parsed.length !== 1 || parsed[0] === null
        || typeof parsed[0] !== 'object' || Array.isArray(parsed[0])) {
        return false;
    }

    return parsed[0];
}

/**
 * Report an upgrade step that could not be completed.
 *
 * Dismisses the spinner and gives the authenticated operator a bounded text excerpt.
 *
 * @param {object}  jqXHR             jQuery XHR object of the failed request
 * @param {string}  textStatus        jQuery status or applicationerror
 * @param {string}  containerSelector selector of the result area to fill in
 * @param {string}  context           Step, script or operation being executed
 * @param {boolean} prepend           prepend to the container instead of replacing it
 * @returns {void}
 */
function upgradeAjaxFailure(jqXHR, textStatus, containerSelector, context, prepend)
{
    const status = jqXHR ? jqXHR.status : 0;
    let detail;
    switch (textStatus) {
        case 'timeout': detail = 'The request timed out.'; break;
        case 'abort': detail = 'The request was cancelled.'; break;
        case 'parsererror': detail = 'The response was not a valid upgrade response.'; break;
        case 'applicationerror': detail = 'TeamPass reported an error.'; break;
        default: detail = status ? 'The request failed.' : 'No HTTP response was available.';
    }
    const response = upgradeParseAjaxResponse(jqXHR && jqXHR.responseJSON);
    if (response && response.code === 'csrf_configuration') {
        detail = 'TeamPass could not refresh its CSRF configuration. Check that PHP can read the configuration and write to its directory.';
    }
    const message = context + ' — ' + detail + (status ? ' HTTP ' + status + '.' : '')
        + ' The outcome may be unknown. Check the web server and PHP error logs.';
    const escapedMessage = $('<div>').text(message).html();
    let html = '<i class="fa-solid fa-exclamation-triangle mr-2"></i>' + escapedMessage;

    alertify
        .error('<i class="fas fa-exclamation-triangle mr-2"></i>' + escapedMessage, 10)
        .dismissOthers();

    if (containerSelector && $(containerSelector).length > 0) {
        let excerpt = '';
        if (status && !context.includes('(step0)') && $('#upgrade_csrf').val() && (!response || response.code !== 'csrf_configuration')) {
            if (response) {
                excerpt = typeof response.diagnostic === 'string' ? response.diagnostic : response.error;
            } else if (typeof jqXHR.responseText === 'string') {
                // Keep stray output or an error page, without any following JSON envelope.
                excerpt = jqXHR.responseText.split(/\r?\n\s*Stack trace:|\[\s*\{|^\s*\{/i, 1)[0];
            }
            if (typeof excerpt === 'string' && !/<\?php|-----BEGIN .*PRIVATE KEY-----|\b(?:authorization|password|db_passwd|upgrade_csrf|session_salt|secret|token)\s*[:=]/i.test(excerpt)) {
                excerpt = excerpt.replace(/[a-z0-9+/=_.-]{48,}/gi, '[redacted]').trim();
                if (excerpt !== '') {
                    html += '<pre class="mt-2 mb-0 text-left text-wrap">' + $('<div>').text(excerpt.slice(0, 400)).html() + '</pre>';
                }
            }
        }
        if (prepend === true) {
            $(containerSelector).html('<div class="text-danger">' + getTime() + ' - ' + html + '</div>' + $(containerSelector).html());
        } else {
            $(containerSelector).html(html).removeClass('hidden');
        }
    }
}

function createRandomId()
{
    var randLetter = String.fromCharCode(65 + Math.floor(Math.random() * 26));
    return randLetter + Date.now();
}

function getTime()
{
    var d = new Date();
    return ("0" +d.getHours()).slice(-2)+":"+("0" + d.getMinutes()).slice(-2)+":"+("0" + d.getSeconds()).slice(-2)
}

function encode_utf8( s )
{
    return unescape( encodeURIComponent( s ) );
}

</script>

