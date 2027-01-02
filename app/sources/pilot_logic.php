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
 * Rules of the control centre of the administrators (app/core/admin_v2.php): what the use of the last
 * days suggests, the notches of the test bench, the subjects of the menu. DB-free and session-free, so
 * it can be unit-tested in isolation (tests/Unit/PilotLogicTest.php).
 *
 * @file      pilot_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/export_access_logic.php';

/** Days of use looked at. The logs may hold fewer. */
const PILOT_DAYS = 30;
/** Below this number of days in the logs, "never used" means nothing. */
const PILOT_MIN_DAYS = 14;
/** Below these numbers of events, nothing is deduced. */
const PILOT_MIN_LINKS = 20;
const PILOT_MIN_SHOWN = 50;
const PILOT_MIN_REFUSED = 20;
/** A password shown again within this number of seconds was hidden too early. */
const PILOT_AGAIN_SECONDS = 60;
/** Days before a decision put off comes back, and days of an observation. */
const PILOT_LATER_DAYS = 7;
/** Days without a sign-in from which an account sleeps. */
const PILOT_AWAY_DAYS = 90;

/** Decisions, the most urgent first: this order is the same on every page. */
const PILOT_ORDER = [
    'pause', 'cron', 'directory', 'backup', 'unlock', 'ip', 'files', 'watch', 'chores', 'leaver', 'review', 'factor', 'method', 'away',
    'links', 'shown', 'api', 'print', 'tasks', 'redis', 'crypto', 'live', 'syslog',
];

/**
 * Subjects of the menu: the decisions each one holds, and the pages of the administration where its details
 * are set. A decision stands in one subject only; the end of an observation stands with the rules.
 */
const PILOT_TOPICS = [
    'people' => ['decisions' => ['directory', 'unlock', 'leaver', 'away'], 'pages' => ['users', 'roles', 'folders', 'ldap', 'oauth']],
    'security' => ['decisions' => ['ip', 'files', 'factor', 'method', 'links', 'shown', 'api'], 'pages' => ['options', '2fa', 'api', 'utilities.logs']],
    'server' => [
        'decisions' => ['pause', 'cron', 'backup', 'chores', 'tasks', 'redis', 'crypto', 'live'],
        'pages' => ['utilities.health', 'tasks', 'backups', 'emails', 'tools'],
    ],
    'proof' => ['decisions' => ['review', 'print', 'syslog'], 'pages' => ['reviews', 'reports', 'utilities.logs', 'utilities.deletion']],
    'shape' => ['decisions' => [], 'pages' => ['uploads', 'fields', 'import', 'options']],
];

/** Pages of the control centre an administrator can start on. */
const PILOT_STARTS = ['today', 'people', 'accounts', 'rights', 'directories', 'security', 'signin', 'blocks', 'secrets', 'api', 'server', 'health', 'keys', 'tasks', 'backups', 'emails', 'linux', 'proof', 'reviews', 'reports', 'usage', 'logs', 'trash', 'shape', 'sharing', 'fields', 'identity', 'import', 'settings', 'rules'];

