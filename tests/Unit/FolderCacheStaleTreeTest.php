<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net.
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace FolderCacheStaleTreeRuntime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/folder_cache_logic.php';

/** One cache_tree row, the last folder change and the directory roles of one user. */
class DB
{
    public static array $row = [];
    public static int $lastFolderChange = 0;
    public static array $adRoles = [];
    private static int $affected = 0;

    /** Return the cache row, or the role mapped to a directory group. */
    public static function queryFirstRow(string $sql, mixed ...$args): ?array
    {
        if (str_contains($sql, 'ldap_groups_roles') === true) {
            self::$affected = 1;
            return ['role_id' => (int) substr((string) $args[0], 5)];
        }
        return self::$row === [] ? null : self::$row;
    }

    /** Return the last folder change of the instance. */
    public static function queryFirstField(string $sql, mixed ...$args): string
    {
        return (string) self::$lastFolderChange;
    }

    /** Row count of the last read. */
    public static function count(): int
    {
        return self::$affected;
    }

    /** Create the cache row. */
    public static function insert(string $table, array $fields): void
    {
        self::$row = ['increment_id' => 1] + $fields;
    }

    /** Apply a write, with the freshness guard of cacheTreeUserHandler(). */
    public static function update(string $table, array $fields, string $where, mixed ...$args): void
    {
        self::$affected = 0;
        if (str_contains($where, 'increment_id') === true) {
            [, $cacheId, $startedAt, $invalidatedAt] = $args;
            if (self::$row['increment_id'] !== $cacheId
                || self::$row['invalidated_at'] >= $startedAt
                || self::$row['invalidated_at'] !== $invalidatedAt
                || (int) self::$row['timestamp'] > $startedAt
            ) {
                return;
            }
        }
        self::$row = array_replace(self::$row, $fields);
        self::$affected = 1;
    }

    /** Rows changed by the last write. */
    public static function affectedRows(): int
    {
        return self::$affected;
    }
}

/** Controlled clock, so that each step of a scenario has its own second. */
class Clock
{
    public static int $now = 0;
}

/** Replace the system clock in the evaluated functions. */
function time(): int
{
    return Clock::$now;
}

/** Return the table name unchanged. */
function prefixTable(string $table): string
{
    return $table;
}

/** Nothing to load in this fixture. */
function loadClasses(string $className = ''): void
{
}

/** Directory roles stored for the user. */
function getUserRoles(int $userId, ?string $source = null): array
{
    return DB::$adRoles;
}

/** Store the directory roles. */
function setUserRoles(int $userId, array $roleIds, string $source = 'manual'): void
{
    DB::$adRoles = array_map('strval', array_values(array_unique($roleIds)));
}

/** Remove the directory roles. */
function removeUserRolesBySource(int $userId, string $source): void
{
    DB::$adRoles = [];
}

/**
 * #5497: a folder the user just received was missing from the tree although the dropdown had it.
 * The shipped cache writers, the tree reader and the directory role synchronization run here on
 * one in-memory row.
 */
class FolderCacheStaleTreeTest extends TestCase
{
    private const USER = 7;
    private const OLD_TREE = '[{"id":"li_1","data":{"tree_counters":true}}]';

    public static function setUpBeforeClass(): void
    {
        $functions = [
            'app/sources/main.functions.php' => ['cacheTreeUserHandler', 'beginUserFolderCacheBuild', 'invalidateUserFolderCache'],
            'app/sources/tree.php' => ['loadTreeStrategy'],
            'app/sources/identify.php' => ['handleUserADGroups'],
        ];
        foreach ($functions as $path => $names) {
            $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../' . $path));
            foreach ($names as $name) {
                self::assertSame(1, preg_match('/^function ' . $name . '\(.*?^}$/ms', $source, $match), $name);
                // Test-only: shipped function bodies, run against the stubs of this namespace.
                eval('namespace ' . __NAMESPACE__ . '; ' . $match[0]);
            }
        }
        if (defined('WIP') === false) {
            define('WIP', false);
        }
    }

