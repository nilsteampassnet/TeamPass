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
 * @file      install.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */


if (!defined('TEAMPASS_ROOT')) {
    define('TEAMPASS_ROOT', realpath(__DIR__ . '/../..'));
}

// An installed instance whose app/config/ is unreadable must never reach the
// wizard: a new installation would replace its encryption key.
require_once TEAMPASS_ROOT . '/app/sources/config_access_logic.php';
if (is_file(TEAMPASS_ROOT . '/storage/recovery/pending.json')) {
    http_response_code(409);
    echo teampassErrorPageShell('Recovery in progress', '<p>A recovery is prepared or running. Continue through the <a href="recovery.php">recovery assistant</a>.</p>');
    exit;
}
if (teampassConfigState(TEAMPASS_ROOT . '/app/config') === 'unreadable') {
    teampassSendConfigAccessError(TEAMPASS_ROOT . '/app/config');
    exit;
}

// GHSA-8xp7-fh3p-5pcr: an already-installed instance must never re-enter the wizard. The step
// endpoints (run.step*.php) trust the install-session grant minted when this page renders, so
// serving the wizard on a live instance would hand that grant to anyone who can reach this URL.
// A readable settings.php == installed; reinstalling requires removing it first.
// The one exception is the final page (step 7), shown to the session that wrote settings.php:
// it mints no grant, and its button removes the install directory.
$installCompleted = false;
// The new assistant does everything from one page: a posted step comes from the classic one
require_once TEAMPASS_ROOT . '/app/sources/ui_v2_logic.php';
$installNewDesign = isset($_POST['installStep']) === false
    && uiV2RequestedInterface($_GET['ui'] ?? '') !== 'classic'
    && uiV2IsForcedClassic() === false
    && uiV2IsBuilt('setup', TEAMPASS_ROOT . '/public/dist') === true;
if (teampassConfigState(TEAMPASS_ROOT . '/app/config') === 'installed') {
    require_once __DIR__ . '/install-steps/install.functions.php';
    $postedStep = isset($_POST['installStep']) && is_string($_POST['installStep']) ? $_POST['installStep'] : ($_GET['step'] ?? '');
    if ($postedStep !== '7' || installSessionWroteCurrentSettings() === false) {
        if ($installNewDesign === true) {
            $installV2Closed = true;
            require TEAMPASS_ROOT . '/app/core/install_v2.php';
            exit;
        }
        teampassSendErrorPage(teampassErrorPageShell(
            'TeamPass is already installed',
            '<p>TeamPass is already installed on this server, so the installation wizard is disabled.</p>'
            . '<p>Open the application login page to use TeamPass. To reinstall from scratch, remove '
            . '<code>app/config/settings.php</code> first, then reload this page.</p>'
        ));
        exit;
    }
    $installCompleted = true;
}

// Prepare autoloader
require TEAMPASS_ROOT . '/app/vendor/autoload.php';
use TeampassClasses\SuperGlobal\SuperGlobal;

// Get some data
include TEAMPASS_ROOT . '/app/config/include.php';
// Load functions
require_once __DIR__.'/tp.functions.php';
require_once __DIR__.'/install-steps/install.functions.php';

$superGlobal = new SuperGlobal();
// Prepare variables
$serverPath = rtrim($superGlobal->get('DOCUMENT_ROOT', 'SERVER'), '/').
	substr($superGlobal->get('PHP_SELF', 'SERVER'), 0,-20);
$serverProtocol = null !== $superGlobal->get('HTTPS', 'SERVER') ? 'https://' : 'http://';
$serverUrl = $serverProtocol . $superGlobal->get('HTTP_HOST', 'SERVER') . substr($superGlobal->get('PHP_SELF', 'SERVER'), 0, strrpos($superGlobal->get('PHP_SELF', 'SERVER'), '/') - 8);

// Fonction pour récupérer les valeurs POST avec une valeur par défaut si vide
function getPostValue($key, $defaultKey = null) {
	$superGlobal = new SuperGlobal();
    $value = $superGlobal->get($key, 'POST');
    if (empty($value) && $defaultKey !== null) {
        $value = $superGlobal->get($defaultKey, 'POST');
    }
    return $value;
}

