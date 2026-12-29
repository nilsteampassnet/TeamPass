<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoBridge\Crypto;

use function chr;
use function hash;
use function hash_equals;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use const OPENSSL_NO_PADDING;
use OpenSSLAsymmetricKey;
use function ord;
use function pack;
use RuntimeException;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\RSAEncryptionAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Signature\RSASSAPSSAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKeyInfo;
use function sprintf;
use function str_repeat;
use function strcmp;
use function strlen;
use function substr;
use UnexpectedValueException;

/**
 * RSASSA-PSS signature verification for OpenSSLCrypto.
 *
 * openssl_verify() only takes a PSS padding since PHP 8.5, and then finds the salt length in the signature rather
 * than checking the one the parameters name, always uses the signature hash for MGF1 and refuses an id-RSASSA-PSS key.
 * A signature it accepts may thus be refused by `openssl verify`, and only on some runtimes. The signature is
 * checked here instead, on every runtime: OpenSSL applies the public key (RSAVP1), and EMSA-PSS-VERIFY checks the
 * result against the parameters of the signature.
 *
 * Every input is public, so nothing here has to run in constant time; the comparisons use hash_equals() anyway.
 *
 * @see https://tools.ietf.org/html/rfc8017#section-8.1.2
 * @see https://tools.ietf.org/html/rfc8017#section-9.1.2
 * @see https://tools.ietf.org/html/rfc4055#section-3.3
 *
 * @internal
 */
final class RSASSAPSSVerifier
{
    /**
     * The hash functions RSASSA-PSS-params may name, and their name for hash().
     *
     * @var array<string, string>
     */
    private const HASH_FUNCTIONS = [
        AlgorithmIdentifier::OID_SHA1 => 'sha1',
        AlgorithmIdentifier::OID_SHA224 => 'sha224',
        AlgorithmIdentifier::OID_SHA256 => 'sha256',
        AlgorithmIdentifier::OID_SHA384 => 'sha384',
        AlgorithmIdentifier::OID_SHA512 => 'sha512',
    ];

    /**
     * Whether a signature made with the given parameters can be verified.
     */
    public static function supports(RSASSAPSSAlgorithmIdentifier $algo): bool
    {
        try {
            self::hashFunctions($algo);
        } catch (UnexpectedValueException) {
            return false;
        }
        return true;
    }

    public static function verify(
        string $data,
        string $signature,
        PublicKeyInfo $pubkey_info,
        RSASSAPSSAlgorithmIdentifier $algo
    ): bool {
        [$hash, $maskGenHash] = self::hashFunctions($algo);
        self::checkKeyRestrictions($pubkey_info, $algo);
        $key = self::loadPublicKey($pubkey_info);
        [$modulus, $modBits] = self::modulus($key);
        $k = intdiv($modBits + 7, 8);
        if (strlen($signature) !== $k || strlen($modulus) !== $k || strcmp($signature, $modulus) >= 0) {
            return false;
        }
        $m = '';
        if (! @openssl_public_decrypt($signature, $m, $key, OPENSSL_NO_PADDING) || ! is_string($m)) {
            throw new RuntimeException('RSA public key operation failed: ' . self::lastError());
        }
        if (strlen($m) !== $k) {
            throw new RuntimeException('RSA public key operation failed.');
        }
        $emLen = intdiv($modBits + 6, 8);
        if ($emLen < $k && $m[0] !== "\0") {
            return false;
        }
        return self::emsaPSSVerify(
            $data,
            substr($m, $k - $emLen),
            $modBits - 1,
            $hash,
            $maskGenHash,
            $algo->saltLength()
        );
    }

    /**
     * The names, for hash(), of the hash function and of the MGF1 hash function of the signature.
     *
     * @return array{string, string}
     */
    private static function hashFunctions(RSASSAPSSAlgorithmIdentifier $algo): array
    {
        if (! $algo->hasParameters()) {
            throw new UnexpectedValueException('An RSASSA-PSS signature algorithm must have parameters.');
        }
        $hash = self::HASH_FUNCTIONS[$algo->hashAlgorithm()->oid()] ?? throw new UnexpectedValueException(sprintf(
            'RSASSA-PSS hash algorithm %s is not supported.',
            $algo->hashAlgorithm()
                ->name()
        ));
        $maskGenHashAlgorithm = $algo->maskGenHashAlgorithm();
        if ($maskGenHashAlgorithm === null) {
            throw new UnexpectedValueException(sprintf(
                'RSASSA-PSS mask generation function %s is not supported.',
                $algo->maskGenAlgorithm()
                    ->oid()
            ));
        }
        $maskGenHash = self::HASH_FUNCTIONS[$maskGenHashAlgorithm->oid()] ?? throw new UnexpectedValueException(
            sprintf('RSASSA-PSS MGF1 hash algorithm %s is not supported.', $maskGenHashAlgorithm->name())
        );
        if ($algo->trailerField() !== 1) {
            throw new UnexpectedValueException(sprintf(
                'RSASSA-PSS trailer field %d is not supported.',
                $algo->trailerField()
            ));
        }
        return [$hash, $maskGenHash];
    }

