<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 * 
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 * 
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * 
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      restore.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\ConfigManager\ConfigManager;

// A retry must load its private journal before touching a partially imported misc table.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!defined('TEAMPASS_FUNCTIONS_ONLY')) {
    define('TEAMPASS_FUNCTIONS_ONLY', true);
}
require_once __DIR__ . '/../sources/main.functions.php';
require_once __DIR__ . '/../sources/backup.functions.php';

loadClasses('DB');

function tpCliOut(string $msg): void
{
    fwrite(STDOUT, $msg . PHP_EOL);
}

function tpCliErr(string $msg): void
{
    fwrite(STDERR, $msg . PHP_EOL);
}

function tpCliHelp(): void
{
    tpCliOut('Usage: php app/scripts/restore.php --file "/path/to/backup.sql|backup.tpbackup" --auth-token "TOKEN" [--force-disconnect] [--resume]');
}

function tpCliIsInteractive(): bool
{
    try {
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDERR);
        }
        if (function_exists('posix_isatty')) {
            return @posix_isatty(STDERR);
        }
    } catch (Throwable $e) {
        // ignore
    }
    return false;
}

/**
 * Render a single-line progress bar on STDERR.
 * - Interactive terminals: updates in place (\r)
 * - Non-interactive: prints a line every 5% (and at 100%)
 */
function tpCliProgressBar(int $pct, int $totalExecuted, bool $interactive): void
{
    static $lastPct = -1;
    static $lastLen = 0;
    static $lastTs = 0.0;

    $pct = max(0, min(100, $pct));

    if (!$interactive) {
        if ($pct !== $lastPct && ($pct % 5 === 0 || $pct === 100)) {
            fwrite(STDERR, 'Progress: ' . $pct . '% (statements executed: ' . $totalExecuted . ')' . PHP_EOL);
            $lastPct = $pct;
        }
        return;
    }

    $now = microtime(true);
    if ($pct === $lastPct && ($now - $lastTs) < 0.20) {
        return;
    }

    $lastTs = $now;
    $lastPct = $pct;

    $width = 30;
    $filled = (int) round(($pct / 100) * $width);
    $bar = str_repeat('#', $filled) . str_repeat('-', $width - $filled);
    $msg = sprintf("\r[%s] %3d%% | statements: %d", $bar, $pct, $totalExecuted);

    $pad = max(0, $lastLen - strlen($msg));
    fwrite(STDERR, $msg . str_repeat(' ', $pad));
    $lastLen = strlen($msg);

    if ($pct === 100) {
        fwrite(STDERR, PHP_EOL);
    }
}

// Parse CLI options
$options = getopt('', ['file:', 'auth-token:', 'force-disconnect', 'resume', 'help']);
if (isset($options['help']) || empty($options['file']) || empty($options['auth-token'])) {
    tpCliHelp();
    exit(isset($options['help']) ? 0 : 2);
}

$file = (string) $options['file'];
$authToken = (string) $options['auth-token'];
$forceDisconnect = array_key_exists('force-disconnect', $options);
$resume = array_key_exists('resume', $options);
$tokenHash = hash('sha256', $authToken);
$journal = [];
if ($resume) {
    try {
        $journal = tpBackupReadRestoreJournal($tokenHash);
    } catch (Throwable $exception) {
        tpCliErr('RESTORE_RESUME_UNAVAILABLE: use the original token and the operating-system account that started the import.');
        exit(36);
    }
} elseif (tpBackupRestoreIsInProgress()) {
    tpCliErr('A restore hold already exists. Retry the original archive and token with --resume.');
    exit(36);
}

$interactive = tpCliIsInteractive();

// Load settings
if ($resume) {
    $SETTINGS = $journal['settings'];
} else {
    $configManager = new ConfigManager();
    $SETTINGS = $configManager->getAllSettings();
}