// Récupère les valeurs POST
$post_step = $superGlobal->get('installStep', 'POST') ?? ($installCompleted === true ? '7' : null);
$post_db_host = getPostValue('db_host', 'hid_db_host');
$post_db_login = getPostValue('db_login', 'hid_db_login');
$post_db_pwd = getPostValue('db_pwd', 'hid_db_pwd');
$post_db_port = getPostValue('db_port', 'hid_db_port');
$post_db_bdd = getPostValue('db_bdd', 'hid_db_bdd');
$post_db_pre = getPostValue('db_pre', 'hid_db_pre');
$post_absolute_path = getPostValue('absolute_path', 'hid_absolute_path');
$post_url_path = getPostValue('url_path', 'hid_url_path');
$post_sk_path = getPostValue('sk_path', 'hid_sk_path');
$post_sk_filename = getPostValue('sk_filename', 'hid_sk_filename');
$post_sk_key = getPostValue('sk_key', 'hid_sk_key');

// GHSA-8xp7-fh3p-5pcr: start the installer session and issue the CSRF token that install.js
// sends back on every step (X-CSRF-Token header). This is what makes run.step*.php reachable
// only by a client that first loaded this page — previously no session was ever started, so the
// token stashed here never survived to the steps and the protection was dead end to end.
$csrf_token = $installCompleted === true ? '' : installIssueCsrfToken();

if ($installNewDesign === true) {
    $installV2Closed = false;
    require TEAMPASS_ROOT . '/app/core/install_v2.php';
    exit;
}

?>

<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="en" lang="en">

<head>
	<title>TeamPass Installation</title>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0" />
	<meta name="csrf-token" content="<?php echo htmlspecialchars($csrf_token); ?>" />

	<link rel="stylesheet" href="../plugins/alertifyjs/css/alertify.min.css"/>
	<link rel="stylesheet" href="../plugins/bootstrap/css/bootstrap.min.css" />
	<link rel="stylesheet" href="../plugins/fontawesome-free/css/all.min.css" type="text/css">
	<link rel="stylesheet" href="css/install.css" type="text/css" />
    
</head>

