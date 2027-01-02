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
 * Pages of the control centre that hold the server, without the database: when each task starts, what is checked,
 * the way of an email (pilot_server.functions.php).
 *
 * @file      pilot_server_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/pilot_pages_logic.php';
require_once __DIR__ . '/maintenance_task_schedule.php';
require_once __DIR__ . '/sharekeys_repair_logic.php';

/** Days of the week, as the schedules name them. */
const PILOT_WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

/**
 * Tasks whose hour is chosen. `setting`: where its schedule is stored, the backup has several ones. `job`: its name in
 * the log of the background tasks.
 */
const PILOT_PLANS = [
    'backup' => ['icon' => 'archive', 'job' => 'database_backup'],
    'temp' => ['icon' => 'eraser', 'setting' => 'purge_temporary_files_task', 'job' => 'do_maintenance - purge-old-files'],
    'orphans' => ['icon' => 'unlink', 'setting' => 'clean_orphan_objects_task', 'job' => 'do_maintenance - items-integrity-scan'],
    'cache' => ['icon' => 'refresh-cw', 'setting' => 'reload_cache_table_task', 'job' => 'do_maintenance - reload-cache-table'],
    'own' => ['icon' => 'folder-lock', 'setting' => 'users_personal_folder_task', 'job' => 'do_maintenance - users-personal-folder'],
];

/** Background tasks => end of the language key that names them. */
const PILOT_JOBS = [
    'database_backup' => 'backup', 'externalized_backup' => 'offsite', 'backup_verify' => 'verify', 'send_email' => 'mail', 'secure_send_email' => 'mail',
    'new_item' => 'keys', 'item_copy' => 'keys', 'item_update_create_keys' => 'keys', 'restore_missing_sharekeys' => 'keys',
    'create_user_keys' => 'account', 'migrate_user_personal_items' => 'account', 'user_build_cache_tree' => 'tree',
    'file_integrity_scan' => 'files', 'inactive_users_housekeeping' => 'asleep', 'security_nudge_digest' => 'digest',
    'local_password_expiry_notifications' => 'digest', 'kb_publication_notifications' => 'digest',
    'lapr_ssh_test' => 'linux', 'lapr_discover' => 'linux', 'lapr_rotation' => 'linux', 'do_calculation' => 'count',
    'do_maintenance - purge-old-files' => 'temp', 'do_maintenance - items-integrity-scan' => 'orphans',
    'do_maintenance - reload-cache-table' => 'cache', 'do_maintenance - users-personal-folder' => 'own',
];

/** Free disk, in GB, under which it is worth a look, then urgent. */
const PILOT_DISK_LOW = 5;
const PILOT_DISK_OUT = 1;

/**
 * Settings of the way of an email, by step, as emailTransportCandidate() checks them together. `for`: what they serve,
 * always when it is empty.
 */
const PILOT_MAIL = [
    'server' => [
        'email_transport' => ['for' => '', 'kind' => ['smtp', 'microsoft_graph', 'gmail_api'], 'label' => 'email_transport'],
        'email_smtp_server' => ['for' => 'smtp', 'kind' => 'text', 'label' => 'admin_email_smtp_server'],
        'email_port' => ['for' => 'smtp', 'kind' => 'number', 'label' => 'admin_email_port'],
        'email_security' => ['for' => 'smtp', 'kind' => ['none', 'tls', 'ssl'], 'label' => 'admin_email_security'],
        'email_smtp_verify_certificate' => ['for' => 'smtp', 'kind' => 'switch', 'label' => 'admin_email_verify_certificate'],
    ],
    'login' => [
        'email_smtp_auth_mode' => ['for' => 'mode', 'kind' => ['none', 'password', 'microsoft_oauth'], 'label' => 'admin_email_auth'],
        'email_auth_username' => ['for' => 'password', 'kind' => 'text', 'label' => 'admin_email_auth_username'],
        'email_auth_pwd' => ['for' => 'password', 'kind' => 'secret', 'label' => 'admin_email_auth_pwd'],
        'email_microsoft_tenant_id' => ['for' => 'microsoft', 'kind' => 'text', 'label' => 'email_microsoft_tenant'],
        'email_microsoft_client_id' => ['for' => 'microsoft', 'kind' => 'text', 'label' => 'email_provider_client_id'],
        'email_microsoft_client_secret' => ['for' => 'microsoft', 'kind' => 'secret', 'label' => 'email_provider_client_secret'],
        'email_google_client_id' => ['for' => 'google', 'kind' => 'text', 'label' => 'email_provider_client_id'],
        'email_google_client_secret' => ['for' => 'google', 'kind' => 'secret', 'label' => 'email_provider_client_secret'],
    ],
    'box' => [
        'email_from' => ['for' => '', 'kind' => 'text', 'label' => 'admin_email_from'],
        'email_from_name' => ['for' => '', 'kind' => 'text', 'label' => 'admin_email_from_name'],
        'email_microsoft_mailbox' => ['for' => 'microsoft', 'kind' => 'text', 'label' => 'email_provider_mailbox'],
        'email_google_sender' => ['for' => 'google', 'kind' => 'text', 'label' => 'email_provider_mailbox'],
    ],
];