/** Settings the control centre writes, and can bring back. No secret here. */
const PILOT_SETTINGS = [
    'admin_2fa_required', 'mfa_for_roles', 'otv_expiration_period', 'password_overview_delay',
    'inactive_users_mgmt_enabled', 'inactive_users_mgmt_inactivity_days', 'inactive_users_mgmt_action',
    'inactive_users_mgmt_grace_days', 'leaver_risk_enabled', 'leaver_risk_auto_flag',
    'roles_access_resolution', 'subfolder_rights_as_parent', 'enable_pf_feature',
    'api', 'api_enabled_for_new_users', 'allow_print', 'roles_allowed_to_print_select',
    'max_parallel_tasks', 'redis_session_enabled', 'aes_v2_write_enabled', 'maintenance_mode',
    'ldap_mode', 'enable_ad_user_auto_creation', 'enable_ad_users_with_ad_groups', 'ldap_and_local_authentication',
    'ldap_type', 'ldap_hosts', 'ldap_port', 'ldap_ssl', 'ldap_tls', 'ldap_tls_certificate_check', 'ldap_username', 'ldap_bdn',
    'ldap_dn_additional_user_dn', 'ldap_user_attribute', 'ldap_user_object_filter', 'ldap_allowed_login_group_dn', 'ldap_allowed_login_group_mode',
    'oauth2_enabled', 'oauth2_link_existing_accounts', 'oauth2_sync_roles', 'oauth2_client_appname', 'oauth2_client_id', 'oauth2_tenant_id',
    'oauth2_client_endpoint', 'oauth2_username_claim', 'oauth2_allowed_email_domains', 'oauth_self_register_groups',
    'pw_life_duration', 'webauthn_login_mode', 'google_authentication', 'ga_reset_by_user', 'duo', 'yubico_authentication',
    'default_session_expiration_time', 'maximum_session_expiration_time', 'enable_sts', 'enable_send_email_on_user_login',
    'new_device_login_alert', 'concurrent_web_sessions_enabled', 'web_csp_mode',
    'nb_bad_authentication', 'nb_bad_authentication_by_ip', 'bruteforce_lock_duration', 'network_blacklist_enabled', 'network_whitelist_enabled',
    'network_security_mode', 'network_security_header', 'network_trusted_proxies',
    'pwd_default_length', 'clipboard_life_duration', 'hibp_enabled', 'hibp_check_interval_days', 'activate_expiration',
    'security_nudges_email_enabled', 'security_nudges_email_frequency_days', 'enable_delete_after_consultation',
    'api_new_users_can_create', 'api_new_users_can_update', 'api_new_users_pin_required', 'offline_vault_enabled', 'offline_vault_max_retention_days',
    'device_pairing_enabled', 'api_rate_limit_per_minute', 'api_token_duration', 'api_require_https',
    'websocket_enabled', 'task_maximum_run_time', 'tasks_history_delay', 'items_ops_job_frequency', 'items_statistics_job_frequency',
    'enable_tasks_log', 'tasks_log_retention_delay', 'users_personal_folder_task', 'clean_orphan_objects_task', 'purge_temporary_files_task',
    'reload_cache_table_task', 'bck_scheduled_enabled', 'bck_scheduled_frequency', 'bck_scheduled_time', 'bck_scheduled_dow', 'bck_scheduled_dom',
    'bck_scheduled_retention_days', 'bck_scheduled_include_documents', 'bck_scheduled_verify', 'bck_scheduled_email_report_enabled', 'bck_scheduled_email_report_only_failures',
    'bck_scheduled_output_dir', 'bck_externalized_run_after_scheduled', 'bck_externalized_schedule_enabled', 'bck_externalized_schedule_frequency',
    'bck_externalized_schedule_time', 'bck_externalized_schedule_dow', 'bck_externalized_schedule_dom', 'bck_externalized_format',
    'bck_externalized_include_documents', 'bck_externalized_retention_days', 'bck_externalized_retention_count', 'bck_externalized_retry_attempts',
    'bck_externalized_retry_delay_seconds', 'enable_email_notification_on_user_pw_change', 'enable_email_notification_on_item_shown',
    'emails_templates_enabled', 'lapr_enabled', 'lapr_scheduler_enabled', 'lapr_scheduler_interval_minutes', 'lapr_max_retries',
    'lapr_endpoint_checks_enabled', 'lapr_endpoint_check_interval_minutes', 'lapr_allowlist_enabled', 'lapr_allowlist', 'lapr_alert_email_enabled',
    'lapr_alert_email_recipient', 'lapr_ssh_connect_timeout', 'lapr_audit_retention_days',
    'access_reviews_enabled', 'compliance_reports_enabled', 'rotation_tracking_enabled', 'data_classification_enabled', 'log_accessed',
    'syslog_enable', 'syslog_host', 'syslog_port', 'insert_manual_entry_item_history', 'secure_send_audit_retention_days',
    'otv_is_enabled', 'secure_send_max_views', 'secure_send_allow_notes', 'secure_send_require_passphrase', 'secure_send_show_sender_name',
    'secure_send_allow_email', 'secure_send_allow_attachments', 'otv_subdomain', 'upload_all_extensions_file', 'upload_imageresize_options',
    'upload_maxfilesize', 'upload_docext', 'upload_imagesext', 'upload_pkgext', 'upload_otherext', 'upload_imageresize_width',
    'upload_imageresize_height', 'upload_imageresize_quality', 'item_extra_fields', 'item_creation_templates', 'public_entity_name',
    'custom_login_text', 'custom_logo', 'custom_login_background', 'default_language', 'timezone', 'date_format', 'time_format', 'ui_v2',
    'ui_v2_feedback', 'show_last_items', 'max_latest_items', 'enable_favourites', 'command_palette_enabled', 'notification_center_enabled',
    'micro_learning_enabled', 'show_online_users_list', 'allow_import',
    'cpassman_url', 'cpassman_dir', 'path_to_upload_folder', 'path_to_files_folder', 'favicon', 'get_tp_info', 'encryptClientServer',
    'enable_http_request_login', 'secure_display_image', 'pwd_maximum_length', 'restricted_to', 'restricted_to_roles',
    'security_dashboard_enabled', 'security_dashboard_min_password_length', 'security_dashboard_overshared_threshold',
    'security_nudges_enabled', 'security_nudges_stale_scan_days', 'duplicate_folder', 'duplicate_item', 'item_duplicate_in_same_folder',
    'create_item_without_password', 'upload_zero_byte_file', 'enable_payment_cards', 'delay_item_edition', 'enable_user_can_create_folders',
    'can_create_root_folder', 'manager_edit', 'manager_move_item', 'anyone_can_modify', 'anyone_can_modify_bydefault',
    'enable_massive_move_delete', 'disable_drag_drop', 'disable_user_edit_profile', 'disable_user_edit_language',
    'disable_user_edit_timezone', 'disable_user_edit_tree_load_strategy', 'show_only_accessible_folders', 'tree_counters',
    'show_description', 'show_item_data', 'copy_to_clipboard_small_icons', 'show_new_badge', 'highlight_selected', 'highlight_favorites',
    'show_corrupted_items_in_list', 'limited_search_default', 'nb_items_by_query', 'enable_kb',
    'settings_offline_mode', 'offline_key_level', 'enable_server_password_change', 'websocket_host', 'websocket_port', 'redis_host',
    'redis_port', 'redis_prefix', 'health_logs_mode', 'health_webserver_log_path', 'health_webserver_access_log_path',
    'health_php_fpm_log_path', 'health_teampass_log_path', 'cli_php_binary_path', 'maximum_number_of_items_to_treat',
    'tasks_max_drain_time', 'enable_fastcgi_finish_request', 'ldap_user_dn_attribute', 'ldap_guid_attibute',
    'ldap_group_objectclasses_attibute', 'ldap_new_user_is_administrated_by', 'oauth2_client_token',
    'oauth2_client_urlResourceOwnerDetails', 'oauth2_client_scopes', 'oauth_selfregistered_user_belongs_to_role',
    'oauth_new_user_is_administrated_by', 'oauth2_api_enabled', 'webauthn_passwordless_satisfies_mfa', 'webauthn_login_require_prf',
    'webauthn_email_on_add', 'webauthn_rp_name', 'webauthn_rp_id', 'ga_website_name', 'duo_host', 'email_server_url',
    'enable_local_password_recovery', 'email_debug_level', 'lapr_retry_delay_minutes', 'lapr_rate_limit_max_attempts',
    'lapr_rate_limit_window_seconds', 'lapr_rate_limit_block_seconds', 'transparent_key_recovery_pbkdf2_iterations',
    'lapr_allow_self_management', 'api_cors_origins', 'secure_send_api_enabled', 'offline_sync_window_days', 'browser_extension_fqdn',
    'extension_token_all_auth_types', 'webauthn_provider_enabled', 'offline_vault_roles', 'offline_vault_min_sync_minutes',
    'offline_vault_personal_folders', 'offline_vault_totp_allowed', 'device_pairing_token_lifetime_days',
];

/** Settings of the background tasks it only reads: they are set on a former page, or by the tasks themselves. */
const PILOT_ONLY_READ = [
    'bck_externalized_enabled', 'bck_scheduled_last_status', 'bck_scheduled_last_message', 'bck_scheduled_next_run_at', 'bck_scheduled_last_purge_at',
    'bck_scheduled_last_purge_deleted', 'bck_externalized_last_status', 'bck_externalized_last_message', 'bck_externalized_last_run_at',
    'bck_externalized_last_completed_at', 'bck_externalized_last_test_at', 'bck_externalized_last_size_bytes', 'bck_externalized_last_purge_at',
    'bck_externalized_last_purge_deleted', 'bck_externalized_next_run_at', 'bck_externalized_destination_type', 'bck_externalized_target_dir',
    'bck_externalized_sftp_host', 'bck_externalized_sftp_username', 'bck_externalized_webdav_url', 'bck_externalized_s3_bucket',
];

