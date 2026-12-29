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
 * What the vault is used for, and by whom: page of the control centre fed by the log of the items.
 *
 * @file      pilot_usage.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */


use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_proof.functions.php';
require_once __DIR__ . '/pilot_usage_logic.php';

/**
 * What the page of the use shows. The numbers are asked by pilot_usage.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotUsagePage(array $SETTINGS, Language $lang): array
{
    return [
        'today' => date('Y-m-d'),
        'oldest' => pilotOldestDay(['log_items' => 'date']),
        // Without the log of the openings, the web pages open items without a trace
        'counted' => (int) ($SETTINGS['log_accessed'] ?? 0) === 1,
        'rules' => pilotRules('usage', $SETTINGS, pilotSay($lang)),
    ];
}

/**
 * Events of the log that count as a use. The accounts of TeamPass itself use nothing.
 *
 * @param array<string, mixed> $asked From pilotUsageAsked()
 * @param array<int, string>   $kinds Kinds of PILOT_USAGE_KINDS
 * @param int                  $from  First second
 * @param int                  $to    What follows the last one
 *
 * @return array{from: string, where: WhereClause, personal: string}
 */
function pilotUsageQuery(array $asked, array $kinds, int $from, int $to): array
{
    $personal = '(i.perso = 1 OR COALESCE(t.personal_folder, 0) = 1)';
    $where = new WhereClause('AND');
    $where->add('l.date >= %i', $from);
    $where->add('l.date < %i', $to);
    $where->add('l.action IN %ls', array_merge(...array_map(static fn (string $kind): array => PILOT_USAGE_KINDS[$kind], $kinds)));
    $where->add('l.id_user NOT IN %li', teampassGetSystemAccountIds());
    logsAddChannelClause($where, 'items', $asked['api'] ? '' : 'web');
    if ($asked['personal'] === false) {
        $where->add('NOT ' . $personal);
    }

    return [
        // An item erased for good does not say any more whether it was personal: it is left out
        'from' => prefixTable('log_items') . ' AS l
            INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = l.id_item
            LEFT JOIN ' . prefixTable('nested_tree') . ' AS t ON t.id = i.id_tree',
        'where' => $where,
        'personal' => $personal,
    ];
}

/**
 * Use of a period: its bars, who opened something, and the ranks of the moment asked.
 *
 * @param array<string, mixed> $asked From pilotUsageAsked()
 * @param Language             $lang  Language
 *
 * @return array<string, mixed>
 */
function pilotUsage(array $asked, Language $lang): array
{
    $bounds = $asked['bounds'];
    $end = (int) end($bounds);
    $query = pilotUsageQuery($asked, array_keys(PILOT_USAGE_KINDS), $asked['before'] > 0 ? $asked['before'] : $bounds[0], $end);
    $kind = 'CASE l.action';
    foreach (PILOT_USAGE_KINDS as $id => $actions) {
        foreach ($actions as $action) {
            $kind .= " WHEN '" . $action . "' THEN '" . $id . "'";
        }
    }
    $rows = DB::query(
        'SELECT ' . $kind . ' END AS kind, INTERVAL(CAST(l.date AS UNSIGNED), ' . implode(', ', $bounds) . ') AS bar, COUNT(*) AS n
        FROM ' . $query['from'] . ' WHERE %l GROUP BY kind, bar',
        $query['where']
    );

    // People who can open something: an administrator cannot
    $isPerson = 'u.admin = 0 AND u.disabled = 0 AND u.deleted_at IS NULL';
    $query = pilotUsageQuery($asked, ['open'], $bounds[0], $end);
    $opened = DB::queryFirstRow(
        'SELECT COUNT(DISTINCT CASE WHEN ' . $isPerson . " THEN u.id END) AS people, SUM(CASE WHEN l.raison LIKE '%%tp_src=api%%' THEN 1 ELSE 0 END) AS api
        FROM " . $query['from'] . ' LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = l.id_user WHERE %l',
        $query['where']
    );

    return pilotUsageBars($rows, count($bounds) - 1) + [
        'people' => (int) ($opened['people'] ?? 0),
        'all' => (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('users') . ' AS u WHERE ' . $isPerson . ' AND u.id NOT IN %li', teampassGetSystemAccountIds()),
        'api' => (int) ($opened['api'] ?? 0),
        'who' => pilotUsageWho($asked),
        'items' => $asked['kind'] === 'make' ? [] : pilotUsageItems($asked, $lang),
    ];
}

