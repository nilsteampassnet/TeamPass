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
 * Import page of the new interface. Included by index.php, which has
 * already checked the setting and the account. This file only passes the account, the settings and
 * the texts to the application built from frontend/ into public/dist/import.js: the
 * files are read by the same handler as on the classic page, which checks each folder again.
 *
 * @file      import_v2.php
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

require_once TEAMPASS_APP . '/sources/search.functions.php';

// Same checks as app/pages/import.php
$importV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($importV2Access->checkSession() === false || $importV2Access->userAccessPage('import') === false
    || ((int) ($SETTINGS['allow_import'] ?? 0) !== 1 && (int) $session->get('user-admin') !== 1)) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$importV2Texts = [];
foreach ([
    'access_right_for_roles_for_folders', 'cancel', 'csv',
    'during_import', 'error_not_allowed_to', 'folders', 'get_tips_about_importation', 'import',
    'import_another_file', 'import_choose_file', 'import_continue',
    'import_csv_anyone_can_modify_in_role_txt', 'import_csv_anyone_can_modify_txt',
    'import_csv_keys_generation_strategy', 'import_csv_keys_generation_strategy_tip',
    'import_error_folder_creation', 'import_file_accepted', 'import_flat_in_target_folder',
    'import_followup_empty', 'import_followup_failed', 'import_followup_title', 'import_format_1password',
    'import_format_bitwarden', 'import_format_keepassxc', 'import_format_lastpass', 'import_hint_1password',
    'import_hint_bitwarden', 'import_hint_csv', 'import_hint_keepass', 'import_hint_keepassxc',
    'import_hint_lastpass', 'import_leave_open', 'import_new_items', 'import_no_items_to_process',
    'import_open_folder', 'import_select_source', 'import_status_analyzing', 'import_status_completed',
    'import_status_creating_folders', 'import_status_failed', 'import_status_importing_items',
    'import_status_ready', 'import_stopped', 'items', 'keepass', 'loading',
    'no_access', 'number_of_items_failed', 'number_of_items_imported', 'options',
    'password_minimal_complexity_target_for_folders', 'please_select_a_folder',
    'please_wait_folders_in_construction', 'please_wait_items_in_construction', 'progress', 'read',
    'reading_file', 'refresh', 'server_answer_error',
    'vault_search_folder', 'vault_session_extended',
    'where_shall_items_be_created', 'with_tasks_handler', 'write',
] as $importV2Key) {
    $importV2Texts[$importV2Key] = $lang->get($importV2Key);
}

// Same folders as importUserCanWriteInFolder() accepts
$importV2FolderIds = array_values(array_diff(
    array_map('intval', (array) $session->get('user-accessible_folders')),
    array_map('intval', (array) $session->get('user-read_only_folders'))
));
if ((int) $session->get('user-read_only') === 1) {
    $importV2FolderIds = array_values(array_intersect(
        $importV2FolderIds,
        array_map('intval', (array) $session->get('user-personal_folders'))
    ));
}
$importV2Folders = uiV2FolderList(
    array_map(
        static fn (array $folder): array => ['title' => searchDecodeFolderTitle((string) $folder['title'])] + $folder,
        $importV2FolderIds === [] ? [] : DB::query(
            'SELECT id, parent_id, title, personal_folder FROM ' . prefixTable('nested_tree') . ' WHERE id IN %li ORDER BY nleft',
            $importV2FolderIds
        )
    ),
    (string) $lang->get('vault_personal_folder')
);

$importV2Data = [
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
    'folders' => $importV2Folders,
    'complexities' => array_map(
        static fn (array $level): array => ['value' => (string) $level[0], 'label' => (string) $level[1]],
        array_values(TP_PW_COMPLEXITY)
    ),
    'helpUrl' => READTHEDOC_URL,
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $importV2Texts,
];
$importV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$importV2Public = TEAMPASS_ROOT . '/public';
$importV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$importV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$importV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $importV2Escape($importV2Language); ?>"<?php echo $importV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $importV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $importV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/import.css', $importV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=import&amp;ui=classic"><?php echo $importV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
            $importV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($importV2Scripts as $importV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($importV2Script, $importV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/import.js', $importV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
