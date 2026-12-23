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
 * Passwords page of the new interface (setting ui_v2_items), read-only for now. Included by
 * index.php, which has already checked the setting and the account. This file only passes the
 * settings and the texts to the application built from frontend/ into public/dist/items.js: the
 * folders and the items come from the same handlers as on the classic page.
 *
 * @file      items_v2.php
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
 * @var int $session_user_manager
 * @var int $session_user_human_resources
 * @var string $favicon
 */

// Same checks as app/pages/items.php
$itemsV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($itemsV2Access->checkSession() === false || $itemsV2Access->userAccessPage('items') === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$itemsV2Texts = [];
foreach ([
    'a11y_toggle_theme', 'attachments', 'clipboard_clear_now', 'clipboard_cleared', 'clipboard_error',
    'clipboard_unsafe', 'clipboard_will_be_cleared', 'decryption_failed_for_some_fields', 'description',
    'disconnect', 'download', 'email', 'error_not_allowed_to', 'favorite', 'fields', 'folders',
    'history', 'index_password', 'item_view_next_item', 'item_view_previous_item',
    'item_view_viewed_times', 'loading', 'my_profile', 'new', 'open_website', 'otp_code',
    'password_is_empty', 'read_only', 'request_access', 'search_results', 'server_answer_error',
    'unable_to_clear_clipboard', 'unfavorite', 'vault_about', 'vault_account', 'vault_articles',
    'vault_back', 'vault_by_api', 'vault_choose_item', 'vault_choose_subfolder', 'vault_classic_page',
    'vault_clear_search', 'vault_copied', 'vault_copy', 'vault_count', 'vault_created_by',
    'vault_denied_help', 'vault_denied_title', 'vault_edit', 'vault_folder_empty', 'vault_hide', 'vault_load_more',
    'vault_login', 'vault_managed', 'vault_needs_classic', 'vault_no_folder', 'vault_no_login', 'vault_no_result',
    'vault_no_result_help', 'vault_not_ready', 'vault_old_password_date', 'vault_old_passwords',
    'vault_only_here', 'vault_open_folders', 'vault_other_actions', 'vault_other_pages', 'vault_passkey_created',
    'vault_password_breached', 'vault_password_reused', 'vault_password_unassessed',
    'vault_password_weak', 'vault_personal_folder', 'vault_renew_on', 'vault_renew_overdue',
    'vault_request_sent', 'vault_reserved', 'vault_restricted_to', 'vault_search', 'vault_session_ends',
    'vault_session_extend', 'vault_session_extended', 'vault_session_left', 'vault_show', 'vault_try_again',
    'vault_web_address', 'webauthn_last_used', 'webauthn_passkeys', 'webauthn_password_replaced',
] as $itemsV2Key) {
    $itemsV2Texts[$itemsV2Key] = $lang->get($itemsV2Key);
}

$itemsV2Menu = uiV2ItemsMenu(
    $SETTINGS,
    explode(';', (string) $session->get('user-roles')),
    $session_user_manager === 1 || $session_user_human_resources === 1,
    $session_user_manager === 1,
    (int) $session->get('user-can_manage_lapr') === 1
);
$itemsV2Data = [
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
        // 'auto' fills a screen on the classic page: a fixed number here
        'pageSize' => max((int) ($SETTINGS['nb_items_by_query'] ?? 0), 0) ?: 50,
        'limitedSearch' => (int) ($SETTINGS['limited_search_default'] ?? 0) === 1,
        'showDelay' => max((int) ($SETTINGS['password_overview_delay'] ?? 0), 0) ?: 4,
        'clipboardDelay' => max((int) ($SETTINGS['clipboard_life_duration'] ?? 0), 0),
        'copyButtons' => (int) ($SETTINGS['copy_to_clipboard_small_icons'] ?? 0) === 1,
        'favorites' => (int) ($SETTINGS['enable_favourites'] ?? 0) === 1,
        'breachCheck' => (int) ($SETTINGS['hibp_enabled'] ?? 0) === 1,
    ],
    'fields' => (object) uiV2ItemFields($session->get('system-item_fields')),
    'menu' => array_map(
        static fn (array $group): array => array_map(
            static fn (string $page, string $key): array => ['page' => $page, 'label' => $lang->get($key)],
            array_keys($group),
            $group
        ),
        $itemsV2Menu
    ),
    'texts' => $itemsV2Texts,
];
$itemsV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$itemsV2Public = TEAMPASS_ROOT . '/public';
$itemsV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$itemsV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$itemsV2Scripts = [
    'plugins/store.js/dist/store.everything.min.js',
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'plugins/DOMPurify/purify.min.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $itemsV2Escape($itemsV2Language); ?>"<?php echo $itemsV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $itemsV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $itemsV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <?php foreach (['fontawesome', 'solid', 'regular', 'brands'] as $itemsV2Icons) { ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('plugins/fontawesome-free/css/' . $itemsV2Icons . '.min.css', $itemsV2Public); ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/items.css', $itemsV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=items&amp;ui=classic"><?php echo $itemsV2Escape((string) $lang->get('vault_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never keep users from their passwords
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $itemsV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($itemsV2Scripts as $itemsV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($itemsV2Script, $itemsV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/items.js', $itemsV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
