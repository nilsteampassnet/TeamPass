<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * This file is part of TeamPass, distributed under the GNU General Public
 * License version 3. See https://www.gnu.org/licenses/gpl-3.0.html.
 *
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

require_once __DIR__ . '/attachment_pending_storage.php';

/** Recheck the account under lock in case it was restored after selection. */
function lockDeletedAccountForPurge(int $userId): bool
{
    return DB::queryFirstField(
        'SELECT id FROM ' . prefixTable('users') . ' WHERE id = %i AND deleted_at > 0 FOR UPDATE',
        $userId
    ) !== null;
}

/**
 * Detach confirmed files and drafts while the caller holds the parent item lock.
 * Return the storage tokens for cleanup only after the outer transaction commits.
 *
 * @return list<string>
 */
function purgeItemAttachmentRows(int $itemId): array
{
    $files = DB::query(
        'SELECT id, file FROM ' . prefixTable('files') . ' WHERE id_item = %i ORDER BY id FOR UPDATE',
        $itemId
    );
    if ($files === []) {
        return [];
    }

    $ids = array_column($files, 'id');
    DB::delete(prefixTable('sharekeys_files'), 'object_id IN %li', $ids);
    DB::delete(prefixTable('files'), 'id_item = %i AND id IN %li', $itemId, $ids);
    if (DB::affectedRows() !== count($files)) {
        throw new RuntimeException('Could not detach all item attachments');
    }

    return array_map('strval', array_column($files, 'file'));
}

/**
 * Remove a departing account's personal items inside the account purge transaction.
 *
 * @return list<string> Storage tokens to release after commit
 */
function purgePersonalFolderItems(int $folderId, int $actorId): array
{
    $tokens = [];
    $items = DB::queryFirstColumn(
        'SELECT id FROM ' . prefixTable('items') . ' WHERE id_tree = %i AND perso = 1 ORDER BY id FOR UPDATE',
        $folderId
    );
    foreach ($items as $itemId) {
        $itemId = (int) $itemId;
        if (bumpItemRevision($itemId, 'purged', $actorId, $folderId) <= 0) {
            throw new RuntimeException('Could not journal the personal item purge');
        }
        array_push($tokens, ...purgeItemAttachmentRows($itemId));
        DB::delete(prefixTable('items'), 'id = %i', $itemId);
        DB::delete(prefixTable('log_items'), 'id_item = %i', $itemId);
    }

    return $tokens;
}

/**
 * Release storage after commit. A surviving reference can use either historical
 * spelling, including a pending upload or an item still in the recycle bin.
 *
 * @param list<string> $tokens
 */
function cleanupPurgedItemAttachments(array $tokens, string $directory): void
{
    if (DB::transactionDepth() !== 0) {
        throw new LogicException('Attachment cleanup requires a committed purge');
    }
    foreach (array_unique($tokens) as $token) {
        try {
            $references = [];
            foreach ([$token, base64_decode($token, true)] as $name) {
                if (is_string($name) && preg_match('/\A[a-zA-Z0-9._=-]+\z/', $name) === 1) {
                    $encoded = base64_encode($name);
                    array_push($references, $name, $encoded, rtrim($encoded, '='));
                }
            }
            if ($references !== [] && DB::queryFirstField(
                'SELECT 1 FROM ' . prefixTable('files') . ' WHERE file IN %ls LIMIT 1',
                array_values(array_unique($references))
            ) === null) {
                deleteRemovedItemAttachmentFile($token, $directory);
            }
        } catch (Throwable $e) {
            error_log('TEAMPASS could not finish attachment cleanup after purge');
        }
    }
}
