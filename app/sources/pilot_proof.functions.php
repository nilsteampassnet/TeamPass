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
use TeampassClasses\SessionManager\SessionManager;

require_once __DIR__ . '/pilot_proof_logic.php';
require_once __DIR__ . '/logs_filter_logic.php';
require_once __DIR__ . '/log_display_logic.php';
require_once __DIR__ . '/kb_logs.php';
require_once __DIR__ . '/user_logs_logic.php';
require_once __DIR__ . '/reports.functions.php';
require_once __DIR__ . '/reviews.functions.php';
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
 * @param array<string, mixed>                                               $SETTINGS TeamPass settings
 * @param Language                                                           $lang     Language
 * @param array{user: int, folders: list<int>, writable: list<int>}|null $own      Somebody who manages people, with the folders they open and the ones they write in. Null for an administrator
 *
 * @return array<string, mixed>
 */
function pilotReviewsPage(array $SETTINGS, Language $lang, ?array $own = null): array
{
    $text = static fn (mixed $stored): string => html_entity_decode((string) $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $roles = [];
    foreach (DB::query(
        'SELECT review_id, role_id, MAX(role_title) AS role, COUNT(*) AS total,
            SUM(CASE WHEN decision = %s THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN decision = %s THEN 1 ELSE 0 END) AS revoked
        FROM ' . prefixTable('access_review_items') . '
        WHERE %i = 0 OR review_id IN (SELECT id FROM ' . prefixTable('access_reviews') . ' WHERE started_by = %i)
        GROUP BY review_id, role_id ORDER BY role',
        'pending',
        'revoked',
        $own['user'] ?? 0,
        $own['user'] ?? 0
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
        WHERE %i = 0 OR r.started_by = %i
        ORDER BY r.started_at DESC, r.id DESC',
        $own['user'] ?? 0,
        $own['user'] ?? 0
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
                $folder = (int) $item['folder_id'];
                // Same limits as reviews.queries.php, which decides
                $isOpenToThem = $own === null || in_array($folder, $own['folders'], true);
                $left[] = [
                    'id' => (int) $item['id'], 'role' => $text($item['role_title']), 'roleId' => (int) $item['role_id'],
                    'folder' => $text($item['folder_title']), 'right' => (string) $item['access_type'],
                    // Figures only: a manager never reads who
                    'people' => $isOpenToThem ? $used['people'][(int) $item['role_id']] ?? 0 : null,
                    'using' => $isOpenToThem ? $used['using'][(int) $item['role_id'] . '-' . $folder] ?? 0 : null,
                    'may' => $isOpenToThem === false ? 'none' : ($own === null || in_array($folder, $own['writable'], true) ? 'both' : 'keep'),
                ];
            }
        }
        $reviews[] = [
            'id' => $id, 'name' => $text($row['label']), 'open' => $isOpen, 'startedAt' => (int) $row['started_at'], 'closedAt' => (int) $row['closed_at'],
            'by' => $row['login'] === null ? '' : pilotPersonName($row), 'roles' => $lines, 'left' => $left,
        ];
    }

    $folders = pilotFolderSheets();
    if ($own !== null) {
        $folders = array_values(array_filter($folders, static fn (array $folder): bool => in_array($folder['id'], $own['folders'], true)));
    }

    return [
        'own' => $own !== null,
        'on' => (int) ($SETTINGS['access_reviews_enabled'] ?? 0) === 1,
        'reviews' => $reviews,
        'folders' => array_map(static fn (array $folder): array => array_intersect_key($folder, ['id' => 1, 'name' => 1, 'depth' => 1]), $folders),
        // Without the log of the openings, nothing tells whether a right is used
        'counted' => (int) ($SETTINGS['log_accessed'] ?? 0) === 1,
        'days' => PILOT_REVIEW_DAYS,
        'rules' => $own === null ? pilotRules('reviews', $SETTINGS, pilotSay($lang)) : [],
    ];
}

