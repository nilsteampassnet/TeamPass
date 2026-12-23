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
 * @file      import_staging_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

// Hours after which the staged rows of an unfinished import or PDF export are purged.
const IMPORT_STAGING_LIFETIME_HOURS = 24;

/**
 * Encrypt a password with the instance key before it is staged in items_importations or export.
 *
 * Rows of an import or a PDF export the user leaves unfinished stay in the table until they are purged,
 * so the password must never be readable from the database or one of its backups.
 *
 * @param string $password Clear password read from the import file or from the exported item.
 *
 * @return string Ciphertext, or an empty string when there is no password.
 *
 * @throws RuntimeException When the password cannot be encrypted.
 */
function importStagedPasswordEncrypt(string $password): string
{
    if ($password === '') {
        return '';
    }

    $result = cryption($password, '', 'encrypt');
    if ($result['error'] !== false || $result['string'] === '') {
        throw new RuntimeException('The staged password could not be encrypted.');
    }

    return (string) $result['string'];
}

/**
 * Decrypt a password staged in items_importations or export.
 *
 * @param string $stagedPassword Value of the pwd (items_importations) or pw (export) column.
 *
 * @return string Clear password, or an empty string when there is no password.
 *
 * @throws RuntimeException When the value cannot be decrypted.
 */
function importStagedPasswordDecrypt(string $stagedPassword): string
{
    if ($stagedPassword === '') {
        return '';
    }

    $result = cryption($stagedPassword, '', 'decrypt');
    if ($result['error'] !== false) {
        throw new RuntimeException('The staged password could not be decrypted.');
    }

    return (string) $result['string'];
}

/**
 * Delete the staged rows of imports that were never finished.
 *
 * The age is computed by the database, which also sets created_at.
 *
 * @return int Number of deleted rows.
 */
function importStagingPurgeAbandoned(): int
{
    DB::query(
        'DELETE FROM ' . prefixTable('items_importations') . '
        WHERE created_at < NOW() - INTERVAL %i HOUR',
        IMPORT_STAGING_LIFETIME_HOURS
    );

    return (int) DB::affectedRows();
}

/**
 * Delete the staged rows of PDF exports that were never finished.
 *
 * The age is computed by the database, which also sets created_at.
 *
 * @return int Number of deleted rows.
 */
function exportStagingPurgeAbandoned(): int
{
    DB::query(
        'DELETE FROM ' . prefixTable('export') . '
        WHERE created_at < NOW() - INTERVAL %i HOUR',
        IMPORT_STAGING_LIFETIME_HOURS
    );

    return (int) DB::affectedRows();
}
