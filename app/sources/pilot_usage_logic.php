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
 * What the vault is used for, without the database: what is asked, the bars and the lines of the ranks.
 *
 * @file      pilot_usage_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/** What is counted, with the actions of the log each one reads. Duplicating an item logs its creation too. */
const PILOT_USAGE_KINDS = [
    'open' => ['at_shown'],
    'copy' => ['at_password_copied'],
    'show' => ['at_password_shown', 'at_password_shown_edit_form'],
    'make' => ['at_creation'],
];
/** Lines of each rank, at most. */
const PILOT_USAGE_LINES = 50;

/**
 * What the page of the use is asked, brought back to what can be read.
 *
 * @param array<string, mixed> $data What the browser sent: from, to, bars and until as for the logs, before (first day of
 *                                   the period before), kind, by, api, personal
 * @param int                  $now  Current time
 *
 * @return array{from: int, to: int, bounds: array<int, int>, before: int, kind: string, by: string, api: bool, personal: bool}
 *         `before` is 0 when there is nothing to compare with
 */
function pilotUsageAsked(array $data, int $now): array
{
    $asked = pilotLogAsked($data, $now);
    // Without a bar that can be read, the period is one bar
    $bounds = $asked['bounds'] === [] ? [$asked['from'], $asked['to']] : $asked['bounds'];
    $before = pilotMoment($data['before'] ?? null) ?? 0;

    return [
        'from' => $asked['from'],
        'to' => $asked['to'],
        'bounds' => $bounds,
        'before' => $before < $bounds[0] ? $before : 0,
        'kind' => is_string($data['kind'] ?? null) && isset(PILOT_USAGE_KINDS[$data['kind']]) ? $data['kind'] : 'open',
        'by' => ($data['by'] ?? '') === 'people' ? 'people' : 'roles',
        'api' => ($data['api'] ?? true) !== false,
        'personal' => ($data['personal'] ?? false) === true,
    ];
}

/**
 * Numbers of each bar, and of the period before.
 *
 * @param array<int, array<string, mixed>> $rows Rows kind, bar, n. The bars count from 1, 0 is the period before
 * @param int                              $bars Bars drawn
 *
 * @return array{before: array<string, int>, bars: array<int, array<string, int>>}
 */
function pilotUsageBars(array $rows, int $bars): array
{
    $counts = array_fill(0, $bars + 1, array_fill_keys(array_keys(PILOT_USAGE_KINDS), 0));
    foreach ($rows as $row) {
        if (isset($counts[(int) $row['bar']][$row['kind']])) {
            $counts[(int) $row['bar']][$row['kind']] += (int) $row['n'];
        }
    }

    return ['before' => $counts[0], 'bars' => array_slice($counts, 1)];
}
