<?php

declare(strict_types=1);

/**
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use TeampassClasses\CryptoManager\CryptoManager;

final class ItemAttachmentStorageTest extends TestCase
{
    /** Exercise padding and the boundaries of the encryption buffer. */
    public static function lengths(): iterable
    {
        yield 'empty' => [0];
        yield 'partial AES block' => [15];
        yield 'exact AES block' => [16];
        yield 'before a buffer boundary' => [131071];
        yield 'at a buffer boundary' => [131072];
        yield 'after multiple full buffers' => [262145];
    }

    #[DataProvider('lengths')]
    public function testCiphertextMatchesTheExistingAttachmentFormat(int $size): void
    {
        $bytes = substr(str_repeat("\x00\xFF\x80\r\n", intdiv($size + 4, 5)), 0, $size);
        $key = 'synthetic-attachment-object-key';
        $input = tmpfile();
        $output = tmpfile();
        $decoded = tmpfile();
        try {
            fwrite($input, $bytes);
            rewind($input);
            CryptoManager::encryptAttachmentToStream($input, $output, $key);
            rewind($output);

            $legacyWriter = CryptoManager::createAESCipher('cbc');
            $legacyWriter->setIV(str_repeat("\0", 16));
            $legacyWriter->setPassword($key);
            $legacyWriter->enableContinuousBuffer();
            self::assertSame($legacyWriter->encrypt($bytes), stream_get_contents($output));

            rewind($output);
            CryptoManager::decryptAttachmentToStream($output, $decoded, $key);
            $hash = hash_init('sha256');
            self::assertSame($size, hash_update_stream($hash, $decoded));
            self::assertSame(hash('sha256', $bytes), hash_final($hash));
        } finally {
            fclose($input);
            fclose($output);
            fclose($decoded);
        }
    }

    public function testAWriteFailureCannotReportSuccess(): void
    {
        $input = tmpfile();
        $output = fopen(stream_get_meta_data($input)['uri'], 'rb');
        try {
            fwrite($input, 'Synthetic attachment');
            rewind($input);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot write attachment ciphertext');
            CryptoManager::encryptAttachmentToStream($input, $output, 'fixture-key');
        } finally {
            fclose($output);
            fclose($input);
        }
    }

    public function testDisplayNamesPreserveEncodedUnicodeAndPunctuation(): void
    {
        require_once __DIR__ . '/../../app/sources/item_attachment_storage.php';
        $name = 'R&D O\'Brien "notes" <2026> ℿ';
        self::assertSame($name . '.txt', itemAttachmentDisplayName('b64:' . base64_encode($name) . '.txt', 'txt'));
        self::assertSame('0.txt', itemAttachmentDisplayName('b64:MA==.txt', 'txt'));
        self::assertSame('%220%22.txt', itemAttachmentDisplayName('b64:' . base64_encode('%220%22') . '.txt', 'txt'));
        $literal = 'Procédure &eacute;.txt';
        self::assertSame($literal, itemAttachmentDisplayName(attachmentEncodeFilename($literal), 'txt'));
        self::assertStringContainsString("filename*=utf-8''", itemAttachmentContentDisposition($name . '.txt'));
    }

    /** The allow-all setting still enforces the stored extension syntax. */
    public function testExtensionSyntaxAlsoAppliesWhenEveryTypeIsAllowed(): void
    {
        require_once __DIR__ . '/../../app/sources/item_attachment_storage.php';
        $settings = ['upload_all_extensions_file' => 1];
        self::assertTrue(itemAttachmentExtensionAllowed('PDF', $settings));
        self::assertTrue(itemAttachmentExtensionAllowed('', $settings));
        self::assertFalse(itemAttachmentExtensionAllowed('p<d', $settings));
        self::assertFalse(itemAttachmentExtensionAllowed('p"f', $settings));
        self::assertFalse(itemAttachmentExtensionAllowed('anything123', $settings));
    }

    /** Existing settings accept free-form units and default to PHP when unreadable. */
    public function testUploadLimitsAcceptTeamPassAndPhpFormats(): void
    {
        require_once __DIR__ . '/../../app/sources/item_attachment_storage.php';
        foreach (['2', '2M', '2 mb', '0.5M', '1GB'] as $index => $setting) {
            $expected = [2097152, 2097152, 2097152, 524288, 1073741824][$index];
            self::assertSame($expected, itemAttachmentUploadLimit(['upload_maxfilesize' => $setting]));
        }
        foreach (['0', 'invalid', ''] as $setting) {
            self::assertSame(itemAttachmentPhpUploadLimit(), itemAttachmentUploadLimit(['upload_maxfilesize' => $setting]));
        }
        self::assertSame(itemAttachmentPhpUploadLimit(), itemAttachmentUploadLimit([]));
    }

    public function testWebFragmentsOfHomonymousFilesAreIsolatedAndBounded(): void
    {
        require_once __DIR__ . '/../../app/sources/item_attachment_storage.php';
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tp-web-parts-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0700));
        $directory = itemAttachmentWebStagingDirectory($root, true);
        self::assertNotNull($directory);

        $first = $directory . DIRECTORY_SEPARATOR . itemAttachmentWebPartName('session-a', 'batch', ['one', 'same.txt']);
        $second = $directory . DIRECTORY_SEPARATOR . itemAttachmentWebPartName('session-b', 'batch', ['one', 'same.txt']);
        $third = $directory . DIRECTORY_SEPARATOR . itemAttachmentWebPartName('session-a', 'batch', ['two', 'same.txt']);
        self::assertCount(3, array_unique([$first, $second, $third]));
        $append = static function (string $path, string $bytes, int $offset): int {
            $input = fopen('php://temp', 'w+b');
            try {
                fwrite($input, $bytes);
                rewind($input);
                return itemAttachmentAppendWebChunk($input, $path, $offset, strlen($bytes), 5);
            } finally {
                fclose($input);
            }
        };
        try {
            self::assertSame(2, $append($first, "\0a", 0));
            self::assertSame(2, $append($second, "b\xFF", 0));
            self::assertSame(1, $append($third, '0', 0));
            self::assertSame(5, $append($first, '123', 2));
            self::assertSame(3, $append($second, 'z', 2));
            self::assertSame("\0a123", file_get_contents($first));
            self::assertSame("b\xFFz", file_get_contents($second));
            self::assertSame('0', file_get_contents($third));

            try {
                $append($second, 'abc', 3);
                self::fail('An oversized assembly was accepted.');
            } catch (LengthException) {
                self::assertSame("b\xFFz", file_get_contents($second));
            }
            touch($second, time() - 300);
            itemAttachmentPurgeWebStaging($root, time() - 60);
            self::assertFileExists($first);
            self::assertFileDoesNotExist($second);
        } finally {
            foreach ([$first, $second, $third] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($directory);
            rmdir($root);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheWebStorageHelperPublishesOnlyTheCompleteCiphertext(): void
    {
        define('TEAMPASS_FUNCTIONS_ONLY', true);
        require_once __DIR__ . '/../../app/config/include.php';
        require_once __DIR__ . '/../../app/sources/main.functions.php';

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tp-attachment-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $source = $directory . DIRECTORY_SEPARATOR . 'fixture.bin';
        $stored = null;
        try {
            $data = str_repeat("Synthetic bytes\0\xFF\r\n", 20000);
            self::assertSame(strlen($data), file_put_contents($source, $data));
            $file = encryptFile('fixture.bin', $directory);
            $stored = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . base64_decode($file['fileHash'], true);

            self::assertFileDoesNotExist($source);
            self::assertSame([$stored], glob($directory . DIRECTORY_SEPARATOR . '*'));
            $decoded = decryptFile($file['fileHash'], $directory, $file['objectKey']);
            self::assertIsString($decoded);
            self::assertSame(hash('sha256', $data), hash('sha256', base64_decode($decoded, true)));

            try {
                encryptFile('missing.bin', $directory);
                self::fail('A missing source should fail before publishing any attachment');
            } catch (RuntimeException $error) {
                self::assertSame('Cannot open attachment plaintext', $error->getMessage());
            }
            self::assertSame([$stored], glob($directory . DIRECTORY_SEPARATOR . '*'));
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
            if (is_string($stored) && is_file($stored)) {
                unlink($stored);
            }
            rmdir($directory);
        }
    }

    /** A pre-migration file can pass the modern padding check with the wrong length. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSharedReaderUsesTheRecordedLengthForLegacyAttachments(): void
    {
        require_once __DIR__ . '/../../app/config/include.php';
        require_once __DIR__ . '/../../app/sources/item_attachment_storage.php';

        function decryptUserObjectKeyWithMigration(string $sharekey): string
        {
            return $sharekey;
        }

        $fixtures = json_decode(
            (string) file_get_contents(__DIR__ . '/../Fixtures/phpseclib1_data.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $fixture = $fixtures['attachment only its size tells'];
        $plaintext = base64_decode($fixture['plaintext'], true);
        $ciphertext = base64_decode($fixture['ciphertext'], true);
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tp-legacy-file-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $path = $directory . DIRECTORY_SEPARATOR . TP_FILE_PREFIX . 'legacy';
        $stream = null;
        try {
            self::assertSame(strlen($ciphertext), file_put_contents($path, $ciphertext));
            $stream = itemAttachmentOpen([
                'file' => 'legacy', 'status' => TP_ENCRYPTION_NAME, 'size' => strlen($plaintext),
                'share_key' => $fixture['key'], 'sharekey_id' => 1,
            ], [], ['path_to_upload_folder' => $directory]);
            self::assertSame($plaintext, stream_get_contents($stream));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
