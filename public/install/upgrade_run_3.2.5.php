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
 * @file      upgrade_run_3.2.5.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SuperGlobal\SuperGlobal;
use TeampassClasses\Language\Language;
use TeampassClasses\ConfigManager\ConfigManager;

// The recovery CLI supplies an isolated DB connection and the original instance key.
if (PHP_SAPI !== 'cli' || !defined('TEAMPASS_RECOVERY_MIGRATION') || TEAMPASS_RECOVERY_MIGRATION !== true) {
// Load functions
require_once __DIR__.'/../sources/main.functions.php';

// init
loadClasses('DB');
$superGlobal = new SuperGlobal();
$lang = new Language();
error_reporting(E_ERROR | E_PARSE);
set_time_limit(600);

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

//include librairies
require_once TEAMPASS_ROOT . '/app/includes/language/english.php';
require_once TEAMPASS_ROOT . '/app/config/include.php';
require_once TEAMPASS_ROOT . '/app/config/settings.php';
require_once 'tp.functions.php';
require_once 'libs/aesctr.php';

// DataBase
// Test DB connexion
$pass = defuse_return_decrypted(DB_PASSWD);
$server = (string) DB_HOST;
$pre = (string) DB_PREFIX;
$database = (string) DB_NAME;
$port = (int) DB_PORT;
$user = (string) DB_USER;

$db_link = mysqli_connect(
    $server,
    $user,
    $pass,
    $database,
    $port
);
if ($db_link) {
    $db_link->set_charset(DB_ENCODING);
} else {
    echo '[{"finish":"1", "msg":"", "error":"Impossible to get connected to server. Error is: ' . addslashes(mysqli_connect_error()) . '!"}]';
    exit();
}

}

//---------------------------------------------------------------------

//--->BEGIN 3.2.5

require_once TEAMPASS_ROOT . '/app/sources/item_summary_sync_schema.php';
try {
    foreach (itemSummarySyncSchema($pre) as $catalogueSql) {
        if (mysqli_query($db_link, $catalogueSql) === false) {
            throw new RuntimeException('Catalogue setup failed.');
        }
    }
} catch (InvalidArgumentException | RuntimeException) {
    echo '[{"finish":"1", "msg":"", "error":"Unable to install API catalogue synchronization."}]';
    mysqli_close($db_link);
    exit();
}

// Each upgrade_run script is replayed on every upgrade.
require_once TEAMPASS_ROOT . '/app/sources/payment_cards_logic.php';
try {
    $paymentCardSetup = mysqli_query($db_link, paymentCardsSchemaSql($pre . 'payment_cards', $pre . 'users'))
        && mysqli_query($db_link, paymentCardsAccessSchemaSql($pre . 'payment_card_access', $pre . 'users'))
        && paymentCardsEnsureLogoPreviewColumn($db_link, $pre . 'payment_cards')
        && mysqli_query(
            $db_link,
            "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
             VALUES ('admin', 'enable_payment_cards', '0')"
        );
} catch (mysqli_sql_exception | InvalidArgumentException) {
    $paymentCardSetup = false;
}
if ($paymentCardSetup === false) {
    echo '[{"finish":"1", "msg":"", "error":"Unable to install the personal payment card store."}]';
    exit();
}

// Rights of users holding several roles (#5467): the restrictive rule stays in place until an
// administrator opts in. INSERT IGNORE: a replay never overrides that choice.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'roles_access_resolution', 'restrictive')"
);

// Roles synchronized with the groups of the identity provider at every OAuth2 sign-in (#5518):
// off until an administrator opts in. INSERT IGNORE: a replay never overrides that choice.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'oauth2_sync_roles', '0')"
);

// Generic OpenID Connect providers without preferred_username (Google): the login keeps coming
// from preferred_username and no e-mail domain is enforced until an administrator changes them.
// INSERT IGNORE: a replay never overrides that choice.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'oauth2_username_claim', 'preferred_username'), ('admin', 'oauth2_allowed_email_domains', '')"
);

// The New badge stays off until an administrator opts in. A replay preserves that choice.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'show_new_badge', '0')"
);

// The new interface is offered to everyone, and asks for opinions, until an administrator turns it off. A replay preserves that choice.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'ui_v2', '1'), ('admin', 'ui_v2_feedback', '1')"
);
// It had one setting for each page before
mysqli_query(
    $db_link,
    "DELETE FROM `" . $pre . "misc`
     WHERE `type` = 'admin' AND `intitule` IN ('ui_v2_login', 'ui_v2_items', 'ui_v2_profile', 'ui_v2_search', 'ui_v2_favourites',
        'ui_v2_kb', 'ui_v2_dashboard', 'ui_v2_renewal', 'ui_v2_export', 'ui_v2_import', 'ui_v2_admin')"
);
ConfigManager::invalidateCache();

