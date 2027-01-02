<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2027 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/mfa_enrollment.functions.php';

final class TotpEnrollmentTest extends TestCase
{
    /** A fresh account, a pending email and a scanned QR are three different steps. */
    public function testTheNextStepMatchesTheStoredEnrollment(): void
    {
        self::assertSame('new', totpEnrollmentState(['ga' => null, 'ga_temporary_code' => 'none']));
        self::assertSame('new', totpEnrollmentState(['ga' => ' ', 'ga_temporary_code' => 'done']));
        $user = ['ga' => 'fixture'];
        self::assertSame('temporary', totpEnrollmentState($user + ['ga_temporary_code' => 'fixture-code']));
        self::assertSame('pending_validation', totpEnrollmentState($user + ['ga_temporary_code' => 'pending_validation']));
        foreach (['done', 'none', '', null] as $legacy) {
            self::assertSame('active', totpEnrollmentState($user + ['ga_temporary_code' => $legacy]));
        }
    }
}
