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
 * Requests of the control centre of the administrators (app/core/admin_v2.php).
 *
 * @file      pilot.queries.php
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
require_once __DIR__ . '/pilot_find.functions.php';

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
if ($checkUserAccess->userAccessPage('admin') === false
    || $checkUserAccess->checkSession() === false
    || (int) $session->get('user-admin') !== 1
) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

$refuse = static function (string $key) use ($lang): never {
    echo (string) prepareExchangedData([
        'error' => true,
        'message' => $lang->get($key),
        'confirm_mfa' => $key === 'mfa_admin_confirm',
    ], 'encode');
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
$text = static fn (string $name): string => is_string($data[$name] ?? null) === true ? $data[$name] : '';
$userId = (int) $session->get('user-id');
$userLogin = (string) $session->get('user-login');
$withNames = ($data['names'] ?? false) === true;
$batch = null;
$more = [];
$withPage = true;
$confirmMfa = ($data['confirm_mfa'] ?? false) === true;
$refusal = '';

// Who does what is personal data: reading the names leaves a trace, whatever is asked with them
if ($withNames === true && (int) $session->get('pilot-names') !== 1) {
    logEvents($SETTINGS, 'admin_action', 'pilot_names_shown', (string) $userId, $userLogin);
}
$session->set('pilot-names', (int) $withNames);

switch ((string) $request->request->get('type', '')) {
    case 'pilot_get':
        break;

    case 'pilot_start':
        if (in_array($text('view'), PILOT_STARTS, true) === false) {
            $refuse('error_not_allowed_to');
        }
        pilotRemember($userId, 'start', ['id' => $text('view')]);
        break;

    case 'pilot_later':
        if (preg_match('/^[a-z]{1,20}$/', $text('id')) !== 1) {
            $refuse('error_not_allowed_to');
        }
        $later = array_filter(pilotRemembered($userId, 'later'), static fn (mixed $until): bool => (int) $until > time());
        $later[$text('id')] = time() + PILOT_LATER_DAYS * 86400;
        pilotRemember($userId, 'later', $later);
        break;

    case 'pilot_later_forget':
        pilotRemember($userId, 'later', []);
        break;

    case 'pilot_settle':
        $facts = pilotFacts($SETTINGS, $lang);
        $faders = pilotFaders($SETTINGS, $facts, pilotSay($lang));
        // What was shown may have been settled by somebody else, or by the last hour
        $decision = pilotDecisions($SETTINGS, $facts, $faders, pilotSay($lang))[$text('id')] ?? null;
        if ($decision === null) {
            $refuse('pilot_settled_meanwhile');
        }
        if (isset($decision['fader'])) {
            $steps = pilotChosenSteps($faders, [$decision['fader'] => $decision['step']]) ?? [];
            // The step shown is the one written, never another one deduced meanwhile
            if ($steps === [] || $text('step') !== $decision['step']) {
                $refuse('pilot_settled_meanwhile');
            }
            $batch = pilotApplySteps($steps, $facts, $userId, (string) $decision['id'], $confirmMfa, $refusal);
            if ($refusal !== '') {
                $refuse($refusal);
            }
        } elseif (isset($decision['do']) && ($decision['do'] !== 'block' || (int) ($SETTINGS['network_blacklist_enabled'] ?? 0) === 1)) {
            if ($text('title') !== $decision['title']) {
                $refuse('pilot_settled_meanwhile');
            }
            $batch = pilotAct((string) $decision['do'], $SETTINGS, $facts, $userId, $userLogin, $lang);
        }
        if ($batch === null) {
            $refuse('error_not_allowed_to');
        }
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, $text('id'));
        break;

    case 'pilot_bench':
        $facts = pilotFacts($SETTINGS, $lang);
        $steps = pilotChosenSteps(pilotFaders($SETTINGS, $facts, pilotSay($lang)), $data['chosen'] ?? null);
        if ($steps === null || $steps === []) {
            $refuse('pilot_settled_meanwhile');
        }
        if ($text('how') === 'watch') {
            pilotRemember(0, 'watch', [
                'at' => time(), 'until' => time() + PILOT_LATER_DAYS * 86400,
                'chosen' => array_map(static fn (array $step): string => (string) $step['id'], $steps),
            ]);
            logEvents($SETTINGS, 'admin_action', 'pilot_watched', (string) $userId, $userLogin, implode(', ', array_keys($steps)));
            break;
        }
        $batch = pilotApplySteps($steps, $facts, $userId, 'bench', $confirmMfa, $refusal);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        pilotRemember(0, 'watch', []);
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, implode(', ', array_keys($steps)));
        break;

    case 'pilot_watch_stop':
        pilotRemember(0, 'watch', []);
        break;

    case 'pilot_undo':
        if (preg_match('/^[0-9a-f]{32}$/', $text('batch')) !== 1) {
            $refuse('error_not_allowed_to');
        }
        $refusal = pilotUndo($text('batch'), $userId, $userLogin, $SETTINGS, $confirmMfa);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        logEvents($SETTINGS, 'admin_action', 'pilot_undone', (string) $userId, $userLogin);
        break;

    case 'pilot_view':
        break;

    case 'pilot_find':
        $more['findable'] = pilotFindable($SETTINGS, $lang, $userId);
        break;

    case 'pilot_account':
        $read = pilotAccountSheet((int) ($data['id'] ?? 0), $SETTINGS);
        if ($read['refusal'] !== '') {
            $refuse($read['refusal']);
        }
        $more['sheet'] = $read['sheet'];
        break;

    case 'pilot_access':
        $more['access'] = pilotAccess($SETTINGS);
        break;

    case 'pilot_known':
        $read = pilotKnownBy((int) ($data['id'] ?? 0), $SETTINGS);
        if ($read['refusal'] !== '') {
            $refuse($read['refusal']);
        }
        $more['known'] = $read['known'];
        break;

    case 'pilot_people':
        $done = pilotChangePeople(pilotIds($data['ids'] ?? null), $data, $userId, $userLogin, $SETTINGS);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        break;

    case 'pilot_accounts':
        $done = pilotChangeAccounts(pilotIds($data['ids'] ?? null), $text('do'), $data, $userId, $userLogin, $SETTINGS);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        $more['marked'] = $done['marked'];
        break;

    case 'pilot_leaver':
        $more['marked'] = pilotLeaverMarked((int) ($data['id'] ?? 0), $userId, $userLogin, $SETTINGS, isset($data['items']) ? pilotIds($data['items']) : null);
        break;

    case 'pilot_rights':
        $done = pilotChangeRights($data['cells'] ?? null, $userId, $userLogin, $SETTINGS);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        break;

    case 'pilot_sentences':
        $done = pilotApplyRules($text('view'), $data['rules'] ?? null, $userId, $SETTINGS, $lang, $confirmMfa);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, $text('view'));
        break;

    case 'pilot_fields':
        $done = pilotWriteFields($text('view'), $data['fields'] ?? null, $userId, $SETTINGS, $confirmMfa);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, $text('view'));
        break;

    case 'pilot_address':
        $done = pilotChangeAddress($text('list'), $text('ip'), $text('note'), ($data['keep'] ?? false) === true, $userId);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, $text('list') . '; ' . mb_substr($text('ip'), 0, 50));
        break;

    case 'pilot_free':
        $refusal = pilotFree($text('source'), $text('value'), $userId, $userLogin, $SETTINGS);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        break;

    case 'pilot_group':
        $role = (int) ($data['role'] ?? 0);
        if ($text('group') === '' || mb_strlen($text('group')) > 500) {
            $refuse('error_not_allowed_to');
        }
        $done = pilotChangeDoors('@ldap_groups', 'directories', [$text('group') => $role === 0 ? null : ['name' => mb_substr($text('name'), 0, 255), 'role' => $role]], $userId);
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $batch = $done['batch'];
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, 'directories');
        break;

    case 'pilot_plan':
        $settings = pilotPlanSettings(pilotPlans($SETTINGS), $data['plans'] ?? null);
        if ($settings === null || $settings === []) {
            $refuse('pilot_settled_meanwhile');
        }
        $batch = pilotApplySteps(['tasks' => ['id' => 'tasks', 'settings' => $settings]], [], $userId, 'tasks');
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, implode(', ', array_keys($settings)));
        break;

    case 'pilot_here':
        $more['here'] = pilotOthersConnected($userId);
        break;

    case 'pilot_keys_task':
        $more['task'] = pilotKeysTask();
        break;

    case 'pilot_leave':
        $refusal = pilotDisconnect((int) ($data['id'] ?? 0), $userId, $userLogin, $SETTINGS);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        break;

    case 'pilot_session_close':
        $refusal = pilotCloseWebSession((int) ($data['id'] ?? 0), (int) ($data['session'] ?? 0), $userId, $userLogin, $SETTINGS);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        break;

    case 'pilot_free_item':
        $refusal = pilotFreeItem((int) ($data['id'] ?? 0), $userId, $userLogin, $SETTINGS);
        if ($refusal !== '') {
            $refuse($refusal);
        }
        break;

    case 'pilot_try':
        if ($text('login') === '' || $text('password') === '') {
            $refuse('error_empty_data');
        }
        $more['walk'] = pilotTryLdap($text('login'), $text('password'), $SETTINGS, $lang);
        break;

    case 'pilot_log':
        $asked = pilotLogAsked($data, time());
        if (($data['write'] ?? false) !== true) {
            $more['log'] = pilotLog($asked, $SETTINGS, $lang);
            break;
        }
        $more['file'] = pilotLogFile($asked, $SETTINGS, $lang);
        logEvents($SETTINGS, 'admin_action', 'pilot_log_written', (string) $userId, $userLogin, date('Y-m-d', $asked['from']) . ', ' . date('Y-m-d', $asked['to'] - 1));
        break;

    case 'pilot_log_clean':
        $now = time();
        $asked = pilotLogToClean($data, $now);
        if ($asked === null || $asked['kind'] === 'sent') {
            $refuse('error_not_allowed_to');
        }
        $isErased = ($data['erase'] ?? false) === true;
        // Only what was counted, and seen as such, is erased
        if ($isErased && is_int($data['at'] ?? null) === false) {
            $refuse('error_not_allowed_to');
        }
        $more['cleaned'] = pilotLogClean($asked, $isErased, $SETTINGS, $lang);
        $more['at'] = $now;
        if ($isErased) {
            // What was aimed at stays known: erasing the trace of one person is not erasing an old year
            $aimed = array_filter(array_intersect_key($asked, array_flip(['kind', 'person', 'role', 'folder', 'scope', 'action', 'channel', 'term'])));
            logEvents($SETTINGS, 'admin_action', 'pilot_log_cleaned', (string) $userId, $userLogin, implode(', ', array_filter([
                date('Y-m-d H:i', $asked['from']) . ' - ' . date('Y-m-d H:i', $asked['to']), (string) array_sum($more['cleaned']),
                ...array_map(static fn (string $name, string|int $value): string => $name . ': ' . $value, array_keys($aimed), $aimed),
            ])));
        }
        $withPage = false;
        break;

    case 'pilot_usage':
        // A long log takes seconds: the other requests of the administrator do not wait for it
        $session->save();
        $more['usage'] = pilotUsage(pilotUsageAsked($data, time()), $lang);
        break;

    case 'pilot_rotations':
        $more['rotations'] = pilotRotations(pilotLogAsked($data, time()), $lang);
        break;

    case 'pilot_search':
    case 'pilot_search_keep':
        // Same switch as the reports
        if ((int) ($SETTINGS['compliance_reports_enabled'] ?? 0) !== 1) {
            $refuse('error_not_allowed_to');
        }
        if ($request->request->get('type') === 'pilot_search_keep') {
            $refusal = pilotKeepSearch($data, $userId, $SETTINGS);
            if ($refusal !== '') {
                $refuse($refusal);
            }
            break;
        }
        $asked = pilotSearchAsked($data, pilotSearchOffered($SETTINGS));
        if ($asked === null) {
            $refuse('error_not_allowed_to');
        }
        $isFile = ($data['write'] ?? false) === true;
        $more['found'] = pilotSearch($asked, $isFile, $SETTINGS, $lang);
        if ($isFile) {
            logEvents($SETTINGS, 'admin_action', 'pilot_search_written', (string) $userId, $userLogin, $asked['subject']);
        }
        break;

    case 'pilot_shape':
        $id = (int) ($data['id'] ?? 0);
        $refusal = match ($text('do')) {
            'group' => pilotWriteGroup($data, $userLogin),
            'field' => pilotWriteField($data, $userLogin),
            'order' => pilotOrderFields($id, pilotIds($data['ids'] ?? null), $userLogin),
            'drop' => pilotDropField($id, $userId, $userLogin),
            default => 'error_not_allowed_to',
        };
        if ($refusal !== '') {
            $refuse($refusal);
        }
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, 'fields');
        break;

    case 'pilot_directories':
        // A directory may be slow: the other requests of the administrator do not wait for it
        $session->save();
        $withPage = pilotAskDirectories($SETTINGS, ($data['now'] ?? false) === true ? 0 : ($text('from') === 'directories' ? PILOT_DIRECTORY_FRESH_PAGE : PILOT_DIRECTORY_FRESH));
        break;

    case 'pilot_devices':
    case 'pilot_device_remove':
        require_once __DIR__ . '/api_device_credentials.php';
        if (pilotCanPair($SETTINGS) === false) {
            $refuse('device_pairing_upgrade_needed');
        }
        try {
            if ($request->request->get('type') === 'pilot_device_remove') {
                if (apiDeviceRevokeCredential((int) ($data['person'] ?? 0), (int) ($data['id'] ?? 0), $userId) === false) {
                    $refuse('pilot_device_gone');
                }
            } else {
                $more += apiDeviceAdminList($userId, 0, (int) ($data['from'] ?? 0), $text('term'));
            }
        } catch (DevicePairingException $error) {
            $refuse('device_pairing_error_' . $error->reason);
        }
        break;

    case 'pilot_server_key':
        $more['key'] = pilotServerKey(($data['make'] ?? false) === true, $userId, $userLogin, $SETTINGS);
        break;

    case 'pilot_image':
        $done = pilotKeepImage($text('kind'), $text('image'));
        if ($done['refusal'] !== '') {
            $refuse($done['refusal']);
        }
        $more['name'] = $done['name'];
        logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $userLogin, $done['name']);
        break;

    default:
        $refuse('error_not_allowed_to');
}

