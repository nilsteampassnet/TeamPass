<?php

declare(strict_types=1);

/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

require_once __DIR__ . '/payment_cards_logic.php';

const TP_PAYMENT_CARDS_LIMIT = 100;
const TP_PAYMENT_CARDS_READ_SECONDS = 120;

/** Expected refusal of a payment-card request. */
final class PaymentCardsRefusal extends RuntimeException
{
}

/**
 * Resolve the live feature settings and the eligible user's personal root.
 * A protected operation holds these rows until it commits.
 *
 * @return array{folder: int, read_only: bool}|null
 */
function paymentCardsContext(int $userId, string $sessionKey, bool $lock = false): ?array
{
    $enabled = DB::queryFirstColumn(
        'SELECT intitule FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule IN %ls AND valeur = %s' . ($lock ? ' LOCK IN SHARE MODE' : ''),
        'admin',
        ['enable_pf_feature', 'enable_payment_cards'],
        '1'
    );
    if (count($enabled) !== 2 || $userId <= 0 || $sessionKey === ''
        || in_array($userId, [(int) TP_USER_ID, (int) API_USER_ID, (int) OTV_USER_ID, (int) SSH_USER_ID], true)
    ) {
        return null;
    }

    $user = DB::queryFirstRow(
        'SELECT personal_folder, read_only, disabled, deleted_at, key_tempo, session_end
        FROM ' . prefixTable('users') . ' WHERE id = %i' . ($lock ? ' FOR UPDATE' : ''),
        $userId
    );
    if ($user === null || (int) $user['personal_folder'] !== 1 || (int) $user['disabled'] !== 0
        || $user['deleted_at'] !== null || (int) $user['session_end'] < time()
        || !hash_equals((string) $user['key_tempo'], $sessionKey)
    ) {
        return null;
    }

    $rootId = (int) DB::queryFirstField(
        'SELECT id FROM ' . prefixTable('nested_tree') . '
        WHERE title = %s AND personal_folder = 1 AND parent_id = 0 ORDER BY id LIMIT 1'
        . ($lock ? ' LOCK IN SHARE MODE' : ''),
        (string) $userId
    );
    return $rootId > 0 ? ['folder' => $rootId, 'read_only' => (int) $user['read_only'] === 1] : null;
}

/**
 * List metadata only, scoped to the current account. All entries use the same key digest.
 */
function paymentCardsList(int $userId): array
{
    $rows = DB::query(
        'SELECT card_id, label, last_four, revision, key_tag FROM ' . prefixTable('payment_cards') . '
        WHERE user_id = %i ORDER BY label, card_id LIMIT %i',
        $userId,
        TP_PAYMENT_CARDS_LIMIT
    );
    $keyTag = $rows[0]['key_tag'] ?? null;
    foreach ($rows as &$row) {
        unset($row['key_tag']);
        $row['revision'] = (int) $row['revision'];
    }
    return ['cards' => $rows, 'key_tag' => $keyTag];
}

/** Replace the account's pending challenge while holding its user row lock. */
function paymentCardsSaveChallenge(int $userId, string $sessionKey, array $operation, string $options): void
{
    $table = prefixTable('payment_card_access');
    $sessionTag = hash('sha256', $sessionKey);
    DB::delete($table, 'user_id = %i AND session_tag <> %s', $userId, $sessionTag);
    DB::insertUpdate($table, [
        'user_id' => $userId,
        'session_tag' => $sessionTag,
        'created_at' => time(),
        'operation' => json_encode($operation, JSON_THROW_ON_ERROR),
        'request_options' => $options,
    ]);
}

/**
 * Take a challenge once while holding the user row lock. Redis-backed PHP sessions
 * do not serialize concurrent requests, so consumption happens inside the DB transaction.
 */
function paymentCardsTakeChallenge(int $userId, string $sessionKey): ?array
{
    $table = prefixTable('payment_card_access');
    $sessionTag = hash('sha256', $sessionKey);
    $scope = 'user_id = %i AND session_tag = %s';
    $challenge = DB::queryFirstRow(
        'SELECT created_at, operation, request_options AS `options` FROM ' . $table . ' WHERE ' . $scope . ' AND request_options IS NOT NULL',
        $userId,
        $sessionTag
    );
    if ($challenge === null) {
        return null;
    }

    DB::update($table, ['created_at' => null, 'operation' => null, 'request_options' => null], $scope, $userId, $sessionTag);
    return $challenge + ['purpose' => 'payment_cards'];
}

/** Issue a read-only token after a successful vault passkey verification. */
function paymentCardsUnlock(int $userId, string $sessionKey): array
{
    $token = bin2hex(random_bytes(32));
    DB::update(
        prefixTable('payment_card_access'),
        ['read_tag' => hash('sha256', $token), 'read_until' => time() + TP_PAYMENT_CARDS_READ_SECONDS],
        'user_id = %i AND session_tag = %s',
        $userId,
        hash('sha256', $sessionKey)
    );
    return ['read_token' => $token, 'read_seconds' => TP_PAYMENT_CARDS_READ_SECONDS];
}

