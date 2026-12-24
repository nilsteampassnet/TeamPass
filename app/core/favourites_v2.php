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
 * Favourites page of the new interface (setting ui_v2_favourites). Included by index.php, which has
 * already checked the setting and the account. This file only passes the account, the settings and the
 * texts to the application built from frontend/ into public/dist/favourites.js: the list and the
 * actions go through the same handlers as on the classic page.
 *
 * @file      favourites_v2.php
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

// Same checks as app/pages/favourites.php
$favouritesV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($favouritesV2Access->checkSession() === false || $favouritesV2Access->userAccessPage('favourites') === false
    || (int) ($SETTINGS['enable_favourites'] ?? 0) !== 1) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$favouritesV2Texts = [];
foreach ([
    'a11y_toggle_theme', 'clipboard_clear_now', 'clipboard_cleared', 'clipboard_error', 'clipboard_unsafe',
    'clipboard_will_be_cleared', 'currently_no_favorites', 'details', 'disconnect', 'error_not_allowed_to',
    'favorites', 'favorites_added_on', 'favorites_browse_items', 'favorites_cleanup',
    'favorites_cleanup_done', 'favorites_clear_search', 'favorites_copy_login', 'favorites_copy_password',
    'favorites_empty_help', 'favorites_expired', 'favorites_group_by_folder', 'favorites_last_used',
    'favorites_no_match', 'favorites_open_url', 'favorites_removed', 'favorites_restored',
    'favorites_search_placeholder', 'favorites_sort_folder', 'favorites_sort_label',
    'favorites_sort_recent', 'favorites_sort_used', 'favorites_unavailable', 'favorites_unavailable_item',
    'favorites_undo', 'favorites_view_grid', 'favorites_view_list', 'favorites_view_mode', 'find_sort',
    'index_password', 'item_menu_del_from_fav', 'loading', 'me_home', 'my_profile', 'never',
    'password_is_empty', 'server_answer_error', 'tags', 'unable_to_clear_clipboard', 'vault_account',
    'vault_classic_page', 'vault_copied', 'vault_copy', 'vault_count', 'vault_hide', 'vault_login',
    'vault_personal_folder', 'vault_session_ends', 'vault_session_extend', 'vault_session_extended',
    'vault_session_left', 'vault_show', 'vault_try_again', 'vault_web_address',
] as $favouritesV2Key) {
    $favouritesV2Texts[$favouritesV2Key] = $lang->get($favouritesV2Key);
}

$favouritesV2Data = [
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
        'showDelay' => max((int) ($SETTINGS['password_overview_delay'] ?? 0), 0) ?: 4,
        'clipboardDelay' => max((int) ($SETTINGS['clipboard_life_duration'] ?? 0), 0),
    ],
    'texts' => $favouritesV2Texts,
];
$favouritesV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$favouritesV2Public = TEAMPASS_ROOT . '/public';
$favouritesV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$favouritesV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$favouritesV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $favouritesV2Escape($favouritesV2Language); ?>"<?php echo $favouritesV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $favouritesV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $favouritesV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <?php foreach (['fontawesome', 'solid', 'regular', 'brands'] as $favouritesV2Icons) { ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('plugins/fontawesome-free/css/' . $favouritesV2Icons . '.min.css', $favouritesV2Public); ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/favourites.css', $favouritesV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=favourites&amp;ui=classic"><?php echo $favouritesV2Escape((string) $lang->get('vault_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never keep users from their favourites
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $favouritesV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($favouritesV2Scripts as $favouritesV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($favouritesV2Script, $favouritesV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/favourites.js', $favouritesV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
