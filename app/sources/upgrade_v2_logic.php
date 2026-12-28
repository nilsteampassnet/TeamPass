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
 * What the upgrade assistant of the new interface shows about an instance, without any database access.
 *
 * @file      upgrade_v2_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Lines of the progress: the steps of the manifest, grouped by version. An operation belongs to the
 * upgrade_run script it follows.
 *
 * @param array<int, array{string, string}> $manifest Ordered steps of upgrade_manifest.php
 *
 * @return list<array{name: string, size: int}>
 */
function upgradeV2Plan(array $manifest): array
{
    $groups = [];
    foreach ($manifest as [$file]) {
        if (preg_match('/^upgrade_run_(\d+\.\d+)(\.\d+)?/', $file, $version) === 1) {
            // One line for all the 3.0.x, another for the 3.1.x, then one for each release
            $name = 'Version ' . $version[1] . (version_compare($version[1], '3.2', '>=') ? $version[2] ?? '' : '');
            if ($groups === [] || $groups[count($groups) - 1]['name'] !== $name) {
                $groups[] = ['name' => $name, 'size' => 0];
            }
        } elseif ($groups === []) {
            $groups[] = ['name' => 'Preparation', 'size' => 0];
        }
        ++$groups[count($groups) - 1]['size'];
    }

    return $groups;
}

/**
 * What only concerns the instances of an old version.
 *
 * @param string|null $dbVersion Version recorded in the database, null when it could not be read
 *
 * @return array{codes: bool, utf8: bool} One-time codes sent to the users, conversion to UTF-8
 */
function upgradeV2Legacy(?string $dbVersion): array
{
    $isBefore = static fn (string $version): bool => $dbVersion !== null && $dbVersion !== '' && version_compare($dbVersion, $version, '<');

    return ['codes' => $isBefore('3.1'), 'utf8' => $isBefore('2.1.26')];
}
