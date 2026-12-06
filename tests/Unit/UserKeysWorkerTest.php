<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 TeamPass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\UserKeysWorker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../app/sources/user_keys_task_logic.php';

const LOG_TASKS = false;
const TP_USER_ID = 99;
const TP_ENCRYPTION_NAME = 'fixture-encryption';
const TARGET_USER = 42;
const ACTIVE_TASK = 100;

/** Transactional in-memory rows for the worker's database calls. */
final class DB
{
    public static array $tables;
    public static ?array $transaction = null;
    public static int $rollbacks = 0;
    public static ?int $refuseWriteFor = null;

    public static function startTransaction(): void
    {
        self::$transaction = self::$tables;
    }

    public static function commit(): void
    {
        self::$transaction = null;
    }

    public static function rollback(): void
    {
        self::$tables = self::$transaction;
        self::$transaction = null;
        self::$rollbacks++;
    }

    public static function transactionDepth(): int
    {
        return (int) (self::$transaction !== null);
    }

    public static function query(string $sql, int ...$values): array
    {
        $table = self::table($sql);
        $rows = self::$tables[$table];
        if ($table !== 'background_subtasks') {
            return $rows;
        }
        $state = str_contains($sql, 'is_in_progress = 1') ? 1 : 0;
        return array_filter($rows, static fn (array $row): bool => $row['task_id'] === $values[0]
            && $row['is_in_progress'] === $state);
    }

    public static function queryFirstRow(string $sql, int ...$values): ?array
    {
        $table = self::table($sql);
        if (str_starts_with($table, 'sharekeys_')) {
            return self::$tables[$table][$values[1]][$values[0]] ?? null;
        }
        if (str_contains($sql, 'FOR UPDATE') && self::transactionDepth() === 0) {
            throw new RuntimeException('The worker attempted to lock the account outside its transaction.');
        }
        return self::$tables[$table][$values[0]] ?? null;
    }

    public static function queryFirstField(string $sql, int $taskId, int|string ...$values): ?int
    {
        foreach (self::$tables[self::table($sql)] as $row) {
            if ($row['task_id'] !== $taskId) {
                continue;
            }
            if (str_contains($sql, 'JSON_EXTRACT')) {
                $match = $row['status'] === $values[0] && json_decode($row['task'], true)['step'] === $values[1];
            } elseif (str_contains($sql, 'increment_id <>')) {
                $match = $row['increment_id'] !== $values[0] && ($row['status'] !== $values[1] || $row['is_in_progress'] !== -1);
            } else {
                $match = $row['status'] === $values[0];
            }
            if ($match) {
                return 1;
            }
        }
        return null;
    }

    public static function update(string $table, array $values, string $where, int $id, ?int $taskId = null): void
    {
        if ($taskId === null || self::$tables[$table][$id]['ongoing_process_id'] === $taskId) {
            self::$tables[$table][$id] = array_replace(self::$tables[$table][$id], $values);
        }
    }

    private static function table(string $sql): string
    {
        if (preg_match('/\bFROM\s+(\w+)/', $sql, $match) !== 1) {
            throw new RuntimeException('Unexpected fixture query.');
        }
        return $match[1];
    }
}

final class Language {}

final class Logger
{
    public array $warnings = [];

    public function log(string $message, string $level = 'INFO'): void
    {
        if ($level === 'WARNING') {
            $this->warnings[] = $message;
        }
    }
}

function prefixTable(string $name): string { return $name; }
function getForeignPersonalFolderIds(int $userId): array { return []; }
function logEvents(array $settings, mixed ...$arguments): void {}
function cryption(string $value, string $key, string $action, array $settings = []): array { return ['string' => $value]; }
function decryptPrivateKey(string $password, string $key): string { return $key; }
function decryptUserObjectKeyWithMigration(string $key, string $private, string $public, int $id, string $table): string
{
    return $key === 'unreadable-reference' ? '' : $key;
}
function encryptUserObjectKey(string $key, string $public): string { return $public . ':' . $key; }
function insertOrUpdateSharekey(string $table, int $id, int $user, string $key): bool
{
    if ($id === DB::$refuseWriteFor) {
        return false;
    }
    DB::$tables[$table][$user][$id] = ['share_key' => $key];
    return true;
}

// Load the actual trait with test-local database, cryptography and language dependencies.
$source = (string) file_get_contents(__DIR__ . '/../../app/scripts/traits/UserHandlerTrait.php');
eval('namespace ' . __NAMESPACE__ . '; use \Exception; use \RuntimeException; use \Throwable; '
    . str_replace('use TeampassClasses\Language\Language;', '', substr($source, strlen('<?php'))));

final class Worker
{
    use UserHandlerTrait;

    private int $taskId = ACTIVE_TASK;
    private array $settings = [];
    public Logger $logger;

    public function __construct()
    {
        $this->logger = new Logger();
    }

    public function run(array $arguments): void
    {
        $this->generateUserKeys($arguments);
    }
}

final class UserKeysWorkerTest extends TestCase
{
    private const ARGUMENTS = [
        'owner_id' => TP_USER_ID, 'creator_pwd' => 'owner-password',
        'new_user_id' => TARGET_USER, 'new_user_pwd' => 'user-password',
    ];

