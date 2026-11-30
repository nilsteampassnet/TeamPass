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
 * @file      users.php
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
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('users') === false) {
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

// Non-personal folders for the leaver risk report filter (F3)
$leaverScopeFolders = [];
if ((int) ($SETTINGS['leaver_risk_enabled'] ?? 0) === 1) {
    $leaverScopeFolders = DB::query(
        'SELECT id, title, nlevel FROM ' . prefixTable('nested_tree') . '
        WHERE personal_folder = %i
        ORDER BY nleft ASC',
        0
    );
}

// PREPARE LIST OF OPTIONS
$optionsManagedBy = '';
$optionsRoles = '';
// If administrator then all roles are shown
// else only the Roles the users is associated to.
if ((int) $session->get('user-admin') === 1) {
    $optionsManagedBy .= '<option value="0">' . $lang->get('administrators_only') . '</option>';
}

// Roles the caller may assign to the new user. Shared definition, so this form, the user
// edit form and the write paths cannot drift apart.
$grantableRoleIds = callerGrantableRoleIds();

$rows = DB::query(
    'SELECT id, title, creator_id
    FROM ' . prefixTable('roles_title') . '
    ORDER BY title ASC'
);
foreach ($rows as $record) {
    if ((int) $session->get('user-admin') === 1 || in_array($record['id'], $session->get('user-roles_array')) === true) {
        $optionsManagedBy .= '<option value="' . strval($record['id']) . '">' . $lang->get('managers_of') . ' ' . addslashes(strval($record['title'])) . '</option>';
    }
    if (in_array((int) $record['id'], $grantableRoleIds, true) === true) {
        $optionsRoles .= '<option value="' . strval($record['id']) . '">' . addslashes(strval($record['title'])) . '</option>';
    }
}

$treeDesc = $tree->getDescendants();
$foldersList = '';

// Personal folders belong to their owner and are never granted or denied from here.
$personalFolderIds = getPersonalFolderIdsWithDescendants();

foreach ($treeDesc as $t) {
    if (
        in_array($t->id, $session->get('user-accessible_folders')) === true
        && in_array((int) $t->id, $personalFolderIds, true) === false
    ) {
        $ident = '';
        for ($y = 1; $y < $t->nlevel; ++$y) {
            $ident .= '&nbsp;&nbsp;';
        }
        $foldersList .= '<option value="' . $t->id . '">' . $ident . htmlspecialchars($t->title, ENT_COMPAT, 'UTF-8') . '</option>';
    }
}

// Should we show the new user form?
$showNewUser = $request->query->get('action') === 'new';

// Is there any deleted account?
/**
 * count_deleted_users
 *
 * Counts the number of users who are disabled (deleted) in the database.
 * Assumes the database connection is established and the table is {teampass_users}.
 *
 * @return int The count of disabled users.
 */
function count_deleted_users() : int
{
    // Table is teampass_users with the prefix {teampass_users} in MeekroDB context.
    // 'disabled = 1' indicates a deleted/disabled user account.
    return intval(DB::queryFirstField("SELECT COUNT(id) FROM " . prefixTable('users') . " WHERE deleted_at IS NOT NULL"));
}

/**
 * count_never_connected_active_users
 *
 * Counts active users (not disabled, not soft-deleted) who never connected.
 *
 * @return int
 */
function count_never_connected_active_users() : int
{
    return intval(DB::queryFirstField(
        "SELECT COUNT(u.id)
         FROM " . prefixTable('users') . " AS u
         LEFT JOIN (
             SELECT li.id_user, MAX(li.date) AS last_api_activity_ts
             FROM " . prefixTable('log_items') . " AS li
             INNER JOIN " . prefixTable('users') . " AS lu
                 ON lu.id = li.id_user
                 AND lu.deleted_at IS NULL
                 AND lu.disabled = 0
                 AND LOWER(lu.login) NOT IN ('api','otv','tp')
             WHERE li.action IN %ls
             AND li.raison LIKE %ss
             GROUP BY li.id_user
         ) AS api_activity ON api_activity.id_user = u.id
         WHERE u.deleted_at IS NULL
         AND u.disabled = 0
         AND LOWER(u.login) NOT IN ('api','otv','tp')
         AND (u.last_connexion IS NULL OR u.last_connexion = '' OR u.last_connexion = '0')
         AND api_activity.last_api_activity_ts IS NULL",
        teampassApiFunctionalActivityActions(),
        'tp_src=api'
    ));
}


$canAccessInactiveAndDeletedUsers = (int) $session->get('user-admin') === 1;
$canUseLdapSync = $canAccessInactiveAndDeletedUsers === true
    && isset($SETTINGS['ldap_mode']) === true
    && (int) $SETTINGS['ldap_mode'] === 1;
$canUseOauth2Sync = $canAccessInactiveAndDeletedUsers === true
    && isset($SETTINGS['oauth2_enabled']) === true
    && (int) $SETTINGS['oauth2_enabled'] === 1;

$deleted_users_count = $canAccessInactiveAndDeletedUsers === true ? count_deleted_users() : 0;

// Prepare the CSS class for blinking and the badge for the count.
$blink_class = '';
$count_badge_html = '';

if ($deleted_users_count > 0) {
    // Add the blinking class if there are deleted users
    $blink_class = 'blink_me';

    // Create the badge HTML with the count
    $count_badge_html = ' <span class="badge badge-danger ml-1">' . $deleted_users_count . '</span>';
}


$inactive_never_connected_count = $canAccessInactiveAndDeletedUsers === true ? count_never_connected_active_users() : 0;
$inactive_blink_class = $inactive_never_connected_count > 0 ? 'blink_me' : '';

// Warn admin if the selected email transport has no configured destination.
$emailNotConfigured = $canAccessInactiveAndDeletedUsers === true
    && !emailTransportIsConfigured($SETTINGS);
?>

<!-- Content Header (Page header) -->
<div class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-6">
                <h1 class="m-0 text-dark">
                    <i class="fa-solid fa-users mr-2"></i><?php echo $lang->get('users'); ?>
                </h1>
            </div><!-- /.col -->
        </div><!-- /.row -->
    </div><!-- /.container-fluid -->
</div>
<!-- /.content-header -->

<section class="content">
    <div class="row" id="header-menu">
        <div class="col-12">
            <div class="card">
                <div class="card-header align-middle">
                    <h3 class="card-title">
                        <button type="button" class="btn btn-primary btn-sm tp-action mr-2" data-action="new">
                            <i class="fa-solid fa-plus mr-2"></i><?php echo $lang->get('new'); ?>
                        </button>
                        <button type="button" class="btn btn-primary btn-sm tp-action mr-2" data-action="propagate">
                            <i class="fa-solid fa-share-alt mr-2"></i><?php echo $lang->get('propagate'); ?>
                        </button>
                        <button type="button" class="btn btn-primary btn-sm tp-action mr-2" data-action="refresh">
                            <i class="fa-solid fa-sync-alt mr-2"></i><?php echo $lang->get('refresh'); ?>
                        </button><?php
                        if ($canUseLdapSync === true) {
                            echo '<button type="button" class="btn btn-primary btn-sm tp-action mr-2" data-action="ldap-sync">
                                <i class="fa-solid fa-address-card mr-2"></i>' . $lang->get('ldap_synchronization') . '
                            </button>';
                        }
                        if ($canUseOauth2Sync === true) {
                            echo '<button type="button" class="btn btn-primary btn-sm tp-action mr-2" data-action="oauth2-sync">
                                <i class="fa-solid fa-plug mr-2"></i>' . $lang->get('oauth2_synchronization') . '
                            </button>';
                        }
                        if ($canAccessInactiveAndDeletedUsers === true) {
                            echo '<button type="button" class="btn btn-primary btn-sm tp-action mr-2 ' . $inactive_blink_class . '" data-action="inactive-users">
                                <i class="fa-solid fa-user-clock mr-2"></i>' . $lang->get('inactive_users') . '
                            </button>';

                            echo '<button type="button" class="btn btn-primary btn-sm tp-action mr-2 ' . $blink_class . '" data-action="deleted-users">
                                <i class="fa-solid fa-user-xmark mr-2"></i>' . $lang->get('deleted_users') . $count_badge_html . '
                            </button>';
                        }
                        ?>
                    </h3>
                    <?php if ($emailNotConfigured === true): ?>
                    <div class="card-tools">
                        <a href="index.php?page=emails" class="text-error infotip" title="<?php echo $lang->get('email_smtp_server_not_configured'); ?>">
                            <i class="fa-solid fa-envelope blink_me fa-lg"></i>
                        </a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- /.card-header -->
                <div class="card-body form user-content with-header-menu <?php echo $showNewUser ? 'hidden' : '';?>" id="users-list" data-content="refresh">
                    <table id="table-users" class="table table-striped nowrap table-responsive-sm">
                        <thead>
                            <tr>
                                <th scope="col"></th>
                                <th scope="col"><?php echo $lang->get('user_login'); ?></th>
                                <th scope="col"><?php echo $lang->get('name'); ?></th>
                                <th scope="col"><?php echo $lang->get('lastname'); ?></th>
                                <th scope="col"><?php echo $lang->get('managed_by'); ?></th>
                                <th scope="col"><?php echo $lang->get('functions'); ?></th>
                                <th scope="col"><i class="fa-solid fa-theater-masks fa-lg fa-fw infotip" title="<?php echo $lang->get('privileges'); ?>"></i></th>
                                <th scope="col"><i class="fa-solid fa-code-branch fa-lg fa-fw infotip" title="<?php echo $lang->get('can_create_root_folder'); ?>"></i></th>
                                <th scope="col"><i class="fa-solid fa-hand-holding-heart fa-lg fa-fw infotip" title="<?php echo $lang->get('enable_personal_folder'); ?>"></i></th>
                            </tr>
                        </thead>
                        <tbody>

                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>


    <!-- USER LDAP SYNCHRONIZATION -->
    <div class="row hidden extra-form user-content with-header-menu" id="row-ldap" data-content="ldap-sync">
        <div class="col-12">
            <div class="card card-primary">
                <div class="card-header">
                    <h3 class="card-title"><?php echo $lang->get('ldap_synchronization'); ?></h3>
                </div>

                <!-- /.card-header -->
                <!-- table start -->
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center mb-3" id="ldap-users-toolbar">
                        <div class="input-group input-group-sm mr-2 mb-2" id="ldap-users-search-wrapper">
                            <div class="input-group-prepend">
                                <div class="input-group-text">
                                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                </div>
                            </div>
                            <input type="text" role="searchbox" class="form-control" placeholder="<?php echo $lang->get('find'); ?>" aria-label="<?php echo $lang->get('find'); ?>" id="ldap-users-search">
                            <div class="input-group-append">
                                <button type="button" class="btn btn-default" title="<?php echo $lang->get('reset'); ?>" aria-label="<?php echo $lang->get('reset'); ?>" id="ldap-users-search-clear" disabled>
                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm tp-action mr-2 mb-2" data-action="ldap-existing-users">
                            <i class="fa-solid fa-sync-alt mr-2"></i><?php echo $lang->get('list_users'); ?>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm tp-action mr-2 mb-2" data-action="ldap-add-role">
                            <i class="fa-solid fa-graduation-cap mr-2"></i><?php echo $lang->get('add_role_tip'); ?>
                        </button>
                    </div>
                    <div class="row">
                        <div class="col-12">
                            <div class="card hidden mt-4 mb-5 card-info" id="ldap-new-role">
                                <div class="card-header">
                                    <i class="fa-solid fa-graduation-cap mr-2"></i><?php echo $lang->get('add_role_tip'); ?>
                                </div>
                                <div class="card-body">
                                    <div class="callout callout-info">
                                        <i class="fa-solid fa-info-circle text-info mr-2"></i><?php echo $lang->get('adding_ldap_role_to_teampass'); ?>
                                    </div>
                                    <div class="form-group row">
                                        <label for="ldap-new-role-selection"><?php echo $lang->get('select_role_to_create'); ?></label>
                                        <select class="form-control form-item-control" style="width:100%;" id="ldap-new-role-selection"></select>
                                    </div>
                                    <div class="form-group row">
                                        <label for="ldap-new-role-complexity"><?php echo $lang->get('complexity'); ?></label>
                                        <select id="ldap-new-role-complexity" class="form-control form-item-control" style="width:100%;">
                                            <?php
                                            foreach (TP_PW_COMPLEXITY as $entry) {
                                                echo '
                                            <option value="' . $entry[0] . '">' . addslashes($entry[1]) . '</option>';
                                            }
                                            ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="card-footer">
                                    <button type="button" class="btn btn-default float-left tp-action btn-info" data-action="add-new-role"><?php echo $lang->get('submit'); ?></button>
                                    <button type="button" class="btn btn-default float-right tp-action" data-action="close-ldap-new-role"><?php echo $lang->get('close'); ?></button>
                                </div>
                            </div>
                            <div class="card-body table-responsive p-0" id="ldap-users-table">
                                <table class="table table-hover table-responsive">
                                    <thead>
                                        <tr>
                                            <th style="width: 25%;"><i class="fa-solid fa-id-badge mr-1"></i><?php echo $lang->get('login'); ?></th>
                                            <th style="width: 60px; text-align:center;"><i class="fa-solid fa-info infotip pointer" title="<?php echo $lang->get('more_information'); ?>"></i></th>
                                            <th style="width: 60px;"><i class="fa-solid fa-sync-alt infotip pointer" title="<?php echo $lang->get('synchronized'); ?>"></i></th>
                                            <th><i class="fa-solid fa-graduation-cap mr-1"></i><?php echo $lang->get('roles'); ?></th>
                                            <th style="width: 15%;"><i class="fa-solid fa-wrench mr-1"></i><?php echo $lang->get('action'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody id="row-ldap-body">
                                    </tbody>
                                </table>
                                <div class="mt-2 px-3 hidden" id="ldap-users-search-no-results" role="status">
                                    <i class="fa-solid fa-info mr-2 text-warning" aria-hidden="true"></i><?php echo $lang->get('no_item_to_display'); ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card-footer">
                        <button type="button" class="btn btn-default float-right tp-action" data-action="close"><?php echo $lang->get('close'); ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <!-- USER OAUTH2 SYNCHRONIZATION -->
    <div class="row hidden extra-form user-content with-header-menu" id="row-oauth2" data-content="oauth2-sync">
        <div class="col-12">
            <div class="card card-primary">
                <div class="card-header">
                    <h3 class="card-title"><?php echo $lang->get('oauth2_synchronization'); ?></h3>
                </div>

                <!-- /.card-header -->
                <!-- table start -->
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center mb-3" id="oauth2-users-toolbar">
                        <div class="input-group input-group-sm mr-2 mb-2" id="oauth2-users-search-wrapper">
                            <div class="input-group-prepend">
                                <div class="input-group-text">
                                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                </div>
                            </div>
                            <input type="text" role="searchbox" class="form-control" placeholder="<?php echo htmlspecialchars($lang->get('find'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($lang->get('find'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" id="oauth2-users-search">
                            <div class="input-group-append">
                                <button type="button" class="btn btn-default" title="<?php echo htmlspecialchars($lang->get('reset'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($lang->get('reset'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" id="oauth2-users-search-clear" disabled>
                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm tp-action mr-2 mb-2" data-action="oauth2-existing-users">
                            <i class="fa-solid fa-sync-alt mr-2"></i><?php echo $lang->get('list_users'); ?>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm tp-action mr-2 mb-2" data-action="oauth2-add-role">
                            <i class="fa-solid fa-graduation-cap mr-2"></i><?php echo $lang->get('add_role_tip'); ?>
                        </button>
                    </div>
                    <?php if ($canUseOauth2Sync && OAuth2Controller::isEntraEndpoint((string) ($SETTINGS['oauth2_client_endpoint'] ?? ''))) { ?>
                        <div id="oauth2-users-filters">
                            <div class="d-flex flex-wrap pb-1">
                                <div class="custom-control custom-switch mr-3 mb-2">
                                    <input type="checkbox" class="custom-control-input" id="oauth2-users-hide-disabled" role="switch" autocomplete="off" aria-controls="oauth2-users-table" checked>
                                    <label class="custom-control-label" for="oauth2-users-hide-disabled"><?php echo htmlspecialchars($lang->get('oauth2_sync_hide_disabled'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></label>
                                </div>
                                <div class="custom-control custom-switch mr-3 mb-2">
                                    <input type="checkbox" class="custom-control-input" id="oauth2-users-hide-guests" role="switch" autocomplete="off" aria-controls="oauth2-users-table" checked>
                                    <label class="custom-control-label" for="oauth2-users-hide-guests"><?php echo htmlspecialchars($lang->get('oauth2_sync_hide_guests'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></label>
                                </div>
                                <div class="custom-control custom-switch mr-3 mb-2">
                                    <input type="checkbox" class="custom-control-input" id="oauth2-users-allowed-groups" role="switch" autocomplete="off" aria-controls="oauth2-users-table">
                                    <label class="custom-control-label" for="oauth2-users-allowed-groups"><?php echo htmlspecialchars($lang->get('oauth2_sync_allowed_groups_only'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></label>
                                </div>
                            </div>
                        </div>
                    <?php } ?>
                    <p class="small mb-2 hidden" id="oauth2-users-group-status" role="status"></p>
                    <div class="row">
                        <div class="col-12">
                            <div class="card hidden mt-4 mb-5 card-info" id="oauth2-new-role">
                                <div class="card-header">
                                    <i class="fa-solid fa-graduation-cap mr-2"></i><?php echo $lang->get('add_role_tip'); ?>
                                </div>
                                <div class="card-body">
                                    <div class="callout callout-info">
                                        <i class="fa-solid fa-info-circle text-info mr-2"></i><?php echo $lang->get('adding_ldap_role_to_teampass'); ?>
                                    </div>
                                    <div class="form-group row">
                                        <label for="oauth2-new-role-selection"><?php echo $lang->get('select_role_to_create'); ?></label>
                                        <select class="form-control form-item-control" style="width:100%;" id="oauth2-new-role-selection"></select>
                                    </div>
                                    <div class="form-group row">
                                        <label for="oauth2-new-role-complexity"><?php echo $lang->get('complexity'); ?></label>
                                        <select id="oauth2-new-role-complexity" class="form-control form-item-control" style="width:100%;">
                                            <?php
                                            foreach (TP_PW_COMPLEXITY as $entry) {
                                                echo '
                                            <option value="' . $entry[0] . '">' . addslashes($entry[1]) . '</option>';
                                            }
                                            ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="card-footer">
                                    <button type="button" class="btn btn-default float-left tp-action btn-info" data-action="add-new-role-oauth2"><?php echo $lang->get('submit'); ?></button>
                                    <button type="button" class="btn btn-default float-right tp-action" data-action="close-new-role-oauth2"><?php echo $lang->get('close'); ?></button>
                                </div>
                            </div>
                            <div class="card-body table-responsive p-0" id="oauth2-users-table">
                                <table class="table table-hover table-responsive">
                                    <thead>
                                        <tr>
                                            <th style="width: 25%;"><i class="fa-solid fa-id-badge mr-1"></i><?php echo $lang->get('login'); ?></th>
                                            <th style="width: 60px; text-align:center;"><i class="fa-solid fa-info infotip pointer" title="<?php echo $lang->get('more_information'); ?>"></i></th>
                                            <th style="width: 60px;"><i class="fa-solid fa-sync-alt infotip pointer" title="<?php echo $lang->get('synchronized'); ?>"></i></th>
                                            <th><i class="fa-solid fa-graduation-cap mr-1"></i><?php echo $lang->get('roles'); ?></th>
                                            <th style="width: 15%;"><i class="fa-solid fa-wrench mr-1"></i><?php echo $lang->get('action'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody id="row-oauth2-body">
                                    </tbody>
                                </table>
                                <div class="mt-2 px-3 hidden" id="oauth2-users-search-no-results" role="status">
                                    <i class="fa-solid fa-info mr-2 text-warning" aria-hidden="true"></i><?php echo htmlspecialchars($lang->get('no_item_to_display'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card-footer">
                        <button type="button" class="btn btn-default float-right tp-action" data-action="close"><?php echo $lang->get('close'); ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- USER FORM -->
    <div class="row <?php echo $showNewUser ? '' : 'hidden';?> extra-form user-content" id="row-form" data-content="new" data-content-alternative="edit">
        <div class="col-12">
            <div class="card card-primary">
                <div class="card-header">
                    <h3 class="card-title"><?php echo $lang->get('user_definition'); ?></h3>
                </div>

                <!-- /.card-header -->
                <!-- form start -->
                <form role="form" id="form-user">
                    <div class="card-body">
                        <div class="row align-items-start">
                            <div class="col-auto text-center hidden pr-2" id="form-user-avatar-wrapper" style="width:88px;flex:0 0 88px;max-width:88px;">
                                <img src="./assets/images/photo.jpg" alt="" class="img-circle elevation-1 mb-2" id="form-user-avatar-img" style="width:64px;height:64px;object-fit:cover;">
                            </div>
                            <div class="col-12 col-md">
                                <div class="form-group">
                                    <label for="form-name"><?php echo $lang->get('name'); ?></label>
                                    <input type="text" class="form-control clear-me required track-change purify" id="form-name" data-field="name" tabindex="1">
                                </div>
                                <div class="form-group">
                                    <label for="form-login"><?php echo $lang->get('login'); ?></label>
                                    <input type="text" class="form-control clear-me required build-login track-change purify" id="form-login" data-field="login"  tabindex="3">
                                    <input type="hidden" id="form-login-conform" value="0">
                                </div>
                            </div>
                            
                            <div class="col-12 col-md">
                                <div class="form-group">
                                    <label for="form-lastname"><?php echo $lang->get('lastname'); ?></label>
                                    <input type="text" class="form-control clear-me required track-change purify" id="form-lastname" data-field="lastname" tabindex="2">
                                </div>
                                <div class="form-group">
                                    <label for="form-login"><?php echo $lang->get('email'); ?></label>
                                    <input type="email" class="form-control clear-me required track-change validate-email purify" id="form-email" data-field="email" tabindex="4">
                                </div>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="form-login" class="mr-2"><?php echo $lang->get('privileges'); ?></label>
                            <input type="radio" class="form-check-input form-control flat-blue only-admin track-change" name="privilege" id="privilege-admin">
                            <label class="form-check-label mr-2 pointer" for="privilege-admin"><?php echo $lang->get('administrator'); ?></label>
                            <input type="radio" class="form-check-input form-control flat-blue only-admin track-change" name="privilege" id="privilege-hr">
                            <label class="form-check-label mr-2 pointer" for="privilege-hr"><?php echo $lang->get('super_manager'); ?></label>
                            <input type="radio" class="form-check-input form-control flat-blue only-admin track-change" name="privilege" id="privilege-manager">
                            <label class="form-check-label mr-2 pointer" for="privilege-manager"><?php echo $lang->get('manager'); ?></label>
                            <input type="radio" class="form-check-input form-control flat-blue track-change" name="privilege" id="privilege-user">
                            <label class="form-check-label mr-2 pointer" for="privilege-user"><?php echo $lang->get('user'); ?></label>
                            <input type="radio" class="form-check-input form-control flat-blue track-change" name="privilege" id="privilege-ro">
                            <label class="form-check-label mr-2 pointer" for="privilege-ro"><?php echo $lang->get('read_only'); ?></label>
                        </div>
                        <div class="form-group not-for-admin">
                            <label for="form-roles"><?php echo $lang->get('roles'); ?></label>
                            <select id="form-roles" class="form-control form-item-control select2 no-root required track-change" style="width:100%;" multiple="multiple">
                                <?php echo $optionsRoles; ?>
                            </select>
                        </div>
                        <div class="form-group not-for-admin">
                            <label for="form-managedby"><?php echo $lang->get('managed_by'); ?></label>
                            <select id="form-managedby" class="form-control form-item-control select2 no-root required track-change" style="width:100%;">
                                <?php echo $optionsManagedBy; ?>
                            </select>
                        </div>
                        <div class="form-group not-for-admin">
                            <label for="form-auth"><?php echo $lang->get('authorized_groups'); ?></label>
                            <select id="form-auth" class="form-control form-item-control select2 no-root track-change" style="width:100%;" multiple="multiple">
                                <?php echo $foldersList; ?>
                            </select>
                        </div>
                        <div class="form-group not-for-admin">
                            <label for="form-forbid"><?php echo $lang->get('forbidden_groups'); ?></label>
                            <select id="form-forbid" class="form-control form-item-control select2 no-root track-change" style="width:100%;" multiple="multiple">
                                <?php echo $foldersList; ?>
                            </select>
                        </div>
                        <div class="form-group not-for-admin">
                            <label for="form-forbid"><?php echo $lang->get('special'); ?></label>
                        </div>
                        <?php if ((int) $session->get('user-admin') === 1) : ?>
                        <div class="form-group not-for-admin">
                            <input type="checkbox" class="form-check-input form-control flat-blue track-change" id="form-create-root-folder">
                            <label class="form-check-label mr-2" for="form-create-root-folder"><?php echo $lang->get('can_create_root_folder'); ?></label>
                        </div>
                        <?php endif; ?>
                        <div class="form-group not-for-admin">
                            <input type="checkbox" class="form-check-input form-control flat-blue track-change" id="form-create-personal-folder">
                            <label class="form-check-label mr-2" for="form-create-personal-folder"><?php echo $lang->get('enable_personal_folder_for_this_user'); ?></label>
                        </div>
                        <div class="form-group not-for-admin" id="group-create-special-folder">
                            <input type="checkbox" class="form-check-input form-control flat-blue track-change" id="form-create-special-folder">
                            <label class="form-check-label mr-2" for="form-create-special-folder"><?php echo $lang->get('auto_create_folder_role'); ?></label>
                            <input type="text" class="form-control clear-me mt-1 purify" id="form-special-folder" data-field="" disabled="true" placeholder="<?php echo $lang->get('label'); ?>">
                        </div>
                        <div class="form-group not-for-admin" id="form-create-mfa-enabled-div">
                            <input type="checkbox" class="form-check-input form-control flat-blue track-change" id="form-create-mfa-enabled">
                            <label class="form-check-label mr-2" for="form-create-mfa-enabled"><?php echo $lang->get('mfa_enabled'); ?></label>
                        </div>
                    </div>
                    <!-- /.card-body -->
                </form>

                <div class="card-footer">
                    <button type="button" class="btn btn-primary tp-action" data-action="submit"><?php echo $lang->get('submit'); ?></button>
                    <button type="button" class="btn btn-default float-right tp-action" data-action="cancel"><?php echo $lang->get('cancel'); ?></button>
                </div>
            </div>
        </div>
    </div>

    <!-- USER LOGS -->
    <style>
        #user-logs-heading, #table-logs td {
            overflow-wrap: anywhere;
        }
        #user-logs-header::after {
            display: none;
        }
        #table-logs {
            table-layout: fixed;
        }
        #table-logs .user-logs-date {
            width: 10.5rem;
        }
        #table-logs .user-logs-activity {
            width: 24%;
        }
        #table-logs .user-logs-channel {
            width: 7rem;
        }
        #user-logs-results .pagination {
            flex-wrap: wrap;
        }
        #table-logs_length select {
            display: inline-block;
            width: auto;
        }
        @media (max-width: 575.98px) {
            #table-logs .user-logs-date {
                width: 26%;
            }
            #table-logs .user-logs-activity {
                width: 32%;
            }
            #table-logs .user-logs-channel {
                display: none;
            }
            #table-logs th, #table-logs td {
                padding: .45rem .3rem;
            }
        }
    </style>
    <div class="row hidden extra-form user-content" id="row-logs" data-content="logs">
        <div class="col-12">
            <div class="card card-outline card-primary">
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between py-2" id="user-logs-header">
                    <h3 class="card-title mr-3 my-2" id="user-logs-heading" tabindex="-1">
                        <?php echo $lang->get('logs_for_user'); ?>
                        <strong id="user-logs-account" class="font-weight-bold"></strong>
                    </h3>
                    <button type="button" class="btn btn-default btn-sm tp-action my-1" data-action="cancel">
                        <i class="fas fa-arrow-left mr-1" aria-hidden="true"></i><?php echo $lang->get('user_logs_back'); ?>
                    </button>
                </div>

                <div class="card-body" id="user-logs">
                    <form id="user-logs-filters" role="search" aria-labelledby="user-logs-heading">
                        <div class="form-row align-items-end">
                            <div class="form-group col-12 col-lg">
                                <label for="user-logs-search"><?php echo $lang->get('find'); ?></label>
                                <input type="search" id="user-logs-search" class="form-control form-control-sm" maxlength="100"
                                    placeholder="<?php echo htmlspecialchars($lang->get('user_logs_search_hint'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                            </div>
                            <div class="form-group col-6 col-lg">
                                <label for="user-logs-period"><?php echo $lang->get('ops_period'); ?></label>
                                <select id="user-logs-period" class="form-control form-control-sm" aria-controls="user-logs-custom-range">
                                    <option value="30" selected><?php echo $lang->get('user_logs_last_30_days'); ?></option>
                                    <option value="7"><?php echo $lang->get('user_logs_last_7_days'); ?></option>
                                    <option value="custom"><?php echo $lang->get('user_logs_custom_period'); ?></option>
                                    <option value="all"><?php echo $lang->get('user_logs_all_history'); ?></option>
                                </select>
                            </div>
                            <div class="form-group col-6 col-lg">
                                <label for="user-logs-activity"><?php echo $lang->get('activity'); ?></label>
                                <select id="user-logs-activity" class="form-control form-control-sm">
                                    <option value=""><?php echo $lang->get('user_logs_all_activities'); ?></option>
                                    <option value="connections"><?php echo $lang->get('user_logs_connections'); ?></option>
                                    <option value="views"><?php echo $lang->get('user_logs_views'); ?></option>
                                    <option value="changes"><?php echo $lang->get('user_logs_changes'); ?></option>
                                    <option value="passwords"><?php echo $lang->get('user_logs_passwords'); ?></option>
                                    <option value="admin"><?php echo $lang->get('logs_type_admin'); ?></option>
                                </select>
                            </div>
                            <div class="form-group col-6 col-lg-auto">
                                <label for="user-logs-channel"><?php echo $lang->get('logs_facet_channel'); ?></label>
                                <select id="user-logs-channel" class="form-control form-control-sm">
                                    <option value=""><?php echo $lang->get('user_logs_all_channels'); ?></option>
                                    <option value="web"><?php echo $lang->get('logs_channel_web'); ?></option>
                                    <option value="api">API</option>
                                </select>
                            </div>
                            <div class="form-group col-6 col-lg-auto">
                                <button type="button" id="user-logs-reset" class="btn btn-default btn-sm">
                                    <i class="fas fa-undo-alt mr-1" aria-hidden="true"></i><?php echo $lang->get('reset'); ?>
                                </button>
                            </div>
                        </div>
                        <div class="form-row align-items-end" id="user-logs-custom-range" hidden>
                            <div class="form-group col-6 col-sm-auto">
                                <label for="user-logs-from"><?php echo $lang->get('from'); ?></label>
                                <input type="date" id="user-logs-from" class="form-control form-control-sm">
                            </div>
                            <div class="form-group col-6 col-sm-auto">
                                <label for="user-logs-to"><?php echo $lang->get('user_logs_to'); ?></label>
                                <input type="date" id="user-logs-to" class="form-control form-control-sm">
                            </div>
                            <p id="user-logs-range-hint" class="col-12 col-sm-auto small text-muted mb-3" role="status" hidden>
                                <?php echo $lang->get('user_logs_range_hint'); ?>
                            </p>
                        </div>
                    </form>
                    <p id="user-logs-error" class="alert alert-warning" role="alert" hidden><?php echo $lang->get('user_logs_load_error'); ?></p>
                    <div id="user-logs-results">
                        <table id="table-logs" class="table table-striped w-100" aria-labelledby="user-logs-heading">
                            <thead>
                                <tr>
                                    <th scope="col" class="user-logs-date"><?php echo $lang->get('date'); ?></th>
                                    <th scope="col" class="user-logs-activity"><?php echo $lang->get('activity'); ?></th>
                                    <th scope="col"><?php echo $lang->get('logs_col_target'); ?></th>
                                    <th scope="col" class="user-logs-channel"><?php echo $lang->get('logs_facet_channel'); ?></th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- USER VISIBLE FOLDERS — modal -->
    <div class="modal fade" id="modal-folders-rights" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
            <div class="modal-content">

                <div class="modal-header">
                    <h5 class="modal-title">
                        <?php echo $lang->get('access_rights_for_user'); ?> &mdash; <b><span id="row-folders-title"></span></b>
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                <div class="modal-body p-0">
                    <!-- Loading progress bar -->
                    <div id="row-folders-progress" class="progress" style="height:4px;display:none;border-radius:0;margin:0">
                        <div id="row-folders-progress-bar" class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                             role="progressbar" style="width:0%"></div>
                    </div>

                    <!-- Permission type filter bar (shown after data loads) -->
                    <div id="row-folders-filter-bar" class="border-bottom px-3 py-2" style="display:none">
                        <small class="text-muted mr-2"><?php echo $lang->get('filter'); ?> :</small>
                        <div class="btn-group btn-group-sm" role="group">
                            <button type="button" class="btn btn-outline-secondary folder-type-filter" data-type="W">
                                W &mdash; <?php echo $lang->get('write'); ?>
                            </button>
                            <button type="button" class="btn btn-outline-secondary folder-type-filter" data-type="ND">
                                ND &mdash; <?php echo $lang->get('no_delete'); ?>
                            </button>
                            <button type="button" class="btn btn-outline-secondary folder-type-filter" data-type="NE">
                                NE &mdash; <?php echo $lang->get('no_edit'); ?>
                            </button>
                            <button type="button" class="btn btn-outline-secondary folder-type-filter" data-type="NDNE">
                                NDNE
                            </button>
                            <button type="button" class="btn btn-outline-secondary folder-type-filter" data-type="R">
                                R &mdash; <?php echo $lang->get('read'); ?>
                            </button>
                        </div>
                    </div>

                    <!-- Results table -->
                    <div id="row-folders-results" class="p-3"></div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal"><?php echo $lang->get('cancel'); ?></button>
                </div>

            </div>
        </div>
    </div>

    <!-- SIGN-IN PASSKEYS of a user — modal -->
    <div class="modal fade" id="modal-webauthn-login" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fa-solid fa-fingerprint mr-2"></i><?php echo $lang->get('webauthn_login_passkeys'); ?> &mdash; <b><span id="webauthn-login-admin-title"></span></b>
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small"><?php echo $lang->get('webauthn_login_admin_intro'); ?></p>
                    <div id="webauthn-login-admin-list"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- LEAVER RISK REPORT (F3) — modal -->
    <div class="modal fade" id="modal-leaver-risk" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
            <div class="modal-content">

                <div class="modal-header">
                    <h5 class="modal-title">
                        <?php echo $lang->get('leaver_risk_report_for'); ?> &mdash; <b><span id="leaver-risk-title"></span></b>
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                <div class="modal-body">
                    <div class="alert alert-info py-2">
                        <i class="fa-solid fa-circle-info mr-2"></i><?php echo $lang->get('leaver_risk_intro'); ?>
                    </div>
                    <div class="row mb-3">
                        <div class="col-8">
                            <label for="leaver-risk-folders" class="mb-1"><?php echo $lang->get('leaver_risk_folder_filter'); ?></label>
                            <select id="leaver-risk-folders" class="form-control" multiple size="6">
