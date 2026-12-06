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
 * @file      UserHandlerTrait.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\Language\Language;

trait UserHandlerTrait {
    /**
     * getOwnerInfos() results already resolved by this task, keyed by its arguments.
     * @var array<string, array>
     */
    private array $ownerInfosCache = [];

    /**
     * Handle user build cache tree
     * @param array $arguments Useful arguments for the task
     * @return void
     */
    private function handleUserBuildCacheTree(array $arguments): void {
        performVisibleFoldersHtmlUpdate($arguments['user_id']);
    }


    /**
     * Generate user keys
     *
     * Runs in time slices: the work grows with the whole vault and can outlast the task time
     * limit, at which the handler kills the process. A slice stops before that limit and hands
     * the task back to the handler, which launches the next slice; the batches already done are
     * kept.
     *
     * @param array $arguments Arguments nécessaires pour la création des clés
     * @return void
     */
    private function generateUserKeys(array $arguments): void {
        // A previous slice may have been killed in the middle of a batch
        $this->recoverInterruptedUserKeysSubtasks();
        if (DB::queryFirstField(
            'SELECT 1 FROM ' . prefixTable('background_subtasks') . ' WHERE task_id = %i AND status = %s LIMIT 1',
            $this->taskId,
            'failed'
        ) !== null) {
            throw new RuntimeException('User key distribution still has a failed batch. Retry it before completing the task.');
        }

        // Get all subtasks related to this task
        $subtasks = DB::query(
            'SELECT * FROM ' . prefixTable('background_subtasks') . ' WHERE task_id = %i AND is_in_progress = 0 ORDER BY `task` ASC',
            $this->taskId
        );

        // Process each subtask, as long as the slowest one seen still fits in the slice
        $sliceStart = time();
        $deadline = userKeysTaskSliceDeadline((int) ($this->settings['task_maximum_run_time'] ?? 600));
        $slowestBatch = 0;
        $batchesInSlice = 0;
        foreach ($subtasks as $subtask) {
            if (userKeysTaskShouldYield(time() - $sliceStart, $slowestBatch, $deadline, $batchesInSlice) === true) {
                $this->yieldUserKeysTask($batchesInSlice);
                return;
            }

            if (LOG_TASKS=== true) $this->logger->log("Processing subtask " . strval($subtask['increment_id']) . " for task {$this->taskId}");
            $batchStart = time();
            $this->processGenerateUserKeysSubtask($subtask, $arguments);
            $slowestBatch = max($slowestBatch, time() - $batchStart);
            $batchesInSlice++;

            // Heartbeat: a live slice must not look stale to cleanupStaleTasks()
            DB::update(
                prefixTable('background_tasks'),
                ['updated_at' => time()],
                'increment_id = %i',
                $this->taskId
            );
        }

        // A worker can exit after committing the final batch but before recording completion.
        if (DB::queryFirstField(
            'SELECT 1 FROM ' . prefixTable('background_subtasks') . '
            WHERE task_id = %i AND status = %s AND JSON_UNQUOTE(JSON_EXTRACT(task, "$.step")) = %s LIMIT 1',
            $this->taskId,
            'completed',
            'step99'
        ) === null) {
            throw new RuntimeException('User key distribution has no completed final batch.');
        }
    }


    /**
     * End this slice and hand the task back to the handler, which launches the next one.
     * Same contract as the subtask re-queue of processSubTasks(): execute() honours
     * $deferCompletion and leaves the task open.
     * @param int $batchesInSlice Batches processed by this slice
     * @return void
     */
    private function yieldUserKeysTask(int $batchesInSlice): void {
        DB::update(
            prefixTable('background_tasks'),
            [
                'is_in_progress' => 0,
                'status' => 'queued',
                'updated_at' => time(),
            ],
            'increment_id = %i',
            $this->taskId
        );
        $this->deferCompletion = true;

        // The handler that launched this slice is still polling: relaunch without waiting for cron
        tpWriteBackgroundTasksTrigger();

        if (LOG_TASKS=== true) $this->logger->log("Task {$this->taskId} yielded after its time slice ({$batchesInSlice} batch(es) done)", 'INFO');
    }


    /**
     * Replay the batch a killed slice left "in progress".
     *
     * Safe: the task is exclusive and a worker process runs a single task, so nothing else is
     * working on these subtasks; and every batch upserts its sharekeys, a killed one having its
     * transaction rolled back. A batch interrupted too many times can never fit in the time
     * limit: the task fails with what the administrator has to change.
     * @return void
     * @throws Exception When a batch has used up its replays
     */
    private function recoverInterruptedUserKeysSubtasks(): void {
        $interrupted = DB::query(
            'SELECT increment_id, task, retry_count, max_retries
            FROM ' . prefixTable('background_subtasks') . '
            WHERE task_id = %i AND is_in_progress = 1',
            $this->taskId
        );

        foreach ($interrupted as $subtask) {
            $retryCount = (int) $subtask['retry_count'];
            if (userKeysTaskInterruptedBatchDecision($retryCount, (int) $subtask['max_retries']) === 'requeue') {
                DB::update(
                    prefixTable('background_subtasks'),
                    [
                        'is_in_progress' => 0,
                        'status' => 'queued',
                        'retry_count' => $retryCount + 1,
                        'updated_at' => time(),
                        'error_message' => 'Interrupted by the task time limit, replayed',
                    ],
                    'increment_id = %i',
                    $subtask['increment_id']
                );
                $this->logger->log("Task {$this->taskId}: subtask {$subtask['increment_id']} was interrupted, replayed (attempt " . ($retryCount + 1) . ')', 'WARNING');
                continue;
            }

            $taskData = json_decode((string) $subtask['task'], true);
            $message = sprintf(
                'Batch %s was interrupted %d times by the task time limit (%d s). Raise "Maximum time a script is allowed to run" or lower "maximum_number_of_items_to_treat", then ask the user to sign in again.',
                (string) (is_array($taskData) === true ? ($taskData['step'] ?? '') : ''),
                $retryCount + 1,
                (int) ($this->settings['task_maximum_run_time'] ?? 600)
            );
            DB::update(
                prefixTable('background_subtasks'),
                [
                    'is_in_progress' => -1,
                    'finished_at' => time(),
                    'updated_at' => time(),
                    'status' => 'failed',
                    'error_message' => $message,
                ],
                'increment_id = %i',
                $subtask['increment_id']
            );
            throw new Exception($message);
        }
    }


