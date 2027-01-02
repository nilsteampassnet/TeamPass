<?php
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
 * @file      background_tasks___worker.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

declare(strict_types=1);

use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;
require_once __DIR__.'/../sources/main.functions.php';
if (tpBackupRestoreIsInProgress() || (int) ($SETTINGS['recovery_pending_checks'] ?? 0) === 1) {
    exit(0);
}
require_once __DIR__ . '/../sources/backup.functions.php';
require_once __DIR__ . '/../sources/secure_send_email.php';
require_once __DIR__ . '/../sources/users_purge.functions.php';
require_once __DIR__.'/background_tasks___functions.php';
require_once __DIR__.'/traits/ItemHandlerTrait.php';
require_once __DIR__.'/traits/UserHandlerTrait.php';
require_once __DIR__.'/traits/EmailTrait.php';
require_once __DIR__.'/traits/MigrateUserHandlerTrait.php';
require_once __DIR__.'/traits/PhpseclibV3MigrationTrait.php';
require_once __DIR__.'/traits/SecurityNudgeTrait.php';
require_once __DIR__.'/traits/SharekeysRepairTrait.php';
require_once __DIR__.'/traits/LAPRSshTestTrait.php';
require_once __DIR__.'/traits/LAPRDiscoverTrait.php';
require_once __DIR__.'/traits/LAPRRotationTrait.php';
require_once __DIR__ . '/taskLogger.php';

class TaskWorker {
    use ItemHandlerTrait;
    use UserHandlerTrait;
    use EmailTrait;
    use MigrateUserHandlerTrait;
    use PhpseclibV3MigrationTrait;
    use SecurityNudgeTrait;
    use SharekeysRepairTrait;
    use LAPRSshTestTrait;
    use LAPRDiscoverTrait;
    use LAPRRotationTrait;

    private int $taskId;
    private string $processType;
    private array $taskData;
    private array $settings;
    private TaskLogger $logger;

    // FUNC-4 — set when a subtask is re-queued for retry: the parent task has been
    // reset to is_in_progress=0 for re-pickup and must NOT be marked completed.
    // Also set by UserHandlerTrait::yieldUserKeysTask() at the end of a time slice.
    private bool $deferCompletion = false;

    public function __construct(int $taskId, string $processType, array $taskData) {
        $this->taskId = $taskId;
        $this->processType = $processType;
        $this->taskData = $taskData;
        
        $configManager = new ConfigManager();
        $this->settings = $configManager->getAllSettings();
        date_default_timezone_set($this->settings['timezone'] ?? 'UTC');
        $this->logger = new TaskLogger($this->settings, LOG_TASKS_FILE);
    }

    /**
     * Execute the task based on its type.
     * This method will handle different types of tasks such as item copy, new item creation,
     * user cache tree building, email sending, and user key generation.
     * 
     * @return void
     */
    public function execute(): void {
        try {
            // This process handles many tasks in a row. The item revision memo is scoped to
            // one logical change, so it must not leak from a previous task: a later change
            // to the same item is a new revision.
            resetItemRevisionMemo();

            if (LOG_TASKS=== true) $this->logger->log('Processing task: ' . $this->taskId . ' (' . $this->processType . ')', 'DEBUG');

            // The LAPR master switch is authoritative for tasks that were
            // already queued when an administrator disabled the module.
            if (strpos($this->processType, 'lapr_') === 0 && laprIsModuleEnabledFresh() === false) {
                $this->updateTaskResult([
                    'success' => false,
                    'error_code' => 'ERR_LAPR_DISABLED',
                    'message' => 'LAPR_DISABLED',
                ]);
                $this->completeTask();
                return;
            }

            // Dispatch selon le type de processus
            switch ($this->processType) {
                case 'item_copy':
                    $this->processSubTasks($this->taskData);
                    break;
                case 'new_item':
                    $this->processSubTasks($this->taskData);
                    break;
                case 'item_update_create_keys':
                    $this->processSubTasks($this->taskData);
                    break;
                case 'user_build_cache_tree':
                    $this->handleUserBuildCacheTree($this->taskData);
                    break;
                case 'send_email':
                case 'secure_send_email':
                    DB::query('UPDATE ' . prefixTable('background_tasks') . ' SET email_attempts = email_attempts + 1 WHERE increment_id = %i', $this->taskId);
                    $this->sendEmail($this->taskData);
                    break;
                case 'create_user_keys':
                    $this->generateUserKeys($this->taskData);
                    break;
                case 'migrate_user_personal_items':
                    $this->migratePersonalItems($this->taskData);
                    break;
                case 'phpseclibv3_migration':
                    $this->migratePhpseclibV3($this->taskData);
                    break;
                case 'restore_missing_sharekeys':
                    $this->handleRestoreMissingSharekeys($this->taskData);
                    break;
                case 'database_backup':
                    $this->handleDatabaseBackup($this->taskData);
                    break;
                case 'externalized_backup':
                    $this->handleExternalizedBackup($this->taskData);
                    break;
                case 'backup_verify':
                    $this->handleBackupVerify($this->taskData);
                    break;
                case 'inactive_users_housekeeping':
                    $this->handleInactiveUsersHousekeeping();
                    break;
                case 'security_nudge_digest':
                    $this->handleSecurityNudgeDigest();
                    break;
                case 'lapr_ssh_test':
                    $this->handleLaprSshTest($this->taskData);
                    break;
                case 'lapr_discover':
                    $this->handleLaprDiscover($this->taskData);
                    break;
                case 'lapr_rotation':
                    $this->handleLaprRotation($this->taskData);
                    break;
                case 'local_password_expiry_notifications':
                    $this->handleLocalPasswordExpiryNotifications();
                    break;
                case 'kb_publication_notifications':
                    $this->handleKbPublicationNotifications($this->taskData);
                    break;
                case 'file_integrity_scan':
                    $this->handleFileIntegrityScan();
                    break;
                default:
                    throw new Exception("Type of subtask unknown: {$this->processType}");
            }

        } catch (Exception $e) {
            $this->handleTaskFailure($e);
            return;
        }

        // Re-queued subtasks have already reset the parent for the next tick.
        if ($this->deferCompletion === true) {
            if (LOG_TASKS === true) $this->logger->log('Task ' . $this->taskId . ' completion deferred: subtask(s) re-queued for retry', 'INFO');
            return;
        }
        try {
            $this->completeTask();
            $this->emitItemEncryptionEvent('completed');
        } catch (Exception $e) {
            // After sending, a failed DB commit is an interruption. Let the handler
            // record uncertainty without retrying or claiming a transport failure.
            if ($this->processType === 'secure_send_email') {
                throw $e;
            }
            $this->handleTaskFailure($e);
        }
    }

    /**
     * Run and persist the read-only application file integrity scan.
     */
    private function handleFileIntegrityScan(): void
    {
        $this->updateTaskStep('scanning');
        try {
            $report = tpFileIntegrityScan(
                TEAMPASS_ROOT,
                TEAMPASS_APP . '/files_reference.txt'
            );
            tpFileIntegritySaveReport(TEAMPASS_ROOT, $report);
            $this->updateTaskResult([
                'success' => true,
                'summary' => tpFileIntegritySummary($report),
            ]);
        } catch (Exception $exception) {
            $this->updateTaskResult([
                'success' => false,
                'message' => $exception->getMessage(),
            ]);
            throw $exception;
        }
    }

