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
 * Pages of the control centre that settle something, without the database: their rules, written as
 * sentences, and what is checked before a change (pilot_pages.functions.php).
 *
 * @file      pilot_pages_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/pilot_logic.php';

/** Rights a role can give on a folder, in roles_values. '' closes it. */
const PILOT_RIGHTS = ['', 'R', 'NDNE', 'NE', 'ND', 'W'];
/** Rights changed at once, at most: a change must fit in one line of the journal. */
const PILOT_RIGHTS_AT_ONCE = 5000;
/** Settings of the methods a second factor can be asked with. */
const PILOT_METHODS = ['google_authentication', 'duo', 'yubico_authentication'];
/** What an account can do through the API, in the order it is written in the journal: name => column of the api table. */
const PILOT_API_RIGHTS = [
    'read' => 'allowed_to_read', 'create' => 'allowed_to_create', 'update' => 'allowed_to_update', 'delete' => 'allowed_to_delete',
    'pin' => 'extension_pin_required',
];
/** Hours of the day offered to a task. */
const PILOT_HOURS = [
    '00:00', '00:30', '01:00', '01:30', '02:00', '02:30', '03:00', '03:30', '04:00', '04:30', '05:00', '05:30',
    '06:00', '06:30', '07:00', '07:30', '08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '11:00', '11:30',
    '12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30', '17:00', '17:30',
    '18:00', '18:30', '19:00', '19:30', '20:00', '20:30', '21:00', '21:30', '22:00', '22:30', '23:00', '23:30',
];
/** Days of the month offered to a task. */
const PILOT_MONTH_DAYS = [
    '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13', '14', '15', '16', '17', '18', '19', '20', '21', '22', '23', '24', '25', '26',
    '27', '28', '29', '30', '31',
];
/** What an account can be. */
const PILOT_ACCOUNT_STATES = ['open', 'off', 'trash'];

/**
 * Rules of each page. `at`: step of the page the rule stands in. `switch`: setting that turns the rule on.
 * `knobs`: settings changed inside the sentence, with the values offered and the one in use when nothing is
 * stored; a knob with a `unit` holds a number, and `none` is what 0 means; the value of a knob of `roles` is
 * a list of roles (an empty one means nobody with `nobody`, everybody without it), the one of a knob of `time`
 * an hour of the day, the one of a knob of `moment` a format, read as an example, and `per` is what one unit
 * weighs once stored. The values of a knob of `list` come with the settings, given by the page. A number between
 * `least` and `most`, and an hour when it is `free`, are typed. A knob of `map` writes several settings at once, and
 * one of `with` is only said when the other knobs named have these values.
 * `needs`: settings without which the rule does nothing; one of them is enough in `any`, and
 * `filled` lists the ones that only have to be filled in. A need starting with @ is a fact given by the page.
 */
