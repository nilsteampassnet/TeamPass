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
 * ---
 * @file      attachment_pending_storage.php
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Confirm only the uploads selected by this form and still owned by the session.
 *
 * @return array{pending: array, confirmed: bool} Remaining session entries and whether any file was published
 */
function confirmPendingItemAttachments(array $pending, int $itemId, mixed $requested): array
{
    $fileIds = attachmentPendingFileIds($pending, $itemId, is_array($requested) && array_is_list($requested) ? $requested : []);
    $confirmed = false;
    if ($fileIds !== []) {
        DB::query(
            'UPDATE ' . prefixTable('files') . ' SET confirmed = 1
            WHERE id IN %li AND id_item = %i AND confirmed = 0',
            $fileIds,
            $itemId
        );
        $confirmed = DB::affectedRows() > 0;
    }

    return ['pending' => array_diff_key($pending, array_fill_keys($fileIds, true)), 'confirmed' => $confirmed];
}

/**
 * Apply the attachment portion of an authorized item save.
 *
 * A replay of already removed IDs is harmless. Only confirmed files of this
 * item can be removed, and only the session's own uploads can be confirmed.
 *
 * @param list<int> $removeIds Confirmed file IDs submitted by the editor
 * @return array{pending: array, removed: int}
 */
function saveItemAttachments(
    array $settings,
    int $itemId,
    int $userId,
    string $login,
    array $pending,
    mixed $requested,
    array $removeIds
): array {
    DB::startTransaction();
    try {
        if (DB::queryFirstField('SELECT id FROM ' . prefixTable('items') . ' WHERE id = %i FOR UPDATE', $itemId) === null) {
            throw new RuntimeException('Item disappeared during attachment save');
        }
        $removed = $removeIds === [] ? [] : DB::query(
            'SELECT id, name, file FROM ' . prefixTable('files') . '
            WHERE id_item = %i AND confirmed = 1 AND id IN %li ORDER BY id FOR UPDATE',
            $itemId,
            $removeIds
        );
        if ($removed !== []) {
            $removedIds = array_column($removed, 'id');
            DB::delete(prefixTable('sharekeys_files'), 'object_id IN %li', $removedIds);
            DB::delete(prefixTable('files'), 'id_item = %i AND confirmed = 1 AND id IN %li', $itemId, $removedIds);
            foreach ($removed as $file) {
                logItems(
                    $settings,
                    $itemId,
                    (string) $file['name'],
                    $userId,
                    'at_modification',
                    $login,
                    'at_del_file : ' . $file['name'],
                    emitSyslog: false,
                    failOnDatabaseError: true
                );
            }
        }
        $confirmation = confirmPendingItemAttachments($pending, $itemId, $requested);
        if ($confirmation['confirmed'] && $removed === [] && bumpItemRevision($itemId, 'updated', $userId) <= 0) {
            throw new RuntimeException('Unable to allocate the attachment revision');
        }
        DB::commit();
    } catch (Throwable $e) {
        if (DB::transactionDepth() > 0) {
            DB::rollback();
        }
        throw $e;
    }

    foreach ($removed as $file) {
        deleteRemovedItemAttachmentFile((string) $file['file'], (string) ($settings['path_to_upload_folder'] ?? ''));
        emitItemSyslog($settings, $itemId, (string) $file['name'], 'at_modification', $login, 'at_del_file : ' . $file['name']);
    }

    return ['pending' => $confirmation['pending'], 'removed' => count($removed)];
}

/**
 * Remove the bytes of a committed removal. The legacy and current storage
 * names are tried in the same order as the authenticated download.
 */
function deleteRemovedItemAttachmentFile(string $storedName, string $uploadDirectory): void
{
    $directory = $uploadDirectory === '' ? false : realpath($uploadDirectory);
    if ($directory === false || !is_dir($directory)) {
        error_log('TEAMPASS could not locate the upload directory after an attachment removal');
        return;
    }
    foreach ([$storedName, base64_decode($storedName, true)] as $name) {
        if (!is_string($name) || preg_match('/\A[a-zA-Z0-9._=-]+\z/', $name) !== 1) {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $name;
        if (!is_link($path) && is_file($path)) {
            if (!@unlink($path) && !@rename($path, $path . '_delete.attachment')) {
                error_log('TEAMPASS could not clean up a removed attachment file');
            }
            return;
        }
    }
}

/**
 * Remove an authorized pending upload and its upload-time records.
 *
 * The caller checks edit rights and selects file IDs held by the session.
 * Locking the pending row also serializes removal with confirmation.
 */
function discardPendingItemAttachment(int $fileId, int $targetId, int $userId, string $uploadDirectory): void
{
    DB::startTransaction();
    try {
        $file = DB::queryFirstRow(
            'SELECT file FROM ' . prefixTable('files') . '
            WHERE id = %i AND id_item = %i AND confirmed = 0 FOR UPDATE',
            $fileId,
            $targetId
        );
        if ($file !== null) {
            $storedName = base64_decode((string) $file['file'], true);
            $directory = $uploadDirectory === '' ? false : realpath($uploadDirectory);
            if ($storedName === false || preg_match('/\A[0-9a-f]+(?:\.[0-9]+)?\z/', $storedName) !== 1
                || $directory === false || !is_dir($directory)) {
                throw new RuntimeException('Invalid pending attachment storage');
            }
            $path = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $storedName;
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                throw new RuntimeException('Invalid pending attachment file');
            }

            DB::delete(prefixTable('sharekeys_files'), 'object_id = %i', $fileId);
            DB::delete(
                prefixTable('log_items'),
                'id_item = %i AND id_user = %i AND action = %s AND raison LIKE %s',
                $targetId,
                $userId,
                'at_modification',
                'at_add_file : %:' . $fileId
            );
            DB::delete(prefixTable('files'), 'id = %i', $fileId);
            if (is_file($path) && !@unlink($path)) {
                throw new RuntimeException('Could not remove pending attachment file');
            }
        }
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
}
