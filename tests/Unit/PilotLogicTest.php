<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_pages_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_views_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_gauges_logic.php';

/**
 * Rules of the control centre: what is deduced from the use, and what is proposed.
 */
final class PilotLogicTest extends TestCase
{
    private const SETTINGS = [
        'google_authentication' => '1', 'mfa_for_roles' => '["2"]', 'admin_2fa_required' => '0', 'otv_is_enabled' => '1',
        'otv_expiration_period' => '7', 'password_overview_delay' => '4', 'inactive_users_mgmt_enabled' => '0', 'api' => '1',
        'api_enabled_for_new_users' => '1', 'allow_print' => '1', 'roles_allowed_to_print_select' => '["2","3","4"]',
        'max_parallel_tasks' => '2', 'syslog_enable' => '1', 'aes_v2_write_enabled' => '1',
    ];

    /** A key and its values, so that a test reads what was said without the language files. */
    private static function say(): callable
    {
        return static fn (string $key, array $values = []): string => $values === [] ? $key : $key . ' ' . implode('|', $values);
    }

    private static function person(array $change = []): array
    {
        return $change + ['id' => 1, 'admin' => false, 'roles' => [2], 'mfa' => true, 'factor' => false, 'away' => 1, 'api' => false, 'apiAllowed' => false, 'prints' => 0, 'auth' => 'local'];
    }

    private static function facts(array $change = [], array $server = []): array
    {
        return $change + [
            'people' => [self::person()], 'roles' => [2 => 'Infra', 3 => 'Finance', 4 => 'Support'], 'sensitiveRoles' => [2, 3],
            'links' => [], 'shown' => [], 'covered' => 30, 'refused' => 0, 'signed' => 5, 'signedApi' => 1, 'attacker' => null, 'locked' => [], 'chores' => [],
            'leaver' => null, 'review' => null,
            'server' => $server + [
                'pause' => null, 'cronAge' => 60, 'backupDays' => 1, 'backupAt' => 1, 'backupDate' => 'yesterday', 'backupPlanned' => true, 'altered' => 0,
                'cores' => 4, 'parallel' => 2, 'waited' => 0, 'redis' => 'none', 'gcm' => true, 'live' => 'on', 'liveAddress' => '', 'redisAddress' => '',
                'load' => '1', 'memory' => '1', 'disk' => '1', 'fpm' => true, 'queue' => 0, 'failed' => 0, 'online' => 1, 'syslog' => true, 'directory' => '',
                'api' => true, 'apiHttps' => true, 'base' => 'MariaDB', 'latency' => '1', 'size' => '1', 'written' => true, 'keyIsFine' => true, 'mail' => '',
                'mailWaiting' => 0, 'linux' => null, 'linuxFailed' => 0,
            ],
        ];
    }

    private static function decisions(array $facts, array $settings = []): array
    {
        $settings += self::SETTINGS;

        return pilotDecisions($settings, $facts, pilotFaders($settings, $facts, self::say()), self::say());
    }

    public function testADirectoryThatNoLongerWorksIsToldEverywhere(): void
    {
        $facts = self::facts([], ['directory' => 'LDAP, OAuth2', 'directoryDown' => ['oauth' => 'expired']]);
        $decision = self::decisions($facts)['directory'];
        self::assertSame(['error', 'oauth', 'directory'], [$decision['tone'], $decision['page'], $decision['organ']]);
        self::assertSame('people', pilotTopicOf('directory'));
        $organ = array_column(pilotOrgans($facts, [], self::say()), null, 'id')['directory'];
        self::assertSame(['down', 'oauth'], [$organ['state'], $organ['page']]);

        $fine = self::facts([], ['directory' => 'LDAP', 'directoryDown' => []]);
        self::assertArrayNotHasKey('directory', self::decisions($fine));
        self::assertSame('on', array_column(pilotOrgans($fine, [], self::say()), null, 'id')['directory']['state']);
    }

    public function testAQuietInstanceAsksNothing(): void
    {
        self::assertSame([], self::decisions(self::facts(['people' => [self::person(['factor' => true, 'prints' => 1, 'roles' => [2, 3, 4]])]]), ['mfa_for_roles' => '[2,3]', 'admin_2fa_required' => '1', 'roles_allowed_to_print_select' => '[2]']));
    }

