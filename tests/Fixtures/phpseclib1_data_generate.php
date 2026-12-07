<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 *
 * Writes phpseclib1_data.json: values as TeamPass 3.1.5.12 stored them (#5494).
 *
 *     php tests/Fixtures/phpseclib1_data_generate.php
 *
 * The bundled phpseclib 1.0.24 is the one TeamPass 3.1.5.12 shipped, and the functions below repeat
 * the calls of that release. Its AES-CBC has a zero IV and a fixed salt, so the output is the same at
 * every run. The "ambiguous" values were chosen among many keys: phpseclib 3 accepts the derivation
 * of TeamPass 3.2 for them and returns garbage.
 */

require_once __DIR__ . '/../../app/vendor/autoload.php';
require_once __DIR__ . '/../../app/includes/libraries/phpseclibV1_autoload.php';

use phpseclib3\Crypt\AES;
use voku\helper\AntiXSS;

/** encryptPrivateKey(), doDataEncryption() and encryptFile() of 3.1.5.12 */
function encrypt315(string $plaintext, string $key): string
{
    $cipher = new Crypt_AES();
    $cipher->setPassword($key);

    return $cipher->encrypt($plaintext);
}

/** What phpseclib 3 makes of the value with the 3.2 derivation, padding included */
function decryptWith32Derivation(string $ciphertext, string $key): string
{
    $cipher = new AES('cbc');
    $cipher->setIV(str_repeat("\0", 16));
    $cipher->setPassword($key, 'pbkdf2', 'sha1', 'phpseclib/salt', 1000);
    $cipher->disablePadding();

    return $cipher->decrypt($ciphertext);
}

/**
 * Find an object key for which the 3.2 derivation gives an output satisfying the condition.
 *
 * @param callable(string, int): bool $condition Receives the raw output and its last byte
 */
function findKey(string $plaintext, int $keyLength, callable $condition): string
{
    for ($i = 0; $i < 100000; ++$i) {
        $key = substr(hash('sha256', 'teampass-5494-' . $i), 0, $keyLength);
        $raw = decryptWith32Derivation(encrypt315($plaintext, $key), $key);
        if ($condition($raw, ord($raw[strlen($raw) - 1]))) {
            return $key;
        }
    }
    throw new RuntimeException('No key found');
}

$strictPadding = static fn (string $raw, int $last): bool => $last >= 1 && $last <= 16
    && substr($raw, -$last) === str_repeat(chr($last), $last);
$laxPadding = static fn (string $raw, int $last): bool => $last >= 1 && $last <= 16;

$pem = "-----BEGIN RSA PRIVATE KEY-----\r\n" . chunk_split(base64_encode(str_repeat('not a real key ', 60)), 64)
    . '-----END RSA PRIVATE KEY-----';
$typedPassword = 'Adm1n<script>P&ss</script>';
$objectKey = substr(hash('sha256', 'object-key'), 0, 16);
$fileKey = substr(hash('sha256', 'file-key'), 0, 32);
$shortPassword = 'Passw0rd-3.1.5';
$binary = substr(hash('sha512', 'attachment', true) . hash('sha512', 'attachment 2', true), 0, 100);

$values = [
    // Private keys: the password went through xss_clean() before 3.2
    'private key' => ['private_key', (string) (new AntiXSS())->xss_clean($typedPassword), $pem],
    // deriveBackupKey() returned 32 raw bytes
    'private key backup' => ['private_key', hash_pbkdf2('sha256', 'seed', 'salt', 1000, 32, true), $pem],
    'item' => ['item', $objectKey, $shortPassword],
    'item of one full block' => ['item', $objectKey, 'sixteen-byte-pwd'],
    'empty item' => ['item', $objectKey, ''],
    'item that is not UTF-8' => ['item', $objectKey, "mot de passe \xe9t\xe9"],
    'custom field' => ['item', strrev($objectKey), str_repeat("Valeur accentuée, sur plusieurs blocs.\n", 5)],
    'ambiguous item' => ['item', findKey(
        $shortPassword,
        16,
        static fn (string $raw, int $last): bool => $last >= 1 && $last < 14
            && mb_check_encoding(substr($raw, 0, -$last), 'UTF-8')
    ), $shortPassword],
    'attachment' => ['attachment', $fileKey, $binary],
    'empty attachment' => ['attachment', $fileKey, ''],
    'ambiguous attachment' => ['attachment', findKey(
        $binary,
        32,
        static fn (string $raw, int $last): bool => $laxPadding($raw, $last) && !$strictPadding($raw, $last)
    ), $binary],
    // Every padding byte is right: only the size of the file tells
    'attachment only its size tells' => ['attachment', findKey($binary, 32, $strictPadding), $binary],
];

$fixtures = [];
foreach ($values as $name => [$type, $key, $plaintext]) {
    $fixtures[$name] = [
        'type' => $type,
        'key' => base64_encode($key),
        'ciphertext' => base64_encode(encrypt315($plaintext, $key)),
        'plaintext' => base64_encode($plaintext),
    ];
}

file_put_contents(
    __DIR__ . '/phpseclib1_data.json',
    json_encode($fixtures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
);
echo count($fixtures) . " values written\n";