// Logging
$filesDir = rtrim((string) ($SETTINGS['path_to_files_folder'] ?? sys_get_temp_dir()), '/');
$logDir = $filesDir . '/restore_cli_logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0700, true);
}
$logFile = $logDir . '/restore_' . date('Ymd_His') . '.log';

$log = function (string $level, string $message) use ($logFile): void {
    $line = '[' . date('c') . '][' . $level . '] ' . $message . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND);
    if ($level === 'ERROR') {
        tpCliErr($message);
    } else {
        tpCliOut($message);
    }
};

// Lock (prevent concurrent restores)
// Prefer the TeamPass files folder, but fallback to system temp if not writable for the current user.
$lockFile = '';
$lockHandle = false;
$lockCandidates = [
    $filesDir . '/restore_cli.lock',
    rtrim((string) sys_get_temp_dir(), '/\\') . '/teampass_restore_cli_' . substr(md5($filesDir), 0, 12) . '.lock',
];

foreach ($lockCandidates as $candidate) {
    $h = @fopen($candidate, 'c');
    if ($h !== false) {
        $lockFile = $candidate;
        $lockHandle = $h;
        break;
    }
}

if ($lockHandle === false) {
    $log('ERROR', 'Unable to open any lock file. Tried: ' . implode(', ', $lockCandidates));
    exit(20);
}

if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    $log('ERROR', 'Another restore seems to be in progress (lock: ' . $lockFile . ').');
    exit(20);
}

@ftruncate($lockHandle, 0);
@fwrite($lockHandle, (string) getmypid() . ' ' . date('c') . PHP_EOL);

// Normalize file path
$realFile = realpath($file);
if ($realFile !== false) {
    $file = $realFile;
}

if (!is_file($file)) {
    $log('ERROR', 'Backup file not found: ' . $file);
    exit(3);
}

// Token verification (DB)
$fetch = $resume ? ['success' => true, 'id' => 0, 'payload' => $journal['payload']]
    : tpRestoreAuthorizationFetchByHash($tokenHash);
if (empty($fetch['success'])) {
    $log('ERROR', 'Authorization token not found or invalid.');
    exit(30);
}

$authId = (int) ($fetch['id'] ?? 0);
$payload = $fetch['payload'] ?? [];
if (!is_array($payload)) {
    $log('ERROR', 'Authorization payload is invalid.');
    exit(30);
}

$now = time();
$status = strval($payload['status'] ?? '');
$expiresAt = intval($payload['expires_at'] ?? 0);
$payloadFilePath = strval($payload['file']['path'] ?? '');
$restoreStage = is_array($payload['restore_stage'] ?? null) ? (array) $payload['restore_stage'] : [];

if (!$resume && $status !== 'pending') {
    tpBackupCleanupExternalizedRestoreStage($restoreStage);
    $log('ERROR', 'Authorization token is not pending (status=' . $status . ').');
    exit(31);
}

if (!$resume && $expiresAt > 0 && $expiresAt < $now) {
    tpBackupCleanupExternalizedRestoreStage($restoreStage);
    $log('ERROR', 'Authorization token is expired.');
    exit(32);
}

// Ensure the token matches the file we are about to restore
$cmp1 = $payloadFilePath;
$cmp2 = $file;
$cmp1Real = ($cmp1 !== '') ? realpath($cmp1) : false;
if ($cmp1Real !== false) {
    $cmp1 = $cmp1Real;
}
$cmp2Real = realpath($cmp2);
if ($cmp2Real !== false) {
    $cmp2 = $cmp2Real;
}

if ($cmp1 === '' || $cmp1 !== $cmp2) {
    $log('ERROR', 'Authorization token does not match the provided --file path.');
    $log('ERROR', 'Expected: ' . $payloadFilePath);
    $log('ERROR', 'Provided: ' . $file);
    exit(33);
}

