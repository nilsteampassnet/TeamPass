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
 * Passwords page of the new interface. Included by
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

require_once TEAMPASS_APP . '/sources/ui_v2_frame.php';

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
    'anounce_item_by_email', 'anyone_can_modify', 'attachments', 'cancel',
    'clipboard_clear_now', 'clipboard_cleared', 'clipboard_error', 'clipboard_unsafe', 'clipboard_will_be_cleared',
    'close', 'complex_asked', 'complex_level1', 'complex_level2', 'complex_level3', 'complex_level4',
    'complex_level5', 'copy', 'custom_fields_preserved_undecryptable', 'date', 'decryption_failed_for_some_fields',
    'delete', 'description', 'download', 'edition_lock_lost', 'email', 'email_address',
    'enabled_otp_for_item', 'error_item_currently_being_updated', 'error_label', 'error_not_allowed_to',
    'error_tags', 'extension_autoconfig_button', 'extension_autoconfig_confirm_pending',
    'extension_autoconfig_failed', 'extension_autoconfig_not_detected', 'extension_autoconfig_prompt',
    'extension_autoconfig_success', 'favorite', 'fields', 'folder', 'folder_created', 'folders', 'generate',
    'history', 'history_insert_entry', 'index_password', 'info_about_history_insertion',
    'item_attachments_drop_hint', 'item_attachments_max_size', 'item_attachments_remove_pending',
    'item_attachments_removed_pending_save', 'item_attachments_undo_removal',
    'item_attachments_uploaded_pending_save', 'item_form_unsaved_changes', 'item_renewal_enable',
    'item_renewal_help', 'item_renewal_period', 'item_view_next_item', 'item_view_previous_item',
    'item_view_viewed_times', 'item_viewed_by', 'label', 'lapr_badge_credential',
    'lapr_endpoint_paused_rotation_warning', 'lapr_hostkey_mismatch_blocked', 'lapr_item_credential_notice',
    'lapr_item_endpoint_paused', 'lapr_item_endpoint_unavailable', 'lapr_item_scheduler_disabled',
    'lapr_manual_resync_required', 'lapr_next_rotation', 'lapr_policy', 'lapr_rotate_confirm', 'lapr_rotate_now',
    'lapr_rotation_cancelled_endpoint_paused', 'lapr_rotation_failed', 'lapr_rotation_in_progress',
    'lapr_rotation_status_timeout', 'lapr_rotation_success', 'lapr_self_management_rotation_warning', 'link',
    'loading', 'main_template', 'new', 'new_device_unknown_browser', 'notification_center', 'notification_center_empty',
    'notification_center_mark_all', 'notification_theme_item_encryption', 'notification_theme_kb',
    'notification_theme_keys', 'notification_theme_password', 'notification_theme_permission',
    'notification_theme_security', 'notification_theme_sign_in', 'notification_theme_task', 'notification_type_folder_permission_changed',
    'notification_type_kb_article_created', 'notification_type_local_password_expired',
    'notification_type_local_password_expires_tomorrow', 'notification_type_local_password_expiring',
    'notification_type_new_device_login',
    'notification_type_security_nudge', 'notification_type_task_completed', 'notification_type_task_failed',
    'notification_type_user_keys_ready', 'number_of_days', 'number_of_times', 'open_website', 'otp_algorithm',
    'otp_code', 'otp_digits', 'otp_period', 'otp_remove_unreadable_secret', 'otp_secret_unreadable',
    'passphrase_capitalize', 'passphrase_coach_add_char_many', 'passphrase_coach_add_char_one',
    'passphrase_coach_add_word_many', 'passphrase_coach_add_word_one', 'passphrase_coach_strong',
    'passphrase_coach_summary', 'passphrase_coach_time_ages', 'passphrase_coach_time_centuries',
    'passphrase_coach_time_days', 'passphrase_coach_time_hours', 'passphrase_coach_time_instant',
    'passphrase_coach_time_minutes', 'passphrase_coach_time_months', 'passphrase_coach_time_seconds',
    'passphrase_coach_time_years', 'passphrase_separator', 'passphrase_separator_none',
    'passphrase_separator_space', 'password_cannot_be_empty', 'password_is_empty', 'payment_cards_bank',
    'payment_cards_bank_none', 'payment_cards_bank_unavailable', 'payment_cards_bank_unknown',
    'payment_cards_browser', 'payment_cards_copy_failed', 'payment_cards_copy_number',
    'payment_cards_delete_confirm', 'payment_cards_delete_title', 'payment_cards_details', 'payment_cards_empty',
    'payment_cards_existing_key_help', 'payment_cards_expired_edit', 'payment_cards_expired_saving',
    'payment_cards_expired_unsaved', 'payment_cards_expiry', 'payment_cards_expiry_format', 'payment_cards_holder',
    'payment_cards_invalid', 'payment_cards_key', 'payment_cards_key_not_saved', 'payment_cards_key_saved',
    'payment_cards_label_help', 'payment_cards_limit', 'payment_cards_lock', 'payment_cards_locked',
    'payment_cards_luhn_warning', 'payment_cards_new', 'payment_cards_new_key', 'payment_cards_new_key_help',
    'payment_cards_number', 'payment_cards_number_copied', 'payment_cards_number_copied_clearing',
    'payment_cards_passkey_failed', 'payment_cards_passkey_required', 'payment_cards_passkeys_disabled',
    'payment_cards_read_only', 'payment_cards_saved_locked', 'payment_cards_server', 'payment_cards_stale',
    'payment_cards_title', 'payment_cards_unavailable', 'payment_cards_unlock', 'payment_cards_view',
    'payment_cards_wrong_key', 'phone_number', 'quick_access_empty_frequent', 'quick_access_empty_recent',
    'quick_access_empty_starred', 'quick_access_filter', 'quick_access_frequent', 'quick_access_no_match',
    'quick_access_recent', 'quick_access_title', 'quick_access_uses', 'read_only', 'remaining_lock_time',
    'renewal_notice_due', 'renewal_notice_effective', 'renewal_notice_expired', 'renewal_notice_source_folder',
    'renewal_notice_source_item', 'renewal_notice_source_lapr', 'renewal_notice_unavailable',
    'renewal_notice_unknown', 'renewal_period_invalid', 'request_access', 'root', 'save', 'search_results',
    'seconds', 'secure_send_attachment_count_limit', 'secure_send_attachment_too_large', 'secure_send_attachments',
    'secure_send_attachments_not_allowed', 'secure_send_cannot_decrypt', 'secure_send_choose_attachment',
    'secure_send_description_truncated', 'secure_send_download_pending', 'secure_send_email_accepted',
    'secure_send_email_create', 'secure_send_email_failed', 'secure_send_email_hint', 'secure_send_email_invalid',
    'secure_send_email_network_unknown', 'secure_send_email_not_allowed', 'secure_send_email_not_configured',
    'secure_send_email_not_sent', 'secure_send_email_queued', 'secure_send_email_queued_help',
    'secure_send_email_rate_limited', 'secure_send_email_recipient', 'secure_send_email_requires_https',
    'secure_send_email_unknown', 'secure_send_empty_note_error', 'secure_send_expires_on',
    'secure_send_generate_link', 'secure_send_include_totp', 'secure_send_include_totp_hint', 'secure_send_intro',
    'secure_send_invalid_attachment', 'secure_send_invalid_payload', 'secure_send_invalid_public_url',
    'secure_send_inventory_unavailable', 'secure_send_my_sends', 'secure_send_no_active', 'secure_send_passphrase',
    'secure_send_passphrase_hint', 'secure_send_passphrase_reminder', 'secure_send_passphrase_required_error',
    'secure_send_passphrase_required_label', 'secure_send_protected', 'secure_send_remaining_views_count',
    'secure_send_remove_attachment', 'secure_send_revoke', 'secure_send_revoke_confirm',
    'secure_send_revoke_failed', 'secure_send_send', 'secure_send_send_a_secret', 'secure_send_single_attachment',
    'secure_send_suspended', 'secure_send_totp_unusable', 'secure_send_use_public_url', 'see', 'select_all',
    'select_destination_folder', 'server_answer_error', 'tags', 'unable_to_clear_clipboard', 'unfavorite',
    'vault_about', 'vault_articles', 'vault_auto_deletion', 'vault_back', 'vault_bell_unread',
    'vault_by_api', 'vault_choose_item', 'vault_choose_subfolder', 'vault_classic_page', 'vault_clear_search',
    'vault_copied', 'vault_copy', 'vault_copy_item', 'vault_copy_link', 'vault_copy_name', 'vault_count',
    'vault_created_by', 'vault_delete_help', 'vault_delete_question', 'vault_deleted', 'vault_deletion_date',
    'vault_deletion_date_missing', 'vault_deletion_never', 'vault_deletion_views', 'vault_deletion_views_count',
    'vault_denied_help', 'vault_denied_title',
    'vault_did_copied', 'vault_did_created', 'vault_did_modified', 'vault_did_moved', 'vault_did_password',
    'vault_did_restored',
    'vault_drag', 'vault_edit', 'vault_editor_bold',
    'kb_image', 'kb_link', 'kb_link_address', 'kb_link_wrong',
    'kb_strikethrough', 'kb_style_paragraph', 'kb_style_quote', 'kb_style_small_title',
    'kb_style_subtitle', 'kb_style_title', 'kb_text_style', 'kb_underline',
    'vault_editor_align', 'vault_editor_align_center', 'vault_editor_align_justify', 'vault_editor_align_left',
    'vault_editor_align_right', 'vault_editor_code', 'vault_editor_code_block', 'vault_editor_lists',
    'vault_editor_redo', 'vault_editor_undo', 'vault_editor_no_room', 'vault_description_too_long',
    'vault_editor_clear', 'vault_editor_italic', 'vault_editor_list', 'vault_editor_numbers', 'vault_favorites',
    'vault_field_format', 'vault_field_mandatory', 'vault_field_unreadable', 'vault_file_empty',
    'vault_file_failed', 'vault_file_size', 'vault_file_type', 'vault_folder_color', 'vault_folder_color_custom',
    'vault_folder_color_default', 'icon_picker_all', 'icon_picker_brands', 'icon_picker_no_result',
    'icon_picker_search', 'icon_picker_search_placeholder',
    'vault_folder_copied', 'vault_folder_copy', 'vault_folder_copy_help', 'vault_folder_copy_missing',
    'vault_folder_create', 'vault_folder_delete', 'vault_folder_delete_confirm', 'vault_folder_delete_help',
    'vault_folder_edit', 'vault_folder_empty', 'vault_folder_filter', 'vault_folder_name', 'vault_folder_new',
    'vault_folder_not_found', 'vault_folder_parent', 'vault_folder_same_place', 'vault_folder_up',
    'vault_folder_width', 'vault_list_width',
    'vault_folder_with_items', 'vault_folder_with_subfolders', 'vault_follow', 'vault_followed', 'vault_form_more',
    'vault_generator_digits', 'vault_generator_length', 'vault_generator_lower', 'vault_generator_needed',
    'vault_generator_options', 'vault_generator_phrase', 'vault_generator_symbols', 'vault_generator_upper',
    'vault_generator_words', 'vault_hide', 'vault_icon', 'vault_icon_choose', 'vault_icon_default', 'vault_image',
    'vault_item_copied', 'vault_leave', 'vault_leave_help', 'vault_leave_question', 'vault_leave_stay',
    'vault_level_needed', 'vault_load_more', 'vault_login', 'vault_managed', 'vault_managed_fields',
    'vault_many_delete', 'vault_many_move', 'vault_many_overdue', 'vault_many_select', 'vault_many_selected',
    'vault_maximum', 'vault_move', 'vault_moved', 'vault_needs_classic', 'vault_new_item', 'vault_new_link',
    'vault_no_choice', 'vault_no_folder', 'vault_no_login', 'vault_no_result', 'vault_no_result_help',
    'vault_not_ready', 'vault_old_password_date', 'vault_old_passwords', 'vault_only_here', 'vault_open_folders',
    'vault_other_actions', 'vault_otp_help', 'vault_otp_secret',
    'vault_overview', 'vault_overview_activity', 'vault_overview_breached', 'vault_overview_expired',
    'vault_overview_health', 'vault_overview_renew', 'vault_overview_reused', 'vault_overview_soon',
    'vault_overview_sound', 'vault_overview_weak',
    'vault_passkey_created',
    'vault_password_breached', 'vault_password_reused', 'vault_password_unassessed', 'vault_password_weak',
    'vault_personal_alone', 'vault_personal_folder', 'vault_personal_shared', 'vault_quick_help', 'vault_renew_on',
    'vault_renew_overdue', 'vault_request_sent', 'vault_reserved', 'vault_restricted', 'vault_restricted_help',
    'vault_restricted_to', 'vault_role', 'vault_saved', 'vault_search', 'vault_search_folder', 'vault_send_help',
    'vault_session_extended', 'vault_share',
    'vault_share_help', 'vault_share_sent', 'vault_show', 'vault_strength', 'vault_tags_add', 'vault_tags_create',
    'vault_template_help', 'vault_try_again', 'vault_unfollow', 'vault_unfollowed', 'vault_web_address',
    'vault_you_copied', 'vault_you_created', 'vault_you_modified', 'vault_you_moved', 'vault_you_password',
    'vault_you_restored',
    'webauthn_copy_not_copied', 'webauthn_delete', 'webauthn_delete_confirm', 'webauthn_last_used',
    'webauthn_passkeys', 'webauthn_password_replaced', 'ws_being_edited_by', 'ws_click_to_reload',
    'ws_fields_updated', 'ws_item_draft_conflict', 'ws_item_reloading', 'ws_item_unavailable',
    'ws_realtime_disconnected',
] as $itemsV2Key) {
    $itemsV2Texts[$itemsV2Key] = $lang->get($itemsV2Key);
}

