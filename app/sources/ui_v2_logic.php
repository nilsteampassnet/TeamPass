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
 * Decides whether a page is served by the new interface (frontend/, built into public/dist/).
 * One setting (ui_v2, on by default) offers it to the users. Administrators always have it. Everyone
 * can go back to the classic pages: the choice is kept with the account, and by the browser for the
 * login page.
 *
 * @file      ui_v2_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/folder_list_logic.php';

/**
 * Interface asked for in the URL (index.php?ui=classic or index.php?ui=new).
 *
 * @param mixed $value Raw query parameter
 *
 * @return string 'classic', 'new', or '' when the parameter asks for nothing known
 */
function uiV2RequestedInterface(mixed $value): string
{
    return in_array($value, ['classic', 'new'], true) === true ? (string) $value : '';
}

/** Only an integer ui-classic session flag can override the browser's login design. */
function uiV2ClassicFlag(mixed $value): ?int
{
    return is_int($value) === true ? $value : null;
}

/**
 * Keep the next login in the account's design, even when the session expires before logout.
 * An explicit switch takes precedence over the account's current preference.
 *
 * @param string   $requestedInterface Result of uiV2RequestedInterface()
 * @param int|null $classic            Session flag ui-classic, null when no account choice applies
 * @param mixed    $cookie             Current teampass_ui cookie
 *
 * @return string 'classic' or 'new' to remember, or '' to leave the cookie alone
 */
function uiV2LoginCookie(string $requestedInterface, ?int $classic, mixed $cookie): string
{
    if ($requestedInterface !== '' || $classic === null) {
        return $requestedInterface;
    }

    $account = $classic === 1 ? 'classic' : 'new';
    $login = $cookie === 'classic' ? 'classic' : 'new';

    return $account === $login ? '' : $account;
}

/**
 * Tell whether the TEAMPASS_CLASSIC_UI constant of app/config/settings.php turns the new
 * interface off for the whole instance, whatever the settings say.
 *
 * @return bool
 */
function uiV2IsForcedClassic(): bool
{
    return defined('TEAMPASS_CLASSIC_UI') === true && (bool) constant('TEAMPASS_CLASSIC_UI') === true;
}

/**
 * Tell whether the built files of a page are present.
 *
 * @param string $page          Page name, also the name of its built files
 * @param string $distDirectory Absolute path of public/dist
 *
 * @return bool
 */
function uiV2IsBuilt(string $page, string $distDirectory): bool
{
    return is_file($distDirectory . '/' . $page . '.js') === true
        && is_file($distDirectory . '/' . $page . '.css') === true;
}

/**
 * Tell whether the new interface is offered: to the users and on the login page when the setting ui_v2
 * is on, always to the administrators. The setting is on until an administrator turns it off.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param bool                 $isAdmin  Administrator signed in
 *
 * @return bool
 */
function uiV2IsOffered(array $SETTINGS, bool $isAdmin = false): bool
{
    return $isAdmin === true || (int) ($SETTINGS['ui_v2'] ?? 1) === 1;
}

/**
 * Tell whether a page can be served by the new interface.
 *
 * @param string $page          Page name, also the name of its built files
 * @param bool   $isOffered     The new interface is offered to this visitor, see uiV2IsOffered()
 * @param string $distDirectory Absolute path of public/dist
 *
 * @return bool
 */
function uiV2PageIsEnabled(string $page, bool $isOffered, string $distDirectory): bool
{
    return $isOffered === true && uiV2IsBuilt($page, $distDirectory) === true;
}

/**
 * Tell whether an account can use the new passwords page. An account with something left to do
 * (keys to generate, password to change, items to migrate) stays on the classic page, the only one
 * that offers these steps. So does one whose folders are loaded level by level.
 *
 * @param array<string, mixed> $account          Row of users: special, is_ready_for_usage, personal_items_migrated
 * @param bool                 $passwordIsValid  The password has not expired
 * @param bool                 $migrationPending The sharekeys of the account are being migrated
 * @param string               $treeLoadStrategy 'full' or 'sequential'
 *
 * @return bool
 */
function uiV2AccountIsSettled(array $account, bool $passwordIsValid, bool $migrationPending, string $treeLoadStrategy): bool
{
    return in_array((string) ($account['special'] ?? ''), ['', 'none'], true) === true
        && (int) ($account['is_ready_for_usage'] ?? 0) === 1
        && (int) ($account['personal_items_migrated'] ?? 0) === 1
        && $passwordIsValid === true
        && $migrationPending === false
        && $treeLoadStrategy !== 'sequential';
}

