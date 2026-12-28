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
 * The searches an administrator builds: what can be looked for, the conditions, and the rows that meet them.
 * No access to the database here.
 *
 * @file      pilot_search_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/stored_text_search.php';

/**
 * What can be looked for, with the fields of each one. The kind of a field is 'text', 'number', 'date' or 'choice'.
 * Its name is pilot_col_<field>, the one of a choice pilot_pick_<field>_<choice>.
 */
const PILOT_SEARCHES = [
    'items' => [
        'label' => 'text', 'folder' => 'text', 'strength' => 'choice', 'breach' => 'choice', 'readers' => 'number', 'changed' => 'date',
        'opened' => 'date', 'created' => 'date', 'due' => 'date', 'level' => 'choice',
    ],
    'accounts' => [
        'name' => 'text', 'login' => 'text', 'mail' => 'text', 'roles' => 'text', 'kind' => 'choice', 'state' => 'choice', 'origin' => 'choice',
        'factor' => 'choice', 'api' => 'choice', 'seen' => 'date', 'created' => 'date',
    ],
    'rights' => ['name' => 'text', 'login' => 'text', 'role' => 'text', 'folder' => 'text', 'access' => 'choice'],
];
/** Fields shown when none is chosen. */
const PILOT_SEARCH_SHOWN = [
    'items' => ['label', 'folder', 'strength', 'readers', 'changed'],
    'accounts' => ['name', 'roles', 'kind', 'state', 'seen'],
    'rights' => ['name', 'role', 'folder', 'access'],
];
/** Ways to compare a field, by kind. A date is read from today, unless it is written. */
const PILOT_SEARCH_WAYS = [
    'text' => ['has', 'hasnot', 'is'],
    'choice' => ['is', 'isnot'],
    'number' => ['least', 'most'],
    'date' => ['last', 'older', 'next', 'from', 'until', 'never'],
];
/** Rights as they are written in roles_values => name of the choice. */
const PILOT_SEARCH_RIGHTS = ['R' => 'r', 'NDNE' => 'ndne', 'NE' => 'ne', 'ND' => 'nd', 'W' => 'w'];
/** Conditions of a search, searches kept by an administrator, and rows sent to the page, at most. */
const PILOT_SEARCH_CONDITIONS = 12;
const PILOT_SEARCH_KEPT = 30;
const PILOT_SEARCH_ROWS = 200;

/**
 * What a search asks, checked against what is offered.
 *
 * @param array<string, mixed>                                                                    $data    What the browser sent: subject, any, conditions
 *                                                                                                         [field, way, value], columns, sort, down
 * @param array<string, array<string, array{kind: string, choices: array<int, string>}>> $offered Subject => field => what it is
 *
 * @return array{subject: string, any: bool, conditions: array<int, array{field: string, way: string, value: string|int}>, columns: array<int, string>, sort: string, down: bool}|null
 *         Null when a part of it is not offered: a condition left out silently would answer another question
 */
function pilotSearchAsked(array $data, array $offered): ?array
{
    $subject = is_string($data['subject'] ?? null) ? $data['subject'] : '';
    $asked = $data['conditions'] ?? [];
    if (isset($offered[$subject]) === false || is_array($asked) === false || count($asked) > PILOT_SEARCH_CONDITIONS) {
        return null;
    }
    $fields = $offered[$subject];
    $conditions = [];
    foreach ($asked as $condition) {
        $condition = is_array($condition) ? $condition : [];
        $field = is_string($condition['field'] ?? null) ? $condition['field'] : '';
        $way = is_string($condition['way'] ?? null) ? $condition['way'] : '';
        $value = is_scalar($condition['value'] ?? '') ? trim((string) ($condition['value'] ?? '')) : '';
        if (isset($fields[$field]) === false || in_array($way, PILOT_SEARCH_WAYS[$fields[$field]['kind']], true) === false) {
            return null;
        }
        $isNumber = in_array($way, ['least', 'most', 'last', 'older', 'next'], true);
        $isRight = match (true) {
            $way === 'never' => true,
            $isNumber => preg_match('/^\d{1,5}$/D', $value) === 1,
            in_array($way, ['from', 'until'], true) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1]),
            $fields[$field]['kind'] === 'choice' => in_array($value, $fields[$field]['choices'], true),
            default => $value !== '' && mb_strlen($value) <= 100,
        };
        if ($isRight === false) {
            return null;
        }
        $conditions[] = ['field' => $field, 'way' => $way, 'value' => $way === 'never' ? '' : ($isNumber ? (int) $value : $value)];
    }
    $names = array_keys($fields);
    $columns = array_values(array_filter($names, static fn (string $name): bool => in_array($name, is_array($data['columns'] ?? null) ? $data['columns'] : [], true)));
    $columns = $columns === [] ? array_values(array_intersect(PILOT_SEARCH_SHOWN[$subject], $names)) : $columns;
    $sort = is_string($data['sort'] ?? null) && in_array($data['sort'], $columns, true) ? $data['sort'] : $columns[0];

    return ['subject' => $subject, 'any' => ($data['any'] ?? false) === true, 'conditions' => $conditions, 'columns' => $columns, 'sort' => $sort, 'down' => ($data['down'] ?? false) === true];
}