// Bind authorization to bytes, not only a pathname that can be replaced after preparation.
$expectedHash = (string) ($payload['file']['sha256'] ?? '');
try {
    tpBackupAssertRestoreFileUnchanged($file, $expectedHash);
} catch (TeamPassRecoveryException $exception) {
    $log('ERROR', 'RESTORE_INPUT_CHANGED: prepare a new restore authorization.');
    exit(34);
}
$databaseLock = tpBackupDatabaseLockName();
if ((string) DB::queryFirstField('SELECT GET_LOCK(%s, 0)', $databaseLock) !== '1') {
    $log('ERROR', 'Another backup or database restore is running.');
    exit(20);
}
register_shutdown_function(static function () use ($databaseLock): void {
    try {
        DB::queryFirstField('SELECT RELEASE_LOCK(%s)', $databaseLock);
    } catch (Throwable $exception) {
        // The connection also releases its advisory lock when the process exits.
    }
});
// A resume is authorized by the private journal and original token, not the partial database.
$initiatorId = (int) ($payload['initiator']['id'] ?? 0);
if (!$resume) {
    // The command-line upgrade revert has no TeamPass account to check (initiator id 0).
    $authorizer = tpBackupIsUpgradeCliRestoreAuthorization($payload)
        ? ['admin' => 1, 'disabled' => 0, 'deleted_at' => null]
        : DB::queryFirstRow('SELECT admin, disabled, deleted_at FROM %b WHERE id=%i',
            prefixTable('users'), (int) ($payload['initiator']['id'] ?? 0));
    if (!is_array($authorizer) || (int) ($authorizer['admin'] ?? 0) !== 1
        || (int) ($authorizer['disabled'] ?? 0) !== 0 || ($authorizer['deleted_at'] ?? null) !== null) {
        $log('ERROR', 'The authorizing administrator is no longer eligible.');
        exit(35);
    }
    // Always disconnect the restore initiator right away (so the admin can safely run the CLI).
    if ($initiatorId > 0) {
        try {
            DB::update(
                prefixTable('users'),
                [
                    'timestamp' => '',
                    'key_tempo' => '',
                    'session_end' => '',
                ],
                'id = %i',
                $initiatorId
            );
            // Invalidate the initiator's API sessions as well (web + API)
            tpInvalidateUserApiSession($initiatorId);
            $log('INFO', 'Disconnected restore initiator (user id=' . $initiatorId . ').');
        } catch (Throwable $e) {
            $log('WARN', 'Unable to disconnect restore initiator: ' . $e->getMessage());
        }
    }

    // Connected users detection (web + API if possible)
    $webUsers = [];
    $apiUsers = [];
    try {
        if ($initiatorId > 0) {
            $webUsers = DB::query(
                'SELECT id, login, name, lastname, session_end
                 FROM ' . prefixTable('users') . '
                 WHERE session_end >= %i AND id != %i',
                $now,
                $initiatorId
            );
        } else {
            $webUsers = DB::query(
                'SELECT id, login, name, lastname, session_end
                 FROM ' . prefixTable('users') . '
                 WHERE session_end >= %i',
                $now
            );
        }
    } catch (Throwable $e) {
        // Ensure any in-place progress bar line is terminated before printing errors
        if ($interactive) {
            @fwrite(STDERR, PHP_EOL);
        }
        $log('WARN', 'Unable to check web sessions: ' . $e->getMessage());
    }

    try {
        // API presence comes from teampass_api_sessions (one row per issued JWT):
        // a session that is neither revoked nor expired means an active API client.
        $apiUsers = DB::query(
            'SELECT u.id, u.login, u.name, u.lastname, api_conn.last_api_date AS last_api
             FROM ' . prefixTable('users') . ' u
             INNER JOIN (
                SELECT user_id, MAX(created_at) AS last_api_date
                FROM ' . prefixTable('api_sessions') . '
                WHERE revoked_at IS NULL
                    AND expires_at >= %i
                GROUP BY user_id
             ) api_conn ON api_conn.user_id = u.id
             WHERE (%i = 0 OR u.id != %i)',
            $now,
            $initiatorId,
            $initiatorId
        );
    } catch (Throwable $e) {
        // Optional: ignore API checks if unavailable
        $log('WARN', 'Unable to check API activity: ' . $e->getMessage());
    }

    // Enforce disconnect policy for web and API sessions
    if ((!empty($webUsers) || !empty($apiUsers)) && $forceDisconnect === false) {
        $log('ERROR', 'Active sessions detected. Re-run with --force-disconnect or disconnect users first.');
        foreach ($webUsers as $u) {
            $log('ERROR', 'WEB user connected: ' . strval($u['login'] ?? '') . ' (' . strval($u['name'] ?? '') . ' ' . strval($u['lastname'] ?? '') . ')');
        }
        foreach ($apiUsers as $u) {
            $log('ERROR', 'API user connected: ' . strval($u['login'] ?? '') . ' (' . strval($u['name'] ?? '') . ' ' . strval($u['lastname'] ?? '') . ')');
        }
        // IMPORTANT: keep token pending so the operator can retry after disconnecting users.
        $payload['last_error'] = 'active_sessions';
        $payload['last_error_at'] = time();
        tpRestoreAuthorizationUpdatePayload($authId, $payload);

        exit(10);
    }

    if (!empty($webUsers) && $forceDisconnect === true) {
        $log('INFO', 'Active web sessions detected: forcing disconnection.');
        try {
            DB::update(
                prefixTable('users'),
                [
                    'timestamp' => '',
                    'key_tempo' => '',
                    'session_end' => '',
                ],
                // By id: session_end is a varchar often holding '', which a numeric comparison
                // rejects in an UPDATE under strict SQL mode, leaving every user connected.
                'id IN %li',
                array_map(static fn (array $user): int => (int) $user['id'], $webUsers)
            );
        } catch (Throwable $e) {
            $log('WARN', 'Failed to force-disconnect web users: ' . $e->getMessage());
        }
    }

    if (!empty($apiUsers) && $forceDisconnect === true) {
        $log('INFO', 'Active API sessions detected: forcing disconnection.');
        foreach ($apiUsers as $u) {
            $apiUserId = (int) ($u['id'] ?? 0);
            if ($apiUserId > 0) {
                try {
                    tpInvalidateUserApiSession($apiUserId);
                } catch (Throwable $e) {
                    $log('WARN', 'Failed to force-disconnect API user ' . $apiUserId . ': ' . $e->getMessage());
                }
            }
        }
    }

}

