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
 * What makes an instance look like the organisation it belongs to, for the control centre: what leaves it, the
 * fields of the items, its name and images, the import (requests: pilot.queries.php).
 *
 * @file      pilot_shape.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_shape_logic.php';
require_once __DIR__ . '/field_categories.php';
require_once __DIR__ . '/branding_logic.php';
require_once __DIR__ . '/php_binary_logic.php';
require_once __DIR__ . '/storage_folder_logic.php';

/**
 * What the page of the sharing shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotSharingPage(array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);
    $sent = DB::queryFirstRow('SELECT COUNT(*) AS n FROM ' . prefixTable('otv') . ' WHERE time_limit >= %i AND views < max_views', time());

    return [
        'entity' => brandingPublicEntityName((string) ($SETTINGS['public_entity_name'] ?? '')),
        'logo' => brandingSecureSendLogoUrl((string) ($SETTINGS['custom_logo'] ?? ''), pilotImagePlace()),
        'open' => (int) ($sent['n'] ?? 0),
        'roles' => pilotRoleSheets(),
        'fields' => pilotFields('sharing', 'files', $SETTINGS, $say),
        'rules' => pilotRules('sharing', $SETTINGS, $say),
    ];
}

/**
 * What the page of the fields shows: groups of fields, and the folders each one is asked in.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotFieldsPage(array $SETTINGS, Language $lang): array
{
    $read = static fn (mixed $text): string => html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $folders = array_map(static fn (array $folder): array => ['id' => $folder['id'], 'name' => $folder['name'], 'depth' => $folder['depth']], pilotFolderSheets());
    $asked = $inherit = [];
    foreach (DB::query(
        'SELECT id_category, id_folder, inherit_subfolders FROM ' . prefixTable('categories_folders') . ' WHERE id_folder IN %li',
        array_column($folders, 'id') ?: [0]
    ) as $row) {
        $asked[(int) $row['id_category']][] = (int) $row['id_folder'];
        if ((int) $row['inherit_subfolders'] === 1) {
            $inherit[(int) $row['id_category']][] = (int) $row['id_folder'];
        }
    }
    $filled = DB::query('SELECT field_id, COUNT(DISTINCT item_id) AS items FROM ' . prefixTable('categories_items') . ' WHERE data <> %s GROUP BY field_id', '');
    $filled = array_column($filled, 'items', 'field_id');
    $fields = $groups = [];
    foreach (DB::query('SELECT * FROM ' . prefixTable('categories') . ' ORDER BY `order` ASC, id ASC') as $row) {
        $id = (int) $row['id'];
        if ((int) $row['level'] === 0) {
            $groups[] = [
                'id' => $id, 'name' => $read($row['title']), 'folders' => $asked[$id] ?? [],
                'inheritFolders' => $inherit[$id] ?? [],
            ];
            continue;
        }
        $fields[(int) $row['parent_id']][] = [
            'id' => $id,
            'name' => $read($row['title']),
            'kind' => $row['type'] === 'textarea' ? 'textarea' : 'text',
            'must' => (int) $row['is_mandatory'] === 1,
            'hidden' => (int) $row['masked'] === 1,
            'sealed' => (int) $row['encrypted_data'] === 1,
            'roles' => pilotFieldRoles((string) $row['role_visibility']),
            'nobody' => (string) $row['role_visibility'] === '',
            'pattern' => $read($row['regex']),
            'items' => (int) ($filled[$id] ?? 0),
        ];
    }

    return [
        'groups' => array_map(static fn (array $group): array => $group + ['fields' => $fields[$group['id']] ?? []], $groups),
        'folders' => $folders,
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name']], pilotRoleSheets()),
        'rules' => pilotRules('fields', $SETTINGS, pilotSay($lang)),
    ];
}

/**
 * Tell the items and the people that the fields changed.
 *
 * @param string $action What was done, as fields.queries.php names it
 * @param string $label  Name of the field or of the group
 * @param string $login  Login of the administrator
 *
 * @return void
 */
function pilotFieldsChanged(string $action, string $label, string $login): void
{
    handleFoldersCategories([]);
    emitWebSocketEvent('fields_updated', 'broadcast', null, ['action' => $action, 'label' => $label, 'changed_by' => $login]);
}

