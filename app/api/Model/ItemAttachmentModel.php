<?php

declare(strict_types=1);

/**
 * TeamPass API item attachments.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

require_once __DIR__ . '/FolderAccessModel.php';
require_once __DIR__ . '/../../sources/item_attachment_storage.php';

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
    /** Apply the same signed and account folder limits to every live attachment check. */
    public function __construct(private readonly ?array $folderLimit = null) {}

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
        if ($item === null || ($this->folderLimit !== null && !in_array((int) $item['id_tree'], $this->folderLimit, true))) {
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
     * @param Closure(): T $read
     * @return T
     */
    private function readAuthorized(int $itemId, int $userId, array $settings, Closure $read, bool $write = false): mixed
    {
        DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        DB::startTransaction();
        try {
            $this->requireItem($itemId, $userId, $settings, $write);
            $result = $read();
            DB::commit();
            return $result;
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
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

            DB::startTransaction();
            $transaction = true;
            // Recovery clears the journal before updating the generation. Acquire
            // the locks in the same order and recheck even if the reservation vanished.
            try {
                $idempotency->lockReservation($reservation);
            } catch (RuntimeException $exception) {
                $this->requireRecoveryGeneration($generation, true);
                throw $exception;
            }
            $this->requireRecoveryGeneration($generation, true);
            $item = $this->requireItem($itemId, $userId, $settings, true, true);
            $this->requireApiUpdate($userId);
            $this->requireAvailableEditor($itemId, $userId);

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
            logItems($settings, $itemId, (string) $item['label'], $userId, 'at_modification', $login, $reason,
                emitSyslog: false, failOnDatabaseError: true);
            // Folder subscribers may be excluded by an item restriction. Invalidate
            // the folder view without disclosing any item or author metadata.
            $queued = emitItemEvent('updated', $itemId, (int) $item['id_tree'], (string) $item['label'], $login,
                invalidateFolderOnly: true);
            if ((int) ($settings['websocket_enabled'] ?? 0) === 1 && !$queued) {
                throw new RuntimeException('Cannot queue attachment item event');
            }

            $response = ['id' => $fileId, 'item_id' => $itemId];
            $idempotency->completeReservation($reservation, $fileId, 201, $response);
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

    /** Respect a live edition lock held by another editor and pending item processing. */
    private function requireAvailableEditor(int $itemId, int $userId): void
    {
        $lock = DB::queryFirstRow(
            'SELECT user_id, timestamp FROM ' . prefixTable('items_edition') . '
            WHERE item_id = %i ORDER BY increment_id DESC LIMIT 1',
            $itemId
        );
        $timeout = defined('EDITION_LOCK_HEARTBEAT_TIMEOUT') ? (int) EDITION_LOCK_HEARTBEAT_TIMEOUT : 300;
        if ($lock !== null && (int) $lock['user_id'] !== $userId) {
            $remaining = $timeout - abs(time() - (int) $lock['timestamp']);
            if ($remaining >= 0) {
                throw new ItemAttachmentApiRefusal(409, 'Another user is editing the item.', max(1, $remaining));
            }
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
