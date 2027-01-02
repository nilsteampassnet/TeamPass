<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\ScheduledBackupReport;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use function TeamPass\Tests\SourceStructure\functionSource;

require_once __DIR__ . '/../Fixtures/php_source_structure.php';
require_once __DIR__ . '/../../app/vendor/sergeytsalkov/meekrodb/db.class.php';

/** Run the worker's recipient query with the shipped MeekroDB placeholder parser. */
final class DB
{
    public static \PDO $connection;
    public static bool $onlyFailures = false;

    /** Read the two report settings without an installation. */
    public static function queryFirstField(string $sql, string $type, string $key): ?int
    {
        return match ($key) {
            'bck_scheduled_email_report_enabled' => 1,
            'bck_scheduled_email_report_only_failures' => (int) self::$onlyFailures,
            default => null,
        };
    }

    /** Execute the actual SELECT against the in-memory users table. */
    public static function query(string $sql, mixed ...$params): array
    {
        return self::$connection->query(\DB::parse($sql, ...$params))->fetchAll(\PDO::FETCH_ASSOC);
    }
}

/** Exercise a non-default installation prefix. */
function prefixTable(string $table): string
{
    return 'report_' . $table;
}

/** Use synthetic IDs so the worker must consult the shared list of internal accounts. */
function teampassGetSystemAccountIds(): array
{
    return [90, 91];
}

/** Capture one entry per queued message so duplicate sends remain visible. */
function prepareSendingEmail(string $subject, string $body, string $email, string $login): bool
{
    ScheduledBackupReportRecipientsTest::$queued[] = [$login, $email];
    ScheduledBackupReportRecipientsTest::$messages[$login] = [$subject, $body];
    return true;
}

#[RequiresPhpExtension('pdo_sqlite')]
final class ScheduledBackupReportRecipientsTest extends TestCase
{
    public static array $queued = [];
    public static array $messages = [];

    protected function setUp(): void
    {
        self::$queued = [];
        self::$messages = [];
        DB::$onlyFailures = false;
        DB::$connection = new \PDO('sqlite::memory:');
        DB::$connection->exec(<<<'SQL'
            CREATE TABLE report_users (id INTEGER PRIMARY KEY, login TEXT, email TEXT,
                admin INTEGER, disabled INTEGER, deleted_at TEXT, user_language TEXT DEFAULT 'english');
            INSERT INTO report_users (id, login, email, admin, disabled, deleted_at) VALUES
                (1, 'alice', 'alice@example.test', 1, 0, NULL),
                (2, 'bob', 'bob@example.test', 1, 0, '0'),
                (3, 'member', 'member@example.test', 0, 0, NULL),
                (4, 'disabled', 'disabled@example.test', 1, 1, NULL),
                (5, 'deleted', 'deleted@example.test', 1, 0, '1700000000'),
                (6, 'blank', '', 1, 0, NULL),
                (7, 'carol', 'carol@example.test', 1, 0, ''),
                (90, 'TP', 'none', 1, 0, NULL),
                (91, 'service', 'service@example.test', 1, 0, NULL);
            SQL);
    }

    /** Exercise the report method without starting the worker's CLI entry point. */
    private function worker(): object
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/scripts/background_tasks___worker.php');
        $methods = [
            'queueScheduledBackupReportEmail', 'getMiscSetting', 'buildExternalizedReportEmailBlock',
            'backupReportStatusLabel', 'escapeEmailValue', 'formatBytes',
        ];
        return eval('namespace ' . __NAMESPACE__ . '; use TeampassClasses\Language\Language; return new class {'
            . implode("\n", array_map(static fn (string $name): string => functionSource($source, $name), $methods)) . '};');
    }

    /** The delivery policy uses the original status code regardless of the recipient language. */
    public function testOnlyActiveHumanAdministratorsReceiveScheduledReports(): void
    {
        $worker = $this->worker();
        $expected = [['alice', 'alice@example.test'], ['bob', 'bob@example.test'], ['carol', 'carol@example.test']];
        $worker->queueScheduledBackupReportEmail('completed', 'Created', [], ['file' => 'example.sql']);
        sort(self::$queued);
        self::assertSame($expected, self::$queued);

        // Older installations left TP's email empty. A combined failure report has the same recipients.
        DB::$connection->exec("UPDATE report_users SET email = '' WHERE login = 'TP'");
        self::$queued = [];
        DB::$onlyFailures = true;
        $worker->queueScheduledBackupReportEmail('completed', 'Created', [], ['file' => 'example.sql']);
        self::assertSame([], self::$queued);
        $worker->queueScheduledBackupReportEmail('failed', 'Transfer failed', ['status' => 'failed'], ['file' => 'example.sql']);
        sort(self::$queued);
        self::assertSame($expected, self::$queued);
    }

    /** One queued report per administrator, including the optional external copy in the same language. */
    public function testReportStatusesAreTranslatedPerRecipient(): void
    {
        DB::$connection->exec("UPDATE report_users SET user_language = 'french' WHERE login = 'alice'");
        DB::$connection->exec("UPDATE report_users SET user_language = 'missing' WHERE login = 'carol'");
        $worker = $this->worker();
        foreach (['completed', 'failed'] as $status) {
            foreach ([[], ['status' => $status]] as $copy) {
                self::$messages = [];
                $worker->queueScheduledBackupReportEmail($status, 'R&D <test>', $copy, ['file' => 'example.sql']);
                foreach (['alice' => 'french', 'bob' => 'english', 'carol' => 'english'] as $login => $language) {
                    $texts = require __DIR__ . '/../../app/includes/language/' . $language . '.php';
                    $label = $texts[$status];
                    [$subject, $body] = self::$messages[$login];
                    self::assertSame(str_replace('#tp_status#', $label, $texts['email_subject_scheduled_backup_report']), $subject);
                    self::assertSame($copy === [] ? 1 : 2, substr_count($body, $label));
                    self::assertStringContainsString('R&amp;D &lt;test&gt;', $body);
                    self::assertStringNotContainsString('#tp_', $body);
                }
            }
        }
    }
}