/**
 * Create or change a group of fields.
 *
 * @param array<string, mixed> $asked Group name, folder selection and optional rules
 * @param string               $login Login of the administrator
 *
 * @return string Language key of a refusal, '' when done
 */
function pilotWriteGroup(array $asked, string $login): string
{
    $name = is_string($asked['name'] ?? null) ? $asked['name'] : '';
    $title = htmlspecialchars(trim($name), ENT_QUOTES, 'UTF-8');
    try {
        $id = in_array($asked['id'] ?? 0, [0, '0'], true) ? 0 : fieldCategoryId($asked['id']);
        [$selected, $inherit] = fieldCategorySelection($asked);
        $original = array_key_exists('originalFolders', $asked) ? fieldCategoryFolderIds($asked['originalFolders']) : null;
    } catch (InvalidArgumentException) {
        return 'pilot_field_refused';
    }
    $available = array_column(pilotFolderSheets(), 'id', 'id');
    if ($title === '' || mb_strlen($title) > 255 || array_diff_key($selected, $available) !== []) {
        return 'pilot_field_refused';
    }
    DB::startTransaction();
    try {
        $linked = [];
        if ($id === 0) {
            $last = (int) DB::queryFirstField('SELECT MAX(`order`) FROM ' . prefixTable('categories') . ' WHERE level = 0');
            DB::insert(prefixTable('categories'), ['parent_id' => 0, 'title' => $title, 'level' => 0, 'order' => $last + 1]);
            $id = (int) DB::insertId();
        } else {
            if (DB::queryFirstField(
                'SELECT id FROM ' . prefixTable('categories') . ' WHERE id = %i AND level = 0 FOR UPDATE', $id
            ) === null) {
                DB::rollback();
                return 'pilot_settled_meanwhile';
            }
            DB::update(prefixTable('categories'), ['title' => $title], 'id = %i', $id);
            $linked = fieldCategoryFolderIds(DB::queryFirstColumn(
                'SELECT id_folder FROM ' . prefixTable('categories_folders') . ' WHERE id_category = %i FOR UPDATE',
                $id
            ));
        }
        // Keep assignments created after the editor opened and folders outside its scope.
        $removed = array_diff_key(array_intersect_key($linked, $available, $original ?? $linked), $selected);
        writeFieldCategoryLinks($id, array_diff_key($selected, $linked), $removed, $selected, $inherit);
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }
    pilotFieldsChanged('category_updated', $title, $login);

    return '';
}

/**
 * Create or change a field. What the items already hold in it is never rewritten: whether it is encrypted is
 * chosen once, when the field is created.
 *
 * @param array<string, mixed> $asked From the browser, checked by pilotFieldAsked()
 * @param string               $login Login of the administrator
 *
 * @return string Language key of a refusal, '' when done
 */
function pilotWriteField(array $asked, string $login): string
{
    $field = pilotFieldAsked($asked, array_column(pilotRoleSheets(), 'id'));
    $group = (int) ($asked['group'] ?? 0);
    $id = (int) ($asked['id'] ?? 0);
    if ($field === null) {
        return 'pilot_field_refused';
    }
    if (DB::queryFirstField('SELECT id FROM ' . prefixTable('categories') . ' WHERE id = %i AND level = 0', $group) === null
        || ($id !== 0 && DB::queryFirstField('SELECT id FROM ' . prefixTable('categories') . ' WHERE id = %i AND level > 0', $id) === null)
    ) {
        return 'pilot_settled_meanwhile';
    }
    if ($id === 0) {
        $last = (int) DB::queryFirstField('SELECT MAX(`order`) FROM ' . prefixTable('categories') . ' WHERE parent_id = %i', $group);
        DB::insert(prefixTable('categories'), $field + ['parent_id' => $group, 'level' => 1, 'order' => $last + 1, 'encrypted_data' => (int) (($asked['sealed'] ?? true) !== false)]);
    } else {
        DB::update(prefixTable('categories'), $field + ['parent_id' => $group], 'id = %i', $id);
    }
    pilotFieldsChanged($id === 0 ? 'field_added' : 'field_updated', $field['title'], $login);

    return '';
}

