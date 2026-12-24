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
 * Security posture page of the new interface (setting ui_v2_dashboard). Included by index.php, which
 * has already checked the setting and the account. This file only passes the account, the settings and
 * the texts to the application built from frontend/ into public/dist/dashboard.js: the score, the list
 * and the scan go through the same handler as on the classic page.
 *
 * @file      dashboard_v2.php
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

// Same checks as app/pages/dashboard.php
$dashboardV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($dashboardV2Access->checkSession() === false || $dashboardV2Access->userAccessPage('dashboard') === false
    || (int) ($SETTINGS['security_dashboard_enabled'] ?? 0) !== 1
    // Administrators have no access to the items: there is nothing to assess
    || (int) $session->get('user-admin') === 1) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$dashboardV2Texts = [];
foreach ([
    'error_not_allowed_to', 'loading',
    'security_dashboard', 'security_dashboard_all_groupings', 'security_dashboard_breached',
    'security_dashboard_clear_filter', 'security_dashboard_filter', 'security_dashboard_flagged_items',
    'security_dashboard_issues', 'security_dashboard_last_change', 'security_dashboard_last_change_unknown',
    'security_dashboard_last_scan', 'security_dashboard_load_more', 'security_dashboard_location',
    'security_dashboard_never', 'security_dashboard_no_expiry', 'security_dashboard_no_issues',
    'security_dashboard_no_match', 'security_dashboard_orphaned', 'security_dashboard_overdue',
    'security_dashboard_overshared', 'security_dashboard_reused', 'security_dashboard_scan_button',
    'security_dashboard_scan_done', 'security_dashboard_scan_done_skipped',
    'security_dashboard_scan_failed', 'security_dashboard_scan_hibp', 'security_dashboard_scanning',
    'security_dashboard_search_placeholder', 'security_dashboard_showing', 'security_dashboard_sort',
    'security_dashboard_sort_folder', 'security_dashboard_sort_label', 'security_dashboard_sort_oldest',
    'security_dashboard_sort_severity', 'security_dashboard_total_items', 'security_dashboard_unassessed',
    'security_dashboard_weak', 'security_nudges_fix_worst', 'security_score_all_good',
    'security_score_badge_title', 'security_score_band_excellent', 'security_score_band_fair',
    'security_score_band_good', 'security_score_band_poor', 'security_score_calc_intro',
    'security_score_calc_not_counted', 'security_score_calc_scan_note', 'security_score_delta_since',
    'security_score_how_calculated', 'security_score_scan_hint', 'security_score_top3',
    'server_answer_error', 'vault_edit', 'vault_personal_folder',
    'vault_search_folder',
    'vault_session_extended',
    'vault_try_again',
] as $dashboardV2Key) {
    $dashboardV2Texts[$dashboardV2Key] = $lang->get($dashboardV2Key);
}

$dashboardV2Data = [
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
        // Nothing leaves the server unless the administrator enabled the breach detection
        'hibp' => (int) ($SETTINGS['hibp_enabled'] ?? 0) === 1,
    ],
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $dashboardV2Texts,
];
$dashboardV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$dashboardV2Public = TEAMPASS_ROOT . '/public';
$dashboardV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$dashboardV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$dashboardV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $dashboardV2Escape($dashboardV2Language); ?>"<?php echo $dashboardV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $dashboardV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $dashboardV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/dashboard.css', $dashboardV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=dashboard&amp;ui=classic"><?php echo $dashboardV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
            $dashboardV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($dashboardV2Scripts as $dashboardV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($dashboardV2Script, $dashboardV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/dashboard.js', $dashboardV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