// Categories of custom fields asked for by each folder of the user
$itemsV2FolderCategories = [];
$itemsV2Folders = array_map('intval', (array) $session->get('user-accessible_folders'));
if ((int) ($SETTINGS['item_extra_fields'] ?? 0) === 1 && $itemsV2Folders !== []) {
    foreach (DB::query(
        'SELECT id_folder, id_category FROM ' . prefixTable('categories_folders') . ' WHERE id_folder IN %li',
        $itemsV2Folders
    ) as $itemsV2Row) {
        $itemsV2FolderCategories[(int) $itemsV2Row['id_folder']][] = (int) $itemsV2Row['id_category'];
    }
}
require_once TEAMPASS_APP . '/includes/libraries/bip39/loader.php';
$itemsV2UserName = html_entity_decode(
    trim($session->get('user-name') . ' ' . $session->get('user-lastname')),
    ENT_QUOTES | ENT_HTML5,
    'UTF-8'
);
// What a Secure Send shows to its recipient, and the address it may use
require_once TEAMPASS_APP . '/sources/secure_send_email.php';
require_once TEAMPASS_APP . '/sources/secure_send_attachments.php';
$itemsV2Entity = brandingPublicEntityName((string) ($SETTINGS['public_entity_name'] ?? ''));
try {
    $itemsV2PublicAddress = secureSendBaseUrl($SETTINGS, true);
} catch (InvalidArgumentException $e) {
    $itemsV2PublicAddress = '';
}
// Same condition as the classic page
$itemsV2Cards = null;
if ((int) ($SETTINGS['enable_payment_cards'] ?? 0) === 1) {
    require_once TEAMPASS_APP . '/sources/payment_cards.functions.php';
    $itemsV2Cards = paymentCardsContext((int) $session->get('user-id'), (string) $session->get('key'));
}
// Same daemon and same kind of credential as the classic pages
$itemsV2Live = null;
if ((int) ($SETTINGS['websocket_enabled'] ?? 0) === 1) {
    $itemsV2Token = generateWebSocketToken((int) $session->get('user-id'), 3600);
    $itemsV2Live = $itemsV2Token === null ? null : ['url' => uiV2SocketAddress($SETTINGS), 'token' => $itemsV2Token];
}
$itemsV2Data = [
    'sessionKey' => (string) $session->get('key'),
    'encrypted' => (int) ($SETTINGS['encryptClientServer'] ?? 1) === 1,
    'serverTime' => time(),
    'sessionEnd' => (int) $session->get('user-session_duration'),
    'toolName' => TP_TOOL_NAME,
    'address' => (string) ($SETTINGS['cpassman_url'] ?? ''),
    'user' => [
        'id' => (int) $session->get('user-id'),
        'name' => $itemsV2UserName,
        'readOnly' => (int) $session->get('user-read_only') === 1,
        ...uiV2FolderRights(
            (int) $session->get('user-manager'),
            (int) $session->get('user-can_manage_all_users'),
            (int) $session->get('user-can_create_root_folder'),
            (int) ($SETTINGS['enable_user_can_create_folders'] ?? 0),
            (int) $session->get('user-read_only')
        ),
    ],
    'settings' => [
        // 'auto' fills a screen on the classic page: a fixed number here
        'pageSize' => max((int) ($SETTINGS['nb_items_by_query'] ?? 0), 0) ?: 50,
        'limitedSearch' => (int) ($SETTINGS['limited_search_default'] ?? 0) === 1,
        'showDelay' => max((int) ($SETTINGS['password_overview_delay'] ?? 0), 0) ?: 4,
        'clipboardDelay' => max((int) ($SETTINGS['clipboard_life_duration'] ?? 0), 0),
        'manualHistory' => (int) ($SETTINGS['insert_manual_entry_item_history'] ?? 0) === 1,
        'templates' => (int) ($SETTINGS['item_creation_templates'] ?? 0) === 1,
        'dragDrop' => (int) ($SETTINGS['disable_drag_drop'] ?? 0) !== 1,
        'copyButtons' => (int) ($SETTINGS['copy_to_clipboard_small_icons'] ?? 0) === 1,
        'notifications' => (int) ($SETTINGS['notification_center_enabled'] ?? 0) === 1,
        'quickAccess' => (int) ($SETTINGS['show_last_items'] ?? 1) === 1,
        'favorites' => (int) ($SETTINGS['enable_favourites'] ?? 0) === 1,
        'breachCheck' => (int) ($SETTINGS['hibp_enabled'] ?? 0) === 1,
        'breachDays' => max((int) ($SETTINGS['hibp_check_interval_days'] ?? 0), 0) ?: 7,
        'dateFormat' => (string) ($SETTINGS['date_format'] ?? 'd/m/Y'),
        'automaticDeletion' => (int) ($SETTINGS['enable_delete_after_consultation'] ?? 0) === 1,
        'everyoneEdits' => (int) ($SETTINGS['anyone_can_modify'] ?? 0) === 1,
        'everyoneEditsByDefault' => (int) ($SETTINGS['anyone_can_modify_bydefault'] ?? 0) === 1,
        // Same condition as new_item and update_item
        'emptyPassword' => null === $session->get('user-create_item_without_password')
            || (int) $session->get('user-create_item_without_password') === 1,
        'passwordLength' => (int) ($SETTINGS['pwd_maximum_length'] ?? 0),
        'passwordDefault' => max(4, (int) ($SETTINGS['pwd_default_length'] ?? 14)),
        'fileSize' => itemAttachmentUploadLimit($SETTINGS),
        'otpMaxPeriod' => ITEM_TOTP_MAX_PERIOD,
        ...uiV2AttachmentRules($SETTINGS),
        ...uiV2SecureSendSettings($SETTINGS),
        'sendPublicAddress' => $itemsV2PublicAddress,
        'sendIdentity' => str_replace(
            ['#NAME#', '#ENTITY#'],
            [$itemsV2UserName, $itemsV2Entity],
            $lang->get(uiV2SecureSendIdentity(
                (int) ($SETTINGS['secure_send_show_sender_name'] ?? 0) === 1,
                $itemsV2UserName,
                $itemsV2Entity
            ))
        ),
    ],
    'fields' => (object) uiV2ItemFields($session->get('system-item_fields')),
    'folderCategories' => (object) $itemsV2FolderCategories,
    // For the passphrases, in the language of the user
    'words' => loadBip39Wordlist((string) ($session->get('user-language') ?? 'english')),
    'strengthScript' => uiV2AssetUrl('plugins/zxcvbn/zxcvbn.js', TEAMPASS_ROOT . '/public'),
    'live' => $itemsV2Live,
    // The browser extension is offered its set-up on the first page, as on the classic ones
    'extension' => uiV2ExtensionIsAllowed($SETTINGS, (string) $session->get('user-auth_type')) === true
        && (int) DB::queryFirstField(
            'SELECT enabled FROM ' . prefixTable('api') . ' WHERE user_id = %i',
            (int) $session->get('user-id')
        ) === 1,
    'cards' => $itemsV2Cards === null
        ? null
        : ['banks' => uiV2AssetUrl('assets/data/payment-card-banks.json', TEAMPASS_ROOT . '/public')],
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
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
    'assets/js/icon-picker.js',
];
if ($itemsV2Live !== null) {
    $itemsV2Scripts[] = 'assets/js/teampass-websocket.js';
}
if ($itemsV2Cards !== null) {
    array_push($itemsV2Scripts, 'assets/js/webauthn-login.js', 'assets/js/payment-cards.js');
}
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
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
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
