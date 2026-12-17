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
 * @file      upgrade_operations.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use EZimuel\PHPSecureSession;
use TeampassClasses\SuperGlobal\SuperGlobal;
use TeampassClasses\Language\Language;
use TeampassClasses\ConfigManager\ConfigManager;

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
require_once __DIR__.'/tp.functions.php';
require_once __DIR__.'/libs/aesctr.php';

// Prepare POST variables
$post_nb = filter_input(INPUT_POST, 'nb', FILTER_SANITIZE_NUMBER_INT);
$post_start = filter_input(INPUT_POST, 'start', FILTER_SANITIZE_NUMBER_INT);

// Load libraries
$superGlobal = new SuperGlobal();
$lang = new Language(); 

// Some init
$_SESSION['settings']['loaded'] = '';
$finish = true;

// Get the encrypted password
define('DB_PASSWD_CLEAR', defuse_return_decrypted(DB_PASSWD));

// DataBase
// Test DB connexion
$pass = (string) DB_PASSWD_CLEAR;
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

// Get POST with operation to perform. The command-line upgrade (app/scripts/upgrade-cli.php)
// passes it as the first argument instead: $argv is only read under the CLI SAPI, and only the
// single-pass operations that need no nb/start input are accepted there.
if (PHP_SAPI === 'cli') {
    $post_operation = (string) ($argv[1] ?? '');
    if (in_array($post_operation, ['sanitize_legacy_fa_icons', 'sanitize_directory_user_fields', 'sanitize_imported_folder_titles', 'sanitize_legacy_setting_entities'], true) === false) {
        echo '[{"finish":"1", "next":"", "error":"Operation not available from the command line"}]';
        exit();
    }
} else {
    // The category update includes this file for its helper functions only.
    $post_operation = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'upgrade_operations.php'
        ? filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS) : null;
}

if (isset($post_operation) === true && empty($post_operation) === false && strpos($post_operation, 'step') === false) {
    $total = 0;
    /**
     * TAG - 20230604_1
     */
    if ($post_operation === '20230604_1') {
        // ---->
        // OPERATION - 20230604_1 - generate key for item_key

        // Start transaction to avoid autocommit
        mysqli_begin_transaction($db_link, MYSQLI_TRANS_START_READ_WRITE);

        // Get items to treat
        $rows = mysqli_query(
            $db_link,
            "SELECT id FROM ".$pre."items
            WHERE item_key = '-1'
            ORDER BY id
            LIMIT ".$post_nb.";"
        );
        // Handle error on query
        if (!$rows) {
            echo '[{"finish":"1" , "error":"'.mysqli_error($db_link).'"}]';
            mysqli_commit($db_link);
            mysqli_close($db_link);
            exit();
        }

        // Get total of items to treat
        $total = mysqli_num_rows($rows);

        // Loop on items and update for requested ones
        if ((int) $total > 0) {
            while ($row = mysqli_fetch_array($rows, MYSQLI_ASSOC)) {
                // Gererate a key and update
                mysqli_query(
                    $db_link,
                    "UPDATE `".$pre."items`
                    SET `item_key` = '".uniqidReal(50)."'
                    WHERE `id` = ".$row['id'].";"
                );
                if (mysqli_error($db_link)) {
                    echo '[{"finish":"1", "next":"", "error":"MySQL Error! '.addslashes(mysqli_error($db_link)).'"}]';
                    mysqli_commit($db_link);
                    mysqli_close($db_link);
                    exit();
                }
            }
        }

        // Manage end of operation
        if ($total === 0) {
            $finish = 1;
        } else {
            $finish = 0;
        }
        // ----<
    } elseif ($post_operation === 'populateItemsTable_CreatedAt') {
        $finish = populateItemsTable_CreatedAt($pre);
    } elseif ($post_operation === 'populateItemsTable_UpdatedAt') {
        $finish = populateItemsTable_UpdatedAt($pre);
    } elseif ($post_operation === 'populateItemsTable_DeletedAt') {
        $finish = populateItemsTable_DeletedAt($pre);
    } elseif ($post_operation === '20231017_1') {
            // ---->
            // OPERATION - 20231017_1 - remove all existing keys
            // if item is personal and user is not owner

            installPurgeUnnecessaryKeys(true, 0,$pre);
    } elseif ($post_operation === 'Transparent_recovery_migration') {
        // OPERATION for users transparent recovery
        $finish = transparentRecovery($pre);
    } elseif ($post_operation === 'clean_duplicate_sharekeys') {
        $tables = ['sharekeys_items', 'sharekeys_fields', 'sharekeys_files', 'sharekeys_suggestions', 'sharekeys_logs'];
        foreach ($tables as $table) {
            cleanDuplicateSharekeys($pre.$table);
        }
    } elseif ($post_operation === 'deduplicate_misc') {
        $finish = deduplicateMisc($pre);
    } elseif ($post_operation === 'sanitize_legacy_fa_icons') {
        $finish = sanitizeLegacyFaIcons($pre);
    } elseif ($post_operation === 'sanitize_directory_user_fields') {
        $finish = sanitizeDirectoryUserFields($pre);
    } elseif ($post_operation === 'sanitize_imported_folder_titles') {
        $finish = sanitizeImportedFolderTitles($pre);
    } elseif ($post_operation === 'sanitize_legacy_setting_entities') {
        $finish = sanitizeLegacySettingEntities($pre);
    }
    mysqli_commit($db_link);
    echo '[{"finish":"'.$finish.'" , "next":"", "error":"", "total":"'.$total.'"}]';
}

