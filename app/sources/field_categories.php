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

require_once __DIR__ . '/field_category_tree.php';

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
 * @param array<int, int> $parents
 * @param array<int, int> $selected
 * @param array<int, int> $removed
 * @return array<int, int>
 */
function fieldCategorySubfolders(array $parents, array $selected, array $removed): array
{
    $children = [];
    foreach ($parents as $id => $parent) {
        $children[$parent][] = $id;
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
 * Both category editors accept rules only on explicitly selected folders.
 *
 * @return array{array<int, int>, array<int, int>|null} Selected folder IDs and optional rule roots, keyed by ID.
 */
function fieldCategorySelection(array $input): array
{
    $selected = fieldCategoryFolderIds($input['folders'] ?? null);
    // Missing means a pre-upgrade form. Never clear rules it could not display.
    $inherit = array_key_exists('inheritFolders', $input) ? fieldCategoryFolderIds($input['inheritFolders']) : null;
    if ($inherit !== null && array_diff_key($inherit, $selected) !== []) {
        throw new InvalidArgumentException('A rule requires an explicit folder link');
    }

    return [$selected, $inherit];
}

/**
 * Apply a link diff and its rules in the caller's transaction.
 *
 * @param int[] $add New links, including any one-time assignments
 * @param int[] $remove Links removed by the administrator
 * @param array<int, int> $selected Explicit selection keyed by folder ID
 * @param array<int, int>|null $inherit Enabled roots keyed by ID, or null for an older form
 */
function writeFieldCategoryLinks(int $id, array $add, array $remove, array $selected, ?array $inherit): void
{
    foreach (array_chunk($remove, 500) as $batch) {
        DB::delete(prefixTable('categories_folders'), 'id_category = %i AND id_folder IN %li', $id, $batch);
    }
    foreach (array_chunk($add, 500) as $batch) {
        DB::insert(prefixTable('categories_folders'), array_map(
            static fn (int $folder): array => ['id_category' => $id, 'id_folder' => $folder],
            $batch
        ));
    }

    // Change only the selected roots. Materialized links are ordinary assignments.
    if ($inherit !== null) {
        foreach ([0 => array_diff_key($selected, $inherit), 1 => $inherit] as $enabled => $folders) {
            foreach (array_chunk($folders, 500) as $batch) {
                DB::update(
                    prefixTable('categories_folders'),
                    ['inherit_subfolders' => $enabled],
                    'id_category = %i AND id_folder IN %li AND inherit_subfolders <> %i',
                    $id,
                    $batch,
                    $enabled
                );
            }
        }
    }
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
    [$selected, $inherit] = fieldCategorySelection($input);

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

        $parents = fieldCategorySharedParents();
        if (array_diff_key($selected, $parents) !== []) {
            throw new InvalidArgumentException('Invalid shared folder');
        }
        $current = $edit ? array_intersect_key(fieldCategoryFolderIds(DB::queryFirstColumn(
            'SELECT id_folder FROM ' . prefixTable('categories_folders') . ' WHERE id_category = %i',
            $id
        )), $parents) : [];
        // Older forms send the complete replacement list without a snapshot.
        $original = $edit && array_key_exists('originalFolders', $input)
            ? fieldCategoryFolderIds($input['originalFolders'])
            : $current;
        $removed = array_diff_key($original, $selected);
        $targets = match (array_key_exists('applyToSubfolders', $input) ? $input['applyToSubfolders'] : false) {
            false => $selected,
            true => fieldCategorySubfolders($parents, $selected, $removed),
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
        DB::update(prefixTable('categories'), ['title' => $label], 'id = %i', $id);
        placeFieldCategory($id, $position);

        writeFieldCategoryLinks($id, $add, $remove, $selected, $inherit);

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

/**
 * Put a category at the top, at the bottom or before another one, and number them all from 1.
 * A category placed before itself stays where it is.
 *
 * @param int|string $position 'top', 'bottom' or the ID of the category that follows
 */
function placeFieldCategory(int $id, int|string $position): void
{
    $orders = [];
    foreach (DB::query(
        'SELECT c.id, c.order AS position FROM ' . prefixTable('categories') . ' AS c WHERE c.level = 0 ORDER BY c.order ASC, c.id ASC'
    ) as $row) {
        $orders[(int) $row['id']] = (int) $row['position'];
    }

    $sorted = array_keys($orders);
    if ($position !== $id) {
        $sorted = array_values(array_diff($sorted, [$id]));
        $before = is_int($position) ? array_search($position, $sorted, true) : false;
        $index = $before !== false ? $before : ($position === 'top' ? 0 : count($sorted));
        array_splice($sorted, $index, 0, [$id]);
    }

    foreach ($sorted as $index => $category) {
        if ($orders[$category] !== $index + 1) {
            DB::update(prefixTable('categories'), ['order' => $index + 1], 'id = %i', $category);
        }
    }
}

/** Calculate the display position of a field. */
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