const PILOT_RULES = [
    'accounts' => [
        'asleep' => ['icon' => 'moon', 'switch' => 'inactive_users_mgmt_enabled', 'knobs' => [
            'days' => ['setting' => 'inactive_users_mgmt_inactivity_days', 'values' => ['30', '60', '90', '180', '365'], 'default' => '90', 'unit' => 'days'],
            'grace' => ['setting' => 'inactive_users_mgmt_grace_days', 'values' => ['0', '7', '15', '30'], 'default' => '7', 'unit' => 'after', 'none' => 'at_once'],
            'action' => ['setting' => 'inactive_users_mgmt_action', 'values' => ['disable', 'soft_delete', 'hard_delete'], 'default' => 'disable'],
        ]],
        'leaver' => ['icon' => 'log-out', 'switch' => 'leaver_risk_enabled'],
        'mark' => ['icon' => 'key-round', 'switch' => 'leaver_risk_auto_flag', 'needs' => ['leaver_risk_enabled']],
        'extension' => ['icon' => 'puzzle', 'switch' => 'api_enabled_for_new_users', 'needs' => ['api']],
    ],
    'rights' => [
        'several' => ['icon' => 'layers', 'knobs' => [
            'winner' => ['setting' => 'roles_access_resolution', 'values' => ['restrictive', 'permissive'], 'default' => 'restrictive'],
        ]],
        'inherit' => ['icon' => 'folder-tree', 'switch' => 'subfolder_rights_as_parent'],
        'own' => ['icon' => 'folder-lock', 'switch' => 'enable_pf_feature'],
    ],
    'directories' => [
        'ldap' => ['at' => 'ldap', 'icon' => 'book-user', 'switch' => 'ldap_mode', 'filled' => ['ldap_hosts', 'ldap_bdn', 'ldap_type']],
        'arrive' => ['at' => 'ldap', 'icon' => 'user-check', 'switch' => 'enable_ad_user_auto_creation', 'needs' => ['ldap_mode']],
        'groups' => ['at' => 'ldap', 'icon' => 'users', 'switch' => 'enable_ad_users_with_ad_groups', 'needs' => ['ldap_mode']],
        'beside' => ['at' => 'ldap', 'icon' => 'key-round', 'switch' => 'ldap_and_local_authentication', 'needs' => ['ldap_mode']],
        'oauth' => ['at' => 'oauth', 'icon' => 'book-user', 'switch' => 'oauth2_enabled', 'filled' => ['oauth2_client_id', 'oauth2_client_secret', 'oauth2_client_endpoint']],
        'link' => ['at' => 'oauth', 'icon' => 'user-check', 'switch' => 'oauth2_link_existing_accounts', 'needs' => ['oauth2_enabled']],
        'sync' => ['at' => 'oauth', 'icon' => 'users', 'switch' => 'oauth2_sync_roles', 'needs' => ['oauth2_enabled']],
    ],
    'signin' => [
        'pass' => ['at' => 'pass', 'icon' => 'key-round', 'knobs' => [
            'change' => ['setting' => 'pw_life_duration', 'values' => ['0', '90', '180', '365'], 'default' => '0', 'unit' => 'every', 'none' => 'on_request'],
        ]],
        'passkey' => ['at' => 'pass', 'icon' => 'lock-keyhole', 'knobs' => [
            'passkey' => ['setting' => 'webauthn_login_mode', 'values' => ['0', '1', '2'], 'default' => '0'],
        ]],
        'admins' => ['at' => 'factor', 'icon' => 'shield-alert', 'switch' => 'admin_2fa_required', 'any' => PILOT_METHODS],
        'asked' => ['at' => 'factor', 'icon' => 'smartphone', 'any' => PILOT_METHODS, 'knobs' => [
            'roles' => ['setting' => 'mfa_for_roles', 'values' => [], 'default' => '', 'roles' => true],
        ]],
        'totp' => ['at' => 'factor', 'icon' => 'hourglass', 'switch' => 'google_authentication', 'knobs' => [
            'reset' => ['setting' => 'ga_reset_by_user', 'values' => ['1', '0'], 'default' => '0'],
        ]],
        'duo' => ['at' => 'factor', 'icon' => 'shield-alert', 'switch' => 'duo', 'filled' => ['duo_ikey', 'duo_skey', 'duo_host']],
        'yubico' => ['at' => 'factor', 'icon' => 'key-square', 'switch' => 'yubico_authentication'],
        'session' => ['at' => 'session', 'icon' => 'hourglass', 'knobs' => [
            'time' => ['setting' => 'default_session_expiration_time', 'values' => ['15', '30', '60', '240'], 'default' => '60', 'unit' => 'minutes'],
            'most' => ['setting' => 'maximum_session_expiration_time', 'values' => ['60', '240', '480', '720'], 'default' => '60', 'unit' => 'minutes'],
        ]],
        'https' => ['at' => 'session', 'icon' => 'lock', 'switch' => 'enable_sts'],
        'csp' => ['at' => 'session', 'icon' => 'shield-check', 'knobs' => [
            'policy' => ['setting' => 'web_csp_mode', 'values' => ['off', 'report', 'enforce'], 'default' => 'report'],
        ]],
        'tell' => ['at' => 'session', 'icon' => 'mail', 'switch' => 'enable_send_email_on_user_login'],
        'newplace' => ['at' => 'session', 'icon' => 'shield-alert', 'switch' => 'new_device_login_alert'],
        'shared' => ['at' => 'session', 'icon' => 'users', 'switch' => 'concurrent_web_sessions_enabled'],
    ],
    'blocks' => [
        'tries' => ['icon' => 'lock', 'knobs' => [
            'tries' => ['setting' => 'nb_bad_authentication', 'values' => ['0', '5', '10', '20'], 'default' => '10', 'unit' => 'tries', 'none' => 'no_time'],
            'lock' => ['setting' => 'bruteforce_lock_duration', 'values' => ['10', '30', '60', '1440'], 'default' => '10', 'unit' => 'minutes'],
        ]],
        'address' => ['icon' => 'shield-alert', 'knobs' => [
            'tries' => ['setting' => 'nb_bad_authentication_by_ip', 'values' => ['0', '15', '30', '100'], 'default' => '30', 'unit' => 'tries', 'none' => 'no_time'],
        ]],
        'black' => ['icon' => 'ban', 'switch' => 'network_blacklist_enabled'],
        'white' => ['icon' => 'user-check', 'switch' => 'network_whitelist_enabled'],
        'proxy' => ['icon' => 'server-cog', 'knobs' => [
            'proxy' => ['setting' => 'network_security_mode', 'values' => ['direct', 'reverse_proxy'], 'default' => 'direct'],
        ]],
    ],
    'secrets' => [
        'size' => ['icon' => 'key-round', 'knobs' => [
            'size' => ['setting' => 'pwd_default_length', 'values' => ['12', '16', '20', '24', '32'], 'default' => '14', 'unit' => 'characters'],
        ]],
        'shown' => ['icon' => 'eye', 'knobs' => [
            'shown' => ['setting' => 'password_overview_delay', 'values' => ['4', '8', '15', '30'], 'default' => '4', 'unit' => 'seconds'],
        ]],
        'copied' => ['icon' => 'timer-off', 'knobs' => [
            'copied' => ['setting' => 'clipboard_life_duration', 'values' => ['0', '15', '30', '60'], 'default' => '0', 'unit' => 'seconds_later', 'none' => 'never'],
        ]],
        'leaks' => ['icon' => 'radio', 'switch' => 'hibp_enabled', 'knobs' => [
            'leaks' => ['setting' => 'hibp_check_interval_days', 'values' => ['1', '7', '30', '90'], 'default' => '7', 'unit' => 'days'],
        ]],
        'expire' => ['icon' => 'calendar-clock', 'switch' => 'activate_expiration'],
        'digest' => ['icon' => 'mail', 'switch' => 'security_nudges_email_enabled', 'needs' => ['security_dashboard_enabled', 'security_nudges_enabled'], 'knobs' => [
            'digest' => ['setting' => 'security_nudges_email_frequency_days', 'values' => ['1', '7', '30'], 'default' => '7', 'unit' => 'every'],
        ]],
        'once' => ['icon' => 'send', 'switch' => 'enable_delete_after_consultation'],
    ],
    'api' => [
        'open' => ['at' => 'access', 'icon' => 'puzzle', 'switch' => 'api'],
        'fresh' => ['at' => 'access', 'icon' => 'user-check', 'switch' => 'api_enabled_for_new_users', 'needs' => ['api'], 'knobs' => [
            'may' => ['default' => 'read', 'map' => [
                'read' => ['api_new_users_can_create' => '0', 'api_new_users_can_update' => '0'],
                'create' => ['api_new_users_can_create' => '1', 'api_new_users_can_update' => '0'],
                'update' => ['api_new_users_can_create' => '0', 'api_new_users_can_update' => '1'],
                'both' => ['api_new_users_can_create' => '1', 'api_new_users_can_update' => '1'],
            ]],
        ]],
        'rate' => ['at' => 'access', 'icon' => 'cpu', 'needs' => ['api'], 'knobs' => [
            'rate' => ['setting' => 'api_rate_limit_per_minute', 'values' => ['0', '30', '60', '300'], 'default' => '0', 'unit' => 'requests', 'none' => 'no_limit'],
            'token' => ['setting' => 'api_token_duration', 'values' => ['15', '60', '240', '480'], 'default' => '60', 'unit' => 'minutes'],
        ]],
        'safe' => ['at' => 'access', 'icon' => 'lock', 'switch' => 'api_require_https', 'needs' => ['api']],
        'apisend' => ['at' => 'access', 'icon' => 'send', 'switch' => 'secure_send_api_enabled', 'needs' => ['api', 'otv_is_enabled']],
        'auto' => ['at' => 'extension', 'icon' => 'plug-zap', 'switch' => 'extension_token_all_auth_types', 'needs' => ['api']],
        'pin' => ['at' => 'extension', 'icon' => 'lock-keyhole', 'switch' => 'api_new_users_pin_required', 'needs' => ['api']],
        'passkeys' => ['at' => 'extension', 'icon' => 'key-round', 'switch' => 'webauthn_provider_enabled', 'needs' => ['api'], 'knobs' => [
            'warn' => ['setting' => 'webauthn_email_on_add', 'values' => ['1', '0'], 'default' => '1'],
        ]],
        'offline' => ['at' => 'extension', 'icon' => 'hard-drive', 'switch' => 'offline_vault_enabled', 'needs' => ['api'], 'knobs' => [
            'keep' => ['setting' => 'offline_vault_max_retention_days', 'least' => 1, 'most' => 365, 'default' => '14'],
            'vaulted' => ['setting' => 'offline_vault_roles', 'roles' => true],
            'fetch' => ['setting' => 'offline_vault_min_sync_minutes', 'least' => 15, 'most' => 1440, 'default' => '60'],
        ]],
        'privates' => ['at' => 'extension', 'icon' => 'folder-lock', 'switch' => 'offline_vault_personal_folders', 'needs' => ['api', 'offline_vault_enabled']],
        'codes' => ['at' => 'extension', 'icon' => 'smartphone', 'switch' => 'offline_vault_totp_allowed', 'needs' => ['api', 'offline_vault_enabled']],
        'phone' => ['at' => 'phones', 'icon' => 'smartphone', 'switch' => 'device_pairing_enabled', 'needs' => ['api', '@pairing'], 'knobs' => [
            'life' => ['setting' => 'device_pairing_token_lifetime_days', 'least' => 1, 'most' => 3650, 'default' => '90'],
        ]],
        'catchup' => ['at' => 'phones', 'icon' => 'refresh-cw', 'needs' => ['api'], 'knobs' => [
            'window' => ['setting' => 'offline_sync_window_days', 'values' => ['0', '30', '90', '180', '365'], 'default' => '90', 'unit' => 'days', 'none' => 'no_end'],
        ]],
    ],
    'health' => [
        'pause' => ['icon' => 'construction', 'switch' => 'maintenance_mode'],
        'live' => ['icon' => 'zap', 'switch' => 'websocket_enabled'],
        'redis' => ['icon' => 'cpu', 'switch' => 'redis_session_enabled', 'needs' => ['@redis']],
        'gcm' => ['icon' => 'lock-keyhole', 'switch' => 'aes_v2_write_enabled', 'needs' => ['@gcm']],
    ],
    'tasks' => [
        'para' => ['icon' => 'layers', 'knobs' => [
            'para' => ['setting' => 'max_parallel_tasks', 'values' => ['1', '2', '3', '4', '5'], 'default' => '2', 'unit' => 'tasks'],
            'stop' => ['setting' => 'task_maximum_run_time', 'values' => ['5', '10', '30', '60'], 'default' => '10', 'unit' => 'minutes', 'per' => 60],
        ]],
        'each' => ['icon' => 'calculator', 'knobs' => [
            'keys' => ['setting' => 'items_ops_job_frequency', 'values' => ['1', '5', '15', '30'], 'default' => '1', 'unit' => 'each'],
            'count' => ['setting' => 'items_statistics_job_frequency', 'values' => ['5', '15', '30'], 'default' => '5', 'unit' => 'each'],
        ]],
        'kept' => ['icon' => 'history', 'knobs' => [
            'kept' => ['setting' => 'tasks_history_delay', 'values' => ['1', '7', '30', '90'], 'default' => '7', 'unit' => 'days', 'per' => 86400],
        ]],
        'trace' => ['icon' => 'scroll-text', 'switch' => 'enable_tasks_log', 'knobs' => [
            'trace' => ['setting' => 'tasks_log_retention_delay', 'values' => ['7', '30', '90'], 'default' => '30', 'unit' => 'days'],
        ]],
    ],
    'backups' => [
        'nightly' => ['icon' => 'archive', 'switch' => 'bck_scheduled_enabled', 'knobs' => [
            'often' => ['setting' => 'bck_scheduled_frequency', 'values' => ['daily', 'weekly', 'monthly'], 'default' => 'daily'],
            'dow' => ['setting' => 'bck_scheduled_dow', 'values' => ['1', '2', '3', '4', '5', '6', '7'], 'default' => '1', 'with' => ['often' => 'weekly']],
            'dom' => ['setting' => 'bck_scheduled_dom', 'values' => PILOT_MONTH_DAYS, 'default' => '1', 'day' => true, 'with' => ['often' => 'monthly']],
            'hour' => ['setting' => 'bck_scheduled_time', 'values' => [], 'default' => '02:00', 'time' => true, 'free' => true],
            'keep' => ['setting' => 'bck_scheduled_retention_days', 'values' => [], 'default' => '30', 'least' => 1, 'most' => 3650],
        ]],
        'papers' => ['icon' => 'file-check', 'switch' => 'bck_scheduled_include_documents', 'needs' => ['bck_scheduled_enabled']],
        'verify' => ['icon' => 'shield-check', 'switch' => 'bck_scheduled_verify', 'needs' => ['bck_scheduled_enabled']],
        'report' => ['icon' => 'mail', 'switch' => 'bck_scheduled_email_report_enabled', 'needs' => ['bck_scheduled_enabled'], 'knobs' => [
            'when' => ['setting' => 'bck_scheduled_email_report_only_failures', 'values' => ['0', '1'], 'default' => '0'],
        ]],
        'offsite' => ['at' => 'away', 'icon' => 'timer', 'needs' => ['bck_externalized_enabled'], 'knobs' => [
            // The two settings never go together (externalized_save_settings): the copy that follows a backup wins
            'trigger' => ['default' => 'after', 'map' => [
                'after' => ['bck_externalized_run_after_scheduled' => '1', 'bck_externalized_schedule_enabled' => '0'],
                'own' => ['bck_externalized_run_after_scheduled' => '0', 'bck_externalized_schedule_enabled' => '1'],
                'hand' => ['bck_externalized_run_after_scheduled' => '0', 'bck_externalized_schedule_enabled' => '0'],
            ]],
        ]],
        'offtime' => ['at' => 'away', 'icon' => 'calendar-clock', 'needs' => ['bck_externalized_enabled'], 'knobs' => [
            'often' => ['setting' => 'bck_externalized_schedule_frequency', 'values' => ['daily', 'weekly', 'monthly'], 'default' => 'daily'],
            'dow' => ['setting' => 'bck_externalized_schedule_dow', 'values' => ['1', '2', '3', '4', '5', '6', '7'], 'default' => '1', 'with' => ['often' => 'weekly']],
            'dom' => ['setting' => 'bck_externalized_schedule_dom', 'values' => PILOT_MONTH_DAYS, 'default' => '1', 'day' => true, 'with' => ['often' => 'monthly']],
            'hour' => ['setting' => 'bck_externalized_schedule_time', 'values' => [], 'default' => '02:00', 'time' => true, 'free' => true],
        ]],
        'offform' => ['at' => 'away', 'icon' => 'package', 'needs' => ['bck_externalized_enabled'], 'knobs' => [
            // Only a package can hold the attached files
            'form' => ['default' => 'light', 'map' => [
                'full' => ['bck_externalized_format' => 'tpbackup', 'bck_externalized_include_documents' => '1'],
                'light' => ['bck_externalized_format' => 'tpbackup', 'bck_externalized_include_documents' => '0'],
                'sql' => ['bck_externalized_format' => 'sql', 'bck_externalized_include_documents' => '0'],
            ]],
        ]],
        'offkeep' => ['at' => 'away', 'icon' => 'history', 'needs' => ['bck_externalized_enabled'], 'knobs' => [
            'keep' => ['setting' => 'bck_externalized_retention_days', 'values' => [], 'default' => '30', 'least' => 1, 'most' => 3650],
            'most' => ['setting' => 'bck_externalized_retention_count', 'values' => [], 'default' => '10', 'least' => 1, 'most' => 999],
        ]],
        'offtry' => ['at' => 'away', 'icon' => 'repeat', 'needs' => ['bck_externalized_enabled'], 'knobs' => [
            'tries' => ['setting' => 'bck_externalized_retry_attempts', 'values' => [], 'default' => '3', 'least' => 1, 'most' => 5],
            'gap' => ['setting' => 'bck_externalized_retry_delay_seconds', 'values' => [], 'default' => '5', 'least' => 0, 'most' => 60],
        ]],
    ],
    'emails' => [
        'tell' => ['icon' => 'log-in', 'switch' => 'enable_send_email_on_user_login'],
        'newplace' => ['icon' => 'shield-alert', 'switch' => 'new_device_login_alert'],
        'changed' => ['icon' => 'key-round', 'switch' => 'enable_email_notification_on_user_pw_change'],
        'seen' => ['icon' => 'eye', 'switch' => 'enable_email_notification_on_item_shown'],
        'custom' => ['icon' => 'mail', 'switch' => 'emails_templates_enabled'],
    ],
    'linux' => [
        'lapr' => ['icon' => 'server-cog', 'switch' => 'lapr_enabled'],
        'rotate' => ['icon' => 'refresh-cw', 'switch' => 'lapr_scheduler_enabled', 'needs' => ['lapr_enabled'], 'knobs' => [
            'look' => ['setting' => 'lapr_scheduler_interval_minutes', 'values' => ['5', '15', '30', '60'], 'default' => '5', 'unit' => 'each'],
            'again' => ['setting' => 'lapr_max_retries', 'values' => ['1', '3', '5'], 'default' => '3', 'unit' => 'times'],
        ]],
        'checked' => ['icon' => 'plug-zap', 'switch' => 'lapr_endpoint_checks_enabled', 'needs' => ['lapr_enabled'], 'knobs' => [
            'check' => ['setting' => 'lapr_endpoint_check_interval_minutes', 'values' => ['60', '360', '720', '1440'], 'default' => '1440', 'unit' => 'each'],
        ]],
        'range' => ['icon' => 'shield-alert', 'switch' => 'lapr_allowlist_enabled', 'needs' => ['lapr_enabled'], 'filled' => ['lapr_allowlist']],
        'alert' => ['icon' => 'mail', 'switch' => 'lapr_alert_email_enabled', 'needs' => ['lapr_enabled'], 'filled' => ['lapr_alert_email_recipient']],
        'audit' => ['icon' => 'scroll-text', 'needs' => ['lapr_enabled'], 'knobs' => [
            'audit' => ['setting' => 'lapr_audit_retention_days', 'values' => ['0', '90', '365', '730'], 'default' => '365', 'unit' => 'days', 'none' => 'forever'],
        ]],
    ],
    'reviews' => [
        'review' => ['icon' => 'clipboard-check', 'switch' => 'access_reviews_enabled'],
    ],
    'reports' => [
        'reports' => ['icon' => 'file-check', 'switch' => 'compliance_reports_enabled'],
        'rhythm' => ['icon' => 'calendar-clock', 'switch' => 'rotation_tracking_enabled'],
        'labels' => ['icon' => 'layers', 'switch' => 'data_classification_enabled'],
    ],
    // Repairs only, nothing to settle
    'keys' => [],
    // The log it reads is settled by the page of the logs
    'usage' => [],
    'logs' => [
        'log' => ['icon' => 'eye', 'switch' => 'log_accessed'],
        'syslog' => ['icon' => 'scroll-text', 'switch' => 'syslog_enable', 'filled' => ['syslog_host']],
        'byhand' => ['icon' => 'history', 'switch' => 'insert_manual_entry_item_history'],
        'sends' => ['icon' => 'send', 'knobs' => [
            'sends' => ['setting' => 'secure_send_audit_retention_days', 'values' => ['0', '90', '365', '730'], 'default' => '0', 'unit' => 'days', 'none' => 'forever'],
        ]],
    ],
    // Nothing to settle there
    'trash' => [],
    'sharing' => [
        'share' => ['icon' => 'send', 'switch' => 'otv_is_enabled', 'knobs' => [
            'days' => ['setting' => 'otv_expiration_period', 'values' => ['1', '2', '3', '7', '14', '30'], 'default' => '7', 'unit' => 'days'],
            'views' => ['setting' => 'secure_send_max_views', 'values' => ['1', '3', '5', '10'], 'default' => '5', 'unit' => 'times'],
        ]],
        'note' => ['icon' => 'pencil-line', 'switch' => 'secure_send_allow_notes', 'needs' => ['otv_is_enabled']],
        'phrase' => ['icon' => 'asterisk', 'switch' => 'secure_send_require_passphrase', 'needs' => ['otv_is_enabled']],
        'sender' => ['icon' => 'user-check', 'switch' => 'secure_send_show_sender_name', 'needs' => ['otv_is_enabled']],
        'invite' => ['icon' => 'mail', 'switch' => 'secure_send_allow_email', 'needs' => ['otv_is_enabled']],
        'joined' => ['icon' => 'paperclip', 'switch' => 'secure_send_allow_attachments', 'needs' => ['otv_is_enabled']],
        'export' => ['icon' => 'printer', 'switch' => 'allow_print', 'knobs' => [
            'printers' => ['setting' => 'roles_allowed_to_print_select', 'values' => [], 'default' => '', 'roles' => true, 'nobody' => true],
        ]],
        'anyfile' => ['icon' => 'file-check', 'switch' => 'upload_all_extensions_file'],
        'shrink' => ['icon' => 'image', 'switch' => 'upload_imageresize_options'],
    ],
    'fields' => [
        'extra' => ['icon' => 'layers', 'switch' => 'item_extra_fields'],
        'template' => ['icon' => 'file-check', 'switch' => 'item_creation_templates', 'needs' => ['item_extra_fields']],
    ],
    'identity' => [
        'speak' => ['icon' => 'languages', 'knobs' => [
            'language' => ['setting' => 'default_language', 'values' => [], 'default' => 'english', 'list' => '@languages'],
            'zone' => ['setting' => 'timezone', 'values' => [], 'default' => 'UTC', 'list' => '@zones'],
        ]],
        'dates' => ['icon' => 'calendar-clock', 'knobs' => [
            'date' => ['setting' => 'date_format', 'values' => ['d/m/Y', 'm/d/Y', 'd-M-Y', 'd/m/y', 'm/d/y', 'd-M-y', 'd-m-y', 'Y-m-d'], 'default' => 'd/m/Y', 'moment' => true],
            'hour' => ['setting' => 'time_format', 'values' => ['H:i:s', 'H:i:s a', 'g:i:s a', 'G:i:s'], 'default' => 'H:i:s', 'moment' => true],
        ]],
        'design' => ['icon' => 'sparkles', 'switch' => 'ui_v2'],
        'opinion' => ['icon' => 'message-circle', 'switch' => 'ui_v2_feedback', 'needs' => ['ui_v2']],
        'quick' => ['icon' => 'history', 'switch' => 'show_last_items', 'knobs' => [
            'latest' => ['setting' => 'max_latest_items', 'values' => ['5', '10', '20', '30'], 'default' => '10', 'unit' => 'items'],
        ]],
        'favourite' => ['icon' => 'star', 'switch' => 'enable_favourites'],
        'palette' => ['icon' => 'text-search', 'switch' => 'command_palette_enabled'],
        'bell' => ['icon' => 'bell', 'switch' => 'notification_center_enabled'],
        'tips' => ['icon' => 'lightbulb', 'switch' => 'micro_learning_enabled'],
        'online' => ['icon' => 'users', 'switch' => 'show_online_users_list'],
    ],
    'settings' => [],
    'import' => [
        'bring' => ['icon' => 'file-input', 'switch' => 'allow_import'],
    ],
];

