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
 * Knowledge base page of the new interface. Included by index.php, which has already
 * checked the setting and the account. This file only passes the account, the settings and the texts to
 * the application built from frontend/ into public/dist/kb.js: the articles and the actions go through
 * the same handler as on the classic page.
 *
 * @file      kb_v2.php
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

// Same checks as app/pages/kb.php
$kbV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($kbV2Access->checkSession() === false || $kbV2Access->userAccessPage('kb') === false
    || (int) ($SETTINGS['enable_kb'] ?? 0) !== 1 || (int) $session->get('user-admin') === 1) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$kbV2Texts = [];
foreach ([
    'all_fields_are_required', 'attached_files', 'cancel', 'category', 'delete',
    'description', 'edit', 'edition_lock_lost', 'error_not_allowed_to',
    'exceeds_maximum_length_of', 'favorites_clear_search', 'favorites_sort_label', 'find_sort',
    'item_attachments_drop_hint', 'item_attachments_remove_pending', 'item_form_unsaved_changes',
    'item_view_show_more', 'kb_add_comment', 'kb_add_entry', 'kb_all_categories', 'kb_allow_comments',
    'kb_allow_comments_help', 'kb_anyone_can_modify_help', 'kb_associated_items', 'kb_attachment_deleted',
    'kb_categories_view', 'kb_category_article_count', 'kb_category_article_count_one',
    'kb_category_placeholder', 'kb_comment_added', 'kb_comment_delete_confirm', 'kb_comment_deleted',
    'kb_comment_placeholder', 'kb_comment_required', 'kb_comment_too_long', 'kb_comments',
    'kb_comments_closed', 'kb_created_by', 'kb_created_on', 'kb_currently_being_updated',
    'kb_delete_attachment_confirm', 'kb_delete_confirm', 'kb_deleted', 'kb_edit_entry',
    'kb_edition_released', 'kb_empty_description', 'kb_file_sent_on_save', 'kb_files_failed', 'kb_image',
    'kb_image_failed', 'kb_link', 'kb_link_address', 'kb_link_wrong', 'kb_markdown_lossy_image_size',
    'kb_markdown_lossy_merged_cells', 'kb_markdown_lossy_table_header', 'kb_markdown_lossy_underline',
    'kb_markdown_paste_applied', 'kb_markdown_paste_keep_raw', 'kb_markdown_view_lossy',
    'kb_markdown_view_tooltip', 'kb_modified_on',
    'kb_no_comments', 'kb_no_entries', 'kb_no_match', 'kb_now_available', 'kb_page_subtitle',
    'kb_page_title', 'kb_rule', 'kb_saved', 'kb_search_items_placeholder', 'kb_search_placeholder',
    'kb_sort_recent', 'kb_strikethrough', 'kb_style_paragraph', 'kb_style_quote',
    'kb_style_small_title', 'kb_style_subtitle', 'kb_style_title', 'kb_table', 'kb_table_column_add',
    'kb_table_column_delete', 'kb_table_row_add', 'kb_table_row_delete', 'kb_text_style',
    'kb_uncategorized', 'kb_underline', 'kb_viewed_by', 'label', 'loading', 'new',
    'remaining_lock_time', 'save', 'seconds', 'server_answer_error', 'vault_back',
    'vault_editor_align', 'vault_editor_align_center', 'vault_editor_align_justify', 'vault_editor_align_left',
    'vault_editor_align_right', 'vault_editor_code', 'vault_editor_code_block', 'vault_editor_lists',
    'vault_editor_redo', 'vault_editor_undo', 'kb_markdown_lossy_alignment',
    'vault_editor_bold', 'vault_editor_clear', 'vault_editor_italic',
    'vault_editor_list', 'vault_editor_numbers', 'vault_file_empty', 'vault_file_type', 'vault_leave',
    'vault_leave_help', 'vault_leave_question', 'vault_leave_stay', 'vault_no_choice',
    'vault_session_extended', 'vault_try_again',
    'ws_being_edited_by', 'ws_realtime_connection_lost',
] as $kbV2Key) {
    $kbV2Texts[$kbV2Key] = $lang->get($kbV2Key);
}

$kbV2Files = uiV2AttachmentRules($SETTINGS);
// Same daemon and same kind of credential as the classic pages
$kbV2Live = null;
if ((int) ($SETTINGS['websocket_enabled'] ?? 0) === 1) {
    $kbV2Token = generateWebSocketToken((int) $session->get('user-id'), 3600);
    $kbV2Live = $kbV2Token === null ? null : ['url' => uiV2SocketAddress($SETTINGS), 'token' => $kbV2Token];
}
$kbV2Data = [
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
        'canCreate' => (int) $session->get('user-read_only') !== 1,
        // Written with or without their dot in the settings: kb.queries.php takes both
        'fileTypes' => $kbV2Files['fileTypes'] === null
            ? null
            : array_map(static fn (string $type): string => ltrim($type, '.'), $kbV2Files['fileTypes']),
        'emptyFiles' => (int) ($SETTINGS['upload_zero_byte_file'] ?? 0) === 1,
        // An image is written into the article, which has a limit: it is always reduced
        'images' => $kbV2Files['imageLimits'] ?? ['width' => 1200, 'height' => 900, 'quality' => 82],
    ],
    'live' => $kbV2Live,
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $kbV2Texts,
];
$kbV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$kbV2Public = TEAMPASS_ROOT . '/public';
$kbV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$kbV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$kbV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
    'plugins/DOMPurify/purify.min.js',
    // The Markdown of the articles, as on the classic page
    'plugins/markdown-it/markdown-it.umd.min.js',
    'plugins/turndown/turndown.js',
    'plugins/turndown/turndown-plugin-gfm.js',
    'assets/js/kb-markdown.js',
];
if ($kbV2Live !== null) {
    $kbV2Scripts[] = 'assets/js/teampass-websocket.js';
}
?>
<!DOCTYPE html>
<html lang="<?php echo $kbV2Escape($kbV2Language); ?>"<?php echo $kbV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $kbV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $kbV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/kb.css', $kbV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=kb&amp;ui=classic"><?php echo $kbV2Escape((string) $lang->get('vault_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never keep users from their articles
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $kbV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($kbV2Scripts as $kbV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($kbV2Script, $kbV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/kb.js', $kbV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
