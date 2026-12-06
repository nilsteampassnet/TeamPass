<?php

declare(strict_types=1);

/**
 * TeamPass item attachment storage, shared by vault and API consumers.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

use TeampassClasses\CryptoManager\CryptoManager;
use Symfony\Component\HttpFoundation\HeaderUtils;

const ITEM_ATTACHMENT_WEB_STAGING_DIR = '.web-item-attachments';

/** Storage or decryption could not produce a readable attachment. */
final class ItemAttachmentStorageException extends RuntimeException
{
}

/**
 * Encrypt a source into an exclusively created partial file on the storage filesystem.
 *
 * @return string Base64-encoded attachment object key
 */
function itemAttachmentEncryptPart(string $source, string $partial): string
{
    $input = @fopen($source, 'rb');
    if ($input === false) {
        throw new ItemAttachmentStorageException('Cannot open attachment plaintext');
    }

    try {
        return itemAttachmentEncryptStreamToPart($input, $partial);
    } finally {
        fclose($input);
    }
}

/**
 * Encrypt a readable stream into an exclusively created partial file.
 *
 * @param resource $input
 */
function itemAttachmentEncryptStreamToPart($input, string $partial): string
{
    $objectKey = uniqidReal(32);
    $output = @fopen($partial, 'xb');
    if ($output === false) {
        throw new ItemAttachmentStorageException('Cannot open attachment storage');
    }

    try {
        try {
            CryptoManager::encryptAttachmentToStream($input, $output, $objectKey);
            if (!fflush($output) || !fsync($output)) {
                throw new ItemAttachmentStorageException('Cannot flush attachment storage');
            }
        } finally {
            fclose($output);
        }
    } catch (Throwable $e) {
        @unlink($partial);
        throw $e;
    }
    return base64_encode($objectKey);
}

/**
 * Open a private temporary stream. Unlink it immediately on Unix so terminating
 * the worker cannot leave an addressable plaintext file.
 *
 * @return resource
 */
function itemAttachmentPrivateStream()
{
    $stream = tmpfile();
    if ($stream === false) {
        throw new ItemAttachmentStorageException('Cannot open a private attachment stream');
    }
    if (DIRECTORY_SEPARATOR === '/') {
        @unlink(stream_get_meta_data($stream)['uri']);
    }
    return $stream;
}

/**
 * Identify an encrypted attachment even when the caller's sharekey is missing.
 */
function itemAttachmentIsEncrypted(array $file): bool
{
    return ($file['share_key'] ?? null) !== null
        || in_array($file['status'], [TP_ENCRYPTION_NAME, 'encrypted'], true);
}

/**
 * Open an already-authorized attachment in its current or historical format.
 *
 * @return resource Seekable stream containing the unmodified attachment bytes
 */
function itemAttachmentOpen(array $file, array $keys, array $settings)
{
    $directory = (string) ($settings['path_to_upload_folder'] ?? '');
    $base = $directory === '' ? false : realpath($directory);
    $storedName = (string) $file['file'];
    $input = false;
    foreach ([$storedName, base64_decode($storedName, true)] as $name) {
        if ($base === false || !is_string($name) || $name === '' || strpbrk($name, "/\\:\0") !== false) {
            continue;
        }
        $path = $base . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $name;
        if (!is_link($path) && is_file($path)) {
            $input = @fopen($path, 'rb');
            if ($input !== false) {
                break;
            }
        }
    }
    if ($input === false) {
        throw new ItemAttachmentStorageException('invalid_attachment');
    }
    if (!itemAttachmentIsEncrypted($file)) {
        return $input;
    }

    $output = null;
    try {
        if (empty($file['share_key'])) {
            throw new ItemAttachmentStorageException('cannot_decrypt');
        }
        $encodedKey = decryptUserObjectKeyWithMigration(
            $file['share_key'], (string) ($keys['private_key'] ?? ''), (string) ($keys['public_key'] ?? ''),
            (int) $file['sharekey_id'], 'sharekeys_files'
        );
        $key = base64_decode($encodedKey, true);
        if ($key === false || $key === '') {
            throw new ItemAttachmentStorageException('cannot_decrypt');
        }
        $output = itemAttachmentPrivateStream();
        $size = (int) ($file['size'] ?? 0);
        CryptoManager::decryptAttachmentToStream($input, $output, $key, $size > 0 ? $size : null);
        return $output;
    } catch (Throwable $e) {
        if (is_resource($output)) {
            fclose($output);
        }
        throw new ItemAttachmentStorageException('cannot_decrypt', 0, $e);
    } finally {
        fclose($input);
    }
}