/**
 * 3.1.7 - Deduplicate teampass_misc and add UNIQUE KEY on (type, intitule)
 *
 * Processes in batches of 500 to avoid server timeouts on large datasets.
 * On each call:
 *   - If the UNIQUE KEY already exists → returns 1 (already done).
 *   - Selects up to 500 duplicate row IDs (rows that are not the "winner"
 *     of their (type, intitule) group) and deletes them.
 *     Winner = highest COALESCE(updated_at, created_at); ties broken by
 *     highest increment_id.
 *   - If the deleted batch was smaller than the batch size (no more
 *     duplicates remain) → adds the UNIQUE KEY and returns 1 (finished).
 *   - Otherwise → returns 0 (caller must loop again).
 *
 * @param string $pre Table prefix
 * @return int 1 = finished, 0 = call again
 */
function deduplicateMisc(string $pre): int
{
    global $db_link;

    // Already done if the UNIQUE KEY exists
    $check = mysqli_query($db_link, "SHOW INDEX FROM `{$pre}misc` WHERE Key_name = 'uk_type_intitule'");
    if ($check !== false && mysqli_num_rows($check) > 0) {
        return 1;
    }

    $batchSize = 500;

    // Find IDs of rows to delete: every row that is NOT the winner of its
    // (type, intitule) group.  Winner = latest timestamp; ties → highest id.
    $rows = mysqli_query(
        $db_link,
        "SELECT t1.increment_id
         FROM `{$pre}misc` t1
         INNER JOIN `{$pre}misc` t2
           ON  t1.type      = t2.type
           AND t1.intitule  = t2.intitule
           AND (
             CAST(COALESCE(NULLIF(t1.updated_at, ''), t1.created_at, '0') AS UNSIGNED)
               < CAST(COALESCE(NULLIF(t2.updated_at, ''), t2.created_at, '0') AS UNSIGNED)
             OR (
               CAST(COALESCE(NULLIF(t1.updated_at, ''), t1.created_at, '0') AS UNSIGNED)
                 = CAST(COALESCE(NULLIF(t2.updated_at, ''), t2.created_at, '0') AS UNSIGNED)
               AND t1.increment_id < t2.increment_id
             )
           )
         LIMIT {$batchSize}"
    );

    if ($rows === false || mysqli_num_rows($rows) === 0) {
        // No duplicates left — add the UNIQUE constraint
        mysqli_query($db_link, "ALTER TABLE `{$pre}misc` ADD UNIQUE KEY `uk_type_intitule` (`type`, `intitule`)");
        return 1;
    }

    $ids = [];
    while ($row = mysqli_fetch_assoc($rows)) {
        $ids[] = (int) $row['increment_id'];
    }
    $deleted = count($ids);

    mysqli_query($db_link, "DELETE FROM `{$pre}misc` WHERE increment_id IN (" . implode(',', $ids) . ")");

    // If the batch was not full, this was the last batch — add the constraint
    if ($deleted < $batchSize) {
        mysqli_query($db_link, "ALTER TABLE `{$pre}misc` ADD UNIQUE KEY `uk_type_intitule` (`type`, `intitule`)");
        return 1;
    }

    // Full batch: there may be more duplicates — request another call
    return 0;
}

