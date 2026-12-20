<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/../../sources/stored_text_search.php';

/** Client-safe refusal after a session or permission change. */
final class ItemReadRefusal extends RuntimeException
{
}

/** Navigation metadata only. Never hydrate an Item or load session keys on this path. */
final class ItemSummaryModel
{
    public const MAX_PAGE_SIZE = 500;

    /** Recheck the session and its issuing credential after a lock wait, without loading keys. */
    public static function checkSession(array $user): void
    {
        $id = (int) $user['id'];
        $row = DB::queryFirstRow(
            'SELECT s.key_tempo, u.admin, a.allowed_to_read
             FROM %b s INNER JOIN %b u ON u.id = s.user_id INNER JOIN %b a ON a.user_id = u.id
             WHERE s.jti = %s AND s.user_id = %i AND s.revoked_at IS NULL AND s.expires_at > %i
               AND u.disabled = 0 AND u.deleted_at IS NULL AND a.enabled = 1',
            prefixTable('api_sessions'), prefixTable('users'), prefixTable('api'),
            (string) ($user['jti'] ?? ''), $id, time()
        );
        if (!$row || empty($row['key_tempo']) || !hash_equals((string) $row['key_tempo'], (string) ($user['key_tempo'] ?? ''))
            || (int) ($user['exp'] ?? 0) <= time()
            || (isset($user['extension_token_id']) && !apiExtensionSessionSourceAllowed($id, (int) $user['extension_token_id']))
            || (isset($user['source_token_id']) && (!apiDeviceSessionSourceAllowed($id, (int) $user['source_token_id'], [])
                || (int) DB::queryFirstField('SELECT source_token_id FROM %b WHERE jti = %s AND user_id = %i',
                    prefixTable('api_sessions'), $user['jti'], $id) !== (int) $user['source_token_id']))) {
            throw new ItemReadRefusal('Invalid or expired API session.', 401);
        }
        if ((int) $row['admin'] === 1 || (int) $row['allowed_to_read'] !== 1) {
            throw new ItemReadRefusal('Item read access denied.', 403);
        }
    }

    /**
     * Parse the original query before PHP or Symfony can collapse duplicate filters.
     *
     * @return array{folders: int[], label: string, limit: int, offset: int}
     */
    public static function parseQuery(string $query): array
    {
        $params = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            // Ignore empty pairs and unrelated options such as a cache buster.
            // Array notation on a known filter must not silently widen the query.
            $field = explode('[', $name, 2)[0];
            if (!in_array($field, ['folders', 'label', 'limit', 'offset'], true)) {
                continue;
            }
            if ($field !== $name || !isset($parts[1]) || isset($params[$name]) || preg_match('/%(?![0-9a-f]{2})/i', $parts[1])) {
                throw new InvalidArgumentException('Supply each filter or pagination parameter once as a single value.');
            }
            $params[$name] = urldecode($parts[1]);
        }