    /**
     * Perform a scheduled database backup (encrypted) into storage/backups by default.
     */
    private function handleDatabaseBackup(array $taskData): void
    {
        require_once __DIR__ . '/../sources/backup.functions.php';

        $requestedTargetDir = !empty($taskData['output_dir']) && is_string($taskData['output_dir'])
            ? (string) $taskData['output_dir']
            : '';
        $resolvedTargetDir = tpBackupResolveScheduledOutputDir($requestedTargetDir, $this->settings);
        if ($resolvedTargetDir['success'] === false) {
            throw new Exception('Invalid backup target dir: ' . $requestedTargetDir);
        }

        $targetDir = $resolvedTargetDir['path'];
        $this->taskData['output_dir'] = $targetDir;

        if (!is_writable($targetDir)) {
            throw new Exception('Backup target dir is not writable: ' . $targetDir);
        }

        // Use the resolved clear backup key and self-heal empty values on impacted instances.
        $resolvedBackupScriptPasskey = tpResolveBackupScriptPasskey($this->settings, true);
        $encryptionKey = !empty($resolvedBackupScriptPasskey['success'])
            ? (string) $resolvedBackupScriptPasskey['clear_key']
            : '';
        if ($encryptionKey === '') {
            throw new Exception('Missing encryption key (bck_script_passkey).');
        }

        // Auto-disconnect connected users before running a scheduled backup.
        // Exclude the user who enqueued the task (manual run), if provided.
        $this->disconnectConnectedUsersBeforeBackup((int) ($taskData['initiator_user_id'] ?? 0));

        $includeDocuments = ((int)($taskData['include_documents'] ?? $this->getMiscSetting('bck_scheduled_include_documents', '0')) === 1);
        $backupFormat = tpBackupNormalizeRequestedFormat((string)($taskData['backup_format'] ?? $this->getMiscSetting('bck_scheduled_format', 'sql')));
        if ($includeDocuments === true) {
            $backupFormat = tpBackupGetPackageExtension();
        }
        if ($backupFormat === tpBackupGetPackageExtension()) {
            $res = tpCreateBackupPackage($this->settings, $encryptionKey, [
                'output_dir' => $targetDir,
                'filename_prefix' => 'scheduled-',
                'source' => 'scheduled',
                'include_documents' => $includeDocuments,
            ]);
        } else {
            $res = tpCreateDatabaseBackup($this->settings, $encryptionKey, [
                'output_dir' => $targetDir,
                'filename_prefix' => 'scheduled-',
                'metadata' => ['source' => 'scheduled'],
            ]);
        }

        if ($res['success'] !== true) {
            throw new Exception($res['message']);
        }


        // Store a tiny summary for the task completion "arguments" field (no secrets)
        $this->taskData['backup_file'] = $res['filename'];
        $this->taskData['backup_size_bytes'] = (int)$res['size_bytes'];
        $this->taskData['backup_encrypted'] = (bool)$res['encrypted'];
        $this->taskData['backup_format'] = $backupFormat;
        $this->taskData['include_documents'] = $includeDocuments;

        // Retention purge (scheduled backups only)
        $backupSource = (string)($taskData['source'] ?? '');
        $backupDir = (string)($taskData['output_dir'] ?? '');   // from task arguments (reliable)
        if ($backupDir === '') {
            $backupDir = (string) $targetDir;
        }

        // keep for debug/trace
        $this->taskData['output_dir'] = $backupDir;

        // If launched by scheduler, update scheduler status in teampass_misc
        if (!empty($taskData['source']) && $taskData['source'] === 'scheduler') {
            $scheduledMessage = 'Backup created: ' . $this->taskData['backup_file'];
            $this->updateSchedulerState('completed', $scheduledMessage);
            $externalizedQueued = false;
            try {
                $externalizedQueued = $this->queueExternalizedBackupAfterScheduled();
            } catch (Throwable $e) {
                $this->taskData['externalized_after_scheduled_expected'] = true;
                $this->taskData['externalized_report_status'] = 'failed';
                $this->taskData['externalized_report_message'] = 'Unable to queue externalized backup after scheduled backup: ' . $e->getMessage();
                if (LOG_TASKS === true) {
                    $this->logger->log(
                        'database_backup: unable to queue externalized backup after scheduled backup: ' . $e->getMessage(),
                        'ERROR'
                    );
                }
            }

            // Retention must never prevent delivery of the new, valid archive.
            if ($backupSource === 'scheduler') {
                $days = (int)$this->getMiscSetting('bck_scheduled_retention_days', '30');
                $deleted = $this->purgeOldScheduledBackups($backupDir, $days);

                $this->upsertMiscSetting('bck_scheduled_last_purge_at', (string)time());
                $this->upsertMiscSetting('bck_scheduled_last_purge_deleted', (string)$deleted);

                if (LOG_TASKS === true) {
                    $this->logger->log("database_backup: purge retention={$days}d dir={$backupDir} deleted={$deleted}", 'INFO');
                }
            }

            // Restore verification runs apart: the backup neither waits for it nor fails with it.
            try {
                if ((int) $this->getMiscSetting('bck_scheduled_verify', '1') === 1) {
                    tpBackupQueueVerification((string) $this->taskData['backup_file'], 'scheduler');
                }
            } catch (Throwable $e) {
                if (LOG_TASKS === true) {
                    $this->logger->log('database_backup: unable to queue the restore verification: ' . $e->getMessage(), 'ERROR');
                }
            }

            if ($externalizedQueued === false) {
                $reportStatus = 'completed';
                $reportMessage = $scheduledMessage;
                $externalizedReport = [];

                if (!empty($this->taskData['externalized_after_scheduled_expected'])) {
                    $externalizedStatus = (string)($this->taskData['externalized_report_status'] ?? 'failed');
                    $externalizedMessage = (string)($this->taskData['externalized_report_message'] ?? 'Externalized backup was not queued after scheduled backup.');
                    $externalizedReport = $this->buildExternalizedReportContext($externalizedStatus, $externalizedMessage, [
                        'file' => '',
                        'size_bytes' => 0,
                        'destination_type' => (string)$this->getMiscSetting('bck_externalized_destination_type', ''),
                        'target' => (string)$this->getMiscSetting('bck_externalized_target_dir', ''),
                        'retry_attempt' => 0,
                        'retry_attempts' => max(1, min(5, (int)$this->getMiscSetting('bck_externalized_retry_attempts', '3'))),
                    ]);
                    $reportStatus = 'failed';
                    $reportMessage = $scheduledMessage . '. Externalized backup was not completed: ' . $externalizedMessage;
                    tpNotifyBackupFailure($this->taskId, 'externalized', $externalizedMessage);
                }

                try {
                    $this->queueScheduledBackupReportEmail($reportStatus, $reportMessage, $externalizedReport);
                } catch (Throwable) {
                    // best effort only - never block the backup process
                }
            }
        }

        if (LOG_TASKS === true) {
            $this->logger->log(
                'database_backup: created ' . ($this->taskData['backup_file'] ?? '') . ' (' . $this->taskData['backup_size_bytes'] . ' bytes)',
                'INFO'
            );
        }
    }

    /**
     * Verify that a scheduled backup could be restored, without importing it.
     *
     * The verdict goes to the metadata of the backup. A failure that only tells
     * about the server (no temporary space) fails the task and leaves no verdict.
     *
     * @param array<string, mixed> $taskData Task arguments: file, source.
     *
     * @return void
     */
    private function handleBackupVerify(array $taskData): void
    {
        require_once __DIR__ . '/../sources/backup.functions.php';
        require_once __DIR__ . '/../sources/backup_verification_logic.php';

        $filename = basename((string) ($taskData['file'] ?? ''));
        $directory = tpBackupResolveScheduledOutputDir($this->getMiscSetting('bck_scheduled_output_dir', ''), $this->settings);
        if ($filename === '' || str_starts_with($filename, 'scheduled-') === false
            || tpBackupFileExtensionIsSupported((string) pathinfo($filename, PATHINFO_EXTENSION)) === false
            || $directory['success'] === false) {
            throw new Exception('Invalid backup to verify: ' . $filename);
        }
        $path = rtrim((string) $directory['path'], '/\\') . '/' . $filename;
        // Removed by an administrator or by the retention since it was queued: nothing to say.
        if (is_file($path) === false) {
            $this->taskData['verification'] = 'missing';
            return;
        }

        $record = tpBackupVerifyRestorable($path, $this->settings);
        $this->taskData['verification'] = $record['status'];
        $this->taskData['verification_reason'] = $record['reason'];
        if ($record['status'] !== 'ok' && tpBackupVerificationReasonIsAboutServer($record['reason']) === true) {
            throw new Exception('Restore verification could not run: ' . $record['reason']);
        }
        if (tpBackupStoreVerification($path, $record) === false) {
            throw new Exception('Restore verification result could not be written for ' . $filename);
        }

        if ($this->getMiscSetting('bck_scheduled_verify_since', '') === '') {
            $this->upsertMiscSetting('bck_scheduled_verify_since', (string) $record['at']);
        }
        if ($record['status'] === 'ok') {
            // When the most recent proven backup was written, not when it was verified.
            if ($record['file_mtime'] > (int) $this->getMiscSetting('bck_scheduled_verify_proven_at', '0')) {
                $this->upsertMiscSetting('bck_scheduled_verify_proven_at', (string) $record['file_mtime']);
            }
            if (LOG_TASKS === true) {
                $this->logger->log('backup_verify: ' . $filename . ' is restorable (' . $record['tables'] . ' tables, ' . $record['rows'] . ' rows)', 'INFO');
            }
            return;
        }

        $message = 'Restore verification failed for ' . $filename . ': '
            . (new Language('english'))->getShipped(tpBackupVerificationReasonKey($record['reason']))
            . ' [' . $record['reason'] . ']';
        if (LOG_TASKS === true) {
            $this->logger->log('backup_verify: ' . $message, 'ERROR');
        }
        tpNotifyBackupFailure('verify-' . $filename, 'scheduled', $message);
        try {
            $this->queueScheduledBackupReportEmail('failed', $message, [], [
                'file' => $filename,
                'size_bytes' => $record['size_bytes'],
                'output_dir' => (string) $directory['path'],
                'retention_days' => (int) $this->getMiscSetting('bck_scheduled_retention_days', '30'),
                'purge_deleted' => (int) $this->getMiscSetting('bck_scheduled_last_purge_deleted', '0'),
            ]);
        } catch (Throwable) {
            // best effort only
        }
    }

    /**
     * Queue an externalized backup after a successful scheduled database backup.
     */
    private function queueExternalizedBackupAfterScheduled(): bool
    {
        if ((int) $this->getMiscSetting('bck_externalized_enabled', '0') !== 1) {
            $this->taskData['externalized_after_scheduled_expected'] = false;
            return false;
        }
        if ((int) $this->getMiscSetting('bck_externalized_run_after_scheduled', '0') !== 1) {
            $this->taskData['externalized_after_scheduled_expected'] = false;
            return false;
        }
        $this->taskData['externalized_after_scheduled_expected'] = true;

        $destinationType = tpBackupResolveExternalizedDestinationType((string) $this->getMiscSetting('bck_externalized_destination_type', 'local_directory'));
        if (tpBackupExternalizedDestinationTypeSupportsFileOperations($destinationType) === false) {
            $message = 'Externalized destination type is not available after scheduled backup';
            $this->taskData['externalized_report_status'] = 'failed';
            $this->taskData['externalized_report_message'] = $message;
            $this->updateExternalizedState('failed', $message);
            return false;
        }

        $pending = (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . '
             WHERE process_type=%s AND is_in_progress IN (0,1)
               AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
            'externalized_backup'
        );
        if ($pending > 0) {
            $this->taskData['externalized_report_status'] = 'failed';
            $this->taskData['externalized_report_message'] = 'Externalized backup already pending or running after scheduled backup';
            if (LOG_TASKS === true) {
                $this->logger->log('database_backup: externalized backup already pending/running after scheduled backup', 'INFO');
            }
            return false;
        }

        $includeDocuments = ((int) $this->getMiscSetting('bck_externalized_include_documents', '0') === 1) ? 1 : 0;
        $backupFormat = tpBackupNormalizeRequestedFormat((string) $this->getMiscSetting('bck_externalized_format', tpBackupGetPackageExtension()));
        if ($includeDocuments === 1) {
            $backupFormat = tpBackupGetPackageExtension();
        }

        $now = time();
        DB::insert(
            prefixTable('background_tasks'),
            [
                'created_at' => (string) $now,
                'process_type' => 'externalized_backup',
                'arguments' => json_encode(
                    [
                        'output_dir' => (string) $this->getMiscSetting('bck_externalized_target_dir', ''),
                        'destination_type' => $destinationType,
                        'source' => 'scheduled_post_backup',
                        'scheduled_backup_file' => (string) ($this->taskData['backup_file'] ?? ''),
                        'scheduled_backup_size_bytes' => (int) ($this->taskData['backup_size_bytes'] ?? 0),
                        'scheduled_backup_output_dir' => (string) ($this->taskData['output_dir'] ?? ''),
                        'scheduled_backup_sha256' => tpBackupFileSha256(rtrim((string) ($this->taskData['output_dir'] ?? ''), '/\\') . '/' . (string) ($this->taskData['backup_file'] ?? '')),
                        'scheduled_backup_format' => (string) ($this->taskData['backup_format'] ?? ''),
                        'scheduled_backup_include_documents' => (int) ($this->taskData['include_documents'] ?? 0),
                        'scheduled_backup_retention_days' => (int) $this->getMiscSetting('bck_scheduled_retention_days', '30'),
                        'scheduled_backup_purge_deleted' => (int) $this->getMiscSetting('bck_scheduled_last_purge_deleted', '0'),
                        'backup_format' => $backupFormat,
                        'include_documents' => $includeDocuments,
                        'retry_attempts' => max(1, min(5, (int) $this->getMiscSetting('bck_externalized_retry_attempts', '3'))),
                        'retry_delay_seconds' => max(0, min(60, (int) $this->getMiscSetting('bck_externalized_retry_delay_seconds', '5'))),
                    ],
                    JSON_UNESCAPED_SLASHES
                ),
                'is_in_progress' => 0,
                'status' => 'new',
            ]
        );

        $this->upsertMiscSetting('bck_externalized_last_run_at', (string) $now);
        $this->updateExternalizedState('queued', 'Externalized backup queued after scheduled backup');

        if (function_exists('triggerBackgroundHandler')) {
            triggerBackgroundHandler();
        }

        if (LOG_TASKS === true) {
            $this->logger->log('database_backup: queued externalized backup after scheduled backup', 'INFO');
        }

        return true;
    }


