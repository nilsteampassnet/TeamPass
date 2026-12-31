<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\ActiveAdministrators;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use function TeamPass\Tests\SourceStructure\functionSource;

require_once __DIR__ . '/../Fixtures/php_source_structure.php';
require_once __DIR__ . '/../../app/vendor/sergeytsalkov/meekrodb/db.class.php';

/** Run the production query with the shipped MeekroDB placeholder parser. */
final class DB
{
    public static \PDO $connection;

    /** Execute the actual SELECT against the in-memory users table. */
    public static function query(string $sql, mixed ...$params): array
    {
        return self::$connection->query(\DB::parse($sql, ...$params))->fetchAll(\PDO::FETCH_ASSOC);
    }
}

/** Exercise a non-default installation prefix. */
function prefixTable(string $table): string
{
    return 'custom_' . $table;
}

/** Internal accounts, or none to cover the query without an exclusion list. */
function teampassGetSystemAccountIds(): array
{
    return ActiveAdministratorsTest::$systemIds;
}

final class ActiveAdministratorsTest extends TestCase
{
    /** @var array<int> */
    public static array $systemIds = [90];

    private const SOURCES = __DIR__ . '/../../app/sources/';

    /** Load the production helper in this namespace and build the users table. */
    protected function setUp(): void
    {
        self::$systemIds = [90];
        $source = (string) file_get_contents(self::SOURCES . 'main.functions.php');
        foreach (['teampassGetActiveAdministrators', 'teampassWouldRemoveLastAdministrator'] as $name) {
            if (!function_exists(__NAMESPACE__ . '\\' . $name)) {
                // Trusted input: the repository's own source, never user data.
                eval('namespace ' . __NAMESPACE__ . '; ' . functionSource($source, $name));
            }
        }
        if (!extension_loaded('pdo_sqlite')) {
            return;
        }
        DB::$connection = new \PDO('sqlite::memory:');
        DB::$connection->exec(<<<'SQL'
            CREATE TABLE custom_users (id INTEGER PRIMARY KEY, email TEXT, pw TEXT,
                admin INTEGER, disabled INTEGER, deleted_at TEXT);
            INSERT INTO custom_users (id, email, pw, admin, disabled, deleted_at) VALUES
                (1, '', 'hash', 1, 0, NULL),
                (2, 'disabled@example.test', 'hash', 1, 1, NULL),
                (3, 'deleted@example.test', 'hash', 1, 0, '1700000000'),
                (4, 'member@example.test', 'hash', 0, 0, NULL),
                (5, 'nopass@example.test', '', 1, 0, '0'),
                (6, 'alice@example.test', 'hash', 1, 0, NULL),
                (7, 'bob@example.test', 'hash', 1, 0, ''),
                (90, 'none', 'hash', 1, 0, NULL);
            SQL);
    }

    /** @return array<int> */
    private function ids(bool $withPassword = false): array
    {
        return array_map('intval', array_column(teampassGetActiveAdministrators($withPassword), 'id'));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testOnlyActiveHumanAdministratorsAreListed(): void
    {
        self::assertSame([5, 6, 7], $this->ids());
        self::assertSame([6, 7], $this->ids(true));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testTheInternalAccountNeverStandsInForTheLastAdministrator(): void
    {
        DB::$connection->exec('DELETE FROM custom_users WHERE id IN (5, 6, 7)');
        self::assertSame([], $this->ids());
        self::assertSame([], $this->ids(true));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testTheQueryIsValidWithoutAnyInternalAccount(): void
    {
        self::$systemIds = [];
        DB::$connection->exec('DELETE FROM custom_users WHERE id = 90');
        self::assertSame([5, 6, 7], $this->ids());
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testDisablingOrDeletingKeepsOneActiveAdministrator(): void
    {
        // 1 has no email but can sign in: it remains
        self::assertFalse(teampassWouldRemoveLastAdministrator([5, 6, 7]));
        self::assertTrue(teampassWouldRemoveLastAdministrator([1, 5, 6, 7]));

        DB::$connection->exec('DELETE FROM custom_users WHERE id IN (1, 5, 6)');
        self::assertTrue(teampassWouldRemoveLastAdministrator([7]));
        self::assertTrue(teampassWouldRemoveLastAdministrator([4, 7]));
        self::assertFalse(teampassWouldRemoveLastAdministrator([2, 3, 4]));
        self::assertFalse(teampassWouldRemoveLastAdministrator([]));

        // Nobody left to protect: the accounts can still be cleaned up
        DB::$connection->exec('DELETE FROM custom_users WHERE id = 7');
        self::assertFalse(teampassWouldRemoveLastAdministrator([2]));
    }

    /** Every handler that disables or deletes accounts asks first, before it writes. */
    public function testDisableAndDeleteHandlersAreGuarded(): void
    {
        $users = (string) file_get_contents(self::SOURCES . 'users.queries.php');
        $handlers = [
            "case 'delete_user':" => "'deleted_at' => \$timestamp",
            "case 'manage_user_disable_status':" => "'disabled' => empty(",
            'case "disable_users_batch":' => 'disableUsersBatch($userIds',
            'case "delete_users_batch":' => 'deleteUsersBatch($userIds',
        ];
        foreach ($handlers as $case => $write) {
            $start = strpos($users, $case);
            self::assertIsInt($start, $case);
            $end = strpos($users, $write, $start);
            self::assertIsInt($end, $case);
            self::assertStringContainsString('teampassWouldRemoveLastAdministrator(', substr($users, $start, $end - $start), $case);
        }
    }

    /** Both call sites must go through the shared list. */
    public function testCallSitesUseTheSharedList(): void
    {
        $users = (string) file_get_contents(self::SOURCES . 'users.queries.php');
        $guard = strpos($users, 'teampassGetActiveAdministrators(true)');
        self::assertIsInt($guard);
        self::assertStringContainsString("'at_least_one_administrator_is_requested'", substr($users, $guard, 500));

        $identify = (string) file_get_contents(self::SOURCES . 'identify.php');
        $mail = strpos($identify, "'enable_send_email_on_user_login'");
        self::assertIsInt($mail);
        self::assertStringContainsString('teampassGetActiveAdministrators()', substr($identify, $mail, 500));
    }
}
