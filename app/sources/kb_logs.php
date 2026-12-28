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
 * Log of the knowledge base, kept in the misc table. Read by the former page of the logs and by the control centre.
 *
 * @file      kb_logs.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/** @return array<string, mixed> What a row of the knowledge base holds, empty when it cannot be read */
function kbMiscDecode(string $payload): array
{
    $decoded = json_decode($payload, true);

    return is_array($decoded) ? $decoded : [];
}

/** @return array<int, array{increment_id: int, date: int, label: string, user_login: string, action: string, reason: string, user_id: int}> The last ones first */
function kbLoadLogRows(): array
{
    $rows = DB::query(
        'SELECT increment_id, intitule, valeur, created_at
        FROM ' . prefixTable('misc') . '
        WHERE type = %s
        ORDER BY created_at DESC, increment_id DESC',
        'kb_log'
    );

    $decodedRows = [];
    foreach ($rows as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        $decodedRows[] = [
            'increment_id' => (int) $row['increment_id'],
            'date' => (int) ($payload['date'] ?? $row['created_at'] ?? 0),
            'label' => (string) ($payload['label'] ?? ''),
            'user_login' => (string) ($payload['user_login'] ?? ''),
            'action' => (string) ($payload['action'] ?? $row['intitule'] ?? ''),
            'reason' => (string) ($payload['reason'] ?? ''),
            'user_id' => (int) ($payload['user_id'] ?? 0),
        ];
    }

    return $decodedRows;
}
