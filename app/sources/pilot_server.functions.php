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
 * Pages of the control centre that hold the server: its health, the tasks, the backups, the emails, the Linux
 * accounts. What is asked once, such as a backup, stays with the handlers of the former pages.
 *
 * @file      pilot_server.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;
use TeampassClasses\SessionManager\SessionManager;

require_once __DIR__ . '/pilot_server_logic.php';
require_once __DIR__ . '/pilot_proof_logic.php';

/** Nights shown by the page of the backups. */
const PILOT_NIGHTS = 30;
/** Lines of a list of tasks. */
const PILOT_JOBS_SHOWN = 10;

/**
 * Tells what forbids to write some settings: the ones that would stop TeamPass when the server cannot follow.
 *
 * @param array<string, string> $settings Settings about to be written
 * @param array<string, mixed>  $SETTINGS TeamPass settings
 *
 * @return string Language key, '' when nothing does
 */
function pilotServerRefusal(array $settings, array $SETTINGS): string
{
    if (($settings['redis_session_enabled'] ?? '') === '1' && in_array(pilotRedisState($SETTINGS), ['ready', 'on'], true) === false) {
        return 'pilot_rule_redis_idle';
    }
    if (($settings['aes_v2_write_enabled'] ?? '') === '1' && in_array('aes-256-gcm', openssl_get_cipher_methods(), true) === false) {
        return 'pilot_rule_gcm_idle';
    }
    if (($settings['maintenance_mode'] ?? '') === '0') {
        require_once __DIR__ . '/admin_dashboard.functions.php';
        // A maintenance held by an operation under way is not for this page to end
        return adminDashboardMaintenanceState()['lock'] === '' ? '' : 'admin_dashboard_maintenance_refused';
    }

    return '';
}

/**
 * What the page of the health shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotHealthPage(array $SETTINGS, Language $lang): array
{
    $now = time();
    $say = pilotSay($lang);
    $server = pilotServer($SETTINGS, $lang, $now);
    $sealed = getAesV2MigrationStatus();
    $all = array_sum(array_column($sealed, 'total'));
    $held = pilotHeldItems(pilotEditionLeases($now), $now, $say);

    return [
        'checks' => pilotHealthChecks([
            'server' => $server,
            'files' => teampassGetSystemHealthOverview($SETTINGS, $lang)['file_integrity'],
            'items' => teampassCorruptedItemsGetSummary(),
            'sealed' => $all === 0 ? 100 : (int) floor(array_sum(array_column($sealed, 'v2')) / $all * 100),
            'php' => PHP_VERSION,
            'version' => TP_VERSION . '.' . TP_VERSION_MINOR,
        ], $say),
        // Null when TeamPass is open, otherwise whether it can be opened again
        'pause' => $server['pause'] === null ? null : $server['pause'] === '',
        'here' => pilotConnected($now, $held),
        'held' => $held,
        'rules' => pilotRules('health', $SETTINGS + ['@redis' => (int) in_array($server['redis'], ['ready', 'on'], true), '@gcm' => (int) $server['gcm']], $say),
    ];
}

/**
 * Everybody connected, by the browser or by the API.
 *
 * @param int                              $now  Current time
 * @param array<int, array<string, mixed>> $held From pilotHeldItems(): who is editing something
 *
 * @return array<int, array{id: int, name: string, since: int, api: bool, writing: bool, me: bool}>
 */
function pilotConnected(int $now, array $held): array
{
    $here = [];
    foreach (DB::query(
        'SELECT u.id, u.name, u.lastname, u.login, u.last_connexion, u.session_end,
            (SELECT MAX(s.created_at) FROM ' . prefixTable('api_sessions') . ' AS s WHERE s.user_id = u.id AND s.revoked_at IS NULL AND s.expires_at >= %i) AS api_since
        FROM ' . prefixTable('users') . ' AS u
        WHERE u.disabled = 0 AND u.deleted_at IS NULL AND u.id NOT IN %li
        HAVING session_end > %i OR api_since IS NOT NULL
        ORDER BY name, lastname',
        $now,
        teampassGetSystemAccountIds(),
        $now
    ) as $row) {
        $isHere = (int) $row['session_end'] > $now;
        $here[] = [
            'id' => (int) $row['id'], 'name' => pilotPersonName($row), 'since' => (int) $row[$isHere ? 'last_connexion' : 'api_since'],
            'api' => $row['api_since'] !== null,
            'writing' => in_array((int) $row['id'], array_column($held, 'user'), true),
            'me' => (int) $row['id'] === (int) SessionManager::getSession()->get('user-id'),
        ];
    }

    return $here;
}

