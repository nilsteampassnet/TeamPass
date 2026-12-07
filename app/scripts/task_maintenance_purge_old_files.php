<?php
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
 * @file      task_maintenance_purge_old_files.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;
use TeampassClasses\ConfigManager\ConfigManager;


// Load functions
require_once __DIR__.'/../sources/main.functions.php';
require_once __DIR__.'/../sources/backup.functions.php';
require_once __DIR__.'/../sources/attachment_pending_storage.php';

// init
loadClasses('DB');
$lang = new Language('english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
error_reporting(E_ERROR);
// increase the maximum amount of time a script is allowed to run
set_time_limit($SETTINGS['task_maximum_run_time']);

// --------------------------------- //

require_once __DIR__.'/background_tasks___functions.php';

// log start
$logID = doLog('ongoing', 'do_maintenance - purge-old-files', 1);

// Perform maintenance tasks
purgeTemporaryFiles();
purgeAbandonedItemAttachments((string) ($SETTINGS['path_to_upload_folder'] ?? ''), time() - 86400);

// log end
doLog('completed', '', 1, $logID);

/**
 * Purge old files in FILES and UPLOAD folders.
 *
 * @return void
 */
function purgeTemporaryFiles(): void
{
    global $SETTINGS;
    // Load expected files
    require_once __DIR__. '/../sources/main.functions.php';
    $SETTINGS = $SETTINGS ?? [];

    // $SETTINGS is set then read folder
    if (is_dir($SETTINGS['path_to_files_folder']) === true) {
        $dir = opendir($SETTINGS['path_to_files_folder']);
        if ($dir !== false) {
            //delete file FILES
            while (false !== ($f = readdir($dir))) {
                if ($f !== '.' && $f !== '..' && $f !== '.htaccess') {
                    if (tpBackupIsPersistentArchiveFilename($f)) {
                        continue;
                    }
                    $filePath = $SETTINGS['path_to_files_folder'] . '/' . $f;
                    if (file_exists($filePath) && ((time() - filectime($filePath)) > 604800)) {
                        fileDelete($filePath, $SETTINGS);
                    }
                }
            }

            //Close dir
            closedir($dir);
        }
    }

    //read folder  UPLOAD
    if (is_dir($SETTINGS['path_to_upload_folder']) === true) {
        $dir = opendir($SETTINGS['path_to_upload_folder']);

        if ($dir !== false) {
            //delete file
            while (false !== ($f = readdir($dir))) {
                if ($f !== '.' && $f !== '..') {
                    $path = $SETTINGS['path_to_upload_folder'] . '/' . $f;
                    if (strpos($f, '_delete.') > 0
                        || (str_ends_with($f, '.part') && is_file($path) && !is_link($path)
                            && filemtime($path) < time() - 18000)) {
                        fileDelete($path, $SETTINGS);
                    }
                }
            }
            //Close dir
            closedir($dir);
        }
    }

    try {
        itemAttachmentPurgeWebStaging((string) $SETTINGS['path_to_upload_folder'], time() - 18000);
    } catch (Throwable $e) {
        error_log('[TeamPass] Web attachment staging cleanup failed (' . get_class($e) . ')');
    }

    // Reconcile interrupted API attachment writes after their staging window.
    try {
        itemAttachmentPurgePending($SETTINGS, time() - 86400);
    } catch (Throwable $e) {
        error_log('[TeamPass] Item attachment reconciliation failed (' . get_class($e) . ')');
    }

    // Purge stale backup/externalized restore staging directories in system temp.
    // Nominal restore paths clean themselves; this catches interrupted CLI runs.
    if (function_exists('tpBackupPurgeOldTemporaryDirectories')) {
        tpBackupPurgeOldTemporaryDirectories((string) sys_get_temp_dir(), 86400);
        tpBackupPurgeSensitiveTemporaryFiles((string) sys_get_temp_dir(), 86400);
    }

    // Purge database dump fragments left by fatal errors or terminated PHP-FPM
    // requests. The helper preserves files newer than one day.
    if (function_exists('tpBackupPurgeStaleDatabasePartFiles')) {
        $scheduledDir = (string) ($SETTINGS['bck_scheduled_output_dir'] ?? tpBackupGetScheduledDefaultDir());
        if ($scheduledDir === '') {
            $scheduledDir = tpBackupGetScheduledDefaultDir();
        }
        $onTheFlyDir = defined('TEAMPASS_STORAGE')
            ? TEAMPASS_STORAGE . '/onthefly'
            : __DIR__ . '/../../storage/onthefly';
        $backupDirs = array_unique(array_filter(array(
            $scheduledDir,
            $onTheFlyDir,
            (string) ($SETTINGS['path_to_files_folder'] ?? ''),
        )));

        foreach ($backupDirs as $backupDir) {
            tpBackupPurgeStaleDatabasePartFiles((string) $backupDir, 86400);
        }
    }
}
