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
 * @file      upgrade_scripts_manager.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

// This endpoint opens the session only once it knows a migration is not holding it.
define('TEAMPASS_UPGRADE_STATUS', true);
require_once __DIR__ . '/../sources/main.functions.php';
require_once TEAMPASS_ROOT . '/app/sources/upgrade_wizard.php';

try {
    UpgradeWizardCheckpoint::authorizeStatusProbe();
    $wizard = UpgradeWizardCheckpoint::connect();
    // A write acquires the session before the upgrade lock. Check the database first
    // so a long-running writer can be reported without opening its PHP session.
    if (!$wizard->acquire()) {
        echo '[{"state":"busy"}]';
        return;
    }
    UpgradeWizardCheckpoint::authorize();
    session_write_close();
    $state = $wizard->read();
    echo json_encode([$state === null ? ['state' => 'idle'] : $wizard->status($state)], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('TeamPass upgrade checkpoint read failed: ' . get_class($error) . ': ' . $error->getMessage());
    UpgradeWizardCheckpoint::stop(500, 'Could not read the upgrade checkpoint.');
}
