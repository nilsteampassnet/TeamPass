#!/usr/bin/env php
<?php
/**
 * build_fonts.php
 *
 * @category    Library
 * @package     PdfFont
 * @author      Nicola Asuni <info@tecnick.com>
 * @copyright   2011-2026 Nicola Asuni - Tecnick.com LTD
 * @license     https://www.gnu.org/copyleft/lesser.html GNU-LGPL v3 (see LICENSE)
 * @link        https://github.com/tecnickcom/tc-lib-pdf-font
 *
 * This file is part of tc-lib-pdf-font software library.
 *
 * Command-line tool to download the font sources and convert them into target/fonts.
 * Installs the library dependencies when no Composer autoloader is found.
 * Clears target/fonts before the conversion.
 * Does nothing when target/fonts holds a complete build made from the same converter and sources.
 * It does not require make or a POSIX shell.
 *
 * Usage:
 *     php util/build_fonts.php [--force]
 *
 * Options:
 *     --force    rebuild the fonts even when they are up to date
 *
 * Exit codes:
 *     0     success, or fonts already up to date
 *     1     not run from the command line
 *     7     unable to remove target/fonts
 *     8     composer install failed
 *     other exit code of bulk_convert.php
 */

if (\php_sapi_name() != 'cli') {
    \fwrite(STDERR, 'You need to run this command from console.'."\n");
    exit(1);
}

/**
 * Run a command, streaming its output, and return the exit code.
 * An array command is executed without a shell.
 *
 * @param array<int, string>|string $cmd Command to execute.
 * @param string                    $cwd Working directory.
 */
function runCommand(array|string $cmd, string $cwd): int
{
    $proc = \proc_open($cmd, array(0 => STDIN, 1 => STDOUT, 2 => STDERR), $pipes, $cwd);
    if ($proc === false) {
        return 127;
    }
    $code = \proc_close($proc);
    return ($code < 0) ? 1 : $code;
}

/**
 * Run "composer install --no-dev" in the specified directory.
 * Uses the Composer binary set in the COMPOSER_BINARY environment variable when available.
 *
 * @param string $cwd Working directory.
 */
function composerInstall(string $cwd): int
{
    $args = array('install', '--no-dev', '--no-interaction');
    $bin = \getenv('COMPOSER_BINARY');
    if (\is_string($bin) && ($bin !== '') && \is_file($bin)) {
        return runCommand(\array_merge(array(PHP_BINARY, '-d', 'apc.enable_cli=0', $bin), $args), $cwd);
    }
    return runCommand('composer '.\implode(' ', $args), $cwd);
}

/**
 * Remove a symbolic link.
 *
 * @param string $path Link to remove.
 */
function removeLink(string $path): bool
{
    // Windows removes directory links with rmdir()
    if ((PHP_OS_FAMILY === 'Windows') && \is_dir($path)) {
        return \rmdir($path);
    }
    return \unlink($path);
}

/**
 * Recursively delete a directory.
 * Symbolic links are removed without deleting their targets.
 *
 * @param string $dir Directory to delete.
 */
function removeDir(string $dir): bool
{
    if (\is_link($dir)) {
        return removeLink($dir);
    }
    if (!\is_dir($dir)) {
        return true;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $path = $item->getPathname();
        if ($item->isLink()) {
            $removed = removeLink($path);
        } elseif ($item->isDir()) {
            $removed = \rmdir($path);
        } else {
            $removed = \unlink($path);
        }
        if (!$removed) {
            return false;
        }
    }
    // release the directory handle held by the iterator
    unset($items);
    return \rmdir($dir);
}

/**
 * Return the Composer vendor directory loaded by bulk_convert.php,
 * or an empty string when no Composer autoloader is found.
 */
function findVendorDir(): string
{
    foreach (
        array(
            \dirname(__DIR__).'/vendor',  // standalone repository checkout
            \dirname(__DIR__, 3),         // installed under <vendor-dir>/tecnickcom/tc-lib-pdf-font
        ) as $vendorDir
    ) {
        if (\is_file($vendorDir.'/autoload.php') && \is_file($vendorDir.'/composer/installed.json')) {
            return $vendorDir;
        }
    }
    return '';
}

/**
 * Return one "name version reference" line for each package required by composer.json,
 * as installed in the vendor directory, or false when installed.json cannot be read.
 * A required package that is not installed gets an empty version.
 *
 * @param string $pkgdir    Package root directory.
 * @param string $vendorDir Composer vendor directory.
 */
function installedDependencies(string $pkgdir, string $vendorDir): string|false
{
    $composer = \json_decode((string) @\file_get_contents($pkgdir.'/composer.json'), true);
    $installed = \json_decode((string) @\file_get_contents($vendorDir.'/composer/installed.json'), true);
    if (!\is_array($composer) || !\is_array($installed)) {
        return false;
    }
    // Composer 1 writes a plain list, Composer 2 a "packages" member
    $packages = \is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
    $versions = array();
    foreach ($packages as $package) {
        if (\is_array($package) && \is_string($package['name'] ?? null)) {
            $versions[$package['name']] = (string) ($package['version'] ?? '')
                .' '.(string) ($package['dist']['reference'] ?? $package['source']['reference'] ?? '');
        }
    }
    $lines = '';
    $require = \is_array($composer['require'] ?? null) ? \array_keys($composer['require']) : array();
    \sort($require, SORT_STRING);
    foreach ($require as $name) {
        if (\str_contains((string) $name, '/')) {
            $lines .= $name.' '.($versions[$name] ?? '')."\n";
        }
    }
    return $lines;
}

