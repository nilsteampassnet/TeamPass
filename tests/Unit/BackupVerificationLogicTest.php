<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/backup_verification_logic.php';

/**
 * Restore verification of a scheduled backup: the record, what the list reads in it,
 * the backup the retention keeps and the notice of the dashboard.
 */
class BackupVerificationLogicTest extends TestCase
{
    private const NOW = 1800000000;
    private const DAY = 86400;
    private const FILE = ['size_bytes' => 5000, 'file_mtime' => 1799990000, 'sha256' => 'ab'];

    public function testASuccessHoldsWhatWasReadAndNoReason(): void
    {
        $record = tpBackupVerificationRecord(
            true,
            'IGNORED',
            ['size_bytes' => 5000, 'file_mtime' => 1799990000, 'sha256' => str_repeat('a', 64)],
            ['tables' => 101, 'rows' => 236289, 'documents' => 3],
            self::NOW
        );

        self::assertSame('ok', $record['status']);
        self::assertSame('', $record['reason']);
        self::assertSame(self::NOW, $record['at']);
        self::assertSame([101, 236289, 3], [$record['tables'], $record['rows'], $record['documents']]);
        self::assertSame(str_repeat('a', 64), $record['sha256']);
    }

    public function testAFailureKeepsACodeAndNeverAFreeText(): void
    {
        $record = tpBackupVerificationRecord(false, "sql error near 'secret value'", self::FILE, [], self::NOW);

        self::assertSame('failed', $record['status']);
        self::assertSame('SQLERRORNEARSECRETVALUE', $record['reason']);
        // Not a SHA-256: nothing is stored rather than a value nobody can compare
        self::assertSame('', $record['sha256']);
        self::assertSame('VERIFICATION_FAILED', tpBackupVerificationRecord(false, '', self::FILE, [], self::NOW)['reason']);
        self::assertSame(64, strlen(tpBackupVerificationRecord(false, str_repeat('A', 200), self::FILE, [], self::NOW)['reason']));
    }

    public function testAVerdictOnlyStandsForTheFileItWasGivenFor(): void
    {
        $meta = ['schema_level' => '42', 'verification' => tpBackupVerificationRecord(true, '', self::FILE, ['tables' => 9], self::NOW)];

        self::assertSame('ok', tpBackupVerificationState($meta, 5000, 1799990000, '42')['state']);
        self::assertSame(9, tpBackupVerificationState($meta, 5000, 1799990000, '42')['tables']);
        // Replaced since: another size, or another date
        self::assertSame('none', tpBackupVerificationState($meta, 5001, 1799990000, '42')['state']);
        self::assertSame('none', tpBackupVerificationState($meta, 5000, 1799990001, '42')['state']);
    }

    public function testASuccessDoesNotOutliveASchemaUpgrade(): void
    {
        $meta = ['schema_level' => '42', 'verification' => tpBackupVerificationRecord(true, '', self::FILE, [], self::NOW)];

        self::assertSame('none', tpBackupVerificationState($meta, 5000, 1799990000, '43')['state']);
        self::assertSame('ok', tpBackupVerificationState($meta, 5000, 1799990000)['state']);
        // A failure stays a failure whatever the schema
        $failed = ['schema_level' => '42', 'verification' => tpBackupVerificationRecord(false, 'SQL_TRUNCATED', self::FILE, [], self::NOW)];
        self::assertSame('failed', tpBackupVerificationState($failed, 5000, 1799990000, '43')['state']);
        self::assertSame('SQL_TRUNCATED', tpBackupVerificationState($failed, 5000, 1799990000, '43')['reason']);
    }

    public function testMetadataWithoutAVerdictSaysNothing(): void
    {
        self::assertSame('none', tpBackupVerificationState([], 1, 1)['state']);
        self::assertSame('none', tpBackupVerificationState(['verification' => 'ok'], 1, 1)['state']);
        self::assertSame('none', tpBackupVerificationState(['verification' => ['status' => 'fine']], 1, 1)['state']);
    }

