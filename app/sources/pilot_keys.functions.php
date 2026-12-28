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
 * Page of the control centre that repairs the encryption keys. The analysis and the repair themselves stay with
 * tools.queries.php.
 *
 * @file      pilot_keys.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/sharekeys_repair_logic.php';

/**
 * What the page of the keys shows before any analysis.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 * @param int                  $userId   Administrator
 *
 * @return array<string, mixed>
 */
function pilotKeysPage(array $SETTINGS, Language $lang, int $userId): array
{
    $inner = tpUserKeyDiagnosis($SETTINGS)['status'];

    return [
        // Why the key of the internal account does not open, '' when it does
        'inner' => $inner === 'ok' ? '' : (string) $lang->get(tpUserKeyStatusMessageKey($inner)),
        'sources' => pilotKeySources($userId),
        'copies' => pilotKeyCopies(),
        'backup' => (int) pilotServer($SETTINGS, $lang, time())['backupAt'],
        'running' => pilotKeysTask() === 'running',
    ];
}

/**
 * Accounts whose keys can open the elements for the repair, with how many shared items each one opens. Same
 * people as restoreSharekeysSourceUser() accepts, and the administrator, whose id is told as 0.
 *
 * @param int $userId Administrator
 *
 * @return array<int, array{id: int, name: string, login: string, keys: int}>
 */
function pilotKeySources(int $userId): array
{
    $held = [];
    // No filter on share_key: it is in no index, and the table holds millions of rows on large installations
    foreach (DB::query(
        'SELECT sk.user_id, COUNT(*) AS nb
        FROM ' . prefixTable('sharekeys_items') . ' AS sk
        INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = sk.object_id AND i.perso = 0)
        GROUP BY sk.user_id'
    ) as $row) {
        $held[(int) $row['user_id']] = (int) $row['nb'];
    }
    $sources = [];
    foreach (DB::query(
        'SELECT id, login, name, lastname FROM ' . prefixTable('users') . '
        WHERE deleted_at IS NULL AND public_key != "" AND id NOT IN %li
        ORDER BY name, lastname, login',
        [TP_USER_ID, OTV_USER_ID, SSH_USER_ID, API_USER_ID]
    ) as $row) {
        $id = (int) $row['id'];
        $sources[] = [
            'id' => $id === $userId ? 0 : $id, 'name' => pilotPersonName($row),
            'login' => html_entity_decode((string) $row['login'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'keys' => $held[$id] ?? 0,
        ];
    }
    // The administrator first
    usort($sources, static fn (array $one, array $other): int => ($other['id'] === 0) <=> ($one['id'] === 0));

    return $sources;
}

/**
 * Copies of keys made by a repair of the former versions. Their table exists only where it ran.
 *
 * @return array<int, array{code: string, at: string, who: string}>
 */
function pilotKeyCopies(): array
{
    if (DB::queryFirstField('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s', DB_NAME, prefixTable('sharekeys_backup')) < 1) {
        return [];
    }

    return array_map(static fn (array $row): array => [
        'code' => (string) $row['operation_code'],
        'at' => (string) $row['at'],
        'who' => $row['login'] === null ? '' : pilotPersonName($row),
    ], DB::query(
        'SELECT b.operation_code, MIN(b.created_at) AS at, MIN(u.login) AS login, MIN(u.name) AS name, MIN(u.lastname) AS lastname
        FROM ' . prefixTable('sharekeys_backup') . ' AS b
        LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = b.user_id
        GROUP BY b.operation_code
        ORDER BY at DESC'
    ));
}

/**
 * Where the last repair stands: the background task that gives the missing keys back.
 *
 * @return string running, failed, done, or '' when there was none
 */
function pilotKeysTask(): string
{
    $task = DB::queryFirstRow(
        'SELECT status, finished_at FROM ' . prefixTable('background_tasks') . ' WHERE process_type = %s ORDER BY increment_id DESC LIMIT 1',
        'restore_missing_sharekeys'
    );
    if ($task === null) {
        return '';
    }
    if (in_array((string) ($task['finished_at'] ?? ''), ['', '0'], true)) {
        return 'running';
    }

    return $task['status'] === 'failed' ? 'failed' : 'done';
}
