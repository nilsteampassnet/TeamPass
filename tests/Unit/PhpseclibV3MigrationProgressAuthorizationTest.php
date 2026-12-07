<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace PhpseclibV3MigrationProgressRuntime;

use PHPUnit\Framework\TestCase;

/** Answer the handler queries from an in-memory fixture and record them. */
final class DB
{
    /** @var array<int, array<string, mixed>> background_tasks rows, by increment_id. */
    public static array $tasks = [];

    /** @var array<int, array{v1: int, v3: int}> Sharekey counts per user id. */
    public static array $sharekeys = [];

    /** @var array<int, array{total: int, completed: int, failed: int, error: ?string}> Subtasks per task id. */
    public static array $subtasks = [];

    /** @var list<array<int, mixed>> Arguments of every queryFirstField call. */
    public static array $fieldQueries = [];

    /**
     * Return the first task matching every "column = %i|%s" condition of the query,
     * in the order the placeholders appear, like MeekroDB binds them.
     */
    public static function queryFirstRow(string $sql, mixed ...$params): ?array
    {
        preg_match_all('/(\w+)\s*=\s*%[is]\b/', $sql, $matches);
        foreach (self::$tasks as $id => $row) {
            $row['increment_id'] = $id;
            $matchesAll = true;
            foreach ($matches[1] as $index => $column) {
                if ((string) ($row[$column] ?? '') !== (string) ($params[$index] ?? '')) {
                    $matchesAll = false;
                    break;
                }
            }
            if ($matchesAll === true) {
                return $row;
            }
        }

        return null;
    }

    /** Answer the sharekey and subtask counters. */
    public static function queryFirstField(string $sql, mixed ...$params): mixed
    {
        self::$fieldQueries[] = array_merge([$sql], $params);
        $id = (int) ($params[0] ?? 0);

        if (str_contains($sql, 'sharekeys_') === true) {
            $counts = self::$sharekeys[$id] ?? ['v1' => 0, 'v3' => 0];
            return str_contains($sql, 'encryption_version = 3') === true ? $counts['v3'] : $counts['v1'];
        }

        $subtasks = self::$subtasks[$id] ?? ['total' => 0, 'completed' => 0, 'failed' => 0, 'error' => null];
        if (str_contains($sql, 'SELECT error_message') === true) {
            return $subtasks['error'];
        }
        if (str_contains($sql, '"completed"') === true) {
            return $subtasks['completed'];
        }
        if (str_contains($sql, '"failed"') === true) {
            return $subtasks['failed'];
        }

        return $subtasks['total'];
    }
}

/** The posted task id of the current run. */
final class Request
{
    public static mixed $taskId = null;
}

/** Return the table name unchanged. */
function prefixTable(string $table): string
{
    return $table;
}

/** Serve the posted task id: filter_input() reads nothing in CLI. */
function filter_input(int $type, string $name, int $filter = FILTER_DEFAULT): mixed
{
    return $name === 'task_id' ? Request::$taskId : null;
}

/**
 * GHSA-4gx4-crgv-x5q8: get_phpseclibv3_migration_progress read any background task by its
 * sequential id and counted the sharekeys of the user stored in its item_id. Only the caller's
 * own migration task may be read now, and the counters are always the caller's.
 */
final class PhpseclibV3MigrationProgressAuthorizationTest extends TestCase
{
    private const CALLER_ID = 7;
    private const OTHER_USER_ID = 9;

    protected function setUp(): void
    {
        DB::$tasks = [
            // The caller's own migration task, the one the modal polls
            501 => [
                'process_type' => 'phpseclibv3_migration',
                'item_id' => self::CALLER_ID,
                'status' => 'in_progress',
                'is_in_progress' => 1,
                'created_at' => 1700000000,
                'arguments' => (string) json_encode(['sharekeys_per_table' => ['sharekeys_items' => 10, 'sharekeys_logs' => 2]]),
            ],
            // Another user's migration task: the reporter's proof of concept
            502 => [
                'process_type' => 'phpseclibv3_migration',
                'item_id' => self::OTHER_USER_ID,
                'status' => 'in_progress',
                'is_in_progress' => 1,
                'created_at' => 1700000100,
                'arguments' => (string) json_encode(['sharekeys_per_table' => ['sharekeys_items' => 300]]),
            ],
            // A key generation task, with no owner in item_id
            503 => [
                'process_type' => 'create_user_keys',
                'item_id' => null,
                'status' => 'failed',
                'is_in_progress' => -1,
                'created_at' => 1700000200,
                'arguments' => '{}',
            ],
            // An item task whose item id happens to equal the caller's user id
            504 => [
                'process_type' => 'new_item',
                'item_id' => self::CALLER_ID,
                'status' => 'completed',
                'is_in_progress' => -1,
                'created_at' => 1700000300,
                'arguments' => '{}',
            ],
        ];
        DB::$sharekeys = [
            self::CALLER_ID => ['v1' => 1, 'v3' => 2],
            self::OTHER_USER_ID => ['v1' => 40, 'v3' => 50],
        ];
        DB::$subtasks = [
            501 => ['total' => 3, 'completed' => 1, 'failed' => 0, 'error' => null],
            502 => ['total' => 8, 'completed' => 2, 'failed' => 0, 'error' => null],
            503 => ['total' => 12, 'completed' => 11, 'failed' => 1, 'error' => 'fixture failure'],
            504 => ['total' => 4, 'completed' => 4, 'failed' => 0, 'error' => null],
        ];
        DB::$fieldQueries = [];
        Request::$taskId = null;
    }

