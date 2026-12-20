<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/ItemSummaryModel.php';
require_once __DIR__ . '/AccessScopeModel.php';
require_once __DIR__ . '/../../sources/item_summary_sync_logic.php';

/**
 * One outstanding page per catalogue. Presenting its successor acknowledges the
 * page. Retrying its input instead rebuilds it under current rights.
 */
final class ItemSummarySyncModel
{
    private const MAX_CATALOGUES = 16;

    // Include displayed metadata as well as the revision: a late or missed journal
    // write must not hide a move or rename. Keep no labels in the membership table.
    private const FINGERPRINT = "SHA2(CONCAT_WS(':', i.revision, COALESCE(i.revision_changed_at, -1), i.id_tree, i.label), 256)";
    private const COLUMNS = 'i.id, i.id_tree, i.label, i.revision, i.revision_changed_at, '
        . self::FINGERPRINT . ' AS fingerprint';

    /**
     * Serialize progress for a single catalogue and read its data in one short
     * consistent snapshot. Never hold a transaction between HTTP requests.
     */
    public function page(array $user, array $settings, ?string $cursor, int $limit, bool $scoped = false): array
    {
        DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::startTransaction();
        try {
            $page = $this->readPage($user, $settings, $cursor, $limit, $scoped);
            DB::commit();
            return $page;
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
    }

    /** Acquire the cursor lock before establishing the read snapshot. */
    private function readPage(array $user, array $settings, ?string $cursor, int $limit, bool $scoped): array
    {
        $userId = (int) $user['id'];
        $table = prefixTable('api_catalogues');
        $digest = $cursor === null ? null : hash('sha256', $cursor);
        if ($digest === null) {
            // Serialize new allocations for this account, including eviction of abandoned starts.
            DB::queryFirstField('SELECT id FROM %b WHERE id = %i FOR UPDATE', prefixTable('users'), $userId);
            $catalogue = null;
        } else {
            $catalogue = DB::queryFirstRow(
                'SELECT id, generation, touched_at, next_hash, pending_json, position_json
                 FROM %b WHERE user_id = %i AND (cursor_hash = %s OR next_hash = %s) FOR UPDATE',
                $table, $userId, $digest, $digest
            );
        }

        $access = new AccessScopeModel();
        $account = [];
        $key = '';
        if ($scoped) {
            $account = $access->checkSession($user);
            $key = $access->accountKey($userId);
        } else {
            $this->checkSession($user);
        }
        // The folder feature and recovery generation belong to the same snapshot
        // as the account and its grants, even when the settings cache is warm.
        $liveSettings = DB::query(
            'SELECT intitule, valeur FROM %b WHERE type = %s AND intitule IN %ls',
            prefixTable('misc'), 'admin', ['recovery_generation', 'enable_pf_feature', 'offline_sync_window_days', 'api']
        );
        $liveSettings = array_column($liveSettings, 'valeur', 'intitule');
        $settings['enable_pf_feature'] = $liveSettings['enable_pf_feature'] ?? 0;
        $generation = (string) ($liveSettings['recovery_generation'] ?? '');
        if ($scoped && (int) ($liveSettings['api'] ?? 0) !== 1) {
            throw new AccessScopeRefusal('API usage is not allowed.', 503);
        }
        $binding = $scoped ? accessScopeTag($key, 'generation', [$generation]) : null;
        $bounds = (new ItemModel())->getRevisionBounds();
        $now = time();
        if ($catalogue === null) {
            if ($cursor !== null) {
                return self::resetPage($scoped);
            }
            $id = $this->allocate($userId, $generation, $now);
            $position = [
                'initial' => true, 'after' => 0,
                'nonce' => bin2hex(random_bytes(16)),
                'ceiling' => (int) DB::queryFirstField('SELECT MAX(id) FROM %b', prefixTable('items')),
                'since' => $bounds['max'], 'through' => null,
            ];
            if ($scoped) {
                $position['binding'] = $binding;
                $position['membership'] = $position['nonce'];
            }
        } else {
            $id = (int) $catalogue['id'];
            $acknowledge = hash_equals($catalogue['next_hash'], (string) $digest);
            $state = json_decode($acknowledge ? $catalogue['pending_json'] : $catalogue['position_json'], true, 16, JSON_THROW_ON_ERROR);
            $position = $state['position'];
            $cutoff = offlineSyncPruneCutoff(offlineSyncResolveWindowDays($liveSettings['offline_sync_window_days'] ?? null), $now);
            if (($position['binding'] ?? null) !== $binding
                || itemSummarySyncExpired($position['since'], $bounds, $generation, $catalogue, $cutoff)) {
                return self::resetPage($scoped);
            }
            // A reset journal can already have grown past the old cursor. Check
            // the retained row before accepting an outstanding receipt. Pruning
            // exactly through the cursor remains a valid retention boundary.
            if ($scoped && $position['since'] > 0 && $position['since'] >= $bounds['min']
                && ($position['anchor'] ?? null) !== $this->journalAnchor($position['since'], $key)) {
                return self::resetPage(true);
            }
            if ($acknowledge) {
                $this->applyPage($id, $state['upserts'], $state['drops']);
            }
        }

        $scope = ItemSummaryModel::readScope($user, $settings, true);
        $scope['params']['catalogue'] = $id;
        $next = $position;
        [$rows, $drops, $more] = $this->scan($scope, $next, $bounds['max'], $limit);
        $changed = $upserts = [];
        foreach ($rows as $row) {
            $changed[] = ItemSummaryModel::serialize($row) + itemRevisionMetadataFromRow($row);
            $upserts[(int) $row['id']] = $row['fingerprint'];
        }

        $extra = [];
        if ($scoped) {
            if ($next['since'] > 0 && (!isset($next['anchor']) || $next['since'] !== $position['since'])) {
                $next['anchor'] = $this->journalAnchor($next['since'], $key);
            }
            $extra = [
                'removed' => accessScopeReferences($next, $changed, $rows, $drops, $key),
                'state' => null,
            ];
            // Publish tags only after checking both directions in the same snapshot.
            if (!$more) {
                $snapshot = $access->snapshot($user, $account, false, $key);
                $extra['state'] = accessScopeCompletion($next, $snapshot, $key);
            }
        }
        $pending = json_encode(['position' => $next, 'upserts' => $upserts, 'drops' => $drops], JSON_THROW_ON_ERROR);
        // The nonce keeps journal positions opaque. Identical retries return
        // the same successor. A changed offer invalidates the stale receipt.
        $successor = ($scoped ? 'ac1_' : 'sc1_') . hash('sha256', ($cursor ?? random_bytes(32)) . $pending);
        DB::update($table, [
            'touched_at' => $now, 'cursor_hash' => $digest, 'next_hash' => hash('sha256', $successor),
            'position_json' => json_encode(['position' => $position], JSON_THROW_ON_ERROR),
            'pending_json' => $pending,
        ], 'id = %i', $id);

        return [
            'mode' => $scoped ? 'scope' : 'summary', 'phase' => $position['initial'] ? 'initial' : 'delta',
            'cursor' => $successor, 'has_more' => $more, 'full_sync_required' => false,
            'changed' => $changed,
        ] + ($scoped ? $extra : ['removed' => array_map(static fn (int $id): array => ['id' => $id], $drops)]);
    }

    /** Bind a position to one immutable journal entry without persisting its contents. */
    private function journalAnchor(int $revision, string $key): string
    {
        $row = DB::queryFirstRow(
            'SELECT revision, item_id, folder_id, previous_folder_id, action, changed_by, changed_at
             FROM %b WHERE revision = %i', prefixTable('items_revisions'), $revision
        );
        return accessScopeTag($key, 'journal', [$row]);
    }

    /** Validate the current session reference without reading encrypted session material. */
    private function checkSession(array $user): void
    {
        $row = DB::queryFirstRow(
            'SELECT s.key_tempo, u.admin, a.allowed_to_read
             FROM %b s INNER JOIN %b u ON u.id = s.user_id INNER JOIN %b a ON a.user_id = u.id
             WHERE s.jti = %s AND s.user_id = %i AND s.revoked_at IS NULL AND s.expires_at >= %i
               AND u.disabled = 0 AND u.deleted_at IS NULL AND a.enabled = 1',
            prefixTable('api_sessions'), prefixTable('users'), prefixTable('api'),
            (string) ($user['jti'] ?? ''), (int) $user['id'], time()
        );
        if (!$row || empty($row['key_tempo']) || !hash_equals((string) $row['key_tempo'], (string) ($user['key_tempo'] ?? ''))) {
            throw new ItemSummarySyncRefusal('Invalid or expired API session.', 401);
        }
        if ((int) $row['admin'] === 1 || (int) $row['allowed_to_read'] !== 1) {
            throw new ItemSummarySyncRefusal('Item read access denied.', 403);
        }
    }

    /** Bound even abandoned first-page requests when the sync window is unlimited. */
    private function allocate(int $userId, string $generation, int $now): int
    {
        $table = prefixTable('api_catalogues');
        $ids = DB::queryFirstColumn('SELECT id FROM %b WHERE user_id = %i ORDER BY touched_at, id FOR UPDATE', $table, $userId);
        if (count($ids) >= self::MAX_CATALOGUES) {
            DB::delete($table, 'id = %i', (int) $ids[0]);
        }
        DB::insert($table, [
            'user_id' => $userId, 'generation' => $generation, 'touched_at' => $now,
            'next_hash' => '', 'position_json' => '{}', 'pending_json' => '{}',
        ]);
        return (int) DB::insertId();
    }

    /** Apply one receipt with at most two bulk statements. */
    private function applyPage(int $id, array $upserts, array $drops): void
    {
        $table = prefixTable('api_catalogue_items');
        if ($drops !== []) {
            DB::delete($table, 'catalogue_id = %i AND item_id IN %li', $id, $drops);
        }
        if ($upserts !== []) {
            $values = [];
            foreach ($upserts as $itemId => $fingerprint) {
                $values[] = ['catalogue_id' => $id, 'item_id' => $itemId, 'fingerprint' => $fingerprint];
            }
            DB::insertUpdate($table, $values, 'fingerprint = VALUES(fingerprint)');
        }
    }

    /** Never echo information about a missing, expired or foreign catalogue. */
    private static function resetPage(bool $scoped): array
    {
        return [
            'mode' => $scoped ? 'scope' : 'summary', 'phase' => 'initial', 'cursor' => null,
            'has_more' => false, 'full_sync_required' => true, 'changed' => [], 'removed' => [],
        ] + ($scoped ? ['state' => null] : []);
    }

    /**
     * Initial pages seek by immutable ID. Then drain a bounded journal interval
     * and reconcile membership, even if the interval is empty. Limit counts
     * journal rows before deduplication, or catalogue entries outside the journal.
     *
     * @return array Upserts, dropped item IDs and whether more work remains.
     * @phpstan-return array{array, list<int>, bool}
     */
    private function scan(array $scope, array &$position, int $max, int $limit): array
    {
        $items = prefixTable('items');
        $known = prefixTable('api_catalogue_items');
        $params = $scope['params'] + ['size' => $limit];
        $visible = $scope['sql'];
        if ($position['after'] !== null) {
            $rows = DB::query(
                'SELECT ' . self::COLUMNS . ' FROM ' . $items . ' i
                 WHERE i.id > %i_after AND i.id <= %i_ceiling AND ' . $visible . '
                 ORDER BY i.id LIMIT %i_size',
                $params + ['after' => $position['after'], 'ceiling' => $position['ceiling']]
            );
            $position['after'] = count($rows) === $limit ? (int) end($rows)['id'] : null;
            if ($rows !== []) {
                // Acknowledge the last initial page before checking for concurrent changes.
                return [$rows, [], true];
            }
        }

        $position['through'] ??= $max;
        if ($position['since'] < $position['through']) {
            // Only a known ID may survive a failed visibility join. A never-visible
            // item consumes no page slot, even if its folder is readable.
            $journal = DB::query(
                'SELECT r.revision AS journal_revision, r.item_id, k.fingerprint AS prior, ' . self::COLUMNS . '
                 FROM ' . prefixTable('items_revisions') . ' r
                 LEFT JOIN ' . $known . ' k ON k.catalogue_id = %i_catalogue AND k.item_id = r.item_id
                 LEFT JOIN ' . $items . ' i ON i.id = r.item_id AND ' . $visible . '
                 WHERE r.revision > %i_since AND r.revision <= %i_through
                   AND (k.item_id IS NOT NULL OR i.id IS NOT NULL)
                 ORDER BY r.revision LIMIT %i_size',
                $params + ['since' => $position['since'], 'through' => $position['through']]
            );
            if (count($journal) === $limit) {
                $position['since'] = (int) end($journal)['journal_revision'];
                $rows = $drops = [];
                // Each occurrence joins the same current item in this snapshot.
                // Keep its actual revision/date, even if newer than the journal page.
                foreach (array_column($journal, null, 'item_id') as $row) {
                    if ($row['id'] === null) {
                        $drops[] = (int) $row['item_id'];
                    } elseif ($row['prior'] !== $row['fingerprint']) {
                        $rows[] = $row;
                    }
                }
                return [$rows, $drops, true];
            }
            // The final partial interval is covered by the comparison below.
            $position['since'] = $position['through'];
        }

        // A broad grant or revocation can span many pages. Seek over the
        // acknowledged prefix, then verify the entire set once before completion
        // to catch concurrent changes behind either seek position.
        $dropping = $position['drop_after'] ?? 0;
        $adding = $position['add_after'] ?? 0;
        $params['dropAfter'] = $dropping;
        $params['addAfter'] = $adding;
        $drops = $adding > 0 ? [] : array_map('intval', DB::queryFirstColumn(
            'SELECT k.item_id FROM ' . $known . ' k
             LEFT JOIN ' . $items . ' i ON i.id = k.item_id AND ' . $visible . '
             WHERE k.catalogue_id = %i_catalogue AND k.item_id > %i_dropAfter AND i.id IS NULL
             ORDER BY k.item_id LIMIT %i_size',
            $params
        ));
        if (count($drops) === $limit) {
            $position['drop_after'] = end($drops);
            return [[], $drops, true];
        }
        $params['size'] -= count($drops);
        $rows = DB::query(
            'SELECT k.fingerprint AS prior, ' . self::COLUMNS . ' FROM ' . $items . ' i
             LEFT JOIN ' . $known . ' k ON k.catalogue_id = %i_catalogue AND k.item_id = i.id
             WHERE i.id > %i_addAfter AND ' . $visible . '
               AND (k.item_id IS NULL OR k.fingerprint <> CAST(' . self::FINGERPRINT . ' AS BINARY))
             ORDER BY i.id LIMIT %i_size',
            $params
        );
        if (count($rows) === $params['size']) {
            $position['add_after'] = (int) end($rows)['id'];
            return [$rows, $drops, true];
        }
        if ($adding > 0 || $dropping > 0) {
            unset($position['add_after'], $position['drop_after']);
            return [$rows, $drops, true];
        }
        $position['initial'] = false;
        $position['through'] = null;
        return [$rows, $drops, false];
    }
}

/** Client-safe refusal after a session or permission change. */
final class ItemSummarySyncRefusal extends RuntimeException
{
}