/** The ones that are turned on or off. */
const PILOT_SWITCHES = [
    'admin_2fa_required', 'inactive_users_mgmt_enabled', 'api', 'api_enabled_for_new_users', 'allow_print',
    'redis_session_enabled', 'aes_v2_write_enabled', 'maintenance_mode',
    'leaver_risk_enabled', 'leaver_risk_auto_flag', 'subfolder_rights_as_parent', 'enable_pf_feature',
    'ldap_mode', 'enable_ad_user_auto_creation', 'enable_ad_users_with_ad_groups', 'ldap_and_local_authentication', 'ldap_ssl', 'ldap_tls',
    'oauth2_enabled', 'oauth2_link_existing_accounts', 'oauth2_sync_roles', 'google_authentication', 'ga_reset_by_user', 'duo',
    'yubico_authentication', 'enable_sts', 'enable_send_email_on_user_login', 'new_device_login_alert', 'concurrent_web_sessions_enabled', 'network_blacklist_enabled', 'network_whitelist_enabled',
    'hibp_enabled', 'activate_expiration', 'security_nudges_email_enabled', 'enable_delete_after_consultation',
    'api_new_users_can_create', 'api_new_users_can_update', 'api_new_users_pin_required', 'offline_vault_enabled', 'device_pairing_enabled',
    'api_require_https', 'websocket_enabled', 'enable_tasks_log', 'bck_scheduled_enabled', 'bck_scheduled_include_documents', 'bck_scheduled_verify',
    'bck_scheduled_email_report_enabled', 'bck_externalized_run_after_scheduled', 'bck_externalized_schedule_enabled',
    'bck_externalized_include_documents', 'enable_email_notification_on_user_pw_change',
    'enable_email_notification_on_item_shown', 'emails_templates_enabled', 'lapr_enabled', 'lapr_scheduler_enabled', 'lapr_endpoint_checks_enabled',
    'lapr_allowlist_enabled', 'lapr_alert_email_enabled', 'access_reviews_enabled', 'compliance_reports_enabled', 'rotation_tracking_enabled',
    'data_classification_enabled', 'log_accessed', 'syslog_enable', 'insert_manual_entry_item_history',
    'otv_is_enabled', 'secure_send_allow_notes', 'secure_send_require_passphrase', 'secure_send_show_sender_name', 'secure_send_allow_email',
    'secure_send_allow_attachments', 'upload_all_extensions_file', 'upload_imageresize_options', 'item_extra_fields', 'item_creation_templates',
    'ui_v2', 'ui_v2_feedback', 'show_last_items', 'enable_favourites', 'command_palette_enabled', 'notification_center_enabled',
    'micro_learning_enabled', 'show_online_users_list', 'allow_import',
    'get_tp_info', 'encryptClientServer', 'enable_http_request_login', 'secure_display_image', 'restricted_to', 'restricted_to_roles',
    'security_dashboard_enabled', 'security_nudges_enabled', 'duplicate_folder', 'duplicate_item', 'item_duplicate_in_same_folder',
    'create_item_without_password', 'upload_zero_byte_file', 'enable_payment_cards', 'enable_user_can_create_folders',
    'can_create_root_folder', 'manager_edit', 'manager_move_item', 'anyone_can_modify', 'anyone_can_modify_bydefault',
    'enable_massive_move_delete', 'disable_drag_drop', 'disable_user_edit_profile', 'disable_user_edit_language',
    'disable_user_edit_timezone', 'disable_user_edit_tree_load_strategy', 'show_only_accessible_folders', 'tree_counters',
    'show_description', 'show_item_data', 'copy_to_clipboard_small_icons', 'show_new_badge', 'highlight_selected', 'highlight_favorites',
    'show_corrupted_items_in_list', 'limited_search_default', 'enable_kb', 'settings_offline_mode',
    'enable_server_password_change', 'enable_fastcgi_finish_request', 'oauth2_api_enabled', 'webauthn_passwordless_satisfies_mfa',
    'webauthn_login_require_prf', 'webauthn_email_on_add', 'enable_local_password_recovery', 'lapr_allow_self_management',
    'secure_send_api_enabled', 'extension_token_all_auth_types', 'webauthn_provider_enabled', 'offline_vault_personal_folders',
    'offline_vault_totp_allowed',
];

/**
 * Type of a setting in the misc table. What the background tasks schedule by themselves is not stored with the
 * other settings (background_tasks___handler.php), and stays unknown to ConfigManager.
 *
 * @param string $field Setting
 *
 * @return string 'settings' or 'admin'
 */
function pilotSettingType(string $field): string
{
    return preg_match('/^(inactive_users_mgmt|bck_scheduled|bck_externalized)_/', $field) === 1 ? 'settings' : 'admin';
}

/**
 * Subject a decision stands in.
 *
 * @param string $decision Id of the decision
 *
 * @return string Key of PILOT_TOPICS, 'rules' for the end of an observation
 */
function pilotTopicOf(string $decision): string
{
    foreach (PILOT_TOPICS as $topic => ['decisions' => $decisions]) {
        if (in_array($decision, $decisions, true) === true) {
            return $topic;
        }
    }

    return 'rules';
}

/**
 * Names of some directories, as the menu of the administration gives them.
 *
 * @param array<int, string> $kinds 'ldap', 'oauth'
 *
 * @return string
 */
function pilotDirectoryNames(array $kinds): string
{
    return implode(', ', array_map(static fn (string $kind): string => $kind === 'ldap' ? 'LDAP' : 'OAuth2', $kinds));
}

/**
 * Role ids of a setting holding a list, such as mfa_for_roles.
 *
 * @param mixed $value Raw value
 *
 * @return array<int, int>
 */
function pilotRoleList(mixed $value): array
{
    $roles = exportAccessParseRoleIds(str_replace(['"', '&quot;', '[', ']'], '', (string) $value), ',');
    sort($roles);

    return $roles;
}

/**
 * Tell whether a method TeamPass can ask for is in place.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return bool
 */
function pilotHasFactorMethod(array $SETTINGS): bool
{
    return (int) ($SETTINGS['google_authentication'] ?? 0) === 1
        || (int) ($SETTINGS['duo'] ?? 0) === 1
        || (int) ($SETTINGS['yubico_authentication'] ?? 0) === 1;
}

/**
 * Tell whether a second factor is asked to somebody. Same rule as userNeedsMfa() (identify.php), passkeys
 * aside.
 *
 * @param array<string, mixed> $person Entry of the people of the facts
 * @param bool                 $admins A second factor is asked to the administrators
 * @param array<int, int>      $roles  Roles it is asked to, every role when empty
 *
 * @return bool
 */
function pilotFactorIsAsked(array $person, bool $admins, array $roles): bool
{
    if ($person['admin'] === true) {
        return $admins;
    }

    return $person['mfa'] === true && ($roles === [] || array_intersect($roles, $person['roles']) !== []);
}

/**
 * Passwords shown again by the same person because they were hidden too early, one entry for each time a
 * password was needed.
 *
 * @param array<int, array{person: int, item: int, at: int}> $rows Displays, by person, item then time
 *
 * @return array<int, array{person: int, at: int, times: int}>
 */
function pilotShownChains(array $rows): array
{
    $chains = [];
    $last = null;
    $index = -1;
    foreach ($rows as $row) {
        if ($last !== null && isset($chains[$index]) && $last['person'] === $row['person'] && $last['item'] === $row['item']
            && $row['at'] - $last['at'] <= PILOT_AGAIN_SECONDS
        ) {
            $chains[$index] = ['person' => $chains[$index]['person'], 'at' => $chains[$index]['at'], 'times' => $chains[$index]['times'] + 1];
        } else {
            $chains[++$index] = ['person' => $row['person'], 'at' => $row['at'], 'times' => 1];
        }
        $last = $row;
    }

    return $chains;
}

