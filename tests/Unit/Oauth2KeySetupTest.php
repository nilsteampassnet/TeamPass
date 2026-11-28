<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\Oauth2KeySetup;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use function TeamPass\Tests\SourceStructure\functionSource;

require_once __DIR__ . '/../Fixtures/php_source_structure.php';
require_once __DIR__ . '/../../app/sources/oauth2_identity_logic.php';
require_once __DIR__ . '/../../app/sources/user_keys_task_logic.php';

const TP_USER_ID = 99;
const NUMBER_ITEMS_IN_BATCH = 10;

/** In-memory persistence for the sign-in functions, including transaction and audit order. */
final class DB
{
    public static array $account;
    public static array $tasks;
    public static array $events;
    public static array $batches;
    public static array $diagnostics;
    public static string $privateKey;
    public static bool $integrityValid;
    public static bool $transaction;
    private static array $snapshot;
    private static int $taskId;

    public static function startTransaction(): void
    {
        self::$snapshot = [self::$account, self::$tasks, self::$privateKey, self::$events, self::$batches];
        self::$transaction = true;
    }

    public static function rollback(): void
    {
        [self::$account, self::$tasks, self::$privateKey, self::$events, self::$batches] = self::$snapshot;
        self::$transaction = false;
    }

    public static function commit(): void
    {
        self::$transaction = false;
    }

    public static function queryFirstRow(string $sql, int $id): ?array
    {
        return str_contains($sql, 'FROM users') ? self::$account : (self::$tasks[$id] ?? null);
    }

    public static function queryFirstField(string $sql, int $id): ?string
    {
        return match (true) {
            str_contains($sql, 'SELECT oauth2_identity') => self::$account['oauth2_identity'],
            str_contains($sql, 'SELECT pw') => 'sealed-current-owner-password',
            str_contains($sql, 'SELECT public_key') => self::$account['public_key'],
            default => throw new RuntimeException('Unexpected query in the test double.'),
        };
    }

    public static function insert(string $table, array $row): void
    {
        if ($table !== 'background_tasks') {
            throw new RuntimeException('Unexpected insert in the test double.');
        }
        self::$taskId = max(100, (int) self::$account['ongoing_process_id'], ...array_keys(self::$tasks)) + 1;
        self::$tasks[self::$taskId] = $row + ['status' => null];
    }

    public static function insertId(): int
    {
        return self::$taskId;
    }

    public static function update(string $table, array $values, string $where, int $id): void
    {
        if ($table !== 'users') {
            throw new RuntimeException('Unexpected update in the test double.');
        }
        self::$account = array_replace(self::$account, $values);
    }
}

final class PasswordManager
{
    public function hashPassword(string $password): string
    {
        return 'hash:' . $password;
    }
}

function prefixTable(string $table): string { return $table; }
function oauth2SessionIdentity(): string { return 'verified-provider-identity'; }
function isOauth2LoginBoundToUser(string $login): bool { return $login === 'provider-user'; }
function teampassGetSystemAccountIds(): array { return [TP_USER_ID]; }
function oauth2AccountIsReserved(string $username, array $account, array $ids): bool { return in_array($account['id'], $ids, true); }
function oauth2IdentityBoundElsewhere(string $identity, int $id): string { return ''; }
function oauth2PersistSessionIdentity(array $settings, int $id, string $username): void { DB::$account['oauth2_identity'] ??= oauth2SessionIdentity(); }
function getCurrentPrivateKey(int $id): string { return DB::$privateKey; }
function decryptPrivateKey(string $password, string $ciphertext): string { return $ciphertext === 'rewrapped:' . $password ? 'private-pem' : ''; }
function getServerSecret(): string { return 'fixture-secret'; }
function verifyKeyIntegrity(array $account, string $secret): bool { return DB::$integrityValid; }
function decryptPrivateKeyBackup(string $backup, string $seed, string $publicKey, array $settings): string { return 'private-pem'; }
function encryptPrivateKey(string $password, string $key): string { return 'rewrapped:' . $password; }
function insertPrivateKeyWithCurrentFlag(int $id, string $key): void { DB::$privateKey = $key; }
function tpUserKeyDiagnosis(array $settings): array { return ['status' => 'ok']; }
function cryption(string $value, string $key, string $action, array $settings): array { return ['string' => 'sealed:' . $value]; }
function createUserTasks(int $taskId, int $batchSize): void { DB::$batches[$taskId] = $batchSize; }
function logEvents(array $settings, string $type, string $event, string $who, ?string $login = null, ?string $detail = null): void
{
    DB::$events[] = [$type, $event, DB::$transaction];
}
function logDirectoryKeySetupException(string $operation, Throwable $e): void { DB::$diagnostics[] = [get_class($e), $e->getMessage()]; }
function error_log(string $message): void { DB::$diagnostics[] = $message; }