    /**
     * An id-RSASSA-PSS key with parameters only verifies signatures with the same parameters, except for the salt
     * length, which must be at least the key's.
     */
    private static function checkKeyRestrictions(PublicKeyInfo $pubkey_info, RSASSAPSSAlgorithmIdentifier $algo): void
    {
        $restrictions = $pubkey_info->algorithmIdentifier();
        if ($restrictions->oid() !== AlgorithmIdentifier::OID_RSASSA_PSS_ENCRYPTION) {
            return;
        }
        if (! $restrictions instanceof RSASSAPSSAlgorithmIdentifier) {
            throw new UnexpectedValueException('The RSASSA-PSS parameters of the key cannot be read.');
        }
        if (! $restrictions->hasParameters()) {
            return;
        }
        if ($restrictions->hashAlgorithm()->oid() !== $algo->hashAlgorithm()->oid()
            || $restrictions->maskGenAlgorithm()->oid() !== $algo->maskGenAlgorithm()->oid()
            || $restrictions->maskGenHashAlgorithm()?->oid() !== $algo->maskGenHashAlgorithm()?->oid()
            || $restrictions->trailerField() !== $algo->trailerField()) {
            throw new UnexpectedValueException(
                'The RSASSA-PSS parameters of the signature are not those the key is restricted to.'
            );
        }
        if ($algo->saltLength() < $restrictions->saltLength()) {
            throw new UnexpectedValueException(sprintf(
                'RSASSA-PSS salt length %d is below the minimum of %d the key is restricted to.',
                $algo->saltLength(),
                $restrictions->saltLength()
            ));
        }
    }

    /**
     * Load the key as an rsaEncryption key: OpenSSL refuses the raw public key operation on an id-RSASSA-PSS key,
     * and both carry the same RSAPublicKey.
     */
    private static function loadPublicKey(PublicKeyInfo $pubkey_info): OpenSSLAsymmetricKey
    {
        $rsa = PublicKeyInfo::create(RSAEncryptionAlgorithmIdentifier::create(), $pubkey_info->publicKeyData());
        $key = @openssl_pkey_get_public((string) $rsa->toPEM());
        if ($key === false) {
            throw new RuntimeException('Failed to load the public key: ' . self::lastError());
        }
        return $key;
    }

    /**
     * @return array{string, int} The modulus, big-endian, and its length in bits
     */
    private static function modulus(OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        $rsa = is_array($details) ? $details['rsa'] ?? null : null;
        $bits = is_array($details) ? $details['bits'] ?? null : null;
        if (! is_array($rsa) || ! is_string($rsa['n'] ?? null) || ! is_int($bits)) {
            throw new RuntimeException('Failed to read the RSA public key.');
        }
        return [$rsa['n'], $bits];
    }

    /**
     * EMSA-PSS-VERIFY.
     *
     * @param string $em Encoded message, of ceil(emBits / 8) octets
     */
    private static function emsaPSSVerify(
        string $message,
        string $em,
        int $emBits,
        string $hash,
        string $maskGenHash,
        int $saltLength
    ): bool {
        $mHash = hash($hash, $message, true);
        $hLen = strlen($mHash);
        $emLen = strlen($em);
        if ($saltLength > $emLen - $hLen - 2) {
            return false;
        }
        if ($em[$emLen - 1] !== "\xbc") {
            return false;
        }
        $maskedDB = substr($em, 0, $emLen - $hLen - 1);
        $h = substr($em, $emLen - $hLen - 1, $hLen);
        $leftmost = 0xFF >> (8 * $emLen - $emBits);
        if ((ord($maskedDB[0]) & ~$leftmost) !== 0) {
            return false;
        }
        $db = $maskedDB ^ self::mgf1($h, $emLen - $hLen - 1, $maskGenHash);
        $db[0] = chr(ord($db[0]) & $leftmost);
        $psLen = $emLen - $hLen - $saltLength - 2;
        if (! hash_equals(str_repeat("\0", $psLen) . "\x01", substr($db, 0, $psLen + 1))) {
            return false;
        }
        $salt = substr($db, $psLen + 1);
        return hash_equals($h, hash($hash, "\0\0\0\0\0\0\0\0" . $mHash . $salt, true));
    }

    private static function mgf1(string $seed, int $length, string $hash): string
    {
        $mask = '';
        for ($counter = 0; strlen($mask) < $length; ++$counter) {
            $mask .= hash($hash, $seed . pack('N', $counter), true);
        }
        return substr($mask, 0, $length);
    }

    private static function lastError(): ?string
    {
        $msg = null;
        while (false !== ($err = openssl_error_string())) {
            $msg = $err;
        }
        return $msg;
    }
}
