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

    /** The API accepts only an exact resubmission of a stored international address. */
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

    /** Web forms escape ampersands, but saving an unrelated field must keep the original bytes. */
    public function testUnchangedLegacyUrlFromWebForm(): void
    {
        $stored = ['url' => 'https://e.test/été?a=1&b=2'];
        $escaped = ['url' => 'https://e.test/été?a=1&amp;b=2'];

        self::assertSame(
            ['error' => null, 'unchanged' => $stored],
            checkItemAddressEncoding($escaped, $stored, fromWebForm: true)
        );
        self::assertSame(
            ['error' => null, 'unchanged' => $escaped],
            checkItemAddressEncoding($stored, $escaped, fromWebForm: true)
        );
        self::assertSame('item_url_ascii_required', checkItemAddressEncoding($escaped, $stored)['error']);
    }

    /** Only one layer of HTML escaping may differ on the web. */
    public function testChangedLegacyUrlFromWebForm(): void
    {
        $stored = ['url' => 'https://e.test/été?a=1&b=2'];
        foreach (['https://e.test/été?a=1&amp;b=3', 'https://e.test/été?a=1&amp;amp;b=2'] as $url) {
            self::assertSame(
                ['error' => 'item_url_ascii_required', 'unchanged' => []],
                checkItemAddressEncoding(['url' => $url], $stored, fromWebForm: true)
            );
        }
    }
}