/**
 * Custom fields visible to the user's roles, by field id. Undo the session's addslashes()
 * and one layer of storage entities so both the form and the detail view receive plain text.
 *
 * @param mixed $categories Session value system-item_fields
 *
 * @return array<int, array{title: string, category: string, categoryId: int, order: int, type: string, masked: bool, mandatory: bool, regex: string}>
 */
function uiV2ItemFields(mixed $categories): array
{
    $fields = [];
    $order = 0;
    foreach (is_array($categories) === true ? $categories : [] as $category) {
        foreach ($category['fields'] ?? [] as $field) {
            $fields[(int) $field['id']] = [
                'title' => html_entity_decode(stripslashes((string) $field['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'category' => html_entity_decode(stripslashes((string) ($category['title'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'categoryId' => (int) ($category['id'] ?? 0),
                'order' => $order++,
                'type' => (string) ($field['type'] ?? 'text'),
                'masked' => (int) ($field['masked'] ?? 0) === 1,
                'mandatory' => (int) ($field['is_mandatory'] ?? 0) === 1,
                'regex' => (string) ($field['regex'] ?? ''),
            ];
        }
    }

    return $fields;
}

/**
 * What an attachment must respect before it is sent. The upload handler checks it again.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{fileTypes: array<int, string>|null, imageLimits: array{width: int, height: int, quality: int}|null}
 */
function uiV2AttachmentRules(array $SETTINGS): array
{
    $types = [];
    foreach (['upload_docext', 'upload_imagesext', 'upload_pkgext', 'upload_otherext'] as $setting) {
        $types = array_merge($types, explode(',', strtolower((string) ($SETTINGS[$setting] ?? ''))));
    }
    $width = (int) ($SETTINGS['upload_imageresize_width'] ?? 0);
    $height = (int) ($SETTINGS['upload_imageresize_height'] ?? 0);

    return [
        'fileTypes' => (int) ($SETTINGS['upload_all_extensions_file'] ?? 0) === 1
            ? null
            : array_values(array_unique(array_filter(array_map('trim', $types)))),
        'imageLimits' => (int) ($SETTINGS['upload_imageresize_options'] ?? 0) === 1 && $width > 0 && $height > 0
            ? ['width' => $width, 'height' => $height, 'quality' => (int) ($SETTINGS['upload_imageresize_quality'] ?? 0) ?: 90]
            : null,
    ];
}

/**
 * Limits of a Secure Send, as the server applies them (secureSendLimits(), secureSendCreateLink()).
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{secureSend: bool, sendDays: int, sendViews: int, sendPassphrase: bool, sendFiles: bool, sendMaxFiles: int, sendNotes: bool, sendNoteFile: int, sendEmail: bool}
 */
function uiV2SecureSendSettings(array $SETTINGS): array
{
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    $days = (int) ($SETTINGS['otv_expiration_period'] ?? 7);

    return [
        'secureSend' => $isOn('otv_is_enabled'),
        'sendDays' => $days > 0 ? $days : 7,
        'sendViews' => max(1, (int) ($SETTINGS['secure_send_max_views'] ?? 5)),
        'sendPassphrase' => $isOn('secure_send_require_passphrase'),
        'sendFiles' => $isOn('secure_send_allow_attachments'),
        'sendMaxFiles' => SECURE_SEND_MAX_ATTACHMENTS,
        'sendNotes' => $isOn('otv_is_enabled') && $isOn('secure_send_allow_notes'),
        // Largest file joined to a note, 0 when the notes take none
        'sendNoteFile' => $isOn('secure_send_allow_attachments') ? secureSendUploadLimit($SETTINGS) : 0,
        'sendEmail' => $isOn('secure_send_allow_email') && secureSendEmailIsConfigured($SETTINGS),
    ];
}

/**
 * What the user can do on the shared folders, under the conditions of folders.queries.php and of
 * FolderManager. No administrator here: they have no access to the page.
 *
 * @param int $isManager           Manager
 * @param int $canManageAllUsers   Allowed to manage all the users
 * @param int $canCreateRootFolder Allowed to create folders at the root
 * @param int $everyoneCreates     Setting enable_user_can_create_folders
 * @param int $isReadOnly          Read-only account: no action on the shared folders, whatever its other rights
 *
 * @return array{managesFolders: bool, usesRoot: bool, createsAtRoot: bool}
 */
function uiV2FolderRights(int $isManager, int $canManageAllUsers, int $canCreateRootFolder, int $everyoneCreates, int $isReadOnly): array
{
    return [
        'managesFolders' => folderListUserCanManageSharedFolders(0, $isManager, $canManageAllUsers, $canCreateRootFolder, $everyoneCreates, $isReadOnly),
        'usesRoot' => $isReadOnly !== 1 && folderListUserCanUseRoot(0, $isManager, $canCreateRootFolder),
        // Creation only looks at this right, managers included
        'createsAtRoot' => $isReadOnly !== 1 && $canCreateRootFolder === 1,
    ];
}

/**
 * Text telling the sender which name the recipient of a Secure Send will see.
 *
 * @param bool   $showsName Setting secure_send_show_sender_name
 * @param string $name      Name of the sender
 * @param string $entity    Public name of the organization
 *
 * @return string Language key
 */
function uiV2SecureSendIdentity(bool $showsName, string $name, string $entity): string
{
    if ($showsName === false) {
        return $entity === '' ? 'secure_send_public_identity_disabled' : 'secure_send_public_identity_disabled_entity';
    }
    if ($name !== '') {
        return $entity === '' ? 'secure_send_public_identity_notice' : 'secure_send_public_identity_notice_entity';
    }

    return $entity === '' ? 'secure_send_public_identity_missing' : 'secure_send_public_identity_entity_only';
}

/**
 * Other pages offered by the new passwords page, under the same conditions as the menu of
 * index.php. The administrator has no access to the page, hence no administration entry.
 *
 * @param array<string, mixed> $SETTINGS      TeamPass settings
 * @param array<int, string>   $roles         Role ids of the user
 * @param bool                 $managesUsers  Manager or human resources
 * @param bool                 $canManageLapr Allowed to manage the accounts of servers
 *
 * @return array<int, array<string, string>> Groups of entries, page => language key
 */
function uiV2ItemsMenu(array $SETTINGS, array $roles, bool $managesUsers, bool $canManageLapr): array
{
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    $exportRoles = explode(',', str_replace(['"', '[', ']'], '', (string) ($SETTINGS['roles_allowed_to_print_select'] ?? '')));

    $pages = ['search' => 'find'];
    if ($isOn('enable_favourites')) {
        $pages['favourites'] = 'favorites';
    }
    $pages['utilities.renewal'] = 'renewal';
    if ($isOn('enable_kb')) {
        $pages['kb'] = 'kb_menu';
    }
    if ($isOn('security_dashboard_enabled')) {
        $pages['dashboard'] = 'security_dashboard';
    }

    $transfers = $isOn('allow_import') ? ['import' => 'import'] : [];
    if ($isOn('allow_print') && count(array_intersect(array_filter($roles), array_filter($exportRoles))) > 0) {
        $transfers['export'] = 'export';
    }

    $lapr = $isOn('lapr_enabled') && $canManageLapr
        // The accounts and the policies are on the same page
        ? ['lapr_endpoints' => 'linux_title']
        : [];

    $management = $managesUsers
        ? [
            // The folders are on the same page as the roles
            'users' => 'users', 'roles' => 'pilot_topic_rights', 'reviews' => 'pilot_reviews_title',
            'utilities.database' => 'pilot_now', 'utilities.deletion' => 'pilot_topic_trash', 'utilities.logs' => 'logs',
        ]
        : [];

    return array_values(array_filter([$pages, $transfers, $lapr, $management]));
}

/**
 * Whether an account can give the browser extension an access of its own. Same gate as
 * build_extension_autoconfig and generate_extension_token, which decide.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param string               $authType How the account signs in: local, ldap or oauth2
 *
 * @return bool
 */
function uiV2ExtensionIsAllowed(array $SETTINGS, string $authType): bool
{
    return (int) ($SETTINGS['api'] ?? 0) === 1
        && ((int) ($SETTINGS['extension_token_all_auth_types'] ?? 0) === 1
            || ((int) ($SETTINGS['oauth2_api_enabled'] ?? 0) === 1 && $authType === 'oauth2'));
}

/**
 * What the profile page shows to an account, under the conditions of app/pages/profile.php.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param string               $authType How the account signs in: local, ldap or oauth2
 * @param int                  $passkeys Passkeys the user signs in with
 * @param int                  $tokens   Tokens of the browser extension the user holds
 * @param int                  $devices  Paired devices of the user
 *
 * @return array{password: bool, passkeys: bool, newTokens: bool, sections: array<int, string>}
 */
function uiV2ProfileSections(array $SETTINGS, string $authType, int $passkeys, int $tokens, int $devices): array
{
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    // Only an account TeamPass authenticates by itself changes its password here
    $password = in_array($authType, ['', 'ldap', 'oauth2'], true) === false;
    // Still offered when the feature is off and something remains, to delete it
    $hasPasskeys = (int) ($SETTINGS['webauthn_login_mode'] ?? 0) !== 0 || $passkeys > 0;
    $newTokens = uiV2ExtensionIsAllowed($SETTINGS, $authType);
    $pairing = (int) ($SETTINGS['device_pairing_schema'] ?? 0) >= 3 && ($isOn('device_pairing_enabled') || $devices > 0);

    return [
        'password' => $password,
        'passkeys' => $hasPasskeys,
        'newTokens' => $newTokens,
        'sections' => array_keys(array_filter([
            'overview' => true,
            'security' => $password || $hasPasskeys,
            'extension' => $newTokens || ($isOn('api') && $tokens > 0),
            'devices' => $pairing,
            'settings' => true,
            'timeline' => true,
            'advanced' => true,
        ])),
    ];
}

/**
 * Filters of the search page that depend on a feature. Same conditions as search.queries.php, which
 * ignores the others whatever the page sends.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{classification: bool, health: bool, rotation: bool, favourites: bool}
 */
function uiV2SearchFeatures(array $SETTINGS): array
{
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;

    return [
        'classification' => $isOn('data_classification_enabled'),
        'health' => $isOn('security_dashboard_enabled'),
        'rotation' => $isOn('leaver_risk_enabled') || $isOn('rotation_tracking_enabled'),
        'favourites' => $isOn('enable_favourites'),
    ];
}

/**
 * Address of the WebSocket daemon as the browser reaches it: through the reverse proxy when the
 * daemon only listens on the server itself. Same rule as the classic pages (public/index.php).
 *
 * @param array<string, mixed> $SETTINGS
 */
function uiV2SocketAddress(array $SETTINGS): string
{
    $host = (string) ($SETTINGS['websocket_host'] ?? '127.0.0.1');

    return in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
        ? '/ws'
        : 'ws://' . $host . ':' . ($SETTINGS['websocket_port'] ?? '8080');
}

/**
 * Sends the Content-Security-Policy of a page of the new interface, in the mode the administrator
 * chose (setting web_csp_mode). To call before the page writes anything.
 *
 * The pages of the installation, of the upgrade and of the recovery have no setting to read and
 * nobody to read a report: they give null, and the policy is enforced there.
 *
 * @param array<string, mixed>|null $SETTINGS Null on the pages that run without the settings
 */
function uiV2SendCsp(?array $SETTINGS): void
{
    require_once __DIR__ . '/csp_logic.php';
    if (headers_sent() === true) {
        return;
    }
    if ($SETTINGS === null) {
        $header = tpCspHeader('enforce', tpCspPolicy([], null));
    } else {
        // The pages are served by index.php, at the root of the site or of its folder
        $root = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/.');
        $header = tpCspHeader(
            tpCspMode($SETTINGS),
            tpCspPolicy(tpCspSocketSources($SETTINGS, (string) ($_SERVER['HTTP_HOST'] ?? '')), $root . '/csp-report.php')
        );
    }
    if ($header !== null) {
        header($header[0] . ': ' . $header[1]);
    }
}

/**
 * URL of a file of public/, versioned by its modification time: an upgrade never leaves a
 * browser with the previous build.
 *
 * @param string $relativePath    Path below public/
 * @param string $publicDirectory Absolute path of public
 *
 * @return string
 */
function uiV2AssetUrl(string $relativePath, string $publicDirectory): string
{
    return './' . $relativePath . '?v=' . (int) @filemtime($publicDirectory . '/' . $relativePath);
}

/**
 * Folders of a user for the lists of the new interface, in the order of the tree.
 *
 * An ancestor the user cannot read is not named: its folders move up.
 *
 * @param array<int, array<string, mixed>> $rows          Rows of nested_tree ordered by nleft: id, parent_id, title (decoded), personal_folder
 * @param string                           $personalTitle Name of the personal folder of the user, titled with the user id in the table
 *
 * @return array<int, array{id: int, title: string, path: string, depth: int, personal: bool}>
 */
function uiV2FolderList(array $rows, string $personalTitle): array
{
    $folders = [];
    foreach ($rows as $row) {
        $parent = $folders[(int) $row['parent_id']] ?? null;
        $title = (string) $row['title'];
        $personal = (int) $row['personal_folder'] === 1;
        $folders[(int) $row['id']] = [
            'id' => (int) $row['id'],
            'title' => $personal === true && $parent === null && ctype_digit($title) === true ? $personalTitle : $title,
            'path' => $parent === null ? '' : ltrim($parent['path'] . ' › ' . $parent['title'], ' ›'),
            'depth' => $parent === null ? 0 : $parent['depth'] + 1,
            'personal' => $personal,
        ];
    }

    return array_values($folders);
}
