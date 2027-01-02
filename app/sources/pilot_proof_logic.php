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

/** Days read when none is asked. */
const PILOT_LOG_DAYS = 30;
/** Bars drawn at once, at most. */
const PILOT_LOG_BARS = 100;
/** Lines read at once by the page, and written at most in a file. */
const PILOT_LOG_SHOWN = 500;
const PILOT_LOG_WRITTEN = 20000;
/** Kinds of events, with the log each one stands in, and the types of logs_filter_logic.php it reads there. */
const PILOT_LOG_KINDS = [
    'seen' => ['log' => 'items'], 'changed' => ['log' => 'items'],
    'entry' => ['log' => 'system', 'type' => 'connections'], 'refused' => ['log' => 'system', 'type' => 'failed'],
    'admin' => ['log' => 'system', 'type' => 'admin'], 'error' => ['log' => 'system', 'type' => 'errors'],
    'sent' => ['log' => 'sent'], 'card' => ['log' => 'cards'], 'article' => ['log' => 'articles'],
];
/** Logs that can be cleaned up. The one of the Secure Sends follows its own delay, and nothing else. */
const PILOT_LOG_CLEANED = ['items', 'system', 'cards', 'articles'];
/** What lets somebody see an item. Everything else in its log changes it. */
const PILOT_LOG_SEEN = [
    'at_shown', 'at_access', 'at_export', 'at_password_shown', 'at_password_shown_edit_form', 'at_password_copied', 'at_webauthn_credential_used',
];
/** Actions on an item that have their own sentence, pilot_log_<action>. The others are told by their name. */
const PILOT_LOG_TOLD = [
    'at_shown', 'at_access', 'at_export', 'at_password_shown', 'at_password_shown_edit_form', 'at_password_copied',
    'at_creation', 'at_modification', 'at_delete', 'at_restored', 'at_copy', 'at_moved', 'at_import',
];

/** Management of the accounts by the control centre: like USER_LOGS_ACCOUNT_EVENTS, the detail is the id of an account. */
const PILOT_LOG_ACCOUNT_EVENTS = ['user_purged', 'pilot_roles_changed', 'pilot_factor_changed', 'pilot_card_changed', 'pilot_shared_changed_on', 'pilot_shared_changed_off', 'pilot_session_cap_changed'];

/**
 * Start or end of a day or of an hour, where the server is. A day lasts 23 or 25 hours twice a year.
 *
 * @param mixed $moment Y-m-d, or Y-m-d\TH for an hour
 * @param bool  $isEnd  What follows it, instead of its first second
 *
 * @return int|null Null when it is not a moment
 */
function pilotMoment(mixed $moment, bool $isEnd = false): ?int
{
    if (is_string($moment) === false || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T([01]\d|2[0-3]))?$/D', $moment, $parts) !== 1
        || checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) === false
    ) {
        return null;
    }
    $day = substr($moment, 0, 10);
    if ($isEnd && ($parts[4] ?? '23') === '23') {
        return max(0, (int) strtotime($day . ' +1 day'));
    }

    $start = (int) strtotime(sprintf('%s %02d:00', $day, (int) ($parts[4] ?? 0) + ($isEnd ? 1 : 0)));
    // The hour that comes twice in autumn starts with its first time
    if (date('Y-m-d H', $start - 3600) === date('Y-m-d H', $start)) {
        $start -= 3600;
    }

    return max(0, $start);
}

/**
 * What the journal is asked, brought back to what can be read.
 *
 * @param array<string, mixed> $data What the browser sent: from, to, bars and until (see pilotMoment()), kind, term, most,
 *                                   person, role, folder, scope, action, channel
 * @param int                  $now  Current time
 *
 * @return array{from: int, to: int, bounds: array<int, int>, kind: string, term: string, most: int, person: int, role: int, folder: int, scope: string, action: string, channel: string}
 *         `bounds` is the start of each bar, then the end of the last one. Empty when nothing is drawn
 */
