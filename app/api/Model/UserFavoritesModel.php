<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/ItemSummaryModel.php';

/** Account preferences shared with the web client. All item reads use the summary scope. */
final class UserFavoritesModel
{
    /** Read this opt-in before PHP can collapse duplicate parameters into a single value. */
    public static function requested(string $query): bool
    {
        $found = false;
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            if (explode('[', $name, 2)[0] !== 'include_favorite') {
                continue;
            }
            if ($found || $name !== 'include_favorite' || urldecode($parts[1] ?? '') !== '1') {
                throw new ItemReadRefusal('Supply include_favorite=1 once.', 400);
            }
            $found = true;
        }
        return $found;
    }

    /** Decorate only rows already authorized for this response, using one indexed query. */
    public static function withFlags(array $rows, int $userId): array
    {
        $favorites = userFavoriteLookup($userId, array_column($rows, 'id'));
        foreach ($rows as $index => $row) {
            $rows[$index]['is_favorite'] = isset($favorites[$row['id']]);
        }
        return $rows;
    }

    /** Global policy only. Adding and listing also require current visibility of each item. */
    public static function allowed(array $user, array $settings): bool
    {
        return (int) ($settings['enable_favourites'] ?? 0) === 1
            && (int) ($user['is_admin'] ?? 1) === 0 && (int) ($user['allowed_to_read'] ?? 0) === 1;
    }

    /** Parse the original query so repeated keys and array syntax cannot select another item. */
    public static function parseQuery(string $raw, bool $listing): array
    {
        $params = [];
        $bounds = $listing ? ['limit' => [1, ItemSummaryModel::MAX_PAGE_SIZE], 'offset' => [0, PHP_INT_MAX]]
            : ['id' => [1, 2147483647]];
        foreach (explode('&', $raw) as $pair) {
            $parts = explode('=', $pair, 2);
            $field = urldecode($parts[0]);
            if ($pair === '' || $field === '_') {
                continue;
            }
            $value = urldecode($parts[1] ?? '');
            $number = (int) $value;
            if (!isset($bounds[$field]) || isset($params[$field]) || (string) $number !== $value
                || $number < $bounds[$field][0] || $number > $bounds[$field][1]) {
                throw new ItemReadRefusal('Invalid or repeated favorites parameter.', 400);
            }
            $params[$field] = $number;
        }
        if (!$listing && !isset($params['id'])) {
            throw new ItemReadRefusal('Item id is mandatory.', 400);
        }
        return $listing ? $params + ['limit' => 50, 'offset' => 0] : $params;
    }

    /** Read gates in the same snapshot as the grants, even when the settings cache is warm. */
    public static function authorize(array $user): array
    {
        ItemSummaryModel::checkSession($user);
        $settings = array_column(DB::query(
            'SELECT intitule, valeur FROM %b WHERE type = %s AND intitule IN %ls',
            prefixTable('misc'), 'admin', ['api', 'enable_favourites', 'enable_pf_feature', 'recovery_generation']
        ), 'valeur', 'intitule');
        if ((int) ($settings['api'] ?? 0) !== 1) {
            throw new ItemReadRefusal('API usage is not allowed.', 503);
        }
        if (!self::allowed($user, $settings)) {
            throw new ItemReadRefusal('Favorites are not available.', 403);
        }
        return $settings;
    }

    /** Compute the count, collection tag and requested slice from one authorized stream. */
    public function page(array $user, int $offset, int $limit): array
    {
        DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::startTransaction();
        try {
            $settings = self::authorize($user);
            $scope = ItemSummaryModel::readScope($user, $settings, true);
            $tag = hash_init('sha256', HASH_HMAC, getApiJwtSigningKey());
            hash_update($tag, 'favorites-v1:' . (int) $user['id'] . ':' . ($settings['recovery_generation'] ?? '') . "\n");
            $stream = DB::queryWalk(
                'SELECT i.id, i.id_tree, i.label, i.revision, UNIX_TIMESTAMP(f.created_at) AS added_at
                 FROM ' . prefixTable('users_favorites') . ' f
                 INNER JOIN ' . prefixTable('items') . ' i ON i.id = f.item_id
                 WHERE f.user_id = %i_user AND ' . $scope['sql'] . '
                 ORDER BY f.created_at DESC, f.increment_id DESC',
                $scope['params']
            );
            $total = 0;
            $rows = [];
            try {
                while ($row = $stream->next()) {
                    // FavoriteEntry and its collection tag are independent of item card fields.
                    $entry = [
                        'id' => (int) $row['id'],
                        'folder_id' => (int) $row['id_tree'],
                        'label' => storedTextSearchDecode((string) $row['label']),
                        'revision' => (int) $row['revision'],
                        'added_at' => $row['added_at'] === null ? null : (int) $row['added_at'],
                    ];
                    hash_update($tag, json_encode($entry, JSON_THROW_ON_ERROR) . "\n");
                    if ($total >= $offset && count($rows) < $limit) {
                        $rows[] = $entry;
                    }
                    ++$total;
                }
            } finally {
                $stream->free();
            }
            DB::commit();
            return ['rows' => $rows, 'total' => $total, 'tag' => hash_final($tag)];
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
    }

    /** Recheck even repeated additions. Deletion never reveals whether a row existed. */
    public function set(array $user, int $itemId, bool $add): void
    {
        $id = (int) $user['id'];
        $changed = mutateUserFavorites($id, static function () use ($user, $id, $itemId, $add): bool {
            $settings = self::authorize($user);
            if (!$add) {
                return removeUserFavorite($id, $itemId);
            }
            $scope = ItemSummaryModel::readScope($user, $settings, true);
            if (DB::queryFirstField(
                'SELECT i.id FROM ' . prefixTable('items') . ' i WHERE i.id = %i_item AND ' . $scope['sql'],
                ['item' => $itemId] + $scope['params']
            ) === null) {
                throw new ItemReadRefusal('Item not found.', 404);
            }
            return addUserFavorite($id, $itemId);
        });
        if ($changed === null) {
            ItemSummaryModel::checkSession($user);
            throw new ItemReadRefusal('Item read access denied.', 403);
        }
    }
}