/**
 * What is written by hand on a page, by step: setting => {kind, label, help}. `kind` is 'text', 'number', 'secret',
 * 'switch', 'role' (one of them, or what `none` names) or the list of the values offered. A number goes from `least` to `most`, and is stored with its `suffix`. A value
 * offered reads as the text named by `words`. `default` is what TeamPass follows while nothing is stored. A secret is never sent to the browser nor written in the journal.
 */
const PILOT_FIELDS = [
    'api' => [
        'access' => [
            'origins' => [
                'api_cors_origins' => ['kind' => 'text', 'label' => 'pilot_field_origins', 'help' => 'pilot_field_origins_help'],
            ],
        ],
        'extension' => [
            'address' => [
                'browser_extension_fqdn' => ['kind' => 'text', 'label' => 'pilot_field_server_name', 'help' => 'pilot_field_server_name_help'],
            ],
        ],
    ],
    'backups' => [
        'here' => [
            'folder' => [
                'bck_scheduled_output_dir' => ['kind' => 'text', 'label' => 'pilot_backup_folder', 'help' => 'pilot_backup_folder_help'],
            ],
        ],
    ],
    'directories' => [
        'ldap' => [
            'host' => [
                'ldap_type' => ['kind' => ['ActiveDirectory', 'OpenLDAP'], 'label' => 'settings_ldap_type'],
                'ldap_hosts' => ['kind' => 'text', 'label' => 'pilot_field_hosts'],
                'ldap_port' => ['kind' => 'number', 'label' => 'settings_ldap_port'],
                'ldap_ssl' => ['kind' => 'switch', 'label' => 'settings_ldap_ssl'],
                'ldap_tls' => ['kind' => 'switch', 'label' => 'settings_ldap_tls'],
                'ldap_tls_certificate_check' => ['kind' => ['LDAP_OPT_X_TLS_HARD', 'LDAP_OPT_X_TLS_DEMAND', 'LDAP_OPT_X_TLS_TRY', 'LDAP_OPT_X_TLS_ALLOW', 'LDAP_OPT_X_TLS_NEVER'], 'label' => 'pilot_field_certificate'],
            ],
            'bind' => [
                'ldap_username' => ['kind' => 'text', 'label' => 'pilot_field_reader'],
                'ldap_password' => ['kind' => 'secret', 'label' => 'password'],
            ],
            'find' => [
                'ldap_bdn' => ['kind' => 'text', 'label' => 'pilot_field_base'],
                'ldap_dn_additional_user_dn' => ['kind' => 'text', 'label' => 'pilot_field_below'],
                'ldap_user_attribute' => ['kind' => 'text', 'label' => 'pilot_field_login'],
                'ldap_user_object_filter' => ['kind' => 'text', 'label' => 'pilot_field_filter'],
                'ldap_user_dn_attribute' => ['kind' => 'text', 'label' => 'pilot_field_dn', 'help' => 'pilot_field_dn_help'],
            ],
            'door' => [
                'ldap_allowed_login_group_dn' => ['kind' => 'text', 'label' => 'pilot_field_door'],
                'ldap_allowed_login_group_mode' => ['kind' => ['group', 'user'], 'label' => 'pilot_field_door_mode'],
            ],
            'role' => [
                'ldap_guid_attibute' => ['kind' => 'text', 'label' => 'pilot_field_guid', 'help' => 'pilot_field_guid_help'],
                'ldap_group_objectclasses_attibute' => ['kind' => 'text', 'label' => 'pilot_field_classes', 'help' => 'pilot_field_classes_help'],
                'ldap_new_user_is_administrated_by' => ['kind' => 'role', 'label' => 'pilot_field_managed', 'help' => 'pilot_field_managed_help', 'none' => 'pilot_by_admins'],
            ],
        ],
        'oauth' => [
            'app' => [
                'oauth2_client_appname' => ['kind' => 'text', 'label' => 'pilot_field_button'],
                'oauth2_client_id' => ['kind' => 'text', 'label' => 'client_id'],
                'oauth2_client_secret' => ['kind' => 'secret', 'label' => 'client_secret'],
            ],
            'login' => [
                'oauth2_tenant_id' => ['kind' => 'text', 'label' => 'tenant_id'],
                'oauth2_client_endpoint' => ['kind' => 'text', 'label' => 'pilot_field_endpoint'],
                'oauth2_client_token' => ['kind' => 'text', 'label' => 'pilot_field_token', 'help' => 'pilot_field_token_help'],
                'oauth2_client_urlResourceOwnerDetails' => ['kind' => 'text', 'label' => 'pilot_field_details', 'help' => 'pilot_field_details_help'],
                'oauth2_client_scopes' => ['kind' => 'text', 'label' => 'pilot_field_scopes', 'help' => 'pilot_field_scopes_help'],
            ],
            'claim' => [
                'oauth2_username_claim' => ['kind' => ['preferred_username', 'email'], 'label' => 'pilot_field_claim'],
                'oauth2_allowed_email_domains' => ['kind' => 'text', 'label' => 'pilot_field_domains'],
            ],
            'join' => [
                'oauth_self_register_groups' => ['kind' => 'text', 'label' => 'pilot_field_groups'],
                'oauth_selfregistered_user_belongs_to_role' => ['kind' => 'role', 'label' => 'pilot_field_joined_role', 'help' => 'pilot_field_joined_role_help', 'none' => 'pilot_no_role'],
                'oauth_new_user_is_administrated_by' => ['kind' => 'role', 'label' => 'pilot_field_managed', 'help' => 'pilot_field_managed_help', 'none' => 'pilot_by_admins'],
                'oauth2_api_enabled' => ['kind' => 'switch', 'label' => 'pilot_field_oauth_api', 'help' => 'pilot_field_oauth_api_help'],
            ],
        ],
    ],
    'signin' => [
        'door' => [
            'pass' => [
                'webauthn_passwordless_satisfies_mfa' => ['kind' => 'switch', 'label' => 'webauthn_passwordless_satisfies_mfa', 'help' => 'webauthn_passwordless_satisfies_mfa_tip', 'default' => '1'],
                'webauthn_login_require_prf' => ['kind' => 'switch', 'label' => 'webauthn_login_require_prf', 'help' => 'webauthn_login_require_prf_tip'],
                'webauthn_email_on_add' => ['kind' => 'switch', 'label' => 'webauthn_email_on_add', 'help' => 'webauthn_email_on_add_tip', 'default' => '1'],
                'webauthn_rp_name' => ['kind' => 'text', 'label' => 'webauthn_rp_name', 'help' => 'webauthn_rp_name_tip'],
                'webauthn_rp_id' => ['kind' => 'text', 'label' => 'webauthn_rp_id', 'help' => 'webauthn_rp_id_tip'],
            ],
            // Each method of the second factor holds its own fields, under the name of its rule
            'totp' => [
                'ga_website_name' => ['kind' => 'text', 'label' => 'pilot_field_issuer', 'help' => 'pilot_field_issuer_help'],
            ],
            'duo' => [
                'duo_host' => ['kind' => 'text', 'label' => 'pilot_field_duo_host'],
                'duo_ikey' => ['kind' => 'secret', 'label' => 'pilot_field_duo_id'],
                'duo_skey' => ['kind' => 'secret', 'label' => 'pilot_field_duo_secret'],
            ],
        ],
    ],
    // The way of the emails itself is saved as a whole (PILOT_MAIL)
    'emails' => [
        'around' => [
            'around' => [
                'email_server_url' => ['kind' => 'text', 'label' => 'pilot_field_mail_address', 'help' => 'pilot_field_mail_address_help'],
                'enable_local_password_recovery' => ['kind' => 'switch', 'label' => 'pilot_field_forgotten', 'help' => 'pilot_field_forgotten_help'],
                'email_debug_level' => ['kind' => ['0', '1', '2', '3', '4'], 'label' => 'pilot_field_trace', 'help' => 'pilot_field_trace_help', 'words' => 'pilot_trace_'],
            ],
        ],
    ],
    'blocks' => [
        'proxy' => [
            'proxy' => [
                'network_security_header' => ['kind' => ['x-forwarded-for', 'x-real-ip'], 'label' => 'network_security_header'],
                'network_trusted_proxies' => ['kind' => 'text', 'label' => 'pilot_field_proxies'],
            ],
        ],
    ],
    'linux' => [
        'linux' => [
            'linux' => [
                'lapr_allowlist' => ['kind' => 'text', 'label' => 'pilot_field_hosts_allowed'],
                'lapr_alert_email_recipient' => ['kind' => 'text', 'label' => 'pilot_field_alert'],
                'lapr_ssh_connect_timeout' => ['kind' => 'number', 'label' => 'lapr_ssh_connect_timeout_setting'],
                'lapr_allow_self_management' => ['kind' => 'switch', 'label' => 'pilot_field_self', 'help' => 'pilot_field_self_help'],
                'lapr_retry_delay_minutes' => ['kind' => 'number', 'label' => 'pilot_field_retry', 'least' => 5, 'default' => '60'],
                'lapr_rate_limit_max_attempts' => ['kind' => 'number', 'label' => 'pilot_field_pace', 'default' => '5'],
                'lapr_rate_limit_window_seconds' => ['kind' => 'number', 'label' => 'pilot_field_pace_over', 'default' => '60'],
                'lapr_rate_limit_block_seconds' => ['kind' => 'number', 'label' => 'pilot_field_pace_wait', 'default' => '300'],
            ],
        ],
    ],
    'tasks' => [
        'engine' => [
            'engine' => [
                'cli_php_binary_path' => ['kind' => 'text', 'label' => 'cli_php_binary_path', 'help' => 'cli_php_binary_path_tip'],
                'maximum_number_of_items_to_treat' => ['kind' => 'number', 'label' => 'pilot_field_batch', 'help' => 'pilot_field_batch_help', 'default' => '1000'],
                'tasks_max_drain_time' => ['kind' => 'number', 'label' => 'tasks_max_drain_time', 'help' => 'tasks_max_drain_time_tip', 'least' => 10, 'most' => 3600, 'default' => '55'],
                'enable_fastcgi_finish_request' => ['kind' => 'switch', 'label' => 'enable_fastcgi_finish_request', 'help' => 'enable_fastcgi_finish_request_tip', 'default' => '1'],
            ],
        ],
    ],
    'logs' => [
        'syslog' => [
            'syslog' => [
                'syslog_host' => ['kind' => 'text', 'label' => 'syslog_host'],
                'syslog_port' => ['kind' => 'number', 'label' => 'syslog_port'],
            ],
        ],
    ],
    'sharing' => [
        'files' => [
            'link' => [
                'otv_subdomain' => ['kind' => 'text', 'label' => 'pilot_field_share_address'],
            ],
            'files' => [
                'upload_maxfilesize' => ['kind' => 'number', 'label' => 'pilot_field_file_size', 'suffix' => 'mb'],
                'upload_docext' => ['kind' => 'text', 'label' => 'pilot_field_docs'],
                'upload_imagesext' => ['kind' => 'text', 'label' => 'pilot_field_images'],
                'upload_pkgext' => ['kind' => 'text', 'label' => 'pilot_field_archives'],
                'upload_otherext' => ['kind' => 'text', 'label' => 'pilot_field_others'],
                'upload_imageresize_width' => ['kind' => 'number', 'label' => 'pilot_field_width'],
                'upload_imageresize_height' => ['kind' => 'number', 'label' => 'pilot_field_height'],
                'upload_imageresize_quality' => ['kind' => 'number', 'label' => 'pilot_field_quality', 'most' => 100],
            ],
        ],
    ],
    'identity' => [
        'brand' => [
            'brand' => [
                'public_entity_name' => ['kind' => 'text', 'label' => 'pilot_field_entity'],
                'custom_login_text' => ['kind' => 'text', 'label' => 'pilot_field_welcome'],
                'custom_logo' => ['kind' => 'text', 'label' => 'pilot_field_logo'],
                'custom_login_background' => ['kind' => 'text', 'label' => 'pilot_field_background'],
            ],
        ],
    ],
    // What no page of its own holds, by theme
    'settings' => [
        'all' => [
            'installation' => [
                'cpassman_url' => ['kind' => 'text', 'label' => 'pilot_setting_cpassman_url'],
                'cpassman_dir' => ['kind' => 'text', 'label' => 'pilot_setting_cpassman_dir'],
                'path_to_upload_folder' => ['kind' => 'text', 'label' => 'pilot_setting_path_to_upload_folder'],
                'path_to_files_folder' => ['kind' => 'text', 'label' => 'pilot_setting_path_to_files_folder'],
                'favicon' => ['kind' => 'text', 'label' => 'pilot_setting_favicon'],
                'get_tp_info' => ['kind' => 'switch', 'label' => 'pilot_setting_get_tp_info', 'help' => 'settings_get_tp_info_tip'],
            ],
            'safety' => [
                'encryptClientServer' => ['kind' => 'switch', 'label' => 'pilot_setting_encryptClientServer'],
                'enable_http_request_login' => ['kind' => 'switch', 'label' => 'pilot_setting_enable_http_request_login'],
                'secure_display_image' => ['kind' => 'switch', 'label' => 'pilot_setting_secure_display_image', 'help' => 'settings_secure_display_image_tip'],
                'pwd_maximum_length' => ['kind' => 'number', 'label' => 'pilot_setting_pwd_maximum_length', 'help' => 'admin_pwd_maximum_length_tip'],
                'transparent_key_recovery_pbkdf2_iterations' => ['kind' => 'number', 'label' => 'pilot_field_iterations', 'help' => 'pilot_field_iterations_help', 'least' => 100000, 'most' => 2000000, 'default' => '100000'],
                'restricted_to' => ['kind' => 'switch', 'label' => 'pilot_setting_restricted_to'],
                'restricted_to_roles' => ['kind' => 'switch', 'label' => 'pilot_setting_restricted_to_roles'],
                'security_dashboard_enabled' => ['kind' => 'switch', 'label' => 'pilot_setting_security_dashboard_enabled', 'help' => 'settings_security_dashboard_tip'],
                'security_dashboard_min_password_length' => ['kind' => 'number', 'label' => 'pilot_setting_security_dashboard_min_password_length', 'help' => 'settings_security_dashboard_min_password_length_tip', 'least' => 0],
                'security_dashboard_overshared_threshold' => ['kind' => 'number', 'label' => 'pilot_setting_security_dashboard_overshared_threshold', 'help' => 'settings_security_dashboard_overshared_tip'],
                'security_nudges_enabled' => ['kind' => 'switch', 'label' => 'pilot_setting_security_nudges_enabled', 'help' => 'settings_security_nudges_tip'],
                'security_nudges_stale_scan_days' => ['kind' => 'number', 'label' => 'pilot_setting_security_nudges_stale_scan_days', 'help' => 'settings_security_nudges_stale_tip'],
            ],
            'items' => [
                'duplicate_folder' => ['kind' => 'switch', 'label' => 'pilot_setting_duplicate_folder'],
                'duplicate_item' => ['kind' => 'switch', 'label' => 'pilot_setting_duplicate_item'],
                'item_duplicate_in_same_folder' => ['kind' => 'switch', 'label' => 'pilot_setting_item_duplicate_in_same_folder'],
                'create_item_without_password' => ['kind' => 'switch', 'label' => 'pilot_setting_create_item_without_password'],
                'upload_zero_byte_file' => ['kind' => 'switch', 'label' => 'pilot_setting_upload_zero_byte_file'],
                'enable_payment_cards' => ['kind' => 'switch', 'label' => 'pilot_setting_enable_payment_cards', 'help' => 'payment_cards_enable_help'],
                'delay_item_edition' => ['kind' => 'number', 'label' => 'pilot_setting_delay_item_edition', 'help' => 'settings_delay_for_item_edition_tip', 'least' => 0],
            ],
            'freedom' => [
                'enable_user_can_create_folders' => ['kind' => 'switch', 'label' => 'pilot_setting_enable_user_can_create_folders'],
                'can_create_root_folder' => ['kind' => 'switch', 'label' => 'pilot_setting_can_create_root_folder'],
                'manager_edit' => ['kind' => 'switch', 'label' => 'pilot_setting_manager_edit'],
                'manager_move_item' => ['kind' => 'switch', 'label' => 'pilot_setting_manager_move_item'],
                'anyone_can_modify' => ['kind' => 'switch', 'label' => 'pilot_setting_anyone_can_modify', 'help' => 'settings_anyone_can_modify_tip'],
                'anyone_can_modify_bydefault' => ['kind' => 'switch', 'label' => 'pilot_setting_anyone_can_modify_bydefault'],
                'enable_massive_move_delete' => ['kind' => 'switch', 'label' => 'pilot_setting_enable_massive_move_delete', 'help' => 'enable_massive_move_delete_tip'],
                'disable_drag_drop' => ['kind' => 'switch', 'label' => 'pilot_setting_disable_drag_drop'],
                'disable_user_edit_profile' => ['kind' => 'switch', 'label' => 'pilot_setting_disable_user_edit_profile'],
                'disable_user_edit_language' => ['kind' => 'switch', 'label' => 'pilot_setting_disable_user_edit_language'],
                'disable_user_edit_timezone' => ['kind' => 'switch', 'label' => 'pilot_setting_disable_user_edit_timezone'],
                'disable_user_edit_tree_load_strategy' => ['kind' => 'switch', 'label' => 'pilot_setting_disable_user_edit_tree_load_strategy'],
            ],
            'display' => [
                'show_only_accessible_folders' => ['kind' => 'switch', 'label' => 'pilot_setting_show_only_accessible_folders', 'help' => 'show_only_accessible_folders_tip'],
                'tree_counters' => ['kind' => 'switch', 'label' => 'pilot_setting_tree_counters', 'help' => 'settings_tree_counters_tip'],
                'show_description' => ['kind' => 'switch', 'label' => 'pilot_setting_show_description'],
                'show_item_data' => ['kind' => 'switch', 'label' => 'pilot_setting_show_item_data', 'help' => 'show_item_data_tip'],
                'copy_to_clipboard_small_icons' => ['kind' => 'switch', 'label' => 'pilot_setting_copy_to_clipboard_small_icons'],
                'show_new_badge' => ['kind' => 'switch', 'label' => 'pilot_setting_show_new_badge', 'help' => 'settings_show_new_badge_tip'],
                'highlight_selected' => ['kind' => 'switch', 'label' => 'pilot_setting_highlight_selected'],
                'highlight_favorites' => ['kind' => 'switch', 'label' => 'pilot_setting_highlight_favorites'],
                'show_corrupted_items_in_list' => ['kind' => 'switch', 'label' => 'pilot_setting_show_corrupted_items_in_list'],
                'limited_search_default' => ['kind' => 'switch', 'label' => 'pilot_setting_limited_search_default'],
                'nb_items_by_query' => ['kind' => 'text', 'label' => 'pilot_setting_nb_items_by_query'],
            ],
            'together' => [
                'enable_kb' => ['kind' => 'switch', 'label' => 'pilot_setting_enable_kb', 'help' => 'settings_kb_tip'],
                'settings_offline_mode' => ['kind' => 'switch', 'label' => 'pilot_setting_settings_offline_mode', 'help' => 'settings_offline_mode_tip'],
                'offline_key_level' => ['kind' => ['0', '20', '38', '48', '60'], 'label' => 'pilot_setting_offline_key_level', 'words' => 'pilot_strength_'],
                'enable_server_password_change' => ['kind' => 'switch', 'label' => 'pilot_setting_enable_server_password_change', 'help' => 'server_password_change_enable_tip'],
            ],
            'machines' => [
                'websocket_host' => ['kind' => 'text', 'label' => 'pilot_setting_websocket_host'],
                'websocket_port' => ['kind' => 'number', 'label' => 'pilot_setting_websocket_port'],
                'redis_host' => ['kind' => 'text', 'label' => 'pilot_setting_redis_host'],
                'redis_port' => ['kind' => 'number', 'label' => 'pilot_setting_redis_port'],
                'redis_prefix' => ['kind' => 'text', 'label' => 'pilot_setting_redis_prefix'],
                'health_logs_mode' => ['kind' => ['auto', 'manual'], 'label' => 'pilot_setting_health_logs_mode', 'words' => 'pilot_found_'],
                'health_webserver_log_path' => ['kind' => 'text', 'label' => 'pilot_setting_health_webserver_log_path'],
                'health_webserver_access_log_path' => ['kind' => 'text', 'label' => 'pilot_setting_health_webserver_access_log_path'],
                'health_php_fpm_log_path' => ['kind' => 'text', 'label' => 'pilot_setting_health_php_fpm_log_path'],
                'health_teampass_log_path' => ['kind' => 'text', 'label' => 'pilot_setting_health_teampass_log_path'],
            ],
        ],
    ],
];

