<?php

declare(strict_types=1);

namespace TeampassTests\Oauth2RoleSync;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/oauth2_self_register_logic.php';
require_once __DIR__ . '/../../app/sources/folder_cache_logic.php';

/** Recorded state behind the stubs of the functions oauth2SyncUserRoles() calls. */
final class World
{
    /** @var array<string, array<int, int>> Roles of the account by source */
    public static array $roles = [];
    /** @var array<int, mixed>|null */
    public static ?array $groups = [];
    public static bool $bound = true;
    /** @var array<int, string> */
    public static array $writes = [];
}

/** Role titles known to TeamPass, as they are stored. */
final class DB
{
    private const TITLES = ['Finance' => 5, 'R&amp;D' => 6, 'teampass-login' => 7];

    /** @param array<int, string> $titles */
    public static function queryFirstField(string $sql, array $titles): ?int
    {
        foreach ($titles as $title) {
            if (isset(self::TITLES[$title]) === true) {
                return self::TITLES[$title];
            }
        }

        return null;
    }
}

/**
 * Roles of source 'oauth2' follow the groups of the provider at every OAuth2 sign-in (#5518).
 *
 * oauth2SyncUserRoles() is evaluated from the repository sources, on top of stubs.
 */
final class Oauth2RoleSyncTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const ON = ['oauth2_sync_roles' => '1', 'oauth_self_register_groups' => 'teampass-login'];

    public static function setUpBeforeClass(): void
    {
        if (function_exists(__NAMESPACE__ . '\\oauth2SyncUserRoles') === true) {
            return;
        }

        $identify = self::source('app/sources/identify.php');
        // Evaluates the repository's own code, never external input.
        eval(
            'namespace ' . __NAMESPACE__ . ';
            function prefixTable(string $t): string { return $t; }
            function error_log(string $m): bool { World::$writes[] = "error_log"; return true; }
            function isOauth2LoginBoundToUser(string $l): bool { return World::$bound; }
            function oauth2TakeSessionGroups(): ?array { return World::$groups; }
            function getUserRoles(int $id, ?string $s = null): array { return World::$roles[$s] ?? []; }
            function setUserRoles(int $id, array $r, string $s = "manual"): void { World::$roles[$s] = $r; World::$writes[] = "roles:" . $s; }
            function invalidateUserFolderCache(array $ids): void { World::$writes[] = "cache"; }
            function logEvents(array $S, string $t, string $label): void { World::$writes[] = $label; }'
            . self::functionSource($identify, 'oauth2MatchRoleIds')
            . self::functionSource($identify, 'oauth2SyncUserRoles')
        );
    }

    protected function setUp(): void
    {
        World::$roles = ['manual' => [1], 'ad' => [2], 'oauth2' => []];
        World::$groups = [];
        World::$bound = true;
        World::$writes = [];
    }

    public function testJoiningAGroupGrantsItsRole(): void
    {
        World::$groups = [self::group('Finance'), self::group('R&D'), self::group('Unknown')];

        $userInfo = oauth2SyncUserRoles(['id' => 10, 'roles_from_ad_groups' => '2'], 'jdoe', self::ON);

        self::assertSame(['manual' => [1], 'ad' => [2], 'oauth2' => [5, 6]], World::$roles);
        self::assertSame('2;5;6', $userInfo['roles_from_ad_groups'], 'MFA and session must see the new roles');
        self::assertSame(['roles:oauth2', 'cache', 'at_user_oauth2_roles_synced'], World::$writes);
    }

    public function testLeavingAGroupRevokesItsRoleOnly(): void
    {
        World::$roles['oauth2'] = [5, 6];
        World::$groups = [self::group('Finance')];

        oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame(['manual' => [1], 'ad' => [2], 'oauth2' => [5]], World::$roles);
    }

    public function testLeavingTheLastGroupRevokesEverySynchronizedRole(): void
    {
        // Keycloak omits the claim altogether in that case: no group is received
        World::$roles['oauth2'] = [5];

        $userInfo = oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame(['manual' => [1], 'ad' => [2], 'oauth2' => []], World::$roles);
        self::assertSame('2', $userInfo['roles_from_ad_groups']);
    }

    public function testNothingIsWrittenWhenNothingChanged(): void
    {
        World::$roles['oauth2'] = [5];
        World::$groups = [self::group('Finance')];

        oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame([], World::$writes);
    }

    public function testUnreadableGroupNamesNeverRevoke(): void
    {
        World::$roles['oauth2'] = [5];
        World::$groups = [['id' => 'a-guid', 'displayName' => null], self::group('R&D')];

        oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame([5, 6], World::$roles['oauth2']);
        self::assertContains('error_log', World::$writes);
    }

    public function testTheSelfRegistrationGroupGrantsNoRole(): void
    {
        World::$groups = [self::group('teampass-login')];

        oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame([], World::$roles['oauth2']);
    }

    public function testDisabledSettingGrantsNothingAndDropsTheSynchronizedRoles(): void
    {
        World::$groups = [self::group('Finance')];
        oauth2SyncUserRoles(['id' => 10], 'jdoe', []);
        self::assertSame([], World::$writes);

        World::$roles['oauth2'] = [5];
        oauth2SyncUserRoles(['id' => 10], 'jdoe', ['oauth2_sync_roles' => '0']);
        self::assertSame(['manual' => [1], 'ad' => [2], 'oauth2' => []], World::$roles);
    }

    public function testGroupsAlreadyUsedOrTooOldChangeNothing(): void
    {
        World::$roles['oauth2'] = [5];
        World::$groups = null;

        oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame([], World::$writes);
        self::assertSame([5], World::$roles['oauth2']);
    }

    public function testAProviderAnswerIsOnlyUsableForAShortTime(): void
    {
        $groups = [self::group('Finance')];
        self::assertSame($groups, oauth2FreshGroups(['groups' => $groups, 'receivedAt' => 1000], 1600));
        self::assertSame([], oauth2FreshGroups(['groups' => [], 'receivedAt' => 1000], 1000));
        self::assertNull(oauth2FreshGroups(['groups' => $groups, 'receivedAt' => 1000], 1601));
        self::assertNull(oauth2FreshGroups(['groups' => $groups, 'receivedAt' => 1000], 999));
        self::assertNull(oauth2FreshGroups(['groups' => $groups], 1000));
        self::assertNull(oauth2FreshGroups(['receivedAt' => 1000], 1000));
        self::assertNull(oauth2FreshGroups('', 1000));
    }

    public function testTheGroupsLeaveTheSessionOnceUsed(): void
    {
        $take = self::functionSource(self::source('app/sources/identify.php'), 'oauth2TakeSessionGroups');
        self::assertStringContainsString("unset(\$oauth2Info['groups']);", $take);
        self::assertStringContainsString("['receivedAt' => time()]", self::source('app/core/login.php'));
    }

    public function testGroupsOfAnotherIdentityAreIgnored(): void
    {
        World::$bound = false;
        World::$groups = [self::group('Finance')];

        oauth2SyncUserRoles(['id' => 10], 'jdoe', self::ON);

        self::assertSame([], World::$writes);
    }

    public function testTheSignInSynchronizesAfterTheProviderCheckAndBeforeMfa(): void
    {
        $identify = self::source('app/sources/identify.php');
        $login = self::functionSource($identify, 'identifyUser');
        $check = strpos($login, '$userOauth2 = checkOauth2User(');
        $sync = strpos($login, 'oauth2SyncUserRoles($userInfo');
        $mfa = strpos($login, '$mfaMethods = getMfaMethodsForUserInfo(');
        self::assertIsInt($check);
        self::assertIsInt($sync);
        self::assertIsInt($mfa);
        self::assertTrue($check < $sync && $sync < $mfa);
    }

    public function testEveryRoleReaderCountsTheSynchronizedRoles(): void
    {
        foreach ([
            'app/sources/identify.php', 'app/sources/core.php', 'app/sources/main.functions.php',
            'app/sources/users.datatable.php', 'app/api/index.php',
        ] as $file) {
            $source = self::source($file);
            self::assertStringNotContainsString('source = "ad"', $source, $file);
            self::assertStringContainsString('source IN ("ad", "oauth2")', $source, $file);
        }
    }

    public function testTheUserFormNeverTurnsASynchronizedRoleIntoAManualOne(): void
    {
        $users = self::source('app/sources/users.queries.php');
        self::assertStringContainsString("['ad', 'oauth2']", $users);
        self::assertSame(3, substr_count($users, 'usersDropOauth2Roles('), 'Both authentication type changes must drop them');
    }

    public function testTheSettingIsOffByDefault(): void
    {
        self::assertStringContainsString("array('admin', 'oauth2_sync_roles', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("VALUES ('admin', 'oauth2_sync_roles', '0')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("id='oauth2_sync_roles'", self::source('app/pages/oauth.php'));
    }

    /** @return array{id: string, displayName: string} */
    private static function group(string $name): array
    {
        return ['id' => $name, 'displayName' => $name];
    }

    private static function source(string $path): string
    {
        $source = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($source, $path);

        return str_replace("\r\n", "\n", $source);
    }

    private static function functionSource(string $source, string $name): string
    {
        $start = strpos($source, "\nfunction " . $name . '(');
        self::assertIsInt($start, $name);
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start, $end - $start + 3);
    }
}
