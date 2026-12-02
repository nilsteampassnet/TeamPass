<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 *
 * This library is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * @category  Teampass
 * @package   TeampassClasses\CryptoManager
 * @author    Nils Laumaillé <nils@teampass.net>
 * @copyright 2009-2024 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

namespace TeampassClasses\CryptoManager;

use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\AES;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA\PublicKey;
use phpseclib3\Crypt\RSA\PrivateKey;
use Exception;

/**
 * CryptoManager class
 *
 * Wrapper for phpseclib v3 encryption operations with backward compatibility for v1
 */
class CryptoManager
{
    /**
     * Validate a bounded, public-only RSA-3072 key for a version 1 device handoff.
     * @return array{pem:string,fingerprint:string} Canonical SPKI PEM and SHA-256 of its DER
     */
    public static function devicePairingPublicKey(string $pem): array
    {
        if (strlen($pem) > 2048 || strpos($pem, 'PRIVATE KEY') !== false) {
            throw new Exception('Invalid device public key');
        }
        $key = self::loadRSAKey($pem);
        if (!$key instanceof PublicKey || $key->getLength() !== 3072) {
            throw new Exception('Invalid device public key');
        }
        $raw = $key->toString('Raw');
        if ((string) $raw['e'] !== '65537') {
            throw new Exception('Invalid device public key exponent');
        }
        $canonical = $key->toString('PKCS8');
        $encoded = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $canonical);
        $der = base64_decode($encoded, true);
        if ($der === false) {
            throw new Exception('Invalid device public key encoding');
        }
        return ['pem' => $canonical, 'fingerprint' => hash('sha256', $der)];
    }

    /** Encrypt exactly one PAT using OAEP/SHA-256/MGF1-SHA256; never use a legacy fallback. */
    public static function encryptDevicePairingToken(string $token, string $publicKey): string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            throw new Exception('Invalid device credential format');
        }
        $validated = self::devicePairingPublicKey($publicKey);
        $key = self::loadRSAKey($validated['pem']);
        if (!$key instanceof PublicKey) {
            throw new Exception('Invalid device public key');
        }
        return $key->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256')->withLabel('')->encrypt($token);
    }

    /**
     * AES v2 (authenticated GCM) format constants.
     *
     * Format: meta = version[1] | nonce[12] | salt[32] ; payload = GCM_ciphertext || tag[16].
     * The RSA sharekey layer is independent and unaffected by this format.
     */
    private const AES_V2_VERSION = 2;                 // meta version byte
    private const AES_V2_NONCE_LEN = 12;              // GCM standard nonce (96 bits)
    private const AES_V2_SALT_LEN = 32;               // KDF salt
    private const AES_V2_TAG_LEN = 16;                // GCM authentication tag
    private const AES_V2_PBKDF2_ITERATIONS = 600000;  // private_key path (human password, OWASP 2023)
    private const AES_V2_HKDF_INFO = 'teampass-item-v2'; // objectKey path

    /**
     * Generate RSA key pair
     *
     * @param int $bits Key size in bits (default 4096)
     * @return array Array with keys: 'privatekey', 'publickey', 'private_key_object', 'public_key_object'
     * @throws Exception
     */
    public static function generateRSAKeyPair(int $bits = 4096): array
    {
        try {
            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\RSA')) {
                $private = RSA::createKey($bits);
                $public = $private->getPublicKey();

                return [
                    'privatekey' => $private->toString('PKCS1'),
                    'publickey' => $public->toString('PKCS1'),
                    'private_key_object' => $private,
                    'public_key_object' => $public,
                ];
            }

            // Fallback to phpseclib v1
            if (class_exists('Crypt_RSA')) {
                $rsa = new \Crypt_RSA();
                $keys = $rsa->createKey($bits);

                return [
                    'privatekey' => $keys['privatekey'],
                    'publickey' => $keys['publickey'],
                    'private_key_object' => null,
                    'public_key_object' => null,
                ];
            }

            throw new Exception('No RSA implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to generate RSA key pair: ' . $e->getMessage());
        }
    }

    /**
     * Encrypt data using RSA public key
     *
     * @param string $data Data to encrypt
     * @param string $publicKey Public key in PKCS1 format (base64 encoded or plain)
     * @return string Encrypted data (raw binary)
     * @throws Exception
     */
    public static function rsaEncrypt(string $data, string $publicKey): string
    {
        try {
            // Try to decode if base64
            $decodedKey = base64_decode($publicKey, true);
            if ($decodedKey !== false && self::isPEM($decodedKey)) {
                $publicKey = $decodedKey;
            }

            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\PublicKeyLoader')) {
                $key = PublicKeyLoader::load($publicKey);

                // Ensure we have a PublicKey instance for encryption
                if (!$key instanceof PublicKey) {
                    throw new Exception('Loaded key is not a valid RSA Public Key');
                }

                return $key->encrypt($data);
            }

            // Fallback to phpseclib v1
            if (class_exists('Crypt_RSA')) {
                $rsa = new \Crypt_RSA();
                $rsa->loadKey($publicKey);
                return $rsa->encrypt($data);
            }

            throw new Exception('No RSA implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to encrypt with RSA: ' . $e->getMessage());
        }
    }

    /**
     * Decrypt data using RSA private key
     *
     * Includes backward compatibility with phpseclib v1 (SHA-1 hash)
     *
     * @param string $data Encrypted data (raw binary or base64)
     * @param string $privateKey Private key in PKCS1 format (base64 encoded or plain)
     * @param bool $tryLegacy Try legacy v1 decryption if v3 fails (default true)
     * @return string Decrypted data
     * @throws Exception
     */
    public static function rsaDecrypt(string $data, string $privateKey, bool $tryLegacy = true): string
    {
        try {
            // Try to decode if base64
            $decodedKey = base64_decode($privateKey, true);
            if ($decodedKey !== false && self::isPEM($decodedKey)) {
                $privateKey = $decodedKey;
            }

            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\PublicKeyLoader')) {
                $key = PublicKeyLoader::load($privateKey);

                // Ensure we have a PrivateKey instance for decryption
                if (!$key instanceof PrivateKey) {
                    throw new Exception('Loaded key is not a valid RSA Private Key');
                }

                try {
                    // Try with SHA-256 (v3 default)
                    return $key->decrypt($data);
                } catch (Exception $e) {
                    if (!$tryLegacy) {
                        throw $e;
                    }

                    // Fallback to SHA-1 (v1 default) for backward compatibility
                    $key = $key->withHash('sha1')->withMGFHash('sha1');
                    return $key->decrypt($data);
                }
            }

            // Fallback to phpseclib v1
            if (class_exists('Crypt_RSA')) {
                $rsa = new \Crypt_RSA();
                $rsa->loadKey($privateKey);
                return $rsa->decrypt($data);
            }

            throw new Exception('No RSA implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to decrypt with RSA: ' . $e->getMessage());
        }
    }

    /**
     * Encrypt data using AES
     *
     * Maintains backward compatibility with phpseclib v1 encrypted data
     *
     * @param string $data Data to encrypt
     * @param string $password Password/key for encryption
     * @param string $mode AES mode (cbc, ctr, ecb, cfb, ofb, gcm)
     * @param string $hashAlgorithm Hash algorithm for PBKDF2 ('sha1' for v1 compatibility, 'sha256' for v3)
     * @return string Encrypted data (raw binary)
     * @throws Exception
     */
    public static function aesEncrypt(string $data, string $password, string $mode = 'cbc', string $hashAlgorithm = 'sha1'): string
    {
        try {
            // Try phpseclib v3 first
            if (class_exists('phpseclib3\\Crypt\\AES')) {
                $cipher = new AES($mode);

                // phpseclib v1 used a zero IV when not explicitly set
                // IMPORTANT: Set IV BEFORE setPassword() because PBKDF2 doesn't set IV
                // and setPassword() might reset internal state
                if ($mode === 'cbc') {
                    $cipher->setIV(str_repeat("\0", 16)); // AES block size is 16 bytes
                }

                // Use PBKDF2 with configurable hash algorithm
                // v1 defaults: method='pbkdf2', hash='sha1', salt='phpseclib/salt', iterations=1000
                // v3 uses: method='pbkdf2', hash='sha256', salt='phpseclib/salt', iterations=1000
                $cipher->setPassword($password, 'pbkdf2', $hashAlgorithm, 'phpseclib/salt', 1000);

                return $cipher->encrypt($data);
            }

            // Fallback to phpseclib v1 for backward compatibility (always uses SHA-1)
            if (class_exists('Crypt_AES')) {
                $cipher = new \Crypt_AES();

                // Set mode if not CBC (CBC is default)
                if ($mode !== 'cbc') {
                    $modeConstants = [
                        'ctr' => CRYPT_MODE_CTR,
                        'ecb' => CRYPT_MODE_ECB,
                        'cbc' => CRYPT_MODE_CBC,
                        'cfb' => CRYPT_MODE_CFB,
                        'ofb' => CRYPT_MODE_OFB,
                    ];
                    if (isset($modeConstants[$mode])) {
                        $method = 'setMode';
                        $cipher->$method($modeConstants[$mode]);
                    }
                }

                $cipher->setPassword($password);
                return $cipher->encrypt($data);
            }

            throw new Exception('No AES implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to encrypt with AES: ' . $e->getMessage());
        }
    }

    /**
     * Decrypt data using AES
     *
     * Maintains backward compatibility with phpseclib v1 encrypted data
     *
     * @param string $data Encrypted data
     * @param string $password Password/key for decryption
     * @param string $mode AES mode (cbc, ctr, ecb, cfb, ofb, gcm)
     * @param string $hashAlgorithm Hash algorithm for PBKDF2 ('sha1' for v1 compatibility, 'sha256' for v3)
     * @return string Decrypted data
     * @throws Exception
     */
    public static function aesDecrypt(string $data, string $password, string $mode = 'cbc', string $hashAlgorithm = 'sha1'): string
    {
        // Try phpseclib v3 first
        if (class_exists('phpseclib3\\Crypt\\AES')) {
            try {
                $cipher = new AES($mode);

                // phpseclib v1 used a zero IV when not explicitly set
                // IMPORTANT: Set IV BEFORE setPassword() because PBKDF2 doesn't set IV
                // and setPassword() might reset internal state
                if ($mode === 'cbc') {
                    $cipher->setIV(str_repeat("\0", 16)); // AES block size is 16 bytes
                }

                // Use PBKDF2 with configurable hash algorithm
                // v1 defaults: method='pbkdf2', hash='sha1', salt='phpseclib/salt', iterations=1000
                // v3 uses: method='pbkdf2', hash='sha256', salt='phpseclib/salt', iterations=1000
                $cipher->setPassword($password, 'pbkdf2', $hashAlgorithm, 'phpseclib/salt', 1000);

                $decrypted = $cipher->decrypt($data);

                // openssl_decrypt() can return false on failure
                if ($decrypted === false) {
                    throw new Exception('AES decryption failed (openssl returned false)');
                }

                // AES-CBC has no authentication — wrong key derivation (e.g. v1 SHA-1 data decrypted
                // with v3 SHA-256 key) silently produces binary garbage instead of throwing.
                // Since all TeamPass stored data is UTF-8 text, non-UTF-8 output means wrong key.
                if ($decrypted !== '' && mb_check_encoding($decrypted, 'UTF-8') === false) {
                    throw new Exception('AES decryption failed (binary output detected, likely v1 data)');
                }

                // Success with v3
                return $decrypted;
            } catch (Exception $e) {
                // v3 failed, try v1 fallback if available
                // This handles data encrypted with v1 that v3 can't decrypt
                if (class_exists('Crypt_AES')) {
                    try {
                        $cipher = new \Crypt_AES();

                        // Set mode if not CBC (CBC is default)
                        if ($mode !== 'cbc') {
                            $modeConstants = [
                                'ctr' => CRYPT_MODE_CTR,
                                'ecb' => CRYPT_MODE_ECB,
                                'cbc' => CRYPT_MODE_CBC,
                                'cfb' => CRYPT_MODE_CFB,
                                'ofb' => CRYPT_MODE_OFB,
                            ];
                            if (isset($modeConstants[$mode])) {
                                $method = 'setMode';
                                $cipher->$method($modeConstants[$mode]);
                            }
                        }

                        $cipher->setPassword($password);
                        $decrypted = $cipher->decrypt($data);

                        // openssl_decrypt() can return false on failure
                        if ($decrypted === false) {
                            throw new Exception('AES v1 decryption failed (openssl returned false)');
                        }

                        // Success with v1 fallback
                        return $decrypted;
                    } catch (Exception $v1Exception) {
                        // Both v3 and v1 failed
                        throw new Exception('Failed to decrypt with AES (v3: ' . $e->getMessage() . ', v1: ' . $v1Exception->getMessage() . ')');
                    }
                }

                // v3 failed and v1 not available
                throw new Exception('Failed to decrypt with AES: ' . $e->getMessage());
            }
        }

        // Fallback to phpseclib v1 if v3 not available
        if (class_exists('Crypt_AES')) {
            try {
                $cipher = new \Crypt_AES();

                // Set mode if not CBC (CBC is default)
                if ($mode !== 'cbc') {
                    $modeConstants = [
                        'ctr' => CRYPT_MODE_CTR,
                        'ecb' => CRYPT_MODE_ECB,
                        'cbc' => CRYPT_MODE_CBC,
                        'cfb' => CRYPT_MODE_CFB,
                        'ofb' => CRYPT_MODE_OFB,
                    ];
                    if (isset($modeConstants[$mode])) {
                        $method = 'setMode';
                        $cipher->$method($modeConstants[$mode]);
                    }
                }

                $cipher->setPassword($password);
                $decrypted = $cipher->decrypt($data);

                // openssl_decrypt() can return false on failure
                if ($decrypted === false) {
                    throw new Exception('AES v1-only decryption failed (openssl returned false)');
                }

                return $decrypted;
            } catch (Exception $e) {
                throw new Exception('Failed to decrypt with AES: ' . $e->getMessage());
            }
        }

        throw new Exception('No AES implementation available (phpseclib v1 or v3 required)');
    }

    /**
     * Decrypt data using AES with automatic version detection
     *
     * Tries to decrypt with SHA-256 (v3) first, then falls back to SHA-1 (v1)
     * Returns both the decrypted data and the version used for successful decryption
     *
     * @param string $data Encrypted data
     * @param string $password Password/key for decryption
     * @param string $mode AES mode (cbc, ctr, ecb, cfb, ofb, gcm)
     * @return array ['data' => string, 'version_used' => int] where version_used is 1 or 3
     * @throws Exception If decryption fails with both versions
     */
    public static function aesDecryptWithVersionDetection(string $data, string $password, string $mode = 'cbc'): array
    {
        // Try SHA-256 first (v3 default)
        try {
            $decrypted = self::aesDecrypt($data, $password, $mode, 'sha256');
            if ($decrypted !== false && !empty($decrypted)) {
                return [
                    'data' => $decrypted,
                    'version_used' => 3,
                ];
            }
        } catch (Exception $e) {
            // SHA-256 failed, will try SHA-1
        }

        // Fallback to SHA-1 (v1 compatibility)
        try {
            $decrypted = self::aesDecrypt($data, $password, $mode, 'sha1');
            if ($decrypted !== false && !empty($decrypted)) {
                return [
                    'data' => $decrypted,
                    'version_used' => 1,
                ];
            }
        } catch (Exception $e) {
            throw new Exception('Failed to decrypt with both v3 (SHA-256) and v1 (SHA-1): ' . $e->getMessage());
        }

        throw new Exception('AES decryption failed with both SHA-256 and SHA-1');
    }

    /**
     * Derive a 32-byte AES-256 key for the v2 (GCM) format.
     *
     * - 'hkdf'   : $keyMaterial is a high-entropy random objectKey → HKDF-SHA256 (cheap).
     * - 'pbkdf2' : $keyMaterial is a human password (private_key) → PBKDF2-SHA256, 600k iterations.
     *
     * @param string $keyMaterial Raw key material (objectKey bytes or password)
     * @param string $salt        Per-object random salt (raw bytes)
     * @param string $kdf         'hkdf' or 'pbkdf2'
     * @return string 32 raw bytes
     * @throws Exception on unknown KDF
     */
    private static function deriveV2Key(string $keyMaterial, string $salt, string $kdf): string
    {
        switch ($kdf) {
            case 'pbkdf2':
                return hash_pbkdf2('sha256', $keyMaterial, $salt, self::AES_V2_PBKDF2_ITERATIONS, 32, true);
            case 'hkdf':
                return hash_hkdf('sha256', $keyMaterial, 32, self::AES_V2_HKDF_INFO, $salt);
            default:
                throw new Exception('Unknown KDF for AES v2: ' . $kdf);
        }
    }

    /**
     * Encrypt with AES-256-GCM (v2 authenticated format).
     *
     * Works on raw binary (base64 is handled by the doData* wrappers or the private_key "v2:"
     * prefix), consistent with aesEncrypt()/aesDecrypt(). phpseclib does NOT embed the GCM tag,
     * so the 16-byte tag is appended to the ciphertext. The 12-byte nonce and 32-byte salt are
     * returned in 'meta' (to be stored in pw_iv / data_iv).
     *
     * @param string $plaintext   Data to encrypt (raw)
     * @param string $keyMaterial objectKey bytes (kdf='hkdf') or password (kdf='pbkdf2')
     * @param string $aad         Additional authenticated data (reserved; empty by default)
     * @param string $kdf         'hkdf' (default) or 'pbkdf2'
     * @return array{ciphertext: string, meta: string} raw ciphertext||tag and raw meta(version|nonce|salt)
     * @throws Exception
     */
    public static function aesGcmEncrypt(string $plaintext, string $keyMaterial, string $aad = '', string $kdf = 'hkdf'): array
    {
        if (!class_exists('phpseclib3\\Crypt\\AES')) {
            throw new Exception('phpseclib v3 is required for AES-GCM (v2) encryption');
        }

        $nonce = random_bytes(self::AES_V2_NONCE_LEN);
        $salt = random_bytes(self::AES_V2_SALT_LEN);
        $key = self::deriveV2Key($keyMaterial, $salt, $kdf);

        $cipher = new AES('gcm');
        $cipher->setKey($key);
        $cipher->setNonce($nonce); // GCM uses setNonce(), NOT setIV()
        if ($aad !== '') {
            $cipher->setAAD($aad);
        }

        $ciphertext = $cipher->encrypt($plaintext);
        $tag = $cipher->getTag(); // 16 bytes, not embedded in the ciphertext

        return [
            'ciphertext' => $ciphertext . $tag,
            'meta' => chr(self::AES_V2_VERSION) . $nonce . $salt,
        ];
    }

    /**
     * Decrypt an AES-256-GCM (v2) payload produced by aesGcmEncrypt().
     *
     * @param string $ciphertext  Raw ciphertext||tag
     * @param string $meta        Raw meta (version|nonce|salt)
     * @param string $keyMaterial objectKey bytes (kdf='hkdf') or password (kdf='pbkdf2')
     * @param string $aad         Additional authenticated data (must match encryption)
     * @param string $kdf         'hkdf' (default) or 'pbkdf2'
     * @return string Decrypted plaintext (raw)
     * @throws Exception on malformed input or authentication-tag mismatch
     */
    public static function aesGcmDecrypt(string $ciphertext, string $meta, string $keyMaterial, string $aad = '', string $kdf = 'hkdf'): string
    {
        if (!class_exists('phpseclib3\\Crypt\\AES')) {
            throw new Exception('phpseclib v3 is required for AES-GCM (v2) decryption');
        }

        if (strlen($meta) < 1 + self::AES_V2_NONCE_LEN + self::AES_V2_SALT_LEN) {
            throw new Exception('Invalid AES v2 meta (too short)');
        }

        $version = ord($meta[0]);
        if ($version !== self::AES_V2_VERSION) {
            throw new Exception('Unsupported AES v2 version: ' . $version);
        }

        $nonce = substr($meta, 1, self::AES_V2_NONCE_LEN);
        $salt = substr($meta, 1 + self::AES_V2_NONCE_LEN, self::AES_V2_SALT_LEN);

        if (strlen($ciphertext) < self::AES_V2_TAG_LEN) {
            throw new Exception('Invalid AES v2 ciphertext (too short)');
        }
        $tag = substr($ciphertext, -self::AES_V2_TAG_LEN);
        $ct = substr($ciphertext, 0, -self::AES_V2_TAG_LEN);

        $key = self::deriveV2Key($keyMaterial, $salt, $kdf);

        $cipher = new AES('gcm');
        $cipher->setKey($key);
        $cipher->setNonce($nonce);
        if ($aad !== '') {
            $cipher->setAAD($aad);
        }
        $cipher->setTag($tag); // must be set before decrypt()

        $plaintext = $cipher->decrypt($ct); // throws BadDecryptionException on tag mismatch
        return (string) $plaintext;
    }

    /**
     * Decrypt with automatic v1/v2 format detection.
     *
     * Mirror of aesDecryptWithVersionDetection() but across the AES *format* axis:
     *   - $meta !== '' → v2 (authenticated GCM)       → version_used = 2
     *   - $meta === '' → legacy CBC (IV0, fixed salt) → version_used = 1
     *
     * @param string $ciphertext  Raw ciphertext (v2: ct||tag ; legacy: CBC ciphertext)
     * @param string $meta        Raw v2 meta, or '' for legacy
     * @param string $keyMaterial objectKey bytes (kdf='hkdf') or password (kdf='pbkdf2')
     * @param string $mode        Legacy AES mode (default 'cbc')
     * @param string $kdf         v2 KDF: 'hkdf' (default) or 'pbkdf2'
     * @return array{data: string, version_used: int}
     * @throws Exception
     */
    public static function aesDecryptAuto(string $ciphertext, string $meta, string $keyMaterial, string $mode = 'cbc', string $kdf = 'hkdf'): array
    {
        if ($meta !== '') {
            return [
                'data' => self::aesGcmDecrypt($ciphertext, $meta, $keyMaterial, '', $kdf),
                'version_used' => 2,
            ];
        }

        // Legacy path: CBC with hash detection (SHA-256 then SHA-1).
        $legacy = self::aesDecryptWithVersionDetection($ciphertext, $keyMaterial, $mode);
        return [
            'data' => $legacy['data'],
            'version_used' => 1,
        ];
    }

    /**
     * Create AES cipher instance with custom options
     *
     * @param string $mode AES mode (cbc, ctr, ecb, cfb, ofb, gcm)
     * @return AES AES cipher instance
     * @throws Exception
     */
    public static function createAESCipher(string $mode = 'cbc'): object
    {
        try {
            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\AES')) {
                return new AES($mode);
            }

            // Fallback to phpseclib v1
            if (class_exists('Crypt_AES')) {
                $cipher = new \Crypt_AES();

                // Set mode if not CBC (CBC is default)
                if ($mode !== 'cbc') {
                    $modeConstants = [
                        'ctr' => CRYPT_MODE_CTR,
                        'ecb' => CRYPT_MODE_ECB,
                        'cbc' => CRYPT_MODE_CBC,
                        'cfb' => CRYPT_MODE_CFB,
                        'ofb' => CRYPT_MODE_OFB,
                    ];
                    if (isset($modeConstants[$mode])) {
                        $method = 'setMode';
                        $cipher->$method($modeConstants[$mode]);
                    }
                }

                return $cipher;
            }

            throw new Exception('No AES implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to create AES cipher: ' . $e->getMessage());
        }
    }

    /**
     * Decrypt a file that was encrypted with phpseclib v1 (legacy attachments).
     *
     * Files uploaded before the v1 -> v3 migration were encrypted with v1's
     * parameterless setPassword(), which derives a different AES key than v3 for
     * the same object key. This reproduces the original v1 key derivation so old
     * attachments stay downloadable after the upgrade.
     *
     * @param string $ciphertext Raw encrypted file content
     * @param string $objectKey  Object key used at encryption time
     * @return string Decrypted file content
     * @throws Exception
     */
    public static function decryptFileLegacyV1(string $ciphertext, string $objectKey): string
    {
        return (string) self::createLegacyAttachmentCipher($objectKey)->decrypt($ciphertext);
    }

    /**
     * Encrypt an item attachment with the existing CBC format using bounded buffers.
     *
     * @param resource $input Readable plaintext stream
     * @param resource $output Writable ciphertext stream
     * @param string $objectKey Raw attachment key
     */
    public static function encryptAttachmentToStream($input, $output, string $objectKey): void
    {
        $cipher = self::createAESCipher('cbc');
        $cipher->setIV(str_repeat("\0", 16));
        $cipher->setPassword($objectKey);
        $cipher->enableContinuousBuffer();
        $cipher->disablePadding();

        $bufferSize = 128 * 1024;
        do {
            $plaintext = stream_get_contents($input, $bufferSize);
            if ($plaintext === false || (strlen($plaintext) < $bufferSize && !feof($input))) {
                throw new \RuntimeException('Cannot read attachment plaintext');
            }

            // A whole buffer may exactly end the input. Pad an empty final buffer in that case.
            $isFinalBuffer = strlen($plaintext) < $bufferSize;
            if ($isFinalBuffer) {
                $cipher->enablePadding();
            }

            $ciphertext = $cipher->encrypt($plaintext);
            if (@fwrite($output, $ciphertext) !== strlen($ciphertext)) {
                throw new \RuntimeException('Cannot write attachment ciphertext');
            }
        } while (!$isFinalBuffer);
    }

    /**
     * Decrypt an item attachment into a private temporary stream using bounded buffers.
     *
     * @param resource $input Seekable encrypted file
     * @param resource $output Seekable temporary stream
     * @param string $objectKey Raw attachment key
     */
    public static function decryptAttachmentToStream($input, $output, string $objectKey): void
    {
        $cipher = self::createAESCipher('cbc');
        $cipher->setIV(str_repeat("\0", 16));
        $cipher->setPassword($objectKey);
        $cipher->enableContinuousBuffer();
        try {
            self::copyDecryptedAttachment($input, $output, $cipher);
        } catch (\phpseclib3\Exception\BadDecryptionException $e) {
            if (!rewind($input) || !rewind($output) || !ftruncate($output, 0)) {
                throw new \RuntimeException('Cannot reset the attachment streams', 0, $e);
            }
            self::copyDecryptedAttachment($input, $output, self::createLegacyAttachmentCipher($objectKey));
        }
        if (!rewind($output)) {
            throw new \RuntimeException('Cannot rewind the attachment stream');
        }
    }

    /**
     * Reproduce the password derivation used by phpseclib v1 attachments.
     */
    private static function createLegacyAttachmentCipher(string $objectKey): object
    {
        if (class_exists('Crypt_AES') === false) {
            throw new Exception('phpseclib v1 is not available to decrypt legacy attachments');
        }

        $cipher = new \Crypt_AES();
        $cipher->setPassword($objectKey);
        // enableContinuousBuffer() lives in the v1 base class (excluded from static
        // analysis); invoke it dynamically so the unresolved method is not flagged.
        $enableContinuousBuffer = 'enableContinuousBuffer';
        $cipher->$enableContinuousBuffer();

        return $cipher;
    }

    /**
     * Copy complete CBC blocks, unpadding only the last buffer.
     *
     * @param resource $input
     * @param resource $output
     */
    private static function copyDecryptedAttachment($input, $output, object $cipher): void
    {
        $remaining = (int) (fstat($input)['size'] ?? 0);
        if ($remaining <= 0 || $remaining % 16 !== 0) {
            throw new \RuntimeException('Invalid attachment ciphertext length');
        }
        $cipher->disablePadding();
        while ($remaining > 0) {
            $length = min($remaining, 128 * 1024);
            $block = stream_get_contents($input, $length);
            if ($block === false || strlen($block) !== $length) {
                throw new \RuntimeException('Cannot read attachment ciphertext');
            }
            $remaining -= $length;
            $plaintext = $cipher->decrypt($block);
            if (!is_string($plaintext) || strlen($plaintext) !== $length) {
                throw new \RuntimeException('Cannot decrypt attachment ciphertext');
            }
            if ($remaining === 0) {
                // Validate every PKCS#7 byte before accepting the legacy format's password derivation.
                $padding = ord($plaintext[$length - 1]);
                if ($padding < 1 || $padding > 16 || !hash_equals(
                    str_repeat(chr($padding), $padding),
                    substr($plaintext, -$padding)
                )) {
                    throw new \phpseclib3\Exception\BadDecryptionException('Invalid attachment padding');
                }
                $plaintext = substr($plaintext, 0, -$padding);
            }
            if (fwrite($output, $plaintext) !== strlen($plaintext)) {
                throw new \RuntimeException('Cannot write decrypted attachment');
            }
        }
    }

    /**
     * Load RSA key (public or private)
     *
     * @param string $key Key data (base64 encoded or plain PEM)
     * @return PublicKey|PrivateKey|\Crypt_RSA RSA key object
     * @throws Exception
     */
    public static function loadRSAKey(string $key): object
    {
        try {
            // Try to decode if base64
            $decodedKey = base64_decode($key, true);
            if ($decodedKey !== false && self::isPEM($decodedKey)) {
                $key = $decodedKey;
            }

            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\PublicKeyLoader')) {
                return PublicKeyLoader::load($key);
            }

            // Fallback to phpseclib v1
            if (class_exists('Crypt_RSA')) {
                $rsa = new \Crypt_RSA();
                $rsa->loadKey($key);
                return $rsa;
            }

            throw new Exception('No RSA implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to load RSA key: ' . $e->getMessage());
        }
    }

    /**
     * Decrypt data using RSA private key with explicit version
     *
     * Uses the specified phpseclib version for decryption
     *
     * @param string $data Encrypted data (raw binary or base64)
     * @param string $privateKey Private key in PKCS1 format (base64 encoded or plain)
     * @param int $version Encryption version (1=v1/SHA-1, 3=v3/SHA-256)
     * @return string Decrypted data
     * @throws Exception
     */
    public static function rsaDecryptWithVersion(string $data, string $privateKey, int $version): string
    {
        try {
            // Try to decode if base64
            $decodedKey = base64_decode($privateKey, true);
            if ($decodedKey !== false && self::isPEM($decodedKey)) {
                $privateKey = $decodedKey;
            }

            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\PublicKeyLoader')) {
                $key = PublicKeyLoader::load($privateKey);

                // Ensure we have a PrivateKey instance for decryption
                if (!$key instanceof PrivateKey) {
                    throw new Exception('Loaded key is not a valid RSA Private Key');
                }

                // Use appropriate hash based on version
                if ($version === 1) {
                    // phpseclib v1 used SHA-1
                    $key = $key->withHash('sha1')->withMGFHash('sha1');
                }
                // Version 3 uses default SHA-256 (no modification needed)

                return $key->decrypt($data);
            }

            // Fallback to phpseclib v1
            if (class_exists('Crypt_RSA')) {
                $rsa = new \Crypt_RSA();
                $rsa->loadKey($privateKey);
                return $rsa->decrypt($data);
            }

            throw new Exception('No RSA implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to decrypt with RSA (version ' . $version . '): ' . $e->getMessage());
        }
    }

    /**
     * Get the current encryption version for new data
     *
     * @return int Current version (always 3 for phpseclib v3)
     */
    public static function getCurrentVersion(): int
    {
        return 3;
    }

    /**
     * Decrypt data using RSA private key with version detection
     *
     * Returns both the decrypted data and the version that was used to decrypt
     *
     * @param string $data Encrypted data (raw binary or base64)
     * @param string $privateKey Private key in PKCS1 format (base64 encoded or plain)
     * @return array Array with keys: 'data' (decrypted string), 'version_used' (int: 1 or 3)
     * @throws Exception
     */
    public static function rsaDecryptWithVersionDetection(string $data, string $privateKey): array
    {
        try {
            // Try to decode if base64
            $decodedKey = base64_decode($privateKey, true);
            if ($decodedKey !== false && self::isPEM($decodedKey)) {
                $privateKey = $decodedKey;
            }

            // Try phpseclib v3
            if (class_exists('phpseclib3\\Crypt\\PublicKeyLoader')) {
                $key = PublicKeyLoader::load($privateKey);

                // Ensure we have a PrivateKey instance for decryption
                if (!$key instanceof PrivateKey) {
                    throw new Exception('Loaded key is not a valid RSA Private Key');
                }

                try {
                    // Try with SHA-256 (v3 default)
                    $decrypted = $key->decrypt($data);
                    return [
                        'data' => $decrypted,
                        'version_used' => 3,
                    ];
                } catch (Exception $e) {
                    // Fallback to SHA-1 (v1 default) for backward compatibility
                    try {
                        $key = $key->withHash('sha1')->withMGFHash('sha1');
                        $decrypted = $key->decrypt($data);
                        return [
                            'data' => $decrypted,
                            'version_used' => 1,  // Used v1 compatibility mode
                        ];
                    } catch (Exception $v1Exception) {
                        throw new Exception('Failed to decrypt with both v3 and v1: ' . $v1Exception->getMessage());
                    }
                }
            }

            // Fallback to phpseclib v1 library
            if (class_exists('Crypt_RSA')) {
                $rsa = new \Crypt_RSA();
                $rsa->loadKey($privateKey);
                $decrypted = $rsa->decrypt($data);
                return [
                    'data' => $decrypted,
                    'version_used' => 1,
                ];
            }

            throw new Exception('No RSA implementation available (phpseclib v1 or v3 required)');
        } catch (Exception $e) {
            throw new Exception('Failed to decrypt with RSA: ' . $e->getMessage());
        }
    }

    /**
     * Check if a string is PEM formatted
     *
     * @param string $data Data to check
     * @return bool True if PEM formatted
     */
    private static function isPEM(string $data): bool
    {
        return strpos($data, '-----BEGIN') !== false;
    }
}
