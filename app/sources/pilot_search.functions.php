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
 * The searches an administrator builds on the page of the reports: what is read for each subject, what is answered,
 * and the ones kept.
 *
 * @file      pilot_search.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_search_logic.php';
require_once __DIR__ . '/classification.functions.php';
require_once __DIR__ . '/renewal_logic.php';

/**
 * Fields that can be looked for here: a module turned off has nothing to say.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, array<string, array{kind: string, choices: array<int, string>}>> Subject => field => what it is
 */
function pilotSearchOffered(array $SETTINGS): array
{
    $choices = [
        'strength' => ['good', 'weak', 'unmeasured', 'empty'],
        'breach' => ['found', 'clean', 'unchecked'],
        'level' => array_values(classificationLevels()),
        'kind' => array_keys(PILOT_KINDS),
        'state' => ['open', 'off', 'trash'],
        'origin' => ['local', 'ldap', 'oauth2'],
        'factor' => ['yes', 'no'],
        'api' => ['yes', 'no'],
        'access' => array_values(PILOT_SEARCH_RIGHTS),
    ];
    $offered = [];
    foreach (PILOT_SEARCHES as $subject => $fields) {
        foreach ($fields as $field => $kind) {
            $offered[$subject][$field] = ['kind' => $kind, 'choices' => $choices[$field] ?? []];
        }
    }
    if ((int) ($SETTINGS['data_classification_enabled'] ?? 0) !== 1) {
        unset($offered['items']['level']);
    }

    return $offered;
}

/**
 * Name of a choice.
 *
 * @param string                                               $field  Field
 * @param string                                               $choice Choice
 * @param callable(string, array<string, string|int>=): string $say    Text of a language key
 *
 * @return string
 */
function pilotSearchChoice(string $field, string $choice, callable $say): string
{
    return $say(match ($field) {
        'access' => 'pilot_right_' . $choice,
        'kind' => 'pilot_kind_' . $choice,
        'origin' => 'pilot_origin_' . $choice,
        'level' => 'classification_level_' . $choice,
        'factor', 'api' => $choice,
        default => 'pilot_pick_' . $field . '_' . $choice,
    });
}

/**
 * What can be looked for, as the page offers it.
 *
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<int, array{id: string, shown: array<int, string>, fields: array<int, array{id: string, kind: string, name: string, choices: array<int, array{id: string, name: string}>}>}>
 */
function pilotSearchSubjects(array $SETTINGS, callable $say): array
{
    $subjects = [];
    foreach (pilotSearchOffered($SETTINGS) as $subject => $fields) {
        $subjects[] = ['id' => $subject, 'shown' => PILOT_SEARCH_SHOWN[$subject], 'fields' => array_map(static fn (string $id, array $field): array => [
            'id' => $id,
            'kind' => $field['kind'],
            'name' => $say('pilot_col_' . $id),
            'choices' => array_map(static fn (string $choice): array => ['id' => $choice, 'name' => pilotSearchChoice($id, $choice, $say)], $field['choices']),
        ], array_keys($fields), $fields)];
    }

    return $subjects;
}

/**
 * Answer to a search.
 *
 * @param array{subject: string, any: bool, conditions: array<int, array{field: string, way: string, value: string|int}>, columns: array<int, string>, sort: string, down: bool} $asked From pilotSearchAsked()
 * @param bool                 $isFile   A file is wanted, with every row
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array{total: int, rows: array<int, array<string, mixed>>, csv: string}
 */
function pilotSearch(array $asked, bool $isFile, array $SETTINGS, Language $lang): array
{
    $now = time();
    $needed = array_flip(array_merge($asked['columns'], array_column($asked['conditions'], 'field')));
    $rows = [];
    $source = match ($asked['subject']) {
        'items' => pilotSearchItems($SETTINGS, $needed),
        'accounts' => pilotSearchAccounts($SETTINGS),
        default => pilotSearchRights(),
    };
    $shown = array_flip($asked['columns']);
    foreach ($source as $row) {
        if (pilotSearchKeeps($row, $asked['conditions'], $asked['any'], $now)) {
            $rows[] = array_intersect_key($row, $shown);
        }
    }
    $rows = pilotSearchSort($rows, $asked['sort'], $asked['down']);
    $say = pilotSay($lang);
    $kinds = PILOT_SEARCHES[$asked['subject']];
    $told = array_map(static function (array $row) use ($kinds, $say): array {
        foreach ($row as $field => $value) {
            if ($kinds[$field] === 'date') {
                $row[$field] = (int) $value > 0 ? date('Y-m-d H:i', (int) $value) : '';
            } elseif ($kinds[$field] === 'choice') {
                $row[$field] = pilotSearchChoice($field, (string) $value, $say);
            }
        }

        return $row;
    }, $isFile ? $rows : array_slice($rows, 0, PILOT_SEARCH_ROWS));

    return [
        'total' => count($rows),
        'rows' => $isFile ? [] : $told,
        'csv' => $isFile ? reportsBuildCsv(array_map(static fn (string $field): string => $say('pilot_col_' . $field), $asked['columns']), $told, $asked['columns']) : '',
    ];
}

