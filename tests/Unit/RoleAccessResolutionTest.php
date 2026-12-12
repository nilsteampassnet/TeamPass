<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace RoleAccessResolutionRuntime;

use PHPUnit\Framework\TestCase;

use function TeamPass\Tests\SourceStructure\functionSource;

require_once __DIR__ . '/../Fixtures/php_source_structure.php';
require_once __DIR__ . '/../../app/sources/role_access_logic.php';
require_once __DIR__ . '/../../app/sources/folder_cache_logic.php';

/** Serves the roles_values fixture and records the queries. */
class DB
{
    /** @var array<int, array{role_id: int, folder_id: int, type: string}> */
    public static array $rows = [];
    public static int $queries = 0;

    /** Answer the lookups of the two production functions. */
    public static function query(string $sql, array $first, array $second): array
    {
        ++self::$queries;
        // identUserGetFoldersFromRoles(): (types, roles) — resolveFolderAccessTypesByFolder(): (roles, folders)
        $byType = str_contains($sql, 'type IN %ls AND role_id IN %li');

        return array_values(array_filter(self::$rows, static fn (array $row): bool => $byType
            ? in_array($row['type'], $first, true) && in_array($row['role_id'], $second, true)
            : in_array($row['role_id'], $first, true) && in_array($row['folder_id'], $second, true)));
    }
}

/** Use a custom table prefix. */
function prefixTable(string $name): string
{
    return 'custom_' . $name;
}

/** Rule chosen by the administrator, set by each test. */
function roleAccessResolutionMode(): string
{
    return RoleAccessResolutionTest::$mode;
}

/** Folder rights of users holding several roles, from the stored role types (discussion #5467). */
class RoleAccessResolutionTest extends TestCase
{
    public static string $mode = 'restrictive';

    /** Read a production file with normalized line endings. */
    private static function source(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../' . $path));
    }

    /** Load the production functions into this namespace, against the stubs above. */
    public static function setUpBeforeClass(): void
    {
        $main = self::source('app/sources/main.functions.php');
        $functions = ['resolveFolderAccessTypes', 'resolveFolderAccessTypesByFolder', 'identUserGetFoldersFromRoles'];
        foreach ($functions as $function) {
            if (!function_exists(__NAMESPACE__ . '\\' . $function)) {
                // array_map() resolves a callable string in the global namespace.
                eval('namespace ' . __NAMESPACE__ . '; ' . str_replace(
                    "'resolveFolderAccessTypes'",
                    "__NAMESPACE__ . '\\resolveFolderAccessTypes'",
                    functionSource($main, $function)
                ));
            }
        }
    }

    protected function setUp(): void
    {
        self::$mode = 'restrictive';
        DB::$queries = 0;
        DB::$rows = [];
        // Role 1 = Operators, role 2 = Managers, role 9 is not held by the user.
        $types = [10 => ['R', 'W'], 11 => ['ND', 'NE'], 12 => ['W', 'ND'], 13 => ['R', 'R'], 14 => ['R', null]];
        foreach ($types as $folderId => $byRole) {
            foreach ($byRole as $index => $type) {
                if ($type !== null) {
                    DB::$rows[] = ['role_id' => $index + 1, 'folder_id' => $folderId, 'type' => $type];
                }
            }
        }
        DB::$rows[] = ['role_id' => 9, 'folder_id' => 14, 'type' => 'W'];
    }

    /** Most restrictive right per folder, in one query, with the roles of the user only. */
    public function testFoldersResolveInOneQuery(): void
    {
        $resolved = resolveFolderAccessTypesByFolder(['10', '11', 12, 13, 14, 15, 10], ['1', '2']);
        ksort($resolved);
        self::assertSame([10 => 'R', 11 => 'NDNE', 12 => 'ND', 13 => 'R', 14 => 'R'], $resolved);
        self::assertSame(1, DB::$queries);
    }

    /** With the opt-in rule, R limits nothing as soon as another role gives more. */
    public function testPermissiveModeLiftsReadOnlyRoles(): void
    {
        self::$mode = 'permissive';
        $resolved = resolveFolderAccessTypesByFolder([10, 11, 12, 13, 14, 15], [1, 2]);
        ksort($resolved);
        self::assertSame([10 => 'W', 11 => 'NDNE', 12 => 'W', 13 => 'R', 14 => 'R'], $resolved);
        self::assertSame([13, 14], $this->readOnlyFolders());
    }

