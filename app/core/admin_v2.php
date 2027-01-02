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
 * Control centre of the administrators, first page of the new interface for them.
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
 * @var string $adminV2View Page of the control centre to open, '' for the one the administrator starts on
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
    'bck_restore_cli_warning_documents_not_included', 'bck_restore_cli_warning_documents_partially_included',
    'bck_restore_cli_warning_version_not_verified', 'csv', 'email_google_authorized',
    'email_profile_save_failed', 'emails_templates_after_reset', 'emails_templates_english_source',
    'emails_templates_group_auth', 'emails_templates_group_items',
    'emails_templates_group_licence', 'emails_templates_group_maintenance', 'emails_templates_group_security',
    'emails_templates_group_users', 'emails_templates_inherited_body', 'emails_templates_inherited_from_english',
    'emails_templates_inherited_help', 'emails_templates_inherited_subject', 'emails_templates_reset',
    'emails_templates_reset_confirm', 'emails_templates_reset_english', 'emails_templates_shared_subject',
    'emails_templates_shipped_source', 'error_not_allowed_to', 'find', 'frame_nothing',
    'health_corrupted_reason_binary_bytes',
    'health_corrupted_reason_decrypt_failed', 'health_corrupted_reason_empty_key',
    'health_corrupted_reason_exception_fmt', 'health_corrupted_reason_len_mismatch',
    'health_file_integrity_missing', 'health_file_integrity_modified', 'health_file_integrity_unknown',
    'health_file_permissions_reason_attachment_staging_invalid',
    'health_file_permissions_reason_attachment_staging_mode', 'health_file_permissions_reason_group_writable',
    'health_file_permissions_reason_inspection_failed',
    'health_file_permissions_reason_instance_data_world_accessible',
    'health_file_permissions_reason_protected_not_readable',
    'health_file_permissions_reason_protected_web_owned', 'health_file_permissions_reason_protected_writable',
    'health_file_permissions_reason_required_path_missing',
    'health_file_permissions_reason_runtime_not_readable', 'health_file_permissions_reason_runtime_not_writable',
    'health_file_permissions_reason_runtime_world_accessible',
    'health_file_permissions_reason_secret_group_writable', 'health_file_permissions_reason_secret_not_readable',
    'health_file_permissions_reason_secret_web_owned', 'health_file_permissions_reason_secret_world_accessible',
    'health_file_permissions_reason_secret_writable', 'health_file_permissions_reason_world_writable',
    'import_format_1password', 'import_format_bitwarden', 'import_format_keepassxc', 'import_format_lastpass',
    'import_hint_1password', 'import_hint_bitwarden', 'import_hint_csv', 'import_hint_keepass',
    'import_hint_keepassxc', 'import_hint_lastpass', 'index_get_identified', 'index_login', 'index_password',
    'keepass', 'language', 'loading', 'log_in', 'pilot_access_of', 'pilot_accounts_many', 'pilot_accounts_one',
    'pilot_accounts_trash_empty', 'pilot_activity', 'pilot_activity_admin', 'pilot_activity_all',
    'pilot_activity_changes', 'pilot_activity_connections', 'pilot_activity_none', 'pilot_activity_passwords',
    'pilot_activity_views', 'pilot_acts', 'pilot_add_address', 'pilot_add_address_help', 'pilot_add_do',
    'pilot_add_folder', 'pilot_add_from_directory', 'pilot_add_help', 'pilot_add_next', 'pilot_add_person',
    'pilot_add_role', 'pilot_added', 'pilot_added_mail', 'pilot_added_no_mail', 'pilot_added_read',
    'pilot_added_role', 'pilot_added_secret', 'pilot_address', 'pilot_address_allow', 'pilot_address_allowed',
    'pilot_address_block', 'pilot_address_blocked', 'pilot_address_list_off', 'pilot_address_list_on',
    'pilot_address_mine', 'pilot_address_note_many', 'pilot_address_note_one', 'pilot_address_remove',
    'pilot_address_removed', 'pilot_address_why', 'pilot_address_wrong', 'pilot_admin', 'pilot_admin_opens',
    'pilot_admins', 'pilot_advice', 'pilot_align', 'pilot_align_all', 'pilot_all_accounts', 'pilot_all_done',
    'pilot_all_done_help', 'pilot_all_folders', 'pilot_all_roles', 'pilot_allowed', 'pilot_already_marked',
    'pilot_also_known_many', 'pilot_also_known_one', 'pilot_always_count', 'pilot_always_count_when',
    'pilot_always_keys', 'pilot_always_keys_when', 'pilot_always_mail', 'pilot_always_mail_when',
    'pilot_and_account', 'pilot_and_others', 'pilot_answer_changes_many', 'pilot_answer_changes_one',
    'pilot_answer_days_many', 'pilot_answer_days_one', 'pilot_answer_folders_many', 'pilot_answer_folders_one',
    'pilot_answer_labels_many', 'pilot_answer_labels_one', 'pilot_answer_late_many', 'pilot_answer_late_one',
    'pilot_answer_leavers_many', 'pilot_answer_leavers_one', 'pilot_answer_matrix', 'pilot_answer_no_leaver',
    'pilot_answer_sent', 'pilot_answer_sla', 'pilot_answer_unmeasured_many', 'pilot_answer_unmeasured_one',
    'pilot_answer_weak_many', 'pilot_answer_weak_one', 'pilot_any_kind', 'pilot_any_right', 'pilot_any_role',
    'pilot_apart', 'pilot_apart_help', 'pilot_api_access', 'pilot_api_is_off', 'pilot_api_not_used',
    'pilot_api_unused', 'pilot_apply', 'pilot_as_of_never', 'pilot_as_of_now', 'pilot_ask_factor',
    'pilot_asked_no_more', 'pilot_asked_to_add_many', 'pilot_asked_to_add_none', 'pilot_asked_to_add_one',
    'pilot_asleep_since_many', 'pilot_asleep_since_one', 'pilot_at_the_door', 'pilot_at_the_door_none',
    'pilot_at_the_root', 'pilot_away', 'pilot_away_choose', 'pilot_away_failed', 'pilot_away_fine',
    'pilot_away_moving', 'pilot_away_never', 'pilot_away_none', 'pilot_away_refused', 'pilot_away_stopped',
    'pilot_away_stuck', 'pilot_away_tried', 'pilot_backup_failed', 'pilot_backup_folder_lost',
    'pilot_backup_folder_title', 'pilot_backup_folder_what', 'pilot_backup_in', 'pilot_backup_in_help',
    'pilot_backup_next', 'pilot_backup_now', 'pilot_backup_queued', 'pilot_backup_running', 'pilot_before',
    'pilot_before_go', 'pilot_before_help', 'pilot_begin_bare', 'pilot_begin_never', 'pilot_begin_old',
    'pilot_begin_unused', 'pilot_begin_wide', 'pilot_bench_title', 'pilot_block', 'pilot_blocked', 'pilot_brush',
    'pilot_by', 'pilot_by_admins', 'pilot_by_exception', 'pilot_callback', 'pilot_card_is', 'pilot_card_own',
    'pilot_card_own_no', 'pilot_card_own_yes', 'pilot_card_root', 'pilot_card_root_no', 'pilot_card_root_yes',
    'pilot_cell', 'pilot_change_rights_first', 'pilot_change_rights_many', 'pilot_change_rights_one',
    'pilot_changed_on', 'pilot_changes_many', 'pilot_changes_one', 'pilot_channel', 'pilot_channel_all',
    'pilot_channel_web', 'pilot_check_all', 'pilot_checking', 'pilot_clash', 'pilot_cleaned_many',
    'pilot_cleaned_one', 'pilot_close', 'pilot_closed',
    'pilot_closed_there', 'pilot_closed_there_help', 'pilot_code_send', 'pilot_code_sure', 'pilot_col_access',
    'pilot_col_action', 'pilot_col_as_of', 'pilot_col_author', 'pilot_col_covered_items', 'pilot_col_date',
    'pilot_col_days_overdue', 'pilot_col_due_at', 'pilot_col_effective_overdue', 'pilot_col_flagged_at',
    'pilot_col_folder', 'pilot_col_indicator', 'pilot_col_issue', 'pilot_col_items', 'pilot_col_label',
    'pilot_col_leaver', 'pilot_col_level', 'pilot_col_name', 'pilot_col_percent', 'pilot_col_role',
    'pilot_col_sla_days', 'pilot_col_status', 'pilot_col_target', 'pilot_col_value', 'pilot_copied',
    'pilot_copy', 'pilot_copy_choose', 'pilot_copy_do', 'pilot_copy_from', 'pilot_copy_help', 'pilot_copy_more',
    'pilot_copy_next', 'pilot_copy_now', 'pilot_copy_queued', 'pilot_copy_refused', 'pilot_copy_rights',
    'pilot_copy_running', 'pilot_copy_same', 'pilot_create', 'pilot_created', 'pilot_crew', 'pilot_crew_find',
    'pilot_crew_help', 'pilot_crew_none', 'pilot_crowd_many', 'pilot_day', 'pilot_day_help', 'pilot_day_title',
    'pilot_days_many', 'pilot_days_one', 'pilot_decisions', 'pilot_deduced', 'pilot_deep', 'pilot_details_title',
    'pilot_dial', 'pilot_dial_help', 'pilot_dial_none', 'pilot_dial_reached', 'pilot_dial_wait_many',
    'pilot_dial_wait_one', 'pilot_did_align_many', 'pilot_did_align_one', 'pilot_did_api_off',
    'pilot_did_api_on', 'pilot_did_card', 'pilot_did_code', 'pilot_did_copy_many', 'pilot_did_copy_one',
    'pilot_did_erase_many', 'pilot_did_erase_one', 'pilot_did_factor_off', 'pilot_did_factor_on',
    'pilot_did_import_help', 'pilot_did_import_many', 'pilot_did_import_one', 'pilot_did_keys',
    'pilot_did_lapr_off', 'pilot_did_lapr_on', 'pilot_did_off', 'pilot_did_open', 'pilot_did_origin',
    'pilot_did_passkey', 'pilot_did_password', 'pilot_did_role', 'pilot_did_roles', 'pilot_did_trash',
    'pilot_did_unlink', 'pilot_did_unlock', 'pilot_directory_again', 'pilot_directory_aligned_many',
    'pilot_directory_aligned_one', 'pilot_directory_allowed',
    'pilot_directory_action', 'pilot_directory_answers', 'pilot_directory_broken',
    'pilot_directory_check', 'pilot_directory_checked', 'pilot_directory_down',
    'pilot_directory_unread', 'pilot_directory_unsure', 'pilot_directory_why_error',
    'pilot_directory_why_expired', 'pilot_directory_why_refused', 'pilot_directory_why_silent',
    'pilot_directory_no_disabled', 'pilot_directory_no_guests', 'pilot_directory_read',
    'pilot_directory_reading', 'pilot_disconnect', 'pilot_domain_add', 'pilot_domain_help', 'pilot_done',
    'pilot_door', 'pilot_door_api', 'pilot_door_asked', 'pilot_door_away', 'pilot_door_everybody',
    'pilot_door_everywhere', 'pilot_door_factor', 'pilot_door_links', 'pilot_door_listed', 'pilot_door_locked',
    'pilot_door_methods', 'pilot_door_no_method', 'pilot_door_not_asked', 'pilot_door_or_key', 'pilot_door_pass',
    'pilot_door_print', 'pilot_door_provider', 'pilot_door_session', 'pilot_door_some', 'pilot_door_step_factor',
    'pilot_door_to_add', 'pilot_door_unlisted', 'pilot_door_where', 'pilot_doors_closed_many',
    'pilot_doors_closed_one', 'pilot_doors_open', 'pilot_draft', 'pilot_draft_cancel', 'pilot_draft_waits',
    'pilot_effect_changes_many', 'pilot_effect_changes_one', 'pilot_effect_closes_many',
    'pilot_effect_closes_one', 'pilot_effect_none', 'pilot_effect_opens_many', 'pilot_effect_opens_one',
    'pilot_end_keep', 'pilot_end_keep_help', 'pilot_end_off', 'pilot_end_off_help', 'pilot_end_trash',
    'pilot_end_trash_help', 'pilot_erase', 'pilot_erase_accounts_many', 'pilot_erase_accounts_one',
    'pilot_erase_help', 'pilot_erase_type', 'pilot_erase_what', 'pilot_erase_who', 'pilot_erase_word',
    'pilot_events_many', 'pilot_events_one', 'pilot_every_role', 'pilot_everything', 'pilot_exception_add',
    'pilot_exception_closed', 'pilot_exception_do_close', 'pilot_exception_do_open', 'pilot_exception_drop',
    'pilot_exception_open', 'pilot_exceptions', 'pilot_exceptions_help', 'pilot_export', 'pilot_export_of',
    'pilot_eyes', 'pilot_eyes_no_role', 'pilot_eyes_nobody', 'pilot_eyes_one_role', 'pilot_eyes_opens_many',
    'pilot_eyes_opens_one', 'pilot_eyes_roles', 'pilot_factor', 'pilot_factor_asked', 'pilot_factor_missing',
    'pilot_factor_not_asked', 'pilot_fader_api', 'pilot_fader_away', 'pilot_fader_factor', 'pilot_fader_links',
    'pilot_fader_print', 'pilot_fader_shown', 'pilot_fail', 'pilot_fail_help', 'pilot_field_add',
    'pilot_field_asked_in', 'pilot_field_down', 'pilot_field_drop', 'pilot_field_drop_of', 'pilot_field_dropped',
    'pilot_field_folders', 'pilot_field_free', 'pilot_field_group_add', 'pilot_field_group_edit',
    'pilot_field_group_help', 'pilot_field_groups', 'pilot_field_hidden', 'pilot_field_is_clear',
    'fields_inherit_subfolders', 'fields_stop_inheritance', 'pilot_field_rule_for', 'pilot_field_rule_help',
    'pilot_field_is_sealed', 'pilot_field_it_is', 'pilot_field_keep', 'pilot_field_kept', 'pilot_field_kind',
    'pilot_field_kind_text', 'pilot_field_kind_textarea', 'pilot_field_loses_many', 'pilot_field_loses_none',
    'pilot_field_loses_one', 'pilot_field_must', 'pilot_field_name', 'pilot_field_no_group', 'pilot_field_none',
    'pilot_field_nowhere', 'pilot_field_open_to', 'pilot_field_pattern', 'pilot_field_pattern_help',
    'pilot_field_pattern_wrong', 'pilot_field_preview', 'pilot_field_saved', 'pilot_field_sealed',
    'pilot_field_sealed_help', 'pilot_field_sets', 'pilot_field_shown', 'pilot_field_up', 'pilot_fields_off',
    'pilot_check_groups', 'pilot_engine', 'pilot_mail_around', 'pilot_sure', 'pilot_sure_go', 'pilot_try_duo', 'pilot_try_duo_fine',
    'pilot_fields_save', 'pilot_fields_saved', 'pilot_file_base', 'pilot_file_both', 'pilot_file_content',
    'pilot_file_date', 'pilot_file_do', 'pilot_file_download', 'pilot_file_drop', 'pilot_file_drop_go',
    'pilot_file_drop_help', 'pilot_file_drop_what', 'pilot_file_gone', 'pilot_file_here', 'pilot_file_note',
    'pilot_file_own_key', 'pilot_file_papers', 'pilot_verify_failed', 'pilot_verify_go', 'pilot_verify_none', 'pilot_verify_ok',
    'pilot_verify_pending', 'pilot_verify_queued', 'pilot_file_size', 'pilot_file_version', 'pilot_files',
    'pilot_files_away', 'pilot_files_away_help', 'pilot_files_hand', 'pilot_files_hand_help', 'pilot_files_none',
    'pilot_files_scheduled', 'pilot_files_scheduled_help', 'pilot_filters', 'pilot_filters_none', 'pilot_final',
    'pilot_find_activity',
    'pilot_find_folder', 'pilot_find_group', 'pilot_find_person', 'pilot_find_role', 'pilot_finish_first',
    'pilot_first_name', 'pilot_fix_crontab', 'pilot_fix_files', 'pilot_fix_items', 'pilot_fix_read',
    'pilot_fix_rights', 'pilot_fix_scan', 'pilot_fix_tasks', 'pilot_fix_tools', 'pilot_flag_dismissed',
    'pilot_flag_pending', 'pilot_flag_resolved', 'pilot_fold', 'pilot_folder', 'pilot_folder_created',
    'pilot_folder_help', 'pilot_folder_level', 'pilot_folder_renew', 'pilot_folder_renew_help',
    'pilot_folder_safe', 'pilot_folders_denied', 'pilot_folders_direct', 'pilot_folders_opened', 'pilot_former',
    'pilot_found_files', 'pilot_find_settings', 'pilot_find_texts', 'pilot_found_items', 'pilot_found_many', 'pilot_found_one', 'pilot_found_rights',
    'pilot_free_and_leave', 'pilot_free_factor',
    'pilot_freed', 'pilot_fresh', 'pilot_fresh_help', 'pilot_fresh_no_mail', 'pilot_from',
    'pilot_from_directory', 'pilot_gain_many', 'pilot_gain_one', 'pilot_go_back', 'pilot_go_back_help',
    'pilot_go_back_how', 'pilot_go_back_key', 'pilot_go_back_key_help', 'pilot_go_back_prepare',
    'pilot_go_back_sure', 'pilot_go_back_until', 'pilot_go_to', 'pilot_go_to_help', 'pilot_goal',
    'pilot_goals_reached', 'pilot_group_linked', 'pilot_group_no_role', 'pilot_group_role', 'pilot_group_server',
    'pilot_group_teampass', 'pilot_group_unlinked', 'pilot_group_vault', 'pilot_groups_alone',
    'pilot_groups_alone_help', 'pilot_groups_help', 'pilot_groups_none', 'pilot_groups_opens_nothing',
    'pilot_hand', 'pilot_hand_done', 'pilot_hand_draw', 'pilot_hand_go', 'pilot_hand_help', 'pilot_hand_key',
    'pilot_hand_key_help', 'pilot_hand_note', 'pilot_hand_note_help', 'pilot_hand_open', 'pilot_hand_papers',
    'pilot_health_bad_many', 'pilot_health_bad_one', 'pilot_health_good', 'pilot_hello', 'pilot_here',
    'pilot_topic_keys', 'pilot_topic_keys_about', 'pilot_keys_start', 'pilot_keys_start_help',
    'pilot_keys_look', 'pilot_keys_look_again', 'pilot_keys_looking', 'pilot_keys_fine',
    'pilot_keys_missing_one', 'pilot_keys_missing_many', 'pilot_keys_missing_help', 'pilot_keys_all_here',
    'pilot_keys_none_here', 'pilot_keys_part_here_one', 'pilot_keys_part_here_many', 'pilot_keys_counted',
    'pilot_keys_broken', 'pilot_keys_broken_help', 'pilot_keys_rebuild', 'pilot_keys_rebuild_sure',
    'pilot_keys_rebuild_help', 'pilot_keys_rebuild_go', 'pilot_keys_rebuilt', 'pilot_keys_backup',
    'pilot_keys_no_backup', 'pilot_keys_repairing', 'pilot_keys_repairing_help', 'pilot_keys_step_check',
    'pilot_keys_step_check_help', 'pilot_keys_step_done', 'pilot_keys_step_next', 'pilot_keys_step_share',
    'pilot_keys_step_share_help', 'pilot_keys_checked_one', 'pilot_keys_checked_many', 'pilot_keys_failed',
    'pilot_keys_stuck_one', 'pilot_keys_stuck_many', 'pilot_keys_replaced_one', 'pilot_keys_replaced_many',
    'pilot_keys_repair_now', 'pilot_keys_repair_help', 'pilot_keys_repair_go', 'pilot_keys_check_all',
    'pilot_keys_check_all_help', 'pilot_keys_check_go', 'pilot_keys_with', 'pilot_keys_me',
    'pilot_keys_held_one', 'pilot_keys_held_many', 'pilot_keys_password', 'pilot_keys_password_help',
    'pilot_keys_causes', 'pilot_keys_here_one', 'pilot_keys_here_many', 'pilot_keys_here_help',
    'pilot_keys_other_one', 'pilot_keys_other_many', 'pilot_keys_other_help', 'pilot_keys_owner_one',
    'pilot_keys_owner_many', 'pilot_keys_owner_help', 'pilot_keys_lost_one', 'pilot_keys_lost_many',
    'pilot_keys_lost_help', 'pilot_keys_see', 'pilot_keys_hide', 'pilot_keys_use',
    'pilot_keys_can_open', 'pilot_keys_more', 'pilot_keys_nobody', 'pilot_keys_no_owner',
    'pilot_keys_own_one', 'pilot_keys_own_many', 'pilot_keys_cut', 'pilot_keys_scope_items',
    'pilot_keys_scope_fields', 'pilot_keys_scope_files', 'pilot_keys_scope_passkeys', 'pilot_keys_copies',
    'pilot_keys_copies_help', 'pilot_keys_copy_back', 'pilot_keys_copy_sure', 'pilot_keys_copy_done',
    'pilot_keys_copy_drop', 'pilot_keys_copy_drop_sure', 'pilot_keys_copy_dropped',
    'pilot_held', 'pilot_held_by', 'pilot_held_done', 'pilot_held_free', 'pilot_held_help', 'pilot_held_n_many',
    'pilot_held_n_one', 'pilot_held_none',
    'pilot_here_n_many', 'pilot_here_n_one', 'pilot_here_since', 'pilot_here_writing', 'pilot_here_you',
    'pilot_hides', 'pilot_hides_one', 'pilot_hides_more_one', 'pilot_hides_more_many', 'pilot_hides_deep',
    'pilot_hides_alone', 'pilot_host_active', 'pilot_host_disabled', 'pilot_host_error', 'pilot_host_failed_many',
    'pilot_host_failed_one', 'pilot_host_next', 'pilot_host_unreachable', 'pilot_hosts',
    'pilot_hosts_accounts_many', 'pilot_hosts_accounts_one', 'pilot_hosts_none', 'pilot_hosts_off',
    'pilot_hour_of', 'pilot_identity', 'pilot_identity_directory', 'pilot_identity_edit', 'pilot_identity_help',
    'pilot_identity_house', 'pilot_identity_image_help', 'pilot_identity_image_none', 'pilot_identity_missing',
    'pilot_identity_name_help', 'pilot_identity_none', 'pilot_identity_pick', 'pilot_identity_preview',
    'pilot_identity_saved', 'pilot_image_no_place', 'pilot_image_unknown', 'pilot_import_from',
    'pilot_import_go', 'pilot_import_help', 'pilot_import_many', 'pilot_import_one', 'pilot_inside',
    'pilot_insist', 'pilot_insist_help', 'pilot_insist_none', 'pilot_is_off', 'pilot_is_on',
    'pilot_issue_breached', 'pilot_issue_no_expiry', 'pilot_issue_orphaned', 'pilot_issue_overdue',
    'pilot_issue_overshared', 'pilot_issue_reused', 'pilot_issue_unassessed', 'pilot_issue_weak', 'pilot_jobs',
    'pilot_jobs_done', 'pilot_jobs_failed', 'pilot_jobs_none', 'pilot_jobs_running', 'pilot_jobs_waiting',
    'pilot_journal', 'pilot_journal_empty', 'pilot_journal_empty_help', 'pilot_journal_help', 'pilot_kept_daily',
    'pilot_kept_log', 'pilot_kept_now', 'pilot_key_copied', 'pilot_key_copy', 'pilot_keys', 'pilot_keys_help',
    'pilot_keys_new', 'pilot_keys_sure', 'pilot_kind', 'pilot_kind_admin', 'pilot_kind_decide',
    'pilot_kind_eased_many', 'pilot_kind_eased_one', 'pilot_kind_hr', 'pilot_kind_ldap', 'pilot_kind_loosen',
    'pilot_kind_lost_many', 'pilot_kind_lost_one', 'pilot_kind_manager', 'pilot_kind_oauth',
    'pilot_kind_off_many', 'pilot_kind_off_one', 'pilot_kind_reader', 'pilot_kind_server',
    'pilot_kind_step_many', 'pilot_kind_step_one', 'pilot_kind_user', 'pilot_kit', 'pilot_kit_again',
    'pilot_kit_download', 'pilot_kit_go', 'pilot_kit_help', 'pilot_kit_make', 'pilot_kit_phrase',
    'pilot_kit_phrase_again', 'pilot_kit_phrase_differs', 'pilot_kit_phrase_help', 'pilot_kit_phrase_min',
    'pilot_kit_ready', 'pilot_lacks_labels', 'pilot_lacks_rhythm', 'pilot_last_address', 'pilot_last_hours',
    'pilot_last_name', 'pilot_last_seen', 'pilot_late', 'pilot_late_help', 'pilot_later', 'pilot_later_help',
    'pilot_leave', 'pilot_leave_knows_many', 'pilot_leave_knows_one', 'pilot_leave_mark_many',
    'pilot_leave_mark_one', 'pilot_leave_none', 'pilot_leave_unlisted', 'pilot_left', 'pilot_legend_refused',
    'pilot_legend_signed', 'pilot_level_of', 'pilot_life', 'pilot_life_blind', 'pilot_life_by_folder',
    'pilot_life_copied', 'pilot_life_hidden_until', 'pilot_life_leaks', 'pilot_life_made', 'pilot_life_no_limit',
    'pilot_life_not_watched', 'pilot_life_renewed', 'pilot_life_shown', 'pilot_life_stays',
    'pilot_life_still_shown', 'pilot_life_then_cleared', 'pilot_life_then_hidden', 'pilot_life_watched',
    'pilot_like', 'pilot_like_nobody', 'pilot_lines_many', 'pilot_lines_one', 'pilot_linux_fields',
    'pilot_list_all', 'pilot_list_asleep', 'pilot_list_black', 'pilot_list_empty', 'pilot_list_factor',
    'pilot_list_locked', 'pilot_list_norole', 'pilot_list_off', 'pilot_list_white', 'pilot_list_working',
    'pilot_lists', 'pilot_load_advised', 'pilot_load_now', 'pilot_load_strict', 'pilot_locked_help',
    'pilot_locked_until', 'pilot_login', 'pilot_logs_action', 'pilot_logs_admin', 'pilot_logs_changed',
    'logs_facet_scope', 'logs_scope_personal', 'logs_scope_shared', 'pilot_logs_cut', 'pilot_logs_error', 'pilot_logs_sent', 'pilot_logs_card', 'pilot_logs_article',
    'pilot_logs_clean', 'pilot_logs_clean_changes', 'pilot_logs_clean_help', 'pilot_logs_clean_what_many', 'pilot_logs_clean_what_one',
    'pilot_logs_cleaned_many', 'pilot_logs_cleaned_one', 'pilot_logs_sent_kept', 'pilot_trash_articles', 'pilot_trash_category',
    'pilot_logs_days_help', 'pilot_logs_entry', 'pilot_logs_find', 'pilot_logs_from_to',
    'pilot_logs_kind', 'pilot_logs_more', 'pilot_logs_none', 'pilot_logs_people', 'pilot_logs_refused',
    'pilot_logs_roles_help', 'pilot_logs_seen', 'pilot_logs_shown', 'pilot_logs_today',
    'pilot_logs_who', 'pilot_logs_who_refused', 'pilot_logs_written_many', 'pilot_logs_written_one', 'pilot_logs_yours',
    'pilot_look_again', 'pilot_lose_many', 'pilot_lose_one', 'pilot_lost', 'pilot_lost_changed_many',
    'pilot_lost_changed_one', 'pilot_lost_created_many', 'pilot_lost_created_one', 'pilot_lost_nothing',
    'pilot_mail', 'pilot_mail_box', 'pilot_mail_forget', 'pilot_mail_forgotten', 'pilot_mail_given_up',
    'pilot_mail_google', 'pilot_mail_login', 'pilot_mail_queue', 'pilot_mail_queue_empty',
    'pilot_mail_queue_help', 'pilot_mail_queue_many', 'pilot_mail_queue_one', 'pilot_mail_refused',
    'pilot_mail_saved', 'pilot_mail_sent_many', 'pilot_mail_sent_one', 'pilot_mail_server',
    'pilot_mail_tab_send', 'pilot_mail_tab_texts', 'pilot_mail_test', 'pilot_mail_test_to', 'pilot_mail_trace',
    'pilot_mail_tried', 'pilot_mail_tried_again', 'pilot_mail_way', 'pilot_mailless_many', 'pilot_mailless_one',
    'pilot_make_linked', 'pilot_make_local', 'pilot_managed_by', 'pilot_map', 'pilot_map_best',
    'pilot_map_broken_many', 'pilot_map_broken_one', 'pilot_map_failing', 'pilot_map_free_many',
    'pilot_map_free_one', 'pilot_marked_many', 'pilot_marked_one', 'pilot_marks_all', 'pilot_menu',
    'pilot_menu_count_many', 'pilot_menu_count_one', 'pilot_menu_first_many', 'pilot_menu_first_one',
    'pilot_method_set', 'pilot_methods', 'pilot_menu_good', 'pilot_menu_none', 'pilot_menu_worst', 'pilot_more_columns', 'pilot_more_folders_many',
    'pilot_more_folders_one', 'pilot_moves_nobody', 'pilot_name', 'pilot_names_help', 'pilot_names_hide',
    'pilot_names_show', 'pilot_never', 'pilot_night_none', 'pilot_nights', 'pilot_nights_free',
    'pilot_nights_none', 'pilot_no', 'pilot_no_command', 'pilot_no_folder_found', 'pilot_no_group',
    'pilot_no_role', 'pilot_no_role_yet', 'pilot_nobody', 'pilot_none', 'pilot_not_yourself',
    'pilot_nothing_here', 'pilot_on_account', 'pilot_on_accounts', 'pilot_open_again', 'pilot_open_page',
    'pilot_opens_many', 'pilot_opens_nothing', 'pilot_opens_one', 'pilot_opens_yours', 'pilot_origin',
    'pilot_origin_change', 'pilot_origin_ldap', 'pilot_origin_ldap_help', 'pilot_origin_local',
    'pilot_origin_local_help', 'pilot_origin_oauth2', 'pilot_origin_oauth2_help', 'pilot_origin_sure',
    'pilot_orphans_go', 'pilot_orphans_many', 'pilot_orphans_one', 'pilot_others_api', 'pilot_others_help',
    'pilot_others_leave', 'pilot_others_many', 'pilot_others_none', 'pilot_others_one', 'pilot_out_of',
    'pilot_own', 'pilot_pages', 'pilot_pages_help', 'pilot_paint_help', 'pilot_paint_next', 'pilot_passkey_drop',
    'pilot_passkey_sure', 'pilot_passkey_unused', 'pilot_passkey_used', 'pilot_passkeys', 'pilot_passkeys_none',
    'pilot_password', 'pilot_password_change', 'pilot_password_help', 'pilot_password_sure', 'pilot_past_days',
    'pilot_past_today', 'pilot_past_unknown', 'pilot_past_yesterday', 'pilot_path', 'pilot_path_app',
    'pilot_path_bind', 'pilot_path_claim', 'pilot_path_door', 'pilot_path_empty', 'pilot_path_find',
    'pilot_path_groups_many', 'pilot_path_groups_one', 'pilot_path_host', 'pilot_path_join',
    'pilot_path_joined_none', 'pilot_path_login', 'pilot_path_open', 'pilot_path_role', 'pilot_paused',
    'pilot_paused_held', 'pilot_people_many', 'pilot_people_one', 'pilot_period', 'pilot_period_30',
    'pilot_period_7', 'pilot_period_all', 'pilot_period_custom', 'pilot_person_api', 'pilot_person_factor',
    'pilot_pick', 'pilot_picked_many', 'pilot_picked_one', 'pilot_place', 'pilot_place_access',
    'pilot_place_bucket', 'pilot_place_change', 'pilot_place_fine', 'pilot_place_folder',
    'pilot_place_folder_far', 'pilot_place_folder_local', 'pilot_place_help', 'pilot_place_http',
    'pilot_place_http_help', 'pilot_place_key', 'pilot_place_key_phrase', 'pilot_place_kind',
    'pilot_place_local_directory', 'pilot_place_password', 'pilot_place_port', 'pilot_place_prefix',
    'pilot_place_print', 'pilot_place_print_help', 'pilot_place_region', 'pilot_place_s3',
    'pilot_place_s3_address', 'pilot_place_s3_address_help', 'pilot_place_saved', 'pilot_place_secret',
    'pilot_place_server', 'pilot_place_sftp', 'pilot_place_style', 'pilot_place_style_host',
    'pilot_place_style_path', 'pilot_place_user', 'pilot_place_webdav', 'pilot_place_webdav_address',
    'pilot_place_with', 'pilot_place_with_key', 'pilot_place_with_password', 'pilot_plan_daily',
    'pilot_plan_day', 'pilot_plan_friday', 'pilot_plan_friday_short', 'pilot_plan_hour', 'pilot_plan_hourly',
    'pilot_plan_hourly_at', 'pilot_plan_minute', 'pilot_plan_monday', 'pilot_plan_monday_short',
    'pilot_plan_monthly', 'pilot_plan_never', 'pilot_plan_off', 'pilot_plan_saturday',
    'pilot_plan_saturday_short', 'pilot_plan_short_month', 'pilot_plan_sunday', 'pilot_plan_sunday_short',
    'pilot_plan_thursday', 'pilot_plan_thursday_short', 'pilot_plan_tuesday', 'pilot_plan_tuesday_short',
    'pilot_plan_wednesday', 'pilot_plan_wednesday_short', 'pilot_plan_when', 'pilot_plan_which_day',
    'pilot_proxy_fields', 'pilot_questions', 'pilot_read_groups', 'pilot_recall_many', 'pilot_recall_one',
    'pilot_refused_many',
    'pilot_refused_one', 'pilot_release', 'pilot_removed_role', 'pilot_reopen', 'pilot_replay',
    'pilot_replay_day', 'pilot_replay_pause', 'pilot_report_access_changes', 'pilot_report_access_matrix',
    'pilot_report_classification', 'pilot_report_empty', 'pilot_report_find', 'pilot_report_part',
    'pilot_report_posture_summary',
    'pilot_report_rotation_evidence', 'pilot_report_rotation_overdue', 'pilot_report_rotation_sla',
    'pilot_report_secure_send', 'pilot_reports_off', 'pilot_replaces', 'pilot_replaces_help', 'pilot_restore',
    'pilot_restore_file',
    'pilot_restore_file_help', 'pilot_restore_file_refused', 'pilot_restore_key', 'pilot_restore_key_help',
    'pilot_restore_key_sent', 'pilot_restore_own', 'pilot_restore_this', 'pilot_review_all',
    'pilot_review_all_seen', 'pilot_review_called', 'pilot_review_close', 'pilot_review_comment',
    'pilot_review_drop', 'pilot_review_drop_help', 'pilot_review_drop_title', 'pilot_review_drop_what_many',
    'pilot_review_drop_what_one', 'pilot_review_ended', 'pilot_review_go', 'pilot_review_keep',
    'pilot_review_line', 'pilot_review_name', 'pilot_review_none', 'pilot_review_none_help',
    'pilot_review_people_many', 'pilot_review_people_one', 'pilot_review_question', 'pilot_review_questions',
    'pilot_review_questions_help', 'pilot_review_removed_many', 'pilot_review_removed_none',
    'pilot_review_removed_one', 'pilot_review_rights_many', 'pilot_review_rights_one', 'pilot_review_scope',
    'pilot_review_seen', 'pilot_review_since', 'pilot_review_start', 'pilot_review_start_help',
    'pilot_review_started', 'pilot_review_taken', 'pilot_review_unused', 'pilot_review_using_many',
    'pilot_review_using_one', 'pilot_review_waits_many', 'pilot_review_waits_one', 'pilot_reviews_all',
    'pilot_reviews_off', 'pilot_right', 'pilot_right_nd', 'pilot_right_nd_short', 'pilot_right_ndne',
    'pilot_right_ndne_short', 'pilot_right_ne', 'pilot_right_ne_short', 'pilot_right_none', 'pilot_right_r',
    'pilot_right_r_short', 'pilot_right_w', 'pilot_right_w_short', 'pilot_rights_done',
    'pilot_rights_draft_many', 'pilot_rights_draft_one', 'pilot_rights_empty', 'pilot_role', 'pilot_role_all',
    'pilot_role_created', 'pilot_role_help', 'pilot_role_hide', 'pilot_role_hide_draft', 'pilot_role_level',
    'pilot_role_move', 'pilot_role_root', 'pilot_role_show', 'pilot_roles',
    'pilot_roles_apply_many', 'pilot_roles_apply_one', 'pilot_roles_help', 'pilot_roles_outside',
    'pilot_root',
    'pilot_rule_several_moves_many', 'pilot_rule_several_moves_one', 'pilot_rule_several_nobody',
    'pilot_rule_winner_permissive', 'pilot_rule_winner_restrictive', 'pilot_rules', 'pilot_rules_changed_many',
    'pilot_rules_changed_one', 'pilot_rules_done_many', 'pilot_rules_done_one', 'pilot_run_now', 'pilot_run_one',
    'pilot_run_one_help', 'pilot_save', 'pilot_saved', 'pilot_search_add', 'pilot_search_any', 'pilot_search_begin',
    'pilot_search_columns', 'pilot_search_days', 'pilot_search_drop', 'pilot_search_every', 'pilot_search_field',
    'pilot_search_forget', 'pilot_search_forget_sure', 'pilot_search_gone', 'pilot_search_how', 'pilot_search_keep',
    'pilot_search_kept', 'pilot_search_name', 'pilot_search_new', 'pilot_search_says', 'pilot_search_says_all',
    'pilot_search_subject', 'pilot_search_value', 'pilot_search_way', 'pilot_searches', 'pilot_secret_no_mail',
    'pilot_secret_once',
    'pilot_secret_show', 'pilot_secrets', 'pilot_see_all', 'pilot_see_as', 'pilot_see_as_all', 'pilot_see_less',
    'pilot_see_with_eyes', 'pilot_seen_by_none', 'pilot_seen_many', 'pilot_seen_never', 'pilot_seen_one',
    'pilot_seen_today', 'pilot_setting_duo', 'pilot_setting_google_authentication',
    'pilot_setting_yubico_authentication', 'pilot_settings_all', 'pilot_settings_changed_many',
    'pilot_settings_changed_one', 'pilot_settings_elsewhere', 'pilot_settings_elsewhere_help',
    'pilot_settings_find', 'pilot_settings_find_label', 'pilot_settings_none', 'pilot_settings_saved',
    'pilot_share_address', 'pilot_share_address_help', 'pilot_share_again', 'pilot_share_file',
    'pilot_share_files', 'pilot_share_files_help', 'pilot_share_from', 'pilot_share_from_nobody',
    'pilot_share_life', 'pilot_share_none', 'pilot_share_open', 'pilot_share_open_links_many',
    'pilot_share_open_links_one', 'pilot_share_phrase', 'pilot_share_preview', 'pilot_sign_asleep_many',
    'pilot_sign_asleep_one', 'pilot_sign_factor', 'pilot_sign_locked', 'pilot_sign_norole', 'pilot_sign_off',
    'pilot_sign_trash', 'pilot_sign_working', 'pilot_signed_many', 'pilot_signed_one', 'pilot_someone',
    'pilot_someone_there', 'pilot_sort', 'pilot_spread', 'pilot_spread_done', 'pilot_start_here',
    'pilot_start_is', 'pilot_state_act', 'pilot_state_good', 'pilot_state_watch', 'pilot_step_advised',
    'pilot_step_now', 'pilot_story_add', 'pilot_story_alone', 'pilot_story_draft', 'pilot_story_factor',
    'pilot_story_help', 'pilot_story_locked', 'pilot_story_none', 'pilot_subject_accounts', 'pilot_subject_items',
    'pilot_subject_rights', 'pilot_syslog_fields',
    'pilot_syslog_fields_help', 'pilot_tab_access', 'pilot_tab_activity', 'pilot_tab_leave', 'pilot_tab_signin',
    'pilot_task_forget', 'pilot_task_forgotten', 'pilot_task_last', 'pilot_task_moved', 'pilot_task_no_last',
    'pilot_task_run', 'pilot_tasks_late', 'pilot_text_body', 'pilot_text_insert', 'pilot_text_leave',
    'pilot_text_lose', 'pilot_text_missing', 'pilot_text_own', 'pilot_text_preview',
    'pilot_text_send', 'pilot_text_shared', 'pilot_text_stay', 'pilot_text_subject',
    'pilot_text_tags', 'pilot_text_unsaved', 'pilot_text_write', 'pilot_texts_off', 'pilot_there_expired',
    'pilot_there_gone', 'pilot_there_off', 'pilot_time_after', 'pilot_time_before', 'pilot_time_dates',
    'pilot_time_days', 'pilot_time_show', 'pilot_time_strip', 'pilot_time_year', 'pilot_time_zoom', 'pilot_title',
    'pilot_to', 'pilot_to_blocks', 'pilot_to_change',
    'pilot_to_folders', 'pilot_to_trash', 'pilot_told_api', 'pilot_told_api_off', 'pilot_told_away',
    'pilot_told_factor', 'pilot_told_factor_eased', 'pilot_told_links', 'pilot_told_links_eased',
    'pilot_told_print', 'pilot_told_print_off', 'pilot_told_shown', 'pilot_told_shown_eased',
    'pilot_topic_accounts', 'pilot_topic_accounts_about', 'pilot_topic_api', 'pilot_topic_api_about',
    'pilot_topic_backups', 'pilot_topic_backups_about', 'pilot_topic_blocks', 'pilot_topic_blocks_about',
    'pilot_topic_directories', 'pilot_topic_directories_about', 'pilot_topic_emails', 'pilot_topic_emails_about',
    'pilot_topic_fields', 'pilot_topic_fields_about', 'pilot_topic_health', 'pilot_topic_health_about',
    'pilot_topic_identity', 'pilot_topic_identity_about', 'pilot_topic_import', 'pilot_topic_import_about',
    'pilot_topic_linux', 'pilot_topic_linux_about', 'pilot_topic_logs', 'pilot_topic_logs_about',
    'pilot_topic_people', 'pilot_topic_people_about', 'pilot_topic_proof', 'pilot_topic_proof_about',
    'pilot_topic_reports', 'pilot_topic_reports_about', 'pilot_topic_reviews', 'pilot_topic_reviews_about',
    'pilot_topic_rights', 'pilot_topic_rights_about', 'pilot_topic_rules', 'pilot_topic_rules_about',
    'pilot_topic_secrets', 'pilot_topic_secrets_about', 'pilot_topic_security', 'pilot_topic_security_about',
    'pilot_topic_server', 'pilot_topic_server_about', 'pilot_topic_settings', 'pilot_topic_settings_about',
    'pilot_topic_shape', 'pilot_topic_shape_about', 'pilot_topic_sharing', 'pilot_topic_sharing_about',
    'pilot_topic_signin', 'pilot_topic_signin_about', 'pilot_topic_tasks', 'pilot_topic_tasks_about',
    'pilot_topic_today', 'pilot_topic_trash', 'pilot_topic_trash_about', 'pilot_topic_usage', 'pilot_topic_usage_about', 'pilot_trash_back_many',
    'pilot_usage_open', 'pilot_usage_copy', 'pilot_usage_show', 'pilot_usage_make', 'pilot_usage_n_open_one',
    'pilot_usage_n_open_many', 'pilot_usage_n_copy_one', 'pilot_usage_n_copy_many', 'pilot_usage_n_show_one',
    'pilot_usage_n_show_many', 'pilot_usage_n_make_one', 'pilot_usage_n_make_many', 'pilot_usage_answer_one',
    'pilot_usage_answer_many', 'pilot_usage_answer_none', 'pilot_usage_with_api', 'pilot_usage_without_api',
    'pilot_usage_more', 'pilot_usage_times', 'pilot_usage_less', 'pilot_usage_same', 'pilot_usage_no_before', 'pilot_usage_api',
    'pilot_usage_personals', 'pilot_usage_personal_help', 'pilot_usage_unlogged', 'pilot_usage_items',
    'pilot_usage_items_open', 'pilot_usage_items_copy', 'pilot_usage_items_show', 'pilot_usage_roles_open',
    'pilot_usage_roles_copy', 'pilot_usage_roles_show', 'pilot_usage_roles_make', 'pilot_usage_people_open',
    'pilot_usage_people_copy', 'pilot_usage_people_show', 'pilot_usage_people_make', 'pilot_usage_see_people',
    'pilot_usage_see_roles', 'pilot_usage_open_person', 'pilot_usage_open_role', 'pilot_usage_open_item',
    'pilot_usage_part', 'pilot_usage_detail', 'pilot_usage_counted', 'pilot_usage_number',
    'pilot_trash_back_one', 'pilot_trash_by_on', 'pilot_trash_delay', 'pilot_trash_empty', 'pilot_trash_erase',
    'pilot_trash_erase_help', 'pilot_trash_erase_what_many', 'pilot_trash_erase_what_one',
    'pilot_trash_erased_many', 'pilot_trash_erased_one', 'pilot_trash_find', 'pilot_trash_folders',
    'pilot_trash_gone_many', 'pilot_trash_gone_one',
    'pilot_trash_holds_many', 'pilot_trash_holds_none', 'pilot_trash_holds_one', 'pilot_trash_items',
    'pilot_trash_keep', 'pilot_trash_not_found', 'pilot_trash_older_many', 'pilot_trash_older_one',
    'pilot_trash_on', 'pilot_trash_pick_all', 'pilot_trash_picked_many', 'pilot_trash_picked_one',
    'pilot_trash_restore', 'pilot_trash_restore_many', 'pilot_trash_since_many', 'pilot_trash_since_one',
    'pilot_trash_sort_name', 'pilot_trash_sort_old', 'pilot_trash_sort_recent',
    'pilot_trash_was_in', 'pilot_trash_was_root', 'pilot_trash_who', 'pilot_try', 'pilot_try_entra_help',
    'pilot_try_first',
    'pilot_try_go', 'pilot_try_groups', 'pilot_try_help', 'pilot_try_in', 'pilot_try_login', 'pilot_try_out',
    'pilot_try_password', 'pilot_try_roles', 'pilot_turn_it_on', 'pilot_turn_off', 'pilot_turn_on',
    'pilot_turned_on', 'pilot_undo', 'pilot_undone', 'pilot_undone_done', 'pilot_unknown', 'pilot_unlink',
    'pilot_unlink_sure', 'pilot_unlock', 'pilot_until', 'pilot_use_closed', 'pilot_use_help', 'pilot_use_idle',
    'pilot_use_used', 'pilot_verdict_many', 'pilot_verdict_none',
    'pilot_verdict_one', 'pilot_verdict_start', 'pilot_view_directory', 'pilot_view_people', 'pilot_view_trash',
    'pilot_wait_many', 'pilot_wait_none', 'pilot_wait_one', 'pilot_watch_left_many', 'pilot_watch_left_one',
    'pilot_watch_over', 'pilot_watch_see', 'pilot_watch_start', 'pilot_watch_started',
    'pilot_watch_started_help', 'pilot_watch_stop', 'pilot_way_better', 'pilot_way_flat', 'pilot_way_to_from',
    'pilot_way_to_has', 'pilot_way_to_hasnot', 'pilot_way_to_is', 'pilot_way_to_isnot', 'pilot_way_to_last',
    'pilot_way_to_least', 'pilot_way_to_most', 'pilot_way_to_never', 'pilot_way_to_next', 'pilot_way_to_older',
    'pilot_way_to_until', 'pilot_way_worse',
    'pilot_where_help', 'pilot_words_help', 'pilot_working', 'pilot_working_steps', 'pilot_yes',
    'pilot_solid_strength', 'pilot_solid_short', 'pilot_solid_leaks', 'pilot_solid_breached', 'pilot_solid_safe',
    'pilot_solid_unknown', 'pilot_solid_stale_one', 'pilot_solid_stale_many', 'pilot_solid_unchecked',
    'pilot_senders', 'pilot_senders_help', 'pilot_senders_opened', 'pilot_senders_failed',
    'pilot_senders_disabled', 'pilot_senders_gone', 'pilot_turns', 'pilot_turns_none',
    'pilot_turns_done_one', 'pilot_turns_done_many', 'pilot_turns_failed_one', 'pilot_turns_failed_many',
    'pilot_turns_fine', 'pilot_turns_tries_one', 'pilot_turns_tries_many', 'pilot_turns_causes',
    'pilot_turns_hosts', 'pilot_turns_policies',
    'pilot_seats_old', 'extension_seats_history_legend_seats',
    'extension_seats_history_legend_quota', 'extension_seats_refused_tip',
    'extension_seats_history_no_snapshot', 'extension_seats_history_aria', 'extension_seats_history_help',
    'extension_seats_history_unavailable',
    'pilot_api_tab_access', 'pilot_api_tab_extension', 'pilot_api_tab_phones', 'pilot_origins',
    'pilot_origins_all', 'pilot_origins_some_one', 'pilot_origins_some_many', 'pilot_origins_help',
    'pilot_pick_all', 'pilot_access_open', 'pilot_access_close', 'pilot_may',
    'pilot_may_read', 'pilot_may_create', 'pilot_may_update', 'pilot_may_delete',
    'pilot_may_pin', 'pilot_may_read_short', 'pilot_may_create_short', 'pilot_may_update_short',
    'pilot_may_delete_short', 'pilot_may_pin_short', 'pilot_may_with_pin', 'pilot_may_not',
    'pilot_may_not_yet', 'pilot_may_do_nothing', 'pilot_may_change', 'pilot_may_keep',
    'pilot_may_rights', 'pilot_may_of', 'pilot_may_help', 'pilot_did_rights',
    'pilot_shared', 'pilot_shared_help_on', 'pilot_shared_help_off', 'pilot_shared_rule_off',
    'pilot_shared_refused_privileged', 'pilot_shared_refused_writes', 'pilot_did_shared_on', 'pilot_did_shared_off',
    'pilot_session_cap', 'pilot_session_cap_help', 'pilot_session_cap_none', 'pilot_session_cap_minutes',
    'pilot_did_cap', 'pilot_sessions_open', 'pilot_sessions_none', 'pilot_session_line', 'pilot_session_close',
    'pilot_session_close_sure', 'pilot_did_session_close', 'pilot_signed_from',
    'pilot_server', 'pilot_server_help', 'pilot_server_name', 'pilot_server_no_name',
    'pilot_server_change', 'pilot_server_fixed', 'pilot_server_local', 'pilot_server_key',
    'pilot_server_no_key', 'pilot_server_key_make', 'pilot_server_key_made', 'pilot_server_key_help',
    'pilot_deploy', 'pilot_deploy_help', 'pilot_deploy_api', 'pilot_deploy_api_missing',
    'pilot_deploy_https', 'pilot_deploy_https_missing', 'pilot_deploy_server', 'pilot_deploy_server_missing',
    'pilot_deploy_auto', 'pilot_deploy_auto_missing', 'pilot_deploy_people', 'pilot_deploy_people_missing_one',
    'pilot_deploy_people_missing_many', 'pilot_deploy_people_see', 'pilot_deploy_see', 'pilot_deploy_silent',
    'pilot_deploy_silent_help', 'pilot_deploy_no_address', 'pilot_devices_one', 'pilot_devices_many',
    'pilot_devices_none', 'pilot_devices_none_help', 'pilot_devices_more', 'pilot_device_find',
    'pilot_device_help', 'pilot_device_used', 'pilot_device_never', 'pilot_device_until',
    'pilot_device_forever', 'pilot_device_over', 'pilot_device_soon_one', 'pilot_device_soon_many',
    'pilot_device_remove', 'pilot_device_sure', 'pilot_device_removed', 'pilot_licence_reading',
    'pilot_licence_active_one', 'pilot_licence_active_many', 'pilot_licence_active_help', 'pilot_licence_trial_one', 'pilot_licence_trial_many', 'pilot_licence_trial_help',
    'pilot_licence_over', 'pilot_licence_over_help', 'pilot_licence_write_more', 'pilot_licence_write_closed',
    'pilot_licence_try', 'pilot_licence_try_help', 'pilot_licence_needed', 'pilot_licence_pending',
    'pilot_licence_pending_help', 'pilot_licence_last_mail', 'pilot_licence_no_name', 'pilot_licence_no_key',
    'pilot_licence_unread', 'pilot_licence_unreachable', 'pilot_licence_link_sent', 'pilot_licence_unreachable_help',
    'pilot_licence_nothing_sent', 'pilot_licence_domain', 'pilot_licence_told', 'pilot_licence_sure',
    'pilot_licence_sure_help', 'pilot_licence_qr', 'pilot_licence_link_secret', 'pilot_licence_link_secret_help',
    'pilot_licence_link_blind', 'pilot_licence_refresh', 'pilot_licence_checked', 'pilot_seats_show',
    'pilot_seats_hide', 'pilot_seats_no_refused', 'pilot_seats_refused_one', 'pilot_seats_refused_many',
    'extension_deployment_browser_chromium', 'extension_deployment_file_policy', 'extension_deployment_file_install', 'extension_deployment_language',
    'extension_deployment_language_missing', 'device_pairing_upgrade_needed', 'device_pairing_no_results', 'device_pairing_unnamed',
    'licence_trial_refused_title', 'licence_trial_contact_sales', 'licence_trial_identity_unusable', 'licence_server_key_rotated',
    'licence_trial_fqdn_changed', 'licence_trial_contact_email', 'licence_trial_request_button', 'licence_trial_check_button',
    'licence_trial_resend_button', 'licence_trial_email_domain_warning', 'licence_trial_offline_send_button', 'licence_trial_offline_copy_button',
    'licence_trial_offline_qr_tip', 'licence_trial_error_already_used', 'licence_trial_error_already_licensed', 'licence_trial_error_unauthorized',
    'licence_trial_error_revoked', 'licence_trial_error_unexpected', 'licence_trial_error_disabled', 'licence_trial_error_untrusted',
    'server_answer_error', 'vault_clear_search', 'vault_session_extended', 'vault_try_again',
    'pilot_review_all_yours', 'pilot_review_answers_hide', 'pilot_review_answers_many',
    'pilot_review_answers_one', 'pilot_review_attested', 'pilot_review_keep_only', 'pilot_review_not_yours',
    'pilot_review_revoked', 'pilot_review_start_yours', 'pilot_reviews_closed', 'pilot_reviews_title',
    'pilot_reviews_yours',
    'close', 'pilot_reads_only', 'pilot_trash_left_help', 'pilot_trash_left_many', 'pilot_trash_left_one',
    'pilot_trash_yours', 'pilot_disconnect_effect', 'pilot_disconnect_sure', 'pilot_disconnect_writing', 'pilot_now', 'pilot_now_yours',
    'delete', 'pilot_compare', 'pilot_compare_differ_many', 'pilot_compare_differ_one', 'pilot_compare_first',
    'pilot_compare_same', 'pilot_compare_second', 'pilot_effect_reached', 'pilot_effect_team',
    'pilot_eyes_others_many', 'pilot_eyes_others_one', 'pilot_folder_choose', 'pilot_folder_copied',
    'pilot_folder_copy_do', 'pilot_folder_copy_name', 'pilot_folder_gone', 'pilot_folder_gone_help',
    'pilot_folder_inherits', 'pilot_folder_items_many', 'pilot_folder_items_one', 'pilot_folder_least',
    'pilot_folder_locked', 'pilot_folder_not_renewed', 'pilot_folder_protected', 'pilot_folder_refused_inside',
    'pilot_folder_renewed_many', 'pilot_folder_renewed_one', 'pilot_folder_right', 'pilot_folder_weak_edit',
    'pilot_folder_weak_new', 'pilot_folders_any_depth', 'pilot_folders_any_level', 'pilot_folders_depth',
    'pilot_folders_depth_label', 'pilot_folders_drop_do', 'pilot_folders_drop_empty', 'pilot_folders_drop_items_many',
    'pilot_folders_drop_items_one', 'pilot_folders_drop_many', 'pilot_folders_drop_one', 'pilot_folders_gone_many',
    'pilot_folders_gone_one', 'pilot_folders_level', 'pilot_folders_none', 'pilot_folders_not_found',
    'pilot_folders_picked_many', 'pilot_folders_picked_one', 'pilot_folders_root_only', 'pilot_folders_unpick',
    'pilot_rights_grid', 'pilot_rights_yours', 'pilot_role_copied', 'pilot_role_copied_none', 'pilot_role_copied_part', 'pilot_right_beyond', 'pilot_role_drop_managed_one', 'pilot_role_drop_managed_many', 'pilot_fold_all', 'pilot_unfold_all', 'pilot_now_find', 'pilot_role_drop', 'pilot_role_drop_effect_many',
    'pilot_role_drop_effect_one', 'pilot_role_drop_final', 'pilot_role_drop_keep', 'pilot_role_drop_sure',
    'pilot_role_dropped', 'pilot_role_from', 'pilot_role_from_help', 'pilot_role_from_none', 'pilot_role_held_many',
    'pilot_role_held_none', 'pilot_role_held_one', 'role_allow_security_posture_fix', 'vault_copy_name',
    'vault_folder_color', 'vault_folder_color_custom', 'vault_folder_color_default', 'icon_picker_all', 'icon_picker_brands',
    'icon_picker_no_result', 'icon_picker_search', 'icon_picker_search_placeholder', 'vault_folder_copy', 'vault_folder_copy_help',
    'vault_folder_copy_missing', 'vault_folder_delete', 'vault_folder_same_place', 'vault_folder_with_items',
    'vault_folder_with_subfolders', 'vault_icon', 'vault_icon_choose', 'vault_icon_default',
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
    'view' => $adminV2View,
    'tab' => ($get['page'] ?? '') === 'folders' ? 'folders' : '',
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
    'assets/js/icon-picker.js',
    'plugins/qrcodejs/qrcode.min.js',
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
    <?php foreach (['fontawesome', 'solid', 'regular', 'brands'] as $adminV2Icons) { ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('plugins/fontawesome-free/css/' . $adminV2Icons . '.min.css', $adminV2Public); ?>">
    <?php } ?>
    <link rel="stylesheet" href="<?php echo uiV2AssetUrl('dist/admin.css', $adminV2Public); ?>">
</head>
<body>
    <div id="app" class="isolate"><?php echo uiV2Boot(); ?></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="index.php?page=<?php echo ['accounts' => 'users', 'rights' => 'roles', 'directories' => 'ldap', 'signin' => '2fa', 'api' => 'api', 'health' => 'utilities.health', 'keys' => 'tools', 'tasks' => 'tasks', 'backups' => 'backups', 'emails' => 'emails', 'linux' => 'admin_lapr', 'reviews' => 'reviews', 'reports' => 'reports', 'usage' => 'statistics', 'logs' => 'utilities.logs', 'trash' => 'utilities.deletion', 'sharing' => 'uploads', 'fields' => 'fields', 'identity' => 'options', 'settings' => 'options', 'import' => 'import'][$adminV2View] ?? 'admin'; ?>&amp;ui=classic"><?php echo $adminV2Escape((string) $lang->get('vault_classic_page')); ?></a>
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
