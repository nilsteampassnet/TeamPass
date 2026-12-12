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

/** List the unexpired leases for one object. */
function activeEditionLocks(string $table, string $objectColumn, int $objectId): array
{
    $now = time();
    $timeout = defined('EDITION_LOCK_HEARTBEAT_TIMEOUT') ? EDITION_LOCK_HEARTBEAT_TIMEOUT : 300;
    return DB::query(
        'SELECT increment_id, user_id, timestamp FROM %l WHERE %l = %i AND timestamp BETWEEN %i AND %i',
        prefixTable($table),
        $objectColumn,
        $objectId,
        $now - $timeout,
        $now + $timeout
    );
}

/** Match one active editor. Older requests can use their sole unambiguous lease. */
function findEditorLease(array $locks, int $userId, int $leaseId): ?int
{
    $owned = [];
    foreach ($locks as $lease) {
        if ((int) $lease['user_id'] === $userId) {
            $owned[] = (int) $lease['increment_id'];
        }
    }
    if ($leaseId !== 0) {
        return in_array($leaseId, $owned, true) ? $leaseId : null;
    }
    return count($owned) === 1 ? $owned[0] : null;
}

/** Release only the selected editor's lease. True means the object has become free. */
function releaseEditorLease(string $table, string $objectColumn, int $objectId, int $userId, int $leaseId): bool
{
    // A release from a page without a lease ID cannot identify its editor.
    if ($leaseId <= 0) {
        return false;
    }
    $active = activeEditionLocks($table, $objectColumn, $objectId);
    $leaseId = findEditorLease($active, $userId, $leaseId);
    if ($leaseId === null) {
        return false;
    }
    DB::delete(
        prefixTable($table),
        '%l = %i AND user_id = %i AND increment_id = %i',
        $objectColumn,
        $objectId,
        $userId,
        $leaseId
    );
    return DB::affectedRows() > 0 && count($active) === 1;
}

/** Renew an existing, unexpired lease. Null denotes a concurrent operation, not a lost lease. */
function renewEditionLock(string $table, string $objectColumn, int $objectId, int $userId, int $leaseId = 0): ?bool
{
    $guard = EditionLockGuard::acquire($table, $objectId);
    if ($guard === null) {
        return null;
    }

    $active = activeEditionLocks($table, $objectColumn, $objectId);
    foreach ($active as $lease) {
        if ((int) $lease['user_id'] !== $userId) {
            return false;
        }
    }
    $leaseId = findEditorLease($active, $userId, $leaseId);
    if ($leaseId === null) {
        return false;
    }
    // A renewal during the same second is still successful, even if MariaDB
    // reports zero changed rows.
    DB::update(prefixTable($table), ['timestamp' => time()], 'increment_id = %i', $leaseId);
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
