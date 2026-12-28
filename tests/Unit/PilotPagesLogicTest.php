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
                foreach (array_merge([$rule['switch'] ?? null], ...array_map('pilotKnobSettings', array_values($rule['knobs'] ?? []))) as $setting) {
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
                    self::assertSame(isset($rule['needs']) || isset($rule['any']) || isset($rule['filled']), isset($texts['pilot_rule_' . $id . '_idle']), $id);
                    preg_match_all('/#([a-z]+)#/', $texts['pilot_rule_' . $id] ?? '', $marks);
                    self::assertEqualsCanonicalizing(array_keys($rule['knobs'] ?? []), $marks[1], $language . ' ' . $id);
                    foreach ($rule['knobs'] ?? [] as $name => $knob) {
                        $words = isset($knob['map']) ? array_keys($knob['map']) : (isset($knob['unit']) || isset($knob['moment']) || isset($knob['day']) ? [] : $knob['values'] ?? []);
                        foreach ($words as $value) {
                            self::assertArrayHasKey('pilot_rule_' . $name . '_' . $value, $texts);
                        }
                        if (isset($knob['unit'])) {
                            self::assertArrayHasKey('pilot_rule_' . $knob['unit'] . '_one', $texts);
                            self::assertArrayHasKey('pilot_rule_' . $knob['unit'] . '_many', $texts);
                            self::assertSame(in_array('0', $knob['values'], true), isset($knob['none']), $id . ' ' . $name);
                            self::assertTrue(isset($knob['none']) === false || isset($texts['pilot_rule_' . $knob['none']]), $id . ' ' . $name);
                        }
                    }
                }
            }
            foreach (PILOT_FIELDS as $parts) {
                foreach (array_merge(...array_map('array_values', array_values($parts))) as $fields) {
                    foreach ($fields as $setting => $field) {
                        self::assertNotSame('', trim((string) ($texts[$field['label']] ?? '')), $setting);
                        foreach (is_array($field['kind']) ? $field['kind'] : [] as $choice) {
                            self::assertArrayHasKey(($field['words'] ?? 'pilot_choice_') . strtolower(str_replace('-', '_', $choice)), $texts);
                        }
                        if ($field['kind'] === 'secret') {
                            self::assertArrayHasKey('pilot_secret_' . $setting, $texts);
                        }
                    }
                }
            }
            // Each change is told by its name in the journal
            foreach (PILOT_SETTINGS as $setting) {
                self::assertTrue(isset($texts['pilot_setting_' . $setting]) || isset($texts[$setting]) || isset($texts['settings_' . $setting]), $setting);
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

    public function testAValueTypedStaysBetweenItsBounds(): void
    {
        $keep = PILOT_RULES['backups']['nightly']['knobs']['keep'];
        self::assertTrue(pilotKnobTakes($keep, '45'));
        foreach (['', '0', '-1', '045', '3651', '1e2', "45\n"] as $value) {
            self::assertFalse(pilotKnobTakes($keep, $value), $value);
        }
        $hour = PILOT_RULES['backups']['nightly']['knobs']['hour'];
        self::assertTrue(pilotKnobTakes($hour, '23:59'));
        foreach (['24:00', '7:00', '07:60', ''] as $value) {
            self::assertFalse(pilotKnobTakes($hour, $value), $value);
        }
    }

    public function testTheDayOfABackupIsOnlyAskedWhenItCounts(): void
    {
        $knobs = self::rules('backups', ['bck_scheduled_frequency' => 'weekly', 'bck_scheduled_dow' => '5'])['nightly']['knobs'];
        self::assertSame('5', $knobs['dow']['value']);
        self::assertSame(['often' => 'weekly'], $knobs['dow']['with']);
        self::assertSame(['often' => 'monthly'], $knobs['dom']['with']);
    }

    public function testOneChoiceWritesSeveralSettings(): void
    {
        $stored = ['bck_externalized_enabled' => '1', 'bck_externalized_run_after_scheduled' => '1', 'bck_externalized_schedule_enabled' => '0'];
        self::assertSame('after', self::rules('backups', $stored)['offsite']['knobs']['trigger']['value']);
        self::assertSame('hand', self::rules('backups', ['bck_externalized_run_after_scheduled' => '0'] + $stored)['offsite']['knobs']['trigger']['value']);
        self::assertEquals(
            ['bck_externalized_run_after_scheduled' => '0', 'bck_externalized_schedule_enabled' => '1'],
            pilotRuleSettings('backups', pilotRules('backups', $stored, self::say()), ['offsite' => ['knobs' => ['trigger' => 'own']]])
        );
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

    public function testARightAboveTheOneOfItsWriterIsFound(): void
    {
        // In the folder 11, the writer can neither edit nor delete
        $below = static fn (string $type): array => in_array($type, ['W', 'ND', 'NE'], true) ? [11] : [];
        self::assertFalse(pilotRightsExceed(['1:10' => 'W', '1:11' => 'R', '2:11' => 'NDNE', '3:11' => ''], $below));
        self::assertTrue(pilotRightsExceed(['1:10' => 'W', '1:11' => 'W'], $below));
        self::assertTrue(pilotRightsExceed(['1:11' => 'R', '11:10' => 'W', '2:11' => 'ND'], $below));
        // The number of a role is not the one of a folder
        self::assertFalse(pilotRightsExceed(['11:10' => 'W'], $below));
    }

    public function testARuleThatLacksSomethingIsIdle(): void
    {
        self::assertNotSame('', self::rules('signin')['asked']['idle']);
        self::assertSame('', self::rules('signin', ['yubico_authentication' => '1'])['asked']['idle']);
        $filled = ['ldap_hosts' => 'ldap.example.org', 'ldap_bdn' => 'dc=example', 'ldap_type' => 'OpenLDAP'];
        self::assertSame('', self::rules('directories', $filled)['ldap']['idle']);
        // The installer stores 0 where nothing was filled in
        self::assertNotSame('', self::rules('directories', ['ldap_bdn' => '0'] + $filled)['ldap']['idle']);
    }

    public function testARuleCanNameSeveralRoles(): void
    {
        $rules = pilotRules('signin', ['mfa_for_roles' => '["3","2"]', 'duo' => '1'], self::say());
        $write = static fn (string $roles): ?array => pilotRuleSettings('signin', $rules, ['asked' => ['on' => null, 'knobs' => ['roles' => $roles]]]);
        self::assertSame(['mfa_for_roles' => '[2,5]'], array_map(static fn (string $value): string => str_replace('"', '', $value), (array) $write('2,5')));
        self::assertSame(['mfa_for_roles' => ''], $write(''));
        self::assertNull($write('2,x'));
    }

    public function testFieldsAreCheckedByKind(): void
    {
        self::assertSame(
            ['settings' => ['ldap_hosts' => 'ldap.example.org', 'ldap_port' => '636'], 'secrets' => ['ldap_password' => ' s3cret ']],
            pilotFieldsAsked('directories', ['ldap_hosts' => ' ldap.example.org ', 'ldap_port' => '636', 'ldap_password' => ' s3cret '])
        );
        // An empty secret keeps the one stored
        self::assertSame(['settings' => [], 'secrets' => []], pilotFieldsAsked('directories', ['ldap_password' => '']));
        foreach ([['ldap_port' => '99999'], ['ldap_ssl' => 'yes'], ['ldap_type' => 'Other'], ['ldap_hosts' => "a\nb"], ['maintenance_mode' => '1'], ['ldap_hosts' => ['a']], [], 'ldap'] as $asked) {
            self::assertNull(pilotFieldsAsked('directories', $asked));
        }
        self::assertNull(pilotFieldsAsked('blocks', ['ldap_port' => '636']));
    }

    public function testASecretNeverReachesTheBrowser(): void
    {
        $fields = pilotFields('directories', 'ldap', ['ldap_password' => 'sealed', 'ldap_username' => '0'], self::say());
        self::assertSame(['', true], [$fields['bind'][1]['value'], $fields['bind'][1]['kept']]);
        self::assertSame('', $fields['bind'][0]['value']);
        self::assertStringNotContainsString('sealed', (string) json_encode($fields));
    }

    public function testAnAddressAndAStepAreRead(): void
    {
        self::assertSame(['blacklist', '10.0.0.0/24'], pilotNetworkKey('blacklist:10.0.0.0/24'));
        self::assertSame(['door', 'role'], [pilotTestStep('ldap_step_allowed_group'), pilotTestStep('ldap_step_other')]);
    }

    public function testTheRefusalOfADirectoryIsUnderstood(): void
    {
        $expired = pilotDirectoryTrouble('entra', "invalid_client\nAADSTS7000222: The provided client secret keys are expired. Trace ID: 1-2 Correlation ID: 3", true);
        self::assertSame(['state' => 'down', 'why' => 'expired', 'detail' => 'invalid_client AADSTS7000222: The provided client secret keys are expired.'], $expired);
        foreach ([
            ['entra', 'invalid_client AADSTS7000215: Invalid client secret', true, 'down', 'refused'],
            ['entra', 'cURL error 28: timed out', false, 'down', 'silent'],
            ['entra', 'Invalid tenant_id provided.', true, 'down', 'error'],
            ['ldap', 'Error - LDAP bind : Invalid credentials', true, 'down', 'refused'],
            ['ldap', "Error - LDAP bind : Can't contact LDAP server", true, 'down', 'silent'],
            ['ldap', 'Error - LDAP connection : Unable to start TLS', true, 'down', 'silent'],
            ['generic', 'invalid_client', true, 'down', 'refused'],
            ['generic', 'unsupported_grant_type', true, 'unknown', 'error'],
            ['generic', 'cURL error 6: Could not resolve host', false, 'down', 'silent'],
        ] as [$kind, $message, $answers, $state, $why]) {
            $found = pilotDirectoryTrouble($kind, $message, $answers);
            self::assertSame([$state, $why], [$found['state'], $found['why']], $message);
        }
    }

    public function testTheRightsOnTheApiOnlyChangeWhereTheyAreAsked(): void
    {
        self::assertSame('10101', pilotApiRightsAfter('10001', ['update' => true]));
        self::assertSame('01000', pilotApiRightsAfter('11001', ['read' => false, 'pin' => false, 'admin' => true]));
        // Anything but true or false is not an answer
        self::assertSame('10000', pilotApiRightsAfter('10000', ['create' => '1', 'delete' => 1]));
        self::assertSame('10000', pilotApiRightsAfter('10000', 'all'));
    }

    public function testTheOriginsAreWrittenAsTheApiComparesThem(): void
    {
        self::assertSame('', pilotOrigins(' '));
        self::assertSame(
            'chrome-extension://abcdef,https://portal.example.com:8443',
            pilotOrigins("chrome-extension://ABCDEF ;\nhttps://portal.example.com:8443/, https://portal.example.com:8443")
        );
        foreach (['*', 'portal.example.com', 'https://portal.example.com/path', 'https://a b', "https://x.example\"><i>", 'https://user@x.example'] as $wrong) {
            self::assertNull(pilotOrigins($wrong), $wrong);
        }
    }

    public function testTheNameOfTheServerIsTakenFromWhatIsPasted(): void
    {
        self::assertSame('teampass.example.com', pilotServerName(' https://TeamPass.example.com:8443/teampass/index.php '));
        self::assertSame('localhost', pilotServerName('localhost'));
        self::assertSame('', pilotServerName(' '));
        foreach (['team pass', 'exa"mple.com', '-a.example', 'a/b'] as $wrong) {
            self::assertNull(pilotServerName($wrong), $wrong);
        }
        self::assertSame('teampass.example.com', pilotServerNameOf('https://teampass.example.com/x'));
        self::assertSame('teampass', pilotServerNameOf('http://localhost/teampass'));
        self::assertSame('localhost', pilotServerNameOf('http://localhost/index.php'));
        self::assertSame('localhost', pilotServerNameOf(''));
    }

    public function testTheAccessOfTheNewAccountsHoldsTwoSettings(): void
    {
        $settings = ['api' => '1', 'api_enabled_for_new_users' => '1', 'api_new_users_can_create' => '1', 'api_new_users_can_update' => '0'];
        $say = static fn (string $key): string => $key;
        $rules = pilotRules('api', $settings, $say);
        self::assertSame('create', array_column($rules, null, 'id')['fresh']['knobs']['may']['value']);
        $asked = pilotRuleSettings('api', $rules, ['fresh' => ['on' => true, 'knobs' => ['may' => 'both']]]);
        self::assertSame('1', $asked['api_new_users_can_update'] ?? null);
        // A phone cannot be paired as long as the database is not up to date
        self::assertNotSame('', array_column($rules, null, 'id')['phone']['idle']);
        self::assertSame('', array_column(pilotRules('api', $settings + ['@pairing' => 1], $say), null, 'id')['phone']['idle']);
    }
}