    /**
     * Process a subtask for generating user keys.
     * @param array $subtask The subtask to process.
     * @param array $arguments Arguments for the task.
     * @return void
     */
    private function processGenerateUserKeysSubtask(array $subtask, array $arguments): void {
        $taskData = json_decode($subtask['task'], true);
        $subtaskId = (int) $subtask['increment_id'];
        // Keep the running marker outside the batch transaction so an interrupted worker can be replayed.
        DB::update(prefixTable('background_subtasks'), [
            'is_in_progress' => 1,
            'updated_at' => time(),
            'status' => 'in progress',
        ], 'increment_id = %i', $subtaskId);

        try {
            DB::startTransaction();
            $account = DB::queryFirstRow(
                'SELECT ongoing_process_id, public_key FROM ' . prefixTable('users') . '
                WHERE id = %i AND deleted_at IS NULL FOR UPDATE',
                (int) $arguments['new_user_id']
            );
            if ($account === null || (int) $account['ongoing_process_id'] !== $this->taskId
                || (isset($arguments['target_public_key_hash'])
                    && !hash_equals((string) $arguments['target_public_key_hash'], hash('sha256', (string) $account['public_key'])))
            ) {
                throw new RuntimeException('User key distribution was superseded by a different task or key pair.');
            }

            if (LOG_TASKS=== true) $this->logger->log("Subtask is in progress: " . strval($taskData['step'] ?? ''), 'INFO');
            switch ($taskData['step'] ?? '') {
                case 'step0':
                    $this->generateNewUserStep0($arguments);
                    break;
                case 'step20':
                    $this->generateNewUserStep20($taskData, $arguments);
                    break;
                case 'step30':
                    $this->generateNewUserStep30($taskData, $arguments);
                    break;
                case 'step40':
                    $this->generateNewUserStep40($taskData, $arguments);
                    break;
                case 'step50':
                    $this->generateNewUserStep50($taskData, $arguments);
                    break;
                case 'step60':
                    $this->generateNewUserStep60($taskData, $arguments);
                    break;
                case 'step70':
                    $this->generateNewUserStep70($taskData, $arguments);
                    break;
                case 'step99':
                    if (DB::queryFirstField(
                        'SELECT 1 FROM ' . prefixTable('background_subtasks') . '
                        WHERE task_id = %i AND increment_id <> %i
                        AND (is_in_progress <> -1 OR status IS NULL OR status <> %s) LIMIT 1',
                        $this->taskId,
                        $subtaskId,
                        'completed'
                    ) !== null) {
                        throw new RuntimeException('User key distribution still has unfinished batches.');
                    }
                    $this->generateNewUserStep99($arguments);
                    break;
                default:
                    throw new Exception("Type of subtask unknown: {$this->processType}");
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
                $subtaskId
            );
            DB::commit();
        } catch (Throwable $e) {
            if (DB::transactionDepth() > 0) {
                DB::rollback();
            }
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'User key batch failed (' . get_class($e) . ').';
            DB::update(
                prefixTable('background_subtasks'),
                [
                    'is_in_progress' => -1,
                    'finished_at' => time(),
                    'updated_at' => time(),
                    'status' => 'failed',
                    'error_message' => $message,
                ],
                'increment_id = %i',
                $subtaskId
            );

            $this->logger->log("Subtask {$subtaskId} failure: " . $message, 'ERROR');
            throw new RuntimeException($message, 0, $e);
        }
    }
    

    /**
     * Generate new user keys - step 0
     * @param array $arguments Arguments for the task
     * @return void
     */
    private function generateNewUserStep0(array $arguments): void {
        // CLear old sharekeys
        if ($arguments['user_self_change'] === 0) {
            if (LOG_TASKS=== true) $this->logger->log("Deleting old sharekeys for user {$arguments['new_user_id']}", 'INFO');
            deleteUserObjetsKeys($arguments['new_user_id'], $this->settings);
        }
    }


