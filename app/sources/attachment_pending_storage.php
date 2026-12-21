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
 * @param array $pending Upload IDs and their target items held by this session
 * @param int $itemId Item receiving the selected uploads
 * @param mixed $requested File IDs submitted by the editor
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
 * Remove confirmed rows and their keys inside the caller's authorized, item-locked transaction.
 * The caller audits each removal before commit and cleans up the bytes only after commit.
 *
 * @param int[] $fileIds
 * @return array<int, array{id: int|string, name: string, file: string}>
 */
function removeConfirmedItemAttachments(int $itemId, array $fileIds): array
{
    if ($fileIds === []) {
        return [];
    }
    $removed = DB::query(
        'SELECT id, name, file FROM ' . prefixTable('files') . '
        WHERE id_item = %i AND confirmed = 1 AND id IN %li ORDER BY id FOR UPDATE',
        $itemId,
        $fileIds
    );
    if ($removed !== []) {
        $removedIds = array_column($removed, 'id');
        DB::delete(prefixTable('sharekeys_files'), 'object_id IN %li', $removedIds);
        DB::delete(prefixTable('files'), 'id_item = %i AND confirmed = 1 AND id IN %li', $itemId, $removedIds);
        if (DB::affectedRows() !== count($removed)) {
            throw new RuntimeException('Unable to remove the selected attachments');
        }
    }
    return $removed;
}

/**
 * Apply the attachment portion of an authorized item save.
 *
 * A replay of already removed IDs is harmless. Only confirmed files of this
 * item can be removed, and only the session's own uploads can be confirmed.
 *
 * @param int[] $removeIds Confirmed file IDs submitted by the editor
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
        $removed = removeConfirmedItemAttachments($itemId, $removeIds);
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
 *
 * @param string $storedName File token stored in the database
 * @param string $uploadDirectory Configured directory for encrypted attachments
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
            // Copies and pending uploads can still point at the same legacy or encoded blob.
            try {
                if (DB::queryFirstField(
                    'SELECT 1 FROM ' . prefixTable('files') . ' WHERE file IN %ls LIMIT 1',
                    [$name, base64_encode($name), rtrim(base64_encode($name), '=')]
                ) !== null) {
                    return;
                }
            } catch (Throwable $e) {
                error_log('TEAMPASS could not verify attachment references after removal');
                return;
            }
            $deferred = $path . '_delete.attachment';
            if (!@unlink($path) && (file_exists($deferred) || is_link($deferred) || !@rename($path, $deferred))) {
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
 * Maintenance supplies an age cutoff instead of the uploader. Locking the
 * pending row serializes both paths with confirmation.
 */
function discardPendingItemAttachment(int $fileId, int $targetId, ?int $userId, string $uploadDirectory, ?int $olderThan = null): void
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

            $historyWhere = 'id_item = %i AND action = %s AND raison LIKE %s';
            $historyArgs = [$targetId, 'at_modification', 'at_add_file : %:' . $fileId];
            if ($userId !== null) {
                $historyWhere .= ' AND id_user = %i';
                $historyArgs[] = $userId;
            }
            if ($olderThan !== null) {
                // New-item uploads have no history yet. The encrypted file gives their age.
                $loggedAt = DB::queryFirstField(
                    'SELECT MAX(CAST(date AS UNSIGNED)) FROM ' . prefixTable('log_items') . ' WHERE ' . $historyWhere,
                    ...$historyArgs
                );
                clearstatcache(true, $path);
                $writtenAt = is_file($path) ? @filemtime($path) : false;
                $lastActivity = max((int) $loggedAt, (int) $writtenAt);
                if ($lastActivity <= 0 || $lastActivity >= $olderThan) {
                    DB::commit();
                    return;
                }
            }

            DB::delete(prefixTable('sharekeys_files'), 'object_id = %i', $fileId);
            DB::delete(prefixTable('log_items'), $historyWhere, ...$historyArgs);
            DB::delete(prefixTable('files'), 'id = %i', $fileId);
            if (is_file($path) && !@unlink($path)) {
                throw new RuntimeException('Could not remove pending attachment file');
            }
        }
        DB::commit();
    } catch (Throwable $e) {
        if (DB::transactionDepth() > 0) {
            DB::rollback();
        }
        throw $e;
    }
}

/**
 * Discard pending uploads older than the cutoff, without holding locks across files.
 */
function purgeAbandonedItemAttachments(string $uploadDirectory, int $olderThan): void
{
    $lastId = 0;
    do {
        $files = DB::query(
            'SELECT id, id_item FROM ' . prefixTable('files') . ' WHERE confirmed = 0 AND id > %i ORDER BY id LIMIT 100',
            $lastId
        );
        foreach ($files as $file) {
            $lastId = (int) $file['id'];
            try {
                discardPendingItemAttachment($lastId, (int) $file['id_item'], null, $uploadDirectory, $olderThan);
            } catch (Throwable $e) {
                error_log('TEAMPASS could not purge an abandoned attachment (' . get_class($e) . ')');
            }
        }
    } while (count($files) === 100);
}
