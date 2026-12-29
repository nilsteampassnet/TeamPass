<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 TeamPass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\PersonalItemsMigration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

const TP_USER_ID = 99;
const TP_ENCRYPTION_NAME = 'teampass_aes';
const USER = 5;
const OBJECT = 7;

/** In-memory rows for the database calls of the migration. */
final class DB
{
    /** @var array<string, array<int, array<int, string>>> share_key by table, object and user */
    public static array $sharekeys = [];
    public static array $userUpdate = [];
    public static int $tasksCreated = 0;

    public static function startTransaction(): void
    {
    }

    public static function commit(): void
    {
    }

    public static function query(string $sql, mixed ...$values): array
    {
        // Only the columns the real query selects
        return str_contains($sql, 'FROM log_items')
            ? [['increment_id' => OBJECT]]
            : [['id' => OBJECT, 'pw' => 'ciphertext', 'perso' => 1]];
    }

    public static function queryFirstField(string $sql, mixed ...$values): int
    {
        return 1;
    }

    public static function queryFirstRow(string $sql, mixed ...$values): ?array
    {
        if (preg_match('/FROM (sharekeys_\w+)/', $sql, $table) === 1) {
            $shareKey = self::$sharekeys[$table[1]][$values[0]][$values[1]] ?? null;
            return $shareKey === null ? null : ['share_key' => $shareKey, 'increment_id' => 1];
        }
        if (str_contains($sql, 'personal_items_migrated')) {
            return ['personal_items_migrated' => 0, 'login' => 'user'];
        }
        if (str_contains($sql, 'background_tasks')) {
            return null;
        }
        return ['pw' => '', 'public_key' => 'tp', 'private_key' => ''];
    }

    public static function update(string $table, array $data, mixed ...$where): int
    {
        if ($table === 'users') {
            self::$userUpdate = $data;
            return 1;
        }
        if (isset(self::$sharekeys[$table][$data['object_id']][$data['user_id']]) === false) {
            return 0;
        }
        self::$sharekeys[$table][$data['object_id']][$data['user_id']] = $data['share_key'];
        return 1;
    }

    public static function insert(string $table, array $data): void
    {
        self::$sharekeys[$table][$data['object_id']][$data['user_id']] = $data['share_key'];
    }
}

final class SessionManager
{
    public static function getSession(): object
    {
        return new class {
            public function set(string $name, mixed $value): void
            {
            }
        };
    }
}

final class NestedTree
{
    public function __construct(mixed ...$arguments)
    {
    }

    public function getDescendants(mixed ...$arguments): array
    {
        return [1];
    }
}

function prefixTable(string $table): string
{
    return $table;
}

function personalRootFolderId(int $userId): int
{
    return 1;
}

function logEvents(mixed ...$arguments): void
{
}

function createUserMigrationTask(mixed ...$arguments): void
{
    DB::$tasksCreated++;
}

/** A sharekey is "<key pair>|<object key>": it only opens with the private key of that pair. */
function encryptUserObjectKey(string $objectKey, string $publicKey): string
{
    return $publicKey . '|' . $objectKey;
}

function decryptUserObjectKey(string $shareKey, string $privateKey): string
{
    [$pair, $objectKey] = explode('|', $shareKey, 2) + ['', ''];

    return $privateKey !== '' && $pair === $privateKey ? $objectKey : '';
}

/**
 * Loads a piece of production code in this namespace, so it calls the functions above.
 */
function loadInNamespace(string $code): void
{
    eval('namespace ' . __NAMESPACE__ . '; use Exception; ' . $code);
}

$trait = (string) file_get_contents(__DIR__ . '/../../app/scripts/traits/MigrateUserHandlerTrait.php');
loadInNamespace(substr($trait, (int) strpos($trait, 'trait MigrateUserHandlerTrait')));

$functions = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/main.functions.php'));
$start = (int) strpos($functions, 'function checkAndMigratePersonalItems(');
loadInNamespace(substr($functions, $start, (int) strpos($functions, "\n}\n", $start) + 3 - $start));

final class Worker
{
    use MigrateUserHandlerTrait;

    private array $settings = [];
    public object $logger;

