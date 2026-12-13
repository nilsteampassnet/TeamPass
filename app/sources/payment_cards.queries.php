<?php

declare(strict_types=1);

/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\SessionManager\SessionManager;

require_once __DIR__ . '/main.functions.php';
require_once __DIR__ . '/payment_cards.functions.php';
require_once __DIR__ . '/api_device_logic.php';
require_once __DIR__ . '/webauthn_login.functions.php';

loadClasses('DB');
$session = SessionManager::getSession();
$settings = (new ConfigManager())->getAllSettings();
$userId = (int) $session->get('user-id');
$sessionKey = (string) $session->get('key');
$pendingKey = 'payment-cards-pending';
$operation = null;
$auditRefusal = false;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

try {
    $check = new PerformChecks(['type' => ''], ['user_id' => $userId, 'user_key' => $sessionKey]);
    $csrf = $_POST['key'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $userId <= 0 || $sessionKey === ''
        || !is_string($csrf) || !hash_equals($sessionKey, $csrf)
        || !$check->checkSession() || !$check->userAccessPage('items')
        || !apiDeviceIsHttps($_SERVER, $settings)
    ) {
        throw new PaymentCardsRefusal('unavailable', 403);
    }

    $raw = $_POST['data'] ?? null;
    if (!is_string($raw) || strlen($raw) > 12288) {
        throw new InvalidArgumentException('invalid');
    }
    $input = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($input) || !in_array($input['type'] ?? null, ['list', 'challenge', 'apply'], true)) {
        throw new InvalidArgumentException('invalid');
    }
    $operationKeys = ($input['action'] ?? null) === 'logos' ? ['action'] : ['action', 'card_id', 'revision'];
    $keys = match ($input['type']) {
        'list' => ['type'],
        'challenge' => ['type', ...$operationKeys],
        'apply' => ['type', ...$operationKeys, 'assertion',
            ...(in_array($input['action'] ?? null, ['create', 'update'], true) ? ['envelope'] : [])],
    };
    if (count($input) !== count($keys) || array_diff(array_keys($input), $keys) !== []) {
        throw new InvalidArgumentException('invalid');
    }

    DB::startTransaction();
    try {
        $context = paymentCardsContext($userId, $sessionKey, true);
        if ($context === null) {
            $session->remove($pendingKey);
            throw new PaymentCardsRefusal('unavailable', 403);
        }

        $origin = webauthnLoginOriginOf((string) ($settings['cpassman_url'] ?? ''));
        $rpId = webauthnLoginRpId($settings);
        $credentialIds = webauthnLoginMode($settings) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED
            && str_starts_with($origin, 'https://') ? webauthnLoginCredentialIds($userId, $rpId) : [];

        if ($input['type'] === 'list') {
            $result = paymentCardsList($userId) + [
                'can_write' => !$context['read_only'],
                'has_passkey' => $credentialIds !== [],
            ];
        } else {
            $operation = paymentCardsOperation($input);
            if ($context['read_only'] && !in_array($operation['action'], ['read', 'logos'], true)) {
                throw new PaymentCardsRefusal('read_only', 403);
            }
            if ($credentialIds === []) {
                throw new PaymentCardsRefusal('passkey_required', 403);
            }

            if ($input['type'] === 'challenge') {
                $options = webauthnLoginSerializeOptions(webauthnLoginRequestOptions($rpId, $credentialIds, true));
                $session->set($pendingKey, [
                    'purpose' => 'payment_cards',
                    'created_at' => time(),
                    'user_id' => $userId,
                    'operation' => $operation,
                    'options' => $options,
                ]);
                $result = ['options' => json_decode($options, true, 12, JSON_THROW_ON_ERROR)];
            } else {
                $pending = $session->get($pendingKey);
                $session->remove($pendingKey);
                if (!webauthnLoginPendingIsUsable($pending, 'payment_cards', time())
                    || ($pending['user_id'] ?? null) !== $userId || ($pending['operation'] ?? null) !== $operation
                    || !is_array($input['assertion'] ?? null)
                ) {
                    throw new PaymentCardsRefusal('passkey_failed', 403);
                }
                $auditRefusal = true;
                $lang = new Language($session->get('user-language') ?? 'english');
                $verification = webauthnLoginVerifyAccountAssertion($userId, $input['assertion'], $pending['options'], $origin, $lang);
                if ($verification['state'] !== 'verified') {
                    throw new PaymentCardsRefusal('passkey_failed', 403);
                }

                $result = paymentCardsApply($userId, $operation, $input);
                paymentCardsAudit($userId, $operation, true);
            }
        }
        DB::commit();
    } catch (Throwable $failure) {
        DB::rollback();
        if ($auditRefusal && $operation !== null) {
            paymentCardsAudit($userId, $operation, false);
        }
        throw $failure;
    }
    echo json_encode(['ok' => true] + $result, JSON_THROW_ON_ERROR);
} catch (PaymentCardsRefusal $failure) {
    http_response_code($failure->getCode());
    echo json_encode(['reason' => $failure->getMessage()]);
} catch (InvalidArgumentException | JsonException $failure) {
    http_response_code(400);
    echo json_encode(['reason' => 'invalid']);
} catch (Throwable $failure) {
    error_log('[Payment cards] Web request failed');
    http_response_code(500);
    echo json_encode(['reason' => 'server']);
}
