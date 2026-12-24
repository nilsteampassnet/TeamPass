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
 * Export page of the new interface (setting ui_v2_export). Included by index.php, which has
 * already checked the setting and the account. This file only passes the account, the settings and
 * the texts to the application built from frontend/ into public/dist/export.js: the
 * files are made by the same handler as on the classic page, which checks each folder and item again.
 *
 * @file      export_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;

require_once TEAMPASS_APP . '/sources/ui_v2_frame.php';

/**
 * @var TeampassClasses\Language\Language $lang
 * @var Symfony\Component\HttpFoundation\Session\Session $session
 * @var array<string, mixed> $SETTINGS
 * @var string $favicon
 */

require_once TEAMPASS_APP . '/sources/export_access_logic.php';
require_once TEAMPASS_APP . '/sources/search.functions.php';

// Same checks as app/pages/export.php
$exportV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($exportV2Access->checkSession() === false || $exportV2Access->userAccessPage('export') === false
    || exportAllowedForUser($SETTINGS, (string) $session->get('user-roles'), (int) $session->get('user-admin') === 1) === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$exportV2Texts = [];
foreach ([
    'complex_level1', 'complex_level2', 'complex_level3', 'complex_level4',
    'complex_level5', 'complexity_level_not_reached', 'csv', 'error_no_selected_folder',
    'error_not_allowed_to', 'export', 'export_format_keepass_xml', 'export_format_type', 'export_items',
    'export_nothing', 'export_password_hint', 'export_plain_text_warning', 'export_selected_folders',
    'export_saved', 'exporting_items', 'file_protection_password', 'filename', 'html',
    'offline', 'password_cannot_be_empty', 'pdf', 'select_all', 'select_folders_to_export',
    'server_answer_error', 'unselect_all', 'vault_folder_not_found',
    'vault_hide', 'vault_no_folder', 'vault_search_folder',
    'vault_session_extended', 'vault_show', 'vault_strength',
] as $exportV2Key) {
    $exportV2Texts[$exportV2Key] = $lang->get($exportV2Key);
}

// Same folders as the handler accepts
$exportV2FolderIds = array_values(array_diff(
    array_map('intval', (array) $session->get('user-accessible_folders')),
    array_map('intval', (array) $session->get('user-forbiden_personal_folders'))
));
$exportV2Folders = uiV2FolderList(
    array_map(
        static fn (array $folder): array => ['title' => searchDecodeFolderTitle((string) $folder['title'])] + $folder,
        $exportV2FolderIds === [] ? [] : DB::query(
            'SELECT id, parent_id, title, personal_folder FROM ' . prefixTable('nested_tree') . ' WHERE id IN %li ORDER BY nleft',
            $exportV2FolderIds
        )
    ),
    (string) $lang->get('vault_personal_folder')
);

$exportV2Public = TEAMPASS_ROOT . '/public';
$exportV2Data = [
    'sessionKey' => (string) $session->get('key'),
    'encrypted' => (int) ($SETTINGS['encryptClientServer'] ?? 1) === 1,
    'serverTime' => time(),
    'sessionEnd' => (int) $session->get('user-session_duration'),
    'toolName' => TP_TOOL_NAME,
    'user' => [
        'id' => (int) $session->get('user-id'),
        'name' => html_entity_decode(
            trim($session->get('user-name') . ' ' . $session->get('user-lastname')),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        ),
    ],
    'settings' => [
        'html' => (int) ($SETTINGS['settings_offline_mode'] ?? 0) === 1,
        'htmlLevel' => (int) ($SETTINGS['offline_key_level'] ?? 0),
    ],
    'folders' => $exportV2Folders,
    'fileName' => 'Teampass_export_' . time(),
    'strengthScript' => uiV2AssetUrl('plugins/zxcvbn/zxcvbn.js', $exportV2Public),
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $exportV2Texts,
];
$exportV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$exportV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$exportV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$exportV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $exportV2Escape($exportV2Language); ?>"<?php echo $exportV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $exportV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $exportV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/export.css', $exportV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=export&amp;ui=classic"><?php echo $exportV2Escape((string) $lang->get('vault_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never keep users from the page
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $exportV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($exportV2Scripts as $exportV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($exportV2Script, $exportV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/export.js', $exportV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
