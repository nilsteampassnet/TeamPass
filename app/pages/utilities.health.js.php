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
 * @file      utilities.health.js.php
 * @author    Teampass Community
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;

// Load functions
require_once __DIR__ . '/../sources/main.functions.php';

// init
loadClasses();
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

if ($session->get('key') === null) {
    die('Hacking attempt...');
}

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
// Handle the case
echo $checkUserAccess->caseHandler();
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('utilities.health') === false) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}
?>
<script type="text/javascript">
/* global store, toastr */

var tpHealthReportCache = null;
var tpHealthKey = "<?php echo $session->get('key'); ?>";
var tpFileIntegrityOffset = 0;
var tpFileIntegrityLimit = 100;
var tpFileIntegrityPollTimer = null;


var TP_HEALTH_L10N = {
    status_ok: "<?php echo addslashes($lang->get('health_status_ok')); ?>",
    status_warning: "<?php echo addslashes($lang->get('warning')); ?>",
    status_error: "<?php echo addslashes($lang->get('error')); ?>",
    status_info: "<?php echo addslashes($lang->get('information')); ?>",
    enabled: "<?php echo addslashes($lang->get('enabled')); ?>",
    disabled: "<?php echo addslashes($lang->get('disabled')); ?>",
    generic_error: "<?php echo addslashes($lang->get('error')); ?>",
    no_data: "<?php echo addslashes($lang->get('health_no_data')); ?>",
    not_available: "<?php echo addslashes($lang->get('health_not_available')); ?>",
    seconds: "<?php echo addslashes($lang->get('seconds')); ?>",
    file_integrity_never_run: "<?php echo addslashes($lang->get('health_file_integrity_never_run')); ?>",
    file_integrity_no_result: "<?php echo addslashes($lang->get('health_file_integrity_no_result')); ?>",
    file_integrity_running: "<?php echo addslashes($lang->get('health_file_integrity_running')); ?>",
    file_integrity_stale: "<?php echo addslashes($lang->get('health_file_integrity_stale')); ?>",
    file_integrity_scan_started: "<?php echo addslashes($lang->get('health_file_integrity_scan_started')); ?>",
    file_integrity_scan_failed: "<?php echo addslashes($lang->get('health_file_integrity_scan_failed')); ?>",
    file_integrity_modified: "<?php echo addslashes($lang->get('health_file_integrity_modified')); ?>",
    file_integrity_missing: "<?php echo addslashes($lang->get('health_file_integrity_missing')); ?>",
    file_integrity_unknown: "<?php echo addslashes($lang->get('health_file_integrity_unknown')); ?>",
    file_integrity_legacy: "<?php echo addslashes($lang->get('health_file_integrity_legacy')); ?>",
    file_integrity_development: "<?php echo addslashes($lang->get('health_file_integrity_development')); ?>",
    file_integrity_warnings: "<?php echo addslashes($lang->get('health_file_integrity_warnings')); ?>",
    file_integrity_critical: "<?php echo addslashes($lang->get('health_file_integrity_critical')); ?>",
    file_integrity_no_issues: "<?php echo addslashes($lang->get('health_file_integrity_no_issues')); ?>",
    file_integrity_no_cleanup_commands: "<?php echo addslashes($lang->get('health_file_integrity_no_cleanup_commands')); ?>",
    file_integrity_page: "<?php echo addslashes($lang->get('health_file_integrity_page')); ?>",
    file_integrity_expected_hash: "<?php echo addslashes($lang->get('health_file_integrity_expected_hash')); ?>",
    file_integrity_actual_hash: "<?php echo addslashes($lang->get('health_file_integrity_actual_hash')); ?>",
    file_integrity_reference_missing: "<?php echo addslashes($lang->get('health_file_integrity_reference_missing')); ?>",
    file_integrity_reference_unreadable: "<?php echo addslashes($lang->get('health_file_integrity_reference_unreadable')); ?>",
    file_integrity_report_invalid: "<?php echo addslashes($lang->get('health_file_integrity_report_invalid')); ?>",
    file_integrity_lock_probe_failed: <?php echo json_encode($lang->get('health_file_integrity_lock_probe_failed'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    file_permissions: "<?php echo addslashes($lang->get('health_file_permissions')); ?>",
    file_permissions_unsupported: "<?php echo addslashes($lang->get('health_file_permissions_unsupported')); ?>",
    file_permissions_remediation_unsupported: "<?php echo addslashes($lang->get('health_file_permissions_remediation_unsupported')); ?>",
    file_permissions_no_commands: "<?php echo addslashes($lang->get('health_file_permissions_no_commands')); ?>",
    file_permissions_no_issues: <?php echo json_encode($lang->get('health_file_permissions_no_issues'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    file_permissions_actual_mode: "<?php echo addslashes($lang->get('health_file_permissions_actual_mode')); ?>",
    file_permissions_expected: "<?php echo addslashes($lang->get('health_file_permissions_expected')); ?>",
    file_permissions_affected: "<?php echo addslashes($lang->get('health_file_permissions_affected')); ?>",
    file_permissions_samples: "<?php echo addslashes($lang->get('health_file_permissions_samples')); ?>",
    file_permissions_reason_protected_writable: "<?php echo addslashes($lang->get('health_file_permissions_reason_protected_writable')); ?>",
    file_permissions_reason_protected_web_owned: <?php echo json_encode($lang->get('health_file_permissions_reason_protected_web_owned'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    file_permissions_reason_runtime_not_readable: "<?php echo addslashes($lang->get('health_file_permissions_reason_runtime_not_readable')); ?>",
    file_permissions_reason_runtime_not_writable: "<?php echo addslashes($lang->get('health_file_permissions_reason_runtime_not_writable')); ?>",
    file_permissions_reason_world_writable: "<?php echo addslashes($lang->get('health_file_permissions_reason_world_writable')); ?>",
    file_permissions_reason_runtime_world_accessible: "<?php echo addslashes($lang->get('health_file_permissions_reason_runtime_world_accessible')); ?>",
    file_permissions_reason_attachment_staging_mode: <?php echo json_encode($lang->get('health_file_permissions_reason_attachment_staging_mode'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    file_permissions_reason_attachment_staging_invalid: <?php echo json_encode($lang->get('health_file_permissions_reason_attachment_staging_invalid'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    file_permissions_reason_secret_not_readable: "<?php echo addslashes($lang->get('health_file_permissions_reason_secret_not_readable')); ?>",
    file_permissions_reason_secret_world_accessible: "<?php echo addslashes($lang->get('health_file_permissions_reason_secret_world_accessible')); ?>",
    file_permissions_reason_secret_group_writable: "<?php echo addslashes($lang->get('health_file_permissions_reason_secret_group_writable')); ?>",
    file_permissions_reason_secret_writable: "<?php echo addslashes($lang->get('health_file_permissions_reason_secret_writable')); ?>",
    file_permissions_reason_secret_web_owned: <?php echo json_encode($lang->get('health_file_permissions_reason_secret_web_owned'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    file_permissions_reason_instance_data_world_accessible: "<?php echo addslashes($lang->get('health_file_permissions_reason_instance_data_world_accessible')); ?>",
    file_permissions_reason_protected_not_readable: "<?php echo addslashes($lang->get('health_file_permissions_reason_protected_not_readable')); ?>",
    file_permissions_reason_group_writable: "<?php echo addslashes($lang->get('health_file_permissions_reason_group_writable')); ?>",
    file_permissions_reason_required_path_missing: "<?php echo addslashes($lang->get('health_file_permissions_reason_required_path_missing')); ?>",
    file_permissions_reason_inspection_failed: "<?php echo addslashes($lang->get('health_file_permissions_reason_inspection_failed')); ?>",
    personal: "<?php echo addslashes($lang->get('health_items_personal')); ?>",
    shared: "<?php echo addslashes($lang->get('health_items_shared')); ?>",
    ok: "<?php echo addslashes($lang->get('health_check_ok')); ?>",
    reason_mismatch: "<?php echo addslashes($lang->get('health_reason_mismatch')); ?>",
    reason_missing_seed: "<?php echo addslashes($lang->get('health_reason_missing_seed')); ?>",
    reason_missing_public_key: "<?php echo addslashes($lang->get('health_reason_missing_public_key')); ?>",
    reason_missing_hash: "<?php echo addslashes($lang->get('health_reason_missing_hash')); ?>",
    backup_old_fmt: "<?php echo addslashes($lang->get('health_backup_old_fmt')); ?>",
    backup_meta_orphans_fmt: "<?php echo addslashes($lang->get('health_backup_meta_orphans_fmt')); ?>",
    backup_compatible: "<?php echo addslashes($lang->get('health_backup_compatible')); ?>",
    backup_incompatible: "<?php echo addslashes($lang->get('health_backup_incompatible')); ?>",
    backup_unknown: "<?php echo addslashes($lang->get('health_backup_unknown')); ?>",
    backup_expected_schema_level_fmt: "<?php echo addslashes($lang->get('health_backup_expected_schema_level_fmt')); ?>",
    backup_expected_tp_files_version_fmt: "<?php echo addslashes($lang->get('health_backup_expected_tp_files_version_fmt')); ?>",
    backup_total_files: "<?php echo addslashes($lang->get('health_backup_total_files')); ?>",
    backup_schema_unknown: "<?php echo addslashes($lang->get('health_backup_schema_unknown')); ?>",
    backup_meta_missing: "<?php echo addslashes($lang->get('health_backup_meta_missing')); ?>",
    backup_meta_orphans: "<?php echo addslashes($lang->get('health_backup_meta_orphans')); ?>",
    backup_tp_version_mismatch: "<?php echo addslashes($lang->get('health_backup_tp_version_mismatch')); ?>",
    backup_last_backup: "<?php echo addslashes($lang->get('health_backup_last_backup')); ?>",
    backup_last_compatible_backup: "<?php echo addslashes($lang->get('health_backup_last_compatible_backup')); ?>",
    backup_type_scheduled: "<?php echo addslashes($lang->get('health_backup_scheduled')); ?>",
    backup_type_onthefly: "<?php echo addslashes($lang->get('health_backup_onthefly')); ?>",
    backup_type_externalized: "<?php echo addslashes($lang->get('health_backup_externalized')); ?>",
    aes_v2_items: "<?php echo addslashes($lang->get('aes_v2_migration_items')); ?>",
    aes_v2_fields: "<?php echo addslashes($lang->get('aes_v2_migration_fields')); ?>",
    aes_v2_private_keys: "<?php echo addslashes($lang->get('aes_v2_migration_private_keys')); ?>",
    runtime_scope: "<?php echo addslashes($lang->get('health_runtime_scope')); ?>",
    runtime_web_scope: "<?php echo addslashes($lang->get('health_runtime_web_scope')); ?>",
    memory_source_host: "<?php echo addslashes($lang->get('health_memory_source_host')); ?>",
    memory_source_container: "<?php echo addslashes($lang->get('health_memory_source_container')); ?>",
    excluded_label: "<?php echo addslashes($lang->get('health_excluded_label')); ?>",
    excluded_deleted_users: "<?php echo addslashes($lang->get('health_excluded_deleted_users')); ?>",
    excluded_system_accounts: "<?php echo addslashes($lang->get('health_excluded_system_accounts')); ?>",
    excluded_disabled_users: "<?php echo addslashes($lang->get('health_excluded_disabled_users')); ?>",
    export_filename_default: "<?php echo addslashes($lang->get('health_export_filename')); ?>"
    ,
    corrupted_scan_running: "<?php echo addslashes($lang->get('health_corrupted_scan_running')); ?>",
    corrupted_scan_failed: "<?php echo addslashes($lang->get('health_corrupted_scan_failed')); ?>",
    corrupted_no_result: "<?php echo addslashes($lang->get('health_corrupted_no_result')); ?>",
    corrupted_truncated_note_fmt: "<?php echo addslashes($lang->get('health_corrupted_truncated_note_fmt')); ?>",
    corrupted_script_missing_fmt: "<?php echo addslashes($lang->get('health_corrupted_script_missing_fmt')); ?>",
    corrupted_script_invalid: "<?php echo addslashes($lang->get('health_corrupted_script_invalid')); ?>",
    corrupted_reason_empty_key: "<?php echo addslashes($lang->get('health_corrupted_reason_empty_key')); ?>",
    corrupted_reason_decrypt_failed: "<?php echo addslashes($lang->get('health_corrupted_reason_decrypt_failed')); ?>",
    corrupted_reason_binary_bytes: "<?php echo addslashes($lang->get('health_corrupted_reason_binary_bytes')); ?>",
    corrupted_reason_len_mismatch: "<?php echo addslashes($lang->get('health_corrupted_reason_len_mismatch')); ?>",
    corrupted_reason_exception_fmt: "<?php echo addslashes($lang->get('health_corrupted_reason_exception_fmt')); ?>",

    runtime_log_checking: "<?php echo addslashes($lang->get('health_runtime_log_loading')); ?>",
    runtime_log_failed: "<?php echo addslashes($lang->get('health_runtime_log_failed')); ?>",
    runtime_log_not_found_fmt: "<?php echo addslashes($lang->get('health_runtime_log_not_found_fmt')); ?>",
    runtime_log_not_readable_fmt: "<?php echo addslashes($lang->get('health_runtime_log_not_readable_fmt')); ?>",
    runtime_log_not_configured: "<?php echo addslashes($lang->get('health_log_not_configured')); ?>",
    runtime_log_not_detected: "<?php echo addslashes($lang->get('health_log_not_detected')); ?>",
    runtime_log_invalid_path: "<?php echo addslashes($lang->get('health_log_invalid_path')); ?>",
    runtime_log_not_used: "<?php echo addslashes($lang->get('health_log_not_used')); ?>",
    websocket_log_disabled: "<?php echo addslashes($lang->get('health_websocket_log_disabled')); ?>",
    websocket_log_file_not_writable_fmt: "<?php echo addslashes($lang->get('health_websocket_log_file_not_writable_fmt')); ?>",
    websocket_log_directory_not_writable_fmt: "<?php echo addslashes($lang->get('health_websocket_log_directory_not_writable_fmt')); ?>",
    runtime_log_empty_fmt: "<?php echo addslashes($lang->get('health_runtime_log_empty_fmt')); ?>",
    runtime_log_truncated_fmt: "<?php echo addslashes($lang->get('health_runtime_log_truncated_fmt')); ?>",
    runtime_log_partial: "<?php echo addslashes($lang->get('health_runtime_log_partial')); ?>",
    runtime_log_sources_fmt: "<?php echo addslashes($lang->get('health_runtime_log_sources_fmt')); ?>",
    runtime_log_redacted: "<?php echo addslashes($lang->get('health_runtime_log_redacted')); ?>",
    server_access_log_shared_notice: "<?php echo addslashes($lang->get('health_server_access_log_shared_notice')); ?>",
    server_access_log_manual_notice: "<?php echo addslashes($lang->get('health_server_access_log_manual_notice')); ?>",
    server_access_log_declared_unavailable: "<?php echo addslashes($lang->get('health_server_access_log_declared_unavailable')); ?>",
    runtime_log_fix_hint: "<?php echo addslashes($lang->get('health_runtime_log_fix_hint')); ?>",
    runtime_log_fix_hint_missing: "<?php echo addslashes($lang->get('health_runtime_log_fix_hint_missing')); ?>",
    runtime_logs_context_mode_fmt: "<?php echo addslashes($lang->get('health_runtime_logs_context_mode_fmt')); ?>",
    runtime_logs_context_server_fmt: "<?php echo addslashes($lang->get('health_runtime_logs_context_server_fmt')); ?>",
    logs_mode_auto: "<?php echo addslashes($lang->get('health_logs_mode_auto')); ?>",
    logs_mode_manual: "<?php echo addslashes($lang->get('health_logs_mode_manual')); ?>",
    copied: "<?php echo addslashes($lang->get('copied')); ?>",
    clipboard_error: "<?php echo addslashes($lang->get('clipboard_error')); ?>",
    lapr_module_disabled: "<?php echo addslashes($lang->get('lapr_monitor_module_disabled')); ?>",
    lapr_schema_missing: "<?php echo addslashes($lang->get('lapr_monitor_schema_missing')); ?>",
    lapr_query_failed: "<?php echo addslashes($lang->get('lapr_monitor_query_failed')); ?>",
    lapr_no_accounts: "<?php echo addslashes($lang->get('lapr_monitor_no_accounts')); ?>",
    lapr_action_required: "<?php echo addslashes($lang->get('lapr_monitor_action_required')); ?>",
    lapr_warnings: "<?php echo addslashes($lang->get('lapr_monitor_warnings')); ?>",
    lapr_healthy: "<?php echo addslashes($lang->get('lapr_monitor_healthy')); ?>",
    lapr_no_data: "<?php echo addslashes($lang->get('lapr_monitor_no_data')); ?>",
    lapr_disabled_grant_warning: "<?php echo addslashes($lang->get('lapr_monitor_disabled_grant_warning')); ?>",
    lapr_disabled_grants_warning: "<?php echo addslashes($lang->get('lapr_monitor_disabled_grants_warning')); ?>",
    lapr_state_healthy: "<?php echo addslashes($lang->get('lapr_monitor_state_healthy')); ?>",
    lapr_state_scheduled: "<?php echo addslashes($lang->get('lapr_monitor_state_scheduled')); ?>",
    lapr_state_manual_only: "<?php echo addslashes($lang->get('lapr_monitor_state_manual_only')); ?>",
    lapr_state_retrying: "<?php echo addslashes($lang->get('lapr_monitor_state_retrying')); ?>",
    lapr_state_overdue: "<?php echo addslashes($lang->get('lapr_monitor_state_overdue')); ?>",
    lapr_state_error: "<?php echo addslashes($lang->get('lapr_monitor_state_error')); ?>",
    lapr_state_paused: "<?php echo addslashes($lang->get('lapr_monitor_state_paused')); ?>",
    lapr_state_endpoint_paused: "<?php echo addslashes($lang->get('lapr_monitor_state_endpoint_paused')); ?>",
    lapr_scheduler_next: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_next')); ?>",
    lapr_scheduler_interval: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_interval')); ?>",
    lapr_scheduler_pending: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_pending')); ?>",
    lapr_scheduler_running: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_running')); ?>",
    lapr_scheduler_failed_24h: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_failed_24h')); ?>",
    lapr_endpoint_checks: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks')); ?>",
    lapr_endpoint_check_interval: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_check_interval')); ?>",
    lapr_endpoint_checks_due: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_due')); ?>",
    lapr_endpoint_checks_overdue: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_overdue')); ?>",
    lapr_endpoint_checks_stale: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_stale')); ?>",
    lapr_endpoint_checks_pending: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_pending')); ?>",
    lapr_endpoint_checks_running: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_running')); ?>",
    lapr_endpoint_checks_failed_24h: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_failed_24h')); ?>",
    lapr_endpoint_checks_oldest: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_oldest')); ?>",
    lapr_endpoint_checks_next: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_next')); ?>",
    lapr_endpoint_checks_disabled: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_disabled')); ?>",
    lapr_endpoint_checks_overdue_status: "<?php echo addslashes($lang->get('lapr_monitor_endpoint_checks_overdue_status')); ?>",
    lapr_scheduler_initializing: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_initializing')); ?>",
    lapr_scheduler_disabled_notice: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_disabled_notice')); ?>",
    lapr_scheduler_overdue: "<?php echo addslashes($lang->get('lapr_monitor_scheduler_overdue')); ?>",
    lapr_queue_stalled: "<?php echo addslashes($lang->get('lapr_monitor_queue_stalled')); ?>",
    lapr_worker_failed: "<?php echo addslashes($lang->get('lapr_monitor_worker_failed')); ?>",
    lapr_cron_unhealthy: "<?php echo addslashes($lang->get('lapr_monitor_cron_unhealthy')); ?>",
    lapr_status: "<?php echo addslashes($lang->get('lapr_status')); ?>",
    minutes: "<?php echo addslashes($lang->get('minutes')); ?>",
    lapr_issue_endpoint_inactive: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_inactive')); ?>",
    lapr_issue_endpoint_paused: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_paused')); ?>",
    lapr_issue_endpoint_unreachable: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_unreachable')); ?>",
    lapr_issue_endpoint_error: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_error')); ?>",
    lapr_issue_hostkey_unverified: "<?php echo addslashes($lang->get('lapr_monitor_issue_hostkey_unverified')); ?>",
    lapr_issue_capability_missing: "<?php echo addslashes($lang->get('lapr_monitor_issue_capability_missing')); ?>",
    lapr_issue_duplicate_endpoint: "<?php echo addslashes($lang->get('lapr_monitor_issue_duplicate_endpoint')); ?>",
    lapr_issue_shared_credential: "<?php echo addslashes($lang->get('lapr_monitor_issue_shared_credential')); ?>",
    lapr_issue_shared_password_credential: "<?php echo addslashes($lang->get('lapr_monitor_issue_shared_password_credential')); ?>",
    lapr_issue_duplicate_managed_target: "<?php echo addslashes($lang->get('lapr_monitor_issue_duplicate_managed_target')); ?>",
    lapr_issue_managed_key_credential: "<?php echo addslashes($lang->get('lapr_monitor_issue_managed_key_credential')); ?>",
    lapr_issue_self_managed_endpoint: "<?php echo addslashes($lang->get('lapr_monitor_issue_self_managed_endpoint')); ?>",
    lapr_issue_endpoint_missing: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_missing')); ?>",
    lapr_issue_managed_item_missing: "<?php echo addslashes($lang->get('lapr_monitor_issue_managed_item_missing')); ?>",
    lapr_issue_managed_item_unavailable: "<?php echo addslashes($lang->get('lapr_monitor_issue_managed_item_unavailable')); ?>",
    lapr_issue_credential_missing: "<?php echo addslashes($lang->get('lapr_monitor_issue_credential_missing')); ?>",
    lapr_issue_credential_unavailable: "<?php echo addslashes($lang->get('lapr_monitor_issue_credential_unavailable')); ?>",
    lapr_issue_policy_missing: "<?php echo addslashes($lang->get('lapr_monitor_issue_policy_missing')); ?>",
    lapr_issue_username_mismatch: "<?php echo addslashes($lang->get('lapr_monitor_issue_username_mismatch')); ?>",
    lapr_issue_account_overdue: "<?php echo addslashes($lang->get('lapr_monitor_issue_account_overdue')); ?>",
    lapr_issue_account_error: "<?php echo addslashes($lang->get('lapr_monitor_issue_account_error')); ?>",
    lapr_issue_account_paused: "<?php echo addslashes($lang->get('lapr_monitor_issue_account_paused')); ?>",
    lapr_issue_account_retrying: "<?php echo addslashes($lang->get('lapr_monitor_issue_account_retrying')); ?>",
    lapr_issue_account_manual_only: "<?php echo addslashes($lang->get('lapr_monitor_issue_account_manual_only')); ?>",
    lapr_issue_worker_failed: "<?php echo addslashes($lang->get('lapr_monitor_issue_worker_failed')); ?>",
    lapr_issue_scheduler_unhealthy: "<?php echo addslashes($lang->get('lapr_monitor_issue_scheduler_unhealthy')); ?>",
    lapr_issue_cron_unhealthy: "<?php echo addslashes($lang->get('lapr_monitor_issue_cron_unhealthy')); ?>",
    lapr_issue_endpoint_check_worker_failed: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_check_worker_failed')); ?>",
    lapr_issue_endpoint_check_queue_stalled: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_check_queue_stalled')); ?>",
    lapr_issue_endpoint_checks_overdue: "<?php echo addslashes($lang->get('lapr_monitor_issue_endpoint_checks_overdue')); ?>",
    lapr_failure_connectivity: "<?php echo addslashes($lang->get('lapr_monitor_failure_connectivity')); ?>",
    lapr_failure_authentication: "<?php echo addslashes($lang->get('lapr_monitor_failure_authentication')); ?>",
    lapr_failure_hostkey: "<?php echo addslashes($lang->get('lapr_monitor_failure_hostkey')); ?>",
    lapr_failure_password_change: "<?php echo addslashes($lang->get('lapr_monitor_failure_password_change')); ?>",
    lapr_failure_synchronization: "<?php echo addslashes($lang->get('lapr_monitor_failure_synchronization')); ?>",
    lapr_failure_password_generation: "<?php echo addslashes($lang->get('lapr_monitor_failure_password_generation')); ?>",
    lapr_failure_encryption: "<?php echo addslashes($lang->get('lapr_monitor_failure_encryption')); ?>",
    lapr_failure_configuration: "<?php echo addslashes($lang->get('lapr_monitor_failure_configuration')); ?>",
    lapr_failure_other: "<?php echo addslashes($lang->get('lapr_monitor_failure_other')); ?>",
    lapr_trigger_manual: "<?php echo addslashes($lang->get('lapr_trigger_manual')); ?>",
    lapr_trigger_scheduler: "<?php echo addslashes($lang->get('lapr_trigger_scheduler')); ?>",
    lapr_trigger_enroll: "<?php echo addslashes($lang->get('lapr_trigger_enroll')); ?>"

};

$(document).ready(function() {
    if (window.location.hash === '#health-file-integrity') {
        $('#tab-health-file-integrity').tab('show');
    }

    $('#health-refresh-btn').on('click', function() {
        tpLoadHealthReport();
    });

    $('#health-export-btn').on('click', function() {
        tpDownloadReportJson();
    });

    $('#health-corrupted-items-scan-btn').on('click', function() {
        tpScanCorruptedItems();
    });

    $('#health-corrupted-items-show-btn').on('click', function() {
        tpShowCorruptedItemsList();
    });

    $('#health-file-integrity-scan-btn').on('click', function() {
        tpStartFileIntegrityScan();
    });

    $('#health-file-integrity-category').on('change', function() {
        tpFileIntegrityOffset = 0;
        tpLoadFileIntegrityIssues();
    });

    $('#health-file-integrity-prev').on('click', function() {
        tpFileIntegrityOffset = Math.max(0, tpFileIntegrityOffset - tpFileIntegrityLimit);
        tpLoadFileIntegrityIssues();
    });

    $('#health-file-integrity-next').on('click', function() {
        tpFileIntegrityOffset += tpFileIntegrityLimit;
        tpLoadFileIntegrityIssues();
    });

    $('#health-file-integrity-cleanup-copy-btn').on('click', function() {
        tpCopyHealthCommandBlock('health-file-integrity-cleanup-command');
    });

    $('#health-file-permissions-copy-btn').on('click', function() {
        tpCopyHealthCommandBlock('health-file-permissions-command');
    });

    $('#health-runtime-logs-check-btn').on('click', function() {
        tpCheckRuntimeLogs();
    });

    $('#health-server-log-copy-btn').on('click', function() {
        tpCopyRuntimeLogToClipboard('server');
    });

    $('#health-server-access-log-copy-btn').on('click', function() {
        tpCopyRuntimeLogToClipboard('server_access');
    });

    $('#health-teampass-log-copy-btn').on('click', function() {
        tpCopyRuntimeLogToClipboard('teampass');
    });

    $('#health-php-fpm-log-copy-btn').on('click', function() {
        tpCopyRuntimeLogToClipboard('php-fpm');
    });

    $('#health-websocket-log-copy-btn').on('click', function() {
        tpCopyRuntimeLogToClipboard('websocket');
    });

    tpLoadHealthReport();
});

function tpLoadHealthReport() {
    $('#health-export-btn').prop('disabled', true);
    $('#health-loading-row').show();

    $.post(
        'sources/utilities.queries.php',
        {
            type: 'get_health_report',
            data: prepareExchangedData(JSON.stringify({}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            $('#health-loading-row').hide();

            data = prepareExchangedData(data, 'decode', tpHealthKey);

            if (data && data.error) {
                toastr.error(data.message || TP_HEALTH_L10N.generic_error);
                return;
            }

            if (!data || !data.report) {
                toastr.error(TP_HEALTH_L10N.no_data);
                return;
            }

            tpHealthReportCache = data.report;
            $('#health-export-btn').prop('disabled', false);

            tpRenderHealthReport(tpHealthReportCache);
        }
    ).fail(function() {
        $('#health-loading-row').hide();
        toastr.error(TP_HEALTH_L10N.generic_error);
    });
}

function tpRenderHealthReport(report) {
    if (!report) {
        return;
    }

    $('#health-generated-at').text('(' + (report.generated_at_human || '') + ')');

    tpRenderOverview(report);
    tpRenderSystem(report);
    tpRenderFileIntegrity(report);
    tpRenderDatabase(report);
    tpRenderCrypto(report);
    tpRenderBackups(report);
    tpRenderLapr(report);
    tpRenderLogs(report);
}

function tpEscapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function tpStatusToBadge(status) {
    var s = (status || 'info').toLowerCase();
    if (s === 'success') return '<span class="badge badge-success">' + tpEscapeHtml(TP_HEALTH_L10N.status_ok) + '</span>';
    if (s === 'warning') return '<span class="badge badge-warning">' + tpEscapeHtml(TP_HEALTH_L10N.status_warning) + '</span>';
    if (s === 'danger') return '<span class="badge badge-danger">' + tpEscapeHtml(TP_HEALTH_L10N.status_error) + '</span>';
    return '<span class="badge badge-info">' + tpEscapeHtml(TP_HEALTH_L10N.status_info) + '</span>';
}

function tpSetProgressBar($bar, percent) {
    var p = Math.max(0, Math.min(100, Number(percent || 0)));
    $bar.css('width', p + '%');
    $bar.attr('aria-valuenow', p);
}

function tpRenderOverview(report) {
    // Encryption
    var enc = report.overview && report.overview.encryption ? report.overview.encryption : null;
    $('#health-encryption-status').html(tpStatusToBadge(enc ? enc.status : 'info'));

    // Sessions
    var sess = report.overview && report.overview.sessions ? report.overview.sessions.count : 0;
    $('#health-sessions-count').text(Number(sess || 0));

    // Cron
    var cron = report.overview && report.overview.cron ? report.overview.cron : null;
    $('#health-cron-status').html(tpStatusToBadge(cron ? cron.status : 'info'));

    // File integrity
    var fileIntegrity = report.overview && report.overview.file_integrity ? report.overview.file_integrity : {};
    $('#health-file-integrity-overview-status').html(tpFileIntegrityStatusBadge(fileIntegrity));

    // Migration progress
    var mig = report.overview && report.overview.migration ? report.overview.migration : null;
    if (mig && mig.users) {
                var usersTxt = (mig.users.percent_migrated || 0) + '% (' + (mig.users.migrated || 0) + '/' + (mig.users.total || 0) + ')';
        var excl = mig.users.excluded || {};
        var exclParts = [];
        if (Number(excl.system || 0) > 0) {
            exclParts.push(TP_HEALTH_L10N.excluded_system_accounts + ' ' + Number(excl.system || 0));
        }
        if (Number(excl.deleted || 0) > 0) {
            exclParts.push(TP_HEALTH_L10N.excluded_deleted_users + ' ' + Number(excl.deleted || 0));
        }
        if (Number(excl.disabled || 0) > 0) {
            exclParts.push(TP_HEALTH_L10N.excluded_disabled_users + ' ' + Number(excl.disabled || 0));
        }
        if (exclParts.length) {
            usersTxt += ' • ' + TP_HEALTH_L10N.excluded_label + ': ' + exclParts.join(' • ');
        }
        $('#health-migration-users-text').text(tpEscapeHtml(usersTxt));
        tpSetProgressBar($('#health-migration-users-bar'), mig.users.percent_migrated || 0);
    } else {
        $('#health-migration-users-text').text(TP_HEALTH_L10N.no_data);
        tpSetProgressBar($('#health-migration-users-bar'), 0);
    }

    if (mig && mig.sharekeys_items) {
        $('#health-migration-sharekeys-text').text(tpEscapeHtml((mig.sharekeys_items.percent_v3 || 0) + '% (' + (mig.sharekeys_items.v3 || 0) + '/' + (mig.sharekeys_items.total || 0) + ')'));
        tpSetProgressBar($('#health-migration-sharekeys-bar'), mig.sharekeys_items.percent_v3 || 0);
    } else {
        $('#health-migration-sharekeys-text').text(TP_HEALTH_L10N.no_data);
        tpSetProgressBar($('#health-migration-sharekeys-bar'), 0);
    }

    if (mig && mig.personal_items) {
        $('#health-migration-personal-text').text(tpEscapeHtml((mig.personal_items.percent_migrated || 0) + '% (' + (mig.personal_items.migrated || 0) + '/' + (mig.personal_items.total || 0) + ')'));
        tpSetProgressBar($('#health-migration-personal-bar'), mig.personal_items.percent_migrated || 0);
    } else {
        $('#health-migration-personal-text').text(TP_HEALTH_L10N.no_data);
        tpSetProgressBar($('#health-migration-personal-bar'), 0);
    }

    var aesOverview = mig && mig.aes_v2 ? mig.aes_v2.overall : null;
    if (aesOverview && aesOverview.applicable) {
        $('#health-migration-aes-v2-text').text(
            (aesOverview.percent || 0) + '% (' + (aesOverview.v2 || 0) + '/' + (aesOverview.total || 0) + ')'
        );
        tpSetProgressBar($('#health-migration-aes-v2-bar'), aesOverview.percent || 0);
    } else {
        $('#health-migration-aes-v2-text').text(TP_HEALTH_L10N.not_available);
        tpSetProgressBar($('#health-migration-aes-v2-bar'), 0);
    }

    // Findings
    var find = report.overview && report.overview.findings ? report.overview.findings : {};
    $('#health-orphans-total').text(Number(find.sharekeys_orphans_total || 0));

    var integrityIssues = (Number(find.integrity_missing || 0) + Number(find.integrity_mismatch || 0));
    $('#health-integrity-issues').text(integrityIssues);

    $('#health-inconsistent-users').text(Number(find.inconsistent_users || 0));

    var corrupted = report.crypto && report.crypto.corrupted_items ? report.crypto.corrupted_items : {};
    $('#health-overview-corrupted-items').text(Number(corrupted.count || 0));

    $('#health-backup-status').html(tpStatusToBadge(find.backup_status || 'info'));

    var lapr = report.lapr || {};
    $('#health-lapr-overview-status').html(tpStatusToBadge(lapr.overall ? lapr.overall.status : 'info'));
    if (lapr.accounts && Number(lapr.accounts.total || 0) > 0) {
        $('#health-lapr-overview-detail').text(
            Number(lapr.accounts.compliant || 0) + '/' + Number(lapr.accounts.total || 0)
        );
    } else {
        $('#health-lapr-overview-detail').text('');
    }

    $('#health-findings-details').text('');
}

function tpRenderLapr(report) {
    var lapr = report && report.lapr ? report.lapr : {};
    var overall = lapr.overall || {};
    var endpoints = lapr.endpoints || {};
    var accounts = lapr.accounts || {};
    var operators = lapr.operators || {};
    var scheduler = lapr.scheduler || {};
    var endpointChecks = lapr.endpoint_checks || {};
    var reasonText = tpLaprReasonText(overall.reason || '');

    if (lapr.enabled === false) {
        $('#health-lapr-status').html(tpStatusToBadge('info'));
        $('#health-lapr-endpoints,#health-lapr-accounts,#health-lapr-operators').text('—');
        $('#health-lapr-scheduler').html(tpStatusToBadge('info'));
        $('#health-lapr-disabled-grants').hide().text('');
        $('#health-lapr-availability')
            .removeClass('alert-warning alert-danger')
            .addClass('alert-info')
            .text(TP_HEALTH_L10N.lapr_module_disabled)
            .show();
        $('#health-lapr-account-states').html(
            '<tr><td colspan="2" class="text-center text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.lapr_module_disabled) + '</td></tr>'
        );
        $('#health-lapr-scheduler-details').html(
            tpLaprDetailRow(TP_HEALTH_L10N.lapr_status, TP_HEALTH_L10N.lapr_module_disabled)
        );
        $('#health-lapr-action-items').html(
            '<tr><td colspan="4" class="text-center text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.lapr_module_disabled) + '</td></tr>'
        );
        $('#health-lapr-recent-failures').html(
            '<tr><td colspan="5" class="text-center text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.lapr_module_disabled) + '</td></tr>'
        );
        return;
    }

    $('#health-lapr-status').html(tpStatusToBadge(overall.status || 'info'));
    $('#health-lapr-endpoints').text(Number(endpoints.active || 0) + '/' + Number(endpoints.total || 0));
    $('#health-lapr-accounts').text(Number(accounts.compliant || 0) + '/' + Number(accounts.total || 0));
    $('#health-lapr-operators').text(Number(operators.active || 0));
    $('#health-lapr-scheduler').html(tpStatusToBadge(tpLaprWorstStatus(
        scheduler.status || 'info',
        endpointChecks.status || 'info'
    )));

    var disabledGrants = Number(operators.disabled_grants || 0);
    $('#health-lapr-disabled-grants')
        .text((disabledGrants === 1
            ? TP_HEALTH_L10N.lapr_disabled_grant_warning
            : TP_HEALTH_L10N.lapr_disabled_grants_warning.replace('{count}', disabledGrants)))
        .toggle(disabledGrants > 0);

    var $availability = $('#health-lapr-availability');
    if (!lapr.available || !lapr.enabled || lapr.error) {
        $availability
            .removeClass('alert-info alert-warning alert-danger')
            .addClass(lapr.error || (lapr.enabled && !lapr.available) ? 'alert-danger' : 'alert-info')
            .text(reasonText || TP_HEALTH_L10N.lapr_no_data)
            .show();
    } else if (reasonText && overall.reason !== 'healthy') {
        $availability.removeClass('alert-info alert-danger').addClass('alert-warning').text(reasonText).show();
    } else if (!scheduler.enabled) {
        $availability
            .removeClass('alert-warning alert-danger')
            .addClass('alert-info')
            .text(TP_HEALTH_L10N.lapr_scheduler_disabled_notice)
            .show();
    } else {
        $availability.hide().text('');
    }

    var stateLabels = {
        healthy: TP_HEALTH_L10N.lapr_state_healthy,
        scheduled: TP_HEALTH_L10N.lapr_state_scheduled,
        manual_only: TP_HEALTH_L10N.lapr_state_manual_only,
        retrying: TP_HEALTH_L10N.lapr_state_retrying,
        overdue: TP_HEALTH_L10N.lapr_state_overdue,
        error: TP_HEALTH_L10N.lapr_state_error,
        paused: TP_HEALTH_L10N.lapr_state_paused,
        endpoint_paused: TP_HEALTH_L10N.lapr_state_endpoint_paused
    };
    var stateRows = '';
    $.each(['healthy', 'scheduled', 'manual_only', 'retrying', 'overdue', 'error', 'paused', 'endpoint_paused'], function(_, state) {
        stateRows += '<tr><th>' + tpEscapeHtml(stateLabels[state]) + '</th>' +
            '<td class="text-right">' + Number(accounts[state] || 0) + '</td></tr>';
    });
    $('#health-lapr-account-states').html(stateRows);

    var schedulerRows = '';
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_status, tpLaprSchedulerReasonText(scheduler.reason || ''));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.enabled, scheduler.enabled ? TP_HEALTH_L10N.enabled : TP_HEALTH_L10N.disabled);
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_scheduler_next, tpLaprFormatTimestamp(scheduler.next_run_at));
    schedulerRows += tpLaprDetailRow(
        TP_HEALTH_L10N.lapr_scheduler_interval,
        Number(scheduler.interval_minutes || 0) + ' ' + TP_HEALTH_L10N.minutes
    );
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_scheduler_pending, Number(scheduler.pending || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_scheduler_running, Number(scheduler.running || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_scheduler_failed_24h, Number(scheduler.failed_24h || 0));
    schedulerRows += '<tr class="table-active"><th colspan="2">' + tpEscapeHtml(TP_HEALTH_L10N.lapr_endpoint_checks) + '</th></tr>';
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_status, tpLaprEndpointChecksReasonText(endpointChecks.reason || ''));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.enabled, endpointChecks.enabled ? TP_HEALTH_L10N.enabled : TP_HEALTH_L10N.disabled);
    schedulerRows += tpLaprDetailRow(
        TP_HEALTH_L10N.lapr_endpoint_check_interval,
        Number(endpointChecks.interval_minutes || 0) + ' ' + TP_HEALTH_L10N.minutes
    );
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_due, Number(endpointChecks.due || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_overdue, Number(endpointChecks.overdue || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_stale, Number(endpointChecks.stale || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_pending, Number(endpointChecks.pending || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_running, Number(endpointChecks.running || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_failed_24h, Number(endpointChecks.failed_24h || 0));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_oldest, tpLaprFormatTimestamp(endpointChecks.oldest_last_check_at));
    schedulerRows += tpLaprDetailRow(TP_HEALTH_L10N.lapr_endpoint_checks_next, tpLaprFormatTimestamp(endpointChecks.next_check_at));
    $('#health-lapr-scheduler-details').html(schedulerRows);

    var actionRows = '';
    var actionItems = Array.isArray(lapr.action_items) ? lapr.action_items : [];
    if (actionItems.length === 0) {
        actionRows = '<tr><td colspan="4" class="text-center text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.lapr_healthy) + '</td></tr>';
    } else {
        $.each(actionItems, function(_, issue) {
            actionRows += '<tr>' +
                '<td>' + tpStatusToBadge(issue.severity || 'info') + '</td>' +
                '<td>' + tpEscapeHtml(issue.endpoint_label || '-') + '</td>' +
                '<td>' + tpEscapeHtml(issue.username || '-') + '</td>' +
                '<td>' + tpEscapeHtml(tpLaprIssueText(issue.code || '')) + '</td>' +
                '</tr>';
        });
    }
    $('#health-lapr-action-items').html(actionRows);

    var failureRows = '';
    var recentFailures = Array.isArray(lapr.recent_failures) ? lapr.recent_failures : [];
    if (recentFailures.length === 0) {
        failureRows = '<tr><td colspan="5" class="text-center text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>';
    } else {
        $.each(recentFailures, function(_, failure) {
            var cause = tpLaprFailureText(failure.category || 'other');
            if (failure.error_code) {
                cause += ' (' + failure.error_code + ')';
            }
            failureRows += '<tr>' +
                '<td>' + tpEscapeHtml(tpLaprFormatTimestamp(failure.created_at)) + '</td>' +
                '<td>' + tpEscapeHtml(failure.endpoint_label || '-') + '</td>' +
                '<td>' + tpEscapeHtml(failure.username || '-') + '</td>' +
                '<td>' + tpEscapeHtml(cause) + '</td>' +
                '<td>' + tpEscapeHtml(tpLaprTriggerText(failure.trigger || '')) + '</td>' +
                '</tr>';
        });
    }
    $('#health-lapr-recent-failures').html(failureRows);
}

function tpLaprDetailRow(label, value) {
    return '<tr><th>' + tpEscapeHtml(label) + '</th><td class="text-right">' + tpEscapeHtml(value) + '</td></tr>';
}

function tpLaprWorstStatus(first, second) {
    var rank = { info: 0, success: 1, warning: 2, danger: 3 };
    return (rank[second] || 0) > (rank[first] || 0) ? second : first;
}

function tpLaprReasonText(reason) {
    var reasons = {
        module_disabled: TP_HEALTH_L10N.lapr_module_disabled,
        schema_missing: TP_HEALTH_L10N.lapr_schema_missing,
        query_failed: TP_HEALTH_L10N.lapr_query_failed,
        no_accounts: TP_HEALTH_L10N.lapr_no_accounts,
        action_required: TP_HEALTH_L10N.lapr_action_required,
        warnings: TP_HEALTH_L10N.lapr_warnings,
        healthy: TP_HEALTH_L10N.lapr_healthy,
        scheduler_disabled: TP_HEALTH_L10N.lapr_scheduler_disabled_notice,
        scheduler_initializing: TP_HEALTH_L10N.status_info,
        scheduler_overdue: TP_HEALTH_L10N.lapr_action_required,
        queue_stalled: TP_HEALTH_L10N.lapr_action_required,
        worker_failed: TP_HEALTH_L10N.lapr_action_required
    };
    return reasons[reason] || TP_HEALTH_L10N.lapr_no_data;
}

function tpLaprSchedulerReasonText(reason) {
    var reasons = {
        healthy: TP_HEALTH_L10N.lapr_healthy,
        module_disabled: TP_HEALTH_L10N.lapr_module_disabled,
        scheduler_disabled: TP_HEALTH_L10N.lapr_scheduler_disabled_notice,
        scheduler_initializing: TP_HEALTH_L10N.lapr_scheduler_initializing,
        scheduler_overdue: TP_HEALTH_L10N.lapr_scheduler_overdue,
        queue_stalled: TP_HEALTH_L10N.lapr_queue_stalled,
        worker_failed: TP_HEALTH_L10N.lapr_worker_failed,
        cron_unhealthy: TP_HEALTH_L10N.lapr_cron_unhealthy,
        schema_missing: TP_HEALTH_L10N.lapr_schema_missing,
        query_failed: TP_HEALTH_L10N.lapr_query_failed
    };
    return reasons[reason] || TP_HEALTH_L10N.lapr_no_data;
}

function tpLaprEndpointChecksReasonText(reason) {
    var reasons = {
        healthy: TP_HEALTH_L10N.lapr_healthy,
        module_disabled: TP_HEALTH_L10N.lapr_module_disabled,
        checks_disabled: TP_HEALTH_L10N.lapr_endpoint_checks_disabled,
        checks_overdue: TP_HEALTH_L10N.lapr_endpoint_checks_overdue_status,
        queue_stalled: TP_HEALTH_L10N.lapr_queue_stalled,
        worker_failed: TP_HEALTH_L10N.lapr_worker_failed,
        cron_unhealthy: TP_HEALTH_L10N.lapr_cron_unhealthy
    };
    return reasons[reason] || TP_HEALTH_L10N.lapr_no_data;
}

function tpLaprIssueText(code) {
    var issues = {
        endpoint_inactive: TP_HEALTH_L10N.lapr_issue_endpoint_inactive,
        endpoint_paused: TP_HEALTH_L10N.lapr_issue_endpoint_paused,
        endpoint_unreachable: TP_HEALTH_L10N.lapr_issue_endpoint_unreachable,
        endpoint_error: TP_HEALTH_L10N.lapr_issue_endpoint_error,
        hostkey_unverified: TP_HEALTH_L10N.lapr_issue_hostkey_unverified,
        capability_missing: TP_HEALTH_L10N.lapr_issue_capability_missing,
        duplicate_endpoint: TP_HEALTH_L10N.lapr_issue_duplicate_endpoint,
        shared_credential: TP_HEALTH_L10N.lapr_issue_shared_credential,
        shared_password_credential: TP_HEALTH_L10N.lapr_issue_shared_password_credential,
        duplicate_managed_target: TP_HEALTH_L10N.lapr_issue_duplicate_managed_target,
        managed_key_credential: TP_HEALTH_L10N.lapr_issue_managed_key_credential,
        self_managed_endpoint: TP_HEALTH_L10N.lapr_issue_self_managed_endpoint,
        endpoint_missing: TP_HEALTH_L10N.lapr_issue_endpoint_missing,
        managed_item_missing: TP_HEALTH_L10N.lapr_issue_managed_item_missing,
        managed_item_unavailable: TP_HEALTH_L10N.lapr_issue_managed_item_unavailable,
        credential_missing: TP_HEALTH_L10N.lapr_issue_credential_missing,
        credential_unavailable: TP_HEALTH_L10N.lapr_issue_credential_unavailable,
        policy_missing: TP_HEALTH_L10N.lapr_issue_policy_missing,
        username_mismatch: TP_HEALTH_L10N.lapr_issue_username_mismatch,
        account_overdue: TP_HEALTH_L10N.lapr_issue_account_overdue,
        account_error: TP_HEALTH_L10N.lapr_issue_account_error,
        account_paused: TP_HEALTH_L10N.lapr_issue_account_paused,
        account_retrying: TP_HEALTH_L10N.lapr_issue_account_retrying,
        account_manual_only: TP_HEALTH_L10N.lapr_issue_account_manual_only,
        worker_failed: TP_HEALTH_L10N.lapr_issue_worker_failed,
        scheduler_unhealthy: TP_HEALTH_L10N.lapr_issue_scheduler_unhealthy,
        cron_unhealthy: TP_HEALTH_L10N.lapr_issue_cron_unhealthy,
        endpoint_check_worker_failed: TP_HEALTH_L10N.lapr_issue_endpoint_check_worker_failed,
        endpoint_check_queue_stalled: TP_HEALTH_L10N.lapr_issue_endpoint_check_queue_stalled,
        endpoint_checks_overdue: TP_HEALTH_L10N.lapr_issue_endpoint_checks_overdue
    };
    return issues[code] || code;
}

function tpLaprFailureText(category) {
    var categories = {
        connectivity: TP_HEALTH_L10N.lapr_failure_connectivity,
        authentication: TP_HEALTH_L10N.lapr_failure_authentication,
        hostkey: TP_HEALTH_L10N.lapr_failure_hostkey,
        password_change: TP_HEALTH_L10N.lapr_failure_password_change,
        synchronization: TP_HEALTH_L10N.lapr_failure_synchronization,
        password_generation: TP_HEALTH_L10N.lapr_failure_password_generation,
        encryption: TP_HEALTH_L10N.lapr_failure_encryption,
        configuration: TP_HEALTH_L10N.lapr_failure_configuration,
        other: TP_HEALTH_L10N.lapr_failure_other
    };
    return categories[category] || categories.other;
}

function tpLaprTriggerText(trigger) {
    if (trigger === 'manual') return TP_HEALTH_L10N.lapr_trigger_manual;
    if (trigger === 'scheduler') return TP_HEALTH_L10N.lapr_trigger_scheduler;
    if (trigger === 'enroll') return TP_HEALTH_L10N.lapr_trigger_enroll;
    return trigger || '-';
}

function tpLaprFormatTimestamp(value) {
    if (!value) return '-';
    var dateValue = value;
    if (/^\d+$/.test(String(value))) {
        dateValue = Number(value) * 1000;
    } else if (typeof value === 'string' && value.indexOf(' ') > 0) {
        dateValue = value.replace(' ', 'T');
    }
    var date = new Date(dateValue);
    return isNaN(date.getTime()) ? String(value) : date.toLocaleString(navigator.language || undefined);
}

function tpFileIntegrityStatusBadge(summary) {
    var status = String((summary && summary.status) || 'not_run').toLowerCase();
    if (summary && summary.running) {
        status = 'running';
    }
    if (status === 'success') {
        return '<span class="badge badge-success">' + tpEscapeHtml(TP_HEALTH_L10N.status_ok) + '</span>';
    }
    if (status === 'warning') {
        return '<span class="badge badge-warning">' + tpEscapeHtml(TP_HEALTH_L10N.status_warning) + '</span>';
    }
    if (status === 'stale') {
        return '<span class="badge badge-warning">' + tpEscapeHtml(TP_HEALTH_L10N.file_integrity_stale) + '</span>';
    }
    if (status === 'danger' || status === 'error') {
        return '<span class="badge badge-danger">' + tpEscapeHtml(TP_HEALTH_L10N.status_error) + '</span>';
    }
    if (status === 'running') {
        return '<span class="badge badge-info">' + tpEscapeHtml(TP_HEALTH_L10N.file_integrity_running) + '</span>';
    }
    return '<span class="badge badge-secondary">' + tpEscapeHtml(TP_HEALTH_L10N.file_integrity_never_run) + '</span>';
}

function tpRenderFileIntegrity(report) {
    var summary = report.overview && report.overview.file_integrity
        ? report.overview.file_integrity
        : {};
    var counts = summary.counts || {};
    var hasResult = Boolean(summary.has_result);
    var running = Boolean(summary.running);

    $('#health-file-integrity-status').html(tpFileIntegrityStatusBadge(summary));
    $('#health-file-integrity-overview-status').html(tpFileIntegrityStatusBadge(summary));
    var overviewStatus = running ? 'running' : String(summary.status || 'not_run');
    var overviewClass = 'bg-secondary';
    if (overviewStatus === 'success') overviewClass = 'bg-success';
    if (overviewStatus === 'warning' || overviewStatus === 'stale') overviewClass = 'bg-warning';
    if (overviewStatus === 'danger' || overviewStatus === 'error') overviewClass = 'bg-danger';
    if (overviewStatus === 'running') overviewClass = 'bg-info';
    $('#health-file-integrity-overview-box')
        .removeClass('bg-secondary bg-success bg-warning bg-danger bg-info')
        .addClass(overviewClass);
    $('#health-file-integrity-running').toggle(running);
    var lockProbeFailed = Boolean(summary.lock_probe_failed);
    var lastError = '';
    if (lockProbeFailed) {
        lastError = TP_HEALTH_L10N.file_integrity_lock_probe_failed;
    } else if (summary.reference_missing) {
        lastError = TP_HEALTH_L10N.file_integrity_reference_missing;
    } else if (summary.reference_unreadable) {
        lastError = TP_HEALTH_L10N.file_integrity_reference_unreadable;
    } else if (summary.report_invalid) {
        lastError = TP_HEALTH_L10N.file_integrity_report_invalid;
    } else {
        lastError = String(summary.last_error || '');
    }
    $('#health-file-integrity-error')
        .toggle(!running && String(summary.status || '') === 'error' && lastError !== '')
        .text(lastError === '' || lockProbeFailed ? lastError : TP_HEALTH_L10N.file_integrity_scan_failed + ' ' + lastError);
    $('#health-file-integrity-scan-btn').prop('disabled', running);
    $('#health-file-integrity-results').toggle(hasResult);
    $('#health-file-integrity-checked').text(Number(counts.checked || 0));
    $('#health-file-integrity-modified').text(Number(counts.modified || 0));
    $('#health-file-integrity-missing').text(Number(counts.missing || 0));
    $('#health-file-integrity-unknown').text(Number(counts.unknown || 0));
    $('#health-file-integrity-legacy').text(Number(counts.legacy || 0));
    $('#health-file-integrity-development').text(Number(counts.development || 0));
    $('#health-file-integrity-warnings').text(Number(counts.warnings || 0));

    var permissions = summary.permissions || {};
    var permissionCounts = permissions.counts || {};
    var platform = permissions.platform || {};
    var identity = permissions.identity || {};
    var distribution = String(platform.distribution_name || platform.distribution_id || platform.os_family || '-');
    if (platform.distribution_version) {
        distribution += ' ' + String(platform.distribution_version);
    }
    $('#health-file-permissions-checked').text(
        permissions.scan_supported ? Number(permissionCounts.checked || 0) : '-'
    );
    $('#health-file-permissions-issues').text(
        permissions.scan_supported ? Number(permissionCounts.issues || 0) : '-'
    );
    $('#health-file-permissions-distribution').text(distribution);
    $('#health-file-permissions-web-user').text(
        identity.web_user
            ? String(identity.web_user) + (identity.web_group ? ':' + String(identity.web_group) : '')
            : '-'
    );
    var permissionNotice = '';
    if (permissions.has_result === false) {
        permissionNotice = TP_HEALTH_L10N.file_integrity_never_run;
    } else if (permissions.scan_supported === false) {
        permissionNotice = TP_HEALTH_L10N.file_permissions_unsupported;
    } else if (permissions.remediation_supported === false) {
        permissionNotice = TP_HEALTH_L10N.file_permissions_remediation_unsupported;
    }
    $('#health-file-permissions-notice').toggle(permissionNotice !== '').text(permissionNotice);

    $('#health-file-integrity-last-scan').text(
        hasResult && Number(summary.completed_at || 0) > 0
            ? tpLaprFormatTimestamp(summary.completed_at)
            : TP_HEALTH_L10N.file_integrity_never_run
    );
    $('#health-file-integrity-duration').text(
        hasResult
            ? (Number(summary.duration_ms || 0) / 1000).toFixed(2) + ' ' + TP_HEALTH_L10N.seconds
            : '-'
    );

    if (hasResult) {
        tpLoadFileIntegrityIssues();
    }
    if (running) {
        tpScheduleFileIntegrityPoll();
    } else if (tpFileIntegrityPollTimer !== null) {
        clearTimeout(tpFileIntegrityPollTimer);
        tpFileIntegrityPollTimer = null;
    }
}

function tpStartFileIntegrityScan() {
    var $button = $('#health-file-integrity-scan-btn');
    $button.prop('disabled', true);
    $('#health-file-integrity-running').show();

    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_start_file_integrity_scan',
            data: prepareExchangedData(JSON.stringify({}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            try {
                data = prepareExchangedData(data, 'decode', tpHealthKey);
            } catch (e) {
                $button.prop('disabled', false);
                $('#health-file-integrity-running').hide();
                toastr.error(TP_HEALTH_L10N.file_integrity_scan_failed);
                return;
            }
            if (!data || data.error) {
                $button.prop('disabled', false);
                $('#health-file-integrity-running').hide();
                toastr.error((data && data.message) || TP_HEALTH_L10N.file_integrity_scan_failed);
                return;
            }
            tpApplyFileIntegritySummary(data.summary || {});
            toastr.info(TP_HEALTH_L10N.file_integrity_scan_started);
            tpScheduleFileIntegrityPoll();
        }
    ).fail(function() {
        $button.prop('disabled', false);
        $('#health-file-integrity-running').hide();
        toastr.error(TP_HEALTH_L10N.file_integrity_scan_failed);
    });
}

function tpApplyFileIntegritySummary(summary) {
    var report = tpHealthReportCache || {overview: {}};
    if (!report.overview) {
        report.overview = {};
    }
    report.overview.file_integrity = summary || {};
    tpHealthReportCache = report;
    tpRenderFileIntegrity(report);
}

function tpScheduleFileIntegrityPoll() {
    if (tpFileIntegrityPollTimer !== null) {
        clearTimeout(tpFileIntegrityPollTimer);
    }
    tpFileIntegrityPollTimer = setTimeout(tpPollFileIntegrityStatus, 2000);
}

function tpPollFileIntegrityStatus() {
    tpFileIntegrityPollTimer = null;
    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_get_file_integrity_status',
            data: prepareExchangedData(JSON.stringify({}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            try {
                data = prepareExchangedData(data, 'decode', tpHealthKey);
            } catch (e) {
                $('#health-file-integrity-scan-btn').prop('disabled', false);
                $('#health-file-integrity-running').hide();
                toastr.error(TP_HEALTH_L10N.file_integrity_scan_failed);
                return;
            }
            if (!data || data.error) {
                $('#health-file-integrity-scan-btn').prop('disabled', false);
                $('#health-file-integrity-running').hide();
                toastr.error((data && data.message) || TP_HEALTH_L10N.file_integrity_scan_failed);
                return;
            }

            tpApplyFileIntegritySummary(data.summary || {});
            if (data.summary && data.summary.running) {
                tpScheduleFileIntegrityPoll();
                return;
            }
            if (String(data.task_status || '') === 'failed') {
                toastr.error(data.task_error || TP_HEALTH_L10N.file_integrity_scan_failed);
                return;
            }
            tpLoadHealthReport();
        }
    ).fail(function() {
        $('#health-file-integrity-scan-btn').prop('disabled', false);
        $('#health-file-integrity-running').hide();
        toastr.error(TP_HEALTH_L10N.file_integrity_scan_failed);
    });
}

function tpFileIntegrityCategoryLabel(category) {
    var labels = {
        modified: TP_HEALTH_L10N.file_integrity_modified,
        missing: TP_HEALTH_L10N.file_integrity_missing,
        unknown: TP_HEALTH_L10N.file_integrity_unknown,
        legacy: TP_HEALTH_L10N.file_integrity_legacy,
        development: TP_HEALTH_L10N.file_integrity_development,
        warnings: TP_HEALTH_L10N.file_integrity_warnings,
        permissions: TP_HEALTH_L10N.file_permissions
    };
    return labels[category] || category;
}

function tpFileIntegrityCategoryBadge(category) {
    var badge = 'secondary';
    if (category === 'modified' || category === 'missing') badge = 'danger';
    if (category === 'unknown' || category === 'legacy' || category === 'warnings') badge = 'warning';
    if (category === 'permissions') badge = 'info';
    return '<span class="badge badge-' + badge + '">' + tpEscapeHtml(tpFileIntegrityCategoryLabel(category)) + '</span>';
}

function tpFileIntegrityIssueDetails(category, item) {
    if (category === 'modified') {
        return tpEscapeHtml(TP_HEALTH_L10N.file_integrity_expected_hash) + ': <code>'
            + tpEscapeHtml(item.expected || '-') + '</code><br>'
            + tpEscapeHtml(TP_HEALTH_L10N.file_integrity_actual_hash) + ': <code>'
            + tpEscapeHtml(item.actual || '-') + '</code>';
    }
    if (category === 'warnings') {
        return tpEscapeHtml(item.message || '-');
    }
    if (category === 'unknown' && item.critical) {
        return '<span class="badge badge-danger">' + tpEscapeHtml(TP_HEALTH_L10N.file_integrity_critical) + '</span>';
    }
    if (category === 'permissions') {
        var reasons = {
            protected_writable: TP_HEALTH_L10N.file_permissions_reason_protected_writable,
            protected_web_owned: TP_HEALTH_L10N.file_permissions_reason_protected_web_owned,
            secret_web_owned: TP_HEALTH_L10N.file_permissions_reason_secret_web_owned,
            runtime_not_readable: TP_HEALTH_L10N.file_permissions_reason_runtime_not_readable,
            runtime_not_writable: TP_HEALTH_L10N.file_permissions_reason_runtime_not_writable,
            world_writable: TP_HEALTH_L10N.file_permissions_reason_world_writable,
            runtime_world_accessible: TP_HEALTH_L10N.file_permissions_reason_runtime_world_accessible,
            attachment_staging_mode: TP_HEALTH_L10N.file_permissions_reason_attachment_staging_mode,
            attachment_staging_invalid: TP_HEALTH_L10N.file_permissions_reason_attachment_staging_invalid,
            secret_not_readable: TP_HEALTH_L10N.file_permissions_reason_secret_not_readable,
            secret_world_accessible: TP_HEALTH_L10N.file_permissions_reason_secret_world_accessible,
            secret_group_writable: TP_HEALTH_L10N.file_permissions_reason_secret_group_writable,
            secret_writable: TP_HEALTH_L10N.file_permissions_reason_secret_writable,
            instance_data_world_accessible: TP_HEALTH_L10N.file_permissions_reason_instance_data_world_accessible,
            protected_not_readable: TP_HEALTH_L10N.file_permissions_reason_protected_not_readable,
            group_writable: TP_HEALTH_L10N.file_permissions_reason_group_writable,
            required_path_missing: TP_HEALTH_L10N.file_permissions_reason_required_path_missing,
            inspection_failed: TP_HEALTH_L10N.file_permissions_reason_inspection_failed
        };
        var severityClass = String(item.severity || '') === 'error' ? 'danger' : 'warning';
        var details = '<span class="badge badge-' + severityClass + '">'
            + tpEscapeHtml(String(item.severity || TP_HEALTH_L10N.status_warning)) + '</span> '
            + tpEscapeHtml(reasons[item.reason] || item.reason || '-');
        details += '<br>' + tpEscapeHtml(TP_HEALTH_L10N.file_permissions_actual_mode) + ': <code>'
            + tpEscapeHtml(item.actual_mode || '-') + '</code>';
        details += '<br>' + tpEscapeHtml(TP_HEALTH_L10N.file_permissions_expected) + ': <code>'
            + tpEscapeHtml(item.expected || '-') + '</code>';
        details += '<br>' + tpEscapeHtml(TP_HEALTH_L10N.file_permissions_affected) + ': '
            + Number(item.affected_count || 1);
        var samples = Array.isArray(item.samples) ? item.samples : [];
        if (Number(item.affected_count || 1) > 1 && samples.length > 0) {
            details += '<br>' + tpEscapeHtml(TP_HEALTH_L10N.file_permissions_samples) + ':<br>';
            details += samples.map(function(sample) {
                return '<code>' + tpEscapeHtml(sample.path || '-') + '</code> ('
                    + tpEscapeHtml(sample.actual_mode || '-') + ')';
            }).join('<br>');
        }
        return details;
    }
    return '-';
}

function tpHealthFormatMessage(template, values) {
    var formatted = String(template || '');
    values.forEach(function(value) {
        formatted = formatted.replace('%s', String(value));
    });
    return formatted;
}

function tpLoadFileIntegrityIssues() {
    var category = String($('#health-file-integrity-category').val() || 'all');
    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_get_file_integrity_issues',
            data: prepareExchangedData(JSON.stringify({
                category: category,
                offset: tpFileIntegrityOffset,
                limit: tpFileIntegrityLimit
            }), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            try {
                data = prepareExchangedData(data, 'decode', tpHealthKey);
            } catch (e) {
                $('#health-file-integrity-list').html(
                    '<tr><td colspan="3" class="text-muted">'
                    + tpEscapeHtml(TP_HEALTH_L10N.generic_error) + '</td></tr>'
                );
                return;
            }
            if (!data || data.error || !data.page) {
                $('#health-file-integrity-list').html(
                    '<tr><td colspan="3" class="text-muted">'
                    + tpEscapeHtml((data && data.message) || TP_HEALTH_L10N.file_integrity_no_result)
                    + '</td></tr>'
                );
                return;
            }

            var page = data.page;
            var rows = '';
            (page.items || []).forEach(function(item) {
                var itemCategory = String(item.category || page.category || category);
                rows += '<tr><td>' + tpFileIntegrityCategoryBadge(itemCategory) + '</td>'
                    + '<td><code>' + tpEscapeHtml(item.path || '-') + '</code></td>'
                    + '<td>' + tpFileIntegrityIssueDetails(itemCategory, item) + '</td></tr>';
            });
            if (!rows) {
                rows = '<tr><td colspan="3" class="text-muted">'
                    + tpEscapeHtml(TP_HEALTH_L10N.file_integrity_no_issues) + '</td></tr>';
            }
            $('#health-file-integrity-list').html(rows);
            var cleanupPlan = Array.isArray(data.cleanup_plan) ? data.cleanup_plan.join('\n') : '';
            $('#health-file-integrity-cleanup-command').text(
                cleanupPlan || TP_HEALTH_L10N.file_integrity_no_cleanup_commands
            );
            $('#health-file-integrity-cleanup-copy-btn').prop('disabled', cleanupPlan === '');
            var permissionsPlan = Array.isArray(data.permissions_plan) ? data.permissions_plan.join('\n') : '';
            var noPermissionsPlanMessage = {
                clean: TP_HEALTH_L10N.file_permissions_no_issues,
                unsupported: TP_HEALTH_L10N.file_permissions_remediation_unsupported,
                scan_unsupported: TP_HEALTH_L10N.file_permissions_unsupported
            }[data.permissions_state] || TP_HEALTH_L10N.file_permissions_no_commands;
            $('#health-file-permissions-command').text(permissionsPlan || noPermissionsPlanMessage);
            $('#health-file-permissions-copy-btn').prop('disabled', permissionsPlan === '');

            var total = Number(page.total || 0);
            var offset = Number(page.offset || 0);
            var shown = (page.items || []).length;
            var first = total > 0 ? offset + 1 : 0;
            var last = offset + shown;
            $('#health-file-integrity-page-info').text(
                tpHealthFormatMessage(TP_HEALTH_L10N.file_integrity_page, [first, last, total])
            );
            $('#health-file-integrity-prev').prop('disabled', offset <= 0);
            $('#health-file-integrity-next').prop('disabled', offset + Number(page.limit || tpFileIntegrityLimit) >= total);
        }
    ).fail(function() {
        $('#health-file-integrity-list').html(
            '<tr><td colspan="3" class="text-muted">'
            + tpEscapeHtml(TP_HEALTH_L10N.generic_error) + '</td></tr>'
        );
    });
}

function tpCopyHealthCommandBlock(elementId) {
    var text = $('#' + elementId).text() || '';
    tpCopyToClipboard(
        text,
        function() { toastr.success(TP_HEALTH_L10N.copied); },
        function() { toastr.error(TP_HEALTH_L10N.clipboard_error || TP_HEALTH_L10N.generic_error); }
    );
}

function tpRenderSystem(report) {
    var sys = report.system || {};
    var cpu = sys.cpu || {};
    var mem = sys.memory || {};
    var disk = sys.disk || [];

    $('#health-cpu-load').text(tpEscapeHtml((cpu.load_1 || 0) + ' / ' + (cpu.load_5 || 0) + ' / ' + (cpu.load_15 || 0)));
    $('#health-cpu-cores').text(tpEscapeHtml((cpu.cores || 0) + ' ' + '<?php echo addslashes($lang->get('health_cpu_cores')); ?>'));

    // Memory
    var memorySource = '';
    if (String(mem.source || '').indexOf('cgroup_') === 0) {
        memorySource = ' • ' + TP_HEALTH_L10N.memory_source_container;
    } else if (mem.source === 'host') {
        memorySource = ' • ' + TP_HEALTH_L10N.memory_source_host;
    }
    $('#health-mem-usage').text(tpEscapeHtml((mem.used_mb || 0) + ' MB / ' + (mem.total_mb || 0) + ' MB (' + (mem.used_percent || 0) + '%)' + memorySource));
    tpSetProgressBar($('#health-mem-bar'), mem.used_percent || 0);

    // Disk summary: show the most constrained filesystem and retain every path.
    if (disk.length > 0) {
        var worstDisk = disk.slice().sort(function(a, b) {
            return Number(b.used_percent || 0) - Number(a.used_percent || 0);
        })[0];
        $('#health-disk-summary').text(tpEscapeHtml((worstDisk.free_gb || 0) + ' GB / ' + (worstDisk.total_gb || 0) + ' GB'));
        var diskDetails = disk.map(function(d) {
            var diskPaths = Array.isArray(d.paths) && d.paths.length ? d.paths.join(', ') : (d.path || '');
            return tpEscapeHtml(diskPaths + ' — ' + (d.free_gb || 0) + ' GB / ' + (d.total_gb || 0) + ' GB (' + (d.used_percent || 0) + '%)');
        });
        $('#health-disk-details').html(diskDetails.join('<br>'));
    } else {
        $('#health-disk-summary').text(TP_HEALTH_L10N.no_data);
        $('#health-disk-details').text('');
    }

    // PHP ini table
    var php = sys.php || {};
    var ini = php.ini || {};
    var $iniBody = $('#health-php-ini');
    $iniBody.empty();

    $iniBody.append('<tr><td>PHP</td><td>' + tpEscapeHtml((php.version || '') + ' (' + (php.sapi || '') + ')') + '</td></tr>');
    if (php.runtime_scope === 'web') {
        $iniBody.append('<tr><td>' + tpEscapeHtml(TP_HEALTH_L10N.runtime_scope) + '</td><td>' + tpEscapeHtml(TP_HEALTH_L10N.runtime_web_scope) + '</td></tr>');
    }

    Object.keys(ini).forEach(function(k) {
        $iniBody.append('<tr><td>' + tpEscapeHtml(k) + '</td><td><code>' + tpEscapeHtml(ini[k]) + '</code></td></tr>');
    });

    // Opcache table
    var op = sys.opcache || {};
    var $opBody = $('#health-opcache');
    $opBody.empty();

    if (!op.enabled) {
        $opBody.append('<tr><td colspan="2">' + tpEscapeHtml('<?php echo addslashes($lang->get('health_opcache_disabled')); ?>') + '</td></tr>');
    } else {
        var cfg = op.configuration || {};
        Object.keys(cfg).forEach(function(k) {
            $opBody.append('<tr><td>' + tpEscapeHtml(k) + '</td><td><code>' + tpEscapeHtml(cfg[k]) + '</code></td></tr>');
        });

        var st = op.status || {};
        Object.keys(st).forEach(function(k) {
            $opBody.append('<tr><td>' + tpEscapeHtml(k) + '</td><td><code>' + tpEscapeHtml(st[k]) + '</code></td></tr>');
        });
    }

    // Teampass settings
    var tp = sys.teampass_settings || {};
    var $tpBody = $('#health-teampass-settings');
    $tpBody.empty();

    Object.keys(tp).forEach(function(k) {
        $tpBody.append('<tr><td>' + tpEscapeHtml(k) + '</td><td><code>' + tpEscapeHtml(tp[k]) + '</code></td></tr>');
    });

    // Checks
    var checks = sys.checks || [];
    var $checks = $('#health-system-checks');
    $checks.empty();

    if (!checks.length) {
        $checks.append('<div class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</div>');
    } else {
        checks.forEach(function(ch) {
            var statusBadge = tpStatusToBadge(ch.status || 'info');
            $checks.append(
                '<div class="callout callout-' + tpEscapeHtml((ch.status || 'info').toLowerCase() === 'danger' ? 'danger' : (ch.status || 'info')) + '">' +
                '<h6>' + statusBadge + ' ' + tpEscapeHtml(ch.title || '') + '</h6>' +
                '<div>' + tpEscapeHtml(ch.text || '') + '</div>' +
                '</div>'
            );
        });
    }
}

function tpRenderDatabase(report) {
    var db = report.database || {};

    $('#health-db-version').text(tpEscapeHtml(db.version || ''));
    $('#health-db-version').attr('title', String(db.version_full || db.version || ''));
    $('#health-db-latency').text(tpEscapeHtml((db.latency_ms || 0) + ' ms'));
    $('#health-db-size').text(tpEscapeHtml((db.size_mb || 0) + ' MB'));

    var tables = db.tables_top || [];
    var $tbody = $('#health-db-tables');
    $tbody.empty();

    if (!tables.length) {
        $tbody.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
        return;
    }

    tables.forEach(function(t) {
        $tbody.append(
            '<tr>' +
            '<td><code>' + tpEscapeHtml(t.name || '') + '</code></td>' +
            '<td>' + tpEscapeHtml(t.rows || 0) + '</td>' +
            '<td>' + tpEscapeHtml((t.size_mb || 0) + ' MB') + '</td>' +
            '<td>' + tpEscapeHtml((t.free_mb || 0) + ' MB') + '</td>' +
            '<td>' + tpEscapeHtml(t.engine || '') + '</td>' +
            '<td>' + tpStatusToBadge(t.status || 'info') + '</td>' +
            '</tr>'
        );
    });

    $('#health-db-note').text('<?php echo addslashes($lang->get('health_db_fragmentation_note')); ?>');
}

function tpRenderCrypto(report) {
    var crypto = report.crypto || {};
    var share = crypto.sharekeys || {};
    var aesV2 = crypto.aes_v2 || {};
    var aesOverall = aesV2.overall || {};

    $('#health-aes-v2-write-status').html(
        '<span class="badge ' + (aesV2.write_enabled ? 'badge-success' : 'badge-secondary') + '">' +
        tpEscapeHtml(aesV2.write_enabled ? TP_HEALTH_L10N.enabled : TP_HEALTH_L10N.disabled) +
        '</span>'
    );
    if (aesOverall.applicable) {
        $('#health-aes-v2-overall-text').text(
            (aesOverall.percent || 0) + '% (' + (aesOverall.v2 || 0) + '/' + (aesOverall.total || 0) + ')'
        );
        tpSetProgressBar($('#health-aes-v2-overall-bar'), aesOverall.percent || 0);
    } else {
        $('#health-aes-v2-overall-text').text(TP_HEALTH_L10N.not_available);
        tpSetProgressBar($('#health-aes-v2-overall-bar'), 0);
    }

    var aesStoreLabels = {
        items: TP_HEALTH_L10N.aes_v2_items,
        fields: TP_HEALTH_L10N.aes_v2_fields,
        private_keys: TP_HEALTH_L10N.aes_v2_private_keys
    };
    var aesStores = aesV2.stores || {};
    var $aesStores = $('#health-aes-v2-stores');
    $aesStores.empty();
    Object.keys(aesStoreLabels).forEach(function(storeKey) {
        var store = aesStores[storeKey] || {};
        var progress = store.applicable
            ? (store.percent || 0) + '% (' + (store.v2 || 0) + '/' + (store.total || 0) + ')'
            : TP_HEALTH_L10N.not_available;
        $aesStores.append(
            '<tr>' +
            '<td>' + tpEscapeHtml(aesStoreLabels[storeKey]) + '</td>' +
            '<td>' + tpEscapeHtml(store.v2 || 0) + '</td>' +
            '<td>' + tpEscapeHtml(store.legacy || 0) + '</td>' +
            '<td>' + tpEscapeHtml(progress) + '</td>' +
            '</tr>'
        );
    });

    // Sharekeys stats
    var stats = share.tables || [];
    var $sk = $('#health-sharekeys-stats');
    $sk.empty();

    if (!stats.length) {
        $sk.append('<tr><td colspan="5" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        stats.forEach(function(s) {
            $sk.append(
                '<tr>' +
                '<td><code>' + tpEscapeHtml(s.table || '') + '</code></td>' +
                '<td>' + tpEscapeHtml(s.total || 0) + '</td>' +
                '<td>' + tpEscapeHtml(s.v1 || 0) + '</td>' +
                '<td>' + tpEscapeHtml(s.v3 || 0) + '</td>' +
                '<td>' + tpEscapeHtml(s.nulls || 0) + '</td>' +
                '</tr>'
            );
        });
    }

    // Items personal/shared
    var persoRaw = share.items_perso || [];
    var agg = { personal: {v1:0,v3:0,total:0}, shared:{v1:0,v3:0,total:0} };
    persoRaw.forEach(function(r) {
        var scope = Number(r.perso || 0) === 1 ? 'personal' : 'shared';
        var v = Number(r.encryption_version || 0);
        var c = Number(r.count || 0);
        if (v === 1) agg[scope].v1 += c;
        if (v === 3) agg[scope].v3 += c;
        agg[scope].total += c;
    });

    var $perso = $('#health-sharekeys-items-perso');
    $perso.empty();
    $perso.append('<tr><td>' + tpEscapeHtml(TP_HEALTH_L10N.personal) + '</td><td>' + agg.personal.v1 + '</td><td>' + agg.personal.v3 + '</td><td>' + agg.personal.total + '</td></tr>');
    $perso.append('<tr><td>' + tpEscapeHtml(TP_HEALTH_L10N.shared) + '</td><td>' + agg.shared.v1 + '</td><td>' + agg.shared.v3 + '</td><td>' + agg.shared.total + '</td></tr>');

    // Orphans
    var orphans = share.orphans || {};
    var $orph = $('#health-sharekeys-orphans');
    $orph.empty();

    var keys = Object.keys(orphans);
    if (!keys.length) {
        $orph.append('<div class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</div>');
    } else {
        keys.forEach(function(k) {
            var o = orphans[k] || {};
            $orph.append(
                '<div class="callout callout-warning">' +
                '<h6><code>' + tpEscapeHtml(k) + '</code></h6>' +
                '<div>' +
                '<?php echo addslashes($lang->get('health_orphans_missing_object')); ?>: <b>' + (o.missing_object === null ? '-' : tpEscapeHtml(o.missing_object)) + '</b> &nbsp; ' +
                '<?php echo addslashes($lang->get('health_orphans_missing_user')); ?>: <b>' + (o.missing_user === null ? '-' : tpEscapeHtml(o.missing_user)) + '</b> &nbsp; ' +
                '<?php echo addslashes($lang->get('health_orphans_inactive_user')); ?>: <b>' + (o.inactive_user === null ? '-' : tpEscapeHtml(o.inactive_user)) + '</b>' +
                '</div>' +
                '</div>'
            );
        });
    }

    // Integrity hash
    var integ = crypto.integrity_hash || {};
    $('#health-integrity-missing').text(Number(integ.missing || 0));
    $('#health-integrity-mismatch').text(Number(integ.mismatch || 0));
    $('#health-integrity-ok').text(Number(integ.ok || 0));

    var $iu = $('#health-integrity-users');
    $iu.empty();
    var iu = integ.users || [];
    if (!iu.length) {
        $iu.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        iu.forEach(function(u) {
            var reason = u.reason || '';
            var reasonText = reason;
            if (reason === 'mismatch') reasonText = TP_HEALTH_L10N.reason_mismatch;
            if (reason === 'missing_seed') reasonText = TP_HEALTH_L10N.reason_missing_seed;
            if (reason === 'missing_public_key') reasonText = TP_HEALTH_L10N.reason_missing_public_key;
            if (reason === 'missing_hash') reasonText = TP_HEALTH_L10N.reason_missing_hash;

            $iu.append(
                '<tr>' +
                '<td>' + tpEscapeHtml(u.id || 0) + '</td>' +
                '<td><code>' + tpEscapeHtml(u.login || '') + '</code></td>' +
                '<td>' + tpEscapeHtml(reasonText) + '</td>' +
                '</tr>'
            );
        });
    }

    if (integ.available === false) {
        $('#health-integrity-note').text('<?php echo addslashes($lang->get('health_integrity_not_available')); ?>');
    } else {
        $('#health-integrity-note').text('');
    }

    // Inconsistent users
    var inconsist = crypto.inconsistent_users || [];
    var $inco = $('#health-inconsistent-users-table');
    $inco.empty();
    if (!inconsist.length) {
        $inco.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        inconsist.forEach(function(u) {
            $inco.append(
                '<tr>' +
                '<td>' + tpEscapeHtml(u.id || 0) + '</td>' +
                '<td><code>' + tpEscapeHtml(u.login || '') + '</code></td>' +
                '<td>' + tpEscapeHtml(u.v1_sharekeys || 0) + '</td>' +
                '</tr>'
            );
        });
    }

    // Indicators (top of tab)
    $('#health-crypto-orphans').text(Number(share.orphans_total || 0));
    $('#health-crypto-integrity-issues').text(Number(integ.missing || 0) + Number(integ.mismatch || 0));
    $('#health-crypto-inconsistent-users').text(Number(inconsist.length || 0));
    // Corrupted items (on-demand scan stored in session)
    var corrupted = crypto.corrupted_items || {};
    $('#health-corrupted-items-count').text(Number(corrupted.count || 0));
    $('#health-corrupted-items-last-scan').text(tpEscapeHtml(corrupted.last_scan_at_human || ''));
    $('#health-corrupted-items-show-btn').prop('disabled', (corrupted.has_result !== true));

    // Note: excluded users (system / deleted / disabled) for coherence with main dashboard
    var note = '';
    var migOv = (report.overview && report.overview.migration) ? report.overview.migration : {};
    if (migOv && migOv.users && migOv.users.excluded) {
        var e = migOv.users.excluded || {};
        var parts = [];
        if (Number(e.system || 0) > 0) {
            parts.push(TP_HEALTH_L10N.excluded_system_accounts + ' ' + Number(e.system || 0));
        }
        if (Number(e.deleted || 0) > 0) {
            parts.push(TP_HEALTH_L10N.excluded_deleted_users + ' ' + Number(e.deleted || 0));
        }
        if (Number(e.disabled || 0) > 0) {
            parts.push(TP_HEALTH_L10N.excluded_disabled_users + ' ' + Number(e.disabled || 0));
        }
        if (parts.length) {
            note = TP_HEALTH_L10N.excluded_label + ': ' + parts.join(' • ');
        }
    }
    $('#health-crypto-note').text(tpEscapeHtml(note));

    var migOverview = (report.overview && report.overview.migration) ? report.overview.migration : {};
    var percentMigrated = 0;

    // Prefer global migration stats (encryption_migration_stats) when available
    if (migOverview.overall && Number(migOverview.overall.total_records || 0) > 0) {
        percentMigrated = Number(migOverview.overall.percent_v3 || 0);
    } else if (migOverview.sharekeys_items && Number(migOverview.sharekeys_items.total || 0) > 0) {
        // Fallback: sharekeys_items distribution is a reliable indicator in all instances
        percentMigrated = Number(migOverview.sharekeys_items.percent_v3 || 0);
    } else if (migOverview.users) {
        // Last fallback: users keys migration
        percentMigrated = Number(migOverview.users.percent_migrated || 0);
    }

    $('#health-crypto-users-migration').text(String(percentMigrated || 0) + '%');


    // User mismatch v3/v1
    var mism = crypto.users_sharekeys_mismatch || {};
    var $v3v1 = $('#health-v3-users-v1');
    var $v1v3 = $('#health-v1-users-v3');
    $v3v1.empty();
    $v1v3.empty();

    var listA = mism.v3_users_with_v1_sharekeys || [];
    var listB = mism.v1_users_with_v3_sharekeys || [];

    if (!listA.length) {
        $v3v1.append('<tr><td colspan="2" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        listA.forEach(function(u) {
            $v3v1.append('<tr><td><code>' + tpEscapeHtml(u.login || '') + '</code></td><td>' + tpEscapeHtml(u.sharekeys || 0) + '</td></tr>');
        });
    }

    if (!listB.length) {
        $v1v3.append('<tr><td colspan="2" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        listB.forEach(function(u) {
            $v1v3.append('<tr><td><code>' + tpEscapeHtml(u.login || '') + '</code></td><td>' + tpEscapeHtml(u.sharekeys || 0) + '</td></tr>');
        });
    }

    $('#health-crypto-note').text('');
}

function tpBackupCompatibilityToBadge(value) {
    var v = (value || 'unknown').toLowerCase();
    if (v === 'compatible') {
        return '<span class="badge badge-success">' + tpEscapeHtml(TP_HEALTH_L10N.backup_compatible) + '</span>';
    }
    if (v === 'incompatible') {
        return '<span class="badge badge-danger">' + tpEscapeHtml(TP_HEALTH_L10N.backup_incompatible) + '</span>';
    }
    return '<span class="badge badge-secondary">' + tpEscapeHtml(TP_HEALTH_L10N.backup_unknown) + '</span>';
}

function tpBackupSchedulerStatusToBadge(rawStatus) {
    var s = (rawStatus || '').toString().toLowerCase();
    var mapped = 'info';

    if (!s) {
        mapped = 'info';
    } else if (s.indexOf('success') !== -1 || s.indexOf('ok') !== -1 || s.indexOf('done') !== -1 || s.indexOf('finish') !== -1 || s.indexOf('complete') !== -1) {
        mapped = 'success';
    } else if (s.indexOf('error') !== -1 || s.indexOf('fail') !== -1) {
        mapped = 'danger';
    } else if (s.indexOf('warn') !== -1) {
        mapped = 'warning';
    } else if (s.indexOf('run') !== -1 || s.indexOf('progress') !== -1) {
        mapped = 'info';
    }

    return tpStatusToBadge(mapped);
}

function tpRenderBackups(report) {
    var b = report.backups || {};
    var dirs = b.directories || {};

    var scheduled = dirs.scheduled || {};
    var onthefly = dirs.onthefly || {};
    var externalized = dirs.externalized || {};

    var schedStats = scheduled.stats || {};
    var flyStats = onthefly.stats || {};
    var extStats = externalized.stats || {};

    // Indicators
    var sCompat = Number(schedStats.compatible || 0);
    var sTotal = Number(schedStats.total_files || 0);
    var fCompat = Number(flyStats.compatible || 0);
    var fTotal = Number(flyStats.total_files || 0);
    var eCompat = Number(extStats.compatible || 0);
    var eTotal = Number(extStats.total_files || 0);

    $('#health-backups-scheduled-compatible').text(String(sCompat) + '/' + String(sTotal));
    $('#health-backups-onthefly-compatible').text(String(fCompat) + '/' + String(fTotal));
    $('#health-backups-externalized-compatible').text(String(eCompat) + '/' + String(eTotal));
    $('#health-backups-anomalies').text(String(Number((b.summary && b.summary.anomalies_total) || 0)));

    // Paths
    $('#health-backup-scheduled-path').text(tpEscapeHtml(scheduled.path || ''));
    $('#health-backup-onthefly-path').text(tpEscapeHtml(onthefly.path || ''));
    $('#health-backup-externalized-path').text(tpEscapeHtml(externalized.path || ''));

    // Scheduler card + "last job" indicator
    var sch = b.scheduler || {};
    $('#health-backups-scheduler-output-dir').text(tpEscapeHtml(sch.output_dir || ''));
    $('#health-backups-scheduler-next-run').text(tpEscapeHtml(sch.next_run_at_human || ''));
    $('#health-backups-scheduler-last-run').text(tpEscapeHtml(sch.last_run_at_human || ''));
    $('#health-backups-scheduler-last-message').text(tpEscapeHtml(sch.last_message || ''));
    $('#health-backups-scheduler-last-completed').text(tpEscapeHtml(sch.last_completed_at_human || ''));
    $('#health-backups-scheduler-note').html(
        tpStatusToBadge(sch.health_status || 'info') + ' ' + tpEscapeHtml(sch.health_text || '')
    );

    var lastStatus = sch.last_status || '';
    if (lastStatus) {
        $('#health-backups-scheduler-last-status').html(tpBackupSchedulerStatusToBadge(lastStatus));
        $('#health-backups-last-job').html(tpBackupSchedulerStatusToBadge(lastStatus));
    } else {
        $('#health-backups-scheduler-last-status').text('');
        $('#health-backups-last-job').text('-');
    }
    $('#health-backups-last-job-at').text(tpEscapeHtml(sch.last_completed_at_human || sch.last_run_at_human || ''));

    // Directories summary table
    var $sum = $('#health-backups-dirs-summary');
    $sum.empty();

    function addRow(label, a, b, c) {
        $sum.append(
            '<tr>' +
            '<td>' + tpEscapeHtml(label) + '</td>' +
            '<td>' + tpEscapeHtml(a) + '</td>' +
            '<td>' + tpEscapeHtml(b) + '</td>' +
            '<td>' + tpEscapeHtml(c) + '</td>' +
            '</tr>'
        );
    }

    addRow(TP_HEALTH_L10N.backup_total_files, Number(schedStats.total_files || 0), Number(flyStats.total_files || 0), Number(extStats.total_files || 0));
    addRow(TP_HEALTH_L10N.backup_compatible, Number(schedStats.compatible || 0), Number(flyStats.compatible || 0), Number(extStats.compatible || 0));
    addRow(TP_HEALTH_L10N.backup_incompatible, Number(schedStats.incompatible || 0), Number(flyStats.incompatible || 0), Number(extStats.incompatible || 0));
    addRow(TP_HEALTH_L10N.backup_unknown, Number(schedStats.unknown_compatibility || 0), Number(flyStats.unknown_compatibility || 0), Number(extStats.unknown_compatibility || 0));
    addRow(TP_HEALTH_L10N.backup_schema_unknown, Number(schedStats.unknown_schema || 0), Number(flyStats.unknown_schema || 0), Number(extStats.unknown_schema || 0));
    addRow(TP_HEALTH_L10N.backup_meta_missing, Number(schedStats.missing_meta || 0), Number(flyStats.missing_meta || 0), Number(extStats.missing_meta || 0));
    addRow(TP_HEALTH_L10N.backup_meta_orphans, Number(schedStats.meta_orphans || 0), Number(flyStats.meta_orphans || 0), Number(extStats.meta_orphans || 0));
    addRow(TP_HEALTH_L10N.backup_tp_version_mismatch, Number(schedStats.tp_version_mismatch || 0), Number(flyStats.tp_version_mismatch || 0), Number(extStats.tp_version_mismatch || 0));
    addRow(TP_HEALTH_L10N.backup_last_backup, tpEscapeHtml(schedStats.last_backup_at_human || ''), tpEscapeHtml(flyStats.last_backup_at_human || ''), tpEscapeHtml(extStats.last_backup_at_human || ''));
    addRow(TP_HEALTH_L10N.backup_last_compatible_backup, tpEscapeHtml(schedStats.last_compatible_backup_at_human || ''), tpEscapeHtml(flyStats.last_compatible_backup_at_human || ''), tpEscapeHtml(extStats.last_compatible_backup_at_human || ''));

    // Directories note (expected schema/version)
    var dirNote = '';
    if (b.expected_schema_level) {
        dirNote += TP_HEALTH_L10N.backup_expected_schema_level_fmt.replace('%s', tpEscapeHtml(b.expected_schema_level));
    }
    if (b.expected_tp_files_version) {
        if (dirNote) dirNote += ' • ';
        dirNote += TP_HEALTH_L10N.backup_expected_tp_files_version_fmt.replace('%s', tpEscapeHtml(b.expected_tp_files_version));
    }
    $('#health-backups-dirs-note').text(dirNote);

    // Directories status (per type)
    var dirsStatusHtml = '';
    function addDirStatusLine(label, dirObj) {
        var sumObj = (dirObj && dirObj.summary) ? dirObj.summary : {};
        if (sumObj && sumObj.text) {
            dirsStatusHtml += '<div>' + tpEscapeHtml(label) + ': ' + tpStatusToBadge(sumObj.status || 'info') + '</div>';
        }
    }
    addDirStatusLine(TP_HEALTH_L10N.backup_type_scheduled, scheduled);
    addDirStatusLine(TP_HEALTH_L10N.backup_type_onthefly, onthefly);
    addDirStatusLine(TP_HEALTH_L10N.backup_type_externalized, externalized);
    $('#health-backups-dirs-status').html(dirsStatusHtml);

    // Key backups (latest + latest compatible)
    var $keyFiles = $('#health-backups-key-files');
    $keyFiles.empty();

    function fileInfoHtml(fileName, dateHuman, sizeMb, comment) {
        if (!fileName) {
            return '<span class="text-muted">-</span>';
        }
        var meta = [];
        if (dateHuman) meta.push(tpEscapeHtml(dateHuman));
        if (sizeMb !== null && sizeMb !== undefined) meta.push(tpEscapeHtml(sizeMb));
        if (comment) meta.push(tpEscapeHtml(comment));

        var html = '<div><code>' + tpEscapeHtml(fileName) + '</code></div>';
        if (meta.length) {
            html += '<div class="small text-muted">' + meta.join(' • ') + '</div>';
        }
        return html;
    }

    function addKeyRow(typeLabel, dirStats) {
        dirStats = dirStats || {};
        var last = fileInfoHtml(dirStats.last_backup_file || '', dirStats.last_backup_at_human || '', dirStats.last_backup_size_mb, dirStats.last_backup_comment || '');
        var lastCompat = fileInfoHtml(dirStats.last_compatible_backup_file || '', dirStats.last_compatible_backup_at_human || '', dirStats.last_compatible_backup_size_mb, dirStats.last_compatible_backup_comment || '');
        $keyFiles.append(
            '<tr>' +
            '<td>' + tpEscapeHtml(typeLabel) + '</td>' +
            '<td>' + last + '</td>' +
            '<td>' + lastCompat + '</td>' +
            '<td>' + tpBackupCompatibilityToBadge(dirStats.last_backup_compatibility || 'unknown') + '</td>' +
            '</tr>'
        );
    }

    addKeyRow(TP_HEALTH_L10N.backup_type_scheduled, schedStats);
    addKeyRow(TP_HEALTH_L10N.backup_type_onthefly, flyStats);
    addKeyRow(TP_HEALTH_L10N.backup_type_externalized, extStats);

    // Note (overall summary + last backup age)
    var noteHtml = '';
    var sumStatus = (b.summary && b.summary.status) ? b.summary.status : 'info';
    var sumText = (b.summary && b.summary.text) ? b.summary.text : '';
    if (sumText) {
        noteHtml += tpStatusToBadge(sumStatus) + ' ' + tpEscapeHtml(sumText);
    }
    if (b.summary && b.summary.last_backup_age_hours !== null && b.summary.last_backup_age_hours !== undefined) {
        var ageTxt = TP_HEALTH_L10N.backup_old_fmt.replace('%s', b.summary.last_backup_age_hours);
        noteHtml += (noteHtml ? ' <span class="text-muted ml-2">• ' + tpEscapeHtml(ageTxt) + '</span>' : tpEscapeHtml(ageTxt));
    }
    $('#health-backups-key-files-note').html(noteHtml);

    // Backup history
    var $hist = $('#health-backups-history');
    $hist.empty();

    var h = b.backup_history || [];
    if (!h.length) {
        $hist.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        h.forEach(function(x) {
            var rawType = (x.type || '').toLowerCase();
            var typeLabel = rawType === 'scheduled'
                ? TP_HEALTH_L10N.backup_type_scheduled
                : (rawType === 'externalized' ? TP_HEALTH_L10N.backup_type_externalized : TP_HEALTH_L10N.backup_type_onthefly);
            $hist.append(
                '<tr>' +
                '<td>' + tpEscapeHtml(x.mtime_human || '') + '</td>' +
                '<td>' + tpEscapeHtml(typeLabel) + '</td>' +
                '<td><code>' + tpEscapeHtml(x.name || '') + '</code></td>' +
                '<td>' + tpEscapeHtml((x.size_mb || 0) + ' MB') + '</td>' +
                '<td>' + tpBackupCompatibilityToBadge(x.compatibility || '') + '</td>' +
                '<td>' + tpEscapeHtml(x.comment || '') + '</td>' +
                '</tr>'
            );
        });
    }
    $('#health-backups-history-note').text('');

}

function tpRenderBackupFiles(tbodySelector, files) {
    var $tbody = $(tbodySelector);
    $tbody.empty();

    if (files && files.error) {
        $tbody.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml('<?php echo addslashes($lang->get('health_backup_path_not_readable')); ?>') + '</td></tr>');
        return;
    }

    if (!files || !files.length) {
        $tbody.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml('<?php echo addslashes($lang->get('health_backup_no_files')); ?>') + '</td></tr>');
        return;
    }

    files.forEach(function(x) {
        $tbody.append(
            '<tr>' +
            '<td><code>' + tpEscapeHtml(x.name || '') + '</code></td>' +
            '<td>' + tpEscapeHtml(x.mtime_human || '') + '</td>' +
            '<td>' + tpEscapeHtml((x.size_mb || 0) + ' MB') + '</td>' +
            '<td>' + tpEscapeHtml(x.schema_level || '') + '</td>' +
            '<td>' + tpEscapeHtml(x.tp_files_version || '') + '</td>' +
            '<td>' + tpEscapeHtml(x.comment || '') + '</td>' +
            '</tr>'
        );
    });
}

function tpRenderBackupNote(targetSelector, summary, metaOrphans) {
    var note = '';
    if (summary && summary.last_backup_age_hours !== null && summary.last_backup_age_hours !== undefined) {
        note = TP_HEALTH_L10N.backup_old_fmt.replace('%s', summary.last_backup_age_hours);
    }
    if (metaOrphans && metaOrphans > 0) {
        if (note !== '') {
            note += ' — ';
        }
        note += TP_HEALTH_L10N.backup_meta_orphans_fmt.replace('%d', metaOrphans);
    }

    $(targetSelector).text(note);
}


function tpRenderLogs(report) {
    var logs = report.logs || {};
    $('#health-total-logs').text(Number(logs.total || 0));
    $('#health-error-logs').text(Number(logs.errors || 0));
    $('#health-connection-logs').text(Number(logs.connections || 0));
    tpRenderRuntimeLogsContext(logs.runtime_context || {});

    var $labels = $('#health-top-labels');
    $labels.empty();
    var tl = logs.top_labels || [];
    if (!tl.length) {
        $labels.append('<tr><td colspan="2" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        tl.forEach(function(r) {
            $labels.append('<tr><td>' + tpEscapeHtml(r.label || '') + '</td><td>' + tpEscapeHtml(r.count || 0) + '</td></tr>');
        });
    }

    var $users = $('#health-top-users');
    $users.empty();
    var tu = logs.top_users || [];
    if (!tu.length) {
        $users.append('<tr><td colspan="2" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        tu.forEach(function(r) {
                        var userLabel = '';
            if (r.user_id && Number(r.user_id) > 0) {
                userLabel += '<code>' + tpEscapeHtml(r.user_id) + '</code>';
            } else {
                userLabel += '<code>' + tpEscapeHtml(r.qui || '') + '</code>';
            }
            var fullName = ((r.user_name || '') + ' ' + (r.user_lastname || '')).trim();
            if (fullName) {
                userLabel += ' ' + tpEscapeHtml(fullName);
            }
            $users.append('<tr><td>' + userLabel + '</td><td>' + tpEscapeHtml(r.count || 0) + '</td></tr>');
});
    }

    var $recent = $('#health-recent-events');
    $recent.empty();
    var rec = logs.recent || [];
    if (!rec.length) {
        $recent.append('<tr><td colspan="4" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
    } else {
        rec.forEach(function(r) {
            $recent.append(
                '<tr>' +
                '<td>' + tpEscapeHtml(r.date_human || '') + '</td>' +
                '<td>' + tpEscapeHtml(r.type || '') + '</td>' +
                '<td>' + tpEscapeHtml(r.label || '') + '</td>' +
                '<td>' + tpEscapeHtml(r.qui || '') + '</td>' +
                '</tr>'
            );
        });
    }
}

function tpCorruptedReasonToLabel(reason, exceptionMsg) {
    var r = String(reason || '');
    if (r === 'empty_key') return TP_HEALTH_L10N.corrupted_reason_empty_key;
    if (r === 'decrypt_failed') return TP_HEALTH_L10N.corrupted_reason_decrypt_failed;
    if (r === 'binary_bytes') return TP_HEALTH_L10N.corrupted_reason_binary_bytes;
    if (r === 'len_mismatch') return TP_HEALTH_L10N.corrupted_reason_len_mismatch;
    if (r === 'exception') {
        return TP_HEALTH_L10N.corrupted_reason_exception_fmt.replace('%s', String(exceptionMsg || ''));
    }
    return r;
}

function tpScanCorruptedItems() {
    var $btn = $('#health-corrupted-items-scan-btn');
    var $icon = $btn.find('i');
    $btn.prop('disabled', true);
    $icon.removeClass('fa-search').addClass('fa-spinner fa-spin');

    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_scan_corrupted_items',
            data: prepareExchangedData(JSON.stringify({}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            data = prepareExchangedData(data, 'decode', tpHealthKey);

            $btn.prop('disabled', false);
            $icon.removeClass('fa-spinner fa-spin').addClass('fa-search');

            if (data && data.error) {
                toastr.error(data.message || TP_HEALTH_L10N.corrupted_scan_failed);
                return;
            }

            if (!data || !data.result) {
                toastr.error(TP_HEALTH_L10N.corrupted_scan_failed);
                return;
            }

            var r = data.result;
            $('#health-corrupted-items-count').text(Number(r.count || 0));
            $('#health-overview-corrupted-items').text(Number(r.count || 0));
            $('#health-corrupted-items-last-scan').text(tpEscapeHtml(r.last_scan_at_human || ''));
            $('#health-corrupted-items-show-btn').prop('disabled', false);

        }
    ).fail(function() {
        $btn.prop('disabled', false);
        $icon.removeClass('fa-spinner fa-spin').addClass('fa-search');
        toastr.error(TP_HEALTH_L10N.corrupted_scan_failed);
    });
}

function tpShowCorruptedItemsList() {
    var $btn = $('#health-corrupted-items-show-btn');

    if ($btn.prop('disabled') === true) {
        toastr.warning(TP_HEALTH_L10N.corrupted_no_result);
        return;
    }

    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_get_corrupted_items_list',
            data: prepareExchangedData(JSON.stringify({}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            data = prepareExchangedData(data, 'decode', tpHealthKey);

            if (data && data.error) {
                toastr.error(data.message || TP_HEALTH_L10N.corrupted_scan_failed);
                return;
            }

            var $tbody = $('#health-corrupted-items-list');
            $tbody.empty();

            var meta = data && data.meta ? data.meta : {};
            var list = data && data.items ? data.items : [];

            if (meta && meta.truncated === true && Number(meta.limit || 0) > 0) {
                $('#health-corrupted-items-modal-note').text(
                    TP_HEALTH_L10N.corrupted_truncated_note_fmt.replace('%d', Number(meta.limit || 0))
                );
            } else {
                $('#health-corrupted-items-modal-note').text('');
            }

            if (!list.length) {
                $tbody.append('<tr><td colspan="6" class="text-muted">' + tpEscapeHtml(TP_HEALTH_L10N.no_data) + '</td></tr>');
            } else {
                list.forEach(function(it) {
                    var reasonLabel = tpCorruptedReasonToLabel(it.reason, it.exception_message);
                    $tbody.append(
                        '<tr>' +
                        '<td>' + tpEscapeHtml(it.id || 0) + '</td>' +
                        '<td>' + tpEscapeHtml(it.label || '') + '</td>' +
                        '<td>' + tpEscapeHtml(reasonLabel) + '</td>' +
                        '<td>' + tpEscapeHtml(it.len_stored || 0) + '</td>' +
                        '<td>' + tpEscapeHtml(it.len_actual || 0) + '</td>' +
                        '<td>' + tpEscapeHtml(it.updated_at_human || '') + '</td>' +
                        '</tr>'
                    );
                });
            }

            $('#health-corrupted-items-modal').modal('show');
        }
    ).fail(function() {
        toastr.error(TP_HEALTH_L10N.corrupted_scan_failed);
    });
}

function tpRenderRuntimeLogsContext(context) {
    context = context || {};

    var modeLabel = String(context.mode || 'auto') === 'manual'
        ? TP_HEALTH_L10N.logs_mode_manual
        : TP_HEALTH_L10N.logs_mode_auto;
    var serverSoftware = String(context.server_software || '');
    var serverFamily = String(context.server_family || '');

    var parts = [];
    parts.push(TP_HEALTH_L10N.runtime_logs_context_mode_fmt.replace('%s', modeLabel));

    if (serverSoftware) {
        parts.push(TP_HEALTH_L10N.runtime_logs_context_server_fmt.replace('%s', serverSoftware));
    } else if (serverFamily) {
        parts.push(TP_HEALTH_L10N.runtime_logs_context_server_fmt.replace('%s', serverFamily));
    }

    $('#health-runtime-logs-context').text(parts.join(' • '));
}

function tpResetRuntimeLogPane(prefix) {
    $('#' + prefix + '-error').hide().text('');
    $('#' + prefix + '-fix').hide();
    $('#' + prefix + '-fix-text').text('');
    $('#' + prefix + '-fix-cmd').hide().text('');
    $('#' + prefix + '-content').hide().text('');
    $('#' + prefix + '-meta').hide().text('');
    $('#' + prefix + '-copy-btn').prop('disabled', true);
}

// Builds the notes shown under a log excerpt: which physical files were merged,
// whether the excerpt is incomplete, and the scope of the selected file.
// Returns plain text lines: the consumer injects them with .text().
function tpRuntimeLogNotes(result) {
    var notes = [];

    if (!result) {
        return notes;
    }

    var sources = result.source_files || [];
    if (sources.length > 1 || (sources.length === 1 && sources[0] !== result.log_path)) {
        notes.push(TP_HEALTH_L10N.runtime_log_sources_fmt.replace('%s', sources.join(', ')));
    }

    if (result.partial === true) {
        notes.push(TP_HEALTH_L10N.runtime_log_partial);
    }

    if (result.role === 'server_access') {
        if (result.instance_scoped === false && result.log_path) {
            notes.push(TP_HEALTH_L10N.server_access_log_shared_notice);
        } else if (result.selection_source === 'manual' && result.log_path) {
            notes.push(TP_HEALTH_L10N.server_access_log_manual_notice);
        }
        // The declared log is authoritative: the server-wide file is never shown
        // in its place, so say why nothing is displayed.
        if (result.selection_source === 'vhost_config'
            && (result.access === 'not_found' || result.access === 'not_readable')) {
            notes.push(TP_HEALTH_L10N.server_access_log_declared_unavailable);
        }
        if (result.content_length > 0) {
            notes.push(TP_HEALTH_L10N.runtime_log_redacted);
        }
    }

    return notes;
}

function tpRuntimeLogMessage(result) {
    if (!result) {
        return TP_HEALTH_L10N.runtime_log_failed;
    }

    if (result.access === 'not_used') {
        if (result.role === 'websocket') {
            return TP_HEALTH_L10N.websocket_log_disabled;
        }
        return TP_HEALTH_L10N.runtime_log_not_used;
    }
    if (result.access === 'empty') {
        return TP_HEALTH_L10N.runtime_log_empty_fmt.replace('%s', tpEscapeHtml(result.log_path || ''));
    }
    if (result.access === 'truncated') {
        return TP_HEALTH_L10N.runtime_log_truncated_fmt.replace('%s', tpEscapeHtml(result.log_path || ''));
    }
    if (result.access === 'not_configured') {
        return TP_HEALTH_L10N.runtime_log_not_configured;
    }
    if (result.access === 'invalid_path') {
        return TP_HEALTH_L10N.runtime_log_invalid_path;
    }
    if (result.access === 'not_found') {
        if (!result.log_path) {
            return TP_HEALTH_L10N.runtime_log_not_detected;
        }
        return TP_HEALTH_L10N.runtime_log_not_found_fmt.replace('%s', tpEscapeHtml(result.log_path || ''));
    }
    if (result.access === 'not_readable') {
        return TP_HEALTH_L10N.runtime_log_not_readable_fmt.replace('%s', tpEscapeHtml(result.log_path || ''));
    }

    return TP_HEALTH_L10N.runtime_log_failed;
}

// Returns plain text: the only consumer injects it with .text(), which escapes on its own.
function tpRuntimeLogWriteMessage(result) {
    if (!result || result.role !== 'websocket') {
        return '';
    }

    if (result.write_access === 'directory_not_writable') {
        return TP_HEALTH_L10N.websocket_log_directory_not_writable_fmt.replace('%s', String(result.log_path || ''));
    }
    if (result.write_access === 'file_not_writable') {
        return TP_HEALTH_L10N.websocket_log_file_not_writable_fmt.replace('%s', String(result.log_path || ''));
    }

    return '';
}

function tpApplyRuntimeLogResult(prefix, result) {
    tpResetRuntimeLogPane(prefix);

    if (!result) {
        $('#' + prefix + '-error').show().text(TP_HEALTH_L10N.runtime_log_failed);
        return;
    }

    if (result.access === 'ok') {
        var content = String(result.content || '');
        $('#' + prefix + '-content').show().text(content);

        if (content.length > 0) {
            $('#' + prefix + '-copy-btn').prop('disabled', false);
        }
    }

    var notes = tpRuntimeLogNotes(result);
    if (notes.length > 0 && result.access === 'ok') {
        $('#' + prefix + '-meta').show().text(notes.join(' '));
    }

    var writeMessage = tpRuntimeLogWriteMessage(result);
    if (writeMessage && (result.access === 'ok' || result.access === 'empty')) {
        var writeCommands = result.write_fix_commands || [];
        $('#' + prefix + '-fix-text').text(writeMessage + ' ' + TP_HEALTH_L10N.runtime_log_fix_hint);
        $('#' + prefix + '-fix-cmd').toggle(writeCommands.length > 0).text(writeCommands.join('\n'));
        $('#' + prefix + '-fix').show();
        return;
    }

    if (result.access === 'ok') {
        return;
    }

    var message = tpRuntimeLogMessage(result);
    var commands = result.fix_commands || [];

    if ((result.access === 'not_found' && TP_HEALTH_L10N.runtime_log_fix_hint_missing) || (result.access === 'not_readable' && TP_HEALTH_L10N.runtime_log_fix_hint)) {
        message += ' ' + (result.access === 'not_found' ? TP_HEALTH_L10N.runtime_log_fix_hint_missing : TP_HEALTH_L10N.runtime_log_fix_hint);
    }

    if (commands.length > 0) {
        $('#' + prefix + '-fix-text').text(message);
        $('#' + prefix + '-fix-cmd').show().text(commands.join('\n'));
        $('#' + prefix + '-fix').show();
        return;
    }

    if (result.access === 'empty' || result.access === 'truncated') {
        $('#' + prefix + '-fix-text').text(message);
        $('#' + prefix + '-fix-cmd').hide().text('');
        $('#' + prefix + '-fix').show();
        return;
    }

    if (
        (result.role === 'php_fpm' || result.role === 'websocket')
        && (result.access === 'not_used' || result.access === 'not_configured' || result.access === 'not_found')
    ) {
        $('#' + prefix + '-fix-text').text(message);
        $('#' + prefix + '-fix-cmd').hide().text('');
        $('#' + prefix + '-fix').show();
        return;
    }

    $('#' + prefix + '-error').show().text(message);
}

function tpCheckRuntimeLogs() {
    var $btn = $('#health-runtime-logs-check-btn');
    var $icon = $btn.find('i');
    var lines = Number($('#health-runtime-log-lines').val() || 50);

    tpResetRuntimeLogPane('health-server-log');
    tpResetRuntimeLogPane('health-server-access-log');
    tpResetRuntimeLogPane('health-teampass-log');
    tpResetRuntimeLogPane('health-php-fpm-log');
    tpResetRuntimeLogPane('health-websocket-log');

    $btn.prop('disabled', true);
    $icon.removeClass('fa-search').addClass('fa-spinner fa-spin');

    $('#health-server-log-content').show().text(TP_HEALTH_L10N.runtime_log_checking);
    $('#health-server-access-log-content').show().text(TP_HEALTH_L10N.runtime_log_checking);
    $('#health-teampass-log-content').show().text(TP_HEALTH_L10N.runtime_log_checking);
    $('#health-php-fpm-log-content').show().text(TP_HEALTH_L10N.runtime_log_checking);
    $('#health-websocket-log-content').show().text(TP_HEALTH_L10N.runtime_log_checking);

    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_check_runtime_logs',
            data: prepareExchangedData(JSON.stringify({lines: lines}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            data = prepareExchangedData(data, 'decode', tpHealthKey);

            $btn.prop('disabled', false);
            $icon.removeClass('fa-spinner fa-spin').addClass('fa-search');

            if (data && data.error) {
                tpResetRuntimeLogPane('health-server-log');
                tpResetRuntimeLogPane('health-server-access-log');
                tpResetRuntimeLogPane('health-teampass-log');
                tpResetRuntimeLogPane('health-php-fpm-log');
                tpResetRuntimeLogPane('health-websocket-log');
                toastr.error(data.message || TP_HEALTH_L10N.runtime_log_failed);
                return;
            }

            if (!data || !data.result) {
                tpResetRuntimeLogPane('health-server-log');
                tpResetRuntimeLogPane('health-server-access-log');
                tpResetRuntimeLogPane('health-teampass-log');
                tpResetRuntimeLogPane('health-php-fpm-log');
                tpResetRuntimeLogPane('health-websocket-log');
                toastr.error(TP_HEALTH_L10N.runtime_log_failed);
                return;
            }

            var result = data.result || {};
            tpRenderRuntimeLogsContext(result.context || {});
            tpApplyRuntimeLogResult('health-server-log', result.server || null);
            tpApplyRuntimeLogResult('health-server-access-log', result.server_access || null);
            tpApplyRuntimeLogResult('health-teampass-log', result.teampass || null);
            tpApplyRuntimeLogResult('health-php-fpm-log', result.php_fpm || null);
            tpApplyRuntimeLogResult('health-websocket-log', result.websocket || null);
        }
    ).fail(function() {
        $btn.prop('disabled', false);
        $icon.removeClass('fa-spinner fa-spin').addClass('fa-search');
        tpResetRuntimeLogPane('health-server-log');
        tpResetRuntimeLogPane('health-server-access-log');
        tpResetRuntimeLogPane('health-teampass-log');
        tpResetRuntimeLogPane('health-php-fpm-log');
        tpResetRuntimeLogPane('health-websocket-log');
        toastr.error(TP_HEALTH_L10N.runtime_log_failed);
    });
}

function tpCopyRuntimeLogToClipboard(role) {
    var prefix = 'health-server-log';
    if (role === 'server_access') {
        prefix = 'health-server-access-log';
    } else if (role === 'teampass') {
        prefix = 'health-teampass-log';
    } else if (role === 'php-fpm') {
        prefix = 'health-php-fpm-log';
    } else if (role === 'websocket') {
        prefix = 'health-websocket-log';
    }
    var text = $('#' + prefix + '-content').text() || '';
    if (!text) {
        return;
    }

    tpCopyToClipboard(
        text,
        function() { toastr.success(TP_HEALTH_L10N.copied); },
        function() { toastr.error(TP_HEALTH_L10N.clipboard_error || TP_HEALTH_L10N.generic_error); }
    );
}

function tpCopyToClipboard(text, onSuccess, onError) {
    if (!text) {
        if (typeof onError === 'function') onError();
        return;
    }

    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(text).then(
            function() { if (typeof onSuccess === 'function') onSuccess(); },
            function() { tpFallbackCopyToClipboard(text, onSuccess, onError); }
        );
        return;
    }

    tpFallbackCopyToClipboard(text, onSuccess, onError);
}

function tpFallbackCopyToClipboard(text, onSuccess, onError) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'absolute';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);

    ta.select();
    ta.setSelectionRange(0, ta.value.length);

    var ok = false;
    try {
        ok = document.execCommand('copy');
    } catch (e) {
        ok = false;
    }

    document.body.removeChild(ta);

    if (ok && typeof onSuccess === 'function') {
        onSuccess();
    } else if (!ok && typeof onError === 'function') {
        onError();
    }
}

function tpDownloadReportJson() {
    if (!tpHealthReportCache) {
        toastr.error(TP_HEALTH_L10N.no_data);
        return;
    }

    var $btn = $('#health-export-btn');
    $btn.prop('disabled', true);

    var reportToExport = JSON.parse(JSON.stringify(tpHealthReportCache));
    var filename = (reportToExport.export_filename || TP_HEALTH_L10N.export_filename_default);

    function tpTriggerDownload(reportObj) {
        var json = JSON.stringify(reportObj, null, 2);
        var blob = new Blob([json], { type: 'application/json' });
        var url = URL.createObjectURL(blob);

        var a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();

        setTimeout(function() {
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }, 0);
    }

    var lines = Number($('#health-runtime-log-lines').val() || 50);

    $.post(
        'sources/utilities.queries.php',
        {
            type: 'health_check_runtime_logs',
            data: prepareExchangedData(JSON.stringify({lines: lines}), 'encode', tpHealthKey),
            key: tpHealthKey
        },
        function(data) {
            data = prepareExchangedData(data, 'decode', tpHealthKey);

            if (!reportToExport.logs) {
                reportToExport.logs = {};
            }

            if (data && data.result) {
                reportToExport.logs.runtime_context = data.result.context || {};
                reportToExport.logs.server_error_log = data.result.server || {};
                reportToExport.logs.server_access_log = data.result.server_access || {};
                reportToExport.logs.teampass_error_log = data.result.teampass || {};
                reportToExport.logs.php_fpm_error_log = data.result.php_fpm || {};
                reportToExport.logs.websocket_log = data.result.websocket || {};
            } else if (data && data.error) {
                reportToExport.logs.runtime_logs_error = {
                    message: (data.message || ''),
                    lines: lines
                };
            }

            tpTriggerDownload(reportToExport);
        }
    ).fail(function() {
        tpTriggerDownload(reportToExport);
    }).always(function() {
        $btn.prop('disabled', false);
    });
}
</script>
