<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * This file is part of the TeamPass project, distributed under the GNU GPL-3.0.
 * Copyright 2009-2026 Teampass.net. See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\FavouritesMutation;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/item_restriction_logic.php';

/** Execute production predicates and writes against disposable, non-default-prefix tables. */
class DB
{
    public static \SQLite3 $connection;
    public static array $folders = [10, 20];
    public static array $roles = [3];
    public static array $events = [];

    /** Begin a SQLite fixture transaction. */
    public static function startTransaction(): void { self::$connection->exec('BEGIN'); }
    /** Commit the tested transition. */
    public static function commit(): void { self::$connection->exec('COMMIT'); }
    /** Roll back a failed transition. */
    public static function rollback(): void { self::$connection->exec('ROLLBACK'); }
    /** Report the last SQLite write count. */
    public static function affectedRows(): int { return self::$connection->changes(); }

    /** Read one fixture row or null. */
    public static function queryFirstRow(string $sql, int ...$values): ?array
    {
        return self::query($sql, ...$values)[0] ?? null;
    }

    /** Translate MeekroDB binding without replacing the production authorization SQL. */
    public static function query(string $sql, int ...$values): array
    {
        $index = 0;
        $sql = str_replace(' FOR UPDATE', '', $sql);
        $sql = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
        $sql = preg_replace_callback('/%i\b/', static function () use (&$index): string {
            return ':value' . $index++;
        }, $sql);
        $statement = self::$connection->prepare($sql);
        foreach ($values as $key => $value) {
            $statement->bindValue(':value' . $key, $value, SQLITE3_INTEGER);
        }
        $result = $statement->execute();
        if ($result->numColumns() === 0) {
            return [];
        }
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Preserve MeekroDB's null result when an item is absent or unauthorized. */
    public static function queryFirstField(string $sql, int ...$values): ?int
    {
        $row = self::query($sql, ...$values)[0] ?? null;
        return $row === null ? null : (int) array_values($row)[0];
    }
}

/** Exercise a non-default installation prefix. */
function prefixTable(string $table): string { return 'fav_fixture_' . $table; }

/** Capture invalidations without starting a daemon. */
function emitWebSocketEvent(string $event, string $target, int $userId, array $data): void
{
    DB::$events[] = [$event, $target, $userId, $data];
}

/** Supply the resolved folder scope; its grant/denial decisions have their own tests. */
function securityPostureAuthorizedFolderIds(int $userId): array { return DB::$folders; }

/** Supply the current roles to the production per-item restriction predicate. */
function securityPostureUserRoleIds(int $userId): array { return DB::$roles; }

#[RequiresPhpExtension('sqlite3')]
class FavouritesMutationTest extends TestCase
{
    /** Load the shipped helpers in an isolated namespace, without installation bootstrap. */
    public static function setUpBeforeClass(): void
    {
        foreach ([
            'main.functions.php' => ['securityPostureItemAccessSql', 'favouriteItemIsReadable', 'addUserFavorite',
                'removeUserFavorite', 'getUserFavorites', 'isUserFavorite', 'mutateUserFavorites', 'changeWebFavorite',
                'webFavoriteSnapshot'],
        ] as $file => $functions) {
            $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file));
            foreach ($functions as $function) {
                $start = strpos($source, 'function ' . $function . '(');
                self::assertNotFalse($start);
                $end = strpos($source, "\n}", $start);
                self::assertNotFalse($end);
                eval('namespace ' . __NAMESPACE__ . ';' . substr($source, $start, $end + 2 - $start));
            }
        }
    }

    protected function setUp(): void
    {
        DB::$connection = new \SQLite3(':memory:');
        DB::$connection->enableExceptions(true);
        DB::$connection->createFunction('CONCAT', static fn (...$values): string => implode('', $values));
        DB::$folders = [10, 20];
        DB::$roles = [3];
        DB::$events = [];
        DB::$connection->exec('CREATE TABLE fav_fixture_items (id INTEGER PRIMARY KEY, id_tree INTEGER, inactif INTEGER DEFAULT 0, deleted_at INTEGER, restricted_to TEXT DEFAULT "");
            CREATE TABLE fav_fixture_restriction_to_roles (item_id INTEGER, role_id INTEGER);
            CREATE TABLE fav_fixture_users_favorites (increment_id INTEGER PRIMARY KEY, user_id INTEGER, item_id INTEGER, created_at INTEGER DEFAULT 0, UNIQUE(user_id,item_id));
            CREATE TABLE fav_fixture_users (id INTEGER PRIMARY KEY, disabled INTEGER DEFAULT 0, deleted_at INTEGER, admin INTEGER DEFAULT 0);
            INSERT INTO fav_fixture_users (id) VALUES (7), (42);
            INSERT INTO fav_fixture_items (id,id_tree,inactif,restricted_to) VALUES
                (1,10,0,""),(2,20,0,""),(3,99,0,""),(4,10,1,""),
                (5,10,0,"42"),(6,10,0,"7"),(7,10,0,""),(8,10,0,""),(9,10,0,"17");
            INSERT INTO fav_fixture_restriction_to_roles VALUES (7,3),(8,4);
            INSERT INTO fav_fixture_users_favorites (user_id,item_id) VALUES (42,1);');
    }

    /** Shared, own-personal, direct-user and held-role access all allow personal bookmarks. */
    public function testReadableItemsCanBeBookmarkedIdempotently(): void
    {
        foreach ([1, 2, 6, 7] as $id) {
            self::assertTrue(favouriteItemIsReadable(7, $id));
            addUserFavorite(7, $id);
            addUserFavorite(7, $id);
        }
        self::assertSame([1, 2, 6, 7], array_map('intval', getUserFavorites(7)));
        self::assertSame([1], array_map('intval', getUserFavorites(42)), 'Other users keep their own favorites');
    }

    /** Missing/deleted items, denied/foreign folders and both restriction types fail closed. */
    public function testUnauthorizedItemsCannotBeBookmarked(): void
    {
        foreach ([0, -1, 999, 3, 4, 5, 8, 9] as $id) {
            self::assertFalse(favouriteItemIsReadable(7, $id), 'Item ' . $id);
        }
        self::assertFalse(favouriteItemIsReadable(0, 1));
        self::assertFalse(favouriteItemIsReadable(-1, 1));
        self::assertSame([], getUserFavorites(7));
        DB::$folders = [];
        self::assertFalse(favouriteItemIsReadable(7, 1));
    }

    /** Revocation between search and click is rechecked rather than trusting the rendered row. */
    public function testChangedFolderAndRoleRightsAreCheckedAgain(): void
    {
        DB::$folders = [10];
        self::assertFalse(favouriteItemIsReadable(7, 2));
        DB::$roles = [];
        self::assertFalse(favouriteItemIsReadable(7, 7));
        self::assertSame([], getUserFavorites(7));
    }

    /** Removing a stale bookmark remains possible and never removes another user's bookmark. */
    public function testRemovalWorksAfterAccessIsLost(): void
    {
        addUserFavorite(7, 1);
        DB::$folders = [];
        self::assertFalse(favouriteItemIsReadable(7, 1));
        foreach ([1, 1] as $id) {
            removeUserFavorite(7, $id);
        }
        self::assertSame([], getUserFavorites(7));
        self::assertSame([1], array_map('intval', getUserFavorites(42)));
    }

    /** Both web entry points share this transition, including retries and stale removal. */
    public function testWebChangesCheckReadabilityOnlyWhenAdding(): void
    {
        self::assertNull(changeWebFavorite(7, 5, true));
        self::assertTrue(changeWebFavorite(7, 1, true));
        self::assertFalse(changeWebFavorite(7, 1, true));
        DB::$folders = [];
        self::assertNull(changeWebFavorite(7, 1, true));
        self::assertTrue(changeWebFavorite(7, 1, false));
        self::assertFalse(changeWebFavorite(7, 1, false));
        self::assertNull(changeWebFavorite(999, 1, false));
        self::assertSame(array_fill(0, 2, ['user_favorites_changed', 'user', 7, []]), DB::$events);
        self::assertSame([1], getUserFavorites(42));
    }

    /** A lost event can be recovered without disclosing inaccessible IDs, even on a role change. */
    public function testWebSnapshot(): void
    {
        foreach ([1, 3, 4, 5, 6, 7, 8] as $id) {
            addUserFavorite(7, $id);
        }
        self::assertSame(['ids' => [7, 6, 1], 'total' => 7], webFavoriteSnapshot(7));
        DB::$roles = [4];
        self::assertSame(['ids' => [8, 6, 1], 'total' => 7], webFavoriteSnapshot(7));
        DB::$connection->exec('UPDATE fav_fixture_items SET deleted_at = 123 WHERE id = 6');
        self::assertSame(['ids' => [8, 1], 'total' => 7], webFavoriteSnapshot(7));
        self::assertNull(changeWebFavorite(7, 6, true));
        DB::$connection->exec('UPDATE fav_fixture_items SET deleted_at = NULL WHERE id = 6');
        self::assertSame(['ids' => [8, 6, 1], 'total' => 7], webFavoriteSnapshot(7));
        self::assertSame(['ids' => [1], 'total' => 1], webFavoriteSnapshot(42));
    }

    /** The quick icon retains its separate read-only policy. */
    public function testBothControllersUseTheSharedTransition(): void
    {
        $base = __DIR__ . '/../../app/sources/';
        $items = file_get_contents($base . 'items.queries.php');
        self::assertMatchesRegularExpression(
            "/case 'action_on_quick_icon':(?:(?!case ').)*'user-read_only'(?:(?!case ').)*changeWebFavorite\\(/s",
            $items
        );
        self::assertStringContainsString('changeWebFavorite(', file_get_contents($base . 'favourites.queries.php'));
    }
}
