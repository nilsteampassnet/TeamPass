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
 * Profile page of the new interface (setting ui_v2_profile). Included by index.php, which has
 * already checked the setting and the account. This file only passes the account, the settings and
 * the texts to the application built from frontend/ into public/dist/profile.js: what the user
 * changes goes through the same handlers as on the classic page.
 *
 * @file      profile_v2.php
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

// Same checks as app/pages/profile.php
$profileV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($profileV2Access->checkSession() === false || $profileV2Access->userAccessPage('profile') === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

require_once TEAMPASS_APP . '/sources/device_pairing.functions.php';
// The page holds the API key of the user
header('Cache-Control: no-store');
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

$profileV2Texts = [];
foreach ([
    'a11y_toggle_theme', 'api_session_revoke', 'api_session_revoke_confirm', 'avatar_deleted',
    'avatar_upload_hint', 'cancel', 'clipboard_error', 'close', 'complex_level1', 'complex_level2',
    'complex_level3', 'complex_level4', 'complex_level5', 'confirm', 'copy', 'created_items', 'current_password',
    'delete', 'delete_current_avatar', 'delete_current_avatar_confirm', 'device_pairing_approve',
    'device_pairing_associate', 'device_pairing_compare_tip', 'device_pairing_experimental',
    'device_pairing_expires', 'device_pairing_intro', 'device_pairing_inventory', 'device_pairing_loading',
    'device_pairing_modal_intro', 'device_pairing_network', 'device_pairing_new', 'device_pairing_no_devices',
    'device_pairing_no_results', 'device_pairing_password', 'device_pairing_qr_label', 'device_pairing_refresh',
    'device_pairing_reject', 'device_pairing_revoke', 'device_pairing_revoke_confirm', 'device_pairing_revoke_tip',
    'device_pairing_revoke_title', 'device_pairing_search', 'device_pairing_session_ended',
    'device_pairing_state_approved', 'device_pairing_state_awaiting_approval',
    'device_pairing_state_awaiting_scan', 'device_pairing_state_cancelled', 'device_pairing_state_completed',
    'device_pairing_state_delivered', 'device_pairing_state_expired', 'device_pairing_state_rejected',
    'device_pairing_title', 'device_pairing_unnamed', 'device_pairing_valid_until', 'disconnect', 'done', 'email',
    'error_not_allowed_to', 'expiration_date', 'extension_autoconfig_button',
    'extension_autoconfig_confirm_pending', 'extension_autoconfig_download', 'extension_autoconfig_failed',
    'extension_autoconfig_file_warning', 'extension_autoconfig_not_detected', 'extension_autoconfig_prompt',
    'extension_autoconfig_success', 'extension_token_copy_once', 'extension_token_created',
    'extension_token_generate', 'extension_token_last_used', 'extension_token_never_used', 'extension_token_none',
    'extension_token_revoke', 'extension_token_revoke_confirm', 'extension_tokens', 'index_change_pw',
    'index_new_pw', 'index_pw_error_identical', 'items_opened', 'items_page_split_view_mode', 'language',
    'lastname', 'me_api_key_replace', 'me_classic_only', 'me_home', 'me_identity_managed', 'me_last_sign_in',
    'me_none', 'me_password_again', 'me_password_changed', 'me_password_changed_today', 'me_password_rule',
    'me_picture_choose', 'me_roles', 'me_search', 'modification_performed', 'my_profile', 'name', 'password',
    'password_cannot_be_empty', 'password_policy_not_met', 'passwords_seen', 'personal_sharekeys_selfrepair_none',
    'personal_sharekeys_selfrepair_report', 'profile_activity_tip', 'profile_advanced_notice',
    'profile_api_connections_none', 'profile_api_connections_tip', 'profile_api_connections_title',
    'profile_api_key_generate', 'profile_api_key_tip', 'profile_api_key_title', 'profile_extension_access_title',
    'profile_extension_setup_tip', 'profile_extension_setup_title', 'profile_extension_status_absent',
    'profile_extension_status_ready', 'profile_extension_status_todo', 'profile_glance_title',
    'profile_my_account', 'profile_my_activity', 'profile_personal_items_check_button',
    'profile_personal_items_check_tip', 'profile_personal_items_check_title', 'profile_picture',
    'profile_preferences_display', 'profile_preferences_identity', 'profile_section_activity',
    'profile_section_advanced', 'profile_section_extension', 'profile_section_extension_tip',
    'profile_section_overview', 'profile_section_preferences', 'profile_section_security',
    'profile_technical_details', 'save', 'server_answer_error', 'show_subfolders_in_main_view',
    'timezone_selection', 'tree_load_strategy', 'vault_account', 'vault_classic_page', 'vault_hide', 'vault_login',
    'vault_other_actions', 'vault_saved', 'vault_session_ends', 'vault_session_extend', 'vault_session_extended',
    'vault_session_left', 'vault_show', 'vault_strength', 'webauthn_created', 'webauthn_last_used',
    'webauthn_login_add', 'webauthn_login_added', 'webauthn_login_already_registered',
    'webauthn_login_browser_unsupported', 'webauthn_login_cancelled', 'webauthn_login_delete',
    'webauthn_login_delete_confirm', 'webauthn_login_finish_later', 'webauthn_login_label_placeholder',
    'webauthn_login_none', 'webauthn_login_notice_not_asked', 'webauthn_login_notice_single_device',
    'webauthn_login_other_rp', 'webauthn_login_other_rp_tip', 'webauthn_login_passkeys',
    'webauthn_login_passwordless_badge', 'webauthn_login_passwordless_disable',
    'webauthn_login_passwordless_disable_confirm', 'webauthn_login_passwordless_enable',
    'webauthn_login_passwordless_enabled', 'webauthn_login_rename', 'webauthn_login_security_error',
    'webauthn_login_server_wrap_tip', 'webauthn_login_stepup_prompt', 'webauthn_login_stepup_title',
    'webauthn_login_synced_badge', 'webauthn_login_verification_failed', 'webauthn_never_used',
] as $profileV2Key) {
    $profileV2Texts[$profileV2Key] = $lang->get($profileV2Key);
}

$profileV2UserId = (int) $session->get('user-id');
$profileV2AuthType = (string) $session->get('user-auth_type');
$profileV2Decode = static fn (mixed $value): string => html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
$profileV2DateFormat = (string) ($SETTINGS['date_format'] ?? 'd/m/Y');
$profileV2TimeFormat = (string) ($SETTINGS['time_format'] ?? 'H:i:s');

// Same conditions as the classic page, which counts what remains once a feature is off
$profileV2PairingIsReady = (int) ($SETTINGS['device_pairing_schema'] ?? 0) >= 3;
$profileV2Sections = uiV2ProfileSections(
    $SETTINGS,
    $profileV2AuthType,
    (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('user_webauthn_credentials') . ' WHERE user_id = %i',
        $profileV2UserId
    ),
    (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('api_tokens') . ' WHERE user_id = %i'
            . (apiDeviceSchemaReady($SETTINGS) ? " AND purpose <> 'external_device'" : ''),
        $profileV2UserId
    ),
    $profileV2PairingIsReady === false ? 0 : (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('api_tokens') . ' WHERE user_id = %i AND purpose = %s AND pairing_id IS NULL AND revoked_at IS NULL',
        $profileV2UserId,
        'external_device'
    )
);

// Only offered when the server would accept: same conditions as sources/device_pairing.queries.php
$profileV2Devices = null;
if (in_array('devices', $profileV2Sections['sections'], true) === true) {
    $profileV2Account = devicePairingAccount($profileV2UserId);
    $profileV2Devices = ['allowed' => false, 'server' => '', 'reason' => ''];
    if (apiDeviceAccountAllowed($SETTINGS, $profileV2Account) === false) {
        $profileV2Devices['reason'] = $lang->get('device_pairing_error_unavailable');
    } elseif ((int) ($profileV2Account['is_ready_for_usage'] ?? 0) !== 1
        || in_array((string) $session->get('user-private_key'), ['', 'none'], true) === true
    ) {
        $profileV2Devices['reason'] = $lang->get('device_pairing_error_keys_unavailable');
    } else {
        try {
            $profileV2Devices['server'] = devicePairingServerUrl($SETTINGS);
            $profileV2Devices['allowed'] = apiDeviceIsHttps($_SERVER, $SETTINGS);
        } catch (DevicePairingException $e) {
            // The address of the instance is not usable
        }
        $profileV2Devices['reason'] = $lang->get('device_pairing_error_https_required');
    }
}

// Read now rather than from the session: an administrator may change it while the user is signed in
$profileV2ApiAccess = (int) DB::queryFirstField(
    'SELECT enabled FROM ' . prefixTable('api') . ' WHERE user_id = %i',
    $profileV2UserId
) === 1;
$profileV2PasskeysMode = (int) ($SETTINGS['webauthn_login_mode'] ?? 0);

$profileV2User = DB::queryFirstRow(
    'SELECT avatar, last_pw_change FROM ' . prefixTable('users') . ' WHERE id = %i',
    $profileV2UserId
);
$profileV2PasswordSummary = '';
if ($profileV2Sections['password'] === true && (int) ($profileV2User['last_pw_change'] ?? 0) > 0) {
    $profileV2PasswordSummary = sprintf(
        $lang->get('profile_password_changed_on'),
        date($profileV2DateFormat, (int) $profileV2User['last_pw_change'])
    );
    // 'infinite' when passwords never expire
    $profileV2Days = $session->get('user-num_days_before_exp');
    if (is_numeric($profileV2Days) === true && (int) $profileV2Days > 0) {
        $profileV2PasswordSummary .= ' ' . sprintf($lang->get('profile_password_expires_in'), (string) (int) $profileV2Days);
    }
}

$profileV2Roles = array_map('intval', (array) $session->get('user-roles_array'));
$profileV2RoleNames = $profileV2Roles === [] ? [] : DB::queryFirstColumn(
    'SELECT title FROM ' . prefixTable('roles_title') . ' WHERE id IN %li ORDER BY title',
    $profileV2Roles
);
$profileV2Privilege = match (true) {
    (int) $session->get('user-admin') === 1 => 'god',
    (int) $session->get('user-manager') === 1 => 'gestionnaire',
    (int) $session->get('user-read_only') === 1 => 'read_only_account',
    (int) $session->get('user-can_manage_all_users') === 1 => 'human_resources',
    default => 'user',
};

$profileV2Counters = [];
foreach (DB::query(
    'SELECT action, COUNT(id_item) AS total FROM ' . prefixTable('log_items') . '
    WHERE id_user = %i AND action IN %ls
    GROUP BY action',
    $profileV2UserId,
    ['at_creation', 'at_modification', 'at_shown', 'at_password_shown']
) as $profileV2Row) {
    $profileV2Counters[$profileV2Row['action']] = (int) $profileV2Row['total'];
}

// `qui` also stores IP addresses: compared as an integer, '10.0.0.5' would match user 10
$profileV2Timeline = [];
foreach (DB::query(
    'SELECT label AS action, date, NULL AS item
    FROM ' . prefixTable('log_system') . '
    WHERE qui = %s
    UNION
    SELECT l.action, l.date, i.label
    FROM ' . prefixTable('log_items') . ' AS l
    INNER JOIN ' . prefixTable('items') . ' AS i ON (l.id_item = i.id)
    WHERE l.id_user = %i AND l.action = %s
    ORDER BY date DESC
    LIMIT 40',
    (string) $profileV2UserId,
    $profileV2UserId,
    'at_access'
) as $profileV2Row) {
    $profileV2Timeline[] = [
        'date' => date($profileV2DateFormat . ' ' . $profileV2TimeFormat, (int) $profileV2Row['date']),
        'text' => $profileV2Decode($lang->get((string) preg_replace('/^at_/', '', (string) $profileV2Row['action']))),
        'item' => $profileV2Decode($profileV2Row['item']),
    ];
}

$profileV2Timezone = (string) $session->get('user-timezone');
$profileV2Timezones = timezone_list();
if (isset($profileV2Timezones[$profileV2Timezone]) === false) {
    $profileV2Timezone = (string) ($SETTINGS['timezone'] ?? 'UTC');
}
$profileV2Asked = (string) ($get['tab'] ?? '');
$profileV2Picture = getUserAvatarUrl([$profileV2User['avatar'] ?? '']);
$profileV2Public = TEAMPASS_ROOT . '/public';
$profileV2Data = [
    'sessionKey' => (string) $session->get('key'),
    'encrypted' => (int) ($SETTINGS['encryptClientServer'] ?? 1) === 1,
    'serverTime' => time(),
    'sessionEnd' => (int) $session->get('user-session_duration'),
    'toolName' => TP_TOOL_NAME,
    'section' => in_array($profileV2Asked, $profileV2Sections['sections'], true) === true ? $profileV2Asked : 'overview',
    'sections' => $profileV2Sections['sections'],
    'passkeys' => $profileV2Sections['passkeys'] === false ? null : [
        'mode' => $profileV2PasskeysMode,
        'tip' => $profileV2Decode($lang->get(match (true) {
            $profileV2PasskeysMode === 0 => 'webauthn_login_tip_disabled',
            $profileV2PasskeysMode === 1 => 'webauthn_login_tip_second_factor',
            $profileV2AuthType === 'local' => 'webauthn_login_tip_passwordless',
            default => 'webauthn_login_tip_directory',
        })),
    ],
    'extension' => in_array('extension', $profileV2Sections['sections'], true) === false ? null : [
        // Otherwise the tokens given before can only be revoked
        'allowed' => $profileV2Sections['newTokens'],
        'apiAccess' => $profileV2ApiAccess,
        'tip' => $profileV2Decode($lang->get(match (true) {
            $profileV2Sections['newTokens'] === false => 'extension_tokens_tip_revoke_only',
            (int) ($SETTINGS['extension_token_all_auth_types'] ?? 0) === 1 => 'extension_tokens_tip_all_auth_types',
            default => 'extension_tokens_tip',
        })),
    ],
    'devices' => $profileV2Devices === null ? null : array_map(
        static fn (bool|string $value): bool|string => is_string($value) === true ? $profileV2Decode($value) : $value,
        $profileV2Devices
    ),
    'api' => (int) ($SETTINGS['api'] ?? 0) !== 1 ? null : [
        'key' => (string) ($session->get('user-api_key') ?? ''),
        // Why the API would refuse this key, the most blocking reason first
        'warning' => $profileV2Decode(match (true) {
            $profileV2ApiAccess === false => $lang->get('user_profile_api_access_disabled'),
            $session->get('user-special') === 'recrypt-private-key' => $lang->get('user_profile_api_key_needs_recrypt'),
            default => '',
        }),
        // The API only knows the directory password seen at the last web sign-in
        'tip' => $profileV2AuthType === 'ldap' ? $profileV2Decode($lang->get('user_profile_api_key_ldap_tip')) : '',
    ],
    'personalItems' => (int) $session->get('user-personal_folder_enabled') === 1
        && (int) ($SETTINGS['enable_pf_feature'] ?? 0) === 1,
    'treeStrategy' => (string) ($session->get('user-tree_load_strategy') ?? ''),
    'user' => [
        'id' => $profileV2UserId,
        'login' => $profileV2Decode($session->get('user-login')),
        'role' => $profileV2Decode($lang->get($profileV2Privilege)),
        'roles' => array_map($profileV2Decode, $profileV2RoleNames),
        'lastSignIn' => date($profileV2DateFormat . ' ' . $profileV2TimeFormat, (int) $session->get('user-last_connection')),
    ],
    // Same conditions as user_profile_update, which ignores what the administrator does not allow
    'rights' => [
        'password' => $profileV2Sections['password'],
        'identity' => (string) ($SETTINGS['disable_user_edit_profile'] ?? '0') === '0',
        'language' => (string) ($SETTINGS['disable_user_edit_language'] ?? '0') === '0',
        'timezone' => (string) ($SETTINGS['disable_user_edit_timezone'] ?? '0') === '0',
    ],
    'values' => [
        'name' => $profileV2Decode($session->get('user-name')),
        'lastname' => $profileV2Decode($session->get('user-lastname')),
        'email' => $profileV2Decode($session->get('user-email')),
        'timezone' => $profileV2Timezone,
        'language' => strtolower((string) ($session->get('user-language') ?? 'english')),
        'splitView' => (int) $session->get('user-split_view_mode') === 1,
        'subfolders' => (int) $session->get('user-show_subfolders') === 1,
    ],
    // `own` follows the stored value: a stale one can still be cleared
    'picture' => ['url' => $profileV2Picture, 'own' => empty($profileV2User['avatar']) === false],
    'passwordSummary' => $profileV2Decode($profileV2PasswordSummary),
    'activity' => [
        'created' => $profileV2Counters['at_creation'] ?? 0,
        'modified' => $profileV2Counters['at_modification'] ?? 0,
        'opened' => $profileV2Counters['at_shown'] ?? 0,
        'seen' => $profileV2Counters['at_password_shown'] ?? 0,
    ],
    'timeline' => $profileV2Timeline,
    'languages' => array_map(
        static fn (array $row): array => ['value' => strtolower((string) $row['name']), 'label' => $profileV2Decode($row['label'])],
        DB::query('SELECT label, name FROM ' . prefixTable('languages') . ' ORDER BY label ASC')
    ),
    'timezones' => array_map(
        static fn (string $zone, string $label): array => ['value' => $zone, 'label' => $label],
        array_keys($profileV2Timezones),
        array_values($profileV2Timezones)
    ),
    'newItemsPage' => (int) ($SETTINGS['ui_v2_items'] ?? 0) === 1 && (int) $session->get('user-admin') !== 1,
    'strengthScript' => uiV2AssetUrl('plugins/zxcvbn/zxcvbn.js', $profileV2Public),
    'texts' => $profileV2Texts,
];
$profileV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$profileV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$profileV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$profileV2Scripts = array_merge(
    [
        'plugins/store.js/dist/store.everything.min.js',
        'assets/lib/cryptojs/crypto-js.js',
        'assets/lib/cryptojs/encryption.js',
        'assets/js/secure-clipboard-cleaner.js',
    ],
    $profileV2PasskeysMode !== 0 ? ['assets/js/webauthn-login.js'] : [],
    ($profileV2Devices['allowed'] ?? false) === true ? ['plugins/qrcodejs/qrcode.min.js'] : []
);
?>
<!DOCTYPE html>
<html lang="<?php echo $profileV2Escape($profileV2Language); ?>"<?php echo $profileV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $profileV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $profileV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/profile.css', $profileV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=profile&amp;ui=classic"><?php echo $profileV2Escape((string) $lang->get('vault_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never keep users from their profile
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $profileV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($profileV2Scripts as $profileV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($profileV2Script, $profileV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/profile.js', $profileV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
