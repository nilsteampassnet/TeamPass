<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_proof_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_usage_logic.php';

/**
 * Tests for the use of the vault in the control centre (app/sources/pilot_usage_logic.php).
 */
final class PilotUsageLogicTest extends TestCase
{
    public function testWhatIsAskedIsBroughtBackToWhatCanBeRead(): void
    {
        $now = (int) strtotime('2026-12-27 15:00');
        $none = pilotUsageAsked(['kind' => 'nope', 'by' => ['x'], 'before' => '1) OR 1=1', 'personal' => 'yes'], $now);
        self::assertSame(['open', 'roles', 0, true, false], [$none['kind'], $none['by'], $none['before'], $none['api'], $none['personal']]);
        // Without bars, the period is one bar
        self::assertSame([$none['from'], $none['to']], $none['bounds']);

        $asked = pilotUsageAsked(['from' => '2026-12-21', 'to' => '2026-12-21', 'bars' => ['2026-12-21', '2026-12-22'], 'until' => '2026-12-22', 'before' => '2026-12-19', 'kind' => 'copy', 'by' => 'people', 'api' => false, 'personal' => true], $now);
        self::assertSame(['copy', 'people', false, true], [$asked['kind'], $asked['by'], $asked['api'], $asked['personal']]);
        self::assertSame(array_map('strtotime', ['2026-12-21', '2026-12-22', '2026-12-23']), $asked['bounds']);
        self::assertSame(strtotime('2026-12-19'), $asked['before']);
        self::assertSame(0, pilotUsageAsked(['bars' => ['2026-12-21'], 'until' => '2026-12-22', 'before' => '2026-12-21'], $now)['before']);
    }

    public function testThePeriodBeforeIsNotABar(): void
    {
        $zero = ['open' => 0, 'copy' => 0, 'show' => 0, 'make' => 0];
        $counts = pilotUsageBars([
            ['kind' => 'open', 'bar' => '0', 'n' => '7'], ['kind' => 'open', 'bar' => '1', 'n' => '3'],
            ['kind' => 'make', 'bar' => '2', 'n' => '1'], ['kind' => 'open', 'bar' => '3', 'n' => '9'], ['kind' => null, 'bar' => '1', 'n' => '9'],
        ], 2);
        self::assertSame(['open' => 7] + $zero, $counts['before']);
        self::assertSame([['open' => 3] + $zero, array_replace($zero, ['make' => 1])], $counts['bars']);
    }

    /** The name of a personal item never leaves the server: only the shared ones are read. */
    public function testAPersonalItemIsNeverNamed(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/pilot_usage.functions.php');
        self::assertStringContainsString("' THEN 0 ELSE l.id_item END AS item", $source);
        self::assertStringContainsString('$shared = array_filter(array_keys($counts));', $source);
        self::assertSame(1, substr_count($source, 'i.label'));
    }

    public function testThePageCountsWhatTheServerCounts(): void
    {
        preg_match_all("/\{ id: '([a-z]+)', icon/", (string) file_get_contents(__DIR__ . '/../../frontend/src/admin/usage.js'), $kinds);
        self::assertSame(array_keys(PILOT_USAGE_KINDS), $kinds[1]);
        $page = (string) file_get_contents(__DIR__ . '/../../app/core/admin_v2.php');
        foreach (['english', 'french'] as $language) {
            $texts = include __DIR__ . '/../../app/includes/language/' . $language . '.php';
            foreach ($kinds[1] as $kind) {
                foreach (['', 'n_%_one', 'n_%_many', 'roles_', 'people_', $kind === 'make' ? '' : 'items_'] as $part) {
                    $key = 'pilot_usage_' . (str_contains($part, '%') ? str_replace('%', $kind, $part) : $part . $kind);
                    self::assertNotSame('', $texts[$key] ?? '', $language . ' ' . $key);
                    self::assertStringContainsString("'" . $key . "'", $page);
                }
            }
        }
    }
}
