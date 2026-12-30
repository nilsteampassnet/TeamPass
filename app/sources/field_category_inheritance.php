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

/**
 * Resolve opt-in rules for one folder creation or import batch.
 * Imports can create several generations before NestedTree::rebuild() runs.
 * Follow parent_id, never stale nested-set bounds or mere category membership.
 */
final class FieldCategoryInheritance
{
    /** @var array<int, array<int, int>> Active category IDs keyed by root, then category. */
    private array $rules = [];

    /** @var array<int, int> Shared folder ID to parent ID. */
    private array $parents = [];

    /** @var array<int, array<int, int>> Category IDs on parents used in this batch. */
    private array $links = [];

    /**
     * Load only active rules. Most installations initially have none.
     */
    public function __construct()
    {
        $rows = DB::query(
            'SELECT f.id_folder, f.id_category FROM ' . prefixTable('categories_folders') . ' f
             INNER JOIN ' . prefixTable('categories') . ' c ON c.id = f.id_category AND c.level = 0
             WHERE f.inherit_subfolders = 1'
        );
        foreach ($rows as $row) {
            $id = (int) $row['id_category'];
            $this->rules[(int) $row['id_folder']][$id] = $id;
        }
        if ($this->rules !== []) {
            $this->parents = fieldCategorySharedParents();
        }
    }

    /**
     * Read assignments for the authorized shared sources once per copy operation.
     *
     * @param int[] $sources
     * @return array<int, int[]> Category IDs indexed by source folder ID.
     */
    public function copySources(array $sources): array
    {
        if ($this->rules === []) {
            $this->parents = fieldCategorySharedParents();
        }
        $links = [];
        $shared = array_intersect($sources, array_keys($this->parents));
        foreach (array_chunk($shared, 500) as $batch) {
            $rows = DB::query(
                'SELECT id_folder, id_category FROM ' . prefixTable('categories_folders') . ' WHERE id_folder IN %li',
                $batch
            );
            foreach ($rows as $row) {
                $links[(int) $row['id_folder']][] = (int) $row['id_category'];
            }
        }

        return $links;
    }

    /**
     * Add the union of destination rules and categories copied from a source folder.
     * Call once per new shared folder, inside its creation transaction, after rights.
     *
     * @param array<int, int|string> $copied Category IDs, never source propagation flags.
     */
    public function assign(int $parentId, int $folderId, array $copied = []): void
    {
        $ids = [];
        foreach ($copied as $id) {
            $ids[(int) $id] = (int) $id;
        }
        if ($this->rules !== [] || $this->parents !== []) {
            if ($parentId !== 0 && !isset($this->parents[$parentId])) {
                return;
            }
            $this->parents[$folderId] = $parentId;
            $seen = [];
            $rules = [];
            $ancestor = $parentId;
            while ($ancestor !== 0 && isset($this->parents[$ancestor]) && !isset($seen[$ancestor])) {
                $seen[$ancestor] = true;
                $rules += $this->rules[$ancestor] ?? [];
                $ancestor = $this->parents[$ancestor];
            }
            if ($rules !== []) {
                // A rule higher up must not undo the exclusion of the direct parent.
                $this->links[$parentId] ??= array_column(DB::query(
                    'SELECT id_category FROM ' . prefixTable('categories_folders') . ' WHERE id_folder = %i',
                    $parentId
                ), 'id_category', 'id_category');
                $ids += array_intersect_key($rules, $this->links[$parentId]);
            }
            // A later row of the same import can use this folder as its parent.
            $this->links[$folderId] = $ids;
        }
        if ($ids === []) {
            return;
        }

        // Every inherited link uses the default (off). It must never become another rule.
        DB::insert(prefixTable('categories_folders'), array_map(
            static fn (int $id): array => ['id_folder' => $folderId, 'id_category' => $id],
            array_values($ids)
        ));
        handleFoldersCategories([$folderId]);
    }
}
