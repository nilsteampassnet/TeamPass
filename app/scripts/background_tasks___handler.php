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
 * @file      background_tasks___handler.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

declare(strict_types=1);

use Symfony\Component\Process\Process;
use TeampassClasses\ConfigManager\ConfigManager;

require_once __DIR__.'/../sources/main.functions.php';
require_once __DIR__ . '/../sources/backup.functions.php';
require_once __DIR__ . '/../sources/lapr.functions.php';
require_once __DIR__ . '/../sources/secure_send_email.php';
require_once __DIR__ . '/taskLogger.php';
require_once __DIR__ . '/backgroundTaskLock.php';

class BackgroundTasksHandler {
    /**
     * Task types run in time slices whose worker replays an interrupted batch: a run killed at
     * the time limit is requeued instead of failed.
     */
    private const RESUMABLE_TASK_TYPES = ['create_user_keys'];

    private array $settings;
    private TaskLogger $logger;
    private int $maxParallelTasks;
    private int $maxExecutionTime;
    private int $batchSize;
    private int $maxTimeBeforeRemoval;
    private ?BackgroundTaskLock $processLock = null;
    /** @var array<int, array{process: Process, task: array<string, mixed>, resourceKey: ?string}> Running process pool */
    private array $pool = [];
    private string $triggerFile;

    public function __construct(array $settings) {
        $this->settings = $settings;
        date_default_timezone_set($this->settings['timezone'] ?? 'UTC');
        $this->logger = new TaskLogger($settings, LOG_TASKS_FILE);
        $this->maxParallelTasks = (int) ($settings['max_parallel_tasks'] ?? 2);
        $this->maxExecutionTime = (int) ($settings['task_maximum_run_time'] ?? 600);
        $this->batchSize = (int) ($settings['task_batch_size'] ?? 50);
        // Tasks history retention (seconds)
        // Prefer new setting `tasks_history_delay` (stored in seconds in DB),
        // fallback to legacy `history_duration` (days) if present, otherwise 15 days.
        $historyDelay = 0;

        if (isset($settings['tasks_history_delay']) === true) {
            $historyDelay = (int) $settings['tasks_history_delay'];
        } elseif (isset($settings['history_duration']) === true) {
            $historyDelay = (int) $settings['history_duration'] * 86400;
        }

        // Safety: if for any reason it is stored in days, convert to seconds.
        if ($historyDelay > 0 && $historyDelay < 86400) {
            $historyDelay = $historyDelay * 86400;
        }

        $this->maxTimeBeforeRemoval = $historyDelay > 0 ? $historyDelay : (15 * 86400);

        // Initialize trigger file path (default: storage/logs/ in the new structure)
        $this->triggerFile = defined('TASKS_TRIGGER_FILE') && TASKS_TRIGGER_FILE !== ''
            ? TASKS_TRIGGER_FILE
            : (defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/logs/teampass_background_tasks.trigger' : __DIR__ . '/../../storage/logs/teampass_background_tasks.trigger');
    }

    /**
     * Main function to process background tasks
     */
    public function processBackgroundTasks(): bool {
        // A restored instance stays isolated until its operator completes the recovery checks.
        if (tpBackupRestoreIsInProgress() || (int) ($this->settings['recovery_pending_checks'] ?? 0) === 1) {
            return false;
        }
        // Prevent multiple concurrent executions
        if (!$this->acquireProcessLock()) {
            if (LOG_TASKS === true) $this->logger->log('Process already running', 'INFO');
            return false;
        }

        try {
            $this->cleanupStaleTasks();
            $this->handleScheduledDatabaseBackup();
            $this->handleScheduledExternalizedBackup();
            $this->handleScheduledInactiveUsersMgmt();
            $this->handleScheduledLocalPasswordExpiryNotifications();
            $this->handleScheduledSecurityNudgeDigest();
            $this->handleScheduledLAPREndpointChecks();
            $this->handleScheduledLAPRRotations();
            $this->drainTaskPool();
            $this->performMaintenanceTasks();
        } catch (Exception $e) {
            if (LOG_TASKS === true) $this->logger->log('Task processing error: ' . $e->getMessage(), 'ERROR');
        } finally {
            $this->stopRunningProcesses();
            $this->releaseProcessLock();
        }
        return true;
    }
    /**
     * Scheduler: enqueue a database_backup task when due.
     */
    private function handleScheduledDatabaseBackup(): void
    {
        $enabled = (int)$this->getSettingValue('bck_scheduled_enabled', '0');
        if ($enabled !== 1) {
            return;
        }

        $now = time();

        // Output dir: default to storage/backups; legacy subfolders of files/ remain allowed.
        $outputDirSetting = (string)$this->getSettingValue('bck_scheduled_output_dir', '');
        $resolvedOutputDir = tpBackupResolveScheduledOutputDir($outputDirSetting, $this->settings);
        if ($resolvedOutputDir['success'] === false) {
            $this->upsertSettingValue('bck_scheduled_last_status', 'failed');
            $this->upsertSettingValue('bck_scheduled_last_message', 'Invalid output directory');
            $this->notifyBackupSchedulerFailure('scheduled', 'invalid_output_directory', 'Invalid output directory');
            if (LOG_TASKS === true) {
                $this->logger->log('backup scheduler: invalid output directory: ' . $outputDirSetting, 'ERROR');
            }
            return;
        }

        $outputDir = $resolvedOutputDir['path'];
        if ($outputDirSetting !== $outputDir) {
            $this->upsertSettingValue('bck_scheduled_output_dir', $outputDir);
        }

        // next_run_at
        $nextRunAt = (int)$this->getSettingValue('bck_scheduled_next_run_at', '0');
        if ($nextRunAt <= 0) {
            $nextRunAt = $this->computeNextBackupRunAt($now);
            $this->upsertSettingValue('bck_scheduled_next_run_at', (string)$nextRunAt);
            if (LOG_TASKS === true) $this->logger->log('backup scheduler initialized next_run_at=' . $nextRunAt, 'INFO');
            return;
        }

        if ($now < $nextRunAt) {
            return;
        }

        // Avoid duplicates: if a database_backup task is already pending or running, skip.
        $pending = intval(DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('background_tasks') . '
            WHERE process_type = %s
            AND is_in_progress IN (0,1)
            AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
            'database_backup'
        ));

        if ($pending > 0) {
            if (LOG_TASKS === true) $this->logger->log('backup scheduler: a database_backup task is already pending/running', 'INFO');
            return;
        }

        // Enqueue task
        $backupFormat = tpBackupNormalizeRequestedFormat((string)$this->getSettingValue('bck_scheduled_format', 'sql'));
        $includeDocuments = ((int)$this->getSettingValue('bck_scheduled_include_documents', '0') === 1) ? 1 : 0;
        if ($includeDocuments === 1) {
            $backupFormat = tpBackupGetPackageExtension();
        }
        try {
            DB::insert(
                prefixTable('background_tasks'),
                [
                    'created_at' => (string)$now,
                    'process_type' => 'database_backup',
                    'arguments' => json_encode(
                        [
                            'output_dir' => $outputDir,
                            'source' => 'scheduler',
                            'backup_format' => $backupFormat,
                            'include_documents' => $includeDocuments,
                        ],
                        JSON_UNESCAPED_SLASHES
                    ),
                    'is_in_progress' => 0,
                    'status' => 'new',
                ]
            );
        } catch (Throwable $e) {
            $message = 'Unable to queue scheduled backup: ' . $e->getMessage();
            $this->upsertSettingValue('bck_scheduled_last_status', 'failed');
            $this->upsertSettingValue('bck_scheduled_last_message', mb_substr($message, 0, 500));
            $this->notifyBackupSchedulerFailure('scheduled', 'queue_failed', $message);
            if (LOG_TASKS === true) {
                $this->logger->log('backup scheduler: ' . $message, 'ERROR');
            }
            return;
        }

        $this->upsertSettingValue('bck_scheduled_last_run_at', (string)$now);
        $this->upsertSettingValue('bck_scheduled_last_status', 'queued');
        $this->upsertSettingValue('bck_scheduled_last_message', 'Task enqueued by scheduler');

        // Compute next run
        $newNext = $this->computeNextBackupRunAt($now + 60);
        $this->upsertSettingValue('bck_scheduled_next_run_at', (string)$newNext);

        if (LOG_TASKS === true) $this->logger->log('backup scheduler: enqueued database_backup, next_run_at=' . $newNext, 'INFO');
    }

    /**
     * Scheduler: enqueue an externalized_backup task when due.
     */
    private function handleScheduledExternalizedBackup(): void
    {
        $enabled = (int)$this->getSettingValue('bck_externalized_enabled', '0');
        $scheduleEnabled = (int)$this->getSettingValue('bck_externalized_schedule_enabled', '0');
        $runAfterScheduled = (int)$this->getSettingValue('bck_externalized_run_after_scheduled', '0');
        if ($runAfterScheduled === 1 && $scheduleEnabled === 1) {
            $this->upsertSettingValue('bck_externalized_schedule_enabled', '0');
            $this->upsertSettingValue('bck_externalized_next_run_at', '0');
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler: disabled autonomous schedule because run-after-scheduled is enabled', 'INFO');
            }
            return;
        }
        if ($enabled !== 1 || $scheduleEnabled !== 1) {
            return;
        }

