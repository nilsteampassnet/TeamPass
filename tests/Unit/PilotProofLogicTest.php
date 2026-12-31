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

    public function testWhatIsAskedIsBroughtBackToWhatCanBeRead(): void
    {
        $now = (int) strtotime('2026-12-26 15:00');
        $none = ['person' => 0, 'role' => 0, 'folder' => 0, 'scope' => '', 'action' => '', 'channel' => ''];
        $all = ['from' => (int) strtotime('2026-11-27'), 'to' => (int) strtotime('2026-12-27'), 'bounds' => [], 'kind' => '', 'term' => '', 'most' => 1] + $none;
        self::assertSame($all, pilotLogAsked([], $now));
        self::assertSame($all, pilotLogAsked(['own' => ['people' => [1]]], $now), 'the scope of a manager never comes from the browser');
        self::assertSame($all, pilotLogAsked(['from' => '2026-02-30', 'to' => 'x', 'kind' => 'nope', 'term' => ['a'], 'most' => '-4', 'person' => '1 OR 1', 'channel' => 'x', 'bars' => 'x'], $now));

        $some = pilotLogAsked(['from' => '2020-12-10', 'to' => '2020-12-08', 'kind' => 'refused', 'term' => ' ada ', 'most' => 9999, 'folder' => 12, 'channel' => 'api'], $now);
        self::assertSame(['2020-12-08', '2020-12-11'], [date('Y-m-d', $some['from']), date('Y-m-d', $some['to'])]);
        self::assertSame(['refused', 'ada', PILOT_LOG_SHOWN, 12, 'api'], [$some['kind'], $some['term'], $some['most'], $some['folder'], $some['channel']]);
        $day = pilotLogAsked(['from' => '2026-12-10'], $now);
        self::assertSame(86400, $day['to'] - $day['from']);
        $hours = pilotLogAsked(['from' => '2026-12-10T22', 'to' => '2026-12-10T23'], $now);
        self::assertSame(['2026-12-10 22:00', '2026-12-11 00:00'], [date('Y-m-d H:i', $hours['from']), date('Y-m-d H:i', $hours['to'])]);
    }

    /** Nothing is erased by default, nor more than what was understood and counted. */
    public function testACleanUpNeedsAPeriodAndNeverWidens(): void
    {
        $now = (int) strtotime('2026-12-26 15:00');
        $days = ['from' => '2026-12-01', 'to' => '2026-12-26'];
        self::assertSame($now, pilotLogToClean($days, $now)['to'] ?? null, 'what comes after the count stays');
        self::assertSame($now - 60, pilotLogToClean($days + ['at' => $now - 60], $now)['to'] ?? null);
        self::assertSame($now, pilotLogToClean($days + ['at' => $now + 9999], $now)['to'] ?? null);
        self::assertSame((int) strtotime('2026-12-03'), pilotLogToClean(['from' => '2026-12-01', 'to' => '2026-12-02'], $now)['to'] ?? null);
        self::assertSame(['seen', 7, 'web'], array_values(array_intersect_key(pilotLogToClean($days + ['kind' => 'seen', 'person' => 7, 'channel' => 'web'], $now) ?? [], ['kind' => 1, 'person' => 1, 'channel' => 1])));
        foreach ([[], ['from' => '2026-12-01'], ['to' => '2026-12-26'], $days + ['kind' => 'nope'], $days + ['kind' => ['seen']], $days + ['person' => '7'],
            $days + ['person' => 0], $days + ['folder' => -1], $days + ['channel' => 'x'], $days + ['scope' => 'x'], $days + ['action' => ['a']]] as $asked) {
            self::assertNull(pilotLogToClean($asked, $now), json_encode($asked) ?: '');
        }
        self::assertNotContains(PILOT_LOG_KINDS['sent']['log'], PILOT_LOG_CLEANED, 'the log of the Secure Sends has its own delay');
        self::assertSame([], array_diff(array_column(PILOT_LOG_KINDS, 'log'), PILOT_LOG_CLEANED, ['sent']));
    }

    /** The bounds go into the query as they are: numbers, in order, and not too many. */
    public function testTheBarsAreBounds(): void
    {
        $bounds = static fn (array $bars, mixed $until): array => pilotLogAsked(['bars' => $bars, 'until' => $until], 0)['bounds'];
        self::assertSame(array_map('strtotime', ['2026-12-01', '2026-12-08', '2026-12-11']), $bounds(['2026-12-01', '2026-12-08'], '2026-12-10'));
        foreach ([[['2026-12-01', '1) OR 1=1'], '2026-12-10'], [['2026-12-08', '2026-12-01'], '2026-12-10'], [['2026-12-01'], null], [[], '2026-12-10'], [[['a']], '2026-12-10']] as [$bars, $until]) {
            self::assertSame([], $bounds($bars, $until));
        }
        self::assertCount(PILOT_LOG_BARS + 1, $bounds(array_fill(0, 500, '2026-12-01'), '2026-12-10'));
    }

    /** The hour that comes twice in autumn belongs to one bar, and the day that holds it lasts 25 hours. */
    public function testAnHourThatComesTwiceIsWhole(): void
    {
        date_default_timezone_set('Europe/Paris');
        self::assertSame(7200, pilotMoment('2026-10-25T02', true) - pilotMoment('2026-10-25T02'));
        self::assertSame(90000, pilotMoment('2026-10-25', true) - pilotMoment('2026-10-25'));
        self::assertSame(82800, pilotMoment('2026-03-29', true) - pilotMoment('2026-03-29'));
        self::assertSame([null, null, null], [pilotMoment('2026-12-01T24'), pilotMoment("2026-12-01\n"), pilotMoment(20261201)]);
    }

    public function testEventsAreCountedInTheirBar(): void
    {
        $bars = pilotLogBars([['kind' => 'seen', 'bar' => '1', 'n' => '3'], ['kind' => 'seen', 'bar' => '1', 'n' => '2'], ['kind' => 'entry', 'bar' => '2', 'n' => '1'], ['kind' => 'entry', 'bar' => '9', 'n' => '9'], ['kind' => 'entry', 'bar' => '0', 'n' => '9']], 2);
        self::assertCount(2, $bars);
        self::assertSame([5, 0, 1], [$bars[0]['seen'], $bars[0]['entry'], array_sum($bars[1])]);
        self::assertSame([], pilotLogBars([], 0));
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
        // Read twice, and only to answer yes or no: a password was changed, the API was used
        self::assertSame(2, preg_match_all('/raison/', $source));
        foreach (['is_password', 'is_api'] as $answer) {
            self::assertStringContainsString('CASE WHEN l.raison LIKE %s THEN 1 ELSE 0 END AS ' . $answer, $source);
        }
    }

    /** The person who asks is only given to the pages that expect them: given to the reviews, it stopped the page (issue #5581). */
    public function testEachPageReceivesWhatItExpects(): void
    {
        $sources = __DIR__ . '/../../app/sources/';
        $handler = (string) file_get_contents($sources . 'pilot.queries.php');
        $code = implode("\n", array_map('file_get_contents', glob($sources . 'pilot*.functions.php') ?: []));
        foreach (['pages' => [], 'personalPages' => ['int $userId']] as $name => $expected) {
            self::assertSame(1, preg_match('/^\$' . $name . ' = \[(.*?)\];/ms', $handler, $list), $name);
            preg_match_all("/'\w+' => '(\w+)'/", $list[1], $functions);
            self::assertNotEmpty($functions[1], $name);
            foreach ($functions[1] as $function) {
                self::assertSame(1, preg_match('/^function ' . $function . '\(([^)]*)\)/m', $code, $signature), $function);
                $parameters = array_map('trim', explode(',', $signature[1]));
                // What has a default value is not given
                $needed = array_values(array_filter($parameters, static fn (string $parameter): bool => str_contains($parameter, '=') === false));
                self::assertSame(['array $SETTINGS', 'Language $lang', ...$expected], $needed, $function);
            }
        }
        self::assertStringContainsString('$pages[$view]($SETTINGS, $lang);', $handler);
        self::assertStringContainsString('$personalPages[$view]($SETTINGS, $lang, $userId);', $handler);
    }
}