    private function seed(string $step, string $table, string $sharekeys): void
    {
        DB::$transaction = null;
        DB::$rollbacks = 0;
        DB::$refuseWriteFor = null;
        $account = ['private_key' => 'private', 'login' => 'fixture', 'name' => 'Fixture'];
        $batch = ['task_id' => ACTIVE_TASK, 'status' => 'queued', 'is_in_progress' => 0];
        $object = ['id_tree' => 1, 'folder_id' => 1, 'perso' => 0];
        DB::$tables = [
            'users' => [
                TP_USER_ID => $account + ['public_key' => 'reference-public'],
                TARGET_USER => $account + [
                    'ongoing_process_id' => ACTIVE_TASK, 'public_key' => 'target-public',
                    'is_ready_for_usage' => 0, 'special' => 'generate-keys',
                ],
            ],
            'background_tasks' => [ACTIVE_TASK => []],
            'background_subtasks' => [
                1 => $batch + ['increment_id' => 1, 'task' => json_encode(['step' => $step, 'index' => 0, 'nb' => 2])],
                2 => $batch + ['increment_id' => 2, 'task' => '{"step":"step99"}'],
            ],
            $table => [
                $object + ['id' => 7, 'increment_id' => 7],
                $object + ['id' => 8, 'increment_id' => 8],
            ],
            $sharekeys => [
                TP_USER_ID => [
                    7 => ['share_key' => 'unreadable-reference', 'increment_id' => 7],
                    8 => ['share_key' => 'valid-object-key', 'increment_id' => 8],
                ],
                TARGET_USER => [7 => ['share_key' => 'working-sharekey']],
            ],
        ];
    }

    public static function objectTypes(): array
    {
        return [
            'items' => ['step20', 'items', 'sharekeys_items'],
            'history' => ['step30', 'log_items', 'sharekeys_logs'],
            'custom fields' => ['step40', 'categories_items', 'sharekeys_fields'],
            'suggestions' => ['step50', 'suggestion', 'sharekeys_suggestions'],
            'attachments' => ['step60', 'files', 'sharekeys_files'],
            'passkeys' => ['step70', 'webauthn_credentials', 'sharekeys_webauthn'],
        ];
    }

    #[DataProvider('objectTypes')]
    public function testUnreadableReferencePreservesTargetAndLetsTaskFinish(string $step, string $table, string $sharekeys): void
    {
        $this->seed($step, $table, $sharekeys);
        $worker = new Worker();
        $worker->run(self::ARGUMENTS);

        self::assertSame('working-sharekey', DB::$tables[$sharekeys][TARGET_USER][7]['share_key']);
        self::assertSame('target-public:valid-object-key', DB::$tables[$sharekeys][TARGET_USER][8]['share_key']);
        self::assertCount(1, $worker->logger->warnings);
        self::assertStringContainsString('objects [7]', $worker->logger->warnings[0]);
        self::assertSame(['completed', 'completed'], array_values(array_column(DB::$tables['background_subtasks'], 'status')));
        self::assertNull(DB::$tables['users'][TARGET_USER]['ongoing_process_id']);
        self::assertSame(1, DB::$tables['users'][TARGET_USER]['is_ready_for_usage']);
    }

    public static function replacements(): array
    {
        return ['newer task' => [101, 'target-public'], 'newer key pair' => [ACTIVE_TASK, 'new-public']];
    }

    #[DataProvider('replacements')]
    public function testSupersededTaskRollsBackBeforeFinalizing(int $currentTask, string $publicKey): void
    {
        $this->seed('step20', 'items', 'sharekeys_items');
        // Only finalization remains when an administrator supersedes this task.
        DB::$tables['background_subtasks'][1]['status'] = 'completed';
        DB::$tables['background_subtasks'][1]['is_in_progress'] = -1;
        DB::$tables['users'][TARGET_USER]['ongoing_process_id'] = $currentTask;
        DB::$tables['users'][TARGET_USER]['public_key'] = $publicKey;
        $before = DB::$tables['users'][TARGET_USER];

        try {
            (new Worker())->run(self::ARGUMENTS + ['target_public_key_hash' => hash('sha256', 'target-public')]);
            self::fail('A superseded task returned successfully.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('superseded', $exception->getMessage());
        }
        self::assertSame(1, DB::$rollbacks);
        self::assertSame('failed', DB::$tables['background_subtasks'][2]['status']);
        self::assertSame($before, DB::$tables['users'][TARGET_USER]);
    }

    public function testFailedWriteRollsBackPriorWritesAndLeavesFinalBatchQueued(): void
    {
        $this->seed('step20', 'items', 'sharekeys_items');
        DB::$tables['sharekeys_items'][TP_USER_ID][7]['share_key'] = 'valid-object-key';
        DB::$refuseWriteFor = 8;

        try {
            (new Worker())->run(self::ARGUMENTS);
            self::fail('A worker with a failed write returned successfully.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Could not write', $exception->getMessage());
        }
        self::assertSame(1, DB::$rollbacks);
        self::assertSame('working-sharekey', DB::$tables['sharekeys_items'][TARGET_USER][7]['share_key']);
        self::assertSame(['failed', 'queued'], array_values(array_column(DB::$tables['background_subtasks'], 'status')));
        self::assertSame(ACTIVE_TASK, DB::$tables['users'][TARGET_USER]['ongoing_process_id']);
    }
}