/**
 * Closes the session of somebody, as disconnect_user does (users.queries.php), and frees what was being edited.
 *
 * @param int                  $id       Account
 * @param int                  $userId   Who asks for it
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotDisconnect(int $id, int $userId, string $login, array $SETTINGS): string
{
    if ($id === $userId) {
        return 'pilot_not_yourself';
    }
    if (in_array($id, teampassGetSystemAccountIds(), true) || DB::queryFirstField('SELECT id FROM ' . prefixTable('users') . ' WHERE id = %i', $id) === null) {
        return 'user_not_exists';
    }
    DB::update(prefixTable('users'), ['timestamp' => '', 'key_tempo' => '', 'session_end' => ''], 'id = %i', $id);
    DB::delete(prefixTable('items_edition'), 'user_id = %i', $id);
    tpInvalidateUserApiSession($id);
    logEvents($SETTINGS, 'admin_action', 'pilot_disconnected', (string) $userId, $login, 'user_id=' . $id);

    return '';
}

/**
 * Editors that keep an item from being modified by somebody else, by the browser or by the API. One that gave no
 * sign of life for a while holds nothing any more: it goes when the item is opened again.
 *
 * @param int $now Current time
 *
 * @return array<int, array<string, mixed>>
 */
function pilotEditionLeases(int $now): array
{
    return DB::query(
        'SELECT e.item_id, e.user_id, MAX(e.timestamp) AS seen, i.label, i.perso, u.name, u.lastname, u.login
        FROM ' . prefixTable('items_edition') . ' AS e
        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = e.item_id
        INNER JOIN ' . prefixTable('users') . ' AS u ON u.id = e.user_id
        LEFT JOIN ' . prefixTable('api_sessions') . ' AS s ON s.id = e.api_session_id
        WHERE e.timestamp BETWEEN %i AND %i AND (e.api_session_id IS NULL OR (s.revoked_at IS NULL AND s.expires_at > %i))
        GROUP BY e.item_id, e.user_id, i.label, i.perso, u.name, u.lastname, u.login
        ORDER BY i.label, e.item_id',
        $now - getEditionLockHeartbeatTimeout(),
        $now + getEditionLockHeartbeatTimeout(),
        $now
    );
}

/**
 * Lets an item be modified again, as free_item_for_edition does (items.queries.php). Its editor stays connected
 * but can no longer save.
 *
 * @param int                  $itemId   Item
 * @param int                  $userId   Who asks for it
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotFreeItem(int $itemId, int $userId, string $login, array $SETTINGS): string
{
    $guard = EditionLockGuard::acquire('items_edition', $itemId, 2);
    if ($guard === null) {
        return 'edition_lock_busy';
    }
    DB::delete(prefixTable('items_edition'), 'item_id = %i', $itemId);
    if (DB::affectedRows() === 0) {
        return '';
    }
    $folderId = getItemFolderIdFromDb($itemId);
    if ($folderId !== null) {
        emitEditionLockEvent('stopped', $itemId, $folderId, $login, $userId);
    }
    logEvents($SETTINGS, 'admin_action', 'pilot_item_freed', (string) $userId, $login, 'item_id=' . $itemId);

    return '';
}

/**
 * What the page of the connections shows to somebody who manages people without being an administrator: their team,
 * and the items of their folders.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array{here: array<int, array<string, mixed>>, held: array<int, array<string, mixed>>, readOnly: bool}
 */