/**
 * When each task starts.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings, from pilotSettings()
 *
 * @return array<string, array{every: string, at: string, day: int}> `every`: 'off', 'hourly', 'daily', 'monthly' or a day of
 *         the week
 */
function pilotPlans(array $SETTINGS): array
{
    $plans = [];
    foreach (PILOT_PLANS as $id => $plan) {
        if (isset($plan['setting'])) {
            $parsed = maintenanceTaskParseSchedule((string) ($SETTINGS[$plan['setting']] ?? ''));
            $plans[$id] = $parsed === null
                ? ['every' => 'off', 'at' => '03:00', 'day' => 1]
                : ['every' => $parsed['frequency'], 'at' => sprintf('%02d:%02d', $parsed['hour'], $parsed['minute']), 'day' => $parsed['day']];
            continue;
        }
        $often = (string) ($SETTINGS['bck_scheduled_frequency'] ?? 'daily');
        $at = (string) ($SETTINGS['bck_scheduled_time'] ?? '');
        $plans[$id] = [
            'every' => match (true) {
                (int) ($SETTINGS['bck_scheduled_enabled'] ?? 0) !== 1 => 'off',
                $often === 'weekly' => PILOT_WEEK[max(1, min(7, (int) ($SETTINGS['bck_scheduled_dow'] ?? 1))) - 1],
                $often === 'monthly' => 'monthly',
                default => 'daily',
            },
            'at' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at) === 1 ? $at : '02:00',
            'day' => max(1, min(31, (int) ($SETTINGS['bck_scheduled_dom'] ?? 1))),
        ];
    }

    return $plans;
}

/**
 * Settings to write for the tasks an administrator moved.
 *
 * @param array<string, array{every: string, at: string, day: int}> $plans From pilotPlans()
 * @param mixed                                                     $asked Task => {every, at, day}, from the browser
 *
 * @return array<string, string>|null Setting => value, null when something is not offered
 */
function pilotPlanSettings(array $plans, mixed $asked): ?array
{
    if (is_array($asked) === false) {
        return null;
    }
    $settings = [];
    foreach ($asked as $id => $plan) {
        $now = $plans[$id] ?? null;
        $every = is_array($plan) ? ($plan['every'] ?? null) : null;
        $at = is_array($plan) ? ($plan['at'] ?? null) : null;
        $day = is_array($plan) ? ($plan['day'] ?? 1) : null;
        if ($now === null || is_string($every) === false || is_string($at) === false || is_int($day) === false) {
            return null;
        }
        if (['every' => $every, 'at' => $at, 'day' => $day] === $now) {
            continue;
        }
        $value = $every === 'off' ? '' : $every . ';' . $at . ($every === 'monthly' ? ';' . $day : '');
        if (maintenanceTaskScheduleIsAcceptable($value) === false || ($id === 'backup' && $every === 'hourly')) {
            return null;
        }
        if (isset(PILOT_PLANS[$id]['setting'])) {
            $settings[PILOT_PLANS[$id]['setting']] = $value;
            continue;
        }
        if ($every === 'off') {
            $settings['bck_scheduled_enabled'] = '0';
            continue;
        }
        $weekday = array_search($every, PILOT_WEEK, true);
        $settings += array_merge(
            $now['every'] === 'off' ? ['bck_scheduled_enabled' => '1'] : [],
            ['bck_scheduled_frequency' => $weekday === false ? $every : 'weekly', 'bck_scheduled_time' => $at],
            $weekday === false ? [] : ['bck_scheduled_dow' => (string) ($weekday + 1)],
            $every === 'monthly' ? ['bck_scheduled_dom' => (string) $day] : []
        );
    }

    return $settings;
}

