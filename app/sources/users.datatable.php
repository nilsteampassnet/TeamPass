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
 * @file      users.datatable.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */


use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use EZimuel\PHPSecureSession;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\NestedTree\NestedTree;
use voku\helper\AntiXSS;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/webauthn_login.functions.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');
$antiXss = new AntiXSS();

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
    // This datatable feeds the Users administration page: gate it on that page. 'items' is held
    // by every authenticated user, who then listed the accounts administrated by their roles
    // (GHSA-5cwc-6hfp-2mr7, same class as GHSA-qhff-v9qj-75wc on users.logs.datatable.php).
    $checkUserAccess->userAccessPage('users') === false ||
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

// Configure AntiXSS to keep double-quotes
$antiXss->removeEvilAttributes(['style', 'onclick', 'onmouseover', 'onmouseout', 'onmousedown', 'onmouseup', 'onmousemove', 'onkeydown', 'onkeyup', 'onkeypress', 'onchange', 'onblur', 'onfocus', 'onabort', 'onerror', 'onscroll']);
$antiXss->removeEvilHtmlTags(['script', 'iframe', 'embed', 'object', 'applet', 'link', 'style']);

// Load tree
$tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

// DataTables parameters. The Users page posts them: with a dozen columns the GET query string
// exceeds the URI length some reverse proxies and WAFs accept, which then answer 403 before
// PHP runs. GET is still read for any other caller.
$input = $request->isMethod('POST') ? $request->request : $request->query;

// Build FUNCTIONS list
$params = $input->all();
$rolesList = [];
$titles = DB::query('SELECT id,title FROM '.prefixTable('roles_title').' ORDER BY title ASC');
foreach ($titles as $title) {
    $rolesList[$title['id']] = ['id' => $title['id'], 'title' => $title['title']];
}

$html = '';
//Columns name
$aColumns = ['u.id', 'u.login', 'u.name', 'u.lastname', 'u.admin', 'u.read_only', 'u.gestionnaire', 'u.isAdministratedByRole', 'u.can_manage_all_users', 'u.can_create_root_folder', 'u.personal_folder', 'u.email', 'u.ga', 'fonction_id', 'u.mfa_enabled'];
// Only the 9 columns of the Users page table (app/pages/users.js.php) may be sorted. Ordering on
// a column the response never returns (email, GA secret) leaks its values through the row order.
$aSortableColumns = array_slice($aColumns, 0, 9);
$aSortTypes = ['asc', 'desc'];
//init SQL variables
$sWhere = $sOrder = $sLimit = '';

/* BUILD QUERY */
// Paging
$sLimit = '';
if (isset($params['length']) && (int) $params['length'] !== -1) {
    $start = filter_var($params['start'], FILTER_SANITIZE_NUMBER_INT);
    $length = filter_var($params['length'], FILTER_SANITIZE_NUMBER_INT);
    $sLimit = " LIMIT $start, $length";
}