function pilotCrewNow(array $SETTINGS, Language $lang): array
{
    $now = time();
    $session = SessionManager::getSession();
    $all = pilotHeldItems(pilotEditionLeases($now), $now, pilotSay($lang));
    $theirs = pilotCrewItems(array_column($all, 'id'), $SETTINGS);
    $crew = array_merge(pilotCrewIds(), [(int) $session->get('user-id')]);
    // The name of a folder they cannot open stays unknown to them
    $given = callerGrantableFolderIds();
    $folders = [];
    foreach ($theirs === [] ? [] : pilotFolderSheets() as $folder) {
        if (in_array($folder['id'], $given, true)) {
            $folders[$folder['id']] = (isset($folders[$folder['parent']]) ? $folders[$folder['parent']] . ' / ' : '') . $folder['name'];
        }
    }
    $held = [];
    foreach ($all as $item) {
        if (isset($theirs[$item['id']])) {
            $held[] = $item + ['place' => $folders[$theirs[$item['id']]] ?? ''];
        }
    }

    return [
        'here' => array_values(array_filter(pilotConnected($now, $all), static fn (array $person): bool => in_array($person['id'], $crew, true))),
        'held' => $held,
        // They look, and change nothing
        'readOnly' => (int) $session->get('user-read_only') === 1,
    ];
}

/**
 * Who a backup or a restore would cut: everybody connected but the administrator, by the browser or by the API.
 * Same people as check_connected_users (backups.queries.php).
 *
 * @param int $userId Administrator
 *
 * @return array<int, array{id: int, name: string, since: int, api: bool}>
 */
function pilotOthersConnected(int $userId): array
{
    $now = time();
    $people = [];
    foreach (DB::query(
        'SELECT u.id, u.name, u.lastname, u.login, u.admin, u.last_connexion, u.session_end,
            (SELECT COUNT(*) FROM ' . prefixTable('api_sessions') . ' AS s WHERE s.user_id = u.id AND s.revoked_at IS NULL AND s.expires_at >= %i) AS tokens
        FROM ' . prefixTable('users') . ' AS u
        WHERE u.id != %i
        HAVING session_end >= %i OR tokens > 0
        ORDER BY name, lastname',
        $now,
        $userId,
        $now
    ) as $row) {
        $isHere = (int) $row['session_end'] >= $now;
        $people[] = ['id' => (int) $row['id'], 'name' => pilotPersonName($row), 'since' => $isHere ? (int) $row['last_connexion'] : 0, 'api' => (int) $row['tokens'] > 0];
    }

    return $people;
}

/**
 * Adds to each background task the name of whom it is about. One query for all of them.
 *
 * @param array<int, array<string, mixed>> $rows Tasks, with their arguments
 *
 * @return array<int, array<string, mixed>> The same without the arguments, and with `who`
 */
function pilotJobsWithPeople(array $rows): array
{
    $people = array_map(static fn (array $row): array => pilotJobPerson((string) ($row['arguments'] ?? '')), $rows);
    $byId = $byMail = [];
    $ids = array_column($people, 'id');
    foreach ($ids === [] ? [] : DB::query(
        'SELECT id, name, lastname, login, email FROM ' . prefixTable('users') . ' WHERE (id IN %li OR (email IN %ls AND email != "" AND deleted_at IS NULL)) AND id NOT IN %li',
        $ids,
        array_column($people, 'mail'),
        teampassGetSystemAccountIds()
    ) as $row) {
        $byId[(int) $row['id']] = pilotPersonName($row);
        $byMail[mb_strtolower((string) $row['email'])][] = pilotPersonName($row);
    }

    return array_map(static fn (array $row, array $person): array => ['who' => pilotJobWho($person, $byId, $byMail)] + array_diff_key($row, ['arguments' => 0]), $rows, $people);
}