$log('INFO', 'Starting restore from: ' . $file);
$log('INFO', 'Log file: ' . $logFile);

// Build decryption keys to try
$keysToTry = [];

// Secrets from payload (encrypted in DB)
try {
    $secrets = $payload['secrets'] ?? [];
    if (is_array($secrets)) {
        if (!empty($secrets['encryptionKey'])) {
            $tmp = cryption(strval($secrets['encryptionKey']), '', 'decrypt', $SETTINGS);
            $k = isset($tmp['string']) ? (string) $tmp['string'] : '';
            if ($k !== '') {
                $keysToTry[] = $k;
            }
        }
        if (!empty($secrets['overrideKey'])) {
            $tmp = cryption(strval($secrets['overrideKey']), '', 'decrypt', $SETTINGS);
            $k = isset($tmp['string']) ? (string) $tmp['string'] : '';
            if ($k !== '') {
                $keysToTry[] = $k;
            }
        }
    }
} catch (Throwable $e) {
    $log('WARN', 'Unable to decrypt stored secrets: ' . $e->getMessage());
}

// Instance key candidates (scheduled backups + archived legacy values)
try {
    if ($resume) {
        foreach ($journal['key_candidates'] as $encryptedKey) {
            $decryptedKey = cryption((string) $encryptedKey, '', 'decrypt', $SETTINGS);
            if (isset($decryptedKey['string']) && $decryptedKey['string'] !== '') {
                $keysToTry[] = (string) $decryptedKey['string'];
            }
        }
    } else {
        $keysToTry = array_merge($keysToTry, tpGetBackupScriptPasskeyCandidates($SETTINGS, false));
    }
} catch (Throwable $e) {
    $log('WARN', 'Unable to load instance backup key candidates: ' . $e->getMessage());
}

