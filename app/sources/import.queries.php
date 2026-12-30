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
 * @file      import.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */


use Goodby\CSV\Import\Standard\Lexer;
use Goodby\CSV\Import\Standard\Interpreter;
use Goodby\CSV\Import\Standard\LexerConfig;
use voku\helper\AntiXSS;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\ImportFormat\ImportFormat;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/import_staging_logic.php';
require_once __DIR__ . '/field_category_inheritance.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');
$antiXss = new AntiXSS();

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
// Instantiate the class with posted data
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
if (
    $checkUserAccess->userAccessPage('import') === false ||
    $checkUserAccess->checkSession() === false
) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// The import page enforces the feature toggle, but the handler is reachable on its
// own: re-check it here so disabling import really closes every entry point.
if ((int) $session->get('user-admin') !== 1 && (int) ($SETTINGS['allow_import'] ?? 0) !== 1) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
error_reporting(E_ERROR);
set_time_limit(0);

// --------------------------------- //

// Set some constants for program readability
define('KP_PATH', 0);
define('KP_GROUP', 1);
define('KP_TITLE', 2);
define('KP_PASSWORD', 3);
define('KP_USERNAME', 4);
define('KP_URL', 5);
define('KP_UUID', 6);
define('KP_NOTES', 7);


// Prepare POST variables
$data = [
    'type' => $request->request->filter('type', '', FILTER_SANITIZE_SPECIAL_CHARS),
    'data' => $request->request->filter('data', '', FILTER_SANITIZE_SPECIAL_CHARS),
    'key' => $request->request->filter('key', '', FILTER_SANITIZE_SPECIAL_CHARS),
    'file' => $request->request->filter('file', '', FILTER_SANITIZE_SPECIAL_CHARS),
];

$filters = [
    'type' => 'trim|escape',
    'data' => 'trim|escape',
    'key' => 'trim|escape',
    'file' => 'cast:integer',
];

$inputData = dataSanitizer(
    $data,
    $filters
);


