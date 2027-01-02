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
 * People of the page of the accounts: their card, what they open and know, and the changes made to several of
 * them at once. Used by the administrators and by the people who manage others: the scope of the caller is
 * checked here, whatever the page.
 *
 * @file      pilot_people.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;
use TeampassClasses\OAuth2Controller\OAuth2Controller;
use TeampassClasses\SessionManager\SessionManager;

require_once __DIR__ . '/pilot_people_logic.php';
require_once __DIR__ . '/pilot_pages.functions.php';
require_once __DIR__ . '/emails_transport_logic.php';

/**
 * Accounts, with everything the page of the accounts tells about them.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<int, array<string, mixed>>
 */
function pilotPeopleSheets(array $SETTINGS): array
{
    $folders = ['users_groups' => [], 'users_groups_forbidden' => []];
    foreach (array_keys($folders) as $table) {
        foreach (DB::query('SELECT user_id, group_id FROM ' . prefixTable($table) . ' ORDER BY group_id') as $row) {
            $folders[$table][(int) $row['user_id']][] = (int) $row['group_id'];
        }
    }
    $opens = [];
    foreach (DB::query('SELECT value, UNIX_TIMESTAMP(MAX(unlock_at)) AS at FROM ' . prefixTable('auth_failures') . ' WHERE source = %s AND unlock_at > NOW() GROUP BY value', 'login') as $row) {
        $opens[strtolower((string) $row['value'])] = (int) $row['at'];
    }
    $facts = [];
    foreach (DB::query(
        'SELECT u.id, u.name, u.lastname, u.admin, u.can_manage_all_users, u.gestionnaire, u.read_only, u.isAdministratedByRole, u.can_create_root_folder,
            u.personal_folder, u.created_at, u.last_connexion, u.user_ip, u.deleted_at, u.oauth2_identity,
            (t.increment_id IS NOT NULL) AS working
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('background_tasks') . ' AS t ON t.increment_id = u.ongoing_process_id AND COALESCE(t.finished_at, "") = ""'
    ) as $row) {
        $facts[(int) $row['id']] = $row;
    }

    return array_map(static function (array $person) use ($folders, $opens, $facts): array {
        $row = $facts[$person['id']];
        $plain = static fn (string $column): string => html_entity_decode((string) $row[$column], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $person + [
            'first' => $plain('name'),
            'last' => $plain('lastname'),
            'kind' => pilotKindOf($row),
            'by' => (int) $row['isAdministratedByRole'],
            'root' => (int) $row['can_create_root_folder'] === 1,
            'own' => (int) $row['personal_folder'] === 1,
            'created' => (int) $row['created_at'],
            'seen' => (int) $row['last_connexion'],
            'ip' => in_array((string) $row['user_ip'], ['', 'none'], true) ? '' : (string) $row['user_ip'],
            'left' => (int) $row['deleted_at'],
            'linked' => (string) $row['oauth2_identity'] !== '',
            'opensAt' => $opens[strtolower($person['login'])] ?? 0,
            'working' => (int) $row['working'] === 1,
            'direct' => $folders['users_groups'][$person['id']] ?? [],
            'denied' => $folders['users_groups_forbidden'][$person['id']] ?? [],
        ];
    }, pilotAccounts($SETTINGS));
}

/**
 * What the page of the accounts shows to an administrator.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotAccountsPage(array $SETTINGS, Language $lang): array
{
    $roles = pilotRoleSheets();
    $ids = array_column($roles, 'id');
    $ldap = (int) ($SETTINGS['ldap_mode'] ?? 0) === 1;
    $oauth = (int) ($SETTINGS['oauth2_enabled'] ?? 0) === 1;
    defineComplexity();
    require_once __DIR__ . '/ldap.functions.php';

    return [
        'people' => pilotPeopleSheets($SETTINGS),
        'roles' => $roles,
        'givable' => $ids,
        'bosses' => $ids,
        'rules' => pilotRules('accounts', $SETTINGS, pilotSay($lang)),
        'can' => ['kinds' => array_keys(PILOT_KINDS), 'root' => true, 'everyone' => true, 'close' => true, 'known' => true, 'trash' => true, 'origin' => true, 'api' => (int) ($SETTINGS['api'] ?? 0) === 1],
        'directory' => [
            'ldap' => $ldap,
            // Attribute the login is read in
            'login' => $ldap ? ldapResolveUserAttribute($SETTINGS) : '',
            'oauth' => $oauth,
            'entra' => $oauth && OAuth2Controller::isEntraEndpoint((string) ($SETTINGS['oauth2_client_endpoint'] ?? '')),
        ],
        'levels' => array_values(array_map(static fn (array $level): array => ['id' => (int) $level[0], 'name' => (string) $level[1]], TP_PW_COMPLEXITY)),
    ] + pilotPeopleSettings($SETTINGS);
}

/**
 * Settings the page of the accounts depends on.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, bool>
 */
function pilotPeopleSettings(array $SETTINGS): array
{
    return [
        'hasFactor' => pilotHasFactorMethod($SETTINGS),
        'hasCode' => (int) ($SETTINGS['google_authentication'] ?? 0) === 1,
        'ownFolder' => (int) ($SETTINGS['enable_pf_feature'] ?? 0) === 1,
        'marksLeavers' => (int) ($SETTINGS['leaver_risk_enabled'] ?? 0) === 1 && (int) ($SETTINGS['leaver_risk_auto_flag'] ?? 0) === 1,
        'noMail' => emailTransportIsConfigured($SETTINGS) === false,
    ];
}

/**
 * Accounts the caller manages without being an administrator. Same rule as callerMayManageUser(), for a list.
 *
 * @return array<int, int>
 */
function pilotCrewIds(): array
{
    $session = SessionManager::getSession();
    $people = array_map(static fn (array $row): array => [
        'id' => (int) $row['id'], 'kind' => pilotKindOf($row), 'by' => (int) $row['isAdministratedByRole'],
        'state' => (string) $row['deleted_at'] === '' ? '' : 'trash',
    ], DB::query(
        'SELECT id, admin, gestionnaire, can_manage_all_users, read_only, isAdministratedByRole, deleted_at
        FROM ' . prefixTable('users') . ' WHERE id NOT IN %li',
        teampassGetSystemAccountIds()
    ));

    return array_column(pilotCrewOf($people, (int) $session->get('user-manager') === 1, rolesScopeNormalizeIds((array) $session->get('user-roles_array'))), 'id');
}

/**
 * Items the caller manages without being an administrator: the ones of their folders, never a personal one, without
 * those restricted to others. `i` is the table of the items.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return WhereClause
 */
function pilotCrewItemsClause(array $SETTINGS): WhereClause
{
    $session = SessionManager::getSession();
    $where = new WhereClause('and');
    $folders = callerGrantableFolderIds();
    if ($folders === []) {
        $where->add('1 = 0');

        return $where;
    }
    $where->add('i.id_tree IN %li', $folders);
    // An old item may still be marked personal in a shared folder
    $where->add('i.perso = 0');
    // The card of a restricted item opens to the managers with manager_edit
    if ((int) $session->get('user-manager') !== 1 || (int) ($SETTINGS['manager_edit'] ?? 0) !== 1) {
        $where->add('%l', itemRestrictionSqlPredicate(
            (int) $session->get('user-id'),
            rolesScopeNormalizeIds((array) $session->get('user-roles_array')),
            'i',
            prefixTable('restriction_to_roles')
        ));
    }

    return $where;
}

/**
 * @param array<int, int>      $ids      Items
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<int, int> The ones the caller manages => their folder
 */
function pilotCrewItems(array $ids, array $SETTINGS): array
{
    if ($ids === []) {
        return [];
    }
    $rows = DB::query('SELECT i.id, i.id_tree FROM ' . prefixTable('items') . ' AS i WHERE i.id IN %li AND %l', $ids, pilotCrewItemsClause($SETTINGS));

    return array_map('intval', array_column($rows, 'id_tree', 'id'));
}

/**
 * What the page of the accounts shows to somebody who manages people without being an administrator.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, mixed>
 */
function pilotCrewPage(array $SETTINGS): array
{
    $session = SessionManager::getSession();
    $isManager = (int) $session->get('user-manager') === 1;
    $isHr = (int) $session->get('user-can_manage_all_users') === 1;
    $own = rolesScopeNormalizeIds((array) $session->get('user-roles_array'));
    $people = pilotCrewOf(pilotPeopleSheets($SETTINGS), $isManager, $own);
    $givable = callerAssignableRoleIds();
    $bosses = callerGrantableRoleIds();
    // The other roles of the instance are not theirs to know
    $told = array_merge($givable, $bosses, array_column($people, 'by'), ...array_column($people, 'roles'));

    return [
        'people' => $people,
        'roles' => array_values(array_filter(pilotRoleSheets(), static fn (array $role): bool => in_array($role['id'], $told, true))),
        'givable' => $givable,
        // Handed to a role that is not theirs, an account would leave their own list
        'bosses' => $isManager ? array_values(array_intersect($bosses, $own)) : $bosses,
        'rules' => [],
        'can' => ['kinds' => ['user', 'reader'], 'root' => false, 'everyone' => $isManager === false, 'close' => $isHr, 'known' => $isHr, 'trash' => false, 'origin' => false, 'api' => false],
        'directory' => ['ldap' => false, 'oauth' => false, 'entra' => false],
        'levels' => [],
        // They look, and change nothing
        'readOnly' => (int) $session->get('user-read_only') === 1,
    ] + pilotPeopleSettings($SETTINGS);
}

/**
 * Rights and folders, for somebody who is not an administrator: the roles they may give, the folders they open, and
 * their team. The rights of the other roles come without their names: they count in what each person opens.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, mixed> Same shape as pilotRightsPage()
 */
function pilotCrewRights(array $SETTINGS): array
{
    $session = SessionManager::getSession();
    $isReader = (int) $session->get('user-read_only') === 1;
    $readOnly = rolesScopeNormalizeIds((array) $session->get('user-read_only_folders'));
    $folders = array_map(
        static fn (array $folder): array => ['locked' => in_array($folder['id'], $readOnly, true)] + $folder,
        pilotWithOwnRights(pilotFoldersSeen(pilotFolderCards(), callerGrantableFolderIds()))
    );
    $given = callerGrantableRoleIds();

    return [
        'folders' => $folders,
        'roles' => array_values(array_filter(pilotRoleSheets(), static fn (array $role): bool => in_array($role['id'], $given, true))),
        'rights' => pilotRightsGiven($folders),
        // They may close a folder to themselves: their own access counts too
        'people' => pilotRightsPeople(array_merge(pilotCrewIds(), [(int) $session->get('user-id')])),
        'levels' => pilotStrengths(),
        // The rule of the several roles belongs to the administrators
        'rules' => [],
        'mode' => roleAccessNormalizeMode($SETTINGS['roles_access_resolution'] ?? null),
        // Same conditions as folders.queries.php: creating at the root is a right of its own, moving there is not
        'can' => [
            'newRoot' => $isReader === false && (int) $session->get('user-can_create_root_folder') === 1,
            'root' => $isReader === false && folderListUserCanUseRoot(0, (int) $session->get('user-manager'), (int) $session->get('user-can_create_root_folder')),
        ],
        'inherits' => (int) ($SETTINGS['subfolder_rights_as_parent'] ?? 0) === 1,
        'team' => true,
        'readOnly' => $isReader,
    ];
}

/**
 * Adds to each folder the right its reader has in it, as callerFolderIdsBelowRight() resolves it: they give no more.
 *
 * @param array<int, array<string, mixed>> $folders Folders
 *
 * @return array<int, array<string, mixed>>
 */
function pilotWithOwnRights(array $folders): array
{
    $session = SessionManager::getSession();
    $own = resolveFolderAccessTypesByFolder(
        array_column($folders, 'id'),
        (array) $session->get('user-roles_array'),
        (array) $session->get('user-allowed_folders_by_definition')
    );

    return array_map(static fn (array $folder): array => ['own' => $own[$folder['id']] ?? ''] + $folder, $folders);
}

/**
 * Folders and rights of the roles: the browser resolves with them what an account opens.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{folders: array<int, array<string, mixed>>, rights: object, mode: string}
 */
function pilotAccess(array $SETTINGS): array
{
    $isAdmin = (int) SessionManager::getSession()->get('user-admin') === 1;
    $folders = array_map(
        static fn (array $folder): array => array_intersect_key($folder, ['id' => 1, 'parent' => 1, 'depth' => 1, 'name' => 1]),
        pilotFolderSheets()
    );
    if ($isAdmin === false) {
        // The name of a folder they cannot open stays unknown to them
        $folders = pilotWithOwnRights(pilotFoldersSeen($folders, callerGrantableFolderIds()));
    }

    return ['folders' => $folders, 'rights' => pilotRightsGiven($folders), 'mode' => roleAccessNormalizeMode($SETTINGS['roles_access_resolution'] ?? null)];
}

/**
 * What is read when an account is opened, and not before.
 *
 * @param int                  $userId   Account
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, sheet: array<string, mixed>}
 */
function pilotAccountSheet(int $userId, array $SETTINGS): array
{
    require_once __DIR__ . '/webauthn_login.functions.php';
    if (callerMayManageUser($userId) === false || in_array($userId, teampassGetSystemAccountIds(), true)) {
        return ['refusal' => 'error_not_allowed_to', 'sheet' => []];
    }
    $task = DB::queryFirstField('SELECT ongoing_process_id FROM ' . prefixTable('users') . ' WHERE id = %i', $userId);
    $steps = (int) $task === 0 ? null : DB::queryFirstRow(
        'SELECT COUNT(*) AS steps, SUM(s.is_in_progress = -1) AS done FROM ' . prefixTable('background_subtasks') . ' AS s
        INNER JOIN ' . prefixTable('background_tasks') . ' AS t ON t.increment_id = s.task_id
        WHERE s.task_id = %i AND COALESCE(t.finished_at, "") = ""',
        (int) $task
    );

    return ['refusal' => '', 'sheet' => [
        'keys' => $steps === null || (int) $steps['steps'] === 0 ? null : ['done' => (int) $steps['done'], 'steps' => (int) $steps['steps']],
        'passkeys' => webauthnLoginRows($userId, webauthnLoginRpId($SETTINGS)),
        // Administrators only: managers neither share an account out nor see where it is used from
        'shared' => (int) SessionManager::getSession()->get('user-admin') === 1 ? pilotSharedAccountSheet($userId, $SETTINGS) : null,
    ]];
}

/**
 * An account several people may use at once: what is decided for it, and who is signed in with it now.
 *
 * @param int                  $userId   Account
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, mixed> `rule`: the rule of the page Sign-in is on; `on`: asked for this account; `refusal`: '' or what
 *                              prevents it ('privileged', 'writes'); `cap`: own longest session in minutes, 0 for none
 */
function pilotSharedAccountSheet(int $userId, array $SETTINGS): array
{
    $row = (array) DB::queryFirstRow('SELECT max_session_duration, ' . TP_WEB_SESSION_USER_COLUMNS . ' FROM ' . prefixTable('users') . ' WHERE id = %i', $userId);
    $refusal = webSessionConcurrencyRefusalReason($row);

    return [
        'rule' => tpConcurrentWebSessionsEnabled(),
        'on' => (int) ($row['allow_concurrent_sessions'] ?? 0) === 1,
        'refusal' => ['privileged_account' => 'privileged', 'not_read_only' => 'writes'][$refusal] ?? '',
        'cap' => (int) ($row['max_session_duration'] ?? 0),
        'max' => max(1, (int) ($SETTINGS['maximum_session_expiration_time'] ?? 60)),
        'limit' => TP_WEB_SESSION_MAX_PER_ACCOUNT,
        'sessions' => array_map(static fn (array $open): array => [
            'id' => $open['id'], 'since' => $open['since'], 'seen' => $open['seen'], 'ends' => $open['ends'],
            'where' => tpWebSessionLabel($open['ip'], $open['agent']),
        ], tpWebSessionList($userId)),
    ];
}

/**
 * Lets several people sign in at once with an account, or stops it. Whoever is signed in with it is signed out:
 * the sessions opened under the former rule do not go on under the new one.
 *
 * @param int                  $id       Account
 * @param bool                 $on       Several people at once
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotSetSharedAccount(int $id, bool $on, int $userId, string $login, array $SETTINGS): string
{
    $row = DB::queryFirstRow('SELECT ' . TP_WEB_SESSION_USER_COLUMNS . ' FROM ' . prefixTable('users') . ' WHERE id = %i', $id);
    if ($row === null || in_array($id, teampassGetSystemAccountIds(), true) === true) {
        return 'user_not_exists';
    }
    if ($on === true) {
        if (tpConcurrentWebSessionsEnabled() === false) {
            return 'pilot_shared_rule_off';
        }
        $reason = webSessionConcurrencyRefusalReason($row);
        if ($reason !== '') {
            return $reason === 'privileged_account' ? 'pilot_shared_refused_privileged' : 'pilot_shared_refused_writes';
        }
    }
    if ((int) $row['allow_concurrent_sessions'] === (int) $on) {
        return '';
    }
    DB::update(
        prefixTable('users'),
        ['allow_concurrent_sessions' => (int) $on, 'key_tempo' => '', 'timestamp' => '', 'session_end' => ''],
        'id = %i',
        $id
    );
    emitWebSocketEvent('session_expired', 'user', $id, ['reason' => 'session_policy_changed']);
    logEvents($SETTINGS, 'user_mngt', $on === true ? 'pilot_shared_changed_on' : 'pilot_shared_changed_off', (string) $userId, $login, (string) $id);

    return '';
}

/**
 * Signs out one of the people signed in with a shared account, and only that one.
 *
 * @param int                  $id        Account
 * @param int                  $sessionId Session, as pilotSharedAccountSheet() lists it
 * @param int                  $userId    Administrator
 * @param string               $login     Its login, for the log
 * @param array<string, mixed> $SETTINGS  TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotCloseWebSession(int $id, int $sessionId, int $userId, string $login, array $SETTINGS): string
{
    if (in_array($id, teampassGetSystemAccountIds(), true) === true || tpWebSessionClose($id, $sessionId) === false) {
        return 'pilot_session_gone';
    }
    logEvents($SETTINGS, 'admin_action', 'pilot_session_closed', (string) $userId, $login, 'user_id=' . $id);

    return '';
}

/**
 * Shared passwords somebody knows, for those who prepare a departure.
 *
 * @param int                  $userId   Person who leaves
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, known: array<int, array<string, mixed>>|null} `known`: null when the rule that lists them is off
 */
function pilotKnownBy(int $userId, array $SETTINGS): array
{
    if (pilotMayPrepareDeparture($userId) === false) {
        return ['refusal' => 'error_not_allowed_to', 'known' => null];
    }

    return ['refusal' => '', 'known' => (int) ($SETTINGS['leaver_risk_enabled'] ?? 0) !== 1 ? null : array_map(static fn (array $item): array => [
        'id' => (int) $item['item_id'],
        'name' => html_entity_decode((string) $item['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'folder' => (int) $item['id_tree'],
        'where' => html_entity_decode((string) $item['folder_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'others' => (int) $item['other_users'],
        'changed' => (int) $item['last_pw_change'],
        'marked' => $item['display_status'] === 'pending',
    ], leaverRiskSharedItems($userId))];
}

/**
 * @param int $userId Person who leaves
 *
 * @return bool The caller may know which passwords this person knows: administrators, and those who manage everybody
 */
function pilotMayPrepareDeparture(int $userId): bool
{
    $session = SessionManager::getSession();

    return ((int) $session->get('user-admin') === 1 || (int) $session->get('user-can_manage_all_users') === 1) && callerMayManageUser($userId);
}

/**
 * Cards as they are stored.
 *
 * @param array<int, string> $keys Accounts
 *
 * @return array<int, array<string, mixed>> An account that no longer exists is left out
 */
function pilotReadCards(array $keys): array
{
    $cards = [];
    foreach (DB::query('SELECT id, ' . implode(', ', PILOT_CARD_COLUMNS) . ' FROM ' . prefixTable('users') . ' WHERE id IN %li', array_map('intval', $keys) ?: [0]) as $row) {
        $id = (int) $row['id'];
        $card = [];
        foreach (PILOT_CARD_COLUMNS as $column) {
            $card[$column] = in_array($column, PILOT_IDENTITY, true) ? (string) $row[$column] : (int) $row[$column];
        }
        $cards[$id] = $card + ['direct' => array_map('intval', getUserGroups($id)), 'denied' => array_map('intval', getUserForbiddenGroups($id))];
    }

    return $cards;
}

/**
 * Writes cards, or a part of each. The caller holds the transaction, and has checked the scope.
 *
 * @param array<int|string, array<string, mixed>> $cards    Values by account
 * @param int                                     $userId   Who writes
 * @param string                                  $login    Its login, for the log
 * @param array<string, mixed>                    $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotWriteCards(array $cards, int $userId, string $login, array $SETTINGS): string
{
    $stored = pilotReadCards(array_map('strval', array_keys($cards)));
    foreach ($cards as $id => $card) {
        $id = (int) $id;
        $before = $stored[$id] ?? null;
        if ($before === null || in_array($id, teampassGetSystemAccountIds(), true)) {
            return 'user_not_exists';
        }
        $columns = array_intersect_key($card, array_flip(PILOT_CARD_COLUMNS));
        // The one who writes stays an administrator: there is always one left
        if ($id === $userId && array_diff_assoc(array_intersect_key($columns, PILOT_KINDS['admin']), $before) !== []) {
            return 'pilot_not_your_kind';
        }
        if (isset($columns['login']) && DB::queryFirstField('SELECT id FROM ' . prefixTable('users') . ' WHERE login = %s AND deleted_at IS NULL AND id != %i', $columns['login'], $id) !== null) {
            return 'pilot_login_taken';
        }
        if ($columns !== []) {
            DB::update(prefixTable('users'), $columns + ['updated_at' => time()], 'id = %i', $id);
        }
        if (isset($card['direct'])) {
            setUserGroups($id, reconcileUserFolderSet($before['direct'], (array) $card['direct']));
        }
        if (isset($card['denied'])) {
            setUserForbiddenGroups($id, reconcileUserFolderSet($before['denied'], (array) $card['denied'], true));
        }
        if (isset($columns['email']) && $columns['email'] !== $before['email']) {
            logEvents($SETTINGS, 'user_mngt', 'at_user_email_changed:' . $before['email'], (string) $userId, $login, (string) $id);
        }
        logEvents($SETTINGS, 'user_mngt', 'pilot_card_changed', (string) $userId, $login, (string) $id);
        if ($id === $userId) {
            $session = SessionManager::getSession();
            foreach (['name' => 'user-name', 'lastname' => 'user-lastname', 'email' => 'user-email'] as $column => $name) {
                if (isset($columns[$column])) {
                    $session->set($name, $columns[$column]);
                }
            }
        } else {
            emitWebSocketEvent('folder_permission_changed', 'user', $id, ['source' => 'direct_grant']);
        }
    }
    invalidateUserFolderCache(array_map('intval', array_keys($cards)));

    return '';
}

/**
 * Changes who some accounts are and what they open, together: their card and their roles. This is also how the
 * rights of somebody are given to others.
 *
 * @param array<int, int>      $ids      Accounts
 * @param array<string, mixed> $data     `card` (see pilotCardAsked(), with `direct` and `denied`), `roles`: {set} or {add, remove}
 * @param int                  $userId   Who asks
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, batch: string|null}
 */
function pilotChangePeople(array $ids, array $data, int $userId, string $login, array $SETTINGS): array
{
    $refuse = static fn (string $key): array => ['refusal' => $key, 'batch' => null];
    $isAdmin = (int) SessionManager::getSession()->get('user-admin') === 1;
    if ($ids === [] || count($ids) > PILOT_CARDS_AT_ONCE || array_intersect($ids, teampassGetSystemAccountIds()) !== []) {
        return $refuse('error_not_allowed_to');
    }
    // All of them are checked before the first one is written
    foreach ($ids as $id) {
        if (callerMayManageUser($id) === false) {
            return $refuse('error_not_allowed_to');
        }
    }
    $asked = pilotCardAsked($data['card'] ?? [], $isAdmin);
    if ($asked['refusal'] !== '' || (count($ids) > 1 && array_intersect_key($asked['columns'], array_flip(PILOT_IDENTITY)) !== [])) {
        return $refuse($asked['refusal'] ?: 'error_not_allowed_to');
    }
    // In the trash, the login holds the date: the account is restored first
    $before = pilotReadCards(array_map('strval', $ids));
    if (count($before) !== count($ids) || (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE id IN %li AND deleted_at IS NOT NULL', $ids) > 0) {
        return $refuse('user_not_exists');
    }
    $lists = array_intersect_key(is_array($data['card'] ?? null) ? $data['card'] : [], ['direct' => 1, 'denied' => 1]);
    $shared = $lists === [] ? [] : array_column(pilotFolderSheets(), 'id');
    $bosses = isset($asked['columns']['isAdministratedByRole']) ? callerGrantableRoleIds() : [];
    $wanted = is_array($data['roles'] ?? null) ? $data['roles'] : [];
    $cards = [];
    $roles = ['before' => [], 'after' => []];
    foreach ($ids as $id) {
        $card = $asked['columns'];
        if (isset($card['isAdministratedByRole']) && $card['isAdministratedByRole'] !== $before[$id]['isAdministratedByRole']
            && $card['isAdministratedByRole'] !== 0 && in_array($card['isAdministratedByRole'], $bosses, true) === false
        ) {
            return $refuse('error_not_allowed_to');
        }
        foreach ($lists as $name => $folders) {
            $kept = $before[$id][$name];
            // A personal folder is never opened to somebody else, and what is stored about others is left alone
            $folders = array_merge(array_intersect(pilotIds($folders), $shared), array_diff($kept, $shared));
            $folders = array_map('intval', reconcileUserFolderSet($kept, $folders, $name === 'denied'));
            sort($folders);
            $card[$name] = $folders;
        }
        $cards[$id] = $card;
        if ($wanted !== []) {
            $held = array_map('intval', getUserRoles($id, 'manual'));
            $set = isset($wanted['set']) ? pilotIds($wanted['set']) : pilotRolesAfter($held, pilotIds($wanted['add'] ?? []), pilotIds($wanted['remove'] ?? []));
            // A role given by a directory is not given a second time by hand
            $outside = array_diff(array_map('intval', getUserRoles($id)), $held);
            $set = array_map('intval', reconcileManualUserRoles($id, excludeAdRolesFromSubmittedRoles($set, $outside)));
            sort($set);
            sort($held);
            if ($set !== $held) {
                $roles['before'][$id] = $held;
                $roles['after'][$id] = $set;
            }
        }
    }
    $changed = pilotCardsChanged($before, $cards);
    if ($changed['after'] === [] && $roles['after'] === []) {
        return ['refusal' => '', 'batch' => null];
    }
    $batch = bin2hex(random_bytes(16));
    DB::startTransaction();
    try {
        foreach (['@people_card' => $changed, '@people_roles' => $roles] as $field => $values) {
            if ($values['after'] === []) {
                continue;
            }
            $refusal = pilotWriteList($field, $values['after'], $userId, $login, $SETTINGS);
            if ($refusal !== '') {
                DB::rollback();
                return $refuse($refusal);
            }
            pilotJournal($batch, $userId, 'pilot', 'accounts', $field, (string) json_encode($values['before']), (string) json_encode($values['after']));
        }
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }

    return ['refusal' => '', 'batch' => $batch];
}

/**
 * A change of cards, in words.
 *
 * @param array<int|string, array<string, mixed>>             $cards Values by account
 * @param array<int, string>                                  $roles Titles of the roles
 * @param callable(string, array<string, string|int>=): string $say  Text of a language key
 *
 * @return string '' when the accounts do not have these values in common
 */
function pilotReadableCards(array $cards, array $roles, callable $say): string
{
    if (count(array_unique(array_map('serialize', $cards))) !== 1) {
        return '';
    }
    $card = reset($cards);
    $words = [];
    foreach (PILOT_IDENTITY as $column) {
        if (isset($card[$column])) {
            $words[] = html_entity_decode((string) $card[$column], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    if (array_intersect_key($card, PILOT_KINDS['admin']) !== []) {
        $words[] = $say('pilot_kind_' . pilotKindOf($card));
    }
    if (isset($card['isAdministratedByRole'])) {
        $by = (int) $card['isAdministratedByRole'];
        $words[] = $say('pilot_card_by', ['who' => $by === 0 ? $say('pilot_by_admins') : ($roles[$by] ?? '#' . $by)]);
    }
    foreach (['can_create_root_folder' => 'root', 'personal_folder' => 'own'] as $column => $name) {
        if (isset($card[$column])) {
            $words[] = $say('pilot_card_' . $name . ((int) $card[$column] === 1 ? '_yes' : '_no'));
        }
    }
    foreach (['direct', 'denied'] as $name) {
        if (isset($card[$name])) {
            $words[] = pilotCount(count((array) $card[$name]), 'pilot_card_' . $name, $say);
        }
    }

    return implode(', ', $words);
}