/**
 * Rules of a page as they are declared.
 *
 * @param string $page Key of PILOT_RULES
 *
 * @return array<string, array<string, mixed>>
 */
function pilotRulesOf(string $page): array
{
    return PILOT_RULES[$page] ?? [];
}

/**
 * Words of a value inside a sentence.
 *
 * @param string                                               $name  Name of the place in the sentence
 * @param array<string, mixed>                                 $knob  Knob, in PILOT_RULES
 * @param string                                               $value Value of the setting
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return string
 */
function pilotRuleWord(string $name, array $knob, string $value, callable $say): string
{
    if (isset($knob['time']) || isset($knob['least'])) {
        return $value;
    }
    if (isset($knob['day'])) {
        return $say('pilot_plan_day', ['day' => $value]);
    }
    if (isset($knob['moment'])) {
        // The end of the year: no doubt between the day and the month
        return date($value, (int) mktime(17, 5, 9, 12, 31));
    }
    if (isset($knob['unit']) === false) {
        return $say('pilot_rule_' . $name . '_' . $value);
    }
    $number = (int) $value;
    if ($number === 0 && isset($knob['none'])) {
        return $say('pilot_rule_' . $knob['none']);
    }

    $inHours = ['minutes' => 'pilot_rule_hours', 'each' => 'pilot_rule_each_hours'][$knob['unit']] ?? '';

    return $inHours !== '' && $number >= 60 && $number % 60 === 0
        ? pilotCount(intdiv($number, 60), $inHours, $say)
        : pilotCount($number, 'pilot_rule_' . $knob['unit'], $say);
}