        $folders = [];
        if (isset($params['folders'])) {
            $list = trim($params['folders'], ' ');
            if (str_starts_with($list, '[') && str_ends_with($list, ']')) {
                $list = substr($list, 1, -1);
            }
            foreach (explode(',', $list) as $value) {
                $id = self::integer(trim($value, ' '), 1, PHP_INT_MAX, 'folders');
                $folders[$id] = $id;
            }
        }
        $label = $params['label'] ?? '';
        if (isset($params['label']) && (!mb_check_encoding($label, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $label) || !preg_match('/\S/u', storedTextSearchFold($label)))) {
            throw new InvalidArgumentException('Expected a non-empty UTF-8 label.');
        }
        if ($folders === [] && $label === '') {
            throw new InvalidArgumentException('Provide folders or a label.');
        }
        return [
            'folders' => array_values($folders),
            'label' => $label,
            'limit' => self::integer($params['limit'] ?? '50', 1, self::MAX_PAGE_SIZE, 'limit'),
            'offset' => self::integer($params['offset'] ?? '0', 0, PHP_INT_MAX, 'offset'),
        ];
    }

    /**
     * Accept unsigned decimal digits without leading zeros, signs or whitespace.
     * A single zero is valid when the inclusive bounds allow it.
     *
     * @throws InvalidArgumentException For a non-canonical or out-of-range value.
     */
    private static function integer(string $value, int $min, int $max, string $field): int
    {
        $number = (int) $value;
        if ((string) $number !== $value || $number < $min || $number > $max) {
            throw new InvalidArgumentException('Invalid ' . $field . ' value.');
        }
        return $number;
    }

    /**
     * Read a single authorized stream. EXISTS keeps duplicate key rows out of both
     * the count and the page. A stored key is not proof that decryption will succeed.
     *
     * @param array{folders: int[], label: string, limit: int, offset: int} $query
     * @return array{rows: array, total: int}
     */
    public function getSummaries(array $userData, array $query, array $settings): array
    {
        $scope = self::readScope($userData, $settings);
        $sql = 'SELECT i.id, i.id_tree, i.label, i.revision, i.login, i.url, i.favicon_url, i.fa_icon,
                EXISTS (SELECT 1 FROM ' . prefixTable('items_otp') . ' AS o
                    WHERE o.item_id = i.id AND o.enabled = 1) AS has_otp
            FROM ' . prefixTable('items') . ' AS i
            WHERE ' . $scope['sql'];
        $params = $scope['params'];
        if ($query['folders'] !== []) {
            $sql .= ' AND i.id_tree IN %li_requested';
            $params['requested'] = $query['folders'];
        }

        // Keep the search text out of SQL logs. Match and sort on one decoded
        // storage layer, including numeric entities and mixed encodings.
        $page = storedTextSearchPage(
            DB::queryWalk($sql, $params),
            $query['label'] === '' ? [] : [$query['label']],
            ['label'],
            $query['offset'],
            $query['limit'],
            'storedTextSearchCompareRows',
            project: static fn (array $row): array => storedTextSearchSortRow($row, 'label')
        );
        return ['rows' => array_map(self::serializeListEntry(...), $page['rows']), 'total' => $page['total']];
    }

    /**
     * Resolve the complete visibility predicate once for an item metadata read (alias i).
     * A non-empty sharekey is a readiness check, never a grant.
     *
     * @return array{sql: string, params: array}
     */
    public static function readScope(array $userData, array $settings, bool $refreshCachedFolders = false): array
    {
        $access = new FolderAccessModel();
        $userId = (int) $userData['id'];
        $scope = $access->getLiveItemReadScope($userData, $settings, $refreshCachedFolders);
        return [
            'sql' => 'i.deleted_at IS NULL AND i.pw <> \'\'
                AND EXISTS (SELECT 1 FROM ' . prefixTable('sharekeys_items') . ' AS sk
                    WHERE sk.object_id = i.id AND sk.user_id = %i_user AND sk.share_key <> \'\')'
                . $scope['sql'] . $access->getItemRestrictionSqlConstraint('i', $userId, $refreshCachedFolders),
            'params' => ['user' => $userId] + $scope['params'],
        ];
    }

    /** Project the fields shared with the catalogue entries of ItemSummarySyncModel. */
    public static function serialize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'folder_id' => (int) $row['id_tree'],
            'label' => storedTextSearchDecode((string) $row['label']),
            'revision' => (int) $row['revision'],
        ];
    }

    /**
     * Project only the fields in the closed ItemListEntry schema. The catalogue does
     * not carry the additions: its fingerprints do not cover them.
     */
    public static function serializeListEntry(array $row): array
    {
        return self::serialize($row) + [
            'login' => storedTextSearchDecode((string) $row['login']),
            'url' => storedTextSearchDecode((string) $row['url']),
            'has_otp' => (int) $row['has_otp'],
            'favicon_url' => storedTextSearchDecode((string) $row['favicon_url']),
            'fa_icon' => storedTextSearchDecode((string) $row['fa_icon']),
        ];
    }
}
