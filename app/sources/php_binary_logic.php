<?php

declare(strict_types=1);

/**
 * PHP program set by an administrator to run the background tasks (setting cli_php_binary_path).
 *
 * It ends in command lines and in the crontab, so only a plain path is accepted, and never a file
 * of the folders TeamPass writes in. Pure logic, no database: unit-tested by PhpBinaryLogicTest.
 */

/**
 * Tell whether a path may be run as the PHP command line program.
 *
 * @param string             $path    Path set by the administrator
 * @param array<int, string> $keptOut Folders it must not be in: TeamPass itself, the uploads
 *
 * @return bool
 */
function phpBinaryIsAcceptable(string $path, array $keptOut): bool
{
    if (preg_match('#^(/[A-Za-z0-9._+-]+)+$#D', $path) !== 1
        || preg_match('/^[a-z-]*php[0-9.]*(-cli)?$/D', basename($path)) !== 1
        || is_file($path) === false
        || is_executable($path) === false
    ) {
        return false;
    }
    $real = (string) realpath($path);
    if ($real === '' || str_contains(basename($real), 'fpm')) {
        return false;
    }
    foreach ($keptOut as $folder) {
        $folder = trim($folder) === '' ? false : realpath($folder);
        if ($folder !== false && $folder !== '/' && str_starts_with($real, rtrim($folder, '/') . '/')) {
            return false;
        }
    }

    return true;
}

/**
 * Folders where a PHP program is never looked for.
 *
 * @param array<string, mixed> $settings TeamPass settings
 * @param string               $root     Root of the installation
 *
 * @return array<int, string>
 */
function phpBinaryFoldersKeptOut(array $settings, string $root): array
{
    return [$root, (string) ($settings['path_to_files_folder'] ?? ''), (string) ($settings['path_to_upload_folder'] ?? '')];
}
