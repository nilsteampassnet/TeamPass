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
 * Indicators of the control centre of the administrators: today's figure, its goal, where it goes. A goal is a
 * share or a delay rather than a number, so that it means the same for ten accounts and for a thousand.
 * DB-free and session-free (tests/Unit/PilotLogicTest.php).
 *
 * @file      pilot_gauges_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/pilot_logic.php';

/** Days after which a secret link nobody opened should not be open any more. */
const PILOT_UNREAD_DAYS = 2;
/** Goals. */
const PILOT_GOAL_USED = 80;
const PILOT_GOAL_REFUSED = 20;
const PILOT_GOAL_WEAK = 5;
const PILOT_GOAL_BACKUP = 24;
const PILOT_GOAL_WAIT = 90;
const PILOT_GOAL_DISK = 20;
const PILOT_GOAL_LOGS = 365;

/**
 * The 16 indicators, 4 for each subject of the menu.
 *
 * `value`: null when there is nothing to count. `line`: the goal, in the unit of the value. `fill`: share of
 * the goal reached, 1 only when it is. `state`: 'good', 'watch' or 'act'. `way`: whether it gets better.
 * `kept`: where the past comes from. `decision`: the one waiting about it, `page`: where it is dealt with.
 *
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param array<string, mixed>                                 $facts    What pilotFacts() read
 * @param array<int, string>                                   $waiting  Ids of the decisions waiting
 * @param array<string, string>                                $pages    Page => title
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<int, array<string, mixed>>
 */