/** Decode the historical display name without treating a slash in base64 as a path separator. */
function itemAttachmentDisplayName(string $storedName, string $extension): string
{
    $suffix = $extension === '' ? '' : '.' . $extension;
    $stem = $suffix !== '' && str_ends_with($storedName, $suffix)
        ? substr($storedName, 0, -strlen($suffix))
        : $storedName;
    if (str_starts_with($stem, 'b64:')) {
        $decoded = base64_decode(substr($stem, 4), true);
        $stem = $decoded === false ? 'attachment' : $decoded;
    } elseif (isBase64($stem)) {
        $decoded = base64_decode($stem, true);
        if (is_string($decoded) && preg_match('//u', $decoded) === 1) {
            $stem = $decoded;
        }
    }
    $name = str_replace('\\', '/', $stem . $suffix);
    $separator = strrpos($name, '/');
    if ($separator !== false) {
        $name = substr($name, $separator + 1);
    }
    $name = trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', $name));
    return $name === '' || $name === '.' || $name === '..' || preg_match('//u', $name) !== 1 ? 'attachment' : $name;
}

/** Build a safe disposition with a UTF-8 filename and an ASCII fallback. */
function itemAttachmentContentDisposition(string $name): string
{
    $extension = preg_match('/\.[A-Za-z0-9]{1,10}\z/', rtrim($name, ' '), $match) === 1 ? $match[0] : '';
    return HeaderUtils::makeDisposition('attachment', $name, 'attachment' . $extension);
}

/** Convert a size with an explicit unit, or a PHP byte count, into bytes. */
function tpIniSizeToBytes(string $value): int
{
    if (preg_match('/\A(\d+(?:\.\d+)?)\s*([kmgt]?)b?\z/i', trim($value), $matches) !== 1) {
        return 0;
    }

    $power = match (strtolower($matches[2])) {
        'k' => 1,
        'm' => 2,
        'g' => 3,
        't' => 4,
        default => 0,
    };
    $bytes = round((float) $matches[1] * 1024 ** $power);
    return $bytes >= PHP_INT_MAX ? PHP_INT_MAX : (int) $bytes;
}

/** Return the smaller of the positive PHP upload limits and the storage size bound. */
function itemAttachmentPhpUploadLimit(): int
{
    $limit = 2147483647;
    foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
        $bytes = tpIniSizeToBytes((string) ini_get($setting));
        if ($bytes > 0) {
            $limit = min($limit, $bytes);
        }
    }
    return $limit;
}

/** Read the TeamPass per-file limit, falling back to PHP for an unusable setting. */
function itemAttachmentUploadLimit(array $settings): int
{
    $value = trim((string) ($settings['upload_maxfilesize'] ?? ''));
    if (preg_match('/\A\d+(?:\.\d+)?\z/', $value) === 1) {
        $value .= 'M';
    }
    $limit = tpIniSizeToBytes($value);
    return $limit > 0 ? min(2147483647, $limit) : itemAttachmentPhpUploadLimit();
}

/** Enforce the configured attachment extension groups. */
function itemAttachmentExtensionAllowed(string $extension, array $settings): bool
{
    if ((int) ($settings['upload_all_extensions_file'] ?? 0) === 1) {
        return true;
    }
    $configured = [];
    foreach (['upload_docext', 'upload_imagesext', 'upload_pkgext', 'upload_otherext'] as $setting) {
        $configured = array_merge($configured, explode(',', strtolower((string) ($settings[$setting] ?? ''))));
    }
    return $extension !== '' && in_array(strtolower($extension), array_map('trim', $configured), true);
}

/** Resolve the attachment root from configuration and fail closed on an unavailable path. */
function itemAttachmentStorageRoot(array $settings): string
{
    $path = (string) ($settings['path_to_upload_folder'] ?? '');
    $root = $path === '' ? false : realpath($path);
    if ($root === false || !is_dir($root)) {
        throw new ItemAttachmentStorageException('Attachment storage is unavailable');
    }
    return $root;
}

/** Resolve the API's private staging directory on the same filesystem as the final blobs. */
function itemAttachmentPendingDirectory(string $root, bool $create = false): ?string
{
    $directory = $root . DIRECTORY_SEPARATOR . '.api-item-attachments';
    if ($create && !file_exists($directory)) {
        @mkdir($directory, 0700);
    }
    if (is_link($directory) || !is_dir($directory)) {
        return null;
    }
    if (DIRECTORY_SEPARATOR === '/') {
        $mode = @fileperms($directory);
        if ($mode === false || ($mode & 0077) !== 0) {
            return null;
        }
    }
    return $directory;
}

/**
 * Open an exclusively created plaintext stage in the private storage directory.
 *
 * @return array{resource, string}
 */
