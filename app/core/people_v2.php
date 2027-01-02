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
 * Accounts, rights and folders, reviews of the accesses, trash, connections and logs, for those who manage people without being administrators, with the new interface. Included by
 * index.php, which has already checked the setting and the account. This file only passes the account and the
 * texts to the application built from frontend/ into public/dist/people.js: the pages are the ones of the
 * control centre, and sources/crew.queries.php gives them only the people and the folders their reader manages.
 *
 * @file      people_v2.php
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
 * @var array<string, mixed> $get
 * @var string $favicon
 */

// Page asked => view of the application
$peopleV2Views = ['users' => 'accounts', 'roles' => 'rights', 'folders' => 'rights', 'reviews' => 'reviews', 'utilities.deletion' => 'trash', 'utilities.database' => 'now', 'utilities.logs' => 'logs'];
$peopleV2Page = isset($peopleV2Views[$get['page']]) === true ? (string) $get['page'] : 'users';

// Same checks as app/pages/users.php, and the ones of the page asked
$peopleV2Access = new PerformChecks(
    ['type' => ''],
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
if ($peopleV2Access->checkSession() === false || $peopleV2Access->userAccessPage('users') === false || $peopleV2Access->userAccessPage($peopleV2Page) === false
    // The administrators have the control centre
    || (int) $session->get('user-admin') === 1
    || ((int) $session->get('user-manager') !== 1 && (int) $session->get('user-can_manage_all_users') !== 1)) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$peopleV2Texts = [];
foreach ([
    'error_not_allowed_to', 'find', 'frame_nothing', 'loading', 'pilot_accounts_many', 'pilot_accounts_one', 'pilot_accounts_trash_empty',
    'pilot_activity', 'pilot_activity_admin', 'pilot_activity_all', 'pilot_activity_changes',
    'pilot_activity_connections', 'pilot_activity_none', 'pilot_activity_passwords', 'pilot_activity_views',
    'pilot_add_do', 'pilot_add_from_directory', 'pilot_add_help', 'pilot_add_next', 'pilot_add_person',
    'pilot_add_role', 'pilot_added', 'pilot_added_mail', 'pilot_added_no_mail', 'pilot_added_read',
    'pilot_added_role', 'pilot_added_secret', 'pilot_address', 'pilot_admin', 'pilot_admin_opens', 'pilot_align',
    'pilot_align_all', 'pilot_all_accounts', 'pilot_all_folders', 'pilot_all_roles', 'pilot_already_marked',
    'pilot_also_known_many', 'pilot_also_known_one', 'pilot_and_account', 'pilot_any_kind', 'pilot_any_right',
    'pilot_any_role', 'pilot_apart', 'pilot_apart_help', 'pilot_api_access', 'pilot_api_not_used', 'pilot_apply',
    'pilot_ask_factor', 'pilot_asleep_since_many', 'pilot_asleep_since_one', 'pilot_by', 'pilot_by_admins',
    'pilot_by_exception', 'pilot_card_is', 'pilot_card_own', 'pilot_card_own_no', 'pilot_card_own_yes',
    'pilot_card_root', 'pilot_card_root_no', 'pilot_card_root_yes', 'pilot_changed_on', 'pilot_changes_many',
    'pilot_changes_one', 'pilot_channel', 'pilot_channel_all', 'pilot_channel_web', 'pilot_closed_there',
    'pilot_closed_there_help', 'pilot_code_send', 'pilot_code_sure', 'pilot_copy_choose', 'pilot_copy_do',
    'pilot_copy_from', 'pilot_copy_help', 'pilot_copy_more', 'pilot_copy_rights', 'pilot_copy_same',
    'pilot_created', 'pilot_days_many', 'pilot_days_one', 'pilot_deep', 'pilot_did_align_many',
    'pilot_did_align_one', 'pilot_did_api_off', 'pilot_did_api_on', 'pilot_did_card', 'pilot_did_code',
    'pilot_did_copy_many', 'pilot_did_copy_one', 'pilot_did_erase_many', 'pilot_did_erase_one',
    'pilot_did_factor_off', 'pilot_did_factor_on', 'pilot_did_import_help', 'pilot_did_import_many',
    'pilot_did_import_one', 'pilot_did_keys', 'pilot_did_off', 'pilot_did_open', 'pilot_did_origin',
    'pilot_did_passkey', 'pilot_did_password', 'pilot_did_role', 'pilot_did_roles', 'pilot_did_trash',
    'pilot_did_unlink', 'pilot_did_unlock', 'pilot_directory_again', 'pilot_directory_aligned_many',
    'pilot_directory_aligned_one', 'pilot_directory_allowed',
    'pilot_directory_action', 'pilot_directory_answers', 'pilot_directory_broken',
    'pilot_directory_check', 'pilot_directory_checked', 'pilot_directory_down',
    'pilot_directory_unread', 'pilot_directory_unsure', 'pilot_directory_why_error',
    'pilot_directory_why_expired', 'pilot_directory_why_refused', 'pilot_directory_why_silent',
    'pilot_directory_no_disabled', 'pilot_directory_no_guests', 'pilot_directory_read',
    'pilot_directory_reading', 'pilot_domain_add', 'pilot_domain_help', 'pilot_draft', 'pilot_draft_cancel',
    'pilot_effect_changes_many', 'pilot_effect_changes_one', 'pilot_effect_closes_many',
    'pilot_effect_closes_one', 'pilot_effect_none', 'pilot_effect_opens_many', 'pilot_effect_opens_one',
    'pilot_end_keep', 'pilot_end_keep_help', 'pilot_end_off', 'pilot_end_off_help', 'pilot_end_trash',
    'pilot_end_trash_help', 'pilot_erase', 'pilot_erase_accounts_many', 'pilot_erase_accounts_one',
    'pilot_erase_help', 'pilot_erase_type', 'pilot_erase_what', 'pilot_erase_who', 'pilot_erase_word',
    'pilot_every_role', 'pilot_exception_add', 'pilot_exception_closed', 'pilot_exception_do_close',
    'pilot_exception_do_open', 'pilot_exception_drop', 'pilot_exception_open', 'pilot_exceptions',
    'pilot_exceptions_help', 'pilot_factor', 'pilot_factor_asked', 'pilot_factor_missing',
    'pilot_factor_not_asked', 'pilot_find_activity', 'pilot_find_folder', 'pilot_find_person', 'pilot_find_role',
    'pilot_finish_first', 'pilot_first_name', 'pilot_folder', 'pilot_folders_denied', 'pilot_folders_direct',
    'pilot_fresh', 'pilot_fresh_help', 'pilot_fresh_no_mail', 'pilot_from', 'pilot_from_directory',
    'pilot_group_no_role', 'pilot_groups_alone', 'pilot_groups_alone_help', 'pilot_here', 'pilot_identity',
    'pilot_identity_directory', 'pilot_identity_edit', 'pilot_identity_help', 'pilot_identity_missing',
    'pilot_identity_none', 'pilot_import_many', 'pilot_import_one', 'pilot_keys', 'pilot_keys_help',
    'pilot_keys_new', 'pilot_keys_sure', 'pilot_kind', 'pilot_kind_admin', 'pilot_kind_hr', 'pilot_kind_manager',
    'pilot_kind_reader', 'pilot_kind_user', 'pilot_last_address', 'pilot_last_name', 'pilot_last_seen',
    'pilot_late', 'pilot_late_help', 'pilot_later', 'pilot_leave', 'pilot_leave_knows_many',
    'pilot_leave_knows_one', 'pilot_leave_mark_many', 'pilot_leave_mark_one', 'pilot_leave_none',
    'pilot_leave_unlisted', 'pilot_level_of', 'pilot_like', 'pilot_like_nobody', 'pilot_list_all',
    'pilot_list_asleep', 'pilot_list_factor', 'pilot_list_locked', 'pilot_list_norole', 'pilot_list_off',
    'pilot_list_working', 'pilot_lists', 'pilot_locked_help', 'pilot_locked_until', 'pilot_login', 'pilot_mail',
    'pilot_mailless_many', 'pilot_mailless_one', 'pilot_make_linked', 'pilot_make_local', 'pilot_managed_by',
    'pilot_marked_many', 'pilot_marked_one', 'pilot_marks_all', 'pilot_more_columns', 'pilot_more_folders_many',
    'pilot_more_folders_one', 'pilot_never', 'pilot_no', 'pilot_no_group', 'pilot_no_role', 'pilot_no_role_yet',
    'pilot_nobody', 'pilot_none', 'pilot_not_yourself', 'pilot_opens_many', 'pilot_opens_nothing',
    'pilot_opens_one', 'pilot_opens_yours', 'pilot_origin', 'pilot_origin_change', 'pilot_origin_ldap',
    'pilot_origin_ldap_help', 'pilot_origin_local', 'pilot_origin_local_help', 'pilot_origin_oauth2',
    'pilot_origin_oauth2_help', 'pilot_origin_sure', 'pilot_own', 'pilot_passkey_drop', 'pilot_passkey_sure',
    'pilot_passkey_unused', 'pilot_passkey_used', 'pilot_passkeys', 'pilot_passkeys_none', 'pilot_password',
    // Shared accounts: administrators only, but the record is the same component
    'pilot_shared', 'pilot_shared_help_on', 'pilot_shared_help_off', 'pilot_shared_rule_off',
    'pilot_session_cap', 'pilot_session_cap_help', 'pilot_session_cap_none', 'pilot_session_cap_minutes',
    'pilot_sessions_open', 'pilot_sessions_none', 'pilot_session_line', 'pilot_session_close',
    'pilot_session_close_sure', 'pilot_did_session_close', 'pilot_signed_from',
    'pilot_password_change', 'pilot_password_help', 'pilot_password_sure', 'pilot_people_many',
    'pilot_people_one', 'pilot_period', 'pilot_period_30', 'pilot_period_7', 'pilot_period_all',
    'pilot_period_custom', 'pilot_person_api', 'pilot_person_factor', 'pilot_pick', 'pilot_picked_many',
    'pilot_picked_one', 'pilot_removed_role', 'pilot_restore', 'pilot_right', 'pilot_right_nd',
    'pilot_right_ndne', 'pilot_right_ne', 'pilot_right_none', 'pilot_right_r', 'pilot_right_w', 'pilot_role',
    'pilot_roles', 'pilot_roles_apply_many', 'pilot_roles_apply_one', 'pilot_roles_help', 'pilot_root',
    'pilot_rules', 'pilot_rules_changed_many', 'pilot_rules_changed_one', 'pilot_secret_no_mail',
    'pilot_secret_once', 'pilot_secret_show', 'pilot_see_all', 'pilot_see_with_eyes', 'pilot_seen_by_none',
    'pilot_seen_many', 'pilot_seen_never', 'pilot_seen_one', 'pilot_seen_today', 'pilot_sign_asleep_many',
    'pilot_sign_asleep_one', 'pilot_sign_factor', 'pilot_sign_locked', 'pilot_sign_norole', 'pilot_sign_off',
    'pilot_sign_trash', 'pilot_sign_working', 'pilot_tab_access', 'pilot_tab_activity', 'pilot_tab_leave',
    'pilot_tab_signin', 'pilot_there_expired', 'pilot_there_gone', 'pilot_there_off', 'pilot_to',
    'pilot_to_change', 'pilot_to_trash', 'pilot_topic_accounts', 'pilot_trash_delay', 'pilot_trash_older_many',
    'pilot_trash_older_one', 'pilot_trash_since_many', 'pilot_trash_since_one', 'pilot_try', 'pilot_turn_off',
    'pilot_turn_on', 'pilot_undo', 'pilot_undone_done', 'pilot_unknown', 'pilot_unlink', 'pilot_unlink_sure',
    'pilot_unlock', 'pilot_view_directory', 'pilot_view_people', 'pilot_view_trash', 'pilot_watch_stop',
    'pilot_working', 'pilot_working_steps', 'pilot_yes', 'server_answer_error', 'vault_clear_search', 'vault_session_extended',
    'vault_try_again',
    'pilot_everything', 'pilot_export_of', 'pilot_review_all', 'pilot_review_all_seen',
    'pilot_review_all_yours', 'pilot_review_answers_hide', 'pilot_review_answers_many',
    'pilot_review_answers_one', 'pilot_review_attested', 'pilot_review_called', 'pilot_review_close',
    'pilot_review_comment', 'pilot_review_drop', 'pilot_review_drop_help', 'pilot_review_drop_title',
    'pilot_review_drop_what_many', 'pilot_review_drop_what_one', 'pilot_review_ended', 'pilot_review_go',
    'pilot_review_keep', 'pilot_review_keep_only', 'pilot_review_line', 'pilot_review_name',
    'pilot_review_none', 'pilot_review_none_help', 'pilot_review_not_yours', 'pilot_review_people_many',
    'pilot_review_people_one', 'pilot_review_question', 'pilot_review_questions', 'pilot_review_questions_help',
    'pilot_review_removed_many', 'pilot_review_removed_none', 'pilot_review_removed_one',
    'pilot_review_revoked', 'pilot_review_rights_many', 'pilot_review_rights_one', 'pilot_review_scope',
    'pilot_review_seen', 'pilot_review_since', 'pilot_review_start', 'pilot_review_start_help',
    'pilot_review_start_yours', 'pilot_review_started', 'pilot_review_taken', 'pilot_review_unused',
    'pilot_review_using_many', 'pilot_review_using_one', 'pilot_review_waits_many', 'pilot_review_waits_one',
    'pilot_reviews_all', 'pilot_reviews_closed', 'pilot_reviews_off', 'pilot_reviews_title',
    'pilot_reviews_yours', 'pilot_turn_it_on', 'pilot_turned_on',
    'close', 'pilot_and_others', 'pilot_filters', 'pilot_filters_none', 'pilot_logs_days_help',
    'pilot_logs_from_to', 'pilot_logs_kind', 'pilot_logs_today', 'pilot_reads_only', 'pilot_sort',
    'pilot_time_after', 'pilot_time_before', 'pilot_time_dates', 'pilot_time_days', 'pilot_time_show',
    'pilot_time_strip', 'pilot_time_year', 'pilot_time_zoom', 'pilot_topic_trash', 'pilot_trash_articles',
    'pilot_trash_back_many', 'pilot_trash_back_one', 'pilot_trash_by_on', 'pilot_trash_category',
    'pilot_trash_empty', 'pilot_trash_erase', 'pilot_trash_erase_help', 'pilot_trash_erase_what_many',
    'pilot_trash_erase_what_one', 'pilot_trash_erased_many', 'pilot_trash_erased_one', 'pilot_trash_find',
    'pilot_trash_folders', 'pilot_trash_gone_many', 'pilot_trash_gone_one', 'pilot_trash_holds_many',
    'pilot_trash_holds_none', 'pilot_trash_holds_one', 'pilot_trash_items', 'pilot_trash_keep',
    'pilot_trash_left_help', 'pilot_trash_left_many', 'pilot_trash_left_one', 'pilot_trash_not_found',
    'pilot_trash_on', 'pilot_trash_pick_all', 'pilot_trash_picked_many', 'pilot_trash_picked_one',
    'pilot_trash_restore', 'pilot_trash_restore_many', 'pilot_trash_sort_name', 'pilot_trash_sort_old',
    'pilot_trash_sort_recent', 'pilot_trash_was_in', 'pilot_trash_was_root', 'pilot_trash_who',
    'pilot_trash_yours',
    'pilot_disconnect', 'pilot_disconnect_effect', 'pilot_disconnect_sure', 'pilot_disconnect_writing',
    'pilot_free_and_leave', 'pilot_held', 'pilot_held_by', 'pilot_held_done', 'pilot_held_free', 'pilot_held_help',
    'pilot_held_n_many', 'pilot_held_n_one', 'pilot_held_none', 'pilot_here_n_many', 'pilot_here_n_one',
    'pilot_here_since', 'pilot_here_writing', 'pilot_here_you', 'pilot_left', 'pilot_now', 'pilot_now_yours',
    'pilot_others_api',
    'logs_facet_scope', 'logs_scope_personal', 'logs_scope_shared', 'pilot_events_many', 'pilot_events_one', 'pilot_export',
    'pilot_lines_many', 'pilot_lines_one', 'pilot_logs_action', 'pilot_logs_admin', 'pilot_logs_article', 'pilot_logs_card',
    'pilot_logs_changed', 'pilot_logs_cut', 'pilot_logs_entry', 'pilot_logs_error', 'pilot_logs_find', 'pilot_logs_more',
    'pilot_logs_none', 'pilot_logs_people', 'pilot_logs_refused', 'pilot_logs_roles_help', 'pilot_logs_seen', 'pilot_logs_sent',
    'pilot_logs_shown', 'pilot_logs_who', 'pilot_logs_who_refused', 'pilot_logs_written_many', 'pilot_logs_written_one',
    'pilot_logs_yours', 'pilot_topic_logs', 'pilot_col_name', 'pilot_field_kept', 'pilot_fields_save', 'pilot_fields_saved',
    'pilot_logs_clean', 'pilot_logs_clean_changes', 'pilot_logs_clean_help', 'pilot_logs_clean_what_many', 'pilot_logs_clean_what_one',
    'pilot_logs_cleaned_many', 'pilot_logs_cleaned_one', 'pilot_logs_sent_kept', 'pilot_syslog_fields', 'pilot_syslog_fields_help',
    'delete', 'pilot_add_folder', 'pilot_at_the_root', 'pilot_brush', 'pilot_cell', 'pilot_change_rights_first',
    'pilot_change_rights_many', 'pilot_change_rights_one', 'pilot_closed', 'pilot_compare',
    'pilot_compare_differ_many', 'pilot_compare_differ_one', 'pilot_compare_first', 'pilot_compare_same',
    'pilot_compare_second', 'pilot_create', 'pilot_effect_reached', 'pilot_effect_team', 'pilot_eyes',
    'pilot_eyes_no_role', 'pilot_eyes_nobody', 'pilot_eyes_one_role', 'pilot_eyes_opens_many', 'pilot_eyes_opens_one',
    'pilot_eyes_others_many', 'pilot_eyes_others_one', 'pilot_eyes_roles', 'pilot_fold', 'pilot_folder_choose',
    'pilot_folder_copied', 'pilot_folder_copy_do', 'pilot_folder_copy_name', 'pilot_folder_created',
    'pilot_folder_gone', 'pilot_folder_gone_help', 'pilot_folder_help', 'pilot_folder_inherits',
    'pilot_folder_items_many', 'pilot_folder_items_one', 'pilot_folder_least', 'pilot_folder_level',
    'pilot_folder_locked', 'pilot_folder_not_renewed', 'pilot_folder_protected', 'pilot_folder_refused_inside',
    'pilot_folder_renew', 'pilot_folder_renew_help', 'pilot_folder_renewed_many', 'pilot_folder_renewed_one',
    'pilot_folder_right', 'pilot_folder_safe', 'pilot_folder_weak_edit', 'pilot_folder_weak_new',
    'pilot_folders_any_depth', 'pilot_folders_any_level', 'pilot_folders_depth', 'pilot_folders_depth_label',
    'pilot_folders_drop_do', 'pilot_folders_drop_empty', 'pilot_folders_drop_items_many',
    'pilot_folders_drop_items_one', 'pilot_folders_drop_many', 'pilot_folders_drop_one', 'pilot_folders_gone_many',
    'pilot_folders_gone_one', 'pilot_folders_level', 'pilot_folders_none', 'pilot_folders_not_found',
    'pilot_folders_picked_many', 'pilot_folders_picked_one', 'pilot_folders_root_only', 'pilot_folders_unpick',
    'pilot_gain_many', 'pilot_gain_one', 'pilot_hides', 'pilot_hides_alone', 'pilot_hides_deep',
    'pilot_hides_more_many', 'pilot_hides_more_one', 'pilot_hides_one', 'pilot_inside', 'pilot_lose_many',
    'pilot_lose_one', 'pilot_moves_nobody', 'pilot_name', 'pilot_no_folder_found', 'pilot_paint_help',
    'pilot_paint_next', 'pilot_replaces', 'pilot_replaces_help', 'pilot_right_nd_short', 'pilot_right_ndne_short',
    'pilot_right_ne_short', 'pilot_right_r_short', 'pilot_right_w_short', 'pilot_rights_done',
    'pilot_rights_draft_many', 'pilot_rights_draft_one', 'pilot_rights_empty', 'pilot_rights_grid',
    'pilot_rights_yours', 'pilot_role_all', 'pilot_role_copied', 'pilot_role_copied_none', 'pilot_role_copied_part', 'pilot_right_beyond', 'pilot_role_drop_managed_one', 'pilot_role_drop_managed_many', 'pilot_fold_all', 'pilot_unfold_all', 'pilot_now_find', 'pilot_role_created', 'pilot_role_drop',
    'pilot_role_drop_effect_many', 'pilot_role_drop_effect_one', 'pilot_role_drop_final', 'pilot_role_drop_keep',
    'pilot_role_drop_sure', 'pilot_role_dropped', 'pilot_role_from', 'pilot_role_from_help', 'pilot_role_from_none',
    'pilot_role_held_many', 'pilot_role_held_none', 'pilot_role_held_one', 'pilot_role_help', 'pilot_role_hide',
    'pilot_role_hide_draft', 'pilot_role_level', 'pilot_role_move', 'pilot_role_root', 'pilot_role_show',
    'pilot_rule_several_moves_many', 'pilot_rule_several_moves_one', 'pilot_rule_several_nobody',
    'pilot_rule_winner_permissive', 'pilot_rule_winner_restrictive', 'pilot_save', 'pilot_saved',
    'pilot_topic_rights', 'role_allow_security_posture_fix', 'vault_copy_name', 'vault_folder_color', 'vault_folder_color_custom', 'vault_folder_color_default', 'icon_picker_all', 'icon_picker_brands',
    'icon_picker_no_result', 'icon_picker_search', 'icon_picker_search_placeholder', 'vault_folder_copy', 'vault_folder_copy_help', 'vault_folder_copy_missing',
    'vault_folder_delete', 'vault_folder_same_place', 'vault_folder_with_items', 'vault_folder_with_subfolders',
    'vault_icon', 'vault_icon_choose', 'vault_icon_default',
] as $peopleV2Key) {
    $peopleV2Texts[$peopleV2Key] = $lang->get($peopleV2Key);
}

$peopleV2Data = [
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
    'view' => $peopleV2Views[$peopleV2Page],
    'tab' => $peopleV2Page === 'folders' ? 'folders' : '',
    'frame' => uiV2Frame($SETTINGS, $session, $lang),
    'texts' => $peopleV2Texts,
];
$peopleV2Language = (string) (DB::queryFirstField(
    'SELECT code_poeditor FROM ' . prefixTable('languages') . ' WHERE name = %s',
    (string) ($session->get('user-language') ?? 'english')
) ?? 'en');
$peopleV2Public = TEAMPASS_ROOT . '/public';
$peopleV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
$peopleV2Escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
$peopleV2Scripts = [
    'assets/lib/cryptojs/crypto-js.js',
    'assets/lib/cryptojs/encryption.js',
    'assets/js/secure-clipboard-cleaner.js',
    'assets/js/icon-picker.js',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $peopleV2Escape($peopleV2Language); ?>"<?php echo $peopleV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?php echo $peopleV2Dark === true ? '#18181b' : '#ffffff'; ?>">
    <title><?php echo $peopleV2Escape((string) ($SETTINGS['teampass_title'] ?? TP_TOOL_NAME)); ?></title>
    <?php if (($favicon ?? '') !== '') { ?>
    <link rel="icon" href="<?php echo $favicon; ?>">
    <?php } ?>
    <?php foreach (['fontawesome', 'solid', 'regular', 'brands'] as $peopleV2Icons) { ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('plugins/fontawesome-free/css/' . $peopleV2Icons . '.min.css', $peopleV2Public); ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/people.css', $peopleV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=<?php echo $peopleV2Page; ?>&amp;ui=classic"><?php echo $peopleV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
            $peopleV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <?php foreach ($peopleV2Scripts as $peopleV2Script) { ?>
    <script src="<?php echo uiV2AssetUrl($peopleV2Script, $peopleV2Public); ?>"></script>
    <?php } ?>
    <script type="module" src="<?php echo uiV2AssetUrl('dist/people.js', $peopleV2Public); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
