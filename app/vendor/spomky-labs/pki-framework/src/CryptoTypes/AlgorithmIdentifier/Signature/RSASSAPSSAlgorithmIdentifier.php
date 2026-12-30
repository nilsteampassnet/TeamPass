<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Signature;

use function count;
use function in_array;
use InvalidArgumentException;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Exception\DecodeException;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\Primitive\Integer;
use SpomkyLabs\Pki\ASN1\Type\Primitive\NullType;
use SpomkyLabs\Pki\ASN1\Type\Primitive\ObjectIdentifier;
use SpomkyLabs\Pki\ASN1\Type\Tagged\ExplicitlyTaggedType;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AsymmetricCryptoAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\HashAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\GenericAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Hash\SHA1AlgorithmIdentifier;
use function sprintf;

/**
 * RSASSA-PSS algorithm identifier, with its RSASSA-PSS-params.
 *
 * The same identifier names the signature algorithm and, in a SubjectPublicKeyInfo, an RSA key restricted to it. A
 * signature requires the parameters, a key may go without them. Without parameters, the accessors return the
 * default values of RSASSA-PSS-params.
 *
 * Parameters read from ASN.1 are kept, and re-encoded, as they came. Any hash and mask generation function is read;
 * which ones can be verified is the crypto engine's business.
 *
 * @see https://tools.ietf.org/html/rfc4055#section-3.1
 * @see https://tools.ietf.org/html/rfc8017#appendix-A.2.3
 */
final class RSASSAPSSAlgorithmIdentifier extends RSASignatureAlgorithmIdentifier implements AsymmetricCryptoAlgorithmIdentifier
{
    public const OID_MGF1 = '1.2.840.113549.1.1.8';

    private const DEFAULT_SALT_LENGTH = 20;

    private const DEFAULT_TRAILER_FIELD = 1;

    private function __construct(
        private readonly ?Element $params,
        private readonly bool $hasParameters,
        private readonly AlgorithmIdentifierType $hashAlgorithm,
        private readonly GenericAlgorithmIdentifier $maskGenAlgorithm,
        private readonly ?AlgorithmIdentifierType $maskGenHashAlgorithm,
        private readonly int $saltLength,
        private readonly int $trailerField
    ) {
        parent::__construct(self::OID_RSASSA_PSS_ENCRYPTION);
    }

    /**
     * Parameters that take a default value are omitted, and the hash algorithms carry NULL parameters, as RFC 4055
     * section 2.1 has them in RSASSA-PSS-params.
     *
     * @param HashAlgorithmIdentifier $hashAlgorithm Hash function of the signature
     * @param HashAlgorithmIdentifier $maskGenHashAlgorithm Hash function of MGF1
     * @param int $saltLength Length of the salt, in octets
     */
    public static function create(
        HashAlgorithmIdentifier $hashAlgorithm,
        HashAlgorithmIdentifier $maskGenHashAlgorithm,
        int $saltLength
    ): self {
        if ($saltLength < 0) {
            throw new InvalidArgumentException('The salt length must not be negative.');
        }
        $elements = [];
        if ($hashAlgorithm->oid() !== self::OID_SHA1) {
            $elements[] = ExplicitlyTaggedType::create(0, self::hashAlgorithmASN1($hashAlgorithm));
        }
        if ($maskGenHashAlgorithm->oid() !== self::OID_SHA1) {
            $elements[] = ExplicitlyTaggedType::create(
                1,
                Sequence::create(ObjectIdentifier::create(self::OID_MGF1), self::hashAlgorithmASN1($maskGenHashAlgorithm))
            );
        }
        if ($saltLength !== self::DEFAULT_SALT_LENGTH) {
            $elements[] = ExplicitlyTaggedType::create(2, Integer::create($saltLength));
        }
        return self::fromASN1Params(UnspecifiedType::create(Sequence::create(...$elements)));
    }