/**
 * Roles, or people, that use the vault the most.
 *
 * @param array<string, mixed> $asked From pilotUsageAsked()
 *
 * @return array<int, array{id: int, name: string, more: string, people: int|null, open: bool, n: int}>
 *         `open`: it has a page to go to
 */
function pilotUsageWho(array $asked): array
{
    $query = pilotUsageQuery($asked, [$asked['kind']], $asked['from'], $asked['to']);
    $acts = [];
    foreach (DB::query('SELECT l.id_user, COUNT(*) AS n FROM ' . $query['from'] . ' WHERE %l GROUP BY l.id_user', $query['where']) as $row) {
        $acts[(int) $row['id_user']] = (int) $row['n'];
    }
    $held = [];
    foreach ($acts === [] ? [] : DB::query('SELECT user_id, role_id FROM ' . prefixTable('users_roles') . ' WHERE user_id IN %li', array_keys($acts)) as $row) {
        $held[(int) $row['user_id']][] = (int) $row['role_id'];
    }
    $ranks = pilotLogRanks($acts, $held, PILOT_USAGE_LINES)[$asked['by']];
    $roles = array_column(pilotRoleSheets(), null, 'id');
    $lines = [];
    if ($asked['by'] === 'roles') {
        foreach ($ranks as $id => $n) {
            if (isset($roles[$id])) {
                $lines[] = ['id' => $id, 'name' => $roles[$id]['name'], 'more' => '', 'people' => $roles[$id]['people'], 'open' => true, 'n' => $n];
            }
        }

        return $lines;
    }
    $names = pilotNamesOf(array_keys($ranks));
    $gone = $ranks === [] ? [] : array_map('intval', DB::queryFirstColumn('SELECT id FROM ' . prefixTable('users') . ' WHERE deleted_at IS NOT NULL AND id IN %li', array_keys($ranks)));
    foreach ($ranks as $id => $n) {
        $titles = array_map(static fn (int $role): string => $roles[$role]['name'] ?? '', array_unique($held[$id] ?? []));
        $lines[] = [
            'id' => $id, 'name' => $names[$id] ?? '#' . $id, 'more' => implode(', ', array_filter($titles)), 'people' => null,
            'open' => isset($names[$id]) && in_array($id, $gone, true) === false, 'n' => $n,
        ];
    }

    return $lines;
}

/**
 * Items used the most. The personal ones are a single line: their names are never read.
 *
 * @param array<string, mixed> $asked From pilotUsageAsked()
 * @param Language             $lang  Language
 *
 * @return array<int, array{id: int, name: string, more: string, n: int}> Id 0 for all the personal items together
 */
function pilotUsageItems(array $asked, Language $lang): array
{
    $query = pilotUsageQuery($asked, [$asked['kind']], $asked['from'], $asked['to']);
    $counts = [];
    foreach (DB::query(
        'SELECT CASE WHEN ' . $query['personal'] . ' THEN 0 ELSE l.id_item END AS item, COUNT(*) AS n
        FROM ' . $query['from'] . ' WHERE %l GROUP BY item ORDER BY n DESC, item LIMIT %i',
        $query['where'],
        PILOT_USAGE_LINES
    ) as $row) {
        $counts[(int) $row['item']] = (int) $row['n'];
    }
    $shared = array_filter(array_keys($counts));
    $plain = static fn (mixed $text): string => html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $known = [];
    foreach ($shared === [] ? [] : DB::query(
        'SELECT i.id, i.label, t.title, i.deleted_at FROM ' . prefixTable('items') . ' AS i
        LEFT JOIN ' . prefixTable('nested_tree') . ' AS t ON t.id = i.id_tree WHERE i.id IN %li',
        $shared
    ) as $row) {
        $known[(int) $row['id']] = ['name' => $plain($row['label']), 'more' => empty($row['deleted_at']) ? $plain($row['title']) : (string) $lang->get('pilot_topic_trash')];
    }

    return array_map(
        static fn (int $id, int $n): array => ['id' => $id, 'n' => $n] + ($known[$id] ?? ['name' => $id === 0 ? (string) $lang->get('pilot_usage_personal') : '#' . $id, 'more' => '']),
        array_keys($counts),
        $counts
    );
}
