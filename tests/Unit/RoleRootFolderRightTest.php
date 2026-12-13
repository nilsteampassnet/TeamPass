<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace RoleRootFolderRightRuntime;

use PHPUnit\Framework\TestCase;

/** Answers the role lookup of the helper from a fixture, and records it. */
class DB
{
    public static array $calls = [];
    /** Ids of the roles holding the flag. */
    public static array $grantingRoles = [];

    /** Count the requested roles that hold the flag. */
    public static function queryFirstField(string $sql, array $roleIds): int
    {
        self::$calls[] = [$sql, $roleIds];
        return count(array_intersect($roleIds, self::$grantingRoles));
    }

    /** Ids of the requested roles that hold the flag. */
    public static function queryFirstColumn(string $sql, array $roleIds): array
    {
        self::$calls[] = [$sql, $roleIds];
        return array_map('strval', array_values(array_intersect($roleIds, self::$grantingRoles)));
    }
}

/** Session of the caller, set by each test. */
class SessionManager
{
    public static array $values = [];

    /** Return the fixture session. */
    public static function getSession(): self
    {
        return new self();
    }

    /** Read one session value. */
    public function get(string $key)
    {
        return self::$values[$key] ?? null;
    }
}

/** The caller may grant roles 3, 4 and 5. */
function callerGrantableRoleIds(): array
{
    return [3, 4, 5];
}

/** Use the default table prefix. */
function prefixTable(string $name): string
{
    return 'teampass_' . $name;
}

/** Root-level folder creation granted through a role (#5513). */
class RoleRootFolderRightTest extends TestCase
{
    /** Normalize line endings so Windows and CI enforce the same invariants. */
    private static function source(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../' . $path));
    }

    /** Extract one declaration without executing the rest of its file. */
    private static function body(string $source, string $name): string
    {
        $start = strpos($source, 'function ' . $name . '(');
        self::assertNotFalse($start, $name);
        $next = strpos($source, "\n/**", $start);
        return substr($source, $start, ($next === false ? strlen($source) : $next) - $start);
    }

    /** Load the production helper into this namespace, against the stub DB. */
    public static function setUpBeforeClass(): void
    {
        // Test-only: loads TeamPass's own helpers into this namespace, against the stubs above.
        $main = self::source('app/sources/main.functions.php');
        foreach (['getEffectiveRootFolderRight', 'callerAssignableRoleIds'] as $function) {
            if (!function_exists(__NAMESPACE__ . '\\' . $function)) {
                eval('namespace ' . __NAMESPACE__ . '; ' . self::body($main, $function));
            }
        }
    }

    protected function setUp(): void
    {
        DB::$calls = [];
        DB::$grantingRoles = [];
        SessionManager::$values = [];
    }

    /** The per-user flag still grants on its own, without a role lookup. */
    public function testUserFlagGrantsWithoutQuery(): void
    {
        self::assertSame(1, getEffectiveRootFolderRight('1', []));
        self::assertSame(1, getEffectiveRootFolderRight(1, [3, 4]));
        self::assertSame([], DB::$calls);
    }

    /** One granting role among the user's roles is enough. */
    public function testAnyGrantingRoleGrants(): void
    {
        DB::$grantingRoles = [4];
        self::assertSame(1, getEffectiveRootFolderRight(0, ['3', '4']));
        self::assertSame([3, 4], DB::$calls[0][1]);
        self::assertStringContainsString('teampass_roles_title', DB::$calls[0][0]);
        self::assertStringContainsString('can_create_root_folder = 1', DB::$calls[0][0]);
    }

    /** Losing the granting role withdraws the right. */
    public function testNoGrantingRoleRefuses(): void
    {
        DB::$grantingRoles = [4];
        self::assertSame(0, getEffectiveRootFolderRight(0, ['3']));
        self::assertSame(0, getEffectiveRootFolderRight(null, ['3', '']));
    }

    /** Empty, invalid and duplicate ids never reach the query; no role means no query. */
    public function testRoleIdsAreNormalized(): void
    {
        self::assertSame(0, getEffectiveRootFolderRight('', ['', '0', 'abc']));
        self::assertSame([], DB::$calls);
        getEffectiveRootFolderRight(0, ['5', 5, '7', '-2']);
        self::assertSame([5, 7], DB::$calls[0][1]);
    }

