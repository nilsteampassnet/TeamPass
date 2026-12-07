<?php

declare(strict_types=1);

use phpseclib3\Crypt\AES;
use PHPUnit\Framework\TestCase;
use TeampassClasses\CryptoManager\CryptoManager;

/**
 * Data written up to TeamPass 3.1 (phpseclib 1.x) must be read as it was written (#5494).
 *
 * phpseclib only checks the last padding byte. A value written by 3.1 was then sometimes accepted
 * with the key derivation of 3.2, and garbage was shown, or saved over the value by the AES v2 migration.
 *
 * Fixtures: tests/Fixtures/phpseclib1_data.json, written by phpseclib1_data_generate.php.
 */
class Phpseclib1DataTest extends TestCase
{
    /** @return array<string, array{type: string, key: string, ciphertext: string, plaintext: string}> */
    private static function fixtures(): array
    {
        $json = (string) file_get_contents(__DIR__ . '/../Fixtures/phpseclib1_data.json');

        return array_map(
            static fn (array $fixture): array => ['type' => $fixture['type']]
                + array_map(static fn (string $value): string => (string) base64_decode($value, true), $fixture),
            json_decode($json, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function fixtureProvider(): iterable
    {
        foreach (self::fixtures() as $name => $fixture) {
            yield $name => [$fixture['type'], $fixture['key'], $fixture['ciphertext'], $fixture['plaintext']];
        }
    }

    /** @dataProvider fixtureProvider */
    public function testReadsTheValueWritten(string $type, string $key, string $ciphertext, string $plaintext): void
    {
        self::assertSame($plaintext, self::read($type, $key, $ciphertext, strlen($plaintext)));
    }

    /**
     * An offline script, or a future release, has no phpseclib 1.x to fall back to.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testReadsEveryValueWithoutTheBundledLibrary(): void
    {
        foreach (self::fixtures() as $name => $fixture) {
            self::assertSame(
                $fixture['plaintext'],
                self::read($fixture['type'], $fixture['key'], $fixture['ciphertext'], strlen($fixture['plaintext'])),
                $name
            );
        }
        self::assertFalse(class_exists('Crypt_AES'), 'phpseclib 1.x must not be loaded by this test.');
    }

    /** The fixtures only prove something as long as phpseclib 3 alone gets them wrong. */
    public function testTheAmbiguousValuesMisleadPhpseclib(): void
    {
        $fixtures = self::fixtures();
        foreach (['ambiguous item', 'ambiguous attachment', 'attachment only its size tells'] as $name) {
            $cipher = new AES('cbc');
            $cipher->setIV(str_repeat("\0", 16));
            $cipher->setPassword($fixtures[$name]['key'], 'pbkdf2', 'sha1', 'phpseclib/salt', 1000);

            // No exception: the wrong key is accepted
            $garbage = $cipher->decrypt($fixtures[$name]['ciphertext']);
            self::assertNotSame($fixtures[$name]['plaintext'], $garbage, $name);
            if ($fixtures[$name]['type'] === 'item') {
                self::assertTrue(mb_check_encoding($garbage, 'UTF-8'), $name);
            }
        }
    }

    public function testAWrongSizeNeverPreventsReadingAnAttachment(): void
    {
        $fixture = self::fixtures()['attachment'];

        foreach ([null, 1, strlen($fixture['plaintext']) - 3, PHP_INT_MAX] as $size) {
            self::assertSame(
                $fixture['plaintext'],
                self::read('attachment', $fixture['key'], $fixture['ciphertext'], $size),
                'Size: ' . var_export($size, true)
            );
        }
    }

    public function testEveryPaddingByteIsChecked(): void
    {
        $cipher = new AES('cbc');
        $cipher->setIV(str_repeat("\0", 16));
        $cipher->setPassword('object-key', 'pbkdf2', 'sha1', 'phpseclib/salt', 1000);
        $cipher->disablePadding();
        // Announces 4 padding bytes, and only has 3
        $ciphertext = $cipher->encrypt("twelve bytes\x03\x04\x04\x04");

        foreach (['item', 'attachment'] as $type) {
            try {
                self::read($type, 'object-key', $ciphertext, null);
                self::fail('An invalid padding was accepted: ' . $type);
            } catch (Exception $e) {
                self::assertStringContainsString('padding', $e->getMessage(), $type);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidLengthProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'less than a block' => ['truncated'];
        yield 'truncated' => [str_repeat('x', 40)];
    }

    /** @dataProvider invalidLengthProvider */
    public function testATruncatedValueIsRefused(string $ciphertext): void
    {
        foreach (['item', 'attachment'] as $type) {
            try {
                self::read($type, 'object-key', $ciphertext, null);
                self::fail('A truncated value was accepted: ' . $type);
            } catch (Exception $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    /**
     * The native derivation and phpseclib 1.x must agree on any input, with the right key or not.
     *
     * The inputs are pseudo-random but fixed: for a file whose padding is a single byte, the size cannot
     * tell either, and a random key would fail the test from time to time.
     */
    public function testTheNativeDerivationMatchesPhpseclib1(): void
    {
        require_once __DIR__ . '/../../app/includes/libraries/phpseclibV1_autoload.php';

        $createCipher = new ReflectionMethod(CryptoManager::class, 'createLegacyCipher');
        for ($length = 0; $length <= 64; ++$length) {
            $key = substr(hash('sha512', 'key ' . $length, true), 0, max(1, $length));
            $plaintext = substr(hash('sha512', 'plaintext ' . $length, true), 0, $length);
            $v1 = new Crypt_AES();
            $v1->setPassword($key);
            $ciphertext = $v1->encrypt($plaintext);

            self::assertSame(
                $plaintext,
                self::read('attachment', $key, $ciphertext, $length),
                bin2hex($key) . ' / ' . bin2hex($plaintext)
            );

            $otherKey = hash('md5', 'other key ' . $length, true);
            $v1 = new Crypt_AES();
            $v1->setPassword($otherKey);
            $v1->disablePadding();
            self::assertSame(
                bin2hex($v1->decrypt($ciphertext)),
                bin2hex($createCipher->invoke(null, $otherKey, 'cbc', 'sha1', 'phpseclib')->decrypt($ciphertext)),
                bin2hex($otherKey) . ' / ' . bin2hex($ciphertext)
            );
        }
    }

    /** Larger than the buffer used to stream an attachment, whichever release wrote it. */
    public function testStreamsLargeAttachmentsOfBothReleases(): void
    {
        require_once __DIR__ . '/../../app/includes/libraries/phpseclibV1_autoload.php';

        foreach ([300000, 2 * 128 * 1024 - 1, 2 * 128 * 1024] as $size) {
            $plaintext = substr(str_repeat(hash('sha512', 'attachment', true), intdiv($size, 64) + 1), 0, $size);
            $v1 = new Crypt_AES();
            $v1->setPassword('file-key');
            // encryptFile()
            $v3 = CryptoManager::createAESCipher('cbc');
            $v3->setIV(str_repeat("\0", 16));
            $v3->setPassword('file-key');

            foreach (['3.1' => $v1, '3.2' => $v3] as $release => $cipher) {
                self::assertTrue(
                    $plaintext === self::read('attachment', 'file-key', $cipher->encrypt($plaintext), $size),
                    $release . ', ' . $size . ' bytes'
                );
            }
        }
    }

    public function testEveryAttachmentReaderGivesTheSizeOfTheFile(): void
    {
        $sources = __DIR__ . '/../../app/sources/';
        $calls = 0;
        foreach (['downloadFile.php', 'items.queries.php'] as $file) {
            preg_match_all('/= decryptFile\((.*?)\n\s*\);/s', (string) file_get_contents($sources . $file), $matches);
            foreach ($matches[1] as $arguments) {
                ++$calls;
                self::assertMatchesRegularExpression("/\(int\) \\\$\w+\['size'\]\s*$/", $arguments, $file);
            }
        }
        self::assertSame(2, $calls, 'A direct reader was added or removed: check that it gives the size.');

        foreach (['downloadFile.php', 'secure_send_item_attachments.php'] as $file) {
            $source = (string) file_get_contents($sources . $file);
            self::assertStringContainsString('f.size,', $source, $file);
            self::assertStringContainsString('itemAttachmentOpen(', $source, $file);
        }
        $storage = (string) file_get_contents($sources . 'item_attachment_storage.php');
        self::assertStringContainsString("\$size = (int) (\$file['size'] ?? 0);", $storage);
        self::assertStringContainsString(
            'decryptAttachmentToStream($input, $output, $key, $size > 0 ? $size : null)',
            $storage
        );
    }

    /** Read a value the way its type is read, checking that both attachment readers agree. */
    private static function read(string $type, string $key, string $ciphertext, ?int $size): string
    {
        if ($type === 'item') {
            return CryptoManager::aesDecrypt($ciphertext, $key);
        }
        if ($type === 'private_key') {
            return CryptoManager::aesDecryptWithVersionDetection($ciphertext, $key)['data'];
        }

        $input = fopen('php://temp', 'w+b');
        $output = fopen('php://temp', 'w+b');
        self::assertIsResource($input);
        self::assertIsResource($output);
        fwrite($input, $ciphertext);
        rewind($input);
        $plaintext = CryptoManager::decryptAttachment($ciphertext, $key, $size);
        CryptoManager::decryptAttachmentToStream($input, $output, $key, $size);
        self::assertTrue($plaintext === stream_get_contents($output), 'The two attachment readers differ.');

        return $plaintext;
    }
}
