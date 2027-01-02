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
 * Pages of the control centre that settle something: the accounts, the rights on the folders. Every change
 * goes to the journal of the settings and can be undone from there.
 *
 * @file      pilot_pages.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/folder_list_logic.php';
require_once __DIR__ . '/pilot_pages_logic.php';
require_once __DIR__ . '/pilot_doors.functions.php';
require_once __DIR__ . '/pilot_server.functions.php';
require_once __DIR__ . '/pilot_keys.functions.php';
require_once __DIR__ . '/pilot_proof.functions.php';
require_once __DIR__ . '/pilot_usage.functions.php';
require_once __DIR__ . '/pilot_shape.functions.php';
require_once __DIR__ . '/role_access_logic.php';
require_once __DIR__ . '/leaver.functions.php';
require_once __DIR__ . '/pilot_people.functions.php';

/** Fields of the journal written by these pages: a list of values by account, by role and folder, by address or by group. */
const PILOT_LISTS = ['@people_card', '@people_roles', '@people_state', '@people_factor', '@people_shared', '@people_cap', '@people_api', '@people_api_rights', '@rights', '@network', '@ldap_groups', '@people_lapr'];
/** The ones pilot_doors.functions.php reads and writes. */
const PILOT_DOORS = ['@people_api', '@people_api_rights', '@people_lapr', '@network', '@ldap_groups'];

/**
 * Roles of the instance.
 *
 * @return array<int, array<string, mixed>> In alphabetical order, with the numbers of accounts that hold each one and that it manages
 */
function pilotRoleSheets(): array
{
    $held = [];
    foreach (DB::query(
        'SELECT r.role_id, COUNT(DISTINCT r.user_id) AS people FROM ' . prefixTable('users_roles') . ' AS r
        INNER JOIN ' . prefixTable('users') . ' AS u ON u.id = r.user_id
        WHERE u.disabled = 0 AND u.deleted_at IS NULL AND u.admin = 0
        GROUP BY r.role_id'
    ) as $row) {
        $held[(int) $row['role_id']] = (int) $row['people'];
    }
    $managed = [];
    foreach (DB::query('SELECT isAdministratedByRole AS role_id, COUNT(*) AS people FROM ' . prefixTable('users') . ' WHERE deleted_at IS NULL AND isAdministratedByRole > 0 GROUP BY isAdministratedByRole') as $row) {
        $managed[(int) $row['role_id']] = (int) $row['people'];
    }
    $roles = [];
    foreach (DB::query('SELECT id, title, complexity, allow_pw_change, can_create_root_folder, allow_security_posture_fix FROM ' . prefixTable('roles_title') . ' ORDER BY title') as $row) {
        $roles[] = [
            'id' => (int) $row['id'],
            'name' => html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'people' => $held[(int) $row['id']] ?? 0,
            'manages' => $managed[(int) $row['id']] ?? 0,
            'level' => (int) $row['complexity'],
            'editAll' => (int) $row['allow_pw_change'] === 1,
            'root' => (int) $row['can_create_root_folder'] === 1,
            'fix' => (int) ($row['allow_security_posture_fix'] ?? 1) === 1,
        ];
    }

    return $roles;
}

/**
 * Accounts of the instance, the closed ones and the trash with them.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<int, array<string, mixed>>
 */
function pilotAccounts(array $SETTINGS): array
{
    $now = time();
    $roles = array_column(pilotRoleSheets(), 'name', 'id');
    $people = pilotPeople($SETTINGS, pilotUse($now), $roles, $now, true);
    $locked = array_column(pilotLocked($people), 'login');
    $byHand = [];
    foreach (DB::query('SELECT user_id, role_id FROM ' . prefixTable('users_roles') . ' WHERE source = %s', 'manual') as $row) {
        $byHand[(int) $row['user_id']][] = (int) $row['role_id'];
    }

    return array_values(array_map(static function (array $person) use ($locked, $byHand): array {
        $given = array_values(array_intersect($person['roles'], $byHand[$person['id']] ?? []));

        return array_diff_key($person, ['prints' => 1]) + [
            // Roles that come from a directory are changed there
            'given' => $given,
            'locked' => $person['state'] === 'open' && in_array(strtolower($person['login']), array_map('strtolower', $locked), true),
        ];
    }, $people));
}

