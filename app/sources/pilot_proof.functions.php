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
 * Pages of the control centre that hold the evidence: the reviews of the rights, the reports, the logs, the trash.
 * What is asked once, such as a report or a decision of a review, stays with the handlers of the former pages.
 *
 * @file      pilot_proof.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_proof_logic.php';
require_once __DIR__ . '/logs_filter_logic.php';
require_once __DIR__ . '/log_display_logic.php';
require_once __DIR__ . '/reports.functions.php';
require_once __DIR__ . '/pilot_search.functions.php';

/** Rights waiting for an answer sent with a review. The others come once these are settled. */
const PILOT_REVIEW_SHOWN = 500;
/** Days during which a folder opened by a role is told. */
const PILOT_REVIEW_DAYS = 90;
/** Lines of the ranks of the logs. */
const PILOT_RANKS = 6;

/**
 * What the page of the reviews shows. Somebody confirms each right a role has on a folder.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotReviewsPage(array $SETTINGS, Language $lang): array
{
    $text = static fn (mixed $stored): string => html_entity_decode((string) $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $roles = [];
    foreach (DB::query(
        'SELECT review_id, role_id, MAX(role_title) AS role, COUNT(*) AS total,
            SUM(CASE WHEN decision = %s THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN decision = %s THEN 1 ELSE 0 END) AS revoked
        FROM ' . prefixTable('access_review_items') . ' GROUP BY review_id, role_id ORDER BY role',
        'pending',
        'revoked'
    ) as $row) {
        $roles[(int) $row['review_id']][] = [
            'id' => (int) $row['role_id'], 'name' => $text($row['role']),
            'total' => (int) $row['total'], 'pending' => (int) $row['pending'], 'revoked' => (int) $row['revoked'],
        ];
    }
    $used = [];
    $reviews = [];
    foreach (DB::query(
        'SELECT r.id, r.label, r.started_at, r.status, r.closed_at, u.name, u.lastname, u.login
        FROM ' . prefixTable('access_reviews') . ' AS r LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = r.started_by
        ORDER BY r.started_at DESC, r.id DESC'
    ) as $row) {
        $id = (int) $row['id'];
        $isOpen = $row['status'] === 'open';
        $lines = $roles[$id] ?? [];
        $left = [];
        if ($isOpen && array_sum(array_column($lines, 'pending')) > 0) {
            $used = $used === [] ? pilotFoldersUsedByRoles() : $used;
            foreach (DB::query(
                'SELECT id, role_id, role_title, folder_id, folder_title, access_type FROM ' . prefixTable('access_review_items') . '
                WHERE review_id = %i AND decision = %s ORDER BY role_title, folder_title, id LIMIT %i',
                $id,
                'pending',
                PILOT_REVIEW_SHOWN
            ) as $item) {
                $left[] = [
                    'id' => (int) $item['id'], 'role' => $text($item['role_title']), 'roleId' => (int) $item['role_id'],
                    'folder' => $text($item['folder_title']), 'right' => (string) $item['access_type'],
                    'people' => $used['people'][(int) $item['role_id']] ?? 0,
                    'using' => $used['using'][(int) $item['role_id'] . '-' . (int) $item['folder_id']] ?? 0,
                ];
            }
        }
        $reviews[] = [
            'id' => $id, 'name' => $text($row['label']), 'open' => $isOpen, 'startedAt' => (int) $row['started_at'], 'closedAt' => (int) $row['closed_at'],
            'by' => $row['login'] === null ? '' : pilotPersonName($row), 'roles' => $lines, 'left' => $left,
        ];
    }

    return [
        'reviews' => $reviews,
        'folders' => array_map(static fn (array $folder): array => array_intersect_key($folder, ['id' => 1, 'name' => 1, 'depth' => 1]), pilotFolderSheets()),
        // Without the log of the openings, nothing tells whether a right is used
        'counted' => (int) ($SETTINGS['log_accessed'] ?? 0) === 1,
        'days' => PILOT_REVIEW_DAYS,
        'rules' => pilotRules('reviews', $SETTINGS, pilotSay($lang)),
    ];
}

/**
 * Who holds each role, and how many of them opened something in each folder lately.
 *
 * @return array{people: array<int, int>, using: array<string, int>} By role, and by role and folder ("3-12")
 */
