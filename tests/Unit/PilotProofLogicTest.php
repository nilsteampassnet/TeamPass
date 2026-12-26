<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_proof_logic.php';

/**
 * Pages of the control centre that hold the evidence: what the logs are asked, and how they are counted.
 */
final class PilotProofLogicTest extends TestCase
{
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Kathmandu');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    public function testOnlyTheDaysDrawnAreRead(): void
    {
        $now = (int) strtotime('2026-12-26 15:00');
        $first = (int) strtotime('2026-11-27');
        $all = ['first' => $first, 'from' => $first, 'to' => (int) strtotime('2026-12-27'), 'kind' => '', 'term' => '', 'most' => 1];
        self::assertSame($all, pilotLogAsked([], $now));
        self::assertSame($all, pilotLogAsked(['from' => '2020-01-01', 'to' => 'x', 'kind' => 'nope', 'term' => ['a'], 'most' => '-4'], $now));

        $some = pilotLogAsked(['from' => '2026-12-10', 'to' => '2026-12-08', 'kind' => 'refused', 'term' => ' ada ', 'most' => 9999], $now);
        self::assertSame(['2026-12-08', '2026-12-11'], [date('Y-m-d', $some['from']), date('Y-m-d', $some['to'])]);
        self::assertSame(['refused', 'ada', PILOT_LOG_SHOWN], [$some['kind'], $some['term'], $some['most']]);
        $day = pilotLogAsked(['from' => '2026-12-10'], $now);
        self::assertSame(86400, $day['to'] - $day['from']);
    }

    /** The day starts at midnight where the server is, even with an offset of 45 minutes. */
    public function testEventsAreCountedInTheirDay(): void
    {
        $first = (int) strtotime('2026-11-27');
        $slice = static fn (string $time): int => intdiv((int) strtotime($time), PILOT_LOG_SLICE);
        $days = pilotLogDays([
            ['kind' => 'seen', 'slice' => $slice('2026-11-27 23:59'), 'n' => '3'],
            ['kind' => 'seen', 'slice' => $slice('2026-11-28 00:01'), 'n' => '2'],
            ['kind' => 'entry', 'slice' => $slice('2026-11-28 12:00'), 'n' => '1'],
            ['kind' => 'entry', 'slice' => $slice('2026-01-01 12:00'), 'n' => '9'],
        ], $first);
        self::assertCount(PILOT_LOG_DAYS, $days);
        self::assertSame(['2026-11-27', '2026-12-26'], [$days[0]['day'], $days[29]['day']]);
        self::assertSame([3, 2, 1, 0], [$days[0]['counts']['seen'], $days[1]['counts']['seen'], $days[1]['counts']['entry'], array_sum($days[2]['counts'])]);
    }

    public function testEachActionIsToldInBothLanguages(): void
    {
        $say = static fn (string $key, array $marks = []): string => $key . implode('', $marks);
        self::assertSame('pilot_log_link', pilotLogSentence('at_shown', false, true, $say));
        self::assertSame('pilot_log_password', pilotLogSentence('at_modification', true, false, $say));
        self::assertSame('pilot_log_at_delete', pilotLogSentence('at_delete', false, false, $say));
        self::assertSame('pilot_log_otherat_manual', pilotLogSentence('at_manual', false, false, $say));
        foreach (['english', 'french'] as $language) {
            $texts = include __DIR__ . '/../../app/includes/language/' . $language . '.php';
            foreach (PILOT_LOG_TOLD as $action) {
                self::assertStringContainsString('#who#', $texts['pilot_log_' . $action] ?? '', $action);
                self::assertStringContainsString('#what#', $texts['pilot_log_' . $action], $action);
            }
            foreach (array_keys(PILOT_LOG_KINDS) as $kind) {
                self::assertNotSame('', $texts['pilot_logs_' . $kind] ?? '', $kind);
            }
        }
    }

    public function testSomebodyCountsInEachOfTheirRoles(): void
    {
        $ranks = pilotLogRanks([7 => 5, 8 => 9, 9 => 1], [7 => [1, 2], 8 => [2, 2], 9 => []], 2);
        self::assertSame(['people' => [8 => 9, 7 => 5], 'roles' => [2 => 14, 1 => 5]], $ranks);
    }

    /** What a change holds can be the value itself: the page and the file never read it. */
    public function testTheDetailsOfAChangeStayOut(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/pilot_proof.functions.php');
        self::assertStringNotContainsString('old_value', $source);
        self::assertSame(1, preg_match_all('/raison/', $source));
        self::assertStringContainsString("CASE WHEN l.raison LIKE %s THEN 1 ELSE 0 END AS is_password", $source);
    }
}
