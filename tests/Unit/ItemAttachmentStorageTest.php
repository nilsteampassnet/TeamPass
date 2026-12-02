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
        self::assertStringContainsString("filename*=utf-8''", itemAttachmentContentDisposition($name . '.txt'));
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
}
