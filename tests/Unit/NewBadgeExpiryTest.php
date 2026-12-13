<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/new_badge_logic.php';

final class NewBadgeExpiryTest extends TestCase
{
    public function testTheBadgeExpiresAtExactlyTwentyFourHours(): void
    {
        $created = 1700000000;
        $expiry = $created + 86400;
        self::assertSame($expiry, newBadgeExpiresAt($created, $created));
        self::assertSame($expiry, newBadgeExpiresAt((string) $created, $expiry - 1));
        self::assertNull(newBadgeExpiresAt($created, $expiry));
        self::assertNull(newBadgeExpiresAt($created, $expiry + 1));
    }

    public function testMissingInvalidAndFutureDatesNeverShowABadge(): void
    {
        $now = 1700000000;
        foreach ([null, '', '0', -1, '1700000000x', $now + 1, (float) $now, true] as $date) {
            self::assertNull(newBadgeExpiresAt($date, $now));
        }
    }
}
