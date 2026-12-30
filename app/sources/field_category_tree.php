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

/**
 * Return only folders reachable from a shared root through shared parents.
 * Legacy descendants of personal folders can have personal_folder = 0.
 * Use parent links so that import batches work before NestedTree::rebuild().
 *
 * @param array|null $nodes Existing NestedTree result, when rendering the picker.
 * @return array<int, int> Shared folder ID to parent ID.
 */
function fieldCategorySharedParents(?array $nodes = null): array
{
    $nodes ??= DB::query('SELECT id, parent_id, personal_folder FROM ' . prefixTable('nested_tree'));
    $children = [];
    foreach ($nodes as $node) {
        $row = (array) $node;
        if ((int) $row['personal_folder'] === 0) {
            $children[(int) $row['parent_id']][] = (int) $row['id'];
        }
    }

    $parents = [];
    $pending = [0];
    while ($pending !== []) {
        $parent = array_pop($pending);
        foreach ($children[$parent] ?? [] as $id) {
            if ($id > 0) {
                $parents[$id] = $parent;
                $pending[] = $id;
            }
        }
    }

    return $parents;
}