/**
 * 3.2.1 - Strip unsafe characters from stored Font Awesome icon classes.
 *
 * Before 3.2.1, the API item create/update flow stored the `icon` parameter verbatim in
 * `items.fa_icon`. Both write paths now constrain it to `[a-zA-Z0-9 _-]`, but the fix is
 * not retroactive: an instance upgraded from an older release still carries whatever was
 * written back then, and that value is rendered inside a class attribute.
 * The same normalisation is applied to `nested_tree.fa_icon` / `fa_icon_selected`, whose
 * values are concatenated server-side in `sources/tree.php`.
 *
 * Runs in a single pass: only rows actually containing a character outside the allow-list
 * are rewritten, so a clean database performs three cheap no-op updates.
 *
 * @param string $pre Table prefix
 * @return int 1 = finished
 */
function sanitizeLegacyFaIcons(string $pre): int
{
    global $db_link;

    // Characters allowed in a Font Awesome class list: letters, digits, space, underscore, hyphen.
    $allowed = "a-zA-Z0-9 _-";

    $targets = [
        [$pre . 'items', 'fa_icon'],
        [$pre . 'nested_tree', 'fa_icon'],
        [$pre . 'nested_tree', 'fa_icon_selected'],
    ];

    foreach ($targets as [$table, $column]) {
        $query = "UPDATE `" . $table . "`
            SET `" . $column . "` = REGEXP_REPLACE(`" . $column . "`, '[^" . $allowed . "]', '')
            WHERE `" . $column . "` REGEXP '[^" . $allowed . "]'";

        if (mysqli_query($db_link, $query) === false) {
            // MariaDB < 10.0.5 and MySQL < 8.0 have no REGEXP_REPLACE: fall back to a
            // row-by-row rewrite so the cleanup still happens on older servers.
            sanitizeLegacyFaIconsFallback($table, $column, $allowed);
        }
    }

    return 1;
}

/**
 * Row-by-row fallback for sanitizeLegacyFaIcons() when REGEXP_REPLACE is unavailable.
 *
 * @param string $table   Prefixed table name
 * @param string $column  Column holding the icon classes
 * @param string $allowed Allowed character class (without the brackets)
 * @return void
 */
function sanitizeLegacyFaIconsFallback(string $table, string $column, string $allowed): void
{
    global $db_link;

    $rows = mysqli_query(
        $db_link,
        "SELECT `id`, `" . $column . "` AS `icon` FROM `" . $table . "`
        WHERE `" . $column . "` REGEXP '[^" . $allowed . "]'"
    );

    if ($rows === false) {
        error_log('TEAMPASS Error - sanitizeLegacyFaIcons select failed: ' . mysqli_error($db_link));
        return;
    }

    while ($row = mysqli_fetch_assoc($rows)) {
        $clean = (string) preg_replace('/[^a-zA-Z0-9 _-]/', '', (string) $row['icon']);
        mysqli_query(
            $db_link,
            "UPDATE `" . $table . "`
            SET `" . $column . "` = '" . mysqli_real_escape_string($db_link, $clean) . "'
            WHERE `id` = " . (int) $row['id']
        );
    }

    mysqli_free_result($rows);
}