/**
 * Number of displays a need asks for when a password stays longer on screen.
 *
 * @param int $times   Displays it took
 * @param int $seconds Seconds a password was shown
 * @param int $longer  Seconds it would be shown
 *
 * @return int
 */
function pilotDisplaysNeeded(int $times, int $seconds, int $longer): int
{
    return max(1, (int) ceil($times * $seconds / max(1, $longer)));
}

/**
 * Notches of a rule holding a number, from supple to strict. The value in place is always one of them.
 *
 * @param array<int, int>               $values  Usual values
 * @param int                           $current Value in place
 * @param callable(int): string         $label   Text of a value
 * @param callable(int): array<string, string> $settings Settings of a value
 *
 * @return array{steps: array<int, array<string, mixed>>, now: string}
 */
function pilotNumberSteps(array $values, int $current, callable $label, callable $settings): array
{
    $values[] = $current;
    $values = array_values(array_unique($values));
    rsort($values);

    return [
        'steps' => array_map(static fn (int $value): array => [
            'id' => (string) $value,
            'label' => $label($value),
            'value' => $value,
            'settings' => $settings($value),
        ], $values),
        'now' => (string) $current,
    ];
}

/**
 * Rules of the test bench. A rule that cannot be moved here says why in `locked`, with the page that can.
 *
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param array<string, mixed>                                 $facts    What pilotFacts() read
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<string, array<string, mixed>>
 */
function pilotFaders(array $SETTINGS, array $facts, callable $say): array
{
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    $locked = static fn (string $reason, string $page): array => ['steps' => [], 'now' => '', 'advised' => '', 'locked' => $say($reason), 'page' => $page];
    $faders = [];

    // ---- second factor
    $roles = pilotRoleList($SETTINGS['mfa_for_roles'] ?? '');
    $admins = $isOn('admin_2fa_required');
    $step = static fn (string $id, bool $admins, array $roles, string $label): array => [
        'id' => $id,
        'label' => $label,
        'admins' => $admins,
        'roles' => $roles,
        'settings' => ['admin_2fa_required' => $admins ? '1' : '0', 'mfa_for_roles' => $roles === [] ? '' : (string) json_encode($roles)],
    ];
    if (pilotHasFactorMethod($SETTINGS) === false) {
        $faders['factor'] = $locked('pilot_locked_factor', '2fa');
    } else {
        $steps = [];
        if ($roles !== [] || $admins === false) {
            $steps[] = $step('now', $admins, $roles, $roles === []
                ? $say('pilot_step_factor_all_but_admins')
                : pilotNames(pilotRoleTitles($facts, $roles), $say));
            $wider = $roles === [] ? [] : array_values(array_unique(array_merge($roles, $facts['sensitiveRoles'])));
            sort($wider);
            if ($wider !== [] && ($wider !== $roles || $admins === false)) {
                $steps[] = $step('sensitive', true, $wider, $say('pilot_step_factor_sensitive', ['roles' => pilotNames(pilotRoleTitles($facts, $wider), $say)]));
            }
        }
        $steps[] = $step('all', true, [], $say('pilot_step_everyone'));
        $faders['factor'] = ['steps' => $steps, 'now' => (string) $steps[0]['id']];
    }

    // ---- secret links
    $faders['links'] = $isOn('otv_is_enabled') === false
        ? $locked('pilot_locked_links', 'uploads')
        : pilotNumberSteps(
            [7, 3, 2, 1],
            max(1, (int) ($SETTINGS['otv_expiration_period'] ?? 7)),
            static fn (int $days): string => pilotCount($days, 'pilot_days', $say),
            static fn (int $days): array => ['otv_expiration_period' => (string) $days]
        );

    // ---- password on screen
    $faders['shown'] = pilotNumberSteps(
        [30, 15, 8, 4],
        max(0, (int) ($SETTINGS['password_overview_delay'] ?? 0)) ?: 4,
        static fn (int $seconds): string => pilotCount($seconds, 'pilot_seconds', $say),
        static fn (int $seconds): array => ['password_overview_delay' => (string) $seconds]
    );

    // ---- sleeping accounts
    $closing = $isOn('inactive_users_mgmt_enabled');
    $action = (string) ($SETTINGS['inactive_users_mgmt_action'] ?? 'disable');
    if ($closing === true && $action !== 'disable') {
        // The accounts are deleted: a shorter delay is not something to try here
        $faders['away'] = $locked('pilot_locked_away', 'options');
    } else {
        $faders['away'] = pilotNumberSteps(
            [0, 180, 90, 45],
            $closing ? max(1, (int) ($SETTINGS['inactive_users_mgmt_inactivity_days'] ?? PILOT_AWAY_DAYS)) : 0,
            static fn (int $days): string => $days === 0 ? $say('pilot_step_never') : pilotCount($days, 'pilot_days', $say),
            static fn (int $days): array => $days === 0
                ? ['inactive_users_mgmt_enabled' => '0']
                : ['inactive_users_mgmt_enabled' => '1', 'inactive_users_mgmt_inactivity_days' => (string) $days, 'inactive_users_mgmt_action' => 'disable']
        );
        // Never is the most supple of all
        array_unshift($faders['away']['steps'], array_pop($faders['away']['steps']));
    }

    // ---- API and browser extension
    if ($isOn('api') === false) {
        $faders['api'] = $locked('pilot_locked_api', 'api');
    } else {
        $steps = [
            'all' => ['label' => $say('pilot_step_api_all'), 'settings' => ['api' => '1', 'api_enabled_for_new_users' => '1']],
            'known' => ['label' => $say('pilot_step_api_known'), 'settings' => ['api' => '1', 'api_enabled_for_new_users' => '0']],
            // The accounts that never used it lose the access: see pilotApply()
            'used' => ['label' => $say('pilot_step_api_used'), 'settings' => ['api' => '1', 'api_enabled_for_new_users' => '0']],
            'off' => ['label' => $say('pilot_step_off'), 'settings' => ['api' => '0']],
        ];
        $unused = array_filter($facts['people'], static fn (array $person): bool => $person['apiAllowed'] && $person['api'] === false);
        $faders['api'] = [
            'steps' => array_map(static fn (string $id, array $step): array => ['id' => $id] + $step, array_keys($steps), $steps),
            'now' => $isOn('api_enabled_for_new_users') ? 'all' : ($unused === [] ? 'used' : 'known'),
        ];
    }

    // ---- export
    $printers = pilotRoleList($SETTINGS['roles_allowed_to_print_select'] ?? '');
    if ($isOn('allow_print') === false || $printers === []) {
        $faders['print'] = $locked('pilot_locked_print', 'options');
    } else {
        $steps = [[
            'id' => 'now', 'roles' => $printers, 'label' => pilotNames(pilotRoleTitles($facts, $printers), $say),
            'settings' => ['allow_print' => '1', 'roles_allowed_to_print_select' => (string) json_encode($printers)],
        ]];
        $using = pilotPrintingRoles($facts, $printers);
        if ($using !== [] && $using !== $printers) {
            $steps[] = [
                'id' => 'used', 'roles' => $using, 'label' => pilotNames(pilotRoleTitles($facts, $using), $say),
                'settings' => ['allow_print' => '1', 'roles_allowed_to_print_select' => (string) json_encode($using)],
            ];
        }
        $steps[] = ['id' => 'off', 'roles' => [], 'label' => $say('pilot_step_nobody'), 'settings' => ['allow_print' => '0']];
        $faders['print'] = ['steps' => $steps, 'now' => 'now'];
    }

    foreach ($faders as $key => $fader) {
        $faders[$key]['key'] = $key;
        $faders[$key]['advised'] = $fader['steps'] === [] ? '' : pilotAdvisedStep($key, $fader, $SETTINGS, $facts);
    }

    return $faders;
}

