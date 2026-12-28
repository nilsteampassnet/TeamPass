<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_search_logic.php';

/**
 * Searches an administrator builds: what is asked is checked, and only the rows that meet it are found.
 */
final class PilotSearchLogicTest extends TestCase
{
    /** @return array<string, array<string, array{kind: string, choices: array<int, string>}>> */
    private static function offered(): array
    {
        return array_map(static fn (array $fields): array => array_map(static fn (string $kind): array => ['kind' => $kind, 'choices' => $kind === 'choice' ? ['weak', 'good'] : []], $fields), PILOT_SEARCHES);
    }

    /** @param array<string, mixed> $condition */
    private static function asks(array $condition): bool
    {
        return pilotSearchAsked(['subject' => 'items', 'conditions' => [$condition]], self::offered()) !== null;
    }

    public function testASearchAsksOnlyWhatIsOffered(): void
    {
        $asked = pilotSearchAsked(['subject' => 'items'], self::offered());
        self::assertSame(['subject' => 'items', 'any' => false, 'conditions' => [], 'columns' => PILOT_SEARCH_SHOWN['items'], 'sort' => 'label', 'down' => false], $asked);
        $asked = pilotSearchAsked(['subject' => 'items', 'columns' => ['due', 'label', 'pw'], 'sort' => 'pw', 'any' => true, 'down' => 1, 'conditions' => [['field' => 'readers', 'way' => 'least', 'value' => '10']]], self::offered());
        self::assertSame([['label', 'due'], 'label', true, false, 10], [$asked['columns'], $asked['sort'], $asked['any'], $asked['down'], $asked['conditions'][0]['value']]);
        self::assertNull(pilotSearchAsked(['subject' => 'users'], self::offered()));
        self::assertNull(pilotSearchAsked(['subject' => 'items', 'conditions' => array_fill(0, PILOT_SEARCH_CONDITIONS + 1, ['field' => 'due', 'way' => 'never'])], self::offered()));
    }

    /** A condition left out silently would answer another question. */
    public function testAConditionThatCannotBeReadIsRefused(): void
    {
        self::assertTrue(self::asks(['field' => 'label', 'way' => 'has', 'value' => 'vpn']));
        self::assertTrue(self::asks(['field' => 'strength', 'way' => 'is', 'value' => 'weak']));
        self::assertTrue(self::asks(['field' => 'due', 'way' => 'until', 'value' => '2026-12-31']));
        self::assertTrue(self::asks(['field' => 'opened', 'way' => 'never']));
        foreach ([
            ['field' => 'pw', 'way' => 'has', 'value' => 'a'], ['field' => 'label', 'way' => 'least', 'value' => '1'], ['field' => 'label', 'way' => 'has', 'value' => ' '],
            ['field' => 'strength', 'way' => 'is', 'value' => 'x'], ['field' => 'due', 'way' => 'until', 'value' => '2026-02-30'], ['field' => 'due', 'way' => 'older', 'value' => '-1'],
            ['field' => 'readers', 'way' => 'most', 'value' => ['1']], 'x', ['field' => ['a']],
        ] as $condition) {
            self::assertFalse(self::asks((array) $condition), (string) json_encode($condition));
        }
    }

    public function testARowMeetsItsConditions(): void
    {
        $now = (int) strtotime('2026-12-27 12:00');
        $row = ['label' => 'Réseau VPN', 'strength' => 'weak', 'readers' => 4, 'changed' => (int) strtotime('2026-12-01 09:00'), 'opened' => 0, 'due' => (int) strtotime('2027-01-05')];
        $keeps = static fn (string $field, string $way, string|int $value = ''): bool => pilotSearchKeeps($row, [['field' => $field, 'way' => $way, 'value' => $value]], false, $now);
        self::assertSame([true, false, true, false], [$keeps('label', 'has', 'reseau'), $keeps('label', 'hasnot', 'vpn'), $keeps('label', 'is', 'réseau vpn'), $keeps('label', 'is', 'réseau')]);
        self::assertSame([true, false], [$keeps('strength', 'is', 'weak'), $keeps('strength', 'isnot', 'weak')]);
        self::assertSame([true, true, false], [$keeps('readers', 'least', 4), $keeps('readers', 'most', 4), $keeps('readers', 'least', 5)]);
        self::assertSame([true, false, true, false], [$keeps('changed', 'last', 30), $keeps('changed', 'last', 7), $keeps('changed', 'older', 7), $keeps('changed', 'older', 30)]);
        self::assertSame([true, true, false], [$keeps('changed', 'from', '2026-12-01'), $keeps('changed', 'until', '2026-12-01'), $keeps('changed', 'until', '2026-11-30')]);
        self::assertSame([true, false, false], [$keeps('due', 'next', 30), $keeps('due', 'next', 5), $keeps('due', 'last', 30)]);
        // Never opened is not "opened long ago"
        self::assertSame([true, false, false, false], [$keeps('opened', 'never'), $keeps('opened', 'older', 1), $keeps('opened', 'until', '2026-12-31'), $keeps('changed', 'never')]);
    }