/**
 * Shared folders, in the order of the tree. Personal folders stay out.
 *
 * @return array<int, array<string, mixed>>
 */
function pilotFolderSheets(): array
{
    $personal = array_flip(getPersonalFolderIdsWithDescendants());
    $levels = DB::query('SELECT intitule, valeur FROM ' . prefixTable('misc') . ' WHERE type = %s', 'complex');
    $levels = array_column($levels, 'valeur', 'intitule');
    $folders = [];
    foreach (DB::query('SELECT id, parent_id, title, nlevel, renewal_period, deletion_protected, fa_icon, fa_icon_selected FROM ' . prefixTable('nested_tree') . ' ORDER BY nleft') as $row) {
        if (isset($personal[(int) $row['id']])) {
            continue;
        }
        $folders[] = [
            'id' => (int) $row['id'],
            'parent' => (int) $row['parent_id'],
            'depth' => max(0, (int) $row['nlevel'] - 1),
            'name' => html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'level' => (int) ($levels[$row['id']] ?? 0),
            'renew' => (int) $row['renewal_period'],
            'safe' => (int) $row['deletion_protected'] === 1,
            'icon' => (string) $row['fa_icon'],
            'iconSelected' => (string) $row['fa_icon_selected'],
        ];
    }

    return $folders;
}

/**
 * Shared folders with what their own page shows besides.
 *
 * @return array<int, array<string, mixed>> The ones of pilotFolderSheets(), in the same order
 */
function pilotFolderCards(): array
{
    $held = array_column(DB::query('SELECT id_tree, COUNT(*) AS held FROM ' . prefixTable('items') . ' WHERE inactif = 0 GROUP BY id_tree'), 'held', 'id_tree');
    $more = [];
    foreach (DB::query('SELECT id, color, bloquer_creation, bloquer_modification FROM ' . prefixTable('nested_tree')) as $row) {
        $more[(int) $row['id']] = $row;
    }

    return array_map(static fn (array $folder): array => $folder + [
        // Where it really is, when the reader does not see the folder that holds it
        'place' => $folder['parent'],
        'items' => (int) ($held[$folder['id']] ?? 0),
        'color' => folderColor($more[$folder['id']]['color'] ?? ''),
        // Whether an item can be weaker than asked, when it is created and when it is modified
        'weakNew' => (int) ($more[$folder['id']]['bloquer_creation'] ?? 0) === 1,
        'weakEdit' => (int) ($more[$folder['id']]['bloquer_modification'] ?? 0) === 1,
        // Somebody who can only read it changes nothing to it
        'locked' => false,
    ], pilotFolderSheets());
}

/**
 * Active accounts and what opens folders to them.
 *
 * @param array<int, int>|null $only Accounts to keep, null for all of them
 *
 * @return array<int, array<string, mixed>>
 */
function pilotRightsPeople(?array $only = null): array
{
    $lists = ['users_groups' => [], 'users_groups_forbidden' => []];
    foreach (array_keys($lists) as $table) {
        foreach (DB::query('SELECT user_id, group_id FROM ' . prefixTable($table)) as $row) {
            $lists[$table][(int) $row['user_id']][] = (int) $row['group_id'];
        }
    }
    $held = [];
    foreach (DB::query('SELECT DISTINCT user_id, role_id FROM ' . prefixTable('users_roles')) as $row) {
        $held[(int) $row['user_id']][] = (int) $row['role_id'];
    }
    $people = [];
    foreach (DB::query(
        'SELECT id, name, lastname, login, read_only FROM ' . prefixTable('users') . '
        WHERE disabled = 0 AND deleted_at IS NULL AND admin = 0 AND id NOT IN %li ORDER BY name, lastname',
        teampassGetSystemAccountIds()
    ) as $row) {
        $id = (int) $row['id'];
        if ($only !== null && in_array($id, $only, true) === false) {
            continue;
        }
        $people[] = [
            'id' => $id,
            'name' => pilotPersonName($row),
            'roles' => $held[$id] ?? [],
            'direct' => $lists['users_groups'][$id] ?? [],
            'denied' => $lists['users_groups_forbidden'][$id] ?? [],
            'readOnly' => (int) $row['read_only'] === 1,
        ];
    }

    return $people;
}