$keysToTry = array_values(array_unique(array_merge(...array_map('tpBackupManualKeyCandidates', $keysToTry))));

// Decrypt backup file to temp SQL
// IMPORTANT: do NOT use tempnam() here. It creates the file and can break Defuse file decrypt.
$tmpRand = '';
try {
    $tmpRand = bin2hex(random_bytes(4));
} catch (Throwable $ignored) {
    $tmpRand = uniqid('', true);
}

$tmpSql = function_exists('tpBackupRestoreTempPath')
    ? tpBackupRestoreTempPath('sql')
    : (rtrim((string) sys_get_temp_dir(), '/\\') . '/defuse_temp_restore_' . getmypid() . '_' . time() . '_' . $tmpRand . '.sql');
$tmpPackageZip = '';
$packageManifest = [];
if ($tmpSql === '') {
    $log('ERROR', 'Unable to create temporary SQL path.');
    $payload['status'] = 'failed';
    $payload['finished_at'] = time();
    $payload['error'] = 'temp_file_failed';
    if (!$resume) {
        tpRestoreAuthorizationUpdatePayload($authId, $payload);
    }
    if (!$resume) {
        tpBackupCleanupExternalizedRestoreStage($restoreStage);
    }
    exit(40);
}

if (tpBackupIsPackageFilename($file) === true) {
    $packageRestore = tpBackupPreparePackageSqlForRestore($file, $tmpSql, $keysToTry, $SETTINGS, true, true);
    if (empty($packageRestore['success'])) {
        tpBackupCleanupRestoreFile($tmpSql);
        $errorCode = (string) ($packageRestore['error_code'] ?? 'package_invalid');
        $log('ERROR', 'Package restore preparation failed: ' . $errorCode . ' - ' . (string) ($packageRestore['message'] ?? ''));
        $payload['status'] = 'failed';
        $payload['finished_at'] = time();
        $payload['error'] = $errorCode;
        if (!$resume) {
            tpRestoreAuthorizationUpdatePayload($authId, $payload);
        }
        if (!$resume) {
            tpBackupCleanupExternalizedRestoreStage($restoreStage);
        }
        exit($errorCode === 'DECRYPT_FAILED' ? 41 : 43);
    }

    $tmpPackageZip = (string) ($packageRestore['decrypted_package_path'] ?? '');
    $packageManifest = is_array($packageRestore['manifest'] ?? null) ? $packageRestore['manifest'] : [];
    $log('INFO', 'Package decrypt and validation OK. Importing SQL payload...');
} else {
    $dec = tpDefuseDecryptWithCandidates($file, $tmpSql, $keysToTry, $SETTINGS);
    if (empty($dec['success'])) {
        tpBackupCleanupRestoreFile($tmpSql);
        $log('ERROR', 'Decrypt failed: ' . (string) $dec['message']);
        $payload['status'] = 'failed';
        $payload['finished_at'] = time();
        $payload['error'] = 'decrypt_failed';
        if (!$resume) {
            tpRestoreAuthorizationUpdatePayload($authId, $payload);
        }
        if (!$resume) {
            tpBackupCleanupExternalizedRestoreStage($restoreStage);
        }
        exit(41);
    }

    $log('INFO', 'Decrypt OK. Importing SQL...');
}

