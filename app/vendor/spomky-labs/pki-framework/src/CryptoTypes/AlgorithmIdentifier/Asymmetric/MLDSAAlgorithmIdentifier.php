<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric;

use const E_USER_DEPRECATED;
use function in_array;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AsymmetricCryptoAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\SignatureAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\SpecificAlgorithmIdentifier;
use function sprintf;
use UnexpectedValueException;

/**
 * Algorithm identifier for the Module-Lattice-Based Digital Signature Algorithm (ML-DSA) of FIPS 204.
 *
 * Same algorithm identifier is used for public and private keys as well as for signatures. It names the pure variant
 * with an empty context string: HashML-DSA has identifiers of its own, which RFC 9881 keeps out of certificates.
 *
 * The parameters must be absent. An identifier that has some was read as a generic one before ML-DSA was supported,
 * so it is still read, with a deprecation notice, and keeps them to be written back unchanged. As the algorithm of a
 * signature, such an identifier was refused, and still is: see refuseSignatureParameters().
 *
 * @see https://www.rfc-editor.org/rfc/rfc9881#section-2
 */
abstract class MLDSAAlgorithmIdentifier extends SpecificAlgorithmIdentifier implements AsymmetricCryptoAlgorithmIdentifier, SignatureAlgorithmIdentifier
{
    protected function __construct(
        string $oid,
        private readonly ?UnspecifiedType $params = null
    ) {
        parent::__construct($oid);
        if ($params !== null) {
            @trigger_error(sprintf(
                'Parameters in the %s algorithm identifier are deprecated and will be refused in 2.0.0. They must '
                . 'be absent.',
                $this->name()
            ), E_USER_DEPRECATED);
        }
    }

    /**
     * Refuse the encoding of a signature algorithm identifier that names ML-DSA and has parameters.
     *
     * Signed structures read it before it is decoded, so that it raises no deprecation notice on its way to the
     * refusal.
     *
     * @internal
     *
     * @throws UnexpectedValueException
     */
    public static function refuseSignatureParameters(Sequence $seq): void
    {
        if (! $seq->has(1)) {
            return;
        }
        $oid = $seq->at(0)
            ->asObjectIdentifier()
            ->oid();
        if (in_array($oid, [self::OID_ML_DSA_44, self::OID_ML_DSA_65, self::OID_ML_DSA_87], true)) {
            throw new UnexpectedValueException(sprintf(
                'Unsupported signature algorithm %s: the parameters of an ML-DSA algorithm identifier must be absent.',
                $oid
            ));
        }
    }

    public function supportsKeyAlgorithm(AlgorithmIdentifier $algo): bool
    {
        return $algo->oid() === $this->oid;
    }

    protected function paramsASN1(): ?Element
    {
        return $this->params?->asElement();
    }
}
