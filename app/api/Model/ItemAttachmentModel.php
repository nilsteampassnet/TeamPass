<?php

declare(strict_types=1);

/**
 * TeamPass API item attachments.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

require_once __DIR__ . '/FolderAccessModel.php';
require_once __DIR__ . '/ItemEditionModel.php';
require_once __DIR__ . '/../../sources/item_attachment_storage.php';
require_once __DIR__ . '/../../sources/attachment_pending_storage.php';

/** Expected rejection of an item attachment operation. */
final class ItemAttachmentApiRefusal extends RuntimeException
{
    /** Provide a safe public error and, for transient conflicts, a retry delay. */
    public function __construct(
        int $status,
        string $message,
        public readonly ?int $retryAfter = null,
        public readonly ?string $recoveryGeneration = null
    ) {
        parent::__construct($message, $status);
    }
}

/** Implements the JWT attachment operations against the vault's existing file tables. */
final class ItemAttachmentModel
{
    /** Read the live generation because CLI recovery cannot clear every PHP-FPM settings cache. */
    public function recoveryGeneration(bool $lock = false): string
    {
        $generation = (string) DB::queryFirstField(
            'SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s LIMIT 1'
                . ($lock ? ' LOCK IN SHARE MODE' : ''),
            'admin',
            'recovery_generation'
        );
        return $generation === '' ? 'initial' : $generation;
    }

    /** Reject writes or replays that belong to an earlier recovery generation. */
    public function requireRecoveryGeneration(string $expected, bool $lock = false): void
    {
        $generation = $this->recoveryGeneration($lock);
        if (!hash_equals($generation, $expected)) {
            throw new ItemAttachmentApiRefusal(
                409,
                'The vault was restored. Verify the current attachments before retrying.',
                recoveryGeneration: $generation
            );
        }
    }

    /** Load or recheck permissions on an active item, optionally inside a mutation transaction. */
    private function requireItem(int $itemId, int $userId, array $settings, bool $write = false, bool $lock = false): array
    {
        $item = DB::queryFirstRow(
            'SELECT id, id_tree, label, perso FROM ' . prefixTable('items') . '
            WHERE id = %i AND inactif = 0 AND (deleted_at IS NULL OR deleted_at = 0)' . ($lock ? ' FOR UPDATE' : ''),
            $itemId
        );
        if ($item === null) {
            throw new ItemAttachmentApiRefusal(404, 'Item not found.');
        }
        $access = (new FolderAccessModel())->getLiveItemAccess($item, $userId, $settings);
        if (!$access['read']) {
            throw new ItemAttachmentApiRefusal(404, 'Item not found.');
        }
        if ($write && !$access['edit']) {
            throw new ItemAttachmentApiRefusal(403, 'The item cannot be edited.');
        }
        return $item + ['personal' => $access['personal']];
    }

    /**
     * List the confirmed files of an authorized item.
     *
     * @return list<array{id: int, name: string, size: int}>
     */
    public function listForItem(int $itemId, int $userId, array $settings): array
    {
        $rows = $this->readAuthorized($itemId, $userId, $settings, static fn (): array => DB::query(
            'SELECT id, name, extension, size FROM ' . prefixTable('files') . '
            WHERE id_item = %i AND confirmed = 1 ORDER BY id',
            $itemId
        ));
        return array_map(static fn (array $file): array => [
            'id' => (int) $file['id'],
            'name' => itemAttachmentDisplayName((string) $file['name'], (string) $file['extension']),
            'size' => (int) $file['size'],
        ], $rows);
    }

    /** Resolve a confirmed file on the authorized item and retrieve only this caller's sharekey. */
    public function findForDownload(int $itemId, int $fileId, int $userId, array $settings): array
    {
        $file = $this->readAuthorized($itemId, $userId, $settings, static fn (): ?array => DB::queryFirstRow(
            'SELECT f.name, f.extension, f.file, f.status, f.size, s.share_key, s.increment_id AS sharekey_id
            FROM ' . prefixTable('files') . ' AS f
            LEFT JOIN ' . prefixTable('sharekeys_files') . ' AS s ON s.object_id = f.id AND s.user_id = %i
            WHERE f.id_item = %i AND f.id = %i AND f.confirmed = 1',
            $userId, $itemId, $fileId
        ));
        if ($file === null) {
            throw new ItemAttachmentApiRefusal(404, 'Attachment not found.');
        }
        return $file;
    }