/**
 * Rights the roles give on some folders.
 *
 * @param array<int, array<string, mixed>> $folders Folders of pilotFolderSheets()
 *
 * @return object `role:folder` => right
 */
function pilotRightsGiven(array $folders): object
{
    $known = array_flip(array_column($folders, 'id'));
    $rights = [];
    foreach (DB::query('SELECT role_id, folder_id, type FROM ' . prefixTable('roles_values')) as $row) {
        if (isset($known[(int) $row['folder_id']]) && in_array($row['type'], PILOT_RIGHTS, true)) {
            $rights[(int) $row['role_id'] . ':' . (int) $row['folder_id']] = (string) $row['type'];
        }
    }

    return (object) array_filter($rights);
}

/**
 * Strengths a folder or a role can ask for.
 *
 * @return array<int, array{id: int, name: string}>
 */
function pilotStrengths(): array
{
    defineComplexity();

    return array_values(array_map(static fn (array $level): array => ['id' => (int) $level[0], 'name' => (string) $level[1]], TP_PW_COMPLEXITY));
}

/**
 * What the page of the rights shows. The browser resolves the rights of each person itself, as
 * resolveFolderAccessTypesByFolder() does, to tell what a change would do before it is applied.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotRightsPage(array $SETTINGS, Language $lang): array
{
    $folders = pilotFolderCards();

    return [
        'folders' => $folders,
        'roles' => pilotRoleSheets(),
        'rights' => pilotRightsGiven($folders),
        'people' => pilotRightsPeople(),
        'levels' => pilotStrengths(),
        'rules' => pilotRules('rights', $SETTINGS, pilotSay($lang)),
        'can' => ['newRoot' => true, 'root' => true],
        'inherits' => (int) ($SETTINGS['subfolder_rights_as_parent'] ?? 0) === 1,
        'team' => false,
        'readOnly' => false,
    ];
}

/**
 * Values of a list of the journal as they are now.
 *
 * @param string             $field One of PILOT_LISTS
 * @param array<int, string> $keys  Accounts, or `role:folder`
 *
 * @return array<int|string, mixed> An account or a right that no longer exists is left out
 */
function pilotReadList(string $field, array $keys): array
{
    if (in_array($field, PILOT_DOORS, true)) {
        return pilotReadDoors($field, $keys);
    }
    if ($field === '@people_card') {
        return pilotReadCards($keys);
    }
    $values = [];
    if ($field === '@rights') {
        $values = array_fill_keys($keys, '');
        $roles = array_unique(array_map(static fn (string $key): int => (int) explode(':', $key)[0], $keys));
        foreach (DB::query('SELECT role_id, folder_id, type FROM ' . prefixTable('roles_values') . ' WHERE role_id IN %li', $roles ?: [0]) as $row) {
            $key = $row['role_id'] . ':' . $row['folder_id'];
            if (isset($values[$key])) {
                $values[$key] = (string) $row['type'];
            }
        }

        return $values;
    }
    foreach (DB::query('SELECT id, disabled, deleted_at, mfa_enabled, allow_concurrent_sessions, max_session_duration FROM ' . prefixTable('users') . ' WHERE id IN %li', array_map('intval', $keys) ?: [0]) as $row) {
        $values[(string) $row['id']] = match ($field) {
            '@people_roles' => array_map('intval', getUserRoles((int) $row['id'], 'manual')),
            '@people_state' => $row['deleted_at'] !== null ? 'trash' : ((int) $row['disabled'] === 1 ? 'off' : 'open'),
            '@people_shared' => (int) $row['allow_concurrent_sessions'],
            '@people_cap' => (int) $row['max_session_duration'],
            default => (int) $row['mfa_enabled'],
        };
    }

    return $values;
}

