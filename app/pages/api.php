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
 * @file      api.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;

// Load functions
require_once __DIR__.'/../sources/main.functions.php';
require_once __DIR__ . '/../sources/api_device_logic.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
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
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('api') === false) {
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

// Get FQDN and API Key settings
// The FQDN derived from cpassman_url is only a placeholder: shown as the field value, it looked
// saved while the setting was missing, and the Licence tab and the extension got an empty FQDN.
$browserFqdn = getDomainFromSettingsUrl($SETTINGS['cpassman_url'] ?? '');
// The extension key can only be generated once - regenerating it would break every
// extension already configured with it.
$browserExtensionKey = (string) ($SETTINGS['browser_extension_key'] ?? '');

// Licence identity, shown read-only in the Licence tab. A trial is granted once per FQDN and
// per product, forever, so an unusable FQDN is reported before anything can be requested.
require_once __DIR__ . '/../sources/licence_trial_logic.php';
require_once __DIR__ . '/../sources/extension_deployment_logic.php';
$browserExtensionFqdn = licenceTrialNormalizeFqdn((string) ($SETTINGS['browser_extension_fqdn'] ?? ''));
$browserExtensionFqdnIsValid = licenceTrialIsValidFqdn($browserExtensionFqdn);

/**
 * Extract the domain name (host) from the application URL setting.
 * * @param string $url The URL string to parse, typically from $SETTINGS['passman_url'].
 * @return string The extracted domain name (host) or an empty string if invalid.
 */
function getDomainFromSettingsUrl(string $url): string
{
    if (empty($url)) {
        return 'localhost';
    }

    // Ensure protocol exists for parse_url to work correctly
    if (strpos($url, 'http') !== 0 && strpos($url, '//') !== 0) {
        $url = 'http://' . $url;
    }

    $parsedUrl = parse_url($url);
    $host = isset($parsedUrl['host']) ? strtolower(trim($parsedUrl['host'], '.')) : 'localhost';

    // Special handling for localhost to get the subfolder name (e.g., "TeamPass")
    if (in_array($host, ['localhost', '127.0.0.1', '::1'])) {
        $path = isset($parsedUrl['path']) ? trim($parsedUrl['path'], '/') : '';
        if (!empty($path)) {
            $segments = explode('/', $path);
            // Check if the first segment is a directory and not the script name itself
            if (!empty($segments[0]) && strpos($segments[0], '.php') === false) {
                return $segments[0];
            }
        }
    }

    return $host;
}
?>

<!-- Content Header (Page header) -->
<div class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-6">
                <h1 class="m-0 text-dark">
                    <i class="fas fa-cubes mr-2"></i><?php echo $lang->get('api'); ?>
                </h1>
            </div><!-- /.col -->
        </div><!-- /.row -->
    </div><!-- /.container-fluid -->
</div>
<!-- /.content-header -->

<section class="content">
    <div class="container-fluid">
        <div class="row">
            <div class="col-12">
                <div class='card card-primary'>
                    <div class='card-header'>
                        <h3 class='card-title'><?php echo $lang->get('api_configuration'); ?></h3>
                    </div>
                    <!-- /.card-header -->
                    <!-- form start -->
                    <div class='card-body'>

                        <div class='row mb-2'>
                            <div class='col-10'>
                                <?php echo $lang->get('settings_api'); ?>
                                <small id='passwordHelpBlock' class='form-text text-muted'>
                                    <?php echo $lang->get('settings_api_tip'); ?>
                                </small>
                            </div>
                            <div class='col-2'>
                                <div class='toggle toggle-modern' id='api' data-toggle-on='<?php echo isset($SETTINGS['api']) === true && (int) $SETTINGS['api'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='api_input' value='<?php echo isset($SETTINGS['api']) === true && (int) $SETTINGS['api'] === 1 ? '1' : '0'; ?>' />
                            </div>
                        </div>

                        <div class='row mb-3'>
                            <div class='col-10'>
                                <?php echo $lang->get('settings_api_token_duration'); ?>
                                <small id='passwordHelpBlock' class='form-text text-muted'>
                                    <?php echo $lang->get('settings_api_token_duration_tip'); ?>
                                </small>
                            </div>
                            <div class='col-2'>
                            <input type='text' class='form-control form-control-sm' id='api_token_duration' value='<?php echo isset($SETTINGS['api_token_duration']) === true ? (int) $SETTINGS['api_token_duration'] : 60; ?>'>
                            </div>
                        </div>

                        <div class='row mb-3'>
                            <div class='col-7'>
                                <?php echo $lang->get('settings_api_cors_origins'); ?>
                                <small class='form-text text-muted'>
                                    <?php echo $lang->get('settings_api_cors_origins_tip'); ?>
                                </small>
                            </div>
                            <div class='col-5'>
                                <input type='text' class='form-control form-control-sm' id='api_cors_origins' value='<?php echo htmlspecialchars((string) ($SETTINGS['api_cors_origins'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>'>
                            </div>
                        </div>

                        <div class='row mb-2'>
                            <div class='col-10'>
                                <?php echo $lang->get('settings_api_require_https'); ?>
                                <small class='form-text text-muted'>
                                    <?php echo $lang->get('settings_api_require_https_tip'); ?>
                                </small>
                            </div>
                            <div class='col-2'>
                                <div class='toggle toggle-modern' id='api_require_https' data-toggle-on='<?php echo isset($SETTINGS['api_require_https']) === true && (int) $SETTINGS['api_require_https'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='api_require_https_input' value='<?php echo isset($SETTINGS['api_require_https']) === true && (int) $SETTINGS['api_require_https'] === 1 ? '1' : '0'; ?>' />
                            </div>
                        </div>

                        <div class='row mb-2'>
                            <div class='col-10'>
                                <?php echo htmlspecialchars($lang->get('secure_send_api_enabled'), ENT_QUOTES, 'UTF-8'); ?>
                                <small class='form-text text-muted'>
                                    <?php echo htmlspecialchars($lang->get('secure_send_api_enabled_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                </small>
                            </div>
                            <div class='col-2'>
                                <div class='toggle toggle-modern' id='secure_send_api_enabled' data-toggle-on='<?php echo (int) ($SETTINGS['secure_send_api_enabled'] ?? 0) === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='secure_send_api_enabled_input' value='<?php echo (int) ($SETTINGS['secure_send_api_enabled'] ?? 0) === 1 ? '1' : '0'; ?>' />
                            </div>
                        </div>

                        <div class='row mb-3'>
                            <div class='col-10'>
                                <?php echo $lang->get('settings_api_rate_limit'); ?>
                                <small class='form-text text-muted'>
                                    <?php echo $lang->get('settings_api_rate_limit_tip'); ?>
                                </small>
                            </div>
                            <div class='col-2'>
                                <input type='text' class='form-control form-control-sm' id='api_rate_limit_per_minute' value='<?php echo isset($SETTINGS['api_rate_limit_per_minute']) === true ? (int) $SETTINGS['api_rate_limit_per_minute'] : 0; ?>'>
                            </div>
                        </div>

                        <div class='row mb-3'>
                            <div class='col-10'>
                                <?php echo $lang->get('settings_offline_sync_window'); ?>
                                <small class='form-text text-muted'>
                                    <?php echo $lang->get('settings_offline_sync_window_tip'); ?>
                                </small>
                            </div>
                            <div class='col-2'>
                                <input type='text' class='form-control form-control-sm' id='offline_sync_window_days' value='<?php echo isset($SETTINGS['offline_sync_window_days']) === true ? (int) $SETTINGS['offline_sync_window_days'] : 90; ?>'>
                            </div>
                        </div>

                        <ul class="nav nav-tabs">
                            <li class="nav-item">
                                <a class="nav-link active" data-toggle="tab" href="#users" role="tab" aria-controls="users"><?php echo $lang->get('users'); ?></a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" data-toggle="tab" href="#extension" role="tab" aria-controls="extension"><?php echo $lang->get('browser_extension'); ?></a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="mobile-application-tab" data-toggle="tab" href="#mobile-application" role="tab" aria-controls="mobile-application"><?php echo htmlspecialchars($lang->get('device_pairing_mobile_application'), ENT_QUOTES, 'UTF-8'); ?></a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" data-toggle="tab" href="#licence" role="tab" aria-controls="licence"><?php echo $lang->get('licence_management'); ?></a>
                            </li>
                        </ul>

                        <div class="tab-content">
                            <div class="tab-pane fade show active" id="users" role="tabpanel" aria-labelledby="keys-tab">
                                <?php
                                $rowsKeys = DB::query(
                                    'SELECT a.*, u.name, u.lastname, u.login
                                    FROM ' . prefixTable('api') . ' AS a
                                    INNER JOIN ' . prefixTable('users') . ' AS u ON a.user_id = u.id
                                    WHERE a.type = %s AND u.disabled = %i AND u.deleted_at IS NULL AND u.id NOT IN %li AND u.admin = %i
                                    ORDER BY u.login ASC',
                                    'user',
                                    0,
                                    [API_USER_ID, SSH_USER_ID, SSH_USER_ID, TP_USER_ID],
                                    0
                                );
                                $apiKeysCount = count($rowsKeys);
                                ?>
                                <div class="row mb-4 mt-4">
                                    <div class="col-12 col-lg-8 text-muted mb-2 mb-lg-0">
                                        <?php echo $lang->get('users_api_access_info'); ?>
                                    </div>
                                    <div class="col-12 col-lg-4 text-lg-right">
                                        <div class="btn-group<?php echo $apiKeysCount > 0 ? '' : ' hidden'; ?>">
                                            <button type="button" class="btn btn-default dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                                <i class="fas fa-users-cog mr-1"></i><?php echo htmlspecialchars($lang->get('api_bulk_actions'), ENT_QUOTES, 'UTF-8'); ?>
                                            </button>
                                            <div class="dropdown-menu dropdown-menu-right">
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="enabled" data-value="1"><?php echo htmlspecialchars($lang->get('api_bulk_enable'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="enabled" data-value="0"><?php echo htmlspecialchars($lang->get('api_bulk_disable'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="allowed_to_create" data-value="1"><?php echo htmlspecialchars($lang->get('api_bulk_allow_create'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="allowed_to_create" data-value="0"><?php echo htmlspecialchars($lang->get('api_bulk_deny_create'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="allowed_to_update" data-value="1"><?php echo htmlspecialchars($lang->get('api_bulk_allow_update'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="allowed_to_update" data-value="0"><?php echo htmlspecialchars($lang->get('api_bulk_deny_update'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="extension_pin_required" data-value="1"><?php echo htmlspecialchars($lang->get('api_bulk_require_pin'), ENT_QUOTES, 'UTF-8'); ?></a>
                                                <a class="dropdown-item api-bulk-action" href="#" data-field="extension_pin_required" data-value="0"><?php echo htmlspecialchars($lang->get('api_bulk_unrequire_pin'), ENT_QUOTES, 'UTF-8'); ?></a>
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-default pointer infotip" title="<?php echo $lang->get('build_missing_api_keys'); ?>" id="button-refresh-users-api">
                                            <i class="fas fa-sync-alt"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class='row mb-2'>
                                    <div class='col-10'>
                                        <?php echo htmlspecialchars($lang->get('api_enabled_for_new_users'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('api_enabled_for_new_users_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-2'>
                                        <div class='toggle toggle-modern' id='api_enabled_for_new_users' data-toggle-on='<?php echo (int) ($SETTINGS['api_enabled_for_new_users'] ?? 0) === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='api_enabled_for_new_users_input' value='<?php echo (int) ($SETTINGS['api_enabled_for_new_users'] ?? 0) === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='col-10'>
                                        <?php echo htmlspecialchars($lang->get('api_new_users_can_create'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('api_new_users_can_create_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-2'>
                                        <div class='toggle toggle-modern' id='api_new_users_can_create' data-toggle-on='<?php echo (int) ($SETTINGS['api_new_users_can_create'] ?? 0) === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='api_new_users_can_create_input' value='<?php echo (int) ($SETTINGS['api_new_users_can_create'] ?? 0) === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='col-10'>
                                        <?php echo htmlspecialchars($lang->get('api_new_users_can_update'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('api_new_users_can_update_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-2'>
                                        <div class='toggle toggle-modern' id='api_new_users_can_update' data-toggle-on='<?php echo (int) ($SETTINGS['api_new_users_can_update'] ?? 0) === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='api_new_users_can_update_input' value='<?php echo (int) ($SETTINGS['api_new_users_can_update'] ?? 0) === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='col-10'>
                                        <?php echo htmlspecialchars($lang->get('api_new_users_pin_required'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('api_new_users_pin_required_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-2'>
                                        <div class='toggle toggle-modern' id='api_new_users_pin_required' data-toggle-on='<?php echo (int) ($SETTINGS['api_new_users_pin_required'] ?? 0) === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='api_new_users_pin_required_input' value='<?php echo (int) ($SETTINGS['api_new_users_pin_required'] ?? 0) === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>

                                <div class="row mb-3<?php echo $apiKeysCount > 0 ? '' : ' hidden'; ?>">
                                    <div class="col-12 col-lg-6">
                                        <div class="input-group input-group-sm">
                                            <div class="input-group-prepend">
                                                <div class="input-group-text">
                                                    <i class="fas fa-search"></i>
                                                </div>
                                            </div>
                                            <input type="search" class="form-control" placeholder="<?php echo $lang->get('find'); ?>" aria-label="<?php echo $lang->get('find'); ?>" id="api-users-search">
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="mt-4">
                                    <table class="table table-hover table-striped<?php echo $apiKeysCount > 0 ? '' : ' hidden'; ?> table-responsive" style="width:100%" id="table-api-keys">
                                        <thead>
                                            <tr>
                                                <th><?php echo $lang->get('user'); ?></th>
                                                <th><i class="fa-solid fa-user-check infotip" title="<?php echo $lang->get('enabled'); ?>"></i></th>
                                                <th><i class="fa-regular fa-square-plus infotip" title="<?php echo $lang->get('allowed_to_create'); ?>"></i></th>
                                                <th><i class="fa-solid fa-glasses infotip" title="<?php echo $lang->get('allowed_to_read'); ?>"></i></th>
                                                <th><i class="fa-solid fa-pencil infotip" title="<?php echo $lang->get('allowed_to_update'); ?>"></i></th>
                                                <th><i class="fa-solid fa-trash infotip" title="<?php echo $lang->get('allowed_to_delete'); ?>"></i></th>
                                                <th><i class="fa-solid fa-key infotip" title="<?php echo htmlspecialchars($lang->get('extension_pin_required'), ENT_QUOTES, 'UTF-8'); ?>"></i></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            foreach ($rowsKeys as $key) {
                                                echo '
                                                    <tr data-id="' . strval($key['increment_id']) . '">
                                                    <td>' . strval($key['name']) . ' ' . strval($key['lastname']) . ' (<i>'.strval($key['login']).'</i>)</td>
                                                    <td><i class="fas '.(intval($key['enabled']) === 1 ? 'fa-toggle-on text-info' : 'fa-toggle-off').' mr-1 text-center pointer api-clickme-action" data-field="enabled" data-increment-id="' . strval($key['increment_id']) . '"></i></td>
                                                    <td><i class="fas '.(intval($key['allowed_to_create']) === 1 ? 'fa-toggle-on text-info' : 'fa-toggle-off').' mr-1 text-center pointer api-clickme-action" data-field="allowed_to_create" data-increment-id="' . strval($key['increment_id']) . '"></i></td>
                                                    <td><i class="fas '.(intval($key['allowed_to_read']) === 1 ? 'fa-toggle-on text-info' : 'fa-toggle-off').' mr-1 text-center pointer api-clickme-action" data-field="allowed_to_read" data-increment-id="' . strval($key['increment_id']) . '"></i></td>
                                                    <td><i class="fas '.(intval($key['allowed_to_update']) === 1 ? 'fa-toggle-on text-info' : 'fa-toggle-off').' mr-1 text-center pointer api-clickme-action" data-field="allowed_to_update" data-increment-id="' . strval($key['increment_id']) . '"></i></td>
                                                    <td><i class="fas '.(intval($key['allowed_to_delete']) === 1 ? 'fa-toggle-on text-info' : 'fa-toggle-off').' mr-1 text-center pointer api-clickme-action" data-field="allowed_to_delete" data-increment-id="' . strval($key['increment_id']) . '"></i></td>
                                                    <td><i class="fas '.(intval($key['extension_pin_required'] ?? 0) === 1 ? 'fa-toggle-on text-info' : 'fa-toggle-off').' mr-1 text-center pointer api-clickme-action" data-field="extension_pin_required" data-increment-id="' . strval($key['increment_id']) . '"></i></td>
                                                </tr>';
                                            } ?>
                                        </tbody>
                                    </table>

                                    <div class="mt-2 hidden" id="api-search-no-results">
                                        <i class="fas fa-info mr-2 text-warning"></i><?php echo $lang->get('no_item_to_display'); ?>
                                    </div>

                                    <div class="mt-2<?php echo $apiKeysCount > 0 ? ' hidden' : ''; ?>" id="api-no-keys">
                                        <i class="fas fa-info mr-2 text-warning"></i><?php echo $lang->get('no_data_defined'); ?>
                                    </div>

                                </div>
                            </div>

                            <div class="tab-pane fade show" id="extension" role="tabpanel" aria-labelledby="extension-tab">
                                <div class='col-12 mt-2'>
                                    <div class="alert alert-info" role="alert">
                                        <?php echo $lang->get('browser_extension_instructions'); ?>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo $lang->get('browser_extension_fqdn'); ?>
                                        <small id='passwordHelpBlock' class='form-text text-muted'>
                                            <?php echo $lang->get('browser_extension_fqdn_tip'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                    <input type='text' class='form-control form-control-sm' id='browser_extension_fqdn' value='<?php echo isset($SETTINGS['browser_extension_fqdn']) === true ? (string) $SETTINGS['browser_extension_fqdn'] : ''; ?>' placeholder='<?php echo htmlspecialchars($browserFqdn, ENT_QUOTES, 'UTF-8'); ?>'>                                    </div>
                                </div>
                                
                                <div class='row mt-2 mb-2'>
                                    <div class='col-5'>
                                        <?php echo $lang->get('browser_extension_key'); ?>
                                        <small id='passwordHelpBlock' class='form-text text-muted'>
                                            <?php echo $lang->get('browser_extension_key_tip'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <input type='text' class='form-control form-control-sm' disabled="disabled" id='browser_extension_key' value='<?php echo $browserExtensionKey; ?>'>
                                    </div>
                                    <div class='col-2'>
                                        <button class="btn btn-sm btn-primary ml-1" id="copy-extension-key"><i class="fa-regular fa-copy pointer"></i></button>
<?php if ($browserExtensionKey === '') { ?>
                                        <button class="btn btn-sm btn-primary ml-1" id="generate-extension-key"><i class="fa-solid fa-rotate pointer"></i></button>
<?php } ?>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo $lang->get('extension_token_all_auth_types'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo $lang->get('extension_token_all_auth_types_tip'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <div class='toggle toggle-modern' id='extension_token_all_auth_types' data-toggle-on='<?php echo isset($SETTINGS['extension_token_all_auth_types']) === true && (int) $SETTINGS['extension_token_all_auth_types'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='extension_token_all_auth_types_input' value='<?php echo isset($SETTINGS['extension_token_all_auth_types']) === true && (int) $SETTINGS['extension_token_all_auth_types'] === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo $lang->get('webauthn_provider_enabled'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo $lang->get('webauthn_provider_enabled_tip'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <div class='toggle toggle-modern' id='webauthn_provider_enabled' data-toggle-on='<?php echo isset($SETTINGS['webauthn_provider_enabled']) === true && (int) $SETTINGS['webauthn_provider_enabled'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='webauthn_provider_enabled_input' value='<?php echo isset($SETTINGS['webauthn_provider_enabled']) === true && (int) $SETTINGS['webauthn_provider_enabled'] === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo $lang->get('webauthn_email_on_add'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo $lang->get('webauthn_email_on_add_tip'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <div class='toggle toggle-modern' id='webauthn_email_on_add' data-toggle-on='<?php echo isset($SETTINGS['webauthn_email_on_add']) === false || (int) $SETTINGS['webauthn_email_on_add'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='webauthn_email_on_add_input' value='<?php echo isset($SETTINGS['webauthn_email_on_add']) === false || (int) $SETTINGS['webauthn_email_on_add'] === 1 ? '1' : '0'; ?>' />
                                    </div>
                                </div>

<?php
require_once __DIR__ . '/../sources/offline_vault_api_logic.php';
$offlineVaultEnabled = (int) ($SETTINGS['offline_vault_enabled'] ?? 0) === 1;
$offlineVaultTotp = (int) ($SETTINGS['offline_vault_totp_allowed'] ?? 0) === 1;
// A missing row keeps personal folders, as offlineVaultApiPolicy() does.
$offlineVaultPersonal = (int) ($SETTINGS['offline_vault_personal_folders'] ?? 1) === 1;
$offlineVaultRoles = offlineVaultAllowedRoles($SETTINGS['offline_vault_roles'] ?? '');
?>
                                <div class='row mt-4 mb-2'>
                                    <div class='col-12'>
                                        <h6 class='mb-0'><?php echo htmlspecialchars($lang->get('offline_vault_title'), ENT_QUOTES, 'UTF-8'); ?></h6>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_title_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo htmlspecialchars($lang->get('offline_vault_enabled'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_enabled_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <div class='toggle toggle-modern' id='offline_vault_enabled' data-toggle-on='<?php echo $offlineVaultEnabled === true ? 'true' : 'false'; ?>'></div><input type='hidden' id='offline_vault_enabled_input' value='<?php echo $offlineVaultEnabled === true ? '1' : '0'; ?>' />
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo htmlspecialchars($lang->get('offline_vault_roles'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_roles_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <select class='form-control form-control-sm select2' id='offline_vault_roles' multiple="multiple" style="width:100%;">
<?php foreach (getRolesTitles() as $offlineVaultRole) { ?>
                                            <option value="<?php echo (int) $offlineVaultRole['id']; ?>"<?php echo in_array((int) $offlineVaultRole['id'], $offlineVaultRoles, true) === true ? ' selected' : ''; ?>><?php echo htmlspecialchars((string) $offlineVaultRole['title'], ENT_QUOTES, 'UTF-8'); ?></option>
<?php } ?>
                                        </select>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo htmlspecialchars($lang->get('offline_vault_max_retention_days'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_max_retention_days_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <input type='text' class='form-control form-control-sm' id='offline_vault_max_retention_days' value='<?php echo offlineVaultRetentionDays($SETTINGS['offline_vault_max_retention_days'] ?? null); ?>'>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo htmlspecialchars($lang->get('offline_vault_min_sync_minutes'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_min_sync_minutes_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <input type='text' class='form-control form-control-sm' id='offline_vault_min_sync_minutes' value='<?php echo offlineVaultMinSyncMinutes($SETTINGS['offline_vault_min_sync_minutes'] ?? null); ?>'>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo htmlspecialchars($lang->get('offline_vault_personal_folders'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_personal_folders_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <div class='toggle toggle-modern' id='offline_vault_personal_folders' data-toggle-on='<?php echo $offlineVaultPersonal === true ? 'true' : 'false'; ?>'></div><input type='hidden' id='offline_vault_personal_folders_input' value='<?php echo $offlineVaultPersonal === true ? '1' : '0'; ?>' />
                                    </div>
                                </div>

                                <div class='row mt-2 mb-2'>
                                    <div class='col-7'>
                                        <?php echo htmlspecialchars($lang->get('offline_vault_totp_allowed'), ENT_QUOTES, 'UTF-8'); ?>
                                        <small class='form-text text-muted'>
                                            <?php echo htmlspecialchars($lang->get('offline_vault_totp_allowed_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    </div>
                                    <div class='col-5'>
                                        <div class='toggle toggle-modern' id='offline_vault_totp_allowed' data-toggle-on='<?php echo $offlineVaultTotp === true ? 'true' : 'false'; ?>'></div><input type='hidden' id='offline_vault_totp_allowed_input' value='<?php echo $offlineVaultTotp === true ? '1' : '0'; ?>' />
                                    </div>
                                </div>

<?php
$deploymentUrl = extensionDeploymentUrl((string) ($SETTINGS['cpassman_url'] ?? ''));
$deploymentIsHttps = str_starts_with($deploymentUrl, 'https://');
$usersWithoutApi = count(array_filter($rowsKeys, static function (array $row): bool {
    return (int) $row['enabled'] !== 1;
}));
$deploymentChecks = [
    'extension_deployment_check_api' => (int) ($SETTINGS['api'] ?? 0) === 1,
    'extension_deployment_check_token' => (int) ($SETTINGS['extension_token_all_auth_types'] ?? 0) === 1,
    'extension_deployment_check_https' => $deploymentIsHttps,
    'extension_deployment_check_licence' => $browserExtensionFqdnIsValid && $browserExtensionKey !== '',
    'extension_deployment_check_users' => $usersWithoutApi === 0,
];
?>
                                <div class="card card-outline card-primary mt-4 mb-2">
                                    <div class="card-header">
                                        <h6 class="mb-0"><i class="fas fa-desktop mr-2"></i><?php echo htmlspecialchars($lang->get('extension_deployment_title'), ENT_QUOTES, 'UTF-8'); ?></h6>
                                        <small class="form-text text-muted"><?php echo htmlspecialchars($lang->get('extension_deployment_tip'), ENT_QUOTES, 'UTF-8'); ?></small>
                                    </div>
                                    <div class="card-body">
                                        <div class="text-uppercase text-muted small font-weight-bold mb-2"><?php echo htmlspecialchars($lang->get('extension_deployment_prerequisites'), ENT_QUOTES, 'UTF-8'); ?></div>
                                        <div class="row">
<?php foreach ($deploymentChecks as $deploymentCheck => $deploymentCheckOk) { ?>
                                            <div class="col-md-6 mb-1" data-deployment-check="<?php echo $deploymentCheck; ?>"><i class="fas <?php echo $deploymentCheckOk === true ? 'fa-check text-success' : 'fa-exclamation-triangle text-warning'; ?> fa-fw mr-2"></i><?php echo htmlspecialchars($lang->get($deploymentCheck), ENT_QUOTES, 'UTF-8'); ?><?php if ($deploymentCheck === 'extension_deployment_check_users') { ?><span id="extension-deployment-users-missing"><?php echo $usersWithoutApi > 0 ? ' (' . $usersWithoutApi . ')' : ''; ?></span><?php } ?></div>
<?php } ?>
                                        </div>
<?php if ($deploymentUrl !== '') { ?>
                                        <hr>
                                        <div class="text-uppercase text-muted small font-weight-bold mb-2"><?php echo htmlspecialchars($lang->get('extension_deployment_option'), ENT_QUOTES, 'UTF-8'); ?></div>
                                        <div class="custom-control custom-switch">
                                            <input type="checkbox" class="custom-control-input" id="extension-deployment-silent"<?php echo $deploymentIsHttps === true ? '' : ' disabled'; ?>>
                                            <label class="custom-control-label" for="extension-deployment-silent"><?php echo htmlspecialchars($lang->get('extension_deployment_silent'), ENT_QUOTES, 'UTF-8'); ?></label>
                                            <small class="form-text text-muted"><?php echo htmlspecialchars($lang->get('extension_deployment_silent_tip'), ENT_QUOTES, 'UTF-8'); ?></small>
                                        </div>
                                        <hr>
                                        <div class="text-uppercase text-muted small font-weight-bold mb-2"><?php echo htmlspecialchars($lang->get('extension_deployment_files'), ENT_QUOTES, 'UTF-8'); ?></div>
<?php
    $deploymentFileGroups = [
        ['fa-chrome', $lang->get('extension_deployment_browser_chromium'), [
            'teampass-extension-policy.reg' => 'extension_deployment_file_policy',
            'teampass-extension-install.reg' => 'extension_deployment_file_install',
        ]],
        ['fa-firefox-browser', 'Firefox', [
            'policies.json' => 'extension_deployment_file_firefox',
        ]],
    ];
    foreach ($deploymentFileGroups as [$deploymentIcon, $deploymentBrowser, $deploymentFiles]) { ?>
                                        <div class="row align-items-center">
                                            <div class="col-md-3 mb-1"><i class="fab <?php echo $deploymentIcon; ?> fa-fw mr-2"></i><?php echo htmlspecialchars($deploymentBrowser, ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="col-md-9">
<?php foreach ($deploymentFiles as $deploymentFile => $deploymentLabel) { ?>
                                                <button type="button" class="btn btn-sm btn-default mr-1 mb-1 extension-deployment-download" data-file="<?php echo $deploymentFile; ?>">
                                                    <i class="fas fa-download mr-1"></i><?php echo htmlspecialchars($lang->get($deploymentLabel), ENT_QUOTES, 'UTF-8'); ?>
                                                </button>
<?php } ?>
                                            </div>
                                        </div>
<?php } ?>
<?php $deploymentLanguage = extensionDeploymentLanguage((string) ($SETTINGS['default_language'] ?? 'english')); ?>
                                        <small class="form-text text-muted">
                                            <i class="fas fa-language fa-fw mr-1"></i><?php echo $deploymentLanguage !== null
                                                ? htmlspecialchars(str_replace('#language#', $deploymentLanguage[1], $lang->get('extension_deployment_language')), ENT_QUOTES, 'UTF-8')
                                                : htmlspecialchars($lang->get('extension_deployment_language_missing'), ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
<?php } ?>
                                    </div>
                                </div>

                            </div>

                            <div class="tab-pane fade" id="mobile-application" role="tabpanel" aria-labelledby="mobile-application-tab">
                                <div class='row mt-4 mb-3'>
                                    <div class='col-10'>
                                        <?php echo htmlspecialchars($lang->get('device_pairing_admin_title'), ENT_QUOTES, 'UTF-8'); ?>
                                        <span class="badge badge-info ml-1"><?php echo htmlspecialchars($lang->get('device_pairing_experimental'), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <small class="form-text text-muted"><?php echo htmlspecialchars($lang->get('device_pairing_admin_tip'), ENT_QUOTES, 'UTF-8'); ?></small>
                                    </div>
                                    <div class='col-2'>
                                        <?php if ((int) ($SETTINGS['device_pairing_schema'] ?? 0) >= 3) : ?>
                                        <div class="toggle toggle-modern" id="device_pairing_enabled" data-toggle-on="<?php echo (int) ($SETTINGS['device_pairing_enabled'] ?? 0) === 1 ? 'true' : 'false'; ?>"></div>
                                        <input type="hidden" id="device_pairing_enabled_input" value="<?php echo (int) ($SETTINGS['device_pairing_enabled'] ?? 0) === 1 ? '1' : '0'; ?>">
                                        <?php else : ?>
                                        <small class="text-warning"><?php echo htmlspecialchars($lang->get('device_pairing_upgrade_needed'), ENT_QUOTES, 'UTF-8'); ?></small>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <?php if ((int) ($SETTINGS['device_pairing_schema'] ?? 0) >= 3) : ?>
                                <div class="row mb-3">
                                    <div class="col-10">
                                        <label for="device_pairing_token_lifetime_days"><?php echo htmlspecialchars($lang->get('device_pairing_lifetime'), ENT_QUOTES, 'UTF-8'); ?></label>
                                        <small class="form-text text-muted"><?php echo htmlspecialchars($lang->get('device_pairing_lifetime_tip'), ENT_QUOTES, 'UTF-8'); ?></small>
                                    </div>
                                    <div class="col-2">
                                        <input type="number" class="form-control form-control-sm" id="device_pairing_token_lifetime_days" min="1" max="3650" value="<?php echo apiDeviceLifetimeDays($SETTINGS); ?>">
                                    </div>
                                </div>
                                <?php endif; ?>

                                <?php if ((int) ($SETTINGS['device_pairing_schema'] ?? 0) >= 3
                                    && (int) DB::queryFirstField('SELECT admin FROM ' . prefixTable('users') . ' WHERE id = %i AND disabled = 0 AND deleted_at IS NULL', (int) $session->get('user-id')) === 1) : ?>
                                <div class="mt-4" id="external-device-admin">
                                    <h5><?php echo htmlspecialchars($lang->get('device_pairing_admin_devices'), ENT_QUOTES, 'UTF-8'); ?></h5>
                                    <div class="row mb-4 mt-4">
                                        <div class="col-12 col-lg-8 text-muted mb-2 mb-lg-0">
                                            <?php echo htmlspecialchars($lang->get('device_pairing_admin_devices_tip'), ENT_QUOTES, 'UTF-8'); ?>
                                        </div>
                                        <div class="col-12 col-lg-4 text-lg-right">
                                            <button type="button" class="btn btn-default" id="device-admin-refresh" title="<?php echo htmlspecialchars($lang->get('device_pairing_refresh'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($lang->get('device_pairing_refresh'), ENT_QUOTES, 'UTF-8'); ?>">
                                                <i class="fas fa-sync-alt" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="row mb-3">
                                        <div class="col-12 col-lg-6">
                                            <div class="input-group input-group-sm">
                                                <div class="input-group-prepend"><div class="input-group-text"><i class="fas fa-search" aria-hidden="true"></i></div></div>
                                                <input type="search" class="form-control no-save" id="device-admin-search" maxlength="200" placeholder="<?php echo htmlspecialchars($lang->get('device_pairing_admin_search'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($lang->get('device_pairing_admin_search'), ENT_QUOTES, 'UTF-8'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div id="device-admin-list" role="status" aria-live="polite"></div>
                                    <div class="table-responsive mt-4">
                                        <table class="table table-hover table-striped d-none" id="device-admin-table">
                                            <thead><tr>
                                                <th scope="col"><?php echo htmlspecialchars($lang->get('user'), ENT_QUOTES, 'UTF-8'); ?></th>
                                                <th scope="col"><?php echo htmlspecialchars($lang->get('device_pairing_device'), ENT_QUOTES, 'UTF-8'); ?></th>
                                                <th scope="col"><?php echo htmlspecialchars($lang->get('extension_token_created'), ENT_QUOTES, 'UTF-8'); ?></th>
                                                <th scope="col"><?php echo htmlspecialchars($lang->get('extension_token_last_used'), ENT_QUOTES, 'UTF-8'); ?></th>
                                                <th scope="col"><?php echo htmlspecialchars($lang->get('device_pairing_valid_until'), ENT_QUOTES, 'UTF-8'); ?></th>
                                                <th scope="col"><span class="sr-only"><?php echo htmlspecialchars($lang->get('device_pairing_revoke'), ENT_QUOTES, 'UTF-8'); ?></span></th>
                                            </tr></thead>
                                            <tbody id="device-admin-rows"></tbody>
                                        </table>
                                    </div>
                                    <div class="d-flex justify-content-between mt-3">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="device-admin-previous" disabled><?php echo htmlspecialchars($lang->get('device_pairing_previous'), ENT_QUOTES, 'UTF-8'); ?></button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="device-admin-next" disabled><?php echo htmlspecialchars($lang->get('device_pairing_next'), ENT_QUOTES, 'UTF-8'); ?></button>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="tab-pane fade" id="licence" role="tabpanel" aria-labelledby="licence-tab">
                                <div class='row mt-4 mb-2'>
                                    <div class='col-5'>
                                        <?php echo $lang->get('browser_extension_fqdn'); ?>
                                    </div>
                                    <div class='col-7'>
                                        <span class="font-weight-bold" id="licence-identity-fqdn"><?php echo htmlspecialchars($browserExtensionFqdn, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <i class="fa-solid fa-circle-check text-success ml-1<?php echo $browserExtensionFqdnIsValid === true ? '' : ' hidden'; ?>"></i>
                                        <i class="fa-solid fa-triangle-exclamation text-danger ml-1<?php echo $browserExtensionFqdnIsValid === true ? ' hidden' : ''; ?>"></i>
                                    </div>
                                </div>

                                <div class='row mt-2 mb-3'>
                                    <div class='col-5'>
                                        <?php echo $lang->get('browser_extension_key'); ?>
                                    </div>
                                    <div class='col-7'>
                                        <span class="text-monospace" id="licence-identity-key"><?php echo $browserExtensionKey === '' ? '&mdash;' : htmlspecialchars(substr($browserExtensionKey, 0, 6), ENT_QUOTES, 'UTF-8') . str_repeat('&bull;', 10); ?></span>
<?php if ($browserExtensionKey !== '') { ?>
                                        <button class="btn btn-sm btn-default ml-2" id="copy-licence-key" data-key="<?php echo htmlspecialchars($browserExtensionKey, ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-regular fa-copy pointer"></i></button>
<?php } ?>
                                    </div>
                                </div>

                                <div id="licence-panel">
                                    <i class="fas fa-circle-notch fa-spin mr-2"></i><?php echo $lang->get('please_wait'); ?>
                                </div>
                            </div>
                        </div>

                        <div class="form-group">

                        </div>

                        <div class="form-group mt-8">

                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>
