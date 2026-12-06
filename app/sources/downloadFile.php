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
 * @file      downloadFile.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use voku\helper\AntiXSS;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use EZimuel\PHPSecureSession;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;

// Load functions
require_once 'main.functions.php';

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
    $checkUserAccess->userAccessPage('items') === false ||
    $checkUserAccess->checkSession() === false
) {
    // Not allowed page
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

// Prepare GET variables
$getData = dataSanitizer(
    [
        'filename' => $request->query->get('name'),
        'fileid' => $request->query->get('fileid'),
        'action' => $request->query->get('action'),
        'key' => $request->query->get('key'),
        'key_tmp' => $request->query->get('key_tmp'),
        'pathIsOnthefly' => $request->query->get('pathIsOnthefly'),
    ],
    [
        'filename' => 'trim|escape',
        'fileid' => 'cast:integer',
        'action' => 'trim|escape',
        'key' => 'trim|escape',
        'key_tmp' => 'trim|escape',
        'pathIsOnthefly' => 'trim|escape',
    ]
);

/**
 * Send error response and exit
 */
function sendError($message): never {
    // Clear any headers that might have been set
    if (!headers_sent()) {
        header_remove();
    }
    echo $message;
    exit;
}

/**
 * Set download headers safely
 */
function setDownloadHeaders($filename, $filesize = null) {
    // Clean filename for header - avoid rawurldecode
    $safeFilename = str_replace('"', '\\"', basename($filename));
    
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
    header('Cache-Control: must-revalidate, no-cache, no-store');
    header('Pragma: public');
    header('Expires: 0');
    
    if ($filesize !== null) {
        header('Content-Length: ' . $filesize);
    }
}

/**
 * Validate and secure file path
 */
function validateSecurePath($basePath, $filename) {
    if (empty($filename)) {
        return false;
    }
    
    $filepath = $basePath . '/' . basename($filename);
    
    // Security: Verify the resolved path is within the allowed directory
    $realBasePath = realpath($basePath);
    $realFilePath = realpath($filepath);
    
    if ($realFilePath === false || $realBasePath === false || 
        strpos($realFilePath, $realBasePath) !== 0) {
        return false;
    }
    
    return file_exists($filepath) && is_file($filepath) && is_readable($filepath) ? $filepath : false;
}

/**
 * Returns the default directory for on-the-fly backups (storage/onthefly).
 * Duplicated from backups.queries.php because downloadFile.php is a standalone
 * script with its own include chain.
 */
function tpDownloadGetOntheflyBackupDefaultDir(): string
{
    return defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/onthefly' : TEAMPASS_ROOT . '/storage/onthefly';
}

/**
 * Checks that the current session matches the given key pair and that the
 * session user is an administrator. The $userId parameter is taken from the
 * session by the caller, so it is authoritative.
 */
function tpUserCanDownloadBackupFromSession(int $userId, string $key, string $keyTmp): bool
{
    $session = SessionManager::getSession();

    if ($session->get('key') !== $key || (string) $session->get('user-key_tmp') !== $keyTmp) {
        return false;
    }

    $user = DB::queryFirstRow(
        'SELECT admin
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $userId
    );

    return DB::count() > 0 && is_array($user) && (int) ($user['admin'] ?? 0) === 1;
}

$get_filename = (string) $antiXss->xss_clean($getData['filename']);
$get_fileid = (int) $antiXss->xss_clean($getData['fileid']);
$get_pathIsOnthefly = (string) $antiXss->xss_clean($getData['pathIsOnthefly']);
$get_action = (string) $antiXss->xss_clean($getData['action']);
$get_key = (string) $antiXss->xss_clean($getData['key']);
$get_key_tmp = (string) $antiXss->xss_clean($getData['key_tmp']);

// A third branch (pathIsFiles=1) used to serve any name from path_to_files_folder while
// authorizing an unrelated fileid (GHSA-3f3c-cw29-xxm7). It must not be reintroduced as it
// stands: a `files` row describes an attachment stored in path_to_upload_folder, so a fileid
// can never authorize a file living in path_to_files_folder, which holds imports and backups
// uploaded by other users. Backups are downloaded through branch 1.

// Branch 1: On-the-fly backups from storage/onthefly (pathIsOnthefly = 1)
if ((int) $get_pathIsOnthefly === 1) {
    $get_filename = str_replace(array("\r", "\n"), '', $get_filename);
    $get_filename = preg_replace('/[^a-zA-Z0-9_\.-]/', '', basename($get_filename));

    if (empty($get_filename)) {
        sendError('ERROR_Invalid_filename');
    }

    if ($get_action !== 'backup') {
        sendError('ERROR_Not_allowed');
    }

    $filepath = validateSecurePath(tpDownloadGetOntheflyBackupDefaultDir(), $get_filename);
    if (!$filepath) {
        sendError('ERROR_File_not_found');
    }

    if (!tpUserCanDownloadBackupFromSession((int) $session->get('user-id'), $get_key, $get_key_tmp)) {
        sendError('ERROR_Not_allowed');
    }

    setDownloadHeaders($get_filename, filesize($filepath));

    if (ob_get_level()) {
        ob_end_clean();
    }

    readfile($filepath);
    exit;
}

// Branch 2: Files from upload folder (encrypted/standard)
else {

    if (empty($get_fileid)) {
        sendError('ERROR_Invalid_fileid');
    }
    
    $file = DB::queryFirstRow(
        'SELECT f.id, f.file, f.name, f.status, f.extension, f.size, s.share_key, s.increment_id AS sharekey_id
        FROM ' . prefixTable('files') . ' AS f
        LEFT JOIN ' . prefixTable('sharekeys_files') . ' AS s ON s.object_id = f.id AND s.user_id = %i
        WHERE f.id = %i',
        (int) $session->get('user-id'), $get_fileid
    );
    if ($file === null) {
        sendError('ERROR_No_file_found');
    }
    // A sharekey does not grant access after the item's permissions change.
    if (!userHasAccessToFile((int) $session->get('user-id'), $get_fileid)) {
        sendError('ERROR_Not_allowed');
    }

    try {
        $contents = itemAttachmentOpen($file, [
            'private_key' => $session->get('user-private_key'),
            'public_key' => $session->get('user-public_key'),
        ], $SETTINGS);
    } catch (ItemAttachmentStorageException) {
        sendError('ERROR_No_file_found');
    }

    try {
        $stat = fstat($contents);
        if ($stat === false) {
            sendError('ERROR_No_file_found');
        }
        $filename = itemAttachmentDisplayName((string) $file['name'], (string) $file['extension']);
        setDownloadHeaders($filename, $stat['size']);
        header('Content-Disposition: ' . itemAttachmentContentDisposition($filename));
        if (ob_get_level()) {
            ob_end_clean();
        }
        fpassthru($contents);
    } finally {
        fclose($contents);
    }
    exit;
}
