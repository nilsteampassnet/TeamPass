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
 * Pages of the control centre that settle something, without the database: their rules, written as
 * sentences, and what is checked before a change (pilot_pages.functions.php).
 *
 * @file      pilot_pages_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/pilot_logic.php';

/** Rights a role can give on a folder, in roles_values. '' closes it. */
const PILOT_RIGHTS = ['', 'R', 'NDNE', 'NE', 'ND', 'W'];
/** Rights changed at once, at most: a change must fit in one line of the journal. */
const PILOT_RIGHTS_AT_ONCE = 5000;
/** What an account can be. */
const PILOT_ACCOUNT_STATES = ['open', 'off', 'trash'];

/**
 * Rules of each page. `switch`: setting that turns the rule on. `knobs`: settings changed inside the
 * sentence, with the values offered and the one in use when nothing is stored. `needs`: setting without
 * which the rule does nothing.
 */
const PILOT_RULES = [
    'accounts' => [
        'asleep' => ['icon' => 'moon', 'switch' => 'inactive_users_mgmt_enabled', 'knobs' => [
            'days' => ['setting' => 'inactive_users_mgmt_inactivity_days', 'values' => ['30', '60', '90', '180', '365'], 'default' => '90'],
            'grace' => ['setting' => 'inactive_users_mgmt_grace_days', 'values' => ['0', '7', '15', '30'], 'default' => '7'],
            'action' => ['setting' => 'inactive_users_mgmt_action', 'values' => ['disable', 'soft_delete', 'hard_delete'], 'default' => 'disable'],
        ]],
        'leaver' => ['icon' => 'log-out', 'switch' => 'leaver_risk_enabled'],
        'mark' => ['icon' => 'key-round', 'switch' => 'leaver_risk_auto_flag', 'needs' => 'leaver_risk_enabled'],
        'extension' => ['icon' => 'puzzle', 'switch' => 'api_enabled_for_new_users', 'needs' => 'api'],
    ],
    'rights' => [
        'several' => ['icon' => 'layers', 'knobs' => [
            'winner' => ['setting' => 'roles_access_resolution', 'values' => ['restrictive', 'permissive'], 'default' => 'restrictive'],
        ]],
        'inherit' => ['icon' => 'folder-tree', 'switch' => 'subfolder_rights_as_parent'],
        'own' => ['icon' => 'folder-lock', 'switch' => 'enable_pf_feature'],
    ],
];

/**
 * Words of a value inside a sentence.
 *
 * @param string                                               $knob  Name of the place in the sentence
 * @param string                                               $value Value of the setting
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return string
 */
function pilotRuleWord(string $knob, string $value, callable $say): string
{
    if ($knob === 'days') {
        return pilotCount((int) $value, 'pilot_rule_days', $say);
    }
    if ($knob === 'grace') {
        return (int) $value === 0 ? $say('pilot_rule_at_once') : pilotCount((int) $value, 'pilot_rule_after', $say);
    }

    return $say('pilot_rule_' . $knob . '_' . $value);
}

/**
 * Rules of a page, as sentences.
 *
 * @param string                                               $page     Key of PILOT_RULES
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<int, array<string, mixed>>
 */
function pilotRules(string $page, array $SETTINGS, callable $say): array
{
    $rules = [];
    foreach (PILOT_RULES[$page] ?? [] as $id => $rule) {
        $knobs = [];
        foreach ($rule['knobs'] ?? [] as $name => $knob) {
            $value = trim((string) ($SETTINGS[$knob['setting']] ?? '')) === '' ? $knob['default'] : (string) $SETTINGS[$knob['setting']];
            // A value set elsewhere stays offered as it is, when it can be read
            $values = in_array($value, $knob['values'], true) || ctype_digit($knob['default']) === false
                ? $knob['values']
                : array_merge($knob['values'], [(string) (int) $value]);
            $value = in_array($value, $values, true) ? $value : ($values === $knob['values'] ? $knob['default'] : (string) (int) $value);
            sort($values, ctype_digit($knob['default']) ? SORT_NUMERIC : SORT_REGULAR);
            $values = ctype_digit($knob['default']) ? $values : $knob['values'];
            $knobs[$name] = [
                'value' => $value,
                'choices' => array_map(static fn (string $choice): array => ['id' => $choice, 'name' => pilotRuleWord((string) $name, $choice, $say)], $values),
            ];
        }
        $rules[] = [
            'id' => $id,
            'icon' => 'i-lucide-' . $rule['icon'],
            'text' => $say('pilot_rule_' . $id),
            'help' => $say('pilot_rule_' . $id . '_help'),
            'on' => isset($rule['switch']) ? (int) ($SETTINGS[$rule['switch']] ?? 0) === 1 : null,
            'idle' => isset($rule['needs']) && (int) ($SETTINGS[$rule['needs']] ?? 0) !== 1 ? $say('pilot_rule_' . $id . '_idle') : '',
            'knobs' => $knobs,
        ];
    }

    return $rules;
}

