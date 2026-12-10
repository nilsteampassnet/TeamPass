<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\Signature;

use InvalidArgumentException;
use SpomkyLabs\Pki\ASN1\Exception\DecodeException;
use SpomkyLabs\Pki\ASN1\Type\Primitive\BitString;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\Ed25519AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\Ed448AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Signature\ECSignatureAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Signature\RSASignatureAlgorithmIdentifier;

/**
 * Base class for signature values.
 */
abstract class Signature
{
    /**
     * Get the signature as a BitString.
     */
    abstract public function bitString(): BitString;

    /**
     * Get signature object by signature data and used algorithm.
     *
     * @param string $data Signature value
     * @param AlgorithmIdentifierType $algo Algorithm identifier
     *
     * @throws DecodeException If the signature value is malformed for the algorithm
     */
    public static function fromSignatureData(string $data, AlgorithmIdentifierType $algo): self
    {
        if ($algo instanceof RSASignatureAlgorithmIdentifier) {
            return RSASignature::fromSignatureString($data);
        }
        if ($algo instanceof ECSignatureAlgorithmIdentifier) {
            return ECSignature::fromDER($data);
        }
        try {
            if ($algo instanceof Ed25519AlgorithmIdentifier) {
                return Ed25519Signature::create($data);
            }
            if ($algo instanceof Ed448AlgorithmIdentifier) {
                return Ed448Signature::create($data);
            }
        } catch (InvalidArgumentException $e) {
            // The constructors refuse a value of the wrong length the way they refuse a bad argument. Here the value
            // was read from an encoding, so it is a decoding failure, reported like those of an ECDSA signature.
            throw new DecodeException($e->getMessage(), 0, $e);
        }
        return GenericSignature::create(BitString::create($data), $algo);
    }
}
