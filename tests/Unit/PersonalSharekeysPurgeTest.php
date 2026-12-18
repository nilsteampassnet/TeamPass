<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 TeamPass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\PersonalSharekeysPurge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;

const TP_USER_ID = 99;
const API_USER_ID = 98;
const OTV_USER_ID = 97;
const SSH_USER_ID = 96;
const OWNER = 5;
const CREATOR = 6;

/** The real queries of both purges, run on SQLite. */
final class DB
{
    public static SQLite3 $db;

    private static function bind(string $sql, array $values): string
    {
        return (string) preg_replace_callback('/%(li|ls|i|s)/', static function (array $match) use (&$values): string {
            $value = array_shift($values);
            return match ($match[1]) {
                'i' => (string) (int) $value,
                's' => "'" . SQLite3::escapeString((string) $value) . "'",
                default => '(' . implode(',', array_map('intval', $value)) . ')',
            };
        }, $sql);
    }

    public static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        return $rows;
    }

    public static function queryFirstColumn(string $sql, mixed ...$values): array
    {
        return array_map(static fn (array $row): mixed => reset($row), self::rows(self::bind($sql, $values)));
    }

    public static function query(string $sql, mixed ...$values): void
    {
        self::$db->exec(self::bind($sql, $values));
    }

    public static function delete(string $table, string $where, mixed ...$values): void
    {
        self::$db->exec('DELETE FROM ' . $table . ' WHERE ' . self::bind($where, $values));
    }
}

function loadClasses(string $class): void
{
}

function prefixTable(string $table): string
{
    return $table;
}

function mysqli_begin_transaction(mixed ...$arguments): void
{
}

function mysqli_commit(mixed $link): void
{
}

function mysqli_query(mixed $link, string $sql): object
{
    $rows = [];
    if (str_starts_with(ltrim($sql), 'SELECT')) {
        $rows = DB::rows($sql);
    } else {
        DB::$db->exec($sql);
    }

    return (object) ['rows' => $rows];
}

function mysqli_free_result(object $result): void
{
}

function mysqli_error(mixed $link): string
{
    return '';
}

function mysqli_num_rows(object $result): int
{
    return count($result->rows);
}

function mysqli_fetch_assoc(object $result): ?array
{
    return array_shift($result->rows);
}

/** Loads one production function in this namespace, so it calls the functions above. */
function loadFunction(string $file, string $name): void
{
    $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../' . $file));
    $start = (int) strpos($source, 'function ' . $name . '(');
    eval('namespace ' . __NAMESPACE__ . '; ' . substr($source, $start, (int) strpos($source, "\n}\n", $start) + 3 - $start));
}

loadFunction('app/sources/main.functions.php', 'purgeUnnecessaryKeysForUser');
loadFunction('public/install/upgrade_operations.php', 'installPurgeUnnecessaryKeysForUser');
loadFunction('public/install/upgrade_operations.php', 'cleanDuplicateSharekeys');

/**
 * The purge of foreign sharekeys on personal items runs at every upgrade and in the daily personal
 * folders task. The owner is the user whose personal tree holds the item (#5493).
 */
class PersonalSharekeysPurgeTest extends TestCase
{
    protected function setUp(): void
    {
        DB::$db = new SQLite3(':memory:');
        DB::$db->enableExceptions(true);
        foreach ([
            'CREATE TABLE nested_tree (id INTEGER, parent_id INTEGER, title TEXT, personal_folder INTEGER, nleft INTEGER, nright INTEGER)',
            'CREATE TABLE items (id INTEGER, id_tree INTEGER, perso INTEGER)',
            'CREATE TABLE log_items (increment_id INTEGER, id_item INTEGER, id_user INTEGER, action TEXT)',
            'CREATE TABLE files (id INTEGER, id_item INTEGER)',
            'CREATE TABLE categories_items (id INTEGER, item_id INTEGER)',
            'CREATE TABLE webauthn_credentials (id INTEGER, item_id INTEGER)',
            'INSERT INTO categories_items VALUES (30, 7)',
            // Personal tree of OWNER (with a subfolder), personal tree of CREATOR
            "INSERT INTO nested_tree VALUES (1, 0, '5', 1, 1, 4), (2, 1, 'sub', 1, 2, 3), (3, 0, '6', 1, 5, 6)",
        ] as $sql) {
            DB::$db->exec($sql);
        }
        foreach (['items', 'fields', 'files', 'logs', 'webauthn'] as $type) {
            DB::$db->exec('CREATE TABLE sharekeys_' . $type . ' (object_id INTEGER, user_id INTEGER, share_key TEXT)');
        }
    }

