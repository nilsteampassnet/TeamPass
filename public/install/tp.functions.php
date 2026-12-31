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
 * @file      tp.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use Defuse\Crypto\Key;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception as CryptoException;
use Elegant\Sanitizer\Sanitizer;
use voku\helper\AntiXSS;

// The legacy migration files are also CLI entry points. HTTP calls must claim the current
// wizard checkpoint before any of those scripts can write to the database.
$wizardScript = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if (PHP_SAPI !== 'cli' && (str_starts_with($wizardScript, 'upgrade_run_') || $wizardScript === 'upgrade_operations.php')) {
    require_once TEAMPASS_ROOT . '/app/sources/upgrade_wizard.php';
    UpgradeWizardCheckpoint::authorize();
    try {
        $wizard = UpgradeWizardCheckpoint::connect();
        if ($wizardScript === UpgradeWizardCheckpoint::USERS_SCRIPT && isset($_POST['step'])) {
            $wizard->track($wizard->claim($wizardScript, 'user migration'), 'users_active');
        } else {
            $wizardType = filter_input(INPUT_POST, 'type', FILTER_UNSAFE_RAW);
            $wizard->track($wizard->claim($wizardScript, is_string($wizardType) ? $wizardType : ''), 'manifest', true);
        }
    } catch (Throwable $error) {
        error_log('TeamPass could not claim the upgrade checkpoint: ' . get_class($error) . ': ' . $error->getMessage());
        UpgradeWizardCheckpoint::stop(500, 'Could not claim the upgrade checkpoint.');
    }
}

