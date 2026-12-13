<?php

declare(strict_types=1);

/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/payment_cards_logic.php';

final class PaymentCardsLogicTest extends TestCase
{
    public function testTheEnvelopeAcceptsOnlyTheExpectedMetadataAndEncryptedFields(): void
    {
        $input = $this->envelope();
        $parsed = paymentCardsReadEnvelope($input);
        self::assertSame($input['label'], $parsed['label']);
        self::assertSame('1234', $parsed['last_four']);
        self::assertArrayNotHasKey('number', $parsed);

        $this->expectException(InvalidArgumentException::class);
        paymentCardsReadEnvelope($input + ['cvv' => '000']);
    }

    public function testAFullCardNumberCannotBeUsedAsADisplayLabel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        paymentCardsReadEnvelope(array_replace($this->envelope(), ['label' => '0000 0000 0000 1234']));
    }

    public function testCardOperationsDistinguishNewRecordsFromExistingRevisions(): void
    {
        $input = ['action' => 'create', 'card_id' => str_repeat('a', 32), 'revision' => 0];
        self::assertSame($input, paymentCardsOperation($input));
        $input['action'] = 'update';
        $this->expectException(InvalidArgumentException::class);
        paymentCardsOperation($input);
    }

    private function envelope(): array
    {
        return [
            'version' => 1,
            'label' => "R&D — O'Brien « carte » <test>",
            'last_four' => '1234',
            'key_tag' => str_repeat('a', 64),
            'iv' => base64_encode(str_repeat("\x00", 12)),
            'ciphertext' => base64_encode(str_repeat("\x00", 32)),
        ];
    }
}
