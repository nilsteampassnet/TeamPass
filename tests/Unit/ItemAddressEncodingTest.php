<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/item_addresses.php';

final class ItemAddressEncodingTest extends TestCase
{
    /** Blank and missing fields, plus addressing, IDNA and URL escapes are already ASCII. */
    public function testSupportedAddresses(): void
    {
        foreach ([
            [],
            ['email' => '', 'url' => ''],
            ['email' => 'eleve+test@xn--cole-9oa.test', 'url' => 'https://xn--cole-9oa.test/%C3%A9t%C3%A9?q=a+b&x=%2B'],
            ['label' => 'Équipe R&D', 'login' => 'José', 'description' => '<p>été</p>'],
        ] as $values) {
            self::assertSame(['error' => null, 'unchanged' => []], checkItemAddressEncoding($values));
        }
    }

    /** Accept only an exact resubmission of a previously stored international address. */
    public function testLegacyAddresses(): void
    {
        $stored = ['email' => 'élève+test@example.test', 'url' => 'https://école.test/été'];
        self::assertSame(['error' => null, 'unchanged' => $stored], checkItemAddressEncoding($stored, $stored));
        self::assertSame('item_email_ascii_required', checkItemAddressEncoding($stored)['error']);
        self::assertSame('item_email_ascii_required', checkItemAddressEncoding(['email' => 'eleve@école.test'], $stored)['error']);
        self::assertSame(['error' => 'item_url_ascii_required', 'unchanged' => []],
            checkItemAddressEncoding(['url' => 'https://école.test/été2'] + $stored, $stored));
        self::assertSame(['error' => null, 'unchanged' => []], checkItemAddressEncoding(['url' => ''], $stored));
    }
}
