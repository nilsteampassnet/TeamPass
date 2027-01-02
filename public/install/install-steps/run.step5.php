<?php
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
 * @file      run.step5.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

if (!defined('TEAMPASS_ROOT')) {
    define('TEAMPASS_ROOT', realpath(__DIR__ . '/../../..'));
}

require TEAMPASS_ROOT . '/app/vendor/autoload.php';
use TeampassClasses\SuperGlobal\SuperGlobal;
use TeampassClasses\PasswordManager\PasswordManager;

// Get some data
require_once TEAMPASS_ROOT . '/app/config/include.php';
// Load functions
include_once(__DIR__ . '/../tp.functions.php');
require_once __DIR__.'/install.functions.php';

$superGlobal = new SuperGlobal();

// GHSA-8xp7-fh3p-5pcr: reject any request that is not a genuine, token-bearing installer step.
installAssertStepAuthorized();

// Initialize variables
$keys = [
    'action',
    'dbHost',
    'dbName',
    'dbLogin',
    'dbPw',
    'dbPort',
    'tablePrefix',
];

// Initialize arrays
$inputData = [];
$filters = [];

// Loop to retrieve POST variables and build arrays
foreach ($keys as $key) {
    $inputData[$key] = $superGlobal->get($key, 'POST') ?? '';
    $filters[$key] = 'trim|escape';
}
$inputData = dataSanitizerForInstall(
    $inputData,
    $filters
);
// A password is used as typed: escaping it would change it
$inputData['dbPw'] = (string) filter_input(INPUT_POST, 'dbPw');

header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// Perform checks
$databaseStatus = checks($inputData);

// Prepare the response
if ($databaseStatus['success'] === true) {
    $response = [
        'success' => true,
        'message' => '<i class="fa-solid fa-check"></i> Done',
    ];
} else {
    $response = [
        'success' => false,
        'message' => $databaseStatus['message'],
    ];
}

// Send the response
echo json_encode($response);


/**
 * Checks the data
 * 
 * @param array $inputData
 * 
 * @return array
 */
function checks($inputData): array
{
    // Initialize database connection
    DB::$host = $inputData['dbHost'];
    DB::$user = $inputData['dbLogin'];
    DB::$password = $inputData['dbPw'];
    DB::$dbName = $inputData['dbName'];
    DB::$port = $inputData['dbPort'];
    DB::$encoding = 'utf8';
    DB::$ssl = null; // Only set SSL when actual certificates are provided 
    DB::$connect_options = array(
        MYSQLI_OPT_CONNECT_TIMEOUT => 10
    );
    // Force connecting to this database
    DB::disconnect();
    DB::useDB($inputData['dbName']);

    // Get installation variables
    $installData = DB::query("SELECT `key`, `value` FROM _install");

    // Convert to array
    $installConfig = [];
    foreach ($installData as $row) {
        $installConfig[$row['key']] = $row['value'];
    }

    $installer = new DatabaseInstaller($inputData, $installConfig);
    $response = $installer->handleAction();
    return $response;

}

class DatabaseInstaller
{
    private $inputData;
    private $installConfig;

    public function __construct($inputData, $installConfig)
    {
        $this->inputData = $inputData;
        $this->installConfig = $installConfig;
    }

    /**
     * Handle the action
     * 
     * @return array
     */
    public function handleAction(): array
    {
        try {
            // GHSA-8xp7-fh3p-5pcr: only dispatch actions on the explicit allow-list, never any
            // method that merely exists on the class.
            $action = (string) $this->inputData['action'];
            if (installIsActionAllowed('step5', $action) && method_exists($this, $action)) {
                // Dynamically call the method corresponding to the action
                $result = call_user_func([$this, $action]);
                // Propagate failure returned by the method
                if (is_array($result) && isset($result['success']) && $result['success'] === false) {
                    return $result;
                }
            } else {
                throw new Exception('Action not recognized: ' . $action);
            }

            return [
                'success' => true,
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Query error occurred: ' . $e->getMessage(),
            ];
        }
    }

    // Vérifier et forcer l'utilisation du moteur InnoDB
    private function checkAndSetInnoDBEngine()
    {
        // Vérifier si InnoDB est disponible
        $engines = DB::query("SHOW ENGINES");
        $innodbAvailable = false;
        $innodbDefault = false;
        
        foreach ($engines as $engine) {
            if (strtolower($engine['Engine']) === 'innodb') {
                $innodbAvailable = true;
                if (in_array(strtolower($engine['Support']), ['default', 'yes'])) {
                    $innodbDefault = (strtolower($engine['Support']) === 'default');
                    break;
                }
            }
        }
        
        if (!$innodbAvailable) {
            throw new Exception('InnoDB storage engine is not available. TeamPass requires InnoDB for proper operation.');
        }
        
        // Récupérer le moteur par défaut actuel
        $defaultEngine = DB::queryFirstRow("SELECT @@default_storage_engine AS engine");
        $currentEngine = strtolower($defaultEngine['engine']);
        
        // Si le moteur par défaut n'est pas InnoDB, le définir pour cette session
        if ($currentEngine !== 'innodb') {
            DB::query("SET default_storage_engine = InnoDB");
            
            // Log pour information
            error_log("TeamPass Installation: Changed default storage engine from {$currentEngine} to InnoDB");
        }
        
        return [
            'innodb_available' => $innodbAvailable,
            'innodb_default' => $innodbDefault,
            'previous_engine' => $currentEngine,
            'changed' => ($currentEngine !== 'innodb'),
            'success' => true,
        ];
    }

    // Migrate to utf8mb4
    private function migrateToUtf8mb4() {
        // Récupérer toutes les tables du préfixe
        $tables = DB::query(
            "SELECT TABLE_NAME 
            FROM information_schema.TABLES 
            WHERE TABLE_SCHEMA = %s 
            AND TABLE_NAME LIKE %s
            AND TABLE_TYPE = 'BASE TABLE'",
            $this->inputData['dbName'],
            $this->inputData['tablePrefix'] . '%'
        );
        
        foreach ($tables as $table) {
            $tableName = $table['TABLE_NAME'];
            
            // Convertir la table en utf8mb4
            DB::query(
                "ALTER TABLE `" . $tableName . "` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
            );
        }
    }

