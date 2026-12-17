<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../app/api/Model/ApiFolderScope.php';

final class ApiFolderScopeTest extends TestCase
{
    /** A signed empty string is distinct from missing or malformed data. */
    public function testOnlyExplicitEmptyLimitsLeaveLiveGrantsUnchanged(): void
    {
        self::assertNull(ApiFolderScope::limit(['allowed_folders' => ''], ''));
        self::assertSame([], ApiFolderScope::limit([], ''));
        foreach ([null, false, 1, [1], '0', '-1', ' ', '1,', '1,,2', '1x', '1,2.0', '1e2', PHP_INT_MAX . '0'] as $bad) {
            self::assertSame([], ApiFolderScope::limit(['allowed_folders' => $bad], ''));
            self::assertSame([], ApiFolderScope::limit(['allowed_folders' => ''], $bad));
        }
    }

    /** Neither widening the account nor reusing a legacy JWT can widen the signed ceiling. */
    public function testSignedLiveAndLegacyListsAreIntersected(): void
    {
        $claims = ['allowed_folders' => '2,3,2'];
        self::assertSame([2, 3], ApiFolderScope::limit($claims, ''));
        self::assertSame([2], ApiFolderScope::limit(['allowed_folders' => ''], '2'));
        self::assertSame([3], ApiFolderScope::limit($claims, '3,4'));
        self::assertSame([], ApiFolderScope::limit($claims, '4'));
        self::assertSame([], ApiFolderScope::limit($claims + ['folders_list' => '2'], '3'));
    }
}