function pilotGauges(array $SETTINGS, array $facts, array $waiting, array $pages, callable $say): array
{
    $figures = $facts['figures'];
    $server = $facts['server'];
    $all = count($facts['people']);
    $gauges = [];
    $add = static function (string $id, string $icon, string $topic, ?int $value, string $state, float $fill, array $more) use (&$gauges, $facts, $waiting, $pages, $say): void {
        $past = $facts['past'][$id] ?? null;
        if ($past !== null) {
            // The logs are read four times an hour, today's figure now
            $past[count($past) - 1] = $value;
        }
        $decision = current(array_intersect($more['decisions'] ?? [], $waiting));
        $page = $more['page'];
        $gauges[] = array_diff_key($more, ['decisions' => 1, 'goal' => 1, 'what' => 1, 'rises' => 1]) + [
            'id' => $id,
            'icon' => 'i-lucide-' . $icon,
            'topic' => $topic,
            'name' => $say('pilot_gauge_' . $id),
            'short' => $say('pilot_gauge_' . $id . '_short'),
            'what' => $say('pilot_gauge_' . $id . '_what', $more['what'] ?? []),
            'goal' => $say('pilot_gauge_' . $id . '_goal', $more['goal'] ?? []),
            'value' => $value,
            'of' => null,
            'unit' => '',
            'line' => 0,
            'state' => $state,
            // A full petal is a goal reached, an empty one could not be seen
            'fill' => $state === 'good' ? 1 : round(max(0.12, min(0.92, $fill)), 2),
            'past' => $past,
            'kept' => 'now',
            'decision' => $decision === false ? '' : $decision,
            'page' => $page,
            'pageTitle' => $pages[$page] ?? '',
        ] + pilotTrend($past, ($more['rises'] ?? false) === true, $say);
    };
    $unit = static fn (string $key, ?int $value): string => $say('pilot_unit_' . $key . ($value === 1 ? '_one' : '_many'));
    $said = static fn (string $text): array => ['trend' => $text, 'way' => 'flat'];
    // Something nobody wants: the petal empties as it grows
    $few = static fn (int $value): float => 1 / (1 + $value);

    // ---- people
    $active = $figures['active'];
    $line = (int) ceil($all * PILOT_GOAL_USED / 100);
    $add('active', 'user-check', 'people', $active, $active >= $line ? 'good' : 'watch', $all === 0 ? 1 : $active / $all, [
        'of' => $all, 'line' => $line, 'rises' => true, 'kept' => 'log', 'page' => 'users', 'goal' => ['n' => $line], 'what' => ['days' => PILOT_DAYS],
    ]);
    $locked = $figures['locked'];
    $add('locked', 'lock', 'people', $locked, $locked === 0 ? 'good' : 'act', $few($locked), [
        'unit' => $unit('accounts', $locked), 'kept' => 'daily', 'decisions' => ['unlock'], 'page' => 'users',
    ]);
    $asleep = $figures['asleep'];
    $add('asleep', 'moon', 'people', $asleep, $asleep === 0 ? 'good' : 'watch', $all === 0 ? 1 : 1 - $asleep / $all, [
        'unit' => $unit('accounts', $asleep), 'kept' => 'daily', 'decisions' => ['away'], 'page' => 'users', 'what' => ['days' => PILOT_AWAY_DAYS],
    ]);
    ['created' => $created, 'ready' => $ready] = $figures;
    $add('ready', 'key-round', 'people', $created === 0 ? null : $ready, $ready >= $created ? 'good' : 'watch', $created === 0 ? 1 : $ready / $created, [
        'of' => $created === 0 ? null : $created, 'line' => $created, 'page' => 'tasks',
    ] + ($created === 0 ? $said($say('pilot_gauge_ready_none')) : []));

    // ---- security
    $factor = $figures['factor'];
    $add('factor', 'smartphone', 'security', $factor, $factor >= 100 ? 'good' : ($factor >= 50 ? 'watch' : 'act'), $factor / 100, [
        'unit' => '%', 'line' => 100, 'rises' => true, 'kept' => 'daily', 'decisions' => ['factor', 'method'], 'page' => '2fa',
        'what' => ['n' => count(array_filter($facts['people'], static fn (array $person): bool => $person['factor'])), 'all' => $all],
    ]);
    $refused = $facts['refused'];
    $usual = pilotUsual(array_slice($facts['past']['refused'] ?? [], 0, -1));
    $add('refused', 'shield-alert', 'security', $refused, $facts['attacker'] !== null ? 'act' : ($refused < PILOT_GOAL_REFUSED ? 'good' : 'watch'), PILOT_GOAL_REFUSED / max(1, $refused), [
        'unit' => $say('pilot_unit_day'), 'line' => PILOT_GOAL_REFUSED, 'kept' => 'log', 'decisions' => ['ip'], 'page' => 'utilities.logs', 'goal' => ['n' => PILOT_GOAL_REFUSED],
    ] + ($usual === null ? [] : ['trend' => $say('pilot_trend_usual', ['n' => $usual]), 'way' => $refused > max(PILOT_GOAL_REFUSED, 2 * $usual) ? 'worse' : 'flat']));
    ['weak' => $weak, 'expired' => $expired, 'shared' => $shared] = $figures;
    $line = intdiv($shared * PILOT_GOAL_WEAK, 100);
    $add('weak', 'key-square', 'security', $weak, $weak <= $line ? 'good' : ($weak <= $shared / 4 ? 'watch' : 'act'), max(1, $line) / max(1, $weak), [
        'of' => $shared, 'line' => $line, 'kept' => 'daily', 'page' => 'reports', 'goal' => ['n' => PILOT_GOAL_WEAK],
    ]);
    $links = $figures['links'];
    $add('links', 'send', 'security', $links, $links === 0 ? 'good' : 'watch', $few($links), [
        'unit' => $unit('links', $links), 'kept' => 'log', 'decisions' => ['links'], 'page' => 'uploads', 'what' => ['days' => PILOT_UNREAD_DAYS],
    ] + ((int) ($SETTINGS['otv_is_enabled'] ?? 0) === 1 ? $said($say('pilot_gauge_links_life', ['days' => pilotCount(max(1, (int) ($SETTINGS['otv_expiration_period'] ?? 7)), 'pilot_days', $say)])) : []));

    // ---- server
    $backup = $figures['backup'];
    $add('backup', 'archive', 'server', $backup, $backup === null || $backup > 7 * 24 ? 'act' : ($backup <= PILOT_GOAL_BACKUP ? 'good' : 'watch'), PILOT_GOAL_BACKUP / max(1, $backup ?? 1000), [
        'unit' => $unit('hours', $backup), 'line' => PILOT_GOAL_BACKUP, 'kept' => 'log', 'decisions' => ['backup'], 'page' => 'backups', 'goal' => ['n' => PILOT_GOAL_BACKUP],
    ] + $said($backup === null ? $say('pilot_step_never') : $server['backupDate']));
    // A quiet day has no task: the last days say it
    $waits = array_filter(array_slice($facts['past']['wait'] ?? [], -7), static fn (int|float|null $wait): bool => $wait !== null);
    $wait = $waits === [] ? null : (int) end($waits);
    $add('wait', 'hourglass', 'server', $wait, $wait === null || $wait <= PILOT_GOAL_WAIT ? 'good' : ($wait <= 10 * PILOT_GOAL_WAIT ? 'watch' : 'act'), PILOT_GOAL_WAIT / max(1, $wait ?? 1), [
        'unit' => $unit('seconds', $wait), 'line' => PILOT_GOAL_WAIT, 'kept' => 'log', 'decisions' => ['cron', 'tasks'], 'page' => 'tasks', 'goal' => ['n' => PILOT_GOAL_WAIT],
    ]);
    $disk = $figures['disk'];
    $add('disk', 'hard-drive', 'server', $disk, $disk === null || $disk >= PILOT_GOAL_DISK ? 'good' : ($disk >= PILOT_GOAL_DISK / 4 ? 'watch' : 'act'), ($disk ?? 0) / PILOT_GOAL_DISK, [
        'unit' => $say('pilot_unit_gb'), 'line' => PILOT_GOAL_DISK, 'rises' => true, 'kept' => 'daily', 'page' => 'utilities.health', 'goal' => ['n' => PILOT_GOAL_DISK],
    ]);
    $failed = $server['failed'];
    $add('failed', 'circle-x', 'server', $failed, $failed === 0 ? 'good' : ($failed < 5 ? 'watch' : 'act'), $few($failed), [
        'unit' => $say('pilot_unit_day'), 'kept' => 'log', 'page' => 'tasks',
    ]);

    // ---- compliance
    $review = $facts['review'];
    if ($review !== null) {
        $done = $review['total'] - $review['pending'];
        $add('review', 'list-checks', 'proof', $done, 'watch', $done / max(1, $review['total']), [
            'of' => $review['total'], 'line' => $review['total'], 'decisions' => ['review'], 'page' => 'reviews',
        ] + $said($say('pilot_gauge_review_left', ['n' => $review['pending']])));
    } else {
        $reviewed = $figures['reviewed'];
        $recent = is_int($reviewed) && $reviewed <= PILOT_GOAL_LOGS;
        $add('review', 'list-checks', 'proof', null, $recent ? 'good' : 'watch', 0, [
            'page' => 'reviews',
        ] + $said($say($reviewed === false ? 'pilot_gauge_review_off' : ($reviewed === null ? 'pilot_gauge_review_never' : 'pilot_gauge_review_last'), ['n' => (int) $reviewed])));
    }
    $add('expired', 'calendar-clock', 'proof', $expired, $expired === 0 ? 'good' : ($expired <= $shared / 10 ? 'watch' : 'act'), 1 - $expired / max(1, $shared), [
        'unit' => $unit('items', $expired), 'kept' => 'daily', 'page' => 'reports',
    ]);
    $printers = (int) ($SETTINGS['allow_print'] ?? 0) === 1 ? pilotRoleList($SETTINGS['roles_allowed_to_print_select'] ?? '') : [];
    $using = count(pilotPrintingRoles($facts, $printers));
    // Below this, the logs are too young to say that a right is unused
    $wide = $facts['covered'] >= PILOT_MIN_DAYS && count($printers) > $using;
    $add('export', 'printer', 'proof', count($printers), $wide ? 'watch' : 'good', $using / max(1, count($printers)), [
        'of' => max(count($facts['roles']), count($printers)), 'line' => $using, 'decisions' => ['print'], 'page' => 'uploads',
    ] + $said($printers === [] ? '' : pilotCount($using, 'pilot_gauge_export_used', $say)));
    ['logged' => $logged, 'born' => $born] = $figures;
    $goal = min(PILOT_GOAL_LOGS, max(0, $born - 1));
    $add('covered', 'scroll-text', 'proof', $logged, $logged >= $goal ? 'good' : 'watch', $logged / max(1, $goal), [
        'unit' => $unit('days', $logged), 'line' => $goal, 'decisions' => ['syslog'], 'page' => 'utilities.logs', 'goal' => ['n' => PILOT_GOAL_LOGS],
    ] + $said($figures['loggedFrom'] === '' ? '' : $say('pilot_gauge_covered_from', ['date' => $figures['loggedFrom']])));

    return $gauges;
}