    /** Return the handler source with normalized line endings. */
    private function source(): string
    {
        return str_replace(
            "\r\n",
            "\n",
            (string) file_get_contents(__DIR__ . '/../../app/sources/phpseclibv3_migration.queries.php')
        );
    }

    /**
     * Run the progress case of the shipped handler as the caller.
     * Like the other authorization sentinels, it evaluates the shipped source, never external input.
     *
     * @return array<string, mixed>
     */
    private function runProgress(int $taskId): array
    {
        $session = new class {
            /** Read a simulated session value. */
            public function get(string $key): mixed
            {
                return ['user-id' => 7, 'key' => 'fixture-key'][$key] ?? null;
            }
        };
        $type = 'get_phpseclibv3_migration_progress';
        Request::$taskId = $taskId;

        $source = $this->source();
        $start = strpos($source, "case 'get_phpseclibv3_migration_progress':");
        self::assertNotFalse($start, 'The progress case must exist.');
        $end = strpos($source, "case 'clear_phpseclibv3_migration_session':", $start);
        self::assertNotFalse($end, 'The progress case must precede the session cleanup case.');

        ob_start();
        eval('namespace PhpseclibV3MigrationProgressRuntime; switch ($type) {' . substr($source, $start, $end - $start) . '}');
        $response = (string) ob_get_clean();
        $decoded = json_decode($response, true);
        self::assertIsArray($decoded, 'The handler must answer JSON: ' . $response);

        return $decoded;
    }

    /** The modal still reads the caller's own migration task, with the caller's counters. */
    public function testOwnMigrationTaskIsReported(): void
    {
        $result = $this->runProgress(501);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame(12, $result['total']);
        // 5 sharekey tables, 1 remaining v1 key each for the caller
        self::assertSame(5, $result['remaining']);
        self::assertSame(3, $result['subtasks_total']);
        self::assertSame(1700000000, $result['created_at']);

        $sharekeyQueries = array_values(array_filter(
            DB::$fieldQueries,
            static fn (array $query): bool => str_contains((string) $query[0], 'sharekeys_')
        ));
        self::assertCount(10, $sharekeyQueries);
        foreach ($sharekeyQueries as $query) {
            self::assertSame(self::CALLER_ID, $query[1], 'Sharekeys are only ever counted for the caller.');
        }
    }

    /** Another user's migration task is answered as missing, before any counter is read. */
    public function testAnotherUsersMigrationTaskIsNotFound(): void
    {
        $result = $this->runProgress(502);

        self::assertSame(['error' => 'Task not found'], $result);
        self::assertSame([], DB::$fieldQueries);
    }

    /** Tasks of another type are never read, even when their item_id equals the caller's id. */
    public function testOtherTaskTypesAreNotFound(): void
    {
        foreach ([503, 504, 999] as $taskId) {
            DB::$fieldQueries = [];
            $result = $this->runProgress($taskId);

            self::assertSame(['error' => 'Task not found'], $result, 'Task ' . $taskId);
            self::assertSame([], DB::$fieldQueries, 'Task ' . $taskId);
        }
    }

    /** The task owner is never taken from the task row. */
    public function testCounterOwnerComesFromTheSession(): void
    {
        $source = $this->source();

        self::assertStringContainsString("\$userId = (int) \$session->get('user-id');", $source);
        self::assertStringNotContainsString("\$task['item_id']", $source);
    }

    /** An expired or revoked session is refused before any request type is handled. */
    public function testSessionIsValidatedBeforeEveryRequestType(): void
    {
        $source = $this->source();
        $check = strpos($source, '$checkUserAccess->checkSession() === false');
        $switch = strpos($source, 'switch ($type)');

        self::assertNotFalse($check, 'The handler must validate the session against the database.');
        self::assertNotFalse($switch);
        self::assertLessThan($switch, $check);
    }
}
