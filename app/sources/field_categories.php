<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 *
 * This file is part of TeamPass, distributed under the GNU General Public
 * License, version 3. See https://www.gnu.org/licenses/gpl-3.0.html.
 *
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

/** Validate IDs before using MeekroDB's integer placeholders. */
function fieldCategoryId(mixed $value): int
{
    if ((!is_string($value) && !is_int($value))
        || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
    ) {
        throw new InvalidArgumentException('Invalid category or folder ID');
    }

    return (int) $value;
}

/**
 * Normalize a selection to a set keyed by folder ID.
 *
 * @return array<int, int>
 */
function fieldCategoryFolderIds(mixed $values): array
{
    if (!is_array($values) || !array_is_list($values)) {
        throw new InvalidArgumentException('Invalid folder selection');
    }
    $ids = [];
    foreach ($values as $value) {
        $id = fieldCategoryId($value);
        $ids[$id] = $id;
    }

    return $ids;
}

/**
 * Walk the shared part of the tree once, even for overlapping selections.
 * Use parent links on the transaction's connection. NestedTree::getDescendants()
 * opens a separate connection and falls back to the full tree for an unknown ID.
 *
 * @param array<int, int> $selected
 * @param array<int, int> $removed
 * @return array<int, int>
 */
function fieldCategorySubfolders(array $selected, array $removed): array
{
    $children = [];
    foreach (DB::query(
        'SELECT id, parent_id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = 0'
    ) as $row) {
        $children[(int) $row['parent_id']][] = (int) $row['id'];
    }

    $pending = array_values($selected);
    while ($pending !== []) {
        $parent = array_pop($pending);
        foreach ($children[$parent] ?? [] as $child) {
            if (!isset($selected[$child])) {
                $selected[$child] = $child;
                $pending[] = $child;
            }
        }
    }

    // Deselecting a linked child removes just that link, not its whole subtree.
    return array_diff_key($selected, $removed);
}

/**
 * Save an administrator's category definition and its shared folder links atomically.
 * The editor may have been open while other folders were linked or recycled.
 */
function saveFieldCategory(array $input, bool $edit): string
{
    if (!is_string($input['label'] ?? null) || trim($input['label']) === '') {
        throw new InvalidArgumentException('Invalid category label');
    }
    $label = filter_var($input['label'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    $position = $input['position'] ?? 'top';
    if (!in_array($position, ['top', 'bottom'], true)) {
        $position = fieldCategoryId($position);
    }
    $id = $edit ? fieldCategoryId($input['categoryId'] ?? null) : 0;
    $selected = fieldCategoryFolderIds($input['folders'] ?? null);

    DB::startTransaction();
    try {
        // Ordering can change other categories too. Serialize edits before reading the links.
        $categories = array_map('intval', DB::queryFirstColumn(
            'SELECT id FROM ' . prefixTable('categories') . ' WHERE level = 0 ORDER BY id FOR UPDATE'
        ));
        if (($edit && !in_array($id, $categories, true))
            || (is_int($position) && !in_array($position, $categories, true))
        ) {
            throw new InvalidArgumentException('Unknown category');
        }

        $current = $edit ? fieldCategoryFolderIds(DB::queryFirstColumn(
            'SELECT DISTINCT f.id_folder FROM ' . prefixTable('categories_folders') . ' f
             INNER JOIN ' . prefixTable('nested_tree') . ' t ON t.id = f.id_folder
             WHERE f.id_category = %i AND t.personal_folder = 0',
            $id
        )) : [];
        // Older forms send the complete replacement list without a snapshot.
        $original = $edit && array_key_exists('originalFolders', $input)
            ? fieldCategoryFolderIds($input['originalFolders'])
            : $current;
        $removed = array_diff_key($original, $selected);
        $targets = match (array_key_exists('applyToSubfolders', $input) ? $input['applyToSubfolders'] : false) {
            false => $selected,
            true => fieldCategorySubfolders($selected, $removed),
            default => throw new InvalidArgumentException('Invalid subfolder option'),
        };
        $add = array_diff_key($targets, $current);
        $remove = array_intersect_key($removed, $current);
        $affected = $add + $remove;

        $check = $targets + $remove;
        if ($check !== []) {
            $shared = DB::queryFirstColumn(
                'SELECT id FROM ' . prefixTable('nested_tree') . '
                 WHERE personal_folder = 0 AND id IN %li ORDER BY id FOR UPDATE',
                array_values($check)
            );
            if (count($check) !== count($shared)) {
                throw new InvalidArgumentException('Invalid shared folder');
            }
        }

        if (!$edit) {
            DB::insert(prefixTable('categories'), [
                'parent_id' => 0, 'title' => $label, 'level' => 0, 'order' => 1,
            ]);
            $id = (int) DB::insertId();
        }
        DB::update(prefixTable('categories'), [
            'title' => $label,
            'order' => calculateOrder($id, $position),
        ], 'id = %i', $id);

        foreach (array_chunk($remove, 500) as $batch) {
            DB::delete(prefixTable('categories_folders'), 'id_category = %i AND id_folder IN %li', $id, $batch);
        }
        foreach (array_chunk($add, 500) as $batch) {
            DB::insert(prefixTable('categories_folders'), array_map(
                static fn (int $folder): array => ['id_category' => $id, 'id_folder' => $folder],
                $batch
            ));
        }

        // An empty list means ALL folders to the legacy refresh helper.
        if ($affected !== []) {
            handleFoldersCategories(array_values($affected));
        }
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }

    return $label;
}

/** Calculate the new display position and reorder existing categories. */
function calculateOrder($id, $position): int
{
    if ($position === 'top') {
        // Set this new category to the top
        $orderNewCategory = 1;
        $newOrder = 2;
    } elseif ($position === 'bottom') {
        // Set this new category to the bottom

        // Get number of categories
        DB::query(
            'SELECT id
            FROM '.prefixTable('categories').'
            WHERE level = %i',
            0
        );

        return DB::count() + 1;
    } else {
        // Get position of the selected category
        $data = DB::queryFirstRow(
            'SELECT c.order AS position
            FROM '.prefixTable('categories').' AS c
            WHERE id = %i',
            (int) $position
        );

        if (DB::count() > 0) {
            $orderNewCategory = intval($data['position']) - 1;

            // Manage case of top
            if ((int) $orderNewCategory === 0) {
                $orderNewCategory = 1;
                $newOrder = 2;
            } else {
                $newOrder = 1;
            }
        } else {
            $orderNewCategory = 1;
            $newOrder = 1;
        }
    }

    // Update all orders
    $rows = DB::query(
        'SELECT id, c.order AS position
        FROM '.prefixTable('categories').' AS c
        WHERE level = %i
        ORDER BY c.order ASC, c.title ASC',
        0
    );
    foreach ($rows as $record) {
        if ($record['id'] !== $id) {
            DB::update(
                prefixTable('categories'),
                [
                    'order' => $newOrder,
                ],
                'id = %i',
                $record['id']
            );
        }
        ++$newOrder;
    }

    // update for the new item
    return (int) $orderNewCategory;
}