// Journal of the settings and choices of the administrators, used by their control centre.
require_once __DIR__ . '/../../app/sources/pilot.functions.php';
try {
    $pilotSetup = true;
    foreach (pilotSchemaSql($pre) as $pilotSql) {
        $pilotSetup = $pilotSetup && mysqli_query($db_link, $pilotSql);
    }
} catch (mysqli_sql_exception) {
    $pilotSetup = false;
}
if ($pilotSetup === false) {
    echo '[{"finish":"1", "msg":"", "error":"Unable to create the journal of the settings."}]';
    mysqli_close($db_link);
    exit();
}

// Attachment cleanup checks for other references across items, including pending uploads.
try {
    $fileIndex = checkIndexExist($pre . 'files', 'idx_files_file', 'ADD INDEX idx_files_file (`file`)');
} catch (mysqli_sql_exception) {
    $fileIndex = false;
}
if ($fileIndex === false) {
    echo '[{"finish":"1", "msg":"", "error":"Unable to index attachment storage references."}]';
    mysqli_close($db_link);
    exit();
}

// The profile reads one user's activity across items. The other indexes start with the item.
// The full utf8mb4 action column exceeds the 767-byte limit on legacy COMPACT tables.
try {
    $activityIndex = checkIndexExist(
        $pre . 'log_items',
        'idx_log_items_user_action',
        'ADD INDEX idx_log_items_user_action (`id_user`, `action`(30), `date`, `id_item`)'
    );
} catch (mysqli_sql_exception) {
    $activityIndex = false;
}
if ($activityIndex === false) {
    echo '[{"finish":"1", "msg":"", "error":"Unable to index item activity by user."}]';
    mysqli_close($db_link);
    exit();
}

// Existing browser leases keep both columns NULL.
if (!addColumnIfNotExist($pre . 'items_edition', 'api_session_id', 'INT(12) DEFAULT NULL')
    || !addColumnIfNotExist($pre . 'items_edition', 'api_token_hash', 'CHAR(64) DEFAULT NULL')) {
    echo '[{"finish":"1", "msg":"", "error":"Unable to upgrade item editing leases."}]';
    mysqli_close($db_link);
    exit();
}

// The CSV import keeps the item e-mail (#5537): the staging table needs the column.
$res = addColumnIfNotExist(
    $pre . 'items_importations',
    'email',
    "VARCHAR(255) NULL DEFAULT NULL AFTER `folder`"
);
if ($res === false) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when adding field email to table items_importations: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}

// Staged import passwords are encrypted since 3.2.5.1. Rows left by earlier imports hold them in
// clear and cannot be resumed after an upgrade, which closes every session: remove them.
if (mysqli_query($db_link, 'DELETE FROM `' . $pre . 'items_importations`') === false) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when emptying table items_importations: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}

// Same for the passwords staged by PDF exports, encrypted since 3.2.5.2. The creation date lets the
// background tasks purge the exports left unfinished.
if (mysqli_query($db_link, 'DELETE FROM `' . $pre . 'export`') === false
    || addColumnIfNotExist($pre . 'export', 'created_at', 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP') === false
) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when updating table export: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}

// PIN of the browser extension: optional until an administrator requires it, per user or for new
// accounts. INSERT IGNORE: a replay never overrides that choice.
$res = addColumnIfNotExist(
    $pre . 'api',
    'extension_pin_required',
    "INT(1) NOT NULL DEFAULT '0' AFTER `allowed_to_delete`"
);
if ($res === false) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when adding field extension_pin_required to table api: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'api_new_users_pin_required', '0')"
);
ConfigManager::invalidateCache();

// Colour of a folder, a name of FOLDER_COLORS, empty for the usual one.
$res = addColumnIfNotExist($pre . 'nested_tree', 'color', "VARCHAR(20) NOT NULL DEFAULT '' AFTER `fa_icon_selected`");
if ($res === false) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when adding field color to table nested_tree: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}

// New interface, or the classic one: choice of each account.
$res = addColumnIfNotExist($pre . 'users', 'new_design', "TINYINT(1) NOT NULL DEFAULT '1'");
if ($res === false) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when adding field new_design to table users: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}