/**
 * Tells whether a row meets the conditions.
 *
 * @param array<string, mixed>                                              $row        Texts as they are read, numbers, times (0 when there is none), names of choices
 * @param array<int, array{field: string, way: string, value: string|int}> $conditions From pilotSearchAsked()
 * @param bool                                                              $any        One of them is enough
 * @param int                                                               $now        Current time
 *
 * @return bool
 */
function pilotSearchKeeps(array $row, array $conditions, bool $any, int $now): bool
{
    foreach ($conditions as ['field' => $field, 'way' => $way, 'value' => $value]) {
        $held = $row[$field];
        $day = static fn (int $days): int => (int) strtotime(sprintf('%+d days', $days), $now);
        $isMet = match ($way) {
            'has' => str_contains(storedTextSearchFold((string) $held), storedTextSearchFold((string) $value)),
            'hasnot' => str_contains(storedTextSearchFold((string) $held), storedTextSearchFold((string) $value)) === false,
            'is' => storedTextSearchFold((string) $held) === storedTextSearchFold((string) $value),
            'isnot' => $held !== $value,
            'least' => (int) $held >= (int) $value,
            'most' => (int) $held <= (int) $value,
            'never' => (int) $held === 0,
            // Without a date, nothing says when: only 'never' finds it
            'last' => $held > 0 && $held <= $now && $held >= $day(-(int) $value),
            'older' => $held > 0 && $held < $day(-(int) $value),
            'next' => $held > $now && $held <= $day((int) $value),
            'from' => $held > 0 && $held >= strtotime((string) $value),
            'until' => $held > 0 && $held < strtotime($value . ' +1 day'),
            default => false,
        };
        if ($isMet === $any) {
            return $any;
        }
    }

    return $conditions === [] || $any === false;
}

/**
 * Sorts the rows found. A row without a value comes last, whatever the direction.
 *
 * @param array<int, array<string, mixed>> $rows Rows
 * @param string                           $sort Field
 * @param bool                             $down The highest first
 *
 * @return array<int, array<string, mixed>>
 */
function pilotSearchSort(array $rows, string $sort, bool $down): array
{
    $keys = array_map(static fn (array $row): string|int => is_int($row[$sort]) ? $row[$sort] : storedTextSearchFold((string) $row[$sort]), $rows);
    $isEmpty = static fn (string|int $key): bool => $key === '' || $key === 0;
    uksort($rows, static function (int $one, int $other) use ($keys, $down, $isEmpty): int {
        $empty = $isEmpty($keys[$one]) <=> $isEmpty($keys[$other]);
        if ($empty !== 0) {
            return $empty;
        }
        $order = is_int($keys[$one]) ? $keys[$one] <=> $keys[$other] : strnatcmp((string) $keys[$one], (string) $keys[$other]);

        return $order === 0 ? $one <=> $other : ($down ? -$order : $order);
    });

    return array_values($rows);
}

/**
 * Folders with the ones they stand in.
 *
 * @param array<int, array<string, mixed>> $folders Rows id, parent, name, a folder after the one it stands in
 *
 * @return array<int, string> Folder => "Parent / Child"
 */
function pilotFolderPaths(array $folders): array
{
    $paths = [];
    foreach ($folders as $folder) {
        $above = $paths[(int) $folder['parent']] ?? '';
        $paths[(int) $folder['id']] = ($above === '' ? '' : $above . ' / ') . $folder['name'];
    }

    return $paths;
}