    public function testEachReasonHasASentenceAndUnknownOnesSayDamaged(): void
    {
        self::assertSame('bck_verify_reason_key', tpBackupVerificationReasonKey('DECRYPT_FAILED'));
        self::assertSame('bck_verify_reason_instance', tpBackupVerificationReasonKey('MASTER_KEY_DATABASE_MISMATCH'));
        self::assertSame('bck_verify_reason_schema', tpBackupVerificationReasonKey('SCHEMA_MISMATCH'));
        self::assertSame('bck_verify_reason_tables', tpBackupVerificationReasonKey('SQL_REQUIRED_TABLE_MISSING'));
        self::assertSame('bck_verify_reason_documents', tpBackupVerificationReasonKey('DOCUMENT_CHECKSUM_INVALID'));
        self::assertSame('bck_verify_reason_damaged', tpBackupVerificationReasonKey('SQL_TRUNCATED'));
        self::assertSame('bck_verify_reason_damaged', tpBackupVerificationReasonKey('SOMETHING_NEW'));
    }

    public function testEverySentenceIsShippedInEnglishAndFrench(): void
    {
        foreach (['english', 'french'] as $language) {
            $texts = require __DIR__ . '/../../app/includes/language/' . $language . '.php';
            foreach (['key', 'instance', 'schema', 'tables', 'documents', 'missing', 'server', 'damaged'] as $reason) {
                self::assertArrayHasKey('bck_verify_reason_' . $reason, $texts, $language);
            }
            self::assertStringContainsString('%d', $texts['admin_notice_backup_unverified_desc']);
        }
    }

    public function testAServerShortOfSpaceDoesNotCondemnTheBackup(): void
    {
        self::assertTrue(tpBackupVerificationReasonIsAboutServer('RECOVERY_SPACE_INSUFFICIENT'));
        self::assertTrue(tpBackupVerificationReasonIsAboutServer('TEMP_FILE_FAILED'));
        self::assertTrue(tpBackupVerificationReasonIsAboutServer('FILE_UNREADABLE'));
        self::assertFalse(tpBackupVerificationReasonIsAboutServer('FILE_NOT_FOUND'));
        self::assertTrue(tpBackupVerificationReasonIsAboutServer('ZIP_EXTENSION_MISSING'));
        self::assertFalse(tpBackupVerificationReasonIsAboutServer('DECRYPT_FAILED'));
        self::assertFalse(tpBackupVerificationReasonIsAboutServer('SQL_TRUNCATED'));
    }

    public function testTheRetentionKeepsTheMostRecentVerifiedBackup(): void
    {
        self::assertSame('/b/two', tpBackupVerificationKeptFile([
            '/b/one' => ['mtime' => 100, 'verified' => true],
            '/b/two' => ['mtime' => 200, 'verified' => true],
            '/b/three' => ['mtime' => 300, 'verified' => false],
        ]));
        self::assertSame('', tpBackupVerificationKeptFile(['/b/one' => ['mtime' => 100, 'verified' => false]]));
        self::assertSame('', tpBackupVerificationKeptFile([]));
    }

    public function testNothingIsReportedWhileTheLastBackupIsTheProvenOne(): void
    {
        $proven = self::NOW - 25 * self::DAY;

        // A monthly backup, verified minutes after it was written: nothing newer exists
        self::assertFalse(tpBackupVerificationIsStale(true, $proven + 600, $proven, $proven, self::NOW));
    }

    public function testSevenDaysOfUnprovenBackupsAreReported(): void
    {
        $proven = self::NOW - 8 * self::DAY;
        $since = self::NOW - 40 * self::DAY;

        self::assertTrue(tpBackupVerificationIsStale(true, self::NOW - 3600, $proven, $since, self::NOW));
        self::assertFalse(tpBackupVerificationIsStale(true, self::NOW - 3600, self::NOW - 6 * self::DAY, $since, self::NOW));
        // Turned off, or no backup at all: other notices speak
        self::assertFalse(tpBackupVerificationIsStale(false, self::NOW - 3600, $proven, $since, self::NOW));
        self::assertFalse(tpBackupVerificationIsStale(true, 0, $proven, $since, self::NOW));
    }

    public function testAnInstanceThatNeverVerifiedIsNotReproachedAtOnce(): void
    {
        // The feature has just arrived: no verification ever ran
        self::assertFalse(tpBackupVerificationIsStale(true, self::NOW - 3600, 0, 0, self::NOW));
        // It runs since yesterday and only failed: seven days are left before the notice
        self::assertFalse(tpBackupVerificationIsStale(true, self::NOW - 3600, 0, self::NOW - self::DAY, self::NOW));
        self::assertTrue(tpBackupVerificationIsStale(true, self::NOW - 3600, 0, self::NOW - 8 * self::DAY, self::NOW));
    }
}
