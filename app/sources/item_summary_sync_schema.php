<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/**
 * Shared installer and upgrade definitions. A catalogue only records acknowledged
 * membership and a single outstanding page of IDs and fingerprints.
 *
 * @return string[] Parent table first.
 * @phpstan-return list<string>
 */
function itemSummarySyncSchema(string $prefix): array
{
    if (preg_match('/\A[A-Za-z0-9_]*\z/', $prefix) !== 1) {
        throw new InvalidArgumentException('Invalid catalogue table prefix.');
    }

    return [
        'CREATE TABLE IF NOT EXISTS `' . $prefix . 'api_catalogues` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            generation CHAR(32) CHARACTER SET ascii NOT NULL,
            touched_at BIGINT UNSIGNED NOT NULL,
            cursor_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            next_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            position_json TEXT NOT NULL,
            pending_json MEDIUMTEXT NOT NULL,
            PRIMARY KEY (id),
            KEY by_user (user_id, touched_at, id),
            KEY by_age (touched_at),
            FOREIGN KEY (user_id) REFERENCES `' . $prefix . 'users` (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        'CREATE TABLE IF NOT EXISTS `' . $prefix . 'api_catalogue_items` (
            catalogue_id BIGINT UNSIGNED NOT NULL,
            item_id INT NOT NULL,
            fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            PRIMARY KEY (catalogue_id, item_id),
            FOREIGN KEY (catalogue_id) REFERENCES `' . $prefix . 'api_catalogues` (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
    ];
}
