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
 * ---
 * @file      attachment_filenames.php
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use Symfony\Component\HttpFoundation\HeaderUtils;

const ATTACHMENT_UTF8_NAME_PREFIX = 'b64-utf8_';

/**
 * Keep the final path component and remove control characters.
 */
function attachmentBasename(string $filename): string
{
    $filename = str_replace('\\', '/', $filename);
    $lastSlash = strrpos($filename, '/');
    if ($lastSlash !== false) {
        $filename = substr($filename, $lastSlash + 1);
    }

    return (string) preg_replace('/[\x00-\x1f\x7f]/', '', $filename);
}

/**
 * Store an unescaped UTF-8 name with an explicit format marker.
 */
function attachmentEncodeFilename(string $filename): string
{
    return ATTACHMENT_UTF8_NAME_PREFIX . base64_encode($filename);
}

/**
 * Read current names and the historical HTML-escaped, Base64-stem formats.
 */
function attachmentDecodeFilename(string $stored, string $knownExtension = ''): string
{
    if (str_starts_with($stored, ATTACHMENT_UTF8_NAME_PREFIX)) {
        $name = base64_decode(substr($stored, strlen(ATTACHMENT_UTF8_NAME_PREFIX)), true);
        return is_string($name) && $name !== '' && mb_check_encoding($name, 'UTF-8') ? $name : 'document';
    }

    $knownSuffix = $knownExtension === '' ? '' : '.' . $knownExtension;
    $dot = strrpos($stored, '.');
    if ($knownSuffix !== '' && !str_ends_with(strtolower($stored), strtolower($knownSuffix))) {
        $dot = false;
    }
    $stem = $dot === false ? $stored : substr($stored, 0, $dot);
    $extension = $dot === false ? $knownSuffix : substr($stored, $dot);
    $marked = str_starts_with($stem, 'b64:');
    if ($marked) {
        // The old unchunked uploader could append a collision counter to the Base64 stem.
        $stem = (string) preg_replace('/_[0-9]+\z/', '', substr($stem, 4));
    }
    $decoded = base64_decode($stem, true);
    if (is_string($decoded) && $decoded !== '' && mb_check_encoding($decoded, 'UTF-8')
        && ($marked || base64_encode($decoded) === $stem)) {
        $stem = $decoded;
    }

    return html_entity_decode($stem . $extension, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Build a filename header with UTF-8 support and a safe ASCII fallback.
 */
function attachmentContentDisposition(string $filename): string
{
    $filename = attachmentBasename($filename);
    if (trim($filename) === '' || $filename === '.' || $filename === '..' || !mb_check_encoding($filename, 'UTF-8')) {
        $filename = 'document';
    }
    $ascii = preg_match('/\A[\x20-\x7e]+\z/', $filename) === 1 && !str_contains($filename, '%');
    $extension = preg_match('/\.[a-zA-Z0-9]{1,10}\z/', $filename, $matches) === 1 ? $matches[0] : '';

    return HeaderUtils::makeDisposition('attachment', $filename, $ascii ? $filename : 'document' . $extension);
}