/**
 * Smallest set of the allowed roles that keeps the export for everybody who used it.
 *
 * @param array<string, mixed> $facts    What pilotFacts() read
 * @param array<int, int>      $printers Roles allowed to export
 *
 * @return array<int, int>
 */
function pilotPrintingRoles(array $facts, array $printers): array
{
    $left = array_filter($facts['people'], static fn (array $person): bool => $person['prints'] > 0 && array_intersect($person['roles'], $printers) !== []);
    $kept = [];
    while ($left !== []) {
        $score = [];
        foreach ($printers as $role) {
            $score[$role] = count(array_filter($left, static fn (array $person): bool => in_array($role, $person['roles'], true)));
        }
        arsort($score);
        $role = (int) array_key_first($score);
        $kept[] = $role;
        $left = array_filter($left, static fn (array $person): bool => in_array($role, $person['roles'], true) === false);
    }
    sort($kept);

    return $kept;
}

/**
 * Notch the use suggests, '' when it says nothing.
 *
 * @param string               $key      Rule
 * @param array<string, mixed> $fader    Its notches
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<string, mixed> $facts    What pilotFacts() read
 *
 * @return string Id of a notch other than the one in place
 */
function pilotAdvisedStep(string $key, array $fader, array $SETTINGS, array $facts): string
{
    $ids = array_column($fader['steps'], 'id');
    $now = (int) $fader['now'];
    $values = array_column($fader['steps'], 'value');
    $advised = '';

    if ($key === 'factor' && in_array('sensitive', $ids, true)) {
        $asked = null;
        foreach ($fader['steps'] as $step) {
            if ($step['id'] === 'sensitive') {
                $asked = $step;
            }
        }
        $advised = $asked !== null && pilotWithoutFactor($facts, $asked['admins'], $asked['roles'], $SETTINGS) !== [] ? 'sensitive' : '';
    } elseif ($key === 'links') {
        $read = array_filter($facts['links'], static fn (array $link): bool => $link['hours'] !== null);
        if (count($read) >= PILOT_MIN_LINKS) {
            sort($values);
            foreach ($values as $days) {
                $kept = count(array_filter($read, static fn (array $link): bool => $link['hours'] <= $days * 24));
                if ($days < $now && $kept >= count($read) * 0.95) {
                    $advised = (string) $days;
                    break;
                }
            }
        }
    } elseif ($key === 'shown') {
        $displays = array_sum(array_column($facts['shown'], 'times'));
        $again = $displays - count($facts['shown']);
        if ($displays >= PILOT_MIN_SHOWN && $again >= $displays * 0.1) {
            sort($values);
            foreach ($values as $seconds) {
                $left = array_sum(array_map(static fn (array $chain): int => pilotDisplaysNeeded($chain['times'], $now, $seconds) - 1, $facts['shown']));
                // The first value that spares most of the repetitions
                if ($seconds > $now && $left <= $again * 0.35) {
                    $advised = (string) $seconds;
                    break;
                }
            }
        }
    } elseif ($key === 'away') {
        $advised = $now === 0 && pilotSleeping($facts, PILOT_AWAY_DAYS) !== [] ? (string) PILOT_AWAY_DAYS : '';
    } elseif ($facts['covered'] >= PILOT_MIN_DAYS) {
        if ($key === 'api' && in_array($fader['now'], ['all', 'known'], true)) {
            $unused = array_filter($facts['people'], static fn (array $person): bool => $person['apiAllowed'] && $person['api'] === false);
            $advised = $unused !== [] ? 'used' : '';
        } elseif ($key === 'print') {
            $using = in_array('used', $ids, true);
            $nobody = array_sum(array_column($facts['people'], 'prints')) === 0;
            $advised = $using ? 'used' : ($nobody ? 'off' : '');
        }
    }

    return $advised;
}

/**
 * Accounts that did not sign in for a number of days. The administrators are never closed.
 *
 * @param array<string, mixed> $facts What pilotFacts() read
 * @param int                  $days  Days without a sign-in
 *
 * @return array<int, array<string, mixed>>
 */
function pilotSleeping(array $facts, int $days): array
{
    return array_values(array_filter(
        $facts['people'],
        static fn (array $person): bool => $person['admin'] === false && $person['away'] > $days
    ));
}

/**
 * People who would have to add a second factor.
 *
 * @param array<string, mixed> $facts    What pilotFacts() read
 * @param bool                 $admins   Asked to the administrators
 * @param array<int, int>      $roles    Roles it is asked to, every role when empty
 * @param array<string, mixed> $SETTINGS TeamPass settings: the ones already asked are left out
 *
 * @return array<int, array<string, mixed>>
 */
function pilotWithoutFactor(array $facts, bool $admins, array $roles, array $SETTINGS): array
{
    $nowAdmins = (int) ($SETTINGS['admin_2fa_required'] ?? 0) === 1;
    $nowRoles = pilotRoleList($SETTINGS['mfa_for_roles'] ?? '');

    return array_values(array_filter(
        $facts['people'],
        static fn (array $person): bool => $person['factor'] === false
            && pilotFactorIsAsked($person, $admins, $roles)
            && pilotFactorIsAsked($person, $nowAdmins, $nowRoles) === false
    ));
}

/**
 * Titles of roles.
 *
 * @param array<string, mixed> $facts What pilotFacts() read
 * @param array<int, int>      $roles Role ids
 *
 * @return array<int, string>
 */
function pilotRoleTitles(array $facts, array $roles): array
{
    return array_values(array_map(static fn (int $role): string => $facts['roles'][$role] ?? '#' . $role, $roles));
}

/**
 * A short list of names: beyond two, their number.
 *
 * @param array<int, string>                                   $names Names
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return string
 */
function pilotNames(array $names, callable $say): string
{
    if (count($names) > 2) {
        return $say('pilot_n_roles', ['n' => count($names)]);
    }

    return count($names) === 2 ? $say('pilot_two', ['a' => $names[0], 'b' => $names[1]]) : ($names[0] ?? $say('pilot_step_nobody'));
}

