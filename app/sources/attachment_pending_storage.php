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