    protected function setUp(): void
    {
        DB::$row = [
            'increment_id' => 1, 'user_id' => self::USER, 'data' => self::OLD_TREE,
            'visible_folders' => '[{"id":1}]', 'folders' => '[1]', 'timestamp' => '100', 'invalidated_at' => 50,
        ];
        DB::$lastFolderChange = 90;
        DB::$adRoles = [];
        Clock::$now = 300;
    }

    /** Both partial writers: the dropdown of the Items page and the API. */
    public static function partialWriters(): array
    {
        return ['dropdown' => ['visible_folders'], 'API' => ['folders']];
    }

    /** A folder change the tree did not pick up yet survives a partial write. */
    #[DataProvider('partialWriters')]
    public function testPartialWriteDoesNotHideAFolderChange(string $field): void
    {
        DB::$lastFolderChange = 200;
        self::assertTrue($this->treeIsRebuilt());

        self::assertTrue($this->write('[1,2]', $field));

        self::assertSame('[1,2]', DB::$row[$field]);
        self::assertTrue($this->treeIsRebuilt());
        // A second partial write changes nothing to it.
        Clock::$now = 400;
        $this->write('[1,2]', $field);
        self::assertTrue($this->treeIsRebuilt());
    }

    /** Same for a row marked stale without being emptied, as an upgrade does. */
    #[DataProvider('partialWriters')]
    public function testPartialWriteDoesNotHideAnInvalidation(string $field): void
    {
        DB::$row['invalidated_at'] = 200;
        $this->write('[1,2]', $field);

        self::assertTrue($this->treeIsRebuilt());
    }

    /** A current tree is kept: the dropdown is rewritten at every page load. */
    #[DataProvider('partialWriters')]
    public function testPartialWriteKeepsACurrentTree(string $field): void
    {
        $this->write('[1,2]', $field);

        self::assertSame(self::OLD_TREE, DB::$row['data']);
        self::assertFalse($this->treeIsRebuilt());
    }

    /** The rebuilt tree is served again, including after the next partial write. */
    public function testRebuiltTreeIsCachedAgain(): void
    {
        DB::$lastFolderChange = 200;
        $this->write('[1,2]', 'folders');
        Clock::$now = 400;
        $this->write('[{"id":"li_2","data":{"tree_counters":true}}]', '');
        self::assertFalse($this->treeIsRebuilt());

        Clock::$now = 500;
        $this->write('[1,2]', 'folders');
        self::assertFalse($this->treeIsRebuilt());
    }

    /** Roles granted or removed by the directory at login force a new tree. */
    public function testDirectoryRoleChangeDropsTheTree(): void
    {
        $settings = ['enable_ad_users_with_ad_groups' => '1'];
        handleUserADGroups('jdoe', ['id' => self::USER], ['role-3'], $settings);
        self::assertSame(['3'], DB::$adRoles);
        self::assertTrue($this->treeIsRebuilt());

        foreach ([[[], $settings], [['role-3'], []]] as [$groups, $currentSettings]) {
            $this->setUp();
            DB::$adRoles = ['3'];
            handleUserADGroups('jdoe', ['id' => self::USER], $groups, $currentSettings);
            self::assertSame([], DB::$adRoles);
            self::assertTrue($this->treeIsRebuilt());
        }
    }

    /** The synchronization runs at every login: unchanged roles keep the cache. */
    public function testUnchangedDirectoryRolesKeepTheTree(): void
    {
        DB::$adRoles = ['3', '5'];
        handleUserADGroups('jdoe', ['id' => self::USER], ['role-5', 'role-3'], ['enable_ad_users_with_ad_groups' => '1']);

        self::assertSame(self::OLD_TREE, DB::$row['data']);
        self::assertFalse($this->treeIsRebuilt());
    }

    /** Run one cache build and write at the current time. */
    private function write(string $data, string $field): bool
    {
        return cacheTreeUserHandler(self::USER, $data, [], $field, '', beginUserFolderCacheBuild(self::USER));
    }

    /** Ask the shipped reader whether the next tree request rebuilds the tree. */
    private function treeIsRebuilt(): bool
    {
        return loadTreeStrategy(DB::$lastFolderChange, self::USER, 0, true)['state'];
    }
}