function pilotLogAsked(array $data, int $now): array
{
    $from = pilotMoment($data['from'] ?? null);
    $to = pilotMoment($data['to'] ?? null, true) ?? pilotMoment($data['from'] ?? null, true);
    if ($from !== null && $to <= $from) {
        [$from, $to] = [(int) pilotMoment($data['to']), pilotMoment($data['from'], true)];
    }
    $bars = array_values(is_array($data['bars'] ?? null) ? array_slice($data['bars'], 0, PILOT_LOG_BARS) : []);
    $bounds = array_map(static fn (mixed $bar): ?int => pilotMoment($bar), $bars);
    $bounds[] = pilotMoment($data['until'] ?? null, true);
    $sorted = $bounds;
    sort($sorted);
    $number = static fn (string $name): int => is_int($data[$name] ?? null) ? max(0, $data[$name]) : 0;
    $text = static fn (string $name): string => is_string($data[$name] ?? null) ? $data[$name] : '';

    return [
        'from' => $from ?? (int) strtotime('today -' . (PILOT_LOG_DAYS - 1) . ' days', $now),
        'to' => $to ?? (int) strtotime('tomorrow', $now),
        'bounds' => $bars === [] || in_array(null, $bounds, true) || $sorted !== $bounds ? [] : array_map('intval', $bounds),
        'kind' => isset(PILOT_LOG_KINDS[$text('kind')]) ? $text('kind') : '',
        'term' => mb_substr(trim($text('term')), 0, 100),
        'most' => max(1, min(PILOT_LOG_SHOWN, (int) ($data['most'] ?? 0))),
        'person' => $number('person'),
        'role' => $number('role'),
        'folder' => $number('folder'),
        'scope' => in_array($text('scope'), ['shared', 'personal'], true) ? $text('scope') : '',
        'action' => $text('action'),
        'channel' => in_array($text('channel'), ['web', 'api'], true) ? $text('channel') : '',
    ];
}

/**
 * What a clean-up of the logs erases: what is on the page, and nothing that was written since it was counted.
 *
 * @param array<string, mixed> $data What the browser sent, see pilotLogAsked(), with `at`, when it was counted
 * @param int                  $now  Current time
 *
 * @return array<string, mixed>|null From pilotLogAsked(). Null without a period: nothing is erased by default
 */
function pilotLogToClean(array $data, int $now): ?array
{
    if (pilotMoment($data['from'] ?? null) === null || pilotMoment($data['to'] ?? null) === null) {
        return null;
    }
    // A kind or a filter that is not understood would widen what is erased
    foreach (['kind', 'scope', 'action', 'channel'] as $name) {
        if (isset($data[$name]) && is_string($data[$name]) === false) {
            return null;
        }
    }
    foreach (['person', 'role', 'folder'] as $name) {
        if (isset($data[$name]) && (is_int($data[$name]) === false || $data[$name] <= 0)) {
            return null;
        }
    }
    $asked = pilotLogAsked($data, $now);
    foreach (['kind', 'scope', 'channel'] as $name) {
        if ($asked[$name] !== ($data[$name] ?? '')) {
            return null;
        }
    }
    $at = is_int($data['at'] ?? null) ? min($now, $data['at']) : $now;

    return ['to' => min($asked['to'], $at)] + $asked;
}

/**
 * Events of each bar.
 *
 * @param array<int, array<string, mixed>> $rows Rows kind, bar (from 1, as INTERVAL() of the database counts), n
 * @param int                              $bars Bars drawn
 *
 * @return array<int, array<string, int>> Kind => number of events, for all the bars
 */
function pilotLogBars(array $rows, int $bars): array
{
    $counts = $bars > 0 ? array_fill(0, $bars, array_fill_keys(array_keys(PILOT_LOG_KINDS), 0)) : [];
    foreach ($rows as $row) {
        if (isset($counts[(int) $row['bar'] - 1][$row['kind']])) {
            $counts[(int) $row['bar'] - 1][$row['kind']] += (int) $row['n'];
        }
    }

    return $counts;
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