// Ordering
$sOrder = '';
$order = $params['order'][0] ?? null;
if ($order && in_array($order['dir'], $aSortTypes)) {
    $sOrder = 'ORDER BY  ';
    if (isset($order['column']) && preg_match('#^(asc|desc)$#i', $order['dir'])) {
        $columnIndex = (int) filter_var($order['column'], FILTER_SANITIZE_NUMBER_INT);
        $dir = filter_var($order['dir'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (isset($aSortableColumns[$columnIndex]) === true) {
            $sOrder .= $aSortableColumns[$columnIndex] . ' ' . $dir . ', ';
        }
    }

    $sOrder = substr_replace($sOrder, '', -2);
    if ($sOrder === 'ORDER BY') {
        $sOrder = '';
    }
}

/*
   * Filtering
   * NOTE this does not match the built-in DataTables filtering which does it
   * word by word on any field. It's possible to do here, but concerned about efficiency
   * on very large tables, and MySQL's regex functionality is very limited
*/

// exclude any deleted user
$sWhere = ' WHERE u.deleted_at IS NULL AND u.id NOT IN (9999991,9999997,9999998,9999999)';

$letter = $input->filter('letter', '', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$searchValue = isset($params['search']) && isset($params['search']['value']) ? filter_var($params['search']['value'], FILTER_SANITIZE_FULL_SPECIAL_CHARS) : '';

if ($letter !== '' && $letter !== 'None') {
    $sWhere .= ' AND (';
    $sWhere .= $aColumns[1] . " LIKE '" . $letter . "%' OR ";
    $sWhere .= $aColumns[2] . " LIKE '" . $letter . "%' OR ";
    $sWhere .= $aColumns[3] . " LIKE '" . $letter . "%' ";
    $sWhere .= ')';
} elseif ($searchValue !== '') {
    $sWhere .= ' AND (';
    $sWhere .= $aColumns[1] . " LIKE '" . $searchValue . "%' OR ";
    $sWhere .= $aColumns[2] . " LIKE '" . $searchValue . "%' OR ";
    $sWhere .= $aColumns[3] . " LIKE '" . $searchValue . "%' ";
    $sWhere .= ')';
}

// Build the clean roles array once — used both in the SQL filter and in the PHP loop check
// so that both layers apply the exact same set of role IDs.
$arrUserRoles = array_values(array_filter($session->get('user-roles_array') ?? []));

// Restrict the query for Manager (non-admin, non-HR-manager) users:
// only show users whose administration role matches one of the manager's own roles.
if ((int) $session->get('user-admin') === 0
    && (int) $session->get('user-can_manage_all_users') === 0
) {
    if (count($arrUserRoles) > 0) {
        $sWhere .= ' AND u.isAdministratedByRole IN ('.implode(',', $arrUserRoles).')';
    } else {
        // Manager has no assignable roles — show nothing (avoids a trailing AND that breaks the SQL).
        $sWhere .= ' AND FALSE';
    }
} elseif ((int) $session->get('user-admin') === 0) {
    // HR manager: apply the same rule as the display loop below (non-admin accounts other than
    // their own, plus accounts administrated by one of their roles), so that the counter and the
    // paging match the rows actually returned (#5533).
    $sWhere .= ' AND ((u.admin = 0 AND u.id <> ' . (int) $session->get('user-id') . ')'
        . (count($arrUserRoles) > 0
            ? ' OR u.isAdministratedByRole IN (' . implode(',', array_map('intval', $arrUserRoles)) . ')'
            : '')
        . ')';
}

// Base query (no direct JOIN - aggregation done via subqueries for MySQL ONLY_FULL_GROUP_BY compatibility)
$baseQuery = 'FROM '.prefixTable('users').' AS u';

// Count total records
$rows = DB::query(
    'SELECT u.id '.$baseQuery.$sWhere
);
$iTotal = count($rows);

// If the saved pagination offset (stateSave) is beyond the total available rows,
// reset to page 0 so the user sees results instead of an empty list.
if (isset($start) && $iTotal > 0 && (int) $start >= $iTotal) {
    $start = 0;
    $pageLength = isset($length) ? (int) $length : (int) ($params['length'] ?? 25);
    $sLimit = ' LIMIT 0, ' . $pageLength;
}

// Get paginated data with all fields
$rows = DB::query(
    'SELECT u.*,
        agg_roles.fonction_id,
        agg_roles.roles_from_ad_groups
    '.$baseQuery.'
    LEFT JOIN (
        SELECT user_id,
            GROUP_CONCAT(DISTINCT CASE WHEN source = "manual" THEN role_id END ORDER BY role_id SEPARATOR ";") AS fonction_id,
            GROUP_CONCAT(DISTINCT CASE WHEN source IN ("ad", "oauth2") THEN role_id END ORDER BY role_id SEPARATOR ";") AS roles_from_ad_groups
        FROM '.prefixTable('users_roles').'
        GROUP BY user_id
    ) agg_roles ON agg_roles.user_id = u.id '.
    $sWhere.' '.
    $sOrder.
    $sLimit
);


// Output
$sOutput = '{';
$sOutput .= '"sEcho": '.(int) $input->filter('draw', FILTER_SANITIZE_NUMBER_INT).', ';
$sOutput .= '"iTotalRecords": '.$iTotal.', ';
$sOutput .= '"iTotalDisplayRecords": '.$iTotal.', ';
$sOutput .= '"aaData": ';
if (DB::count() > 0) {
    $sOutput .= '[';
} else {
    $sOutput .= '';
}

// Sign-in passkeys of the listed accounts, counted in one query for the whole page
$passkeyCounts = webauthnLoginMode($SETTINGS) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED
    ? webauthnLoginCountsByUser(array_column($rows, 'id'), webauthnLoginRpId($SETTINGS))
    : [];

foreach ($rows as $record) {
    //Show user only if can be administrated by the adapted Roles manager
    // Uses $arrUserRoles (filtered, consistent with the SQL WHERE clause) instead of the
    // raw session value, which may contain empty strings that cause in_array mismatches.
    if ((int) $session->get('user-admin') === 1
        || in_array($record['isAdministratedByRole'], $arrUserRoles)
        || ((int) $session->get('user-can_manage_all_users') === 1 && (int) $record['admin'] === 0 && (int) $record['id'] !== (int) $session->get('user-id'))
    ) {
        $showUserFolders = true;
    } else {
        $showUserFolders = false;
    }

    // Display Grid
    if ($showUserFolders === true) {
        // Get list of allowed functions
        $listAlloFcts = '';
        if ((int) $record['admin'] !== 1) {
            if (count($rolesList) > 0) {
                foreach ($rolesList as $fonction) {
                    if (is_null($record['fonction_id']) === false && in_array($fonction['id'], explode(';', $record['fonction_id']))) {
                        $listAlloFcts .= '<i class="fa-solid fa-angle-right mr-1"></i>'.addslashes(filter_var($fonction['title'], FILTER_SANITIZE_FULL_SPECIAL_CHARS)).'<br />';
                    } else if (is_null($record['roles_from_ad_groups']) === false && in_array($fonction['id'], explode(';', $record['roles_from_ad_groups']))) {
                        $listAlloFcts .= '<i class="fa-solid fa-angle-right mr-1"></i><i>'.addslashes(filter_var($fonction['title'], FILTER_SANITIZE_FULL_SPECIAL_CHARS)).'</i><i class="fa-solid fa-rectangle-ad ml-1 infotip" title="'.$lang->get('ad_group').'"></i><br />';
                    }
                }
            }
            if (empty($listAlloFcts)) {
                $listAlloFcts = '<i class="fas fa-exclamation-triangle text-danger infotip" title="'.$lang->get('user_alarm_no_function').'"></i>';
            }
        }

        $userDate = DB::queryFirstRow(
            'SELECT date FROM '.prefixTable('log_system ').' WHERE type = %s AND field_1 = %i',
            'user_mngt',
            $record['id']
        );

        // Check for existing lock
        $unlock_at = DB::queryFirstField(
            'SELECT MAX(unlock_at)
             FROM ' . prefixTable('auth_failures') . '
             WHERE unlock_at > %s AND source = %s AND value = %s',
            date('Y-m-d H:i:s', time()),
            'login',
            $record['login']
        );

        // Get some infos about user
        $userDisplayInfos = 
            (isset($userDate['date']) ? '<i class=\"fas fa-calendar-day infotip text-info ml-2\" title=\"'.$lang->get('creation_date').': '.date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], (int) $userDate['date']).'\"></i>' : '')
            .
            ((int) $record['last_connexion'] > 0 ? '<i class=\"far fa-clock infotip text-info ml-2\" title=\"'.$lang->get('index_last_seen').": ".
            date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], (int) $record['last_connexion']).'\"></i>' : '')
            .
            (filter_var($record['user_ip'], FILTER_VALIDATE_IP) !== false ? '<i class=\"fas fa-street-view infotip text-info ml-1\" title=\"'.$lang->get('ip').": ".($record['user_ip']).'\"></i>' : '')
            .
            (($record['auth_type'] === 'ldap' || $record['auth_type'] === 'oauth2') ? '<i class=\"far fa-address-book infotip text-warning ml-1\" title=\"'.$lang->get('managed_through_ad').'\"></i>' : '')
            .
            ((in_array($record['id'], [OTV_USER_ID, TP_USER_ID, SSH_USER_ID, API_USER_ID]) === false && (int) $record['admin'] !== 1 && ((int) $SETTINGS['duo'] === 1 || (int) $SETTINGS['google_authentication'] === 1)) ?
                ((int) $record['mfa_enabled'] === 1 ? '' : '<i class=\"fa-solid fa-fingerprint infotip ml-1\" style=\"color:Tomato\" title=\"'.$lang->get('mfa_disabled_for_user').'\"></i>') :
                ''
                )
            .
            (($unlock_at) ? '<i class=\"fas fa-solid text-red fa-lock infotip text-info ml-1\" title=\"'.$lang->get('bruteforce_unlock_at').$unlock_at.'\"></i>' : '');
        // Sign-in passkeys: how many the account holds, and whether a sign-in asks for one
        $passkeyBadge = webauthnLoginUsersBadge(
            $SETTINGS,
            (int) $record['mfa_enabled'],
            $passkeyCounts[(int) $record['id']]['passkeys'] ?? 0,
            $passkeyCounts[(int) $record['id']]['passwordless'] ?? 0
        );
        $passkeyIcon = '';
        if ($passkeyBadge !== null) {
            $passkeyTitle = $lang->get('webauthn_login_passkeys') . ': ' . $passkeyBadge['count']
                . ($passkeyBadge['passwordless'] > 0 ? ' — ' . $lang->get('webauthn_login_passwordless_badge') . ': ' . $passkeyBadge['passwordless'] : '')
                . ($passkeyBadge['asked'] === false ? ' — ' . $lang->get('webauthn_login_users_not_asked') : '');
            $passkeyIcon = '<span class=\"badge ' . ($passkeyBadge['asked'] === true ? 'badge-info' : 'badge-warning') . ' infotip ml-2\" title=\"'
                . htmlspecialchars($passkeyTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '\"><i class=\"fa-solid fa-fingerprint mr-1\"></i>' . $passkeyBadge['count'] . '</span>';
        }

        // Inactive users management icon (yellow card)
        $iumIcon = '';
        if ((int) $record['admin'] !== 1 && in_array($record['id'], [OTV_USER_ID, TP_USER_ID, SSH_USER_ID, API_USER_ID]) === false) {
            $warnedAt = (int) ($record['inactivity_warned_at'] ?? 0);
            $actionAt = (int) ($record['inactivity_action_at'] ?? 0);
            $noEmail  = (int) ($record['inactivity_no_email'] ?? 0);
            $action   = (string) ($record['inactivity_action'] ?? '');

            if ($warnedAt > 0 || $actionAt > 0 || $noEmail === 1) {
                $parts = [];
                if ($warnedAt > 0) {
                    $parts[] = sprintf(
                        $lang->get('inactive_users_mgmt_tt_user_warned_on'),
                        date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], $warnedAt)
                    );
                }
                if ($actionAt > 0) {
                    $actionLabel = $action !== '' ? $lang->get('inactive_users_mgmt_action_' . $action) : '';
                    $dateTxt = date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], $actionAt);
                    if ($actionAt <= time()) {
                        $parts[] = sprintf($lang->get('inactive_users_mgmt_tt_user_action_due_on'), $actionLabel, $dateTxt);
                    } else {
                        $parts[] = sprintf($lang->get('inactive_users_mgmt_tt_user_action_scheduled_on'), $actionLabel, $dateTxt);
                    }
                }
                if ($noEmail === 1) {
                    $parts[] = $lang->get('inactive_users_mgmt_tt_user_no_email');
                }

                $tooltip = $lang->get('inactive_users_mgmt_tt_user_prefix') . ' ' . implode(' | ', $parts);
                $iumIcon = '<i class=\"fa-solid fa-id-card infotip text-warning mr-2\" title=\"' . addslashes($tooltip) . '\"></i>';
            }
        }

        $sOutput .= '["<span data-id=\"'.$record['id'].'\" data-fullname=\"'.
            (empty($record['name']) === false ? htmlentities($record['name'], ENT_QUOTES|ENT_SUBSTITUTE|ENT_DISALLOWED) : '').' '.
            (empty($record['lastname']) === false ? htmlentities($record['lastname'], ENT_QUOTES|ENT_SUBSTITUTE|ENT_DISALLOWED) : '').
            '\" data-auth-type=\"'.$record['auth_type'].'\" data-special=\"'.$record['special'].'\" data-mfa-enabled=\"'.$record['mfa_enabled'].'\" data-otp-provided=\"'.(isset($record['otp_provided']) === true ? $record['otp_provided'] : '').'\"></span>", ';
        //col2
        $sOutput .= '"'.
            ((int) $record['disabled'] === 1 ? '<i class=\"fas fa-user-slash infotip text-danger mr-2\" title=\"'.$lang->get('account_is_locked').'\" id=\"user-disable-'.$record['id'].'\" data-disabled=\"1\"></i>'
            : '').
            $iumIcon.
            '<span data-id=\"'.$record['id'].'\" data-field=\"login\" data-html=\"true\" id=\"user-login-'.$record['id'].'\">'.addslashes(str_replace("'", '&lsquo;', $record['login'])).'</span>'.
            $userDisplayInfos.
            $passkeyIcon.
            (is_null($record['ongoing_process_id']) === false ? '<i class=\"fas fa-hourglass-half fa-beat-fade infotip text-warning ml-3\" title=\"'.$lang->get('task_in_progress_user_not_active').'\"></i>' : '').
            '" , ';
        //col3
        $sOutput .= '"<span data-id=\"'.$record['id'].'\" data-field=\"name\" data-html=\"true\">'.addslashes($record['name'] === NULL ? '' : $record['name']).'</span>", ';
        //col4
        $sOutput .= '"<span data-id=\"'.$record['id'].'\" data-field=\"lastname\" data-html=\"true\">'.addslashes($record['lastname'] === NULL ? '' : $record['lastname']).'</span>", ';
        //col5 - MANAGED BY
        $txt = '<span id=\"managedby-'.$record['id'].'\" data-id=\"'.$record['id'].'\" data-field=\"isAdministratedByRole\" data-html=\"true\">';
        $rows2 = DB::query(
            'SELECT title
            FROM '.prefixTable('roles_title')."
            WHERE id = '".$record['isAdministratedByRole']."'
            ORDER BY title ASC"
        );
        if (DB::count() > 0) {
            foreach ($rows2 as $record2) {
                $txt .= $lang->get('managers_of').' '.addslashes(str_replace("'", '&lsquo;', $record2['title'])).'<br />';
            }
        } else {
            $txt .= $lang->get('god');
        }
        $sOutput .= '"'.$txt.'</span>", ';
        //col6
        $sOutput .= '"<span data-id=\"'.$record['id'].'\" data-field=\"fonction_id\" data-html=\"true\">'.addslashes($listAlloFcts).'</span>", ';
        // Get the user maximum privilege
        if ((int) $record['admin'] === 1) {
            $sOutput .= '"<i class=\"fa-solid fa-user-cog infotip\" title=\"'.$lang->get('god').'\"></i>", ';
        } elseif ((int) $record['can_manage_all_users'] === 1) {
            $sOutput .= '"<i class=\"fa-solid fa-user-graduate infotip\" title=\"'.$lang->get('human_resources').'\"></i>", ';
        } elseif ((int) $record['gestionnaire'] === 1) {
            $sOutput .= '"<i class=\"fa-solid fa-user-tie infotip\" title=\"'.$lang->get('gestionnaire').'\"></i>", ';
        } elseif ((int) $record['read_only'] === 1) {
            $sOutput .= '"<i class=\"fa-solid fa-book-reader infotip\" title=\"'.$lang->get('read_only_account').'\"></i>", ';
        } else {
            $sOutput .= '"<i class=\"fa-solid fa-user infotip\" title=\"'.$lang->get('user').'\"></i>", ';
        }
        //col12
        if ((int) $record['can_create_root_folder'] === 1) {
            $sOutput .= '"<i class=\"fa-solid fa-toggle-on text-info\"></i>", ';
        } else {
            $sOutput .= '"<i class=\"fa-solid fa-toggle-off\"></i>", ';
        }

        //col13
        if ((int) $record['personal_folder'] === 1) {
            $sOutput .= '"<i class=\"fa-solid fa-toggle-on text-info\"></i>"';
        } else {
            $sOutput .= '"<i class=\"fa-solid fa-toggle-off\"></i>"';
        }

        //Finish the line
        $sOutput .= '],';
    }
}

if (count($rows) > 0) {
    if (strrchr($sOutput, '[') !== '[') {
        $sOutput = substr_replace($sOutput, '', -1);
    }
    $sOutput .= ']';
} else {
    $sOutput .= '[]';
}

echo ($sOutput).'}';