// Build query
switch ($inputData['type']) {
    //Check if import CSV file format is what expected
    case 'import_file_format_csv':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        //load full tree
        $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title'); 
        $tree->rebuild();
        $tree = $tree->getDescendants();

        // Init post variable
        $post_operation_id = (int) $inputData['file'];

        // Claim the uploaded file. The operation id is a guessable auto-increment
        // value, so only its uploader may consume it.
        $uploadedFileName = tempFileClaimForUser($post_operation_id, (int) $session->get('user-id'));
        if ($uploadedFileName === null) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('cannot_open_file')),
                'encode'
            );
            break;
        }

        // Initialisation
        $file = $SETTINGS['path_to_files_folder'] . '/' . $uploadedFileName;
        $importation_possible = true;
        $valuesToImport = [];
        $items_number = 0;
        $batchInsert = [];
        $uniqueFolders = [];
        $comment = '';

        // Vérifier si le fichier est accessible
        if (!file_exists($file) || !is_readable($file)) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('cannot_open_file')),
                'encode'
            );
            unlink($file);
            break;
        }

        // Ouvrir le fichier pour récupérer l'en-tête
        $header = ImportFormat::readTeampassCsvHeader($file);

        // Vérifier si l'en-tête est valide
        if ($header === false) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_no_read_possible')),
                'encode'
            );
            unlink($file);
            break;
        }

        // Column names are matched case-insensitively (BOM stripped). Without a
        // label column every row would be skipped and the import would report
        // 0 items with no error.
        $header = ImportFormat::normaliseTeampassCsvHeader($header);
        if (ImportFormat::teampassCsvHeaderIsValid($header) === false) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_invalid_structure')),
                'encode'
            );
            unlink($file);
            break;
        }

        // Initialize the array to store values to import
        $valuesToImport = [];

        // Configuration du parser CSV
        $config = new LexerConfig();
        $config->setEscape(''); // RFC 4180: no backslash escaping; embedded quotes via "" 
        $lexer = new Lexer($config);
        $config->setIgnoreHeaderLine(true);

        /**
         * Get the list of available encodings.
         *
         * @return array List of available encodings.
         */
        function getAvailableEncodings(): array
        {
            // List of encodings we want to support (in order of priority)
            $desiredEncodings = [
                'UTF-8',
                'UTF-16',
                'UTF-16LE',
                'UTF-16BE',
                'ISO-8859-1',
                'ISO-8859-15',
                'Windows-1252',
                'Windows-1251',  // Cyrillique
                'CP1251',        // Cyrillique alternatif
                'KOI8-R',        // Cyrillique russe
                'Shift_JIS',     // Japonais
                'EUC-JP',        // Japonais
                'ISO-2022-JP',   // Japonais
                'TIS-620',       // Thaï
                'Windows-874',   // Thaï Windows
                'Big5',          // Chinois traditionnel
                'GB2312',        // Chinois simplifié
                'GBK',           // Chinois simplifié étendu
                'EUC-KR',        // Coréen
                'ISO-8859-2',    // Europe centrale
                'ISO-8859-5',    // Cyrillique ISO
                'ISO-8859-7',    // Grec
                'Windows-1250',  // Europe centrale
                'Windows-1253',  // Grec
                'Windows-1254',  // Turc
                'Windows-1255',  // Hébreu
                'Windows-1256',  // Arabe
            ];

            // Get the list of encodings supported by the system
            $systemEncodings = mb_list_encodings();

            // Filter to keep only those that are available
            $availableEncodings = [];
            foreach ($desiredEncodings as $encoding) {
                if (in_array($encoding, $systemEncodings)) {
                    $availableEncodings[] = $encoding;
                }
            }

            // Ensure UTF-8 is always present
            if (!in_array('UTF-8', $availableEncodings)) {
                array_unshift($availableEncodings, 'UTF-8');
            }

            return $availableEncodings;
        }

        /**
         * Detects the encoding of a file using available encodings.
         * @param string $filepath The path to the file to be checked.
         * @return string The detected encoding or 'UTF-8' if detection fails.
         */
        function detectFileEncoding($filepath): string
        {
            $content = file_get_contents($filepath);
            $availableEncodings = getAvailableEncodings();

            $detected = mb_detect_encoding($content, $availableEncodings, true);
            return $detected ?: 'UTF-8';
        }

        // Detect file encoding and set it in the config
        $detectedEncoding = detectFileEncoding($file);
        $config->setFromCharset($detectedEncoding);
        $config->setToCharset('UTF-8');

        // Get the data and ensure columns are correctly mapped
        $interpreter = new Interpreter();
        // Each row is padded or cut to the header length, so rows of different sizes are fine
        $interpreter->unstrict();
        $interpreter->addObserver(function (array $row) use (&$valuesToImport, $header) {
            // Accepts the documented column names and those of the TeamPass CSV export
            $item = ImportFormat::mapTeampassCsvRow($header, $row);

            $valuesToImport[] = array(
                'Label' => $item['label'],
                'Login' => $item['login'],
                'Password' => $item['pwd'], // verbatim, never trimmed
                'url' => $item['url'],
                'Comments' => $item['description'],
                'Folder' => $item['folder'],
                'Email' => $item['email'],
            );
        });

        // Launch parsing with `Lexer`
        $lexer->parse($file, $interpreter);

        // Check if some date were imported
        if (empty($valuesToImport)) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_no_read_possible')),
                'encode'
            );
            unlink($file);
            break;
        }

        // Process lines
        $continue_on_next_line = false;
        $comment = "";
        foreach ($valuesToImport as $row) {
            // Preserve the raw password BEFORE any XSS/HTML sanitization.
            // Passwords are stored encrypted and never output as HTML, so escaping
            // them corrupts the value (" -> &quot;, & -> &amp;, etc.). This mirrors the
            // standard item-creation flow, which keeps the password verbatim.
            $rawPassword = (string) $row['Password'];

            // Sanitize row data to prevent XSS
            $row = secureStringWithAntiXss($row, $antiXss);

            // Check that each line has the 7 mapped columns
            if (count($row) !== 7) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('import_error_invalid_structure')),
                    'encode'
                );
                unlink($file);
                break;
            }

            // CLean data
            $label    = cleanInput($row['Label']);
            $login    = cleanInput($row['Login']);
            // Keep verbatim (never HTML-escape passwords), encrypted while staged
            $pwd      = importStagedPasswordEncrypt($rawPassword);
            $url      = cleanInput($row['url']);
            $folder   = cleanInput($row['Folder']);
            $comments = cleanInput($row['Comments']);
            $email    = mb_substr(cleanInput($row['Email']), 0, 100);

            // One CSV record = one item.
            // The CSV lexer already reassembles multi-line quoted fields (RFC 4180),
            // so do NOT merge rows based on '<br>': descriptions legitimately contain
            // '<br>' and the old merge logic silently dropped every such item.
            if (empty($label)) {
                continue;
            }

            $items_number++;

            // Insert in batch
            $batchInsert[] = array(
                'label'        => $label,
                'description'  => $comments,
                'pwd'          => $pwd,
                'url'          => $url,
                'folder'       => ((int) $session->get('user-admin') === 1 || (int) $session->get('user-manager') === 1 || (int) $session->get('user-can_manage_all_users') === 1) ? $folder : '',
                'login'        => $login,
                'email'        => $email,
                'operation_id' => $post_operation_id,
            );

            // Store unique folders
            // Each folder is the unique element of the path located inside $folder and delimited by '/' or '\'
            $folders = preg_split('/[\/\\\\]/', $folder) ?: [];
            foreach ($folders as $folderPart) {
                if (!empty($folderPart)) {
                    $uniqueFolders[$folderPart] = $folderPart;
                }
            }
        }

        // Insert in database (with batch optimisation)
        if (!empty($batchInsert)) {
            $tableName = prefixTable('items_importations');
            $values = [];

            foreach ($batchInsert as $data) {
                $values[] = "('" . implode("','", array_map('addslashes', $data)) . "')";
            }

            $sql = "INSERT INTO `$tableName` (`label`, `description`, `pwd`, `url`, `folder`, `login`, `email`, `operation_id`) VALUES " . implode(',', $values);

            DB::query($sql);
        }

        // Create import tracking record (user follow-up)
        importTrackingCreate(
            (int) $post_operation_id,
            (int) $session->get('user-id'),
            'csv',
            (int) $items_number,
            count($uniqueFolders)
        );

        // Display results
        echo prepareExchangedData(
            array('error' => false,
                'operation_id' => $post_operation_id,
                'items_number' => $items_number,
                'folders_number' => count($uniqueFolders),
                'userCanManageFolders' => ((int) $session->get('user-admin') === 1 || (int) $session->get('user-manager') === 1 || (int) $session->get('user-can_manage_all_users') === 1) ? 1 : 0
            ),
            'encode'
        );

        // Delete file after processing
        unlink($file);
        break;

    // Check & parse an export from a third-party password manager
    // (Bitwarden JSON, LastPass CSV, 1Password CSV, KeePassXC CSV).
    // The parsed rows are normalised into the items_importations model so the
    // existing folder/item creation pipeline can be reused unchanged.
    case 'import_file_format_universal':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('key_is_not_correct')),
                'encode'
            );
            break;
        }

        // Decrypt and retrieve data in JSON format
        $receivedParameters = prepareExchangedData($inputData['data'], 'decode');
        $post_operation_id = (int) filter_var($receivedParameters['file'] ?? 0, FILTER_SANITIZE_NUMBER_INT);
        $post_format = isset($receivedParameters['format'])
            ? strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $receivedParameters['format']))
            : '';

        // Validate the requested format
        if (in_array($post_format, ImportFormat::supportedFormats(), true) === false) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_unknown_format')),
                'encode'
            );
            break;
        }

        // Claim the uploaded file. The operation id is a guessable auto-increment
        // value, so only its uploader may consume it.
        $uploadedFileName = tempFileClaimForUser($post_operation_id, (int) $session->get('user-id'));
        if ($uploadedFileName === null) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('cannot_open_file')),
                'encode'
            );
            break;
        }

        $file = $SETTINGS['path_to_files_folder'] . '/' . $uploadedFileName;
        if (!file_exists($file) || !is_readable($file)) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('cannot_open_file')),
                'encode'
            );
            break;
        }

        // Read and remove the uploaded file
        $content = file_get_contents($file);
        unlink($file);
        if ($content === false || trim($content) === '') {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_no_read_possible')),
                'encode'
            );
            break;
        }

        // Parse using the matching format adapter
        $parsed = ImportFormat::parse($post_format, $content);
        if ($parsed['error'] === true) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get($parsed['message'])),
                'encode'
            );
            break;
        }
        if (empty($parsed['items'])) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_no_read_possible')),
                'encode'
            );
            break;
        }

        // Only managers/admins may create the folder structure; others import flat.
        $userCanManageFolders = ((int) $session->get('user-admin') === 1
            || (int) $session->get('user-manager') === 1
            || (int) $session->get('user-can_manage_all_users') === 1) ? 1 : 0;

        // Sanitize and prepare batch insert into items_importations
        $batchInsert = [];
        $uniqueFolders = [];
        $items_number = 0;
        foreach ($parsed['items'] as $row) {
            // Keep the password verbatim, as the CSV import does: it is stored
            // encrypted and never output as HTML, so sanitizing it corrupts it.
            $rawPassword = (string) ($row['pwd'] ?? '');

            // Sanitize row data to prevent XSS
            $row = secureStringWithAntiXss($row, $antiXss);

            $label = cleanInput($row['label'] ?? '');
            if ($label === '') {
                continue;
            }
            $login    = cleanInput($row['login'] ?? '');
            $pwd      = importStagedPasswordEncrypt($rawPassword);
            $url      = cleanInput($row['url'] ?? '');
            $comments = cleanInput($row['description'] ?? '');
            $email    = mb_substr(cleanInput($row['email'] ?? ''), 0, 100);
            $folder   = $userCanManageFolders === 1 ? cleanInput($row['folder'] ?? '') : '';

            $items_number++;
            $batchInsert[] = array(
                'label'        => $label,
                'description'  => $comments,
                'pwd'          => $pwd,
                'url'          => $url,
                'folder'       => $folder,
                'login'        => $login,
                'email'        => $email,
                'operation_id' => $post_operation_id,
            );

            // Collect unique folder names (path split on / or \)
            if ($folder !== '') {
                $folders = preg_split('/[\/\\\\]/', $folder) ?: [];
                foreach ($folders as $part) {
                    if ($part !== '') {
                        $uniqueFolders[$part] = $part;
                    }
                }
            }
        }

        if (empty($batchInsert)) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('import_error_no_read_possible')),
                'encode'
            );
            break;
        }

        // Insert rows (parameterised, avoids manual escaping pitfalls)
        foreach ($batchInsert as $rowToInsert) {
            DB::insert(prefixTable('items_importations'), $rowToInsert);
        }

        // Create import tracking record (user follow-up)
        importTrackingCreate(
            (int) $post_operation_id,
            (int) $session->get('user-id'),
            $post_format,
            (int) $items_number,
            count($uniqueFolders)
        );

        echo prepareExchangedData(
            array(
                'error' => false,
                'operation_id' => $post_operation_id,
                'items_number' => $items_number,
                'folders_number' => count($uniqueFolders),
                'userCanManageFolders' => $userCanManageFolders,
            ),
            'encode'
        );
        break;

    // Return the current status of an import operation, or the user's recent
    // import history (used by the "import follow-up" panel).
    case 'import_tracking_status':
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array('error' => true, 'message' => $lang->get('key_is_not_correct')),
                'encode'
            );
            break;
        }

        $receivedParameters = prepareExchangedData($inputData['data'], 'decode');
        $trackingUserId = (int) $session->get('user-id');
        $trackingOpId = isset($receivedParameters['operationId']) ? (int) $receivedParameters['operationId'] : 0;

        if ($trackingOpId > 0) {
            $trackingRow = DB::queryFirstRow(
                'SELECT operation_id, format, status, total_items, imported_items, failed_items, folders_count, message, started_at, finished_at
                FROM ' . prefixTable('import_tracking') . '
                WHERE operation_id = %i AND user_id = %i',
                $trackingOpId,
                $trackingUserId
            );
            echo prepareExchangedData(
                array('error' => false, 'tracking' => $trackingRow ?: null),
                'encode'
            );
            break;
        }

        // History: the user's recent imports
        $trackingHistory = DB::query(
            'SELECT operation_id, format, status, total_items, imported_items, failed_items, folders_count, started_at, finished_at
            FROM ' . prefixTable('import_tracking') . '
            WHERE user_id = %i
            ORDER BY id DESC
            LIMIT 10',
            $trackingUserId
        );
        echo prepareExchangedData(
            array('error' => false, 'history' => $trackingHistory),
            'encode'
        );
        break;

    // Create new folders
    case 'import_csv_folders':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Check if user is manager at least.
        if ((int) $session->get('user-admin') === 0 && (int) $session->get('user-manager') === 0 && (int) $session->get('user-can_manage_all_users') === 0) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('import_error_no_rights'),
                ),
                'encode'
            );
            break;
        }

        // Decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $inputData['data'],
            'decode'
        );

        $csvOperationId = (int) ($dataReceived['csvOperationId'] ?? 0);
        $targetFolderId = (int) ($dataReceived['folderId'] ?? 0);

        // The staged rows belong to whoever uploaded and parsed the source file.
        if (importOperationIsOwnedBy($csvOperationId, (int) $session->get('user-id')) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('import_error_no_rights'),
                ),
                'encode'
            );
            break;
        }

        // The destination folder is chosen by the client, so it must be one the user
        // may actually write into.
        if (importUserCanWriteInFolder($targetFolderId) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to_access_this_folder'),
                ),
                'encode'
            );
            break;
        }

        // Is this a personal folder?
        $personalFolder = in_array($targetFolderId, array_map('intval', (array) $session->get('user-personal_folders')), true) ? 1 : 0;

        // Track follow-up: folder creation phase
        importTrackingSet($csvOperationId, array('status' => 'creating_folders'));

        // Get all folders from objects in DB
        $itemsPath = DB::query(
            'SELECT folder, increment_id
            FROM '.prefixTable('items_importations').'
            WHERE operation_id = %i
            LIMIT %i, %i',
            $csvOperationId,
            $dataReceived['offset'],
            $dataReceived['limit']
        );


        // Save matches "path -> ID" to prevent against multiple insertions.
        // The map is echoed back by the client between batches, so every id it carries
        // must be re-checked: an injected id would otherwise become a parent folder.
        $folderIdMap = [];
        foreach ((array) ($dataReceived['folderIdMap'] ?? []) as $mappedPath => $mappedFolderId) {
            if (importUserCanWriteInFolder((int) $mappedFolderId) === true) {
                $folderIdMap[$mappedPath] = (int) $mappedFolderId;
            }
        }

        require_once 'folders.class.php';
        $folderManager = new FolderManager($lang);

        // Prepare some variables
        $folderCreationError = [];

        // Ensure folders created by import inherit permissions from parent (prevents invisible folders in UI)
        $ensureFolderPermissions = function (int $folderId, int $parentId, string $defaultAccessRight) use ($session): void {
            if ($folderId === 0 || $parentId === 0) {
                return;
            }

            $countPerms = DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('roles_values') . ' WHERE folder_id = %i',
                $folderId
            );

            if ((int) $countPerms > 0) {
                return;
            }

            $parentRights = DB::query(
                'SELECT role_id, type FROM ' . prefixTable('roles_values') . ' WHERE folder_id = %i',
                $parentId
            );

            if (empty($parentRights) === false) {
                foreach ($parentRights as $record) {
                    DB::insert(
                        prefixTable('roles_values'),
                        [
                            'role_id' => (int) $record['role_id'],
                            'folder_id' => (int) $folderId,
                            'type' => (string) $record['type'],
                        ]
                    );
                }
                invalidateCacheForFolderUsers($folderId);
                return;
            }

            // Fallback: apply current user roles (keeps legacy behavior if parent has no explicit rights)
            foreach ((array) $session->get('system-array_roles') as $role) {
                DB::insert(
                    prefixTable('roles_values'),
                    [
                        'role_id' => (int) $role['id'],
                        'folder_id' => (int) $folderId,
                        'type' => $defaultAccessRight !== '' ? $defaultAccessRight : 'W',
                    ]
                );
            }
            invalidateCacheForFolderUsers($folderId);
        };

        // Get all folders from objects in DB
        foreach ($itemsPath as $item) {
            $path = $item['folder'];
            $importId = $item['increment_id']; // Entry ID in items_importations

            $parts = preg_split('/[\/\\\\]+/', (string) $path, -1, PREG_SPLIT_NO_EMPTY) ?: []; // Décomposer le chemin en sous-dossiers (supporte / et \\)
            $currentPath = "";
            $parentId = $targetFolderId; // Strating with provided folder

            foreach ($parts as $part) {
                $currentPath = trim($currentPath . "/" . $part, "/");
                $currentFolder = $part;

                // Check if this folder has already been created
                if (isset($folderIdMap[$currentPath]) || empty($currentFolder)) {
                    $parentId = $folderIdMap[$currentPath];
                    continue; // Jump to next iteration
                }

                // Vérifier si le dossier existe déjà en base
                $existingId = DB::queryFirstField(
                    'SELECT id FROM '.prefixTable('nested_tree').' WHERE title = %s AND parent_id = %i',
                    $currentFolder, // Searching only by name
                    $parentId // Ensure we search the correct parent
                );

                // Reusing an existing folder must not grant more than creating one:
                // a subfolder of an allowed parent can carry restrictive permissions.
                if ($existingId && importUserCanWriteInFolder((int) $existingId) === false) {
                    $folderCreationError[] = [
                        'path'       => $currentPath,
                        'folderName' => $currentFolder,
                        'parentId'   => (int) $parentId,
                        'message'    => $lang->get('error_folder_not_allowed_for_this_user'),
                        'importId'   => $importId,
                    ];
                    break;
                }

                if ($existingId) {
                    if ((int) $personalFolder === 0) {
                        $ensureFolderPermissions((int) $existingId, (int) $parentId, (string) ($dataReceived['folderAccessRight'] ?? ''));
                    }
                    $folderIdMap[$currentPath] = $existingId;
                    $parentId = $existingId;
                } else {
                    // Insert folder and get its ID
                    $params = [
                        'title' => (string) $currentFolder,
                        'parent_id' => isset($parentId) ? (int) $parentId : 0,
                        'personal_folder' => (int) $personalFolder,
                        'complexity' => $dataReceived['folderPasswordComplexity'] ?? 0,
                        'duration' => 0,
                        'access_rights' => $dataReceived['folderAccessRight'] ?? '',
                        'user_is_admin' => (int) $session->get('user-admin'),
                        'user_accessible_folders' => (array) $session->get('user-accessible_folders'),
                        'user_is_manager' => (int) $session->get('user-manager'),
                        'user_can_create_root_folder' => (int) $session->get('user-can_create_root_folder'),
                        'user_can_manage_all_users' => (int) $session->get('user-can_manage_all_users'),
                        'user_id' => (int) $session->get('user-id'),
                        'user_roles' => (string) $session->get('user-roles')
                    ];
                    $options = [
                        'rebuildFolderTree' => false,
                        'setFolderCategories' => false,
                        'manageFolderPermissions' => true,
                        'copyCustomFieldsCategories' => false,
                    ];

                    // Capture unexpected failures (DB constraint, encoding, ...) instead of bubbling a 500
                    try {
                        $creationStatus = $folderManager->createNewFolder($params, $options);
                    } catch (Throwable $e) {
                        $creationStatus = ['error' => true, 'newId' => '', 'message' => $e->getMessage()];
                    }

                    if ((int) ($creationStatus['error'] ?? true) === 0) {
                        // Success — unchanged
                        $newFolderId = $creationStatus['newId'];
                        // Registered for every profile, admins included: the id travels back
                        // through folderIdMap and must pass the write check on the next batch.
                        if ((int) $newFolderId !== 0) {
                            SessionManager::addRemoveFromSessionArray('user-accessible_folders', [(int) $newFolderId], 'add');
                        }
                        $folderIdMap[$currentPath] = $newFolderId;
                        if ((int) $personalFolder === 0) {
                            $ensureFolderPermissions((int) $newFolderId, (int) $parentId, (string) ($dataReceived['folderAccessRight'] ?? ''));
                        }
                        $parentId = $newFolderId;
                    } else {
                        // Not created. Reuse an existing folder under the SAME parent if any...
                        $existing = DB::queryFirstRow(
                            'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE title = %s AND parent_id = %i',
                            $currentFolder,
                            $parentId
                        );

                        if (!empty($existing['id']) && importUserCanWriteInFolder((int) $existing['id']) === true) {
                            $newFolderId = (int) $existing['id'];
                            if ((int) $personalFolder === 0) {
                                $ensureFolderPermissions((int) $newFolderId, (int) $parentId, (string) ($dataReceived['folderAccessRight'] ?? ''));
                            }
                            $folderIdMap[$currentPath] = $newFolderId;
                            $parentId = $newFolderId;
                        } else {
                            // ...otherwise it is a genuine error → build a NEVER-empty reason
                            $reason = trim((string) ($creationStatus['message'] ?? ''));
                            if ($reason === '') {
                                // createNewFolder() returned error without message (e.g. canCreateFolder() false)
                                $reason = $lang->get('error_folder_not_allowed_for_this_user');
                            }

                            $folderCreationError[] = [
                                'path'       => $currentPath,
                                'folderName' => $currentFolder,
                                'parentId'   => (int) $parentId,
                                'message'    => $reason,
                                'importId'   => $importId,
                            ];

                            // Stop descending into a path whose parent could not be created
                            break;
                        }
                    }
                }
            }

            // Update the importation entry with the new folder ID
            DB::update(prefixTable('items_importations'), [
                'folder_id' => $parentId,
            ], "increment_id=%i", $importId);
        }

        if (count($folderCreationError) > 0) {
            rebuildAfterImportFailure($targetFolderId, (int) $session->get('user-id'));
            $errorMessage = [];
            $existingPaths = [];
            foreach ($folderCreationError as $error) {
                $path = $error['path'];
                
                // Check if the path already exists in the error message
                // to avoid duplicates in the response
                if (!isset($existingPaths[$path])) {
                    $existingPaths[$path] = true;
                    
                    $errorMessage[] = [
                        'errorPath'    => $path,
                        'errorFolder'  => $error['folderName'],
                        'errorParent'  => $error['parentId'],
                        'errorMessage' => $error['message'],
                    ];
                }
            }
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => json_encode($errorMessage),
                    'processedCount' => count($itemsPath),
                    'folderIdMap' => $folderIdMap,
                ),
                'encode'
            );
            break;
        }

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
                'processedCount' => count($itemsPath),
                'folderIdMap' => $folderIdMap,
            ),
            'encode'
        );

        break;


    //Insert into DB the items the user has selected
    case 'import_csv_items':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }


        // Decrypt and retreive data in JSON format
        $dataReceived = prepareExchangedData(
            $inputData['data'],
            'decode'
        );

        $csvOperationId = (int) ($dataReceived['csvOperationId'] ?? 0);
        $targetFolderId = (int) ($dataReceived['folderId'] ?? 0);

        // The staged rows belong to whoever uploaded and parsed the source file.
        if (importOperationIsOwnedBy($csvOperationId, (int) $session->get('user-id')) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('import_error_no_rights'),
                ),
                'encode'
            );
            break;
        }

        // The destination folder is chosen by the client, so it must be one the user
        // may actually write into.
        if (importUserCanWriteInFolder($targetFolderId) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to_access_this_folder'),
                ),
                'encode'
            );
            break;
        }

        // Personal folders of the caller — the personal flag is resolved per item below,
        // from the folder each row is actually written to.
        $userPersonalFolders = array_map('intval', (array) $session->get('user-personal_folders'));

        // Get all folders from objects in DB
        if ($dataReceived['foldersNumber'] > 0) {
            $items = DB::query(
                'SELECT ii.label, ii.login, ii.email, ii.pwd, ii.url, ii.description, ii.folder_id, ii.increment_id, nt.title
                FROM '.prefixTable('items_importations').' AS ii
                LEFT JOIN '.prefixTable('nested_tree').' AS nt ON ii.folder_id = nt.id
                WHERE ii.operation_id = %i
                LIMIT %i, %i',
                $csvOperationId,
                $dataReceived['offset'],
                $dataReceived['limit']
            );
        } else {
            $items = DB::query(
                'SELECT ii.label, ii.login, ii.email, ii.pwd, ii.url, ii.description, ii.folder_id, ii.increment_id
                FROM '.prefixTable('items_importations').' AS ii
                WHERE ii.operation_id = %i
                LIMIT %i, %i',
                $csvOperationId,
                $dataReceived['offset'],
                $dataReceived['limit']
            );
        }

        // Init some variables
        $insertedItems = $dataReceived['insertedItems'] ?? 0;
        $failedItems = [];
        
        // Loop on items
        foreach ($items as $item) {
            if (is_null($item['folder_id']) && $targetFolderId === 0) {
                continue; // Skip if folder_id is null
            }

            // Resolve the destination of THIS row and authorize it. The staged folder_id
            // is written by the folder phase, so it is re-checked here: this is the sink
            // that actually creates the item.
            $itemFolderId = is_null($item['folder_id']) === true ? $targetFolderId : (int) $item['folder_id'];
            if (importUserCanWriteInFolder($itemFolderId) === false) {
                $failedItems[] = [
                    'increment_id' => $item['increment_id'],
                    'error' => $lang->get('error_not_allowed_to_access_this_folder'),
                ];
                continue;
            }

            // The personal flag drives sharekey distribution, so derive it from the folder
            // actually written to, not from the folder the client asked for.
            $itemIsPersonal = in_array($itemFolderId, $userPersonalFolders, true) ? 1 : 0;

            try {
                $importId = $item['increment_id']; // Entry ID in items_importations
                $item['pwd'] = importStagedPasswordDecrypt((string) $item['pwd']);

                // Handle case where password is empty
                if (($session->has('user-create_item_without_password') &&
                    null !== $session->get('user-create_item_without_password') &&
                    (int) $session->get('user-create_item_without_password') !== 1) ||
                    !empty($item['pwd'])) {
                    // Encrypt password
                    $cryptedStuff = doDataEncryption($item['pwd']);
                } else {
                    $cryptedStuff['encrypted'] = '';
                    $cryptedStuff['objectKey'] = '';
                    $cryptedStuff['meta'] = '';
                }
                $itemPassword = $cryptedStuff['encrypted'];
                $itemPasswordIv = $cryptedStuff['meta'] ?? '';

                // Insert new item in table ITEMS
                DB::insert(
                    prefixTable('items'),
                    array(
                        'label' => substr($item['label'], 0, 500),
                        'description' => empty($item['description']) === true ? '' : $item['description'],
                        'pw' => $itemPassword,
                        'pw_iv' => $itemPasswordIv,
                        'url' => empty($item['url']) === true ? '' : substr($item['url'], 0, 500),
                        'id_tree' => $itemFolderId,
                        'login' => empty($item['login']) === true ? '' : substr($item['login'], 0, 200),
                        'email' => empty($item['email']) === true ? '' : mb_substr($item['email'], 0, 100),
                        'anyone_can_modify' => $dataReceived['editAll'],
                        'encryption_type' => 'teampass_aes',
                        'perso' => $itemIsPersonal,
                        'item_key' => uniqidReal(50),
                        'created_at' => time(),
                    )
                );
                $newId = DB::insertId();

                // Create new task for the new item
                // If it is not a personnal one
                if ($itemIsPersonal === 0) {
                    if ($dataReceived['keysGenerationWithTasksHandler'] === 'tasksHandler') {
                        // Create task for the new item
                        storeTask(
                            'new_item',
                            $session->get('user-id'),
                            0,
                            $itemFolderId,
                            (int) $newId,
                            $cryptedStuff['objectKey'],
                        );
                    } else {
                        // Create sharekeys for current user
                        // This branch is the public one ($itemIsPersonal === 0): pass the personal
                        // flag, not the folder id (storeUsersShareKey now honours this parameter).
                        storeUsersShareKey(
                            'sharekeys_items',
                            $itemIsPersonal,
                            (int) $newId,
                            $cryptedStuff['objectKey'],
                            false
                        );
                    }
                } else {
                    // Create sharekeys for current user
                    storeUsersShareKey(
                        'sharekeys_items',
                        $itemIsPersonal,
                        (int) $newId,
                        $cryptedStuff['objectKey'],
                        true
                    );
                }

                //if asked, anyone in role can modify
                if ((int) $dataReceived['editRole'] === 1) {
                    foreach ($session->get('system-array_roles') as $role) {
                        DB::insert(
                            prefixTable('restriction_to_roles'),
                            array(
                                'role_id' => $role['id'],
                                'item_id' => $newId,
                            )
                        );
                    }
                }

                // Insert new item in table LOGS_ITEMS
                // The at_import reason marks the creation source, exactly like the KeePass path.
                DB::insert(
                    prefixTable('log_items'),
                    array(
                        'id_item' => $newId,
                        'date' => time(),
                        'id_user' => $session->get('user-id'),
                        'action' => 'at_creation',
                        'raison' => 'at_import',
                    )
                );

                // This path writes log_items directly, so it never reaches the revision
                // hook in logItems(): allocate the creation revision explicitly.
                bumpItemRevision((int) $newId, 'created', (int) $session->get('user-id'), (int) $itemFolderId);

                // Add item to cache table
                updateCacheTable('add_value', (int) $newId);

                // Update the importation entry with the importation date
                DB::update(prefixTable('items_importations'), [
                    'imported_at' => time(),
                ], "increment_id=%i", $importId);

                // Update the counter of inserted items
                $insertedItems++;

            } catch (Exception $e) {
                // Log the error and store the failed item
                $failedItems[] = [
                    'increment_id' => $item['increment_id'],
                    'error' => $e->getMessage(),
                ];

                error_log(
                    'TEAMPASS Error - SQL Error during import | increment_id: ' . $item['increment_id'] .
                    ' | Message: ' . $e->getMessage() .
                    ' | StackTrace: ' . $e->getTraceAsString()
                );
            }
        }

        // Track follow-up: items import phase (imported = cumulative, failed = this batch)
        importTrackingSet(
            $csvOperationId,
            array('status' => 'importing_items', 'imported_items' => (int) $insertedItems)
        );
        importTrackingIncrement(
            $csvOperationId,
            'failed_items',
            count($failedItems)
        );

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
                'insertedItems' => $insertedItems,
                'failedItems' => $failedItems,
            ),
            'encode'
        );
        break;

    case 'import_csv_items_finalization':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Decrypt and retreive data in JSON format
        $receivedParameters = prepareExchangedData(
            $inputData['data'],
            'decode'
        );
        $csvOperationId = (int) filter_var($receivedParameters['csvOperationId'], FILTER_SANITIZE_NUMBER_INT);

        // Finalization discards the staged rows, so only the owner may trigger it —
        // otherwise anyone could destroy another user's pending import.
        if (importOperationIsOwnedBy($csvOperationId, (int) $session->get('user-id')) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('import_error_no_rights'),
                ),
                'encode'
            );
            break;
        }

        // Track follow-up: import completed
        importTrackingSet(
            $csvOperationId,
            array('status' => 'completed', 'finished_at' => time())
        );

        // Delete operation id
        DB::delete(
            prefixTable('items_importations'),
            'operation_id = %i',
            $csvOperationId
        );

        // Clean previous not imported items
        DB::delete(
            prefixTable('items_importations'),
            'imported_at IS NULL AND created_at < %s',
            date('Y-m-d')
        );

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
            ),
            'encode'
        );
        break;


    //Check if import KEEPASS file format is what expected
    case 'import_file_format_keepass':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Decrypt and retreive data in JSON format
        $receivedParameters = prepareExchangedData(
            $inputData['data'],
            'decode'
        );
        $post_operation_id = (int) filter_var($receivedParameters['file'], FILTER_SANITIZE_NUMBER_INT);
        $destinationFolderId = (int) filter_var($receivedParameters['folder-id'], FILTER_SANITIZE_NUMBER_INT);

        // The parsed tree is returned to the caller, so the destination folder must be
        // one the user may actually write into before anything is decoded.
        if (importUserCanWriteInFolder($destinationFolderId) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to_access_this_folder'),
                ),
                'encode'
            );
            break;
        }

        // Claim the uploaded file. The operation id is a guessable auto-increment
        // value, so only its uploader may consume it — otherwise the parsed contents
        // of another user's KeePass export would be returned here.
        $file = tempFileClaimForUser($post_operation_id, (int) $session->get('user-id'));
        if ($file === null) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('cannot_open_file'),
                ),
                'encode'
            );
            break;
        }

        // Read xml file
        $keepassFilePath = $SETTINGS['path_to_files_folder'] . '/' . $file;
        if (file_exists($keepassFilePath) === false || is_readable($keepassFilePath) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('cannot_open_file'),
                ),
                'encode'
            );
            break;
        }

        // Convert XML to associative array
        $xmlfile = file_get_contents($keepassFilePath);
        $new = simplexml_load_string($xmlfile);
        $con = json_encode($new);
        $newArr = json_decode($con, true);


        /**
         * Recursive function to process the Keepass XML structure.
         *
         * @param array $array The current array to process.
         * @param string|int $previousFolder The parent folder ID (int destination id at root, KeePass UUID string in recursion).
         * @param array $newItemsToAdd The new items to add to the database.
         * @param int $level The current level of the recursion.
         *
         * @return array The new items to add to the database.
         */
        function recursive($array, $previousFolder, $newItemsToAdd, $level) : array
        {
            // Handle entries (items)
            if (isset($array['Entry']) && is_array($array['Entry'])) {
                $newItemsToAdd = handleEntries($array['Entry'], $previousFolder, $newItemsToAdd);
            }

            // Handle groups (folders)
            if (isset($array['Group']) && is_array($array['Group'])) {
                $newItemsToAdd = handleGroups($array['Group'], $previousFolder, $newItemsToAdd, $level);
            }

            return $newItemsToAdd;
        }

        /**
         * Handle entries (items) within the structure.
         * It processes each entry and adds it to the new items list.
         *
         * @param array $entries The entries to process.
         * @param string|int $previousFolder The parent folder ID (int destination id at root, KeePass UUID string in recursion).
         * @param array $newItemsToAdd The new items to add to the database.
         *
         * @return array The new items to add to the database.
         */
        function handleEntries(array $entries, string|int $previousFolder, array $newItemsToAdd) : array
        {
            // If a single entry is found, wrap it into an array
            // (same normalization as handleGroups does for single groups)
            if (isset($entries['String'])) {
                $entries = [$entries];
            }

            foreach ($entries as $entry) {
                if (isset($entry['String'])) {
                    $newItemsToAdd['items'][] = buildItemDefinition($entry['String'], $previousFolder);
                }
            }

            return $newItemsToAdd;
        }

        /**
         * Build an item definition from the 'String' fields.
         * Converts the key-value pairs into a usable item format.
         *
         * @param array $strings The 'String' fields to process.
         * @param string|int $previousFolder The parent folder ID (int destination id at root, KeePass UUID string in recursion).
         *
         * @return array The item definition.
         */
        function buildItemDefinition(array $strings, string|int $previousFolder) : array
        {
            $itemDefinition = [];
            // A single 'String' field is decoded as the field itself, not as a list
            if (isset($strings['Key'])) {
                $strings = [$strings];
            }

            // Loop through each 'String' entry and map keys and values
            foreach ($strings as $entry) {
                // An empty <Key/> is decoded as an array and cannot name a field
                if (is_string($entry['Key'] ?? null) === false) {
                    continue;
                }
                $value = $entry['Value'] ?? '';
                $itemDefinition[$entry['Key']] = is_array($value) ? '' : $value;
            }

            // Set the parent folder and ensure default values for certain fields
            $itemDefinition['parentFolderId'] = $previousFolder;
            $itemDefinition['Title'] = $itemDefinition['Title'] ?? '';
            $itemDefinition['UserName'] = $itemDefinition['UserName'] ?? '';
            $itemDefinition['Notes'] = $itemDefinition['Notes'] ?? '';
            $itemDefinition['URL'] = $itemDefinition['URL'] ?? '';
            $itemDefinition['Password'] = $itemDefinition['Password'] ?? '';

            return $itemDefinition;
        }

        /**
         * Build a simple item with predefined fields.
         * This is used when there is no associated key, just ordered values.
         *
         * @param array $value The ordered values to process.
         * @param string|int $previousFolder The parent folder ID (int destination id at root, KeePass UUID string in recursion).
         *
         * @return array The simple item definition.
         */
        function buildSimpleItem(array $value, string|int $previousFolder) : array
        {
            return [
                'Notes' => is_array($value[0]['Value']) ? '' : $value[0]['Value'],
                'Title' => is_array($value[2]['Value']) ? '' : $value[2]['Value'],
                'Password' => is_array($value[1]['Value']) ? '' : $value[1]['Value'],
                'URL' => is_array($value[3]['Value']) ? '' : $value[3]['Value'],
                'UserName' => is_array($value[4]['Value']) ? '' : $value[4]['Value'],
                'parentFolderId' => $previousFolder,
            ];
        }

        /**
         * Handle groups (folders) within the structure.
         * It processes each group and recursively goes deeper into subgroups and subentries.
         *
         * @param array $groups The groups to process.
         * @param string|int $previousFolder The parent folder ID (int destination id at root, KeePass UUID string in recursion).
         * @param array $newItemsToAdd The new items to add to the database.
         *
         * @return array The new items to add to the database.
         */
        function handleGroups(array $groups, string|int $previousFolder, array $newItemsToAdd, int $level) : array
        {
            // If a single group is found, wrap it into an array
            if (isset($groups['UUID'])) {
                $groups = [$groups];
            }

            foreach ($groups as $group) {
                // Add the current group (folder) to the list
                $newItemsToAdd['folders'][] = [
                    'folderName' => $group['Name'],
                    'uuid' => $group['UUID'],
                    'parentFolderId' => $previousFolder,
                    'level' => $level,
                ];

                // Recursively process entries and subgroups inside this group
                $newItemsToAdd = recursive(
                    [
                        'Entry' => $group['Entry'] ?? [],
                        'Group' => $group['Group'] ?? [],
                    ],
                    $group['UUID'],
                    $newItemsToAdd,
                    $level + 1
                );
            }

            return $newItemsToAdd;
        }

        // Start the recursive processing
        $ret = recursive(
            array_merge(
                ['Entry' => $newArr['Root']['Group']['Entry']],
                ['Group' => $newArr['Root']['Group']['Group']],
            ),
            $destinationFolderId,
            [
                'folders' => [],
                'items' => []
            ],
            1,
        );

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
                'data' => $ret,
            ),
            'encode'
        );

        break;

    // KEEPASS - CREATE FOLDERS
    case 'keepass_create_folders':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Decrypt and retreive data in JSON format
        $receivedParameters = prepareExchangedData(
            $inputData['data'],
            'decode'
        );

        $destinationFolderId = (int) filter_var($receivedParameters['folder-id'], FILTER_SANITIZE_NUMBER_INT);
        $inputData['editAll'] = filter_var($receivedParameters['edit-all'], FILTER_SANITIZE_NUMBER_INT);
        $inputData['editRole'] = filter_var($receivedParameters['edit-role'], FILTER_SANITIZE_NUMBER_INT);
        $post_folders = filter_var_array(
            $receivedParameters['folders'],
            FILTER_SANITIZE_FULL_SPECIAL_CHARS
        );

        // createFolder() writes straight into the tree without any rights check, so the
        // destination chosen by the client is authorized here.
        if (importUserCanWriteInFolder($destinationFolderId) === false) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to_access_this_folder'),
                ),
                'encode'
            );
            break;
        }

        // get destination folder informations
        $destinationFolderInfos = getFolderComplexity((int) $destinationFolderId,);
        $arrFolders[$destinationFolderId] = [
            'id' => (int) $destinationFolderId,
            'level' => 1,
            'isPF' => $destinationFolderInfos['importPF'],
        ];
        $startPathLevel = (int) $destinationFolderInfos['startPathLevel'];

        $categoryInheritance = new FieldCategoryInheritance();
        foreach($post_folders as $folder) {
            // get parent id
            if (!isset($arrFolders[$folder['parentFolderId']])) {
                // If parent folder is not in the array, it means it is the destination folder
                $parentId = $destinationFolderId;
            } else {
                $parentId = $arrFolders[$folder['parentFolderId']]['id'];
            }
            
            // create folder in DB
            try {
                $folderId = createFolder(
                    $folder['folderName'],
                    is_null($parentId) ? 0 : (int) $parentId,
                    $folder['level'],
                    $startPathLevel,
                    (int) $destinationFolderInfos['levelPwComplexity'],
                    (bool) $destinationFolderInfos['importPF'],
                    $categoryInheritance
                );
            } catch (Throwable $error) {
                rebuildAfterImportFailure($destinationFolderId, (int) $session->get('user-id'));
                echo prepareExchangedData(['error' => true, 'message' => $lang->get('import_error_folder_creation')], 'encode');
                break 2;
            }

            // manage parent
            $arrFolders[$folder['uuid']] = [
                'id' => (int) $folderId,
                'level' => (int) ($folder['level'] + $startPathLevel),
                'isPF' => $destinationFolderInfos['importPF'],
            ];
        }

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
                'folders' => $arrFolders,
            ),
            'encode'
        );

        break;

    // KEEPASS - CREATE ITEMS
    case 'keepass_create_items':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Decrypt and retreive data in JSON format
        $receivedParameters = prepareExchangedData(
            $inputData['data'],
            'decode'
        );

        $inputData['editAll'] = filter_var($receivedParameters['edit-all'], FILTER_SANITIZE_NUMBER_INT);
        $inputData['editRole'] = filter_var($receivedParameters['edit-role'], FILTER_SANITIZE_NUMBER_INT);

        // Keep the raw passwords before the HTML sanitization below: they are stored
        // encrypted and never rendered as HTML, so escaping them corrupts the value
        // (& -> &amp;, " -> &quot;). Same rule as the CSV import.
        $rawPasswords = [];
        // The TOTP is read from the raw entry for the same reason: an otpauth:// URI holds '&'.
        $totpConfigurations = [];
        foreach ((array) ($receivedParameters['items'] ?? []) as $itemKey => $receivedItem) {
            $rawPasswords[$itemKey] = is_array($receivedItem) && is_scalar($receivedItem['Password'] ?? null)
                ? (string) $receivedItem['Password']
                : '';
            try {
                $totpConfigurations[$itemKey] = is_array($receivedItem) ? keepassEntryTotpConfiguration($receivedItem) : null;
            } catch (InvalidArgumentException $exception) {
                // An unusable TOTP must not cost the whole entry: the item is imported without it.
                $totpConfigurations[$itemKey] = null;
            }
        }

        $post_folders = filter_var_array(
            $receivedParameters['folders'],
            FILTER_SANITIZE_FULL_SPECIAL_CHARS
        );
        $post_items = filter_var_array(
            $receivedParameters['items'],
            FILTER_SANITIZE_FULL_SPECIAL_CHARS
        );
        $returnedItems = array();
        $refusedFolders = 0;
        $userPersonalFolders = array_map('intval', (array) $session->get('user-personal_folders'));

        // Start transaction for better performance
        DB::startTransaction();

        // Import all items
        foreach($post_items as $itemKey => $item) {
            $itemPassword = $rawPasswords[$itemKey] ?? '';

            // The folder map is supplied by the client, so the destination it resolves to
            // is authorized before anything is written.
            $folderId = isset($post_folders[$item['parentFolderId']]['id'])
                ? (int) $post_folders[$item['parentFolderId']]['id']
                : 0;
            if (importUserCanWriteInFolder($folderId) === false) {
                $refusedFolders++;
                continue;
            }

            // Derive the personal flag from the folder itself: it drives sharekey
            // distribution and must never come from the client.
            $itemIsPersonal = in_array($folderId, $userPersonalFolders, true) ? 1 : 0;

            // get info about this folder
            $destinationFolderMore = DB::queryFirstRow(
                'SELECT title FROM '.prefixTable('nested_tree').' WHERE id = %i',
                $folderId
            );

            // Handle case where pw is empty
            // if not allowed then warn user
            if (($session->has('user-create_item_without_password') && null !== $session->get('user-create_item_without_password')
                && (int) $session->get('user-create_item_without_password') !== 1
                ) ||
                $itemPassword !== ''
            ) {
                // NEW ENCRYPTION
                $cryptedStuff = doDataEncryption($itemPassword);
            } else {
                $cryptedStuff['encrypted'] = '';
                $cryptedStuff['objectKey'] = '';
                $cryptedStuff['meta'] = '';
            }
            $post_password = $cryptedStuff['encrypted'];

            //ADD item
            DB::insert(
                prefixTable('items'),
                array(
                    'label' => substr($item['Title'] ?? '', 0, 500),
                    'description' => $item['Notes'] ?? '',
                    'pw' => $cryptedStuff['encrypted'],
                    'pw_iv' => $cryptedStuff['meta'] ?? '',
                    'url' => substr($item['URL'] ?? '', 0, 500),
                    'id_tree' => $folderId,
                    'login' => substr($item['UserName'] ?? '', 0, 500),
                    'anyone_can_modify' => $inputData['editAll'],
                    'encryption_type' => 'teampass_aes',
                    'inactif' => 0,
                    'restricted_to' => '',
                    'perso' => $itemIsPersonal,
                    'item_key' => uniqidReal(50),
                    'created_at' => time(),
                )
            );
            $newId = DB::insertId();

            // Create sharekeys for users
            storeUsersShareKey(
                'sharekeys_items',
                $itemIsPersonal,
                (int) $newId,
                $cryptedStuff['objectKey'],
            );

            // Create new task for the new item
            storeTask(
                'new_item',
                $session->get('user-id'),
                0,
                $folderId,
                (int) $newId,
                $cryptedStuff['objectKey'],
            );

            // TOTP exported by KeePass, KeePassXC or Pleasant: stored like the item form does.
            $totpConfiguration = $totpConfigurations[$itemKey] ?? null;
            if ($totpConfiguration !== null) {
                DB::insert(
                    prefixTable('items_otp'),
                    array(
                        'item_id' => $newId,
                        'secret' => cryption($totpConfiguration['secret'], '', 'encrypt')['string'],
                        'algorithm' => $totpConfiguration['algorithm'],
                        'digits' => $totpConfiguration['digits'],
                        'period' => $totpConfiguration['period'],
                        'phone_number' => '',
                        'timestamp' => time(),
                        'enabled' => 1,
                    )
                );
            }

            //if asked, anyone in role can modify
            if ((int) $inputData['editRole'] === 1) {
                foreach ($session->get('system-array_roles') as $role) {
                    DB::insert(
                        prefixTable('restriction_to_roles'),
                        array(
                            'role_id' => $role['id'],
                            'item_id' => $newId,
                        )
                    );
                }
            }

            //Add log
            DB::insert(
                prefixTable('log_items'),
                array(
                    'id_item' => $newId,
                    'date' => time(),
                    'id_user' => $session->get('user-id'),
                    'action' => 'at_creation',
                    'raison' => 'at_import',
                )
            );

            // This path writes log_items directly, so it never reaches the revision
            // hook in logItems(): allocate the creation revision explicitly.
            bumpItemRevision((int) $newId, 'created', (int) $session->get('user-id'), (int) $folderId);

            // prepare return
            $returnedItems[] = array(
                // The label arrives HTML-encoded by the filter above, and the client escapes it again.
                'title' => substr(html_entity_decode((string) ($item['Title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 500),
                'folder' => $destinationFolderMore['title']
            );
        }

        // Commit transaction.
        DB::commit();

        // Trigger background handler to process tasks
        triggerBackgroundHandler();

        echo prepareExchangedData(
            array(
                'error' => false,
                // Refused destinations are surfaced instead of being silently dropped.
                'message' => $refusedFolders > 0 ? $lang->get('error_not_allowed_to_access_this_folder') : '',
                'items' => $returnedItems,
                'refusedItems' => $refusedFolders,
            ),
            'encode'
        );

        break;

    case 'keepass_finalize':
        // Check KEY and rights
        if ($inputData['key'] !== $session->get('key')) {
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('key_is_not_correct'),
                ),
                'encode'
            );
            break;
        }

        // Reload cache for user
        updateCacheTable('reload', NULL);

        // Rebuild full tree, then invalidate the importer synchronously.
        $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
        $tree->rebuild();
        invalidateUserFolderCache([(int) $session->get('user-id')]);

        // Trigger background handler to process tasks
        triggerBackgroundHandler();

        echo prepareExchangedData(
            array(
                'error' => false,
                'message' => '',
            ),
            'encode'
        );

        break;


    }



/**
 * Create folders during importation
 *
 * @param string $folderTitle
 * @param integer $parentId
 * @param integer $folderLevel
 * @param integer $startPathLevel
 * @param integer $levelPwComplexity
 * @param bool $isPersonalFolder
 * @param FieldCategoryInheritance|null $categoryInheritance Rules shared across this import batch
 * @return integer
 */
function createFolder(
    $folderTitle,
    $parentId,
    $folderLevel,
    $startPathLevel,
    $levelPwComplexity,
    $isPersonalFolder = false,
    ?FieldCategoryInheritance $categoryInheritance = null
) {
    $session = SessionManager::getSession();

    // Is parent folder a personal folder?
    $isPersonalFolder = in_array($parentId, $session->get('user-personal_folders')) ? 1 : 0;

    // The caller filters the title with FILTER_SANITIZE_FULL_SPECIAL_CHARS, so decoding
    // alone would hand back the exact markup that filter neutralized ("&lt;img
    // onerror=...&gt;" would become "<img onerror=...>" again and be stored executable).
    // Decode to normalize what the import file encoded — a group named "R&D" arrives as
    // "R&amp;D" and must not be stored double-encoded — then re-encode, which leaves the
    // title in the same shape as the web and API folder paths.
    // The normalized value is also what the duplicate check below must look for: comparing
    // the unnormalized argument against a normalized column never matched, so re-importing
    // a folder whose name carried an accent or an ampersand created a duplicate every time.
    $folderTitle = htmlspecialchars(
        html_entity_decode(stripslashes((string) $folderTitle), ENT_QUOTES, 'UTF-8'),
        ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
        'UTF-8'
    );
    // A number is the title of a personal root folder: keep the group under another name
    if (folderTitleIsNumeric($folderTitle) === true) {
        $folderTitle = '_' . $folderTitle;
    }

    //create folder - if not exists at the same level
    DB::query(
        'SELECT * FROM '.prefixTable('nested_tree').'
        WHERE nlevel = %i AND title = %s AND parent_id = %i LIMIT 1',
        intval($folderLevel + $startPathLevel),
        $folderTitle,
        $parentId
    );
    if (DB::count() === 0) {
        // Like FolderManager, copy the parent's special options only at creation.
        $parentOptions = DB::queryFirstRow(
            'SELECT bloquer_creation, bloquer_modification FROM ' . prefixTable('nested_tree') . ' WHERE id = %i',
            (int) $parentId
        );
        DB::startTransaction();
        try {
            DB::insert(
                prefixTable('nested_tree'),
                array(
                    'parent_id' => (int) $parentId,
                    'title' => $folderTitle,
                    'nlevel' => (int) ($folderLevel + $startPathLevel),
                    'categories' => '',
                    'personal_folder' => $isPersonalFolder,
                    'bloquer_creation' => (int) ($parentOptions['bloquer_creation'] ?? 0),
                    'bloquer_modification' => (int) ($parentOptions['bloquer_modification'] ?? 0),
                )
            );
            $id = DB::insertId();
            //Add complexity level => level is set to "medium" by default.
            DB::insert(
                prefixTable('misc'),
                array(
                    'type' => 'complex',
                    'intitule' => (int) $id,
                    'valeur' => (int) $levelPwComplexity,
                    'created_at' => time(),
                )
            );

            // Write permissions and inherited categories before committing the new shared folder.
            if (!$isPersonalFolder) {
                // Copy permissions from parent folder (ensures visibility in UI)
                $parentRights = [];
                if ((int) $parentId > 0) {
                    $parentRights = DB::query(
                        'SELECT role_id, type FROM ' . prefixTable('roles_values') . ' WHERE folder_id = %i',
                        (int) $parentId
                    );
                }

                if (empty($parentRights) === false) {
                    foreach ($parentRights as $record) {
                        DB::insert(
                            prefixTable('roles_values'),
                            array(
                                'role_id' => (int) $record['role_id'],
                                'folder_id' => (int) $id,
                                'type' => (string) $record['type'],
                            )
                        );
                    }
                } else {
                    // Fallback: apply current user roles (legacy behavior)
                    foreach ((array) $session->get('system-array_roles') as $role) {
                        DB::insert(
                            prefixTable('roles_values'),
                            array(
                                'role_id' => $role['id'],
                                'folder_id' => $id,
                                'type' => 'W',
                            )
                        );
                    }
                }
                if ((int) $parentId > 0) {
                    $categoryInheritance ??= new FieldCategoryInheritance();
                    $categoryInheritance->assign((int) $parentId, (int) $id);
                }
            }
            DB::commit();
        } catch (Throwable $error) {
            DB::rollback();
            throw $error;
        }

        if ($isPersonalFolder) {
            SessionManager::addRemoveFromSessionArray('user-personal_folders', [$id], 'add');
        }

        // Invalidate cache for users with access to this folder, once its rights are written
        invalidateCacheForFolderUsers((int) $id);

        //Add this new folder to the list of visible folders for the user.
        $session->set('user-accessible_folders', array_unique(array_merge($session->get('user-accessible_folders'), [$id]), SORT_NUMERIC));

        return $id;
    }

    //get folder actual ID
    $data = DB::queryFirstRow(
        'SELECT id FROM '.prefixTable('nested_tree').'
        WHERE nlevel = %i AND title = %s AND parent_id = %i',
        intval($folderLevel + $startPathLevel),
        $folderTitle,
        $parentId
    );

    $existingId = (int) ($data['id'] ?? 0);

    // If folder exists but has no permissions, copy them from parent (ensures visibility in UI)
    if ((int) $isPersonalFolder === 0 && $existingId > 0) {
        $countPermsRow = DB::queryFirstRow(
            'SELECT COUNT(*) AS c FROM ' . prefixTable('roles_values') . ' WHERE folder_id = %i',
            $existingId
        );
        if ((int) ($countPermsRow['c'] ?? 0) === 0 && (int) $parentId > 0) {
            $parentRights = DB::query(
                'SELECT role_id, type FROM ' . prefixTable('roles_values') . ' WHERE folder_id = %i',
                (int) $parentId
            );
            foreach ($parentRights as $record) {
                DB::insert(
                    prefixTable('roles_values'),
                    array(
                        'role_id' => (int) $record['role_id'],
                        'folder_id' => (int) $existingId,
                        'type' => (string) $record['type'],
                    )
                );
            }
            invalidateCacheForFolderUsers($existingId);
        }
    }

    return $existingId;
}

/**
 * Earlier folders are already committed and the client may never reach finalization.
 * Rebuild outside the failed transaction before readers refresh their folder cache.
 */
function rebuildAfterImportFailure(int $destinationId, int $userId): void
{
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    $tree->rebuild();
    invalidateCacheForFolderUsers($destinationId, [$userId]);
}

/**
 * Tell whether a staged import operation belongs to the given user.
 *
 * Rows staged in items_importations are keyed by a guessable auto-increment
 * operation id, so every handler acting on them must confirm ownership first
 * (GHSA-cgcj-f9rx-c8r4). The tracking record written when the source file is
 * parsed is the authoritative owner of the operation; the check fails closed,
 * an operation without a tracking record being treated as unknown.
 *
 * @param int $operationId The import operation id.
 * @param int $userId      The user requesting the operation.
 *
 * @return bool True when the operation belongs to this user.
 */
function importOperationIsOwnedBy(int $operationId, int $userId): bool
{
    if ($operationId <= 0 || $userId <= 0) {
        return false;
    }

    $tracking = DB::queryFirstRow(
        'SELECT user_id
        FROM ' . prefixTable('import_tracking') . '
        WHERE operation_id = %i
        ORDER BY id DESC
        LIMIT 1',
        $operationId
    );

    return empty($tracking) === false && (int) $tracking['user_id'] === $userId;
}

/**
 * Tell whether the current user may create folders or items inside a folder.
 *
 * Import sinks used to trust the destination folder id sent by the client, which
 * let any user allowed to import write into folders they cannot access, including
 * another user's personal folder (GHSA-cgcj-f9rx-c8r4). This mirrors the checks
 * the standard item creation flow performs in items.queries.php.
 *
 * @param int $folderId Destination folder id.
 *
 * @return bool True when the user may write into this folder.
 */
function importUserCanWriteInFolder(int $folderId): bool
{
    $session = SessionManager::getSession();

    if ($folderId <= 0) {
        return false;
    }

    // A folder the user cannot see, or may only read, is never a valid destination.
    $accessibleFolders = array_map('intval', (array) $session->get('user-accessible_folders'));
    $readOnlyFolders = array_map('intval', (array) $session->get('user-read_only_folders'));
    if (in_array($folderId, $accessibleFolders, true) === false
        || in_array($folderId, $readOnlyFolders, true) === true
    ) {
        return false;
    }

    $folder = DB::queryFirstRow(
        'SELECT personal_folder
        FROM ' . prefixTable('nested_tree') . '
        WHERE id = %i',
        $folderId
    );
    if (empty($folder) === true) {
        return false;
    }

    // A personal folder only ever accepts writes from its own owner.
    $personalFolders = array_map('intval', (array) $session->get('user-personal_folders'));
    if ((int) $folder['personal_folder'] === 1
        && in_array($folderId, $personalFolders, true) === false
    ) {
        return false;
    }

    // A read-only user is limited to their own personal folders.
    if ((int) $session->get('user-read_only') === 1
        && in_array($folderId, $personalFolders, true) === false
    ) {
        return false;
    }

    return true;
}

/**
 * Create an import tracking record for an operation (user follow-up).
 *
 * @param int    $operationId  The import operation id (items_importations.operation_id).
 * @param int    $userId       The user owning the import.
 * @param string $format       Source format (csv, bitwarden, lastpass, 1password, keepassxc).
 * @param int    $totalItems   Number of items detected in the source file.
 * @param int    $foldersCount Number of distinct folders detected.
 *
 * @return void
 */
function importTrackingCreate(int $operationId, int $userId, string $format, int $totalItems, int $foldersCount = 0): void
{
    if ($operationId <= 0) {
        return;
    }

    DB::insert(
        prefixTable('import_tracking'),
        array(
            'operation_id'  => $operationId,
            'user_id'       => $userId,
            'format'        => substr($format, 0, 20),
            'status'        => 'ready',
            'total_items'   => $totalItems,
            'folders_count' => $foldersCount,
            'started_at'    => time(),
        )
    );
}

/**
 * Update fields of the tracking record for an operation.
 * No-op when the operation has no tracking row.
 *
 * @param int                  $operationId The import operation id.
 * @param array<string,mixed>  $fields      Columns to update.
 *
 * @return void
 */
function importTrackingSet(int $operationId, array $fields): void
{
    if ($operationId <= 0 || $fields === []) {
        return;
    }

    DB::update(
        prefixTable('import_tracking'),
        $fields,
        'operation_id = %i',
        $operationId
    );
}

/**
 * Atomically increase a counter column of the tracking record.
 *
 * @param int    $operationId The import operation id.
 * @param string $column      One of imported_items, failed_items, folders_count.
 * @param int    $amount      Amount to add.
 *
 * @return void
 */
function importTrackingIncrement(int $operationId, string $column, int $amount): void
{
    $allowed = array('imported_items', 'failed_items', 'folders_count');
    if ($operationId <= 0 || $amount === 0 || in_array($column, $allowed, true) === false) {
        return;
    }

    DB::query(
        'UPDATE ' . prefixTable('import_tracking') . '
        SET ' . $column . ' = ' . $column . ' + %i
        WHERE operation_id = %i',
        $amount,
        $operationId
    );
}

/**
 * getFolderComplexity
 *
 * @param int $folderId
 *
 * @return array
*/
function getFolderComplexity($folderId)
{
    // If destination is not ROOT then get the complexity level
    if ($folderId > 0) {
        $data = DB::queryFirstRow(
            'SELECT m.valeur as value, t.nlevel as nlevel, t.personal_folder as persoFolder
            FROM '.prefixTable('misc').' as m
            INNER JOIN '.prefixTable('nested_tree').' as t ON (m.intitule = t.id)
            WHERE m.type = %s AND m.intitule = %s',
            'complex',
            $folderId
        );
        return [
            'levelPwComplexity' => $data['value'],
            'startPathLevel' => $data['nlevel'],
            'importPF' => (bool) $data['persoFolder'],
        ];
    }
    return [
        'levelPwComplexity' => 50,
        'startPathLevel' => 0,
        'importPF' => false
    ];
}

spl_autoload_register(function ($class) {
    $prefix = 'League\\Csv\\';
    $base_dir = __DIR__.'/src/';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        // no, move to the next registered autoloader
        return;
    }
    $relative_class = substr($class, $len);
    $file = $base_dir.str_replace('\\', '/', $relative_class).'.php';
    if (file_exists($file)) {
        require $file;
    }
});