/**
 * Put the groups, or the fields of a group, in order.
 *
 * @param int             $group Group, 0 to order the groups
 * @param array<int, int> $ids   All of them, the first one first
 * @param string          $login Login of the administrator
 *
 * @return string Language key of a refusal, '' when done
 */
function pilotOrderFields(int $group, array $ids, string $login): string
{
    $stored = DB::queryFirstColumn('SELECT id FROM ' . prefixTable('categories') . ' WHERE parent_id = %i AND level = %i', $group, $group === 0 ? 0 : 1);
    if ($ids === [] || pilotIsSameSet($ids, array_map('intval', $stored)) === false) {
        return 'pilot_settled_meanwhile';
    }
    foreach ($ids as $rank => $id) {
        DB::update(prefixTable('categories'), ['order' => $rank + 1], 'id = %i', $id);
    }
    pilotFieldsChanged('field_updated', '', $login);

    return '';
}

/**
 * Remove a field, or a group with all its fields, and what the items hold in them.
 *
 * @param int    $id     Field or group
 * @param int    $userId Administrator
 * @param string $login  Login of the administrator
 *
 * @return string Language key of a refusal, '' when done
 */
function pilotDropField(int $id, int $userId, string $login): string
{
    $row = DB::queryFirstRow('SELECT id, title, level FROM ' . prefixTable('categories') . ' WHERE id = %i', $id);
    if ($row === null) {
        return 'pilot_settled_meanwhile';
    }
    $fields = (int) $row['level'] === 0
        ? array_map('intval', DB::queryFirstColumn('SELECT id FROM ' . prefixTable('categories') . ' WHERE parent_id = %i', $id))
        : [$id];
    DB::startTransaction();
    try {
        foreach ($fields as $field) {
            // The items that lose a value are told to the offline clients before it is gone
            bumpItemRevisionsForField($field, $userId);
            DB::delete(prefixTable('categories_items'), 'field_id = %i', $field);
        }
        DB::delete(prefixTable('categories'), 'id IN %li', array_merge($fields, [$id]));
        if ((int) $row['level'] === 0) {
            DB::delete(prefixTable('categories_folders'), 'id_category = %i', $id);
        }
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }
    pilotFieldsChanged('deleted', (string) $row['title'], $login);

    return '';
}

/**
 * Settings with the lists the rules and the fields of a page choose from.
 *
 * @param string               $page     Key of PILOT_RULES
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, mixed>
 */
function pilotWithLists(string $page, array $SETTINGS): array
{
    if ($page === 'directories') {
        return $SETTINGS + ['@roles' => array_column(pilotRoleSheets(), 'name', 'id')];
    }
    if ($page !== 'identity') {
        return $SETTINGS;
    }
    $zones = [];
    $now = new DateTimeImmutable();
    foreach (DateTimeZone::listIdentifiers() as $zone) {
        $parts = explode('/', str_replace('_', ' ', $zone), 2);
        $zones[$zone] = ($parts[1] ?? $parts[0]) . ' (' . $now->setTimezone(new DateTimeZone($zone))->format('P') . ')';
    }
    asort($zones);
    $languages = array_column(DB::query('SELECT name, label FROM ' . prefixTable('languages') . ' ORDER BY label'), 'label', 'name');

    return $SETTINGS + ['@zones' => $zones, '@languages' => array_map(static fn (mixed $label): string => html_entity_decode((string) $label, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $languages)];
}

/**
 * Folder of the images of the organisation.
 *
 * @return string Absolute path
 */
function pilotImagePlace(): string
{
    return TEAMPASS_ROOT . '/public/assets/custom';
}

/**
 * What the page of the identity shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotIdentityPage(array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);
    $place = pilotImagePlace();
    $names = array_filter(is_dir($place) ? (scandir($place) ?: []) : [], brandingIsCustomImageName(...));

    return [
        'images' => array_values(array_map(static fn (string $name): array => ['name' => $name, 'url' => brandingCustomImageUrl($name, $place)], $names)),
        'canKeep' => is_dir($place) && is_writable($place),
        'fields' => pilotFields('identity', 'brand', $SETTINGS, $say),
        'rules' => pilotRules('identity', pilotWithLists('identity', $SETTINGS), $say),
    ];
}

/**
 * Keep an image of the organisation. It is decoded then written again, under a name made here: nothing of the
 * file received but its pixels reaches the folder served by the web server.
 *
 * @param string $kind    'logo' or 'background'
 * @param string $encoded Content of the file, in base 64
 *
 * @return array{refusal: string, name: string}
 */
function pilotKeepImage(string $kind, string $encoded): array
{
    $bytes = (string) base64_decode($encoded, true);
    $refusal = in_array($kind, ['logo', 'background'], true) ? pilotImageRefusal($bytes) : 'error_not_allowed_to';
    if ($refusal !== '') {
        return ['refusal' => $refusal, 'name' => ''];
    }
    if (is_dir(pilotImagePlace()) === false || is_writable(pilotImagePlace()) === false) {
        return ['refusal' => 'pilot_image_no_place', 'name' => ''];
    }
    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        return ['refusal' => 'pilot_image_unknown', 'name' => ''];
    }
    $name = $kind . '-' . substr(hash('sha256', $bytes), 0, 12) . ($kind === 'logo' ? '.png' : '.jpg');
    $path = pilotImagePlace() . '/' . $name;
    if ($kind === 'logo') {
        // A logo may be transparent
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }
    $isWritten = $kind === 'logo' ? imagepng($image, $path) : imagejpeg($image, $path, 86);

    return $isWritten ? ['refusal' => '', 'name' => $name] : ['refusal' => 'pilot_image_no_place', 'name' => ''];
}