$SETTINGS = pilotSettings();
// The page of a subject comes with the answer: what was just changed is already in it
$pages = [
    'accounts' => 'pilotAccountsPage', 'rights' => 'pilotRightsPage', 'directories' => 'pilotDirectoriesPage', 'signin' => 'pilotSigninPage',
    'blocks' => 'pilotBlocksPage', 'secrets' => 'pilotSecretsPage', 'api' => 'pilotApiPage',
    'health' => 'pilotHealthPage', 'tasks' => 'pilotTasksPage', 'backups' => 'pilotBackupsPage', 'emails' => 'pilotEmailsPage', 'linux' => 'pilotLinuxPage',
    'reviews' => 'pilotReviewsPage', 'usage' => 'pilotUsagePage', 'logs' => 'pilotLogsPage', 'trash' => 'pilotTrashPage',
    'sharing' => 'pilotSharingPage', 'fields' => 'pilotFieldsPage', 'identity' => 'pilotIdentityPage', 'import' => 'pilotImportPage', 'settings' => 'pilotSettingsPage',
];
// Only these pages depend on who asks: the third parameter of another one may mean something else
$personalPages = ['keys' => 'pilotKeysPage', 'reports' => 'pilotReportsPage'];
$view = $text('view');
if (isset($pages[$view])) {
    $more['view'] = $pages[$view]($SETTINGS, $lang);
} elseif (isset($personalPages[$view])) {
    $more['view'] = $personalPages[$view]($SETTINGS, $lang, $userId);
}
// A page only opened, or a sheet, changes nothing to the rest
if ($withPage && in_array((string) $request->request->get('type', ''), ['pilot_view', 'pilot_find', 'pilot_account', 'pilot_access', 'pilot_known', 'pilot_here', 'pilot_keys_task', 'pilot_try', 'pilot_log', 'pilot_usage', 'pilot_rotations', 'pilot_search', 'pilot_search_keep', 'pilot_shape', 'pilot_image', 'pilot_devices', 'pilot_device_remove', 'pilot_server_key'], true) === false) {
    $more['page'] = pilotPage($SETTINGS, $lang, $userId, $withNames);
}
echo (string) prepareExchangedData(['error' => false, 'batch' => $batch] + $more, 'encode');