/**
 * Closes, opens, throws away or brings back an account, with the same traces as its former page
 * (manage_user_disable_status, delete_user and restore_user in users.queries.php).
 *
 * @param int                  $id       Account
 * @param string               $state    One of PILOT_ACCOUNT_STATES
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotSetAccountState(int $id, string $state, int $userId, string $login, array $SETTINGS): string
{
    $row = DB::queryFirstRow('SELECT login, disabled, deleted_at FROM ' . prefixTable('users') . ' WHERE id = %i', $id);
    if ($row === null || $id === $userId || in_array($id, teampassGetSystemAccountIds(), true) === true) {
        return $id === $userId ? 'pilot_not_yourself' : 'user_not_exists';
    }
    $now = time();
    $log = static function (string $label) use ($SETTINGS, $userId, $login, $id): void {
        logEvents($SETTINGS, 'user_mngt', $label, (string) $userId, $login, (string) $id);
    };
    if ($row['deleted_at'] !== null && $state !== 'trash') {
        $former = pilotLoginBeforeTrash((string) $row['login']);
        if (DB::queryFirstField('SELECT id FROM ' . prefixTable('users') . ' WHERE login = %s AND deleted_at IS NULL AND id != %i', $former, $id) !== null) {
            return 'pilot_login_taken';
        }
        // A fresh start for the rule of the sleeping accounts
        DB::update(prefixTable('users'), [
            'login' => $former, 'deleted_at' => null, 'disabled' => 0, 'last_connexion' => $now, 'timestamp' => $now, 'updated_at' => $now,
            'inactivity_warned_at' => null, 'inactivity_action_at' => null, 'inactivity_action' => null, 'inactivity_no_email' => 0,
        ], 'id = %i', $id);
        $log('at_restored');
        $row['disabled'] = 0;
    }
    if ($state === 'trash' && $row['deleted_at'] === null) {
        DB::update(prefixTable('users'), ['login' => $row['login'] . '_deleted_' . $now, 'deleted_at' => $now, 'disabled' => 1, 'special' => 'none'], 'id = %i', $id);
        $log('at_user_deleted');
        emitWebSocketEvent('session_expired', 'user', $id, ['reason' => 'account_deleted']);
    } elseif ($state !== 'trash' && (int) $row['disabled'] !== (int) ($state === 'off')) {
        DB::update(prefixTable('users'), ['disabled' => (int) ($state === 'off')], 'id = %i', $id);
        $log($state === 'off' ? 'at_user_locked' : 'at_user_unlocked');
        if ($state === 'off') {
            emitWebSocketEvent('session_expired', 'user', $id, ['reason' => 'account_disabled']);
        }
    }

    return '';
}

/**
 * Marks the shared passwords somebody knows as passwords to change.
 *
 * @param int                  $id       Person who leaves
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<int, int>|null $only     The only ones to mark, null for all of them
 *
 * @return int Passwords marked
 */
function pilotMarkKnown(int $id, int $userId, string $login, array $SETTINGS, ?array $only = null): int
{
    $known = array_column(leaverRiskSharedItems($id), 'item_id');
    $count = leaverRiskFlagItems($only === null ? $known : leaverRiskValidateItemIds($only, $known), $id, $userId);
    if ($count > 0) {
        logEvents($SETTINGS, 'user_mngt', 'at_leaver_items_flagged', (string) $userId, $login, (string) $id);
    }

    return $count;
}