/**
 * Text of a number of things. The language file holds <key>_one and <key>_many.
 *
 * @param int                                                  $number How many
 * @param string                                               $key    Language key without its end
 * @param callable(string, array<string, string|int>=): string $say    Text of a language key
 * @param array<string, string|int>                            $more   Other values of the text
 *
 * @return string
 */
function pilotCount(int $number, string $key, callable $say, array $more = []): string
{
    return $say($key . ($number === 1 ? '_one' : '_many'), ['n' => $number] + $more);
}

/**
 * Decisions waiting for the administrator, in no particular order. Each one holds the figures it rests on:
 * without enough of them, there is no decision.
 *
 * `fader` and `step`: it moves this rule. `do`: it runs this action of pilotAct(). `page`: it is settled on
 * another page.
 *
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param array<string, mixed>                                 $facts    What pilotFacts() read
 * @param array<string, array<string, mixed>>                  $faders   Rules, from pilotFaders()
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<string, array<string, mixed>>
 */
function pilotDecisions(array $SETTINGS, array $facts, array $faders, callable $say): array
{
    $decisions = [];
    $add = static function (string $id, string $icon, string $tone, array $texts, array $more = []) use (&$decisions, $say): void {
        $decisions[$id] = [
            'id' => $id,
            'icon' => 'i-lucide-' . $icon,
            'tone' => $tone,
            'kind' => $more['kind'] ?? 'decide',
            'title' => $texts['title'] ?? $say('pilot_' . $id . '_title'),
            'why' => $texts['why'] ?? $say('pilot_' . $id . '_why'),
            'effect' => $texts['effect'] ?? $say('pilot_' . $id . '_effect'),
            'source' => $say('pilot_' . $id . '_source'),
            'action' => $texts['action'] ?? $say('pilot_' . $id . '_action'),
            'from' => $texts['from'] ?? '',
            'to' => $texts['to'] ?? '',
            'minutes' => $more['minutes'] ?? 1,
        ] + array_diff_key($more, ['kind' => 1, 'minutes' => 1]);
    };
    $label = static function (string $key, string $id) use ($faders): string {
        foreach ($faders[$key]['steps'] as $step) {
            if ($step['id'] === $id) {
                return (string) $step['label'];
            }
        }

        return '';
    };
    $change = static fn (string $key): array => ['from' => $label($key, $faders[$key]['now']), 'to' => $label($key, $faders[$key]['advised'])];
    $rule = static fn (string $key, array $more = []): array => ['fader' => $key, 'step' => $faders[$key]['advised']] + $more;
    $server = $facts['server'];

    // ---- what cannot wait
    if ($server['pause'] !== null) {
        $add('pause', 'construction', 'error', [
            'why' => $say($server['pause'] === '' ? 'pilot_pause_why' : 'pilot_pause_held'),
            'from' => $say('pilot_pause_from'),
            'to' => $say('pilot_pause_to'),
        ], $server['pause'] === '' ? ['do' => 'pause'] : ['page' => 'options']);
    }
    if ($server['cronAge'] === null || $server['cronAge'] > 600) {
        $add('cron', 'timer-off', 'error', [
            'why' => $server['cronAge'] === null ? $say('pilot_cron_never') : $say('pilot_cron_why', ['time' => pilotDuration($server['cronAge'], $say)]),
        ], ['page' => 'tasks', 'organ' => 'tasks', 'minutes' => 5]);
    }
    if (($server['directoryDown'] ?? []) !== []) {
        $down = array_keys($server['directoryDown']);
        $add('directory', 'book-user', 'error', [
            'title' => $say('pilot_directory_title', ['name' => pilotDirectoryNames($down)]),
            'why' => $say('pilot_directory_why_' . $server['directoryDown'][$down[0]]),
        ], ['page' => $down[0], 'organ' => 'directory', 'minutes' => 10]);
    }
    if ($server['backupDays'] === null || $server['backupDays'] > 7) {
        $add('backup', 'archive', 'error', [
            'why' => $server['backupDays'] === null ? $say('pilot_backup_never') : $say('pilot_backup_why', ['n' => $server['backupDays']]),
        ], ['page' => 'backups', 'organ' => 'backup', 'minutes' => 5]);
    }
    if ($facts['attacker'] !== null) {
        ['ip' => $ip, 'tries' => $tries, 'logins' => $logins] = $facts['attacker'];
        $add('ip', 'ban', 'error', [
            'title' => $say('pilot_ip_title', ['ip' => $ip]),
            'why' => $say('pilot_ip_why', ['n' => $tries, 'accounts' => pilotCount($logins, 'pilot_accounts', $say)]),
            'from' => $say('pilot_ip_from'),
            'to' => $say('pilot_ip_to'),
        ], ['do' => 'block', 'chart' => ['type' => 'pair', 'unit' => $say('pilot_ip_unit'), 'rows' => [
            [$say('pilot_ip_this'), $tries], [$say('pilot_ip_others'), max(0, $facts['refused'] - $tries)],
        ]]]);
    }
    if ($facts['locked'] !== []) {
        $count = count($facts['locked']);
        $add('unlock', 'lock-open', 'warning', [
            'title' => $count === 1 ? $say('pilot_unlock_title_one', ['name' => $facts['locked'][0]['name']]) : $say('pilot_unlock_title_many', ['n' => $count]),
            'why' => $say('pilot_unlock_why', ['names' => implode(', ', array_column(array_slice($facts['locked'], 0, 5), 'name'))]),
            'from' => $say('pilot_unlock_from'),
            'to' => $say('pilot_unlock_to'),
        ], ['do' => 'unlock', 'final' => true]);
    }

    if ($server['altered'] > 0) {
        $add('files', 'file-warning', 'error', [
            'title' => pilotCount($server['altered'], 'pilot_files_title', $say),
        ], ['page' => 'utilities.health', 'minutes' => 5]);
    }
    if ($facts['chores'] !== []) {
        $add('chores', 'wrench', 'warning', [
            'title' => pilotCount(count($facts['chores']), 'pilot_chores_title', $say),
        ], ['page' => 'admin', 'minutes' => 5, 'list' => $facts['chores']]);
    }

    // ---- what the use says
    if ($faders['links']['advised'] !== '') {
        $read = array_filter($facts['links'], static fn (array $link): bool => $link['hours'] !== null);
        $days = (int) $faders['links']['advised'];
        $kept = count(array_filter($read, static fn (array $link): bool => $link['hours'] <= $days * 24));
        $late = count($read) - $kept;
        $bars = [];
        $start = 0;
        foreach ([1 => '1 h', 6 => '6 h', 24 => '24 h', 48 => $say('pilot_short_days', ['n' => 2]), 72 => $say('pilot_short_days', ['n' => 3]), PHP_INT_MAX => $say('pilot_short_more')] as $end => $text) {
            $bars[] = [
                'label' => $text,
                'value' => count(array_filter($read, static fn (array $link): bool => $link['hours'] > $start && $link['hours'] <= $end || ($start === 0 && $link['hours'] <= 0))),
                'late' => $start >= $days * 24,
            ];
            $start = $end;
        }
        $add('links', 'send', 'primary', [
            'title' => pilotCount($days, 'pilot_links_title', $say),
            'why' => $say('pilot_links_why', ['share' => (int) floor($kept / count($read) * 100), 'days' => pilotCount($days, 'pilot_days', $say)]),
            'effect' => $late === 0 ? $say('pilot_links_none') : pilotCount($late, 'pilot_links_late', $say),
        ] + $change('links'), $rule('links', ['chart' => ['type' => 'bars', 'unit' => $say('pilot_links_unit'), 'rows' => $bars]]));
    }
    if ($faders['shown']['advised'] !== '') {
        $displays = array_sum(array_column($facts['shown'], 'times'));
        $now = (int) $faders['shown']['now'];
        $longer = (int) $faders['shown']['advised'];
        $again = $displays - count($facts['shown']);
        $left = array_sum(array_map(static fn (array $chain): int => pilotDisplaysNeeded($chain['times'], $now, $longer) - 1, $facts['shown']));
        $add('shown', 'eye', 'success', [
            'title' => pilotCount($longer, 'pilot_shown_title', $say),
            'why' => $say('pilot_shown_why', ['again' => $again, 'all' => $displays, 'now' => pilotCount($now, 'pilot_seconds', $say)]),
        ] + $change('shown'), $rule('shown', ['kind' => 'loosen', 'chart' => ['type' => 'pair', 'unit' => $say('pilot_shown_unit'), 'rows' => [
            [$change('shown')['from'], $again], [$change('shown')['to'], $left],
        ]]]));
    }
    if ($faders['factor']['steps'] === []) {
        $bare = array_filter($facts['people'], static fn (array $person): bool => $person['factor'] === false);
        $add('method', 'smartphone', 'warning', [
            'why' => $say('pilot_method_why', ['n' => count($bare), 'all' => count($facts['people'])]),
        ], ['page' => '2fa', 'minutes' => 10]);
    } elseif ($faders['factor']['advised'] !== '') {
        $asked = current(array_filter($faders['factor']['steps'], static fn (array $step): bool => $step['id'] === 'sensitive'));
        $new = pilotWithoutFactor($facts, $asked['admins'], $asked['roles'], $SETTINGS);
        $members = array_values(array_filter($facts['people'], static fn (array $person): bool => pilotFactorIsAsked($person, $asked['admins'], $asked['roles'])));
        $add('factor', 'smartphone', 'warning', [
            'title' => $say('pilot_factor_title', ['roles' => pilotNames(pilotRoleTitles($facts, $asked['roles']), $say)]),
            'why' => $say('pilot_factor_why', ['n' => count($new), 'all' => count($members)]),
            'effect' => pilotCount(count($new), 'pilot_factor_effect', $say),
        ] + $change('factor'), $rule('factor', ['minutes' => 2, 'chart' => ['type' => 'pair', 'unit' => $say('pilot_factor_unit'), 'rows' => [
            [$say('pilot_factor_with'), count($members) - count($new)], [$say('pilot_factor_without'), count($new)],
        ]]]));
    }
    if ($faders['away']['advised'] !== '') {
        $sleeping = pilotSleeping($facts, PILOT_AWAY_DAYS);
        $bands = [];
        foreach ([[90, 180], [180, 365], [365, PHP_INT_MAX]] as [$from, $to]) {
            $bands[] = [
                $say($to === PHP_INT_MAX ? 'pilot_away_year' : 'pilot_away_band', ['from' => $from, 'to' => $to]),
                count(array_filter($sleeping, static fn (array $person): bool => $person['away'] > $from && $person['away'] <= $to)),
            ];
        }
        $add('away', 'moon', 'warning', [
            'title' => pilotCount(count($sleeping), 'pilot_away_title', $say, ['days' => PILOT_AWAY_DAYS]),
            'why' => $say('pilot_away_why', ['n' => max(array_column($sleeping, 'away'))]),
        ] + $change('away'), $rule('away', ['chart' => ['type' => 'lines', 'unit' => $say('pilot_away_unit'), 'rows' => $bands]]));
    }
    if ($faders['api']['advised'] !== '') {
        $allowed = array_filter($facts['people'], static fn (array $person): bool => $person['apiAllowed']);
        $using = count(array_filter($allowed, static fn (array $person): bool => $person['api']));
        $add('api', 'puzzle', 'warning', [
            'why' => $say('pilot_api_why', ['used' => $using, 'unused' => count($allowed) - $using, 'days' => $facts['covered']]),
        ] + $change('api'), $rule('api', ['chart' => ['type' => 'pair', 'unit' => $say('pilot_api_unit'), 'rows' => [
            [$say('pilot_api_used'), $using], [$say('pilot_api_unused'), count($allowed) - $using],
        ]]]));
    }
    if ($faders['print']['advised'] !== '') {
        $printers = pilotRoleList($SETTINGS['roles_allowed_to_print_select'] ?? '');
        $kept = $faders['print']['advised'] === 'used' ? pilotPrintingRoles($facts, $printers) : [];
        $can = static fn (array $roles): int => count(array_filter($facts['people'], static fn (array $person): bool => $person['admin'] === false && array_intersect($roles, $person['roles']) !== []));
        $prints = (int) array_sum(array_column($facts['people'], 'prints'));
        $add('print', 'printer', 'warning', [
            'title' => $kept === [] ? $say('pilot_print_title_off') : $say('pilot_print_title', ['roles' => pilotNames(pilotRoleTitles($facts, $kept), $say)]),
            'why' => $prints === 0 ? $say('pilot_print_unused', ['days' => $facts['covered']]) : $say('pilot_print_why', ['n' => $prints, 'days' => $facts['covered']]),
        ] + $change('print'), $rule('print', ['chart' => ['type' => 'pair', 'unit' => $say('pilot_print_unit'), 'rows' => [
            [$say('pilot_today'), $can($printers)], [$say('pilot_after'), $can($kept)],
        ]]]));
    }

    // ---- what the server could do
    $parallel = max(1, (int) ($SETTINGS['max_parallel_tasks'] ?? 2));
    $tasks = pilotParallelTasks($server['cores'], $parallel, $server['waited']);
    if ($tasks !== $parallel) {
        $more = $tasks > $parallel;
        $add('tasks', 'cpu', $more ? 'primary' : 'warning', [
            'title' => $say($more ? 'pilot_tasks_more' : 'pilot_tasks_less', ['n' => $tasks]),
            'why' => $say($more ? 'pilot_tasks_more_why' : 'pilot_tasks_less_why', ['cores' => $server['cores'], 'n' => $parallel, 'waited' => $server['waited']]),
            'effect' => $say($more ? 'pilot_tasks_more_effect' : 'pilot_tasks_less_effect'),
            'from' => $say('pilot_tasks_n', ['n' => $parallel]),
            'to' => $say('pilot_tasks_n', ['n' => $tasks]),
        ], ['kind' => 'server', 'organ' => 'cores', 'do' => 'tasks']);
    }
    if ($server['redis'] === 'ready') {
        $add('redis', 'zap', 'primary', ['from' => $say('pilot_redis_from'), 'to' => 'Redis'], ['kind' => 'server', 'organ' => 'redis', 'do' => 'redis', 'minutes' => 2]);
    }
    if ($server['gcm'] === true && (int) ($SETTINGS['aes_v2_write_enabled'] ?? 0) !== 1) {
        $add('crypto', 'lock-keyhole', 'primary', ['from' => $say('pilot_crypto_from'), 'to' => 'AES-256-GCM'], ['kind' => 'server', 'organ' => 'crypto', 'do' => 'crypto']);
    }
    if ($server['live'] !== 'on') {
        $add('live', 'radio', 'primary', [
            'why' => $say($server['live'] === 'down' ? 'pilot_live_down' : 'pilot_live_why'),
        ], ['kind' => 'server', 'organ' => 'live', 'page' => 'options', 'minutes' => 5]);
    }
    if ((int) ($SETTINGS['syslog_enable'] ?? 0) !== 1) {
        $add('syslog', 'scroll-text', 'primary', [], ['kind' => 'server', 'organ' => 'syslog', 'page' => 'utilities.logs', 'minutes' => 5]);
    }

    // ---- people
    if ($facts['leaver'] !== null) {
        ['name' => $name, 'items' => $items, 'flagged' => $flagged] = $facts['leaver'];
        $add('leaver', 'log-out', 'warning', [
            'title' => $say('pilot_leaver_title', ['name' => $name]),
            'why' => $say('pilot_leaver_why', ['name' => $name, 'n' => $items]),
            'effect' => pilotCount($items, 'pilot_leaver_effect', $say),
            'action' => pilotCount($items, 'pilot_leaver_action', $say),
        ], ['do' => 'leaver', 'final' => true, 'minutes' => 2, 'chart' => ['type' => 'pair', 'unit' => $say('pilot_leaver_unit'), 'rows' => [
            [$say('pilot_leaver_left'), $items], [$say('pilot_leaver_done'), $flagged],
        ]]]);
    }
    if ($facts['review'] !== null) {
        ['label' => $name, 'pending' => $pending, 'total' => $total] = $facts['review'];
        $add('review', 'clipboard-check', 'warning', [
            'title' => $say('pilot_review_title', ['name' => $name]),
            'why' => $say('pilot_review_why', ['n' => $pending, 'all' => $total]),
        ], ['page' => 'reviews', 'minutes' => 5, 'chart' => ['type' => 'pair', 'unit' => $say('pilot_review_unit'), 'rows' => [
            [$say('pilot_review_done'), $total - $pending], [$say('pilot_review_left'), $pending],
        ]]]);
    }

    return $decisions;
}