/**
 * What the page of the tasks shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotTasksPage(array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);
    $last = [];
    foreach (DB::query(
        'SELECT job, MAX(CAST(finished_at AS UNSIGNED)) AS at FROM ' . prefixTable('background_tasks_logs') . ' WHERE status = %s GROUP BY job',
        'completed'
    ) as $row) {
        $last[(string) $row['job']] = (int) $row['at'];
    }
    $last['database_backup'] = max($last['database_backup'] ?? 0, (int) DB::queryFirstField(
        'SELECT MAX(CAST(finished_at AS UNSIGNED)) FROM ' . prefixTable('background_tasks') . ' WHERE process_type = %s AND status = %s',
        'database_backup',
        'completed'
    ));
    $plans = [];
    foreach (pilotPlans($SETTINGS) as $id => $plan) {
        $plans[] = $plan + [
            'id' => $id, 'icon' => 'i-lucide-' . PILOT_PLANS[$id]['icon'], 'name' => $say('pilot_task_' . $id), 'what' => $say('pilot_task_' . $id . '_what'),
            'last' => $last[PILOT_PLANS[$id]['job']] ?? 0, 'former' => PILOT_PLANS[$id]['setting'] ?? '',
        ];
    }
    $line = static fn (array $row, string $state): array => [
        'id' => (int) $row['increment_id'], 'name' => pilotJobName((string) $row['job'], $say), 'who' => $row['who'], 'state' => $state,
        'at' => (int) ($row['finished_at'] ?: $row['created_at']),
        'time' => $state === 'done' ? pilotDuration(max(0, (int) $row['finished_at'] - (int) $row['started_at']), $say) : '',
        'why' => $state === 'done' ? '' : mb_strimwidth((string) $row['error_message'], 0, 300, '…'),
    ];
    $lines = static fn (array $rows, string $state): array => array_map(static fn (array $row): array => $line($row, $state), pilotJobsWithPeople($rows));
    $select = 'SELECT increment_id, process_type AS job, created_at, started_at, finished_at, error_message, arguments FROM ' . prefixTable('background_tasks') . ' WHERE ';
    $done = $lines(array_merge(
        DB::query($select . 'status = %s ORDER BY CAST(finished_at AS UNSIGNED) DESC LIMIT %i', 'completed', PILOT_JOBS_SHOWN),
        DB::query(
            'SELECT increment_id, job, created_at, created_at AS started_at, finished_at, %s AS error_message FROM ' . prefixTable('background_tasks_logs') . '
            WHERE status = %s AND job LIKE %s ORDER BY increment_id DESC LIMIT %i',
            '',
            'completed',
            'do_maintenance%',
            PILOT_JOBS_SHOWN
        )
    ), 'done');
    usort($done, static fn (array $one, array $other): int => $other['at'] <=> $one['at']);
    $cron = pilotServer($SETTINGS, $lang, time())['cronAge'];

    return [
        'plans' => $plans,
        'running' => $lines(DB::query($select . 'is_in_progress = 1 ORDER BY increment_id LIMIT %i', PILOT_JOBS_SHOWN), 'running'),
        'waiting' => $lines(DB::query(
            $select . 'is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls) ORDER BY increment_id LIMIT %i',
            ['', '0'],
            PILOT_JOBS_SHOWN
        ), 'waiting'),
        'failed' => $lines(DB::query($select . 'status = %s ORDER BY CAST(finished_at AS UNSIGNED) DESC LIMIT %i', 'failed', PILOT_JOBS_SHOWN), 'failed'),
        'done' => array_slice($done, 0, PILOT_JOBS_SHOWN),
        'late' => $cron === null || $cron > 600,
        'rules' => pilotRules('tasks', $SETTINGS, $say),
        'fields' => pilotFields('tasks', 'engine', $SETTINGS, $say),
    ];
}

/**
 * What the page of the backups shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotBackupsPage(array $SETTINGS, Language $lang): array
{
    require_once __DIR__ . '/backup.functions.php';
    require_once __DIR__ . '/recovery_package.functions.php';
    $say = pilotSay($lang);
    $now = time();
    $from = strtotime('today', $now) - (PILOT_NIGHTS - 1) * 86400;
    $directory = tpBackupResolveScheduledOutputDir((string) ($SETTINGS['bck_scheduled_output_dir'] ?? ''), $SETTINGS);
    $files = [];
    foreach ($directory['success'] ? ['sql', tpBackupGetPackageExtension()] : [] as $extension) {
        foreach (glob(rtrim($directory['path'], '/') . '/scheduled-*.' . $extension) ?: [] as $path) {
            $at = (int) @filemtime($path);
            // The last one of each day stands for it
            $day = date('Y-m-d', $at);
            if ($at >= $from && $at > ($files[$day]['at'] ?? 0)) {
                $files[$day] = ['name' => basename($path), 'at' => $at, 'size' => (int) @filesize($path)];
            }
        }
    }
    $oldest = $files === [] ? $now : min(array_column($files, 'at'));
    $hours = array_map(static fn (array $row): array => array_map('intval', $row), DB::query(
        'SELECT FLOOR(CAST(date AS UNSIGNED) / 3600) AS hour,
            SUM(CASE WHEN action = %s THEN 1 ELSE 0 END) AS created,
            SUM(CASE WHEN action = %s THEN 1 ELSE 0 END) AS changed
        FROM ' . prefixTable('log_items') . ' WHERE action IN %ls AND CAST(date AS UNSIGNED) >= %i GROUP BY hour',
        'at_creation',
        'at_modification',
        ['at_creation', 'at_modification'],
        $oldest - 3600
    ));
    $nights = [];
    for ($back = PILOT_NIGHTS - 1; $back >= 0; --$back) {
        $day = strtotime('today -' . $back . ' days', $now);
        $file = $files[date('Y-m-d', $day)] ?? null;
        $nights[] = ['day' => $day, 'file' => $file === null ? null : $file + pilotLostSince($hours, $file['at'])];
    }
    $kit = tpRecoveryPackageGetDisplayInformation($SETTINGS, $lang);
    $server = pilotServer($SETTINGS, $lang, $now);
    $waiting = DB::queryFirstColumn(
        'SELECT DISTINCT process_type FROM ' . prefixTable('background_tasks') . ' WHERE process_type IN %ls AND is_in_progress IN (0, 1) AND (finished_at IS NULL OR finished_at IN %ls)',
        ['database_backup', 'externalized_backup', 'backup_verify'],
        ['', '0']
    );
    $cleaned = static fn (string $what): ?array => (int) ($SETTINGS[$what . '_last_purge_at'] ?? 0) === 0 ? null : ['at' => (int) $SETTINGS[$what . '_last_purge_at'], 'files' => (int) ($SETTINGS[$what . '_last_purge_deleted'] ?? 0)];

    return [
        'nights' => $nights,
        'pending' => in_array('database_backup', $waiting, true),
        'copying' => in_array('externalized_backup', $waiting, true),
        // A restore verification waits or runs
        'verifying' => in_array('backup_verify', $waiting, true),
        'failed' => ($SETTINGS['bck_scheduled_last_status'] ?? '') === 'failed' ? (string) ($SETTINGS['bck_scheduled_last_message'] ?? '') : null,
        // When the next one starts, 0 until the scheduler has counted it
        'next' => (int) ($SETTINGS['bck_scheduled_enabled'] ?? 0) === 1 ? (int) ($SETTINGS['bck_scheduled_next_run_at'] ?? 0) : 0,
        'cleaned' => $cleaned('bck_scheduled'),
        // Null when no other place is set
        'away' => (int) ($SETTINGS['bck_externalized_enabled'] ?? 0) !== 1 ? null : pilotCopyState($SETTINGS) + pilotCopyPlace($SETTINGS) + [
            'why' => (string) ($SETTINGS['bck_externalized_last_message'] ?? ''),
            'size' => (int) ($SETTINGS['bck_externalized_last_size_bytes'] ?? 0),
            'next' => (int) ($SETTINGS['bck_externalized_schedule_enabled'] ?? 0) === 1 ? (int) ($SETTINGS['bck_externalized_next_run_at'] ?? 0) : 0,
            'cleaned' => $cleaned('bck_externalized'),
        ],
        // Empty when the folder set can no longer be used
        'folder' => $directory['success'] ? (string) preg_replace('#^' . preg_quote((string) (realpath(TEAMPASS_ROOT) ?: TEAMPASS_ROOT), '#') . '/#', '', $directory['path']) : '',
        'fields' => pilotFields('backups', 'here', ['bck_scheduled_output_dir' => $directory['success'] ? $directory['path'] : (string) ($SETTINGS['bck_scheduled_output_dir'] ?? '')] + $SETTINGS, $say),
        'free' => $server['disk'],
        'all' => $server['diskAll'],
        'kit' => ['made' => $kit['downloaded_at'] > 0, 'fine' => $kit['state'] === 'current', 'line' => trim($kit['download_label'] . ' ' . $kit['status_label'])],
        'rules' => pilotRules('backups', $SETTINGS, $say),
    ];
}

/**
 * What the page of the emails shows. The texts themselves stay with emails_templates.queries.php.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotEmailsPage(array $SETTINGS, Language $lang): array
{
    require_once __DIR__ . '/emails_transport_logic.php';
    $say = pilotSay($lang);
    $session = SessionManager::getSession();
    // What the return from Google left, told once
    $told = (string) $session->get('email-oauth-result');
    $session->set('email-oauth-result', null);
    try {
        $callback = emailTransportRedirectUri($SETTINGS);
    } catch (Throwable) {
        $callback = '';
    }
    $mails = ['send_email', 'secure_send_email'];
    $count = static fn (string $where, mixed ...$values): int => (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . ' WHERE process_type IN %ls AND ' . $where, $mails, ...$values);

    return [
        'fields' => pilotMailFields($SETTINGS, $say),
        // Saved apart from the way of the emails
        'around' => pilotFields('emails', 'around', $SETTINGS, $say)['around'],
        'revision' => (string) ($SETTINGS['email_config_revision'] ?? ''),
        'isSet' => emailTransportIsConfigured($SETTINGS),
        'callback' => $callback,
        'told' => in_array($told, ['success', 'error'], true) ? $told : '',
        'waiting' => $count('is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls)', ['', '0']),
        'sent' => $count('status = %s AND CAST(finished_at AS UNSIGNED) >= %i', 'completed', time() - 86400),
        'stuck' => array_map(static fn (array $row): array => [
            'id' => (int) $row['increment_id'], 'at' => (int) $row['created_at'], 'failed' => $row['status'] === 'failed', 'why' => mb_strimwidth((string) $row['error_message'], 0, 300, '…'),
        ], DB::query(
            'SELECT increment_id, created_at, status, error_message FROM ' . prefixTable('background_tasks') . '
            WHERE process_type IN %ls AND status IN %ls AND error_message IS NOT NULL AND error_message <> %s ORDER BY increment_id DESC LIMIT %i',
            $mails,
            ['queued', 'failed'],
            '',
            PILOT_JOBS_SHOWN
        )),
        'me' => (string) $session->get('user-email'),
        'rules' => pilotRules('emails', $SETTINGS, $say),
    ];
}

/**
 * What the page of the Linux accounts shows. An administrator settles the module: the people named here work with it.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotLinuxPage(array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);
    $at = static fn (mixed $date): int => $date === null ? 0 : (int) strtotime((string) $date);

    return [
        'on' => (int) ($SETTINGS['lapr_enabled'] ?? 0) === 1,
        'today' => date('Y-m-d'),
        // Day of the first change logged, '' when there is none
        'oldest' => (string) DB::queryFirstField('SELECT DATE(MIN(created_at)) FROM ' . prefixTable('lapr_audit_log') . ' WHERE action_type = %s', 'rotation'),
        'hosts' => array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['label'], 'address' => (string) $row['hostname'], 'state' => (string) $row['status'],
            'why' => mb_strimwidth((string) $row['last_error'], 0, 200, '…'), 'accounts' => (int) $row['accounts'], 'failed' => (int) $row['failed'],
            'next' => $at($row['next_at']), 'checked' => $at($row['last_check_at']),
        ], DB::query(
            'SELECT e.id, e.label, e.hostname, e.status, e.last_error, e.last_check_at, COUNT(a.id) AS accounts,
                SUM(CASE WHEN a.last_rotation_status = %s THEN 1 ELSE 0 END) AS failed,
                MIN(CASE WHEN a.status = %s THEN a.next_rotation_at END) AS next_at
            FROM ' . prefixTable('lapr_endpoints') . ' AS e
            LEFT JOIN ' . prefixTable('lapr_accounts') . ' AS a ON a.endpoint_id = e.id AND a.status <> %s
            WHERE e.status <> %s
            GROUP BY e.id, e.label, e.hostname, e.status, e.last_error, e.last_check_at
            ORDER BY e.label',
            'failure',
            'active',
            'deleted',
            'deleted'
        )),
        'people' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => pilotPersonName($row), 'on' => (int) $row['can_manage_lapr'] === 1], DB::query(
            'SELECT id, name, lastname, login, can_manage_lapr FROM ' . prefixTable('users') . '
            WHERE admin = 0 AND disabled = 0 AND deleted_at IS NULL AND id NOT IN %li ORDER BY name, lastname',
            teampassGetSystemAccountIds()
        )),
        'fields' => pilotFields('linux', 'linux', $SETTINGS, $say),
        'rules' => pilotRules('linux', $SETTINGS, $say),
    ];
}

/**
 * Changes of the passwords of the Linux accounts over a period.
 *
 * @param array{from: int, to: int, bounds: array<int, int>} $asked From pilotLogAsked()
 * @param Language                                           $lang  Language
 *
 * @return array{bars: array<int, array{n: int, bad: int}>, causes: array<int, array{id: string, name: string, n: int}>, hosts: array<int, array{id: string, name: string, n: int, all: int}>, policies: array<int, array{id: string, name: string, n: int}>}
 */