    /**
     * Generate new user keys
     * @param array $taskData Task data
     * @param array $arguments Arguments for the task
     */
    private function generateNewUserStep20(array $taskData, array $arguments): void {
        // get user private key
        $ownerInfo = isset($arguments['owner_id']) && isset($arguments['creator_pwd'])
            ? $this->getOwnerInfos($arguments['owner_id'], $arguments['creator_pwd'])
            : null;
        $this->assertOwnerPrivateKeyOpens($ownerInfo);
        $userInfo = $this->getOwnerInfos(
            $arguments['new_user_id'],
            empty($arguments['new_user_pwd']) === false ? $arguments['new_user_pwd'] : $arguments['new_user_code'],
            ((int) ($arguments['only_personal_items'] ?? 0)) === 1 ? 1 : 0,
            $arguments['new_user_private_key'] ?? ''
        );
        $personalItemsRecovery = $this->isPersonalItemsRecovery($arguments);
        $tpUserPublicKey = $personalItemsRecovery === true ? $this->getTpUserPublicKey() : '';

        // Personal items of the OTHER users must never be re-keyed for this account: the
        // redistribution owner is TP_USER, which holds a recovery sharekey on every personal
        // item, so the "owner has no sharekey" test below is not a sufficient guard.
        $foreignPersonalFolders = getForeignPersonalFolderIds((int) $arguments['new_user_id']);

        // Loop on items
        $rows = DB::query(
            'SELECT id, pw, perso, id_tree
            FROM ' . prefixTable('items') . '
            ORDER BY id ASC
            LIMIT %i, %i',
            $taskData['index'],
            $taskData['nb']
        );

        $skippedObjects = [];
        foreach ($rows as $record) {
            // Item stored in another user's personal folder
            if (in_array((int) $record['id_tree'], $foreignPersonalFolders, true) === true) {
                continue;
            }

            // Personal items recovery: only the user's own personal items, from the previous key
            if ($personalItemsRecovery === true) {
                if ((int) $record['perso'] === 1) {
                    $this->rekeyPersonalSharekeyFromPreviousKey('sharekeys_items', (int) $record['id'], (int) $arguments['new_user_id'], $userInfo, $tpUserPublicKey);
                }
                continue;
            }

            // Get itemKey from current user
            $itemShareKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_items') . '
                WHERE object_id = %i AND user_id = %i',
                $record['id'],
                (int) $arguments['owner_id']
            );

            // do we have any input? (#3481)
            if ($itemShareKey === null || (string) $itemShareKey['share_key'] === '') {
                // Personal items of other users legitimately have no owner sharekey
                if ((int) $record['perso'] !== 1) {
                    $skippedObjects[] = (int) $record['id'];
                }
                continue;
            }
            
            if (!$this->distributeUserSharekey(
                'sharekeys_items',
                (int) $record['id'],
                (int) $arguments['new_user_id'],
                $itemShareKey,
                $ownerInfo,
                $userInfo['public_key']
            )) {
                $skippedObjects[] = (int) $record['id'];
            }
        }