/**
 * 3.2.1.6 - Neutralize the identity fields of directory-created accounts.
 *
 * Until 3.2.1.6, externalAdCreateUser() stored `email`, `name` and `lastname` exactly as the
 * LDAP or OAuth2 directory returned them, so a display name carrying markup was persisted
 * verbatim and rendered in the admin screens. The creation path is fixed, but the fix is
 * not retroactive: accounts provisioned by an earlier release still hold the raw value.
 *
 * Normalization is decode-then-encode so it is idempotent and safe to run on rows that are
 * already clean: entities are decoded until the string stops changing (a double-encoded
 * payload only reveals its markup on the second pass), then the five HTML-significant
 * characters are re-encoded, accents left as they are.
 *
 * Every account is processed, not only the directory ones. The security problem was limited
 * to `externalAdCreateUser()`, but `add_new_user`, `store_user_changes` and
 * `add_user_from_ad` used FILTER_SANITIZE_FULL_SPECIAL_CHARS and therefore stored "Jérôme"
 * as "J&eacute;r&ocirc;me". Those paths now use htmlspecialchars, so normalizing the whole
 * table is what keeps stored names and newly written ones in the same form.
 *
 * `login` is left alone on purpose: it is the value later logins are matched on
 * (getUserCompleteData()), and identifyUser() filters the submitted login the same way
 * before comparing — rewriting it here would lock accounts out.
 *
 * @param string $pre Table prefix
 * @return int 1 = finished
 */
function sanitizeDirectoryUserFields(string $pre): int
{
    global $db_link;

    $rows = mysqli_query(
        $db_link,
        "SELECT `id`, `email`, `name`, `lastname` FROM `{$pre}users`"
    );

    if ($rows === false) {
        error_log('TEAMPASS Error - sanitizeDirectoryUserFields select failed: ' . mysqli_error($db_link));
        return 1;
    }

    while ($row = mysqli_fetch_assoc($rows)) {
        // users.name and users.lastname are varchar(100), users.email varchar(250).
        $email = (string) filter_var((string) $row['email'], FILTER_SANITIZE_EMAIL);
        $name = normalizeStoredHtmlValue((string) $row['name'], 100);
        $lastname = normalizeStoredHtmlValue((string) $row['lastname'], 100);

        // Only touch what actually changes, so a clean database performs no write at all.
        if ($email === (string) $row['email']
            && $name === (string) $row['name']
            && $lastname === (string) $row['lastname']
        ) {
            continue;
        }

        mysqli_query(
            $db_link,
            "UPDATE `{$pre}users` SET
                `email` = '" . mysqli_real_escape_string($db_link, $email) . "',
                `name` = '" . mysqli_real_escape_string($db_link, $name) . "',
                `lastname` = '" . mysqli_real_escape_string($db_link, $lastname) . "'
            WHERE `id` = " . (int) $row['id']
        );

        if (mysqli_error($db_link)) {
            error_log('TEAMPASS Error - sanitizeDirectoryUserFields update failed: ' . mysqli_error($db_link));
        }
    }

    mysqli_free_result($rows);

    return 1;
}

/**
 * 3.2.1.6 - Neutralize folder titles stored raw by the import.
 *
 * Until 3.2.1.6, createFolder() (sources/import.queries.php) decoded HTML entities before
 * writing `nested_tree.title`, which undid the FILTER_SANITIZE_FULL_SPECIAL_CHARS the import
 * had just applied: a KeePass group named with a tag was stored executable. The write path
 * is fixed, but trees imported by an earlier release still hold the raw value.
 *
 * The same decode-then-encode normalization as the users pass, so it is idempotent and
 * leaves folders created through the web or the API untouched — those already store this
 * exact form. Personal folders are named after a user id, so digits pass through unchanged.
 *
 * @param string $pre Table prefix
 * @return int 1 = finished
 */
function sanitizeImportedFolderTitles(string $pre): int
{
    global $db_link;

    $rows = mysqli_query($db_link, "SELECT `id`, `title` FROM `{$pre}nested_tree`");

    if ($rows === false) {
        error_log('TEAMPASS Error - sanitizeImportedFolderTitles select failed: ' . mysqli_error($db_link));
        return 1;
    }

    $updates = [];
    while ($row = mysqli_fetch_assoc($rows)) {
        // nested_tree.title is varchar(255).
        $title = normalizeStoredHtmlValue((string) $row['title'], 255);

        // Only touch what actually changes, so a clean database performs no write at all.
        if ($title !== (string) $row['title']) {
            $updates[(int) $row['id']] = $title;
        }
    }
    mysqli_free_result($rows);

    foreach ($updates as $id => $title) {
        mysqli_query(
            $db_link,
            "UPDATE `{$pre}nested_tree`
            SET `title` = '" . mysqli_real_escape_string($db_link, $title) . "'
            WHERE `id` = " . $id
        );

        if (mysqli_error($db_link)) {
            error_log('TEAMPASS Error - sanitizeImportedFolderTitles update failed: ' . mysqli_error($db_link));
        }
    }

    return 1;
}

