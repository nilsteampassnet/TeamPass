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
 * @file      find.queries.php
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

// Load functions
require_once 'main.functions.php';
require_once 'find.functions.php';
require_once 'search.functions.php';
require_once 'lapr.functions.php';
require_once __DIR__ . '/item_access_logic.php';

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
            'type' => null !== $request->request->get('type') ? htmlspecialchars($request->request->get('type')) : '',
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
    $checkUserAccess->userAccessPage('items') === false ||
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
error_reporting(E_ERROR);

// --------------------------------- //

// The "no visible folder" case is handled below, once the ACL scope is
// resolved, so both callers get an answer in the shape they expect. The
// previous early return emitted the DataTables 1.9 payload (sEcho/aaData)
// that this page's 1.10+ client cannot read.

//Columns name
$aColumns = ['c.id', 'c.label', 'c.login', 'c.description', 'c.tags', 'c.id_tree', 'c.folder', 'c.login', 'c.url', 'ci.data'];//
//init SQL variables
$sOrder = $sLimit = $sWhere = '';
$sWhere = 'c.id_tree IN %ls_idtree';
//limit search to the visible folders

// Resolve the requested subtree, when the caller asked to narrow the search.
// It is only ever intersected with the accessible folders below: getDescendants()
// walks the raw tree without any ACL, so a client-supplied folder id must never
// become the scope on its own.
$requestedSubtree = null;
if (null !== $request->query->get('limited')
    && $request->query->get('limited') !== 'false'
) {
    // Build tree
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    $requestedSubtree = array_keys(
        $tree->getDescendants($request->query->filter('limited', null, FILTER_SANITIZE_NUMBER_INT), true)
    );
}

$folders = searchResolveFolderScope(
    (array) $session->get('user-accessible_folders'),
    (array) $session->get('user-forbiden_personal_folders'),
    $requestedSubtree
);

// Nothing left to search in once the ACL scope is applied. Answer in the shape
// the caller expects: the DataTables page reads plain JSON, the items page
// quick search reads an encrypted payload.
if (count($folders) === 0) {
    if (null === $request->query->get('type')) {
        echo '{"draw": ' . (int) $request->query->filter('draw', FILTER_SANITIZE_NUMBER_INT)
            . ', "recordsTotal": 0, "recordsFiltered": 0, "data": [] }';
    } else {
        echo (string) prepareExchangedData(
            [
                'html_json' => [],
                'message' => ' ' . $lang->get('find_message'),
                'total' => 0,
                'start' => -1,
                'totalItems' => (int) $request->query->filter('totalItems', null, FILTER_SANITIZE_NUMBER_INT),
            ],
            'encode'
        );
    }
    exit;
}

// Per-item restriction (GHSA-9r39-r99w-3494). The folder scope alone admits items
// restricted to other users or to roles the caller does not hold, and the quick
// search sent their label, login, URL and description. Filtering in SQL keeps those
// rows out of both output branches, out of the count and out of the term match,
// which would otherwise reveal the content of fields never returned. The predicate
// is built on the items row: the cache stores '0' for "no restriction". Managers
// keep the manager_edit derogation the item card grants them.
if ((((int) $session->get('user-manager') === 1 || (int) $session->get('user-can_manage_all_users') === 1)
        && (int) ($SETTINGS['manager_edit'] ?? 0) === 1) === false
) {
    $sWhere .= ' AND ' . searchItemRestrictionSql(
        (int) $session->get('user-id'),
        array_map('intval', (array) $session->get('user-roles_array')),
        'i',
        prefixTable('restriction_to_roles')
    );
}

$crit = [];

/* BUILD QUERY */
//Paging
$sLimit = '';
if (null !== $request->query->get('start') && $request->query->get('length') !== '-1') {
    $sLimit = 'LIMIT ' . $request->query->filter('start', null, FILTER_SANITIZE_NUMBER_INT) . ', ' . $request->query->filter('length', null, FILTER_SANITIZE_NUMBER_INT) . '';
}

// Ordering.
// The clause is rebuilt from the fixed server-side column map with a strictly
// validated, re-derived direction. No request value reaches the SQL verbatim
// (the form mandated after GHSA-fqg6-xvv8-w228).
$orderParam = $request->query->all()['order'] ?? null;
$sOrder = searchBuildOrderClause(
    $aColumns,
    is_array($orderParam) ? ($orderParam[0]['column'] ?? null) : null,
    is_array($orderParam) ? ($orderParam[0]['dir'] ?? null) : null,
    'ORDER BY ' . $aColumns[1] . ' ASC'
);