/**
 * Settings a knob writes.
 *
 * @param array<string, mixed> $knob Knob, in PILOT_RULES
 *
 * @return array<int, string>
 */
function pilotKnobSettings(array $knob): array
{
    return isset($knob['map']) ? array_keys(reset($knob['map'])) : [(string) $knob['setting']];
}

/**
 * Value of a knob that writes several settings at once.
 *
 * @param array<string, mixed> $knob     Knob, in PILOT_RULES
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string
 */
function pilotMappedValue(array $knob, array $SETTINGS): string
{
    foreach ($knob['map'] as $choice => $values) {
        $stored = array_map(static fn (string $setting): string => trim((string) ($SETTINGS[$setting] ?? '')) ?: '0', array_keys($values));
        if ($stored === array_values($values)) {
            return (string) $choice;
        }
    }

    return $knob['default'];
}

/**
 * Tell whether a value typed fits a knob without a list.
 *
 * @param array<string, mixed> $knob  Knob, in PILOT_RULES
 * @param string               $value Value typed
 *
 * @return bool
 */
function pilotKnobTakes(array $knob, string $value): bool
{
    return isset($knob['least'])
        ? preg_match('/^(0|[1-9]\d{0,8})$/D', $value) === 1 && (int) $value >= $knob['least'] && (int) $value <= $knob['most']
        : isset($knob['free']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value) === 1;
}