/**
 * Shared items, one by one: an instance can hold many. What they protect is never read.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<string, int>   $needed   Fields as keys: the logs and the keys are only counted when they are asked for
 *
 * @return Generator<int, array<string, mixed>>
 */
function pilotSearchItems(array $SETTINGS, array $needed): Generator
{
    $paths = pilotFolderPaths(pilotFolderSheets());
    if ($paths === []) {
        return;
    }
    $levels = classificationLevels();
    $health = securityPasswordHealthSql();
    $period = renewalApplicablePeriodSql($SETTINGS);
    $withLog = array_intersect_key($needed, ['changed' => 1, 'opened' => 1, 'due' => 1]) !== [];
    $withKeys = isset($needed['readers']);
    // A row is read at a time: no other query until the last one
    $walk = DB::queryWalk(
        'SELECT i.id, i.label, i.id_tree, i.hibp_status, i.pw_len, CAST(i.created_at AS UNSIGNED) AS created, ' . $health['weak'] . ' AS weak, ' . $health['unassessed'] . ' AS unassessed,
            ' . $period . ' AS days, ' . ($withLog ? renewalBaseDateSql('l.changed') : '0') . ' AS changed, ' . ($withLog ? 'l.opened' : '0') . ' AS opened,
            ' . ($withKeys ? 'k.readers' : '0') . ' AS readers, c.level
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON n.id = i.id_tree
        LEFT JOIN ' . prefixTable('data_classification') . ' AS c ON c.item_id = i.id'
        . ($withLog ? ' LEFT JOIN (
            SELECT id_item, MAX(CASE WHEN action = %s_created OR (action = %s_changed AND raison LIKE %s_password) THEN CAST(date AS UNSIGNED) END) AS changed,
                MAX(CASE WHEN action IN %ls_seen THEN CAST(date AS UNSIGNED) END) AS opened
            FROM ' . prefixTable('log_items') . ' GROUP BY id_item
        ) AS l ON l.id_item = i.id' : '')
        . ($withKeys ? ' LEFT JOIN (
            SELECT s.object_id, COUNT(DISTINCT s.user_id) AS readers FROM ' . prefixTable('sharekeys_items') . ' AS s
            INNER JOIN ' . prefixTable('users') . ' AS u ON u.id = s.user_id
            WHERE u.deleted_at IS NULL AND u.disabled = 0 AND u.id NOT IN %li_system GROUP BY s.object_id
        ) AS k ON k.object_id = i.id' : '') . '
        WHERE i.inactif = 0 AND i.deleted_at IS NULL AND i.perso = 0 AND n.id IN %li_folders',
        ['created' => 'at_creation', 'changed' => 'at_modification', 'password' => 'at_pw%', 'seen' => PILOT_LOG_SEEN, 'system' => teampassGetSystemAccountIds(), 'folders' => array_keys($paths)]
    );
    while (is_array($row = $walk->next())) {
        yield [
            'label' => html_entity_decode((string) $row['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'folder' => $paths[(int) $row['id_tree']] ?? '',
            'strength' => match (true) {
                (int) $row['weak'] === 1 => 'weak',
                (int) $row['unassessed'] === 1 => 'unmeasured',
                (int) $row['pw_len'] === 0 => 'empty',
                default => 'good',
            },
            'breach' => ['unchecked', 'clean', 'found'][(int) $row['hibp_status']] ?? 'unchecked',
            'readers' => (int) $row['readers'],
            'changed' => (int) $row['changed'],
            'opened' => (int) $row['opened'],
            'created' => (int) $row['created'],
            'due' => (int) renewalDueAt((int) $row['days'], (int) $row['changed']),
            'level' => $levels[(int) $row['level']] ?? $levels[0],
        ];
    }
}

/**
 * Accounts, the closed ones included.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<int, array<string, mixed>>
 */
function pilotSearchAccounts(array $SETTINGS): array
{
    $roles = array_column(pilotRoleSheets(), 'name', 'id');

    return array_map(static fn (array $person): array => [
        'name' => $person['name'],
        'login' => html_entity_decode($person['login'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'mail' => $person['mail'],
        'roles' => implode(', ', array_intersect_key($roles, array_flip($person['roles']))),
        'kind' => $person['kind'],
        'state' => $person['state'],
        'origin' => in_array($person['auth'], ['ldap', 'oauth2'], true) ? $person['auth'] : 'local',
        'factor' => $person['factor'] ? 'yes' : 'no',
        'api' => $person['apiAllowed'] ? 'yes' : 'no',
        'seen' => $person['seen'],
        'created' => $person['created'],
    ], pilotPeopleSheets($SETTINGS));
}

/**
 * Rights the roles give, for each person who can sign in.
 *
 * @return Generator<int, array<string, mixed>>
 */
function pilotSearchRights(): Generator
{
    $paths = pilotFolderPaths(pilotFolderSheets());
    $grants = [];
    foreach (DB::query(
        'SELECT v.role_id, v.folder_id, v.type, t.title FROM ' . prefixTable('roles_values') . ' AS v INNER JOIN ' . prefixTable('roles_title') . ' AS t ON t.id = v.role_id'
    ) as $row) {
        if (isset($paths[(int) $row['folder_id']], PILOT_SEARCH_RIGHTS[$row['type']])) {
            $grants[(int) $row['role_id']][] = [
                'role' => html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'folder' => $paths[(int) $row['folder_id']],
                'access' => PILOT_SEARCH_RIGHTS[$row['type']],
            ];
        }
    }
    foreach (DB::query(
        'SELECT DISTINCT u.id, u.name, u.lastname, u.login, r.role_id FROM ' . prefixTable('users') . ' AS u INNER JOIN ' . prefixTable('users_roles') . ' AS r ON r.user_id = u.id
        WHERE u.disabled = 0 AND u.deleted_at IS NULL AND u.admin = 0 AND u.id NOT IN %li',
        teampassGetSystemAccountIds()
    ) as $row) {
        foreach ($grants[(int) $row['role_id']] ?? [] as $grant) {
            yield ['name' => pilotPersonName($row), 'login' => html_entity_decode((string) $row['login'], ENT_QUOTES | ENT_HTML5, 'UTF-8')] + $grant;
        }
    }
}

/**
 * Searches an administrator kept. One that asks for what is no longer offered stays out.
 *
 * @param int                  $userId   Administrator
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<int, array<string, mixed>>
 */
function pilotSearchesKept(int $userId, array $SETTINGS): array
{
    $offered = pilotSearchOffered($SETTINGS);
    $kept = [];
    foreach (pilotRemembered($userId, 'searches') as $id => $search) {
        $asked = is_array($search) ? pilotSearchAsked($search, $offered) : null;
        if ($asked !== null) {
            $kept[] = ['id' => (string) $id, 'name' => (string) ($search['name'] ?? '')] + $asked;
        }
    }

    return $kept;
}

/**
 * Keeps a search, changes it, or forgets it.
 *
 * @param array<string, mixed> $data     Search, with its id when it is already kept, its name, and forget
 * @param int                  $userId   Administrator
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Key of a refusal, empty when it is done
 */
function pilotKeepSearch(array $data, int $userId, array $SETTINGS): string
{
    $kept = pilotRemembered($userId, 'searches');
    $id = is_string($data['id'] ?? null) ? $data['id'] : '';
    if ($id !== '' && isset($kept[$id]) === false) {
        return 'error_not_allowed_to';
    }
    if (($data['forget'] ?? false) === true) {
        unset($kept[$id]);
        pilotRemember($userId, 'searches', $kept);

        return '';
    }
    $name = is_string($data['name'] ?? null) ? mb_substr(trim($data['name']), 0, 60) : '';
    $asked = pilotSearchAsked($data, pilotSearchOffered($SETTINGS));
    if ($name === '' || $asked === null) {
        return 'error_empty_data';
    }
    if ($id === '' && count($kept) >= PILOT_SEARCH_KEPT) {
        return 'pilot_search_full';
    }
    $kept[$id === '' ? 's' . bin2hex(random_bytes(6)) : $id] = ['name' => $name] + $asked;
    pilotRemember($userId, 'searches', $kept);

    return '';
}