/** Run the production state transitions without bootstrapping a web request. */
final class Oauth2KeySetupTest extends TestCase
{
    private const SETTINGS = ['oauth2_enabled' => 1];
    private const KEY_PASSWORD = 'provider-derived-test-password';

    protected function setUp(): void
    {
        DB::$account = [
            'id' => 42,
            'login' => 'provider-user',
            'auth_type' => 'oauth2',
            'disabled' => 0,
            'special' => 'oauth2-key-setup',
            'ongoing_process_id' => null,
            'oauth2_identity' => null,
            'otp_provided' => 1,
            'private_key_backup' => 'sealed-backup',
            'user_derivation_seed' => 'fixture-seed',
            'public_key' => 'original-public-key',
        ];
        DB::$privateKey = 'protected-by-provisioning-code';
        DB::$integrityValid = true;
        DB::$transaction = false;
        DB::$tasks = DB::$events = DB::$batches = DB::$diagnostics = [];

        if (!function_exists(__NAMESPACE__ . '\completeImportedOauth2KeySetup')) {
            $root = dirname(__DIR__, 2);
            $identify = (string) file_get_contents($root . '/app/sources/identify.php');
            $main = (string) file_get_contents($root . '/app/sources/main.functions.php');
            eval('namespace ' . __NAMESPACE__ . '; use RuntimeException; use Throwable; '
                . functionSource($identify, 'completeImportedOauth2KeySetup')
                . functionSource($identify, 'retryOauth2KeyDistribution')
                . functionSource($main, 'enqueueOauth2KeyDistribution')
                . functionSource($main, 'queueImportedOauth2KeyDistribution'));
        }
    }

    /** A successful key rewrap is audited after the account update commits. */
    public function testSuccessfulRewrapIsAudited(): void
    {
        $updated = completeImportedOauth2KeySetup(DB::$account, 'provider-user', self::KEY_PASSWORD, self::SETTINGS);

        self::assertSame(1, $updated['is_ready_for_usage']);
        self::assertSame('original-public-key', DB::$account['public_key']);
        self::assertSame('rewrapped:' . self::KEY_PASSWORD, DB::$privateKey);
        self::assertSame([['user_connection', 'auto_reencryption_success', false]], DB::$events);
    }

    /** Integrity failure preserves the keys and the alert survives the rollback. */
    public function testIntegrityFailureIsAuditedAfterRollback(): void
    {
        DB::$integrityValid = false;
        $before = DB::$account;
        self::assertNull(completeImportedOauth2KeySetup($before, 'provider-user', self::KEY_PASSWORD, self::SETTINGS));

        self::assertSame($before, DB::$account);
        self::assertSame('protected-by-provisioning-code', DB::$privateKey);
        self::assertSame([['security_alert', 'key_integrity_check_failed', false]], DB::$events);
        self::assertSame([[RuntimeException::class, 'The imported key backup failed its integrity check.']], DB::$diagnostics);
    }

    /** A binding that changed since primary authentication still produces an audit event. */
    public function testIdentityRefusalUnderTheLockSurvivesRollback(): void
    {
        $before = DB::$account;
        DB::$account['oauth2_identity'] = 'different-identity';
        self::assertNull(completeImportedOauth2KeySetup($before, 'provider-user', self::KEY_PASSWORD, self::SETTINGS));

        self::assertSame('different-identity', DB::$account['oauth2_identity']);
        self::assertSame([['failed_auth', 'oauth2_identity_mismatch', false]], DB::$events);
    }

