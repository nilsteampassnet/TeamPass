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
 * Requests of the pages of the accounts, of the rights, of the reviews, of the trash and of the connections for those who manage people without being administrators
 * (app/core/people_v2.php). A short list of what the control centre can do: the types have the same names and the
 * same answers, and the functions check the scope of the caller for every account.
 *
 * @file      crew.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\SessionManager\SessionManager;

require_once 'main.functions.php';
require_once __DIR__ . '/pilot.functions.php';

loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');
$SETTINGS = pilotSettings();

$checkUserAccess = new PerformChecks(
    dataSanitizer(
        ['type' => htmlspecialchars((string) $request->request->get('type', ''))],
        ['type' => 'trim|escape'],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
echo $checkUserAccess->caseHandler();
$isHr = (int) $session->get('user-can_manage_all_users') === 1;
if ($checkUserAccess->userAccessPage('users') === false
    || $checkUserAccess->checkSession() === false
    // The administrators have the control centre
    || (int) $session->get('user-admin') === 1
    || ((int) $session->get('user-manager') !== 1 && $isHr === false)
) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

$refuse = static function (string $key) use ($lang): never {
    echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get($key)], 'encode');
    exit;
};
if (hash_equals((string) $session->get('key'), (string) $request->request->get('key', '')) === false) {
    $refuse('key_is_not_correct');
}
if (pilotIsInstalled() === false) {
    $refuse('pilot_not_installed');
}

$data = (string) $request->request->get('data', '');
$data = $data === '' ? [] : prepareExchangedData($data, 'decode');
$data = is_array($data) === true ? $data : [];
$type = (string) $request->request->get('type', '');
$userId = (int) $session->get('user-id');
$userLogin = (string) $session->get('user-login');
$id = (int) ($data['id'] ?? 0);
$ids = pilotIds($data['ids'] ?? null);
$more = [];

// The rights follow the roles and the folders the reader has now, not the ones of their sign-in
if (($type === 'pilot_rights' || ($type === 'pilot_view' && ($data['view'] ?? '') === 'rights')) && refreshUserFolderPermissionScope($SETTINGS) === false) {
    $refuse('error_not_allowed_to');
}
if ((int) $session->get('user-read_only') === 1 && in_array($type, ['pilot_view', 'pilot_account', 'pilot_access', 'pilot_known', 'pilot_log'], true) === false) {
    $refuse('error_not_allowed_to');
}

switch ($type) {
    case 'pilot_view':
        break;

    case 'pilot_access':
        $more['access'] = pilotAccess($SETTINGS);
        break;

    case 'pilot_account':
        $read = pilotAccountSheet($id, $SETTINGS);
        if ($read['refusal'] !== '') {
            $refuse($read['refusal']);
        }
        $more['sheet'] = $read['sheet'];
        break;

    case 'pilot_known':
        $read = pilotKnownBy($id, $SETTINGS);
        if ($read['refusal'] !== '') {
            $refuse($read['refusal']);
        }
        $more['known'] = $read['known'];
        break;

    case 'pilot_people':
        $done = pilotChangePeople($ids, $data, $userId, $userLogin, $SETTINGS);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        break;

    case 'pilot_accounts':
        $do = is_string($data['do'] ?? null) ? $data['do'] : '';
        if (pilotCrewMay($do, $isHr) === false || $ids === []) {
            $refuse('error_not_allowed_to');
        }
        // Out of the trash, an account is brought back by an administrator
        $trashed = DB::queryFirstColumn('SELECT id FROM ' . prefixTable('users') . ' WHERE id IN %li AND deleted_at IS NOT NULL', $ids);
        foreach ($ids as $account) {
            if ($trashed !== [] || callerMayManageUser($account) === false) {
                $refuse('error_not_allowed_to');
            }
        }
        // What somebody knows is marked by those who may read it
        $done = pilotChangeAccounts($ids, $do, ['on' => $data['on'] ?? false, 'mark' => $isHr && ($data['mark'] ?? false) === true], $userId, $userLogin, $SETTINGS);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $more['marked'] = $done['marked'];
        break;

    case 'pilot_leave':
        if (callerMayManageUser($id) === false) {
            $refuse('error_not_allowed_to');
        }
        $refusal = pilotDisconnect($id, $userId, $userLogin, $SETTINGS);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        break;

    case 'pilot_free_item':
        if (pilotCrewItems([$id], $SETTINGS) === []) {
            $refuse('error_not_allowed_to');
        }
        $refusal = pilotFreeItem($id, $userId, $userLogin, $SETTINGS);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        break;

    case 'pilot_rights':
        // Through one of their roles, somebody would give themselves more on a folder they can only read
        $writable = array_diff(callerGrantableFolderIds(), rolesScopeNormalizeIds((array) $session->get('user-read_only_folders')));
        $done = pilotChangeRights($data['cells'] ?? null, $userId, $userLogin, $SETTINGS, ['roles' => callerGrantableRoleIds(), 'folders' => $writable]);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        break;

    case 'pilot_log':
        // What they may read comes from the server, whatever is asked
        $asked = ['own' => pilotCrewLogScope($SETTINGS)] + pilotLogAsked($data, time());
        if (($data['write'] ?? false) !== true) {
            $more['log'] = pilotLog($asked, $SETTINGS, $lang);
            break;
        }
        $more['file'] = pilotLogFile($asked, $SETTINGS, $lang);
        logEvents($SETTINGS, 'admin_action', 'pilot_log_written', (string) $userId, $userLogin, date('Y-m-d', $asked['from']) . ', ' . date('Y-m-d', $asked['to'] - 1));
        break;

    case 'pilot_leaver':
        if (pilotMayPrepareDeparture($id) === false) {
            $refuse('error_not_allowed_to');
        }
        $more['marked'] = pilotLeaverMarked($id, $userId, $userLogin, $SETTINGS, isset($data['items']) ? pilotIds($data['items']) : null);
        break;

    default:
        $refuse('error_not_allowed_to');
}

if (in_array($type, ['pilot_account', 'pilot_access', 'pilot_known', 'pilot_log'], true) === false) {
    $more['view'] = match (in_array($type, ['pilot_view', 'pilot_leave', 'pilot_free_item', 'pilot_rights'], true) ? $data['view'] ?? '' : '') {
        'reviews' => pilotCrewReviews($SETTINGS, $lang),
        'trash' => pilotCrewTrash(),
        'now' => pilotCrewNow($SETTINGS, $lang),
        'logs' => pilotCrewLogs($SETTINGS, $lang),
        'rights' => pilotCrewRights($SETTINGS),
        default => pilotCrewPage($SETTINGS),
    };
}
// The journal, and what it undoes, belong to the administrators
echo (string) prepareExchangedData(['error' => false, 'batch' => null] + $more, 'encode');