        $destinationType = tpBackupResolveExternalizedDestinationType((string)$this->getSettingValue('bck_externalized_destination_type', 'local_directory'));
        if (tpBackupExternalizedDestinationTypeSupportsFileOperations($destinationType) === false) {
            $this->upsertSettingValue('bck_externalized_last_status', 'failed');
            $message = 'Externalized destination type is not available for scheduled execution';
            $this->upsertSettingValue('bck_externalized_last_message', $message);
            $this->notifyBackupSchedulerFailure('externalized', 'unsupported_destination', $message);
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler: unsupported destination type: ' . $destinationType, 'ERROR');
            }
            return;
        }

        $now = time();
        $nextRunAt = (int)$this->getSettingValue('bck_externalized_next_run_at', '0');
        if ($nextRunAt <= 0) {
            $nextRunAt = $this->computeNextExternalizedBackupRunAt($now);
            $this->upsertSettingValue('bck_externalized_next_run_at', (string)$nextRunAt);
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler initialized next_run_at=' . $nextRunAt, 'INFO');
            }
            return;
        }

        if ($now < $nextRunAt) {
            return;
        }

        $pending = intval(DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('background_tasks') . '
            WHERE process_type = %s
            AND is_in_progress IN (0,1)
            AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
            'externalized_backup'
        ));

        if ($pending > 0) {
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler: an externalized_backup task is already pending/running', 'INFO');
            }
            return;
        }

        $targetDirSetting = trim(str_replace("\0", '', (string)$this->getSettingValue('bck_externalized_target_dir', '')));
        if ($destinationType === 'sftp') {
            $targetDir = tpBackupNormalizeExternalizedSftpRemotePath($targetDirSetting);
            $validation = tpBackupValidateExternalizedSftpConfig([
                'host' => (string)$this->getSettingValue('bck_externalized_sftp_host', ''),
                'host_key_sha256' => (string)$this->getSettingValue('bck_externalized_sftp_host_key_sha256', ''),
                'port' => (int)$this->getSettingValue('bck_externalized_sftp_port', '22'),
                'username' => (string)$this->getSettingValue('bck_externalized_sftp_username', ''),
                'auth_type' => (string)$this->getSettingValue('bck_externalized_sftp_auth_type', 'password'),
                'password_available' => (string)$this->getSettingValue('bck_externalized_sftp_password', '') !== '',
                'private_key_available' => (string)$this->getSettingValue('bck_externalized_sftp_private_key', '') !== '',
                'remote_path' => $targetDir,
            ]);
        } elseif ($destinationType === 'webdav') {
            $targetDir = tpBackupNormalizeExternalizedWebdavRemotePath($targetDirSetting);
            $validation = tpBackupValidateExternalizedWebdavConfig([
                'url' => (string)$this->getSettingValue('bck_externalized_webdav_url', ''),
                'username' => (string)$this->getSettingValue('bck_externalized_webdav_username', ''),
                'password_available' => (string)$this->getSettingValue('bck_externalized_webdav_password', '') !== '',
                'remote_path' => $targetDir,
            ]);
        } elseif ($destinationType === 's3') {
            $validation = tpBackupValidateExternalizedS3Config([
                'endpoint' => (string)$this->getSettingValue('bck_externalized_s3_endpoint', ''),
                'region' => (string)$this->getSettingValue('bck_externalized_s3_region', 'us-east-1'),
                'bucket' => (string)$this->getSettingValue('bck_externalized_s3_bucket', ''),
                'access_key' => (string)$this->getSettingValue('bck_externalized_s3_access_key', ''),
                'secret_key_available' => (string)$this->getSettingValue('bck_externalized_s3_secret_key', '') !== '',
                'path_style' => ((int)$this->getSettingValue('bck_externalized_s3_path_style', '1') === 1) ? 1 : 0,
                'prefix' => $targetDirSetting,
            ]);
            $targetDir = (string) $validation['path'];
        } else {
            $resolvedTarget = tpBackupResolveExternalizedDestination($destinationType, $targetDirSetting, $this->settings);
            $validation = [
                'success' => (bool) $resolvedTarget['success'],
                'path' => (string) $resolvedTarget['path'],
                'reason' => (string) $resolvedTarget['reason'],
            ];
            $targetDir = (string)$validation['path'];
        }

        $emptyTargetAllowed = $destinationType === 's3';
        if ($validation['success'] !== true || ($targetDir === '' && $emptyTargetAllowed === false)) {
            $reason = $validation['reason'] !== '' ? $validation['reason'] : 'unknown';
            $message = 'Invalid externalized backup destination: ' . $reason;
            $this->upsertSettingValue('bck_externalized_last_status', 'failed');
            $this->upsertSettingValue('bck_externalized_last_message', $message);
            $this->notifyBackupSchedulerFailure('externalized', 'invalid_destination', $message);
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler: invalid destination: ' . $reason, 'ERROR');
            }
            return;
        }

        if ($targetDirSetting !== $targetDir) {
            $this->upsertSettingValue('bck_externalized_target_dir', $targetDir);
        }

        $resolvedBackupScriptPasskey = tpResolveBackupScriptPasskey($this->settings, true);
        $instanceKey = !empty($resolvedBackupScriptPasskey['success'])
            ? (string) $resolvedBackupScriptPasskey['clear_key']
            : '';
        if ($instanceKey === '') {
            $this->upsertSettingValue('bck_externalized_last_status', 'failed');
            $message = 'Missing backup instance key';
            $this->upsertSettingValue('bck_externalized_last_message', $message);
            $this->notifyBackupSchedulerFailure('externalized', 'missing_instance_key', $message);
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler: missing backup instance key', 'ERROR');
            }
            return;
        }

        $backupFormat = tpBackupNormalizeRequestedFormat((string)$this->getSettingValue('bck_externalized_format', tpBackupGetPackageExtension()));
        $includeDocuments = ((int)$this->getSettingValue('bck_externalized_include_documents', '0') === 1) ? 1 : 0;
        if ($includeDocuments === 1) {
            $backupFormat = tpBackupGetPackageExtension();
        }
        $retryAttempts = max(1, min(5, (int)$this->getSettingValue('bck_externalized_retry_attempts', '3')));
        $retryDelaySeconds = max(0, min(60, (int)$this->getSettingValue('bck_externalized_retry_delay_seconds', '5')));

        try {
            DB::insert(
                prefixTable('background_tasks'),
                [
                    'created_at' => (string)$now,
                    'process_type' => 'externalized_backup',
                    'arguments' => json_encode(
                        [
                            'output_dir' => $targetDir,
                            'destination_type' => $destinationType,
                            'source' => 'externalized_scheduler',
                            'backup_format' => $backupFormat,
                            'include_documents' => $includeDocuments,
                            'retry_attempts' => $retryAttempts,
                            'retry_delay_seconds' => $retryDelaySeconds,
                        ],
                        JSON_UNESCAPED_SLASHES
                    ),
                    'is_in_progress' => 0,
                    'status' => 'new',
                ]
            );
        } catch (Throwable $e) {
            $message = 'Unable to queue externalized backup: ' . $e->getMessage();
            $this->upsertSettingValue('bck_externalized_last_status', 'failed');
            $this->upsertSettingValue('bck_externalized_last_message', mb_substr($message, 0, 500));
            $this->notifyBackupSchedulerFailure('externalized', 'queue_failed', $message);
            if (LOG_TASKS === true) {
                $this->logger->log('externalized scheduler: ' . $message, 'ERROR');
            }
            return;
        }

        $this->upsertSettingValue('bck_externalized_last_run_at', (string)$now);
        $this->upsertSettingValue('bck_externalized_last_status', 'queued');
        $this->upsertSettingValue('bck_externalized_last_message', 'Task enqueued by externalized scheduler');

        $newNext = $this->computeNextExternalizedBackupRunAt($now + 60);
        $this->upsertSettingValue('bck_externalized_next_run_at', (string)$newNext);

        if (LOG_TASKS === true) {
            $this->logger->log('externalized scheduler: enqueued externalized_backup, next_run_at=' . $newNext, 'INFO');
        }
    }

    /**
     * Scheduler: enqueue an inactive_users_housekeeping task when due (daily at a fixed time).
     */
    private function handleScheduledInactiveUsersMgmt(): void
    {
        $enabled = (int)$this->getSettingValue('inactive_users_mgmt_enabled', '0');
        if ($enabled !== 1) {
            return;
        }

        $timeStr = (string)$this->getSettingValue('inactive_users_mgmt_time', '02:00');
        if (!preg_match('/^\d{2}:\d{2}$/', $timeStr)) {
            $timeStr = '02:00';
        }

        $now = time();
        $nextRunAt = (int)$this->getSettingValue('inactive_users_mgmt_next_run_at', '0');

        if ($nextRunAt <= 0) {
            $nextRunAt = $this->computeNextDailyRunAt($now, $timeStr);
            $this->upsertSettingValue('inactive_users_mgmt_next_run_at', (string)$nextRunAt);
            return;
        }

        if ($now < $nextRunAt) {
            return;
        }

        $pending = intval(DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('background_tasks') . '
            WHERE process_type = %s
            AND is_in_progress IN (0,1)
            AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
            'inactive_users_housekeeping'
        ));
        if ($pending > 0) {
            $newNext = $this->computeNextDailyRunAt($now + 60, $timeStr);
            $this->upsertSettingValue('inactive_users_mgmt_next_run_at', (string)$newNext);
            return;
        }

        DB::insert(
            prefixTable('background_tasks'),
            [
                'created_at' => (string)$now,
                'process_type' => 'inactive_users_housekeeping',
                'arguments' => json_encode(['source' => 'scheduler'], JSON_UNESCAPED_SLASHES),
                'is_in_progress' => 0,
                'status' => 'new',
            ]
        );

        $this->upsertSettingValue('inactive_users_mgmt_last_run_at', (string)$now);
        $this->upsertSettingValue('inactive_users_mgmt_last_status', 'queued');
        $this->upsertSettingValue('inactive_users_mgmt_last_message', 'inactive_users_mgmt_msg_task_enqueued');

        $newNext = $this->computeNextDailyRunAt($now + 60, $timeStr);
        $this->upsertSettingValue('inactive_users_mgmt_next_run_at', (string)$newNext);
    }

    /**
     * Scheduler: enqueue a daily security_nudge_digest task when F8 email digests are
     * enabled. The worker enforces the per-user cadence (security_nudges_email_frequency_days);
     * this only guarantees a single daily sweep is queued.
     */
    private function handleScheduledSecurityNudgeDigest(): void
    {
        $dashboardEnabled = (int) ($this->settings['security_dashboard_enabled'] ?? 0);
        $nudgesEnabled = (int) ($this->settings['security_nudges_enabled'] ?? 0);
        $emailEnabled = (int) ($this->settings['security_nudges_email_enabled'] ?? 0);
        if ($dashboardEnabled !== 1 || $nudgesEnabled !== 1 || $emailEnabled !== 1) {
            return;
        }

        $timeStr = '03:30';
        $now = time();
        $nextRunAt = (int) $this->getSettingValue('security_nudges_next_run_at', '0');

        if ($nextRunAt <= 0) {
            $this->upsertSettingValue('security_nudges_next_run_at', (string) $this->computeNextDailyRunAt($now, $timeStr));
            return;
        }

        if ($now < $nextRunAt) {
            return;
        }

        $pending = intval(DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('background_tasks') . '
            WHERE process_type = %s
            AND is_in_progress IN (0,1)
            AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
            'security_nudge_digest'
        ));
        if ($pending > 0) {
            $this->upsertSettingValue('security_nudges_next_run_at', (string) $this->computeNextDailyRunAt($now + 60, $timeStr));
            return;
        }

        DB::insert(
            prefixTable('background_tasks'),
            [
                'created_at' => (string) $now,
                'process_type' => 'security_nudge_digest',
                'arguments' => json_encode(['source' => 'scheduler'], JSON_UNESCAPED_SLASHES),
                'is_in_progress' => 0,
                'status' => 'new',
            ]
        );

        $this->upsertSettingValue('security_nudges_next_run_at', (string) $this->computeNextDailyRunAt($now + 60, $timeStr));
    }

    /**
     * Scheduler (LAPR Point 5): enqueue lapr_rotation tasks for accounts whose
     * next_rotation_at is due. Paced by lapr_scheduler_interval_minutes. Each
     * account is de-duplicated against pending/running rotation tasks by the
     * indexed background_tasks.item_id (= account id). Runs as TP_USER.
     *
     * @return void
     */
    private function handleScheduledLAPRRotations(): void
    {
        if ((int) $this->getSettingValue('lapr_enabled', '0', 'admin') !== 1
            || (int) $this->getSettingValue('lapr_scheduler_enabled', '0', 'admin') !== 1
        ) {
            return;
        }

        $now = time();
        $intervalMinutes = max(1, (int) $this->getSettingValue('lapr_scheduler_interval_minutes', '5', 'admin'));
        $nextRunAt = (int) $this->getSettingValue('lapr_scheduler_next_run_at', '0', 'admin');

        if ($nextRunAt <= 0) {
            $this->upsertSettingValue(
                'lapr_scheduler_next_run_at',
                (string) ($now + $intervalMinutes * 60),
                'admin'
            );
            return;
        }
        if ($now < $nextRunAt) {
            return;
        }

        // Due accounts: active, normally on an active endpoint. A previously
        // scheduled retry may also run while the endpoint remains unreachable,
        // so transient failures are counted and eventually suspended.
        $nowStr = date('Y-m-d H:i:s', $now);
        $dueAccounts = DB::query(
            'SELECT a.id, a.endpoint_id, e.hostname, e.os_info
             FROM ' . prefixTable('lapr_accounts') . ' AS a
             INNER JOIN ' . prefixTable('lapr_endpoints') . ' AS e ON e.id = a.endpoint_id
             WHERE a.status = %s
             AND (e.status = %s OR (e.status = %s AND a.retry_at IS NOT NULL))
             AND a.next_rotation_at IS NOT NULL AND a.next_rotation_at <= %s
             AND (a.retry_at IS NULL OR a.retry_at <= %s)
             ORDER BY a.next_rotation_at ASC
             LIMIT 100',
            'active',
            'active',
            'unreachable',
            $nowStr,
            $nowStr
        );

        $enqueuedCount = 0;
        foreach ($dueAccounts as $account) {
            $accountId = (int) $account['id'];

            // Managing the TeamPass host itself remains a manual-only break-
            // glass operation. Never let the scheduler rotate the account that
            // may be required to repair TeamPass or its background handler.
            $osInfo = json_decode((string) ($account['os_info'] ?? ''), true) ?: [];
            $storedSelfTarget = (bool) ($osInfo['lapr_self_target']['is_self'] ?? false);
            $runtimeSelfTarget = laprClassifySelfTarget((string) $account['hostname'], $this->settings);
            if ($storedSelfTarget === true || $runtimeSelfTarget['is_self'] === true) {
                continue;
            }

            // Dedup: skip if a rotation task is already pending/running (C12, indexed item_id).
            $pending = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . '
                 WHERE process_type = %s AND item_id = %i AND is_in_progress IN (0,1)
                 AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
                'lapr_rotation',
                $accountId
            );
            if ($pending > 0) {
                continue;
            }

            DB::insert(prefixTable('background_tasks'), [
                'created_at' => (string) $now,
                'process_type' => 'lapr_rotation',
                'arguments' => json_encode([
                    'account_id' => $accountId,
                    'endpoint_id' => (int) $account['endpoint_id'],
                    'trigger' => 'scheduler',
                    'author' => (int) TP_USER_ID,
                ], JSON_UNESCAPED_SLASHES),
                'is_in_progress' => 0,
                'item_id' => $accountId,
                'status' => 'new',
            ]);
            ++$enqueuedCount;
        }

        $this->upsertSettingValue(
            'lapr_scheduler_next_run_at',
            (string) ($now + $intervalMinutes * 60),
            'admin'
        );
        if (LOG_TASKS === true) {
            $this->logger->log('LAPR scheduler: enqueued ' . $enqueuedCount . ' due account(s)', 'INFO');
        }
    }

    /**
     * Enqueue due enrolled-endpoint health checks. SSH work remains in the
     * worker; the scheduler only selects and de-duplicates endpoint ids.
     *
     * @return void
     */
    private function handleScheduledLAPREndpointChecks(): void
    {
        if ((int) $this->getSettingValue('lapr_enabled', '0', 'admin') !== 1
            || (int) $this->getSettingValue('lapr_endpoint_checks_enabled', '0', 'admin') !== 1
        ) {
            return;
        }

        $now = time();
        $nowStr = date('Y-m-d H:i:s', $now);
        $dueEndpoints = DB::query(
            'SELECT id, status FROM ' . prefixTable('lapr_endpoints') . '
             WHERE status IN %ls
             AND (next_check_at IS NULL OR next_check_at <= %s)
             ORDER BY COALESCE(next_check_at, created_at) ASC
             LIMIT 100',
            // A pause stops password mutation, not non-destructive monitoring.
            // The worker preserves 'disabled' and uses the normal interval so
            // planned downtime never enters the accelerated retry loop.
            ['active', 'disabled', 'error', 'unreachable'],
            $nowStr
        );

        $enqueuedCount = 0;
        foreach ($dueEndpoints as $endpoint) {
            $endpointId = (int) $endpoint['id'];
            $pending = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . '
                 WHERE process_type = %s AND item_id = %i AND is_in_progress IN (0,1)
                 AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
                'lapr_ssh_test',
                $endpointId
            );
            if ($pending > 0) {
                continue;
            }

            DB::insert(prefixTable('background_tasks'), [
                'created_at' => (string) $now,
                'process_type' => 'lapr_ssh_test',
                'arguments' => json_encode([
                    'endpoint_id' => $endpointId,
                    'trigger' => 'scheduler',
                    'author' => (int) TP_USER_ID,
                ], JSON_UNESCAPED_SLASHES),
                'is_in_progress' => 0,
                'item_id' => $endpointId,
                'status' => 'new',
            ]);
            // Lease the endpoint until the worker writes its real outcome. If
            // the worker crashes unexpectedly, retry no later than the shorter
            // of the normal check interval and the transient retry delay.
            DB::update(prefixTable('lapr_endpoints'), [
                'next_check_at' => laprComputeEndpointCheckLease($this->settings, $now),
                'updated_by' => (int) TP_USER_ID,
            ], 'id = %i AND status NOT IN %ls', $endpointId, ['disabled', 'deleted']);
            // If the endpoint was paused after the scheduler selected it,
            // preserve the pause and use the normal non-destructive cadence.
            DB::update(prefixTable('lapr_endpoints'), [
                'next_check_at' => laprComputeNextEndpointCheck($this->settings, $now),
                'updated_by' => (int) TP_USER_ID,
            ], 'id = %i AND status = %s', $endpointId, 'disabled');
            ++$enqueuedCount;
        }

        if (LOG_TASKS === true && $enqueuedCount > 0) {
            $this->logger->log('LAPR endpoint checks: enqueued ' . $enqueuedCount . ' endpoint(s)', 'INFO');
        }
    }

    /**
     * Scheduler: enqueue the daily local-password expiry notification sweep.
     *
     * The job is useful even though delivery is currently in-app only: every
     * eligible user has the warning waiting in their inbox at next login. A
     * login-time fallback covers installations whose background handler is not
     * running.
     */
    private function handleScheduledLocalPasswordExpiryNotifications(): void
    {
        $notificationCenterEnabled = (int) ($this->settings['notification_center_enabled'] ?? 0);
        $passwordLifetimeDays = (int) ($this->settings['pw_life_duration'] ?? 0);
        if ($notificationCenterEnabled !== 1 || $passwordLifetimeDays <= 0) {
            return;
        }

        $now = time();
        $nextRunAt = (int) $this->getSettingValue('local_password_expiry_notifications_next_run_at', '0');
        if ($nextRunAt <= 0) {
            $this->upsertSettingValue(
                'local_password_expiry_notifications_next_run_at',
                (string) $this->computeNextDailyRunAt($now, '03:15')
            );
            return;
        }

        if ($now < $nextRunAt) {
            return;
        }

        $pending = (int) DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('background_tasks') . '
            WHERE process_type = %s
            AND is_in_progress IN (0,1)
            AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
            'local_password_expiry_notifications'
        );
        if ($pending === 0) {
            DB::insert(
                prefixTable('background_tasks'),
                [
                    'created_at' => (string) $now,
                    'process_type' => 'local_password_expiry_notifications',
                    'arguments' => json_encode(['source' => 'scheduler'], JSON_UNESCAPED_SLASHES),
                    'is_in_progress' => 0,
                    'status' => 'new',
                ]
            );
        }

        $this->upsertSettingValue(
            'local_password_expiry_notifications_next_run_at',
            (string) $this->computeNextDailyRunAt($now + 60, '03:15')
        );
    }

    /**
     * Compute next daily run timestamp (HH:MM) using TeamPass timezone stored in teampass_misc.
     */
    private function computeNextDailyRunAt(int $fromTs, string $hhmm): int
    {
        $tzName = $this->getTeampassTimezoneName();
        try {
            $tz = new DateTimeZone($tzName);
        } catch (Throwable) {
            $tz = new DateTimeZone('UTC');
        }

        if (!preg_match('/^\d{2}:\d{2}$/', $hhmm)) {
            $hhmm = '02:00';
        }
        [$hh, $mm] = array_map('intval', explode(':', $hhmm));

        $now = (new DateTimeImmutable('@' . $fromTs))->setTimezone($tz);
        $candidate = $now->setTime($hh, $mm, 0);

        if ($candidate->getTimestamp() <= $fromTs) {
            $candidate = $candidate->modify('+1 day')->setTime($hh, $mm, 0);
        }

        return (int) $candidate->getTimestamp();
    }

    private function getTeampassTimezoneName(): string
    {
        // TeamPass stores timezone in teampass_misc: type='admin', intitule='timezone'
        $tz = DB::queryFirstField(
            'SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s LIMIT 1',
            'admin',
            'timezone'
        );

        return (is_string($tz) && $tz !== '') ? $tz : 'UTC';
    }
    
    /**
     * Compute next run timestamp based on settings:
     * - bck_scheduled_frequency: daily|weekly|monthly (default daily)
     * - bck_scheduled_time: HH:MM (default 02:00)
     * - bck_scheduled_dow: 1..7 (ISO, Mon=1) for weekly (default 1)
     * - bck_scheduled_dom: 1..31 for monthly (default 1)
     */
    private function computeNextBackupRunAt(int $fromTs): int
    {
        return $this->computeNextConfiguredRunAt($fromTs, 'bck_scheduled');
    }

    /**
     * Compute next run timestamp for externalized scheduled backups.
     */
    private function computeNextExternalizedBackupRunAt(int $fromTs): int
    {
        return $this->computeNextConfiguredRunAt($fromTs, 'bck_externalized_schedule');
    }

    /**
     * Compute next run timestamp from settings named <prefix>_frequency/time/dow/dom.
     */
    private function computeNextConfiguredRunAt(int $fromTs, string $settingPrefix): int
    {
        $tzName = $this->getTeampassTimezoneName();
        try {
            $tz = new DateTimeZone($tzName);
        } catch (Throwable) {
            $tz = new DateTimeZone('UTC');
        }

        $freq = (string)$this->getSettingValue($settingPrefix . '_frequency', 'daily');
        if (in_array($freq, ['daily', 'weekly', 'monthly'], true) === false) {
            $freq = 'daily';
        }
        $timeStr = (string)$this->getSettingValue($settingPrefix . '_time', '02:00');

        if (!preg_match('/^\d{2}:\d{2}$/', $timeStr)) {
            $timeStr = '02:00';
        }
        [$hh, $mm] = array_map('intval', explode(':', $timeStr));

        $now = (new DateTimeImmutable('@' . $fromTs))->setTimezone($tz);
        $candidate = $now->setTime($hh, $mm, 0);

        if ($freq === 'weekly') {
            $targetDow = (int)$this->getSettingValue($settingPrefix . '_dow', '1'); // ISO 1..7
            if ($targetDow < 1 || $targetDow > 7) $targetDow = 1;

            $currentDow = (int)$candidate->format('N');
            $delta = ($targetDow - $currentDow + 7) % 7;
            if ($delta === 0 && $candidate <= $now) {
                $delta = 7;
            }
            $candidate = $candidate->modify('+' . $delta . ' days');

        } elseif ($freq === 'monthly') {
            $dom = (int)$this->getSettingValue($settingPrefix . '_dom', '1');
            if ($dom < 1) $dom = 1;
            if ($dom > 31) $dom = 31;

            $year = (int)$now->format('Y');
            $month = (int)$now->format('m');
            $daysInMonth = (int)$now->format('t');
            $day = min($dom, $daysInMonth);

            $candidate = $now->setDate($year, $month, $day)->setTime($hh, $mm, 0);
            if ($candidate <= $now) {
                $nextMonth = $now->modify('first day of next month');
                $year2 = (int)$nextMonth->format('Y');
                $month2 = (int)$nextMonth->format('m');
                $daysInMonth2 = (int)$nextMonth->format('t');
                $day2 = min($dom, $daysInMonth2);

                $candidate = $nextMonth->setDate($year2, $month2, $day2)->setTime($hh, $mm, 0);
            }

        } else {
            // daily
            if ($candidate <= $now) {
                $candidate = $candidate->modify('+1 day');
            }
        }

        return $candidate->getTimestamp();
    }

    /**
     * Read a setting from teampass_misc.
     */
    private function getSettingValue(string $key, string $default = '', string $type = 'settings'): string
    {
        $table = prefixTable('misc');
        $type = $type === 'admin' ? 'admin' : 'settings';

        // Schéma TeamPass classique: misc(type, intitule, valeur)
        $val = DB::queryFirstField(
            'SELECT valeur FROM ' . $table . ' WHERE type = %s AND intitule = %s LIMIT 1',
            $type,
            $key
        );

        if ($val === null || $val === false || $val === '') {
            return $default;
        }

        return strval($val);
    }

    /**
     * Upsert a setting into teampass_misc.
     */
    private function upsertSettingValue(string $key, string $value, string $type = 'settings'): void
    {
        $table = prefixTable('misc');
        $type = $type === 'admin' ? 'admin' : 'settings';

        $exists = intval(DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE type = %s AND intitule = %s',
            $type,
            $key
        ));

        if ($exists > 0) {
            DB::update($table, ['valeur' => $value], 'type = %s AND intitule = %s', $type, $key);
        } else {
            DB::insert($table, ['type' => $type, 'intitule' => $key, 'valeur' => $value]);
        }

        // keep in memory too
        $this->settings[$key] = $value;
        if ($type === 'admin') {
            ConfigManager::invalidateCache();
        }
    }

    /**
     * Emit one administrator alert per scheduler preflight cause and day.
     *
     * Preflight failures happen before a background task exists and this
     * handler may run every minute. The date-scoped failure id keeps the alert
     * actionable without flooding every administrator on each scheduler tick.
     */
    private function notifyBackupSchedulerFailure(string $backupType, string $cause, string $message): void
    {
        $failureId = 'scheduler:' . date('Y-m-d') . ':' . $cause;
        tpNotifyBackupFailure($failureId, $backupType, $message);
    }

    /**
     * Acquire a lock to prevent multiple instances of this script from running simultaneously.
     * @return bool
     */
    private function acquireProcessLock(): bool {
        $lockFile = !empty(TASKS_LOCK_FILE) ? TASKS_LOCK_FILE : (defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/logs/teampass_background_tasks.lock' : __DIR__ . '/../../storage/logs/teampass_background_tasks.lock');

        $this->processLock ??= new BackgroundTaskLock($lockFile);
        return $this->processLock->acquire();
    }

    /**
     * Release the lock file.
     */
    private function releaseProcessLock(): void {
        $this->processLock?->release();
    }

    /**
     * Check if a trigger file exists, indicating new urgent tasks were added.
     * If found, the trigger file is consumed (deleted) and returns true.
     *
     * @return bool True if trigger file was found and consumed
     */
    private function checkAndConsumeTrigger(): bool
    {
        if (!file_exists($this->triggerFile)) {
            return false;
        }

        // Read the timestamp for logging purposes
        $triggerTime = @file_get_contents($this->triggerFile);

        // Delete the trigger file (consume it)
        @unlink($this->triggerFile);

        if (LOG_TASKS === true) {
            $this->logger->log(
                'Trigger file detected (created at ' . $triggerTime . '), extending drain time for new tasks',
                'INFO'
            );
        }

        return true;
    }

    /**
     * Cleanup stale tasks that have been running for too long or are marked as failed.
     */
    private function cleanupStaleTasks(): void {
        // A resumable task whose worker vanished is handed back to the queue: its next run
        // replays the batch it was in, instead of losing everything it had done
        DB::query(
            'UPDATE ' . prefixTable('background_tasks') . '
            SET is_in_progress = 0,
                status = "queued",
                updated_at = %i,
                error_message = "Requeued: no sign of life for more than ' . $this->maxExecutionTime . ' seconds"
            WHERE is_in_progress = 1
            AND updated_at < %i
            AND process_type IN %ls',
            time(),
            time() - $this->maxExecutionTime,
            self::RESUMABLE_TASK_TYPES
        );

        // Mark tasks as failed if they've been running too long
        $now = time();
        $staleBefore = $now - $this->maxExecutionTime;
        $staleInvitations = DB::queryFirstColumn(
            'SELECT increment_id FROM ' . prefixTable('background_tasks') . '
             WHERE process_type = %s AND is_in_progress = 1 AND updated_at < %i',
            'secure_send_email',
            $staleBefore
        );
        foreach ($staleInvitations as $taskId) {
            $this->markTaskFailed((int) $taskId, '', $staleBefore);
        }
        DB::query(
            'UPDATE ' . prefixTable('background_tasks') . ' 
            SET is_in_progress = -1, 
                finished_at = %i, 
                status = "failed",
                error_message = "Task exceeded maximum execution time of '.$this->maxExecutionTime.' seconds"
            WHERE is_in_progress = 1 
            AND updated_at < %i AND process_type <> %s',
            $now,
            $staleBefore,
            'secure_send_email'
        );

        // Remove very old failed tasks, including email tasks that have no subtasks.
        DB::query(
            'DELETE t, st FROM ' . prefixTable('background_tasks') . ' t
            LEFT JOIN ' . prefixTable('background_subtasks') . ' st ON (t.increment_id = st.task_id)
            WHERE t.finished_at > 0
              AND t.finished_at < %i
              AND t.status = %s',
            time() - $this->maxTimeBeforeRemoval,
            'failed'
        );
    }

    /**
     * Drain the task pool: launch tasks in parallel, poll for completion,
     * refill slots, and repeat until no pending tasks remain or time limit is reached.
     *
     * The drain time can be extended if a trigger file is detected, indicating
     * that new urgent tasks have been added by triggerBackgroundHandler().
     */
    private function drainTaskPool(): void {
        $startTime = time();
        // Clamped: 0 would stop launching immediately, and an unbounded value would keep
        // a cron-launched handler alive across the next tick.
        $maxDrainTime = max(10, min(3600, (int)($this->settings['tasks_max_drain_time'] ?? 55)));
        $launchingEnabled = true;
        $loopCount = 0;
        $triggerCheckInterval = 10; // Check for trigger every 10 loops (~1 second)

        while (true) {
            $loopCount++;

            // 1. Poll completed processes
            $this->pollCompletedProcesses();

            // 2. Check for trigger file periodically (new urgent tasks notification)
            // This allows extending drain time when new tasks are added mid-execution
            if ($loopCount % $triggerCheckInterval === 0) {
                if ($this->checkAndConsumeTrigger()) {
                    // Reset drain timer to process new urgent tasks
                    $startTime = time();
                    $launchingEnabled = true;
                }
            }

            // 3. Fill slots with new tasks (if still within drain time)
            if ($launchingEnabled) {
                $this->fillPoolSlots();
            }

            // 4. Nothing running and nothing to launch → done
            if (empty($this->pool)) {
                $pendingTasks = $this->countPendingTasks();
                if (!$launchingEnabled && $pendingTasks > 0 && $this->checkAndConsumeTrigger()) {
                    $startTime = time();
                    $launchingEnabled = true;
                    continue;
                }
                if (!$launchingEnabled || $pendingTasks === 0) {
                    break;
                }
            }

            // 5. Check drain time limit (stop launching, but wait for running processes)
            if ($launchingEnabled && (time() - $startTime) >= $maxDrainTime) {
                $launchingEnabled = false;
                if (LOG_TASKS === true) {
                    $pending = $this->countPendingTasks();
                    $this->logger->log(
                        "Drain time limit reached ({$maxDrainTime}s), waiting for "
                        . count($this->pool) . " running, {$pending} pending deferred",
                        'INFO'
                    );
                }
                if (empty($this->pool)) break;
            }

            // 6. Short pause before next poll
            usleep(100000); // 100ms
        }
    }

    /**
     * Poll pool for completed or timed-out processes and handle their results.
     */
    private function pollCompletedProcesses(): void {
        foreach ($this->pool as $taskId => $entry) {
            $process = $entry['process'];

            // Check per-process timeout
            try {
                $process->checkTimeout();
            } catch (Throwable $e) {
                if ($this->isResumableTask((string) $entry['task']['process_type']) === true) {
                    // Stopped before being requeued, so that the next run never overlaps it
                    try { $process->stop(5); } catch (Throwable) {}
                    $this->requeueInterruptedTask($taskId, 'Process timeout: ' . $e->getMessage());
                } else {
                    $this->markTaskFailed($taskId, 'Process timeout: ' . $e->getMessage());
                    try { $process->stop(5); } catch (Throwable) {}
                }
                unset($this->pool[$taskId]);
                continue;
            }

            // Check if process finished
            if (!$process->isRunning()) {
                $this->handleProcessCompletion($entry);
                unset($this->pool[$taskId]);
            }
        }
    }

    /**
     * Fill available pool slots with compatible pending tasks.
     * Respects exclusive task rules and resource key conflict detection.
     */
    private function fillPoolSlots(): void {
        $maxPool = $this->maxParallelTasks;
        $availableSlots = $maxPool - count($this->pool);
        if ($availableSlots <= 0) return;

        // Don't launch anything while an exclusive task is running
        foreach ($this->pool as $entry) {
            if ($this->isExclusiveTask($entry['task']['process_type'])) {
                return;
            }
        }

        // Collect resource keys of running tasks
        $runningKeys = [];
        foreach ($this->pool as $entry) {
            if ($entry['resourceKey'] !== null) {
                $runningKeys[] = $entry['resourceKey'];
            }
        }

        // Fetch candidate tasks from DB
        $candidates = DB::query(
            'SELECT increment_id, process_type, arguments, item_id
            FROM ' . prefixTable('background_tasks') . '
            WHERE is_in_progress = 0
            AND (finished_at IS NULL OR finished_at = "")
            AND next_attempt_at <= UNIX_TIMESTAMP()
            ORDER BY increment_id ASC
            LIMIT %i',
            $this->batchSize
        );

        // New LAPR tasks carry their server-computed endpoint id. Resolve only
        // legacy queued tasks in one batch. Keeping this out of the candidate
        // SELECT avoids joining LAPR tables for installations with no LAPR work
        // while eliminating one query per rotation candidate.
        $rotationAccountIds = [];
        foreach ($candidates as $candidateIndex => $candidate) {
            if ((string) $candidate['process_type'] !== 'lapr_rotation') {
                continue;
            }
            $candidateArguments = json_decode((string) ($candidate['arguments'] ?? ''), true);
            $endpointId = is_array($candidateArguments)
                ? (int) ($candidateArguments['endpoint_id'] ?? 0)
                : 0;
            if ($endpointId > 0) {
                $candidates[$candidateIndex]['lapr_endpoint_id'] = $endpointId;
            } elseif ((int) ($candidate['item_id'] ?? 0) > 0) {
                // Backward compatibility for tasks queued before endpoint_id
                // became part of the task contract.
                $rotationAccountIds[] = (int) $candidate['item_id'];
            }
        }
        $laprEndpointIds = [];
        if ($rotationAccountIds !== []) {
            $accountEndpoints = DB::query(
                'SELECT id, endpoint_id FROM ' . prefixTable('lapr_accounts') . ' WHERE id IN %li',
                array_values(array_unique($rotationAccountIds))
            );
            foreach ($accountEndpoints as $accountEndpoint) {
                $laprEndpointIds[(int) $accountEndpoint['id']] = (int) $accountEndpoint['endpoint_id'];
            }
            foreach ($candidates as &$candidate) {
                $accountId = (int) ($candidate['item_id'] ?? 0);
                if ((string) $candidate['process_type'] === 'lapr_rotation'
                    && (int) ($candidate['lapr_endpoint_id'] ?? 0) <= 0
                    && $accountId > 0
                ) {
                    $candidate['lapr_endpoint_id'] = (int) ($laprEndpointIds[$accountId] ?? 0);
                }
            }
            unset($candidate);
        }

        foreach ($candidates as $task) {
            if ($availableSlots <= 0) break;

            $isExclusive = $this->isExclusiveTask($task['process_type']);
            $resourceKey = $this->getResourceKey($task);

            // Exclusive task: only launch if pool is completely empty
            if ($isExclusive && !empty($this->pool)) {
                continue;
            }

            // Resource key conflict: skip if same key is already running
            if ($resourceKey !== null && in_array($resourceKey, $runningKeys, true)) {
                if (LOG_TASKS === true) $this->logger->log(
                    'Task ' . strval($task['increment_id']) . ' deferred: resource conflict (' . $resourceKey . ')',
                    'INFO'
                );
                continue;
            }

            // Launch the task
            if (LOG_TASKS === true) $this->logger->log(
                'Launching task ' . strval($task['increment_id']) . ' (' . strval($task['process_type']) . ')',
                'INFO'
            );

            $process = $this->launchTask($task);
            if ($process !== null) {
                $this->pool[intval($task['increment_id'])] = [
                    'process' => $process,
                    'task' => $task,
                    'resourceKey' => $resourceKey,
                ];
                if ($resourceKey !== null) {
                    $runningKeys[] = $resourceKey;
                }
                $availableSlots--;

                // If we just launched an exclusive task, stop filling
                if ($isExclusive) break;
            }
        }
    }

    /**
     * Launch a task as a non-blocking subprocess.
     * Returns the Process object on success, null if the task was handled via fallback or failed.
     *
     * @param array $task Task row from the database.
     * @return Process|null
     */
    private function launchTask(array $task): ?Process {
        $now = time();
        if ($task['process_type'] === 'secure_send_email') {
            if (!secureSendEmailClaimTask((int) $task['increment_id'], $now)) {
                return null;
            }
        } else {
            DB::update(
                prefixTable('background_tasks'),
                [
                    'is_in_progress' => 1,
                    'started_at' => $now,
                    'updated_at' => $now,
                    'status' => 'in_progress'
                ],
                'increment_id = %i',
                $task['increment_id']
            );
        }

        // Hosts that disable process functions (disable_functions) cannot spawn a worker:
        // run the task in this process instead (blocking).
        if (!self::canSpawnProcesses()) {
            $this->runTaskInProcess($task);
            return null;
        }

        // Build command
        // Prefer the resolved CLI binary (handles FPM/override); fall back to PHP_BINARY.
        $phpBinary = function_exists('getPHPBinary') ? getPHPBinary() : PHP_BINARY;
        // The task payload is NOT passed on the command line: the worker reads it from
        // the database using the task id. See background_tasks___worker.php for details.
        $cmd = sprintf(
            '%s %s %d %s',
            escapeshellarg($phpBinary),
            escapeshellarg(__DIR__ . '/background_tasks___worker.php'),
            (int) $task['increment_id'],
            escapeshellarg((string) $task['process_type'])
        );

        $process = Process::fromShellCommandline($cmd);
        $process->setTimeout($this->maxExecutionTime);

        try {
            $process->start();
            return $process;
        } catch (Throwable $e) {
            // Symfony Process failed to start, try exec() fallback (blocking)
            if (LOG_TASKS === true) $this->logger->log(
                'Process::start() failed for task ' . $task['increment_id'] . ': ' . $e->getMessage() . ', trying exec fallback',
                'WARNING'
            );

            if (!function_exists('exec')) {
                $this->runTaskInProcess($task);
                return null;
            }

            $out = [];
            $rc = 0;
            exec($cmd . ' 2>&1', $out, $rc);

            if ($rc === 0) {
                // Worker ran successfully via fallback and updated the DB itself
                if (LOG_TASKS === true) $this->logger->log(
                    'Fallback exec succeeded for task ' . $task['increment_id'],
                    'INFO'
                );
                return null; // Already completed, nothing to poll
            }

            $msg = $e->getMessage()
                . ' | fallback_exit=' . $rc
                . ' | fallback_out=' . implode("\n", array_slice($out, -30));

            $this->markTaskFailed((int) $task['increment_id'], $msg);
            return null;
        }
    }

    /**
     * Whether worker subprocesses can be spawned (false when process functions are disabled).
     */
    private static function canSpawnProcesses(): bool {
        foreach (['proc_open', 'proc_get_status', 'proc_close', 'escapeshellarg'] as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Run a task inside the handler process, for hosts that cannot spawn subprocesses.
     *
     * @param array $task Task row from the database.
     */
    private function runTaskInProcess(array $task): void {
        $taskId = (int) $task['increment_id'];
        if (!defined('TP_BACKGROUND_WORKER_IN_PROCESS')) {
            define('TP_BACKGROUND_WORKER_IN_PROCESS', true);
        }
        require_once __DIR__ . '/background_tasks___worker.php';

        try {
            $taskData = backgroundTaskWorkerLoadArguments($taskId);
            if ($taskData === null) {
                $this->markTaskFailed($taskId, 'Unable to decode task arguments');
                return;
            }
            (new TaskWorker($taskId, (string) $task['process_type'], $taskData))->execute();
        } catch (Throwable $e) {
            // Class and throw site only: the message may carry task data.
            $this->markTaskFailed($taskId, 'In-process task failed: ' . get_class($e)
                . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    /**
     * Handle a completed process: check exit status and update DB if the worker didn't.
     *
     * @param array $entry Pool entry with 'process', 'task', and 'resourceKey'.
     */
    private function handleProcessCompletion(array $entry): void {
        $process = $entry['process'];
        $taskId = (int) $entry['task']['increment_id'];

        if ($process->isSuccessful()) {
            if (in_array((string) $entry['task']['process_type'], ['send_email', 'secure_send_email'], true)) {
                $emailStatus = DB::queryFirstField('SELECT status FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i', $taskId);
                $emailStatus = in_array($emailStatus, ['completed', 'queued', 'failed'], true) ? $emailStatus : 'unknown';
                if (LOG_TASKS === true) $this->logger->log('Email task ' . $taskId . ' status: ' . $emailStatus, 'INFO');
                return;
            }
            if (LOG_TASKS === true) $this->logger->log('Task ' . $taskId . ' completed successfully', 'INFO');
            return;
        }

        // Process exited with error - check if worker already updated the DB
        $currentStatus = DB::queryFirstField(
            'SELECT status FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i',
            $taskId
        );

        // Worker may have already handled the failure via handleTaskFailure()
        if ($currentStatus !== 'in_progress') {
            if (LOG_TASKS === true) $this->logger->log(
                'Task ' . $taskId . ' process failed (exit ' . strval($process->getExitCode()) . ') but worker already set status=' . strval($currentStatus),
                'INFO'
            );
            return;
        }

        // Worker didn't update - mark as failed from handler side
        $msg = 'Process exited with code ' . strval($process->getExitCode());
        $stderr = $process->getErrorOutput();
        if (!empty($stderr)) {
            $msg .= ': ' . mb_substr($stderr, -500);
        }
        $this->markTaskFailed($taskId, $msg);
    }

    /**
     * Mark a task as failed in the database.
     *
     * @param int $taskId Task ID.
     * @param string $message Error message.
     * @param int|null $staleBefore Recheck the cutoff under the task lock during stale cleanup.
     */
    private function markTaskFailed(int $taskId, string $message, ?int $staleBefore = null): void {
        $failedProcessType = DB::queryFirstField('SELECT process_type FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i', $taskId);
        if (in_array($failedProcessType, ['send_email', 'secure_send_email'], true)) {
            $message = 'Email delivery interrupted; acceptance is unknown. Check the provider before resending.';
        }
        $failedValues = [
            'is_in_progress' => -1,
            'finished_at' => time(),
            'status' => 'failed',
            'error_message' => mb_substr($message, 0, 1000),
        ];
        if ($failedProcessType === 'secure_send_email') {
            $failedValues['arguments'] = json_encode(['failed' => true, 'interrupted' => true]);
            try {
                secureSendEmailFinishTask($taskId, 'indeterminate', $failedValues, $this->settings, $staleBefore);
            } catch (RuntimeException) {
                // Finalization was rolled back. Stale cleanup can retry without resending.
                return;
            }
            if (LOG_TASKS === true) $this->logger->log('Task ' . $taskId . ' failed: ' . $message, 'ERROR');
            return;
        }
        DB::update(
            prefixTable('background_tasks'),
            $failedValues,
            'increment_id = %i',
            $taskId
        );
        if (LOG_TASKS === true) $this->logger->log('Task ' . $taskId . ' failed: ' . $message, 'ERROR');

        try {
            $task = DB::queryFirstRow(
                'SELECT process_type, arguments FROM ' . prefixTable('background_tasks') . ' WHERE increment_id = %i',
                $taskId
            );
            $processType = (string) ($task['process_type'] ?? '');
            $arguments = json_decode((string) ($task['arguments'] ?? ''), true);
            $arguments = is_array($arguments) ? $arguments : [];
            if ($processType === 'externalized_backup') {
                $this->upsertSettingValue('bck_externalized_last_status', 'failed');
                $this->upsertSettingValue('bck_externalized_last_message', mb_substr($message, 0, 500));
                $this->upsertSettingValue('bck_externalized_last_completed_at', (string)time());
                tpNotifyBackupFailure($taskId, 'externalized', $message);
            } elseif ($processType === 'database_backup' && (string) ($arguments['source'] ?? '') === 'scheduler') {
                $this->upsertSettingValue('bck_scheduled_last_status', 'failed');
                $this->upsertSettingValue('bck_scheduled_last_message', mb_substr($message, 0, 500));
                $this->upsertSettingValue('bck_scheduled_last_completed_at', (string)time());
                tpNotifyBackupFailure($taskId, 'scheduled', $message);
            }
        } catch (Throwable) {
            // best effort only
        }
    }

    /**
     * Gracefully stop all processes remaining in the pool (safety net for shutdown).
     */
    private function stopRunningProcesses(): void {
        foreach ($this->pool as $taskId => $entry) {
            $process = $entry['process'];
            if ($process->isRunning()) {
                try {
                    $process->stop(10);
                } catch (Throwable) {
                    // best effort
                }
                $this->markTaskFailed($taskId, 'Handler shutdown: process forcibly stopped');
            }
        }
        $this->pool = [];
    }

    /**
     * Count the number of pending tasks (not started and not finished).
     * @return int The number of pending tasks.
     */
    private function countPendingTasks(): int {
        return intval(DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('background_tasks') . '
            WHERE is_in_progress = 0
            AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)
            AND next_attempt_at <= UNIX_TIMESTAMP()'
        ));
    }

    /**
     * Whether an interrupted run of this task type can be resumed by its next run.
     *
     * @param string $processType The process_type value from background_tasks.
     * @return bool
     */
    private function isResumableTask(string $processType): bool {
        return in_array($processType, self::RESUMABLE_TASK_TYPES, true);
    }

    /**
     * Hand an interrupted resumable task back to the queue. Its next run replays the batch
     * it was in, and fails the task if that batch keeps being interrupted.
     *
     * @param int $taskId Task ID.
     * @param string $reason Why the run was interrupted.
     */
    private function requeueInterruptedTask(int $taskId, string $reason): void {
        DB::update(
            prefixTable('background_tasks'),
            [
                'is_in_progress' => 0,
                'status' => 'queued',
                'updated_at' => time(),
                'error_message' => mb_substr($reason, 0, 1000),
            ],
            'increment_id = %i',
            $taskId
        );
        if (LOG_TASKS === true) $this->logger->log('Task ' . $taskId . ' requeued: ' . $reason, 'WARNING');
    }

    /**
     * Determine whether a task type must run exclusively (no other task in parallel).
     * Exclusive tasks perform bulk operations across many rows or have global side-effects.
     *
     * @param string $processType The process_type value from background_tasks.
     * @return bool
     */
    private function isExclusiveTask(string $processType): bool {
        return in_array($processType, [
            'create_user_keys',            // bulk delete + regenerate all sharekeys for a user
            'phpseclibv3_migration',       // iterates all sharekeys for a user
            'migrate_user_personal_items', // modifies personal item sharekeys
            'database_backup',             // disconnects users, heavy I/O
            'externalized_backup',         // disconnects users, heavy I/O
            'restore_missing_sharekeys',   // iterates all sharekeys tables
        ], true);
    }

    /**
     * Extract a resource key from a task for conflict detection.
     * Two tasks with the same resource key must not run in parallel.
     * Returns null for exclusive tasks (handled separately) and for
     * independent tasks that never conflict.
     *
     * @param array $task Task row with 'process_type' and 'arguments'.
     * @return string|null Resource key or null if not applicable.
     */
    private function getResourceKey(array $task): ?string {
        // Exclusive tasks are handled by isExclusiveTask(), no key needed
        if ($this->isExclusiveTask($task['process_type'])) {
            return null;
        }

        $args = json_decode($task['arguments'] ?? '', true);
        if (!is_array($args)) {
            $args = [];
        }

        switch ($task['process_type']) {
            case 'new_item':
            case 'item_copy':
            case 'update_item':
            case 'item_update_create_keys':
                return 'item:' . strval($args['item_id'] ?? 0);

            case 'user_build_cache_tree':
                return 'user:' . strval($args['user_id'] ?? 0);

            case 'send_email':
            case 'secure_send_email':
                // Emails never conflict with each other
                return null;

            case 'lapr_ssh_test':
            case 'lapr_discover':
                $endpointId = (int) ($args['endpoint_id'] ?? 0);
                return $endpointId > 0 ? 'lapr-endpoint:' . $endpointId : null;

            case 'lapr_rotation':
                $endpointId = (int) ($task['lapr_endpoint_id'] ?? 0);
                return $endpointId > 0 ? 'lapr-endpoint:' . $endpointId : null;

            default:
                // Unknown type: use task ID as unique key (never conflicts)
                return null;
        }
    }

    /**
     * Perform maintenance tasks.
     * This method cleans up old items, expired tokens, and finished tasks.
     */
    private function performMaintenanceTasks(): void {
        $this->cleanMultipleItemsEdition();
        $this->cleanMultipleKbEdition();
        $this->handleItemTokensExpiration();
        $this->handleKbTokensExpiration();
        $this->cleanOldFinishedTasks();
        $this->cleanOldImportFiles();
        $this->cleanLAPRMaintenance();
    }

    /**
     * LAPR maintenance (Point 5/7): purge audit-log rows past the retention
     * window (lapr_audit_retention_days; 0 = keep forever) and stale rate-limit
     * rows (window expired and not currently blocked), and release the managed
     * accounts that endpoint deletion left paused in earlier releases.
     *
     * @return void
     */
    private function cleanLAPRMaintenance(): void
    {
        // Those accounts kept their items locked with no way to remove them.
        // Idempotent: nothing to do once every deleted endpoint is clean.
        try {
            $releasedAccounts = laprReleaseAccountsOfDeletedEndpoints(TP_USER_ID);
            if ($releasedAccounts > 0 && LOG_TASKS === true) {
                $this->logger->log('LAPR: released ' . $releasedAccounts . ' account(s) of deleted endpoints', 'INFO');
            }
        } catch (Throwable $e) {
            if (LOG_TASKS === true) {
                $this->logger->log('LAPR account release skipped: ' . $e->getMessage(), 'INFO');
            }
        }

        $retentionDays = (int) $this->getSettingValue('lapr_audit_retention_days', '365', 'admin');
        if ($retentionDays > 0) {
            $cutoff = date('Y-m-d H:i:s', time() - $retentionDays * 86400);
            try {
                DB::query(
                    'DELETE FROM ' . prefixTable('lapr_audit_log') . ' WHERE created_at < %s',
                    $cutoff
                );
            } catch (Throwable $e) {
                if (LOG_TASKS === true) {
                    $this->logger->log('LAPR audit purge skipped: ' . $e->getMessage(), 'INFO');
                }
            }
        }

        // Purge stale rate-limit rows (window long expired and not blocked).
        try {
            DB::query(
                'DELETE FROM ' . prefixTable('lapr_rate_limit') . '
                 WHERE (blocked_until IS NULL OR blocked_until < %i)
                 AND window_start < %i',
                time(),
                time() - 86400
            );
        } catch (Throwable $e) {
            if (LOG_TASKS === true) {
                $this->logger->log('LAPR rate-limit purge skipped: ' . $e->getMessage(), 'INFO');
            }
        }
    }

    /**
     * Clean up multiple items edition.
     * This method removes duplicate entries in the items_edition table.
     */
    private function cleanMultipleItemsEdition(): void {
        DB::query(
            'DELETE i1 FROM ' . prefixTable('items_edition') . ' i1
            JOIN (
                SELECT user_id, item_id, MIN(timestamp) AS oldest_timestamp
                FROM ' . prefixTable('items_edition') . '
                GROUP BY user_id, item_id
            ) i2 ON i1.user_id = i2.user_id AND i1.item_id = i2.item_id
            WHERE i1.timestamp > i2.oldest_timestamp'
        );
    }

    /**
     * Clean up multiple KB edition locks.
     * This method removes duplicate entries in the kb_edition table.
     */
    private function cleanMultipleKbEdition(): void {
        DB::query(
            'DELETE k1 FROM ' . prefixTable('kb_edition') . ' k1
            JOIN (
                SELECT user_id, kb_id, MIN(timestamp) AS oldest_timestamp
                FROM ' . prefixTable('kb_edition') . '
                GROUP BY user_id, kb_id
            ) k2 ON k1.user_id = k2.user_id AND k1.kb_id = k2.kb_id
            WHERE k1.timestamp > k2.oldest_timestamp'
        );
    }

    /**
     * Handle item tokens expiration.
     * This method emits edition_stopped events for stale locks, then removes them.
     */
    private function handleItemTokensExpiration(): void {
        // Use heartbeat timeout: locks not renewed within the timeout are considered stale
        $heartbeatTimeout = defined('EDITION_LOCK_HEARTBEAT_TIMEOUT')
            ? EDITION_LOCK_HEARTBEAT_TIMEOUT
            : 300;

        $cutoff = time() - $heartbeatTimeout;

        // Fetch stale locks with item and user info before deleting,
        // so we can notify connected clients to remove lock badges
        $staleLocks = DB::query(
            'SELECT ie.item_id, ie.user_id, i.id_tree AS folder_id, i.label, u.login
             FROM ' . prefixTable('items_edition') . ' ie
             JOIN ' . prefixTable('items') . ' i ON ie.item_id = i.id
             JOIN ' . prefixTable('users') . ' u ON ie.user_id = u.id
             WHERE ie.timestamp < %i',
            $cutoff
        );

        foreach ($staleLocks as $lock) {
            emitEditionLockEvent(
                'stopped',
                intval($lock['item_id']),
                intval($lock['folder_id']),
                strval($lock['login']),
                intval($lock['user_id'])
            );
        }

        DB::query(
            'DELETE FROM ' . prefixTable('items_edition') . '
            WHERE timestamp < %i',
            $cutoff
        );
    }

    /**
     * Handle KB edition lock expiration.
     * This method emits kb_edition_stopped events for stale locks, then removes them.
     */
    private function handleKbTokensExpiration(): void {
        $heartbeatTimeout = defined('EDITION_LOCK_HEARTBEAT_TIMEOUT')
            ? EDITION_LOCK_HEARTBEAT_TIMEOUT
            : 300;

        $cutoff = time() - $heartbeatTimeout;

        $staleLocks = DB::query(
            'SELECT ke.kb_id, ke.user_id, u.login
             FROM ' . prefixTable('kb_edition') . ' ke
             LEFT JOIN ' . prefixTable('users') . ' u ON ke.user_id = u.id
             WHERE ke.timestamp < %i',
            $cutoff
        );

        foreach ($staleLocks as $lock) {
            emitKbEditionLockEvent(
                'stopped',
                intval($lock['kb_id']),
                strval($lock['login'] ?? ''),
                intval($lock['user_id'])
            );
        }

        DB::query(
            'DELETE FROM ' . prefixTable('kb_edition') . '
            WHERE timestamp < %i',
            $cutoff
        );
    }

    /**
     * Clean up old finished tasks.
     * This method removes tasks that have been completed for too long.
     */
    private function cleanOldFinishedTasks(): void {
        // Timestamp cutoff for removal
        $cutoffTimestamp = time() - $this->maxTimeBeforeRemoval;
    
        // 1. Get all finished tasks older than the cutoff timestamp
        //    and that are not in progress. 'cancelled' covers the tasks closed
        //    without execution (LAPR module disabled, managed account removed);
        //    they are finished too and must be purged like completed ones.
        $tasks = DB::query(
            'SELECT increment_id FROM ' . prefixTable('background_tasks') . '
            WHERE status IN %ls AND is_in_progress = %i AND finished_at < %i',
            ['completed', 'cancelled'],
            -1,
            $cutoffTimestamp
        );
        
        if (empty($tasks)) {
            return;
        }
    
        $taskIds = array_column($tasks, 'increment_id');
    
        // 2. Delete all subtasks related to these tasks
        DB::query(
            'DELETE FROM ' . prefixTable('background_subtasks') . '
            WHERE task_id IN %ls',
            $taskIds
        );
    
        // 3. Delete the tasks themselves
        DB::query(
            'DELETE FROM ' . prefixTable('background_tasks') . '
            WHERE increment_id IN %ls',
            $taskIds
        );
    
        if (LOG_TASKS=== true) $this->logger->log('Old finished tasks cleaned: ' . count($taskIds), 'INFO');
    }

    /**
     * Clean old temporary import files that were not deleted after failed imports
     * Removes files older than a specified threshold from both filesystem and database
     *
     * @return void
     */
    private function cleanOldImportFiles(): void
    {
        try {
            // Define threshold for old files (1 hour by default)
            $thresholdTimestamp = time() - (1 * 3600);
            
            // Statistics for logging
            $stats = [
                'total_found' => 0,
                'files_deleted' => 0,
                'db_entries_deleted' => 0,
                'errors' => 0
            ];

            // Retrieve all temp_file entries from database
            $tempFiles = DB::query(
                'SELECT increment_id, intitule, valeur
                FROM %l
                WHERE type = %s',
                prefixTable('misc'),
                'temp_file'
            );

            $stats['total_found'] = count($tempFiles);

            if (empty($tempFiles)) {
                if (LOG_TASKS=== true) $this->logger->log('TeamPass Background Task: No temporary import files found in database', 'INFO');
                return;
            }

            foreach ($tempFiles as $fileEntry) {
                $entryId = intval($fileEntry['increment_id']);
                // intitule holds "<timestamp>_<uploader id>_<random>"; legacy rows hold the bare timestamp.
                $timestamp = tempFileUploadTimestamp(strval($fileEntry['intitule']));
                $fileName = strval($fileEntry['valeur']);

                // Validate timestamp format
                if ($timestamp <= 0) {
                    if (LOG_TASKS=== true) $this->logger->log("TeamPass Background Task: Invalid timestamp for temp_file entry ID {$entryId}: {$timestamp}", 'INFO');
                    $stats['errors']++;
                    continue;
                }

                // Check if file is old enough to be deleted
                if ($timestamp > $thresholdTimestamp) {
                    // File is still recent, skip deletion
                    continue;
                }

                // Construct full file path
                $filePath = './files/' . $fileName;

                // Attempt to delete file from filesystem
                $fileDeleted = $this->deleteImportFile($filePath, $entryId);
                
                if ($fileDeleted) {
                    $stats['files_deleted']++;
                }

                // Delete database entry regardless of file deletion result
                // (file might already be deleted manually)
                try {
                    DB::delete(
                        prefixTable('misc'),
                        'increment_id = %i',
                        $entryId
                    );
                    $stats['db_entries_deleted']++;
                } catch (Exception $e) {
                    if (LOG_TASKS=== true) $this->logger->log(
                        "TeamPass Background Task: Failed to delete temp_file entry ID {$entryId} from database: " . $e->getMessage(),
                        'INFO'
                    );
                    $stats['errors']++;
                }
            }

            // Log final statistics
            if (LOG_TASKS=== true) $this->logger->log(
                sprintf(
                    'TeamPass Background Task: Import files cleanup completed - Found: %d, Files deleted: %d, DB entries deleted: %d, Errors: %d',
                    $stats['total_found'],
                    $stats['files_deleted'],
                    $stats['db_entries_deleted'],
                    $stats['errors']
                )
                , 'INFO'
            );

        } catch (Exception $e) {
            if (LOG_TASKS=== true) $this->logger->log(
                "TeamPass Background Task: Critical error in cleanOldImportFiles(): " . $e->getMessage(),
                'INFO'
            );
        }
    }

    /**
     * Delete a single import file with proper error handling
     *
     * @param string $filePath Path to the file to delete
     * @param int $entryId Database entry ID (for logging purposes)
     * @return bool True if file was deleted successfully or doesn't exist, false on error
     */
    private function deleteImportFile(string $filePath, int $entryId): bool
    {
        // Check if file exists
        if (!file_exists($filePath)) {
            // File already deleted or never existed, consider as success
            return true;
        }

        // Verify it's actually a file (not a directory)
        if (!is_file($filePath)) {
            if (LOG_TASKS=== true) $this->logger->log(
                "TeamPass Background Task: Path is not a file (entry ID {$entryId}): {$filePath}",
                'INFO'
            );
            return false;
        }

        // Check write permissions
        if (!is_writable($filePath)) {
            if (LOG_TASKS=== true) $this->logger->log(
                "TeamPass Background Task: File is not writable, cannot delete (entry ID {$entryId}): {$filePath}",
                'INFO'
            );
            return false;
        }

        // Attempt deletion
        if (unlink($filePath) === false) {
            if (LOG_TASKS=== true) $this->logger->log(
                "TeamPass Background Task: Failed to delete file (entry ID {$entryId}): {$filePath}",
                'INFO'
            );
            return false;
        }

        return true;
    }
}



// Main execution
try {
    $configManager = new ConfigManager();
    $settings = $configManager->getAllSettings();

    // New code must not run against an older schema: between the deployment of new files and
    // their upgrade (web wizard or app/scripts/upgrade-cli.php), and after a command-line revert
    // that left the new files in place, every task would query columns that do not exist yet.
    if (defined('TP_VERSION') === true
        && ((string) ($settings['teampass_version'] ?? '') !== TP_VERSION
            || tpSchemaUpgradeRequired(
                (int) ($settings['upgrade_timestamp'] ?? 0),
                (string) ($settings['teampass_schema_level'] ?? ''),
                (int) UPGRADE_MIN_DATE
            ) === true)
    ) {
        exit(0);
    }

    $tasksHandler = new BackgroundTasksHandler($settings);
    $tasksHandler->processBackgroundTasks();
} catch (Exception $e) {
    error_log('Teampass Background Tasks Error: ' . $e->getMessage());
}
