<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace LaprItemRestrictionRuntime;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

require_once __DIR__ . '/../../app/sources/item_restriction_logic.php';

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

/** The caller holds role 60. */
function securityPostureUserRoleIds(int $userId): array { return [60]; }

/** Run the shipped code without transport encryption. */
function prepareExchangedData(array $data, string $mode): string { return (string) json_encode($data); }

/** Let the test reach the credential check of laprStartTest(). */
function laprIsHostnameAllowed(string $hostname, array $SETTINGS): bool { return true; }

/** No endpoint holds the target. */
function laprFindEndpointTargets(mixed ...$args): array { return []; }

/** No conflict on the target. */
function laprEndpointTargetConflictMessage(array $targets): string { return ''; }

/** The target is not the TeamPass host. */
function laprClassifySelfTarget(mixed ...$args): array { return ['is_self' => false]; }

/** Fixed client address. */
function getClientIpServer(): string { return '192.0.2.1'; }

/** Never rate limited. */
function laprCheckRateLimit(mixed ...$args): array { return ['allowed' => true]; }

/** No endpoint to replace. */
function laprReplaceableEndpointIds(array $targets): array { return []; }

/** Reached only once the credential item is accepted: stop before the task is queued. */
function laprEndpointCredentialConflict(mixed ...$args): string { return 'managed_item'; }

/**
 * LAPR reads items as TP_USER. Its checks stopped at the folder, so an operator excluded from an item by
 * its own restrictions could have its password sent to a host of their choice.
 */
#[RequiresPhpExtension('sqlite3')]
final class LaprItemRestrictionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $code = 'namespace LaprItemRestrictionRuntime; use Symfony\Component\HttpFoundation\Session\SessionInterface;'
            . 'class_alias(\TeampassClasses\Language\Language::class, __NAMESPACE__ . "\\\\Language");';
        foreach ([
            'lapr.functions.php' => ['laprUserCanWriteFolder', 'laprUserCanReadFolder', 'laprItemRestrictionSql',
                'laprItemRestrictionAllows', 'laprUserCanReadItem', 'laprUserCanWriteItem', 'laprGetUserAccessibleEndpointIds',
                'laprUserCanUseEndpoint', 'laprGetUserEndpointIdsWithUnusableCredential'],
            'lapr_endpoints.queries.php' => ['laprStartTest'],
        ] as $file => $names) {
            $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file));
            foreach ($names as $name) {
                self::assertSame(1, preg_match('/^function ' . $name . '\(.*?^}$/ms', $source, $match), $name);
                $code .= "\n" . $match[0];
            }
        }
        eval($code);
    }

    protected function setUp(): void
    {
        DB::$connection = new \SQLite3(':memory:');
        DB::$connection->enableExceptions(true);
        DB::$connection->createFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
        DB::$connection->exec("CREATE TABLE items (id INTEGER, id_tree INTEGER, perso INTEGER, inactif INTEGER,
                deleted_at INTEGER, restricted_to TEXT);
            CREATE TABLE restriction_to_roles (item_id INTEGER, role_id INTEGER);
            CREATE TABLE lapr_endpoints (id INTEGER, ssh_credential_source INTEGER, status TEXT);
            INSERT INTO items VALUES (1,10,0,0,NULL,NULL), (2,10,0,0,NULL,'8'), (3,10,0,0,NULL,'8;7'),
                (4,10,0,0,NULL,''), (5,10,0,0,NULL,''), (6,99,0,0,NULL,''), (7,10,0,1,5,'8'), (8,10,0,1,5,'');
            INSERT INTO restriction_to_roles VALUES (4,50), (5,60);
            INSERT INTO lapr_endpoints SELECT id + 100, id, 'active' FROM items;");
    }

    /** User 7 reads folder 10, read-only when asked. */
    private function session(array $readOnlyFolders = []): SessionInterface
    {
        $session = $this->createStub(SessionInterface::class);
        $session->method('get')->willReturnCallback(static fn (string $key): mixed => [
            'user-id' => 7, 'user-admin' => 0, 'user-accessible_folders' => [10],
            'user-read_only_folders' => $readOnlyFolders,
        ][$key] ?? null);

        return $session;
    }

    /** Folder access and item restrictions must both let the caller through. */
    public function testItemRestrictionsAreEnforced(): void
    {
        $folders = [1 => 10, 2 => 10, 3 => 10, 4 => 10, 5 => 10, 6 => 99];
        $check = fn (callable $can, SessionInterface $session): array => array_keys(array_filter(
            $folders,
            static fn (int $folder, int $id): bool => $can($id, $folder, $session),
            ARRAY_FILTER_USE_BOTH
        ));

        self::assertSame([1, 3, 5], $check(laprUserCanReadItem(...), $this->session()));
        self::assertSame([1, 3, 5], $check(laprUserCanWriteItem(...), $this->session()));
        self::assertSame([1, 3, 5], $check(laprUserCanReadItem(...), $this->session([10])));
        self::assertSame([], $check(laprUserCanWriteItem(...), $this->session([10])));
    }

    /** An endpoint follows the restrictions of its SSH credential item. */
    public function testEndpointFollowsItsCredentialRestrictions(): void
    {
        $session = $this->session();

        self::assertSame([101, 103, 105], laprGetUserAccessibleEndpointIds($session));
        self::assertFalse(laprUserCanUseEndpoint(102, $session));
        self::assertFalse(laprUserCanUseEndpoint(104, $session));
        self::assertTrue(laprUserCanUseEndpoint(105, $session));
        self::assertSame([108], laprGetUserEndpointIdsWithUnusableCredential($session));
    }

    /** The SSH test refuses a restricted credential before any task can send its password. */
    public function testSshTestRefusesRestrictedCredential(): void
    {
        $lang = $this->createStub(\TeampassClasses\Language\Language::class);
        $lang->method('get')->willReturnArgument(0);

        foreach ([1 => 'lapr_managed_item_cannot_be_credential', 2 => 'error_not_allowed_to', 4 => 'error_not_allowed_to'] as $itemId => $expected) {
            ob_start();
            laprStartTest(
                ['hostname' => 'attacker.example', 'ssh_username' => 'root', 'credential_item_id' => $itemId],
                $this->session(),
                [],
                7,
                $lang
            );
            self::assertSame($expected, json_decode((string) ob_get_clean(), true)['message'], 'item ' . $itemId);
        }
    }

    /** No handler decides on an item from its folder alone, and both item lists are filtered. */
    public function testHandlersNeverCheckTheFolderAlone(): void
    {
        foreach (['lapr_endpoints.queries.php', 'lapr_accounts.queries.php'] as $file) {
            $source = (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file);
            self::assertDoesNotMatchRegularExpression('/laprUserCan(Read|Write)Folder\(/', $source, $file);
            self::assertStringContainsString('laprItemRestrictionSql($session)', $source, $file);
        }
    }
}