/**
 * 3.2.4 - Repair the admin settings whose accented letters were stored as named entities
 * ("Soci&eacute;t&eacute;" instead of "Société"). See tpRepairLegacySettingEntities().
 *
 * @param string $pre Table prefix
 * @return int 1 = finished
 */
function sanitizeLegacySettingEntities(string $pre): int
{
    global $db_link;

    require_once __DIR__ . '/setting_entities_migration.php';

    try {
        tpRepairLegacySettingEntities($db_link, $pre . 'misc');
    } catch (Throwable $e) {
        error_log('TEAMPASS Error - sanitizeLegacySettingEntities failed: ' . $e->getMessage());
    }

    return 1;
}

/**
 * Decode HTML entities until the value stabilizes, then re-encode the characters that
 * matter. Mirrors what the application now stores, while staying idempotent.
 *
 * Encoding makes a string longer, so a value that already filled its column would no longer
 * fit. Rather than let the server truncate it — which would leave a half-written entity such
 * as "&quo" — the decoded text is shortened until its encoded form fits.
 *
 * @param string $value     Stored value
 * @param int    $maxLength Column length in bytes
 * @return string Normalized value, guaranteed to fit
 */
function normalizeStoredHtmlValue(string $value, int $maxLength): string
{
    for ($pass = 0; $pass < 5; ++$pass) {
        $previousPass = $value;
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if ($value === $previousPass) {
            break;
        }
    }

    $encoded = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

    while (strlen($encoded) > $maxLength && $value !== '') {
        $value = mb_substr($value, 0, max(0, mb_strlen($value) - 1), 'UTF-8');
        $encoded = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    return $encoded;
}

/**
 * 3.1.5.5
 * Clean duplicate sharekeys from database
 * Keeps only the most recent entry for each object_id/user_id pair
 * 
 * @param string $tableName Table name (without prefix)
 * @return int Number of duplicates removed
 */
function cleanDuplicateSharekeys(string $tableName): int
{
    global $db_link;
    
    // Find duplicates
    $result = mysqli_query(
        $db_link,
        "SELECT object_id, user_id, COUNT(*) as count
        FROM `" . $tableName . "`
        GROUP BY object_id, user_id
        HAVING count > 1"
    );
    
    if (!$result) {
        return 1;
    }
    
    while ($duplicate = mysqli_fetch_assoc($result)) {
        // Keep only the most recent usable entry: an empty share_key never wins over a real one
        // (#5493), the most recent row is kept only when all of them are empty.
        $deleteQuery = "DELETE FROM `" . $tableName . "`
            WHERE object_id = " . (int) $duplicate['object_id'] . "
            AND user_id = " . (int) $duplicate['user_id'] . "
            AND increment_id NOT IN (
                SELECT * FROM (
                    SELECT COALESCE(MAX(CASE WHEN share_key <> '' THEN increment_id END), MAX(increment_id))
                    FROM `" . $tableName . "`
                    WHERE object_id = " . (int) $duplicate['object_id'] . "
                    AND user_id = " . (int) $duplicate['user_id'] . "
                ) as temp
            )";
        
        if (mysqli_query($db_link, $deleteQuery)) {
            // Do nothing and continue
        } else {
            error_log('TEAMPASS Error - cleanDuplicateSharekeys delete failed: ' . mysqli_error($db_link));
        }
    }
    
    mysqli_free_result($result);
    return 1;
}

/**
 * 3.1.5 - Transparent Key Recovery
 * Generate user_derivation_seed for existing users (will be finalized on first login)
 * Process in batches of 50 users to avoid timeout
 */
function transparentRecovery(string $pre)
{
    global $db_link;
    $batch_size = 50;
    $offset = 0;

    // Check if transparent_key_recovery_migration log entry exists
    $result = mysqli_query(
        $db_link,
        "SELECT * FROM `" . $pre . "log_system`
        WHERE label = 'transparent_key_recovery_migration' AND qui = 'system'"
    );

    if (mysqli_num_rows($result) === 0) {
        while (true) {
            $result = mysqli_query(
                $db_link,
                "SELECT id FROM `" . $pre . "users`
                WHERE user_derivation_seed IS NULL
                AND disabled = 0
                AND private_key IS NOT NULL
                AND private_key != 'none'
                LIMIT " . $offset . ", " . $batch_size
            );

            if (mysqli_num_rows($result) === 0) {
                break;
            }

            while ($row = mysqli_fetch_assoc($result)) {
                // Generate unique seed for each user
                $user_seed = bin2hex(openssl_random_pseudo_bytes(32));

                mysqli_query(
                    $db_link,
                    "UPDATE `" . $pre . "users`
                    SET user_derivation_seed = '" . $user_seed . "',
                        last_pw_change = " . time() . "
                    WHERE id = " . intval($row['id'])
                );
            }

            $offset += $batch_size;
        }

        // Add log entry for migration completion
        mysqli_query(
            $db_link,
            "INSERT INTO `" . $pre . "log_system`
            (`date`, `type`, `qui`, `label`)
            VALUES
                ('" . time() . "', 'transparent_key_recovery_migration', '1', 'Transparent key recovery migration completed')"
        );
    }
    return 1;
}

/**
 * 
 */
function populateItemsTable_CreatedAt($pre)
{
    global $db_link;

    // loop on items - created_at
    $items = mysqli_query(
        $db_link,
        "select i.id as id, ls.date as datetime
        from `" . $pre . "items` as i
        inner join `" . $pre . "log_items` as ls on ls.id_item = i.id
        WHERE ls.action = 'at_creation' AND i.created_at IS NULL;"
    );

    // Empty lists
    $updateCases = [];
    $ids = [];

    // Generate lists of items to update
    while ($item = mysqli_fetch_assoc($items)) {
        if (empty((string) $item['datetime']) === false) {
            $ids[] = $item['id'];
            $updateCases[] = "WHEN id = " . $item['id'] . " THEN '" . $item['datetime'] . "'";
        }
    }

    // Update table in unique query
    if (!empty($ids)) {
        $idsList = implode(',', $ids);
        $updateQuery = "
            UPDATE `" . $pre . "items`
            SET created_at = CASE " . implode(' ', $updateCases) . " END
            WHERE id IN (" . $idsList . ")
        ";
        mysqli_query($db_link, $updateQuery);
    }

    // All items are processed.
    return 1;
}

function populateItemsTable_UpdatedAt($pre)
{
    global $db_link;
    // Start transaction to avoid autocommit
    mysqli_begin_transaction($db_link, MYSQLI_TRANS_START_READ_WRITE);

    // loop on items - updated_at
    $items = mysqli_query(
        $db_link,
        "select i.id as id, (select date from " . $pre . "log_items where action = 'at_modification' and id_item=id order by date DESC limit 1) as datetime 
        from `" . $pre . "items` as i;"
    );
    while ($item = mysqli_fetch_assoc($items)) {
        if (is_null($item['datetime']) === false) {
            // update updated_at field
            mysqli_query(
                $db_link,
                "UPDATE `" . $pre . "items` SET updated_at = '".$item['datetime']."' WHERE id = ".$item['id']
            );
        }
    }

    // Commit transaction.
    mysqli_commit($db_link);

    return 1;
}

function populateItemsTable_DeletedAt($pre)
{
    global $db_link;
    // Start transaction to avoid autocommit
    mysqli_begin_transaction($db_link, MYSQLI_TRANS_START_READ_WRITE);

    // loop on items - deleted_at
    $items = mysqli_query(
        $db_link,
        "select i.id as id, (select date from " . $pre . "log_items where action = 'at_deleted' and id_item=id order by date DESC limit 1) as datetime
        from `" . $pre . "items` as i;"
    );
    while ($item = mysqli_fetch_assoc($items)) {
        if (is_null($item['datetime']) === false) {
            // update updated_at field
            mysqli_query(
                $db_link,
                "UPDATE `" . $pre . "items` SET deleted_at = '".$item['datetime']."' WHERE id = ".$item['id']
            );
        }
    }

    // Commit transaction.
    mysqli_commit($db_link);

    return 1;
}


/**
 * Delete unnecessary keys for personal items
 *
 * @param boolean $allUsers
 * @param integer $user_id
 * @return void
 */
function installPurgeUnnecessaryKeys(bool $allUsers, int $user_id, string $pre)
{
    global $db_link;

    // Do init
    $allUsers = $allUsers === true ? true : false;

    if ($allUsers === true) {
        $users = mysqli_query(
            $db_link,
            'SELECT id
            FROM ' . $pre . 'users
            WHERE id NOT IN ('.OTV_USER_ID.', '.TP_USER_ID.', '.SSH_USER_ID.', '.API_USER_ID.')
            ORDER BY login ASC'
        );
        while ($user = mysqli_fetch_assoc($users)) {
            installPurgeUnnecessaryKeysForUser((int) $user['id'], $pre);
        }
    } else {
        installPurgeUnnecessaryKeysForUser((int) $user_id, $pre);
    }
}

/**
 * Delete unnecessary keys for personal items
 *
 * @param integer $user_id
 * @return void
 */
function installPurgeUnnecessaryKeysForUser(int $user_id, string $pre)
{
    global $db_link;

    // Start transaction to avoid autocommit
    mysqli_begin_transaction($db_link, MYSQLI_TRANS_START_READ_WRITE);

    if ($user_id === 0) {
        return;
    }

    // The owner of a personal item is the owner of the personal tree holding it, never its creator
    // (#5493). Items on which the owner holds no key are left untouched.
    $result = mysqli_query(
        $db_link,
        'SELECT i.id
        FROM ' . $pre . 'items AS i
        INNER JOIN ' . $pre . 'nested_tree AS n ON n.id = i.id_tree
        INNER JOIN ' . $pre . 'nested_tree AS r ON n.nleft BETWEEN r.nleft AND r.nright
        INNER JOIN ' . $pre . 'sharekeys_items AS sk ON sk.object_id = i.id AND sk.user_id = '.$user_id.' AND sk.share_key != ""
        WHERE i.perso = 1 AND r.parent_id = 0 AND r.personal_folder = 1 AND r.title = "'.$user_id.'"',
    );
    $rowcount = mysqli_num_rows($result);
    if ($rowcount > 0) {
        // Build list of items id
        $pfItemsList = [];
        while ($row = mysqli_fetch_assoc($result)) {
            array_push($pfItemsList, $row['id']);
        }

        $pfItemsList = implode(',', array_map('intval', $pfItemsList));
        // Item keys
        mysqli_query(
            $db_link,
            'DELETE FROM ' . $pre . 'sharekeys_items
            WHERE object_id IN ('.$pfItemsList.') AND user_id NOT IN ('.TP_USER_ID.', '.$user_id.')'
        );
        // Keys of the attached objects (files, fields, logs): each table is keyed by its own object
        // id. A foreign key is removed only from an object on which the owner holds a key too.
        $attachedObjects = [
            'sharekeys_files' => 'SELECT id FROM ' . $pre . 'files WHERE id_item IN ('.$pfItemsList.')',
            'sharekeys_fields' => 'SELECT id FROM ' . $pre . 'categories_items WHERE item_id IN ('.$pfItemsList.')',
            'sharekeys_logs' => 'SELECT increment_id FROM ' . $pre . 'log_items WHERE id_item IN ('.$pfItemsList.')',
        ];
        foreach ($attachedObjects as $sharekeysTable => $objectsQuery) {
            $owned = mysqli_query(
                $db_link,
                'SELECT object_id FROM ' . $pre . $sharekeysTable . '
                WHERE user_id = '.$user_id.' AND share_key != "" AND object_id IN ('.$objectsQuery.')'
            );
            $ownerObjects = [];
            while ($owned !== false && ($row = mysqli_fetch_assoc($owned))) {
                $ownerObjects[] = (int) $row['object_id'];
            }
            if (count($ownerObjects) > 0) {
                mysqli_query(
                    $db_link,
                    'DELETE FROM ' . $pre . $sharekeysTable . '
                    WHERE object_id IN ('.implode(',', $ownerObjects).') AND user_id NOT IN ('.TP_USER_ID.', '.$user_id.')'
                );
            }
        }
    }

    // Commit transaction.
    mysqli_commit($db_link);
}


/**
 * Permits to refresh the categories of folders
 *
 * @param array $folderIds
 * @return void
 */
function installHandleFoldersCategories(
    array $folderIds, $pre
)
{
    global $db_link;
    $filename = '../app/config/settings.php';
    include_once '../sources/main.functions.php';
    $pass = defuse_return_decrypted(DB_PASSWD);
    $server = DB_HOST;
    $pre = DB_PREFIX;
    $database = DB_NAME;
    $port = intval(DB_PORT);
    $user = DB_USER;
    $arr_data = array();
    $mysqli2 = new mysqli($server, $user, $pass, $database, $port);

    // force full list of folders
    if (count($folderIds) === 0) {
        $result = $mysqli2->query('SELECT id
            FROM ' . $pre . 'nested_tree
            WHERE personal_folder = 0',
        );
        $rowcount = $result->num_rows;
        if ($rowcount > 0) {
            while ($row = $result->fetch_assoc()) {
                array_push($folderIds, $row['id']);
            }
        }
    }

    // Get complexity
    defineComplexity();

    // update
    foreach ($folderIds as $folder) {
        // Do we have Categories
        // get list of associated Categories
        $arrCatList = array();
        $result = $mysqli2->query('SELECT c.id, c.title, c.level, c.type, c.masked, c.order, c.encrypted_data, c.role_visibility, c.is_mandatory,
            f.id_category AS category_id
            FROM ' . $pre . 'categories_folders AS f
            INNER JOIN ' . $pre . 'categories AS c ON (f.id_category = c.parent_id)
            WHERE id_folder = '.$folder
        );
        $rowcount = $result->num_rows;
        if ($rowcount > 0) {
            while ($row = $result->fetch_assoc()) {
                $arrCatList[$row['id']] = array(
                    'id' => $row['id'],
                    'title' => $row['title'],
                    'level' => $row['level'],
                    'type' => $row['type'],
                    'masked' => $row['masked'],
                    'order' => $row['order'],
                    'encrypted_data' => $row['encrypted_data'],
                    'role_visibility' => $row['role_visibility'],
                    'is_mandatory' => $row['is_mandatory'],
                    'category_id' => $row['category_id'],
                );
            }
        }
        $arr_data['categories'] = $arrCatList;

        // Now get complexity
        $valTemp = '';
        $result = $mysqli2->query('SELECT valeur
            FROM ' . $pre . 'misc
            WHERE type = "complex" AND intitule = '.$folder
        );
        $rowcount = $result->num_rows;
        if ($rowcount > 0) {
            while ($row = $result->fetch_assoc()) {
                $valTemp = array(
                    'value' => $row['valeur'],
                    'text' => TP_PW_COMPLEXITY[$row['valeur']][1],
                );
            }
        }
        $arr_data['complexity'] = $valTemp;

        // Now get Roles
        $valTemp = '';
        $result = $mysqli2->query('SELECT t.title
            FROM ' . $pre . 'roles_values as v
            INNER JOIN ' . $pre . 'roles_title as t ON (v.role_id = t.id)
            WHERE v.folder_id = '.$folder.'
            GROUP BY title'
        );
        $rowcount = $result->num_rows;
        if ($rowcount > 0) {
            while ($row = $result->fetch_assoc()) {
                $valTemp .= (empty($valTemp) === true ? '' : ' - ') . $row['title'];
            }
        }
        $arr_data['visibilityRoles'] = $valTemp;

        // now save in DB
        $mysqli2->query("UPDATE " . $pre . "nested_tree SET categories = '".json_encode($arr_data)."' WHERE id = ".$folder);
    }
    
    mysqli_close($mysqli2);
}