<body class="bg-light">

	<form method="POST" id="installation" action="">
		<input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">	
		<input type="hidden" id="installStep" name="installStep" value="<?php echo isset($post_step) ? htmlspecialchars($post_step) : '0';?>" />
	</form>

	<div class="container">
		<div class="custom-block w-100 p-4 mt-4">
			<header class="mb-5">
				<h2 class="text-center">
					<span><img src="../assets/images/teampass-logo2-home.png" /></span>
					<span class="header-title mx-2"><?php echo strtoupper(TP_TOOL_NAME);?></span>
				</h2>
			</header>
			<div class="mb-4">
				<?php
				if (empty($post_step)) {
					?>
				<div class="row">
					<?php if (file_exists(TEAMPASS_ROOT . '/app/config/settings.php')): ?>
					<div class="col-12 mb-3">
						<div class="alert alert-danger" role="alert">
							<h5 class="alert-heading"><i class="fa-solid fa-triangle-exclamation"></i>&nbsp;Existing installation detected</h5>
							<p>A <code>settings.php</code> configuration file already exists, which means TeamPass is already installed on this server.</p>
							<hr>
							<p class="mb-0">
								<strong>Do not run the installer again.</strong>
								Doing so will generate a new encryption key (SECUREFILE) and permanently invalidate all existing encrypted data (passwords, sessions, settings).<br><br>
								If you want to <strong>upgrade</strong> TeamPass, use <code>install/upgrade.php</code> instead.<br>
								If you are <strong>migrating</strong> TeamPass from another environment, follow the
								<a href="https://documentation.teampass.net/#/misc/troubleshooting?id=migrating-teampass-to-another-environment" target="_blank" rel="noopener" class="alert-link">Migration guide</a>
								before proceeding.
							</p>
						</div>
					</div>
					<?php endif; ?>
					<div class="col-12">
						<div class="card bg-light">
							<div class="card-body">
								<h5 class="card-title"><i class="fa-solid fa-info-circle text-info"></i>&nbsp;Welcome to Teampass installation</h5>
								<p class="card-text">This seems to be the 1st time Teampass will be installed on this server.<br>
								It will proceed with installation of release <b><?php echo TP_VERSION;?></b>.</p>

                                <a href="recovery.php?ui=classic" class="btn btn-outline-primary mt-2"><i class="fas fa-life-ring mr-2" aria-hidden="true"></i>Restore from a backup and Recovery Package</a>
							</div>
						</div>
					</div>

					<div class="col-12 mt-3">
						<div class="card bg-light">
							<div class="card-body">
								<h5 class="card-title"><i class="fa-solid fa-exclamation-circle text-info"></i>&nbsp;Before starting, be sure to:</h5>
								<p class="card-text">									
									<ul>
										<li>upload the complete package on the server</li>
										<li>have the database connection information</li>
									</ul>
								</p>
							</div>
						</div>
					</div>
					
					<div class="col-12 mt-3">
						<div class="card bg-light">
							<div class="card-body">
								<h5 class="card-title"><i class="fa-solid fa-file-contract text-info"></i>&nbsp;License</h5>
								<p class="card-text">
									TeamPass is distributed under GNU GENERAL PUBLIC LICENSE version 3. 
									<a class="text-primary" target="_blank" href="https://spdx.org/licenses/GPL-3.0-only.html#licenseText">
										<i class="fa-solid fa-arrow-up-right-from-square"></i>
									</a>
								</p>
							</div>
						</div>
					</div>
				</div>
				<?php
				//
				// STEP 1 - PATHS AND URLS
				//
				} elseif ($post_step === "1") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Teampass instance information</h5>
							</div>
							<div class="card-body">
								<div class="form-group">
									<label>Absolute path to TeamPass folder</label>
									<small class="form-text text-muted d-block mb-1">
										This must be the absolute path to the TeamPass <code>public/</code> directory (e.g. <code>/var/www/html/teampass/public</code>).
									</small>
									<input type="text" class="form-control required" data-label="Absolute path" name="absolute_path" id="absolute_path" class="ui-widget" value="<?php echo $serverPath;?>">
								</div>
								<div class="form-group mt-3">
									<label>Full URL to TeamPass</label>
									<input type="text" class="form-control required" data-label="Url" name="url_path" id="url_path" class="ui-widget" value="<?php echo $serverUrl;?>">
								</div>
								<div class="form-group mt-3">
									<label>Secure path <span class="badge badge-secondary">auto-configured</span></label>
									<div class="alert alert-info py-2 px-3 mb-0 mt-1">
										<i class="fa-solid fa-lock fa-sm"></i>&nbsp;
										The secure path is automatically set to the <code>secrets/</code> directory at the root of your TeamPass installation:
										<br><code><?php echo htmlspecialchars(TEAMPASS_SECRETS); ?></code>
										<br><small>This directory stores the encryption key file and must remain outside the web-accessible <code>public/</code> folder.</small>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>				
				<?php
				//
				// STEP 2 - CHECKING SERVER CONFIGURATION
				//
				} elseif ($post_step === "2") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Checking server settings</h5>
							</div>
							<div class="card-body">
								<div>
									<div class="alert alert-info" role="alert">
										<i class="fa-solid fa-info-circle"></i>&nbsp;The following requirements must be met before Teampass can be installed.
										For detailed explanations and remediation commands, see the
										<a href="https://documentation.teampass.net/#/install/file-permissions" target="_blank" rel="noopener"><strong>file permissions documentation</strong></a>.
									</div>
								</div>
								<ul class="list-unstyled">
									<li class="mb-3">
										<div class="d-flex align-items-start">
											<span id="check2" style="min-width:20px" class="mr-2 mt-1"></span>
											<div>
												<code>/app/config/</code> <span class="badge badge-secondary">required — install/upgrade</span>
												<div class="text-muted small">Stores <code>settings.php</code> (encrypted database credentials). Must be writable during installation and upgrades only.</div>
												<div id="check2-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench mr-1"></i>Fix: <code>chmod 0750 app/config</code></div>
											</div>
										</div>
									</li>
									<li class="mb-3">
										<div class="d-flex align-items-start">
											<span id="check3" style="min-width:20px" class="mr-2 mt-1"></span>
											<div>
												<code>/public/assets/avatars/</code> <span class="badge badge-light border">optional</span>
												<div class="text-muted small">Stores user avatar images. Only required if users upload a profile picture.</div>
												<div id="check3-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench mr-1"></i>Fix: <code>chmod 0750 /public/assets/avatars</code></div>
											</div>
										</div>
									</li>
									<li class="mb-3">
										<div class="d-flex align-items-start">
											<span id="check4" style="min-width:20px" class="mr-2 mt-1"></span>
											<div>
												<code>/app/includes/libraries/csrfp/libs/</code> <span class="badge badge-secondary">required — install/upgrade</span>
												<div class="text-muted small">Stores <code>csrfp.config.php</code> (CSRF protection token). Written once during installation.</div>
												<div id="check4-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench mr-1"></i>Fix: <code>chmod 0750 /app/includes/libraries/csrfp/libs/</code></div>
											</div>
										</div>
									</li>
									<li class="mb-3">
										<div class="d-flex align-items-start">
											<span id="check6" style="min-width:20px" class="mr-2 mt-1"></span>
											<div>
												<code>/app/includes/libraries/csrfp/log/</code> <span class="badge badge-secondary">required — runtime</span>
												<div class="text-muted small">Receives CSRF protection audit log entries during normal operation.</div>
												<div id="check6-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench mr-1"></i>Fix: <code>chmod 0750 /app/includes/libraries/csrfp/log</code></div>
											</div>
										</div>
									</li>
									<li class="mb-3">
										<div class="d-flex align-items-start">
											<span id="check7" style="min-width:20px" class="mr-2 mt-1"></span>
											<div>
												<code>/storage/files/</code> <span class="badge badge-secondary">required — runtime</span>
												<div class="text-muted small">Stores background task trigger and lock files, exported backups, and restore logs.</div>
												<div id="check7-hint" class="text-danger small d-none mt-1"><i class="fas fa-wrench mr-1"></i>Fix: <code>chmod 0750 /storage/files</code></div>
											</div>
										</div>
									</li>
									<li class="mb-3">
										<div class="d-flex align-items-start">
											<span id="check8" style="min-width:20px" class="mr-2 mt-1"></span>
											<div>
												<code>/storage/upload/</code> <span class="badge badge-light border">optional</span>
												<div class="text-muted small">Stores encrypted file attachments uploaded by users. Only required if the file attachment feature is enabled.</div>
												<div id="check8-hint" class="text-warning small d-none mt-1"><i class="fas fa-wrench mr-1"></i>Fix: <code>chmod 0750 /storage/upload</code></div>
											</div>
										</div>
									</li>
									<li>PHP extension <code>mbstring</code> is loaded&nbsp;<span id="check9"></span></li>
									<li>PHP extension <code>openssl</code> is loaded&nbsp;<span id="check10"></span></li>
									<li>PHP extension <code>bcmath</code> is loaded&nbsp;<span id="check11"></span></li>
									<li>PHP extension <code>xml</code> is loaded&nbsp;<span id="check13"></span></li>
									<li>PHP extension <code>curl</code> is loaded&nbsp;<span id="check15"></span></li>
									<li>PHP extension <code>posix</code> is loaded&nbsp;<span id="check20"></span> <span class="text-muted small">(optional — required for WebSocket)</span></li>
									<li>PHP extension <code>pcntl</code> is loaded&nbsp;<span id="check19"></span> <span class="text-muted small">(optional — required for WebSocket)</span></li>
									<li>PHP version is greater or equal to <code><?php echo MIN_PHP_VERSION;?></code>&nbsp;<span id="check17"></span><?php
									if (version_compare(PHP_VERSION, NEXT_MIN_PHP_VERSION, '<')) {
										echo '<div class="text-warning small"><i class="fas fa-exclamation-triangle mr-1"></i>TeamPass releases published from ' . NEXT_MIN_PHP_VERSION_FROM . ' will require PHP <code>' . NEXT_MIN_PHP_VERSION . '</code> or later; this server runs <code>' . PHP_VERSION . '</code>.</div>';
									}
									?></li>
									<li>Execution time limit is at least <code>30s</code>&nbsp;<span id="check18"></span></li>
									<li>PHP extension <code>Zend OPcache</code> is enabled&nbsp;<span id="check21"></span> <span class="text-muted small">(optional — strongly recommended)</span></li>
									<li>PHP-FPM is the active SAPI&nbsp;<span id="check22"></span> <span class="text-muted small">(optional — recommended for high-load)</span></li>
									<li>PHP extension <code>APCu</code> is enabled&nbsp;<span id="check23"></span> <span class="text-muted small">(optional — recommended for settings cache)</span></li>
									<li>PHP extension <code>redis</code> is loaded&nbsp;<span id="check24"></span> <span class="text-muted small">(optional — required for Redis session storage)</span></li>
								</ul>
							</div>
						</div>
					</div>
				</div>				
				<?php

				//
				// STEP 3 - CHECKING DATABASE CONNECTION
				//
				} elseif ($post_step === "3") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Checking database connection</h5>
							</div>
							<div class="card-body">
								<div>
									<div class="alert alert-info" role="alert">
										<i class="fa-solid fa-info-circle"></i>&nbsp;Please provide the database information on which Teampass will be installed.
									</div>
								</div>
								<div class="form-group">
									<label>Host</label>
									<input type="text" class="form-control required" data-label="Host" name="db_host" id="db_host" class="ui-widget" value="">
								</div>
								
								<div class="form-group mt-3">
									<label>Database name</label>
									<input type="text" class="form-control required" data-label="Name" name="db_bdd" id="db_bdd" class="ui-widget" value="">
								</div>
								
								<div class="form-group mt-3">
									<label>Login</label>
									<input type="text" class="form-control required" data-label="Login" name="db_login" id="db_login" class="ui-widget" value="">
								</div>
								
								<div class="form-group mt-3">
									<label>Password</label>
									<input type="password" class="form-control required" data-label="Password" name="db_pw" id="db_pw" class="ui-widget" value="">
								</div>
								
								<div class="form-group mt-3">
									<label>Port</label>
									<input type="text" class="form-control required" data-label="Port" name="db_port" id="db_port" class="ui-widget" value="3306">
								</div>

								<div class="form-group mt-3">
									<label>Table prefix</label>
									<input type="text" class="form-control required" data-label="Prefix" id="tbl_prefix" class="ui-widget" value="teampass_"><span id="check0"></span>
								</div>
							</div>
						</div>
					</div>
				</div>				
				<?php

				//
				// STEP 4 - TEAMPASS SETUP
				//
				} elseif ($post_step === "4") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Creating TeamPass administrator</h5>
							</div>
							<div class="card-body">
								<div>
									<div class="alert alert-info" role="alert">
										<i class="fa-solid fa-info-circle"></i>&nbsp;Please provide some information regarding Teampass administrator.
									</div>
								</div>
					
								<div class="form-group mt-3">
									<label>Name</label>
									<div class="row">
										<div class="col-6">
											<input type="text" class="form-control required" data-label="Name" id="admin_name" class="ui-widget" value="" placeholder="Name"><span id="check1"></span>
										</div>
										<div class="col-6">
											<input type="text" class="form-control required" data-label="Lastname" id="admin_lastname" class="ui-widget" value="" placeholder="Lastname"><span id="check2"></span>
										</div>
									</div>									
								</div>
					
								<div class="form-group mt-3">
									<label>Password</label> 
									<i class="fa-solid fa-info-circle text-info ml-2" data-bs-toggle="popover" data-bs-trigger="hover focus" data-bs-content="The new password must: 1/Contain at least 10 characters 2/Contain at least one uppercase letter and one lowercase letter 3/Contain at least one number or special character 4/Not contain your name, first name, username, or email."></i>
									<div class="row">
										<div class="col-6">
											<input type="password" class="form-control required" data-label="Password" id="admin_pwd" class="ui-widget" value="" placeholder="Password"><span id="check1"></span>
										</div>
										<div class="col-6">
											<input type="password" class="form-control required" data-label="Password confirmation" id="admin_pwd_confirm" class="ui-widget" value="" placeholder="Password confirmation"><span id="check2"></span>
										</div>
									</div>									
								</div>
								
								<div class="form-group mt-3">
									<label>Email</label>
									<input type="email" class="form-control required" data-label="Email" id="admin_email" class="ui-widget" value=""><span id="check3"></span>
								</div>
							</div>
						</div>
					</div>
				</div>				
				<?php

				//
				// STEP 5 - TEAMPASS DATABASE POPULATING
				//
				} elseif ($post_step === "5") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Populating database</h5>
							</div>
							<div class="card-body">
								<span id="step5_start_message">
									Press click <span class="badge bg-primary">Start</span> to launch the creation process.
								</span>
								<div id="step5_results_div" class="hidden">
									<div class="progress mt-2">
										<div class="progress-bar" role="progressbar" id="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100">0%</div>
									</div>
									
									<div class="form-group mt-3 scrollable-list">
										<ul id="step5_results" class="list-unstyled"></ul>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
				<?php

				//
				// STEP 6 - FINAL STEPS
				//
				} elseif ($post_step === "6") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Final tasks</h5>
							</div>
							<div class="card-body">
								<div>
									<ul>
										<li>Create <code>Secure file</code> <span id="check0"></span></li>
										<li>Chmod <code>folders and files</code> <span id="check1"></span></li>
										<li>Create <code>settings file</code> <span id="check2"></span></li>
										<li>Initiate <code>CSRF protection</code> <span id="check3"></span></li>
										<li>Add new <code>cron job</code> <span id="check4"></span></li>
										<li>Clean <code>installation data</code> <span id="check5"></span></li>
									</ul>
								</div>
							</div>
						</div>
					</div>
				</div>
				<?php

				//
				// STEP 7 - THANK YOU
				//
				} elseif ($post_step === "7") {
					?>
				<div class="row">
					<div class="col-12">
						<div class="card card-primary">
							<div class="card-header">
								<h5>Thank you for installing <b>Teampass</b> 👍</h5>
							</div>
							<div class="card-body">
								<div class="card-body">
									<div class="alert alert-success">
										<h5>Congratulations 🎉</h5>
										<div class="mt-3">
											<p>Review the file permissions below, then remove the installer before opening <b>Teampass</b>.</p>
											<p>The Administrator login is <code>admin</code>, and the password is the one you defined during the installation process.</p>
										</div>
									</div>
<?php $permissionsFlow = 'install'; require __DIR__ . '/permissions.view.php'; ?>

								</div>
							</div>
						</div>
					</div>
				</div>
				<?php
				}
				?>

				<!-- MESSAGES -->
				<div class="row mt-3 mb-4 hidden">
					<div class="col-12">
						
					</div>
				</div>

				<!-- FOOTER -->
				<div class="row mt-3 mb-4" id="buttons-div">
					<div class="col-12">
						<button type="button" class="btn btn-primary <?php echo empty($post_step) ? 'hidden'  : '' ;?>" id="button_start" data-step="<?php echo $post_step;?>">Start</button>
						<button type="button" class="btn btn-secondary" id="button_next" <?php echo empty($post_step) ? ''  : 'disabled ' ;?>data-step="<?php echo empty($post_step) ? 1 : ((int) $post_step +1 );?>">Continue</button>
					</div>
				</div>
			</div>
			<footer class="text-center">
				<small><?php echo TP_TOOL_NAME . ' ' . TP_VERSION;?><i class="fa-regular fa-copyright m-2"></i>2009-<?php echo date('Y');?></small>
			</footer>
		</div>
			
    </div>

</body>
</html>

<script type="text/javascript" src="../plugins/jquery/jquery.min.js"></script>
<script type="text/javascript" src="../plugins/jqueryUI/jquery-ui.min.js"></script>
<script type="text/javascript" src="../assets/js/CreateRandomString.js"></script>
<script type="text/javascript" src="js/aes.min.js"></script>
<script type="text/javascript" src="../plugins/alertifyjs/alertify.min.js"></script>
<script type="text/javascript" src="../plugins/popper/umd/popper.min.js"></script>
<script type="text/javascript" src="../plugins/bootstrap/js/bootstrap.bundle.min.js"></script>
<script type="text/javascript" src="../plugins/store.js/dist/store.everything.min.js"></script>
<script type="text/javascript" src="./install-steps/install.js"></script>