/**
 * The reviews of somebody who manages people without being an administrator: the ones they started, on their folders.
 * The answers go to reviews.queries.php, which checks these limits again.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotCrewReviews(array $SETTINGS, Language $lang): array
{
    if ((int) ($SETTINGS['access_reviews_enabled'] ?? 0) !== 1) {
        return ['own' => true, 'on' => false, 'reviews' => [], 'folders' => [], 'counted' => false, 'days' => PILOT_REVIEW_DAYS, 'rules' => []];
    }
    $session = SessionManager::getSession();
    $folders = reviewsReviewerFolderScope(
        false,
        (array) $session->get('user-accessible_folders'),
        (array) $session->get('user-personal_visible_folders')
    );

    return pilotReviewsPage($SETTINGS, $lang, [
        'user' => (int) $session->get('user-id'),
        'folders' => $folders,
        'writable' => reviewsReviewerWriteScope(
            false,
            (int) $session->get('user-read_only') === 1 ? [] : $folders,
            (array) $session->get('user-read_only_folders')
        ),
    ]);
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
        'oldest' => pilotOldestDay(['log_items' => 'date', 'log_system' => 'date', 'secure_send_audit' => 'occurred_at']),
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
 * What somebody who manages people without being an administrator reads in the logs: the items of their folders, and
 * what their team did or what was done to its accounts. Comes from the session only, never from what is asked.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{items: WhereClause, system: WhereClause, cards: WhereClause, people: array<int, int>, folders: array<int, int>, roles: array<int, int>}
 *         A log that is not there is not theirs to read. `l` is the log, `i` the items
 */
function pilotCrewLogScope(array $SETTINGS): array
{
    $people = array_values(array_unique(array_merge(pilotCrewIds(), [(int) SessionManager::getSession()->get('user-id')])));
    $logins = array_values(array_filter(
        DB::queryFirstColumn('SELECT login FROM ' . prefixTable('users') . ' WHERE id IN %li', $people),
        static fn (mixed $login): bool => (string) $login !== ''
    ));
    // The log keeps an account as a text, or an address in its place
    $ids = array_map('strval', $people);
    $system = new WhereClause('or');
    $system->add("(l.type IN ('user_connection', 'user_mngt', 'admin_action') AND l.qui IN %ls)", $ids);
    $system->add(
        "(l.type = 'user_mngt' AND (l.label IN %ls OR l.label LIKE %s) AND l.field_1 IN %ls)",
        array_merge(USER_LOGS_ACCOUNT_EVENTS, PILOT_LOG_ACCOUNT_EVENTS),
        'at_user_email_changed:%',
        $ids
    );
    if ($logins !== []) {
        // Something can follow the login: the API, or the groups of the directory. Another account, only there
        $system->add(
            "(l.type = 'failed_auth' AND l.label <> 'oauth2_identity_already_bound' AND SUBSTRING_INDEX(l.field_1, ' | ', 1) IN %ls)",
            $logins
        );
    }
    $cards = new WhereClause('and');
    $cards->add('l.qui IN %ls', $ids);

    return [
        'items' => pilotCrewItemsClause($SETTINGS), 'system' => $system, 'cards' => $cards,
        'people' => $people, 'folders' => callerGrantableFolderIds(), 'roles' => callerGrantableRoleIds(),
    ];
}

/**
 * What the page of the logs shows to them. Neither the settings nor the clean-up are theirs.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotCrewLogs(array $SETTINGS, Language $lang): array
{
    $page = pilotLogsPage($SETTINGS, $lang);
    $own = pilotCrewLogScope($SETTINGS);
    $theirs = static fn (array $list, array $ids): array => array_values(array_filter($list, static fn (array $one): bool => in_array($one['id'], $ids, true)));
    $depths = [];
    $folders = [];
    foreach ($theirs(pilotFolderSheets(), $own['folders']) as $folder) {
        // A folder they cannot open does not count in the tree
        $depths[$folder['id']] = isset($depths[$folder['parent']]) ? $depths[$folder['parent']] + 1 : 0;
        $folders[] = ['id' => $folder['id'], 'name' => $folder['name'], 'depth' => $depths[$folder['id']]];
    }

    return [
        'fields' => [], 'rules' => [], 'folders' => $folders,
        'people' => $theirs($page['people'], $own['people']),
        'roles' => $theirs($page['roles'], $own['roles']),
    ] + $page;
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
    return [
        'rules' => pilotRules('trash', $SETTINGS, pilotSay($lang)),
        'today' => date('Y-m-d'),
        // The articles come from load_deleted_kbs, kb.queries.php, which only answers then
        'articles' => (int) ($SETTINGS['enable_kb'] ?? 0) === 1,
    ];
}

/**
 * What the page of the trash shows to somebody who manages people without being an administrator. Its content comes
 * from recycled_bin_elements, utilities.queries.php, which keeps what their folders held.
 *
 * @return array<string, mixed>
 */