    /**
     * Perform a manual externalized backup into a validated destination.
     */
    private function handleExternalizedBackup(array $taskData): void
    {
        require_once __DIR__ . '/../sources/backup.functions.php';

        $this->upsertMiscSetting('bck_externalized_last_run_at', (string)time());
        $this->updateExternalizedState('running', 'Externalized backup started');
        $copyScheduled = (string) ($taskData['source'] ?? '') === 'scheduled_post_backup';

        $destinationType = !empty($taskData['destination_type']) && is_string($taskData['destination_type'])
            ? (string) $taskData['destination_type']
            : (string) $this->getMiscSetting('bck_externalized_destination_type', 'local_directory');
        $destinationType = tpBackupResolveExternalizedDestinationType($destinationType);
        if (tpBackupExternalizedDestinationTypeSupportsFileOperations($destinationType) === false) {
            throw new Exception('Externalized backup execution is not available yet for destination type: ' . $destinationType);
        }

        $requestedTargetDir = !empty($taskData['output_dir']) && is_string($taskData['output_dir'])
            ? (string) $taskData['output_dir']
            : (string) $this->getMiscSetting('bck_externalized_target_dir', '');
        $maxAttempts = max(1, min(5, (int)($taskData['retry_attempts'] ?? $this->getMiscSetting('bck_externalized_retry_attempts', '3'))));
        $retryDelaySeconds = max(0, min(60, (int)($taskData['retry_delay_seconds'] ?? $this->getMiscSetting('bck_externalized_retry_delay_seconds', '5'))));
        $this->taskData['destination_type'] = $destinationType;
        $this->taskData['retry_attempts'] = $maxAttempts;

        // Use the resolved clear backup key and self-heal empty values on impacted instances.
        $resolvedBackupScriptPasskey = $copyScheduled ? ['success' => true, 'clear_key' => ''] : tpResolveBackupScriptPasskey($this->settings, true);
        $encryptionKey = !empty($resolvedBackupScriptPasskey['success'])
            ? (string) $resolvedBackupScriptPasskey['clear_key']
            : '';
        if (!$copyScheduled && $encryptionKey === '') {
            throw new Exception('Missing encryption key (bck_script_passkey).');
        }

        if (!$copyScheduled) {
            $this->disconnectConnectedUsersBeforeBackup((int) ($taskData['initiator_user_id'] ?? 0));
        }

        $includeDocuments = ((int)($taskData['include_documents'] ?? $this->getMiscSetting('bck_externalized_include_documents', '0')) === 1);
        $backupFormat = tpBackupNormalizeRequestedFormat((string)($taskData['backup_format'] ?? $this->getMiscSetting('bck_externalized_format', tpBackupGetPackageExtension())));
        if ($includeDocuments === true) {
            $backupFormat = tpBackupGetPackageExtension();
        }
        if ($copyScheduled) {
            $backupFormat = tpBackupNormalizeRequestedFormat((string) ($taskData['scheduled_backup_format'] ?? 'sql'));
            $includeDocuments = (int) ($taskData['scheduled_backup_include_documents'] ?? 0) === 1;
        }

        $res = [];
        $targetDir = '';
        $destinationConfig = $this->getExternalizedDestinationConfig($destinationType);
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $this->taskData['retry_attempt'] = $attempt;
            $this->updateExternalizedState('running', 'Externalized backup attempt ' . $attempt . '/' . $maxAttempts);

            try {
                $attemptOutputDir = '';
                try {
                    if (tpBackupExternalizedDestinationTypeIsRemote($destinationType) === true) {
                        $destinationConfig['remote_path'] = $requestedTargetDir;
                        if ($destinationType === 'sftp') {
                            $resolvedTargetDir = tpBackupValidateExternalizedSftpConfig($destinationConfig);
                        } elseif ($destinationType === 'webdav') {
                            $resolvedTargetDir = tpBackupValidateExternalizedWebdavConfig($destinationConfig);
                        } elseif ($destinationType === 's3') {
                            $destinationConfig['prefix'] = $requestedTargetDir;
                            $resolvedTargetDir = tpBackupValidateExternalizedS3Config($destinationConfig);
                        } else {
                            $resolvedTargetDir = ['success' => false, 'reason' => 'UNSUPPORTED_TYPE', 'path' => ''];
                        }

                        if ($resolvedTargetDir['success'] === false) {
                            throw new Exception('Invalid externalized backup destination: ' . (string) $resolvedTargetDir['reason']);
                        }

                        $targetDir = (string) $resolvedTargetDir['path'];
                        $this->taskData['output_dir'] = $targetDir;
                        $attemptOutputDir = tpBackupCreateTemporaryDirectory((string) sys_get_temp_dir());
                        if ($attemptOutputDir === '') {
                            throw new Exception('Unable to create a temporary directory for remote externalized backup.');
                        }
                    } else {
                        $resolvedTargetDir = tpBackupResolveExternalizedDestination($destinationType, $requestedTargetDir, $this->settings);
                        if ($resolvedTargetDir['success'] === false) {
                            throw new Exception('Invalid externalized backup destination: ' . (string) $resolvedTargetDir['reason']);
                        }

                        $targetDir = (string) $resolvedTargetDir['path'];
                        $this->taskData['output_dir'] = $targetDir;
                        $attemptOutputDir = $targetDir;
                    }

                    if ($copyScheduled) {
                        $res = tpBackupCopyScheduledArchive((string) ($taskData['scheduled_backup_output_dir'] ?? ''),
                            (string) ($taskData['scheduled_backup_file'] ?? ''), $attemptOutputDir,
                            (string) ($taskData['scheduled_backup_sha256'] ?? ''), $this->settings);
                    } elseif ($backupFormat === tpBackupGetPackageExtension()) {
                        $res = tpCreateBackupPackage($this->settings, $encryptionKey, [
                            'output_dir' => $attemptOutputDir,
                            'filename_prefix' => 'externalized-',
                            'source' => 'externalized',
                            'include_documents' => $includeDocuments,
                        ]);
                    } else {
                        $res = tpCreateDatabaseBackup($this->settings, $encryptionKey, [
                            'output_dir' => $attemptOutputDir,
                            'filename_prefix' => 'externalized-',
                            'metadata' => ['source' => 'externalized'],
                        ]);
                    }

                    if ($res['success'] !== true) {
                        throw new Exception((string) $res['message']);
                    }

                    if (tpBackupExternalizedDestinationTypeIsRemote($destinationType) === true) {
                        $upload = tpBackupUploadExternalizedBackup($destinationType, $targetDir, (string) $res['filepath'], $this->settings, $destinationConfig);
                        if ($upload['success'] !== true) {
                            throw new Exception('Externalized backup upload failed: ' . (string) $upload['reason']);
                        }

                        $res['filepath'] = (string) $upload['path'];
                        $res['filename'] = (string) $upload['filename'];
                        $res['size_bytes'] = (int) $upload['size_bytes'];
                    }
                } finally {
                    if (tpBackupExternalizedDestinationTypeIsRemote($destinationType) === true && $attemptOutputDir !== '') {
                        tpBackupRemoveTemporaryDirectory($attemptOutputDir);
                    }
                }

                break;
            } catch (Throwable $e) {
                if (LOG_TASKS === true) {
                    $this->logger->log(
                        'externalized_backup: attempt ' . $attempt . '/' . $maxAttempts . ' failed: ' . $e->getMessage(),
                        'ERROR'
                    );
                }

                if ($attempt >= $maxAttempts) {
                    throw new Exception(
                        'Externalized backup failed after ' . $maxAttempts . ' attempt(s): ' . $e->getMessage(),
                        0,
                        $e
                    );
                }

                $this->updateExternalizedState('running', 'Externalized backup retry scheduled after failure: ' . $e->getMessage());
                if ($retryDelaySeconds > 0) {
                    sleep($retryDelaySeconds);
                }
            }
        }

        if (($res['success'] ?? false) !== true || ($targetDir === '' && $destinationType !== 's3')) {
            throw new Exception('Externalized backup failed.');
        }

        $this->taskData['backup_file'] = (string) $res['filename'];
        $this->taskData['backup_size_bytes'] = (int) $res['size_bytes'];
        $this->taskData['backup_encrypted'] = (bool) $res['encrypted'];
        $this->taskData['backup_format'] = $backupFormat;
        $this->taskData['include_documents'] = $includeDocuments;

        $retentionDays = max(1, (int) $this->getMiscSetting('bck_externalized_retention_days', '30'));
        $retentionCount = max(1, (int) $this->getMiscSetting('bck_externalized_retention_count', '10'));
        $deleted = $this->purgeOldExternalizedBackups($targetDir, $retentionDays, $retentionCount, $destinationType, $destinationConfig);

        $this->upsertMiscSetting('bck_externalized_last_purge_at', (string)time());
        $this->upsertMiscSetting('bck_externalized_last_purge_deleted', (string)$deleted);
        $this->upsertMiscSetting('bck_externalized_last_file', (string) $res['filename']);
        $this->upsertMiscSetting('bck_externalized_last_size_bytes', (string) ((int) $res['size_bytes']));

        $message = 'Externalized backup created: ' . (string) $res['filename'];
        $this->updateExternalizedState('completed', $message);

        if ((string)($taskData['source'] ?? '') === 'scheduled_post_backup') {
            try {
                $scheduledFile = (string)($taskData['scheduled_backup_file'] ?? '');
                $reportMessage = 'Backup created: ' . $scheduledFile . '. ' . $message;
                $this->queueScheduledBackupReportEmail(
                    'completed',
                    $reportMessage,
                    $this->buildExternalizedReportContext('completed', $message),
                    $this->buildScheduledReportContextFromTaskData()
                );
                $this->taskData['scheduled_post_backup_report_sent'] = true;
            } catch (Throwable) {
                // best effort only - never block the backup process
            }
        }

