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
 * Only values from the stored row can be preserved this way.
 *
 * @return array{error: ?string, unchanged: array<string, string>}
 */
function checkItemAddressEncoding(array $input, array $stored = []): array
{
    $unchanged = [];
    foreach (['email' => 'item_email_ascii_required', 'url' => 'item_url_ascii_required'] as $field => $error) {
        $value = $input[$field] ?? '';
        if (is_string($value) && preg_match('/[^\x00-\x7F]/', $value) === 0) {
            continue;
        }
        if (!is_string($value) || $value !== ($stored[$field] ?? null)) {
            return ['error' => $error, 'unchanged' => []];
        }
        $unchanged[$field] = $stored[$field];
    }

    return ['error' => null, 'unchanged' => $unchanged];
}
