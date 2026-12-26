<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_pages_logic.php';

/**
 * Pages of the control centre that settle something: what the browser asks is checked before it is written.
 */
final class PilotPagesLogicTest extends TestCase
{
    private static function say(): callable
    {
        return static fn (string $key, array $values = []): string => $values === [] ? $key : $key . ' ' . implode('|', $values);
    }

    private static function rules(string $page, array $settings = []): array
    {
        return array_column(pilotRules($page, $settings, self::say()), null, 'id');
    }

    public function testEveryRuleWritesASettingTheControlCentreMayWriteAndUndo(): void
    {
        foreach (PILOT_RULES as $page => $rules) {
            self::assertContains($page, PILOT_STARTS);
            foreach ($rules as $rule) {
                foreach (array_merge([$rule['switch'] ?? null], array_column($rule['knobs'] ?? [], 'setting')) as $setting) {
                    if ($setting !== null) {
                        self::assertContains($setting, PILOT_SETTINGS);
                    }
                }
                if (isset($rule['switch'])) {
                    self::assertContains($rule['switch'], PILOT_SWITCHES);
                }
            }
        }
    }

    public function testEveryRuleHasItsSentenceInBothLanguages(): void
    {
        foreach (['english', 'french'] as $language) {
            $texts = include __DIR__ . '/../../app/includes/language/' . $language . '.php';
            foreach (PILOT_RULES as $rules) {
                foreach ($rules as $id => $rule) {
                    self::assertNotSame('', $texts['pilot_rule_' . $id . '_help'] ?? '', $id);
                    self::assertTrue(isset($rule['needs']) === false || isset($texts['pilot_rule_' . $id . '_idle']), $id);
                    preg_match_all('/#([a-z]+)#/', $texts['pilot_rule_' . $id] ?? '', $marks);
                    self::assertEqualsCanonicalizing(array_keys($rule['knobs'] ?? []), $marks[1], $language . ' ' . $id);
                    foreach ($rule['knobs'] ?? [] as $name => $knob) {
                        foreach (ctype_digit($knob['default']) ? [] : $knob['values'] as $value) {
                            self::assertArrayHasKey('pilot_rule_' . $name . '_' . $value, $texts);
                        }
                    }
                }
            }
            foreach (PILOT_RIGHTS as $right) {
                self::assertArrayHasKey('pilot_right_' . (strtolower($right) ?: 'none'), $texts);
            }
            foreach (PILOT_ACCOUNT_STATES as $state) {
                self::assertArrayHasKey('pilot_account_' . $state, $texts);
            }
        }
    }

    public function testAValueSetElsewhereStaysOffered(): void
    {
        $days = self::rules('accounts', ['inactive_users_mgmt_inactivity_days' => '45'])['asleep']['knobs']['days'];
        self::assertSame('45', $days['value']);
        self::assertSame(['30', '45', '60', '90', '180', '365'], array_column($days['choices'], 'id'));
        self::assertSame('90', self::rules('accounts')['asleep']['knobs']['days']['value']);
        self::assertSame('restrictive', self::rules('rights', ['roles_access_resolution' => 'anything'])['several']['knobs']['winner']['value']);
    }

    public function testARuleThatNeedsAnotherSaysSo(): void
    {
        self::assertNotSame('', self::rules('accounts')['mark']['idle']);
        self::assertSame('', self::rules('accounts', ['leaver_risk_enabled' => '1'])['mark']['idle']);
    }

    public function testOnlyWhatChangesIsWritten(): void
    {
        $rules = pilotRules('accounts', ['inactive_users_mgmt_enabled' => '0'], self::say());
        self::assertSame(
            ['inactive_users_mgmt_enabled' => '1', 'inactive_users_mgmt_inactivity_days' => '180'],
            pilotRuleSettings('accounts', $rules, ['asleep' => ['on' => true, 'knobs' => ['days' => '180', 'grace' => '7']]])
        );
        self::assertSame([], pilotRuleSettings('accounts', $rules, ['asleep' => ['on' => false, 'knobs' => ['days' => '90']]]));
    }

    public function testWhatIsNotOfferedIsRefused(): void
    {
        $rules = pilotRules('accounts', [], self::say());
        self::assertNull(pilotRuleSettings('accounts', $rules, ['asleep' => ['on' => true, 'knobs' => ['days' => '1']]]));
        self::assertNull(pilotRuleSettings('accounts', $rules, ['asleep' => ['on' => true, 'knobs' => ['other' => '90']]]));
        self::assertNull(pilotRuleSettings('accounts', $rules, ['maintenance_mode' => ['on' => true]]));
        self::assertNull(pilotRuleSettings('accounts', $rules, 'asleep'));
    }

    public function testSomebodyCanHoldSeveralRoles(): void
    {
        self::assertSame([2, 3, 7], pilotRolesAfter([3], [7, 2], []));
        self::assertSame([3, 5], pilotRolesAfter([2, 3], [5, 3], [2]));
        self::assertSame([], pilotRolesAfter([2], [], [2, 9]));
    }

    public function testIdsAndLogins(): void
    {
        self::assertSame([2, 3], pilotIds(['2', 3, 'x', 2, null, [4]]));
        self::assertSame([], pilotIds('2'));
        self::assertSame('nora', pilotLoginBeforeTrash('nora_deleted_1798313013'));
        self::assertSame('a_deleted_b', pilotLoginBeforeTrash('a_deleted_b'));
    }

    public function testRightsAreCheckedOneByOne(): void
    {
        $cell = ['role' => 1, 'folder' => 10, 'from' => '', 'to' => 'W'];
        self::assertSame(['before' => ['1:10' => ''], 'after' => ['1:10' => 'W']], pilotRightsAsked([$cell], [1], [10]));
        foreach ([['role' => 2], ['folder' => 11], ['to' => 'X'], ['from' => null]] as $change) {
            self::assertNull(pilotRightsAsked([$cell, $change + $cell], [1], [10]));
        }
        self::assertNull(pilotRightsAsked([], [1], [10]));
        self::assertNull(pilotRightsAsked(array_fill(0, PILOT_RIGHTS_AT_ONCE + 1, $cell), [1], [10]));
    }
}
