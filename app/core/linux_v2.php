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
 * Linux servers of the new interface: the servers, their accounts and the policies of their passwords.
 * Included by index.php, which has already checked the setting and the account. This file only passes the
 * account and the texts to the application built from frontend/ into public/dist/linux.js: everything else
 * comes from the handlers of the classic pages (lapr_endpoints, lapr_accounts, lapr_policies).
 *
 * @file      linux_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;

require_once TEAMPASS_APP . '/sources/ui_v2_frame.php';
require_once TEAMPASS_APP . '/sources/lapr.functions.php';

/**
 * @var TeampassClasses\Language\Language $lang
 * @var Symfony\Component\HttpFoundation\Session\Session $session
 * @var array<string, mixed> $SETTINGS
 * @var array<string, mixed> $get
 * @var string $favicon
 */

// Same checks as app/pages/lapr_endpoints.php
$linuxV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($linuxV2Access->checkSession() === false || $linuxV2Access->userAccessPage('lapr_endpoints') === false
    // The administrators settle LAPR in the control centre, and have no access to the items
    || laprCheckPermission($session, $SETTINGS) === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$linuxV2Texts = [];
foreach ([
    'delete', 'error_not_allowed_to', 'find', 'frame_nothing', 'lapr_remediation_check_commands',
    'lapr_remediation_from_endpoint', 'lapr_remediation_from_teampass', 'lapr_remediation_grant_privilege',
    'lapr_remediation_install_packages', 'lapr_remediation_prerequisites', 'lapr_remediation_root_no_sudo',
    'linux_account_resumed', 'linux_accounts_many', 'linux_accounts_one', 'linux_add', 'linux_add_account',
    'linux_add_go', 'linux_added', 'linux_blind', 'linux_blind_help', 'linux_change', 'linux_change_go',
    'linux_change_help', 'linux_change_paused', 'linux_change_sure', 'linux_changed', 'linux_changing',
    'linux_check', 'linux_check_failed', 'linux_check_fine', 'linux_check_key', 'linux_checking',
    'linux_choose_item', 'linux_credential', 'linux_credential_help', 'linux_details', 'linux_due_many',
    'linux_due_one', 'linux_find', 'linux_finding', 'linux_first', 'linux_first_soon', 'linux_found',
    'linux_found_choose', 'linux_found_help', 'linux_found_item', 'linux_found_no_item', 'linux_found_none',
    'linux_host', 'linux_item', 'linux_key_accept', 'linux_key_accepted', 'linux_key_ask', 'linux_key_changed',
    'linux_key_help', 'linux_key_known', 'linux_key_presented', 'linux_key_see', 'linux_key_title',
    'linux_late_many', 'linux_late_one', 'linux_leave', 'linux_leave_help', 'linux_leave_sure', 'linux_left',
    'linux_lost', 'linux_lost_help', 'linux_lost_title', 'linux_missed', 'linux_name', 'linux_need_you_many',
    'linux_need_you_one', 'linux_never_changed', 'linux_next', 'linux_next_by_hand', 'linux_next_held',
    'linux_next_soon', 'linux_no_account', 'linux_no_match', 'linux_no_right', 'linux_no_right_help',
    'linux_none', 'linux_none_help', 'linux_open', 'linux_open_vault', 'linux_password_changed',
    'linux_password_kept', 'linux_past', 'linux_past_added', 'linux_past_alone', 'linux_past_by_hand',
    'linux_past_forever', 'linux_past_kept_many', 'linux_past_kept_one', 'linux_past_missed',
    'linux_past_resumed', 'linux_past_retry', 'linux_past_suspended', 'linux_past_synced', 'linux_pause',
    'linux_pause_access_change', 'linux_pause_help', 'linux_pause_incident', 'linux_pause_maintenance',
    'linux_pause_operator_request', 'linux_pause_why', 'linux_paused', 'linux_paused_help', 'linux_paused_now',
    'linux_port', 'linux_reach_help', 'linux_remove_help', 'linux_remove_sure', 'linux_removed',
    'linux_restore', 'linux_restored', 'linux_resume', 'linux_resumed', 'linux_rule', 'linux_rule_another',
    'linux_rule_at_once', 'linux_rule_copy', 'linux_rule_days', 'linux_rule_dropped', 'linux_rule_edit',
    'linux_rule_every_many', 'linux_rule_every_one', 'linux_rule_example', 'linux_rule_first',
    'linux_rule_kept', 'linux_rule_length', 'linux_rule_made', 'linux_rule_new', 'linux_rule_none',
    'linux_rule_saved', 'linux_rule_set', 'linux_rule_unused', 'linux_rules_help', 'linux_self',
    'linux_set_digits', 'linux_set_lowercase', 'linux_set_symbols', 'linux_set_uppercase', 'linux_someone',
    'linux_step_collecting', 'linux_step_connecting', 'linux_stopped', 'linux_stopped_after_many',
    'linux_stopped_after_one', 'linux_tab_policies', 'linux_tab_servers', 'linux_take', 'linux_taken',
    'linux_taken_changing', 'linux_test', 'linux_test_again', 'linux_title', 'linux_too_long', 'linux_tried',
    'linux_tried_help', 'linux_unchecked', 'linux_use_all', 'linux_use_paused', 'linux_use_see', 'linux_user',
    'linux_why_auth_failed', 'linux_why_cannot_rotate', 'linux_why_chpasswd_failed',
    'linux_why_credential_relation_conflict', 'linux_why_duplicate_endpoint_target',
    'linux_why_endpoint_paused', 'linux_why_host_unreachable', 'linux_why_hostkey_mismatch',
    'linux_why_hostname_not_allowed', 'linux_why_invalid_username', 'linux_why_item_update_failed',
    'linux_why_key_credential_managed', 'linux_why_lapr_disabled', 'linux_why_not_connected', 'linux_why_other',
    'linux_why_password_gen', 'linux_why_refused', 'linux_why_self_target_automatic_rotation_blocked',
    'linux_why_server_key', 'linux_why_shared_password_credential', 'linux_why_ssh_credential_sync_failed',
    'linux_why_timeout', 'linux_with', 'linux_with_key', 'linux_with_password', 'loading', 'pilot_close',
    'pilot_copied', 'pilot_copy', 'pilot_copy_refused', 'pilot_draft_cancel', 'pilot_save', 'pilot_see_all',
    'server_answer_error', 'vault_clear_search', 'vault_session_extended', 'vault_try_again',
] as $linuxV2Key) {
    $linuxV2Texts[$linuxV2Key] = $lang->get($linuxV2Key);
}

$linuxV2Data = [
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
    'tab' => $get['page'] === 'lapr_policies' ? 'policies' : 'servers',
    'settings' => [
        // Same default as the page of the history
        'keptDays' => max(0, (int) ($SETTINGS['lapr_audit_retention_days'] ?? 365)),
    ],
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $linuxV2Texts,
];
$linuxV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$linuxV2Public = TEAMPASS_ROOT . '/public';
$linuxV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$linuxV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$linuxV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $linuxV2Escape($linuxV2Language); ?>"<?php echo $linuxV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $linuxV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $linuxV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/linux.css', $linuxV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=lapr_endpoints&amp;ui=classic"><?php echo $linuxV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
            $linuxV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($linuxV2Scripts as $linuxV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($linuxV2Script, $linuxV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/linux.js', $linuxV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