/**
 * Settings to write for the rules an administrator changed.
 *
 * @param string                           $page  Key of PILOT_RULES
 * @param array<int, array<string, mixed>> $rules Rules as they are, from pilotRules()
 * @param mixed                            $asked Rule => {on, knobs}, from the browser
 *
 * @return array<string, string>|null Setting => value, null when a rule or a value is not offered
 */
function pilotRuleSettings(string $page, array $rules, mixed $asked): ?array
{
    if (is_array($asked) === false) {
        return null;
    }
    $rules = array_column($rules, null, 'id');
    $settings = [];
    foreach ($asked as $id => $wanted) {
        $rule = $rules[$id] ?? null;
        if ($rule === null || is_array($wanted) === false) {
            return null;
        }
        $known = PILOT_RULES[$page][$id];
        if (isset($known['switch']) && is_bool($wanted['on'] ?? null)) {
            if ($wanted['on'] !== $rule['on']) {
                $settings[$known['switch']] = $wanted['on'] ? '1' : '0';
            }
        }
        foreach ((array) ($wanted['knobs'] ?? []) as $name => $value) {
            $offered = array_column($rule['knobs'][$name]['choices'] ?? [], 'id');
            if (is_string($value) === false || in_array($value, $offered, true) === false) {
                return null;
            }
            if ($value !== $rule['knobs'][$name]['value']) {
                $settings[$known['knobs'][$name]['setting']] = $value;
            }
        }
    }

    return $settings;
}

/**
 * Login of an account before it went to the trash, which adds an end to it.
 *
 * @param string $login Login as stored
 *
 * @return string
 */
function pilotLoginBeforeTrash(string $login): string
{
    return (string) preg_replace('/_deleted_\d+$/', '', $login);
}

/**
 * Identifiers sent by the browser.
 *
 * @param mixed $value List of ids
 *
 * @return array<int, int> Without doubles
 */
function pilotIds(mixed $value): array
{
    if (is_array($value) === false) {
        return [];
    }

    return array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $value))));
}

/**
 * Roles of a person once some are added and others removed.
 *
 * @param array<int, int> $held   Roles given by hand
 * @param array<int, int> $add    Roles to give
 * @param array<int, int> $remove Roles to take back
 *
 * @return array<int, int> Sorted
 */
function pilotRolesAfter(array $held, array $add, array $remove): array
{
    $roles = array_values(array_unique(array_merge(array_diff($held, $remove), $add)));
    sort($roles);

    return $roles;
}

/**
 * Rights to write, checked against what the browser showed.
 *
 * @param mixed                 $asked   List of {role, folder, from, to}
 * @param array<int, int>       $roles   Roles that exist
 * @param array<int, int>       $folders Shared folders that exist
 *
 * @return array{before: array<string, string>, after: array<string, string>}|null `role:folder` => right,
 *         null when something is not offered
 */
function pilotRightsAsked(mixed $asked, array $roles, array $folders): ?array
{
    if (is_array($asked) === false || $asked === [] || count($asked) > PILOT_RIGHTS_AT_ONCE) {
        return null;
    }
    $roles = array_flip($roles);
    $folders = array_flip($folders);
    $before = $after = [];
    foreach ($asked as $cell) {
        if (is_array($cell) === false
            || isset($roles[(int) ($cell['role'] ?? 0)], $folders[(int) ($cell['folder'] ?? 0)]) === false
            || in_array($cell['from'] ?? null, PILOT_RIGHTS, true) === false
            || in_array($cell['to'] ?? null, PILOT_RIGHTS, true) === false
        ) {
            return null;
        }
        $key = (int) $cell['role'] . ':' . (int) $cell['folder'];
        $before[$key] = (string) $cell['from'];
        $after[$key] = (string) $cell['to'];
    }

    return ['before' => $before, 'after' => $after];
}