/**
 * Tasks to run in parallel on this server. More only when some waited while cores were free, fewer when
 * there are more tasks than cores.
 *
 * @param int $cores    Cores of the server
 * @param int $parallel Tasks in parallel today
 * @param int $waited   Tasks that waited for a place lately
 *
 * @return int
 */
function pilotParallelTasks(int $cores, int $parallel, int $waited): int
{
    if ($parallel > max(2, $cores)) {
        return max(2, $cores);
    }
    // Same bounds as the page of the tasks, and a core left to the pages
    $most = min(5, $cores - 1);

    return $waited > 0 && $most > $parallel ? $most : $parallel;
}

/**
 * A duration in its largest unit.
 *
 * @param int                                                  $seconds Seconds
 * @param callable(string, array<string, string|int>=): string $say     Text of a language key
 *
 * @return string
 */
function pilotDuration(int $seconds, callable $say): string
{
    foreach ([[86400, 'pilot_days'], [3600, 'pilot_hours'], [60, 'pilot_minutes']] as [$unit, $key]) {
        if ($seconds >= $unit) {
            return pilotCount(intdiv($seconds, $unit), $key, $say);
        }
    }

    return pilotCount(max(0, $seconds), 'pilot_seconds', $say);
}

/**
 * Settings to write for the notches chosen on the bench. A notch the server did not propose is refused.
 *
 * @param array<string, array<string, mixed>> $faders Rules, from pilotFaders()
 * @param mixed                               $chosen Rule => id of a notch
 *
 * @return array<string, array<string, mixed>>|null Rule => notch, without the ones in place, null when a choice is unknown
 */
