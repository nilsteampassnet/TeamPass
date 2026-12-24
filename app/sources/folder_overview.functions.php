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
 * Overview of a folder on the new passwords page: strength of its passwords, renewals and last
 * changes. Metadata only: nothing is decrypted, and no previous value leaves the server.
 *
 * @file      folder_overview.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Strength of a password as shown by the meters.
 *
 * @param string $health     State given by securityPasswordHealthStatus()
 * @param mixed  $complexity Stored complexity level
 *
 * @return int From 1 to 5, 0 when there is no password or when its strength is unknown
 */
function folderOverviewStrength(string $health, mixed $complexity): int
{
    if (in_array($health, ['weak', 'healthy'], true) === false) {
        return 0;
    }
    $strength = 1;
    foreach ([TP_PW_STRENGTH_2, TP_PW_STRENGTH_3, TP_PW_STRENGTH_4, TP_PW_STRENGTH_5] as $threshold) {
        $strength += (int) $complexity >= $threshold ? 1 : 0;
    }

    // A short password is weak whatever its complexity
    return $health === 'weak' ? min($strength, 2) : $strength;
}

/**
 * Turn the log entries of a folder into the lines shown to the user.
 *
 * Saving an item writes one entry for each modified value: those of one save make one line, and the
 * same change of the same item by the same user is only told once.
 *
 * @param array<int, array<string, mixed>> $rows  Entries, most recent first
 * @param int                              $limit Number of lines
 *
 * @return array<int, array{item_id: int, label: string, user_id: int, name: string, kind: string, date: int}>
 */
function folderOverviewActivity(array $rows, int $limit): array
{
    $lines = [];
    foreach ($rows as $row) {
        $line = [
            'item_id' => (int) $row['item_id'],
            'label' => (string) $row['label'],
            'user_id' => (int) $row['user_id'],
            'name' => trim((string) $row['name'] . ' ' . (string) $row['lastname']) ?: (string) $row['login'],
            'kind' => (string) $row['kind'],
            'date' => (int) $row['date'],
        ];
        foreach ($lines as $index => $known) {
            if ($known['item_id'] !== $line['item_id'] || $known['user_id'] !== $line['user_id']) {
                continue;
            }
            if ($known['kind'] === $line['kind']) {
                continue 2;
            }
            if (abs($known['date'] - $line['date']) <= 60 && in_array('modified', [$known['kind'], $line['kind']], true)) {
                // The precise change says more than "modified"
                $lines[$index]['kind'] = $known['kind'] === 'modified' ? $line['kind'] : $known['kind'];
                continue 2;
            }
        }
        $lines[] = $line;
    }

    return array_slice($lines, 0, $limit);
}

/**
 * Read the overview of a folder, limited to the items the user can open.
 *
 * The caller has checked the access to the folder. As in the history of an item, who has read or
 * copied a password is not told.
 *
 * @param int                  $folderId Folder
 * @param int                  $userId   User who looks at it
 * @param array<string, mixed> $settings Settings of the instance
 *
 * @return array{health: array{score: int, weak: int, reused: int, breached: int}|null, renewal: array{expired: int, soon: int}, activity: array<int, array<string, mixed>>}
 */
function folderOverviewRead(int $folderId, int $userId, array $settings): array
{
    $accessSql = securityPostureItemAccessSql($userId);
    $dueSql = '(' . renewalBaseDateSql() . ' + ' . renewalApplicablePeriodSql($settings) . ' * ' . TP_ONE_DAY_SECONDS . ')';
    $isDueSql = renewalApplicablePeriodSql($settings) . ' > 0 AND ' . renewalBaseDateSql() . ' > 0 AND ' . $dueSql;
    $now = time();

    $counts = DB::queryFirstRow(
        'SELECT COUNT(*) AS total,
            COALESCE(SUM(' . securityPasswordHealthSql()['weak'] . '), 0) AS weak,
            COALESCE(SUM(CASE WHEN i.hibp_status = 2 THEN 1 ELSE 0 END), 0) AS breached,
            COALESCE(SUM(COALESCE(ih.flag_reused, 0)), 0) AS reused,
            COALESCE(SUM(CASE WHEN ' . $isDueSql . ' <= %i THEN 1 ELSE 0 END), 0) AS overdue,
            COALESCE(SUM(CASE WHEN ' . $isDueSql . ' > %i AND ' . $dueSql . ' <= %i THEN 1 ELSE 0 END), 0) AS soon
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('sharekeys_items') . ' AS sk ON (sk.object_id = i.id AND sk.user_id = %i)
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)
        LEFT JOIN (
            SELECT e.id_item, MAX(CAST(e.date AS UNSIGNED)) AS last_relevant_date
            FROM ' . prefixTable('log_items') . ' AS e
            INNER JOIN ' . prefixTable('items') . ' AS f ON (f.id = e.id_item)
            WHERE f.id_tree = %i AND (e.action = %s OR (e.action = %s AND e.raison LIKE %s))
            GROUP BY e.id_item
        ) AS l ON (l.id_item = i.id)
        LEFT JOIN ' . prefixTable('item_health') . ' AS ih ON (ih.item_id = i.id AND ih.user_id = %i)
        WHERE i.id_tree = %i AND i.inactif = 0 AND i.deleted_at IS NULL AND ' . $accessSql,
        $now,
        $now,
        $now + RENEWAL_DUE_SOON_DAYS * TP_ONE_DAY_SECONDS,
        $userId,
        $folderId,
        'at_creation',
        'at_modification',
        'at_pw%',
        $userId,
        $folderId
    );
    $counts = array_map('intval', $counts ?? []);

    // `raison` holds previous values: only the kind of change is read from it
    $entries = DB::query(
        'SELECT l.date, i.id AS item_id, i.label, u.id AS user_id, u.name, u.lastname, u.login,
            CASE
                WHEN l.action = %s THEN %s
                WHEN l.action = %s THEN %s
                WHEN l.action = %s THEN %s
                WHEN l.raison LIKE %s THEN %s
                WHEN l.raison LIKE %s THEN %s
                ELSE %s
            END AS kind
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('log_items') . ' AS l ON (l.id_item = i.id)
        INNER JOIN ' . prefixTable('users') . ' AS u ON (u.id = l.id_user)
        WHERE i.id_tree = %i AND i.inactif = 0 AND i.deleted_at IS NULL
            AND l.action IN %ls AND ' . $accessSql . '
        ORDER BY CAST(l.date AS UNSIGNED) DESC, l.increment_id DESC
        LIMIT 60',
        'at_creation',
        'created',
        'at_copy',
        'copied',
        'at_restored',
        'restored',
        'at_pw%',
        'password',
        'at_moved%',
        'moved',
        'modified',
        $folderId,
        ['at_creation', 'at_copy', 'at_restored', 'at_modification']
    );

    return [
        // Same switch as the security posture page
        'health' => (int) ($settings['security_dashboard_enabled'] ?? 0) === 1 && ($counts['total'] ?? 0) > 0
            ? [
                'score' => securityPostureScore($counts, $counts['total']),
                'weak' => $counts['weak'],
                'reused' => $counts['reused'],
                'breached' => $counts['breached'],
            ]
            : null,
        'renewal' => ['expired' => $counts['overdue'] ?? 0, 'soon' => $counts['soon'] ?? 0],
        'activity' => folderOverviewActivity($entries, 6),
    ];
}