        if (count($skippedObjects) > 0) {
            $this->logger->log('generateNewUserStep20: ' . count($skippedObjects) . ' item(s) skipped for user #' . $arguments['new_user_id'] . ' - owner #' . $arguments['owner_id'] . ' has a missing or unreadable reference sharekey for objects [' . implode(',', $skippedObjects) . ']', 'WARNING');
        }
    }


    /**
     * Generate new user keys - step 30
     * @param array $taskData Task data
     * @param array $arguments Arguments for the task
     * @return void
     */
    private function generateNewUserStep30(array $taskData, array $arguments): void {
        // get user private key
        $ownerInfo = isset($arguments['owner_id']) && isset($arguments['creator_pwd'])
            ? $this->getOwnerInfos($arguments['owner_id'], $arguments['creator_pwd'])
            : null;
        $this->assertOwnerPrivateKeyOpens($ownerInfo);
        $userInfo = $this->getOwnerInfos(
            $arguments['new_user_id'],
            $arguments['new_user_pwd'],
            ($arguments['only_personal_items'] ?? 0) === 1 ? 1 : 0,
            $arguments['new_user_private_key'] ?? ''
        );

        $personalItemsRecovery = $this->isPersonalItemsRecovery($arguments);
        $tpUserPublicKey = $personalItemsRecovery === true ? $this->getTpUserPublicKey() : '';

        // Password history of the OTHER users' personal items must stay out of scope (see step 20).
        $foreignPersonalFolders = getForeignPersonalFolderIds((int) $arguments['new_user_id']);

        // Loop on logs
        // LEFT JOIN so a log whose item no longer exists keeps being processed as before.
        $rows = DB::query(
            'SELECT l.increment_id, i.id_tree, i.perso
            FROM ' . prefixTable('log_items') . ' AS l
            LEFT JOIN ' . prefixTable('items') . ' AS i ON (i.id = l.id_item)
            WHERE l.raison LIKE "at_pw :%" AND l.encryption_type = "teampass_aes"
            ORDER BY l.increment_id ASC
            LIMIT ' . $taskData['index'] . ', ' . $taskData['nb']
        );
        $skippedObjects = [];
        foreach ($rows as $record) {
            // Log entry of an item stored in another user's personal folder
            if ($record['id_tree'] !== null
                && in_array((int) $record['id_tree'], $foreignPersonalFolders, true) === true
            ) {
                continue;
            }

            // Personal items recovery: only the log entries of the user's own personal items
            if ($personalItemsRecovery === true) {
                if ((int) ($record['perso'] ?? 0) === 1) {
                    $this->rekeyPersonalSharekeyFromPreviousKey('sharekeys_logs', (int) $record['increment_id'], (int) $arguments['new_user_id'], $userInfo, $tpUserPublicKey);
                }
                continue;
            }

            // Get itemKey from current user
            $currentUserKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_logs') . '
                WHERE object_id = %i AND user_id = %i',
                $record['increment_id'],
                $arguments['owner_id']
            );

            // do we have any input? (#3481)
            if ($currentUserKey === null || (string) $currentUserKey['share_key'] === '') {
                $skippedObjects[] = (int) $record['increment_id'];
                continue;
            }

            if (!$this->distributeUserSharekey(
                'sharekeys_logs',
                (int) $record['increment_id'],
                (int) $arguments['new_user_id'],
                $currentUserKey,
                $ownerInfo,
                $userInfo['public_key']
            )) {
                $skippedObjects[] = (int) $record['increment_id'];
            }
        }

        if (count($skippedObjects) > 0) {
            $this->logger->log('generateNewUserStep30: ' . count($skippedObjects) . ' log entry(ies) skipped for user #' . $arguments['new_user_id'] . ' - owner #' . $arguments['owner_id'] . ' has a missing or unreadable reference sharekey for objects [' . implode(',', $skippedObjects) . ']', 'WARNING');
        }
    }


    /**
     * Generate new user keys - step 40
     * @param array $taskData Task data
     * @param array $arguments Arguments for the task
     * @return void
     */
    private function generateNewUserStep40(array $taskData, array $arguments): void {
        // get user private key
        $ownerInfo = isset($arguments['owner_id']) && isset($arguments['creator_pwd'])
            ? $this->getOwnerInfos($arguments['owner_id'], $arguments['creator_pwd'])
            : null;
        $this->assertOwnerPrivateKeyOpens($ownerInfo);
        $userInfo = $this->getOwnerInfos(
            $arguments['new_user_id'],
            $arguments['new_user_pwd'],
            ($arguments['only_personal_items'] ?? 0) === 1 ? 1 : 0,
            $arguments['new_user_private_key'] ?? ''
        );

        $personalItemsRecovery = $this->isPersonalItemsRecovery($arguments);
        $tpUserPublicKey = $personalItemsRecovery === true ? $this->getTpUserPublicKey() : '';

        // Custom fields of the OTHER users' personal items must stay out of scope (see step 20).
        $foreignPersonalFolders = getForeignPersonalFolderIds((int) $arguments['new_user_id']);

        // Loop on fields
        // LEFT JOIN so a field whose item no longer exists keeps being processed as before.
        $rows = DB::query(
            'SELECT c.id, i.id_tree, i.perso
            FROM ' . prefixTable('categories_items') . ' AS c
            LEFT JOIN ' . prefixTable('items') . ' AS i ON (i.id = c.item_id)
            WHERE c.encryption_type = "teampass_aes"
            ORDER BY c.id ASC
            LIMIT %i, %i',
            $taskData['index'],
            $taskData['nb']
        );
        $skippedObjects = [];
        foreach ($rows as $record) {
            // Field of an item stored in another user's personal folder
            if ($record['id_tree'] !== null
                && in_array((int) $record['id_tree'], $foreignPersonalFolders, true) === true
            ) {
                continue;
            }

            // Personal items recovery: only the custom fields of the user's own personal items
            if ($personalItemsRecovery === true) {
                if ((int) ($record['perso'] ?? 0) === 1) {
                    $this->rekeyPersonalSharekeyFromPreviousKey('sharekeys_fields', (int) $record['id'], (int) $arguments['new_user_id'], $userInfo, $tpUserPublicKey);
                }
                continue;
            }

            // Get itemKey from current user
            $currentUserKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_fields') . '
                WHERE object_id = %i AND user_id = %i',
                $record['id'],
                $arguments['owner_id']
            );

            // do we have any input?
            if ($currentUserKey === null || (string) $currentUserKey['share_key'] === '') {
                $skippedObjects[] = (int) $record['id'];
                continue;
            }
            
            if (!$this->distributeUserSharekey(
                'sharekeys_fields',
                (int) $record['id'],
                (int) $arguments['new_user_id'],
                $currentUserKey,
                $ownerInfo,
                $userInfo['public_key']
            )) {
                $skippedObjects[] = (int) $record['id'];
            }
        }

        if (count($skippedObjects) > 0) {
            $this->logger->log('generateNewUserStep40: ' . count($skippedObjects) . ' field(s) skipped for user #' . $arguments['new_user_id'] . ' - owner #' . $arguments['owner_id'] . ' has a missing or unreadable reference sharekey for objects [' . implode(',', $skippedObjects) . ']', 'WARNING');
        }
    }


    /**
     * Generate new user keys - step 50
     * @param array $taskData Task data
     * @param array $arguments Arguments for the task
     * @return void
     */
    private function generateNewUserStep50(array $taskData, array $arguments): void {
        // Suggestions are not personal objects: nothing to recover
        if ($this->isPersonalItemsRecovery($arguments) === true) {
            return;
        }

        // get user private key
        $ownerInfo = isset($arguments['owner_id']) && isset($arguments['creator_pwd'])
            ? $this->getOwnerInfos($arguments['owner_id'], $arguments['creator_pwd'])
            : null;
        $this->assertOwnerPrivateKeyOpens($ownerInfo);
        $userInfo = $this->getOwnerInfos(
            $arguments['new_user_id'],
            $arguments['new_user_pwd'],
            ($arguments['only_personal_items'] ?? 0) === 1 ? 1 : 0,
            $arguments['new_user_private_key'] ?? ''
        );

        // Suggestions targeting the OTHER users' personal folders must stay out of scope (see step 20).
        $foreignPersonalFolders = getForeignPersonalFolderIds((int) $arguments['new_user_id']);

        // Loop on suggestions
        $rows = DB::query(
            'SELECT id, folder_id
            FROM ' . prefixTable('suggestion') . '
            ORDER BY id ASC
            LIMIT %i, %i',
            $taskData['index'],
            $taskData['nb']
        );
        $skippedObjects = [];
        foreach ($rows as $record) {
            // Suggestion targeting another user's personal folder
            if (in_array((int) $record['folder_id'], $foreignPersonalFolders, true) === true) {
                continue;
            }

            // Get itemKey from current user
            $currentUserKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_suggestions') . '
                WHERE object_id = %i AND user_id = %i',
                $record['id'],
                $arguments['owner_id']
            );

            // do we have any input? (#3481)
            if ($currentUserKey === null || (string) $currentUserKey['share_key'] === '') {
                $skippedObjects[] = (int) $record['id'];
                continue;
            }

            if (!$this->distributeUserSharekey(
                'sharekeys_suggestions',
                (int) $record['id'],
                (int) $arguments['new_user_id'],
                $currentUserKey,
                $ownerInfo,
                $userInfo['public_key']
            )) {
                $skippedObjects[] = (int) $record['id'];
            }
        }

        if (count($skippedObjects) > 0) {
            $this->logger->log('generateNewUserStep50: ' . count($skippedObjects) . ' suggestion(s) skipped for user #' . $arguments['new_user_id'] . ' - owner #' . $arguments['owner_id'] . ' has a missing or unreadable reference sharekey for objects [' . implode(',', $skippedObjects) . ']', 'WARNING');
        }
    }


    /**
     * Generate new user keys - step 60
     * @param array $taskData Task data
     * @param array $arguments Arguments for the task
     * @return void
     */
    private function generateNewUserStep60(array $taskData, array $arguments): void {
        // get user private key
        $ownerInfo = isset($arguments['owner_id']) && isset($arguments['creator_pwd'])
            ? $this->getOwnerInfos($arguments['owner_id'], $arguments['creator_pwd'])
            : null;
        $this->assertOwnerPrivateKeyOpens($ownerInfo);
        $userInfo = $this->getOwnerInfos(
            $arguments['new_user_id'],
            $arguments['new_user_pwd'],
            ($arguments['only_personal_items'] ?? 0) === 1 ? 1 : 0,
            $arguments['new_user_private_key'] ?? ''
        );
        $personalItemsRecovery = $this->isPersonalItemsRecovery($arguments);
        $tpUserPublicKey = $personalItemsRecovery === true ? $this->getTpUserPublicKey() : '';

        // Attachments of the OTHER users' personal items must stay out of scope (see step 20).
        $foreignPersonalFolders = getForeignPersonalFolderIds((int) $arguments['new_user_id']);

        // Loop on files
        $rows = DB::query(
            'SELECT f.id AS id, i.perso AS perso, i.id_tree AS id_tree
            FROM ' . prefixTable('files') . ' AS f
            INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = f.id_item
            WHERE f.status = "' . TP_ENCRYPTION_NAME . '"
            ORDER BY f.id ASC
            LIMIT %i, %i',
            $taskData['index'],
            $taskData['nb']
        ); //aes_encryption
        $skippedObjects = [];
        foreach ($rows as $record) {
            // File attached to an item stored in another user's personal folder
            if (in_array((int) $record['id_tree'], $foreignPersonalFolders, true) === true) {
                continue;
            }

            // Personal items recovery: only the attachments of the user's own personal items
            if ($personalItemsRecovery === true) {
                if (intval($record['perso']) === 1) {
                    $this->rekeyPersonalSharekeyFromPreviousKey('sharekeys_files', (int) $record['id'], (int) $arguments['new_user_id'], $userInfo, $tpUserPublicKey);
                }
                continue;
            }

            // Get itemKey from the owner (TP_USER), which also holds a recovery sharekey on the
            // user's personal attachments, exactly like step 20 does for personal items. The
            // user's own sharekey is still on the replaced key pair and cannot be opened here.
            $currentUserKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_files') . '
                WHERE object_id = %i AND user_id = %i',
                $record['id'],
                intval($arguments['owner_id'])
            );

            // do we have any input? (#3481)
            if ($currentUserKey === null || (string) $currentUserKey['share_key'] === '') {
                if (intval($record['perso']) === 0) {
                    $skippedObjects[] = (int) $record['id'];
                }
                continue;
            }

            if (!$this->distributeUserSharekey(
                'sharekeys_files',
                (int) $record['id'],
                (int) $arguments['new_user_id'],
                $currentUserKey,
                $ownerInfo,
                $userInfo['public_key']
            )) {
                $skippedObjects[] = (int) $record['id'];
            }
        }

        if (count($skippedObjects) > 0) {
            $this->logger->log('generateNewUserStep60: ' . count($skippedObjects) . ' file(s) skipped for user #' . $arguments['new_user_id'] . ' - owner #' . $arguments['owner_id'] . ' has a missing or unreadable reference sharekey for objects [' . implode(',', $skippedObjects) . ']', 'WARNING');
        }
    }


    /**
     * Generate new user keys - step 70 (passkeys)
     * @param array $taskData Task data
     * @param array $arguments Arguments for the task
     * @return void
     */
    private function generateNewUserStep70(array $taskData, array $arguments): void {
        $ownerInfo = isset($arguments['owner_id']) && isset($arguments['creator_pwd'])
            ? $this->getOwnerInfos($arguments['owner_id'], $arguments['creator_pwd'])
            : null;
        $this->assertOwnerPrivateKeyOpens($ownerInfo);
        $userInfo = $this->getOwnerInfos(
            $arguments['new_user_id'],
            $arguments['new_user_pwd'],
            ($arguments['only_personal_items'] ?? 0) === 1 ? 1 : 0,
            $arguments['new_user_private_key'] ?? ''
        );

        // Passkeys of the OTHER users' personal items must stay out of scope (see step 20).
        $foreignPersonalFolders = getForeignPersonalFolderIds((int) $arguments['new_user_id']);

        $rows = DB::query(
            'SELECT w.id AS id, i.perso AS perso, i.id_tree AS id_tree
            FROM ' . prefixTable('webauthn_credentials') . ' AS w
            INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = w.item_id
            ORDER BY w.id ASC
            LIMIT %i, %i',
            $taskData['index'],
            $taskData['nb']
        );
        $skippedObjects = [];
        foreach ($rows as $record) {
            if (in_array((int) $record['id_tree'], $foreignPersonalFolders, true) === true) {
                continue;
            }

            // Shared passkey: read through the owner. Personal passkey: through the user himself.
            $isPersonal = intval($record['perso']) === 1;
            $source = $isPersonal === true ? $userInfo : $ownerInfo;
            if ($source === null) {
                // Personal-items-only run: no owner, shared passkeys are out of scope.
                continue;
            }
            $currentUserKey = DB::queryFirstRow(
                'SELECT share_key, increment_id
                FROM ' . prefixTable('sharekeys_webauthn') . '
                WHERE object_id = %i AND user_id = %i',
                $record['id'],
                $isPersonal === true ? intval($arguments['new_user_id']) : intval($arguments['owner_id'])
            );
            if ($currentUserKey === null || (string) $currentUserKey['share_key'] === '') {
                if ($isPersonal === false) {
                    $skippedObjects[] = (int) $record['id'];
                }
                continue;
            }

            if ($isPersonal === false) {
                if (!$this->distributeUserSharekey(
                    'sharekeys_webauthn',
                    (int) $record['id'],
                    (int) $arguments['new_user_id'],
                    $currentUserKey,
                    $source,
                    $userInfo['public_key']
                )) {
                    $skippedObjects[] = (int) $record['id'];
                }
                continue;
            }

            $objectKey = decryptUserObjectKeyWithMigration(
                (string) $currentUserKey['share_key'],
                (string) $source['private_key'],
                (string) $source['public_key'],
                (int) $currentUserKey['increment_id'],
                'sharekeys_webauthn'
            );
            if (empty($objectKey) === true) {
                continue;
            }

            $this->writeUserSharekey('sharekeys_webauthn', (int) $record['id'], (int) $arguments['new_user_id'], $objectKey, $userInfo['public_key']);
        }

        if (count($skippedObjects) > 0) {
            $this->logger->log('generateNewUserStep70: ' . count($skippedObjects) . ' passkey(s) skipped for user #' . $arguments['new_user_id'] . ' - owner #' . $arguments['owner_id'] . ' has a missing or unreadable reference sharekey for objects [' . implode(',', $skippedObjects) . ']', 'WARNING');
        }
    }


    /**
     * Distribute a nonempty reference key, leaving the target sharekey untouched when the reference is unreadable.
     *
     * @param array<string, mixed> $reference Stored sharekey and its increment_id
     * @param array<string, string>|null $source Reference account key pair
     * @return bool Whether the reference was opened and distributed
     */
    private function distributeUserSharekey(
        string $table,
        int $objectId,
        int $userId,
        array $reference,
        ?array $source,
        string $targetPublicKey
    ): bool {
        if ($source === null) {
            throw new RuntimeException('User key distribution is missing its reference account.');
        }
        $objectKey = decryptUserObjectKeyWithMigration(
            (string) $reference['share_key'],
            $source['private_key'],
            $source['public_key'],
            (int) $reference['increment_id'],
            $table
        );
        if ($objectKey === '') {
            return false;
        }
        $this->writeUserSharekey($table, $objectId, $userId, $objectKey, $targetPublicKey);
        return true;
    }

    /**
     * Write an opened object key under the target public key or fail the batch.
     */
    private function writeUserSharekey(string $table, int $objectId, int $userId, string $objectKey, string $publicKey): void {
        if (insertOrUpdateSharekey(prefixTable($table), $objectId, $userId, encryptUserObjectKey($objectKey, $publicKey)) === false) {
            throw new RuntimeException("Could not write the sharekey for {$table} object {$objectId}.");
        }
    }

    /**
     * Generate new user keys - step 99
     * @param array $arguments Arguments for the task
     */
    private function generateNewUserStep99(array $arguments): void {
        $lang = new Language('english');
        
        // IF USER IS NOT THE SAME
        // When the creator and the target user are identical (admin regenerating their own keys),
        // skip the notification email but still mark the user as ready so the UI polling resolves.
        if (isset($arguments['owner_id']) && (int) $arguments['new_user_id'] === (int) $arguments['owner_id']) {
            DB::update(
                prefixTable('users'),
                [
                    'is_ready_for_usage' => 1,
                    'otp_provided' => isset($arguments['otp_provided_new_value']) && (int) $arguments['otp_provided_new_value'] === 1 ? 1 : 0,
                    'ongoing_process_id' => null,
                    'special' => 'none',
                    'updated_at' => time(),
                ],
                'id = %i AND ongoing_process_id = %i',
                (int) $arguments['new_user_id'],
                $this->taskId
            );
            return;
        }
        
        // update LOG
        logEvents(
            $this->settings,
            'user_mngt',
            'at_user_new_keys',
            TP_USER_ID,
            "",
            (string) $arguments['new_user_id']
        );

        // Personal items encryption only?
        if (($arguments['only_personal_items'] ?? 0) === 1) {
            // Set user as ready for usage
            DB::update(
                prefixTable('users'),
                array(
                    'ongoing_process_id' => NULL,
                    'special' => 'none',
                    'updated_at' => time(),
                ),
                'id = %i AND ongoing_process_id = %i',
                $arguments['new_user_id'],
                $this->taskId
            );
            return;
        }

        // if done then send email to new user
        // get user info
        $userInfo = DB::queryFirstRow(
            'SELECT u.email, u.login, u.auth_type, u.special, u.lastname, u.name, u.user_language
            FROM ' . prefixTable('users') . ' AS u
            WHERE u.id = %i',
            $arguments['new_user_id']
        );

        // Resolve language from the target user's preferences for outgoing emails
        $userLanguage = trim((string) ($userInfo['user_language'] ?? ''));
        if ($userLanguage === '' || $userLanguage === '0') {
            $userLanguage = (string) ($this->settings['default_language'] ?? 'english');
        }
        $lang = new Language($userLanguage);

        // SEND EMAIL TO USER depending on context
        // Config 1: new user is a local user
        // Config 2: new user is an LDAP user
        // Config 3: send new password
        // COnfig 4: send new encryption code
        if (isset($arguments['send_email']) === true && (int) $arguments['send_email'] === 1 && !empty($userInfo['email'])) {
            $receiverName = trim(
                (string) ($userInfo['name'] ?? '') . ' ' . (string) ($userInfo['lastname'] ?? '')
            );
            if ($receiverName === '') {
                $receiverName = (string) ($userInfo['login'] ?? '');
            }

            // Language key of the body to send. Legacy queued tasks may carry an already
            // translated text instead of a key; Language::get() returns its argument
            // unchanged when it matches no key, so both forms keep working.
            $emailBodyKey = empty($arguments['email_body']) === false
                ? (string) $arguments['email_body']
                : 'email_body_user_config_1';

            // An externally authenticated account (LDAP/SSO) receives no credential in
            // this email, so the subject must not announce one. Every other body
            // handled here shares the credentials subject, hence a single template
            // identifier: it only resolves the subject, never the body.
            $emailTemplateId = $emailBodyKey === 'email_body_user_config_2'
                ? 'user_account_ready'
                : 'user_keys_ready_credentials';

            $emailBody = $lang->get($emailBodyKey);
            $replacements = (array) filter_var_array(
                [
                    // '#lastname#' historically carries the FIRST name (users.name).
                    // Preserve it for existing templates.
                    '#lastname#' => $userInfo['name'] ?? '',
                    '#firstname#' => $userInfo['name'] ?? '',
                    '#login#' => $userInfo['login'] ?? '',
                ],
                FILTER_SANITIZE_FULL_SPECIAL_CHARS
            );
            if ($emailTemplateId === 'user_account_ready') {
                $loginUrl = '';
                foreach (['email_server_url', 'cpassman_url'] as $setting) {
                    $url = trim((string) ($this->settings[$setting] ?? ''));
                    if (preg_match('~^https?://~i', $url) === 1
                        && filter_var($url, FILTER_VALIDATE_URL) !== false
                        && parse_url($url, PHP_URL_USER) === null
                    ) {
                        $loginUrl = $url;
                        break;
                    }
                }
                if ($loginUrl === '') {
                    $emailBody = str_replace(' href="#tp_link#"', '', $emailBody);
                } elseif (!str_contains($emailBody, '#tp_link#') && !$lang->isCustomized($emailBodyKey)) {
                    // Older shipped translations still need a link until they are updated.
                    $emailBody .= '<br><br><a href="#tp_link#">'
                        . htmlspecialchars($lang->getShipped('open_website'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
                }
                $replacements['#tp_link#'] = htmlspecialchars($loginUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            sendMailToUser(
                filter_var($userInfo['email'], FILTER_SANITIZE_EMAIL),
                $emailBody,
                getEmailTemplateSubject($emailTemplateId, $lang),
                $replacements,
                false,
                $emailTemplateId === 'user_account_ready' ? '' : $arguments['new_user_pwd'],
                $receiverName
            );
        }

        /*
        // Does user has personal items?
        $personalItemsCount = DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . prefixTable('items') . '
            WHERE perso = 1 AND id IN (SELECT object_id FROM ' . prefixTable('sharekeys_items') . ' WHERE user_id = %i)',
            $arguments['new_user_id']
        );

        // Set user as ready for usage
        DB::update(
            prefixTable('users'),
            array(
                'is_ready_for_usage' => 1,
                'otp_provided' => isset($arguments['otp_provided_new_value']) === true && (int) $arguments['otp_provided_new_value'] === 1 ? $arguments['otp_provided_new_value'] : 0,
                'ongoing_process_id' => NULL,
                'special' => $personalItemsCount > 0 ? 'encrypt_personal_items' : 'none',
                'updated_at' => time(),
            ),
            'id = %i',
            $arguments['new_user_id']
        );
        */

        // If special status is generate-keys, switch to the expected post-generation state.
        if (isset($userInfo['special']) === true && $userInfo['special'] === 'generate-keys') {
            // Determine if user has personal items that need re-encryption
            $specialStatus = isset($arguments['final_special_after_generation']) === true
                && empty($arguments['final_special_after_generation']) === false
                ? (string) $arguments['final_special_after_generation']
                : 'none';

            if (
                $specialStatus === 'none'
                && isset($arguments['userHasToEncryptPersonalItemsAfter']) === true
                && (int) $arguments['userHasToEncryptPersonalItemsAfter'] === 1
            ) {
                // Only the personal items the generation could not re-key: those without a
                // TP_USER recovery sharekey are still on the previous key pair. Counting the
                // re-keyed ones too asked every user with personal items for a previous password.
                $personalItemsCount = DB::queryFirstField(
                    'SELECT COUNT(*)
                    FROM ' . prefixTable('items') . ' AS i
                    INNER JOIN ' . prefixTable('sharekeys_items') . ' AS s
                        ON (s.object_id = i.id AND s.user_id = %i AND s.share_key != "")
                    LEFT JOIN ' . prefixTable('sharekeys_items') . ' AS tp
                        ON (tp.object_id = i.id AND tp.user_id = %i AND tp.share_key != "")
                    WHERE i.perso = 1 AND tp.increment_id IS NULL',
                    $arguments['new_user_id'],
                    TP_USER_ID
                );
                if (intval($personalItemsCount) > 0) {
                    $specialStatus = 'encrypt_personal_items_with_new_password';
                }
            }

            DB::update(
                prefixTable('users'),
                array(
                    'is_ready_for_usage' => 1,
                    'otp_provided' => isset($arguments['otp_provided_new_value']) === true && (int) $arguments['otp_provided_new_value'] === 1 ? $arguments['otp_provided_new_value'] : 0,
                    'ongoing_process_id' => NULL,
                    'special' => $specialStatus,
                    'updated_at' => time(),
                ),
                'id = %i AND ongoing_process_id = %i',
                $arguments['new_user_id'],
                $this->taskId
            );
        }
    }
    

    /**
     * Get owner info
     *
     * Resolved once per task: every subtask (one batch of objects) asks again for the same two
     * accounts, and decrypting a v2 private key costs a PBKDF2 of 600k iterations - about half a
     * second, twice per batch, taken from the task time limit. Safe because a worker process
     * runs a single task, and no step of a key generation or migration changes the keys it reads.
     *
     * @param int $owner_id Owner ID
     * @param string $owner_pwd Owner password
     * @param int $only_personal_items 1 if only personal items, 0 else
     * @param string $owner_pwd Owner password
     * @return array Owner information
     */
    private function getOwnerInfos(int $owner_id, string $owner_pwd, ?int $only_personal_items = 0, ?string $owner_private_key = ''): array {
        $cacheKey = hash('sha256', (string) json_encode([$owner_id, $owner_pwd, (int) $only_personal_items, (string) $owner_private_key]));
        if (isset($this->ownerInfosCache[$cacheKey]) === true) {
            return $this->ownerInfosCache[$cacheKey];
        }

        $userInfo = DB::queryFirstRow(
            'SELECT u.pw, u.public_key, pk.private_key, u.login, u.name
            FROM ' . prefixTable('users') . ' AS u
            LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
            WHERE u.id = %i',
            $owner_id
        );

        // decrypt owner password 
        $pwd = cryption($owner_pwd, '','decrypt', $this->settings)['string'];

        // decrypt private key and send back
        if ((int) $only_personal_items === 1 && empty($owner_private_key) === false) {
            // Explicitely case where we only want personal items and where user has provided his private key
            return $this->ownerInfosCache[$cacheKey] = [
                'private_key' => cryption($owner_private_key, '','decrypt')['string'],
                'public_key' => $userInfo['public_key'],
                'login' => $userInfo['login'],
                'name' => $userInfo['name'],
            ];
        }else {
            // Normal case
            return $this->ownerInfosCache[$cacheKey] = [
                'private_key' => decryptPrivateKey($pwd, $userInfo['private_key']),
                'public_key' => $userInfo['public_key'],
                'login' => $userInfo['login'],
                'name' => $userInfo['name'],
            ];
        }
    }


    /**
     * Refuse to re-key a batch through an owner whose private key cannot be opened.
     * Every object key would decrypt to an empty string, and the batch would write sharekeys that
     * open nothing - over the user's own ones when the key pair is kept - while the task reports
     * success. Failing the batch writes nothing and records why on the subtask.
     * @param array|null $ownerInfo getOwnerInfos() result, null when the task has no owner
     * @return void
     * @throws Exception When the owner's private key is empty
     */
    private function assertOwnerPrivateKeyOpens(?array $ownerInfo): void {
        if ($ownerInfo !== null && (string) ($ownerInfo['private_key'] ?? '') === '') {
            throw new RuntimeException('The private key of the internal TP account cannot be opened, so no sharekey can be created. Repair it from Tools > Restore missing sharekeys, then generate the keys of this user again.');
        }
    }


    /**
     * Is this task the recovery of the user's personal items from a previous key pair?
     * Queued by queuePersonalItemsRecoveryTask(), with no owner: the source sharekey is the
     * user's own one, opened with the previous private key carried by the task.
     * @param array $arguments Arguments for the task
     * @return bool
     */
    private function isPersonalItemsRecovery(array $arguments): bool {
        return (int) ($arguments['only_personal_items'] ?? 0) === 1;
    }


    /**
     * Get the TP_USER public key
     * @return string Empty when TP_USER has no public key
     */
    private function getTpUserPublicKey(): string {
        return (string) DB::queryFirstField(
            'SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i',
            TP_USER_ID
        );
    }


    /**
     * Personal items recovery: re-key one personal object of the user from the previous key
     * pair to the current one (#5392).
     *
     * The user's own sharekey is opened with the previous private key and encrypted again with
     * the current public key. A sharekey the previous key cannot open is left untouched: it is
     * already on the current key pair (re-keyed through TP_USER), and overwriting it would
     * destroy a valid key. The TP_USER recovery sharekey is added when missing, so the next key
     * generation re-keys the object like any other personal object instead of stranding it again.
     *
     * @param string $table           Sharekeys table, without prefix
     * @param int    $objectId        Object ID in that table
     * @param int    $userId          Owner of the personal object
     * @param array  $userInfo        Previous private key and current public key (getOwnerInfos())
     * @param string $tpUserPublicKey TP_USER public key, '' to skip the backfill
     * @return void
     */
    private function rekeyPersonalSharekeyFromPreviousKey(string $table, int $objectId, int $userId, array $userInfo, string $tpUserPublicKey): void {
        $shareKey = (string) DB::queryFirstField(
            'SELECT share_key FROM ' . prefixTable($table) . ' WHERE object_id = %i AND user_id = %i',
            $objectId,
            $userId
        );
        if ($shareKey === '') {
            return;
        }

        $objectKey = decryptUserObjectKey($shareKey, (string) $userInfo['private_key']);
        if (empty($objectKey) === true) {
            return;
        }

        $this->writeUserSharekey($table, $objectId, $userId, $objectKey, (string) $userInfo['public_key']);

        if ($tpUserPublicKey === '') {
            return;
        }
        $tpUserHasShareKey = (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable($table) . ' WHERE object_id = %i AND user_id = %i AND share_key != ""',
            $objectId,
            TP_USER_ID
        );
        if ($tpUserHasShareKey === 0) {
            $this->writeUserSharekey($table, $objectId, (int) TP_USER_ID, $objectKey, $tpUserPublicKey);
        }
    }
}
