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
 * Texts of the control centre of the administrators: the briefing, the parts of the instance and what falls
 * with them. DB-free and session-free (tests/Unit/PilotLogicTest.php).
 *
 * @file      pilot_views_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/pilot_logic.php';

/** Sentences each kind of administrator reads first. The decisions waiting come after them. */
const PILOT_BRIEF = [
    'solo' => ['signins', 'backup'],
    'system' => ['load', 'backup', 'queue'],
    'security' => ['signins', 'bare'],
    'support' => ['people', 'signins'],
    'audit' => ['logs', 'backup'],
];

/**
 * Pieces of a sentence. The language file marks what can be opened: "[words](name)" opens the detail
 * `name`, "[words](!name)" the decision `name`. A mark that leads nowhere is plain text.
 *
 * @param string             $sentence  Text of the language file
 * @param array<int, string> $details   Details that exist
 * @param array<int, string> $decisions Decisions that exist
 *
 * @return array<int, array<string, string>>
 */
function pilotPieces(string $sentence, array $details, array $decisions): array
{
    $pieces = [];
    foreach (preg_split('/(\[[^\]]+\]\(!?[a-z]+\))/', $sentence, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        if (preg_match('/^\[([^\]]+)\]\((!?)([a-z]+)\)$/', $part, $mark) !== 1) {
            $pieces[] = ['text' => $part];
        } elseif ($mark[2] === '!') {
            $pieces[] = ['text' => $mark[1]] + (in_array($mark[3], $decisions, true) ? ['to' => $mark[3]] : []);
        } else {
            $pieces[] = ['text' => $mark[1]] + (in_array($mark[3], $details, true) ? ['detail' => $mark[3]] : []);
        }
    }

    return $pieces;
}

/**
 * Details the briefing opens: a title and a few lines each.
 *
 * @param array<string, mixed>                                 $facts What pilotFacts() read
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array<string, array{title: string, rows: array<int, array{0: string, 1: string|int}>}>
 */
function pilotDetails(array $facts, callable $say): array
{
    $server = $facts['server'];
    $people = $facts['people'];
    $row = static fn (string $key, string|int $value): array => [$say('pilot_row_' . $key), $value];
    $detail = static fn (string $key, array $rows): array => ['title' => $say('pilot_detail_' . $key), 'rows' => $rows];

    return [
        'signins' => $detail('signins', [$row('web', $facts['signed'] - $facts['signedApi']), $row('api', $facts['signedApi']), $row('refused', $facts['refused'])]),
        'backup' => $detail('backup', [$row('last', $server['backupAt'] === 0 ? $say('pilot_step_never') : $server['backupDate'])]),
        'load' => $detail('load', [
            $row('cores', $server['cores']), $row('load', $server['load']), $row('memory', $server['memory']), $row('disk', $server['disk']),
            $row('fpm', $say($server['fpm'] ? 'yes' : 'no')),
        ]),
        'queue' => $detail('queue', [$row('ran', pilotCronText($server['cronAge'], $say)), $row('waiting', $server['queue']), $row('failed', $server['failed'])]),
        'bare' => $detail('bare', [
            $row('with', count(array_filter($people, static fn (array $person): bool => $person['factor']))),
            $row('without', count(array_filter($people, static fn (array $person): bool => $person['factor'] === false))),
        ]),
        'people' => $detail('people', [
            $row('online', $server['online']), $row('admins', count(array_filter($people, static fn (array $person): bool => $person['admin']))),
            $row('away', count(pilotSleeping($facts, PILOT_AWAY_DAYS))), $row('locked', count($facts['locked'])),
        ]),
        'logs' => $detail('logs', [$row('days', $facts['covered']), $row('syslog', $say($server['syslog'] ? 'yes' : 'no'))]),
    ];
}

/**
 * When the tasks ran for the last time.
 *
 * @param int|null                                             $age Seconds, null when they never did
 * @param callable(string, array<string, string|int>=): string $say Text of a language key
 *
 * @return string
 */
function pilotCronText(?int $age, callable $say): string
{
    return $age === null ? $say('pilot_step_never') : $say('pilot_ago', ['time' => pilotDuration($age, $say)]);
}

/**
 * Briefing of a kind of administrator: how things are, then what waits.
 *
 * @param string                                               $profile   Key of PILOT_PROFILES
 * @param array<string, mixed>                                 $facts     What pilotFacts() read
 * @param array<int, string>                                   $decisions Ids of the decisions waiting, in the order of this profile
 * @param array<int, string>                                   $details   Details that exist
 * @param callable(string, array<string, string|int>=): string $say       Text of a language key
 *
 * @return array<int, array<string, string>>
 */
function pilotBriefing(string $profile, array $facts, array $decisions, array $details, callable $say): array
{
    $server = $facts['server'];
    $sentences = [];
    foreach (PILOT_BRIEF[$profile] as $name) {
        $sentences[] = match ($name) {
            'signins' => pilotCount($facts['signed'], 'pilot_brief_signins', $say, ['refused' => $facts['refused'] === 0 ? $say('pilot_brief_no_refusal') : pilotCount($facts['refused'], 'pilot_brief_refusals', $say)]),
            // An old backup is a decision
            'backup' => in_array('backup', $decisions, true) ? '' : $say('pilot_brief_backup_done', ['when' => $server['backupDate']]),
            'load' => $say('pilot_brief_load', ['n' => $server['cores'], 'load' => $server['load']]),
            'queue' => in_array('cron', $decisions, true) ? '' : ($server['queue'] === 0 ? $say('pilot_brief_queue_empty') : pilotCount($server['queue'], 'pilot_brief_queue', $say)),
            'bare' => pilotCount(count(array_filter($facts['people'], static fn (array $person): bool => $person['factor'] === false)), 'pilot_brief_bare', $say, ['all' => count($facts['people'])]),
            'people' => pilotCount(count($facts['people']), 'pilot_brief_people', $say),
            'logs' => pilotCount($facts['covered'], 'pilot_brief_logs', $say),
        };
    }
    foreach (array_slice($decisions, 0, 3) as $id) {
        $sentences[] = $say('pilot_brief_' . $id);
    }

    return pilotPieces(implode(' ', array_filter($sentences)), $details, $decisions);
}

/**
 * Parts of the instance. `free`: the server has it and TeamPass does not use it. `state`: 'down' when it
 * should work and does not.
 *
 * @param array<string, mixed>                                 $facts What pilotFacts() read
 * @param array<string, array{0: string, 1: string}>           $pages Page => title, for the way to its settings
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array<int, array<string, mixed>>
 */
function pilotOrgans(array $facts, array $pages, callable $say): array
{
    $server = $facts['server'];
    $row = static fn (string $key, string|int $value): array => [$say('pilot_row_' . $key), $value];
    $yes = static fn (bool $is): string => $say($is ? 'yes' : 'no');
    $organs = [];
    $add = static function (string $id, string $icon, string $page, string $value, array $rows, string $state = 'on') use (&$organs, $say): void {
        $organs[$id] = [
            'id' => $id, 'icon' => 'i-lucide-' . $icon, 'page' => $page, 'value' => $value, 'rows' => $rows, 'state' => $state,
            'name' => $say('pilot_organ_' . $id), 'falls' => $say('pilot_fall_' . $id), 'holds' => $say('pilot_hold_' . $id), 'hits' => [],
        ];
    };
    $count = static fn (callable $test): int => count(array_filter($facts['people'], $test));

    $add('people', 'users', 'users', pilotCount(count($facts['people']), 'pilot_accounts', $say), [
        $row('online', $server['online']), $row('signed', $facts['signed']), $row('away', count(pilotSleeping($facts, PILOT_AWAY_DAYS))),
    ]);
    if ($server['directory'] !== '') {
        $away = $count(static fn (array $person): bool => $person['auth'] !== 'local');
        $add('directory', 'book-user', $server['directory'] === 'LDAP' ? 'ldap' : 'oauth', pilotCount($away, 'pilot_accounts', $say), [
            $row('kind', $server['directory']), $row('local', count($facts['people']) - $away),
        ]);
    }
    if ($server['api']) {
        $using = $count(static fn (array $person): bool => $person['api']);
        $add('api', 'puzzle', 'api', pilotCount($using, 'pilot_users', $say), [
            $row('signedApi', $facts['signedApi']), $row('https', $yes($server['apiHttps'])),
            $row('apiUnused', $count(static fn (array $person): bool => $person['apiAllowed'] && $person['api'] === false)),
        ]);
    }
    $add('base', 'database', 'utilities.health', $server['base'], [$row('latency', $server['latency']), $row('size', $server['size']), $row('disk', $server['disk'])]);
    $add('crypto', 'lock-keyhole', 'utilities.health', $server['written'] ? 'AES-256-GCM' : $say('pilot_crypto_from'), [
        $row('key', $yes($server['keyIsFine'])), $row('written', $server['written'] ? 'AES-256-GCM' : $say('pilot_crypto_from')),
    ], $server['keyIsFine'] ? 'on' : 'down');
    $add('tasks', 'list-checks', 'tasks', pilotCount($server['parallel'], 'pilot_parallel', $say), [
        $row('ran', pilotCronText($server['cronAge'], $say)), $row('waiting', $server['queue']), $row('failed', $server['failed']),
    ], $server['cronAge'] === null || $server['cronAge'] > 600 ? 'down' : 'on');
    $add('backup', 'archive', 'backups', $server['backupDays'] === null ? $say('pilot_step_never') : $server['backupDate'], [
        $row('last', $server['backupDays'] === null ? $say('pilot_step_never') : $server['backupDate']),
        $row('planned', $yes($server['backupPlanned'])),
    ], $server['backupDays'] === null || $server['backupDays'] > 7 ? 'down' : 'on');
    if ($server['mail'] !== '') {
        $add('mail', 'mail', 'emails', $server['mail'], [$row('mailWaiting', $server['mailWaiting'])]);
    }
    if ($server['linux'] !== null) {
        $add('linux', 'server-cog', 'admin_lapr', pilotCount($server['linux'], 'pilot_accounts', $say), [$row('linuxFailed', $server['linuxFailed'])]);
    }
    $add('live', 'radio', 'options', $say('pilot_live_' . $server['live'] . '_value'), [$row('address', $server['liveAddress'])], ['on' => 'on', 'off' => 'free', 'down' => 'down'][$server['live']]);
    $tasks = pilotParallelTasks($server['cores'], $server['parallel'], $server['waited']);
    $add('cores', 'cpu', 'utilities.health', pilotCount($server['cores'], 'pilot_cores', $say), [
        $row('load', $server['load']), $row('memory', $server['memory']), $row('parallel', $server['parallel']),
    ], $tasks > $server['parallel'] ? 'free' : 'on');
    if (in_array($server['redis'], ['ready', 'on', 'down'], true)) {
        $add('redis', 'zap', 'options', $say('pilot_redis_' . $server['redis'] . '_value'), [$row('address', $server['redisAddress'])], ['ready' => 'free', 'on' => 'on', 'down' => 'down'][$server['redis']]);
    }
    $add('syslog', 'scroll-text', 'options', $say($server['syslog'] ? 'pilot_syslog_on_value' : 'pilot_syslog_off_value'), [$row('logged', $facts['covered'])], $server['syslog'] ? 'on' : 'free');

    // What stops with each part. The database holds everything.
    $hits = [
        'directory' => ['people'],
        'api' => ['people'],
        'crypto' => ['people', 'api', 'linux'],
        'tasks' => ['backup', 'mail', 'linux', 'people'],
        'mail' => ['people'],
        'live' => ['people'],
        'cores' => ['tasks', 'people'],
        'redis' => ['people'],
    ];
    foreach ($hits as $id => $others) {
        foreach ($others as $other) {
            if (isset($organs[$id], $organs[$other]) && $organs[$other]['state'] !== 'free' && $organs[$id]['state'] !== 'free') {
                $organs[$id]['hits'][$other] = $say('pilot_hit_' . $id . '_' . $other);
            }
        }
    }
    foreach ($organs as $id => $organ) {
        if (in_array($id, ['base', 'backup', 'cores', 'redis', 'syslog'], true) === false && $organ['state'] !== 'free') {
            $organs['base']['hits'][$id] = $say('pilot_hit_base');
        }
        $organs[$id]['pageTitle'] = $pages[$organ['page']] ?? '';
    }

    return array_values($organs);
}
