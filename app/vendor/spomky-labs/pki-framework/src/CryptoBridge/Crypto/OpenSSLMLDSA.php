<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoBridge\Crypto;

use function array_key_exists;
use function function_exists;
use function is_array;
use function is_string;
use const PHP_VERSION_ID;
use RuntimeException;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\Primitive\Integer;
use SpomkyLabs\Pki\ASN1\Type\Primitive\ObjectIdentifier;
use SpomkyLabs\Pki\ASN1\Type\Primitive\OctetString;
use SpomkyLabs\Pki\ASN1\Type\Tagged\ImplicitlyTaggedType;
use SpomkyLabs\Pki\CryptoEncoding\PEM;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\MLDSAAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\SignatureAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PrivateKeyInfo;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKeyInfo;
use function sprintf;
use UnexpectedValueException;

/**
 * ML-DSA signing and verification through the OpenSSL extension.
 *
 * ML-DSA is a one shot scheme, as EdDSA is: the message is not pre-hashed, and openssl_sign() and openssl_verify()
 * take 0 as the digest method, which the extension accepts since PHP 8.4. The algorithm itself comes with OpenSSL 3.5.
 * Without the former both functions raise an "Unknown digest algorithm" warning, without the latter the key does not
 * load: neither is called on such a runtime, which reports the algorithm as unsupported instead.
 *
 * OpenSSL uses the pure variant with an empty context string unless told otherwise, the only one certificates use.
 *
 * @internal
 *
 * @see https://www.rfc-editor.org/rfc/rfc9881#section-3
 */
final class OpenSSLMLDSA
{
    /**
     * The seed of RFC 9881's example keys, appendix C.1.
     */
    private const PROBE_SEED = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    /**
     * SHA-256 of the public key the example seed expands to in each parameter set, RFC 9881 appendix C.2.
     *
     * @var array<string, string>
     */
    private const PROBE_PUBLIC_KEY_SHA256 = [
        AlgorithmIdentifier::OID_ML_DSA_44 => '9f107644c1084526af3bc8098680b05499a2325a644e388fb4f970e058d19d46',
        AlgorithmIdentifier::OID_ML_DSA_65 => 'd666806e11cee19a7c989f7445f90dd419cf4d2d51db8c0fdb4c0f0a542238c9',
        AlgorithmIdentifier::OID_ML_DSA_87 => '91dc389cfaa01470b7f66eee45a4ae9026d154817c754dfe22298b3fa241ffcd',
    ];

    /**
     * Whether this runtime signs and verifies with each parameter set, once it has been asked.
     *
     * @var array<string, bool>
     */
    private static array $support = [];

    /**
     * Whether the OID names an ML-DSA parameter set.
     */
    public static function handles(string $oid): bool
    {
        return array_key_exists($oid, self::PROBE_PUBLIC_KEY_SHA256);
    }

    /**
     * Whether this runtime signs and verifies with the ML-DSA parameter set the OID names.
     *
     * Answered once per parameter set, by expanding the example seed, comparing the public key with the expected one,
     * signing the empty message and verifying the signature. The comparison is what tells FIPS 204 apart from a draft
     * of it that an OpenSSL provider might implement under the same name.
     */
    public static function isSupported(string $oid): bool
    {
        if (! array_key_exists($oid, self::$support)) {
            self::$support[$oid] = self::handles($oid)
                && PHP_VERSION_ID >= 80400
                && function_exists('openssl_sign')
                && self::probe($oid);
        }
        return self::$support[$oid];
    }

    /**
     * @throws UnexpectedValueException If the identifier has parameters or this runtime cannot sign with it
     * @throws RuntimeException If OpenSSL fails, on a private key it cannot load for instance
     */
    public static function sign(
        string $data,
        PrivateKeyInfo $privkey_info,
        SignatureAlgorithmIdentifier $algo
    ): string {
        MLDSAAlgorithmIdentifier::refuseSignatureParameters($algo->toASN1());
        if (! self::isSupported($algo->oid())) {
            throw new UnexpectedValueException(sprintf(
                '%s signing is not supported by this PHP runtime: it needs PHP 8.4 and OpenSSL 3.5 or later.',
                $algo->name()
            ));
        }
        $key = @openssl_pkey_get_private($privkey_info->toPEM()->string());
        if ($key === false) {
            throw new RuntimeException('Failed to load the private key: ' . self::lastError());
        }
        $signature = '';
        if (! @openssl_sign($data, $signature, $key, 0) || ! is_string($signature)) {
            throw new RuntimeException('openssl_sign() failed: ' . self::lastError());
        }
        return $signature;
    }

    /**
     * @throws UnexpectedValueException If the identifier has parameters or this runtime cannot verify with it
     * @throws RuntimeException If OpenSSL fails, on a public key it cannot load for instance
     */
    public static function verify(
        string $data,
        string $signature,
        PublicKeyInfo $pubkey_info,
        SignatureAlgorithmIdentifier $algo
    ): bool {
        MLDSAAlgorithmIdentifier::refuseSignatureParameters($algo->toASN1());
        if (! self::isSupported($algo->oid())) {
            throw new UnexpectedValueException(sprintf(
                '%s verification is not supported by this PHP runtime: it needs PHP 8.4 and OpenSSL 3.5 or later.',
                $algo->name()
            ));
        }
        $key = @openssl_pkey_get_public($pubkey_info->toPEM()->string());
        if ($key === false) {
            throw new RuntimeException('Failed to load the public key: ' . self::lastError());
        }
        $result = @openssl_verify($data, $signature, $key, 0);
        $error = self::lastError();
        if ($result !== 1 && $result !== 0) {
            throw new RuntimeException('openssl_verify() failed: ' . $error);
        }
        return $result === 1;
    }

    private static function probe(string $oid): bool
    {
        $der = Sequence::create(
            Integer::create(0),
            Sequence::create(ObjectIdentifier::create($oid)),
            OctetString::create(
                ImplicitlyTaggedType::create(0, OctetString::create((string) hex2bin(self::PROBE_SEED)))->toDER()
            )
        )->toDER();
        $key = @openssl_pkey_get_private(PEM::create(PEM::TYPE_PRIVATE_KEY, $der)->string());
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $publicKey = is_array($details) ? $details['key'] ?? null : null;
        $signature = '';
        $supported = $key !== false
            && is_string($publicKey)
            && hash('sha256', PublicKeyInfo::fromPEM(PEM::fromString($publicKey))->publicKeyData()->string())
                === self::PROBE_PUBLIC_KEY_SHA256[$oid]
            && @openssl_sign('', $signature, $key, 0)
            && is_string($signature)
            && @openssl_verify('', $signature, $publicKey, 0) === 1;
        self::lastError();
        return $supported;
    }

    /**
     * Empty the OpenSSL error queue, returning its last message.
     */
    private static function lastError(): string
    {
        $message = '';
        while (($error = openssl_error_string()) !== false) {
            $message = $error;
        }
        return $message;
    }
}
