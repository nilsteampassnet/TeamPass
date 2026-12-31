<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\AttributeCertificate;

use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\Primitive\BitString;
use SpomkyLabs\Pki\ASN1\Type\Primitive\Enumerated;
use SpomkyLabs\Pki\ASN1\Type\Primitive\ObjectIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\X509\Certificate\Certificate;

/**
 * Implements *ObjectDigestInfo* ASN.1 type.
 *
 * @see https://tools.ietf.org/html/rfc5755#section-4.1
 * @see https://tools.ietf.org/html/rfc5755#section-7.3
 */
final class ObjectDigestInfo
{
    public const TYPE_PUBLIC_KEY = 0;

    public const TYPE_PUBLIC_KEY_CERT = 1;

    public const TYPE_OTHER_OBJECT_TYPES = 2;

    /**
     * Digest algorithms an object digest can be checked with, by OID.
     *
     * @var array<string, string>
     */
    private const DIGEST_ALGORITHMS = [
        AlgorithmIdentifier::OID_SHA1 => 'sha1',
        AlgorithmIdentifier::OID_SHA224 => 'sha224',
        AlgorithmIdentifier::OID_SHA256 => 'sha256',
        AlgorithmIdentifier::OID_SHA384 => 'sha384',
        AlgorithmIdentifier::OID_SHA512 => 'sha512',
    ];

    private function __construct(
        private readonly int $digestedObjectType,
        private readonly AlgorithmIdentifierType $digestAlgorithm,
        private readonly BitString $objectDigest,
        private readonly ?string $otherObjectTypeID
    ) {
    }

    public static function create(
        int $digestedObjectType,
        AlgorithmIdentifierType $digestAlgorithm,
        BitString $objectDigest,
        ?string $otherObjectTypeID = null
    ): self {
        return new self($digestedObjectType, $digestAlgorithm, $objectDigest, $otherObjectTypeID);
    }

    /**
     * Initialize from ASN.1.
     */
    public static function fromASN1(Sequence $seq): self
    {
        $idx = 0;
        $oid = null;
        $type = $seq->at($idx++)
            ->asEnumerated()
            ->intNumber();
        if ($seq->has($idx, Element::TYPE_OBJECT_IDENTIFIER)) {
            $oid = $seq->at($idx++)
                ->asObjectIdentifier()
                ->oid();
        }
        $algo = AlgorithmIdentifier::fromASN1($seq->at($idx++)->asSequence());
        $digest = $seq->at($idx)
            ->asBitString();
        return self::create($type, $algo, $digest, $oid);
    }

    /**
     * Get the type of the digested object.
     */
    public function digestedObjectType(): int
    {
        return $this->digestedObjectType;
    }

    /**
     * Get the digest algorithm.
     */
    public function digestAlgorithm(): AlgorithmIdentifierType
    {
        return $this->digestAlgorithm;
    }

    /**
     * Get the digest of the object.
     */
    public function objectDigest(): BitString
    {
        return $this->objectDigest;
    }

    /**
     * Check whether the digest is the one of the given certificate's public key or of the certificate itself.
     *
     * The public key is digested as the DER encoding of its SubjectPublicKeyInfo, the certificate as its encoding,
     * signature included. Only these two object types, digested with SHA-1 or SHA-2, can be checked: any other
     * digest identifies no certificate, nor does one that carries an otherObjectTypeID, which must be absent for them.
     *
     * @see https://tools.ietf.org/html/rfc5755#section-7.3
     */
    public function identifiesPKC(Certificate $cert): bool
    {
        $algorithm = self::DIGEST_ALGORITHMS[$this->digestAlgorithm->oid()] ?? null;
        $data = match ($this->digestedObjectType) {
            self::TYPE_PUBLIC_KEY => $cert->tbsCertificate()
                ->subjectPublicKeyInfo()
                ->toDER(),
            self::TYPE_PUBLIC_KEY_CERT => $cert->toDER(),
            default => null,
        };
        if ($algorithm === null || $data === null || $this->otherObjectTypeID !== null || $this->objectDigest->unusedBits() !== 0) {
            return false;
        }
        return hash_equals(hash($algorithm, $data, true), $this->objectDigest->string());
    }

    /**
     * Generate ASN.1 structure.
     */
    public function toASN1(): Sequence
    {
        $elements = [Enumerated::create($this->digestedObjectType)];
        if (isset($this->otherObjectTypeID)) {
            $elements[] = ObjectIdentifier::create($this->otherObjectTypeID);
        }
        $elements[] = $this->digestAlgorithm->toASN1();
        $elements[] = $this->objectDigest;
        return Sequence::create(...$elements);
    }
}