/**
 * List the files below a directory, sorted, as paths relative to it with "/" separators.
 * Returns an empty list when the directory does not exist.
 *
 * @param string $dir Directory to scan.
 *
 * @return array<int, string>
 */
function listFiles(string $dir): array
{
    if (!\is_dir($dir)) {
        return array();
    }
    $files = array();
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    $len = \strlen($dir) + 1;
    foreach ($items as $item) {
        if ($item->isFile()) {
            $files[] = \str_replace('\\', '/', \substr($item->getPathname(), $len));
        }
    }
    \sort($files, SORT_STRING);
    return $files;
}

/**
 * Return the SHA-256 hash of the inputs that determine the generated fonts:
 * the library sources, the conversion scripts with their dependency list,
 * the installed versions of the required packages and the iconv and mbstring availability.
 * Returns an empty string when no Composer autoloader is found or an input cannot be read.
 *
 * @param string $pkgdir Package root directory.
 */
function buildFingerprint(string $pkgdir): string
{
    $vendorDir = findVendorDir();
    $deps = ($vendorDir === '') ? false : installedDependencies($pkgdir, $vendorDir);
    if ($deps === false) {
        return '';
    }
    $paths = array('composer.json', 'util/composer.json', 'util/bulk_convert.php', 'util/convert.php', 'util/otf2ttf.ff');
    foreach (listFiles($pkgdir.'/src') as $file) {
        $paths[] = 'src/'.$file;
    }
    $ctx = \hash_init('sha256');
    \hash_update($ctx, $deps);
    \hash_update($ctx, 'iconv='.(int) \function_exists('iconv').' mbstring='.(int) \function_exists('mb_convert_encoding')."\n");
    foreach ($paths as $path) {
        $data = \is_file($pkgdir.'/'.$path) ? \file_get_contents($pkgdir.'/'.$path) : '';
        if ($data === false) {
            return '';
        }
        \hash_update($ctx, $path."\0".\strlen($data)."\0".$data);
    }
    return \hash_final($ctx);
}

/**
 * Map each generated font file to its size, excluding the build information file.
 *
 * @param string $fontdir Font output directory.
 * @param string $info    Build information file name.
 *
 * @return array<string, int>
 */
function fontFileSizes(string $fontdir, string $info): array
{
    $sizes = array();
    foreach (listFiles($fontdir) as $file) {
        if ($file !== $info) {
            $sizes[$file] = (int) \filesize($fontdir.'/'.$file);
        }
    }
    return $sizes;
}

/**
 * Check whether the font directory holds a complete build made with the given fingerprint:
 * the build information file matches and every file it lists exists with the recorded size.
 *
 * @param string $fontdir     Font output directory.
 * @param string $info        Build information file name.
 * @param string $fingerprint Current build fingerprint.
 */
function isBuildCurrent(string $fontdir, string $info, string $fingerprint): bool
{
    if (($fingerprint === '') || !\is_file($fontdir.'/'.$info)) {
        return false;
    }
    $data = \json_decode((string) \file_get_contents($fontdir.'/'.$info), true);
    if (
        !\is_array($data)
        || (($data['fingerprint'] ?? null) !== $fingerprint)
        || !\is_array($data['files'] ?? null)
        || ($data['files'] === array())
    ) {
        return false;
    }
    foreach ($data['files'] as $file => $size) {
        $path = $fontdir.'/'.$file;
        if (!\is_file($path) || (\filesize($path) !== $size)) {
            return false;
        }
    }
    return true;
}

$pkgdir = \dirname(__DIR__);
$fontdir = $pkgdir.'/target/fonts';
$buildinfo = '.buildinfo.json';
$opts = \getopt('', array('force'));
$force = \is_array($opts) && \array_key_exists('force', $opts);
$fingerprint = buildFingerprint($pkgdir);

if (!$force && isBuildCurrent($fontdir, $buildinfo, $fingerprint)) {
    \fwrite(STDOUT, '>>> Fonts are up to date in '.$fontdir.' (use --force to rebuild)'."\n");
    exit(0);
}

if (findVendorDir() === '') {
    \fwrite(STDOUT, '>>> Installing the library dependencies'."\n");
    if (composerInstall($pkgdir) !== 0) {
        \fwrite(STDERR, 'ERROR: composer install failed in '.$pkgdir."\n\n");
        exit(8);
    }
}

\fwrite(STDOUT, '>>> Downloading the font sources'."\n");
if (composerInstall(__DIR__) !== 0) {
    \fwrite(STDERR, 'ERROR: composer install failed in '.__DIR__."\n\n");
    exit(8);
}

\fwrite(STDOUT, '>>> Removing '.$fontdir."\n");
if (!removeDir($fontdir)) {
    \fwrite(STDERR, 'ERROR: Unable to remove '.$fontdir."\n\n");
    exit(7);
}

$code = runCommand(array(PHP_BINARY, 'bulk_convert.php'), __DIR__);
// the dependencies may have been installed above
$fingerprint = buildFingerprint($pkgdir);
if (($code !== 0) || ($fingerprint === '')) {
    exit($code);
}

$info = array('fingerprint' => $fingerprint, 'files' => fontFileSizes($fontdir, $buildinfo));
if (\file_put_contents($fontdir.'/'.$buildinfo, \json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n") === false) {
    \fwrite(STDERR, 'WARNING: Unable to write '.$fontdir.'/'.$buildinfo.', the fonts will be rebuilt on the next run'."\n");
}
exit(0);