/**
 * Writes a list of values. The caller holds the transaction.
 *
 * @param string               $field    One of PILOT_LISTS
 * @param array<string, mixed> $values   Value by account, or by `role:folder`
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotWriteList(string $field, array $values, int $userId, string $login, array $SETTINGS): string
{
    if (in_array($field, PILOT_DOORS, true)) {
        return pilotWriteDoors($field, $values, $userId);
    }
    if ($field === '@people_card') {
        return pilotWriteCards($values, $userId, $login, $SETTINGS);
    }
    if ($field === '@rights') {
        $byRole = [];
        foreach ($values as $key => $type) {
            [$role, $folder] = array_map('intval', explode(':', (string) $key));
            $byRole[$role][$folder] = (string) $type;
        }
        foreach ($byRole as $role => $folders) {
            DB::delete(prefixTable('roles_values'), 'role_id = %i AND folder_id IN %li', $role, array_keys($folders));
            $rows = [];
            foreach (array_filter($folders) as $folder => $type) {
                $rows[] = ['role_id' => $role, 'folder_id' => $folder, 'type' => $type];
            }
            if ($rows !== []) {
                DB::insert(prefixTable('roles_values'), $rows);
            }
            logEvents($SETTINGS, 'admin_action', 'pilot_rights_changed', (string) $userId, $login, 'role_id=' . $role . '; folders=' . count($folders));
        }
        $touched = array_map('intval', DB::queryFirstColumn('SELECT DISTINCT user_id FROM ' . prefixTable('users_roles') . ' WHERE role_id IN %li', array_keys($byRole) ?: [0]));
        invalidateCacheForFolderUsers(0, $touched);
        foreach (array_diff($touched, [$userId]) as $id) {
            emitWebSocketEvent('folder_permission_changed', 'user', $id, ['folders' => array_values(array_unique(array_merge(...array_map('array_keys', array_values($byRole)))))]);
        }

        return '';
    }
    foreach ($values as $id => $value) {
        $id = (int) $id;
        if ($field === '@people_state') {
            $refusal = pilotSetAccountState($id, (string) $value, $userId, $login, $SETTINGS);
            if ($refusal !== '') {
                return $refusal;
            }
        } elseif ($field === '@people_roles') {
            setUserRoles($id, array_map('intval', (array) $value), 'manual');
            logEvents($SETTINGS, 'user_mngt', 'pilot_roles_changed', (string) $userId, $login, (string) $id);
            emitWebSocketEvent('folder_permission_changed', 'user', $id, ['reason' => 'roles_changed']);
        } elseif ($field === '@people_shared') {
            $refusal = pilotSetSharedAccount($id, (int) $value === 1, $userId, $login, $SETTINGS);
            if ($refusal !== '') {
                return $refusal;
            }
        } elseif ($field === '@people_cap') {
            $minutes = webSessionCapAsked((int) $value, (int) ($SETTINGS['maximum_session_expiration_time'] ?? 60));
            DB::update(prefixTable('users'), ['max_session_duration' => $minutes === 0 ? null : $minutes], 'id = %i', $id);
            logEvents($SETTINGS, 'user_mngt', 'pilot_session_cap_changed', (string) $userId, $login, (string) $id);
        } else {
            DB::update(prefixTable('users'), ['mfa_enabled' => (int) $value], 'id = %i', $id);
            logEvents($SETTINGS, 'user_mngt', 'pilot_factor_changed', (string) $userId, $login, (string) $id);
        }
    }
    if ($field === '@people_roles') {
        invalidateUserFolderCache(array_map('intval', array_keys($values)));
    }

    return '';
}

/**
 * Changes accounts together.
 *
 * @param array<int, int>      $ids      Accounts
 * @param string               $do       'roles', 'factor', 'shared', 'cap', 'api', 'rights', 'lapr', 'unlock', or one of PILOT_ACCOUNT_STATES
 * @param array<string, mixed> $data     `add` and `remove` for the roles, `on` for the second factor, the shared account, the API and the Linux accounts, `minutes` for
 *                                       the longest session, `rights` on the API, `mark` to mark
 *                                       the passwords known by the people who leave
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, batch: string|null, marked: int}
 */
