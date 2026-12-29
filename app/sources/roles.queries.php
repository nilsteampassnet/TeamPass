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
 * @file      roles.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\LdapExtra\LdapExtra;
use TeampassClasses\LdapExtra\OpenLdapExtra;
use TeampassClasses\LdapExtra\ActiveDirectoryExtra;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/role_matrix_logic.php';

// init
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
    $checkUserAccess->userAccessPage('roles') === false ||
    $checkUserAccess->checkSession() === false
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

// Prepare post variables
$post_key = filter_input(INPUT_POST, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
// Read raw, like an encrypted payload: each field is sanitized after decoding.
// FILTER_SANITIZE_FULL_SPECIAL_CHARS acts as htmlentities() and stored "é" as "&eacute;".
$post_data = filter_input(INPUT_POST, 'data', FILTER_UNSAFE_RAW);

if (null !== $post_type) {
    switch ($post_type) {
        /*
         * BUILD liste of folders
         */
        case 'build_matrix':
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
            } elseif ((int) $session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Prepare variables
            $post_role_id = (int) $request->request->get('role_id', 0);
            if (!in_array($post_role_id, callerGrantableRoleIds(), true)) {
                echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
                break;
            }

            // Personal folders are never granted to a role: exclude them from the matrix.
            // user-personal_visible_folders stays empty for non-admin users, whose own personal
            // folders ARE in accessible_folders, so the exclusion list has to be resolved here.
            $personalFolderIds = getPersonalFolderIdsWithDescendants();

            // Nor the folders the caller can only read: through one of their own roles,
            // they would give themselves more rights on them.

            // Read permissions once; paths come from the same in-memory tree snapshot.
            $permissions = DB::query(
                'SELECT folder_id, type FROM ' . prefixTable('roles_values') . ' WHERE role_id = %i',
                $post_role_id
            );
            $arrData = roleMatrixBuild(
                $tree->getDescendants(),
                (array) $session->get('user-accessible_folders'),
                array_merge(
                    $personalFolderIds,
                    (array) $session->get('user-no_access_folders'),
                    (array) $session->get('user-read_only_folders')
                ),
                $permissions
            );

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                    'matrix' => $arrData,
                ),
                'encode'
            );

            break;

        case 'change_access_right_on_folder':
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
            } elseif ((int) $session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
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

            // Prepare variables
            $post_selectedFolders = (array) ($dataReceived['selectedFolders'] ?? []);
            $post_access = filter_var($dataReceived['access'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $post_roleId = (int) filter_var($dataReceived['roleId'], FILTER_SANITIZE_NUMBER_INT);
            $post_propagate = (int) filter_var($dataReceived['propagate'], FILTER_SANITIZE_NUMBER_INT);

            // Validate role ID
            if (!in_array($post_roleId, callerGrantableRoleIds(), true)) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Validate access type
            $allowedAccessTypes = ['W', 'R', 'ND', 'NE', 'NDNE', ''];
            if (in_array($post_access, $allowedAccessTypes, true) === false) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Recheck the same scope on save, including hidden rows and propagation. The folders on
            // which this right exceeds the caller's own are out of it: refused when selected,
            // skipped by the propagation.
            $matrix = roleMatrixBuild(
                $tree->getDescendants(),
                (array) $session->get('user-accessible_folders'),
                array_merge(
                    getPersonalFolderIdsWithDescendants(),
                    (array) $session->get('user-no_access_folders'),
                    (array) $session->get('user-read_only_folders'),
                    callerFolderIdsBelowRight((string) $post_access)
                ),
                []
            );
            $allFolderIds = roleMatrixTargets($matrix, $post_selectedFolders, $post_propagate === 1);

            if (empty($allFolderIds)) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Perform atomic update within a transaction
            try {
                DB::startTransaction();

                // Batch delete all existing entries for these folders + role
                DB::delete(
                    prefixTable('roles_values'),
                    'role_id = %i AND folder_id IN %li',
                    $post_roleId,
                    $allFolderIds
                );

                // Insert new entries if access is not empty (empty = no access)
                if ($post_access !== '') {
                    foreach ($allFolderIds as $folderId) {
                        DB::insert(
                            prefixTable('roles_values'),
                            array(
                                'folder_id' => $folderId,
                                'role_id' => $post_roleId,
                                'type' => $post_access,
                            )
                        );
                    }
                }

                DB::commit();
            } catch (Exception $e) {
                DB::rollback();
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Retrieve all users assigned to this role
            $usersWithRole = DB::queryFirstColumn(
                'SELECT DISTINCT user_id FROM ' . prefixTable('users_roles') . '
                WHERE role_id = %i',
                $post_roleId
            );

            // Invalidate cache_tree for every affected folder and every user with this role.
            // We pass $usersWithRole explicitly so that users whose roles_values entry was
            // just deleted (access set to '') are still covered by the invalidation.
            foreach ($allFolderIds as $invalidateFolderId) {
                invalidateCacheForFolderUsers($invalidateFolderId, $usersWithRole);
            }

            // Notify connected users with this role via WebSocket
            $currentUserId = (int) $session->get('user-id');
            foreach ($usersWithRole as $userId) {
                if ((int) $userId === $currentUserId) {
                    continue;
                }
                emitWebSocketEvent(
                    'folder_permission_changed',
                    'user',
                    (int) $userId,
                    [
                        'role_id' => $post_roleId,
                        'folders' => $allFolderIds,
                        'access' => $post_access,
                    ]
                );
            }

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                ),
                'encode'
            );

            break;

        case 'change_role_definition':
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
            } elseif ((int) $session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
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
            
            // Prepare variables
            $post_folderId = filter_var($dataReceived['folderId'], FILTER_SANITIZE_NUMBER_INT);
            $post_complexity = filter_var($dataReceived['complexity'], FILTER_SANITIZE_NUMBER_INT);
            $post_label = filter_var($dataReceived['label'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $post_allowEdit = filter_var($dataReceived['allowEdit'], FILTER_SANITIZE_NUMBER_INT);
            $post_action = filter_var($dataReceived['action'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            // Security posture "Fix" shortcuts: only an administrator may change them, so a manager
            // cannot switch them back on for their own team. -1 = not submitted (value preserved).
            $post_allowSecurityPostureFix = (int) filter_var($dataReceived['allowSecurityPostureFix'] ?? -1, FILTER_SANITIZE_NUMBER_INT);
            $adminOnlyRoleColumns = (int) $session->get('user-admin') === 1
                && in_array($post_allowSecurityPostureFix, [0, 1], true) === true
                ? ['allow_security_posture_fix' => $post_allowSecurityPostureFix]
                : [];
            // Root-level folder creation: administrators only, as on the user edit form (#5513).
            $post_canCreateRootFolder = (int) filter_var($dataReceived['canCreateRootFolder'] ?? -1, FILTER_SANITIZE_NUMBER_INT);
            if ((int) $session->get('user-admin') === 1 && in_array($post_canCreateRootFolder, [0, 1], true) === true) {
                $adminOnlyRoleColumns['can_create_root_folder'] = $post_canCreateRootFolder;
            }

            // Editing a role is limited to the roles the caller may grant; creating one is not.
            if (in_array($post_action, ['edit_role', 'edit_folder'], true) === true
                && in_array((int) $post_folderId, callerGrantableRoleIds(), true) === false
            ) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Init
            $return = array(
                'error' => false,
                'message' => '',
            );

            if ($post_action === 'edit_role') {
                //Check if role already exist : No similar roles
                DB::query(
                    'SELECT *
                    FROM '.prefixTable('roles_title').'
                    WHERE id = %i',
                    $post_folderId
                );
                $counter = DB::count();

                if ($counter > 0) {
                    DB::update(
                        prefixTable('roles_title'),
                        array_merge(
                            array(
                                'title' => $post_label,
                                'complexity' => $post_complexity,
                                'allow_pw_change' => $post_allowEdit,
                            ),
                            $adminOnlyRoleColumns
                        ),
                        'id = %i',
                        $post_folderId
                    );
                } else {
                    // Adding new folder not possible as it exists
                    $return['error'] = true;
                    $return['message'] = $lang->get('error_role_exist');
                }
            } elseif ($post_action === 'add_role') {
                //Check if role already exist : No similar roles
                DB::query(
                    'SELECT *
                    FROM '.prefixTable('roles_title').'
                    WHERE title = %s',
                    $post_label
                );
                $counter = DB::count();

                if ($counter === 0) {
                    // Adding new role is possible as it doesn't exist
                    DB::insert(
                        prefixTable('roles_title'),
                        array_merge(
                            array(
                                'title' => $post_label,
                                'complexity' => $post_complexity,
                                'allow_pw_change' => $post_allowEdit,
                                'creator_id' => $session->get('user-id'),
                            ),
                            $adminOnlyRoleColumns
                        )
                    );
                    $return['new_role_id'] = DB::insertId();
                } else {
                    // Adding new folder not possible as it exists
                    $return['error'] = true;
                    $return['message'] = $lang->get('error_role_exist');
                }
            } elseif ($post_action === 'edit_folder') {
                //Check if role already exist : No similar roles
                DB::query(
                    'SELECT *
                    FROM '.prefixTable('roles_title').'
                    WHERE title = %s AND id != %i',
                    $post_label,
                    $post_folderId
                );
                $counter = DB::count();

                if ($counter === 0) {
                    // Editing the folder
                    DB::update(
                        prefixTable('roles_title'),
                        array_merge(
                            array(
                                'title' => $post_label,
                                'complexity' => $post_complexity,
                                'allow_pw_change' => $post_allowEdit,
                            ),
                            $adminOnlyRoleColumns
                        ),
                        'id = %i',
                        $post_folderId
                    );
                } else {
                    // Adding new folder not possible as it exists
                    $return['error'] = true;
                    $return['message'] = $lang->get('error_role_exist');
                }
            } elseif ($post_action === 'add_folder') {
                //Check if role already exist : No similar roles
                DB::query(
                    'SELECT *
                    FROM '.prefixTable('roles_title').'
                    WHERE title = %s',
                    $post_label
                );
                $counter = DB::count();

                if ($counter === 0) {
                    // Adding new folder is possible as it doesn't exist
                    DB::insert(
                        prefixTable('roles_title'),
                        array_merge(
                            array(
                                'title' => $post_label,
                                'complexity' => $post_complexity,
                                'allow_pw_change' => $post_allowEdit,
                                'creator_id' => $session->get('user-id'),
                            ),
                            $adminOnlyRoleColumns
                        )
                    );
                    $role_id = DB::insertId();

                    if ($role_id !== 0) {
                        //Actualize the variable
                        $session->set('user-nb_roles', $session->get('user-nb_roles') + 1);

                        // Add new role to user in users_roles table
                        addUserRole($session->get('user-id'), $role_id, 'manual');

                        // Update session with new roles
                        $userRoles = getUserRoles($session->get('user-id'), 'manual');
                        $session->set('user-roles', implode(';', $userRoles));
                        $session->set('user-roles_array', $userRoles);

                        $return['new_role_id'] = $role_id;
                    }
                } else {
                    // Editing the folder not possible as it doesn't exist
                    $return['error'] = true;
                    $return['message'] = $lang->get('role_not_exist');
                }
            } else {
                // Error
                $return['error'] = true;
                $return['message'] = $lang->get('error_unknown');
            }

            // Prepare returned values
            define(
                'TP_PW_COMPLEXITY',
                [
                    TP_PW_STRENGTH_1 => array(TP_PW_STRENGTH_1, $lang->get('complex_level1'), 'fas fa-thermometer-empty text-danger'),
                    TP_PW_STRENGTH_2 => array(TP_PW_STRENGTH_2, $lang->get('complex_level2'), 'fas fa-thermometer-quarter text-warning'),
                    TP_PW_STRENGTH_3 => array(TP_PW_STRENGTH_3, $lang->get('complex_level3'), 'fas fa-thermometer-half text-warning'),
                    TP_PW_STRENGTH_4 => array(TP_PW_STRENGTH_4, $lang->get('complex_level4'), 'fas fa-thermometer-three-quarters text-success'),
                    TP_PW_STRENGTH_5 => array(TP_PW_STRENGTH_5, $lang->get('complex_level5'), 'fas fa-thermometer-full text-success'),
                ]
            );

            // ensure categories are set
            handleFoldersCategories(
                []
            );

            // Stored value, not the submitted one: a manager's save leaves it untouched.
            $savedRoleId = (int) ($return['new_role_id'] ?? $post_folderId);
            $storedRoleFlags = DB::queryFirstRow(
                'SELECT allow_security_posture_fix, can_create_root_folder FROM ' . prefixTable('roles_title') . ' WHERE id = %i',
                $savedRoleId
            );
            $storedSecurityPostureFix = $storedRoleFlags['allow_security_posture_fix'] ?? null;

            $return = array_merge(
                $return,
                [
                    'icon' => TP_PW_COMPLEXITY[$post_complexity][2],
                    'text' => TP_PW_COMPLEXITY[$post_complexity][1],
                    'value' => TP_PW_COMPLEXITY[$post_complexity][0],
                    'allow_pw_change' => $post_allowEdit,
                    'allow_security_posture_fix' => $storedSecurityPostureFix === null ? 1 : (int) $storedSecurityPostureFix,
                    'can_create_root_folder' => (int) ($storedRoleFlags['can_create_root_folder'] ?? 0),
                ]
            );
            
            // send data
            echo prepareExchangedData(
                $return,
                'encode'
            );
            break;

        case 'delete_role':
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
            } elseif ((int) $session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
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

            // Prepare variables
            $post_roleId = (int) filter_var($dataReceived['roleId'], FILTER_SANITIZE_NUMBER_INT);

            // The caller may only delete a role they may grant
            if (in_array($post_roleId, callerGrantableRoleIds(), true) === false) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // Its name is gone afterwards
            $roleTitle = (string) DB::queryFirstField(
                'SELECT title FROM ' . prefixTable('roles_title') . ' WHERE id = %i',
                $post_roleId
            );

            // Delete roles
            DB::delete(
                prefixTable('roles_title'),
                'id = %i',
                $post_roleId
            );
            DB::delete(
                prefixTable('roles_values'),
                'role_id = %i',
                $post_roleId
            );

            //Actualize the variable
            $session->set('user-nb_roles', $session->get('user-nb_roles') - 1);

            // Parse all users to remove this role from users_roles table
            $usersWithRole = DB::queryFirstColumn(
                'SELECT DISTINCT user_id FROM ' . prefixTable('users_roles') . '
                WHERE role_id = %i',
                $post_roleId
            );
            DB::query(
                'DELETE FROM ' . prefixTable('users_roles') . '
                WHERE role_id = %i',
                $post_roleId
            );

            // They lose the folders of this role: force a new folder tree
            invalidateUserFolderCache($usersWithRole);

            // Remove item restrictions linked to this role
            DB::delete(
                prefixTable('restriction_to_roles'),
                'role_id = %i',
                $post_roleId
            );

            // No group of the directory gives it any more
            DB::delete(
                prefixTable('ldap_groups_roles'),
                'role_id = %i',
                $post_roleId
            );

            // The accounts it managed go back to the administrators, the next ones too
            DB::update(
                prefixTable('users'),
                ['isAdministratedByRole' => 0],
                'isAdministratedByRole = %i',
                $post_roleId
            );
            DB::update(
                prefixTable('misc'),
                ['valeur' => '0'],
                'type = %s AND intitule IN %ls AND valeur = %s',
                'admin',
                ['ldap_new_user_is_administrated_by', 'oauth_new_user_is_administrated_by', 'oauth_selfregistered_user_belongs_to_role'],
                (string) $post_roleId
            );
            ConfigManager::invalidateCache();

            logEvents(
                $SETTINGS,
                'admin_action',
                'role_deleted',
                (string) $session->get('user-id'),
                (string) $session->get('user-login'),
                'role_id=' . $post_roleId . '; ' . $roleTitle
            );

            // ensure categories are set
            handleFoldersCategories(
                []
            );

            // send data
            echo prepareExchangedData(
                [
                    'error' => false,
                    'message' => '',
                ],
                'encode'
            );
            break;

        /*
         * GET LDAP LIST OF GROUPS
         */
        case 'get_list_of_groups_in_ldap':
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
            } elseif ((int) $session->get('user-admin') !== 1) {
                // The AD group mapping is an administrator setting (roles.php only shows it to them)
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }


            // Initialisation de la connexion LDAP et des paramètres
            $connection = null;
            $ldapExtra = null;
            $retAD = [];

            try {
                switch ($SETTINGS['ldap_type']) {
                    case 'ActiveDirectory':
                        $ldapExtra = new LdapExtra($SETTINGS);
                        $ldapConnection = $ldapExtra->establishLdapConnection();

                        // Create an instance of OpenLdapExtra and configure it
                        $openLdapExtra = new ActiveDirectoryExtra();
                        $groupsData = $openLdapExtra->getADGroups($ldapConnection, $SETTINGS);
                        break;
                    case 'OpenLDAP':
                        // Establish connection for OpenLDAP
                        $ldapExtra = new LdapExtra($SETTINGS);
                        $ldapConnection = $ldapExtra->establishLdapConnection();

                        // Create an instance of OpenLdapExtra and configure it
                        $openLdapExtra = new OpenLdapExtra();
                        $groupsData = $openLdapExtra->getADGroups($ldapConnection, $SETTINGS);
                        break;
                    default:
                        throw new Exception("Unsupported LDAP type: " . $SETTINGS['ldap_type']);
                }
            } catch (Exception $e) {
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log('TEAMPASS Error - ldap - '.$e->getMessage());
                }
                // deepcode ignore ServerLeak: No important data is sent and it is encrypted before sending
                echo prepareExchangedData(array(
                    'error' => true,
                    'message' => 'An error occurred.',
                ), 'encode');
                exit;
            }
            
            // Check the type of LDAP and perform actions based on that
            if ($groupsData['error']) {
                // Handle error
            } else {
                // Handle successful retrieval of groups
                // exists in Teampass
                foreach($groupsData['userGroups'] as $key => $group) {
                    $role_detail = DB::queryFirstRow(
                        'SELECT a.increment_id as increment_id, a.role_id as role_id, r.title as title
                        FROM '.prefixTable('ldap_groups_roles').' AS a
                        INNER JOIN '.prefixTable('roles_title').' AS r ON r.id = a.role_id
                        WHERE a.ldap_group_id = %s',
                        $key
                    );
                    array_push(
                        $retAD,
                        [
                            'ad_group_id' => $key,
                            'ad_group_title' => $group['ad_group_title'],
                            'role_id' => ($role_detail !== null) ? (int) $role_detail['role_id'] : $group['role_id'],
                            'id' => ($role_detail !== null) ? (int) $role_detail['increment_id'] : $group['id'],
                            'role_title' => ($role_detail !== null) ? $role_detail['title'] : $group['role_title'],
                        ]
                    );
                }
            }
            
            // Get all groups in Teampass
            $teampassRoles = array();
            $rows = DB::query('SELECT id,title FROM ' . prefixTable('roles_title'));
            foreach ($rows as $record) {
                array_push(
                    $teampassRoles,
                    array(
                        'id' => (int) $record['id'],
                        'title' => $record['title']
                    )
                );
            }

            echo (string) prepareExchangedData(
                array(
                    'error' => false,
                    'teampass_groups' => $teampassRoles,
                    'ldap_groups' => $retAD,
                ), 
                'encode'
            );

            break;

        //
        case "map_role_with_adgroup":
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
            } elseif ((int) $session->get('user-admin') !== 1) {
                // Mapping an AD group to a role grants that role to every member of the group
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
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

            // Prepare variables
            $post_role_id = filter_var($dataReceived['roleId'], FILTER_SANITIZE_NUMBER_INT);
            $post_adgroup_id = filter_var($dataReceived['adGroupId'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $post_adgroup_label = filter_var($dataReceived['adGroupLabel'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $new_id = '';

            $data = DB::queryFirstRow(
                'SELECT *
                FROM '.prefixTable('ldap_groups_roles').'
                WHERE ldap_group_id = %s',
                $post_adgroup_id
            );
            
            if ($data) {
                // exists in Teampass
                // update or delete
                if ((int) $post_role_id === -1) {
                    // delete
                    DB::delete(
                        prefixTable('ldap_groups_roles'),
                        'increment_id = %i',
                        $data['increment_id']
                    );
                    $new_id = -1;
                } else {
                    if (isset($data['increment_id']) === true) {
                        // update
                        DB::update(
                            prefixTable('ldap_groups_roles'),
                            array(
                                'role_id' => $post_role_id,
                            ),
                            'increment_id = %i',
                            $data['increment_id']
                        );
                    }
                }
            } else {
                // Adding new folder is possible as it doesn't exist
                DB::insert(
                    prefixTable('ldap_groups_roles'),
                    array(
                        'role_id' => $post_role_id,
                        'ldap_group_id' => $post_adgroup_id,
                        'ldap_group_label' => $post_adgroup_label,
                    )
                );
                $new_id = DB::insertId();
            }

            echo (string) prepareExchangedData(
                array(
                    'error' => false,
                    'newId' => $new_id,
                ), 
                'encode'
            );

            break;
    }
}