/**
 * How the copies elsewhere go. Trying the place writes the same status as a copy (externalized_test_destination,
 * backups.queries.php): it says nothing of the copies.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings, from pilotSettings()
 *
 * @return array{state: string, at: int} `state`: 'fine', 'failed', 'moving', 'never', or 'tried' and 'refused' when the
 *         last news is a try of the place
 */
function pilotCopyState(array $SETTINGS): array
{
    $at = static fn (string $what): int => (int) ($SETTINGS['bck_externalized_last_' . $what . '_at'] ?? 0);
    $isTry = $at('test') > 0 && $at('test') >= max($at('run'), $at('completed'));

    return match ((string) ($SETTINGS['bck_externalized_last_status'] ?? '')) {
        'completed' => ['state' => 'fine', 'at' => $at('completed')],
        'failed' => $isTry ? ['state' => 'refused', 'at' => $at('test')] : ['state' => 'failed', 'at' => max($at('completed'), $at('run'))],
        'queued', 'running' => ['state' => 'moving', 'at' => $at('run')],
        'ok' => ['state' => 'tried', 'at' => $at('test')],
        default => ['state' => 'never', 'at' => 0],
    };
}

/**
 * Where the copies leave to, without anything secret.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings, from pilotSettings()
 *
 * @return array{type: string, where: string}
 */
function pilotCopyPlace(array $SETTINGS): array
{
    $of = static fn (string $what): string => trim((string) ($SETTINGS['bck_externalized_' . $what] ?? ''));
    $type = in_array($of('destination_type'), ['sftp', 'webdav', 's3'], true) ? $of('destination_type') : 'local_directory';
    $parts = match ($type) {
        'sftp' => [ltrim($of('sftp_username') . '@' . $of('sftp_host'), '@'), $of('target_dir')],
        // An address may hold a name and a password
        'webdav' => [(string) parse_url($of('webdav_url'), PHP_URL_HOST), $of('target_dir')],
        's3' => [$of('s3_bucket'), $of('target_dir')],
        default => [$of('target_dir')],
    };

    return ['type' => $type, 'where' => implode(', ', array_filter($parts, static fn (string $part): bool => $part !== ''))];
}

/**
 * Name of a background task.
 *
 * @param string                                               $job Type of the task, or its name in the log
 * @param callable(string, array<string, string|int>=): string $say Text of a language key
 *
 * @return string
 */
function pilotJobName(string $job, callable $say): string
{
    return isset(PILOT_JOBS[$job]) ? $say('pilot_job_' . PILOT_JOBS[$job]) : $job;
}

/**
 * Whom a background task is about: the account it works for, who asked for it, or who an email goes to.
 *
 * @param string $arguments Arguments of the task. An email not sent yet is sealed, and says nobody
 *
 * @return array{id: int, mail: string, name: string}
 */
