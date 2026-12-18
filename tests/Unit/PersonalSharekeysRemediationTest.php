<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 TeamPass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\PersonalSharekeysRemediation;

use PHPUnit\Framework\TestCase;
use SQLite3;

const TP_USER_ID = 99;
const API_USER_ID = 98;
const OTV_USER_ID = 97;
const SSH_USER_ID = 96;
const OWNER = 5;
const COLLEAGUE = 6;
const ADMIN = 1;

/** The real queries of the remediation engine, run on SQLite. */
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
                'ls' => '(' . implode(',', array_map(static fn ($v): string => "'" . SQLite3::escapeString((string) $v) . "'", $value)) . ')',
                default => '(' . implode(',', array_map('intval', $value)) . ')',
            };
        }, $sql);
    }

    public static function query(string $sql, mixed ...$values): array
    {
        $result = self::$db->query(self::bind($sql, $values));
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        return $rows;
    }

    public static function queryFirstRow(string $sql, mixed ...$values): ?array
    {
        return self::query($sql, ...$values)[0] ?? null;
    }

    public static function queryFirstField(string $sql, mixed ...$values): mixed
    {
        $row = self::queryFirstRow($sql, ...$values);
        return $row === null ? null : reset($row);
    }

    public static function queryFirstColumn(string $sql, mixed ...$values): array
    {
        return array_map(static fn (array $row): mixed => reset($row), self::query($sql, ...$values));
    }

    public static function delete(string $table, string $where, mixed ...$values): void
    {
        self::$db->exec('DELETE FROM ' . $table . ' WHERE ' . self::bind($where, $values));
    }

    public static function startTransaction(): void
    {
    }

    public static function commit(): void
    {
    }

    public static function rollback(): void
    {
    }
}

function prefixTable(string $table): string
{
    return $table;
}

// Load the engine in this namespace, so that it runs against the stub above.
require_once __DIR__ . '/../../app/scripts/personal_sharekeys_logic.php';
$engine = (string) file_get_contents(__DIR__ . '/../../app/scripts/personal_sharekeys_remediation.php');
$engine = str_replace(
    ['<?php', 'declare(strict_types=1);', "require_once __DIR__ . '/personal_sharekeys_logic.php';"],
    '',
    $engine
);
eval('namespace ' . __NAMESPACE__ . '; ' . $engine);

/**
 * The remediation run by upgrade_run_3.2.1.php removes the sharekeys that users other than the owner
 * hold on personal items. It must never remove the last usable keys of an object the owner cannot
 * read: on a 3.0.x database those can be the only way to recover a personal item (#5493).
 */
class PersonalSharekeysRemediationTest extends TestCase
{
    protected function setUp(): void
    {
        DB::$db = new SQLite3(':memory:');
        DB::$db->enableExceptions(true);
        foreach ([
            'CREATE TABLE users (id INTEGER)',
            'CREATE TABLE nested_tree (id INTEGER, parent_id INTEGER, title TEXT, personal_folder INTEGER, nleft INTEGER, nright INTEGER)',
            'CREATE TABLE items (id INTEGER, id_tree INTEGER, perso INTEGER)',
            'CREATE TABLE log_items (increment_id INTEGER, id_item INTEGER, id_user INTEGER, action TEXT, date INTEGER)',
            'CREATE TABLE files (id INTEGER, id_item INTEGER)',
            'CREATE TABLE categories_items (id INTEGER, item_id INTEGER)',
            'INSERT INTO users VALUES (1), (5), (6), (99)',
            "INSERT INTO nested_tree VALUES (1, 0, '5', 1, 1, 4), (2, 1, 'sub', 1, 2, 3)",
            // Item 7 in the owner's personal subfolder, created by the owner, with one custom field
            'INSERT INTO items VALUES (7, 2, 1)',
            "INSERT INTO log_items VALUES (1, 7, 5, 'at_creation', 100)",
            'INSERT INTO categories_items VALUES (30, 7)',
        ] as $sql) {
            DB::$db->exec($sql);
        }
        foreach (['items', 'fields', 'files', 'logs'] as $type) {
            DB::$db->exec('CREATE TABLE sharekeys_' . $type . ' (object_id INTEGER, user_id INTEGER, share_key TEXT)');
        }
    }

    private function keys(string $type, int $objectId, array $holders, string $key = 'key'): void
    {
        foreach ($holders as $user) {
            DB::$db->exec("INSERT INTO sharekeys_{$type} VALUES ({$objectId}, {$user}, '{$key}')");
        }
    }

    private function holders(string $type): array
    {
        return array_column(DB::query('SELECT user_id FROM sharekeys_' . $type . ' ORDER BY user_id'), 'user_id');
    }

    public function testForeignKeysAreRemovedWhenTheOwnerHoldsAKey(): void
    {
        $this->keys('items', 7, [OWNER, COLLEAGUE, ADMIN, TP_USER_ID]);
        $this->keys('fields', 30, [OWNER, COLLEAGUE, TP_USER_ID]);

        $stats = remediatePersonalSharekeys(true);

        self::assertSame([OWNER, TP_USER_ID], $this->holders('items'));
        self::assertSame([OWNER, TP_USER_ID], $this->holders('fields'));
        self::assertSame(1, $stats['cleaned']);
        self::assertSame(3, $stats['foreign_deleted']);
        self::assertSame(0, $stats['foreign_kept']);
    }

    /** The reporter's 3.0.0.21 items: no owner key, no TP key, only other users. */
    public function testKeysOfAnItemTheOwnerCannotReadAreKept(): void
    {
        $this->keys('items', 7, [COLLEAGUE, ADMIN]);
        $this->keys('fields', 30, [COLLEAGUE, ADMIN]);

        $stats = remediatePersonalSharekeys(true);

        self::assertSame([ADMIN, COLLEAGUE], $this->holders('items'));
        self::assertSame([ADMIN, COLLEAGUE], $this->holders('fields'));
        self::assertSame(0, $stats['cleaned']);
        self::assertSame(0, $stats['already_clean']);
        self::assertSame(1, $stats['items_owner_keyless']);
        self::assertSame(4, $stats['foreign_kept']);
    }

    public function testAnEmptyOwnerKeyIsNoKey(): void
    {
        $this->keys('items', 7, [OWNER], '');
        $this->keys('items', 7, [COLLEAGUE]);

        remediatePersonalSharekeys(true);

        self::assertSame([OWNER, COLLEAGUE], $this->holders('items'));
    }

    /** The owner reads the password but not the field: only the field keeps its foreign keys. */
    public function testTheRuleAppliesToEachObject(): void
    {
        $this->keys('items', 7, [OWNER, COLLEAGUE, TP_USER_ID]);
        $this->keys('fields', 30, [COLLEAGUE]);

        $stats = remediatePersonalSharekeys(true);

        self::assertSame([OWNER, TP_USER_ID], $this->holders('items'));
        self::assertSame([COLLEAGUE], $this->holders('fields'));
        self::assertSame(1, $stats['foreign_deleted']);
        self::assertSame(1, $stats['foreign_kept']);
    }

    public function testDryRunChangesNothing(): void
    {
        $this->keys('items', 7, [OWNER, COLLEAGUE]);

        $lines = [];
        $stats = remediatePersonalSharekeys(false, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame([OWNER, COLLEAGUE], $this->holders('items'));
        self::assertSame(1, $stats['foreign_found']);
        self::assertStringContainsString('would delete', $lines[0]);
    }
}