    public function __construct(private string $privateKey)
    {
        $this->logger = new class {
            public array $messages = [];

            public function log(string $message, string $level = 'INFO'): void
            {
                $this->messages[] = $level . ' ' . $message;
            }
        };
    }

    protected function completeTask(): void
    {
    }

    private function getOwnerInfos(mixed ...$arguments): array
    {
        return ['private_key' => $this->privateKey, 'public_key' => 'user'];
    }

    public function run(string $step): void
    {
        $arguments = ['user_id' => USER, 'user_pwd' => '', 'user_private_key' => '', 'personal_folders_ids' => '[1]'];
        if ($step === 'Final') {
            $this->migratePersonalItemsStepFinal($arguments);
            return;
        }
        $this->{'migratePersonalItemsStep' . $step}(['index' => 0, 'nb' => 10], $arguments);
    }
}

/**
 * The migration of personal items queued at the first sign-in after 3.1.5 must never destroy a
 * sharekey it cannot open (#5493). Signing in without the private key is a normal state, for
 * instance while the dialog asking for the previous LDAP password is pending.
 */
class PersonalItemsMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        DB::$sharekeys = [];
        DB::$userUpdate = [];
        DB::$tasksCreated = 0;
    }

    public static function steps(): array
    {
        return [
            'items' => ['10', 'sharekeys_items'],
            'logs' => ['20', 'sharekeys_logs'],
            'fields' => ['30', 'sharekeys_fields'],
            'suggestions' => ['40', 'sharekeys_suggestions'],
            'files' => ['50', 'sharekeys_files'],
        ];
    }

    #[DataProvider('steps')]
    public function testReadableSharekeyIsMigratedInItsOwnTable(string $step, string $table): void
    {
        DB::$sharekeys = [$table => [OBJECT => [USER => 'user|secret']]];

        (new Worker('user'))->run($step);

        self::assertSame(
            [$table => [OBJECT => [USER => 'user|secret', TP_USER_ID => 'tp|secret']]],
            DB::$sharekeys
        );
    }

    #[DataProvider('steps')]
    public function testSharekeyIsKeptWhenThePrivateKeyDoesNotOpenIt(string $step, string $table): void
    {
        $sharekeys = [$table => [OBJECT => [USER => 'user|secret', TP_USER_ID => 'tp|secret']]];
        foreach (['', 'another pair'] as $privateKey) {
            DB::$sharekeys = $sharekeys;
            (new Worker($privateKey))->run($step);
            self::assertSame($sharekeys, DB::$sharekeys);
        }
    }

    public function testUnreadableItemsAreLogged(): void
    {
        DB::$sharekeys = ['sharekeys_items' => [OBJECT => [USER => 'user|secret']]];
        $worker = new Worker('another pair');
        $worker->run('10');

        self::assertCount(1, $worker->logger->messages);
        self::assertStringStartsWith('WARNING ', $worker->logger->messages[0]);
    }

    public function testUserIsReadyButNotMigratedWithoutPrivateKey(): void
    {
        (new Worker(''))->run('Final');
        self::assertSame(1, DB::$userUpdate['is_ready_for_usage']);
        self::assertSame(0, DB::$userUpdate['personal_items_migrated']);

        (new Worker('user'))->run('Final');
        self::assertSame(1, DB::$userUpdate['personal_items_migrated']);
    }

    public function testSubtasksRunInCreationOrderSoTheFinalOneRunsLast(): void
    {
        $trait = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/scripts/traits/MigrateUserHandlerTrait.php'));
        $start = (int) strpos($trait, 'private function migratePersonalItems(');
        $body = substr($trait, $start, (int) strpos($trait, "\n    }\n", $start) - $start);

        self::assertStringContainsString('ORDER BY increment_id ASC', $body);
        self::assertStringNotContainsString('ORDER BY `task`', $body, '"step-final" sorts before "step10" as text.');
    }

    public function testMigrationIsOnlyQueuedByASignInHoldingThePrivateKey(): void
    {
        checkAndMigratePersonalItems(USER, '', 'password');
        self::assertSame(0, DB::$tasksCreated);
        self::assertSame([], DB::$userUpdate, 'The user must stay to migrate.');

        checkAndMigratePersonalItems(USER, 'user', 'password');
        self::assertSame(1, DB::$tasksCreated);
    }
}