function pilotChangeAccounts(array $ids, string $do, array $data, int $userId, string $login, array $SETTINGS): array
{
    $refuse = static fn (string $key): array => ['refusal' => $key, 'batch' => null, 'marked' => 0];
    $ids = array_values(array_diff($ids, teampassGetSystemAccountIds()));
    $field = in_array($do, PILOT_ACCOUNT_STATES, true) ? '@people_state' : ['roles' => '@people_roles', 'factor' => '@people_factor', 'shared' => '@people_shared', 'cap' => '@people_cap', 'api' => '@people_api', 'rights' => '@people_api_rights', 'lapr' => '@people_lapr'][$do] ?? '';
    $batch = bin2hex(random_bytes(16));
    if ($do === 'unlock') {
        $logins = $ids === [] ? [] : DB::queryFirstColumn('SELECT login FROM ' . prefixTable('users') . ' WHERE id IN %li', $ids);
        foreach ($logins as $account) {
            DB::delete(prefixTable('auth_failures'), 'source = %s AND value = %s', 'login', $account);
            logEvents($SETTINGS, 'admin_action', 'authentication_lockout_removed', (string) $userId, $login, 'source=login; value=' . $account . '; deleted=' . (int) DB::affectedRows());
        }
        if ($logins === []) {
            return $refuse('user_not_exists');
        }
        pilotJournal($batch, $userId, 'pilot', 'accounts', '@unlock', '', implode(', ', $logins));

        return ['refusal' => '', 'batch' => null, 'marked' => 0];
    }
    $before = $field === '' || $ids === [] ? [] : pilotReadList($field, array_map('strval', $ids));
    if ($before === []) {
        return $refuse($field === '' ? 'error_not_allowed_to' : 'user_not_exists');
    }
    $known = array_map('intval', DB::queryFirstColumn('SELECT id FROM ' . prefixTable('roles_title')));
    $add = array_intersect(pilotIds($data['add'] ?? []), $known);
    $remove = pilotIds($data['remove'] ?? []);
    $after = array_map(static fn (mixed $value): mixed => match ($field) {
        '@people_roles' => pilotRolesAfter($value, $add, $remove),
        '@people_state' => $do,
        '@people_api_rights' => pilotApiRightsAfter((string) $value, $data['rights'] ?? null),
        '@people_cap' => webSessionCapAsked((int) ($data['minutes'] ?? 0), (int) ($SETTINGS['maximum_session_expiration_time'] ?? 60)),
        default => (int) (($data['on'] ?? false) === true),
    }, $before);
    $after = array_filter($after, static fn (mixed $value, int|string $id): bool => $value !== $before[$id], ARRAY_FILTER_USE_BOTH);
    $before = array_intersect_key($before, $after);
    // What the rules of the page say for every account that closes, also done when it is asked for
    $marks = (int) ($SETTINGS['leaver_risk_enabled'] ?? 0) === 1
        && (($data['mark'] ?? false) === true || ($do === 'off' && (int) ($SETTINGS['leaver_risk_auto_flag'] ?? 0) === 1));
    $marked = 0;
    DB::startTransaction();
    try {
        $refusal = pilotWriteList($field, $after, $userId, $login, $SETTINGS);
        if ($refusal !== '') {
            DB::rollback();
            return $refuse($refusal);
        }
        if ($marks && $field === '@people_state' && $do !== 'open') {
            foreach ($ids as $id) {
                $marked += pilotMarkKnown($id, $userId, $login, $SETTINGS);
            }
        }
        if ($after !== []) {
            pilotJournal($batch, $userId, 'pilot', 'accounts', $field, (string) json_encode($before), (string) json_encode($after));
        }
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }

    return ['refusal' => '', 'batch' => $after === [] ? null : $batch, 'marked' => $marked];
}

/**
 * Marks what somebody knows, without touching the account.
 *
 * @param int                  $id       Person who leaves
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<int, int>|null $only     The only ones to mark, null for all of them
 *
 * @return int Passwords marked
 */