    /** An item in the subfolder of OWNER, created by someone else. */
    private function item(int $createdBy, array $keyHolders): void
    {
        DB::$db->exec('INSERT INTO items VALUES (7, 2, 1)');
        DB::$db->exec("INSERT INTO log_items VALUES (1, 7, $createdBy, 'at_creation')");
        foreach ($keyHolders as $user) {
            DB::$db->exec("INSERT INTO sharekeys_items VALUES (7, $user, 'key')");
        }
    }

    private function holders(): array
    {
        return array_column(DB::rows('SELECT user_id FROM sharekeys_items ORDER BY user_id'), 'user_id');
    }

    /** As the upgrade and the daily task do: one pass per user. */
    private function purge(string $function): void
    {
        foreach ([OWNER, CREATOR] as $user) {
            (__NAMESPACE__ . '\\' . $function)($user, '');
        }
    }

    public static function purges(): array
    {
        $cases = [];
        foreach (['purgeUnnecessaryKeysForUser', 'installPurgeUnnecessaryKeysForUser'] as $function) {
            $cases[$function . ', created by another user'] = [$function, CREATOR];
            $cases[$function . ', created by the TP account'] = [$function, TP_USER_ID];
        }
        return $cases;
    }

    #[DataProvider('purges')]
    public function testOwnerKeepsTheKeyAndForeignKeysAreRemoved(string $function, int $createdBy): void
    {
        $this->item($createdBy, [OWNER, CREATOR, TP_USER_ID]);
        $this->purge($function);

        self::assertSame([OWNER, TP_USER_ID], $this->holders());
    }

    #[DataProvider('purges')]
    public function testNothingIsRemovedWhenTheOwnerHoldsNoKey(string $function, int $createdBy): void
    {
        $this->item($createdBy, [CREATOR, TP_USER_ID]);
        $this->purge($function);

        self::assertSame([CREATOR, TP_USER_ID], $this->holders());
    }

    /** Holding the password key does not prove the owner reads the field: its keys stay. */
    #[DataProvider('purges')]
    public function testForeignKeysStayOnAFieldTheOwnerCannotRead(string $function, int $createdBy): void
    {
        $this->item($createdBy, [OWNER, CREATOR, TP_USER_ID]);
        DB::$db->exec("INSERT INTO sharekeys_fields VALUES (30, " . CREATOR . ", 'key')");
        $this->purge($function);

        self::assertSame([OWNER, TP_USER_ID], $this->holders());
        self::assertSame([CREATOR], array_column(DB::rows('SELECT user_id FROM sharekeys_fields'), 'user_id'));
    }

    #[DataProvider('purges')]
    public function testForeignKeysAreRemovedFromAFieldTheOwnerReads(string $function, int $createdBy): void
    {
        $this->item($createdBy, [OWNER, CREATOR]);
        DB::$db->exec("INSERT INTO sharekeys_fields VALUES (30, " . OWNER . ", 'key'), (30, " . CREATOR . ", 'key')");
        $this->purge($function);

        self::assertSame([OWNER], array_column(DB::rows('SELECT user_id FROM sharekeys_fields'), 'user_id'));
    }

    /** The upgrade's duplicate cleanup never keeps an empty key over a usable one (#5493). */
    public function testDuplicateCleanupKeepsTheLatestUsableKey(): void
    {
        DB::$db->exec('CREATE TABLE sharekeys_dups (increment_id INTEGER, object_id INTEGER, user_id INTEGER, share_key TEXT)');
        DB::$db->exec("INSERT INTO sharekeys_dups VALUES
            (1, 7, 5, 'old'), (2, 7, 5, 'usable'), (3, 7, 5, ''),
            (4, 8, 5, ''), (5, 8, 5, ''),
            (6, 9, 5, 'a'), (7, 9, 5, 'b')");

        cleanDuplicateSharekeys('sharekeys_dups');

        self::assertSame(
            [[7, 'usable'], [8, ''], [9, 'b']],
            array_map(
                static fn (array $row): array => [$row['object_id'], $row['share_key']],
                DB::rows('SELECT object_id, share_key FROM sharekeys_dups ORDER BY object_id')
            )
        );
    }
}
