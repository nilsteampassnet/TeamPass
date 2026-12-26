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
 * Control centre of the administrators, first page of the new interface for them (setting ui_v2_admin).
 * Included by index.php, which has already checked the setting, the account and the database. This file
 * only passes the account, the pages and the texts to the application built from frontend/ into
 * public/dist/admin.js: what it shows comes from pilot.queries.php.
 *
 * @file      admin_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;

require_once TEAMPASS_APP . '/sources/ui_v2_frame.php';
require_once TEAMPASS_APP . '/sources/pilot.functions.php';

/**
 * @var TeampassClasses\Language\Language $lang
 * @var Symfony\Component\HttpFoundation\Session\Session $session
 * @var array<string, mixed> $SETTINGS
 * @var string $favicon
 */

// Same checks as app/pages/admin.php
$adminV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($adminV2Access->checkSession() === false || $adminV2Access->userAccessPage('admin') === false
    || (int) $session->get('user-admin') !== 1) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$adminV2Texts = [];
foreach ([
    'error_not_allowed_to', 'loading', 'server_answer_error', 'vault_session_extended', 'vault_try_again',
    'pilot_admins', 'pilot_all_done', 'pilot_all_done_help', 'pilot_apply', 'pilot_bench_title',
    'pilot_crowd_many', 'pilot_day', 'pilot_decisions', 'pilot_deduced', 'pilot_details_title', 'pilot_dial',
    'pilot_dial_help', 'pilot_dial_none', 'pilot_dial_reached', 'pilot_dial_wait_many', 'pilot_dial_wait_one',
    'pilot_done', 'pilot_door_api', 'pilot_door_away', 'pilot_door_factor', 'pilot_door_links',
    'pilot_door_print', 'pilot_doors_closed_many', 'pilot_doors_closed_one', 'pilot_doors_open',
    'pilot_fader_api', 'pilot_fader_away', 'pilot_fader_factor', 'pilot_fader_links', 'pilot_fader_print',
    'pilot_fader_shown', 'pilot_fail', 'pilot_fail_help', 'pilot_final', 'pilot_go_to', 'pilot_go_to_help',
    'pilot_goal', 'pilot_goals_reached', 'pilot_hello', 'pilot_journal', 'pilot_journal_empty',
    'pilot_journal_empty_help', 'pilot_journal_help', 'pilot_kept_daily', 'pilot_kept_log', 'pilot_kept_now',
    'pilot_kind_decide', 'pilot_kind_eased_many', 'pilot_kind_eased_one', 'pilot_kind_loosen',
    'pilot_kind_lost_many', 'pilot_kind_lost_one', 'pilot_kind_off_many', 'pilot_kind_off_one',
    'pilot_kind_server', 'pilot_kind_step_many', 'pilot_kind_step_one', 'pilot_last_hours', 'pilot_later',
    'pilot_later_help', 'pilot_legend_refused', 'pilot_legend_signed', 'pilot_load_advised', 'pilot_load_now',
    'pilot_load_strict', 'pilot_map', 'pilot_map_best', 'pilot_map_broken_many', 'pilot_map_broken_one',
    'pilot_map_failing', 'pilot_map_free_many', 'pilot_map_free_one', 'pilot_menu', 'pilot_menu_count_many',
    'pilot_menu_count_one', 'pilot_menu_first_many', 'pilot_menu_first_one', 'pilot_menu_good',
    'pilot_menu_none', 'pilot_menu_worst', 'pilot_names_help', 'pilot_names_hide', 'pilot_names_show', 'pilot_no_role',
    'pilot_nothing_here', 'pilot_open_page', 'pilot_out_of', 'pilot_pages', 'pilot_pages_help',
    'pilot_past_days', 'pilot_past_today', 'pilot_past_unknown', 'pilot_past_yesterday', 'pilot_recall_many',
    'pilot_recall_one', 'pilot_refused_many', 'pilot_refused_one', 'pilot_release', 'pilot_replay',
    'pilot_replay_day', 'pilot_replay_pause', 'pilot_rules', 'pilot_rules_done_many', 'pilot_rules_done_one',
    'pilot_secrets', 'pilot_see_all', 'pilot_see_less', 'pilot_signed_many', 'pilot_signed_one',
    'pilot_someone', 'pilot_start_here', 'pilot_start_is', 'pilot_state_act', 'pilot_state_good',
    'pilot_state_watch', 'pilot_step_advised', 'pilot_step_now', 'pilot_story_help', 'pilot_story_none',
    'pilot_title', 'pilot_told_api', 'pilot_told_api_off', 'pilot_told_away', 'pilot_told_factor',
    'pilot_told_factor_eased', 'pilot_told_links', 'pilot_told_links_eased', 'pilot_told_print',
    'pilot_told_print_off', 'pilot_told_shown', 'pilot_told_shown_eased', 'pilot_topic_people',
    'pilot_topic_people_about', 'pilot_topic_proof', 'pilot_topic_proof_about', 'pilot_topic_rules',
    'pilot_topic_rules_about', 'pilot_topic_security', 'pilot_topic_security_about', 'pilot_topic_server',
    'pilot_topic_server_about', 'pilot_topic_today', 'pilot_try_first', 'pilot_undo', 'pilot_undone',
    'pilot_undone_done', 'pilot_verdict_many', 'pilot_verdict_none', 'pilot_verdict_one',
    'pilot_verdict_start', 'pilot_wait_many', 'pilot_wait_none', 'pilot_wait_one', 'pilot_watch_left_many',
    'pilot_watch_left_one', 'pilot_watch_over', 'pilot_watch_see', 'pilot_watch_start', 'pilot_watch_started',
    'pilot_watch_started_help', 'pilot_watch_stop', 'pilot_way_better', 'pilot_way_flat', 'pilot_way_worse',
    'pilot_words_help',
] as $adminV2Key) {
    $adminV2Texts[$adminV2Key] = $lang->get($adminV2Key);
}

$adminV2Data = [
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
        'firstName' => html_entity_decode((string) $session->get('user-name'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    ],
    'version' => TP_VERSION . '.' . TP_VERSION_MINOR,
    'pages' => pilotPages($lang),
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $adminV2Texts,
];
$adminV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$adminV2Public = TEAMPASS_ROOT . '/public';
$adminV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$adminV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$adminV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $adminV2Escape($adminV2Language); ?>"<?php echo $adminV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $adminV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $adminV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/admin.css', $adminV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=admin&amp;ui=classic"><?php echo $adminV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
            $adminV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($adminV2Scripts as $adminV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($adminV2Script, $adminV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/admin.js', $adminV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
