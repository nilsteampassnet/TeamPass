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
 * Decisions of the pages of the control centre that hold the evidence: what the journal of the activity is
 * asked, how its events are counted by day and told in a sentence. No access to the database here.
 *
 * @file      pilot_proof_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/** Days drawn by the page of the logs. */
const PILOT_LOG_DAYS = 30;
/** Lines read at once by the page, and written at most in a file. */
const PILOT_LOG_SHOWN = 500;
const PILOT_LOG_WRITTEN = 20000;
/** Seconds of the slices the events are counted by: every time zone starts its day on one of them. */
const PILOT_LOG_SLICE = 900;
/** Kinds of events, with the types of logs_filter_logic.php each one reads. The first two stand in the log of the items. */
const PILOT_LOG_KINDS = ['seen' => [], 'changed' => [], 'entry' => ['connections'], 'refused' => ['failed'], 'admin' => ['admin']];
/** What lets somebody see an item. Everything else in its log changes it. */
const PILOT_LOG_SEEN = [
    'at_shown', 'at_access', 'at_export', 'at_password_shown', 'at_password_shown_edit_form', 'at_password_copied', 'at_webauthn_credential_used',
];
/** Actions on an item that have their own sentence, pilot_log_<action>. The others are told by their name. */
const PILOT_LOG_TOLD = [
    'at_shown', 'at_access', 'at_export', 'at_password_shown', 'at_password_shown_edit_form', 'at_password_copied',
    'at_creation', 'at_modification', 'at_delete', 'at_restored', 'at_copy', 'at_moved', 'at_import',
];

/**
 * What the journal is asked, brought back to what can be read.
 *
 * @param array<string, mixed> $data What the browser sent: from, to (Y-m-d), kind, term, most
 * @param int                  $now  Current time
 *
 * @return array{first: int, from: int, to: int, kind: string, term: string, most: int} `first` is the first day drawn
 */
function pilotLogAsked(array $data, int $now): array
{
    $first = (int) strtotime('today -' . (PILOT_LOG_DAYS - 1) . ' days', $now);
    $end = (int) strtotime('tomorrow', $now);
    $day = static function (mixed $value) use ($first, $end): ?int {
        $at = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? strtotime($value) : false;

        return $at === false || $at < $first || $at >= $end ? null : $at;
    };
    $from = $day($data['from'] ?? null);
    $to = $day($data['to'] ?? null) ?? $from;
    if ($from !== null && $to < $from) {
        [$from, $to] = [$to, $from];
    }
    $kind = is_string($data['kind'] ?? null) && isset(PILOT_LOG_KINDS[$data['kind']]) ? $data['kind'] : '';

    return [
        'first' => $first,
        'from' => $from ?? $first,
        // A day lasts 23 or 25 hours twice a year
        'to' => $to === null ? $end : (int) strtotime('+1 day', $to),
        'kind' => $kind,
        'term' => is_string($data['term'] ?? null) ? mb_substr(trim($data['term']), 0, 100) : '',
        'most' => max(1, min(PILOT_LOG_SHOWN, (int) ($data['most'] ?? 0))),
    ];
}

/**
 * Events of each day.
 *
 * @param array<int, array<string, mixed>> $slices Rows kind, slice (time divided by PILOT_LOG_SLICE), n
 * @param int                              $first  First day drawn
 *
 * @return array<int, array{day: string, counts: array<string, int>}> The oldest day first, all of them
 */
function pilotLogDays(array $slices, int $first): array
{
    $days = [];
    for ($rank = 0; $rank < PILOT_LOG_DAYS; ++$rank) {
        $days[date('Y-m-d', (int) strtotime('+' . $rank . ' days', $first))] = array_fill_keys(array_keys(PILOT_LOG_KINDS), 0);
    }
    foreach ($slices as $row) {
        $day = date('Y-m-d', (int) $row['slice'] * PILOT_LOG_SLICE);
        if (isset($days[$day][$row['kind']])) {
            $days[$day][$row['kind']] += (int) $row['n'];
        }
    }

    return array_map(static fn (string $day, array $counts): array => ['day' => $day, 'counts' => $counts], array_keys($days), $days);
}

/**
 * Sentence of an action on an item, with the marks #who# and #what#.
 *
 * @param string                                               $action     Action of the log
 * @param bool                                                 $isPassword The change is the one of the password
 * @param bool                                                 $isLink     Somebody outside opened a link
 * @param callable(string, array<string, string|int>=): string $say        Text of a language key
 *
 * @return string
 */
function pilotLogSentence(string $action, bool $isPassword, bool $isLink, callable $say): string
{
    if ($isLink) {
        return $say('pilot_log_link');
    }
    if ($isPassword) {
        return $say('pilot_log_password');
    }

    return in_array($action, PILOT_LOG_TOLD, true)
        ? $say('pilot_log_' . $action)
        : $say('pilot_log_other', ['action' => $say($action === '' ? 'action' : $action)]);
}

/**
 * Who acts the most, by person and by role. Somebody who holds several roles counts in each of them.
 *
 * @param array<int, int>             $acts  Account => number of events
 * @param array<int, array<int, int>> $roles Account => its roles
 * @param int                         $most  Lines kept
 *
 * @return array{people: array<int, int>, roles: array<int, int>} Id => number of events, the most active first
 */
function pilotLogRanks(array $acts, array $roles, int $most): array
{
    $byRole = [];
    foreach ($acts as $person => $n) {
        foreach (array_unique($roles[$person] ?? []) as $role) {
            $byRole[$role] = ($byRole[$role] ?? 0) + $n;
        }
    }
    arsort($acts);
    arsort($byRole);

    return ['people' => array_slice($acts, 0, $most, true), 'roles' => array_slice($byRole, 0, $most, true)];
}