/**
 * Used to format the string ready for insertion in to the database.
 *
 * @param string $str             String to clean
 * @param string $crLFReplacement Replacement
 *
 * @return string
 */
function sanitiseString($str, $crLFReplacement)
{
    $str = preg_replace('#[\r\n]#', $crLFReplacement, (string) $str);
    $str = str_replace('\\', '&#92;', $str);
    $str = str_replace('"', '&quot;', $str);
    if (!empty($str)) {
        $str = addslashes($str);
    }

    return $str;
}

/**
 * Clean array values.
 *
 * @param string $value String to clean
 *
 * @return string
 */
function cleanOutput(&$value)
{
    return htmlspecialchars_decode($value);
}

/**
 * Clean a string.
 *
 * @param string $value The string to clean.
 *
 * @return string The cleaned and sanitized string.
 */
function cleanInput($value): string
{
    // 1. Original processing
    $value = stripEmojis(
        cleanString(
            html_entity_decode((string) $value, ENT_QUOTES | ENT_XHTML, 'UTF-8'),
            true
        )
    );

    // 2. Security sanitization (XSS protection)
    $sanitized = dataSanitizer(
        ['val' => $value],
        ['val' => 'trim|escape']
    );

    return (string) $sanitized['val'];
}

/**
 * Strip any emoji icons from the string.
 *
 * @param string $string
 *   The string to remove emojis from.
 *
 * @return string
 *   The string with emojis removed.
 */
function stripEmojis($string): string
{
    // Convert question marks to a special thing so that we can remove
    // question marks later without any problems.
    $string = str_replace("?", "{%}", $string);
    // Convert the text into UTF-8.
    $string = mb_convert_encoding($string, "ISO-8859-1", "UTF-8");
    // Convert the text to ASCII.
    $string = mb_convert_encoding($string, "UTF-8", "ISO-8859-1");
    // Replace anything that is a question mark (left over from the conversion.
    $string = preg_replace('/(\s?\?\s?)/', ' ', $string);
    // Put back the .
    $string = str_replace("{%}", "?", $string);
    // Trim and return.
    return trim($string);
  }
