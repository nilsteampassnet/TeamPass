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
 * @file      oauth.php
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
use TeampassClasses\OAuth2Controller\OAuth2Controller;

// Load functions
require_once __DIR__.'/../sources/main.functions.php';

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
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('oauth') === false) {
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
 
// LDAP type currently loaded
$ldap_type = $SETTINGS['ldap_type'] ?? '';

?>

<!-- Content Header (Page header) -->
<div class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-12">
                <h1 class="m-0 text-dark"><i class="fas fa-plug mr-2"></i><?php echo $lang->get('oauth'); ?></h1>
            </div><!-- /.col -->
        </div><!-- /.row -->
    </div><!-- /.container-fluid -->
</div>
<!-- /.content-header -->


<!-- Main content -->
<div class='content'>
    <div class='container-fluid'>
        <div class='row'>
            <div class='col-md-12'>
                <div class='card card-primary'>
                    <div class='card-header'>
                        <h3 class='card-title'><?php echo $lang->get('admin_oauth_configuration'); ?></h3>
                    </div>
                    <!-- /.card-header -->
                    <!-- form start -->
                    <form role='form-horizontal'>
                        <div class='card-body'>

                            <div class='row mb-2'>
                                <div class='col-10'>
                                    <?php echo $lang->get('settings_oauth_mode'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('settings_oauth_providers_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-2'>
                                    <div class='toggle toggle-modern' id='oauth2_enabled' data-toggle-on='<?php echo isset($SETTINGS['oauth2_enabled']) === true && (int) $SETTINGS['oauth2_enabled'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='oauth2_enabled_input' value='<?php echo isset($SETTINGS['oauth2_enabled']) && (int) $SETTINGS['oauth2_enabled'] === 1 ? 1 : 0; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2'>
                                <div class='col-10'>
                                    <?php echo $lang->get('settings_oauth2_api_enabled'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('settings_oauth2_api_enabled_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-2'>
                                    <div class='toggle toggle-modern' id='oauth2_api_enabled' data-toggle-on='<?php echo isset($SETTINGS['oauth2_api_enabled']) === true && (int) $SETTINGS['oauth2_api_enabled'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='oauth2_api_enabled_input' value='<?php echo isset($SETTINGS['oauth2_api_enabled']) && (int) $SETTINGS['oauth2_api_enabled'] === 1 ? 1 : 0; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('app_name'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('app_name_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_client_appname' value='<?php echo $SETTINGS['oauth2_client_appname'] ?? 'Login with Azure'; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('callback_url'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('callback_url_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_callback_url' value='<?php echo rtrim($SETTINGS['cpassman_url'], '/').'/'.OAUTH2_REDIRECTURI; ?>' disabled>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('client_id'); ?>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_client_id' value='<?php echo $SETTINGS['oauth2_client_id'] ?? ''; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('client_secret'); ?>
                                </div>
                                <div class='col-7'>
                                    <input type='password' class='form-control form-control-sm setting-oauth setting-secret' id='oauth2_client_secret' value='' autocomplete='new-password' placeholder='<?php echo empty($SETTINGS['oauth2_client_secret']) === true ? '' : $lang->get('bck_externalized_secret_keep_existing'); ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('tenant_id'); ?>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_tenant_id' value='<?php echo $SETTINGS['oauth2_tenant_id'] ?? ''; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('oauth2_client_urlResourceOwnerDetails'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('oauth2_client_urlResourceOwnerDetails_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_client_urlResourceOwnerDetails' value='<?php echo $SETTINGS['oauth2_client_urlResourceOwnerDetails'] ?? ''; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('scopes'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('scopes_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_client_scopes' value='<?php echo $SETTINGS['oauth2_client_scopes'] ?? 'openid,profile,email,User.Read,Group.Read.All'; ?>'>
                                </div>
                            </div>

                            <?php $oauth2UsernameClaim = OAuth2Controller::usernameClaim((string) ($SETTINGS['oauth2_username_claim'] ?? '')); ?>
                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('oauth2_username_claim'); ?>
                                    <small class='form-text text-muted'>
                                        <?php echo $lang->get('oauth2_username_claim_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <select class='form-control form-control-sm setting-oauth' id='oauth2_username_claim' data-saved-value='<?php echo $oauth2UsernameClaim; ?>'>
                                        <?php foreach (OAuth2Controller::USERNAME_CLAIMS as $claim) { ?>
                                        <option value='<?php echo $claim; ?>'<?php echo $claim === $oauth2UsernameClaim ? ' selected' : ''; ?>><?php echo $claim; ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('oauth2_allowed_email_domains'); ?>
                                    <small class='form-text text-muted'>
                                        <?php echo $lang->get('oauth2_allowed_email_domains_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_allowed_email_domains' placeholder='example.com' value='<?php echo htmlspecialchars((string) ($SETTINGS['oauth2_allowed_email_domains'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>' data-saved-value='<?php echo htmlspecialchars((string) ($SETTINGS['oauth2_allowed_email_domains'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('authorization_endpoint'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('replace_tenant_id'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_client_endpoint' value='<?php echo $SETTINGS['oauth2_client_endpoint'] ?? 'https://login.microsoftonline.com/{tenant-id}/oauth2/v2.0/authorize'; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2 tr-ldap'>
                                <div class='col-5'>
                                    <?php echo $lang->get('token_endpoint'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('replace_tenant_id'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth2_client_token' value='<?php echo $SETTINGS['oauth2_client_token'] ?? 'https://login.microsoftonline.com/{tenant-id}/oauth2/v2.0/token'; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2'>
                                <div class='col-5'>
                                    <?php echo $lang->get('newly_created_user_is_administrated_by'); ?>
                                </div>
                                <div class='col-7'>
                                    <select class='form-control form-control-sm select2' id='oauth_new_user_is_administrated_by'>
                                    </select>
                                </div>
                            </div>

                            <div class='row mb-2'>
                                <div class='col-5'>
                                    <?php echo $lang->get('oauth_self_register_groups'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('oauth_self_register_groups_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <input type='text' class='form-control form-control-sm setting-oauth' id='oauth_self_register_groups' value='<?php echo htmlspecialchars(html_entity_decode((string) ($SETTINGS['oauth_self_register_groups'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>'>
                                </div>
                            </div>

                            <div class='row mb-2'>
                                <div class='col-5'>
                                    <?php echo $lang->get('oauth_selfregistered_user_belongs_to_role'); ?>
                                    <small id='passwordHelpBlock' class='form-text text-muted'>
                                        <?php echo $lang->get('oauth_selfregistered_user_belongs_to_role_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-7'>
                                    <select class='form-control form-control-sm select2' id='oauth_selfregistered_user_belongs_to_role'>
                                    </select>
                                </div>
                            </div>

                            <div class='row mb-2'>
                                <div class='col-10'>
                                    <?php echo $lang->get('oauth2_link_existing_accounts'); ?>
                                    <small class='form-text text-muted'>
                                        <?php echo $lang->get('oauth2_link_existing_accounts_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-2'>
                                    <div class='toggle toggle-modern' id='oauth2_link_existing_accounts' data-toggle-on='<?php echo isset($SETTINGS['oauth2_link_existing_accounts']) === true && (int) $SETTINGS['oauth2_link_existing_accounts'] === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='oauth2_link_existing_accounts_input' value='<?php echo isset($SETTINGS['oauth2_link_existing_accounts']) && (int) $SETTINGS['oauth2_link_existing_accounts'] === 1 ? 1 : 0; ?>'>
                                </div>
                            </div>

                            <div class='row mb-2'>
                                <div class='col-10'>
                                    <?php echo $lang->get('oauth2_sync_roles'); ?>
                                    <small class='form-text text-muted'>
                                        <?php echo $lang->get('oauth2_sync_roles_tip'); ?>
                                    </small>
                                </div>
                                <div class='col-2'>
                                    <div class='toggle toggle-modern' id='oauth2_sync_roles' data-toggle-on='<?php echo (int) ($SETTINGS['oauth2_sync_roles'] ?? 0) === 1 ? 'true' : 'false'; ?>'></div><input type='hidden' id='oauth2_sync_roles_input' value='<?php echo (int) ($SETTINGS['oauth2_sync_roles'] ?? 0) === 1 ? 1 : 0; ?>'>
                                </div>
                            </div>

                            <?php
                            // The test reads the directory: Microsoft Entra ID only
                            $oauth2TestIsEntra = OAuth2Controller::isEntraEndpoint((string) ($SETTINGS['oauth2_client_endpoint'] ?? ''));
                            ?>
                            <hr>
                            <div class='row mb-2'>
                                <div class='col-12'>
                                    <i class='fas fa-vial mr-2'></i><?php echo $lang->get('oauth2_test_user'); ?>
                                    <small class='form-text text-muted oauth2-test-entra<?php echo $oauth2TestIsEntra === true ? '' : ' hidden'; ?>'>
                                        <?php echo $lang->get('oauth2_test_user_tip'); ?>
                                    </small>
                                    <small class='form-text text-muted oauth2-test-generic<?php echo $oauth2TestIsEntra === true ? ' hidden' : ''; ?>'>
                                        <?php echo $lang->get('oauth2_test_generic_provider'); ?>
                                    </small>
                                </div>
                            </div>

                            <div class='row mb-2 oauth2-test-entra<?php echo $oauth2TestIsEntra === true ? '' : ' hidden'; ?>'>
                                <div class='col-5'>
                                    <?php echo $lang->get('oauth2_test_user_login'); ?>
                                </div>
                                <div class='col-7'>
                                    <div class='input-group input-group-sm'>
                                        <input type='text' class='form-control form-control-sm no-save' id='oauth2-test-user-login' maxlength='256' autocomplete='off' placeholder='jdoe@contoso.com'>
                                        <div class='input-group-append'>
                                            <button type='button' class='btn btn-primary btn-sm' id='oauth2-test-user'>
                                                <i class='fas fa-user-check mr-1'></i><?php echo $lang->get('oauth2_test_user'); ?>
                                            </button>
                                        </div>
                                    </div>
                                    <button type='button' class='btn btn-default btn-sm mt-2' id='oauth2-check-groups'>
                                        <i class='fas fa-users mr-1'></i><?php echo $lang->get('oauth2_check_group_names'); ?>
                                    </button>
                                </div>
                            </div>

                            <div class='card mb-2 hidden' id='oauth2-test-results'>
                                <div class='card-header'>
                                    <?php echo $lang->get('output'); ?>
                                </div>
                                <div class='card-body' id='oauth2-test-results-body'></div>
                            </div>

                            </div>

                        </form>
                    </div>
                
            </div>
            <!-- /.col-md-6 -->
        </div>
        <!-- /.row -->
    </div><!-- /.container-fluid -->
</div>
<!-- /.content -->
