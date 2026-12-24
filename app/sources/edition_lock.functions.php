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

/** Shared validity window for web and REST editors. */
function getEditionLockHeartbeatTimeout(): int
{
    return defined('EDITION_LOCK_HEARTBEAT_TIMEOUT') ? (int) EDITION_LOCK_HEARTBEAT_TIMEOUT : 300;
}

/** Release the specified API editor under the item mutex, including on logout. */
function stopApiItemLease(int $itemId, int $leaseId, int $userId, int $folderId): void
{
    DB::delete(prefixTable('items_edition'), 'increment_id = %i AND item_id = %i AND user_id = %i AND api_session_id IS NOT NULL',
        $leaseId, $itemId, $userId);
    if (DB::affectedRows() === 1 && $folderId > 0) {
        emitEditionLockEvent('stopped', $itemId, $folderId, '', $userId);
    }
}

/**
 * Release editors of revoked sessions only, optionally scoped to a login or issuing credential.
 * Leave transaction ownership to the caller. A busy editor is rechecked on its next access.
 */
function releaseApiSessionLeases(int $userId, ?int $sessionId = null, ?int $sourceTokenId = null): void
{
    try {
        $sql = 'SELECT e.increment_id, e.item_id FROM %l e
                JOIN %l s ON s.id = e.api_session_id AND s.user_id = e.user_id
                WHERE e.user_id = %i AND s.revoked_at IS NOT NULL';
        $params = [prefixTable('items_edition'), prefixTable('api_sessions'), $userId];
        if ($sessionId !== null) {
            $sql .= ' AND s.id = %i';
            $params[] = $sessionId;
        }
        if ($sourceTokenId !== null) {
            $sql .= ' AND s.source_token_id = %i';
            $params[] = $sourceTokenId;
        }
        $items = DB::query($sql . ' ORDER BY e.item_id', ...$params);
    } catch (Throwable) {
        error_log('TeamPass deferred API editor cleanup.');
        return;
    }

    foreach ($items as $item) {
        try {
            $itemId = (int) $item['item_id'];
            $guard = EditionLockGuard::acquire('items_edition', $itemId);
            if ($guard !== null) {
                $folderId = (int) DB::queryFirstField('SELECT id_tree FROM %l WHERE id = %i', prefixTable('items'), $itemId);
                stopApiItemLease($itemId, (int) $item['increment_id'], $userId, $folderId);
            }
        } catch (Throwable) {
            error_log('TeamPass deferred API editor cleanup.');
        } finally {
            unset($guard);
        }
    }
}

/** Recheck revocation and edit rights when another operation encounters an API lease. */
function apiItemLeaseSessionExpiry(array $lease): ?int
{
    $userId = (int) $lease['user_id'];
    $itemId = (int) $lease['item_id'];
    $item = DB::queryFirstRow('SELECT id, id_tree, perso FROM %l WHERE id = %i AND inactif = 0
        AND (deleted_at IS NULL OR deleted_at = 0)', prefixTable('items'), $itemId);
    $expiresAt = $item === null ? null : DB::queryFirstField(
        'SELECT s.expires_at FROM %l s JOIN %l a ON a.user_id = s.user_id
         WHERE s.id = %i AND s.user_id = %i AND s.revoked_at IS NULL AND s.expires_at > %i
         AND a.enabled = 1 AND a.allowed_to_update = 1',
        prefixTable('api_sessions'), prefixTable('api'), (int) $lease['api_session_id'], $userId, time()
    );
    if ($expiresAt !== null) {
        require_once __DIR__ . '/../api/Model/FolderAccessModel.php';
        $settings = (new \TeampassClasses\ConfigManager\ConfigManager())->getAllSettings();
        if ((int) ($settings['api'] ?? 0) === 1 && (new FolderAccessModel())->getLiveItemAccess($item, $userId, $settings)['edit']) {
            return (int) $expiresAt;
        }
    }
    stopApiItemLease($itemId, (int) $lease['increment_id'], $userId, (int) ($item['id_tree'] ?? 0));
    return null;
}

/** List unexpired leases under the object mutex. */
function activeEditionLocks(string $table, string $objectColumn, int $objectId): array
{
    $now = time();
    $timeout = getEditionLockHeartbeatTimeout();
    $leases = DB::query(
        'SELECT * FROM %l WHERE %l = %i AND timestamp BETWEEN %i AND %i',
        prefixTable($table),
        $objectColumn,
        $objectId,
        $now - $timeout,
        $now + $timeout
    );
    foreach ($leases as $index => $lease) {
        if (isset($lease['api_session_id'])) {
            $expiresAt = apiItemLeaseSessionExpiry($lease);
            if ($expiresAt === null) {
                unset($leases[$index]);
            } else {
                $leases[$index]['session_expires_at'] = $expiresAt;
            }
        }
    }
    return array_values($leases);
}

/** An API session cannot share a browser lease, even for the same account. */
function webEditorConflictDelay(array $active, int $userId): ?int
{
    foreach ($active as $lease) {
        if (isset($lease['api_session_id']) || (int) $lease['user_id'] !== $userId) {
            return max(0, getEditionLockHeartbeatTimeout() - abs(time() - (int) $lease['timestamp']));
        }
    }
    return null;
}

/** Check an ancillary web mutation under the same guard as the editor. */
function webEditorBlocked(int $itemId, int $userId): bool
{
    return webEditorConflictDelay(activeEditionLocks('items_edition', 'item_id', $itemId), $userId) !== null;
}

/** Match one active editor. Older requests can use their sole unambiguous lease. */
function findEditorLease(array $locks, int $userId, int $leaseId): ?int
{
    $owned = [];
    foreach ($locks as $lease) {
        if (!isset($lease['api_session_id']) && (int) $lease['user_id'] === $userId) {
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
