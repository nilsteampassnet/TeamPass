<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use TeampassClasses\NestedTree\NestedTree;

/**
 * Personal root folder of a user: a personal folder at the root of the tree whose title is exactly
 * the user id. Every lookup goes through here. A folder of that title anywhere else belongs to the
 * owner of the tree holding it, and the title is compared again in PHP because the database
 * collation also matches full-width digits and invisible characters.
 *
 * @param int $userId
 * @return int Folder id, 0 when the user has none
 */
function personalRootFolderId(int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }

    $rows = DB::query(
        'SELECT id, title
        FROM ' . prefixTable('nested_tree') . '
        WHERE title = %s AND personal_folder = %i AND parent_id = %i
        ORDER BY id ASC',
        (string) $userId,
        1,
        0
    );
    foreach ($rows as $row) {
        if ((string) $row['title'] === (string) $userId) {
            return (int) $row['id'];
        }
    }

    return 0;
}

/**
 * Whether a folder title only holds a number, which is reserved to the personal root folders.
 *
 * Digits of any script count, and the characters the database collation ignores are left out: such
 * a title equals a user id for MySQL while is_numeric() refuses it.
 *
 * @param string $title
 * @return bool
 */
function folderTitleIsNumeric(string $title): bool
{
    if (is_numeric($title) === true) {
        return true;
    }

    // Controls, marks and separators, then the few Arabic and Japanese signs ignored as well.
    $visible = preg_replace(
        '/[\p{C}\p{M}\p{Z}\s\x{06DE}\x{FC5E}-\x{FC63}\x{FCF2}-\x{FCF4}\x{FE70}-\x{FE7F}\x{FF9E}\x{FF9F}]+/u',
        '',
        $title
    );

    return is_string($visible) === true && preg_match('/^\p{N}+$/u', $visible) === 1;
}

/**
 * Give back to their owner the personal items stored in a folder of somebody else's personal tree.
 *
 * Up to 3.2.5.2 a folder titled with the id of a user could be taken for the personal root of that
 * user, who then stored items in it. Only items that cannot belong to the owner of the tree are
 * touched: created by the user the folder is titled after, who holds a key on them while the owner
 * of the tree holds none. The folder moves as a whole when it holds nothing else, otherwise its
 * items go to the personal root of their creator. Nothing is left to do on a replay.
 *
 * @return array<int, array{user_id: int, tree_owner_id: int, folder_id: int, items: array<int>}>
 */
function restoreMisplacedPersonalItems(): array
{
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    $candidates = DB::query(
        'SELECT DISTINCT i.id, i.id_tree, l.id_user AS creator_id, root.title AS owner_id, folder.nleft, folder.nright
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS folder ON folder.id = i.id_tree
        INNER JOIN ' . prefixTable('nested_tree') . ' AS root
            ON root.personal_folder = 1 AND root.parent_id = 0
            AND folder.nleft > root.nleft AND folder.nright < root.nright
        INNER JOIN ' . prefixTable('log_items') . ' AS l ON l.id_item = i.id AND l.action = %s
        INNER JOIN ' . prefixTable('sharekeys_items') . ' AS sk
            ON sk.object_id = i.id AND sk.user_id = l.id_user AND sk.share_key != %s',
        'at_creation',
        ''
    );

    // Folder titled after the creator => its items
    $groups = [];
    foreach ($candidates as $row) {
        $creatorId = (int) $row['creator_id'];
        $ownerId = (int) $row['owner_id'];
        if ($ownerId <= 0 || (string) $ownerId !== (string) $row['owner_id'] || $creatorId === $ownerId) {
            continue;
        }
        // Same loose comparisons as the lookups that could pick the folder.
        $folder = DB::queryFirstRow(
            'SELECT id FROM ' . prefixTable('nested_tree') . '
            WHERE nleft <= %i AND nright >= %i AND parent_id != 0 AND personal_folder = 1
            AND (title = %s OR title = %i)
            ORDER BY nleft ASC LIMIT 1',
            (int) $row['nleft'],
            (int) $row['nright'],
            (string) $creatorId,
            $creatorId
        );
        if ($folder === null) {
            continue;
        }
        $ownerKey = DB::queryFirstRow(
            'SELECT increment_id FROM ' . prefixTable('sharekeys_items') . '
            WHERE object_id = %i AND user_id = %i AND share_key != %s LIMIT 1',
            (int) $row['id'],
            $ownerId,
            ''
        );
        if ($ownerKey !== null) {
            continue;
        }
        $key = $folder['id'] . '-' . $creatorId;
        $groups[$key]['folder_id'] = (int) $folder['id'];
        $groups[$key]['user_id'] = $creatorId;
        $groups[$key]['tree_owner_id'] = $ownerId;
        $groups[$key]['items'][(int) $row['id']] = (int) $row['id_tree'];
    }

    $restored = [];
    foreach ($groups as $group) {
        $folderIds = array_map('intval', $tree->getDescendants($group['folder_id'], true, false, true));
        $itemsInFolder = array_map('intval', DB::queryFirstColumn(
            'SELECT id FROM ' . prefixTable('items') . ' WHERE id_tree IN %li',
            $folderIds
        ));
        $moveFolder = array_diff($itemsInFolder, array_keys($group['items'])) === [];

        DB::startTransaction();
        try {
            $rootId = personalRootFolderId($group['user_id']);
            if ($rootId === 0) {
                DB::insert(prefixTable('nested_tree'), [
                    'parent_id' => 0,
                    'title' => (string) $group['user_id'],
                    'personal_folder' => 1,
                    'categories' => '',
                ]);
                $rootId = (int) DB::insertId();
            }
            if ($moveFolder === true) {
                DB::update(
                    prefixTable('nested_tree'),
                    ['parent_id' => $rootId, 'title' => 'Restored folder ' . $group['folder_id']],
                    'id = %i',
                    $group['folder_id']
                );
            } else {
                DB::update(
                    prefixTable('items'),
                    ['id_tree' => $rootId, 'perso' => 1],
                    'id IN %li',
                    array_keys($group['items'])
                );
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
        $tree->rebuild();

        foreach ($group['items'] as $itemId => $folderId) {
            if ($moveFolder === false) {
                bumpItemRevision($itemId, 'moved', $group['user_id'], $rootId, $folderId);
            }
            updateCacheTable('update_value', $itemId, $group['user_id']);
        }
        invalidateUserFolderCache([$group['user_id'], $group['tree_owner_id']]);

        $restored[] = [
            'user_id' => $group['user_id'],
            'tree_owner_id' => $group['tree_owner_id'],
            'folder_id' => $group['folder_id'],
            'items' => array_keys($group['items']),
        ];
    }

    return $restored;
}
