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
$operation = null;
$operationFailure = null;
$auditRefusal = false;
$auditRecord = null;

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
    if (!is_array($input) || !in_array($input['type'] ?? null, ['list', 'read', 'lock', 'challenge', 'apply'], true)) {
        throw new InvalidArgumentException('invalid');
    }
    $operationKeys = ($input['action'] ?? null) === 'unlock' ? ['action'] : ['action', 'card_id', 'revision'];
    $keys = match ($input['type']) {
        'list' => ['type'],
        'read' => ['type', 'card_id', 'revision', 'read_token'],
        'lock' => ['type', 'read_token'],
        'challenge' => ['type', ...$operationKeys],
        'apply' => ['type', ...$operationKeys, 'assertion',
            ...(in_array($input['action'] ?? null, ['create', 'update'], true) ? ['envelope'] : [])],
    };
    if (count($input) !== count($keys) || array_diff(array_keys($input), $keys) !== []) {
        throw new InvalidArgumentException('invalid');
    }
    $readToken = $input['read_token'] ?? null;
    if (in_array($input['type'], ['read', 'lock'], true)
        && (!is_string($readToken) || preg_match('/\A[0-9a-f]{64}\z/', $readToken) !== 1)
    ) {
        throw new InvalidArgumentException('invalid');
    }

    DB::startTransaction();
    try {
        $result = [];
        $context = paymentCardsContext($userId, $sessionKey, true);
        if ($context === null) {
            throw new PaymentCardsRefusal('unavailable', 403);
        }

        $origin = webauthnLoginOriginOf((string) ($settings['cpassman_url'] ?? ''));
        $rpId = webauthnLoginRpId($settings);
        $passkeysEnabled = webauthnLoginMode($settings) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED;
        $credentialIds = $passkeysEnabled && str_starts_with($origin, 'https://')
            ? webauthnLoginCredentialIds($userId, $rpId) : [];

        if ($input['type'] === 'list') {
            $result = paymentCardsList($userId) + [
                'can_write' => !$context['read_only'],
                'has_passkey' => $credentialIds !== [],
                'passkeys_enabled' => $passkeysEnabled,
            ];
        } elseif ($input['type'] === 'lock') {
            paymentCardsLock($userId, $sessionKey, (string) $readToken);
        } elseif (!$passkeysEnabled) {
            throw new PaymentCardsRefusal('passkeys_disabled', 403);
        } elseif ($input['type'] === 'read') {
            $operation = paymentCardsOperation(['action' => 'read'] + $input);
            if ($credentialIds === [] || !paymentCardsCanRead($userId, $sessionKey, (string) $readToken)) {
                throw new PaymentCardsRefusal('locked', 403);
            }
            try {
                $result = paymentCardsApply($userId, $operation, $input);
                $auditRecord = paymentCardsAudit($userId, $operation, true);
            } catch (PaymentCardsRefusal $failure) {
                $operationFailure = $failure;
                $auditRefusal = true;
            }
        } else {
            $operation = paymentCardsOperation($input);
            if ($operation['action'] === 'read') {
                throw new InvalidArgumentException('invalid');
            }
            if ($context['read_only'] && $operation['action'] !== 'unlock') {
                throw new PaymentCardsRefusal('read_only', 403);
            }
            if ($credentialIds === []) {
                throw new PaymentCardsRefusal('passkey_required', 403);
            }

            if ($input['type'] === 'challenge') {
                $options = webauthnLoginSerializeOptions(webauthnLoginRequestOptions($rpId, $credentialIds, true));
                paymentCardsSaveChallenge($userId, $sessionKey, $operation, $options);
                $result = ['options' => json_decode($options, true, 12, JSON_THROW_ON_ERROR)];
            } else {
                $pending = paymentCardsTakeChallenge($userId, $sessionKey);
                if ($pending === null || !webauthnLoginPendingIsUsable($pending, 'payment_cards', time())
                    || ($pending['operation'] ?? null) !== json_encode($operation, JSON_THROW_ON_ERROR)
                    || !is_array($input['assertion'] ?? null)
                ) {
                    $operationFailure = new PaymentCardsRefusal('passkey_failed', 403);
                } else {
                    // Keep the challenge consumed even when verification, the operation or its audit fails.
                    DB::query('SAVEPOINT payment_card_apply');
                    try {
                        $lang = new Language($session->get('user-language') ?? 'english');
                        $verification = webauthnLoginVerifyAccountAssertion($userId, $input['assertion'], $pending['options'], $origin, $lang);
                        if ($verification['state'] !== 'verified') {
                            throw new PaymentCardsRefusal('passkey_failed', 403);
                        }
                        $result = paymentCardsApply($userId, $operation, $input);
                        if ($operation['action'] === 'unlock') {
                            $result += paymentCardsUnlock($userId, $sessionKey);
                        }
                        $auditRecord = paymentCardsAudit($userId, $operation, true);
                    } catch (Throwable $failure) {
                        DB::query('ROLLBACK TO SAVEPOINT payment_card_apply');
                        $operationFailure = $failure;
                        $auditRefusal = true;
                    }
                }
            }
        }
        DB::commit();
    } catch (Throwable $failure) {
        DB::rollback();
        throw $failure;
    }
    if ($auditRefusal) {
        $auditRecord = paymentCardsAudit($userId, $operation, false);
    }
    if ($auditRecord !== null) {
        paymentCardsEmitAudit($auditRecord, $settings);
    }
    if ($operationFailure !== null) {
        throw $operationFailure;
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