    // Force UTF8
    private function utf8()
    {
        // %c quotes the whole name; %b would split a dotted database name (e.g. "my.teampass") on '.'
        DB::query(
            "ALTER DATABASE %c DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
            $this->inputData['dbName']
        );
        
        // Configurer la connexion actuelle
        DB::query("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    // Create table defuse_passwords
    private function defuse_passwords()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS " . $this->inputData['tablePrefix'] . "defuse_passwords (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `type` varchar(100) NOT NULL,
                `object_id` int(12) NOT NULL,
                `password` text NOT NULL,
                PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table notification
    private function notification()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS " . $this->inputData['tablePrefix'] . "notification (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `item_id` int(12) NOT NULL,
                `user_id` int(12) NOT NULL,
                PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table sharekeys_items
    private function sharekeys_items()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS " . $this->inputData['tablePrefix'] . "sharekeys_items (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `object_id` int(12) NOT NULL,
                `user_id` int(12) NOT NULL,
                `share_key` text NOT NULL,
                `encryption_version` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)',
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY idx_unique_object_user (object_id, user_id),
                KEY `encryption_version` (`encryption_version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    
        // Indexes exist?
        $keyExists = DB::queryFirstField(
            "SELECT COUNT(1) 
                FROM information_schema.STATISTICS 
                WHERE table_schema = DATABASE() 
                AND table_name = %s 
                AND index_name IN ('object_id_idx', 'user_id_idx')",
            $this->inputData['tablePrefix'] . 'sharekeys_items'
        );
    
        if (intval($keyExists) === 0) {
            // Add missing indexes
            DB::query(
                "ALTER TABLE " . $this->inputData['tablePrefix'] . "sharekeys_items 
                    ADD KEY `object_id_idx` (`object_id`),
                    ADD KEY `user_id_idx` (`user_id`);"
            );
        }
    }

    // Create table sharekeys_logs
    private function sharekeys_logs()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS " . $this->inputData['tablePrefix'] . "sharekeys_logs (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `object_id` int(12) NOT NULL,
                `user_id` int(12) NOT NULL,
                `share_key` text NOT NULL,
                `encryption_version` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)',
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY idx_unique_object_user (object_id, user_id),
                KEY `encryption_version` (`encryption_version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    
        // Indexes exist?
        $keyExists = DB::queryFirstField(
            "SELECT COUNT(1) 
                FROM information_schema.STATISTICS 
                WHERE table_schema = DATABASE() 
                AND table_name = %s 
                AND index_name IN ('object_id_idx', 'user_id_idx')",
            $this->inputData['tablePrefix'] . 'sharekeys_logs'
        );
    
        if (intval($keyExists) === 0) {
            // Add missing indexes
            DB::query(
                "ALTER TABLE " . $this->inputData['tablePrefix'] . "sharekeys_logs 
                    ADD KEY `object_id_idx` (`object_id`),
                    ADD KEY `user_id_idx` (`user_id`);"
            );
        }
    }

    // Create table sharekeys_fields
    private function sharekeys_fields()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'sharekeys_fields` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `object_id` int(12) NOT NULL,
                `user_id` int(12) NOT NULL,
                `share_key` text NOT NULL,
                `encryption_version` TINYINT(1) NOT NULL DEFAULT 1 COMMENT "1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)",
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY idx_unique_object_user (object_id, user_id),
                KEY `encryption_version` (`encryption_version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table sharekeys_suggestions
    private function sharekeys_suggestions()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'sharekeys_suggestions` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `object_id` int(12) NOT NULL,
                `user_id` int(12) NOT NULL,
                `share_key` text NOT NULL,
                `encryption_version` TINYINT(1) NOT NULL DEFAULT 1 COMMENT "1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)",
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY idx_unique_object_user (object_id, user_id),
                KEY `encryption_version` (`encryption_version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table sharekeys_files
    private function sharekeys_files()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'sharekeys_files` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `object_id` int(12) NOT NULL,
                `user_id` int(12) NOT NULL,
                `share_key` text NOT NULL,
                `encryption_version` TINYINT(1) NOT NULL DEFAULT 1 COMMENT "1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)",
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY idx_unique_object_user (object_id, user_id),
                KEY `encryption_version` (`encryption_version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table items
    private function items()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "items` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `label` varchar(500) NOT NULL,
            `description` text DEFAULT NULL,
            `pw` text DEFAULT NULL,
            `pw_iv` text DEFAULT NULL,
            `pw_len` int(5) NOT NULL DEFAULT '0',
            `url` text DEFAULT NULL,
            `id_tree` varchar(10) DEFAULT NULL,
            `perso` tinyint(1) NOT null DEFAULT '0',
            `login` varchar(200) DEFAULT NULL,
            `inactif` tinyint(1) NOT null DEFAULT '0',
            `restricted_to` varchar(200) DEFAULT NULL,
            `anyone_can_modify` tinyint(1) NOT null DEFAULT '0',
            `email` varchar(100) DEFAULT NULL,
            `notification` varchar(250) DEFAULT NULL,
            `viewed_no` int(12) NOT null DEFAULT '0',
            `complexity_level` varchar(3) NOT null DEFAULT '-1',
            `auto_update_pwd_frequency` tinyint(2) NOT null DEFAULT '0',
            `renewal_period` INT UNSIGNED NOT NULL DEFAULT 0,
            `auto_update_pwd_next_date` varchar(100) NOT null DEFAULT '0',
            `encryption_type` VARCHAR(20) NOT NULL DEFAULT 'not_set',
            `fa_icon` varchar(100) DEFAULT NULL,
            `favicon_url` VARCHAR(500) NULL DEFAULT NULL,
            `item_key` varchar(500) NOT NULL DEFAULT '-1',
            `created_at` varchar(30) NULL,
            `updated_at` varchar(30) NULL,
            `deleted_at` varchar(30) NULL,
            `hibp_status` tinyint(1) NOT NULL DEFAULT '0',
            `hibp_count` int NOT NULL DEFAULT '0',
            `hibp_checked_at` varchar(30) NULL DEFAULT NULL,
            `revision` INT UNSIGNED NOT NULL DEFAULT '0',
            `revision_changed_at` BIGINT UNSIGNED NULL DEFAULT NULL,
            `api_idempotency_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `restricted_inactif_idx` (`restricted_to`,`inactif`),
            INDEX items_perso_id_idx (`perso`, `id`),
            INDEX idx_items_tree_inactif_deleted (`id_tree`, `inactif`, `deleted_at`),
            UNIQUE KEY `uq_items_api_idempotency` (`api_idempotency_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table log_items
    private function log_items()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "log_items` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `id_item` int(8) NOT NULL,
            `date` varchar(50) NOT NULL,
            `id_user` int(8) NOT NULL,
            `action` varchar(250) NULL,
            `raison` text NULL,
            `old_value` MEDIUMTEXT NULL DEFAULT NULL,
            `encryption_type` VARCHAR(20) NOT NULL DEFAULT 'not_set',
            PRIMARY KEY (`increment_id`),
            INDEX log_items_item_action_user_idx (`id_item`, `action`, `id_user`),
            INDEX idx_log_items_user_action (`id_user`, `action`(30), `date`, `id_item`),
            INDEX idx_log_items_item_action_raison (`id_item`, `action`(30), `raison`(10))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    
        // Indexes exist?
        $keyExists = DB::queryFirstField(
            "SELECT COUNT(1) 
                FROM information_schema.STATISTICS 
                WHERE table_schema = DATABASE() 
                AND table_name = %s 
                AND index_name IN ('teampass_log_items_id_item_IDX')",
            $this->inputData['tablePrefix'] . 'log_items'
        );
    
        if (intval($keyExists) === 0) {
            // Add missing indexes
            DB::query(
                "ALTER TABLE " . $this->inputData['tablePrefix'] . "log_items 
                    ADD KEY `teampass_log_items_id_item_IDX` (`id_item`, `date`);"
            );
        }
    }

    // Create table misc
    private function misc()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "misc` (
            `increment_id` int(12) NOT null AUTO_INCREMENT,
            `type` varchar(50) NOT NULL,
            `intitule` varchar(100) NOT NULL,
            `valeur` MEDIUMTEXT NOT NULL,
            `created_at` varchar(255) NULL DEFAULT NULL,
            `updated_at` varchar(255) NULL DEFAULT NULL,
            `is_encrypted` tinyint(1) NOT NULL DEFAULT '0',
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `uk_type_intitule` (`type`, `intitule`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );

        // include constants
        require_once TEAMPASS_ROOT . '/app/config/include.php';

        $aMiscVal = array(
            array('admin', 'max_latest_items', '10'),
            array('admin', 'enable_favourites', '1'),
            array('admin', 'show_last_items', '1'),
            array('admin', 'enable_pf_feature', '0'),
            array('admin', 'enable_payment_cards', '0'),
            array('admin', 'log_connections', '1'),
            array('admin', 'log_accessed', '1'),
            array('admin', 'time_format', 'H:i:s'),
            array('admin', 'date_format', 'd/m/Y'),
            array('admin', 'duplicate_folder', '0'),
            array('admin', 'item_duplicate_in_same_folder', '0'),
            array('admin', 'duplicate_item', '0'),
            array('admin', 'number_of_used_pw', '3'),
            array('admin', 'manager_edit', '1'),
            array('admin', 'cpassman_dir', TEAMPASS_ROOT),
            array('admin', 'cpassman_url', $this->installConfig['teampassUrl']),
            array('admin', 'favicon', rtrim($this->installConfig['teampassUrl'], '/') . '/favicon.ico'),
            array('admin', 'path_to_upload_folder', TEAMPASS_ROOT . '/storage/upload'),
            array('admin', 'path_to_files_folder', TEAMPASS_ROOT . '/storage/files'),
            array('admin', 'url_to_files_folder', rtrim($this->installConfig['teampassUrl'], '/') . '/storage/files'),
            array('admin', 'activate_expiration', '0'),
            array('admin', 'pw_life_duration', '0'),
            array('admin', 'security_dashboard_enabled', '0'),
            array('admin', 'security_dashboard_overshared_threshold', '10'),
            array('admin', 'security_dashboard_min_password_length', '12'),
            array('admin', 'security_nudges_enabled', '0'),
            array('admin', 'security_nudges_email_enabled', '0'),
            array('admin', 'security_nudges_email_frequency_days', '7'),
            array('admin', 'security_nudges_stale_scan_days', '14'),
            array('admin', 'lapr_enabled', '0'),
            array('admin', 'lapr_allowlist_enabled', '0'),
            array('admin', 'lapr_allowlist', ''),
            array('admin', 'lapr_allow_self_management', '0'),
            array('admin', 'lapr_ssh_connect_timeout', '10'),
            array('admin', 'lapr_rate_limit_max_attempts', '5'),
            array('admin', 'lapr_rate_limit_window_seconds', '60'),
            array('admin', 'lapr_rate_limit_block_seconds', '300'),
            array('admin', 'lapr_alert_email_enabled', '0'),
            array('admin', 'lapr_alert_email_recipient', ''),
            array('admin', 'lapr_scheduler_enabled', '0'),
            array('admin', 'lapr_scheduler_interval_minutes', '5'),
            array('admin', 'lapr_scheduler_next_run_at', '0'),
            array('admin', 'lapr_endpoint_checks_enabled', '1'),
            array('admin', 'lapr_endpoint_check_interval_minutes', '1440'),
            array('admin', 'lapr_max_retries', '3'),
            array('admin', 'lapr_retry_delay_minutes', '60'),
            array('admin', 'lapr_audit_retention_days', '365'),
            array('admin', 'leaver_risk_enabled', '0'),
            array('admin', 'leaver_risk_auto_flag', '0'),
            array('admin', 'compliance_reports_enabled', '0'),
            array('admin', 'rotation_tracking_enabled', '0'),
            array('admin', 'notification_center_enabled', '0'),
            array('admin', 'command_palette_enabled', '0'),
            array('admin', 'micro_learning_enabled', '0'),
            array('admin', 'access_reviews_enabled', '0'),
            array('admin', 'data_classification_enabled', '0'),
            array('admin', 'maintenance_mode', '1'),
            array('admin', 'enable_sts', '0'),
            array('admin', 'encryptClientServer', '1'),
            array('admin', 'teampass_version', TP_VERSION),
            array('admin', 'teampass_version_full', TP_VERSION . '.' . TP_VERSION_MINOR),
            array('admin', 'teampass_schema_level', UPGRADE_MIN_DATE),
            array('admin', 'ldap_mode', '0'),
            array('admin', 'ldap_type', '0'),
            array('admin', 'ldap_user_attribute', '0'),
            array('admin', 'ldap_ssl', '0'),
            array('admin', 'ldap_tls', '0'),
            array('admin', 'ldap_port', '389'),
            array('admin', 'richtext', '0'),
            array('admin', 'allow_print', '0'),
            array('admin', 'roles_allowed_to_print', '0'),
            array('admin', 'show_description', '1'),
            array('admin', 'anyone_can_modify', '0'),
            array('admin', 'anyone_can_modify_bydefault', '0'),
            array('admin', 'nb_bad_authentication', '10'),
            array('admin', 'utf8_enabled', '1'),
            array('admin', 'restricted_to', '0'),
            array('admin', 'restricted_to_roles', '0'),
            array('admin', 'enable_send_email_on_user_login', '0'),
            array('admin', 'new_device_login_alert', '1'),
            array('admin', 'concurrent_web_sessions_enabled', '0'),
            array('admin', 'web_csp_mode', 'report'),
            array('settings', 'bck_scheduled_verify', '1'),
            array('admin', 'enable_user_can_create_folders', '0'),
            array('admin', 'insert_manual_entry_item_history', '0'),
            array('admin', 'enable_kb', '0'),
            array('admin', 'hibp_enabled', '0'),
            array('admin', 'hibp_check_interval_days', '7'),
            array('admin', 'enable_email_notification_on_item_shown', '0'),
            array('admin', 'enable_email_notification_on_user_pw_change', '0'),
            array('admin', 'custom_logo', ''),
            array('admin', 'public_entity_name', ''),
            array('admin', 'custom_login_text', ''),
            array('admin', 'custom_login_background', ''),
            array('admin', 'default_language', 'english'),
            array('admin', 'send_stats', '0'),
            array('admin', 'send_statistics_items', 'stat_country;stat_users;stat_items;stat_items_shared;stat_folders;stat_folders_shared;stat_admins;stat_managers;stat_ro;stat_mysqlversion;stat_phpversion;stat_teampassversion;stat_languages;stat_kb;stat_suggestion;stat_customfields;stat_api;stat_2fa;stat_agses;stat_duo;stat_ldap;stat_syslog;stat_stricthttps;stat_fav;stat_pf;'),
            array('admin', 'send_stats_time', time() - 2592000),
            array('admin', 'get_tp_info', '1'),
            array('admin', 'send_mail_on_user_login', '0'),
            array('cron', 'sending_emails', '0'),
            array('admin', 'nb_items_by_query', 'auto'),
            array('admin', 'enable_delete_after_consultation', '0'),
            array('admin', 'enable_personal_saltkey_cookie', '0'),
            array('admin', 'personal_saltkey_cookie_duration', '31'),
            array('admin', 'email_smtp_server', ''),
            array('admin', 'email_transport', 'smtp'),
            array('admin', 'email_smtp_auth_mode', ''),
            array('admin', 'email_config_revision', bin2hex(random_bytes(16))),
            array('admin', 'email_microsoft_tenant_id', ''),
            array('admin', 'email_microsoft_client_id', ''),
            array('admin', 'email_microsoft_client_secret', '', '1'),
            array('admin', 'email_microsoft_mailbox', ''),
            array('admin', 'email_google_client_id', ''),
            array('admin', 'email_google_client_secret', '', '1'),
            array('admin', 'email_google_sender', ''),
            array('admin', 'email_smtp_auth', ''),
            array('admin', 'email_auth_username', '', '1'),
            array('admin', 'email_auth_pwd', '', '1'),
            array('admin', 'email_port', ''),
            array('admin', 'email_security', ''),
            // Fresh installs verify the SMTP server certificate. Upgraded installs keep '0'
            // (seeded by upgrade_run_3.2.3.php) until the admin opts in.
            array('admin', 'email_smtp_verify_certificate', '1'),
            array('admin', 'email_server_url', ''),
            array('admin', 'email_from', ''),
            array('admin', 'email_from_name', ''),
            array('admin', 'pwd_maximum_length', '40'),
            array('admin', 'google_authentication', '0'),
            array('admin', 'delay_item_edition', '0'),
            array('admin', 'allow_import', '0'),
            array('admin', 'proxy_ip', ''),
            array('admin', 'proxy_port', ''),
            array('admin', 'upload_maxfilesize', '100mb'),
            array('admin', 'upload_docext', 'doc,docx,dotx,xls,xlsx,xltx,rtf,csv,txt,pdf,ppt,pptx,pot,dotx,xltx'),
            array('admin', 'upload_imagesext', 'jpg,jpeg,gif,png'),
            array('admin', 'upload_pkgext', '7z,rar,tar,zip'),
            array('admin', 'upload_otherext', 'sql,xml'),
            array('admin', 'upload_imageresize_options', '1'),
            array('admin', 'upload_imageresize_width', '800'),
            array('admin', 'upload_imageresize_height', '600'),
            array('admin', 'upload_imageresize_quality', '90'),
            array('admin', 'use_md5_password_as_salt', '0'),
            array('admin', 'ga_website_name', 'TeamPass for ChangeMe'),
            array('admin', 'api', '0'),
            array('admin', 'subfolder_rights_as_parent', '0'),
            array('admin', 'show_only_accessible_folders', '0'),
            array('admin', 'enable_suggestion', '0'),
            array('admin', 'otv_expiration_period', '7'),
            array('admin', 'default_session_expiration_time', '60'),
            array('admin', 'duo', '0'),
            array('admin', 'enable_server_password_change', '0'),
            array('admin', 'bck_script_path', TEAMPASS_ROOT . '/backups'),
            array('admin', 'bck_script_filename', 'bck_teampass', '1'),
            array('admin', 'syslog_enable', '0'),
            array('admin', 'syslog_host', 'localhost'),
            array('admin', 'syslog_port', '514'),
            array('admin', 'manager_move_item', '0'),
            array('admin', 'roles_access_resolution', 'restrictive'),
            array('admin', 'ui_v2', '1'),
            array('admin', 'ui_v2_feedback', '1'),
            array('admin', 'create_item_without_password', '0'),
            array('admin', 'otv_is_enabled', '0'),
            array('admin', 'secure_send_allow_notes', '0'),
            array('admin', 'secure_send_max_views', '5'),
            array('admin', 'secure_send_audit_retention_days', '0'),
            array('admin', 'secure_send_require_passphrase', '0'),
            array('admin', 'secure_send_show_sender_name', '1'),
            array('admin', 'secure_send_allow_email', '0'),
            array('admin', 'secure_send_allow_attachments', '0'),
            array('admin', 'secure_send_api_enabled', '0'),
            array('admin', 'agses_authentication_enabled', '0'),
            array('admin', 'item_extra_fields', '0'),
            array('admin', 'saltkey_ante_2127', 'none'),
            array('admin', 'migration_to_2127', 'done'),
            array('admin', 'files_with_defuse', 'done'),
            array('admin', 'timezone', 'UTC'),
            array('admin', 'enable_attachment_encryption', '1'),
            array('admin', 'personal_saltkey_security_level', '50'),
            array('admin', 'ldap_new_user_is_administrated_by', '0'),
            array('admin', 'disable_show_forgot_pwd_link', '0'),
            array('admin', 'enable_local_password_recovery', '1'),
            array('admin', 'offline_key_level', '0'),
            array('admin', 'enable_http_request_login', '0'),
            array('admin', 'ldap_and_local_authentication', '0'),
            array('admin', 'secure_display_image', '1'),
            array('admin', 'upload_zero_byte_file', '0'),
            array('admin', 'upload_all_extensions_file', '0'),
            array('admin', 'bck_script_passkey', '', '1'),
            array('admin', 'admin_2fa_required', '1'),
            array('admin', 'password_overview_delay', '4'),
            array('admin', 'copy_to_clipboard_small_icons', '1'),
            array('admin', 'duo_ikey', '', '1'),
            array('admin', 'duo_skey', '', '1'),
            array('admin', 'duo_host', '', '1'),
            array('admin', 'duo_failmode', 'secure'),
            array('admin', 'roles_allowed_to_print_select', ''),
            array('admin', 'clipboard_life_duration', '30'),
            array('admin', 'mfa_for_roles', ''),
            array('admin', 'tree_counters', '0'),
            array('admin', 'settings_offline_mode', '0'),
            array('admin', 'settings_tree_counters', '0'),
            array('admin', 'enable_massive_move_delete', '0'),
            array('admin', 'email_debug_level', '0'),
            array('admin', 'ga_reset_by_user', ''),
            array('admin', 'onthefly-backup-key', ''),
            array('admin', 'onthefly-restore-key', ''),
            array('admin', 'ldap_user_dn_attribute', ''),
            array('admin', 'ldap_dn_additional_user_dn', ''),
            array('admin', 'ldap_user_object_filter', ''),
            array('admin', 'ldap_bdn', '', '1'),
            array('admin', 'ldap_hosts', '', '1'),
            array('admin', 'ldap_password', '', '1'),
            array('admin', 'ldap_username', ''),
            array('admin', 'api_token_duration', '60'),
            array('admin', 'api_cors_origins', ''),
            array('timestamp', 'last_folder_change', ''),
            array('admin', 'enable_tasks_manager', '1'),
            array('admin', 'task_maximum_run_time', '300'),
            array('admin', 'tasks_manager_refreshing_period', '20'),
            array('admin', 'maximum_number_of_items_to_treat', '100'),
            array('admin', 'number_users_build_cache_tree', '10'),
            array('admin', 'ldap_tls_certificate_check', 'LDAP_OPT_X_TLS_NEVER'),
            array('admin', 'enable_tasks_log', '0'),
            array('admin', 'upgrade_timestamp', time()),
            array('admin', 'enable_ad_users_with_ad_groups', '0'),
            array('admin', 'enable_ad_user_auto_creation', '0'),
            array('admin', 'ldap_guid_attibute', 'objectguid'),
            // A fresh install already stores AD group identifiers in the canonical byte
            // order: the one-shot conversion of upgrade_run_3.2.1.php must never run here.
            array('admin', 'ldap_group_guid_byteorder_fixed', '1'),
            // A fresh install cannot hold the foreign sharekeys on personal items that the
            // remediation of upgrade_run_3.2.1.php cleans: mark it as already done.
            array('admin', 'personal_sharekeys_remediated', '1'),
            array('admin', 'sending_emails_job_frequency', '2'),
            array('admin', 'user_keys_job_frequency', '1'),
            array('admin', 'items_statistics_job_frequency', '5'),
            array('admin', 'users_personal_folder_task', ''),
            array('admin', 'clean_orphan_objects_task', ''),
            array('admin', 'purge_temporary_files_task', ''),
            array('admin', 'rebuild_config_file', ''),
            array('admin', 'reload_cache_table_task', ''),
            array('admin', 'show_corrupted_items_in_list', '0'),
            array('admin', 'maximum_session_expiration_time', '60'),
            array('admin', 'items_ops_job_frequency', '1'),
            array('admin', 'enable_refresh_task_last_execution', '1'),
            array('admin', 'ldap_group_objectclasses_attibute', 'top,groupofuniquenames'),
            array('admin', 'ldap_allowed_login_group_dn', ''),
            array('admin', 'ldap_allowed_login_group_mode', 'group'),
            array('admin', 'pwd_default_length', '14'),
            array('admin', 'tasks_log_retention_delay', '30'),
            array('admin', 'oauth2_enabled', '0'),
            array('admin', 'oauth2_client_id', '', '1'),
            array('admin', 'oauth2_client_secret', '', '1'),
            array('admin', 'oauth2_client_endpoint', ''),
            array('admin', 'oauth2_client_urlResourceOwnerDetails', ''),
            array('admin', 'oauth2_client_token', '', '1'),
            array('admin', 'oauth2_client_scopes', 'openid,profile,email,User.Read,Group.Read.All'),
            array('admin', 'oauth2_client_appname', 'Login with Azure'),
            array('admin', 'oauth2_api_enabled', '0'),
            array('admin', 'oauth2_link_existing_accounts', '0'),
            array('admin', 'oauth2_username_claim', 'preferred_username'),
            array('admin', 'oauth2_allowed_email_domains', ''),
            array('admin', 'oauth2_sync_roles', '0'),
            array('admin', 'extension_token_all_auth_types', '0'),
            array('admin', 'api_enabled_for_new_users', '0'),
            array('admin', 'api_new_users_can_create', '0'),
            array('admin', 'api_new_users_can_update', '0'),
            array('admin', 'api_new_users_pin_required', '0'),
            array('admin', 'device_pairing_schema', '3'),
            array('admin', 'device_pairing_enabled', '0'),
            array('admin', 'device_pairing_token_lifetime_days', '90'),
            array('admin', 'api_require_https', '1'),
            array('admin', 'api_rate_limit_per_minute', '120'),
            array('admin', 'show_item_data', '0'),
            array('admin', 'show_new_badge', '0'),
            array('admin', 'oauth2_tenant_id', '', '1'),
            array('admin', 'limited_search_default', '0'),
            array('admin', 'highlight_selected', '0'),
            array('admin', 'highlight_favorites', '0'),
            array('admin', 'tasks_history_delay', '604800'),
            array('admin', 'cli_php_binary_path', ''),
            array('admin', 'enable_fastcgi_finish_request', '1'),
            array('admin', 'tasks_max_drain_time', '55'),
            // Fresh installs start hardened: AES v2 (authenticated GCM) writes enabled.
            // Upgraded installs keep '0' (seeded by upgrade_run_3.2.1.php) until the
            // admin opts in.
            array('admin', 'aes_v2_write_enabled', '1'),
            array('admin', 'oauth_new_user_is_administrated_by', '0'),
            array('admin', 'oauth_selfregistered_user_belongs_to_role', '0'),
            array('admin', 'oauth_self_register_groups', ''),
            array('admin', 'task_duration_estimation', '0'),
            array('admin', 'transparent_key_recovery_enabled', '1'),
            array('admin', 'transparent_key_recovery_pbkdf2_iterations', '100000'),
            array('admin', 'transparent_key_recovery_integrity_check', '1'),
            array('admin', 'transparent_key_recovery_max_age_days', '730'),
            array('admin', 'browser_extension_key', generateSecureToken(64)),
            array('admin', 'phpseclibv3_native', '1'),
            array('admin', 'inactive_users_mgmt_enabled', '0'),
            array('admin', 'inactive_users_mgmt_inactivity_days', '90'),
            array('admin', 'inactive_users_mgmt_grace_days', '7'),
            array('admin', 'inactive_users_mgmt_action', 'disable'),
            array('admin', 'inactive_users_mgmt_time', '02:00'),
            array('admin', 'inactive_users_mgmt_next_run_at', '0'),
            array('admin', 'inactive_users_mgmt_last_run_at', '0'),
            array('admin', 'inactive_users_mgmt_last_status', ''),
            array('admin', 'inactive_users_mgmt_last_message', ''),
            array('admin', 'inactive_users_mgmt_last_details', ''),
            array('admin', 'websocket_enabled', '0'),
            array('admin', 'websocket_port', '8080'),
            array('admin', 'websocket_host', '127.0.0.1'),
            array('admin', 'redis_session_enabled', '0'),
            array('admin', 'redis_host', '127.0.0.1'),
            array('admin', 'redis_port', '6379'),
            array('admin', 'redis_prefix', 'teampass_sess_'),
            array('admin', 'network_blacklist_enabled', '0'),
            array('admin', 'network_whitelist_enabled', '0'),
            array('admin', 'network_security_mode', 'direct'),
            array('admin', 'network_security_header', 'x-forwarded-for'),
            array('admin', 'network_trusted_proxies', ''),
            array('admin', 'show_online_users_list', '0'),
            array('admin', 'health_logs_mode', 'auto'),
            array('admin', 'health_webserver_log_path', ''),
            array('admin', 'health_webserver_access_log_path', ''),
            array('admin', 'health_teampass_log_path', ''),
            array('admin', 'health_php_fpm_log_path', ''),
            // Kill switch of the emails customization layer. Set to 0 to ignore
            // every stored template without deleting them.
            array('admin', 'emails_templates_enabled', '1'),
            array('admin', 'offline_sync_window_days', '90'),
            // Self-service licence trial. All three are caches or local state; the licence
            // server remains the authority on what was really granted.
            array('admin', 'licence_trial_state', ''),
            array('admin', 'licence_server_discovery', ''),
            array('admin', 'licence_info_budget', ''),
            // Staging escape hatch, not exposed in the interface. Empty means the production
            // licence server.
            array('admin', 'licence_server_base_url', ''),
            // Passkeys. Every feature is off by default; an empty webauthn_rp_id means the
            // host of cpassman_url.
            array('admin', 'webauthn_provider_enabled', '0'),
            array('admin', 'webauthn_email_on_add', '1'),
            // Offline vault of the browser extension: off until an administrator opts in.
            // An empty role list means every role.
            array('admin', 'offline_vault_enabled', '0'),
            array('admin', 'offline_vault_roles', ''),
            array('admin', 'offline_vault_max_retention_days', '14'),
            array('admin', 'offline_vault_totp_allowed', '0'),
            array('admin', 'offline_vault_personal_folders', '1'),
            array('admin', 'offline_vault_min_sync_minutes', '60'),
            array('admin', 'webauthn_login_mode', '0'),
            array('admin', 'webauthn_login_require_prf', '0'),
            array('admin', 'webauthn_passwordless_satisfies_mfa', '1'),
            array('admin', 'webauthn_rp_id', ''),
            array('admin', 'webauthn_rp_name', 'TeamPass')
        );
        foreach ($aMiscVal as $elem) {
            $value = isset($elem[3]) ? $elem[3] : 0;

            // INSERT IGNORE: skip silently if (type, intitule) already exists (UNIQUE constraint)
            DB::query(
                'INSERT IGNORE INTO ' . $this->inputData['tablePrefix'] . 'misc
                 (type, intitule, valeur, created_at, is_encrypted)
                 VALUES (%s, %s, %s, %i, %i)',
                $elem[0],
                $elem[1],
                str_replace("'", '', $elem[2]),
                time(),
                $value
            );
        }
    }

    // Create table nested_tree
    private function nested_tree()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "nested_tree` (
            `id` bigint(20) unsigned NOT null AUTO_INCREMENT,
            `parent_id` int(11) NOT NULL,
            `title` varchar(255) NOT NULL,
            `nleft` int(11) NOT NULL DEFAULT '0',
            `nright` int(11) NOT NULL DEFAULT '0',
            `nlevel` int(11) NOT NULL DEFAULT '0',
            `bloquer_creation` tinyint(1) NOT null DEFAULT '0',
            `bloquer_modification` tinyint(1) NOT null DEFAULT '0',
            `deletion_protected` tinyint(1) NOT null DEFAULT '0',
            `personal_folder` tinyint(1) NOT null DEFAULT '0',
            `renewal_period` int(5) NOT null DEFAULT '0',
            `fa_icon` VARCHAR(100) NOT NULL DEFAULT 'fas fa-folder',
            `fa_icon_selected` VARCHAR(100) NOT NULL DEFAULT 'fas fa-folder-open',
            `color` VARCHAR(20) NOT NULL DEFAULT '',
            `categories` longtext NOT NULL,
            `nb_items_in_folder` int(10) NOT NULL DEFAULT '0',
            `nb_subfolders` int(10) NOT NULL DEFAULT '0',
            `nb_items_in_subfolders` int(10) NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            KEY `nested_tree_parent_id` (`parent_id`),
            KEY `nested_tree_nleft` (`nleft`),
            KEY `nested_tree_nright` (`nright`),
            KEY `nested_tree_nlevel` (`nlevel`),
            KEY `personal_folder_idx` (`personal_folder`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table rights
    private function rights()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "rights` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `tree_id` int(12) NOT NULL,
            `fonction_id` int(12) NOT NULL,
            `authorized` tinyint(1) NOT null DEFAULT '0',
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users
    private function users()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `login` varchar(250) NOT NULL,
            `pw` varchar(250) NOT NULL,
            `derniers` text NULL DEFAULT NULL,
            `key_tempo` varchar(100) NULL DEFAULT NULL,
            `key_tempo_created_at` INT(12) DEFAULT NULL,
            `last_pw_change` varchar(30) NULL DEFAULT NULL,
            `last_pw` text NULL DEFAULT NULL,
            `admin` tinyint(1) NOT null DEFAULT '0',
            `last_connexion` varchar(30) NULL DEFAULT NULL,
            `gestionnaire` int(11) NOT null DEFAULT '0',
            `can_manage_lapr` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'LAPR: user can manage endpoints/accounts/policies (0=no, 1=yes)',
            `email` varchar(250) NOT NULL DEFAULT 'none',
            `personal_folder` int(1) NOT null DEFAULT '0',
            `disabled` tinyint(1) NOT null DEFAULT '0',
            `can_create_root_folder` tinyint(1) NOT null DEFAULT '0',
            `read_only` tinyint(1) NOT null DEFAULT '0',
            `timestamp` varchar(30) NOT null DEFAULT '0',
            `user_language` varchar(50) NOT null DEFAULT '0',
            `name` varchar(100) NULL DEFAULT NULL,
            `lastname` varchar(100) NULL DEFAULT NULL,
            `session_end` varchar(30) NULL DEFAULT NULL,
            `isAdministratedByRole` int(12) NOT null DEFAULT '0',
            `psk` varchar(250) NULL DEFAULT NULL,
            `ga` varchar(50) NULL DEFAULT NULL,
            `ga_temporary_code` VARCHAR(20) NOT NULL DEFAULT 'none',
            `avatar` varchar(250) NULL DEFAULT NULL,
            `avatar_thumb` varchar(250) NULL DEFAULT NULL,
            `upgrade_needed` BOOLEAN NOT NULL DEFAULT FALSE,
            `treeloadstrategy` varchar(30) NOT null DEFAULT 'full',
            `can_manage_all_users` tinyint(1) NOT NULL DEFAULT '0',
            `usertimezone` VARCHAR(50) NOT NULL DEFAULT 'not_defined',
            `agses_usercardid` VARCHAR(50) NOT NULL DEFAULT '0',
            `encrypted_psk` text NULL DEFAULT NULL,
            `user_ip` varchar(50) NOT null DEFAULT 'none',
            `user_ip_lastdate` varchar(50) NULL DEFAULT NULL,
            `yubico_user_key` varchar(100) NOT null DEFAULT 'none',
            `yubico_user_id` varchar(100) NOT null DEFAULT 'none',
            `public_key` TEXT NULL DEFAULT NULL,
            `private_key` TEXT NULL DEFAULT NULL,
            `user_derivation_seed` VARCHAR(64) NULL DEFAULT NULL,
            `private_key_backup` TEXT NULL DEFAULT NULL,
            `key_integrity_hash` VARCHAR(64) NULL DEFAULT NULL,
            `special` VARCHAR(250) NOT NULL DEFAULT 'none',
            `auth_type` VARCHAR(50) NOT NULL DEFAULT 'local',
            `is_ready_for_usage` BOOLEAN NOT NULL DEFAULT FALSE,
            `personal_items_migrated` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Personal items migrated to sharekeys system (0=not migrated, 1=migrated)',
            `otp_provided` BOOLEAN NOT NULL DEFAULT FALSE,
            `ongoing_process_id` VARCHAR(100) NULL DEFAULT NULL,
            `mfa_enabled` tinyint(1) NOT null DEFAULT '1',
            `allow_concurrent_sessions` TINYINT(1) NOT NULL DEFAULT '0' COMMENT 'Several web sessions may be open at once (shared account). 0=no, 1=yes',
            `max_session_duration` INT(6) NULL DEFAULT NULL COMMENT 'Own session maximum in minutes; NULL = maximum_session_expiration_time',
            `inactivity_warned_at` VARCHAR(30) NULL DEFAULT NULL COMMENT 'Inactive users mgmt: warning timestamp',
            `inactivity_action_at` VARCHAR(30) NULL DEFAULT NULL COMMENT 'Inactive users mgmt: action timestamp',
            `inactivity_action` VARCHAR(20) NULL DEFAULT NULL COMMENT 'Inactive users mgmt: action (disable|soft_delete|hard_delete)',
            `inactivity_no_email` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Inactive users mgmt: 1 if no email available to warn user',
            `created_at` varchar(30) NULL DEFAULT NULL,
            `updated_at` varchar(30) NULL DEFAULT NULL,
            `deleted_at` varchar(30) NULL DEFAULT NULL,
            `keys_recovery_time` VARCHAR(500) NULL DEFAULT NULL,
            `aes_iv` TEXT NULL DEFAULT NULL,
            `split_view_mode` tinyint(1) NOT null DEFAULT '0',
            `new_design` tinyint(1) NOT NULL DEFAULT '1',
            `show_subfolders` tinyint(1) NOT NULL DEFAULT '0',
            `onboarding_completed` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'First-run onboarding wizard completed (0=no, 1=done/skipped)',
            `encryption_version` TINYINT(1) NOT NULL DEFAULT 3 COMMENT '1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)',
            `phpseclibv3_migration_completed` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Forced phpseclib v3 migration status (0=not done, 1=completed)',
            `phpseclibv3_migration_task_id` INT(12) NULL DEFAULT NULL COMMENT 'ID of the active phpseclib v3 migration background task',
            `private_key_xss_migration` TINYINT(1) NULL DEFAULT NULL COMMENT 'NULL=not attempted, 1=done: private key uses raw password (xss_clean removed from AES key derivation)',
            `oauth2_identity` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL COMMENT 'OAuth2: sha256(issuer key NUL subject); NULL = not bound yet',
            PRIMARY KEY (`id`),
            UNIQUE KEY `login` (`login`),
            UNIQUE KEY `oauth2_identity` (`oauth2_identity`),
            KEY `idx_last_pw_change` (`last_pw_change`),
            KEY `encryption_version` (`encryption_version`),
            KEY `idx_users_inactivity_action_at` (`inactivity_action_at`),
            KEY `idx_users_inactivity_warned_at` (`inactivity_warned_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );

        require_once TEAMPASS_ROOT . '/app/config/include.php';

        // Hash password
        $passwordManager = new PasswordManager();
        $hashedPassword = $passwordManager->hashPassword($this->installConfig['adminPassword']);

        // check that admin accounts doesn't exist
        $adminExists = DB::queryFirstField(
            "SELECT COUNT(*) FROM ".$this->inputData['tablePrefix']."users WHERE login = %s",
            'admin'
        );

        // Admin account if doesn't exist
        if (intval($adminExists) === 0) {
            DB::insert($this->inputData['tablePrefix'] . 'users', [
                'id'                     => 1,
                'login'                  => 'admin',
                'pw'                     => $hashedPassword,
                'admin'                  => 1,
                'gestionnaire'           => 0,
                'personal_folder'        => 0,
                'email'                  => $this->installConfig['adminEmail'],
                'encrypted_psk'          => '',
                'last_pw_change'         => time(),
                'name'                   => $this->installConfig['adminName'],
                'lastname'               => $this->installConfig['adminLastname'],
                'can_create_root_folder' => 1,
                'public_key'             => 'none',
                'private_key'            => 'none',
                'is_ready_for_usage'     => 1,
                'otp_provided'           => 1,
                'created_at'             => time(),
            ]);
        } else {
            // Update password if admin account exists
            DB::update($this->inputData['tablePrefix'] . 'users', [
                'pw' => $hashedPassword
            ], "login = %s AND id = %i", 'admin', 1);
        }

        // check that API doesn't exist
        $apiUserExists = DB::queryFirstField(
            "SELECT COUNT(*) FROM ".$this->inputData['tablePrefix']."users WHERE id = %i",
            API_USER_ID
        );
        
        if (intval($apiUserExists) === 0) {
            DB::insert($this->inputData['tablePrefix'] . 'users', [
                'id'                     => API_USER_ID,
                'login'                  => 'API',
                'pw'                     => '',
                'derniers'               => '',
                'key_tempo'              => '',
                'last_pw_change'         => '',
                'last_pw'                => '',
                'admin'                  => 1,
                'last_connexion'         => '',
                'gestionnaire'           => 0,
                'email'                  => '',
                'personal_folder'        => 0,
                'is_ready_for_usage'     => 1,
                'otp_provided'           => 0,
                'created_at'             => time(),
            ]);
        }

        // check that OTV doesn't exist
        $otvUserExists = DB::queryFirstField(
            "SELECT COUNT(*) FROM ".$this->inputData['tablePrefix']."users WHERE id = %i",
            OTV_USER_ID
        );

        if (intval($otvUserExists) === 0) {
            DB::insert($this->inputData['tablePrefix'] . 'users', [
                'id'                     => OTV_USER_ID,
                'login'                  => 'OTV',
                'pw'                     => '',
                'derniers'               => '',
                'key_tempo'              => '',
                'last_pw_change'         => '',
                'last_pw'                => '',
                'admin'                  => 1,
                'last_connexion'         => '',
                'gestionnaire'           => 0,
                'email'                  => '',
                'personal_folder'        => 0,
                'is_ready_for_usage'     => 1,
                'otp_provided'           => 0,
                'created_at'             => time(),
            ]);
        }
    }

    // Create table tags
    private function tags()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'tags` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `tag` varchar(30) NOT NULL,
            `item_id` int(12) NOT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table log_system
    private function log_system()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'log_system` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `type` varchar(20) NOT NULL,
            `date` varchar(30) NOT NULL,
            `label` text NOT NULL,
            `qui` varchar(255) NOT NULL,
            `field_1` varchar(250) DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_log_api_user_connection` (qui, type(20), label(30), date DESC)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table files
    private function files()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "files` (
            `id` int(11) NOT null AUTO_INCREMENT,
            `id_item` int(11) NOT NULL,
            `name` TEXT NOT NULL,
            `size` int(10) NOT NULL,
            `extension` varchar(10) NOT NULL,
            `type` varchar(255) NOT NULL,
            `file` varchar(50) NOT NULL,
            `status` varchar(50) NOT NULL DEFAULT '0',
            `content` longblob DEFAULT NULL,
            `confirmed` INT(1) NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            INDEX idx_files_item_confirmed (`id_item`, `confirmed`),
            INDEX idx_files_file (`file`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table cache
    private function cache()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "cache` (
            `increment_id`INT(12) NOT NULL AUTO_INCREMENT,
            `id` int(12) NOT NULL,
            `label` varchar(500) NOT NULL,
            `description` MEDIUMTEXT NULL DEFAULT NULL,
            `tags` text DEFAULT NULL,
            `id_tree` int(12) NOT NULL,
            `perso` tinyint(1) NOT NULL,
            `restricted_to` varchar(200) DEFAULT NULL,
            `login` text DEFAULT NULL,
            `folder` text NOT NULL,
            `author` varchar(50) NOT NULL,
            `renewal_period` tinyint(4) NOT NULL DEFAULT '0',
            `timestamp` varchar(50) DEFAULT NULL,
            `url` text NULL DEFAULT NULL,
            `encryption_type` VARCHAR(50) NULL DEFAULT NULL,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `idx_cache_id_unique` (`id`),
            KEY `idx_cache_id_tree` (`id_tree`),
            KEY `idx_cache_label` (`label`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table roles_title
    private function roles_title()
    {
        // Create table roles_title si elle n'existe pas
        DB::query(
            "CREATE TABLE IF NOT EXISTS " . $this->inputData['tablePrefix'] . "roles_title (
                `id` int(12) NOT null AUTO_INCREMENT,
                `title` varchar(50) NOT NULL,
                `allow_pw_change` TINYINT(1) NOT null DEFAULT '0',
                `complexity` INT(5) NOT null DEFAULT '0',
                `creator_id` int(11) NOT null DEFAULT '0',
                `allow_security_posture_fix` TINYINT(1) NOT NULL DEFAULT '1',
                `can_create_root_folder` TINYINT(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );

        // Check if the Default role already exists (check by title, not id — id is auto-increment)
        $tmp = DB::queryFirstField(
            "SELECT COUNT(*)
            FROM " . $this->inputData['tablePrefix'] . "roles_title
            WHERE title = 'Default'"
        );

        if (intval($tmp) === 0) {
            DB::insert($this->inputData['tablePrefix'] . 'roles_title', [
                'id'             => null,
                'title'          => 'Default',
                'allow_pw_change'=> 0,
                'complexity'     => 48,
                'creator_id'     => 0,
                'allow_security_posture_fix' => 1,
            ]);
        }
    }

    // Create table roles_values
    private function roles_values()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "roles_values` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `role_id` int(12) NOT NULL,
            `folder_id` int(12) NOT NULL,
            `type` varchar(5) NOT NULL DEFAULT 'R',
            KEY `role_id_idx` (`role_id`),
            UNIQUE KEY `idx_role_folder_unique` (`role_id`, `folder_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table kb
    private function kb()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "kb` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `category_id` int(12) NOT NULL,
            `label` varchar(200) NOT NULL,
            `description` MEDIUMTEXT NOT NULL,
            `author_id` int(12) NOT NULL,
            `anyone_can_modify` tinyint(1) NOT null DEFAULT '0',
            `allow_comments` tinyint(1) NOT null DEFAULT '0',
            `created_at` BIGINT UNSIGNED NULL DEFAULT NULL,
            `updated_at` BIGINT UNSIGNED NULL DEFAULT NULL,
            `deleted_at` datetime NULL DEFAULT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table kb_categories
    private function kb_categories()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'kb_categories` (
            `id` int(12) NOT null AUTO_INCREMENT,
            `category` varchar(50) NOT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table kb_items
    private function kb_items()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'kb_items` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `kb_id` int(12) NOT NULL,
            `item_id` int(12) NOT NULL,
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table kb_comments
    private function kb_comments()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'kb_comments` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `kb_id` int(12) NOT NULL,
            `content` text NOT NULL,
            `author_id` int(12) NOT NULL,
            `created_at` int(12) NOT NULL DEFAULT 0,
            `updated_at` int(12) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `idx_kb_id` (`kb_id`),
            KEY `idx_author_id` (`author_id`),
            KEY `idx_created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table kb_edition
    private function kb_edition()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'kb_edition` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `kb_id` int(12) NOT NULL,
            `user_id` int(12) NOT NULL,
            `timestamp` int(11) NOT NULL,
            KEY `kb_id_idx` (`kb_id`),
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table restriction_to_roles
    private function restriction_to_roles()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'restriction_to_roles` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `role_id` int(12) NOT NULL,
            `item_id` int(12) NOT NULL,
            PRIMARY KEY (`increment_id`),
            INDEX idx_restriction_item_id (`item_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table languages
    private function languages()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS ' . $this->inputData['tablePrefix'] . 'languages (
            `id` INT(10) NOT null AUTO_INCREMENT,
            `name` VARCHAR(50) NOT null ,
            `label` VARCHAR(50) NOT null ,
            `code` VARCHAR(10) NOT null ,
            `flag` VARCHAR(50) NOT NULL,
            `code_poeditor` VARCHAR(30) NOT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );

        // add lanaguages
        $tmp = (int) DB::queryFirstField(
            "SELECT COUNT(*) FROM " . $this->inputData['tablePrefix'] . "languages"
        );
        if ($tmp === 0) {
            DB::query(
                "INSERT INTO " . $this->inputData['tablePrefix'] . "languages (`id`, `name`, `label`, `code`, `flag`, `code_poeditor`) VALUES
                (1, 'french', 'French', 'fr', 'fr.png', 'fr'),
                (2, 'english', 'English', 'us', 'us.png', 'en'),
                (3, 'spanish', 'Spanish', 'es', 'es.png', 'es'),
                (4, 'german', 'German', 'de', 'de.png', 'de'),
                (5, 'czech', 'Czech', 'cs', 'cz.png', 'cs'),
                (6, 'italian', 'Italian', 'it', 'it.png', 'it'),
                (7, 'russian', 'Russian', 'ru', 'ru.png', 'ru'),
                (8, 'turkish', 'Turkish', 'tr', 'tr.png', 'tr'),
                (9, 'norwegian', 'Norwegian', 'no', 'no.png', 'no'),
                (10, 'japanese', 'Japanese', 'ja', 'ja.png', 'ja'),
                (11, 'portuguese', 'Portuguese', 'pr', 'pr.png', 'pt'),
                (12, 'portuguese_br', 'Portuguese (Brazil)', 'pr-bt', 'pr-bt.png', 'pt-br'),
                (13, 'chinese', 'Chinese', 'zh-Hans', 'cn.png', 'zh-Hans'),
                (14, 'swedish', 'Swedish', 'se', 'se.png', 'sv'),
                (15, 'dutch', 'Dutch', 'nl', 'nl.png', 'nl'),
                (16, 'catalan', 'Catalan', 'ca', 'ct.png', 'ca'),
                (17, 'bulgarian', 'Bulgarian', 'bg', 'bg.png', 'bg'),
                (18, 'greek', 'Greek', 'gr', 'gr.png', 'el'),
                (19, 'hungarian', 'Hungarian', 'hu', 'hu.png', 'hu'),
                (20, 'polish', 'Polish', 'pl', 'pl.png', 'pl'),
                (21, 'romanian', 'Romanian', 'ro', 'ro.png', 'ro'),
                (22, 'ukrainian', 'Ukrainian', 'ua', 'ua.png', 'uk'),
                (23, 'vietnamese', 'Vietnamese', 'vi', 'vi.png', 'vi'),
                (24, 'estonian', 'Estonian', 'et', 'ee.png', 'et');"
            );
        }
    }

    // Create table emails
    private function emails()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'emails` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `timestamp` INT(30) NOT null ,
            `subject` TEXT NOT null ,
            `body` TEXT NOT null ,
            `receivers` TEXT NOT null ,
            `status` VARCHAR(30) NOT NULL,
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
        // Keep OAuth state separate from ConfigManager's shared settings cache.
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'email_oauth_state` (
            `cache_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `config_revision` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `access_token` MEDIUMTEXT NOT NULL,
            `refresh_token` MEDIUMTEXT NOT NULL,
            `access_token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `expires_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `lease_owner` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
            `lease_until` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`cache_key`),
            KEY `idx_config_revision` (`config_revision`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table automatic_del
    private function automatic_del()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'automatic_del` (
            `item_id` int(11) NOT NULL,
            `del_enabled` tinyint(1) NOT NULL,
            `del_type` tinyint(1) NOT NULL,
            `del_value` varchar(35) NOT NULL,
            PRIMARY KEY (`item_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table items_edition
    private function items_edition()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'items_edition` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `item_id` int(11) NOT NULL,
            `user_id` int(12) NOT NULL,
            `timestamp` int(11) NOT NULL,
            `api_session_id` int(12) DEFAULT NULL,
            `api_token_hash` char(64) DEFAULT NULL,
            KEY `item_id_idx` (`item_id`),
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table categories
    private function categories()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "categories` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `parent_id` int(12) NOT NULL,
            `title` varchar(255) NOT NULL,
            `level` int(2) NOT NULL,
            `description` text NULL,
            `type` varchar(50) NULL default '',
            `masked` tinyint(1) NOT NULL default '0',
            `order` int(12) NOT NULL default '0',
            `encrypted_data` tinyint(1) NOT NULL default '1',
            `role_visibility` varchar(255) NOT NULL DEFAULT 'all',
            `is_mandatory` tinyint(1) NOT NULL DEFAULT '0',
            `regex` varchar(255) NULL default '',
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table categories_items
    private function categories_items()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "categories_items` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `field_id` int(11) NOT NULL,
            `item_id` int(11) NOT NULL,
            `data` text NOT NULL,
            `data_iv` text NOT NULL,
            `encryption_type` VARCHAR(20) NOT NULL DEFAULT 'not_set',
            `is_mandatory` BOOLEAN NOT NULL DEFAULT FALSE ,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table categories_folders
    private function categories_folders()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'categories_folders` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `id_category` int(12) NOT NULL,
            `id_folder` int(12) NOT NULL,
            `inherit_subfolders` tinyint(1) NOT NULL DEFAULT 0,
            KEY `idx_category_inheritance` (`inherit_subfolders`, `id_folder`, `id_category`),
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table api
    private function api()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "api` (
            `increment_id` int(20) NOT NULL AUTO_INCREMENT,
            `type` varchar(15) NOT NULL,
            `label` varchar(255) DEFAULT NULL,
            `value` text DEFAULT NULL,
            `timestamp` varchar(50) NOT NULL,
            `user_id` int(13) DEFAULT NULL,
            `allowed_folders` text NULL DEFAULT NULL,
            `enabled` int(1) NOT NULL DEFAULT '0',
            `allowed_to_create` int(1) NOT NULL DEFAULT '0',
            `allowed_to_read` int(1) NOT NULL DEFAULT '1',
            `allowed_to_update` int(1) NOT NULL DEFAULT '0',
            `allowed_to_delete` int(1) NOT NULL DEFAULT '0',
            `extension_pin_required` int(1) NOT NULL DEFAULT '0',
            `encrypted_private_key` TEXT NULL,
            `session_key_salt` VARCHAR(64) NULL,
            `session_key` varchar(64) NULL,
            `session_aes_key` VARCHAR(64) NULL,
            PRIMARY KEY (`increment_id`),
            KEY `USER` (`user_id`),
            KEY `idx_api_timestamp` (`timestamp`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table api_tokens (Personal Access Tokens for SSO/OAuth2 API access)
    private function api_tokens()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "api_tokens` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `user_id` int(12) NOT NULL,
            `token_hash` varchar(64) NOT NULL,
            `purpose` varchar(32) NOT NULL DEFAULT 'legacy',
            `pairing_id` char(32) NULL DEFAULT NULL,
            `revoked_at` int(12) NULL DEFAULT NULL,
            `wrapped_private_key` text NOT NULL,
            `salt` varchar(64) NOT NULL,
            `label` varchar(255) NULL DEFAULT NULL,
            `created_at` int(12) NOT NULL,
            `expires_at` int(12) NULL DEFAULT NULL,
            `last_used_at` int(12) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `token_hash` (`token_hash`),
            KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;"
        );
    }

    // Create table api_sessions (one API session per JWT, keyed by the jti claim)
    private function api_sessions()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "api_sessions` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `user_id` int(12) NOT NULL,
            `jti` varchar(32) NOT NULL,
            `key_tempo` varchar(100) NOT NULL,
            `encrypted_private_key` text NULL,
            `session_aes_key` varchar(64) NULL,
            `user_agent` varchar(255) NOT NULL DEFAULT '',
            `created_at` int(12) NOT NULL,
            `expires_at` int(12) NOT NULL,
            `last_used_at` int(12) NULL DEFAULT NULL,
            `revoked_at` int(12) NULL DEFAULT NULL,
            `source_token_id` int(12) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `jti` (`jti`),
            KEY `user_id` (`user_id`),
            KEY `expires_at` (`expires_at`),
            KEY `source_token_id` (`source_token_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;"
        );
    }

    /** Create pairing transactions independently from the API session table. */
    private function device_pairings(): void
    {
        require_once TEAMPASS_ROOT . '/app/sources/device_pairing_logic.php';
        DB::query(devicePairingSchemaSql($this->inputData['tablePrefix'] . 'device_pairings'));
    }

    /** Install the personal card store after creating the users table. */
    private function payment_cards(): void
    {
        require_once TEAMPASS_ROOT . '/app/sources/payment_cards_logic.php';
        $prefix = $this->inputData['tablePrefix'];
        DB::query(paymentCardsSchemaSql($prefix . 'payment_cards', $prefix . 'users'));
        DB::query(paymentCardsAccessSchemaSql($prefix . 'payment_card_access', $prefix . 'users'));
    }

    // Create table api_rate_limit (sliding-window counters per user and per IP)
    private function api_rate_limit()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "api_rate_limit` (
            `scope_key` varchar(100) NOT NULL,
            `window_start` int(12) NOT NULL,
            `hits` int(12) NOT NULL DEFAULT 1,
            PRIMARY KEY (`scope_key`, `window_start`),
            KEY `window_start` (`window_start`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;"
        );
    }

    // Create table otv
    private function otv()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "otv` (
            `id` int(10) NOT NULL AUTO_INCREMENT,
            `timestamp` text NOT NULL,
            `code` varchar(100) NOT NULL,
            `item_id` int(12) NULL DEFAULT NULL,
            `send_type` varchar(10) NOT NULL DEFAULT 'item',
            `originator` int(12) NOT NULL,
            `encrypted` text NOT NULL,
            `protected_key` text NULL DEFAULT NULL,
            `has_passphrase` tinyint(1) NOT NULL DEFAULT '0',
            `failed_attempts` int(10) NOT NULL DEFAULT '0',
            `views` INT(10) NOT NULL DEFAULT '0',
            `max_views` INT(10) NULL DEFAULT NULL,
            `time_limit` varchar(100) DEFAULT NULL,
            `shared_globaly` INT(1) NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create the durable Secure Send metadata journal independently from live links.
    private function secure_send_audit()
    {
        require_once TEAMPASS_ROOT . '/app/sources/secure_send_audit.php';
        DB::query(secureSendAuditSchemaSql($this->inputData['tablePrefix'] . 'secure_send_audit'));
    }

    /** Create the metadata-only Secure Send email association. */
    private function secure_send_email()
    {
        require_once TEAMPASS_ROOT . '/app/sources/secure_send_email.php';
        DB::query(secureSendEmailSchemaSql($this->inputData['tablePrefix'] . 'secure_send_email'));
    }

    /** Create storage records for transient Secure Send file sets. */
    private function secure_send_attachments()
    {
        require_once TEAMPASS_ROOT . '/app/sources/secure_send_attachments.php';
        DB::query(secureSendAttachmentSchemaSql($this->inputData['tablePrefix'] . 'secure_send_attachments'));
    }

    // Create table suggestion
    private function suggestion()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "suggestion` (
            `id` tinyint(12) NOT NULL AUTO_INCREMENT,
            `label` varchar(255) NOT NULL,
            `pw` text NOT NULL,
            `pw_iv` text NOT NULL,
            `pw_len` int(5) NOT NULL,
            `description` text NOT NULL,
            `author_id` int(12) NOT NULL,
            `folder_id` int(12) NOT NULL,
            `comment` text NOT NULL,
            `suggestion_type` varchar(10) NOT NULL default 'new',
            `encryption_type` varchar(20) NOT NULL default 'not_set',
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table export
    private function export()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "export` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `export_tag` varchar(20) NOT NULL,
            `item_id` int(12) NOT NULL,
            `label` varchar(500) NOT NULL,
            `login` varchar(100) NOT NULL,
            `description` text NOT NULL,
            `pw` text NOT NULL,
            `path` varchar(500) NOT NULL,
            `email` varchar(500) NOT NULL default 'none',
            `url` varchar(500) NOT NULL default 'none',
            `kbs` varchar(500) NOT NULL default 'none',
            `tags` varchar(500) NOT NULL default 'none',
            `folder_id` varchar(10) NOT NULL,
            `perso` tinyint(1) NOT NULL default '0',
            `restricted_to` varchar(200) DEFAULT NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table tokens
    private function tokens()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'tokens` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `user_id` int(12) NOT NULL,
            `token` varchar(255) NOT NULL,
            `reason` varchar(255) NOT NULL,
            `creation_timestamp` varchar(50) NOT NULL,
            `end_timestamp` varchar(50) DEFAULT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table items_change
    private function items_change()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "items_change` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `item_id` int(12) NOT NULL,
            `label` varchar(255) NOT NULL DEFAULT 'none',
            `pw` text NOT NULL,
            `login` varchar(255) NOT NULL DEFAULT 'none',
            `email` varchar(255) NOT NULL DEFAULT 'none',
            `url` varchar(255) NOT NULL DEFAULT 'none',
            `description` text NOT NULL,
            `comment` text NOT NULL,
            `folder_id` tinyint(12) NOT NULL,
            `user_id` int(12) NOT NULL,
            `timestamp` varchar(50) NOT NULL DEFAULT 'none',
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table templates
    private function templates()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . 'templates` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `item_id` int(12) NOT NULL,
            `category_id` int(12) NOT NULL,
            PRIMARY KEY (`increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
        );
    }

    // Create table cache_tree
    private function cache_tree()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "cache_tree` (
            `increment_id` smallint(32) NOT NULL AUTO_INCREMENT,
            `data` longtext DEFAULT NULL CHECK (json_valid(`data`)),
            `visible_folders` longtext NOT NULL,
            `timestamp` varchar(50) NOT NULL,
            `user_id` int(12) NOT NULL,
            `invalidated_at` INT UNSIGNED DEFAULT 0,
            `folders` longtext DEFAULT NULL,
            PRIMARY KEY (`increment_id`),
            INDEX `idx_user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table background_subtasks
    private function background_subtasks()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "background_subtasks` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `task_id` int(12) NOT NULL,
            `created_at` varchar(50) NOT NULL,
            `updated_at` varchar(50) DEFAULT NULL,
            `finished_at` varchar(50) DEFAULT NULL,
            `task` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`task`)),
            `process_id` varchar(100) NULL DEFAULT NULL,
            `is_in_progress` tinyint(1) NOT NULL DEFAULT 0,
            `sub_task_in_progress` tinyint(1) NOT NULL DEFAULT 0,
            `status` varchar(50) DEFAULT NULL,
            `error_message` TEXT NULL DEFAULT NULL,
            `retry_count` tinyint(3) unsigned NOT NULL DEFAULT 0,
            `max_retries` tinyint(3) unsigned NOT NULL DEFAULT 3,
            PRIMARY KEY (`increment_id`),
            INDEX idx_finished (finished_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );

        // Vérifier si l'index existe dans la table
        $keyExists = DB::queryFirstField(
            "SELECT COUNT(1) 
            FROM information_schema.STATISTICS 
            WHERE table_schema = DATABASE() 
            AND table_name = %s 
            AND index_name IN ('task_id_idx')",
            $this->inputData['tablePrefix'] . 'background_subtasks'
        );

        // Si l'index n'existe pas, exécutez la requête ALTER TABLE
        if (intval($keyExists) === 0) {
            DB::query(
                "ALTER TABLE " . $this->inputData['tablePrefix'] . "background_subtasks ADD KEY `task_id_idx` (`task_id`)"
            );
        }
    }

    // Create table background_tasks
    private function background_tasks()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "background_tasks` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `created_at` varchar(50) NOT NULL,
            `started_at` varchar(50) DEFAULT NULL,
            `updated_at` varchar(50) DEFAULT NULL,
            `finished_at` varchar(50) DEFAULT NULL,
            `process_id` int(12) DEFAULT NULL,
            `process_type` varchar(100) NOT NULL,
            `output` text DEFAULT NULL,
            `arguments` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`arguments`)),
            `is_in_progress` tinyint(1) NOT NULL DEFAULT 0,
            `item_id` INT(12) NULL,
            `status` varchar(50) DEFAULT NULL,
            `error_message` TEXT NULL DEFAULT NULL,
            `email_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `next_attempt_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`increment_id`),
            INDEX idx_finished (`finished_at`),
            INDEX idx_progress (`is_in_progress`),
            INDEX idx_process_item (`process_type`, `item_id`),
            INDEX idx_email_due (`is_in_progress`, `next_attempt_at`, `increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table background_tasks_logs
    private function background_tasks_logs()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "background_tasks_logs` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `created_at` INT NOT NULL,
            `job` varchar(50) NOT NULL,
            `status` varchar(10) NOT NULL,
            `updated_at` INT DEFAULT NULL,
            `finished_at` INT DEFAULT NULL,
            `treated_objects` varchar(20) DEFAULT NULL,
            PRIMARY KEY (`increment_id`),
            INDEX idx_created_at (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table items_corruption
    private function items_corruption()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "items_corruption` (
            `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
            `item_id` INT(12) NOT NULL,
            `reason_code` VARCHAR(50) NOT NULL,
            `severity` VARCHAR(20) NOT NULL,
            `status` VARCHAR(50) NOT NULL,
            `action_recommendation` VARCHAR(50) NOT NULL,
            `user_notice_mode` VARCHAR(20) NOT NULL DEFAULT 'none',
            `is_personal` TINYINT(1) NOT NULL DEFAULT 0,
            `len_stored` INT(12) NOT NULL DEFAULT 0,
            `len_actual` INT(12) NOT NULL DEFAULT 0,
            `exception_message` TEXT NULL,
            `first_detected_at` INT(12) NOT NULL,
            `last_detected_at` INT(12) NOT NULL,
            `last_scan_at` INT(12) NOT NULL,
            `confirmed_at` INT(12) NULL DEFAULT NULL,
            `resolved_at` INT(12) NULL DEFAULT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` INT(12) NOT NULL,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `uk_item_id` (`item_id`),
            KEY `idx_reason_status` (`reason_code`, `status`),
            KEY `idx_is_active` (`is_active`),
            KEY `idx_last_detected_at` (`last_detected_at`),
            KEY `idx_is_personal` (`is_personal`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table item_health (Security Posture Dashboard - F1)
    private function item_health()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "item_health` (
            `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
            `item_id` INT(12) NOT NULL,
            `user_id` INT(12) NOT NULL,
            `flag_weak` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_reused` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_breached` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_overdue` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_no_expiry` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_overshared` TINYINT(1) NOT NULL DEFAULT 0,
            `flag_orphaned` TINYINT(1) NOT NULL DEFAULT 0,
            `reuse_group` VARCHAR(32) NULL DEFAULT NULL,
            `last_scan_at` INT(12) NOT NULL DEFAULT 0,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `uk_item_user` (`item_id`, `user_id`),
            KEY `idx_user_id` (`user_id`),
            KEY `idx_reuse_group` (`user_id`, `reuse_group`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table user_notifications (in-app Notification Centre - D2)
    private function user_notifications()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "user_notifications` (
            `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
            `user_id` INT(12) NOT NULL,
            `created_at` INT(12) NOT NULL DEFAULT 0,
            `event_type` VARCHAR(50) NOT NULL,
            `dedupe_key` VARCHAR(120) NULL DEFAULT NULL,
            `payload` TEXT NULL,
            `is_read` TINYINT(1) NOT NULL DEFAULT 0,
            `read_at` INT(12) NULL DEFAULT NULL,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `uk_user_event_dedupe` (`user_id`, `event_type`, `dedupe_key`),
            KEY `idx_user_unread` (`user_id`, `is_read`, `increment_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table rotation_flags (Leaver / Offboarding Risk view - F3)
    private function rotation_flags()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "rotation_flags` (
            `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
            `item_id` INT(12) NOT NULL,
            `flagged_at` INT(12) NOT NULL DEFAULT 0,
            `flagged_by` INT(12) NOT NULL DEFAULT 0,
            `leaver_id` INT(12) NOT NULL DEFAULT 0,
            `reason` VARCHAR(50) NOT NULL DEFAULT 'leaver',
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `uk_item` (`item_id`),
            KEY `idx_leaver` (`leaver_id`),
            KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table access_reviews (Access Recertification Campaigns - F2)
    private function access_reviews()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "access_reviews` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `label` VARCHAR(255) NOT NULL,
            `folder_scope` INT(12) NOT NULL DEFAULT 0,
            `started_by` INT(12) NOT NULL DEFAULT 0,
            `started_at` INT(12) NOT NULL DEFAULT 0,
            `status` VARCHAR(20) NOT NULL DEFAULT 'open',
            `closed_by` INT(12) NULL DEFAULT NULL,
            `closed_at` INT(12) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table access_review_items (Access Recertification Campaigns - F2: grant snapshot + decisions)
    private function access_review_items()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "access_review_items` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `review_id` INT(12) NOT NULL,
            `role_id` INT(12) NOT NULL,
            `role_title` VARCHAR(255) NOT NULL DEFAULT '',
            `folder_id` INT(12) NOT NULL,
            `folder_title` VARCHAR(500) NOT NULL DEFAULT '',
            `access_type` VARCHAR(10) NOT NULL DEFAULT '',
            `decision` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `decided_by` INT(12) NULL DEFAULT NULL,
            `decided_at` INT(12) NULL DEFAULT NULL,
            `comment` VARCHAR(500) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_review_grant` (`review_id`, `role_id`, `folder_id`),
            KEY `idx_review_decision` (`review_id`, `decision`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table data_classification (Data Classification & Ownership - F4)
    private function data_classification()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "data_classification` (
            `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
            `item_id` INT(12) NOT NULL,
            `level` TINYINT(1) NOT NULL DEFAULT 0,
            `owner_id` INT(12) NULL DEFAULT NULL,
            `updated_by` INT(12) NOT NULL DEFAULT 0,
            `updated_at` INT(12) NOT NULL DEFAULT 0,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `uk_item` (`item_id`),
            KEY `idx_level` (`level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table user_nudges (Proactive Health Nudges - F8: email-digest bookkeeping)
    private function user_nudges()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "user_nudges` (
            `user_id` INT(12) NOT NULL,
            `last_digest_at` INT(12) NOT NULL DEFAULT 0,
            `last_score` TINYINT UNSIGNED NULL DEFAULT NULL,
            `last_score_delta` SMALLINT NULL DEFAULT NULL,
            `last_score_at` INT(12) NOT NULL DEFAULT 0,
            PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table lapr_endpoints (LAPR — Linux Account Password Rotation)
    private function lapr_endpoints()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "lapr_endpoints` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `label` VARCHAR(255) NOT NULL,
            `hostname` VARCHAR(255) NOT NULL,
            `port` SMALLINT UNSIGNED NOT NULL DEFAULT 22,
            `ssh_username` VARCHAR(100) NOT NULL,
            `ssh_auth_method` ENUM('password','key') NOT NULL DEFAULT 'password',
            `ssh_credential_source` INT(12) NULL COMMENT 'teampass_items.id holding the SSH credential (app-level link)',
            `os_info` TEXT NULL COMMENT 'JSON {os_name, kernel, user_info, is_root}',
            `capabilities` TEXT NULL COMMENT 'JSON {has_chpasswd, has_passwd, has_sudo}',
            `ssh_hostkey_fingerprint` VARCHAR(255) NULL,
            `ssh_hostkey_verified` TINYINT(1) NOT NULL DEFAULT 1,
            `status` ENUM('active','disabled','error','unreachable','deleted') NOT NULL DEFAULT 'active',
            `last_check_at` DATETIME NULL,
            `last_error` TEXT NULL,
            `next_check_at` DATETIME NULL,
            `allowed_by_policy` TINYINT(1) NOT NULL DEFAULT 1,
            `created_by` INT(12) NOT NULL,
            `updated_by` INT(12) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_hostname` (`hostname`),
            INDEX `idx_ssh_credential_source` (`ssh_credential_source`),
            INDEX `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table lapr_accounts (LAPR managed accounts)
    private function lapr_accounts()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "lapr_accounts` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `endpoint_id` INT(12) NOT NULL,
            `item_id` INT(12) NOT NULL COMMENT 'teampass_items.id — LAPR manages this item password',
            `username_cache` VARCHAR(100) NOT NULL COMMENT 'copy of item.login at add time',
            `policy_id` INT(12) NULL,
            `last_rotation_at` DATETIME NULL,
            `last_rotation_status` ENUM('success','failure','never') NOT NULL DEFAULT 'never',
            `last_rotation_error` TEXT NULL,
            `next_rotation_at` DATETIME NULL,
            `retry_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `retry_at` DATETIME NULL DEFAULT NULL,
            `status` ENUM('active','paused','error','deleted') NOT NULL DEFAULT 'active',
            `created_by` INT(12) NOT NULL,
            `updated_by` INT(12) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_item_id` (`item_id`),
            INDEX `idx_next_rotation` (`next_rotation_at`, `status`),
            INDEX `idx_endpoint` (`endpoint_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table lapr_policies (LAPR rotation policies) + seed the 3 read-only presets
    private function lapr_policies()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "lapr_policies` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `label` VARCHAR(255) NOT NULL,
            `frequency_days` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
            `password_length` TINYINT UNSIGNED NOT NULL DEFAULT 24,
            `use_uppercase` TINYINT(1) NOT NULL DEFAULT 1,
            `use_lowercase` TINYINT(1) NOT NULL DEFAULT 1,
            `use_digits` TINYINT(1) NOT NULL DEFAULT 1,
            `use_symbols` TINYINT(1) NOT NULL DEFAULT 1,
            `rotate_on_enroll` TINYINT(1) NOT NULL DEFAULT 0,
            `is_preset` TINYINT(1) NOT NULL DEFAULT 0,
            `created_by` INT(12) NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_preset` (`is_preset`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );

        // include constants (TP_USER_ID)
        require_once TEAMPASS_ROOT . '/app/config/include.php';

        $presets = array(
            array('Standard (30 days)', 30, 24, 1, 1, 1, 1, 0),
            array('High Security (7 days)', 7, 32, 1, 1, 1, 1, 0),
            array('Weekly + rotate on enroll', 7, 20, 1, 1, 1, 0, 1),
        );
        foreach ($presets as $preset) {
            $existing = DB::queryFirstField(
                "SELECT COUNT(*) FROM `" . $this->inputData['tablePrefix'] . "lapr_policies`
                 WHERE `label` = %s AND `is_preset` = 1",
                $preset[0]
            );
            if ((int) $existing === 0) {
                DB::insert(
                    $this->inputData['tablePrefix'] . 'lapr_policies',
                    array(
                        'label' => $preset[0],
                        'frequency_days' => $preset[1],
                        'password_length' => $preset[2],
                        'use_uppercase' => $preset[3],
                        'use_lowercase' => $preset[4],
                        'use_digits' => $preset[5],
                        'use_symbols' => $preset[6],
                        'rotate_on_enroll' => $preset[7],
                        'is_preset' => 1,
                        'created_by' => (int) TP_USER_ID,
                    )
                );
            }
        }
    }

    // Create table lapr_audit_log (LAPR audit trail — never contains secrets)
    private function lapr_audit_log()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "lapr_audit_log` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `action_type` VARCHAR(50) NOT NULL COMMENT 'endpoint_add|endpoint_test|endpoint_edit|endpoint_delete|endpoint_pause|endpoint_resume|rotation|rotation_pause_override|account_add|account_reset|hostkey_mismatch|ssh_credential_sync|rotation_retry_scheduled|rotation_suspended',
            `endpoint_id` INT(12) NULL,
            `account_id` INT(12) NULL,
            `user_id` INT(12) NOT NULL,
            `ip_address` VARCHAR(45) NOT NULL,
            `action_details` TEXT NULL COMMENT 'JSON, never contains secrets',
            `result` ENUM('success','failure','warning') NOT NULL,
            `error_message` TEXT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_endpoint` (`endpoint_id`),
            INDEX `idx_account` (`account_id`),
            INDEX `idx_user` (`user_id`),
            INDEX `idx_action` (`action_type`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table lapr_rate_limit (LAPR anti-abuse: per-IP and per-hostname throttling)
    private function lapr_rate_limit()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "lapr_rate_limit` (
            `id` INT(12) NOT NULL AUTO_INCREMENT,
            `scope` ENUM('ip','hostname') NOT NULL,
            `scope_value` VARCHAR(255) NOT NULL,
            `attempts` INT(12) NOT NULL DEFAULT 0,
            `window_start` INT(12) NOT NULL,
            `blocked_until` INT(12) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_scope` (`scope`, `scope_value`),
            INDEX `idx_blocked` (`blocked_until`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table ldap_groups_roles
    private function ldap_groups_roles()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "ldap_groups_roles` (
            `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
            `role_id` INT(12) NOT NULL,
            `ldap_group_id` VARCHAR(500) NOT NULL,
            `ldap_group_label` VARCHAR(255) NOT NULL,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `UNIQUE_LDAP_GROUP_ID` (`ldap_group_id`(255)),
            KEY `ROLE` (`role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table items_otp
    private function items_otp()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "items_otp` (
            `increment_id` int(12) NOT NULL AUTO_INCREMENT,
            `item_id` int(12) NOT NULL,
            `secret` text NOT NULL,
            `algorithm` varchar(6) NOT NULL DEFAULT 'sha1',
            `digits` tinyint(3) UNSIGNED NOT NULL DEFAULT 6,
            `period` mediumint(8) UNSIGNED NOT NULL DEFAULT 30,
            `timestamp` varchar(100) NOT NULL,
            `enabled` tinyint(1) NOT NULL DEFAULT 0,
            `phone_number` varchar(25) NOT NULL,
            PRIMARY KEY (`increment_id`),
            UNIQUE KEY `unique_item_id` (`item_id`),
            KEY `ITEM` (`item_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table auth_failures
    private function auth_failures()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "auth_failures` (
            `id` int(12) NOT NULL AUTO_INCREMENT,
            `source` ENUM('login', 'remote_ip') NOT NULL,
            `value` VARCHAR(500) NOT NULL,
            `date` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `unlock_at` TIMESTAMP NULL DEFAULT NULL,
            `unlock_code` VARCHAR(50) NULL DEFAULT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table importations
    private function items_importations()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "items_importations` (
            `increment_id` INT(12) AUTO_INCREMENT PRIMARY KEY,
            `operation_id` INT(12) NOT NULL,
            `label` VARCHAR(255) NOT NULL,
            `login` VARCHAR(255) NOT NULL,
            `pwd` TEXT NOT NULL,
            `url` TEXT NULL,
            `description` TEXT NULL,
            `folder` VARCHAR(1000) NOT NULL,
            `email` VARCHAR(255) NULL DEFAULT NULL,
            `folder_id` INT(12) NULL DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `imported_at` INT(12) NULL DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table settings_journal (what the settings held before each change)
    private function settings_journal()
    {
        require_once __DIR__ . '/../../../app/sources/pilot.functions.php';
        DB::query(pilotSchemaSql($this->inputData['tablePrefix'])['settings_journal']);
    }

    // Create table pilot_state (choices of the administrators in their control centre)
    private function pilot_state()
    {
        require_once __DIR__ . '/../../../app/sources/pilot.functions.php';
        DB::query(pilotSchemaSql($this->inputData['tablePrefix'])['pilot_state']);
    }

    // Create table users_known_devices (browsers each account has signed in from)
    private function users_known_devices()
    {
        require_once __DIR__ . '/../../../app/sources/new_device_logic.php';
        DB::query(newDeviceSchemaSql($this->inputData['tablePrefix'] . 'users_known_devices'));
    }

    // Create table web_sessions (one row per web session of a shared account)
    private function web_sessions()
    {
        require_once __DIR__ . '/../../../app/sources/web_sessions_logic.php';
        DB::query(webSessionsSchemaSql($this->inputData['tablePrefix'] . 'web_sessions'));
    }

    // Create table log_items_web_sessions (web session that wrote a line of the item history)
    private function log_items_web_sessions()
    {
        require_once __DIR__ . '/../../../app/sources/web_sessions_logic.php';
        DB::query(webSessionsLogLinkSchemaSql($this->inputData['tablePrefix'] . 'log_items_web_sessions'));
    }

    // Create table import_tracking (per-operation import follow-up)
    private function import_tracking()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "import_tracking` (
            `id` INT(12) AUTO_INCREMENT PRIMARY KEY,
            `operation_id` INT(12) NOT NULL,
            `user_id` INT(12) NOT NULL,
            `format` VARCHAR(20) NOT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'analyzing',
            `total_items` INT(12) NOT NULL DEFAULT 0,
            `imported_items` INT(12) NOT NULL DEFAULT 0,
            `failed_items` INT(12) NOT NULL DEFAULT 0,
            `folders_count` INT(12) NOT NULL DEFAULT 0,
            `message` TEXT NULL,
            `started_at` INT(12) NOT NULL,
            `finished_at` INT(12) NULL DEFAULT NULL,
            KEY `operation_id` (`operation_id`),
            KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table importations
    private function user_private_keys()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "user_private_keys` (
                `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT(12) NOT NULL,
                `private_key` TEXT NOT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `is_current` BOOLEAN DEFAULT FALSE,
                CONSTRAINT `fk_user_private_keys_user`
                    FOREIGN KEY (`user_id`)
                    REFERENCES `" . $this->inputData['tablePrefix'] . "users`(`id`)
                    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users_groups
    private function users_groups()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users_groups` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `user_id` int(12) NOT NULL,
                `group_id` int(12) NOT NULL,
                `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY `user_group_unique` (`user_id`, `group_id`),
                KEY `user_idx` (`user_id`),
                KEY `group_idx` (`group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users_groups_forbidden
    private function users_groups_forbidden()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users_groups_forbidden` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `user_id` int(12) NOT NULL,
                `group_id` int(12) NOT NULL,
                `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY `user_group_unique` (`user_id`, `group_id`),
                KEY `user_idx` (`user_id`),
                KEY `group_idx` (`group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users_roles
    private function users_roles()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users_roles` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `user_id` int(12) NOT NULL,
                `role_id` int(12) NOT NULL,
                `source` enum('manual','ad','ldap','oauth2') NOT NULL DEFAULT 'manual',
                `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY `user_role_source_unique` (`user_id`, `role_id`, `source`),
                KEY `user_idx` (`user_id`),
                KEY `role_idx` (`role_id`),
                KEY `source_idx` (`source`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users_favorites
    private function users_favorites()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users_favorites` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `user_id` int(12) NOT NULL,
                `item_id` int(12) NOT NULL,
                `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY `user_item_unique` (`user_id`, `item_id`),
                KEY `user_idx` (`user_id`),
                KEY `item_idx` (`item_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users_latest_items
    private function users_latest_items()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users_latest_items` (
                `increment_id` int(12) NOT NULL AUTO_INCREMENT,
                `user_id` int(12) NOT NULL,
                `item_id` int(12) NOT NULL,
                `accessed_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                `access_count` int(11) NOT NULL DEFAULT 1,
                PRIMARY KEY (`increment_id`),
                UNIQUE KEY `user_item_unique` (`user_id`, `item_id`),
                KEY `user_idx` (`user_id`),
                KEY `item_idx` (`item_id`),
                KEY `accessed_idx` (`accessed_at`),
                KEY `user_count_idx` (`user_id`, `access_count`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
        );
    }

    // Create table users_options_favorites
    private function users_options_favorites()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "users_options_favorites` (
                `id` INT(12) NOT NULL AUTO_INCREMENT,
                `user_id` INT(12) NOT NULL,
                `option_key` VARCHAR(100) NOT NULL,
                `position` INT(12) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_user_option` (`user_id`, `option_key`),
                KEY `idx_user_id` (`user_id`),
                KEY `idx_user_position` (`user_id`, `position`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            COMMENT='Options page favorites stored per administrator';"
        );
    }

    // Create table encryption_migration_stats
    private function encryption_migration_stats()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "encryption_migration_stats` (
                `id` int(12) NOT NULL AUTO_INCREMENT,
                `table_name` varchar(100) NOT NULL,
                `total_records` int(12) NOT NULL DEFAULT 0,
                `v1_records` int(12) NOT NULL DEFAULT 0,
                `v3_records` int(12) NOT NULL DEFAULT 0,
                `last_update` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `table_name` (`table_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            COMMENT='Tracks phpseclib v1 to v3 migration progress';"
        );
    }

    // Create table websocket_events
    private function websocket_events()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "websocket_events` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `event_type` VARCHAR(50) NOT NULL COMMENT 'Type of event (item_created, item_updated, etc.)',
                `target_type` ENUM('user', 'folder', 'kb', 'broadcast') NOT NULL COMMENT 'Target type for routing',
                `target_id` INT UNSIGNED NULL COMMENT 'Target ID (user_id or folder_id)',
                `payload` JSON NOT NULL COMMENT 'Event payload data',
                `processed` TINYINT(1) UNSIGNED DEFAULT 0 COMMENT 'Has this event been broadcast?',
                `processed_at` TIMESTAMP NULL COMMENT 'When was this event processed',
                INDEX `idx_unprocessed` (`processed`, `created_at`),
                INDEX `idx_cleanup` (`processed`, `processed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            COMMENT='WebSocket events queue for real-time notifications';"
        );
    }

    // Create table websocket_connections
    private function websocket_connections()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "websocket_connections` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNSIGNED NOT NULL COMMENT 'Connected user ID',
                `resource_id` VARCHAR(50) NOT NULL COMMENT 'Ratchet connection resource ID',
                `connected_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `disconnected_at` TIMESTAMP NULL,
                `ip_address` VARCHAR(45) NULL COMMENT 'Client IP address',
                `user_agent` TEXT NULL COMMENT 'Client user agent',
                INDEX `idx_user` (`user_id`),
                INDEX `idx_active` (`disconnected_at`),
                INDEX `idx_resource` (`resource_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            COMMENT='WebSocket connection tracking for monitoring';"
        );
    }

    // Create table websocket_tokens
    private function websocket_tokens()
    {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `" . $this->inputData['tablePrefix'] . "websocket_tokens` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT UNSIGNED NOT NULL,
        `token` VARCHAR(64) NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `expires_at` TIMESTAMP NOT NULL,
        `used` TINYINT(1) UNSIGNED DEFAULT 0,
        UNIQUE INDEX `idx_token` (`token`),
        INDEX `idx_user` (`user_id`),
        INDEX `idx_expires` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    // Create table network_acl
    private function network_acl()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "network_acl` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `type` ENUM('whitelist', 'blacklist') NOT NULL,
        `rule_definition` VARCHAR(50) NOT NULL COMMENT 'IPv4 or CIDR IPv4 rule',
        `comment` VARCHAR(255) NOT NULL DEFAULT '',
        `enabled` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
        `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
        `updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
        `created_by` INT UNSIGNED NOT NULL DEFAULT 0,
        `updated_by` INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_type_rule` (`type`, `rule_definition`),
        KEY `idx_type_enabled` (`type`, `enabled`),
        KEY `idx_enabled` (`enabled`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Network ACL rules for IPv4 whitelist and blacklist'"
        );
    }

    // Create table emails_templates
    private function emails_templates()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "emails_templates` (
        `id` INT(12) NOT NULL AUTO_INCREMENT,
        `template_key` VARCHAR(100) NOT NULL COMMENT 'Language key of the customized subject or body',
        `language` VARCHAR(50) NOT NULL COMMENT 'Language name, as in the languages table',
        `content` MEDIUMTEXT NOT NULL,
        `updated_at` INT(12) NULL DEFAULT NULL,
        `updated_by` INT(12) NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_key_lang` (`template_key`, `language`),
        KEY `idx_language` (`language`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Administrator customizations of the emails subjects and bodies'"
        );
    }

    // Create table items_revisions
    private function items_revisions()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "items_revisions` (
        `revision` INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Globally monotonic change sequence',
        `item_id` INT(12) NOT NULL,
        `folder_id` INT(12) NOT NULL DEFAULT '0' COMMENT 'Folder holding the item at change time',
        `previous_folder_id` INT(12) NOT NULL DEFAULT '0' COMMENT 'Source folder, set on move only',
        `action` VARCHAR(20) NOT NULL COMMENT 'created|updated|deleted|restored|moved|purged',
        `changed_by` INT(12) NOT NULL DEFAULT '0',
        `changed_at` INT(11) NOT NULL,
        PRIMARY KEY (`revision`),
        KEY `idx_items_revisions_item` (`item_id`, `revision`),
        KEY `idx_items_revisions_changed_at` (`changed_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Item change journal feeding the offline synchronization delta feed'"
        );
    }

    /** Install the optional metadata synchronization state after users. */
    private function api_catalogues(): void
    {
        require_once TEAMPASS_ROOT . '/app/sources/item_summary_sync_schema.php';
        foreach (itemSummarySyncSchema($this->inputData['tablePrefix']) as $sql) {
            DB::query($sql);
        }
    }

    // Create table api_idempotency
    private function api_idempotency()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "api_idempotency` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL,
        `operation` VARCHAR(50) NOT NULL,
        `key_hash` CHAR(64) NOT NULL,
        `request_fingerprint` CHAR(64) NOT NULL,
        `status` ENUM('processing', 'completed') NOT NULL DEFAULT 'processing',
        `owner_token_hash` CHAR(64) NOT NULL,
        `resource_id` INT UNSIGNED NULL DEFAULT NULL,
        `http_status` SMALLINT UNSIGNED NULL DEFAULT NULL,
        `response_body` TEXT NULL DEFAULT NULL,
        `created_at` BIGINT UNSIGNED NOT NULL,
        `updated_at` BIGINT UNSIGNED NOT NULL,
        `locked_until` BIGINT UNSIGNED NOT NULL DEFAULT '0',
        `expires_at` BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_api_idempotency_identity` (`user_id`, `operation`, `key_hash`),
        KEY `idx_api_idempotency_cleanup` (`status`, `expires_at`, `locked_until`),
        KEY `idx_api_idempotency_resource` (`operation`, `resource_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Replay-safe metadata for idempotent API mutations'"
        );
    }

    // Create table webauthn_credentials
    private function webauthn_credentials()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "webauthn_credentials` (
        `id` INT(12) NOT NULL AUTO_INCREMENT,
        `item_id` INT(12) NOT NULL,
        `credential_id` VARCHAR(255) NOT NULL COMMENT 'base64url, server-generated',
        `rp_id` VARCHAR(255) NOT NULL COMMENT 'Relying party id, e.g. github.com',
        `rp_name` VARCHAR(255) NULL DEFAULT NULL,
        `user_handle` VARCHAR(255) NOT NULL COMMENT 'base64url, relying party user id',
        `user_name` VARCHAR(255) NULL DEFAULT NULL,
        `user_display_name` VARCHAR(255) NULL DEFAULT NULL,
        `algorithm` INT(6) NOT NULL DEFAULT '-7' COMMENT 'COSE algorithm, ES256 only',
        `private_key` TEXT NOT NULL COMMENT 'Encrypted PKCS#8 PEM',
        `private_key_meta` TEXT NULL DEFAULT NULL COMMENT 'Encryption metadata, mirrors items.pw_iv',
        `public_key_cose` TEXT NOT NULL COMMENT 'base64 COSE_Key, not secret',
        `sign_count` INT UNSIGNED NOT NULL DEFAULT '0',
        `discoverable` TINYINT(1) NOT NULL DEFAULT '1',
        `created_at` INT(12) NOT NULL,
        `created_by` INT(12) NOT NULL,
        `last_used_at` INT(12) NULL DEFAULT NULL,
        `last_used_by` INT(12) NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_credential_id` (`credential_id`),
        KEY `idx_item` (`item_id`),
        KEY `idx_rp` (`rp_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Passkeys for third-party sites held by the vault'"
        );
    }

    // Create table sharekeys_webauthn
    private function sharekeys_webauthn()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "sharekeys_webauthn` (
        `increment_id` INT(12) NOT NULL AUTO_INCREMENT,
        `object_id` INT(12) NOT NULL,
        `user_id` INT(12) NOT NULL,
        `share_key` TEXT NOT NULL,
        `encryption_version` TINYINT(1) NOT NULL DEFAULT '3' COMMENT '1=phpseclib v1 (SHA-1), 3=phpseclib v3 (SHA-256)',
        PRIMARY KEY (`increment_id`),
        UNIQUE KEY `idx_unique_object_user` (`object_id`, `user_id`),
        KEY `user_id_idx` (`user_id`),
        KEY `encryption_version` (`encryption_version`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    // Create table user_webauthn_credentials
    private function user_webauthn_credentials()
    {
        DB::query(
            'CREATE TABLE IF NOT EXISTS `' . $this->inputData['tablePrefix'] . "user_webauthn_credentials` (
        `id` INT(12) NOT NULL AUTO_INCREMENT,
        `user_id` INT(12) NOT NULL,
        `credential_id` VARCHAR(255) NOT NULL COMMENT 'base64url',
        `rp_id` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Relying party id it was registered for',
        `public_key_cose` TEXT NOT NULL,
        `sign_count` INT UNSIGNED NOT NULL DEFAULT '0',
        `aaguid` VARCHAR(36) NULL DEFAULT NULL,
        `transports` VARCHAR(255) NULL DEFAULT NULL,
        `label` VARCHAR(255) NULL DEFAULT NULL COMMENT 'User-chosen device name',
        `key_wrap_mode` TINYINT(1) NOT NULL DEFAULT '0' COMMENT '0=none (second factor), 1=PRF, 2=server',
        `wrapped_private_key` TEXT NULL DEFAULT NULL,
        `wrap_salt` VARCHAR(64) NULL DEFAULT NULL,
        `backup_eligible` TINYINT(1) NOT NULL DEFAULT '0',
        `backup_state` TINYINT(1) NOT NULL DEFAULT '0',
        `created_at` INT(12) NOT NULL,
        `last_used_at` INT(12) NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_user_credential_id` (`credential_id`),
        KEY `idx_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    COMMENT='Passkeys used to sign in to TeamPass'"
        );
    }

}
