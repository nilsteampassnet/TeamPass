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
 * Search page of the new interface (setting ui_v2_search). Included by index.php, which has already
 * checked the setting and the account. This file only passes the account, the settings and the texts
 * to the application built from frontend/ into public/dist/search.js: the searches, the items and
 * the actions go through the same handlers as on the classic page.
 *
 * @file      search_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;

/**
 * @var TeampassClasses\Language\Language $lang
 * @var Symfony\Component\HttpFoundation\Session\Session $session
 * @var array<string, mixed> $SETTINGS
 * @var string $favicon
 */

// Same checks as app/pages/search.php
$searchV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($searchV2Access->checkSession() === false || $searchV2Access->userAccessPage('search') === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$searchV2Texts = [];
foreach ([
    'a11y_toggle_theme', 'cancel', 'classification_level_confidential', 'classification_level_internal',
    'classification_level_public', 'classification_level_restricted', 'classification_level_unclassified',
    'clipboard_clear_now', 'clipboard_cleared', 'clipboard_error', 'clipboard_unsafe',
    'clipboard_will_be_cleared', 'close', 'delete', 'description', 'disconnect', 'error_not_allowed_to',
    'favorite', 'favorites_open_item', 'find', 'find_created_from', 'find_created_until', 'find_from', 'find_no_result_help', 'find_reverse', 'find_sort',
    'find_until', 'find_updated_from', 'find_updated_until', 'folders', 'group', 'index_password', 'items', 'label', 'loading', 'me_home', 'my_profile',
    'new', 'not_allowed_to_see_pw', 'not_allowed_to_see_pw_is_expired', 'password_is_empty',
    'renewal_notice_unavailable', 'search_attachment_extension', 'search_attachment_has',
    'search_attachment_name', 'search_clear_all', 'search_created_between', 'search_custom_field_any',
    'search_custom_field_value', 'search_facet_attachments', 'search_facet_classification',
    'search_facet_content', 'search_facet_dates', 'search_facet_health', 'search_favourites', 'search_filters',
    'search_folder_any', 'search_folder_filter', 'search_folder_results_more', 'search_no_criteria',
    'search_recent', 'search_results', 'search_rotation_auto', 'search_rotation_flagged', 'search_scan_required',
    'search_scope_any', 'search_scope_personal', 'search_scope_shared', 'search_search_in',
    'search_term_placeholder', 'search_updated_between', 'security_dashboard_breached',
    'security_dashboard_no_expiry', 'security_dashboard_orphaned', 'security_dashboard_overdue',
    'security_dashboard_overshared', 'security_dashboard_reused', 'security_dashboard_weak', 'select_all',
    'select_destination_folder', 'server_answer_error', 'tags', 'unable_to_clear_clipboard', 'unfavorite',
    'vault_account', 'vault_back', 'vault_classic_page', 'vault_clear_search', 'vault_copied', 'vault_copy',
    'vault_count', 'vault_delete_help', 'vault_deleted', 'vault_hide', 'vault_load_more', 'vault_login',
    'vault_many_delete', 'vault_many_move', 'vault_many_overdue', 'vault_many_select', 'vault_many_selected',
    'vault_move', 'vault_moved', 'vault_no_result', 'vault_personal_alone', 'vault_personal_folder',
    'vault_personal_shared', 'vault_search_folder', 'vault_session_ends', 'vault_session_extend',
    'vault_session_extended', 'vault_session_left', 'vault_show', 'vault_try_again', 'vault_web_address',
] as $searchV2Key) {
    $searchV2Texts[$searchV2Key] = $lang->get($searchV2Key);
}

$searchV2Data = [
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
        'readOnly' => (int) $session->get('user-read_only') === 1,
    ],
    'settings' => [
        'showDelay' => max((int) ($SETTINGS['password_overview_delay'] ?? 0), 0) ?: 4,
        'clipboardDelay' => max((int) ($SETTINGS['clipboard_life_duration'] ?? 0), 0),
        'several' => (int) ($SETTINGS['enable_massive_move_delete'] ?? 0) === 1,
    ],
    'features' => uiV2SearchFeatures($SETTINGS),
    'texts' => $searchV2Texts,
];
$searchV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$searchV2Public = TEAMPASS_ROOT . '/public';
$searchV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$searchV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$searchV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'plugins/DOMPurify/purify.min.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $searchV2Escape($searchV2Language); ?>"<?php echo $searchV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $searchV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $searchV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <?php foreach (['fontawesome', 'solid', 'regular', 'brands'] as $searchV2Icons) { ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('plugins/fontawesome-free/css/' . $searchV2Icons . '.min.css', $searchV2Public); ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/search.css', $searchV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=search&amp;ui=classic"><?php echo $searchV2Escape((string) $lang->get('vault_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never keep users from the search
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $searchV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($searchV2Scripts as $searchV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($searchV2Script, $searchV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/search.js', $searchV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