    public function testAllTheConditionsOrOneOfThem(): void
    {
        $conditions = [['field' => 'n', 'way' => 'least', 'value' => 5], ['field' => 'n', 'way' => 'most', 'value' => 1]];
        $found = static fn (bool $any): array => array_values(array_filter([0, 3, 9], static fn (int $n): bool => pilotSearchKeeps(['n' => $n], $conditions, $any, 0)));
        self::assertSame([[], [0, 9]], [$found(false), $found(true)]);
        self::assertSame([true, true], [pilotSearchKeeps([], [], true, 0), pilotSearchKeeps([], [], false, 0)]);
    }

    public function testWhatHasNoValueComesLast(): void
    {
        $sorted = static fn (array $values, bool $down): array => array_column(pilotSearchSort(array_map(static fn (string|int $value): array => ['v' => $value], $values), 'v', $down), 'v');
        self::assertSame([3, 20, 0], $sorted([0, 20, 3], false));
        self::assertSame([20, 3, 0], $sorted([0, 20, 3], true));
        self::assertSame(['Été', 'srv2', 'SRV10', ''], $sorted(['', 'SRV10', 'srv2', 'Été'], false));
    }

    public function testTwoFoldersOfTheSameNameAreToldApart(): void
    {
        self::assertSame([1 => 'A', 2 => 'A / Web', 3 => 'B', 4 => 'B / Web'], pilotFolderPaths([
            ['id' => 1, 'parent' => 0, 'name' => 'A'], ['id' => 2, 'parent' => 1, 'name' => 'Web'], ['id' => 3, 'parent' => 0, 'name' => 'B'], ['id' => 4, 'parent' => 3, 'name' => 'Web'],
        ]));
    }

    public function testEveryFieldAndChoiceIsNamed(): void
    {
        preg_match_all("/'(\w+)' => \[('[a-z', 0-9]+')\],/", (string) strstr((string) strstr((string) file_get_contents(__DIR__ . '/../../app/sources/pilot_search.functions.php'), '$choices = ['), '$offered', true), $lists, PREG_SET_ORDER);
        foreach (['english', 'french'] as $language) {
            $texts = include __DIR__ . '/../../app/includes/language/' . $language . '.php';
            foreach (PILOT_SEARCHES as $subject => $fields) {
                self::assertNotSame('', $texts['pilot_subject_' . $subject] ?? '');
                self::assertSame([], array_diff(PILOT_SEARCH_SHOWN[$subject], array_keys($fields)));
                foreach (array_keys($fields) as $field) {
                    self::assertNotSame('', $texts['pilot_col_' . $field] ?? '', $field);
                }
            }
            foreach (array_merge(...array_values(PILOT_SEARCH_WAYS)) as $way) {
                self::assertNotSame('', $texts['pilot_way_to_' . $way] ?? '', $way);
            }
            foreach ($lists as [, $field, $choices]) {
                foreach (explode(', ', str_replace("'", '', $choices)) as $choice) {
                    $key = match ($field) {
                        'strength', 'breach', 'state' => 'pilot_pick_' . $field . '_' . $choice,
                        'origin' => 'pilot_origin_' . $choice,
                        default => $choice,
                    };
                    self::assertNotSame('', $texts[$key] ?? '', $key);
                }
            }
        }
        self::assertCount(6, $lists);
    }

    /** What an item protects is never read, and neither are the personal ones. */
    public function testNoSecretAndNoPersonalItemIsRead(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/pilot_search.functions.php');
        self::assertStringContainsString('i.perso = 0', $source);
        self::assertStringContainsString('i.inactif = 0 AND i.deleted_at IS NULL', $source);
        self::assertDoesNotMatchRegularExpression('/\bi\.(?:pw|pw_iv|description|url|login|email)\b/', $source);
        $handler = (string) file_get_contents(__DIR__ . '/../../app/sources/pilot.queries.php');
        $case = substr($handler, (int) strpos($handler, "case 'pilot_search':"), 1400);
        self::assertLessThan(strpos($case, 'pilotKeepSearch('), strpos($case, "compliance_reports_enabled"));
        self::assertStringContainsString("'pilot_search_written'", $case);
    }
}
