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
 * Renewal page of the new interface (setting ui_v2_renewal). Included by index.php, which has
 * already checked the setting and the account. This file only passes the account, the settings and
 * the texts to the application built from frontend/ into public/dist/renewal.js: the list
 * comes from the same handler as on the classic page.
 *
 * @file      renewal_v2.php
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

// Same checks as app/pages/utilities.renewal.php
$renewalV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($renewalV2Access->checkSession() === false || $renewalV2Access->userAccessPage('utilities.renewal') === false
    // Administrators have no access to the items
    || (int) $session->get('user-admin') === 1) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$renewalV2Texts = [];
foreach ([
    'error_not_allowed_to', 'loading',
    'renewal', 'renewal_all_deadlines', 'renewal_badge_expired', 'renewal_badge_soon', 'renewal_none',
    'renewal_page_info', 'renewal_search', 'renewal_sort_furthest', 'renewal_sort_nearest',
    'security_dashboard_load_more', 'security_dashboard_no_match', 'security_dashboard_showing',
    'security_dashboard_sort', 'security_dashboard_sort_folder', 'security_dashboard_sort_label',
    'select_date_showing_items_expiration', 'server_answer_error',
    'vault_personal_folder', 'vault_session_extended',
    'vault_try_again',
] as $renewalV2Key) {
    $renewalV2Texts[$renewalV2Key] = $lang->get($renewalV2Key);
}

$renewalV2Data = [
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
        'soonDays' => RENEWAL_DUE_SOON_DAYS,
    ],
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $renewalV2Texts,
];
$renewalV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$renewalV2Public = TEAMPASS_ROOT . '/public';
$renewalV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$renewalV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$renewalV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $renewalV2Escape($renewalV2Language); ?>"<?php echo $renewalV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $renewalV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $renewalV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/renewal.css', $renewalV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=utilities.renewal&amp;ui=classic"><?php echo $renewalV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
            $renewalV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($renewalV2Scripts as $renewalV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($renewalV2Script, $renewalV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/renewal.js', $renewalV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