    /** Every place that sets the session value or the API claim uses the helper. */
    public function testEveryWriterUsesTheHelper(): void
    {
        $refresh = self::body(self::source('app/sources/main.functions.php'), 'refreshUserFolderPermissionScope');
        self::assertStringContainsString("getEffectiveRootFolderRight(\$userData['can_create_root_folder'], \$roles)", $refresh);

        $login = self::body(self::source('app/sources/identify.php'), 'setupUserRolesAndPermissions');
        self::assertStringContainsString("\$session->set('user-can_create_root_folder', getEffectiveRootFolderRight(", $login);

        $auth = self::source('app/api/Model/AuthModel.php');
        self::assertStringContainsString("getEffectiveRootFolderRight(\$userInfo['can_create_root_folder'], explode(';', \$userRolesForJwt))", $auth);
        self::assertStringNotContainsString("(int) \$userInfo['can_create_root_folder'],", $auth);
    }

    /** Only an administrator may set the flag on a role; -1 keeps the stored value. */
    public function testRoleFlagIsAdminOnly(): void
    {
        $handler = self::source('app/sources/roles.queries.php');
        self::assertMatchesRegularExpression(
            "/if \\(\\(int\\) \\\$session->get\\('user-admin'\\) === 1 && in_array\\(\\\$post_canCreateRootFolder, \\[0, 1\\], true\\) === true\\) \\{\n\s+\\\$adminOnlyRoleColumns\\['can_create_root_folder'\\]/",
            $handler
        );
        $page = self::source('app/pages/roles.php');
        $adminBlock = substr($page, (int) strpos($page, "<?php if ((int) \$session->get('user-admin') === 1) : ?>"));
        self::assertStringContainsString('id="form-role-root-folder"', substr($adminBlock, 0, (int) strpos($adminBlock, '<?php endif; ?>')));
        self::assertStringContainsString("\$('#form-role-root-folder').length === 0 ? -1 :", self::source('app/pages/roles.js.php'));
    }

    /** A manager cannot assign a role granting the right; an administrator can. */
    public function testOnlyAnAdministratorAssignsAGrantingRole(): void
    {
        DB::$grantingRoles = [4];
        SessionManager::$values = ['user-admin' => 0];
        self::assertSame([3, 5], callerAssignableRoleIds());
        SessionManager::$values = ['user-admin' => 1];
        DB::$calls = [];
        self::assertSame([3, 4, 5], callerAssignableRoleIds());
        self::assertSame([], DB::$calls);
    }

    /** Every path assigning roles to a user uses the assignable scope. */
    public function testRoleAssignmentPathsUseTheAssignableScope(): void
    {
        $reconcile = self::body(self::source('app/sources/main.functions.php'), 'reconcileManualUserRoles');
        self::assertStringContainsString('callerAssignableRoleIds()', $reconcile);
        $users = self::source('app/sources/users.queries.php');
        self::assertStringContainsString('mergeGrantableRoleSets([], (array) $groups, callerAssignableRoleIds())', $users);
        self::assertStringContainsString('mergeGrantableRoleSets([], (array) $post_roles, callerAssignableRoleIds())', $users);
        self::assertStringContainsString('in_array((int) $post_new_value, callerAssignableRoleIds(), true) === false', $users);
        self::assertStringContainsString("in_array((int) \$record['id'], \$assignableRoleIds, true)", $users);
        self::assertStringContainsString('$grantableRoleIds = callerAssignableRoleIds();', self::source('app/pages/users.php'));
    }

    /** Fresh installs and upgrades get the column, off by default. */
    public function testSchemaOnInstallAndUpgrade(): void
    {
        $definition = "`can_create_root_folder` TINYINT(1) NOT NULL DEFAULT '0'";
        self::assertStringContainsString($definition, self::source('public/install/install-steps/run.step5.php'));
        $upgrade = self::source('public/install/upgrade_run_3.2.4.php');
        self::assertStringContainsString("roles_title` LIKE 'can_create_root_folder'", $upgrade);
        self::assertStringContainsString('ADD COLUMN ' . $definition, $upgrade);
        self::assertStringContainsString("'role_can_create_root_folder_tip' =>", self::source('app/includes/language/english.php'));
    }
}