function pilotLeaverMarked(int $id, int $userId, string $login, array $SETTINGS, ?array $only = null): int
{
    $count = (int) ($SETTINGS['leaver_risk_enabled'] ?? 0) === 1 ? pilotMarkKnown($id, $userId, $login, $SETTINGS, $only) : 0;
    if ($count > 0) {
        pilotJournal(bin2hex(random_bytes(16)), $userId, 'pilot', 'accounts', '@leaver', '', (string) $count);
    }

    return $count;
}

/**
 * Changes rights of roles on folders, together.
 *
 * @param mixed                $asked    List of {role, folder, from, to}
 * @param int                  $userId   Who asks
 * @param string               $login    Their login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array{roles: array<int, int>, folders: array<int, int>}|null $own Limits of somebody who is not an administrator
 *
 * @return array{refusal: string, batch: string|null}
 */
function pilotChangeRights(mixed $asked, int $userId, string $login, array $SETTINGS, ?array $own = null): array
{
    $roles = array_map('intval', DB::queryFirstColumn('SELECT id FROM ' . prefixTable('roles_title')));
    $folders = array_column(pilotFolderSheets(), 'id');
    $rights = pilotRightsAsked(
        $asked,
        $own === null ? $roles : array_intersect($roles, $own['roles']),
        $own === null ? $folders : array_intersect($folders, $own['folders'])
    );
    if ($rights === null) {
        return ['refusal' => 'pilot_settled_meanwhile', 'batch' => null];
    }
    // Through one of their roles, somebody would give it to themselves
    if ($own !== null && pilotRightsExceed($rights['after'], 'callerFolderIdsBelowRight')) {
        return ['refusal' => 'pilot_right_beyond', 'batch' => null];
    }
    $batch = bin2hex(random_bytes(16));
    DB::startTransaction();
    try {
        // Somebody else may have painted the same cells meanwhile
        if (pilotReadList('@rights', array_keys($rights['before'])) !== $rights['before']) {
            DB::rollback();
            return ['refusal' => 'pilot_settled_meanwhile', 'batch' => null];
        }
        pilotWriteList('@rights', $rights['after'], $userId, $login, $SETTINGS);
        pilotJournal($batch, $userId, 'pilot', 'rights', '@rights', (string) json_encode($rights['before']), (string) json_encode($rights['after']));
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }

    return ['refusal' => '', 'batch' => $batch];
}

/**
 * A list of the journal, in words.
 *
 * @param array<string, mixed>                                 $row   Line of the journal
 * @param array<int, string>                                   $roles Titles of the roles
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array{name: string, from: string, to: string}
 */