function pilotCrewTrash(): array
{
    return [
        // The rules and the articles belong to the administrators
        'rules' => [],
        'today' => date('Y-m-d'),
        'articles' => false,
        // They look, and change nothing
        'readOnly' => (int) SessionManager::getSession()->get('user-read_only') === 1,
    ];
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
 * Whether a log can hold what is asked.
 *
 * @param string               $source One of the logs of PILOT_LOG_KINDS
 * @param array<string, mixed> $asked  From pilotLogAsked(), with `own` from pilotCrewLogScope() out of the administrators
 *
 * @return bool
 */
function pilotLogHolds(string $source, array $asked): bool
{
    // Who has a role that is not theirs is not theirs to know either
    if (isset($asked['own']) && (isset($asked['own'][$source]) === false || ($asked['role'] > 0 && in_array($asked['role'], $asked['own']['roles'], true) === false))) {
        return false;
    }
    if ($asked['kind'] !== '' && PILOT_LOG_KINDS[$asked['kind']]['log'] !== $source) {
        return false;
    }
    // Only the items stand in a folder, and only their log is asked for an action
    if ($source !== 'items' && ($asked['folder'] > 0 || $asked['scope'] !== '' || $asked['action'] !== '')) {
        return false;
    }

    // The others do not tell where they come from
    return $asked['channel'] === '' || in_array($source, ['items', 'system'], true);
}

/**
 * Events of the knowledge base. They stand in no table of their own: each one is read here.
 *
 * @param array<string, mixed> $asked    From pilotLogAsked()
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<int, array<string, mixed>> From kbLoadLogRows(), as they are told
 */
function pilotLogArticles(array $asked, array $SETTINGS, Language $lang): array
{
    if ((int) ($SETTINGS['enable_kb'] ?? 0) !== 1 || pilotLogHolds('articles', $asked) === false) {
        return [];
    }
    $filters = ['date_from' => $asked['from'], 'date_to' => $asked['to'], 'user_id' => $asked['person'] ?: null];
    $rows = array_filter(kbLoadLogRows(), static fn (array $row): bool => kbLogRowMatchesFilters($row, $filters));
    if ($asked['role'] > 0) {
        $holders = array_map('intval', DB::queryFirstColumn('SELECT DISTINCT user_id FROM ' . prefixTable('users_roles') . ' WHERE role_id = %i', $asked['role']));
        $rows = array_filter($rows, static fn (array $row): bool => in_array($row['user_id'], $holders, true));
    }
    $people = [];
    $ids = array_values(array_unique(array_column($rows, 'user_id')));
    foreach ($ids === [] ? [] : DB::query('SELECT id, name, lastname, login FROM ' . prefixTable('users') . ' WHERE id IN %li', $ids) as $person) {
        $people[(int) $person['id']] = $person;
    }
    $rows = array_map(static fn (array $row): array => formatKnowledgeBaseLogRow($row, $people[$row['user_id']] ?? [], $lang) + [
        'who' => isset($people[$row['user_id']]) ? pilotPersonName($people[$row['user_id']]) : $row['user_login'],
    ], $rows);

    return array_values(array_filter($rows, static fn (array $row): bool => knowledgeBaseLogRowMatchesSearch(
        array_map(static fn (mixed $value): mixed => is_string($value) ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value, $row),
        $asked['term']
    )));
}

/**
 * Erases events of the logs, or tells how many would be. What is erased is what the page shows, with the same question.
 *
 * @param array<string, mixed> $asked    From pilotLogToClean()
 * @param bool                 $isErased Erase them, instead of counting them
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, int> Log => number of events
 */
function pilotLogClean(array $asked, bool $isErased, array $SETTINGS, Language $lang): array
{
    $counts = array_fill_keys(PILOT_LOG_CLEANED, 0);
    $articles = array_column(pilotLogArticles($asked, $SETTINGS, $lang), 'increment_id');
    $counts['articles'] = count($articles);
    foreach (array_diff(PILOT_LOG_CLEANED, ['articles']) as $source) {
        $query = pilotLogQuery($source, $asked, false, $lang);
        if ($query === null) {
            continue;
        }
        if ($isErased) {
            DB::query('DELETE l FROM ' . $query['from'] . ' WHERE %l', $query['where']);
            $counts[$source] = (int) DB::affectedRows();
        } else {
            $counts[$source] = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . $query['from'] . ' WHERE %l', $query['where']);
        }
    }
    foreach ($isErased ? array_chunk($articles, 1000) : [] as $some) {
        DB::delete(prefixTable('misc'), 'type = %s AND increment_id IN %li', 'kb_log', $some);
    }

    return $counts;
}