/**
 * What the page of the import shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotImportPage(array $SETTINGS, Language $lang): array
{
    return ['rules' => pilotRules('import', $SETTINGS, pilotSay($lang))];
}

/**
 * Settings held by the pages, with where each one is changed.
 *
 * @param array<string, mixed>                                            $SETTINGS TeamPass settings
 * @param Language                                                        $lang     Language
 * @param array<string, array<string, array<int, array<string, mixed>>>> $more     Page => step => fields to add
 *
 * @return array<int, array{page: string, id: string, text: string, value: string, names: array<int, string>, settings: array<int, string>}>
 */
function pilotEverySetting(array $SETTINGS, Language $lang, array $more = []): array
{
    $say = pilotSay($lang);
    $rules = $fields = [];
    foreach (array_keys(PILOT_RULES) as $page) {
        $rules[$page] = pilotRules($page, pilotWithLists($page, $SETTINGS), $say);
    }
    foreach (array_diff(array_keys(PILOT_FIELDS), ['settings']) as $page) {
        $fields[$page] = [];
        foreach (array_keys(PILOT_FIELDS[$page]) as $part) {
            $fields[$page] = array_merge($fields[$page], ...array_values(pilotFields($page, (string) $part, pilotWithLists($page, $SETTINGS), $say)));
        }
    }
    foreach ($more as $page => $steps) {
        $fields[$page] = array_merge($fields[$page] ?? [], ...array_values($steps));
    }

    return pilotHeldSettings($rules, $fields, array_column(pilotRoleSheets(), 'name', 'id'), static fn (string $field): string => pilotSettingName($field, $lang), $say);
}

/**
 * What the list of all the settings shows: those without a page of their own, and where the others are.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotSettingsPage(array $SETTINGS, Language $lang): array
{
    $say = pilotSay($lang);

    return [
        'names' => array_map(static fn (string $step): string => $say('pilot_set_' . $step), array_combine(array_keys(PILOT_FIELDS['settings']['all']), array_keys(PILOT_FIELDS['settings']['all']))),
        'fields' => pilotFields('settings', 'all', $SETTINGS, $say),
        'sure' => pilotRecoverySure($say),
        'held' => pilotEverySetting($SETTINGS, $lang),
    ];
}

/**
 * What is said before the number of iterations changes: the copies already made can no longer be opened.
 *
 * @param callable(string, array<string, string|int>=): string $say Text of a language key
 *
 * @return array<string, array{text: string, only: string|null, except: array<int, string>}> Setting => question
 */
function pilotRecoverySure(callable $say): array
{
    $copies = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE private_key_backup IS NOT NULL AND private_key_backup <> %s AND deleted_at IS NULL AND id NOT IN %li',
        '',
        teampassGetSystemAccountIds()
    );

    return $copies === 0 ? [] : ['transparent_key_recovery_pbkdf2_iterations' => ['text' => $say('pilot_sure_iterations', ['count' => $copies]), 'only' => null, 'except' => []]];
}

