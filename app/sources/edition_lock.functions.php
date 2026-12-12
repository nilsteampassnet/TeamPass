<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Serialize lease changes and saves for one object on a shared SQL server. */
final class EditionLockGuard
{
    private function __construct(private string $name) {}

    /** Acquire the object lock on the request's database connection. */
    public static function acquire(string $table, int $objectId, int $waitSeconds = 0): ?self
    {
        $name = 'tp-edition-' . substr(hash('sha256', DB::getMDB()->dbName . ':' . prefixTable($table) . ':' . $objectId), 0, 48);
        return (int) DB::queryFirstField('SELECT GET_LOCK(%s, %i)', $name, $waitSeconds) === 1 ? new self($name) : null;
    }

    /** Release the connection-scoped mutex when its owning operation ends. */
    public function __destruct()
    {
        try {
            DB::queryFirstField('SELECT RELEASE_LOCK(%s)', $this->name);
        } catch (Throwable $exception) {
            error_log('TeamPass could not release an editing mutex.');
        }
    }
}

/** Read the item revision while holding the parent row for a related write. */
function lockItemEditionRevision(int $itemId): ?string
{
    $revision = DB::queryFirstField(
        'SELECT revision FROM %l WHERE id = %i AND deleted_at IS NULL FOR UPDATE',
        prefixTable('items'),
        $itemId
    );
    return $revision === null ? null : (string) $revision;
}

/** Renew an existing, unexpired lease. Null denotes a concurrent operation, not a lost lease. */
function renewEditionLock(string $table, string $objectColumn, int $objectId, int $userId): ?bool
{
    $guard = EditionLockGuard::acquire($table, $objectId);
    if ($guard === null) {
        return null;
    }

    $now = time();
    $timeout = defined('EDITION_LOCK_HEARTBEAT_TIMEOUT') ? EDITION_LOCK_HEARTBEAT_TIMEOUT : 300;
    $active = DB::query(
        'SELECT increment_id, user_id FROM %l WHERE %l = %i AND timestamp BETWEEN %i AND %i',
        prefixTable($table),
        $objectColumn,
        $objectId,
        $now - $timeout,
        $now + $timeout
    );
    $owned = [];
    foreach ($active as $lease) {
        if ((int) $lease['user_id'] !== $userId) {
            return false;
        }
        $owned[] = (int) $lease['increment_id'];
    }
    if ($owned === []) {
        return false;
    }
    // A renewal during the same second is still successful, even if MariaDB
    // reports zero changed rows.
    DB::query('UPDATE %l SET timestamp = %i WHERE increment_id IN %li', prefixTable($table), $now, $owned);
    return true;
}

/** Version the editable article snapshot, including links hidden from the editor. */
function kbEditionVersion(array $article, array $associatedItemIds): string
{
    sort($associatedItemIds, SORT_NUMERIC);
    return hash('sha256', serialize([
        (int) ($article['id'] ?? 0),
        (string) ($article['label'] ?? ''),
        (string) ($article['description'] ?? ''),
        (int) ($article['category_id'] ?? 0),
        (string) ($article['category'] ?? ''),
        (int) ($article['anyone_can_modify'] ?? 0),
        (int) ($article['allow_comments'] ?? 0),
        $associatedItemIds,
    ]));
}
