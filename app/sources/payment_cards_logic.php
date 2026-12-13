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
        logo_preview VARBINARY(256) NULL,
        revision INT UNSIGNED NOT NULL DEFAULT 1,
        PRIMARY KEY (user_id, card_id),
        FOREIGN KEY (user_id) REFERENCES `' . $usersTable . '` (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
}

/** Store the current passkey challenge and read grant independently of PHP session storage. */
function paymentCardsAccessSchemaSql(string $accessTable, string $usersTable): string
{
    foreach ([$accessTable, $usersTable] as $table) {
        if (preg_match('/\A[A-Za-z0-9_]+\z/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid payment card access table identifier');
        }
    }

    return 'CREATE TABLE IF NOT EXISTS `' . $accessTable . '` (
        user_id INT NOT NULL,
        session_tag CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        created_at INT UNSIGNED DEFAULT NULL,
        operation VARCHAR(100) CHARACTER SET ascii DEFAULT NULL,
        request_options MEDIUMTEXT DEFAULT NULL,
        read_tag CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
        read_until INT UNSIGNED DEFAULT NULL,
        PRIMARY KEY (user_id),
        FOREIGN KEY (user_id) REFERENCES `' . $usersTable . '` (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
}

/** Add the optional browser-encrypted visual metadata to an existing card store. */
function paymentCardsEnsureLogoPreviewColumn(mysqli $connection, string $table): bool
{
    if (preg_match('/\A[A-Za-z0-9_]+\z/', $table) !== 1) {
        throw new InvalidArgumentException('Invalid payment cards table identifier');
    }

    $columns = $connection->query("SHOW COLUMNS FROM `$table` WHERE Field = 'logo_preview'");
    if (!$columns instanceof mysqli_result) {
        return false;
    }
    $exists = $columns->num_rows > 0;
    $columns->free();

    return $exists || $connection->query("ALTER TABLE `$table` ADD COLUMN logo_preview VARBINARY(256) NULL") === true;
}

/**
 * Decode a strictly shaped, version 1 browser envelope. The server never receives
 * the card payload or the recovery code. key_tag is a digest of a random 256-bit key.
 *
 * @return array{label: string, last_four: string, key_tag: string, iv: string, ciphertext: string, logo_preview: ?string}
 */
function paymentCardsReadEnvelope(mixed $input): array
{
    if (!is_array($input) || count($input) !== (array_key_exists('logo_preview', $input) ? 7 : 6)
        || ($input['version'] ?? null) !== 1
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

    $logoPreview = null;
    if (array_key_exists('logo_preview', $input)) {
        if (!is_string($input['logo_preview']) || strlen($input['logo_preview']) > 344) {
            throw new InvalidArgumentException('invalid');
        }
        $logoPreview = base64_decode($input['logo_preview'], true);
        // The opaque record starts with the 12-byte nonce and ends with the 16-byte GCM tag.
        if ($logoPreview === false || strlen($logoPreview) <= 28 || strlen($logoPreview) > 256
            || base64_encode($logoPreview) !== $input['logo_preview']
        ) {
            throw new InvalidArgumentException('invalid');
        }
    }

    return [
        'label' => $input['label'],
        'last_four' => $input['last_four'],
        'key_tag' => $input['key_tag'],
        'iv' => $iv,
        'ciphertext' => $ciphertext,
        'logo_preview' => $logoPreview,
    ];
}

/**
 * Bind the assertion to a single card revision or to reading encrypted logo previews.
 *
 * @return array{action: string, card_id?: string, revision?: int}
 */
function paymentCardsOperation(array $input): array
{
    $action = $input['action'] ?? null;
    if ($action === 'unlock' && !array_key_exists('card_id', $input) && !array_key_exists('revision', $input)) {
        return ['action' => 'unlock'];
    }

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