function pilotFoldersUsedByRoles(): array
{
    $using = [];
    foreach (DB::query(
        'SELECT r.role_id, i.id_tree, COUNT(DISTINCT l.id_user) AS people
        FROM ' . prefixTable('log_items') . ' AS l
        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = l.id_item
        INNER JOIN ' . prefixTable('users_roles') . ' AS r ON r.user_id = l.id_user
        INNER JOIN ' . prefixTable('users') . ' AS u ON u.id = l.id_user
        WHERE l.date >= %i AND u.disabled = 0 AND u.deleted_at IS NULL AND u.admin = 0
        GROUP BY r.role_id, i.id_tree',
        time() - PILOT_REVIEW_DAYS * 86400
    ) as $row) {
        $using[(int) $row['role_id'] . '-' . (int) $row['id_tree']] = (int) $row['people'];
    }

    return ['people' => array_column(pilotRoleSheets(), 'people', 'id'), 'using' => $using];
}

/**
 * What the page of the reports shows. The reports themselves come from reports.queries.php.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 * @param int                  $userId   Administrator, who finds the searches they kept
 *
 * @return array<string, mixed>
 */
function pilotReportsPage(array $SETTINGS, Language $lang, int $userId): array
{
    $say = pilotSay($lang);

    return [
        'rules' => pilotRules('reports', $SETTINGS, $say),
        'today' => date('Y-m-d'),
        'oldest' => pilotOldestDay(['log_system' => 'date', 'secure_send_audit' => 'occurred_at']),
        'subjects' => pilotSearchSubjects($SETTINGS, $say),
        'searches' => pilotSearchesKept($userId, $SETTINGS),
    ];
}

/**
 * What the page of the logs shows. The events are asked by pilot_log.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotLogsPage(array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);

    return [
        'fields' => pilotFields('logs', 'syslog', $SETTINGS, $say),
        'today' => date('Y-m-d'),
        'oldest' => pilotOldestDay(['log_items' => 'date', 'log_system' => 'date']),
        // The accounts that are gone left their trace too
        'people' => array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => pilotPersonName($row)],
            DB::query('SELECT id, name, lastname, login FROM ' . prefixTable('users') . ' WHERE id NOT IN %li ORDER BY name, lastname, login', teampassGetSystemAccountIds())
        ),
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name']], pilotRoleSheets()),
        'folders' => array_map(static fn (array $folder): array => array_intersect_key($folder, ['id' => 1, 'name' => 1, 'depth' => 1]), pilotFolderSheets()),
        'actions' => array_map(static fn (string $action): array => ['id' => $action, 'name' => html_entity_decode($say($action), ENT_QUOTES | ENT_HTML5, 'UTF-8')], logsAllowedItemActions()),
        'rules' => pilotRules('logs', $SETTINGS, $say),
    ];
}

/**
 * What the page of the trash shows. Its content comes from recycled_bin_elements, utilities.queries.php.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotTrashPage(array $SETTINGS, Language $lang): array
{
    return ['rules' => pilotRules('trash', $SETTINGS, pilotSay($lang)), 'today' => date('Y-m-d')];
}

/**
 * First day some logs hold something about.
 *
 * @param array<string, string> $logs Table => column of its date
 *
 * @return string Y-m-d, today when they are empty
 */
function pilotOldestDay(array $logs): string
{
    $first = time();
    foreach ($logs as $table => $column) {
        $first = min($first, (int) DB::queryFirstField('SELECT MIN(CAST(%l AS UNSIGNED)) FROM ' . prefixTable($table) . ' WHERE CAST(%l AS UNSIGNED) > 0', $column, $column) ?: $first);
    }

    return date('Y-m-d', $first);
}

/**
 * Reads the events of a log.
 *
 * @param string               $source 'items' or 'system'
 * @param array<string, mixed> $asked  From pilotLogAsked()
 * @param bool                 $isFull The names are needed, not only the numbers
 * @param Language             $lang   Language
 *
 * @return array{from: string, where: WhereClause, kind: string}|null Null when this log holds nothing of the kind asked
 */
