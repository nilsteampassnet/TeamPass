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
 * @file      run.step3.php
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

// Get some data
include TEAMPASS_ROOT . '/app/config/include.php';
// Load functions
include_once(__DIR__ . '/../tp.functions.php');
require_once __DIR__.'/install.functions.php';
require_once TEAMPASS_ROOT . '/app/sources/config_access_logic.php';

$superGlobal = new SuperGlobal();

// GHSA-8xp7-fh3p-5pcr: reject any request that is not a genuine, token-bearing installer step.
installAssertStepAuthorized();

// Initialize variables
$keys = [
    'teampassAbsolutePath',
    'teampassUrl',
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
        'message' => '<i class="fa-regular fa-circle-xmark text-alert"></i> '.$databaseStatus['message'],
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
function checks($inputData)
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

    try {
        // Force connecting to this database
        DB::disconnect();
        DB::useDB($inputData['dbName']);

        // Never install over an instance in use: its data would be left behind a
        // new encryption key. Checked before anything is written (issue #5380).
        $existing = readExistingTeampassInstance($inputData['tablePrefix']);
        if (teampassInstallerMustRefuseDatabase($existing) === true) {
            return [
                'success' => false,
                'message' => teampassInstallerRefusalMessage(
                    $existing['version'] ?? '',
                    $inputData['tablePrefix']
                ),
            ];
        }

        // Same rule as the upgrade, which would refuse this server later
        $dbServer = setupDatabaseVersion(
            (string) DB::queryFirstField('SELECT VERSION()'),
            MIN_MYSQL_VERSION,
            MIN_MARIADB_VERSION
        );
        if ($dbServer['ok'] === false) {
            return [
                'success' => false,
                'message' => 'The database server is too old: ' . $dbServer['found'] . '.',
            ];
        }

        // Create install table
        DB::query(
            'CREATE TABLE IF NOT EXISTS `_install` (
            `key` varchar(100) NOT NULL,
            `value` varchar(500) NOT NULL,
            PRIMARY KEY (`key`)
            )
        ');

        DB::insertUpdate('_install', [
            'key' => 'teampassAbsolutePath',
            'value' => $inputData['teampassAbsolutePath'],
        ]);

        DB::insertUpdate('_install', [
            'key' => 'teampassUrl',
            'value' => $inputData['teampassUrl'],
        ]);

        // The secure path is always TEAMPASS_ROOT/secrets (fixed in app/config/include.php)
        DB::insertUpdate('_install', [
            'key' => 'teampassSecurePath',
            'value' => rtrim(TEAMPASS_SECRETS, '/') . '/',
        ]);

        DB::insertUpdate('_install', [
            'key' => 'tablePrefix',
            'value' => $inputData['tablePrefix'],
        ]);


        return [
            'success' => true,
            'message' => 'Database connection successful',
        ];

    } catch (Exception $e) {
        return [
            'success' => false,
            'message' => 'Database connection failed with error: ' . $e->getMessage(),
        ];
    }
}

/**
 * Read what the database already holds under the table prefix of the installation.
 *
 * Every probe tolerates a missing table: an interrupted installation may have
 * created only part of the schema.
 *
 * @param string $tablePrefix Table prefix entered by the administrator.
 *
 * @return array{version: string, signed_in_users: int, items: int}|null null when the
 *         database holds no TeamPass schema under this prefix.
 */
function readExistingTeampassInstance(string $tablePrefix): ?array
{
    $miscTable = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
        $tablePrefix . 'misc'
    );
    if ($miscTable === 0) {
        return null;
    }

    $version = '';
    try {
        // cpassman_version is the key used up to 3.1.5.x
        $version = (string) DB::queryFirstField(
            "SELECT valeur FROM %b WHERE type = 'admin' AND intitule IN ('teampass_version', 'cpassman_version')
            ORDER BY intitule = 'teampass_version' DESC LIMIT 1",
            $tablePrefix . 'misc'
        );
    } catch (Throwable $e) {
        // Unknown version: the refusal message says "a TeamPass instance"
    }

    $signedInUsers = 0;
    try {
        $signedInUsers = (int) DB::queryFirstField(
            "SELECT COUNT(*) FROM %b WHERE last_connexion IS NOT NULL AND last_connexion <> ''",
            $tablePrefix . 'users'
        );
    } catch (Throwable $e) {
        // No users table yet: nobody can have signed in
    }

    $items = 0;
    try {
        $items = (int) DB::queryFirstField('SELECT COUNT(*) FROM %b', $tablePrefix . 'items');
    } catch (Throwable $e) {
        // No items table yet: nothing can have been stored
    }

    return [
        'version' => $version,
        'signed_in_users' => $signedInUsers,
        'items' => $items,
    ];
}