/** Write a private CSRF configuration and publish it atomically within its directory. */
function writeUpgradeCsrfConfiguration(string $path, string $contents): bool
{
    $directory = realpath(dirname($path));
    if ($directory === false || is_link($path)) {
        return false;
    }
    $temporary = @tempnam($directory, '.upgrade-csrf-');
    if ($temporary === false) {
        return false;
    }
    try {
        return dirname($temporary) === $directory
            && @chmod($temporary, 0600)
            && @file_put_contents($temporary, $contents) === strlen($contents)
            && @rename($temporary, $path);
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

// new SECUREFILE - 3.0.0.23
function handleSecurefileConstant(): ?array
{
    if (defined('SECUREFILE') === false || SECUREFILE === 'teampass-seckey.txt' || file_exists(TEAMPASS_SECRETS.'/teampass-seckey.txt') === true) {
        // Determine the target filename.
        // When SECUREFILE is undefined OR still holds the legacy default name, a new random
        // name must be generated. PHP constants cannot be redefined, so $secureFile is used
        // for file operations and the settings.php write in both cases.
        if (defined('SECUREFILE') === false || SECUREFILE === 'teampass-seckey.txt') {
            $secureFile = generateRandomKey();
            if (!defined('SECUREFILE')) {
                define('SECUREFILE', $secureFile);
            }
        } else {
            $secureFile = SECUREFILE;
        }

        // Rename the legacy file to the (new) random name
        if (rename(TEAMPASS_SECRETS.'/teampass-seckey.txt', TEAMPASS_SECRETS.'/'.$secureFile) === false) {
            echo '[{
                "error" : "File `'.TEAMPASS_SECRETS.'/teampass-seckey.txt` could not be renamed. Please do it by yourself and click on button Launch.",
                "index" : ""
            }]';
            exit;
        }

        // Ensure DB is read as UTF8
        if (defined('DB_ENCODING') === false) {
            define('DB_ENCODING', "utf8mb4");
        }

        // Now create new file (absolute path via TEAMPASS_ROOT)
        $file_handled = fopen(TEAMPASS_ROOT . '/app/config/settings.php', 'w');
        
        $settingsTxt = '<?php
// DATABASE connexion parameters
define("DB_HOST", "' . DB_HOST . '");
define("DB_USER", "' . DB_USER . '");
define("DB_PASSWD", "' . DB_PASSWD . '");
define("DB_NAME", "' . DB_NAME . '");
define("DB_PREFIX", "' . DB_PREFIX . '");
define("DB_PORT", "' . DB_PORT . '");
define("DB_ENCODING", "' . DB_ENCODING . '");';

if (isset(DB_SSL['key']) === true && empty(DB_SSL['key']) === false) {
    $settingsTxt .= '
define("DB_SSL", false); // if DB over SSL then comment this line
// if DB over SSL then uncomment the following lines
//define("DB_SSL", array(
//    "key" => "",
//    "cert" => "",
//    "ca_cert" => "",
//    "ca_path" => "",
//    "cipher" => ""
//));';
} else {
    // @phpstan-ignore function.impossibleType (DB_SSL may be false or an array depending on SSL configuration)
    $dbSslArray = is_array(DB_SSL) ? DB_SSL : ['key' => '', 'cert' => '', 'ca_cert' => '', 'ca_path' => '', 'cipher' => ''];
    $settingsTxt .= '
//define("DB_SSL", false); // if DB over SSL then comment this line
// if DB over SSL then uncomment the following lines
define("DB_SSL", array(
    "key" => "'.$dbSslArray['key'].'",
    "cert" => "'.$dbSslArray['cert'].'",
    "ca_cert" => "'.$dbSslArray['ca_cert'].'",
    "ca_path" => "'.$dbSslArray['ca_path'].'",
    "cipher" => "'.$dbSslArray['cipher'].'"
));';
}

$settingsTxt .= '
define("DB_CONNECT_OPTIONS", array(
    MYSQLI_OPT_CONNECT_TIMEOUT => 10
));
define("SECUREFILE", "' . $secureFile. '");';

        if (defined('IKEY') === true) $settingsTxt .= '
define("IKEY", "' . IKEY . '");';
        else $settingsTxt .= '
define("IKEY", "");';
        if (defined('SKEY') === true) $settingsTxt .= '
define("SKEY", "' . SKEY . '");';
        else $settingsTxt .= '
define("SKEY", "");';
        if (defined('HOST') === true) $settingsTxt .= '
define("HOST", "' . HOST . '");';
        else $settingsTxt .= '
define("HOST", "");';


        $settingsTxt .= '

if (isset($_SESSION[\'settings\'][\'timezone\']) === true) {
    date_default_timezone_set($_SESSION[\'settings\'][\'timezone\']);
}
';

        // Written as is: the values come from the UTF-8 settings.php, utf8_encode() would double-encode them
        $fileCreation = fwrite(
            $file_handled,
            $settingsTxt
        );

        fclose($file_handled);
        // Make the next request compile the rewritten file, whatever the OPcache revalidation policy
        if (function_exists('opcache_invalidate') === true) {
            @opcache_invalidate(TEAMPASS_ROOT . '/app/config/settings.php', true);
        }
        sleep(3);
        if ($fileCreation === false) {
            return [
                'error' => true,
                'message' => 'Setting.php file could not be created in /app/config/ folder. Please check the path and the rights.',
            ];
        }

        return [
            'error' => false,
            'message' => '',
            // SECUREFILE already held the legacy name: it cannot be redefined, so it still names
            // the file renamed above for the rest of this request (issue #5423)
            'reload' => SECUREFILE !== $secureFile,
        ];
    }

    // SECUREFILE is already a valid random name and no legacy file exists — nothing to do.
    return [
        'error' => false,
        'message' => '',
        'reload' => false,
    ];
}

/**
 * Undocumented function
 *
 * @param string $message   Message
 * @param string $ascii_key Key
 * @param string $type      Type
 *
 * @return array
 */
function defuseCryption($message, $ascii_key, $type)
{
    include_once TEAMPASS_ROOT . '/app/config/settings.php';

    // init
    $err = '';
    if (empty($ascii_key) === true) {
        // new check - 3.0.0.23
        $ascii_key = file_get_contents(TEAMPASS_SECRETS.'/'.SECUREFILE);
    }
    
    try {
        // convert KEY (throws BadFormatException if key is malformed)
        $key = Key::loadFromAsciiSafeString($ascii_key);
        if ($type === 'encrypt') {
            $text = Crypto::encrypt($message, $key);
        } elseif ($type === 'decrypt') {
            $text = Crypto::decrypt($message, $key);
        }
    } catch (CryptoException\WrongKeyOrModifiedCiphertextException $ex) {
        $err = 'an attack! either the wrong key was loaded, or the ciphertext has changed since it was created either corrupted in the database or intentionally modified by someone trying to carry out an attack.';
    } catch (CryptoException\BadFormatException $ex) {
        $err = $ex;
    } catch (CryptoException\EnvironmentIsBrokenException $ex) {
        $err = $ex;
    }

    return array(
        'string' => isset($text) ? $text : '',
        'error' => $err,
    );
}


/**
 * Decrypt a defuse string if encrypted
 *
 * @param string $value Encrypted string
 *
 * @return string
 */
function defuse_return_decrypted($value)
{
    if (substr($value, 0, 3) === "def") {
        $value = defuseCryption(
            $value,
            "",
            "decrypt"
        )['string'];
    }
    return $value;
}

/**
 * Function permits to get the value from a line
 *
 * @param string $val A string
 *
 * @return string
 */
function getSettingValue($val): string
{
    $val = trim(strstr($val, "="));
    return trim(str_replace('"', '', substr($val, 1, strpos($val, ";") - 1)));
}

/**
 * Undocumented function
 *
 * @param string $dbname     DB
 * @param string $column     Column
 * @param string $columnAttr Attribute
 *
 * @return boolean
 */
function addColumnIfNotExist($dbname, $column, $columnAttr = "VARCHAR(255) NULL")
{
    global $db_link;
    $exists = false;
    $columns = mysqli_query($db_link, "show columns from $dbname");
    while ($col = mysqli_fetch_assoc($columns)) {
        if ((string) $col['Field'] === $column) {
            $exists = true;
            return true;
        }
    }
    if (empty($column) === false) {
        return mysqli_query($db_link, "ALTER TABLE `$dbname` ADD `$column`  $columnAttr");
    }

    return false;
}

/**
 * Checks if a column exists in a table and deletes it if it does.
 *
 * @param string $dbname      The name of the table to check (e.g., 'teampass_users').
 * @param string $columnName  The name of the column to delete.
 *
 * @return bool
 */
function deleteColumnIfExists($dbname, $columnName)
{
    global $db_link;
    $exists = false;

    // 1. Check if the column exists
    // We use SHOW COLUMNS FROM to list all columns in the table
    $columns = mysqli_query($db_link, "SHOW COLUMNS FROM `$dbname`");

    // Loop through the columns returned by the query
    while ($col = mysqli_fetch_assoc($columns)) {
        if ((string) $col['Field'] === $columnName) {
            $exists = true;
            break; // Column found, we can stop the loop
        }
    }

    // 2. Delete the column if it exists
    if ($exists) {
        // Use ALTER TABLE DROP COLUMN to remove the column
        // We use backticks (`) around $dbname and $columnName for safety
        return mysqli_query($db_link, "ALTER TABLE `$dbname` DROP COLUMN `$columnName`");
    }

    // Return false if the column did not exist or the operation was not executed
    return false;
}

function columnExists($db_link, $table, $column) {
    $result = mysqli_query(
        $db_link,
        "SHOW COLUMNS FROM `$table` LIKE '$column'"
    );
    return mysqli_num_rows($result) > 0;
}

/**
 * Modify a column
 *
 * @param string $tableName  DB
 * @param string $existingColumnName  Column
 * @param string $newColumnName New name
 * @param string $newColumnAttributes New attributes
 *
 * @return boolean
 */
function modifyColumn($tableName, $existingColumnName, $newColumnName, $newColumnAttributes = "VARCHAR(255) NULL")
{
    global $db_link;

    // Vérifie si la colonne existe
    $columnExists = false;
    $queryCheckColumn = mysqli_query($db_link, "SHOW COLUMNS FROM `$tableName` LIKE '$existingColumnName'");
    if (mysqli_num_rows($queryCheckColumn) > 0) {
        $columnExists = true;
    }

    // Si la colonne existe, procède à la modification
    if ($columnExists) {
        // Si le nom de la colonne doit rester le même, mais que les attributs changent
        if ($existingColumnName === $newColumnName) {
            $query = "ALTER TABLE `$tableName` MODIFY COLUMN `$existingColumnName` $newColumnAttributes";
        } else {
            // Change le nom de la colonne et/ou ses attributs
            $query = "ALTER TABLE `$tableName` CHANGE `$existingColumnName` `$newColumnName` $newColumnAttributes";
        }

        return mysqli_query($db_link, $query);
    } else {
        // La colonne n'existe pas, retourne false
        return false;
    }
}


/**
 * Remove column from table if exists
 *
 * @param string $table      Table
 * @param string $column     Column
 *
 * @return boolean
 */
function removeColumnIfNotExist($table, $column): bool
{
    global $db_link;
    $exists = false;
    $columns = mysqli_query($db_link, "show columns from $table");
    while ($col = mysqli_fetch_assoc($columns)) {
        if ((string) $col['Field'] === $column) {
            $exists = true;
        }
    }
    if ($exists === true) {
        return mysqli_query($db_link, "ALTER TABLE `$table` DROP `$column`;");
    }
    return false;
}

/**
 * Check if an INDEX exist, run the SQL query if not
 *
 * @param string $table Table
 * @param string $index Index
 * @param string $sql   SQL
 *
 * @return array
 */
function checkIndexExist($table, $index, $sql)
{
    global $db_link;
    $mysqli_result = mysqli_query($db_link, "SHOW INDEX FROM $table WHERE key_name LIKE \"$index\"");
    $res = mysqli_fetch_row($mysqli_result);

    // if index does not exist, then add it
    if (!$res) {
        $res = mysqli_query(
            $db_link,
            "ALTER TABLE `$table` ".$sql
        );
    }

    return $res;
}

/**
 * Check if a table exists in DB
 *
 * @param string $tablename Table
 *
 * @return boolean
 */
function tableExists($tablename)
{
    global $db_link, $database;

    $res = mysqli_query(
        $db_link,
        "SELECT COUNT(*) as count
        FROM information_schema.tables
        WHERE table_schema = '".$database."'
        AND table_name = '$tablename'"
    );

    if ($res === false) {
        return false;
    }

    $row = mysqli_fetch_assoc($res);
    return isset($row['count']) ? (int) $row['count'] > 0 : false;
}

/**
 * Check if a column exists in a table
 * 
 * @param string $table  Table
 * @param string $column Column
 * 
 * @return boolean
 */
function tableHasColumn(string $table, string $column): bool {
    $count = DB::queryFirstField(
        "SELECT COUNT(*) FROM information_schema.columns 
         WHERE table_schema = DATABASE() 
         AND table_name = %s 
         AND column_name = %s",
        $table, $column
    );

    return (int) $count > 0;
}

/**
 * Undocumented function
 *
 * @param string $txt My text
 *
 * @return string
 */
function cleanFields($txt)
{
    $tmp = str_replace(",", ";", trim($txt));
    if (empty($tmp)) {
        return $tmp;
    }
    if ($tmp === ";") {
        return "";
    }
    if (strpos($tmp, ';') === 0) {
        $tmp = substr($tmp, 1);
    }
    if (substr($tmp, -1) !== ";") {
        $tmp = $tmp.";";
    }
    return $tmp;
}

/**
 * Undocumented function
 *
 * @return string
 */
function generateRandomKey()
{
    $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $randomString = '';
    $n = 40;
 
    for ($i = 0; $i < $n; $i++) {
        $index = rand(0, strlen($characters) - 1);
        $randomString .= $characters[$index];
    }
 
    return $randomString;
}

/**
 * Undocumented function
 *
 * @param string $table
 * @param string $type
 * @param string $label
 * @param string $value
 * @return void
 */
function addNewSetting($table, $type, $label, $value): void
{
    global $db_link;

    // check if setting already exists
    $data = mysqli_fetch_row(mysqli_query($db_link, "SELECT COUNT(*) FROM ".$table." WHERE type = '".$type."' AND intitule = '".$label."'"));
    if ((int) $data[0] === 0) {
        // add setting
        mysqli_query(
            $db_link,
            "INSERT INTO ".$table."
            (`type`, `intitule`, `valeur`)
            VALUES ('".$type."', '".$label."', '".$value."')"
        );
    }
}

/**
 * Permits to remove a setting
 *
 * @param string $table
 * @param string $type
 * @param string $label
 * @return void
 */
function removeSetting($table, $type, $label): void
{
    global $db_link;

    // check if setting already exists
    $data = mysqli_fetch_row(mysqli_query($db_link, "SELECT COUNT(*) FROM ".$table." WHERE type = '".$type."' AND intitule = '".$label."'"));
    if ((int) $data[0] === 1) {
        // delete setting
        mysqli_query(
            $db_link,
            "DELETE FROM ".$table."
            WHERE type = '".$type."' AND intitule = '".$label."'"
        );
    }
}

/**
 * Permits to change a column name if exists
 *
 * @param string $table
 * @param string $oldName
 * @param string $newName
 * @param string $type
 * @return void
 */
function changeColumnName($table, $oldName, $newName, $type): void
{
    global $db_link;

    // check if column already exists
    $columns = mysqli_query($db_link, "show columns from `" . $table . "`");
    while ($col = mysqli_fetch_assoc($columns)) {
        if ((string) $col['Field'] === $oldName) {
            // change column name
            mysqli_query(
                $db_link,
                "ALTER TABLE ".$table." CHANGE `".$oldName."` `".$newName."` ".$type
            );
            break;
        }
    }
}

/**
 * Permits to locate the php binary
 * 
 * @return array
 */
function findPhpBinary(): array
{
    $phpPath = '';
    
    // Essayer de trouver le fichier binaire de PHP dans les chemins de recherche standards
    $paths = explode(PATH_SEPARATOR, getenv('PATH'));
    foreach ($paths as $path) {
        $phpBinary = $path . DIRECTORY_SEPARATOR . 'php';
        if (is_executable($phpBinary)) {
        $phpPath = $phpBinary;
        break;
        }
    }

    // Si le fichier binaire de PHP n'a pas été trouvé, on essaie de le chercher via les variables d'environnement
    if (!$phpPath && getenv('PHP_BINARY')) {
        $phpPath = getenv('PHP_BINARY');
    }

    // Si on n'a toujours pas trouvé le fichier binaire de PHP, on lance une exception
    if (!$phpPath) {
        return [
            'path' => '',
            'error' => true,
        ];
    }

    return [
        'path' => $phpPath,
        'error' => false,
    ];
}

/**
 * delete all files and directories
 *
 * @param array $folders
 * @return void
 */
function deleteAll(array $folders)
{

    foreach($folders as $folder) {
        deleteAllFolder($folder);
    }
}

/**
 * Delete recursively a folder
 *
 * @param string $str
 * @return void
 */
function deleteAllFolder(string $str)
{
    // Check for files 
    if (is_file($str)) { 
        // If it is file then remove by 
        // using unlink function 
        @unlink($str); 
    } 
    // If it is a directory. 
    elseif (is_dir($str)) { 
        // Get the list of the files in this 
        // directory 
        $scan = glob(rtrim($str, '/').'/*'); 

        // Loop through the list of files 
        foreach($scan as $index=>$path) { 

            // Call recursive function 
            deleteAllFolder($path); 
        } 

        // Remove the directory itself 
        @rmdir($str); 
    } 
}


/**
 * Permits to encrypt a message using Defuse.
 *
 * @param string $message   Message to encrypt
 * @param string $ascii_key Key to hash
 *
 * @return array String + Error
 */
function encryptFollowingDefuseForInstall($message, $ascii_key): array
{
    $err = "";

    try {
        // convert KEY (throws BadFormatException if key is malformed)
        $key = Key::loadFromAsciiSafeString($ascii_key);
        $text = Crypto::encrypt($message, $key);
    } catch (CryptoException\BadFormatException $ex) {
        $err = $ex;
    } catch (CryptoException\EnvironmentIsBrokenException $ex) {
        $err = $ex;
    }

    return array(
        'string' => isset($text) ? $text : '',
        'error' => $err,
    );
}

/**
 * Uses Sanitizer to perform data sanitization
 *
 * @param array     $data
 * @param array     $filters
 * @return array|string
 */
function dataSanitizerForInstall(array $data, array $filters): array|string
{
    // Load Sanitizer library
    $sanitizer = new Sanitizer($data, $filters);

    // Load AntiXSS
    $antiXss = new AntiXSS();

    // Sanitize post and get variables
    return $antiXss->xss_clean($sanitizer->sanitize());
}

/**
 * Chmods files and folders with different permissions.
 *
 * This is an all-PHP alternative to using: \n
 * <tt>exec("find ".$path." -type f -exec chmod 644 {} \;");</tt> \n
 * <tt>exec("find ".$path." -type d -exec chmod 755 {} \;");</tt>
 *
 * @author Jeppe Toustrup (tenzer at tenzer dot dk)
  *
 * @param string $path      An either relative or absolute path to a file or directory which should be processed.
 * @param int    $filePerm The permissions any found files should get.
 * @param int    $dirPerm  The permissions any found folder should get.
 *
 * @return bool Returns TRUE if the path if found and FALSE if not.
 *
 * @warning The permission levels has to be entered in octal format, which
 * normally means adding a zero ("0") in front of the permission level. \n
 * More info at: http://php.net/chmod.
*/

function recursiveChmodForInstall(
    string $path,
    int $filePerm = 0640,
    int  $dirPerm = 0750
) {
    // Check if the path exists
    if (! file_exists($path)) {
        return false;
    }

    // See whether this is a file
    if (is_file($path)) {
        // Chmod the file with our given filepermissions
        try {
            chmod($path, $filePerm);
        } catch (Exception $e) {
            return false;
        }
    // If this is a directory...
    } elseif (is_dir($path)) {
        // Then get an array of the contents
        $foldersAndFiles = scandir($path);
        // Remove "." and ".." from the list
        $entries = array_slice($foldersAndFiles, 2);
        // Parse every result...
        foreach ($entries as $entry) {
            // Recurse with the same permissions
            recursiveChmodForInstall($path.'/'.$entry, $filePerm, $dirPerm);
        }

        // Chmod the directory itself with directory permissions (not file permissions)
        try {
            chmod($path, $dirPerm);
        } catch (Exception $e) {
            return false;
        }
    }

    // Everything seemed to work out well, return true
    return true;
}

function migrateDBtoUtf8()
{
    // %c quotes the whole name; %b would split a dotted database name (e.g. "my.teampass") on '.'
    DB::query(
        "ALTER DATABASE %c DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        DB_NAME
    );
    
    // Configurer la connexion actuelle
    DB::query("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
}

function migrateToUtf8mb4()
{
    // Récupérer toutes les tables du préfixe
    $tables = DB::query(
        "SELECT TABLE_NAME 
        FROM information_schema.TABLES 
        WHERE TABLE_SCHEMA = %s 
        AND TABLE_NAME LIKE %s
        AND TABLE_TYPE = 'BASE TABLE'",
        DB_NAME,
        DB_PREFIX . '%'
    );
    
    foreach ($tables as $table) {
        $tableName = $table['TABLE_NAME'];
        
        // Convertir la table en utf8mb4
        DB::query(
            "ALTER TABLE `" . $tableName . "` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        );
    }
}

// EXTENSION - BROWSER KEY
/**
 * Generates a cryptographically secure hexadecimal token.
 * * @param int $length The length of the token to generate (must be even).
 * @return string The generated hexadecimal token.
 */
function generateSecureToken(int $length = 64): string
{
    // random_bytes returns bytes, so we take half the length for bin2hex
    return bin2hex(random_bytes($length / 2));
}
// --<

/**
 * Store the site URL confirmed in the upgrade wizard.
 *
 * The wizard asks for the full URL to TeamPass but never saved it. When an
 * instance is served from another path after the upgrade - typically 3.1.x
 * reached at /teampass then 3.2.x served from the web root because public/
 * became the document root - the former URL stays in `misc.cpassman_url` and
 * every absolute URL built from it (AJAX endpoints, datatables) answers 404.
 *
 * Settings derived from the site URL follow it only when they still carry the
 * previous URL as prefix, so a custom favicon or files URL is preserved.
 *
 * @param mysqli $db_link Database link
 * @param string $pre     Tables prefix
 * @param string $newUrl  Full URL to TeamPass as confirmed in the wizard
 *
 * @return array{updated: bool, previous: string, current: string}
 */
function refreshStoredSiteUrl($db_link, string $pre, string $newUrl): array
{
    $result = array('updated' => false, 'previous' => '', 'current' => '');

    // Only accept a well formed http(s) URL, never overwrite with garbage
    $newUrl = rtrim(trim($newUrl), '/');
    if ($newUrl === '' || filter_var($newUrl, FILTER_VALIDATE_URL) === false) {
        return $result;
    }
    $scheme = strtolower((string) parse_url($newUrl, PHP_URL_SCHEME));
    if (in_array($scheme, array('http', 'https'), true) === false) {
        return $result;
    }

    $row = mysqli_fetch_assoc(
        mysqli_query(
            $db_link,
            "SELECT valeur FROM `" . $pre . "misc` WHERE type='admin' AND intitule='cpassman_url'"
        )
    );
    $currentUrl = empty($row) === true ? '' : rtrim(trim((string) $row['valeur']), '/');

    $result['previous'] = $currentUrl;
    $result['current'] = $newUrl;

    if ($currentUrl === $newUrl) {
        return $result;
    }

    $escapedNewUrl = mysqli_real_escape_string($db_link, $newUrl);
    if (empty($row) === true) {
        mysqli_query(
            $db_link,
            "INSERT INTO `" . $pre . "misc` (`type`, `intitule`, `valeur`)
            VALUES ('admin', 'cpassman_url', '" . $escapedNewUrl . "')"
        );
    } else {
        mysqli_query(
            $db_link,
            "UPDATE `" . $pre . "misc` SET `valeur` = '" . $escapedNewUrl . "'
            WHERE type='admin' AND intitule='cpassman_url'"
        );
    }

    // Move the settings that were built on top of the previous site URL
    if ($currentUrl !== '') {
        foreach (array('favicon', 'url_to_files_folder') as $setting) {
            $dependent = mysqli_fetch_assoc(
                mysqli_query(
                    $db_link,
                    "SELECT valeur FROM `" . $pre . "misc` WHERE type='admin' AND intitule='" . $setting . "'"
                )
            );
            if (empty($dependent) === true) {
                continue;
            }

            // Require a path boundary so https://host does not match https://hostname.tld
            $value = trim((string) $dependent['valeur']);
            if ($value !== $currentUrl && strpos($value, $currentUrl . '/') !== 0) {
                continue;
            }

            $updatedValue = $newUrl . substr($value, strlen($currentUrl));
            mysqli_query(
                $db_link,
                "UPDATE `" . $pre . "misc`
                SET `valeur` = '" . mysqli_real_escape_string($db_link, $updatedValue) . "'
                WHERE type='admin' AND intitule='" . $setting . "'"
            );
        }
    }

    $result['updated'] = true;

    return $result;
}

/**
 * Counts the background tasks that are not finished.
 *
 * A task without any sign of life for longer than the time allowed to a task is counted neither as
 * running nor as waiting: its process is gone.
 *
 * @param mysqli $db_link Database connection
 * @param string $pre     Table prefix
 * @return array{running: int, waiting: int}
 */
function upgradeUnfinishedTasks(mysqli $db_link, string $pre): array
{
    // Named "processes" before 3.1
    foreach (['background_tasks', 'processes'] as $name) {
        $exists = mysqli_query(
            $db_link,
            "SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . mysqli_real_escape_string($db_link, $pre . $name) . "'"
        );
        if ($exists === false || mysqli_num_rows($exists) === 0) {
            continue;
        }
        $setting = mysqli_query(
            $db_link,
            "SELECT valeur FROM `" . $pre . "misc` WHERE type = 'admin' AND intitule = 'task_maximum_run_time'"
        );
        $limit = $setting === false ? 0 : (int) (mysqli_fetch_row($setting)[0] ?? 0);
        $count = mysqli_query(
            $db_link,
            "SELECT COALESCE(SUM(is_in_progress = 1 AND updated_at >= " . (time() - ($limit > 0 ? $limit : 600)) . "), 0),
                COALESCE(SUM(is_in_progress = 0), 0)
            FROM `" . $pre . $name . "`
            WHERE finished_at IS NULL OR finished_at IN ('', '0')"
        );
        $row = $count === false ? null : mysqli_fetch_row($count);

        return ['running' => (int) ($row[0] ?? 0), 'waiting' => (int) ($row[1] ?? 0)];
    }

    return ['running' => 0, 'waiting' => 0];
}