    /**
     * Read rights and file rows from one snapshot even if the instance defaults to READ COMMITTED.
     * Disk I/O and network streaming occur after the transaction ends.
     *
     * @template T
     * @param Closure(array): T $read
     * @return T
     */
    private function readAuthorized(int $itemId, int $userId, array $settings, Closure $read, bool $write = false): mixed
    {
        DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        DB::startTransaction();
        try {
            $item = $this->requireItem($itemId, $userId, $settings, $write);
            $result = $read($item);
            DB::commit();
            return $result;
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
    }

    /** Remove one confirmed file, or acknowledge its earlier removal without touching the current files. */
    public function deleteAttachment(
        int $itemId,
        int $fileId,
        string $key,
        array $userData,
        array $settings,
        string $generation
    ): array {
        $userId = (int) $userData['id'];
        $item = $this->requireItem($itemId, $userId, $settings, true);
        $this->requireRemovalSession($item, $userData, $settings);
        $this->requireRecoveryGeneration($generation);
        $idempotency = new ApiIdempotencyModel();
        $reservation = $idempotency->reserve($userId, ApiIdempotencyModel::OPERATION_ITEM_ATTACHMENT_DELETE, $key, [
            'item_id' => $itemId,
            'file_id' => $fileId,
            'generation' => $generation,
        ]);
        if ($reservation['state'] === 'replay') {
            $this->readAuthorized($itemId, $userId, $settings, function (array $item) use ($generation, $userData, $settings): void {
                $this->requireRecoveryGeneration($generation);
                $this->requireRemovalSession($item, $userData, $settings);
                $this->requireApiUpdate((int) $userData['id']);
            }, true);
            return $reservation['response'] + ['replayed' => true];
        }
        if ($reservation['state'] === 'conflict') {
            throw new ItemAttachmentApiRefusal(409, 'Idempotency-Key was already used for a different removal.');
        }
        if ($reservation['state'] === 'processing') {
            throw new ItemAttachmentApiRefusal(409, 'This removal is still processing.', (int) $reservation['retry_after']);
        }

        $commitAttempted = false;
        try {
            // The guard owns the mutex until it goes out of scope, including during rollback.
            $guard = EditionLockGuard::acquire('items_edition', $itemId, 2);
            if ($guard === null) {
                throw new ItemAttachmentApiRefusal(409, 'Another operation on this item is in progress.', 1);
            }
            DB::startTransaction();
            $item = $this->lockForWrite($idempotency, $reservation, $generation, $itemId, $userData, $settings);
            $this->requireRemovalSession($item, $userData, $settings);
            $removed = removeConfirmedItemAttachments($itemId, [$fileId]);
            if ($removed === []) {
                throw new ItemAttachmentApiRefusal(404, 'Attachment not found.');
            }

            $reason = 'at_del_file : attachment-' . $fileId . '.bin';
            $this->recordChange($item, $userData, $settings, $reason);
            $response = ['item_id' => $itemId, 'id' => $fileId, 'deleted' => true];
            $idempotency->completeReservation($reservation, $fileId, 200, $response);
            ItemEditionModel::finishWrite($itemId, (int) $item['id_tree'], $userData);
            $commitAttempted = true;
            DB::commit();
        } catch (Throwable $e) {
            if (DB::transactionDepth() > 0) {
                DB::rollback();
            }
            if (!$commitAttempted) {
                $idempotency->releaseReservation($reservation);
            }
            throw $e;
        }

        deleteRemovedItemAttachmentFile((string) $removed[0]['file'], (string) ($settings['path_to_upload_folder'] ?? ''));
        emitItemSyslog($settings, $itemId, (string) $item['label'], 'at_modification', (string) $userData['username'], $reason);
        return $response + ['replayed' => false];
    }

    /**
     * Upload one file and return the new or replayed resource identifier.
     *
     * @param array{stream: resource, name: string, length: int} $upload
     */
    public function upload(
        int $itemId,
        array $upload,
        string $key,
        array $userData,
        array $settings,
        string $generation
    ): array {
        $userId = (int) $userData['id'];
        $this->requireItem($itemId, $userId, $settings, true);
        $input = $this->inspectUploadName($upload['name']);
        $idempotency = new ApiIdempotencyModel();
        $limit = itemAttachmentUploadLimit($settings);
        $blockedByLimit = $upload['length'] > $limit;
        if ($blockedByLimit && !$idempotency->hasReservation($userId, ApiIdempotencyModel::OPERATION_ITEM_ATTACHMENT, $key)) {
            throw $this->uploadLimitRefusal();
        }

        // A request blocked by the current limit can only replay an earlier
        // result. Hash those bytes directly without staging them on disk.
        $source = null;
        $sourcePath = null;
        try {
            if (!$blockedByLimit) {
                [$source, $sourcePath] = itemAttachmentOpenUploadStage($settings);
            }
            $input += $this->fingerprintUpload($upload, $source);
            $this->requireRecoveryGeneration($generation);
            return $this->publishUpload($itemId, $source, $input, $key, $userData, $settings, $idempotency, $generation);
        } finally {
            if ($source !== null) {
                fclose($source);
                if ($sourcePath !== null) {
                    @unlink($sourcePath);
                }
            }
        }
    }

    /**
     * Resolve the idempotency key before enforcing current policy on a new write.
     *
     * @param resource|null $source
     */
    private function publishUpload(
        int $itemId,
        $source,
        array $input,
        string $key,
        array $userData,
        array $settings,
        ApiIdempotencyModel $idempotency,
        string $generation
    ): array {
        $userId = (int) $userData['id'];
        $reservation = $idempotency->reserve($userId, ApiIdempotencyModel::OPERATION_ITEM_ATTACHMENT, $key, [
            'item_id' => $itemId,
            'name' => $input['name'],
            'size' => $input['size'],
            'sha256' => $input['sha256'],
        ]);
        if ($reservation['state'] === 'replay') {
            $fileId = (int) $reservation['resource_id'];
            $exists = $this->readAuthorized(
                $itemId,
                $userId,
                $settings,
                function () use ($itemId, $fileId, $userId, $generation): bool {
                    $this->requireRecoveryGeneration($generation);
                    $this->requireApiUpdate($userId);
                    return $this->hasConfirmedFile($itemId, $fileId);
                },
                true
            );
            if (!$exists) {
                throw new ItemAttachmentApiRefusal(404, 'Attachment not found.');
            }
            return ['id' => $fileId, 'item_id' => $itemId, 'replayed' => true];
        }
        if ($reservation['state'] === 'conflict') {
            throw new ItemAttachmentApiRefusal(409, 'Idempotency-Key was already used with a different upload.');
        }
        if ($reservation['state'] === 'processing') {
            throw new ItemAttachmentApiRefusal(409, 'An upload with this Idempotency-Key is still processing.', (int) $reservation['retry_after']);
        }

        $partial = $marker = $destination = null;
        $transaction = $commitAttempted = $published = false;
        try {
            if ($source === null) {
                throw $this->uploadLimitRefusal();
            }
            if (!itemAttachmentExtensionAllowed($input['extension'], $settings)) {
                throw new ItemAttachmentApiRefusal(415, 'Attachment extension is not allowed.');
            }
            $root = itemAttachmentStorageRoot($settings);
            $directory = itemAttachmentPendingDirectory($root, true);
            if ($directory === null) {
                throw new ItemAttachmentStorageException('Attachment staging is unavailable');
            }
            $nonce = bin2hex(random_bytes(8));
            $stage = $directory . DIRECTORY_SEPARATOR . $nonce . '.part';
            $objectKey = itemAttachmentEncryptStreamToPart($source, $stage);
            $partial = $stage;

            // Do not hold the web mutex while receiving or encrypting the upload.
            $guard = EditionLockGuard::acquire('items_edition', $itemId, 2);
            if ($guard === null) {
                throw new ItemAttachmentApiRefusal(409, 'Another operation on this item is in progress.', 1);
            }
            DB::startTransaction();
            $transaction = true;
            $item = $this->lockForWrite($idempotency, $reservation, $generation, $itemId, $userData, $settings);

            $fileId = $this->insertFile($itemId, $input);
            $token = itemAttachmentApiFileToken($fileId, $nonce);
            $destination = $root . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $token;

            // Use the ordinary attachment fan-out rules and require the uploader's key.
            storeUsersShareKey('sharekeys_files', (int) $item['personal'], $fileId, $objectKey, false, false, [], -1, $userId);
            $ownerKey = DB::queryFirstField(
                'SELECT share_key FROM ' . prefixTable('sharekeys_files') . ' WHERE object_id = %i AND user_id = %i',
                $fileId, $userId
            );
            if (empty($ownerKey)) {
                throw new ItemAttachmentApiRefusal(422, 'The account cannot encrypt attachments.');
            }

            $markerPath = $directory . DIRECTORY_SEPARATOR . $token . '.pending';
            $markerHandle = @fopen($markerPath, 'xb');
            if ($markerHandle === false) {
                throw new ItemAttachmentStorageException('Cannot record the attachment publication');
            }
            $marker = $markerPath;
            fclose($markerHandle);
            if (file_exists($destination) || is_link($destination) || !@rename($partial, $destination)) {
                throw new ItemAttachmentStorageException('Cannot publish the encrypted attachment');
            }
            $published = true;
            $partial = null;
            DB::update(prefixTable('files'), ['file' => base64_encode($token), 'confirmed' => 1], 'id = %i', $fileId);

            $login = (string) $userData['username'];
            // Keep the attachment name and digest out of audit logs.
            $reason = 'at_add_file : attachment-' . $fileId . '.bin:' . $fileId;
            $this->recordChange($item, $userData, $settings, $reason);

            $response = ['id' => $fileId, 'item_id' => $itemId];
            $idempotency->completeReservation($reservation, $fileId, 201, $response);
            ItemEditionModel::finishWrite($itemId, (int) $item['id_tree'], $userData);
            $commitAttempted = true;
            DB::commit();
        } catch (Throwable $e) {
            if ($transaction) {
                DB::rollback();
            }
            // After an ambiguous commit the marker lets maintenance check the committed row.
            if (!$commitAttempted) {
                if ($marker !== null && (!$published || !is_file($destination) || @unlink($destination))) {
                    @unlink($marker);
                }
                $idempotency->releaseReservation($reservation);
            }
            throw $e;
        } finally {
            if ($partial !== null) {
                @unlink($partial);
            }
        }

        @unlink($marker);
        emitItemSyslog($settings, $itemId, (string) $item['label'], 'at_modification', $login, $reason);
        return $response + ['replayed' => false];
    }

    /** Lock in recovery order and reauthorize the item after waiting for the editor. */
    private function lockForWrite(
        ApiIdempotencyModel $idempotency,
        array $reservation,
        string $generation,
        int $itemId,
        array $userData,
        array $settings
    ): array {
        // Recovery clears the journal before updating the generation. Recheck even if the reservation vanished.
        try {
            $idempotency->lockReservation($reservation);
        } catch (RuntimeException $exception) {
            $this->requireRecoveryGeneration($generation, true);
            throw $exception;
        }
        $this->requireRecoveryGeneration($generation, true);
        $userId = (int) $userData['id'];
        $item = $this->requireItem($itemId, $userId, $settings, true, true);
        $this->requireApiUpdate($userId);
        $this->requireAvailableEditor($itemId, $userData);
        return $item;
    }

    /** The audit allocates the revision. Invalidate only the folder to respect item restrictions. */
    private function recordChange(array $item, array $userData, array $settings, string $reason): void
    {
        $itemId = (int) $item['id'];
        $login = (string) $userData['username'];
        logItems($settings, $itemId, (string) $item['label'], (int) $userData['id'], 'at_modification', $login, $reason,
            emitSyslog: false, failOnDatabaseError: true);
        $queued = emitItemEvent('updated', $itemId, (int) $item['id_tree'], (string) $item['label'], $login,
            invalidateFolderOnly: true);
        if ((int) ($settings['websocket_enabled'] ?? 0) === 1 && !$queued) {
            throw new RuntimeException('Cannot queue attachment item event');
        }
    }

    /** Validate and prepare filename metadata before consuming the upload body. */
    private function inspectUploadName(string $name): array
    {
        if (in_array(trim($name), ['', '.', '..'], true) || strlen($name) > 255
            || preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
            || strpbrk($name, "/\\") !== false) {
            throw new ItemAttachmentApiRefusal(422, 'Invalid attachment name.');
        }
        $storageName = trim($name, ' ');
        $dot = strrpos($storageName, '.');
        $hasExtension = $dot !== false && $dot > 0 && $dot < strlen($storageName) - 1;
        $extension = $hasExtension ? substr($storageName, $dot + 1) : '';
        if (strlen($extension) > 10) {
            throw new ItemAttachmentApiRefusal(415, 'Attachment extension is not allowed.');
        }
        return ['name' => $name, 'stored_name' => attachmentEncodeFilename($storageName), 'extension' => $extension];
    }

    /**
     * Read and fingerprint the exact request bytes, retaining them only for a possible new write.
     *
     * @param array{stream: resource, name: string, length: int} $upload
     * @param resource|null $source
     */
    private function fingerprintUpload(array $upload, $source): array
    {
        $hash = hash_init('sha256');
        $size = $source === null
            ? hash_update_stream($hash, $upload['stream'], $upload['length'])
            : @stream_copy_to_stream($upload['stream'], $source, $upload['length']);
        if ($size === false) {
            throw new ItemAttachmentStorageException('Cannot stage the request body');
        }
        if ($size !== $upload['length'] || fgetc($upload['stream']) !== false) {
            throw new ItemAttachmentApiRefusal(400, 'The attachment size does not match Content-Length.');
        }
        if ($size === 0) {
            throw new ItemAttachmentApiRefusal(422, 'The attachment is empty.');
        }
        if ($source !== null && (!rewind($source) || hash_update_stream($hash, $source) !== $size || !rewind($source))) {
            throw new ItemAttachmentStorageException('Cannot fingerprint the request body');
        }
        return ['size' => $size, 'sha256' => hash_final($hash)];
    }

    /** Report a file exceeding the effective TeamPass limit. */
    private function uploadLimitRefusal(): ItemAttachmentApiRefusal
    {
        return new ItemAttachmentApiRefusal(413, 'Attachment exceeds the configured upload limit.');
    }

    /** Revalidate the issuing session and any explicit token limits after a lock wait or on replay. */
    private function requireRemovalSession(array $item, array $userData, array $settings): void
    {
        $userId = (int) $userData['id'];
        $now = time();
        $session = DB::queryFirstField(
            'SELECT key_tempo FROM %b WHERE user_id = %i AND jti = %s AND revoked_at IS NULL AND expires_at > %i',
            prefixTable('api_sessions'), $userId, (string) ($userData['jti'] ?? ''), $now
        );
        if (empty($session) || !hash_equals((string) $session, (string) ($userData['key_tempo'] ?? ''))
            || (int) ($userData['exp'] ?? 0) <= $now
            || (isset($userData['extension_token_id']) && !apiExtensionSessionSourceAllowed($userId, (int) $userData['extension_token_id']))
            || (isset($userData['source_token_id']) && !apiDeviceSessionSourceAllowed($userId, (int) $userData['source_token_id'], $settings))) {
            throw new ItemAttachmentApiRefusal(401, 'Invalid or expired API session.');
        }
        if (empty($userData['folders_from_cache'])
            && !(new FolderAccessModel())->canAccessItemInFolder($userData, (int) $item['id_tree'], (int) $item['id'])) {
            throw new ItemAttachmentApiRefusal(404, 'Item not found.');
        }
    }

    /** Recheck API rights after receiving a potentially long request body. */
    private function requireApiUpdate(int $userId): void
    {
        if ((int) DB::queryFirstField(
            'SELECT allowed_to_update FROM ' . prefixTable('api') . ' WHERE user_id = %i AND enabled = 1',
            $userId
        ) !== 1) {
            throw new ItemAttachmentApiRefusal(403, 'The account cannot update items.');
        }
    }

    /** Replays never resurrect a file removed by a later item mutation. */
    private function hasConfirmedFile(int $itemId, int $fileId): bool
    {
        return (int) DB::queryFirstField(
            'SELECT id FROM ' . prefixTable('files') . ' WHERE id_item = %i AND id = %i AND confirmed = 1',
            $itemId, $fileId
        ) > 0;
    }

    /** Refuse a reserved item or one with pending processing before publishing the file. */
    private function requireAvailableEditor(int $itemId, array $userData): void
    {
        if (ItemEditionModel::blocksWrite($itemId, $userData, $retryAfter)) {
            throw new ItemAttachmentApiRefusal(423, ItemEditionModel::locked()['error_message'], $retryAfter);
        }
        if (DB::queryFirstField(
            'SELECT 1 FROM ' . prefixTable('background_tasks') . '
            WHERE item_id = %i AND (finished_at IS NULL OR finished_at IN %ls) LIMIT 1',
            $itemId,
            ['', '0']
        ) !== null) {
            throw new ItemAttachmentApiRefusal(409, 'The item is still being processed.', 2);
        }
    }

    /** Allocate an ID inside the transaction before creating its publication marker. */
    private function insertFile(int $itemId, array $input): int
    {
        DB::insert(prefixTable('files'), [
            'id_item' => $itemId,
            'name' => $input['stored_name'],
            'size' => $input['size'],
            'extension' => $input['extension'],
            'type' => 'application/octet-stream',
            'file' => '',
            'status' => TP_ENCRYPTION_NAME,
            'confirmed' => 0,
        ]);
        return (int) DB::insertId();
    }
}