function pilotReadableList(array $row, array $roles, callable $say): array
{
    $field = (string) $row['field'];
    if ($field === '@network' || $field === '@ldap_groups') {
        return pilotReadableDoors($row, $roles, $say);
    }
    $before = (array) json_decode((string) $row['old_value'], true);
    $after = (array) json_decode((string) $row['new_value'], true);
    $title = static fn (int $id): string => $roles[$id] ?? '#' . $id;
    if ($field === '@rights') {
        $first = (string) array_key_first($after);
        [$role, $folder] = array_map('intval', explode(':', $first . ':0'));
        $name = DB::queryFirstField('SELECT title FROM ' . prefixTable('nested_tree') . ' WHERE id = %i', $folder);
        $name = $name === null ? '#' . $folder : html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $word = static fn (mixed $type): string => $say('pilot_right_' . (strtolower((string) $type) ?: 'none'));

        return count($after) === 1
            ? ['name' => $say('pilot_change_right', ['role' => $title($role), 'folder' => $name]), 'from' => $word($before[$first] ?? ''), 'to' => $word($after[$first])]
            : ['name' => pilotCount(count($after), 'pilot_change_rights', $say), 'from' => '', 'to' => $say('pilot_change_rights_first', ['role' => $title($role), 'folder' => $name, 'right' => $word($after[$first])])];
    }
    $people = array_map(pilotPersonName(...), DB::query('SELECT name, lastname, login FROM ' . prefixTable('users') . ' WHERE id IN %li LIMIT 3', array_map('intval', array_keys($after)) ?: [0]));
    $who = count($after) > 3 ? pilotCount(count($after), 'pilot_people', $say) : implode(', ', $people);
    if ($field === '@people_card') {
        return ['name' => $say('pilot_change_people_card', ['who' => $who]), 'from' => pilotReadableCards($before, $roles, $say), 'to' => pilotReadableCards($after, $roles, $say)];
    }
    $word = static fn (mixed $value): string => match ($field) {
        '@people_roles' => $value === [] ? $say('pilot_no_role') : implode(', ', array_map($title, array_map('intval', (array) $value))),
        '@people_state' => $say('pilot_account_' . $value),
        '@people_api_rights' => pilotReadableApiRights((string) $value, $say),
        '@people_api', '@people_lapr' => $say((int) $value === 1 ? 'pilot_api_on' : 'pilot_api_off'),
        '@people_shared' => $say((int) $value === 1 ? 'pilot_shared_on' : 'pilot_shared_off'),
        '@people_cap' => (int) $value === 0 ? $say('pilot_session_cap_none') : $say('pilot_session_cap_minutes', ['n' => (int) $value]),
        default => $say((int) $value === 1 ? 'pilot_factor_on' : 'pilot_factor_off'),
    };
    // Several people may start from different places: only what they have in common is told
    $common = static fn (array $values): string => count(array_unique(array_map('serialize', $values))) === 1 ? $word(reset($values)) : '';

    return ['name' => $say('pilot_change_' . substr($field, 1), ['who' => $who]), 'from' => $common($before), 'to' => $common($after)];
}

/**
 * Writes the rules of a page.
 *
 * @param string               $page       Key of PILOT_RULES
 * @param mixed                $asked      Rules changed, from the browser
 * @param int                  $userId     Administrator
 * @param array<string, mixed> $SETTINGS   TeamPass settings
 * @param Language             $lang       Language
 * @param bool                 $confirmMfa Administrator acknowledged the MFA warning
 *
 * @return array{refusal: string, batch: string|null}
 */
function pilotApplyRules(string $page, mixed $asked, int $userId, array $SETTINGS, Language $lang, bool $confirmMfa = false): array
{
    $settings = pilotRuleSettings($page, pilotRules($page, pilotWithLists($page, $SETTINGS), pilotSay($lang)), $asked);
    if ($settings === null || $settings === []) {
        return ['refusal' => 'pilot_settled_meanwhile', 'batch' => null];
    }
    if (($settings['device_pairing_enabled'] ?? '') === '1' && pilotCanPair($SETTINGS) === false) {
        return ['refusal' => 'device_pairing_upgrade_needed', 'batch' => null];
    }
    if (($settings['api'] ?? '') === '1' && trim((string) ($SETTINGS['browser_extension_fqdn'] ?? '')) === '') {
        // The extension needs a name for this server, as in save_api_status (admin.queries.php)
        $settings['browser_extension_fqdn'] = pilotServerNameOf((string) ($SETTINGS['cpassman_url'] ?? ''));
    }
    $refusal = pilotServerRefusal($settings, $SETTINGS);
    if ($refusal !== '') {
        return ['refusal' => $refusal, 'batch' => null];
    }
    // A choice that writes several settings may leave some of them as they are
    $settings = array_filter($settings, static fn (string $value, string $field): bool => $value !== pilotStoredSetting($field), ARRAY_FILTER_USE_BOTH);
    if ($settings === []) {
        return ['refusal' => 'pilot_settled_meanwhile', 'batch' => null];
    }
    $batch = pilotApplySteps([$page => ['id' => $page, 'settings' => $settings]], [], $userId, $page, $confirmMfa, $refusal);

    return ['refusal' => $refusal, 'batch' => $batch === '' ? null : $batch];
}
