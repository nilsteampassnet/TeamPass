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
 * Decides whether a page is served by the new interface (frontend/, built into public/dist/).
 * The interface is replaced page by page: each page has its own setting, off by default, and the
 * classic page always stays reachable.
 *
 * @file      ui_v2_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Interface asked for in the URL (index.php?ui=classic or index.php?ui=new).
 *
 * @param mixed $value Raw query parameter
 *
 * @return string 'classic', 'new', or '' when the parameter asks for nothing known
 */
function uiV2RequestedInterface(mixed $value): string
{
    return in_array($value, ['classic', 'new'], true) === true ? (string) $value : '';
}

/**
 * Tell whether the TEAMPASS_CLASSIC_UI constant of app/config/settings.php turns the new
 * interface off for the whole instance, whatever the settings say.
 *
 * @return bool
 */
function uiV2IsForcedClassic(): bool
{
    return defined('TEAMPASS_CLASSIC_UI') === true && (bool) constant('TEAMPASS_CLASSIC_UI') === true;
}

/**
 * Tell whether the built files of a page are present.
 *
 * @param string $page          Page name, also the name of its built files
 * @param string $distDirectory Absolute path of public/dist
 *
 * @return bool
 */
function uiV2IsBuilt(string $page, string $distDirectory): bool
{
    return is_file($distDirectory . '/' . $page . '.js') === true
        && is_file($distDirectory . '/' . $page . '.css') === true;
}

/**
 * Tell whether a page must be served by the new interface.
 *
 * @param string               $page          Page name (setting ui_v2_<page>)
 * @param array<string, mixed> $SETTINGS      TeamPass settings
 * @param bool                 $classicAsked  This visitor asked for the classic interface
 * @param bool                 $forcedClassic The instance is held on the classic interface
 * @param string               $distDirectory Absolute path of public/dist
 *
 * @return bool
 */
function uiV2PageIsEnabled(
    string $page,
    array $SETTINGS,
    bool $classicAsked,
    bool $forcedClassic,
    string $distDirectory
): bool {
    return (int) ($SETTINGS['ui_v2_' . $page] ?? 0) === 1
        && $classicAsked === false
        && $forcedClassic === false
        && uiV2IsBuilt($page, $distDirectory) === true;
}

/**
 * URL of a file of public/, versioned by its modification time: an upgrade never leaves a
 * browser with the previous build.
 *
 * @param string $relativePath    Path below public/
 * @param string $publicDirectory Absolute path of public
 *
 * @return string
 */
function uiV2AssetUrl(string $relativePath, string $publicDirectory): string
{
    return './' . $relativePath . '?v=' . (int) @filemtime($publicDirectory . '/' . $relativePath);
}