/**
 * Fields of these pages, once checked for what they are.
 *
 * @param array<string, string> $settings Setting => value typed
 * @param array<string, mixed>  $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, settings: array<string, string>}
 */
function pilotShapeFields(array $settings, array $SETTINGS): array
{
    foreach (array_intersect(['upload_docext', 'upload_imagesext', 'upload_pkgext', 'upload_otherext'], array_keys($settings)) as $field) {
        $list = pilotExtensions($settings[$field]);
        if ($list === null) {
            return ['refusal' => 'pilot_extension_refused', 'settings' => []];
        }
        $settings[$field] = $list;
    }
    if (($settings['otv_subdomain'] ?? '') !== '') {
        require_once __DIR__ . '/secure_send_url.php';
        try {
            secureSendBaseUrl(['otv_subdomain' => $settings['otv_subdomain']] + $SETTINGS, true);
        } catch (InvalidArgumentException $error) {
            return ['refusal' => 'secure_send_invalid_public_url', 'settings' => []];
        }
    }
    if (isset($settings['public_entity_name'])) {
        $settings['public_entity_name'] = brandingPublicEntityName($settings['public_entity_name']);
    }
    if (isset($settings['email_server_url'])) {
        // The links are written after it
        $settings['email_server_url'] = rtrim($settings['email_server_url'], '/');
    }
    if (isset($settings['webauthn_rp_id'])) {
        // Any other value would be ignored until the address changes, then put every passkey out of reach
        require_once __DIR__ . '/webauthn_login_logic.php';
        $settings['webauthn_rp_id'] = strtolower($settings['webauthn_rp_id']);
        if ($settings['webauthn_rp_id'] !== '' && webauthnLoginRpIdIsValidFor($settings['webauthn_rp_id'], webauthnLoginHostOf((string) ($SETTINGS['cpassman_url'] ?? ''))) === false) {
            return ['refusal' => 'pilot_passkey_domain_refused', 'settings' => []];
        }
    }
    foreach (['cpassman_url', 'favicon', 'email_server_url'] as $field) {
        $address = $settings[$field] ?? null;
        if ($address !== null && ($address !== '' || $field === 'cpassman_url') && (filter_var($address, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $address) !== 1)) {
            return ['refusal' => 'pilot_address_not_web', 'settings' => []];
        }
    }
    foreach (array_intersect(['cpassman_dir', 'path_to_files_folder', 'path_to_upload_folder'], array_keys($settings)) as $field) {
        if (is_dir($settings[$field]) === false) {
            return ['refusal' => 'pilot_folder_unknown', 'settings' => []];
        }
        if (in_array($field, storageFolderSettingNames(), true) && storageFolderIsInsideWebRoot($settings[$field], TEAMPASS_ROOT . '/public')) {
            return ['refusal' => 'admin_storage_folder_inside_web_root', 'settings' => []];
        }
    }
    $binary = $settings['cli_php_binary_path'] ?? '';
    if ($binary !== '' && phpBinaryIsAcceptable($binary, phpBinaryFoldersKeptOut($SETTINGS, TEAMPASS_ROOT)) === false) {
        return ['refusal' => 'pilot_php_refused', 'settings' => []];
    }
    if (isset($settings['nb_items_by_query']) && $settings['nb_items_by_query'] !== 'auto' && (ctype_digit($settings['nb_items_by_query']) === false || (int) $settings['nb_items_by_query'] < 1)) {
        return ['refusal' => 'pilot_field_refused', 'settings' => []];
    }
    if (($settings['restricted_to'] ?? '') === '0') {
        // Nothing is left to open to the roles
        $settings['restricted_to_roles'] = '0';
    }
    // An address the sign-in page would silently ignore
    $background = $settings['custom_login_background'] ?? '';
    if ($background !== '' && brandingBackgroundUrl($background, pilotImagePlace()) === '') {
        return ['refusal' => 'pilot_image_not_there', 'settings' => []];
    }

    return ['refusal' => '', 'settings' => $settings];
}