    public function testEveryDecisionStandsInOneSubject(): void
    {
        $placed = array_merge(...array_values(array_column(PILOT_TOPICS, 'decisions')));
        self::assertSame($placed, array_values(array_unique($placed)));
        self::assertEqualsCanonicalizing(PILOT_ORDER, array_merge($placed, ['watch']));
        self::assertSame('pause', PILOT_ORDER[0]);
        self::assertSame('security', pilotTopicOf('links'));
        self::assertSame('rules', pilotTopicOf('watch'));
        self::assertEqualsCanonicalizing(PILOT_STARTS, array_merge(array_keys(PILOT_TOPICS), array_keys(PILOT_RULES), ['today', 'rules']));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function gauges(array $figures = [], array $change = [], array $past = [], array $waiting = []): array
    {
        $figures += [
            'locked' => 0, 'asleep' => 0, 'factor' => 100, 'weak' => 0, 'expired' => 0, 'disk' => 50, 'shared' => 200, 'active' => 1, 'created' => 0, 'ready' => 0,
            'links' => 0, 'backup' => 6, 'reviewed' => 30, 'logged' => 400, 'loggedFrom' => '01/01/2026', 'born' => 900,
        ];
        $gauges = pilotGauges(self::SETTINGS, self::facts($change) + ['figures' => $figures, 'past' => $past], $waiting, ['tasks' => 'Tasks'], self::say());

        return array_column($gauges, null, 'id');
    }

    public function testAnIndicatorIsGreenOnlyWhenItsGoalIsReached(): void
    {
        $gauges = self::gauges();
        self::assertCount(16, $gauges);
        self::assertSame(array_fill_keys(array_diff(array_keys(PILOT_TOPICS), ['shape']), 4), array_count_values(array_column($gauges, 'topic')));
        unset($gauges['export']);
        self::assertSame(['good'], array_values(array_unique(array_column($gauges, 'state'))));

        $gauges = self::gauges(
            ['locked' => 1, 'asleep' => 1, 'factor' => 99, 'weak' => 11, 'expired' => 1, 'disk' => 19, 'active' => 0, 'created' => 2, 'ready' => 1, 'links' => 1, 'backup' => 25, 'reviewed' => null, 'logged' => 100],
            ['refused' => 20],
            ['wait' => array_fill(0, 30, 91)]
        );
        foreach ($gauges as $id => $gauge) {
            if ($id === 'failed') {
                continue;
            }
            self::assertNotSame('good', $gauge['state'], $id);
            self::assertLessThan(1, $gauge['fill'], $id);
            self::assertGreaterThan(0, $gauge['fill'], $id);
        }
        self::assertSame('act', self::gauges(['backup' => null])['backup']['state']);
        self::assertSame('act', self::gauges([], ['attacker' => ['ip' => '203.0.113.9', 'tries' => 30, 'logins' => 2]])['refused']['state']);
    }

    /**
     * The logs of a new instance are young, and that is nobody's fault.
     */
    public function testTheLogsOfANewInstanceAreLongEnough(): void
    {
        self::assertSame('good', self::gauges(['logged' => 12, 'born' => 12])['covered']['state']);
        self::assertSame('watch', self::gauges(['logged' => 12, 'born' => 90])['covered']['state']);
        self::assertSame('good', self::gauges([], ['covered' => PILOT_MIN_DAYS - 1])['export']['state']);
    }

    public function testAnIndicatorLeadsToTheDecisionWaitingAboutIt(): void
    {
        self::assertSame('', self::gauges()['wait']['decision']);
        self::assertSame('tasks', self::gauges([], [], [], ['tasks', 'links'])['wait']['decision']);
        self::assertSame('cron', self::gauges([], [], [], ['tasks', 'cron'])['wait']['decision']);
        self::assertSame('Tasks', self::gauges()['wait']['pageTitle']);
        // Nothing to count is not zero
        self::assertNull(self::gauges()['wait']['value']);
        self::assertNull(self::gauges()['ready']['value']);
        self::assertSame(40, self::gauges([], [], ['wait' => array_merge(array_fill(0, 27, 10), [40, null, null])])['wait']['value']);
    }

    public function testATrendSaysWhetherItGetsBetter(): void
    {
        self::assertSame(['trend' => '', 'way' => 'flat'], pilotTrend([null, null, 4], false, self::say()));
        self::assertSame(['trend' => 'pilot_trend_many 2|−3', 'way' => 'better'], pilotTrend([null, 7, 5, 4], false, self::say()));
        self::assertSame('worse', pilotTrend([7, 4], true, self::say())['way']);
        self::assertSame('flat', pilotTrend([4, 9, 4], true, self::say())['way']);
        self::assertNull(pilotUsual([1, 2, 3, null, null, null, null]));
        self::assertSame(3, pilotUsual([3, 3, 3, 3, 2, 1, 400]));
        // Today's figure is the one read now, not the one of the logs
        self::assertSame(1, self::gauges(['locked' => 1], [], ['locked' => [0, 0, 0]])['locked']['past'][2]);
    }

    public function testTheSecondFactorFollowsTheRulesOfTheSignIn(): void
    {
        self::assertTrue(pilotFactorIsAsked(self::person(), false, []));
        self::assertFalse(pilotFactorIsAsked(self::person(), false, [3]));
        self::assertFalse(pilotFactorIsAsked(self::person(['mfa' => false]), true, []));
        self::assertTrue(pilotFactorIsAsked(self::person(['admin' => true, 'mfa' => false]), true, [3]));
        // The roles are stored in more than one way
        self::assertSame([2, 4], pilotRoleList('["4","2"]'));
        self::assertSame([2, 4], pilotRoleList('[&quot;4&quot;,&quot;2&quot;]'));
        self::assertSame([], pilotRoleList(''));
    }

    public function testLinksAreShortenedOnlyWhenTheUseAllowsIt(): void
    {
        $links = static fn (int $soon, int $late): array => ['links' => array_merge(
            array_fill(0, $soon, ['person' => 0, 'at' => 0, 'hours' => 5.0, 'closed' => true]),
            array_fill(0, $late, ['person' => 0, 'at' => 0, 'hours' => 60.0, 'closed' => true])
        )];
        self::assertArrayNotHasKey('links', self::decisions(self::facts($links(PILOT_MIN_LINKS - 1, 0))));
        self::assertSame('1', self::decisions(self::facts($links(20, 0)))['links']['step']);
        self::assertSame('3', self::decisions(self::facts($links(20, 5)))['links']['step']);
        self::assertArrayNotHasKey('links', self::decisions(self::facts($links(20, 0)), ['otv_is_enabled' => '0']));
    }

    public function testThePasswordStaysLongerWhenItIsShownAgain(): void
    {
        $rows = [['person' => 1, 'item' => 9, 'at' => 10], ['person' => 1, 'item' => 9, 'at' => 20], ['person' => 1, 'item' => 9, 'at' => 20 + PILOT_AGAIN_SECONDS + 1]];
        self::assertSame([2, 1], array_column(pilotShownChains($rows), 'times'));
        $facts = self::facts(['shown' => array_fill(0, 30, ['person' => 0, 'at' => 0, 'times' => 2])]);
        self::assertSame('8', self::decisions($facts)['shown']['step']);
        self::assertSame('loosen', self::decisions($facts)['shown']['kind']);
        self::assertArrayNotHasKey('shown', self::decisions(self::facts(['shown' => array_fill(0, 60, ['person' => 0, 'at' => 0, 'times' => 1])])));
    }

    /**
     * "Never used" means nothing when the logs are too young, or purged.
     */
    public function testNothingIsUnusedInYoungLogs(): void
    {
        $people = [self::person(['apiAllowed' => true]), self::person(['apiAllowed' => true, 'api' => true, 'prints' => 2])];
        $decisions = self::decisions(self::facts(['people' => $people]));
        self::assertSame('used', $decisions['api']['step']);
        self::assertSame('used', $decisions['print']['step']);
        $decisions = self::decisions(self::facts(['people' => $people, 'covered' => PILOT_MIN_DAYS - 1]));
        self::assertArrayNotHasKey('api', $decisions);
        self::assertArrayNotHasKey('print', $decisions);
    }

    public function testClosingSleepingAccountsNeverDeletesThem(): void
    {
        $facts = self::facts(['people' => [self::person(['away' => 200]), self::person(['away' => 400, 'admin' => true])]]);
        self::assertCount(1, pilotSleeping($facts, PILOT_AWAY_DAYS));
        self::assertSame('90', self::decisions($facts)['away']['step']);
        $faders = pilotFaders(self::SETTINGS, $facts, self::say());
        self::assertSame(['0', '180', '90', '45'], array_column($faders['away']['steps'], 'id'));
        foreach (array_slice($faders['away']['steps'], 1) as $step) {
            self::assertSame('disable', $step['settings']['inactive_users_mgmt_action']);
        }
        $faders = pilotFaders(['inactive_users_mgmt_enabled' => '1', 'inactive_users_mgmt_action' => 'hard_delete'] + self::SETTINGS, $facts, self::say());
        self::assertSame('pilot_locked_away', $faders['away']['locked']);
    }

    public function testAMaintenanceHeldByAnOperationIsNotEndedFromHere(): void
    {
        $free = self::decisions(self::facts([], ['pause' => '']))['pause'];
        self::assertSame('pause', $free['do']);
        $held = self::decisions(self::facts([], ['pause' => 'restore']))['pause'];
        self::assertArrayNotHasKey('do', $held);
        self::assertSame('options', $held['page']);
    }

    public function testTheServerIsAskedOnlyWhatItCanGive(): void
    {
        self::assertSame(3, pilotParallelTasks(4, 2, 5));
        self::assertSame(2, pilotParallelTasks(4, 2, 0));
        self::assertSame(1, pilotParallelTasks(1, 1, 5));
        self::assertSame(5, pilotParallelTasks(32, 2, 5));
        self::assertSame(2, pilotParallelTasks(2, 6, 0));
        $decisions = self::decisions(self::facts([], ['redis' => 'ready', 'cronAge' => null, 'backupDays' => null, 'altered' => 2]), ['aes_v2_write_enabled' => '0', 'syslog_enable' => '0']);
        foreach (['redis', 'crypto', 'syslog', 'cron', 'backup', 'files'] as $id) {
            self::assertArrayHasKey($id, $decisions);
        }
    }

    public function testOnlyTheNotchesProposedAreWritten(): void
    {
        $faders = pilotFaders(self::SETTINGS, self::facts(), self::say());
        self::assertSame([], pilotChosenSteps($faders, ['links' => '7']));
        self::assertSame(['otv_expiration_period' => '2'], pilotChosenSteps($faders, ['links' => '2'])['links']['settings'] ?? null);
        foreach ([['links' => '9'], ['links' => ['2']], ['otv_expiration_period' => '2'], 'links', null] as $chosen) {
            self::assertNull(pilotChosenSteps($faders, $chosen));
        }
        // Every setting a notch writes can be brought back
        foreach ($faders as $fader) {
            foreach ($fader['steps'] as $step) {
                self::assertSame([], array_diff(array_keys($step['settings']), PILOT_SETTINGS));
            }
        }
        self::assertSame([], array_diff(PILOT_SWITCHES, PILOT_SETTINGS));
    }

    public function testTheBriefingOnlyLinksToWhatExists(): void
    {
        self::assertSame(
            [['text' => 'See '], ['text' => 'this', 'detail' => 'signins'], ['text' => ', '], ['text' => 'that', 'to' => 'links'], ['text' => ' and '], ['text' => 'more']],
            pilotPieces('See [this](signins), [that](!links) and [more](!gone)', ['signins'], ['links'])
        );
        $facts = self::facts();
        self::assertNotSame([], pilotBriefing($facts, [], array_keys(pilotDetails($facts, self::say())), self::say()));
    }

    public function testAPartOfTheInstanceTellsWhatFallsWithIt(): void
    {
        $organs = array_column(pilotOrgans(self::facts([], ['live' => 'off', 'cronAge' => 5000, 'mail' => 'smtp']), [], self::say()), null, 'id');
        self::assertSame('free', $organs['live']['state']);
        self::assertSame('down', $organs['tasks']['state']);
        self::assertEqualsCanonicalizing(['backup', 'mail', 'people'], array_keys($organs['tasks']['hits']));
        self::assertArrayNotHasKey('live', $organs['base']['hits']);
        self::assertArrayNotHasKey('linux', $organs);
    }

    public function testTheJournalIsReadable(): void
    {
        $read = static fn (string $field, string $value): string => pilotReadableValue($field, $value, [2 => 'Infra'], self::say());
        self::assertSame('Infra, #9', $read('mfa_for_roles', '["2","9"]'));
        self::assertSame('pilot_step_everyone', $read('mfa_for_roles', ''));
        self::assertSame('pilot_step_nobody', $read('roles_allowed_to_print_select', ''));
        self::assertSame('yes', $read('api', '1'));
        self::assertSame('1', $read('otv_expiration_period', '1'));
        self::assertSame('pilot_empty', $read('timezone', ''));
        self::assertSame(60, mb_strlen($read('timezone', str_repeat('a', 200))));
    }

    public function testTheAccountsThatSleepAreSetWhereTheBackgroundTasksReadThem(): void
    {
        self::assertSame(['settings', 'admin'], [pilotSettingType('inactive_users_mgmt_enabled'), pilotSettingType('pw_life_duration')]);
        $handler = (string) file_get_contents(__DIR__ . '/../../app/scripts/background_tasks___handler.php');
        self::assertStringContainsString("getSettingValue('inactive_users_mgmt_enabled', '0')", $handler);
        self::assertStringContainsString("string \$type = 'settings')", $handler);
        foreach (['pilotStoredSetting', 'pilotStoreSetting'] as $function) {
            $source = (string) file_get_contents(__DIR__ . '/../../app/sources/pilot.functions.php');
            self::assertStringContainsString('pilotSettingType($field)', substr($source, (int) strpos($source, 'function ' . $function), 1500));
        }
    }
}
