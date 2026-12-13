<?php

declare(strict_types=1);

/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

/** Build the shared install and upgrade schema for encrypted personal cards. */
function paymentCardsSchemaSql(string $cardsTable, string $usersTable): string
{
    foreach ([$cardsTable, $usersTable] as $table) {
        if (preg_match('/\A[A-Za-z0-9_]+\z/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid payment cards table identifier');
        }
    }

    return 'CREATE TABLE IF NOT EXISTS `' . $cardsTable . '` (
        user_id INT NOT NULL,
        card_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        label VARCHAR(100) NOT NULL,
        last_four CHAR(4) CHARACTER SET ascii NOT NULL,
        key_tag CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        iv VARBINARY(12) NOT NULL,
        ciphertext VARBINARY(1024) NOT NULL,
        revision INT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (user_id, card_id),
        FOREIGN KEY (user_id) REFERENCES `' . $usersTable . '` (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
}

/**
 * Decode a strictly shaped, version 1 browser envelope. The server never receives
 * the card payload or the recovery code. key_tag is a digest of a random 256-bit key.
 *
 * @return array{label: string, last_four: string, key_tag: string, iv: string, ciphertext: string}
 */
function paymentCardsReadEnvelope(mixed $input): array
{
    if (!is_array($input) || count($input) !== 6 || ($input['version'] ?? null) !== 1
        || !is_string($input['label'] ?? null) || trim($input['label']) === ''
        || !mb_check_encoding($input['label'], 'UTF-8') || mb_strlen($input['label']) > 100
        || preg_match('/[\x00-\x1f\x7f]/', $input['label']) === 1
        || preg_match('/(?:[0-9][ -]?){8}/', $input['label']) === 1
        || !is_string($input['last_four'] ?? null) || preg_match('/\A[0-9]{4}\z/', $input['last_four']) !== 1
        || !is_string($input['key_tag'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $input['key_tag']) !== 1
        || !is_string($input['iv'] ?? null) || strlen($input['iv']) !== 16
        || !is_string($input['ciphertext'] ?? null) || strlen($input['ciphertext']) > 1368
    ) {
        throw new InvalidArgumentException('invalid');
    }

    $iv = base64_decode($input['iv'], true);
    $ciphertext = base64_decode($input['ciphertext'], true);
    if ($iv === false || strlen($iv) !== 12 || base64_encode($iv) !== $input['iv']
        || $ciphertext === false || strlen($ciphertext) <= 16 || strlen($ciphertext) > 1024
        || base64_encode($ciphertext) !== $input['ciphertext']
    ) {
        throw new InvalidArgumentException('invalid');
    }

    return [
        'label' => $input['label'],
        'last_four' => $input['last_four'],
        'key_tag' => $input['key_tag'],
        'iv' => $iv,
        'ciphertext' => $ciphertext,
    ];
}

/**
 * Identify the record and revision covered by a single passkey assertion.
 *
 * @return array{action: string, card_id: string, revision: int}
 */
function paymentCardsOperation(array $input): array
{
    $action = $input['action'] ?? null;
    $cardId = $input['card_id'] ?? null;
    $revision = $input['revision'] ?? null;
    if (!in_array($action, ['create', 'read', 'update', 'delete'], true)
        || !is_string($cardId) || preg_match('/\A[0-9a-f]{32}\z/', $cardId) !== 1
        || !is_int($revision) || $revision < 0 || $revision > 4294967294
        || ($action === 'create' ? $revision !== 0 : $revision === 0)
    ) {
        throw new InvalidArgumentException('invalid');
    }

    return ['action' => $action, 'card_id' => $cardId, 'revision' => $revision];
}