/** Check the current read grant against the authenticated session and the vault token. */
function paymentCardsCanRead(int $userId, string $sessionKey, string $token): bool
{
    $grant = DB::queryFirstRow(
        'SELECT read_tag, read_until FROM ' . prefixTable('payment_card_access') . ' WHERE user_id = %i AND session_tag = %s',
        $userId,
        hash('sha256', $sessionKey)
    );
    return $grant !== null && (int) $grant['read_until'] > time()
        && hash_equals((string) $grant['read_tag'], hash('sha256', $token));
}

/** Close the grant associated with this browser's token without touching a newer grant. */
function paymentCardsLock(int $userId, string $sessionKey, string $token): void
{
    DB::update(
        prefixTable('payment_card_access'),
        ['read_tag' => null, 'read_until' => null],
        'user_id = %i AND session_tag = %s AND read_tag = %s',
        $userId,
        hash('sha256', $sessionKey),
        hash('sha256', $token)
    );
}

/**
 * Apply the operation authenticated by the dedicated passkey challenge.
 * The caller holds the user's row lock so creates, updates and deletes serialize.
 */
function paymentCardsApply(int $userId, array $operation, array $input): array
{
    $table = prefixTable('payment_cards');
    $action = $operation['action'];
    if ($action === 'unlock') {
        $rows = DB::query(
            'SELECT card_id, revision, logo_preview FROM ' . $table . '
            WHERE user_id = %i AND logo_preview IS NOT NULL ORDER BY card_id LIMIT %i',
            $userId,
            TP_PAYMENT_CARDS_LIMIT
        );
        return ['logos' => array_map(static fn (array $row): array => [
            'card_id' => $row['card_id'],
            'revision' => (int) $row['revision'],
            'logo_preview' => base64_encode($row['logo_preview']),
        ], $rows)];
    }

    $cardId = $operation['card_id'];
    $revision = $operation['revision'];
    $card = DB::queryFirstRow('SELECT * FROM ' . $table . ' WHERE user_id = %i AND card_id = %s', $userId, $cardId);
    if ($action === 'create' ? $card !== null : ($card === null || (int) $card['revision'] !== $revision)) {
        throw new PaymentCardsRefusal('stale', 409);
    }

    if ($action === 'read') {
        return ['envelope' => [
            'version' => 1,
            'label' => $card['label'],
            'last_four' => $card['last_four'],
            'key_tag' => $card['key_tag'],
            'iv' => base64_encode($card['iv']),
            'ciphertext' => base64_encode($card['ciphertext']),
        ]];
    }
    if ($action === 'delete') {
        DB::delete($table, 'user_id = %i AND card_id = %s', $userId, $cardId);
        return [];
    }

    $envelope = paymentCardsReadEnvelope($input['envelope'] ?? null);
    $vaultKeyTag = $card['key_tag'] ?? DB::queryFirstField('SELECT key_tag FROM ' . $table . ' WHERE user_id = %i LIMIT 1', $userId);
    if ($vaultKeyTag !== null && !hash_equals((string) $vaultKeyTag, $envelope['key_tag'])) {
        throw new PaymentCardsRefusal('wrong_key', 409);
    }

    if ($action === 'create') {
        if ((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . $table . ' WHERE user_id = %i', $userId) >= TP_PAYMENT_CARDS_LIMIT) {
            throw new PaymentCardsRefusal('limit', 409);
        }
        DB::insert($table, $envelope + ['user_id' => $userId, 'card_id' => $cardId]);
    } else {
        DB::update($table, $envelope + ['revision' => $revision + 1], 'user_id = %i AND card_id = %s', $userId, $cardId);
    }
    return [];
}

/**
 * Persist the audit row in the caller's transaction.
 *
 * @return array{type: string, date: int, label: string, qui: string, field_1: string}
 */
function paymentCardsAudit(int $userId, array $operation, bool $accepted): array
{
    $record = [
        'type' => 'payment_card',
        'date' => time(),
        'label' => 'payment_card_' . $operation['action'] . ($accepted ? '_accepted' : '_refused'),
        'qui' => (string) $userId,
        'field_1' => $operation['card_id'] ?? '',
    ];
    DB::insert(prefixTable('log_system'), $record);
    return $record;
}

/** Forward a committed audit row through the optional system log transport. */
function paymentCardsEmitAudit(array $record, array $settings): void
{
    if ((int) ($settings['syslog_enable'] ?? 0) !== 1) {
        return;
    }

    try {
        send_syslog(
            'action=payment_card ' . json_encode($record, JSON_THROW_ON_ERROR),
            $settings['syslog_host'],
            $settings['syslog_port'],
            'teampass'
        );
    } catch (Throwable $failure) {
        error_log('TEAMPASS payment card audit forwarding failed (' . get_class($failure) . ')');
    }
}