function pilotLogQuery(string $source, array $asked, bool $isFull, Language $lang): ?array
{
    $isItems = $source === 'items';
    if ($asked['kind'] !== '' && $isItems !== (PILOT_LOG_KINDS[$asked['kind']] === [])) {
        return null;
    }
    // Only the items stand in a folder, and only their log is asked for an action
    if ($isItems === false && ($asked['folder'] > 0 || $asked['action'] !== '')) {
        return null;
    }
    $filters = ['term' => $asked['term'], 'date_from' => $asked['from'], 'date_to' => $asked['to']] + logsNormalizeFilters([
        'source' => $source,
        'types' => $asked['kind'] === '' ? ['connections', 'failed', 'admin'] : PILOT_LOG_KINDS[$asked['kind']],
        'user_id' => $asked['person'],
        'actions' => $asked['action'],
        'channel' => $asked['channel'],
    ]);
    if ($asked['action'] !== '' && $filters['actions'] === []) {
        return null;
    }
    // A search reads the names too, and the folder is the one of the item
    $isFull = $isFull || $asked['term'] !== '' || $asked['folder'] > 0;
    $where = $isItems ? buildItemLogFilter($filters, $lang) : buildSystemLogFilter($filters);
    if ($asked['role'] > 0) {
        $holders = DB::queryFirstColumn('SELECT DISTINCT user_id FROM ' . prefixTable('users_roles') . ' WHERE role_id = %i', $asked['role']);
        // The author of an event of the system can be an address: compared as texts
        $where->add($holders === [] ? '1 = 0' : ($isItems ? 'l.id_user IN %li' : 'l.qui IN %ls'), $holders);
    }
    $users = ' LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = ';
    if ($isItems === false) {
        return [
            'from' => prefixTable('log_system') . ' AS l' . ($isFull ? $users . 'l.qui' : ''),
            'where' => $where,
            'kind' => "CASE l.type WHEN 'user_connection' THEN 'entry' WHEN 'failed_auth' THEN 'refused' ELSE 'admin' END",
        ];
    }
    if ($asked['folder'] > 0) {
        // The folders below it count too
        $where->add(
            't.nleft BETWEEN (SELECT nleft FROM ' . prefixTable('nested_tree') . ' WHERE id = %i) AND (SELECT nright FROM ' . prefixTable('nested_tree') . ' WHERE id = %i)',
            $asked['folder'],
            $asked['folder']
        );
    }
    if ($asked['kind'] !== '') {
        $where->add("COALESCE(l.action, '') " . ($asked['kind'] === 'seen' ? '' : 'NOT ') . 'IN %ls', PILOT_LOG_SEEN);
    }

    return [
        // An item erased since then keeps its trace
        'from' => prefixTable('log_items') . ' AS l' . ($isFull ? $users . 'l.id_user
            LEFT JOIN ' . prefixTable('items') . ' AS i ON i.id = l.id_item LEFT JOIN ' . prefixTable('nested_tree') . ' AS t ON t.id = i.id_tree' : ''),
        'where' => $where,
        'kind' => "CASE WHEN l.action IN ('" . implode("', '", PILOT_LOG_SEEN) . "') THEN 'seen' ELSE 'changed' END",
    ];
}

/**
 * Events of a period, by bar and by kind, with the ones of the moment asked told one by one.
 *
 * @param array<string, mixed> $asked    From pilotLogAsked()
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotLog(array $asked, array $SETTINGS, Language $lang): array
{
    $rows = [];
    $acts = [];
    $bounds = $asked['bounds'];
    foreach (['items' => 'l.id_user', 'system' => 'l.qui'] as $source => $who) {
        // Every kind is counted, whatever the one asked: the choice stays open
        $all = $bounds === [] ? null : pilotLogQuery($source, ['from' => $bounds[0], 'to' => end($bounds), 'kind' => ''] + $asked, false, $lang);
        if ($all !== null) {
            array_push($rows, ...DB::query(
                'SELECT ' . $all['kind'] . ' AS kind, INTERVAL(CAST(l.date AS UNSIGNED), ' . implode(', ', $bounds) . ') AS bar, COUNT(*) AS n
                FROM ' . $all['from'] . ' WHERE %l GROUP BY kind, bar',
                $all['where']
            ));
        }
        $query = $asked['kind'] === 'refused' ? null : pilotLogQuery($source, $asked, false, $lang);
        if ($query === null) {
            continue;
        }
        // The author of a refusal is an address, not an account
        $query['where']->add($source === 'items' ? '1 = 1' : "l.type <> 'failed_auth'");
        foreach (DB::query('SELECT ' . $who . ' AS person, COUNT(*) AS n FROM ' . $query['from'] . ' WHERE %l GROUP BY person', $query['where']) as $row) {
            $acts[(int) $row['person']] = ($acts[(int) $row['person']] ?? 0) + (int) $row['n'];
        }
    }
    $acts = array_diff_key($acts, array_flip(array_merge([0], teampassGetSystemAccountIds())));
    $held = [];
    foreach ($acts === [] ? [] : DB::query('SELECT user_id, role_id FROM ' . prefixTable('users_roles') . ' WHERE user_id IN %li', array_keys($acts)) as $row) {
        $held[(int) $row['user_id']][] = (int) $row['role_id'];
    }
    $ranks = pilotLogRanks($acts, $held, PILOT_RANKS);
    $names = [
        'people' => pilotNamesOf(array_keys($ranks['people'])),
        'roles' => array_column(pilotRoleSheets(), 'name', 'id'),
    ];
    foreach ($ranks as $by => $rank) {
        $ranks[$by] = array_map(static fn (int $id, int $n): array => ['id' => $id, 'name' => $names[$by][$id] ?? '#' . $id, 'n' => $n], array_keys($rank), $rank);
    }

    return [
        'bars' => pilotLogBars($rows, max(0, count($bounds) - 1)),
        'lines' => pilotLogLines($asked, $SETTINGS, $lang),
        'ranks' => $ranks,
    ];
}

/**
 * Names of some accounts, the deleted ones included.
 *
 * @param array<int, int> $ids Accounts
 *
 * @return array<int, string>
 */
function pilotNamesOf(array $ids): array
{
    $names = [];
    foreach ($ids === [] ? [] : DB::query('SELECT id, name, lastname, login FROM ' . prefixTable('users') . ' WHERE id IN %li', $ids) as $row) {
        $names[(int) $row['id']] = pilotPersonName($row);
    }

    return $names;
}

/**
 * Events told one by one, the last ones first. The details of a change stay out: they can hold what was changed.
 *
 * @param array<string, mixed> $asked    From pilotLogAsked()
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<int, array{id: string, at: int, day: string, hour: string, kind: string, text: string, who: string, what: string, more: string}>
 */
function pilotLogLines(array $asked, array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);
    $system = teampassGetSystemAccountIds();
    $who = static fn (array $row, int $id): string => in_array($id, $system, true) ? 'TeamPass' : ($row['login'] === null ? $say('pilot_log_gone', ['id' => $id]) : pilotPersonName($row));
    $lines = [];
    $query = pilotLogQuery('items', $asked, true, $lang);
    foreach ($query === null ? [] : DB::query(
        'SELECT l.increment_id AS id, l.date, l.action, l.id_user, l.id_item, ' . $query['kind'] . ' AS kind,
            CASE WHEN l.raison LIKE %s THEN 1 ELSE 0 END AS is_password, i.label, u.name, u.lastname, u.login
        FROM ' . $query['from'] . ' WHERE %l ORDER BY CAST(l.date AS UNSIGNED) DESC, l.increment_id DESC LIMIT %i',
        'at_pw%',
        $query['where'],
        $asked['most']
    ) as $row) {
        $isLink = $row['action'] === 'at_shown' && (int) $row['id_user'] === logsOtvUserId();
        $lines[] = [
            'id' => 'i' . $row['id'], 'at' => (int) $row['date'], 'kind' => (string) $row['kind'],
            'text' => pilotLogSentence((string) $row['action'], $row['action'] === 'at_modification' && (int) $row['is_password'] === 1, $isLink, $say),
            'who' => $who($row, (int) $row['id_user']),
            'what' => $row['label'] === null ? $say('pilot_log_erased', ['id' => (int) $row['id_item']]) : html_entity_decode((string) $row['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'more' => '',
        ];
    }
    $query = pilotLogQuery('system', $asked, true, $lang);
    $rows = $query === null ? [] : DB::query(
        'SELECT l.id, l.date, l.type, l.label, l.qui, l.field_1, ' . $query['kind'] . ' AS kind, u.name, u.lastname, u.login
        FROM ' . $query['from'] . ' WHERE %l ORDER BY CAST(l.date AS UNSIGNED) DESC, l.id DESC LIMIT %i',
        $query['where'],
        $asked['most']
    );
    // Only the management of the accounts names its target by its number
    $isTarget = static fn (array $row): bool => $row['type'] === 'user_mngt' && str_starts_with((string) $row['label'], 'at_review_') === false && ctype_digit((string) $row['field_1']);
    $targets = pilotNamesOf(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['field_1'], array_filter($rows, $isTarget)))));
    foreach ($rows as $row) {
        $label = (string) $row['label'];
        $detail = stripslashes((string) $row['field_1']);
        $line = ['id' => 's' . $row['id'], 'at' => (int) $row['date'], 'kind' => (string) $row['kind'], 'who' => $who($row, (int) $row['qui']), 'what' => '', 'more' => ''];
        if ($row['kind'] === 'refused') {
            $isApi = logsSystemRowIsApi((string) $row['type'], $label, $detail);
            $line['who'] = logsStripApiMarker($detail, $isApi);
            $line['text'] = $say('pilot_log_refused');
            $line['more'] = (string) $lang->get($label) . ' (' . $row['qui'] . ($isApi ? ', API' : '') . ')';
        } elseif ($row['kind'] === 'entry') {
            $line['text'] = $say($label === 'disconnect' ? 'pilot_log_out' : 'pilot_log_in');
        } else {
            $told = formatAdminLogLabel($label, $lang);
            $line['text'] = $say('pilot_log_admin');
            $line['what'] = $told === $label ? (string) $lang->get($label) : $told;
            $line['more'] = match (true) {
                $isTarget($row) => $targets[(int) $row['field_1']] ?? $say('pilot_log_gone', ['id' => (int) $row['field_1']]),
                $label === 'secure_send_audit_retention_purge' => formatSecureSendRetentionSummary((string) $row['field_1'], $lang, $SETTINGS),
                // The number of a review tells nothing
                str_starts_with($label, 'at_review_') => '',
                default => mb_strimwidth($detail, 0, 200, '…'),
            };
        }
        $plain = static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines[] = array_merge($line, ['who' => $plain($line['who']), 'what' => $plain($line['what']), 'more' => $plain($line['more'])]);
    }
    usort($lines, static fn (array $one, array $other): int => $other['at'] <=> $one['at']);

    // Same days as the ones that are drawn: where the server is, not where the browser is
    return array_map(
        static fn (array $line): array => $line + ['day' => date('Y-m-d', $line['at']), 'hour' => date('H:i', $line['at'])],
        array_slice($lines, 0, $asked['most'])
    );
}

/**
 * Same events as a file.
 *
 * @param array<string, mixed> $asked    From pilotLogAsked()
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array{csv: string, n: int}
 */
function pilotLogFile(array $asked, array $SETTINGS, Language $lang): array
{
    $rows = array_map(static fn (array $line): array => [
        'date' => date('Y-m-d H:i:s', $line['at']), 'kind' => (string) $lang->get('pilot_logs_' . $line['kind']), 'who' => $line['who'],
        'text' => strtr($line['text'], ['#who#' => $line['who'], '#what#' => $line['what']]), 'more' => $line['more'],
    ], pilotLogLines(['most' => PILOT_LOG_WRITTEN] + $asked, $SETTINGS, $lang));

    return [
        'csv' => reportsBuildCsv(array_map(static fn (string $key): string => (string) $lang->get($key), ['date', 'type', 'user', 'action', 'details']), $rows, ['date', 'kind', 'who', 'text', 'more']),
        'n' => count($rows),
    ];
}
