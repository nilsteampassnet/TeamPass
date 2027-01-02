<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/web_sessions_logic.php';
require_once __DIR__ . '/../../app/sources/new_device_logic.php';

/**
 * Shared accounts: the decisions of the web sessions registry, and the wiring that makes every
 * session check go through it.
 */
class WebSessionsLogicTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const READER = ['allow_concurrent_sessions' => 1, 'read_only' => 1];

    /** @return array<string, array{array<string,int>, string}> */
    public static function refusals(): array
    {
        return [
            'read-only account' => [['read_only' => 1], ''],
            'writes' => [['read_only' => 0], 'not_read_only'],
            'no column at all' => [[], 'not_read_only'],
            'administrator' => [['read_only' => 1, 'admin' => 1], 'privileged_account'],
            'manager' => [['read_only' => 1, 'gestionnaire' => 1], 'privileged_account'],
            'manages everybody' => [['read_only' => 1, 'can_manage_all_users' => 1], 'privileged_account'],
            'runs the Linux accounts' => [['read_only' => 1, 'can_manage_lapr' => 1], 'privileged_account'],
        ];
    }

    /** @param array<string,int> $row */
    #[DataProvider('refusals')]
    public function testOnlyAReadOnlyAccountWithoutPrivilegeCanBeShared(array $row, string $reason): void
    {
        self::assertSame($reason, webSessionConcurrencyRefusalReason($row));
        self::assertSame($reason === '', webSessionConcurrencyAllowed($row + ['allow_concurrent_sessions' => 1], true));
    }

    public function testBothTheRuleAndTheAccountMustAskForIt(): void
    {
        self::assertTrue(webSessionConcurrencyAllowed(self::READER, true));
        self::assertFalse(webSessionConcurrencyAllowed(self::READER, false), 'the rule is off');
        self::assertFalse(webSessionConcurrencyAllowed(['read_only' => 1], true), 'the account is not designated');
        self::assertFalse(webSessionConcurrencyAllowed(['allow_concurrent_sessions' => 0, 'read_only' => 1], true));
    }

    public function testTheLongestSessionIsTheGeneralMaximumLoweredByTheAccount(): void
    {
        self::assertSame(60, webSessionEffectiveMaxMinutes(60, null));
        self::assertSame(60, webSessionEffectiveMaxMinutes(60, 0));
        self::assertSame(60, webSessionEffectiveMaxMinutes(60, -5));
        self::assertSame(10, webSessionEffectiveMaxMinutes(60, 10));
        self::assertSame(60, webSessionEffectiveMaxMinutes(60, 480), 'an account never goes beyond the general maximum');
        self::assertSame(1, webSessionEffectiveMaxMinutes(0, null));
    }

    public function testAnAdministratorAsksForAMaximumWithinTheGeneralOne(): void
    {
        self::assertSame(0, webSessionCapAsked(0, 60));
        self::assertSame(0, webSessionCapAsked(-10, 60));
        self::assertSame(15, webSessionCapAsked(15, 60));
        self::assertSame(60, webSessionCapAsked(480, 60));
    }

    public function testASessionOpensWithinTheMaximum(): void
    {
        self::assertSame(self::NOW + 600, webSessionLoginEnd(self::NOW, 60, 10));
        self::assertSame(self::NOW + 300, webSessionLoginEnd(self::NOW, 5, 10));
        self::assertSame(self::NOW + 60, webSessionLoginEnd(self::NOW, 0, 10), 'never an empty session');
    }

    public function testAnEpochIsNeverMistakenForASessionKey(): void
    {
        $epoch = webSessionNewEpoch();
        self::assertMatchesRegularExpression('/\Aep_[a-f0-9]{32}\z/', $epoch);
        self::assertNotSame($epoch, webSessionNewEpoch());
        self::assertTrue(webSessionMarkerIsEpoch($epoch));
        self::assertFalse(webSessionMarkerIsEpoch(bin2hex(random_bytes(16))), 'a session key');
        self::assertFalse(webSessionMarkerIsEpoch(''));
    }

    public function testASignInJoinsTheEpochOnlyWhileTheAccountIsOnline(): void
    {
        $epoch = webSessionNewEpoch();
        self::assertTrue(webSessionShouldReuseEpoch($epoch, self::NOW + 1, self::NOW));
        self::assertFalse(webSessionShouldReuseEpoch($epoch, self::NOW, self::NOW), 'the account went offline');
        self::assertFalse(webSessionShouldReuseEpoch('', self::NOW + 600, self::NOW));
        self::assertFalse(webSessionShouldReuseEpoch(str_repeat('a', 32), self::NOW + 600, self::NOW), 'a session key is never adopted');
    }

    public function testARowOpensTheAccountOnlyInItsEpochAndItsTime(): void
    {
        $epoch = webSessionNewEpoch();
        $row = ['epoch_hash' => webSessionKeyHash($epoch), 'expires_at' => self::NOW + 60, 'revoked_at' => null];

        self::assertTrue(webSessionRowIsLive($row, $epoch, self::NOW));
        self::assertFalse(webSessionRowIsLive(null, $epoch, self::NOW), 'unknown key');
        self::assertFalse(webSessionRowIsLive($row, '', self::NOW), 'everybody was disconnected');
        self::assertFalse(webSessionRowIsLive($row, webSessionNewEpoch(), self::NOW), 'another epoch');
        self::assertFalse(webSessionRowIsLive(['revoked_at' => self::NOW - 1] + $row, $epoch, self::NOW), 'signed out');
        self::assertFalse(webSessionRowIsLive(['expires_at' => self::NOW] + $row, $epoch, self::NOW), 'expired');
    }

    public function testTheAccountEndsWithItsLatestSession(): void
    {
        self::assertNull(webSessionAccountEnd([]));
        self::assertSame(30, webSessionAccountEnd([10, 30, 20]));
    }

    public function testLastSeenIsWrittenOnceAMinute(): void
    {
        self::assertTrue(webSessionShouldTouch(null, self::NOW));
        self::assertFalse(webSessionShouldTouch(self::NOW - 59, self::NOW));
        self::assertTrue(webSessionShouldTouch(self::NOW - 60, self::NOW));
    }

    public function testTheRegistryNeverKeepsTheValueItIsGiven(): void
    {
        self::assertSame(hash('sha256', 'secret'), webSessionKeyHash('secret'));
        self::assertStringNotContainsString('secret', webSessionKeyHash('secret'));
    }

    public function testSchemaIsSharedByInstallerAndUpgradeAndRefusesAForgedName(): void
    {
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `tp_web_sessions`', webSessionsSchemaSql('tp_web_sessions'));
        self::assertStringContainsString('UNIQUE KEY `uk_key_hash`', webSessionsSchemaSql('tp_web_sessions'));
        self::assertStringContainsString('PRIMARY KEY (`log_increment_id`)', webSessionsLogLinkSchemaSql('tp_log_items_web_sessions'));
        self::assertSame(['allow_concurrent_sessions', 'max_session_duration'], array_keys(webSessionUserColumns()));

        $root = dirname(__DIR__, 2);
        $installer = (string) file_get_contents($root . '/public/install/install-steps/run.step5.php');
        $upgrade = (string) file_get_contents($root . '/public/install/upgrade_run_3.2.5.php');
        foreach (['webSessionsSchemaSql(', 'webSessionsLogLinkSchemaSql(', 'concurrent_web_sessions_enabled'] as $needle) {
            self::assertStringContainsString($needle, $installer, $needle);
            self::assertStringContainsString($needle, $upgrade, $needle);
        }
        foreach (array_keys(webSessionUserColumns()) as $column) {
            self::assertStringContainsString('`' . $column . '`', $installer, 'a fresh installation lacks ' . $column);
        }
        self::assertStringContainsString('webSessionUserColumns()', $upgrade);

        $this->expectException(InvalidArgumentException::class);
        webSessionsSchemaSql('users`; DROP TABLE x; --');
    }

    public function testASharedAccountRemembersMoreBrowsers(): void
    {
        $devices = [];
        for ($id = 1; $id <= 30; $id++) {
            $devices[] = ['increment_id' => $id, 'last_seen_at' => self::NOW - $id];
        }

        self::assertCount(30 - NEW_DEVICE_MAX_PER_USER, newDeviceIdsToForget($devices, self::NOW));
        self::assertSame([], newDeviceIdsToForget($devices, self::NOW, TP_WEB_SESSION_KNOWN_BROWSERS));
    }

    /**
     * Every place that compares users.key_tempo with the key of a web session goes through the
     * registry, and every place that ends one session leaves the others alone.
     */
    public function testEverySessionCheckGoesThroughTheRegistry(): void
    {
        $root = dirname(__DIR__, 2);
        $read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);

        foreach ([
            'app/vendor/teampassclasses/performchecks/src/PerformChecks.php' => 2,
            'app/websocket/src/AuthValidator.php' => 1,
            'app/sources/core.php' => 1,
            'app/sources/main.functions.php' => 1,
        ] as $path => $atLeast) {
            self::assertGreaterThanOrEqual($atLeast, substr_count($read($path), 'essionKeyMatches('), $path);
        }
        self::assertStringNotContainsString("\$userData['key_tempo'] !== \$this->sessionVar['user_key']\n", $read('app/vendor/teampassclasses/performchecks/src/PerformChecks.php'));
        // The class carries its own copy of the column list, to check a session with no other file loaded
        self::assertStringContainsString("SHARED_ACCOUNT_COLUMNS = '" . TP_WEB_SESSION_USER_COLUMNS . "'", $read('app/vendor/teampassclasses/performchecks/src/PerformChecks.php'));

        foreach (['app/sources/core.php' => 2, 'app/core/logout.php' => 1, 'public/error.php' => 1] as $path => $times) {
            self::assertSame($times, substr_count($read($path), 'tpWebSessionRelease('), $path);
        }
        self::assertStringContainsString('tpWebSessionExtend(', $read('app/sources/main.queries.php'));
        self::assertStringContainsString('tpWebSessionSignLog(', $read('app/sources/main.functions.php'));
        self::assertStringContainsString('tpWebSessionsForget(', $read('app/sources/users_purge.functions.php'));
    }

    /** An API sign-in owns its key: it neither rotates nor copies the marker of the web session. */
    public function testApiSignInLeavesTheWebSessionMarkerAlone(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertStringNotContainsString('KeyTempo(', (string) file_get_contents($root . '/app/api/Model/AuthModel.php'));
        self::assertStringNotContainsString('function getOrRotateKeyTempo', (string) file_get_contents($root . '/app/sources/main.functions.php'));
    }

    /** A sign-in refused because the account is full is not written as a connection. */
    public function testASignInRefusedAtTheLimitIsNotLoggedAsAConnection(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/sources/identify.php');
        $limit = strpos($source, 'tpWebSessionLimitReached(');
        $logged = strpos($source, "        handleLoginAttempts(\n");

        self::assertNotFalse($limit);
        self::assertNotFalse($logged);
        self::assertLessThan($logged, $limit);
    }

    /** Sharing an account out is the decision of an administrator: managers cannot ask for it. */
    public function testManagersCannotShareAnAccountOut(): void
    {
        require_once dirname(__DIR__, 2) . '/app/sources/pilot_people_logic.php';

        self::assertNotContains('shared', PILOT_CREW_ACTS);
        self::assertNotContains('cap', PILOT_CREW_ACTS);
    }
}