    /** An interrupted legacy import must distribute its keys before entering the vault. */
    public function testLegacyImportQueuesDistributionWithTheRewrappedKey(): void
    {
        DB::$account['special'] = 'user_added_from_ad';
        $updated = completeImportedOauth2KeySetup(DB::$account, 'provider-user', self::KEY_PASSWORD, self::SETTINGS);
        $taskId = $updated['ongoing_process_id'];
        $arguments = json_decode(DB::$tasks[$taskId]['arguments'], true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('generate-keys', DB::$account['special']);
        self::assertSame(0, DB::$account['is_ready_for_usage']);
        self::assertSame(0, DB::$account['otp_provided']);
        self::assertSame('sealed:' . self::KEY_PASSWORD, $arguments['new_user_pwd']);
        self::assertSame('none', $arguments['final_special_after_generation']);
        self::assertSame(1, $arguments['user_self_change']);
        self::assertSame(NUMBER_ITEMS_IN_BATCH, DB::$batches[$taskId]);
    }

    /** A task missing its old owner protection can be rebuilt from its encrypted target code. */
    public function testNonResumableTaskIsRequeuedWithoutChangingThePair(): void
    {
        DB::$account['special'] = 'generate-keys';
        DB::$account['otp_provided'] = 0;
        DB::$account['ongoing_process_id'] = 101;
        DB::$tasks[101] = [
            'process_type' => 'create_user_keys',
            'status' => 'failed',
            'arguments' => json_encode([
                'new_user_id' => 42,
                'new_user_pwd' => '',
                'new_user_code' => 'sealed-original-code',
                'owner_id' => TP_USER_ID,
            ], JSON_THROW_ON_ERROR),
        ];

        self::assertTrue(retryOauth2KeyDistribution(DB::$account, 101, self::SETTINGS));
        $replacement = DB::$account['ongoing_process_id'];
        self::assertNotSame(101, $replacement);
        $arguments = json_decode(DB::$tasks[$replacement]['arguments'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('sealed-original-code', $arguments['new_user_code']);
        self::assertSame('sealed-current-owner-password', $arguments['creator_pwd']);
        self::assertSame(1, $arguments['user_self_change']);
        self::assertSame('protected-by-provisioning-code', DB::$privateKey);
        self::assertStringContainsString('task 101 -> ' . $replacement, DB::$diagnostics[0]);
        self::assertTrue(retryOauth2KeyDistribution(DB::$account, 101, self::SETTINGS));
        self::assertCount(2, DB::$tasks);
    }

    public function testPurgedDistributionIsRebuiltOnceForTheSameKeyPair(): void
    {
        DB::$account['special'] = 'generate-keys';
        DB::$account['otp_provided'] = 0;
        DB::$account['ongoing_process_id'] = 101;
        $before = DB::$account;

        $updated = completeImportedOauth2KeySetup($before, 'provider-user', self::KEY_PASSWORD, self::SETTINGS);
        $replacement = $updated['ongoing_process_id'];
        $arguments = json_decode(DB::$tasks[$replacement]['arguments'], true, flags: JSON_THROW_ON_ERROR);

        self::assertNotSame(101, $replacement);
        self::assertSame(0, $updated['is_ready_for_usage']);
        self::assertSame($before['public_key'], DB::$account['public_key']);
        self::assertSame('rewrapped:' . self::KEY_PASSWORD, DB::$privateKey);
        self::assertSame(hash('sha256', $before['public_key']), $arguments['target_public_key_hash']);
        self::assertSame(1, $arguments['user_self_change']);
        self::assertSame(['ongoing_process_id' => $replacement], completeImportedOauth2KeySetup(
            $before,
            'provider-user',
            self::KEY_PASSWORD,
            self::SETTINGS
        ));
        self::assertCount(1, DB::$tasks);
    }

    public function testTaskForAnOlderPairCannotBeRequeued(): void
    {
        DB::$account['special'] = 'generate-keys';
        DB::$account['otp_provided'] = 0;
        DB::$account['ongoing_process_id'] = 101;
        DB::$tasks[101] = [
            'process_type' => 'create_user_keys',
            'status' => 'failed',
            'arguments' => json_encode([
                'new_user_id' => 42,
                'new_user_code' => 'sealed-original-code',
                'owner_id' => TP_USER_ID,
                'target_public_key_hash' => hash('sha256', 'superseded-public-key'),
            ], JSON_THROW_ON_ERROR),
        ];
        $before = DB::$account;

        self::assertFalse(retryOauth2KeyDistribution($before, 101, self::SETTINGS));
        self::assertSame($before, DB::$account);
        self::assertCount(1, DB::$tasks);
        self::assertSame('failed', DB::$tasks[101]['status']);
    }
}
