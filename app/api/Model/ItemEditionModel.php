<?php

declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__ . '/../../sources/edition_lock.functions.php';

/** Apply editor ownership only after the caller has authorized the item. */
final class ItemEditionModel
{
    /** The caller holds the item guard through the last write. A web tab owns its own lease. */
    public static function blocksWrite(int $itemId): bool
    {
        return activeEditionLocks('items_edition', 'item_id', $itemId) !== [];
    }

    /** Keep the error anonymous even when several editors hold a lease. */
    public static function locked(): array
    {
        return [
            'error' => true,
            'error_header' => 'HTTP/1.1 423 Locked',
            'error_message' => 'The item is reserved for editing.',
        ];
    }
}