function itemAttachmentOpenUploadStage(array $settings): array
{
    $directory = itemAttachmentPendingDirectory(itemAttachmentStorageRoot($settings), true);
    if ($directory === null) {
        throw new ItemAttachmentStorageException('Attachment staging is unavailable');
    }

    $path = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(8)) . '.upload';
    $stream = @fopen($path, 'x+b');
    if ($stream === false) {
        throw new ItemAttachmentStorageException('Cannot open attachment staging');
    }
    if ((DIRECTORY_SEPARATOR === '/' && !@chmod($path, 0600)) || !flock($stream, LOCK_EX | LOCK_NB)) {
        fclose($stream);
        @unlink($path);
        throw new ItemAttachmentStorageException('Cannot secure attachment staging');
    }
    return [$stream, $path];
}

/** Locate the private plaintext staging area for fragmented Web uploads. */
function itemAttachmentWebStagingDirectory(string $root, bool $create = false): ?string
{
    $directory = $root . DIRECTORY_SEPARATOR . ITEM_ATTACHMENT_WEB_STAGING_DIR;
    if ($create && !file_exists($directory)) {
        @mkdir($directory, 0700);
    }
    return !is_link($directory) && is_dir($directory) ? $directory : null;
}

/** Derive a staging basename without using the visible filename as a global identifier. */
function itemAttachmentWebPartName(string $sessionId, string $token, array $transfer): string
{
    return hash('sha256', serialize([$sessionId, $token, $transfer])) . '.part';
}

/**
 * Append one complete Web upload fragment at the recorded byte position.
 *
 * @param resource $input
 */
function itemAttachmentAppendWebChunk($input, string $path, int $offset, int $size, int $limit): int
{
    if ($size > $limit - $offset) {
        throw new LengthException('Attachment exceeds the configured upload limit');
    }
    if (is_link($path)) {
        throw new ItemAttachmentStorageException('Invalid attachment assembly');
    }
    $output = @fopen($path, $offset === 0 ? 'wb' : 'r+b');
    if ($output === false) {
        throw new ItemAttachmentStorageException('Cannot open attachment assembly');
    }
    try {
        if ((fstat($output)['size'] ?? -1) !== $offset || fseek($output, $offset) !== 0
            || stream_copy_to_stream($input, $output, $size) !== $size || !fflush($output)) {
            throw new ItemAttachmentStorageException('Cannot assemble attachment fragment');
        }
    } finally {
        fclose($output);
    }
    return $offset + $size;
}

/** Remove abandoned Web fragments once their upload session can no longer resume them. */
function itemAttachmentPurgeWebStaging(string $root, int $olderThan): void
{
    $directory = itemAttachmentWebStagingDirectory($root);
    if ($directory === null) {
        return;
    }
    foreach (new DirectoryIterator($directory) as $entry) {
        if (!$entry->isLink() && $entry->isFile() && $entry->getMTime() < $olderThan
            && preg_match('/\A[0-9a-f]{64}\.part\z/', $entry->getFilename()) === 1) {
            @unlink($entry->getPathname());
        }
    }
}

/** Return the basename used by the API for an allocated file row. */
function itemAttachmentApiFileToken(int $fileId, string $nonce): string
{
    return 'api-' . $fileId . '-' . $nonce;
}

/**
 * Reconcile stale API staging files and publication markers.
 *
 * The marker is created after inserting the file row, before renaming the blob, on
 * the same transaction. Locking that row waits for any in-flight publisher to commit
 * or roll back before the maintenance task decides whether the blob is referenced.
 */
function itemAttachmentPurgePending(array $settings, int $olderThan): void
{
    $path = (string) ($settings['path_to_upload_folder'] ?? '');
    $root = $path === '' ? false : realpath($path);
    $directory = $root === false ? null : itemAttachmentPendingDirectory($root);
    if ($directory === null) {
        return;
    }
    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isDot() || !$entry->isFile() || $entry->isLink() || $entry->getMTime() >= $olderThan) {
            continue;
        }
        $name = $entry->getFilename();
        $path = $entry->getPathname();
        if (preg_match('/\A[0-9a-f]{16}\.upload\z/', $name) === 1) {
            $stream = @fopen($path, 'r+b');
            if ($stream !== false) {
                $abandoned = flock($stream, LOCK_EX | LOCK_NB);
                fclose($stream);
                if ($abandoned) {
                    @unlink($path);
                }
            }
            continue;
        }
        if (preg_match('/\A[0-9a-f]{16}\.part\z/', $name) === 1) {
            @unlink($path);
            continue;
        }
        if (preg_match('/\A(api-([1-9][0-9]{0,9})-[0-9a-f]{16})\.pending\z/', $name, $match) !== 1) {
            continue;
        }

        DB::startTransaction();
        try {
            $reference = DB::queryFirstField(
                'SELECT file FROM ' . prefixTable('files') . ' WHERE id = %i FOR UPDATE',
                (int) $match[2]
            );
            $blob = $root . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . $match[1];
            $removed = $reference === base64_encode($match[1])
                || (!is_file($blob) && !is_link($blob)) || @unlink($blob);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollback();
            throw $e;
        }
        if ($removed) {
            @unlink($path);
        }
    }
}