// Complete validation precedes maintenance, the worker hold and every destructive SQL statement.
$totalExecuted = 0;
$restoreCompleted = false;
$importStarted = false;
$holdCreated = false;
$previousMaintenance = null;
$tasksLock = null;
try {
    $inventory = tpBackupPreflightRestoreSql($tmpSql, $packageManifest);
    tpBackupAssertRestoreFileUnchanged($file, $expectedHash);
    require_once __DIR__ . '/backgroundTaskLock.php';
    $tasksLock = new BackgroundTaskLock(TASKS_LOCK_FILE);
    if (!$tasksLock->acquire()) {
        if (in_array($tasksLock->getFailureReason(), ['open_failed', 'write_failed', 'lock_failed'], true)) {
            throw new TeamPassRecoveryException('BACKGROUND_TASK_LOCK_UNWRITABLE');
        }
        throw new TeamPassRecoveryException('BACKGROUND_TASKS_RUNNING');
    }
    if (!$resume) {
        $previousMaintenance = DB::queryFirstField('SELECT valeur FROM %b WHERE type=%s AND intitule=%s',
            prefixTable('misc'), 'admin', 'maintenance_mode');
        $payload['status'] = 'in_progress';
        $payload['started_at'] = time();
        if (!tpRestoreAuthorizationUpdatePayload($authId, $payload)) {
            throw new TeamPassRecoveryException('RESTORE_AUTHORIZATION_FAILED');
        }
        $encryptedCandidates = [];
        foreach ($keysToTry as $keyCandidate) {
            $encryptedKey = cryption($keyCandidate, '', 'encrypt', $SETTINGS);
            if (empty($encryptedKey['string'])) {
                throw new TeamPassRecoveryException('RESTORE_HOLD_FAILED');
            }
            $encryptedCandidates[] = (string) $encryptedKey['string'];
        }
        // Atomically publish a complete owner-only journal before the first destructive statement.
        tpBackupWriteRestoreJournal(['version' => 1, 'token_hash' => $tokenHash,
            'payload' => $payload, 'settings' => $SETTINGS, 'key_candidates' => $encryptedCandidates]);
        $holdCreated = true;
        DB::update(prefixTable('misc'), ['valeur' => '1'], 'type=%s AND intitule=%s', 'admin', 'maintenance_mode');
        ConfigManager::invalidateCache();
    }
    DB::query('SET SESSION sql_mode=%s', tpBackupRestoreSqlMode((string) DB::queryFirstField('SELECT @@SESSION.sql_mode')));
    DB::query('SET SESSION FOREIGN_KEY_CHECKS=0');
    $pendingInserts = 0;
    try {
        $statementCount = array_sum($inventory['rows']) + 2 * count($inventory['tables']);
        foreach (tpRecoverySqlStatements($tmpSql) as $statement) {
            $statementInfo = tpRecoverySqlStatementInfo($statement, prefixTable(''));
            if ($statementInfo['type'] !== 'insert' && $pendingInserts > 0) {
                DB::commit();
                $pendingInserts = 0;
            }
            if ($statementInfo['type'] === 'insert' && $pendingInserts === 0) {
                DB::startTransaction();
            }
            try {
                $importStarted = true;
                DB::query($statement);
            } catch (Throwable $exception) {
                // Driver messages can contain archived SQL values. Never put them in logs or token payloads.
                throw new TeamPassRecoveryException('SQL_IMPORT_FAILED');
            }
            if ($statementInfo['type'] === 'insert' && ++$pendingInserts >= 500) {
                DB::commit();
                $pendingInserts = 0;
            }
            $totalExecuted++;
            tpCliProgressBar((int) min(100, floor(100 * $totalExecuted / max(1, $statementCount))), $totalExecuted, $interactive);
        }
        if ($pendingInserts > 0) {
            DB::commit();
            $pendingInserts = 0;
        }
    } finally {
        if ($pendingInserts > 0) {
            DB::rollback();
        }
        DB::query('SET SESSION FOREIGN_KEY_CHECKS=1');
    }
    foreach ($inventory['rows'] as $table => $expectedRows) {
        if ((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', $table) !== $expectedRows) {
            throw new TeamPassRecoveryException('DATABASE_ROW_COUNT_MISMATCH');
        }
    }
    $log('INFO', 'SQL import completed. Total statements executed: ' . $totalExecuted);

    if ($tmpPackageZip !== '') {
        $documents = is_array($packageManifest['documents'] ?? null) ? $packageManifest['documents'] : [];
        $documentsIncluded = (($documents['included'] ?? false) === true);
        if ($documentsIncluded === true) {
            $log('INFO', 'Restoring package documents...');
            $docRestore = tpBackupRestorePackageDocumentsFromZip($tmpPackageZip, $packageManifest, $SETTINGS, true);
            if (empty($docRestore['success'])) {
                $failed = is_array($docRestore['failed'] ?? null) ? $docRestore['failed'] : [];
                $details = [];
                foreach (array_slice($failed, 0, 10) as $failure) {
                    if (is_array($failure) === false) {
                        continue;
                    }
                    $details[] = (string) ($failure['package_path'] ?? '') . ':' . (string) ($failure['error_code'] ?? '');
                }
                throw new RuntimeException(
                    'Document restore failed: '
                    . (string) ($docRestore['message'] ?? 'unknown')
                    . (empty($details) ? '' : ' [' . implode(', ', $details) . ']')
                );
            }

            $log(
                'INFO',
                'Document restore completed. Restored: '
                . (int) ($docRestore['restored_count'] ?? 0)
                . ', already present: '
                . (int) ($docRestore['skipped_existing_count'] ?? 0)
            );
        }
    }

    tpBackupInvalidateRestoredState();
    logEvents($SETTINGS, 'admin_action', 'dataBase restore', (string) $initiatorId,
        (string) ($payload['initiator']['login'] ?? ''), basename($file));
    $restoreCompleted = true;
    $log('INFO', 'Restore completed. Credentials and queued work invalidated; maintenance remains enabled.');
    $exitCode = 0;
} catch (Throwable $e) {
    $payload['status'] = 'failed';
    $payload['finished_at'] = time();
    $payload['error'] = $e instanceof TeamPassRecoveryException ? $e->reason : 'RESTORE_FAILED';
    if (!$resume) {
        tpRestoreAuthorizationUpdatePayload($authId, $payload);
    }

    $restoreLanguage = new \TeampassClasses\Language\Language($SETTINGS['default_language'] ?? 'english');
    $log('ERROR', $restoreLanguage->getShipped(tpBackupRestoreErrorLanguageKey($payload['error'])) . ' [' . $payload['error'] . ']');
    $exitCode = 50;
} finally {
    tpBackupCleanupRestoreFile($tmpSql);
    if ($tmpPackageZip !== '') {
        tpBackupCleanupRestoreFile($tmpPackageZip);
    }
    if ($restoreCompleted || (!$resume && !$importStarted)) {
        tpBackupCleanupExternalizedRestoreStage($restoreStage);
    }

    // Re-force maintenance only after import; preserve the original state on harmless failures.
    $finalMaintenance = ($importStarted || $resume) ? '1' : $previousMaintenance;
    if ($finalMaintenance !== null) {
        try {
            DB::update(
                prefixTable('misc'),
                [
                    'valeur' => (string) $finalMaintenance,
                    'updated_at' => time(),
                ],
                'intitule = %s AND type = %s',
                'maintenance_mode',
                'admin'
            );
        } catch (Throwable $e) {
            try {
                DB::update(
                    prefixTable('misc'),
                    [
                        'valeur' => (string) $finalMaintenance,
                    ],
                    'intitule = %s AND type = %s',
                    'maintenance_mode',
                    'admin'
                );
            } catch (Throwable $ignored) {
                // ignore
            }
        }
        ConfigManager::invalidateCache();
    }

    if ($restoreCompleted || ($holdCreated && !$importStarted)) {
        if (!@unlink(tpBackupRestoreGuardPath())) {
            $log('ERROR', 'Restore completed but the persistent hold could not be removed.');
            $exitCode = 50;
        }
    }
    if ($tasksLock !== null) {
        $tasksLock->release();
    }
    // Release lock
    try {
        flock($lockHandle, LOCK_UN);
    } catch (Throwable $ignored) {
        // ignore
    }
    @fclose($lockHandle);
}

exit($exitCode);
