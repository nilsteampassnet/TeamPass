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
 * Decisions of the administration dashboard. No database access.
 *
 * @file      admin_dashboard_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Why maintenance mode cannot be lifted from the dashboard.
 *
 * @param bool $restorePending  A database restore holds the instance closed.
 * @param bool $checksPending   A recovered instance waits for its verifications.
 * @param bool $databaseBusy    A backup, restore or upgrade holds the database lock.
 *
 * @return string Empty when it can be lifted, otherwise 'restore', 'checks' or 'operation'.
 */
function adminDashboardMaintenanceLock(bool $restorePending, bool $checksPending, bool $databaseBusy): string
{
    if ($restorePending === true) {
        return 'restore';
    }
    if ($checksPending === true) {
        return 'checks';
    }

    return $databaseBusy === true ? 'operation' : '';
}

/**
 * Severity of the age of the most recent backup.
 *
 * @param int $lastBackupAt Timestamp of the last backup, 0 when there is none.
 * @param int $now          Current timestamp.
 *
 * @return array{status: string, days: int|null} Badge class and age in whole days.
 */
function adminDashboardBackupAge(int $lastBackupAt, int $now): array
{
    if ($lastBackupAt <= 0) {
        return ['status' => 'danger', 'days' => null];
    }

    $days = intdiv(max(0, $now - $lastBackupAt), 86400);

    return ['status' => $days <= 7 ? 'success' : 'warning', 'days' => $days];
}