        if (LOG_TASKS === true) {
            $this->logger->log(
                'externalized_backup: created ' . (string) $res['filename'] . ' (' . (int) $res['size_bytes'] . ' bytes)',
                'INFO'
            );
        }
    }

    /**
     * Auto-disconnect connected users before backup operations.
     */
    private function disconnectConnectedUsersBeforeBackup(int $excludeUserId = 0): void
    {
        try {
            if (function_exists('loadClasses') && !class_exists('DB')) {
                loadClasses('DB');
            }
            $now = time();

            if ($excludeUserId > 0) {
                $connectedUsers = DB::query(
                    'SELECT id FROM ' . prefixTable('users') . ' WHERE session_end >= %i AND id != %i',
                    $now,
                    $excludeUserId
                );
            } else {
                $connectedUsers = DB::query(
                    'SELECT id FROM ' . prefixTable('users') . ' WHERE session_end >= %i',
                    $now
                );
            }

            foreach ($connectedUsers as $u) {
                DB::update(
                    prefixTable('users'),
                    [
                        'key_tempo' => '',
                        'timestamp' => '',
                        'session_end' => '',
                    ],
                    'id = %i',
                    intval($u['id'])
                );
            }
        } catch (Throwable) {
            // Best effort only - do not block backups if disconnection cannot be done
        }
    }


    /**
     * Housekeeping: warn inactive users then disable/soft-delete/hard-delete after grace period.
     */
    private function handleInactiveUsersHousekeeping(): void
    {
        if (function_exists('loadClasses') && !class_exists('DB')) {
            loadClasses('DB');
        }

        $now = time();

        $enabled = (int)$this->getMiscSetting('inactive_users_mgmt_enabled', '0');
        if ($enabled !== 1) {
            $this->updateInactiveUsersMgmtState('completed', 'inactive_users_mgmt_msg_task_disabled', [
                'checked' => 0,
                'warned' => 0,
                'warned_no_email' => 0,
                'action_disable' => 0,
                'action_soft_delete' => 0,
                'action_hard_delete' => 0,
                'purged' => 0,
                'errors' => 0,
            ]);
            return;
        }

        $inactivityDays = max(1, (int)$this->getMiscSetting('inactive_users_mgmt_inactivity_days', '90'));
        $graceDays = max(0, (int)$this->getMiscSetting('inactive_users_mgmt_grace_days', '7'));
        $defaultAction = (string)$this->getMiscSetting('inactive_users_mgmt_action', 'disable');
        if (!in_array($defaultAction, ['disable', 'soft_delete', 'hard_delete'], true)) {
            $defaultAction = 'disable';
        }

        $this->updateInactiveUsersMgmtState('running', 'inactive_users_mgmt_msg_task_started', [
            'inactivity_days' => $inactivityDays,
            'grace_days' => $graceDays,
            'action' => $defaultAction,
        ]);
        $this->upsertMiscSetting('inactive_users_mgmt_last_run_at', (string)$now);

        // Exclude system accounts by ID (constants if present)
        $excludeIds = [];
        foreach (['TP_USER_ID', 'API_USER_ID', 'OTV_USER_ID', 'SSH_USER_ID'] as $c) {
            if (defined($c) && is_numeric(constant($c))) {
                $excludeIds[] = (int) constant($c);
            }
        }
        $excludeIds = array_values(array_unique($excludeIds));

        $sql = 'SELECT id, login, email, name, lastname, user_language,
                    admin, special, disabled, deleted_at,
                    last_connexion, created_at,
                    inactivity_warned_at, inactivity_action_at, inactivity_action, inactivity_no_email
                FROM ' . prefixTable('users') . '
                WHERE admin = 0
                AND disabled = 0
                AND (deleted_at IS NULL OR deleted_at = "" OR deleted_at = 0)
                AND (special IS NULL OR special = "" OR special = "none")';
        if (count($excludeIds) > 0) {
            $sql .= ' AND id NOT IN %li';
            $users = DB::query($sql, $excludeIds);
        } else {
            $users = DB::query($sql);
        }

        $apiActivityByUser = $this->getApiFunctionalActivityByUser(
            array_map(static fn ($user): int => (int) ($user['id'] ?? 0), $users)
        );
        $warnCutoff = $now - ($inactivityDays * 86400);

        $warned = 0;
        $warnedNoEmail = 0;
        $actionDisable = 0;
        $actionSoftDelete = 0;
        $actionHardDelete = 0;
        $purged = 0;
        $errors = 0;
        $reset = 0;
        $apiActivityBackfilled = 0;

        foreach ($users as $u) {
            $userId = intval($u['id'] ?? 0);
            if ($userId <= 0) continue;

            try {
                $lastConnexionTs = $this->parseUserTs($u['last_connexion'] ?? null);
                $apiActivityTs = (int) ($apiActivityByUser[$userId] ?? 0);
                $createdAtTs = $this->parseUserTs($u['created_at'] ?? null);
                $lastActivityTs = max($lastConnexionTs, $apiActivityTs);
                if ($lastActivityTs <= 0 && $createdAtTs > 0) {
                    $lastActivityTs = $createdAtTs;
                }

                $warnedAt = $this->parseUserTs($u['inactivity_warned_at'] ?? null);
                $actionAt = $this->parseUserTs($u['inactivity_action_at'] ?? null);
                $storedAction = strval($u['inactivity_action'] ?? '');

                $activityUpdate = [];
                $hasApiActivityBackfill = false;
                if ($apiActivityTs > $lastConnexionTs) {
                    $activityUpdate['last_connexion'] = (string) $apiActivityTs;
                    $hasApiActivityBackfill = true;
                }

                // Reset tracking if the user had functional activity after a warning.
                if ($warnedAt > 0 && $lastActivityTs > $warnedAt) {
                    $activityUpdate = array_merge($activityUpdate, [
                        'inactivity_warned_at' => null,
                        'inactivity_action_at' => null,
                        'inactivity_action' => null,
                        'inactivity_no_email' => 0,
                    ]);
                    DB::update(prefixTable('users'), $activityUpdate, 'id = %i', $userId);
                    if ($hasApiActivityBackfill === true) {
                        $apiActivityBackfilled++;
                    }
                    $reset++;
                    continue;
                }
                if (count($activityUpdate) > 0) {
                    // Reaching here with a non-empty update means the only change is the
                    // API-activity backfill (last_connexion); any other update path above
                    // has already continued the loop.
                    DB::update(prefixTable('users'), $activityUpdate, 'id = %i', $userId);
                    // In this (non-reset) path $activityUpdate is only ever populated by
                    // the API-activity backfill above, so reaching here means the row was
                    // backfilled — count it unconditionally.
                    $apiActivityBackfilled++;
                }

                // Apply due action
                if ($actionAt > 0 && $actionAt <= $now) {
                    $toApply = $storedAction !== '' ? $storedAction : $defaultAction;
                    $this->applyInactivityAction($userId, $toApply, $now);

                    if ($toApply === 'disable') $actionDisable++;
                    if ($toApply === 'soft_delete') $actionSoftDelete++;
                    if ($toApply === 'hard_delete') { $actionHardDelete++; $purged++; }

                    continue;
                }

                // Warn if threshold reached and not warned yet
                if ($warnedAt <= 0 && $lastActivityTs > 0 && $lastActivityTs <= $warnCutoff) {
                    $email = trim(strval($u['email'] ?? ''));
                    $noEmail = 0;

                    if ($email === '') {
                        $noEmail = 1;
                        $warnedNoEmail++;
                    } else {
                        $userLang = trim(strval($u['user_language'] ?? ''));
                        if ($userLang === '' || $userLang === '0') $userLang = 'english';
                        $langUser = new Language($userLang);

                        $receiverName = trim(strval($u['name'] ?? '') . ' ' . strval($u['lastname'] ?? ''));
                        $firstName = trim(strval($u['name'] ?? ''));
                        if ($firstName === '') {
                            $firstName = trim(strval($u['lastname'] ?? ''));
                        }
                        if ($firstName === '') {
                            $firstName = strval($u['login'] ?? '');
                        }
                        if ($receiverName === '') $receiverName = strval($u['login'] ?? '');

                        $subject = (string)$langUser->get('inactive_users_mgmt_email_subject');
                        $bodyTpl = (string)$langUser->get('inactive_users_mgmt_email_body');
                        $actionLabel = (string)$langUser->get('inactive_users_mgmt_action_' . $defaultAction);

                        $tpUrl = (string)($this->settings['cpassman_url'] ?? '');
                        $body = str_replace(
                            ['#login#', '#firstname#', '#lastname#', '#inactivity_days#', '#grace_days#', '#action#', '#url#'],
                            [strval($u['login'] ?? ''), $firstName, $firstName, (string)$inactivityDays, (string)$graceDays, $actionLabel, $tpUrl],
                            $bodyTpl
                        );

                        prepareSendingEmail($subject, $body, $email, $receiverName);
                    }

                    $actionAtNew = $now + ($graceDays * 86400);

                    DB::update(prefixTable('users'), [
                        'inactivity_warned_at' => (string)$now,
                        'inactivity_action_at' => (string)$actionAtNew,
                        'inactivity_action' => $defaultAction,
                        'inactivity_no_email' => $noEmail,
                    ], 'id = %i', $userId);

                    $warned++;
                }
            } catch (Throwable $e) {
                $errors++;
                if (LOG_TASKS === true) $this->logger->log('inactive_users_housekeeping user_id=' . $userId . ' error: ' . $e->getMessage(), 'ERROR');
            }
        }

        $details = [
            'checked' => count($users),
            'warned' => $warned,
            'warned_no_email' => $warnedNoEmail,
            'action_disable' => $actionDisable,
            'action_soft_delete' => $actionSoftDelete,
            'action_hard_delete' => $actionHardDelete,
            'purged' => $purged,
            'errors' => $errors,
            'reset' => $reset,
            'api_activity_backfilled' => $apiActivityBackfilled,
            'inactivity_days' => $inactivityDays,
            'grace_days' => $graceDays,
            'action' => $defaultAction,
        ];

        $msgKey = $errors > 0 ? 'inactive_users_mgmt_msg_task_completed_with_errors' : 'inactive_users_mgmt_msg_task_completed';
        $this->updateInactiveUsersMgmtState('completed', $msgKey, $details);
    }

    /**
     * Create in-app password-expiry notifications for every active local
     * account, including administrators. External identities and internal
     * TeamPass service accounts are deliberately excluded.
     */
    private function handleLocalPasswordExpiryNotifications(): void
    {
        $notificationCenterEnabled = (int) ($this->settings['notification_center_enabled'] ?? 0);
        $passwordLifetimeDays = (int) ($this->settings['pw_life_duration'] ?? 0);
        if ($notificationCenterEnabled !== 1 || $passwordLifetimeDays <= 0) {
            return;
        }

        // Accounts without a password-change timestamp have no computable cycle:
        // filter them in SQL rather than loading and skipping them one by one.
        $excludedIds = teampassGetSystemAccountIds();
        $sql = 'SELECT id, last_pw_change
            FROM ' . prefixTable('users') . '
            WHERE auth_type = %s
            AND disabled = 0
            AND last_pw_change IS NOT NULL
            AND last_pw_change > 0
            AND (deleted_at IS NULL OR deleted_at = "" OR deleted_at = 0)';
        if (count($excludedIds) > 0) {
            $sql .= ' AND id NOT IN %li';
            $users = DB::query($sql, 'local', $excludedIds);
        } else {
            $users = DB::query($sql, 'local');
        }

        $today = mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('y'));
        foreach ($users as $user) {
            $lastPasswordChange = (int) ($user['last_pw_change'] ?? 0);
            if ($lastPasswordChange <= 0) {
                continue;
            }

            $elapsedDays = (int) round(($today - $lastPasswordChange) / TP_ONE_DAY_SECONDS);
            tpNotifyLocalPasswordExpiry(
                (int) ($user['id'] ?? 0),
                'local',
                $lastPasswordChange,
                $passwordLifetimeDays,
                $passwordLifetimeDays - $elapsedDays
            );
        }
    }

    /**
     * Fan out a knowledge-base publication notification to every eligible
     * recipient. Queued by tpQueueKnowledgeBasePublicationNotification() so the
     * article save request never carries the whole user base.
     *
     * @param array $taskData Task arguments: kb_id, label, author_id
     */
    private function handleKbPublicationNotifications(array $taskData): void
    {
        $kbId = (int) ($taskData['kb_id'] ?? 0);
        if ($kbId <= 0) {
            return;
        }

        tpNotifyKnowledgeBasePublication(
            $kbId,
            (string) ($taskData['label'] ?? ''),
            (int) ($taskData['author_id'] ?? 0)
        );
    }

    private function updateInactiveUsersMgmtState(string $status, string $messageKey, array $details = []): void
    {
        $this->upsertMiscSetting('inactive_users_mgmt_last_status', $status);
        $this->upsertMiscSetting('inactive_users_mgmt_last_message', $messageKey);
        $this->upsertMiscSetting('inactive_users_mgmt_last_details', json_encode($details, JSON_UNESCAPED_SLASHES));
        if (in_array($status, ['completed', 'failed'], true)) {
            $this->upsertMiscSetting('inactive_users_mgmt_last_completed_at', (string)time());
        }
    }

    private function parseUserTs(mixed $value): int
    {
        if ($value === null) return 0;
        $v = trim(strval($value));
        if ($v === '' || $v === '0') return 0;

        if (preg_match('/^[0-9]{13}$/', $v)) return (int) floor(((int)$v) / 1000);
        if (preg_match('/^[0-9]{1,10}$/', $v)) return (int) $v;

        $ts = strtotime($v);
        return $ts !== false ? (int)$ts : 0;
    }

    private function getApiFunctionalActivityByUser(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn ($id): bool => $id > 0)));
        if (count($userIds) === 0) {
            return [];
        }

        try {
            $rows = DB::query(
                'SELECT id_user, MAX(date) AS last_api_activity
                FROM ' . prefixTable('log_items') . '
                WHERE id_user IN %li
                AND action IN %ls
                AND raison LIKE %ss
                GROUP BY id_user',
                $userIds,
                teampassApiFunctionalActivityActions(),
                'tp_src=api'
            );
        } catch (Throwable $e) {
            if (LOG_TASKS === true) $this->logger->log('inactive_users_housekeeping api activity lookup error: ' . $e->getMessage(), 'ERROR');
            return [];
        }

        $activity = [];
        foreach ($rows as $row) {
            $userId = (int) ($row['id_user'] ?? 0);
            $timestamp = (int) ($row['last_api_activity'] ?? 0);
            if ($userId > 0 && $timestamp > 0) {
                $activity[$userId] = $timestamp;
            }
        }

        return $activity;
    }

    private function applyInactivityAction(int $userId, string $action, int $now): void
    {
        if ($action === 'disable') {
            DB::update(prefixTable('users'), [
                'disabled' => 1,
                'inactivity_action_at' => null,
                'inactivity_action' => null,
            ], 'id = %i', $userId);
            return;
        }

        if ($action === 'soft_delete' || $action === 'hard_delete') {
            $this->softDeleteUserForInactivity($userId, $now);

            if ($action === 'hard_delete') {
                $res = tpPurgeDeletedUserById($userId, (string) ($this->settings['path_to_upload_folder'] ?? ''));
                if (!empty($res['error'])) {
                    throw new Exception('purge_failed');
                }
            }
        }
    }

    private function softDeleteUserForInactivity(int $userId, int $timestamp): void
    {
        $data_user = DB::queryFirstRow(
            'SELECT id, login FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
        if (empty($data_user) || empty($data_user['login'])) {
            throw new Exception('user_not_found');
        }

        $deletedSuffix = '_deleted_' . $timestamp;

        DB::update(prefixTable('users'), [
            'login' => strval($data_user['login']) . $deletedSuffix,
            'deleted_at' => (string)$timestamp,
            'disabled' => 1,
            'special' => 'none',
            'inactivity_action_at' => null,
            'inactivity_action' => null,
        ], 'id = %i', $userId);
    }


    /**
     * Mark the task as completed in the database.
     * This method updates the task status to 'completed' and sets the finished_at timestamp.
     * 
     * @return void
     */
    private function updateSchedulerState(string $status, string $message): void
    {
        $this->upsertMiscSetting('bck_scheduled_last_status', $status);
        $this->upsertMiscSetting('bck_scheduled_last_message', mb_substr($message, 0, 500));
        $this->upsertMiscSetting('bck_scheduled_last_completed_at', (string)time());
    }

    /**
     * Persist the current externalized backup status and message.
     *
     * @return void
     */
    private function updateExternalizedState(string $status, string $message): void
    {
        $this->upsertMiscSetting('bck_externalized_last_status', $status);
        $this->upsertMiscSetting('bck_externalized_last_message', mb_substr($message, 0, 500));
        if (in_array($status, ['completed', 'failed'], true)) {
            $this->upsertMiscSetting('bck_externalized_last_completed_at', (string)time());
        }
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return (string)$bytes . ' B';
        }

        $units = ['KB', 'MB', 'GB', 'TB', 'PB'];
        $i = 0;
        $value = (float)$bytes / 1024.0;
        while ($value >= 1024.0 && $i < count($units) - 1) {
            $value /= 1024.0;
            $i++;
        }
        return number_format($value, 1, '.', '') . ' ' . $units[$i];
    }

    /**
     * Escape a value for safe inclusion in an HTML backup report email.
     *
     * @return string
     */
    private function escapeEmailValue(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildScheduledReportContextFromTaskData(): array
    {
        return [
            'file' => (string)($this->taskData['scheduled_backup_file'] ?? $this->taskData['backup_file'] ?? ''),
            'size_bytes' => (int)($this->taskData['scheduled_backup_size_bytes'] ?? $this->taskData['backup_size_bytes'] ?? 0),
            'output_dir' => (string)($this->taskData['scheduled_backup_output_dir'] ?? $this->taskData['output_dir'] ?? ''),
            'retention_days' => (int)($this->taskData['scheduled_backup_retention_days'] ?? $this->getMiscSetting('bck_scheduled_retention_days', '30')),
            'purge_deleted' => (int)($this->taskData['scheduled_backup_purge_deleted'] ?? $this->getMiscSetting('bck_scheduled_last_purge_deleted', '0')),
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function buildExternalizedReportContext(string $status, string $message, array $overrides = []): array
    {
        $context = [
            'status' => $status,
            'message' => $message,
            'file' => (string)($this->taskData['backup_file'] ?? ''),
            'size_bytes' => (int)($this->taskData['backup_size_bytes'] ?? 0),
            'destination_type' => (string)($this->taskData['destination_type'] ?? $this->getMiscSetting('bck_externalized_destination_type', '')),
            'target' => (string)($this->taskData['output_dir'] ?? $this->getMiscSetting('bck_externalized_target_dir', '')),
            'retention_days' => (int)$this->getMiscSetting('bck_externalized_retention_days', '30'),
            'retention_count' => (int)$this->getMiscSetting('bck_externalized_retention_count', '10'),
            'purge_deleted' => (int)$this->getMiscSetting('bck_externalized_last_purge_deleted', '0'),
            'retry_attempt' => (int)($this->taskData['retry_attempt'] ?? 0),
            'retry_attempts' => (int)($this->taskData['retry_attempts'] ?? 0),
        ];

        return array_merge($context, $overrides);
    }

    /** Translate the report labels for display only. Task state and delivery rules use the original codes. */
    private function backupReportStatusLabel(Language $lang, string $status): string
    {
        return match ($status) {
            'completed', 'failed' => (string) $lang->get($status),
            default => $status,
        };
    }

    /**
     * Build the HTML block describing the externalized backup step for the report email.
     *
     * @param array<string, mixed> $externalizedReport
     * @return string
     */
    private function buildExternalizedReportEmailBlock(Language $lang, array $externalizedReport): string
    {
        if (empty($externalizedReport)) {
            return '';
        }

        $template = (string)$lang->get('email_body_scheduled_backup_externalized_report');
        if ($template === '' || $template === 'email_body_scheduled_backup_externalized_report') {
            $template = '<br><br><b>Externalized backup</b><br><b>Status</b>: #tp_externalized_status#<br><b>Message</b>: #tp_externalized_message#<br><b>Destination</b>: #tp_externalized_destination#<br><b>Target</b>: #tp_externalized_target#<br><b>Backup file</b>: #tp_externalized_file#<br><b>Size</b>: #tp_externalized_size#<br><b>Retention</b>: #tp_externalized_retention_days# day(s), max #tp_externalized_retention_count# file(s)<br><b>Files deleted on last purge</b>: #tp_externalized_purge_deleted#<br><b>Retry</b>: #tp_externalized_retry#';
        }

        $retryAttempt = (int)($externalizedReport['retry_attempt'] ?? 0);
        $retryAttempts = (int)($externalizedReport['retry_attempts'] ?? 0);
        $retry = ($retryAttempt > 0 && $retryAttempts > 0)
            ? $retryAttempt . '/' . $retryAttempts
            : '-';
        $target = (string)($externalizedReport['target'] ?? '');
        $file = (string)($externalizedReport['file'] ?? '');

        return str_replace(
            [
                '#tp_externalized_status#',
                '#tp_externalized_message#',
                '#tp_externalized_destination#',
                '#tp_externalized_target#',
                '#tp_externalized_file#',
                '#tp_externalized_size#',
                '#tp_externalized_retention_days#',
                '#tp_externalized_retention_count#',
                '#tp_externalized_purge_deleted#',
                '#tp_externalized_retry#',
            ],
            [
                $this->escapeEmailValue($this->backupReportStatusLabel($lang, (string) ($externalizedReport['status'] ?? ''))),
                $this->escapeEmailValue((string)($externalizedReport['message'] ?? '')),
                $this->escapeEmailValue((string)($externalizedReport['destination_type'] ?? '')),
                $this->escapeEmailValue($target !== '' ? $target : '-'),
                $this->escapeEmailValue($file !== '' ? $file : '-'),
                $this->escapeEmailValue($this->formatBytes((int)($externalizedReport['size_bytes'] ?? 0))),
                $this->escapeEmailValue((string)((int)($externalizedReport['retention_days'] ?? 0))),
                $this->escapeEmailValue((string)((int)($externalizedReport['retention_count'] ?? 0))),
                $this->escapeEmailValue((string)((int)($externalizedReport['purge_deleted'] ?? 0))),
                $this->escapeEmailValue($retry),
            ],
            $template
        );
    }

    /**
     * Queue the consolidated scheduled (and externalized) backup report email.
     *
     * @param array<string, mixed> $externalizedReport
     * @param array<string, mixed> $scheduledReport
     * @return void
     */
    private function queueScheduledBackupReportEmail(string $status, string $message, array $externalizedReport = [], array $scheduledReport = []): void
    {
        $enabled = (int)$this->getMiscSetting('bck_scheduled_email_report_enabled', '0');
        if ($enabled !== 1) {
            return;
        }

        $onlyFailures = (int)$this->getMiscSetting('bck_scheduled_email_report_only_failures', '0');
        if ($onlyFailures === 1 && $status !== 'failed') {
            return;
        }

        // The internal TP account is an administrator with a non-empty placeholder email.
        $excludedIds = teampassGetSystemAccountIds();
        $sql = 'SELECT login, email, user_language FROM ' . prefixTable('users') . "
                WHERE admin = %i AND disabled = %i AND email != ''
                AND (deleted_at IS NULL OR deleted_at IN ('', '0'))";
        $admins = count($excludedIds) > 0
            ? DB::query($sql . ' AND id NOT IN %li', 1, 0, $excludedIds)
            : DB::query($sql, 1, 0);

        if (empty($admins)) {
            return;
        }

        if (empty($scheduledReport)) {
            $scheduledReport = $this->buildScheduledReportContextFromTaskData();
        }

        $backupFile = (string)($scheduledReport['file'] ?? '');
        $sizeBytes = (int)($scheduledReport['size_bytes'] ?? 0);
        $outputDir = (string)($scheduledReport['output_dir'] ?? '');
        $retentionDays = (int)($scheduledReport['retention_days'] ?? $this->getMiscSetting('bck_scheduled_retention_days', '30'));
        $purgeDeleted = (int)($scheduledReport['purge_deleted'] ?? $this->getMiscSetting('bck_scheduled_last_purge_deleted', '0'));

        $dt = date('Y-m-d H:i:s');

        foreach ($admins as $a) {
            $email = strval($a['email'] ?? '');
            if ($email === '') {
                continue;
            }

            $ul = strval($a['user_language'] ?? 'english');
            if ($ul === '' || $ul === '0') {
                $ul = 'english';
            }

            $lang = new Language($ul);

            $subjectTpl = (string)$lang->get('email_subject_scheduled_backup_report');
            if ($subjectTpl === '') {
                $subjectTpl = 'Scheduled backup report: #tp_status#';
            }
            $bodyTpl = (string)$lang->get('email_body_scheduled_backup_report');
            if ($bodyTpl === '') {
                $bodyTpl = 'Hello,<br><br>Status: #tp_status#<br>Message: #tp_message#<br><br>';
            }
            $externalizedBlock = $this->buildExternalizedReportEmailBlock($lang, $externalizedReport);
            if ($externalizedBlock !== '' && str_contains($bodyTpl, '#tp_externalized_report#') === false) {
                if (str_contains($bodyTpl, '#tp_purge_deleted#') === true) {
                    $bodyTpl = str_replace('#tp_purge_deleted#', '#tp_purge_deleted##tp_externalized_report#', $bodyTpl);
                } else {
                    $bodyTpl .= '#tp_externalized_report#';
                }
            }

            $statusLabel = $this->backupReportStatusLabel($lang, $status);
            $subject = str_replace('#tp_status#', $statusLabel, $subjectTpl);

            $body = str_replace(
                ['#tp_status#', '#tp_datetime#', '#tp_message#', '#tp_file#', '#tp_size#', '#tp_output_dir#', '#tp_retention_days#', '#tp_purge_deleted#', '#tp_externalized_report#'],
                [
                    $this->escapeEmailValue($statusLabel),
                    $this->escapeEmailValue((string)$dt),
                    $this->escapeEmailValue((string)$message),
                    $this->escapeEmailValue((string)$backupFile),
                    $this->escapeEmailValue($this->formatBytes($sizeBytes)),
                    $this->escapeEmailValue((string)$outputDir),
                    $this->escapeEmailValue((string)$retentionDays),
                    $this->escapeEmailValue((string)$purgeDeleted),
                    $externalizedBlock,
                ],
                $bodyTpl
            );

            $receiverName = strval($a['login'] ?? $lang->get('administrator'));
            prepareSendingEmail($subject, $body, $email, $receiverName);
        }
    }


    private function upsertMiscSetting(string $key, string $value): void
    {
        $table = prefixTable('misc');

        $exists = intval(DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE type = %s AND intitule = %s',
            'settings',
            $key
        ));

        if ($exists > 0) {
            DB::update($table, ['valeur' => $value], 'type = %s AND intitule = %s', 'settings', $key);
        } else {
            DB::insert($table, ['type' => 'settings', 'intitule' => $key, 'valeur' => $value]);
        }
    }

    private function getMiscSetting(string $key, string $default = ''): string
    {
        $table = prefixTable('misc');

        $val = DB::queryFirstField(
            'SELECT valeur FROM ' . $table . ' WHERE type = %s AND intitule = %s LIMIT 1',
            'settings',
            $key
        );

        if ($val === null || $val === false || $val === '') {
            return $default;
        }

        return strval($val);
    }

    /**
     * Decrypt an externalized destination secret stored in settings; '' when unset or invalid.
     *
     * @return string
     */
    private function decryptExternalizedSecretSetting(string $key): string
    {
        $stored = $this->getMiscSetting($key, '');
        if ($stored === '') {
            return '';
        }

        try {
            $decrypted = cryption($stored, '', 'decrypt', $this->settings);
            if (($decrypted['error'] ?? false) === false && isset($decrypted['string'])) {
                return (string) $decrypted['string'];
            }
        } catch (Throwable) {
            return '';
        }

        return '';
    }

    /**
     * Return the stored SFTP destination configuration with its secrets decrypted.
     *
     * @return array<string, mixed>
     */
    private function getExternalizedSftpConfig(): array
    {
        $password = $this->decryptExternalizedSecretSetting('bck_externalized_sftp_password');
        $privateKey = $this->decryptExternalizedSecretSetting('bck_externalized_sftp_private_key');
        $privateKeyPassphrase = $this->decryptExternalizedSecretSetting('bck_externalized_sftp_private_key_passphrase');
        $authType = $this->getMiscSetting('bck_externalized_sftp_auth_type', 'password');
        if ($authType !== 'private_key') {
            $authType = 'password';
        }

        return [
            'host' => $this->getMiscSetting('bck_externalized_sftp_host', ''),
            'host_key_sha256' => $this->getMiscSetting('bck_externalized_sftp_host_key_sha256', ''),
            'port' => max(1, min(65535, (int) $this->getMiscSetting('bck_externalized_sftp_port', '22'))),
            'username' => $this->getMiscSetting('bck_externalized_sftp_username', ''),
            'auth_type' => $authType,
            'password' => $password,
            'private_key' => $privateKey,
            'private_key_passphrase' => $privateKeyPassphrase,
            'password_available' => $password !== '' || $this->getMiscSetting('bck_externalized_sftp_password', '') !== '',
            'private_key_available' => $privateKey !== '' || $this->getMiscSetting('bck_externalized_sftp_private_key', '') !== '',
            'private_key_passphrase_available' => $privateKeyPassphrase !== '' || $this->getMiscSetting('bck_externalized_sftp_private_key_passphrase', '') !== '',
        ];
    }

    /**
     * Return the stored WebDAV destination configuration with its password decrypted.
     *
     * @return array<string, mixed>
     */
    private function getExternalizedWebdavConfig(): array
    {
        $password = $this->decryptExternalizedSecretSetting('bck_externalized_webdav_password');

        return [
            'url' => $this->getMiscSetting('bck_externalized_webdav_url', ''),
            'allow_http' => (int) $this->getMiscSetting('bck_externalized_allow_http', '0') === 1 ? 1 : 0,
            'username' => $this->getMiscSetting('bck_externalized_webdav_username', ''),
            'password' => $password,
            'password_available' => $password !== '' || $this->getMiscSetting('bck_externalized_webdav_password', '') !== '',
        ];
    }

    /**
     * Return the stored S3 destination configuration with its secret key decrypted.
     *
     * @return array<string, mixed>
     */
    private function getExternalizedS3Config(): array
    {
        $secretKey = $this->decryptExternalizedSecretSetting('bck_externalized_s3_secret_key');

        return [
            'endpoint' => $this->getMiscSetting('bck_externalized_s3_endpoint', ''),
            'allow_http' => (int) $this->getMiscSetting('bck_externalized_allow_http', '0') === 1 ? 1 : 0,
            'region' => $this->getMiscSetting('bck_externalized_s3_region', 'us-east-1'),
            'bucket' => $this->getMiscSetting('bck_externalized_s3_bucket', ''),
            'access_key' => $this->getMiscSetting('bck_externalized_s3_access_key', ''),
            'secret_key' => $secretKey,
            'secret_key_available' => $secretKey !== '' || $this->getMiscSetting('bck_externalized_s3_secret_key', '') !== '',
            'path_style' => ((int) $this->getMiscSetting('bck_externalized_s3_path_style', '1') === 1) ? 1 : 0,
        ];
    }

    /**
     * Return the stored configuration for the given externalized destination type.
     *
     * @return array<string, mixed>
     */
    private function getExternalizedDestinationConfig(string $destinationType): array
    {
        if ($destinationType === 'sftp') {
            return $this->getExternalizedSftpConfig();
        }

        if ($destinationType === 'webdav') {
            return $this->getExternalizedWebdavConfig();
        }

        if ($destinationType === 's3') {
            return $this->getExternalizedS3Config();
        }

        return [];
    }

    private function purgeOldScheduledBackups(string $dir, int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0; // 0 => désactivé
        }

        if (!is_dir($dir)) {
            return 0;
        }

        $cutoff = time() - ($retentionDays * 86400);
        $deleted = 0;

        $paths = array_merge(
            glob(rtrim($dir, '/') . '/scheduled-*.sql') ?: [],
            glob(rtrim($dir, '/') . '/scheduled-*.' . tpBackupGetPackageExtension()) ?: []
        );

        // The last backup proven restorable outlives the retention: better an old
        // backup that restores than only recent ones nobody could verify.
        require_once __DIR__ . '/../sources/backup_verification_logic.php';
        $known = [];
        $schemaLevel = tpGetSchemaLevel();
        foreach ($paths as $file) {
            if (is_file($file)) {
                $mtime = (int) @filemtime($file);
                $known[$file] = [
                    'mtime' => $mtime,
                    'verified' => tpBackupVerificationState(tpReadBackupMetadata($file), (int) @filesize($file), $mtime, $schemaLevel)['state'] === 'ok',
                ];
            }
        }
        $kept = tpBackupVerificationKeptFile($known);

        foreach ($paths as $file) {
            if (!is_file($file) || $file === $kept) {
                continue;
            }

            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                if (!@unlink($file)) {
                    throw new RuntimeException('The backup was created, but scheduled retention could not delete an expired archive.');
                }
                $deleted++;
                if (file_exists($file . '.meta.json') && !@unlink($file . '.meta.json')) {
                    throw new RuntimeException('The backup was created, but scheduled retention could not delete expired metadata.');
                }
            }
        }

        return $deleted;
    }

    /**
     * Apply retention to externalized backups (by age and count); return the number of files deleted.
     *
     * @param array<string, mixed> $destinationConfig
     * @return int
     */
    private function purgeOldExternalizedBackups(string $dir, int $retentionDays, int $retentionCount, string $destinationType = 'local_directory', array $destinationConfig = []): int
    {
        $purge = tpBackupPurgeExternalizedBackups($destinationType, $dir, $retentionDays, $retentionCount, $this->settings, $destinationConfig);
        if ($purge['success'] === true) {
            return (int) $purge['deleted'];
        }

        if (LOG_TASKS === true) {
            $this->logger->log(
                'externalized_backup: retention skipped for destination_type=' . $destinationType . ' reason=' . (string) $purge['reason'],
                'WARNING'
            );
        }

        throw new RuntimeException('The backup was created, but externalized retention failed: ' . (string) $purge['reason']);
    }

    /**
     * Emit a WebSocket event for item encryption tasks (new_item, item_copy, item_update_create_keys).
     * No-op for other task types or when no valid author is found.
     */
    private function emitItemEncryptionEvent(string $status): void
    {
        if (!in_array($this->processType, ['new_item', 'item_copy', 'item_update_create_keys'], true)) {
            return;
        }

        $authorId = (int) ($this->taskData['author'] ?? 0);
        if ($authorId <= 0) {
            return;
        }

        // Resolve the item label (stored in cleartext) so the inbox can name it.
        $itemId = (int) ($this->taskData['item_id'] ?? 0);
        $itemLabel = '';
        if ($itemId > 0) {
            $itemRow = DB::queryFirstRow(
                'SELECT label FROM ' . prefixTable('items') . ' WHERE id = %i',
                $itemId
            );
            $itemLabel = (string) ($itemRow['label'] ?? '');
        }

        $messages = [
            'completed' => 'Item encryption keys generated successfully',
            'failed'    => 'Failed to generate item encryption keys',
        ];

        emitWebSocketEvent(
            'task_completed',
            'user',
            $authorId,
            [
                'task_id'      => $this->taskId,
                'task_type'    => 'Item encryption',
                'status'       => $status,
                'message'      => $messages[$status] ?? '',
                'item_id'      => $itemId,
                'item_label'   => $itemLabel,
                'process_type' => $this->processType,
            ]
        );
    }

    /**
     * Build the anonymized arguments JSON string to store on task completion.
     * Sensitive data (passwords, keys) is intentionally excluded.
     */
    private function buildCompletionArguments(): string
    {
        if (in_array($this->processType, ['send_email', 'secure_send_email'], true)) {
            return (string) json_encode([
                // Recipients were captured after opening the envelope; never reopen it for logging.
                'accepted' => true,
            ] + $this->emailTaskRecipients);
        }

        if ($this->processType === 'create_user_keys' || $this->processType === 'migrate_user_personal_items') {
            return (string) json_encode([
                'user_id' => $this->taskData['new_user_id'],
            ]);
        }

        if ($this->processType === 'item_update_create_keys') {
            return (string) json_encode([
                'item_id' => $this->taskData['item_id'],
                'author'  => $this->taskData['author'],
            ]);
        }

        if ($this->processType === 'backup_verify') {
            return (string) json_encode([
                'file' => basename((string) ($this->taskData['file'] ?? '')),
                'source' => (string) ($this->taskData['source'] ?? ''),
                'verification' => (string) ($this->taskData['verification'] ?? ''),
                'reason' => (string) ($this->taskData['verification_reason'] ?? ''),
            ]);
        }

        if ($this->processType === 'database_backup' || $this->processType === 'externalized_backup') {
            $payload = [
                'file'       => $this->taskData['backup_file'] ?? '',
                'size_bytes' => $this->taskData['backup_size_bytes'] ?? 0,
                'encrypted'  => $this->taskData['backup_encrypted'] ?? false,
                'format'     => $this->taskData['backup_format'] ?? '',
                'include_documents' => $this->taskData['include_documents'] ?? false,
            ];

            if ($this->processType === 'externalized_backup') {
                $payload['destination_type'] = $this->taskData['destination_type'] ?? '';
                $payload['retry_attempt'] = $this->taskData['retry_attempt'] ?? 1;
                $payload['retry_attempts'] = $this->taskData['retry_attempts'] ?? 1;
            }

            return (string) json_encode($payload);
        }

        return '';
    }

    /**
     * Update the status of the current task (LAPR & interactive tasks).
     * Vocabulary aligned with the handler: 'new' | 'in_progress' | 'completed' | 'failed'.
     *
     * @param string $status New status value
     * @return void
     */
    private function updateTaskStatus(string $status): void {
        DB::update(
            prefixTable('background_tasks'),
            [
                'status' => $status,
                'updated_at' => time(),
            ],
            'increment_id = %i',
            $this->taskId
        );
    }

    /**
     * Store a structured result for the current task in the `output` column,
     * where interactive AJAX pollers (e.g. LAPR test_status) read it back.
     * Secrets must never be part of $result.
     *
     * @param array $result Result payload (JSON-encoded)
     * @return void
     */
    private function updateTaskResult(array $result): void {
        DB::update(
            prefixTable('background_tasks'),
            [
                'output' => json_encode($result, JSON_UNESCAPED_SLASHES),
                'updated_at' => time(),
            ],
            'increment_id = %i',
            $this->taskId
        );
    }

    /**
     * Record the current progress step of the task inside the `output` JSON
     * (merged with any existing content) so pollers can display progress.
     *
     * @param string $step Step identifier
     * @return void
     */
    private function updateTaskStep(string $step): void {
        $current = DB::queryFirstField(
            'SELECT output FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i',
            $this->taskId
        );
        $payload = is_string($current) ? (json_decode($current, true) ?: []) : [];
        $payload['step'] = $step;

        $this->updateTaskResult($payload);
    }

    private function completeTask(): void {
        // Prepare data for updating the task status
        $updateData = [
            'is_in_progress' => -1,
            'finished_at' => time(),
            'status' => 'completed',
            'error_message' => null,   // <-- on efface toute erreur précédente
        ];

        // Anonymize arguments for storage
        $arguments = $this->buildCompletionArguments();

        if (LOG_TASKS=== true) $this->logger->log('Completed task: ' . $this->taskId . ' (' . $this->processType . ')', 'DEBUG');

        // Add 'arguments' only if not empty
        if (!empty($arguments)) {
            $updateData['arguments'] = $arguments;
        }

        if ($this->processType === 'secure_send_email') {
            secureSendEmailFinishTask($this->taskId, 'accepted', $updateData, $this->settings);
        } else {
            DB::update(prefixTable('background_tasks'), $updateData, 'increment_id = %i', $this->taskId);
        }

        // Notify target user for task types not covered by emitItemEncryptionEvent()
        if ($this->processType === 'create_user_keys') {
            $targetUserId = (int) ($this->taskData['new_user_id'] ?? 0);
            if ($targetUserId > 0) {
                // user_keys_ready triggers a page reload so the user can access encrypted content
                emitWebSocketEvent('user_keys_ready', 'user', $targetUserId, [
                    'task_id'   => $this->taskId,
                    'task_type' => $this->processType,
                    'status'    => 'completed',
                ]);
            }
        } elseif ($this->processType === 'migrate_user_personal_items') {
            $targetUserId = (int) ($this->taskData['new_user_id'] ?? 0);
            if ($targetUserId > 0) {
                emitTaskProgress(
                    $targetUserId,
                    (string) $this->taskId,
                    $this->processType,
                    1,
                    1,
                    'completed',
                    'Personal items migration completed'
                );
            }
        }

        if (LOG_TASKS=== true) $this->logger->log('Finishing task: ' . $this->taskId, 'DEBUG');
    }

    /**
     * Handle task failure by updating the task status in the database.
     * This method sets the task status to 'failed', updates the finished_at timestamp,
     * and logs the error message.
     * 
     * @param Exception $e The exception that occurred during task processing.
     * @return void
     */
    private function handleTaskFailure(Throwable $e): void {
        if (in_array($this->processType, ['send_email', 'secure_send_email'], true) && $e instanceof \TeampassClasses\EmailService\EmailTransportException) {
            $attempts = (int) DB::queryFirstField('SELECT email_attempts FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i', $this->taskId);
            $retryAt = emailQueueRetryAt($e->result, $attempts, time());
            if ($retryAt !== null) {
                $where = $this->processType === 'secure_send_email'
                    ? "increment_id = %i AND status = 'in_progress'"
                    : 'increment_id = %i';
                DB::update(prefixTable('background_tasks'), [
                    'is_in_progress' => 0, 'status' => 'queued', 'finished_at' => null, 'process_id' => null,
                    'updated_at' => time(), 'next_attempt_at' => $retryAt,
                    'error_message' => 'Email delivery deferred: ' . $e->result->errorCode . '.',
                ], $where, $this->taskId);
                $this->logger->log('Email task ' . $this->taskId . ' deferred: ' . $e->result->errorCode, 'WARNING');
                return;
            }
        }
        $errorMessage = $e->getMessage();
        // Keep only the trait's fixed diagnostics; transport exceptions may echo secrets.
        if (in_array($this->processType, ['send_email', 'secure_send_email'], true) && !in_array($errorMessage, [
            'Email delivery failed.',
            'Email credential could not be decrypted.',
            'Secure Send is no longer available; email was not submitted.',
        ], true)) {
            $errorMessage = 'Email delivery failed.';
        }
        if (in_array($this->processType, ['send_email', 'secure_send_email'], true) && $e instanceof \TeampassClasses\EmailService\EmailTransportException) {
            $errorMessage = 'Email delivery ' . ($e->result->indeterminate ? 'indeterminate' : 'failed') . ': ' . $e->result->errorCode . '.';
        }
        $updateData = [
            'is_in_progress' => -1,
            'finished_at' => time(),
            'status' => 'failed',
            'error_message' => $errorMessage,
        ];
        if (in_array($this->processType, ['send_email', 'secure_send_email'], true)) {
            // Drop terminal payloads without claiming provider acceptance for an ambiguous send.
            $updateData['arguments'] = (string) json_encode(['failed' => true] + $this->emailTaskRecipients);
        }
        if ($this->processType === 'secure_send_email') {
            $outcome = match (true) {
                $e instanceof \TeampassClasses\EmailService\EmailTransportException => $e->result->indeterminate ? 'indeterminate' : 'failed',
                $this->secureSendSubmissionStarted => 'indeterminate',
                default => 'not_submitted',
            };
            secureSendEmailFinishTask($this->taskId, $outcome, $updateData, $this->settings);
        } else {
            DB::update(prefixTable('background_tasks'), $updateData, 'increment_id = %i', $this->taskId);
        }
        $this->logger->log('Task failure: ' . $errorMessage, 'ERROR');

        $this->emitItemEncryptionEvent('failed');

        // If a scheduled backup failed, update scheduler state and optionally send email report (via background tasks)
        if ($this->processType === 'database_backup' && (string)($this->taskData['source'] ?? '') === 'scheduler') {
            try {
                $this->updateSchedulerState('failed', $e->getMessage());
                $this->queueScheduledBackupReportEmail('failed', $e->getMessage());
            } catch (Throwable) {
                // best effort only
            }
            tpNotifyBackupFailure($this->taskId, 'scheduled', $e->getMessage());
        }

        if ($this->processType === 'externalized_backup') {
            try {
                $this->updateExternalizedState('failed', $e->getMessage());
                if (
                    (string)($this->taskData['source'] ?? '') === 'scheduled_post_backup'
                    && empty($this->taskData['scheduled_post_backup_report_sent'])
                ) {
                    $scheduledFile = (string)($this->taskData['scheduled_backup_file'] ?? '');
                    $this->queueScheduledBackupReportEmail(
                        'failed',
                        'Backup created: ' . $scheduledFile . '. Externalized backup failed: ' . $e->getMessage(),
                        $this->buildExternalizedReportContext('failed', $e->getMessage()),
                        $this->buildScheduledReportContextFromTaskData()
                    );
                    $this->taskData['scheduled_post_backup_report_sent'] = true;
                }
            } catch (Throwable) {
                // best effort only
            }
            tpNotifyBackupFailure($this->taskId, 'externalized', $e->getMessage());
        }
    }

    /**
     * Handle subtasks for the current task.
     * This method retrieves all subtasks related to the current task and processes them.
     * If all subtasks are completed, it marks the main task as completed.
     * 
     * @param array $arguments Arguments for the subtasks.
     * @return void
     */
    private function processSubTasks(array $arguments): void {
        if (LOG_TASKS=== true) $this->logger->log('Processing subtasks for task: ' . $this->taskId, 'DEBUG');
        // Get all subtasks related to this task
        $subtasks = DB::query(
            'SELECT * FROM ' . prefixTable('background_subtasks') . ' WHERE task_id = %i AND is_in_progress = 0 ORDER BY `task` ASC',
            $this->taskId
        );
    
        // Check if there are any subtasks to process
        if (empty($subtasks)) {
            if (LOG_TASKS=== true) $this->logger->log('No subtask was found for task: ' . $this->taskId, 'DEBUG');
            return;
        }
    
        // Process each subtask
        $failedSubtasks = [];
        foreach ($subtasks as $subtask) {
            try {
                // Get the subtask data
                $subtaskData = json_decode($subtask['task'], true);

                if (LOG_TASKS=== true) $this->logger->log('Processing subtask: ' . strval($subtaskData['step'] ?? ''), 'DEBUG');

                // Mark subtask as in progress
                DB::update(
                    prefixTable('background_tasks'),
                    ['updated_at' => time()],
                    'increment_id = %i',
                    $this->taskId
                );

                // Process the subtask based on its type
                switch ($subtaskData['step'] ?? '') {
                    case 'create_users_pwd_key':
                        $this->generateUserPasswordKeys($arguments);
                        break;
                    case 'create_users_fields_key':
                        $this->generateUserFieldKeys($subtaskData);
                        break;
                    case 'create_users_files_key':
                        $this->generateUserFileKeys($subtaskData);
                        break;
                    default:
                        throw new Exception("Type de sous-tâche inconnu (" . strval($subtaskData['step'] ?? '') . ")");
                }                
        
                // Mark subtask as completed
                DB::update(
                    prefixTable('background_subtasks'),
                    [
                        'is_in_progress' => -1,
                        'finished_at' => time(),
                        'status' => 'completed',
                    ],
                    'increment_id = %i',
                    $subtask['increment_id']
                );
        
            } catch (Exception $e) {
                // FUNC-4 — re-queue the subtask if retries remain, otherwise fail it
                // permanently. Re-pickup is paced by the handler's resource-key guard
                // (the parent task is only re-launched once this worker has exited),
                // and bounded by max_retries to avoid a retry storm.
                $retryCount = (int) ($subtask['retry_count'] ?? 0);
                $maxRetries = (int) ($subtask['max_retries'] ?? 3);

                if ($retryCount < $maxRetries) {
                    DB::update(
                        prefixTable('background_subtasks'),
                        [
                            'is_in_progress' => 0,
                            'sub_task_in_progress' => 0,
                            'status' => 'queued',
                            'retry_count' => $retryCount + 1,
                            'updated_at' => time(),
                            'error_message' => $e->getMessage(),
                        ],
                        'increment_id = %i',
                        $subtask['increment_id']
                    );
                    $this->deferCompletion = true;
                    $this->logger->log('processSubTasks : subtask ' . (int) $subtask['increment_id'] . ' failed, re-queued (attempt ' . ($retryCount + 1) . '/' . $maxRetries . ') : ' . $e->getMessage(), 'WARNING');
                } else {
                    DB::update(
                        prefixTable('background_subtasks'),
                        [
                            'is_in_progress' => -1,
                            'finished_at' => time(),
                            'updated_at' => time(),
                            'status' => 'failed',
                            'error_message' => $e->getMessage(),
                        ],
                        'increment_id = %i',
                        $subtask['increment_id']
                    );
                    $this->logger->log('processSubTasks : subtask ' . (int) $subtask['increment_id'] . ' permanently failed after ' . $maxRetries . ' retries : ' . $e->getMessage(), 'ERROR');
                    // A permanently failed subtask (retries exhausted) must fail the
                    // whole parent task via the $failedSubtasks throw below.
                    $failedSubtasks[] = strval($subtaskData['step'] ?? $subtask['increment_id']) . ': ' . $e->getMessage();
                }
            }
        }

        // The item may have been moved into a personal folder while this fan-out was queued:
        // the keys just distributed to every user must not outlive that move (SEC-8).
        try {
            restrictItemSharekeysToOwnerIfPersonal((int) ($arguments['item_id'] ?? 0));
        } catch (Exception $e) {
            $this->logger->log('processSubTasks : personal item key restriction failed for item ' . (int) ($arguments['item_id'] ?? 0) . ' : ' . $e->getMessage(), 'ERROR');
        }

        // A failed subtask must mark the whole task as failed (visible in the Tasks page)
        // instead of being silently absorbed by a 'completed' status.
        if (count($failedSubtasks) > 0) {
            throw new Exception('Subtask(s) failed - ' . implode(' | ', $failedSubtasks));
        }

        // Are all subtasks completed?
        $remainingSubtasks = DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('background_subtasks') . ' WHERE task_id = %i AND is_in_progress = 0',
            $this->taskId
        );

        if (intval($remainingSubtasks) === 0) {
            $this->completeTask();
        } elseif ($this->deferCompletion === true) {
            // FUNC-4 — subtask(s) re-queued for retry: reset the parent task to
            // is_in_progress=0 so the handler re-launches it (otherwise it would
            // stay stuck at is_in_progress=1 until the stale-task cleanup kills it).
            // execute() honours $deferCompletion and skips completeTask().
            DB::update(
                prefixTable('background_tasks'),
                [
                    'is_in_progress' => 0,
                    'updated_at' => time(),
                    'status' => 'queued',
                ],
                'increment_id = %i',
                $this->taskId
            );
        }
    }
}

