<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace ClassificationRuntime;

use PHPUnit\Framework\TestCase;

/** Answer the queries of the handler without a database and record its writes. */
final class DB
{
    /** @var list<string> */
    public static array $writes = [];

    /** Answer the item lookup, then the stored classification. */
    public static function queryFirstRow(string $query, mixed ...$args): ?array
    {
        return str_contains($query, 'data_classification')
            ? ['level' => 3, 'updated_at' => 1, 'updated_by_login' => 'owner']
            : ['id' => 42, 'label' => 'Restricted', 'id_tree' => 10];
    }

    /** Answer the stored level. */
    public static function queryFirstField(string $query, mixed ...$args): int { return 3; }

    /** Record the transaction boundaries. */
    public static function startTransaction(): void { self::$writes[] = 'start'; }

    /** Record the transaction boundaries. */
    public static function commit(): void { self::$writes[] = 'commit'; }

    /** Record the transaction boundaries. */
    public static function rollback(): void { self::$writes[] = 'rollback'; }

    /** Record a deletion. */
    public static function delete(mixed ...$args): void { self::$writes[] = 'delete'; }

    /** Record an upsert. */
    public static function insertUpdate(mixed ...$args): void { self::$writes[] = 'upsert'; }
}

/** Grant the item mutex without a database. */
final class EditionLockGuard
{
    /** Always available in this fixture. */
    public static function acquire(string $table, int $objectId, int $waitSeconds = 0): self { return new self(); }
}

/** Advance the item revision once the history entry is written. */
function lockItemEditionRevision(int $itemId): string { return in_array('log', DB::$writes, true) ? '8' : '7'; }

/** Rights answered by the stubs below. */
final class Access
{
    public static bool $readable = true;
    public static bool $editable = true;
    public static bool $reserved = false;

    /** @var list<array{0: int, 1: int, 2: string}> */
    public static array $editChecks = [];
}

/** Model a reservation on this item while the database mutex itself remains available. */
function webEditorBlocked(int $itemId, int $userId): bool
{
    return Access::$reserved && $itemId === 42 && $userId === 7;
}

/** Return the table name unchanged. */
function prefixTable(string $table): string { return $table; }

/** Capture the response without encryption. */
function prepareExchangedData(array $data, string $mode): string { return (string) json_encode($data); }

/** Accept the levels of the fixture. */
function classificationValidLevel(int $level): bool { return $level >= 0 && $level <= 4; }

/** Answer the folder and restriction check. */
function favouriteItemIsReadable(int $userId, int $itemId): bool { return Access::$readable; }

/** Answer the edit-rights check and record it. */
function userCanEditItem(int $userId, int $itemId, string $action = 'edit'): bool
{
    Access::$editChecks[] = [$userId, $itemId, $action];
    return Access::$editable;
}

/** Record the history entry. */
function logItems(mixed ...$args): void { DB::$writes[] = 'log'; }

/**
 * GHSA-xwqw-84jc-7mvr: the classification handlers only checked folder access, so a user excluded
 * by the item's own restrictions could read and rewrite its label.
 */
final class ClassificationAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        DB::$writes = [];
        Access::$readable = true;
        Access::$editable = true;
        Access::$reserved = false;
        Access::$editChecks = [];
    }

    /**
     * Run the shipped handler from its access helper to its end.
     * Like the other authorization sentinels, it evaluates the shipped source, never external input.
     *
     * @param array<string, mixed> $sessionValues
     * @param array<string, mixed> $SETTINGS
     *
     * @return array<string, mixed>
     */
    private function runHandler(string $post_type, array $sessionValues = [], array $SETTINGS = []): array
    {
        $session = new class ($sessionValues + ['user-accessible_folders' => [10], 'user-login' => 'caller']) {
            /** Keep the simulated session values. */
            public function __construct(private array $values) {}

            /** Read a simulated session value. */
            public function get(string $key): mixed { return $this->values[$key] ?? null; }
        };
        $lang = new class {
            /** Return stable error keys independently of locale. */
            public function get(string $key): string { return $key; }
        };
        $userId = 7;
        $post_item_id = 42;
        $post_level = 1;

        $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/classification.queries.php'));
        $start = strpos($source, "\$userId = (int) \$session->get('user-id');");
        self::assertNotFalse($start);
        $start = strpos($source, "\n", $start);

        ob_start();
        eval('namespace ClassificationRuntime; ' . substr($source, (int) $start));

        return (array) json_decode((string) ob_get_clean(), true);
    }

    /** The reporter's proof of concept: an excluded folder member neither reads nor writes. */
    public function testExcludedUserIsRefused(): void
    {
        Access::$readable = false;

        foreach (['get_item_classification', 'set_item_classification'] as $type) {
            $response = $this->runHandler($type);
            self::assertTrue($response['error']);
            self::assertArrayNotHasKey('level', $response);
        }
        self::assertSame([], DB::$writes);
    }

    /** "No edit" folder rights and item restrictions refuse the write, without an edition lock. */
    public function testWriteRequiresEditRights(): void
    {
        Access::$editable = false;

        self::assertTrue($this->runHandler('set_item_classification')['error']);
        self::assertSame([[7, 42, '']], Access::$editChecks);
        self::assertSame([], DB::$writes);
        self::assertSame(3, $this->runHandler('get_item_classification')['level']);
    }

    /** The global read-only flag still refuses the write, personal folders included. */
    public function testReadOnlyAccountCannotClassify(): void
    {
        self::assertTrue($this->runHandler('set_item_classification', ['user-read_only' => 1])['error']);
        self::assertSame([], DB::$writes);
    }

    /** With manager_edit, a manager reads the label the item card shows, but needs edit rights to change it. */
    public function testManagerOverrideIsReadOnly(): void
    {
        Access::$readable = false;
        Access::$editable = false;
        $manager = ['user-manager' => 1];

        self::assertSame(3, $this->runHandler('get_item_classification', $manager, ['manager_edit' => '1'])['level']);
        self::assertTrue($this->runHandler('set_item_classification', $manager, ['manager_edit' => '1'])['error']);
        self::assertTrue($this->runHandler('get_item_classification', $manager, ['manager_edit' => '0'])['error']);
        self::assertTrue($this->runHandler(
            'get_item_classification',
            $manager + ['user-accessible_folders' => [11]],
            ['manager_edit' => '1']
        )['error']);
        self::assertSame([], DB::$writes);
    }

    /** A reservation leaves the classification readable but blocks changes before any write. */
    public function testReservedItemCannotBeReclassified(): void
    {
        Access::$reserved = true;
        self::assertSame(3, $this->runHandler('get_item_classification')['level']);
        self::assertSame(
            ['error' => true, 'message' => 'edition_lock_busy'],
            $this->runHandler('set_item_classification')
        );
        self::assertSame([], DB::$writes);
    }

    /** A user with the rights still reads and writes. */
    public function testEditorClassifies(): void
    {
        self::assertSame(3, $this->runHandler('get_item_classification')['level']);
        self::assertSame(
            ['error' => false, 'level' => 1, 'previous_edition_revision' => '7', 'edition_revision' => '8'],
            $this->runHandler('set_item_classification')
        );
        self::assertSame(['start', 'upsert', 'log', 'commit'], DB::$writes);
    }
}