// Define criteria
$search_criteria = '';
$searchParam = $request->query->all()['search'] ?? null;
if (isset($searchParam)) {
    if (empty($searchParam['value']) === false) {
        $search_criteria = filter_var($searchParam['value'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    } elseif (empty($searchParam) === false) {
        $search_criteria = $searchParam;
    }

}

/*
 * Filtering
 * NOTE this does not match the built-in DataTables filtering which does it
 * word by word on any field. It's possible to do here, but concerned about efficiency
 * on very large tables, and MySQL's regex functionality is very limited
 */
if (empty($search_criteria) === false) {
    $sWhere .= ' AND (';
    for ($i = 0; $i < count($aColumns); ++$i) {
        $sWhere .= $aColumns[$i] . ' LIKE %ss_' . $i . ' OR ';
    }
    $sWhere = substr_replace((string) $sWhere, '', -3) . ') ';
    $crit = [
        'idtree' => array_unique($folders),
        '0' => $search_criteria,
        '1' => $search_criteria,
        '2' => $search_criteria,
        '3' => $search_criteria,
        '4' => $search_criteria,
        '5' => $search_criteria,
        '6' => $search_criteria,
        '7' => $search_criteria,
        '8' => $search_criteria,
        '9' => $search_criteria,
    ];
}

// Define default search criteria
if (count($crit) === 0) {
    $crit = [
        'idtree' => $folders,
        '0' => $search_criteria,
        '1' => $search_criteria,
        '2' => $search_criteria,
        '3' => $search_criteria,
        '4' => $search_criteria,
        '5' => $search_criteria,
        '6' => $search_criteria,
        '7' => $search_criteria,
        '8' => $search_criteria,
        '9' => $search_criteria,
    ];
}

$sWhere = 'WHERE ' . $sWhere;

// Do queries
DB::query(
    "SELECT c.id
    FROM " . prefixTable('cache') . " AS c
    LEFT JOIN " . prefixTable('categories_items') . " AS ci ON (ci.item_id = c.id)
    INNER JOIN " . prefixTable('items') . " AS i ON (i.id = c.id)
    {$sWhere}
    {$sOrder}",
    $crit
);
$iTotal = DB::count();
$rows = DB::query(
    "SELECT c.*, ci.data, i.item_key, "
    . renewalApplicablePeriodSql($SETTINGS) . " AS effective_renewal_period, "
    . renewalBaseDateSql('c.timestamp') . " AS renewal_base_date
    FROM " . prefixTable('cache') . " AS c
    LEFT JOIN " . prefixTable('categories_items') . " AS ci ON (ci.item_id = c.id)
    INNER JOIN " . prefixTable('items') . " AS i ON (i.id = c.id)
    INNER JOIN " . prefixTable('nested_tree') . " AS n ON (n.id = i.id_tree)
    {$sWhere}
    {$sOrder}
    {$sLimit}",
    $crit
);

/*
// Search in fields
$rows_fields = DB::query(
    'SELECT item_id, data
    FROM ' . prefixTable('categories_items') . "
    WHERE encryption_type = 'not_set' AND data LIKE %ss_search
    ${sOrder}
    ${sLimit}",
    $search_criteria
);*/

/*
 * Output
 */

if (null === $request->query->get('type')) {
    $sOutput = '{';
    if (null !== $request->query->get('draw')) {
        $sOutput .= '"draw": ' . $request->query->filter('draw', FILTER_SANITIZE_NUMBER_INT) . ', ';
    }
    $sOutput .= '"data": [';
    $sOutputConst = '';
    foreach ($rows as $record) {
        $getItemInList = true;
        $sOutputItem = '';
        $right = 0;
        $checkbox = '';
        // massive move/delete enabled?
        if (isset($SETTINGS['enable_massive_move_delete']) && (int) $SETTINGS['enable_massive_move_delete'] === 1) {
            // check role access on this folder (get the most restrictive) (2.1.23)
            $accessLevel = 2;
            $arrTmp = [];
            foreach (explode(';', $session->get('user-roles')) as $role) {
                //db::debugmode(true);
                $access = DB::queryFirstRow(
                    'SELECT type FROM ' . prefixTable('roles_values') . ' WHERE role_id = %i AND folder_id = %i',
                    $role,
                    $record['id_tree']
                );
                if (DB::count() === 0 || array_key_exists('type', $access) === false) {
                    array_push($arrTmp, 4);
                } elseif ($access['type'] === 'R') {
                    array_push($arrTmp, 1);
                } elseif ($access['type'] === 'W') {
                    array_push($arrTmp, 0);
                } elseif ($access['type'] === 'ND') {
                    array_push($arrTmp, 2);
                } elseif ($access['type'] === 'NE') {
                    array_push($arrTmp, 1);
                } elseif ($access['type'] === 'NDNE') {
                    array_push($arrTmp, 1);
                }
            }
            $accessLevel = count($arrTmp) > 0 ? min($arrTmp) : $accessLevel;
            if ($accessLevel === 0) {
                $checkbox = '<input type=\"checkbox\" value=\"0\" class=\"mass_op_cb\" data-id=\"' . $record['id'] . '\">';
            }

            if ((int) $accessLevel === 0) {
                $right = 0;
            } else {
                $right = 10;
            }
        }

        // Expiration
        $renewalDue = renewalDueAt((int) $record['effective_renewal_period'], (int) $record['renewal_base_date']);
        $expired = $renewalDue !== null && $renewalDue <= time() ? 1 : 0;

        // Manage the restricted_to variable
        if (filter_input(INPUT_POST, 'restricted', FILTER_SANITIZE_FULL_SPECIAL_CHARS) !== null) {
            $restrictedTo = filter_input(INPUT_POST, 'restricted', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        } else {
            $restrictedTo = '';
        }

        if (null !== $session->get('system-list_folders_editable_by_role') && in_array($record['id_tree'], $session->get('system-list_folders_editable_by_role'))) {
            if (empty($restrictedTo)) {
                $restrictedTo = $session->get('user-id');
            } else {
                $restrictedTo .= ',' . $session->get('user-id');
            }
        }
        
        //col1
        $sOutputItem .= '"<i class=\"fa fa-external-link-alt infotip mr-2\" title=\"' . $lang->get('open_url_link') . '\" onClick=\"window.location.href=&#039;index.php?page=items&amp;group=' . $record['id_tree'] . '&amp;id=' . $record['id'] . '&#039;\" style=\"cursor:pointer;\"></i>' .
        '<i class=\"fa fa-eye infotip mr-2 item-detail\" title=\"' . stripslashes($lang->get('see_item_title')) . '\" data-id=\"' . $record['id'] . '\" data-perso=\"' . $record['perso'] . '\" data-tree-id=\"' . $record['id_tree'] . '\" data-expired=\"' . $expired . '\" data-restricted-to=\"' . $restrictedTo . '\" data-rights=\"' . $right . '\" style=\"cursor:pointer;\"></i>' . $checkbox . '",' ;
        //col2
        $sOutputItem .= '"'.base64_encode('<span id=\"item_label-' . $record['id'] . '\">' . (str_replace("\\", "&#92;", (string) $record['label'])) . '</span>').'", ';   // replace backslash #3015
        //col3
        $sOutputItem .= '"' . base64_encode(str_replace('&amp;', '&', secureOutput((string) $record['login']))) . '", ';
        //col4
        //get restriction from ROles
        $restrictedToRole = false;
        $rTmp = DB::queryFirstColumn(
            'SELECT role_id FROM ' . prefixTable('restriction_to_roles') . ' WHERE item_id = %i',
            $record['id']
        );
        // We considere here that if user has at least one group similar to the object ones
        // then user can see item
        if (count(array_intersect($rTmp, $session->get('user-roles_array'))) === 0 && count($rTmp) > 0) {
            $restrictedToRole = true;
        }

        // Cast both sides: the driver returns every column as a string, so a
        // strict comparison against an int would silently never match.
        if (((int) $record['perso'] === 1 && (int) $record['author'] !== (int) $session->get('user-id'))
            || (empty($record['restricted_to']) === false
            && in_array((int) $session->get('user-id'), array_map('intval', explode(';', (string) $record['restricted_to'])), true) === false)
            || ($restrictedToRole === true)
        ) {
            $getItemInList = false;
        } else {
            $descriptionPreview = findBuildDescriptionPreview((string) $record['description'], 50);
            $sOutputItem .= '"' . base64_encode(
                htmlspecialchars($descriptionPreview, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            ) . '", ';
        }

        //col5 - TAGS
        $sOutputItem .= '"' . base64_encode(htmlspecialchars(stripslashes((string) $record['tags']), ENT_QUOTES)) . '", ';
        // col6 - URL
        if ($record['url'] !== '0') {
            $sOutputItem .= '"'.htmlspecialchars(filter_var($record['url'], FILTER_SANITIZE_URL)).'", ';
        } else {
            $sOutputItem .= '"", ';
        }

        //col7 - Prepare the Treegrid
        $sOutputItem .= '"' . base64_encode(stripslashes((string) $record['folder'])) . '"';
        //Finish the line
        //$sOutputItem .= '], ';
        if ($getItemInList === true) {
            $sOutputConst .= '['.($sOutputItem).'], ';
        } else {
            --$iTotal;
        }
    }
    if (! empty($sOutputConst)) {
        $sOutput .= substr_replace($sOutputConst, '', -2);
    }
    $sOutput .= '], ';
    $sOutput .= '"recordsTotal": ' . $iTotal . ', ';
    $sOutput .= '"recordsFiltered": ' . $iTotal . ' }';
    // file deepcode ignore XSS: data is secured
    echo ($sOutput);
} elseif ($request->query->get('type') === 'search_for_items' || $request->query->get('type') === 'search_for_items_with_tags') {
    include_once 'main.functions.php';
    include_once TEAMPASS_APP . '/includes/language/' . $session->get('user-language') . '.php';

    $totalItems = $request->query->filter('totalItems', null, FILTER_SANITIZE_NUMBER_INT);

    $arr_data = [];
    $laprRelations = laprGetItemRelations(array_column($rows, 'id'), $SETTINGS);

    // Search results span several folders, so resolve their role types in one query
    // and expose the same effective delete capability as the regular folder list.
    $searchFolderIds = array_values(array_unique(array_map('intval', array_column($rows, 'id_tree'))));
    $searchRoleIds = array_values(array_unique(array_map('intval', (array) $session->get('user-roles_array'))));
    $searchAccessLevels = [];
    if ($searchFolderIds !== [] && $searchRoleIds !== []) {
        $searchAccessRows = DB::query(
            'SELECT folder_id, type
            FROM ' . prefixTable('roles_values') . '
            WHERE folder_id IN %li AND role_id IN %li',
            $searchFolderIds,
            $searchRoleIds
        );
        foreach ($searchAccessRows as $accessRow) {
            $folderId = (int) $accessRow['folder_id'];
            $searchAccessLevels[$folderId] = evaluateFolderAccesLevel(
                (string) $accessRow['type'],
                $searchAccessLevels[$folderId] ?? ''
            );
        }
    }

    $searchFolderDeletePermissions = [];
    $accessibleFolders = array_map('intval', (array) $session->get('user-accessible_folders'));
    $personalFolders = array_map('intval', (array) $session->get('user-personal_folders'));
    $deniedFolders = array_map('intval', (array) $session->get('user-no_access_folders'));
    $foreignPersonalFolders = array_map('intval', (array) $session->get('user-forbiden_personal_folders'));
    $readOnlyFolders = array_map('intval', (array) $session->get('user-read_only_folders'));
    $directlyAllowedFolders = array_map('intval', (array) $session->get('user-allowed_folders_by_definition'));
    foreach ($searchFolderIds as $searchFolderId) {
        $isOwnPersonalFolder = in_array($searchFolderId, $personalFolders, true);
        $searchFolderDeletePermissions[$searchFolderId] = itemAccessFolderAllowsDelete(
            itemAccessFolderIsInScope(
                $searchFolderId,
                $accessibleFolders,
                $personalFolders,
                $deniedFolders,
                $foreignPersonalFolders
            ),
            (int) $session->get('user-admin') === 1,
            in_array($searchFolderId, $readOnlyFolders, true)
                || ((int) $session->get('user-read_only') === 1 && $isOwnPersonalFolder === false),
            in_array($searchFolderId, $directlyAllowedFolders, true),
            $isOwnPersonalFolder,
            $searchAccessLevels[$searchFolderId] ?? ''
        );
    }

    foreach ($rows as $record) {
        $displayItem = false;
        $arr_data[$record['id']]['item_id'] = (int) $record['id'];
        $arr_data[$record['id']]['tree_id'] = (int) $record['id_tree'];
        $arr_data[$record['id']]['label'] = (string) $record['label'];
        $arr_data[$record['id']]['desc'] = findBuildDescriptionPreview((string) $record['description']);
        $arr_data[$record['id']]['folder'] = (string)$record['folder'];
        $arr_data[$record['id']]['login'] = (string) strtr($record['login'], '"', '&quot;');
        $arr_data[$record['id']]['item_key'] = (string) $record['item_key'];
        $arr_data[$record['id']]['can_delete'] = ($searchFolderDeletePermissions[(int) $record['id_tree']] ?? false) ? 1 : 0;
        $arr_data[$record['id']]['link'] = (string) $record['url'] !== '0' && empty($record['url']) === false ? filter_var($record['url'], FILTER_SANITIZE_URL) : '';
        $laprListRelation = $laprRelations[(int) $record['id']] ?? [];
        $arr_data[$record['id']]['lapr'] = [
            'is_managed' => (bool) ($laprListRelation['is_managed'] ?? false),
            'is_credential' => (bool) ($laprListRelation['is_credential'] ?? false),
            'managed_account' => (bool) ($laprListRelation['is_managed'] ?? false) === true
                ? ['status' => (string) ($laprListRelation['managed_account']['status'] ?? '')]
                : null,
        ];

        // Is favorite?
        if (in_array($record['id'], $session->get('user-favorites')) === true) {
            $arr_data[$record['id']]['enable_favourites'] = 1;
        } else {
            $arr_data[$record['id']]['enable_favourites'] = 0;
        }

        $displayItem = 0;
        $need_sk = 0;
        $canMove = 0;
        $item_is_restricted_to_role = 0;
        $user_is_included_in_role = 0;

        $dataItem = DB::query(
            'SELECT i.anyone_can_modify, i.perso, r.role_id 
            FROM ' . prefixTable('items') . ' i
            LEFT JOIN ' . prefixTable('restriction_to_roles') . ' r ON i.id = r.item_id
            WHERE i.id = %i',
            $record['id']
        );
        if (count($dataItem) > 0) {
        // Anyone can modify?
            $arr_data[$record['id']]['anyone_can_modify'] = (int) $dataItem[0]['anyone_can_modify'];
            
            // list of restricted users
            $roles = [];
            foreach ($dataItem as $row) {
                if ($row['role_id'] !== null) {
                    $roles[] = $row['role_id'];
                }
            }            
            if (count($roles) > 0) {
                $item_is_restricted_to_role = 1;
                foreach ($roles as $role_id) {
                    if (in_array($role_id, $session->get('user-roles_array'))) {
                        $user_is_included_in_role = 1;
                        break;
                    }
                }
            }
        } else {
            // Anyone can modify?
            $arr_data[$record['id']]['anyone_can_modify'] = 0;
        }

        $arr_data[$record['id']]['is_result_of_search'] = 1;
        $renewalDue = renewalDueAt((int) $record['effective_renewal_period'], (int) $record['renewal_base_date']);
        $arr_data[$record['id']]['expired'] = $renewalDue !== null && $renewalDue <= time() ? 1 : 0;
        $arr_data[$record['id']]['expirationFlag'] = $renewalDue === null ? '' : ($arr_data[$record['id']]['expired'] === 1 ? 'red' : 'green');

        // Manage the restricted_to variable
        if (filter_input(INPUT_POST, 'restricted', FILTER_SANITIZE_FULL_SPECIAL_CHARS) !== null) {
            $restrictedTo = filter_input(INPUT_POST, 'restricted', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        } else {
            $restrictedTo = '';
        }

        if (null !== $session->get('system-list_folders_editable_by_role') && in_array($record['id_tree'], $session->get('system-list_folders_editable_by_role'))) {
            if (empty($restrictedTo)) {
                $restrictedTo = $session->get('user-id');
            } else {
                $restrictedTo .= ',' . $session->get('user-id');
            }
        }
        $arr_data[$record['id']]['restricted'] = $restrictedTo;

        // Is user in restricted list of users
        if (empty($record['restricted_to']) === false) {
            if (
                in_array($session->get('user-id'), explode(';', $record['restricted_to'])) === true
                || (((int) $session->get('user-manager') === 1 || (int) $session->get('user-can_manage_all_users') === 1)
                    && (int) $SETTINGS['manager_edit'] === 1)
            ) {
                $user_is_in_restricted_list = true;
            } else {
                $user_is_in_restricted_list = false;
            }
        } else {
            $user_is_in_restricted_list = false;
        }
        $arr_data[$record['id']]['user_restriction_allowed_for_user'] = ((!empty($record['restricted_to']) && $user_is_in_restricted_list === true) || empty($record['restricted_to'])) ? true : false;

        $right = 0;
        // Possible values:
        // 0 -> no access to item
        // 10 -> appears in list but no view
        // 20 -> can view without edit (no copy) or move
        // 30 -> can view without edit (no copy) but can move
        // 40 -> can edit but not move
        // 50 -> can edit and move
        $itemIsPersonal = false;
        // Let's identify the rights belonging to this ITEM
        if ((int) $record['perso'] === 1
            && count($dataItem) > 0
        ) {
            // Case 1 - Is this item personal and user its owner?
            // If yes then allow
            // If no then continue
            $itemIsPersonal = true;
            $right = 70;
        // ----- END CASE 1 -----
        } elseif ((($session->has('user-manager') && (int) $session->get('user-manager') === 1)
            || ($session->has('user-can_manage_all_users') && (int) $session->get('user-can_manage_all_users') === 1))
            && (isset($SETTINGS['manager_edit']) === true && (int) $SETTINGS['manager_edit'] === 1)
            && $record['perso'] !== 1
        ) {
            // Case 2 - Is user manager and option "manager_edit" set to true?
            // Allow all rights
            $right = 70;
        // ----- END CASE 3 -----
        } elseif (empty($record['restricted_to']) === false
            && in_array($session->get('user-id'), explode(';', $record['restricted_to'])) === true
            && $record['perso'] !== 1
            && (int) $session->get('user-read_only') === 0
        ) {
            // Case 4 - Is this item limited to Users? Is current user in this list?
            // Allow all rights
            $right = 70;
        // ----- END CASE 4 -----
        } elseif ($user_is_included_in_role === 1
            && $record['perso'] !== 1
            && (int) $session->get('user-read_only') === 0
        ) {
            // Case 5 - Is this item limited to group of users? Is current user in one of those groups?
            // Allow all rights
            $right = 60;
        // ----- END CASE 5 -----
        } elseif ($record['perso'] !== 1
            && (int) $session->get('user-read_only') === 1
        ) {
            // Case 6 - Is user readonly?
            // Allow limited rights
            $right = 10;
        // ----- END CASE 6 -----
        } elseif ($record['perso'] !== 1
            && (int) $session->get('user-read_only') === 1
        ) {
            // Case 7 - Is user readonly?
            // Allow limited rights
            $right = 10;
        // ----- END CASE 7 -----
        } elseif ($record['perso'] !== 1
            && (int) $session->get('user-read_only') === 1
        ) {
            // Case 8 - Is user allowed to access?
            // Allow rights
            $right = 10;
        // ----- END CASE 8 -----
        } elseif (((empty($record['restricted_to']) === false
            && in_array($session->get('user-id'), explode(';', $record['restricted_to'])) === false)
            || ($user_is_included_in_role === 0 && $item_is_restricted_to_role === 1))
            && $record['perso'] !== 1
            && (int) $session->get('user-read_only') === 0
        ) {
            // Case 9 - Is this item limited to Users or Groups? Is current user in this list?
            // If no then Allow none
            $right = 10;
        // ----- END CASE 9 -----
        } else {
            // Define the access based upon setting on folder
            // 0 -> no access to item
            // 10 -> appears in list but no view
            // 20 -> can view without edit (no copy) or move or delete
            // 30 -> can view without edit (no copy) or delete but can move
            // 40 -> can edit but not move and not delete
            // 50 -> can edit and delete but not move
            // 60 -> can edit and move but not delete
            // 70 -> can edit and move

            // check role access on this folder (get the most restrictive) (2.1.23)
            $accessLevel = 2;
            $arrTmp = [];
            foreach (explode(';', $session->get('user-roles')) as $role) {
                $access = DB::queryFirstRow(
                    'SELECT type FROM ' . prefixTable('roles_values') . ' WHERE role_id = %i AND folder_id = %i',
                    $role,
                    $record['id_tree']
                );
                if (DB::count() === 0 || array_key_exists('type', $access) === false) {
                    array_push($arrTmp, 4);
                } elseif ($access['type'] === 'R') {
                    array_push($arrTmp, 1);
                } elseif ($access['type'] === 'W') {
                    array_push($arrTmp, 0);
                } elseif ($access['type'] === 'ND') {
                    array_push($arrTmp, 2);
                } elseif ($access['type'] === 'NE') {
                    array_push($arrTmp, 1);
                } elseif ($access['type'] === 'NDNE') {
                    array_push($arrTmp, 1);
                }
            }
            if (count($arrTmp) > 0) {
                $accessLevel = min($arrTmp);
            }

            if ($accessLevel === 0) {
                $right = 70;
            } elseif ($accessLevel === 1) {
                $right = 20;
            } elseif ($accessLevel === 2) {
                $right = 60;
            } else {
                $right = 10;
            }
        }

        // Now finalize the data to send back
        $arr_data[$record['id']]['rights'] = $right;
        $arr_data[$record['id']]['perso'] = 'fa-tag mi-red';
        $arr_data[$record['id']]['sk'] = $itemIsPersonal === true ? 1 : 0;
        $arr_data[$record['id']]['display'] = 1;
        $arr_data[$record['id']]['open_edit'] = in_array($right, [40, 50, 60, 70]) === true ? 1 : 0;
        $arr_data[$record['id']]['canMove'] = in_array($right, [30, 60, 70]) === true ? 1 : 0;
        //*************** */

        // prepare pwd copy if enabled
        $arr_data[$record['id']]['pw_status'] = '';
        if (isset($SETTINGS['copy_to_clipboard_small_icons']) === true
            && (int) $SETTINGS['copy_to_clipboard_small_icons'] === 1
        ) {
            $data_item = DB::queryFirstRow(
                'SELECT i.pw AS pw, i.pw_iv AS pw_iv, s.share_key AS share_key
                FROM ' . prefixTable('items') . ' AS i
                INNER JOIN ' . prefixTable('sharekeys_items') . ' AS s ON (s.object_id = i.id)
                WHERE i.id = %i AND s.user_id = %i',
                $record['id'],
                $session->get('user-id')
            );
            // Uncrypt PW
            if (DB::count() === 0 || empty($data_item['pw']) === true) {
                // No share key found
                $pw = '';
            } else {
                $pw = doDataDecryption(
                    $data_item['pw'],
                    decryptUserObjectKey(
                        $data_item['share_key'],
                        $session->get('user-private_key')
                    ),
                    (string) ($data_item['pw_iv'] ?? '')
                );
            }

            // test charset => may cause a json error if is not utf8
            if (empty($pw) === true) {
                $arr_data[$record['id']]['pw_status'] = 'pw_is_empty';
            } elseif (isUTF8($pw) === 0) {
                $arr_data[$record['id']]['pw_status'] = 'encryption_error';
            }
        }
        //$arr_data[$record['id']]['pw'] = strtr($pw, '"', '&quot;');
        if (in_array($record['id'], $session->get('user-favorites'))) {
            $arr_data[$record['id']]['is_favorite'] = 1;
        } else {
            $arr_data[$record['id']]['is_favorite'] = 0;
        }

        $arr_data[$record['id']]['display_item'] = 0;
    }

    $returnValues = [
        'html_json' => $arr_data,
        'message' => ' '.$lang->get('find_message'),
        'total' => (int) $iTotal,
        'start' => (int) (null !== $request->query->get('start') && (int) $request->query->get('length') !== -1) ? $request->query->filter('start', FILTER_SANITIZE_NUMBER_INT) + $request->query->filter('length', FILTER_SANITIZE_NUMBER_INT) : -1,
        'totalItems' => (int) $totalItems + (int) count($arr_data),
    ];
    echo prepareExchangedData(
        $returnValues,
        'encode'
    );
}