// Prepare the environment
// Get the task ID and process type from command line arguments
if ($argc < 3) {
    error_log("Usage: php background_tasks___worker.php <task_id> <process_type>");
    exit(1);
}
$taskId = (int)$argv[1];
$processType = $argv[2];

// Read the task payload from the database rather than from the command line.
// Passing the JSON payload as a shell argument is unreliable: on Windows,
// escapeshellarg() replaces every " % and ! with a space, which destroys the JSON
// and leaves the worker with an empty argument set. It also hits the ~8191-char
// Windows command-line limit and exposes credentials in the process list.
$taskData = [];
$rawArguments = DB::queryFirstField(
    'SELECT arguments FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i',
    $taskId
);
if (empty($rawArguments) === false) {
    $taskData = json_decode((string) $rawArguments, true);
    if (is_array($taskData) === false) {
        // Do not silently fall back to an empty payload: the task would run with
        // every argument missing and fail later with a confusing TypeError.
        error_log("Task {$taskId}: unable to decode arguments (" . json_last_error_msg() . ")");
        exit(1);
    }
}

// Initialize the worker
$worker = new TaskWorker($taskId, $processType, $taskData);
try {
    $worker->execute();
} catch (Throwable $error) {
    // Class and throw site only: the message may carry task data.
    error_log('TEAMPASS background task worker failed for task ' . $taskId . ' (' . get_class($error)
        . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ')');
    exit(1);
}