// It holds the id of a role: a TINYINT stopped at 127.
try {
    $managedByRole = mysqli_query(
        $db_link,
        "ALTER TABLE `" . $pre . "users` MODIFY COLUMN `isAdministratedByRole` INT(12) NOT NULL DEFAULT 0"
    );
} catch (mysqli_sql_exception) {
    $managedByRole = false;
}
if ($managedByRole === false) {
    echo '[{"finish":"1", "msg":"", "error":"An error appears when changing field isAdministratedByRole of table users: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}

// Personal items stored in a folder of another user's personal tree go back to their owner. The
// owner of that tree may have copied them: the administrator is told whose passwords to renew.
try {
    foreach (restoreMisplacedPersonalItems() as $restoredItems) {
        $restoredLabel = 'personal_items_restored: user #' . $restoredItems['user_id']
            . ', folder #' . $restoredItems['folder_id'] . ' of user #' . $restoredItems['tree_owner_id']
            . ', items ' . implode(', ', $restoredItems['items']) . ' - passwords to renew';
        error_log('TEAMPASS Upgrade 3.2.5 - ' . $restoredLabel);
        logEvents($SETTINGS, 'admin_action', $restoredLabel, (string) TP_USER_ID, 'TP');
    }
} catch (Throwable $e) {
    // Never blocking: the items stay where they are and the next upgrade tries again.
    error_log('TEAMPASS Upgrade 3.2.5 - personal items not restored: ' . $e->getMessage());
}

// Existing category links remain local to their folder until an administrator opts in.
if (addColumnIfNotExist($pre . 'categories_folders', 'inherit_subfolders', 'TINYINT(1) NOT NULL DEFAULT 0') === false
    || checkIndexExist(
        $pre . 'categories_folders',
        'idx_category_inheritance',
        'ADD INDEX `idx_category_inheritance` (`inherit_subfolders`, `id_folder`, `id_category`)'
    ) === false
) {
    echo json_encode([['finish' => '1', 'msg' => '', 'error' => (new Language())->get('fields_inheritance_upgrade_error')]]);
    mysqli_close($db_link);
    exit();
}

// Alert of a sign-in from a browser the account was never opened from. On by default: the first
// browser of each account is recorded without an alert, so the upgrade sends no email by itself.
require_once TEAMPASS_ROOT . '/app/sources/new_device_logic.php';
if (mysqli_query($db_link, newDeviceSchemaSql($pre . 'users_known_devices')) === false) {
    echo '[{"finish":"1", "msg":"", "error":"Error creating users_known_devices table: ' . addslashes(mysqli_error($db_link)) . '"}]';
    mysqli_close($db_link);
    exit();
}
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'new_device_login_alert', '1')"
);

// Shared accounts: several people signed in at once with one designated account, and an own
// session maximum for any account. Off by default, and no account is designated.
require_once TEAMPASS_ROOT . '/app/sources/web_sessions_logic.php';
foreach (webSessionUserColumns() as $column => $definition) {
    if (addColumnIfNotExist($pre . 'users', $column, $definition) === false) {
        echo '[{"finish":"1", "msg":"", "error":"Error adding column ' . $column . ' to users table: ' . addslashes(mysqli_error($db_link)) . '"}]';
        mysqli_close($db_link);
        exit();
    }
}
foreach ([
    'web_sessions' => webSessionsSchemaSql($pre . 'web_sessions'),
    'log_items_web_sessions' => webSessionsLogLinkSchemaSql($pre . 'log_items_web_sessions'),
] as $table => $sql) {
    if (mysqli_query($db_link, $sql) === false) {
        echo '[{"finish":"1", "msg":"", "error":"Error creating ' . $table . ' table: ' . addslashes(mysqli_error($db_link)) . '"}]';
        mysqli_close($db_link);
        exit();
    }
}
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'concurrent_web_sessions_enabled', '0')"
);

// Content-Security-Policy of the pages of the new interface. It starts by reporting only: what
// it would block is written in the system log, and nothing changes for the users.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('admin', 'web_csp_mode', 'report')"
);

// Restore verification of each scheduled backup, without import. On by default: it only reads
// the backup that was just written, in a background task of its own.
mysqli_query(
    $db_link,
    "INSERT IGNORE INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
     VALUES ('settings', 'bck_scheduled_verify', '1')"
);

// Save upgrade timestamp (upsert: always update if exists)
mysqli_query(
    $db_link,
    "INSERT INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`) VALUES ('admin', 'upgrade_timestamp', " . time() . ")
     ON DUPLICATE KEY UPDATE `valeur` = VALUES(`valeur`)"
);

// Encrypt the credential settings still stored in plaintext, the OAuth2 client secret and
// the keys of Duo included since 3.2.5 (secret_settings_logic.php). Idempotent and never blocking: a value that cannot be
// encrypted is left as it is and keeps working (tpGetSecretSetting() still accepts plaintext).
$secretSettingsStats = tpEncryptStoredSecretSettings($SETTINGS);
if ($secretSettingsStats['encrypted'] + $secretSettingsStats['flagged'] + $secretSettingsStats['failed'] > 0) {
    error_log(
        'TEAMPASS Upgrade 3.2.5 - credential settings: '
        . $secretSettingsStats['encrypted'] . ' encrypted, '
        . $secretSettingsStats['flagged'] . ' flagged, '
        . $secretSettingsStats['failed'] . ' left in plaintext'
    );
}

//--->END 3.2.5

// Close connection
mysqli_close($db_link);

// Finished
echo '[{"finish":"1" , "next":"", "error":""}]';
