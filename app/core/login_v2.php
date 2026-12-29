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
 * Login page of the new interface. Included by login.php, which has already
 * handled the OAuth2 callback and resolved the custom images. This file only passes the settings
 * and the texts to the application built from frontend/ into public/dist/login.js.
 *
 * @file      login_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * @var TeampassClasses\Language\Language $lang
 * @var Symfony\Component\HttpFoundation\Session\Session $session
 * @var array<string, mixed> $SETTINGS
 * @var array<string, mixed> $get
 * @var string $loginLogoUrl
 * @var string $loginBackgroundUrl
 */

// What login.php printed before this page: the reason of a failed OAuth2 callback, if any
$loginV2Notice = ob_get_level() > 0 ? trim((string) ob_get_clean()) : '';

$loginV2Texts = [];
foreach ([
    'ad_user_created_automatically', 'caution', 'done', 'duo_redirect_uri', 'error_bad_credentials',
    'forgot_local_password', 'ga_enter_credentials', 'i_need_to_generate_new_ga_code', 'in_progress',
    'index_get_identified', 'index_login', 'index_maintenance_mode_admin', 'index_password',
    'index_session_duration', 'loading_main_page', 'log_in', 'login_change_account',
    'login_classic_page', 'login_code_app_help', 'login_code_email_help', 'login_code_new',
    'login_code_temporary', 'login_code_title', 'login_code_use_app', 'login_code_use_temporary',
    'login_duo_help', 'login_duo_start', 'login_duration_change', 'login_duration_summary',
    'login_hide_password', 'login_method_code', 'login_or', 'login_other_method',
    'login_page_refresh_countdown', 'login_page_refresh_needed',
    'login_page_refresh_needed_explanation', 'login_page_refresh_now',
    'login_page_refreshed_retype_password', 'login_passkey_title', 'login_qr_help', 'login_qr_title',
    'login_validate', 'login_yubikey_help', 'login_yubikey_title', 'minutes',
    'oauth2_user_created_automatically', 'please_wait', 'press_your_yubico_key',
    'register_new_yubiko_key', 'server_answer_error', 'show_password', 'success', 'upgrade_requested',
    'upgrade_requested_more', 'webauthn_login_2fa_button', 'webauthn_login_2fa_label',
    'webauthn_login_2fa_prompt', 'webauthn_login_2fa_retry', 'webauthn_login_2fa_retry_passwordless',
    'webauthn_login_2fa_touch', 'webauthn_login_browser_unsupported', 'webauthn_login_cancelled',
    'webauthn_login_passwordless_button', 'webauthn_login_security_error',
    'webauthn_login_verification_failed', 'your_attention_please', 'yubico_user_id', 'yubico_user_key',
    'ui_classic_design',
] as $loginV2Key) {
    $loginV2Texts[$loginV2Key] = $lang->get($loginV2Key);
}

$loginV2WebauthnMode = (int) ($SETTINGS['webauthn_login_mode'] ?? 0);
$loginV2Data = [
    'sessionKey' => (string) $session->get('key'),
    'encrypted' => (int) ($SETTINGS['encryptClientServer'] ?? 1) === 1,
    'login' => (string) ($session->get('user-login') ?? ''),
    'sessionDuration' => (string) ($SETTINGS['default_session_expiration_time'] ?? ''),
    'title' => (string) ($SETTINGS['custom_login_text'] ?? ''),
    'toolName' => TP_TOOL_NAME,
    'logoUrl' => $loginLogoUrl,
    'backgroundUrl' => $loginBackgroundUrl,
    'notice' => $loginV2Notice,
    'upgradeRequired' => upgradeRequired(),
    'forgotPassword' => (int) ($SETTINGS['enable_local_password_recovery'] ?? 0) === 1,
    'passwordless' => $loginV2WebauthnMode === 2,
    'oauth2' => [
        'enabled' => (int) ($SETTINGS['oauth2_enabled'] ?? 0) === 1,
        'label' => (string) ($SETTINGS['oauth2_client_appname'] ?? ''),
        // The logout link asks for the form: no automatic sign-in right after a logout
        'auto' => (int) ($SETTINGS['oauth2_auto_login'] ?? 0) === 1
            && str_contains((string) ($session->get('user-initial_url') ?? ''), 'loginForm') === false,
        'user' => empty($userOauth2InfoJson) === true ? null : json_decode((string) $userOauth2InfoJson, true),
    ],
    'duo' => [
        'code' => (string) ($get['duo_code'] ?? ''),
        'state' => (string) ($get['duo_state'] ?? ''),
    ],
    'texts' => $loginV2Texts,
];

$loginV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$loginV2Public = TEAMPASS_ROOT . '/public';
$loginV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$loginV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$loginV2Scripts = [
    'plugins/store.js/dist/store.everything.min.js',
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
];
if ($loginV2WebauthnMode !== 0) {
    $loginV2Scripts[] = 'assets/js/webauthn-login.js';
}
if ((int) ($SETTINGS['google_authentication'] ?? 0) === 1) {
    $loginV2Scripts[] = 'plugins/qrcodejs/qrcode.min.js';
}
?>
<!DOCTYPE html>
<html lang="<?php echo $loginV2Escape($loginV2Language); ?>"<?php echo $loginV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $loginV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $loginV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/login.css', $loginV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?ui=classic"><?php echo $loginV2Escape((string) $lang->get('login_classic_page')); ?></a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never lock users out
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $loginV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($loginV2Scripts as $loginV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($loginV2Script, $loginV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/login.js', $loginV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