/**
 * Tell what a rule lacks to do something.
 *
 * @param array<string, mixed> $rule     Rule, in PILOT_RULES
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return bool
 */
function pilotRuleIsIdle(array $rule, array $SETTINGS): bool
{
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    // The installer stores 0 where nothing was filled in
    $isEmpty = static fn (string $setting): bool => in_array(trim((string) ($SETTINGS[$setting] ?? '')), ['', '0'], true);

    return array_filter($rule['needs'] ?? [], $isOn) !== ($rule['needs'] ?? [])
        || (isset($rule['any']) && array_filter($rule['any'], $isOn) === [])
        || array_filter($rule['filled'] ?? [], $isEmpty) !== [];
}

/**
 * Rules of a page, as sentences.
 *
 * @param string                                               $page     Key of PILOT_RULES
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<int, array<string, mixed>>
 */
function pilotRules(string $page, array $SETTINGS, callable $say): array
{
    $rules = [];
    foreach (pilotRulesOf($page) as $id => $rule) {
        $knobs = [];
        foreach ($rule['knobs'] ?? [] as $name => $knob) {
            // Said only when another knob of the sentence has this value
            $with = isset($knob['with']) ? ['with' => $knob['with']] : [];
            if (isset($knob['map'])) {
                $knobs[$name] = ['value' => pilotMappedValue($knob, $SETTINGS), 'choices' => array_map(static fn (string $choice): array => ['id' => $choice, 'name' => $say('pilot_rule_' . $name . '_' . $choice)], array_keys($knob['map']))];
                continue;
            }
            $stored = trim((string) ($SETTINGS[$knob['setting']] ?? ''));
            if (isset($knob['least']) || isset($knob['free'])) {
                $value = pilotKnobTakes($knob, $stored) ? $stored : $knob['default'];
                $knobs[$name] = ['value' => $value, 'choices' => [['id' => $value, 'name' => $value]], 'typed' => isset($knob['least']) ? 'number' : 'time', 'least' => $knob['least'] ?? null, 'most' => $knob['most'] ?? null];
                continue;
            }
            if (isset($knob['roles'])) {
                $knobs[$name] = ['value' => implode(',', pilotRoleList($stored)), 'choices' => [], 'roles' => true, 'nobody' => $knob['nobody'] ?? false];
                continue;
            }
            $value = $stored === '' ? $knob['default'] : $stored;
            if (isset($knob['list'])) {
                $names = (array) ($SETTINGS[$knob['list']] ?? []) + [$value => $value];
                $knobs[$name] = ['value' => $value, 'choices' => array_map(static fn (string $id, string $word): array => ['id' => $id, 'name' => $word], array_map('strval', array_keys($names)), $names)];
                continue;
            }
            $values = $knob['values'];
            if (isset($knob['unit'])) {
                // A number set elsewhere stays offered as it is
                $value = (string) max(0, $stored === '' ? (int) $value : (int) ceil((int) $value / ($knob['per'] ?? 1)));
                $values = array_values(array_unique(array_merge($values, [$value])));
                sort($values, SORT_NUMERIC);
            } elseif (isset($knob['time'])) {
                $value = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $knob['default'];
                $values = array_values(array_unique(array_merge(PILOT_HOURS, [$value])));
                sort($values);
            }
            $knobs[$name] = [
                'value' => in_array($value, $values, true) ? $value : $knob['default'],
                'choices' => array_map(static fn (string $choice): array => ['id' => $choice, 'name' => pilotRuleWord((string) $name, $knob, $choice, $say)], $values),
            ] + $with;
        }
        $rules[] = [
            'id' => $id,
            'at' => $rule['at'] ?? '',
            'icon' => 'i-lucide-' . $rule['icon'],
            'text' => $say('pilot_rule_' . $id),
            'help' => $say('pilot_rule_' . $id . '_help'),
            'on' => isset($rule['switch']) ? (int) ($SETTINGS[$rule['switch']] ?? 0) === 1 : null,
            'idle' => pilotRuleIsIdle($rule, $SETTINGS) ? $say('pilot_rule_' . $id . '_idle') : '',
            'knobs' => $knobs,
        ];
    }

    return $rules;
}

