<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

foreach ([1 => 0, 2 => 20, 3 => 38, 4 => 48, 5 => 60] as $level => $value) {
    defined('TP_PW_STRENGTH_' . $level) || define('TP_PW_STRENGTH_' . $level, $value);
}
require_once __DIR__ . '/../../app/sources/security_posture_logic.php';
require_once __DIR__ . '/../../app/sources/folder_overview.functions.php';

/**
 * Overview of a folder on the new passwords page: strength, score, last changes, and what never leaves the server.
 */
final class FolderOverviewTest extends TestCase
{
    private const ROW = ['item_id' => '1', 'label' => 'A', 'user_id' => '7', 'name' => 'Ann', 'lastname' => 'Lee', 'login' => 'ann'];

    private static function source(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file);
    }

    public function testTheStrengthIsUnknownRatherThanGuessed(): void
    {
        foreach (['0' => 1, '20' => 2, '38' => 3, '48' => 4, '60' => 5] as $complexity => $strength) {
            self::assertSame($strength, folderOverviewStrength('healthy', (string) $complexity));
        }
        self::assertSame(2, folderOverviewStrength('weak', '60'), 'too short');
        self::assertSame(1, folderOverviewStrength('weak', 0));
        self::assertSame(0, folderOverviewStrength('empty', '60'));
        self::assertSame(0, folderOverviewStrength('unassessed', '-1'));
    }

    public function testTheScoreIsTheOneOfThePersonalScore(): void
    {
        self::assertSame(100, securityPostureScore([], 0));
        self::assertSame(100, securityPostureScore(['weak' => 0], 3));
        self::assertSame(90, securityPostureScore(['weak' => 1], 3));
        self::assertSame(43, securityPostureScore(['breached' => 2, 'weak' => 3, 'reused' => 8, 'overdue' => 1], 11));
        self::assertSame(0, securityPostureScore(['breached' => 2, 'reused' => 2], 2));
        self::assertStringContainsString('$score = securityPostureScore($counts, $totalItems);', self::source('main.functions.php'));
    }

    public function testASaveMakesOneLineAndAChangeIsToldOnce(): void
    {
        $row = static fn (string $kind, int $date, array $more = []): array => ['kind' => $kind, 'date' => (string) $date] + $more + self::ROW;
        $lines = folderOverviewActivity([
            $row('modified', 1000),
            $row('password', 999),
            $row('modified', 998),
            $row('modified', 900, ['item_id' => '2']),
            $row('modified', 890, ['user_id' => '8', 'name' => '', 'lastname' => '']),
            $row('password', 500),
            $row('created', 100),
        ], 4);

        self::assertSame(
            [['password', 1, 7, 1000], ['modified', 2, 7, 900], ['modified', 1, 8, 890], ['created', 1, 7, 100]],
            array_map(static fn (array $line): array => [$line['kind'], $line['item_id'], $line['user_id'], $line['date']], $lines)
        );
        self::assertSame(['Ann Lee', 'ann'], [$lines[0]['name'], $lines[2]['name']]);
    }

    /**
     * The reads of a colleague and the previous values stay out of the answer, as in the history of an item.
     */
    public function testOnlyTheChangesOfTheItemsOfTheUserAreRead(): void
    {
        $source = self::source('folder_overview.functions.php');
        self::assertStringContainsString("['at_creation', 'at_copy', 'at_restored', 'at_modification']", $source);
        self::assertStringNotContainsString('at_shown', $source);
        self::assertStringNotContainsString('at_password_', $source);
        self::assertSame(2, substr_count($source, 'AND \' . $accessSql'));
        self::assertStringNotContainsString('old_value', $source);
        // `raison` is only compared: twice for the kind of change, once for the date of the password
        self::assertSame(3, preg_match_all('/\braison\b(?!`)/', $source));
        self::assertSame(3, substr_count($source, '.raison LIKE %s'));

        $handler = self::source('items.queries.php');
        $case = substr($handler, (int) strpos($handler, "case 'folder_overview':"), 900);
        $check = strpos($case, "\$session->get('user-accessible_folders')");
        self::assertIsInt($check);
        self::assertStringContainsString("\$inputData['key'] === \$session->get('key')", $case);
        self::assertGreaterThan($check, strpos($case . 'folderOverviewRead(', 'folderOverviewRead('));
        // A row that only shows its label says nothing of its password
        self::assertMatchesRegularExpression("/if \(\\\$right > 10\) \{[^}]+\['strength'\] = /", $handler);
    }
}
