<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * DB-free decisions on the custom fields limited to roles.
 *
 * @file      custom_field_visibility_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Tell whether a custom field is visible to a user holding the given roles.
 *
 * Mind the separators: user roles are ';'-joined, role_visibility is ','-joined.
 *
 * @param string $roleVisibility Column categories.role_visibility: 'all' or role ids
 * @param string $userRoles      Role ids of the user
 */
function customFieldIsVisibleToRoles(string $roleVisibility, string $userRoles): bool
{
    if ($roleVisibility === 'all') {
        return true;
    }

    return array_intersect(
        array_filter(explode(';', $userRoles)),
        array_filter(explode(',', $roleVisibility))
    ) !== [];
}

/**
 * Tell whether a history entry may be shown, given the fields the caller can see.
 *
 * An entry holds the title of the field, not its id: "at_field : <title> => <previous value>" or
 * "at_field : <title> : <value>". It is shown only when every field with this title is visible.
 * A title that no field has any more (field renamed or deleted) may be the one of a limited field:
 * it is hidden as soon as one field is not visible to the caller.
 *
 * @param string $reason Reason of the log entry, without its source marker
 * @param array<int, array{title: string, visible: bool}> $fields Existing fields
 */
function customFieldHistoryEntryIsVisible(string $reason, array $fields): bool
{
    if (preg_match('/^\s*at_field\s*:(.*)$/s', $reason, $entry) !== 1) {
        return true;
    }

    $hidden = array_filter($fields, static fn (array $field): bool => $field['visible'] === false);
    if ($hidden === []) {
        return true;
    }

    $text = trim($entry[1]);
    $titleMatches = static function (array $field) use ($text): bool {
        $title = trim($field['title']);

        return $text === $title
            || str_starts_with($text, $title . ' => ')
            || str_starts_with($text, $title . ' : ')
            // The previous value may be empty, and the entry is trimmed
            || $text === $title . ' =>'
            || $text === $title . ' :';
    };

    return array_filter($hidden, $titleMatches) === []
        && array_filter($fields, $titleMatches) !== [];
}
