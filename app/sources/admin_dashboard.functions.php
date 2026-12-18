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
 * Database and filesystem reads of the administration dashboard.
 *
 * @file      admin_dashboard.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/admin_dashboard_logic.php';
require_once __DIR__ . '/backup.functions.php';
require_once __DIR__ . '/backup_capture.php';
require_once __DIR__ . '/restore_guard.php';

/**
 * Current maintenance state, read from the database rather than the settings cache:
 * backups and restores change it outside of the web application.
 *
 * @return array{enabled: bool, since: int, lock: string}
 */
function adminDashboardMaintenanceState(): array
{
    $row = DB::queryFirstRow(
        'SELECT valeur, updated_at FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s',
        'admin',
        'maintenance_mode'
    );
    $checksPending = (string) DB::queryFirstField(
        'SELECT valeur FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s',
        'admin',
        'recovery_pending_checks'
    ) === '1';
    $databaseBusy = DB::queryFirstField('SELECT IS_USED_LOCK(%s)', tpBackupDatabaseLockName()) !== null;

    return [
        'enabled' => (int) ($row['valeur'] ?? 0) === 1,
        'since' => (int) ($row['updated_at'] ?? 0),
        'lock' => adminDashboardMaintenanceLock(tpBackupRestoreIsInProgress(), $checksPending, $databaseBusy),
    ];
}

/**
 * Timestamp of the most recent backup, scheduled or on-the-fly, 0 when there is none.
 *
 * @return int
 */
function adminDashboardLastBackupTime(): int
{
    $storage = defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE : dirname(__DIR__, 2) . '/storage';
    $settings = [];
    foreach (DB::query(
        'SELECT intitule, valeur FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule IN %ls',
        'settings',
        ['bck_scheduled_output_dir', 'bck_scheduled_last_completed_at']
    ) as $row) {
        $settings[$row['intitule']] = (string) $row['valeur'];
    }

    $last = (int) ($settings['bck_scheduled_last_completed_at'] ?? 0);
    $scheduledDir = ($settings['bck_scheduled_output_dir'] ?? '') !== ''
        ? $settings['bck_scheduled_output_dir']
        : $storage . '/backups';

    foreach ([$scheduledDir, $storage . '/onthefly'] as $directory) {
        // GLOB_BRACE is missing on musl (Alpine images): one pattern per extension
        foreach (['sql', tpBackupGetPackageExtension()] as $extension) {
            foreach (glob(rtrim($directory, '/') . '/*.' . $extension) ?: [] as $file) {
                $last = max($last, (int) @filemtime($file));
            }
        }
    }

    return $last;
}
