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
    /** A web tab or a different login of the same account is a separate editor. */
    private static function owns(array $lease, array $userData): bool
    {
        if (!isset($lease['api_session_id'], $lease['api_token_hash'], $userData['item_lease_hash'])
            || (int) $lease['user_id'] !== (int) $userData['id']
            || !hash_equals($lease['api_token_hash'], $userData['item_lease_hash'])) {
            return false;
        }
        return (bool) DB::queryFirstField(
            'SELECT 1 FROM %l WHERE id = %i AND user_id = %i AND jti = %s AND revoked_at IS NULL AND expires_at > %i',
            prefixTable('api_sessions'), $lease['api_session_id'], $userData['id'], $userData['jti'] ?? '', time()
        );
    }

    /** Hold the item guard through the last write. Never downgrade a stale token to an unreserved edit. */
    public static function blocksWrite(int $itemId, array $userData, ?int &$retryAfter = null): bool
    {
        $retryAfter = null;
        $active = activeEditionLocks('items_edition', 'item_id', $itemId);
        if (isset($userData['item_lease_hash'])) {
            // Waiting cannot make a missing, expired or foreign token valid.
            return count($active) !== 1 || !self::owns($active[0], $userData);
        }

        // All browser tabs must release the item. An API lease also ends with its session.
        $now = time();
        foreach ($active as $lease) {
            $remaining = getEditionLockHeartbeatTimeout() - abs($now - (int) $lease['timestamp']);
            if (isset($lease['session_expires_at'])) {
                $remaining = min($remaining, $lease['session_expires_at'] - $now);
            }
            $retryAfter = max(1, $retryAfter ?? 0, (int) $remaining);
        }
        return $active !== [];
    }

    /** Complete a successful save while the same guard still excludes another editor. */
    public static function finishWrite(int $itemId, int $folderId, array $userData): void
    {
        if (!isset($userData['item_lease_hash'])) {
            return;
        }
        $leaseId = (int) DB::queryFirstField(
            'SELECT increment_id FROM %l WHERE item_id = %i AND user_id = %i AND api_token_hash = %s',
            prefixTable('items_edition'), $itemId, $userData['id'], $userData['item_lease_hash']
        );
        if ($leaseId > 0) {
            stopApiItemLease($itemId, $leaseId, (int) $userData['id'], $folderId);
        }
    }

    /** Serialize acquisition, renewal and cancellation with web saves and other API calls. */
    public static function change(string $method, int $itemId, array $userData, array $settings): array
    {
        $userId = (int) $userData['id'];
        $guard = EditionLockGuard::acquire('items_edition', $itemId, 2);
        if ($guard === null) {
            return ['status' => 409, 'detail' => 'Another operation on this item is in progress.'];
        }
        DB::startTransaction();
        try {
            $item = DB::queryFirstRow(
                'SELECT id, id_tree, perso, revision FROM %l
                 WHERE id = %i AND inactif = 0 AND (deleted_at IS NULL OR deleted_at = 0) FOR UPDATE',
                prefixTable('items'), $itemId
            );
            $access = $item === null ? null : (new FolderAccessModel())->getLiveItemAccess($item, $userId, $settings);
            if (!$access || !$access['edit']) {
                // A failed renewal after revocation must not leave the old editor active.
                activeEditionLocks('items_edition', 'item_id', $itemId);
                DB::commit();
                return empty($access['read'])
                    ? ['status' => 404, 'detail' => 'Item not found.']
                    : ['status' => 403, 'detail' => 'The item cannot be edited.'];
            }
            $session = DB::queryFirstRow(
                'SELECT id, expires_at FROM %l WHERE user_id = %i AND jti = %s
                 AND revoked_at IS NULL AND expires_at > %i FOR UPDATE',
                prefixTable('api_sessions'), $userId, $userData['jti'] ?? '', time()
            );
            if ($session === null) {
                DB::rollback();
                return ['status' => 401, 'detail' => 'A current API session is required.'];
            }
            $active = activeEditionLocks('items_edition', 'item_id', $itemId);
            $folderId = (int) $item['id_tree'];
            $now = time();
            $response = ['revision' => (int) $item['revision'],
                'expires_at' => min((int) $session['expires_at'], $now + getEditionLockHeartbeatTimeout())];
            if ($method === 'POST' && $active === []) {
                $token = bin2hex(random_bytes(32));
                DB::delete(prefixTable('items_edition'), 'item_id = %i', $itemId);
                DB::insert(prefixTable('items_edition'), [
                    'item_id' => $itemId, 'user_id' => $userId, 'timestamp' => $now,
                    'api_session_id' => (int) $session['id'], 'api_token_hash' => hash('sha256', $token),
                ]);
                emitEditionLockEvent('started', $itemId, $folderId, (string) $userData['username'], $userId);
                $response['token'] = $token;
            } elseif ($method !== 'POST' && count($active) === 1 && self::owns($active[0], $userData)) {
                $leaseId = (int) $active[0]['increment_id'];
                if ($method === 'DELETE') {
                    stopApiItemLease($itemId, $leaseId, $userId, $folderId);
                    $response = ['released' => true];
                } else {
                    DB::update(prefixTable('items_edition'), ['timestamp' => $now], 'increment_id = %i', $leaseId);
                }
            } else {
                DB::commit();
                return ['status' => 423, 'detail' => self::locked()['error_message']];
            }
            DB::commit();
            return ['status' => 200, 'body' => $response];
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
    }

    /** Keep the error anonymous even when several editors hold a lease. */
    public static function locked(): array
    {
        return [
            'error' => true,
            'error_header' => 'HTTP/1.1 423 Locked',
            'error_message' => 'The item is reserved for editing or the supplied reservation is no longer valid.',
        ];
    }
}