/**
 * Reads the events of a log.
 *
 * @param string               $source 'items', 'system', 'cards' or 'sent'
 * @param array<string, mixed> $asked  From pilotLogAsked()
 * @param bool                 $isFull The names are needed, not only the numbers
 * @param Language             $lang   Language
 *
 * @return array{from: string, where: WhereClause, kind: string, date: string, who: string}|null Null when this log holds nothing of the kind asked
 */
function pilotLogQuery(string $source, array $asked, bool $isFull, Language $lang): ?array
{
    $isItems = $source === 'items';
    if (pilotLogHolds($source, $asked) === false) {
        return null;
    }
    $whoIs = ['items' => 'l.id_user', 'sent' => 'a.originator'][$source] ?? 'l.qui';
    $filters = ['term' => $asked['term'], 'date_from' => $asked['from'], 'date_to' => $asked['to']] + logsNormalizeFilters([
        'source' => ['cards' => 'payment_cards', 'sent' => 'secure_send'][$source] ?? $source,
        'types' => PILOT_LOG_KINDS[$asked['kind']]['type'] ?? '',
        'user_id' => $asked['person'],
        'scope' => $asked['scope'],
        'actions' => $asked['action'],
        'channel' => $asked['channel'],
    ]);
    if ($asked['action'] !== '' && $filters['actions'] === []) {
        return null;
    }
    // A search reads the names too, and the folder is the one of the item
    $isFull = $isFull || $asked['term'] !== '' || $asked['folder'] > 0 || $asked['scope'] !== '' || isset($asked['own']);
    $where = match ($source) {
        'items' => buildItemLogFilter($filters, $lang),
        'cards' => buildPaymentCardLogFilter(['invalid_card_filter' => false] + $filters),
        'sent' => buildSecureSendLogFilter($filters),
        default => buildSystemLogFilter($filters),
    };
    if (isset($asked['own'])) {
        $where->add($asked['own'][$source]);
    }
    if ($source === 'cards' && $asked['term'] !== '') {
        // The sentences are read, not their codes
        $told = array_values(array_filter(array_keys(logsPaymentCardEvents()), static fn (string $event): bool => mb_stripos(html_entity_decode($lang->getShipped($event), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $asked['term']) !== false));
        $search = $where->addClause('OR');
        foreach (['l.field_1', 'u.login', 'u.name', 'u.lastname'] as $column) {
            $search->add($column . ' LIKE %ss', $asked['term']);
        }
        if ($told !== []) {
            $search->add('l.label IN %ls', $told);
        }
    }
    if ($asked['role'] > 0) {
        $holders = DB::queryFirstColumn('SELECT DISTINCT user_id FROM ' . prefixTable('users_roles') . ' WHERE role_id = %i', $asked['role']);
        // The author of an event of the system can be an address: compared as texts
        $where->add($holders === [] ? '1 = 0' : $whoIs . ($whoIs === 'l.qui' ? ' IN %ls' : ' IN %li'), $holders);
    }
    $users = ' LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = ';
    if ($source === 'sent') {
        return [
            'from' => prefixTable('secure_send_audit') . ' AS a' . ($isFull ? $users . 'a.originator
                LEFT JOIN ' . prefixTable('items') . ' AS i ON i.id = a.item_id' : ''),
            'where' => $where, 'kind' => "'sent'", 'date' => 'a.occurred_at', 'who' => $whoIs,
        ];
    }
    if ($isItems === false) {
        return [
            'from' => prefixTable('log_system') . ' AS l' . ($isFull ? $users . 'l.qui' : ''),
            'where' => $where,
            'kind' => "CASE l.type WHEN 'user_connection' THEN 'entry' WHEN 'failed_auth' THEN 'refused' WHEN 'error' THEN 'error' WHEN 'payment_card' THEN 'card' ELSE 'admin' END",
            'date' => 'l.date',
            'who' => $whoIs,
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
        'date' => 'l.date',
        'who' => $whoIs,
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
    foreach (['items', 'system', 'cards', 'sent'] as $source) {
        // Every kind is counted, whatever the one asked: the choice stays open
        $all = $bounds === [] ? null : pilotLogQuery($source, ['from' => $bounds[0], 'to' => end($bounds), 'kind' => ''] + $asked, false, $lang);
        if ($all !== null) {
            array_push($rows, ...DB::query(
                'SELECT ' . $all['kind'] . ' AS kind, INTERVAL(CAST(' . $all['date'] . ' AS UNSIGNED), ' . implode(', ', $bounds) . ') AS bar, COUNT(*) AS n
                FROM ' . $all['from'] . ' WHERE %l GROUP BY kind, bar',
                $all['where']
            ));
        }
        $query = $asked['kind'] === 'refused' ? null : pilotLogQuery($source, $asked, false, $lang);
        if ($query === null) {
            continue;
        }
        // The author of a refusal is an address, not an account, and whoever opens a link is not its sender
        $query['where']->add(['system' => "l.type NOT IN ('failed_auth', 'error')", 'sent' => "a.event = 'created'"][$source] ?? '1 = 1');
        foreach (DB::query('SELECT ' . $query['who'] . ' AS person, COUNT(*) AS n FROM ' . $query['from'] . ' WHERE %l GROUP BY person', $query['where']) as $row) {
            $acts[(int) $row['person']] = ($acts[(int) $row['person']] ?? 0) + (int) $row['n'];
        }
    }
    foreach ($bounds === [] ? [] : pilotLogArticles(['from' => $bounds[0], 'to' => end($bounds), 'kind' => ''] + $asked, $SETTINGS, $lang) as $row) {
        $rows[] = ['kind' => 'article', 'bar' => count(array_filter($bounds, static fn (int $bound): bool => $bound <= $row['date'])), 'n' => 1];
    }
    foreach (pilotLogArticles($asked, $SETTINGS, $lang) as $row) {
        $acts[$row['user_id']] = ($acts[$row['user_id']] ?? 0) + 1;
    }
    $acts = array_diff_key($acts, array_flip(array_merge([0], teampassGetSystemAccountIds())));
    $held = [];
    foreach ($acts === [] ? [] : DB::query('SELECT user_id, role_id FROM ' . prefixTable('users_roles') . ' WHERE user_id IN %li', array_keys($acts)) as $row) {
        if (isset($asked['own']) === false || in_array((int) $row['role_id'], $asked['own']['roles'], true)) {
            $held[(int) $row['user_id']][] = (int) $row['role_id'];
        }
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
            CASE WHEN l.raison LIKE %s THEN 1 ELSE 0 END AS is_password,
            CASE WHEN l.raison LIKE %s THEN 1 ELSE 0 END AS is_api, t.title AS folder, t.personal_folder, i.label, u.name, u.lastname, u.login
        FROM ' . $query['from'] . ' WHERE %l ORDER BY CAST(l.date AS UNSIGNED) DESC, l.increment_id DESC LIMIT %i',
        'at_pw%',
        '%tp_src=api%',
        $query['where'],
        $asked['most']
    ) as $row) {
        $isLink = $row['action'] === 'at_shown' && (int) $row['id_user'] === logsOtvUserId();
        $lines[] = [
            'id' => 'i' . $row['id'], 'at' => (int) $row['date'], 'kind' => (string) $row['kind'],
            'text' => pilotLogSentence((string) $row['action'], $row['action'] === 'at_modification' && (int) $row['is_password'] === 1, $isLink, $say),
            'who' => $who($row, (int) $row['id_user']),
            'what' => $row['label'] === null ? $say('pilot_log_erased', ['id' => (int) $row['id_item']]) : html_entity_decode((string) $row['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            // A personal folder is named after the number of its owner
            'more' => implode(', ', array_filter([
                (int) $row['personal_folder'] === 1 ? (string) $lang->get('at_personnel') : html_entity_decode((string) $row['folder'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                (int) $row['is_api'] === 1 ? 'API' : '',
            ], static fn (string $part): bool => $part !== '')),
        ];
    }
    $query = pilotLogQuery('system', $asked, true, $lang);
    $rows = $query === null ? [] : DB::query(
        'SELECT l.id, l.date, l.type, l.label, l.qui, l.field_1, ' . $query['kind'] . ' AS kind, u.name, u.lastname, u.login
        FROM ' . $query['from'] . ' WHERE %l ORDER BY CAST(l.date AS UNSIGNED) DESC, l.id DESC LIMIT %i',
        $query['where'],
        $asked['most']
    );
    // Only the management of the accounts names its target by its number, and not always: it can be the one of a token
    $isTarget = static fn (array $row): bool => $row['type'] === 'user_mngt' && ctype_digit((string) $row['field_1'])
        && in_array(userLogsUserManagementAction((string) $row['label']), [...USER_LOGS_ACCOUNT_EVENTS, ...PILOT_LOG_ACCOUNT_EVENTS], true);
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
        } elseif ($row['kind'] === 'error') {
            $line['text'] = $say('pilot_log_error');
            $line['what'] = mb_strimwidth(stripslashes($label), 0, 500, '…');
            $line['who'] = $row['login'] === null ? (string) $row['qui'] : $line['who'];
            $line['more'] = $line['who'];
        } elseif ($row['kind'] === 'entry') {
            $line['text'] = $say($label === 'disconnect' ? 'pilot_log_out' : 'pilot_log_in');
            $line['more'] = logsSystemRowIsApi((string) $row['type'], $label, $detail) ? 'API' : '';
        } else {
            $told = formatAdminLogLabel($label, $lang);
            $line['text'] = $say('pilot_log_admin');
            $line['what'] = $told === $label ? (string) $lang->get($label) : $told;
            $line['more'] = match (true) {
                $isTarget($row) => $targets[(int) $row['field_1']] ?? $say('pilot_log_gone', ['id' => (int) $row['field_1']]),
                $label === 'secure_send_audit_retention_purge' => formatSecureSendRetentionSummary((string) $row['field_1'], $lang, $SETTINGS),
                // The number of a review or of a token tells nothing
                str_starts_with($label, 'at_review_') || ($row['type'] === 'user_mngt' && ctype_digit($detail)) => '',
                default => mb_strimwidth($detail, 0, 200, '…'),
            };
        }
        $plain = static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines[] = array_merge($line, ['who' => $plain($line['who']), 'what' => $plain($line['what']), 'more' => $plain($line['more'])]);
    }
    array_push($lines, ...pilotLogLinesApart($asked, $SETTINGS, $lang, $who));
    usort($lines, static fn (array $one, array $other): int => $other['at'] <=> $one['at']);

    // Same days as the ones that are drawn: where the server is, not where the browser is
    return array_map(
        static fn (array $line): array => $line + ['day' => date('Y-m-d', $line['at']), 'hour' => date('H:i', $line['at'])],
        array_slice($lines, 0, $asked['most'])
    );
}

/**
 * Events of the logs that stand apart: the Secure Sends, the payment cards and the knowledge base.
 *
 * @param array<string, mixed>                        $asked    From pilotLogAsked()
 * @param array<string, mixed>                        $SETTINGS TeamPass settings
 * @param Language                                    $lang     Language
 * @param callable(array<string, mixed>, int): string $who      Name of an account
 *
 * @return array<int, array{id: string, at: int, kind: string, text: string, who: string, what: string, more: string}> Same lines as pilotLogLines(), without their day
 */
function pilotLogLinesApart(array $asked, array $SETTINGS, Language $lang, callable $who): array
{
    $say = pilotSay($lang);
    $plain = static fn (mixed $text): string => html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = [];
    $query = pilotLogQuery('sent', $asked, true, $lang);
    foreach ($query === null ? [] : DB::query(
        'SELECT a.id, a.occurred_at, a.event, a.reason, a.send_id, a.originator, a.item_id, a.send_type, a.has_passphrase, a.is_public,
            a.max_views, a.views, a.failed_attempts, a.expires_at, a.attachment_count, a.delivery_channel, i.label, u.name, u.lastname, u.login
        FROM ' . $query['from'] . ' WHERE %l ORDER BY a.occurred_at DESC, a.id DESC LIMIT %i',
        $query['where'],
        $asked['most']
    ) as $row) {
        $name = $plain($who($row, (int) $row['originator']));
        $lines[] = [
            'id' => 'l' . $row['id'], 'at' => (int) $row['occurred_at'], 'kind' => 'sent', 'who' => $name,
            'text' => $say('pilot_log_sent'),
            'what' => match (true) {
                $row['send_type'] === 'note' => $plain($lang->get('secure_send_note')),
                $row['label'] !== null => $plain($row['label']),
                default => $say('pilot_log_erased', ['id' => (int) $row['item_id']]),
            },
            'more' => $plain(pilotLogSentDetails($row, $name, $lang, $SETTINGS)),
        ];
    }
    $query = pilotLogQuery('cards', $asked, true, $lang);
    foreach ($query === null ? [] : DB::query(
        'SELECT l.id, l.date, l.label, l.qui, l.field_1, u.name, u.lastname, u.login
        FROM ' . $query['from'] . ' WHERE %l ORDER BY CAST(l.date AS UNSIGNED) DESC, l.id DESC LIMIT %i',
        $query['where'],
        $asked['most']
    ) as $row) {
        $lines[] = [
            'id' => 'c' . $row['id'], 'at' => (int) $row['date'], 'kind' => 'card', 'who' => $plain($who($row, (int) $row['qui'])),
            'text' => $say('pilot_log_admin'), 'what' => $plain($lang->getShipped((string) $row['label'])),
            'more' => (string) $row['field_1'] === '' ? '' : $plain($lang->get('logs_card_id')) . ' ' . $plain($row['field_1']),
        ];
    }
    foreach (array_slice(pilotLogArticles($asked, $SETTINGS, $lang), 0, $asked['most']) as $row) {
        $lines[] = [
            'id' => 'k' . $row['increment_id'], 'at' => $row['date'], 'kind' => 'article', 'who' => $plain($row['who']),
            'text' => pilotLogSentence($row['action'], false, false, $say), 'what' => $plain($row['label']), 'more' => $plain($row['reason_display']),
        ];
    }

    return $lines;
}

/**
 * What happened to a Secure Send, who sent it, and what protects it.
 *
 * @param array<string, mixed> $row      Row of the journal of the Secure Sends
 * @param string               $sender   Name of who sent it
 * @param Language             $lang     Language
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string
 */
function pilotLogSentDetails(array $row, string $sender, Language $lang, array $SETTINGS): string
{
    $say = static fn (string $key, array $marks = []): string => strtr((string) $lang->get('logs_secure_send_' . $key), $marks);
    $parts = [
        trim($say('event_' . $row['event']) . ((string) $row['reason'] === '' ? '' : ' ' . $say('reason_' . $row['reason']))),
        (string) $lang->get('logs_col_secure_send_link') . ' ' . $row['send_id'],
        $sender,
        (int) $row['max_views'] === 0 ? '' : $say('views', ['#tp_views#' => (string) $row['views'], '#tp_max#' => (string) $row['max_views']]),
        (int) $row['has_passphrase'] === 1 ? $say('passphrase') : '',
        (int) $row['is_public'] === 1 ? $say('public') : '',
        (int) $row['failed_attempts'] > 0 ? $say('failed', ['#tp_count#' => (string) $row['failed_attempts']]) : '',
        (int) $row['expires_at'] > 0 ? $say('expires', ['#tp_date#' => date($SETTINGS['date_format'] . ' ' . $SETTINGS['time_format'], (int) $row['expires_at'])]) : '',
        (int) $row['attachment_count'] > 0 ? $say('attachment_count', ['#tp_count#' => (string) $row['attachment_count']]) : '',
        $row['delivery_channel'] === 'direct_email' ? $say('email_queued') : '',
    ];

    return implode(', ', array_filter($parts));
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