/**
 * Where an indicator goes: the difference between the first and the last day known.
 *
 * @param array<int, float|int|null>|null                      $past  The last days, the oldest first
 * @param bool                                                 $rises More is better
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array{trend: string, way: string}
 */
function pilotTrend(?array $past, bool $rises, callable $say): array
{
    $known = array_filter($past ?? [], static fn (int|float|null $value): bool => $value !== null);
    if (count($known) < 2) {
        return ['trend' => '', 'way' => 'flat'];
    }
    $days = array_key_last($known) - array_key_first($known);
    $move = (int) round(end($known) - reset($known));

    return $move === 0
        ? ['trend' => pilotCount($days, 'pilot_trend_same', $say), 'way' => 'flat']
        : ['trend' => pilotCount($days, 'pilot_trend', $say, ['move' => ($move > 0 ? '+' : '−') . abs($move)]), 'way' => $move > 0 === $rises ? 'better' : 'worse'];
}

/**
 * Usual value of an indicator: half of the days are above, half below. One bad night does not move it.
 *
 * @param array<int, float|int|null> $past The last days
 *
 * @return int|null Null below a week
 */
function pilotUsual(array $past): ?int
{
    $known = array_values(array_filter($past, static fn (int|float|null $value): bool => $value !== null));
    if (count($known) < 7) {
        return null;
    }
    sort($known);

    return (int) $known[intdiv(count($known), 2)];
}
