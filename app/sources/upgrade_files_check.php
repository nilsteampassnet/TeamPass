<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * @file      upgrade_files_check.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 *
 * Check, before an upgrade, that the deployed code is the one of the release.
 * Must stay independent of app/config/include.php: an outdated copy of that file
 * is one of the things it has to detect.
 */

require_once __DIR__ . '/file_integrity.functions.php';

/**
 * Compare the PHP files of app/ and public/ with app/files_reference.txt.
 *
 * Other files are ignored: administrators legitimately adapt some of them
 * (.htaccess), and Composer rewrites its own autoloader files.
 *
 * @param string $root TeamPass root directory
 *
 * @return array{available: bool, missing: list<string>, modified: list<string>}
 *         available is false when the reference file cannot be read.
 */
function tpUpgradeFilesCheck(string $root): array
{
    $result = ['available' => true, 'missing' => [], 'modified' => []];
    try {
        $reference = tpFileIntegrityParseReference($root . '/app/files_reference.txt');
    } catch (RuntimeException) {
        $result['available'] = false;

        return $result;
    }

    foreach ($reference['files'] as $path => $expected) {
        if (preg_match('#^(app|public)/.+\.php$#', $path) !== 1
            || str_starts_with($path, 'app/vendor/composer/')
            || tpFileIntegrityIsExcluded($path)
        ) {
            continue;
        }

        $file = $root . '/' . $path;
        if (is_file($file) === false) {
            $result['missing'][] = $path;
        } elseif (@hash_file($expected['algorithm'], $file) !== $expected['hash']) {
            $result['modified'][] = $path;
        }
    }

    return $result;
}

/**
 * Describe the differences, one line per file.
 *
 * @param array{available: bool, missing: list<string>, modified: list<string>} $check Result of tpUpgradeFilesCheck()
 * @param int                                                                   $limit Most lines to list
 *
 * @return list<string> Empty when the files match or could not be checked
 */
function tpUpgradeFilesCheckLines(array $check, int $limit = 20): array
{
    $lines = [];
    foreach (['missing', 'modified'] as $reason) {
        foreach ($check[$reason] as $path) {
            $lines[] = $reason . ': ' . $path;
        }
    }
    if (count($lines) > $limit) {
        $hidden = count($lines) - $limit;
        $lines = array_slice($lines, 0, $limit);
        $lines[] = '... and ' . $hidden . ' more';
    }

    return $lines;
}