function pilotJobPerson(string $arguments): array
{
    $given = json_decode($arguments, true);
    $given = array_filter(is_array($given) ? $given : [], static fn (mixed $value): bool => is_scalar($value) && (string) $value !== '');
    $first = static function (string ...$names) use ($given): string {
        foreach ($names as $name) {
            if (isset($given[$name])) {
                return trim((string) $given[$name]);
            }
        }

        return '';
    };

    return [
        'id' => max(0, (int) $first('new_user_id', 'user_id', 'author', 'initiator_user_id')),
        'mail' => $first('email', 'receivers'),
        'name' => html_entity_decode($first('login', 'receiver_name'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    ];
}

/**
 * How that person is written: their account when it is known, or else what the email says.
 *
 * @param array{id: int, mail: string, name: string} $person From pilotJobPerson()
 * @param array<int, string>                         $byId   Account => name
 * @param array<string, array<int, string>>          $byMail Address, in lower case => names of the accounts that hold it
 *
 * @return string Empty when nobody is concerned
 */
function pilotJobWho(array $person, array $byId, array $byMail): string
{
    if ($person['mail'] === '') {
        return $byId[$person['id']] ?? '';
    }
    $names = $byMail[mb_strtolower($person['mail'])] ?? [];

    // Several accounts may share an address
    return count($names) === 1 ? $names[0] : ($person['name'] ?: $person['mail']);
}

/**
 * What was done since a backup, and would be lost by going back to it.
 *
 * @param array<int, array{hour: int, created: int, changed: int}> $hours What was done, hour by hour (seconds / 3600)
 * @param int                                                      $since Date of the backup
 *
 * @return array{created: int, changed: int} The hour of the backup counts whole
 */
function pilotLostSince(array $hours, int $since): array
{
    $after = array_filter($hours, static fn (array $hour): bool => $hour['hour'] >= intdiv($since, 3600));

    return ['created' => array_sum(array_column($after, 'created')), 'changed' => array_sum(array_column($after, 'changed'))];
}

/**
 * One point that was checked.
 *
 * @param string                                               $group Part of the page
 * @param string                                               $id    End of the language key that names it
 * @param string                                               $state 'good', 'watch' or 'act'
 * @param string                                               $line  What was seen
 * @param string                                               $fix   What the page proposes
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array{id: string, group: string, name: string, state: string, line: string, told: string, fix: string}
 */
function pilotHealthCheck(string $group, string $id, string $state, string $line, string $fix, callable $say): array
{
    return [
        'id' => $id, 'group' => $group, 'name' => $say('pilot_check_' . $id), 'state' => $state, 'line' => $line,
        'told' => $state === 'good' ? '' : $say('pilot_check_' . $id . '_told'), 'fix' => $fix,
    ];
}

/**
 * What is checked on this server, each point with its state and what repairs it.
 *
 * @param array<string, mixed>                                 $facts `server` from pilotServer(), `files` from the check of the
 *                                                                    files, `items` from the check of the items, `sealed`: percents
 *                                                                    of the AES-256-GCM format, `php`, `version`
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array<int, array{id: string, group: string, name: string, state: string, line: string, told: string, fix: string}> `fix`: what the
 *         page proposes, '' when nothing can be done from here
 */
function pilotHealthChecks(array $facts, callable $say): array
{
    $checks = [];
    $check = static fn (string $group, string $id, string $state, string $line, string $fix = ''): array => pilotHealthCheck($group, $id, $state, $line, $fix, $say);
    $server = $facts['server'];
    $files = $facts['files'];
    $items = $facts['items'];

    // The key of the internal account can be lost while the one of the instance is fine: the repair is not the same
    $isRead = $server['keyIsFine'] || $server['innerKey'] !== '';
    $checks[] = $check('vault', 'key', $isRead ? 'good' : 'act', $say($isRead ? 'pilot_check_key_good' : 'pilot_check_key_bad'));
    if ($server['innerKey'] !== '') {
        $checks[] = $check('vault', 'inner', 'act', $say(tpUserKeyStatusMessageKey($server['innerKey'])), 'tools');
    }
    $checks[] = $check(
        'vault',
        'items',
        $items['count'] > 0 ? 'act' : ($items['has_result'] ? 'good' : 'watch'),
        $items['count'] > 0 ? pilotCount((int) $items['count'], 'pilot_check_items_bad', $say) : $say($items['has_result'] ? 'pilot_check_items_good' : 'pilot_check_never'),
        $items['count'] > 0 ? 'items' : 'read'
    );
    if ($server['gcm']) {
        $checks[] = $check('vault', 'sealed', $server['written'] || $facts['sealed'] === 100 ? 'good' : 'watch', $say('pilot_check_sealed_line', ['n' => $facts['sealed']]));
    }

    $altered = (int) $files['counts']['modified'] + (int) $files['counts']['missing'];
    $unknown = (int) $files['counts']['unknown'];
    $isKnown = $files['has_result'] && $files['stale'] === false && $files['status'] !== 'error';
    if ($files['running']) {
        $checks[] = $check('teampass', 'files', 'good', $say('pilot_check_running'), 'wait');
    } elseif ($isKnown === false) {
        $checks[] = $check('teampass', 'files', 'watch', $say($files['has_result'] ? 'pilot_check_files_old' : 'pilot_check_never'), 'scan');
    } elseif ($altered + $unknown > 0) {
        $checks[] = $check('teampass', 'files', $altered > 0 ? 'act' : 'watch', pilotCount($altered + $unknown, $altered > 0 ? 'pilot_check_files_altered' : 'pilot_check_files_unknown', $say), 'files');
    } else {
        $checks[] = $check('teampass', 'files', 'good', $say('pilot_check_files_good'), 'scan');
    }
    if ($isKnown && $files['running'] === false) {
        $issues = (int) $files['counts']['permission_issues'];
        $checks[] = $check('teampass', 'rights', $issues > 0 ? 'watch' : 'good', $issues > 0 ? pilotCount($issues, 'pilot_check_rights_bad', $say) : $say('pilot_check_rights_good'), $issues > 0 ? 'rights' : '');
    }
    $checks[] = $check('teampass', 'version', 'good', (string) $facts['version']);

    $checks[] = $check('server', 'base', 'good', $say('pilot_check_base_line', ['base' => $server['base'], 'size' => $server['size'], 'time' => $server['latency']]));
    $checks[] = $check('server', 'php', 'good', (string) $facts['php']);
    $age = $server['cronAge'];
    $isLate = $age === null || $age > 600;
    $checks[] = $check('server', 'cron', $isLate ? 'act' : 'good', $age === null ? $say('pilot_check_cron_never') : $say('pilot_check_cron_line', ['time' => pilotDuration($age, $say)]), $isLate ? 'crontab' : '');
    if ($server['failed'] > 0) {
        $checks[] = $check('server', 'jobs', 'watch', pilotCount($server['failed'], 'pilot_check_jobs_bad', $say), 'tasks');
    }
    if ($server['freeGb'] !== null) {
        $checks[] = $check('server', 'disk', $server['freeGb'] < PILOT_DISK_OUT ? 'act' : ($server['freeGb'] < PILOT_DISK_LOW ? 'watch' : 'good'), $say('pilot_check_disk_line', ['size' => $server['disk']]));
    }
    if ($server['live'] !== 'off') {
        $checks[] = $check('server', 'live', $server['live'] === 'on' ? 'good' : 'act', $say($server['live'] === 'on' ? 'pilot_check_answers' : 'pilot_check_silent', ['address' => $server['liveAddress']]));
    }
    if (in_array($server['redis'], ['on', 'down'], true)) {
        $checks[] = $check('server', 'redis', $server['redis'] === 'on' ? 'good' : 'act', $say($server['redis'] === 'on' ? 'pilot_check_answers' : 'pilot_check_silent', ['address' => $server['redisAddress']]));
    }

    return $checks;
}

/**
 * Fields of the way of an email, by step.
 *
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<string, array<int, array<string, mixed>>> A secret only says whether it is stored
 */
function pilotMailFields(array $SETTINGS, callable $say): array
{
    // An instance that never saved its profile holds none of these
    $mode = (string) ($SETTINGS['email_smtp_auth'] ?? '0') === '1' ? 'password' : 'none';
    $defaults = ['email_transport' => 'smtp', 'email_security' => 'none', 'email_smtp_auth_mode' => $mode, 'email_smtp_verify_certificate' => '0'];
    $steps = [];
    foreach (PILOT_MAIL as $step => $fields) {
        $steps[$step] = [];
        foreach ($fields as $setting => $field) {
            $stored = (string) ($SETTINGS[$setting] ?? '');
            $steps[$step][] = pilotField($setting, $field, $stored === '' ? $defaults[$setting] ?? '' : $stored, $say) + ['for' => $field['for']];
        }
    }

    return $steps;
}

/**
 * Changes of passwords of each bar, with the ones that failed.
 *
 * @param array<int, array<string, mixed>> $rows Rows bar (from 1, as INTERVAL() of the database counts), result, n
 * @param int                              $bars Bars drawn
 *
 * @return array{bars: array<int, array{n: int, bad: int}>}
 */
function pilotRotationBars(array $rows, int $bars): array
{
    $counts = array_fill(0, max(1, $bars), ['n' => 0, 'bad' => 0]);
    foreach ($rows as $row) {
        $bar = (int) $row['bar'] - 1;
        if (isset($counts[$bar])) {
            $counts[$bar]['n'] += (int) $row['n'];
            $counts[$bar]['bad'] += $row['result'] === 'failure' ? (int) $row['n'] : 0;
        }
    }

    return ['bars' => $counts];
}

/**
 * Items being modified, as the page of the health lists them. The name of a personal item is not told.
 *
 * @param array<int, array<string, mixed>>                     $leases From pilotEditionLeases()
 * @param int                                                  $now    Current time
 * @param callable(string, array<string, string|int>=): string $say    Text of a language key
 *
 * @return array<int, array{id: int, user: int, name: string, who: string, seen: string}>
 */
function pilotHeldItems(array $leases, int $now, callable $say): array
{
    $plain = static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return array_map(static function (array $lease) use ($now, $say, $plain): array {
        $who = trim($lease['name'] . ' ' . $lease['lastname']);

        return [
            'id' => (int) $lease['item_id'], 'user' => (int) $lease['user_id'],
            'name' => (int) $lease['perso'] === 1 ? $say('pilot_held_personal') : $plain((string) $lease['label']),
            'who' => $plain($who === '' ? (string) $lease['login'] : $who),
            'seen' => pilotDuration($now - (int) $lease['seen'], $say),
        ];
    }, array_values($leases));
}