    /**
     * Absent and NULL parameters are both read as no parameters, NULL being what this library has written for an
     * RSASSA-PSS private key.
     */
    public static function fromASN1Params(?UnspecifiedType $params = null): self
    {
        if ($params === null || $params->asElement() instanceof NullType) {
            return new self(
                $params?->asElement(),
                false,
                SHA1AlgorithmIdentifier::create(),
                self::defaultMaskGenAlgorithm(),
                SHA1AlgorithmIdentifier::create(),
                self::DEFAULT_SALT_LENGTH,
                self::DEFAULT_TRAILER_FIELD
            );
        }
        $seq = $params->asSequence();
        $seq->assertTaggedFields('RSASSA-PSS-params', 0, 0, 1, 2, 3);
        $hashAlgorithm = SHA1AlgorithmIdentifier::create();
        if ($seq->hasTagged(0)) {
            $hashAlgorithm = self::algorithmIdentifierFromASN1(
                $seq->getTagged(0)
                    ->asExplicit()
                    ->asSequence()
            );
        }
        $maskGenAlgorithm = self::defaultMaskGenAlgorithm();
        $maskGenHashAlgorithm = SHA1AlgorithmIdentifier::create();
        if ($seq->hasTagged(1)) {
            [$maskGenAlgorithm, $maskGenHashAlgorithm] = self::maskGenAlgorithmFromASN1(
                $seq->getTagged(1)
                    ->asExplicit()
                    ->asSequence()
            );
        }
        $saltLength = self::DEFAULT_SALT_LENGTH;
        if ($seq->hasTagged(2)) {
            $saltLength = $seq->getTagged(2)
                ->asExplicit()
                ->asInteger()
                ->intNumber();
            if ($saltLength < 0) {
                throw new DecodeException('RSASSA-PSS salt length must not be negative.');
            }
        }
        $trailerField = self::DEFAULT_TRAILER_FIELD;
        if ($seq->hasTagged(3)) {
            $trailerField = $seq->getTagged(3)
                ->asExplicit()
                ->asInteger()
                ->intNumber();
        }
        return new self(
            $seq,
            true,
            $hashAlgorithm,
            $maskGenAlgorithm,
            $maskGenHashAlgorithm,
            $saltLength,
            $trailerField
        );
    }

    public function name(): string
    {
        return 'rsassa-pss';
    }

    /**
     * Both an rsaEncryption key and an id-RSASSA-PSS key can verify an RSASSA-PSS signature.
     */
    public function supportsKeyAlgorithm(AlgorithmIdentifier $algo): bool
    {
        return in_array($algo->oid(), [self::OID_RSA_ENCRYPTION, self::OID_RSASSA_PSS_ENCRYPTION], true);
    }

    /**
     * Whether the identifier has RSASSA-PSS-params, which a signature requires.
     */
    public function hasParameters(): bool
    {
        return $this->hasParameters;
    }

    public function hashAlgorithm(): AlgorithmIdentifierType
    {
        return $this->hashAlgorithm;
    }

    public function maskGenAlgorithm(): GenericAlgorithmIdentifier
    {
        return $this->maskGenAlgorithm;
    }

    /**
     * Hash function of MGF1, null when the mask generation function is another one.
     */
    public function maskGenHashAlgorithm(): ?AlgorithmIdentifierType
    {
        return $this->maskGenHashAlgorithm;
    }

    /**
     * Length of the salt, in octets.
     */
    public function saltLength(): int
    {
        return $this->saltLength;
    }

    /**
     * Trailer field; 1 stands for the trailer octet 0xbc, the only one defined.
     */
    public function trailerField(): int
    {
        return $this->trailerField;
    }

    protected function paramsASN1(): ?Element
    {
        return $this->params;
    }

    private static function hashAlgorithmASN1(HashAlgorithmIdentifier $algo): Sequence
    {
        return Sequence::create(ObjectIdentifier::create($algo->oid()), NullType::create());
    }

    private static function defaultMaskGenAlgorithm(): GenericAlgorithmIdentifier
    {
        return GenericAlgorithmIdentifier::create(
            self::OID_MGF1,
            UnspecifiedType::create(
                self::hashAlgorithmASN1(SHA1AlgorithmIdentifier::create())
            )
        );
    }

    /**
     * @return array{GenericAlgorithmIdentifier, ?AlgorithmIdentifierType}
     */
    private static function maskGenAlgorithmFromASN1(Sequence $seq): array
    {
        $count = count($seq);
        if ($count < 1 || $count > 2) {
            throw new DecodeException(sprintf('RSASSA-PSS maskGenAlgorithm must have 1 or 2 elements, got %d.', $count));
        }
        $oid = $seq->at(0)
            ->asObjectIdentifier()
            ->oid();
        $params = $seq->has(1) ? $seq->at(1) : null;
        $hashAlgorithm = null;
        if ($oid === self::OID_MGF1) {
            if ($params === null) {
                throw new DecodeException('MGF1 must name its hash algorithm.');
            }
            $hashAlgorithm = self::algorithmIdentifierFromASN1($params->asSequence());
        }
        return [GenericAlgorithmIdentifier::create($oid, $params), $hashAlgorithm];
    }

    private static function algorithmIdentifierFromASN1(Sequence $seq): AlgorithmIdentifier
    {
        if (count($seq) === 0) {
            throw new DecodeException('RSASSA-PSS-params has an empty algorithm identifier.');
        }
        return AlgorithmIdentifier::fromASN1($seq);
    }
}
