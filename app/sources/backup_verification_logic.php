<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * This file is part of TeamPass, licensed under the GNU GPL version 3 or later.
 *
 * Restore verification of a scheduled backup: the decisions, without any database
 * or filesystem access. The verification itself replays the controls of a restore
 * (tpBackupVerifyRestorable() in backup.functions.php) and imports nothing.
 *
 * @copyright 2009-2027 Teampass.net
 * @license GPL-3.0
 */

/** Days without a proven backup before the administrators are told. */
const TP_BACKUP_VERIFICATION_STALE_DAYS = 7;

/** A backup written this long after the proven one is a later backup, not the same run. */
const TP_BACKUP_VERIFICATION_SAME_RUN_SECONDS = 3600;

/**
 * Build the record written in the backup metadata under the "verification" key.
 *
 * The size and the modification time bind the verdict to the file it was given for:
 * a file replaced afterwards is no longer "verified".
 *
 * @param bool                                                    $success Verdict.
 * @param string                                                  $reason  Stable diagnostic code, '' on success.
 * @param array{size_bytes?: int, file_mtime?: int, sha256?: string} $file  The file that was read.
 * @param array{tables?: int, rows?: int, documents?: int}        $counts  What was read in it.
 * @param int                                                     $at      When.
 *
 * @return array{status: string, reason: string, at: int, size_bytes: int, file_mtime: int, sha256: string, tables: int, rows: int, documents: int}
 */
function tpBackupVerificationRecord(bool $success, string $reason, array $file, array $counts, int $at): array
{
    $reason = $success === true ? '' : strtoupper((string) preg_replace('/[^A-Za-z0-9_]/', '', $reason));
    $sha256 = (string) ($file['sha256'] ?? '');

    return [
        'status' => $success === true ? 'ok' : 'failed',
        'reason' => $success === true ? '' : ($reason !== '' ? substr($reason, 0, 64) : 'VERIFICATION_FAILED'),
        'at' => $at,
        'size_bytes' => max(0, (int) ($file['size_bytes'] ?? 0)),
        'file_mtime' => max(0, (int) ($file['file_mtime'] ?? 0)),
        'sha256' => preg_match('/^[a-f0-9]{64}$/D', $sha256) === 1 ? $sha256 : '',
        'tables' => max(0, (int) ($counts['tables'] ?? 0)),
        'rows' => max(0, (int) ($counts['rows'] ?? 0)),
        'documents' => max(0, (int) ($counts['documents'] ?? 0)),
    ];
}

/**
 * Read the verification of a backup from its metadata, for the file as it is now.
 *
 * A success only stands for the schema it was given on: after an upgrade that changes
 * the schema, an older backup no longer restores on this instance.
 *
 * @param array<string, mixed> $meta        Content of <backup>.meta.json.
 * @param int                  $sizeBytes   Current size of the backup.
 * @param int                  $mtime       Current modification time of the backup.
 * @param string               $schemaLevel Current schema level, '' to skip that control.
 *
 * @return array{state: string, at: int, reason: string, tables: int, rows: int, documents: int}
 *         state: 'ok', 'failed' or 'none' (never verified, or verified before the file changed).
 */
function tpBackupVerificationState(array $meta, int $sizeBytes, int $mtime, string $schemaLevel = ''): array
{
    $none = ['state' => 'none', 'at' => 0, 'reason' => '', 'tables' => 0, 'rows' => 0, 'documents' => 0];
    $record = $meta['verification'] ?? null;
    if (is_array($record) === false || in_array($record['status'] ?? '', ['ok', 'failed'], true) === false) {
        return $none;
    }
    if ((int) ($record['size_bytes'] ?? -1) !== $sizeBytes || (int) ($record['file_mtime'] ?? -1) !== $mtime) {
        return $none;
    }
    if ($record['status'] === 'ok' && $schemaLevel !== ''
        && (is_scalar($meta['schema_level'] ?? null) ? (string) $meta['schema_level'] : '') !== $schemaLevel) {
        return $none;
    }

    return [
        'state' => (string) $record['status'],
        'at' => max(0, (int) ($record['at'] ?? 0)),
        'reason' => $record['status'] === 'failed' && is_scalar($record['reason'] ?? null) ? (string) $record['reason'] : '',
        'tables' => max(0, (int) ($record['tables'] ?? 0)),
        'rows' => max(0, (int) ($record['rows'] ?? 0)),
        'documents' => max(0, (int) ($record['documents'] ?? 0)),
    ];
}

