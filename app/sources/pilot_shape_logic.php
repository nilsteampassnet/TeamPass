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
 * What makes an instance look like the organisation it belongs to, without the database: what is checked before
 * a field, its order or an image is written (pilot_shape.functions.php).
 *
 * @file      pilot_shape_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/** Kinds of fields an item can have. */
const PILOT_FIELD_KINDS = ['text', 'textarea'];
/** Bytes and pixels of an image, at most. */
const PILOT_IMAGE_BYTES = 4194304;
const PILOT_IMAGE_PIXELS = 4096;
/** Formats of an image that can be read. It is always written again by TeamPass. */
const PILOT_IMAGE_TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

/**
 * A field as it is stored, from what the browser sent.
 *
 * @param array<string, mixed> $asked {name, kind, must, hidden, roles, nobody, pattern}
 * @param array<int, int>      $roles Roles that exist
 *
 * @return array{title: string, type: string, is_mandatory: int, masked: int, role_visibility: string, regex: string}|null
 *         null when something is not offered
 */
function pilotFieldAsked(array $asked, array $roles): ?array
{
    $name = is_string($asked['name'] ?? null) ? trim($asked['name']) : '';
    $pattern = is_string($asked['pattern'] ?? null) ? trim($asked['pattern']) : '';
    $seen = is_array($asked['roles'] ?? null) ? array_values(array_unique(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $asked['roles']))) : null;
    $title = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    // No role at all is what is left when the only one that saw it was deleted: it stays closed
    $list = $seen === [] ? (($asked['nobody'] ?? false) === true ? '' : 'all') : implode(',', $seen ?? []);
    $regex = htmlspecialchars($pattern, ENT_QUOTES, 'UTF-8');
    if ($title === '' || mb_strlen($title) > 255 || mb_strlen($regex) > 255 || $seen === null || array_diff($seen, $roles) !== [] || strlen($list) > 255
        || in_array($asked['kind'] ?? null, PILOT_FIELD_KINDS, true) === false
        || is_bool($asked['must'] ?? null) === false || is_bool($asked['hidden'] ?? null) === false
    ) {
        return null;
    }

    return [
        'title' => $title,
        'type' => $asked['kind'],
        'is_mandatory' => (int) $asked['must'],
        'masked' => (int) $asked['hidden'],
        'role_visibility' => $list,
        'regex' => $regex,
    ];
}

/**
 * Roles that see a field.
 *
 * @param string $stored Value of role_visibility
 *
 * @return array<int, int> Empty for everybody
 */
function pilotFieldRoles(string $stored): array
{
    return $stored === 'all' ? [] : array_values(array_filter(array_map('intval', explode(',', $stored))));
}

/**
 * Tell whether a list is the one stored, in another order.
 *
 * @param array<int, int> $asked  Ids from the browser
 * @param array<int, int> $stored Ids stored
 *
 * @return bool
 */
function pilotIsSameSet(array $asked, array $stored): bool
{
    sort($asked);
    sort($stored);

    return $asked === $stored;
}

/**
 * Extensions as the upload reads them: separated by commas, without a dot, a space or a capital.
 *
 * @param string $typed What was typed
 *
 * @return string|null null when one of them cannot be an extension
 */
function pilotExtensions(string $typed): ?string
{
    $list = array_map(static fn (string $one): string => ltrim(strtolower($one), '.'), preg_split('/[\s,;]+/', $typed, -1, PREG_SPLIT_NO_EMPTY) ?: []);

    return array_filter($list, static fn (string $one): bool => preg_match('/^[a-z0-9]{1,10}$/', $one) !== 1) === [] ? implode(',', array_unique($list)) : null;
}

/**
 * Tell why an image cannot be kept, before it is decoded.
 *
 * @param string $bytes Content of the file
 *
 * @return string Language key, '' when it can be kept
 */
function pilotImageRefusal(string $bytes): string
{
    if ($bytes === '' || strlen($bytes) > PILOT_IMAGE_BYTES) {
        return 'pilot_image_too_big';
    }
    $size = @getimagesizefromstring($bytes);
    if ($size === false || in_array($size[2], PILOT_IMAGE_TYPES, true) === false) {
        return 'pilot_image_unknown';
    }

    return max($size[0], $size[1]) > PILOT_IMAGE_PIXELS || min($size[0], $size[1]) < 1 ? 'pilot_image_too_big' : '';
}