    /** The server gives full write access on a direct grant, even without any role. */
    public function testDirectGrantOverridesTheRoles(): void
    {
        self::assertSame([10 => 'W', 13 => 'R'], resolveFolderAccessTypesByFolder([10, 13], [1, 2], ['10', '99']));
        DB::$queries = 0;
        self::assertSame([15 => 'W'], resolveFolderAccessTypesByFolder([15, 16], [''], ['15']));
        self::assertSame([], resolveFolderAccessTypesByFolder([], [1], ['15']));
        self::assertSame(0, DB::$queries);
    }

    /** The read-only folders of the session agree with the resolver on every folder. */
    public function testReadOnlyFoldersAgreeWithTheResolver(): void
    {
        self::assertSame([10, 13, 14], $this->readOnlyFolders());
    }

    /** Read-only folders of the session, checked against the resolver. */
    private function readOnlyFolders(): array
    {
        $scope = identUserGetFoldersFromRoles([1, 2]);
        $readOnly = array_values($scope['readOnlyFolders']);
        $resolved = resolveFolderAccessTypesByFolder([10, 11, 12, 13, 14], [1, 2]);
        sort($readOnly);
        ksort($resolved);
        self::assertSame(array_keys($resolved, 'R', true), $readOnly);
        $editable = array_values($scope['allowedFoldersByRoles']);
        sort($editable);
        self::assertSame(array_values(array_diff(array_keys($resolved), $readOnly)), $editable);

        return $readOnly;
    }

    /** The setting opts in with one exact value; a missing row keeps the restrictive rule. */
    public function testModeIsReadFromTheSettings(): void
    {
        $reader = functionSource(self::source('app/sources/main.functions.php'), 'roleAccessResolutionMode');
        foreach ([[null, 'restrictive'], ['', 'restrictive'], ['1', 'restrictive'], ['permissive', 'permissive']] as $index => [$stored, $expected]) {
            // One namespace per value: the mode is cached for the whole request.
            $namespace = __NAMESPACE__ . '\\Mode' . $index;
            eval('namespace ' . $namespace . '; class ConfigManager { public function getSetting(string $key): ?string {'
                . ' return $key === "roles_access_resolution" ? ' . var_export($stored, true) . ' : "permissive"; } } ' . $reader);
            self::assertSame($expected, ($namespace . '\\roleAccessResolutionMode')());
        }
    }

    /** Saving normalizes the value, then drops the cached trees after the settings cache. */
    public function testSavingTheSettingRebuildsTheTrees(): void
    {
        $admin = self::source('app/sources/admin.queries.php');
        $start = strpos($admin, "case 'save_option_change':");
        self::assertNotFalse($start);
        $handler = substr($admin, $start, strpos($admin, "case 'get_values_for_statistics':") - $start);
        $positions = array_map(static fn (string $needle) => strpos($handler, $needle), [
            '$post_value = roleAccessNormalizeMode($post_value);',
            "'SELECT * FROM ' . prefixTable('misc')",
            'ConfigManager::invalidateCache();',
            'invalidateUserFolderCache(DB::queryFirstColumn(',
            "'last_folder_change'",
        ]);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
    }

    /** New installations and upgrades both start on the restrictive rule. */
    public function testInstallAndUpgradeSeedTheDefault(): void
    {
        self::assertStringContainsString(
            "array('admin', 'roles_access_resolution', 'restrictive'),",
            self::source('public/install/install-steps/run.step5.php')
        );
        self::assertMatchesRegularExpression(
            "/INSERT IGNORE INTO `\" \\. \\\$pre \\. \"misc` [^;]+'roles_access_resolution', 'restrictive'/",
            self::source('public/install/upgrade_run_3.2.5.php')
        );
    }

    /** Every place deciding on several roles goes through the shared resolver. */
    public function testNoOtherResolverIsLeft(): void
    {
        $callers = [
            'app/sources/items.queries.php' => 'resolveFolderAccessTypes(',
            'app/sources/users.queries.php' => 'resolveFolderAccessTypes(',
            'app/api/Model/FolderAccessModel.php' => 'resolveFolderAccessTypes(',
            'app/sources/find.queries.php' => 'resolveFolderAccessTypesByFolder(',
            'app/sources/search.queries.php' => 'resolveFolderAccessTypesByFolder(',
            'app/sources/main.functions.php' => 'resolveFolderAccessTypesByFolder($authorizedFolders',
        ];
        foreach ($callers as $path => $call) {
            $source = self::source($path);
            self::assertStringContainsString($call, $source, $path);
            foreach (['evaluateFolderAccesLevel', 'min($arrTmp)', 'max($arrTmp)', '$levelByType'] as $former) {
                self::assertStringNotContainsString($former, $source, $path);
            }
        }
    }
}