/**
 * Language key of the sentence that tells an administrator why a verification failed.
 *
 * @param string $reason Diagnostic code of the record.
 *
 * @return string
 */
function tpBackupVerificationReasonKey(string $reason): string
{
    return match ($reason) {
        'DECRYPT_FAILED' => 'bck_verify_reason_key',
        'MASTER_KEY_DATABASE_MISMATCH' => 'bck_verify_reason_instance',
        'SCHEMA_MISMATCH', 'DATABASE_VERSION_METADATA_MISMATCH', 'MISSING_SCHEMA' => 'bck_verify_reason_schema',
        'SQL_REQUIRED_TABLE_MISSING' => 'bck_verify_reason_tables',
        'DOCUMENT_ENTRY_INVALID', 'DOCUMENT_ENTRY_MISSING', 'DOCUMENT_CHECKSUM_INVALID',
        'DOCUMENT_MANIFEST_CHECKSUM_INVALID' => 'bck_verify_reason_documents',
        'FILE_NOT_FOUND', 'PACKAGE_FILE_NOT_FOUND' => 'bck_verify_reason_missing',
        'FILE_UNREADABLE', 'TEMP_FILE_FAILED', 'RECOVERY_SPACE_INSUFFICIENT', 'ZIP_EXTENSION_MISSING' => 'bck_verify_reason_server',
        default => 'bck_verify_reason_damaged',
    };
}

/**
 * Whether a failure says something about the backup, or only about the server at that time.
 *
 * A full temporary disk or a file the tasks cannot read must not mark a sound backup as unrestorable.
 *
 * @param string $reason Diagnostic code.
 *
 * @return bool
 */
function tpBackupVerificationReasonIsAboutServer(string $reason): bool
{
    return tpBackupVerificationReasonKey($reason) === 'bck_verify_reason_server';
}

/**
 * The backup the retention purge must keep whatever its age: the most recent one
 * that was verified successfully.
 *
 * @param array<string, array{mtime: int, verified: bool}> $files Backups by path.
 *
 * @return string Path of the backup to keep, '' when none was verified.
 */
function tpBackupVerificationKeptFile(array $files): string
{
    $kept = '';
    $newest = -1;
    foreach ($files as $path => $file) {
        if ($file['verified'] === true && $file['mtime'] > $newest) {
            $newest = $file['mtime'];
            $kept = (string) $path;
        }
    }

    return $kept;
}

/**
 * Whether the administrators must be told that no recent backup is proven restorable.
 *
 * True when a backup was made after the last proven one and nothing has been proven
 * for TP_BACKUP_VERIFICATION_STALE_DAYS days. A weekly or monthly schedule whose last
 * backup is verified is therefore never reported: nothing newer exists to verify.
 *
 * @param bool $enabled      Scheduled backups and their verification are both on.
 * @param int  $lastBackupAt When the last scheduled backup ended, 0 when none.
 * @param int  $provenAt     When the most recent verified backup was written, 0 when none.
 * @param int  $since        When the verification first ran on this instance, 0 when never.
 * @param int  $now          Now.
 *
 * @return bool
 */
function tpBackupVerificationIsStale(bool $enabled, int $lastBackupAt, int $provenAt, int $since, int $now): bool
{
    // Never run: the feature has just arrived, there is nothing to reproach yet.
    if ($enabled === false || $lastBackupAt <= 0 || $since <= 0) {
        return false;
    }
    if ($lastBackupAt <= $provenAt + TP_BACKUP_VERIFICATION_SAME_RUN_SECONDS) {
        return false;
    }

    return $now - max($provenAt, $since) > TP_BACKUP_VERIFICATION_STALE_DAYS * 86400;
}