function pilotChosenSteps(array $faders, mixed $chosen): ?array
{
    if (is_array($chosen) === false) {
        return null;
    }
    $steps = [];
    foreach ($chosen as $key => $id) {
        $found = null;
        foreach ($faders[$key]['steps'] ?? [] as $step) {
            if ($step['id'] === (string) (is_scalar($id) ? $id : '')) {
                $found = $step;
            }
        }
        if ($found === null) {
            return null;
        }
        if ($found['id'] !== $faders[$key]['now']) {
            $steps[(string) $key] = $found;
        }
    }

    return $steps;
}

/**
 * Value of a setting as the journal shows it.
 *
 * @param string                                               $field Setting
 * @param string                                               $value Value stored
 * @param array<int, string>                                   $roles Title of each role
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return string
 */
function pilotReadableValue(string $field, string $value, array $roles, callable $say): string
{
    if ($field === 'mfa_for_roles' || $field === 'roles_allowed_to_print_select') {
        $titles = pilotRoleTitles(['roles' => $roles], pilotRoleList($value));

        return $titles === [] ? $say($field === 'mfa_for_roles' ? 'pilot_step_everyone' : 'pilot_step_nobody') : implode(', ', $titles);
    }
    if ($value === '') {
        return $say('pilot_empty');
    }
    if (preg_match('/_is_administrated_by$|_belongs_to_role$/', $field) === 1) {
        return $value === '0' ? $say(str_ends_with($field, '_role') ? 'pilot_no_role' : 'pilot_by_admins') : ($roles[(int) $value] ?? '#' . $value);
    }
    if (in_array($field, PILOT_SWITCHES, true) === true) {
        return $say($value === '1' ? 'yes' : 'no');
    }
    if ($field === 'roles_access_resolution') {
        return $say('pilot_rule_winner_' . ($value === 'permissive' ? 'permissive' : 'restrictive'));
    }
    if ($field === 'task_maximum_run_time' || $field === 'tasks_history_delay') {
        return pilotDuration((int) $value, $say);
    }
    if (preg_match('/^(hourly|daily|monthly|[a-z]+day);(\d{2}:\d{2})/', $value, $plan) === 1) {
        return $say('pilot_plan_' . $plan[1]) . ', ' . $plan[2];
    }
    if (preg_match('/^bck_(?:scheduled|externalized_schedule)_(frequency|dow)$/', $field, $plan) === 1) {
        return $say('pilot_rule_' . ($plan[1] === 'dow' ? 'dow_' : 'often_') . $value);
    }
    if ($field === 'bck_scheduled_email_report_only_failures') {
        return $say('pilot_rule_when_' . $value);
    }

    return mb_strimwidth(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 60, '…');
}
