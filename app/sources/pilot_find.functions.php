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
 * Everything the palette of the control centre finds by its name (requests: pilot.queries.php).
 *
 * @file      pilot_find.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_pages.functions.php';

/**
 * What can be found: names and where they are, never what an item holds. A secret only says whether it is stored, and
 * the personal folders stay out.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 * @param int                  $userId   Administrator, who finds the searches they kept
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function pilotFindable(array $SETTINGS, Language $lang, int $userId): array
{
    $say = pilotSay($lang);
    $read = static fn (mixed $text): string => html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $folders = pilotFolderSheets();
    $paths = pilotFolderPaths($folders);

    $groups = $fields = [];
    foreach (DB::query('SELECT id, title, parent_id, level FROM ' . prefixTable('categories') . ' ORDER BY level, `order`, id') as $row) {
        if ((int) $row['level'] === 0) {
            $groups[(int) $row['id']] = $read($row['title']);
        } elseif (isset($groups[(int) $row['parent_id']])) {
            $fields[] = ['id' => (int) $row['id'], 'name' => $read($row['title']), 'group' => (int) $row['parent_id'], 'in' => $groups[(int) $row['parent_id']]];
        }
    }

    $texts = [];
    foreach (require TEAMPASS_APP . '/config/emails_templates.php' as $id => $template) {
        $texts[] = ['id' => (string) $id, 'name' => (string) $lang->get((string) $template['label']), 'about' => (string) $lang->get((string) $template['description'])];
    }

    $addresses = teampassLoadNetworkAclRules(false);

    return [
        'people' => array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => pilotPersonName($row),
            'login' => pilotLoginBeforeTrash((string) $row['login']),
            'mail' => $read($row['email']),
            'state' => $row['deleted_at'] !== null ? 'trash' : ((int) $row['disabled'] === 1 ? 'off' : 'open'),
        ], DB::query(
            'SELECT id, name, lastname, login, email, disabled, deleted_at FROM ' . prefixTable('users') . ' WHERE id NOT IN %li ORDER BY name, lastname, login',
            teampassGetSystemAccountIds()
        )),
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name'], 'people' => $role['people']], pilotRoleSheets()),
        'folders' => array_map(static fn (array $folder): array => [
            'id' => $folder['id'], 'name' => $folder['name'], 'in' => $paths[$folder['parent']] ?? '',
        ], $folders),
        'settings' => pilotEverySetting($SETTINGS, $lang, [
            'settings' => pilotFields('settings', 'all', $SETTINGS, $say),
            'emails' => pilotMailFields($SETTINGS, $say),
        ]),
        'fields' => $fields,
        'texts' => $texts,
        'tasks' => array_map(static fn (string $id): array => [
            'id' => $id, 'name' => $say('pilot_task_' . $id), 'about' => $say('pilot_task_' . $id . '_what'),
        ], array_keys(PILOT_PLANS)),
        'addresses' => array_map(static fn (array $rule): array => [
            'list' => (string) $rule['type'], 'ip' => (string) $rule['rule_definition'], 'note' => $read($rule['comment']),
        ], array_merge($addresses['blacklist'], $addresses['whitelist'])),
        'hosts' => (int) ($SETTINGS['lapr_enabled'] ?? 0) !== 1 ? [] : array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['label'], 'address' => (string) $row['hostname'],
        ], DB::query('SELECT id, label, hostname FROM ' . prefixTable('lapr_endpoints') . ' WHERE status <> %s ORDER BY label', 'deleted')),
        // Same switch as the reports
        'searches' => (int) ($SETTINGS['compliance_reports_enabled'] ?? 0) !== 1 ? [] : array_map(
            static fn (array $search): array => ['id' => $search['id'], 'name' => $search['name']],
            pilotSearchesKept($userId, $SETTINGS)
        ),
    ];
}