<?php foreach ($leaverScopeFolders as $leaverScopeFolder) : ?>
                                <option value="<?php echo (int) $leaverScopeFolder['id']; ?>"><?php echo str_repeat('&nbsp;&nbsp;', max(0, (int) $leaverScopeFolder['nlevel'] - 1)) . htmlspecialchars((string) $leaverScopeFolder['title']); ?></option>
<?php endforeach; ?>
                            </select>
                            <small class="form-text text-muted"><?php echo $lang->get('leaver_risk_folder_filter_tip'); ?></small>
                        </div>
                        <div class="col-4 d-flex flex-column justify-content-end">
                            <div class="form-check mb-2">
                                <input type="checkbox" class="form-check-input" id="leaver-risk-include-children">
                                <label class="form-check-label" for="leaver-risk-include-children"><?php echo $lang->get('leaver_risk_include_children'); ?></label>
                            </div>
                            <button type="button" class="btn btn-primary btn-sm" id="leaver-risk-apply-filter">
                                <i class="fa-solid fa-filter mr-2"></i><?php echo $lang->get('apply'); ?>
                            </button>
                        </div>
                    </div>
                    <div id="leaver-risk-results"></div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-warning" id="leaver-risk-flag-all">
                        <i class="fa-solid fa-rotate mr-2"></i><?php echo $lang->get('leaver_risk_flag_all'); ?>
                    </button>
                    <button type="button" class="btn btn-default" data-dismiss="modal"><?php echo $lang->get('cancel'); ?></button>
                </div>

            </div>
        </div>
    </div>

    <!-- PROPAGATE USER RIGHTS -->
    <div class="row hidden extra-form user-content with-header-menu" id="row-propagate" data-content="propagate">
        <div class="col-12">
            <div class="card card-primary">
                <div class="card-header">
                    <h3 class="card-title"><?php echo $lang->get('propagate_user_rights'); ?></h3>
                </div>

                <!-- /.card-header -->
                <div class="card-body">
                    <div class="row">
                        <div class="callout callout-info col-12">
                            <i class="fa-solid fa-info fa-lg mr-2"></i><?php echo $lang->get('share_rights_info'); ?>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="propagate-from"><?php echo $lang->get('share_rights_source'); ?></label>
                        <select id="propagate-from" class="form-control form-item-control select2" style="width:100%;">
                            <?php echo $optionsRoles; ?>
                        </select>
                    </div>

                    <div class="form-group ml-5">
                        <label><i class="far fa-hand-point-right fa-xs mr-2"></i><?php echo $lang->get('functions'); ?></label>
                        <span id="propagate-user-roles"></span>
                    </div>

                    <div class="form-group ml-5">
                        <label><i class="far fa-hand-point-right fa-xs mr-2"></i><?php echo $lang->get('managed_by'); ?></label>
                        <span id="propagate-user-managedby"></span>
                    </div>

                    <div class="form-group ml-5">
                        <label><i class="far fa-hand-point-right fa-xs mr-2"></i><?php echo $lang->get('authorized_groups'); ?></label>
                        <span id="propagate-user-allowed"></span>
                    </div>

                    <div class="form-group ml-5">
                        <label><i class="far fa-hand-point-right fa-xs mr-2"></i><?php echo $lang->get('forbidden_groups'); ?></label>
                        <span id="propagate-user-fordidden"></span>
                    </div>

                    <div class="form-group">
                        <label for="propagate-to"><?php echo $lang->get('share_rights_destination'); ?></label>
                        <select id="propagate-to" class="form-control form-item-control select2" style="width:100%;" multiple="multiple">
                            <?php echo $optionsRoles; ?>
                        </select>
                    </div>

                </div>


                <div class="card-footer">
                    <button type="button" class="btn btn-primary tp-action" data-action="do-propagate"><?php echo $lang->get('perform'); ?></button>
                    <button type="button" class="btn btn-default float-right tp-action" data-action="cancel"><?php echo $lang->get('cancel'); ?></button>
                </div>

            </div>
        </div>
    </div>


    

    <?php if ($canAccessInactiveAndDeletedUsers === true) { ?>
    <div class="row hidden extra-form user-content with-header-menu" id="inactive-users-section" data-content="inactive-users">
        <div class="card-header">
            <h5><?php echo $lang->get('inactive_users'); ?></h5>
        </div>

        <div class="card-body">
            <div id="inactive-users-mgmt-banner" class="alert d-none mb-3" role="alert"></div>
            <div class="row mb-3">
                <div class="col-md-4">
                    <label for="inactive-users-filter"><?php echo $lang->get('inactive_users_threshold'); ?></label>
                    <select id="inactive-users-filter" class="form-control">
                        <option value="never"><?php echo $lang->get('inactive_users_never_connected'); ?></option>
                        <option value="90"><?php echo $lang->get('inactive_users_over_90d'); ?></option>
                        <option value="180"><?php echo $lang->get('inactive_users_over_180d'); ?></option>
                        <option value="365"><?php echo $lang->get('inactive_users_over_365d'); ?></option>
                    </select>
                </div>

                <div class="col-md-8 text-right align-self-end">
                    <button type="button" class="btn btn-secondary btn-sm mr-2" id="btn-inactive-users-disable-selected">
                        <i class="fa-solid fa-lock"></i> <?php echo $lang->get('inactive_users_disable_selected'); ?>
                    </button>
                    <button type="button" class="btn btn-danger btn-sm" id="btn-inactive-users-delete-selected">
                        <i class="fas fa-trash"></i> <?php echo $lang->get('inactive_users_delete_selected'); ?>
                    </button>
                </div>
            </div>

            <div id="inactive-users-list">
                <table class="table table-striped table-sm" id="table-inactive-users">
                    <thead>
                        <tr>
                            <th class="text-center align-middle px-1" style="width: 32px;"><input type="checkbox" id="inactive-users-check-all"></th>
                            <th class="align-middle text-left"><?php echo $lang->get('login'); ?></th>
                            <th class="align-middle text-left"><?php echo $lang->get('email'); ?></th>
                            <th class="align-middle"><?php echo $lang->get('inactive_users_last_activity'); ?></th>
                            <th class="align-middle"><?php echo $lang->get('inactive_users_days_inactive'); ?></th>
                            <th class="align-middle"><?php echo $lang->get('actions'); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>

            <div class="card-footer">
                <button type="button" class="btn btn-default float-right btn-close-inactive-users"><?php echo $lang->get('cancel'); ?></button>
            </div>
        </div>
    </div>

<div class="row hidden extra-form user-content with-header-menu" id="deleted-users-section" data-content="deleted-users">
        <div class="card-header">
            <h5><?php echo $lang->get('deleted_users'); ?></h5>
        </div>
        <div class="card-body">
            <div class="row mb-3">
                <div class="col-md-4">
                    <button type="button"
                            class="btn btn-warning"
                            id="btn-purge-old-users"
                            data-retention="90">
                        <i class="fas fa-broom"></i> <?php echo $lang->get('purge_users_90days'); ?>
                    </button>
                </div>

                <div class="col-md-8 text-right align-self-end">
                    <button type="button" class="btn btn-danger btn-sm" id="btn-purge-selected-users">
                        <i class="fas fa-trash"></i> <?php echo $lang->get('purge_selected'); ?>
                    </button>
                </div>
            </div>

            
            <div id="deleted-users-list">
                <table class="table table-striped" id="table-deleted-users">
                    <thead>
                        <tr>
                            <th class="text-center align-middle px-1" style="width: 32px;">
                                <input type="checkbox" id="deleted-users-check-all">
                            </th>
                            <th class="align-middle text-left"><?php echo $lang->get('login'); ?></th>
                            <th class="align-middle text-left"><?php echo $lang->get('email'); ?></th>
                            <th><?php echo $lang->get('deleted_date'); ?></th>
                            <th><?php echo $lang->get('days_since'); ?></th>
                            <th class="align-middle"><?php echo $lang->get('actions'); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>

            <div class="card-footer">
                <button type="button" class="btn btn-default float-right btn-close-deleted-users"><?php echo $lang->get('cancel'); ?></button>
            </div>
        </div>
    </div>

    <?php } ?>

    <!-- Shared confirmation modal for user actions (inactive / deleted) -->
    <div class="modal fade" id="users-action-modal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title" id="users-action-modal-title">
                        <i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>
                    </h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body" id="users-action-modal-body"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal"><?php echo $lang->get('cancel'); ?></button>
                    <button type="button" class="btn" id="users-action-modal-confirm"><?php echo $lang->get('confirm'); ?></button>
                </div>
            </div>
        </div>
    </div>

</section>