/**
 * A field as the browser shows it.
 *
 * @param string                                               $setting Setting
 * @param array{kind: string|array<int, string>, label: string, help?: string, suffix?: string, least?: int, most?: int, words?: string, names?: array<string|int, string>} $field Kind and label; `names` are the texts of the values, when they are already known
 * @param string                                               $stored  Value stored
 * @param callable(string, array<string, string|int>=): string $say     Text of a language key
 *
 * @return array<string, mixed> A secret only says whether it is stored
 */
function pilotField(string $setting, array $field, string $stored, callable $say): array
{
    $value = html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (isset($field['suffix'])) {
        $value = (string) (int) $value;
    }
    if ($field['kind'] === 'switch') {
        $value = $value === '1' ? '1' : '0';
    }
    if ((isset($field['words']) || isset($field['names'])) && is_array($field['kind']) && in_array($value, $field['kind'], true) === false) {
        $value = $field['kind'][0];
    }

    return [
        'id' => $setting,
        'kind' => is_array($field['kind']) ? 'choice' : $field['kind'],
        'label' => trim(strip_tags($say($field['label']))),
        'help' => isset($field['help']) ? trim(html_entity_decode(strip_tags($say($field['help'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '',
        'value' => $field['kind'] === 'secret' ? '' : ($field['kind'] === 'text' && $value === '0' ? '' : $value),
        'kept' => $field['kind'] === 'secret' && in_array($value, ['', '0'], true) === false,
        'choices' => is_array($field['kind']) ? array_map(static fn (string $choice): array => ['id' => $choice, 'name' => $field['names'][$choice] ?? $say(($field['words'] ?? 'pilot_choice_') . strtolower(str_replace('-', '_', $choice)))], $field['kind']) : [],
    ];
}

/**
 * Fields of a page, by step.
 *
 * @param string                                               $page     Key of PILOT_FIELDS
 * @param string                                               $part     Part of the page
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings, with the names of the roles in `@roles`
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<string, array<int, array<string, mixed>>> A secret only says whether it is stored
 */
function pilotFields(string $page, string $part, array $SETTINGS, callable $say): array
{
    $steps = [];
    foreach (PILOT_FIELDS[$page][$part] ?? [] as $step => $fields) {
        $steps[$step] = [];
        foreach ($fields as $setting => $field) {
            if ($field['kind'] === 'role') {
                $names = ['0' => $say($field['none'])] + ($SETTINGS['@roles'] ?? []);
                $field = ['kind' => array_map('strval', array_keys($names)), 'names' => $names] + $field;
            }
            $steps[$step][] = pilotField($setting, $field, (string) ($SETTINGS[$setting] ?? $field['default'] ?? ''), $say);
        }
    }

    return $steps;
}

/**
 * Fields to write, checked against the kind of each one.
 *
 * @param string $page  Key of PILOT_FIELDS
 * @param mixed  $asked Setting => value, from the browser
 * @param array<int, int> $roles Roles that exist
 *
 * @return array{settings: array<string, string>, secrets: array<string, string>}|null null when something is
 *         not offered. An empty secret keeps the one stored
 */
function pilotFieldsAsked(string $page, mixed $asked, array $roles = []): ?array
{
    if (is_array($asked) === false || $asked === []) {
        return null;
    }
    $known = [];
    foreach (PILOT_FIELDS[$page] ?? [] as $steps) {
        $known = array_merge($known, ...array_values($steps));
    }
    $sorted = ['settings' => [], 'secrets' => []];
    foreach ($asked as $setting => $value) {
        $kind = $known[$setting]['kind'] ?? null;
        if ($kind === null || is_string($value) === false || mb_strlen($value) > 1000) {
            return null;
        }
        if ($kind === 'secret') {
            if ($value !== '') {
                $sorted['secrets'][$setting] = $value;
            }
            continue;
        }
        $value = trim($value);
        $isFine = match (true) {
            is_array($kind) => in_array($value, $kind, true),
            $kind === 'switch' => in_array($value, ['0', '1'], true),
            $kind === 'role' => $value === '0' || in_array($value, array_map('strval', $roles), true),
            $kind === 'number' => ctype_digit($value) && (int) $value >= ($known[$setting]['least'] ?? 1) && (int) $value <= ($known[$setting]['most'] ?? 65535),
            default => preg_match('/[\x00-\x1F\x7F]/', $value) !== 1,
        };
        if ($isFine === false) {
            return null;
        }
        $sorted['settings'][$setting] = $value . ($known[$setting]['suffix'] ?? '');
    }

    return $sorted;
}

/**
 * Settings to write for the rules an administrator changed.
 *
 * @param string                           $page  Key of PILOT_RULES
 * @param array<int, array<string, mixed>> $rules Rules as they are, from pilotRules()
 * @param mixed                            $asked Rule => {on, knobs}, from the browser
 *
 * @return array<string, string>|null Setting => value, null when a rule or a value is not offered
 */
function pilotRuleSettings(string $page, array $rules, mixed $asked): ?array
{
    if (is_array($asked) === false) {
        return null;
    }
    $rules = array_column($rules, null, 'id');
    $settings = [];
    foreach ($asked as $id => $wanted) {
        $rule = $rules[$id] ?? null;
        if ($rule === null || is_array($wanted) === false) {
            return null;
        }
        $known = pilotRulesOf($page)[$id];
        if (isset($known['switch']) && is_bool($wanted['on'] ?? null)) {
            if ($wanted['on'] !== $rule['on']) {
                $settings[$known['switch']] = $wanted['on'] ? '1' : '0';
            }
        }
        foreach ((array) ($wanted['knobs'] ?? []) as $name => $value) {
            if (is_string($value) && isset($known['knobs'][$name]['roles']) && preg_match('/^(\d+(,\d+)*)?$/', $value) === 1) {
                $list = pilotRoleList($value);
                if (implode(',', $list) !== $rule['knobs'][$name]['value']) {
                    $settings[$known['knobs'][$name]['setting']] = $list === [] ? '' : (string) json_encode($list);
                }
                continue;
            }
            $offered = array_column($rule['knobs'][$name]['choices'] ?? [], 'id');
            if (is_string($value) === false || (in_array($value, $offered, true) === false && pilotKnobTakes($known['knobs'][$name] ?? [], $value) === false)) {
                return null;
            }
            if ($value !== $rule['knobs'][$name]['value'] && isset($known['knobs'][$name]['map'])) {
                $settings = array_merge($settings, $known['knobs'][$name]['map'][$value]);
            } elseif ($value !== $rule['knobs'][$name]['value']) {
                $settings[$known['knobs'][$name]['setting']] = isset($known['knobs'][$name]['per']) ? (string) ((int) $value * $known['knobs'][$name]['per']) : $value;
            }
        }
    }

    return $settings;
}

/**
 * Rights of an account on the API once some of them are changed.
 *
 * @param string $held  A figure for each of PILOT_API_RIGHTS, 1 when it is given
 * @param mixed  $asked Right => true or false, from the browser. The others stay as they are
 *
 * @return string
 */
function pilotApiRightsAfter(string $held, mixed $asked): string
{
    $asked = is_array($asked) ? $asked : [];
    foreach (array_keys(PILOT_API_RIGHTS) as $at => $right) {
        if (is_bool($asked[$right] ?? null)) {
            $held[$at] = $asked[$right] ? '1' : '0';
        }
    }

    return $held;
}

/**
 * Origins the API answers to, as api/index.php compares them.
 *
 * @param string $typed Origins, however they are separated
 *
 * @return string|null Separated by commas, '' for all of them, null when one is not an origin
 */
function pilotOrigins(string $typed): ?string
{
    $origins = [];
    foreach (preg_split('/[\s,;]+/', $typed, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $origin) {
        $origin = strtolower(rtrim($origin, '/'));
        // The browser extensions have a scheme of their own
        if (preg_match('#^[a-z][a-z0-9+.-]*://[a-z0-9._-]+(:\d{1,5})?$#D', $origin) !== 1) {
            return null;
        }
        $origins[] = $origin;
    }

    return implode(',', array_unique($origins));
}

/**
 * Name of the server that identifies its licence, from what is typed: a whole address may be pasted.
 *
 * @param string $typed Name or address
 *
 * @return string|null null when it is not a name. A name good for a local test only is accepted: the page says it
 */
function pilotServerName(string $typed): ?string
{
    $name = strtolower(trim((string) preg_replace('#^https?://([^/:?\#]+).*$#i', '$1', trim($typed)), " ."));

    return $name === '' || preg_match('/^(?=.{1,255}$)[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $name) === 1 ? $name : null;
}

/**
 * Name of the server proposed as long as there is none: the one of its address, or its folder on a local one.
 *
 * @param string $address Address of TeamPass
 *
 * @return string
 */
function pilotServerNameOf(string $address): string
{
    $parts = parse_url(preg_match('#^(https?:)?//#i', $address) === 1 ? $address : 'http://' . $address) ?: [];
    $host = strtolower(trim((string) ($parts['host'] ?? ''), '.[]'));
    $folder = explode('/', trim((string) ($parts['path'] ?? ''), '/'))[0];
    if (in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true)) {
        return $folder !== '' && str_contains($folder, '.php') === false ? $folder : 'localhost';
    }

    return $host;
}

/**
 * Login of an account before it went to the trash, which adds an end to it.
 *
 * @param string $login Login as stored
 *
 * @return string
 */
function pilotLoginBeforeTrash(string $login): string
{
    return (string) preg_replace('/_deleted_\d+$/', '', $login);
}

/**
 * Identifiers sent by the browser.
 *
 * @param mixed $value List of ids
 *
 * @return array<int, int> Without doubles
 */
function pilotIds(mixed $value): array
{
    if (is_array($value) === false) {
        return [];
    }

    return array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $value))));
}

/**
 * Roles of a person once some are added and others removed.
 *
 * @param array<int, int> $held   Roles given by hand
 * @param array<int, int> $add    Roles to give
 * @param array<int, int> $remove Roles to take back
 *
 * @return array<int, int> Sorted
 */
function pilotRolesAfter(array $held, array $add, array $remove): array
{
    $roles = array_values(array_unique(array_merge(array_diff($held, $remove), $add)));
    sort($roles);

    return $roles;
}

/**
 * Rights to write, checked against what the browser showed.
 *
 * @param mixed                 $asked   List of {role, folder, from, to}
 * @param array<int, int>       $roles   Roles that exist
 * @param array<int, int>       $folders Shared folders that exist
 *
 * @return array{before: array<string, string>, after: array<string, string>}|null `role:folder` => right,
 *         null when something is not offered
 */
function pilotRightsAsked(mixed $asked, array $roles, array $folders): ?array
{
    if (is_array($asked) === false || $asked === [] || count($asked) > PILOT_RIGHTS_AT_ONCE) {
        return null;
    }
    $roles = array_flip($roles);
    $folders = array_flip($folders);
    $before = $after = [];
    foreach ($asked as $cell) {
        if (is_array($cell) === false
            || isset($roles[(int) ($cell['role'] ?? 0)], $folders[(int) ($cell['folder'] ?? 0)]) === false
            || in_array($cell['from'] ?? null, PILOT_RIGHTS, true) === false
            || in_array($cell['to'] ?? null, PILOT_RIGHTS, true) === false
        ) {
            return null;
        }
        $key = (int) $cell['role'] . ':' . (int) $cell['folder'];
        $before[$key] = (string) $cell['from'];
        $after[$key] = (string) $cell['to'];
    }

    return ['before' => $before, 'after' => $after];
}

/**
 * Tells whether one of the rights to write gives more than its writer has in the folder.
 *
 * @param array<string, string>            $after `role:folder` => right
 * @param callable(string): array<int, int> $below Folders on which a right exceeds the writer's own
 *
 * @return bool
 */
function pilotRightsExceed(array $after, callable $below): bool
{
    foreach (array_unique($after) as $type) {
        $folders = array_map(static fn (string $key): int => (int) explode(':', $key)[1], array_map('strval', array_keys($after, $type, true)));
        if (array_intersect($folders, $below($type)) !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Address of a list of the network, from its key in the journal.
 *
 * @param string $key `blacklist:address` or `whitelist:address`
 *
 * @return array{0: string, 1: string} List and address
 */
function pilotNetworkKey(string $key): array
{
    [$list, $address] = explode(':', $key . ':', 3);

    return [$list, $address];
}

/**
 * Step of the page of the directories a step of the LDAP test belongs to.
 *
 * @param string $code Code of ldapRunConfigurationTest()
 *
 * @return string Key of PILOT_FIELDS['directories']['ldap']
 */
function pilotTestStep(string $code): string
{
    return match ($code) {
        'ldap_step_settings' => 'host',
        'ldap_step_connection' => 'bind',
        'ldap_step_allowed_group' => 'door',
        'ldap_step_user_search', 'ldap_step_user_enabled', 'ldap_step_bind', 'ldap_step_expiration' => 'find',
        default => 'role',
    };
}

/**
 * Every setting held by the rules or the fields of a page, so that it can be found from the list of all of them.
 *
 * @param array<string, array<int, array<string, mixed>>> $rules  Page => rules, from pilotRules()
 * @param array<string, array<int, array<string, mixed>>> $fields Page => fields, from pilotField()
 * @param array<int, string>                              $roles  Names of the roles, by id
 * @param callable(string): string                        $name   Name of a setting
 * @param callable(string, array<string, string|int>=): string $say Text of a language key
 *
 * @return array<int, array{page: string, id: string, text: string, value: string, names: array<int, string>, settings: array<int, string>}>
 */
function pilotHeldSettings(array $rules, array $fields, array $roles, callable $name, callable $say): array
{
    $held = [];
    foreach ($rules as $page => $list) {
        foreach ($list as $rule) {
            $known = pilotRulesOf($page)[$rule['id']];
            $settings = array_values(array_filter(array_merge([$known['switch'] ?? null], ...array_map('pilotKnobSettings', array_values($known['knobs'] ?? [])))));
            $words = [];
            foreach ($rule['knobs'] as $knob => $place) {
                if (array_filter($place['with'] ?? [], static fn (string $value, string $other): bool => $rule['knobs'][$other]['value'] !== $value, ARRAY_FILTER_USE_BOTH) !== []) {
                    $words['#' . $knob . '#'] = '';
                    continue;
                }
                $titles = array_map(static fn (int $id): string => $roles[$id] ?? '#' . $id, isset($place['roles']) ? pilotRoleList($place['value']) : []);
                $words['#' . $knob . '#'] = isset($place['roles'])
                    ? ($titles === [] ? $say($place['nobody'] ? 'pilot_seen_by_none' : 'pilot_all_roles') : implode(', ', $titles))
                    : (string) (array_column($place['choices'], 'name', 'id')[$place['value']] ?? '');
            }
            $held[] = [
                'page' => $page,
                'id' => $rule['id'],
                'text' => (string) preg_replace('/ {2,}/', ' ', strtr($rule['text'], $words)),
                'value' => $rule['on'] === null ? '' : $say($rule['on'] ? 'pilot_settings_on' : 'pilot_settings_off'),
                'names' => array_map($name, $settings),
                'settings' => $settings,
            ];
        }
    }
    foreach ($fields as $page => $list) {
        foreach ($list as $field) {
            $value = match ($field['kind']) {
                'secret' => $say($field['kept'] ? 'pilot_settings_kept' : 'pilot_settings_empty'),
                'switch' => $say($field['value'] === '1' ? 'pilot_settings_on' : 'pilot_settings_off'),
                'choice' => (string) (array_column($field['choices'], 'name', 'id')[$field['value']] ?? $field['value']),
                default => $field['value'] === '' ? $say('pilot_settings_empty') : $field['value'],
            };
            $held[] = ['page' => $page, 'id' => $field['id'], 'text' => $field['label'], 'value' => $value, 'names' => [$name($field['id'])], 'settings' => [$field['id']]];
        }
    }

    return $held;
}

/**
 * What the refusal of a directory means.
 *
 * @param string $kind    'ldap', 'entra', or 'generic' for another OAuth2 provider
 * @param string $message Its answer
 * @param bool   $answers An answer came, even a refusal
 *
 * @return array{state: string, why: string, detail: string} `state`: 'down', or 'unknown' when only a sign-in can tell
 */
function pilotDirectoryTrouble(string $kind, string $message, bool $answers): array
{
    $isRefused = $kind === 'ldap' ? stripos($message, 'LDAP bind') !== false : preg_match('/invalid_client|AADSTS7000215|AADSTS700016/i', $message) === 1;
    $why = match (true) {
        $answers === false || stripos($message, "Can't contact") !== false => 'silent',
        str_contains($message, 'AADSTS7000222') => 'expired',
        $isRefused => 'refused',
        $kind === 'ldap' => 'silent',
        default => 'error',
    };
    // The numbers that end an answer of Microsoft only serve its support
    $detail = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\s*Trace ID:.*$/s', '', $message)));

    // Another provider may not let an application come alone: that says nothing of the sign-ins
    return ['state' => $kind === 'generic' && $why === 'error' ? 'unknown' : 'down', 'why' => $why, 'detail' => mb_strimwidth($detail, 0, 400, '…')];
}
