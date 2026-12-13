<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace KbAssociatedItemsRuntime;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

require_once __DIR__ . '/../../app/sources/search.functions.php';

/** Run the shipped queries on SQLite, with positional MeekroDB-style binding. */
final class DB
{
    public static \SQLite3 $connection;

    /** Translate the placeholders and return every row. */
    public static function query(string $query, mixed ...$args): array
    {
        $query = (string) preg_replace_callback('/%(li|i|s)(?![a-z_])/', static function (array $match) use (&$args): string {
            $value = array_shift($args);
            return match ($match[1]) {
                'li' => '(' . implode(',', array_map('intval', $value)) . ')',
                'i' => (string) (int) $value,
                default => "'" . \SQLite3::escapeString((string) $value) . "'",
            };
        }, $query);
        $result = self::$connection->query($query);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Return the first row. */
    public static function queryFirstRow(string $query, mixed ...$args): ?array
    {
        return self::query($query, ...$args)[0] ?? null;
    }

    /** Return the first value of the first row. */
    public static function queryFirstField(string $query, mixed ...$args): mixed
    {
        $row = self::queryFirstRow($query, ...$args);
        return $row === null ? null : reset($row);
    }
}

/** Return the table name unchanged. */
function prefixTable(string $table): string { return $table; }

/**
 * The knowledge base linked and returned items on folder access alone, which disclosed the label of
 * items restricted to other users.
 */
#[RequiresPhpExtension('sqlite3')]
final class KbAssociatedItemsRestrictionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/kb.queries.php'));
        $code = 'namespace KbAssociatedItemsRuntime; use Symfony\Component\HttpFoundation\Session\SessionInterface;';
        foreach (['kbAccessibleFolders', 'kbIsAdmin', 'kbItemRestrictionSql', 'kbFilterAllowedItemIds',
            'kbLoadAssociatedItemIds', 'kbBuildPersistedAssociatedItemIds', 'kbLoadAssociatedItems'] as $name) {
            self::assertSame(1, preg_match('/^function ' . $name . '\(.*?^}$/ms', $source, $match), $name);
            $code .= "\n" . $match[0];
        }
        eval($code);
    }

    protected function setUp(): void
    {
        DB::$connection = new \SQLite3(':memory:');
        DB::$connection->enableExceptions(true);
        DB::$connection->createFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
        DB::$connection->exec("CREATE TABLE items (id INTEGER, label TEXT, id_tree INTEGER, inactif INTEGER, restricted_to TEXT);
            CREATE TABLE restriction_to_roles (item_id INTEGER, role_id INTEGER);
            CREATE TABLE kb_items (kb_id INTEGER, item_id INTEGER);
            INSERT INTO items VALUES (1,'open',10,0,NULL), (2,'other user',10,0,'8'), (3,'named',10,0,'8;7'),
                (4,'other role',10,0,''), (5,'held role',10,0,''), (6,'other folder',99,0,'');
            INSERT INTO restriction_to_roles VALUES (4,50), (5,60);
            INSERT INTO kb_items VALUES (1,1), (1,2), (1,3), (1,4), (1,5), (1,6);");
    }

    /** User 7 holds role 60 and reads folder 10. */
    private function session(): SessionInterface
    {
        $session = $this->createStub(SessionInterface::class);
        $session->method('get')->willReturnCallback(static fn (string $key): mixed => [
            'user-id' => 7, 'user-admin' => 0, 'user-accessible_folders' => [10], 'user-roles_array' => ['60', ''],
        ][$key] ?? null);

        return $session;
    }

    /** Ids submitted by the client are kept only when the caller passes the item restriction. */
    public function testRestrictedItemsCannotBeLinked(): void
    {
        $allowed = kbFilterAllowedItemIds([1, 2, 3, 4, 5, 6], $this->session());
        sort($allowed);

        self::assertSame([1, 3, 5], $allowed);
    }

    /** Links stored by someone else never disclose a restricted item. */
    public function testStoredLinksToRestrictedItemsAreHidden(): void
    {
        $items = kbLoadAssociatedItems(1, $this->session(), 'https://example.org');

        self::assertSame(['held role', 'named', 'open'], array_column($items, 'label'));
    }

    /** Saving an article keeps the links its editor cannot see. */
    public function testHiddenLinksSurviveAnEdit(): void
    {
        $persisted = kbBuildPersistedAssociatedItemIds(1, [1], $this->session());
        sort($persisted);

        self::assertSame([1, 2, 4, 6], $persisted);
    }
}