function pilotRotations(array $asked, Language $lang): array
{
    require_once __DIR__ . '/lapr.functions.php';
    require_once __DIR__ . '/lapr.monitoring.functions.php';
    $bounds = $asked['bounds'] === [] ? [$asked['from'], $asked['to']] : $asked['bounds'];
    $table = prefixTable('lapr_audit_log');
    // The journal holds dates, not timestamps: compared as the numbers they make
    $moments = array_map(static fn (int $bound): string => date('YmdHis', $bound), $bounds);
    $rows = DB::query(
        'SELECT INTERVAL(created_at + 0, ' . implode(', ', $moments) . ') AS bar, result, COUNT(*) AS n
        FROM ' . $table . ' WHERE action_type = %s AND created_at >= %s AND created_at < %s GROUP BY bar, result',
        'rotation',
        date('Y-m-d H:i:s', $bounds[0]),
        date('Y-m-d H:i:s', (int) end($bounds))
    );

    // The rest is about the bars chosen
    $during = ['rotation', 'failure', date('Y-m-d H:i:s', $asked['from']), date('Y-m-d H:i:s', $asked['to'])];
    $causes = [];
    foreach (DB::query(
        'SELECT COALESCE(error_message, %s) AS code, COUNT(*) AS n FROM ' . $table . '
        WHERE action_type = %s AND result = %s AND created_at >= %s AND created_at < %s GROUP BY code',
        '',
        ...$during
    ) as $row) {
        $cause = laprMonitoringFailureCategory((string) $row['code']);
        $causes[$cause] = ($causes[$cause] ?? 0) + (int) $row['n'];
    }
    arsort($causes);
    $hosts = DB::query(
        'SELECT l.endpoint_id, e.label, SUM(CASE WHEN l.result = %s THEN 1 ELSE 0 END) AS n, COUNT(*) AS tries
        FROM ' . $table . ' AS l LEFT JOIN ' . prefixTable('lapr_endpoints') . ' AS e ON e.id = l.endpoint_id
        WHERE l.action_type = %s AND l.created_at >= %s AND l.created_at < %s
        GROUP BY l.endpoint_id, e.label HAVING n > 0 ORDER BY n DESC, tries LIMIT 50',
        'failure',
        'rotation',
        $during[2],
        $during[3]
    );
    $policies = DB::query(
        'SELECT a.policy_id, p.label, p.is_preset, COUNT(*) AS n FROM ' . prefixTable('lapr_accounts') . ' AS a
        LEFT JOIN ' . prefixTable('lapr_policies') . ' AS p ON p.id = a.policy_id
        WHERE a.status <> %s GROUP BY a.policy_id, p.label, p.is_preset ORDER BY n DESC',
        'deleted'
    );

    return pilotRotationBars($rows, count($bounds) - 1) + [
        'causes' => array_map(
            static fn (string $cause, int $n): array => ['id' => $cause, 'name' => $lang->get('lapr_monitor_failure_' . $cause), 'n' => $n],
            array_keys($causes),
            $causes
        ),
        'hosts' => array_map(static fn (array $row): array => [
            'id' => 'host-' . (int) $row['endpoint_id'], 'name' => (string) ($row['label'] ?? ''), 'n' => (int) $row['n'], 'all' => (int) $row['tries'],
        ], $hosts),
        'policies' => array_map(static fn (array $row): array => [
            'id' => 'policy-' . (int) $row['policy_id'],
            'name' => $row['label'] === null ? $lang->get('lapr_no_policy') : laprPolicyDisplayName((string) $row['label'], (int) $row['is_preset'] === 1, $lang),
            'n' => (int) $row['n'],
        ], $policies),
    ];
}
