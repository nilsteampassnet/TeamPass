<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\Asymmetric\MLDSA;

use SpomkyLabs\Pki\ASN1\Type\Primitive\BitString;
use SpomkyLabs\Pki\ASN1\Type\Primitive\OctetString;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\MLDSAAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKey;
use function sprintf;
use function strlen;
use UnexpectedValueException;

/**
 * ML-DSA public key, the encoding of FIPS 204 whose size the parameter set fixes.
 *
 * A SubjectPublicKeyInfo carries it as the content of its BIT STRING, without any other wrapping. Elsewhere it is
 * encoded as an OCTET STRING, which is what `toDER()` produces.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9881#section-4
 */
final class MLDSAPublicKey extends PublicKey
{
    /**
     * Size of the public key, in bytes, per parameter set.
     *
     * @var array<string, int>
     */
    private const LENGTHS = [
        AlgorithmIdentifier::OID_ML_DSA_44 => 1312,
        AlgorithmIdentifier::OID_ML_DSA_65 => 1952,
        AlgorithmIdentifier::OID_ML_DSA_87 => 2592,
    ];

    private function __construct(
        private readonly MLDSAAlgorithmIdentifier $algo,
        private readonly string $publicKey
    ) {
        $expected = self::LENGTHS[$algo->oid()] ?? null;
        if ($expected === null) {
            throw new UnexpectedValueException(sprintf('%s is not an ML-DSA parameter set.', $algo->name()));
        }
        if (strlen($publicKey) !== $expected) {
            throw new UnexpectedValueException(sprintf(
                '%s public key must be %d bytes long, got %d.',
                $algo->name(),
                $expected,
                strlen($publicKey)
            ));
        }
    }

    /**
     * @param string $publicKey Encoded public key
     */
    public static function create(MLDSAAlgorithmIdentifier $algo, string $publicKey): self
    {
        return new self($algo, $publicKey);
    }

    public function algorithmIdentifier(): AlgorithmIdentifierType
    {
        return $this->algo;
    }

    public function toDER(): string
    {
        return OctetString::create($this->publicKey)->toDER();
    }

    public function subjectPublicKey(): BitString
    {
        return BitString::create($this->publicKey);
    }
}
