<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/**
 * The email and URL filters silently remove non-ASCII bytes. Reject new values
 * before filtering, but let clients send back an unchanged legacy address.
 * Web forms escape ampersands. Decode both sides once for comparison only,
 * keeping the stored bytes intact. The API requires an exact match.
 *
 * @return array{error: ?string, unchanged: array<string, string>}
 */
function checkItemAddressEncoding(array $input, array $stored = [], bool $fromWebForm = false): array
{
    $unchanged = [];
    foreach (['email' => 'item_email_ascii_required', 'url' => 'item_url_ascii_required'] as $field => $error) {
        $value = $input[$field] ?? '';
        if (is_string($value) && preg_match('/[^\x00-\x7F]/', $value) === 0) {
            continue;
        }
        $expected = $stored[$field] ?? null;
        if ($fromWebForm && is_string($value) && is_string($expected)) {
            $value = htmlspecialchars_decode($value);
            $expected = htmlspecialchars_decode($expected);
        }
        if (!is_string($value) || $value !== $expected) {
            return ['error' => $error, 'unchanged' => []];
        }
        $unchanged[$field] = $stored[$field];
    }

    return ['error' => null, 'unchanged' => $unchanged];
}
