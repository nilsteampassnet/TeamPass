<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\Asymmetric;

use function chr;
use function count;
use const E_USER_DEPRECATED;
use InvalidArgumentException;
use function ord;
use RuntimeException;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\Primitive\BitString;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\CryptoEncoding\PEM;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\ECPublicKeyAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\MLDSAAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\EC\ECPublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\MLDSA\MLDSAPublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\RFC8410\Curve25519\Ed25519PublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\RFC8410\Curve25519\X25519PublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\RFC8410\Curve448\Ed448PublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\RFC8410\Curve448\X448PublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\RSA\RSAPublicKey;
use UnexpectedValueException;

/**
 * Implements X.509 SubjectPublicKeyInfo ASN.1 type.
 *
 * @see https://tools.ietf.org/html/rfc5280#section-4.1
 */
final class PublicKeyInfo
{
    /**
     * @param AlgorithmIdentifierType $algo Algorithm
     * @param BitString $publicKey Public key data
     */
    private function __construct(
        private readonly AlgorithmIdentifierType $algo,
        private readonly BitString $publicKey
    ) {
    }

    public static function create(AlgorithmIdentifierType $algo, BitString $publicKey): self
    {
        return new self($algo, $publicKey);
    }

    /**
     * Initialize from ASN.1.
     *
     * SubjectPublicKeyInfo has two fields (RFC 5280 section 4.1). Elements after them are ignored, with a
     * deprecation notice, and will be refused in 2.0.0.
     */
    public static function fromASN1(Sequence $seq): self
    {
        $algo = AlgorithmIdentifier::fromASN1($seq->at(0)->asSequence());
        $key = $seq->at(1)
            ->asBitString();
        if (count($seq) > 2) {
            @trigger_error(
                'A SubjectPublicKeyInfo with ' . count($seq) . ' elements is deprecated and will be refused in 2.0.0. '
                . 'Only the first 2 elements are read.',
                E_USER_DEPRECATED
            );
        }
        return self::create($algo, $key);
    }

    /**
     * Initialize from a PublicKey.
     */
    public static function fromPublicKey(PublicKey $key): self
    {
        return self::create($key->algorithmIdentifier(), $key->subjectPublicKey());
    }

    /**
     * Initialize from PEM.
     */
    public static function fromPEM(PEM $pem): self
    {
        return match ($pem->type()) {
            PEM::TYPE_PUBLIC_KEY => self::fromDER($pem->data()),
            PEM::TYPE_RSA_PUBLIC_KEY => RSAPublicKey::fromDER($pem->data())->publicKeyInfo(),
            default => throw new UnexpectedValueException('Invalid PEM type.'),
        };
    }

    /**
     * Initialize from DER data.
     */
    public static function fromDER(string $data): self
    {
        return self::fromASN1(UnspecifiedType::fromDER($data)->asSequence());
    }

    /**
     * Get algorithm identifier.
     */
    public function algorithmIdentifier(): AlgorithmIdentifierType
    {
        return $this->algo;
    }

    /**
     * Get public key data.
     */
    public function publicKeyData(): BitString
    {
        return $this->publicKey;
    }

    /**
     * Get public key.
     *
     * A key restricted to RSASSA-PSS is the same RSAPublicKey as an rsaEncryption key, only the algorithm identifier
     * differs (RFC 4055 section 1.2): it is read as an RSAPublicKey that keeps id-RSASSA-PSS and its parameters.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc4055#section-1.2
     */
    public function publicKey(): PublicKey
    {
        $algo = $this->algorithmIdentifier();
        switch ($algo->oid()) {
            // RSA
            case AlgorithmIdentifier::OID_RSA_ENCRYPTION:
                return RSAPublicKey::fromDER($this->publicKey->string());
            case AlgorithmIdentifier::OID_RSASSA_PSS_ENCRYPTION:
                return RSAPublicKey::fromDER($this->publicKey->string())->withAlgorithmIdentifier($algo);
                // Elliptic Curve
            case AlgorithmIdentifier::OID_EC_PUBLIC_KEY:
                if (! $algo instanceof ECPublicKeyAlgorithmIdentifier) {
                    throw new UnexpectedValueException('Not an EC algorithm.');
                }
                // ECPoint is directly mapped into public key data. The constructor refuses a malformed point as it
                // refuses a bad argument; read from an encoding, it is malformed key data, reported as the other key
                // types report theirs.
                try {
                    return ECPublicKey::create($this->publicKey->string(), $algo->namedCurve());
                } catch (InvalidArgumentException $e) {
                    throw new UnexpectedValueException($e->getMessage(), 0, $e);
                }
                // Ed25519
            case AlgorithmIdentifier::OID_ED25519:
                return Ed25519PublicKey::create($this->publicKey->string());
                // X25519
            case AlgorithmIdentifier::OID_X25519:
                return X25519PublicKey::create($this->publicKey->string());
                // Ed448
            case AlgorithmIdentifier::OID_ED448:
                return Ed448PublicKey::create($this->publicKey->string());
                // X448
            case AlgorithmIdentifier::OID_X448:
                return X448PublicKey::create($this->publicKey->string());
            case AlgorithmIdentifier::OID_ML_DSA_44:
            case AlgorithmIdentifier::OID_ML_DSA_65:
            case AlgorithmIdentifier::OID_ML_DSA_87:
                if (! $algo instanceof MLDSAAlgorithmIdentifier) {
                    throw new UnexpectedValueException('Not an ML-DSA algorithm.');
                }
                return MLDSAPublicKey::create($algo, $this->publicKey->string());
        }
        throw new RuntimeException('Public key ' . $algo->name() . ' not supported.');
    }

    /**
     * Get key identifier using method 1 as described by RFC 5280.
     *
     * @see https://tools.ietf.org/html/rfc5280#section-4.2.1.2
     *
     * @return string 20 bytes (160 bits) long identifier
     */
    public function keyIdentifier(): string
    {
        return sha1($this->publicKey->string(), true);
    }

    /**
     * Get key identifier using method 2 as described by RFC 5280.
     *
     * @see https://tools.ietf.org/html/rfc5280#section-4.2.1.2
     *
     * @return string 8 bytes (64 bits) long identifier
     */
    public function keyIdentifier64(): string
    {
        $id = mb_substr($this->keyIdentifier(), -8, null, '8bit');
        $c = (ord($id[0]) & 0x0F) | 0x40;
        $id[0] = chr($c);
        return $id;
    }

    /**
     * Generate ASN.1 structure.
     */
    public function toASN1(): Sequence
    {
        return Sequence::create($this->algo->toASN1(), $this->publicKey);
    }

    /**
     * Generate DER encoding.
     */
    public function toDER(): string
    {
        return $this->toASN1()
            ->toDER();
    }

    /**
     * Generate PEM.
     */
    public function toPEM(): PEM
    {
        return PEM::create(PEM::TYPE_PUBLIC_KEY, $this->toDER());
    }
}
