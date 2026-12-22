<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * This file is part of TeamPass, distributed under the GNU General Public
 * License version 3. See https://www.gnu.org/licenses/gpl-3.0.html.
 *
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

use TeampassClasses\ConfigManager\ConfigManager;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!isset($_SERVER['argv'])) {
    fwrite(STDERR, "Run PHP with -d register_argc_argv=1 to enable command-line arguments.\n");
    exit(2);
}
$options = array_slice($_SERVER['argv'], 1);
if ($options === ['--help'] || ($options !== [] && $options !== ['--apply'])) {
    fwrite(STDOUT, "Usage: php app/scripts/cleanup_orphaned_files.php [--apply]\n"
        . "Report old unreferenced attachments and avatars. Only --apply removes them.\n"
        . "Use only with dedicated storage. See docs/install/file-cleanup.md.\n");
    exit($options === ['--help'] ? 0 : 2);
}

$apply = $options === ['--apply'];
try {
    define('TEAMPASS_FUNCTIONS_ONLY', true);
    require_once __DIR__ . '/../sources/main.functions.php';
    require_once __DIR__ . '/../sources/orphaned_files.php';
    loadClasses('DB');
    $settings = new ConfigManager();
    $totals = cleanupOrphanedFiles(
        (string) $settings->getSetting('path_to_upload_folder'),
        TEAMPASS_ROOT . '/public/assets/avatars',
        $apply
    );
    echo json_encode(['mode' => $apply ? 'apply' : 'report'] + $totals, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($totals['errors'] === 0 ? 0 : 1);
} catch (Throwable $e) {
    error_log('TEAMPASS Error - orphaned file cleanup - ' . $e::class . ' - ' . $e->getMessage());
    fwrite(STDERR, "File cleanup stopped. Check storage, database availability and running backups or restores.\n");
    exit(1);
}
