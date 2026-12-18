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
 * @file      upload.attachments.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use Symfony\Component\HttpFoundation\Request as RequestLocal;
use TeampassClasses\SessionManager\SessionManager;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;


// Load functions
require_once 'main.functions.php';
$session = SessionManager::getSession();
$request = RequestLocal::createFromGlobals();
// init
loadClasses('DB');
$lang = new Language();

// Load config if $SETTINGS not defined
if (empty($SETTINGS)) {
    $configManager = new ConfigManager();
    $SETTINGS = $configManager->getAllSettings();
}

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

//check for session
if (null !== $request->request->filter('PHPSESSID', null, FILTER_SANITIZE_FULL_SPECIAL_CHARS)) {
    session_id($request->request->filter('PHPSESSID', null, FILTER_SANITIZE_FULL_SPECIAL_CHARS));
} elseif (null !== $request->query->get('PHPSESSID')) {
    session_id(filter_var($request->query->get('PHPSESSID'), FILTER_SANITIZE_FULL_SPECIAL_CHARS));
} else {
    handleAttachmentError('No Session was found.', 100);
}

// Prepare POST variables
$post_user_token = $request->request->filter('user_upload_token', null, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_type_upload = $request->request->filter('type_upload', null, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_itemId = $request->request->filter('itemId', null, FILTER_SANITIZE_NUMBER_INT);
$post_files_number = $request->request->filter('files_number', null, FILTER_SANITIZE_NUMBER_INT);
$post_timezone = $request->request->filter('timezone', null, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_isNewItem = $request->request->filter('isNewItem', null, FILTER_SANITIZE_NUMBER_INT);
$post_randomId = $request->request->filter('randomId', null, FILTER_SANITIZE_NUMBER_INT);
$post_isPersonal = $request->request->filter('isPersonal', null, FILTER_SANITIZE_NUMBER_INT);
$post_fileSize= $request->request->filter('file_size', null, FILTER_SANITIZE_NUMBER_INT);
$chunk = $request->request->filter('chunk', 0, FILTER_SANITIZE_NUMBER_INT);
$chunks = $request->request->filter('chunks', 0, FILTER_SANITIZE_NUMBER_INT);
// token check
if (null === $post_user_token) {
    handleAttachmentError('No user token found.', 110);
} else {
    // Security (GHSA-qqcv-qjgf-j483): the token is client input, so it must never be used
    // as a session key name, or it could set or unset any session attribute (user-admin...).
    // Its counter lives under a fixed prefix, and only item_attachments token rows are honoured.
    $sessionTokenKey = 'upload-attachment_counter-' . hash('sha256', (string) $post_user_token);

    // Check post_max_size
    $maxSize = tpIniSizeToBytes((string) ini_get('post_max_size'));
    
    // CHeck if the POST is too big
    if (!empty($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > $maxSize && $maxSize > 0) {
        handleAttachmentError('POST exceeded maximum allowed size.', 111, 413);
    }

    // CHeck if file size is too big
    if ($post_fileSize > $maxSize && $maxSize > 0) {
        handleAttachmentError('File exceeds the maximum allowed size', 120, 413);
    }
    
    // delete expired tokens
    DB::delete(prefixTable('tokens'), 'end_timestamp < %i', time());

    if (
        null !== $session->get($sessionTokenKey)
        && ($chunk < $chunks - 1)
        && $session->get($sessionTokenKey) >= 0
    ) {
        // increase end_timestamp for token
        DB::update(
            prefixTable('tokens'),
            array(
                'end_timestamp' => time() + 10,
            ),
            'user_id = %i AND token = %s AND reason = %s',
            $session->get('user-id'),
            $post_user_token,
            'item_attachments'
        );
    } else {
        // create a session if several files to upload
        if (
            null === $session->get($sessionTokenKey)
            || empty($session->get($sessionTokenKey)) === true
            || (int) $session->get($sessionTokenKey) === 0
        ) {
            $session->set($sessionTokenKey, $post_files_number);
        } elseif ((int) $session->get($sessionTokenKey) > 0) {
            // increase end_timestamp for token
            DB::update(
                prefixTable('tokens'),
                array(
                    'end_timestamp' => time() + 30,
                ),
                'user_id = %i AND token = %s AND reason = %s',
                $session->get('user-id'),
                $post_user_token,
                'item_attachments'
            );
            // decrease counter of files to upload
            $session->set($sessionTokenKey, $session->get($sessionTokenKey) - 1);
        } else {
            // no more files to upload, kill session
            $session->remove($sessionTokenKey);
            handleAttachmentError('No user token found.', 110);
        }

        // check if token is expired
        $data = DB::queryFirstRow(
            'SELECT end_timestamp
            FROM ' . prefixTable('tokens') . '
            WHERE user_id = %i AND token = %s AND reason = %s',
            $session->get('user-id'),
            $post_user_token,
            'item_attachments'
        );
        // clear user token
        if ((int) $session->get($sessionTokenKey) === 0) {
            DB::delete(
                prefixTable('tokens'),
                'user_id = %i AND token = %s AND reason = %s',
                $session->get('user-id'),
                $post_user_token,
                'item_attachments'
            );
            $session->remove($sessionTokenKey);
        }

        if (time() > $data['end_timestamp']) {
            // too old
            $session->remove($sessionTokenKey);
            handleAttachmentError('User token expired.', 110);
        }
    }

    // Load Settings
    if (empty($SETTINGS)) {
        $configManager = new ConfigManager();
        $SETTINGS = $configManager->getAllSettings();
    }
}

// HTTP headers for no cache etc
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Cache-Control: post-check=0, pre-check=0', false);

$targetDir = $SETTINGS['path_to_upload_folder'];

// Permission check — done here, before the temp file is deleted below.
// An attachment targets either an item the caller may edit, or the staging id of an
// item they are creating, which must not designate an existing item (GHSA-r6r4-5mr3-rppm).
if ($post_type_upload !== 'item_attachments') {
    handleAttachmentError('Invalid attachment upload type.', 114);
}
if ((int) $post_isNewItem === 1) {
    if (empty($post_randomId) === true) {
        handleAttachmentError('Not allowed to modify this item.', 403, 403);
    }
    DB::queryFirstRow(
        'SELECT id FROM ' . prefixTable('items') . ' WHERE id = %i',
        (int) $post_randomId
    );
    if (DB::count() > 0) {
        handleAttachmentError('Not allowed to modify this item.', 403, 403);
    }
} elseif (
    empty($post_itemId) === true
    || !userCanEditItem((int) $session->get('user-id'), (int) $post_itemId)
) {
    handleAttachmentError('Not allowed to modify this item.', 403, 403);
}

if (null !== $post_timezone) {
    date_default_timezone_set($post_timezone);
}

$configuredLimit = itemAttachmentUploadLimit($SETTINGS);
if ($post_fileSize > $configuredLimit) {
    handleAttachmentError('File exceeds the maximum allowed size', 120, 413);
}

$uploaded = $_FILES['file'] ?? [];
$uploadError = $uploaded['error'] ?? null;
if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    handleAttachmentError('File exceeds the maximum allowed size', 120, 413);
}
if ($uploadError !== UPLOAD_ERR_OK || !is_string($uploaded['tmp_name'] ?? null)
    || !is_string($uploaded['name'] ?? null) || !is_uploaded_file($uploaded['tmp_name'])) {
    handleAttachmentError('No valid uploaded fragment was received.', 121);
}
$fileSize = @filesize($uploaded['tmp_name']);
if ($fileSize === false || $fileSize === 0) {
    handleAttachmentError('File size outside allowed lower bound', 112);
}
if ($fileSize > $configuredLimit) {
    handleAttachmentError('File exceeds the maximum allowed size', 120, 413);
}

$requestedName = $request->request->all()['name'] ?? $uploaded['name'];
$originalName = is_string($requestedName) ? attachmentBasename($requestedName) : '';
if (!mb_check_encoding($originalName, 'UTF-8') || in_array(trim($originalName), ['', '.', '..'], true)
    || mb_strlen($originalName, 'UTF-8') > 260) {
    handleAttachmentError('Invalid file name.', 114);
}
$extension = pathinfo($originalName, PATHINFO_EXTENSION);
if (!itemAttachmentExtensionAllowed($extension, $SETTINGS)) {
    handleAttachmentError('Invalid file extension.', 115, 415);
}
$storedName = attachmentEncodeFilename($originalName);

$chunk = (int) $chunk;
$chunks = (int) $chunks;
$uploadId = $request->request->all()['upload_id'] ?? '';
if ($chunks < 0 || $chunk < 0 || $chunk >= max(1, $chunks)
    || !is_string($uploadId) || ($chunks > 1 && $uploadId === '')
    || ($uploadId !== '' && preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $uploadId) !== 1)) {
    handleAttachmentError('Invalid attachment fragment.', 114);
}

set_time_limit(5 * 60);
if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
    handleAttachmentError('Could not open attachment storage.', 124, 503);
}
$stagingDirectory = itemAttachmentWebStagingDirectory($targetDir, true);
if ($stagingDirectory === null) {
    handleAttachmentError('Could not open attachment storage.', 124, 503);
}
if ($chunk === 0) {
    try {
        itemAttachmentPurgeWebStaging($targetDir, time() - 18000);
    } catch (Throwable $e) {
        error_log('[TeamPass] Web attachment staging cleanup failed (' . get_class($e) . ')');
    }
}

$partName = itemAttachmentWebPartName($session->getId(), (string) $post_user_token, [
    $uploadId, $storedName, $post_type_upload, (int) $post_isNewItem, (int) $post_itemId, (int) $post_randomId, $chunks,
]);
$stagedPath = $stagingDirectory . DIRECTORY_SEPARATOR . $partName;
$progress = array_filter(
    (array) $session->get('user-attachment-fragments'),
    static fn (array $transfer): bool => $transfer['updated_at'] > time() - 18000
);
$transfer = $progress[$partName] ?? null;
if ($chunk !== 0 && ($transfer === null || $transfer['next_chunk'] !== $chunk)) {
    handleAttachmentError('The previous attachment fragment is missing.', 124, 409);
}

$input = @fopen($uploaded['tmp_name'], 'rb');
if ($input === false) {
    handleAttachmentError('Could not read the uploaded fragment.', 124, 500);
}
try {
    try {
        $actualFileSize = itemAttachmentAppendWebChunk(
            $input, $stagedPath, $chunk === 0 ? 0 : $transfer['size'], $fileSize, $configuredLimit
        );
    } finally {
        fclose($input);
    }
} catch (Throwable $e) {
    @unlink($stagedPath);
    unset($progress[$partName]);
    $session->set('user-attachment-fragments', $progress);
    if ($e instanceof LengthException) {
        handleAttachmentError('File exceeds the maximum allowed size', 120, 413);
    }
    handleAttachmentError('Could not assemble the attachment.', 124, 500);
}

if ($chunk < $chunks - 1) {
    $progress[$partName] = ['next_chunk' => $chunk + 1, 'size' => $actualFileSize, 'updated_at' => time()];
    $session->set('user-attachment-fragments', $progress);
    exit;
}
unset($progress[$partName]);
$session->set('user-attachment-fragments', $progress);

try {
    $newFile = encryptFile(ITEM_ATTACHMENT_WEB_STAGING_DIR . '/' . $partName, $targetDir);
} catch (Throwable) {
    @unlink($stagedPath);
    handleAttachmentError('Could not store the attachment.', 124, 500);
}
$userId = (int) $session->get('user-id');
$isNewItem = (int) $post_isNewItem === 1;
$itemId = (int) ($isNewItem ? $post_randomId : $post_itemId);
$personal = (int) $post_isPersonal === 1;
$commitAttempted = false;
$previousRevision = null;
$newRevision = null;

try {
    if (!$isNewItem) {
        require_once __DIR__ . '/edition_lock.functions.php';
        $editionGuard = EditionLockGuard::acquire('items_edition', $itemId, 2);
        if ($editionGuard === null || webEditorBlocked($itemId, $userId)) {
            @unlink($targetDir . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . base64_decode($newFile['fileHash'], true));
            handleAttachmentError('Another operation on this item is in progress. Try again.', 409, 409);
        }
    }
    DB::startTransaction();
    if (!$isNewItem) {
        // Use the same parent lock as REST uploads and personal moves. Recheck
        // access and take the key scope from the item, never from the form.
        $item = DB::queryFirstRow(
            'SELECT id_tree, perso, revision FROM ' . prefixTable('items') . '
            WHERE id = %i AND inactif = 0 AND (deleted_at IS NULL OR deleted_at = 0) FOR UPDATE',
            $itemId
        );
        if ($item === null || !userCanEditItem($userId, $itemId, '')) {
            throw new DomainException('The item cannot be edited.');
        }
        $folder = getFolderIdentityWithPersonalFlag((int) $item['id_tree']);
        if ($folder === null || ((int) $item['perso'] === 1 && $folder['personal_folder'] !== 1)) {
            throw new DomainException('The item folder is unavailable.');
        }
        $personal = $folder['personal_folder'] === 1;
        $previousRevision = (string) $item['revision'];
    }

    DB::insert(prefixTable('files'), [
        'id_item' => $itemId,
        'name' => $storedName,
        'size' => $actualFileSize,
        'extension' => $extension,
        'type' => (string) ($uploaded['type'] ?? 'application/octet-stream'),
        'file' => $newFile['fileHash'],
        'status' => TP_ENCRYPTION_NAME,
    ]);
    $newID = (int) DB::insertId();

    storeUsersShareKey('sharekeys_files', (int) $personal, $newID, $newFile['objectKey'], false, false, [], -1, $userId);
    if (!DB::queryFirstField(
        'SELECT share_key FROM ' . prefixTable('sharekeys_files') . ' WHERE object_id = %i AND user_id = %i',
        $newID, $userId
    )) {
        throw new ItemAttachmentStorageException('The uploader could not encrypt the attachment.');
    }

    if (!$isNewItem) {
        DB::insert(prefixTable('log_items'), [
            'id_item' => $itemId,
            'date' => time(),
            'id_user' => $userId,
            'action' => 'at_modification',
            'raison' => 'at_add_file : ' . $storedName . ':' . $newID,
        ]);
        $revision = bumpItemRevision($itemId, 'updated', $userId);
        if ($revision <= 0) {
            throw new ItemAttachmentStorageException('Could not allocate the item revision.');
        }
        $newRevision = (string) $revision;
    }
    $commitAttempted = true;
    DB::commit();
} catch (Throwable $e) {
    DB::rollback();
    if (!$commitAttempted) {
        @unlink($targetDir . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . base64_decode($newFile['fileHash'], true));
    }
    if ($e instanceof DomainException) {
        handleAttachmentError('Not allowed to modify this item.', 403, 403);
    }
    handleAttachmentError('Could not record the attachment.', 124, 500);
}

// Only this session can confirm the file after the storage transaction commits.
$session->set('user-pending_attachments', attachmentPendingRecord(
    (array) ($session->get('user-pending_attachments') ?? []),
    $newID,
    $itemId
));

// Return JSON-RPC response
die(json_encode([
    'jsonrpc' => '2.0',
    'result' => null,
    'id' => (string) $newID,
    'previous_edition_revision' => $previousRevision,
    'edition_revision' => $newRevision,
], JSON_THROW_ON_ERROR));

/**
 * Handle errors and kill script.
 *
 * @param string $message Message
 * 
 * @param integer $code    Code
 * 
 */
function handleAttachmentError($message, $code, $http_code = 400): never
{
    // HTTP 40x code to avoid "success" in UI.
    http_response_code($http_code);

    // json error message
    echo json_encode([
        'jsonrpc' => '2.0',
        'error' => [
            'code' => $code,
            'message' => $message
        ],
        'id' => 'id'
    ]);
    
    // Force exit to avoid bypass filters.
    exit;
}
