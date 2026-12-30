<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\Asymmetric\MLDSA;

use function count;
use function function_exists;
use function is_array;
use function is_string;
use RuntimeException;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\Primitive\OctetString;
use SpomkyLabs\Pki\ASN1\Type\Tagged\ImplicitlyTaggedType;
use SpomkyLabs\Pki\CryptoEncoding\PEM;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\MLDSAAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\Attribute\OneAsymmetricKeyAttributes;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\OneAsymmetricKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PrivateKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PrivateKeyInfo;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKeyInfo;
use function sprintf;
use function strlen;
use UnexpectedValueException;

/**
 * ML-DSA private key, in one of the three forms a OneAsymmetricKey holds it in: the 32-byte seed, the expanded key,
 * or both.
 *
 * The form read is the form written. The expanded key and the public key can be computed from the seed, but the seed
 * cannot be recovered from the expanded key. Nothing here checks that a seed and an expanded key given together belong
 * to each other, which takes a key generation: OpenSSL does, and refuses such a key when it loads it to sign.
 *
 * The public key is the one the OneAsymmetricKey embeds, if any, otherwise OpenSSL derives it from the private key.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9881#section-6
 */
final class MLDSAPrivateKey extends PrivateKey
{
    private const SEED_LENGTH = 32;

    /**
     * Size of the expanded private key, in bytes, per parameter set.
     *
     * @var array<string, int>
     */
    private const EXPANDED_KEY_LENGTHS = [
        AlgorithmIdentifier::OID_ML_DSA_44 => 2560,
        AlgorithmIdentifier::OID_ML_DSA_65 => 4032,
        AlgorithmIdentifier::OID_ML_DSA_87 => 4896,
    ];

    /**
     * Version for OneAsymmetricKey.
     */
    private int $version;

    /**
     * Attributes from OneAsymmetricKey.
     */
    private ?OneAsymmetricKeyAttributes $attributes = null;

    private readonly ?MLDSAPublicKey $embeddedPublicKey;

    /**
     * Public key derived from the private key, when the structure does not embed it.
     */
    private ?MLDSAPublicKey $derivedPublicKey = null;

    private function __construct(
        private readonly MLDSAAlgorithmIdentifier $algo,
        private readonly ?string $seed,
        private readonly ?string $expandedKey,
        ?string $publicKey
    ) {
        $expandedKeyLength = self::EXPANDED_KEY_LENGTHS[$algo->oid()] ?? null;
        if ($expandedKeyLength === null) {
            throw new UnexpectedValueException(sprintf('%s is not an ML-DSA parameter set.', $algo->name()));
        }
        if ($seed === null && $expandedKey === null) {
            throw new UnexpectedValueException('ML-DSA private key needs its seed, its expanded key or both.');
        }
        if ($seed !== null && strlen($seed) !== self::SEED_LENGTH) {
            throw new UnexpectedValueException(sprintf(
                'ML-DSA seed must be %d bytes long, got %d.',
                self::SEED_LENGTH,
                strlen($seed)
            ));
        }
        if ($expandedKey !== null && strlen($expandedKey) !== $expandedKeyLength) {
            throw new UnexpectedValueException(sprintf(
                '%s expanded private key must be %d bytes long, got %d.',
                $algo->name(),
                $expandedKeyLength,
                strlen($expandedKey)
            ));
        }
        $this->embeddedPublicKey = $publicKey === null ? null : MLDSAPublicKey::create($algo, $publicKey);
        $this->version = $publicKey === null ? OneAsymmetricKey::VERSION_1 : OneAsymmetricKey::VERSION_2;
    }

    /**
     * @param null|string $seed The 32-byte seed
     * @param null|string $expandedKey The expanded private key: at least one of the two is needed
     * @param null|string $publicKey Encoded public key, to embed
     */
    public static function create(
        MLDSAAlgorithmIdentifier $algo,
        ?string $seed,
        ?string $expandedKey = null,
        ?string $publicKey = null
    ): self {
        return new self($algo, $seed, $expandedKey, $publicKey);
    }

    /**
     * Initialize from the DER encoding of the private key, the CHOICE that the privateKey field of a
     * OneAsymmetricKey holds.
     *
     * @param null|string $publicKey Encoded public key, to embed
     */
    public static function fromDER(MLDSAAlgorithmIdentifier $algo, string $data, ?string $publicKey = null): self
    {
        $offset = 0;
        $element = Element::fromDER($data, $offset)->asUnspecified();
        if ($offset !== strlen($data)) {
            throw new UnexpectedValueException('ML-DSA private key has data after its value.');
        }
        if ($element->isTagged()) {
            $seed = $element->asTagged()
                ->asImplicit(Element::TYPE_OCTET_STRING, 0)
                ->asOctetString()
                ->string();
            return self::create($algo, $seed, null, $publicKey);
        }
        if ($element->isType(Element::TYPE_SEQUENCE)) {
            $both = $element->asSequence();
            if (count($both) !== 2) {
                throw new UnexpectedValueException('ML-DSA private key with both forms must have exactly 2 elements.');
            }
            return self::create(
                $algo,
                $both->at(0)
                    ->asOctetString()
                    ->string(),
                $both->at(1)
                    ->asOctetString()
                    ->string(),
                $publicKey
            );
        }
        return self::create($algo, null, $element->asOctetString()->string(), $publicKey);
    }

    /**
     * Get self with version number.
     */
    public function withVersion(int $version): self
    {
        $obj = clone $this;
        $obj->version = $version;
        return $obj;
    }

    /**
     * Get self with attributes.
     */
    public function withAttributes(?OneAsymmetricKeyAttributes $attribs): self
    {
        $obj = clone $this;
        $obj->attributes = $attribs;
        return $obj;
    }

    public function algorithmIdentifier(): AlgorithmIdentifierType
    {
        return $this->algo;
    }

    /**
     * Get the 32-byte seed, null when the key only has its expanded form.
     */
    public function seed(): ?string
    {
        return $this->seed;
    }

    /**
     * Get the expanded private key, null when the key only has its seed.
     */
    public function expandedKey(): ?string
    {
        return $this->expandedKey;
    }

    /**
     * Get the public key, derived from the private key when the structure does not embed it.
     *
     * @throws RuntimeException If the public key is not embedded and this runtime cannot derive it
     */
    public function publicKey(): PublicKey
    {
        return $this->embeddedPublicKey ?? $this->derivedPublicKey ??= $this->derivePublicKey();
    }

    public function toDER(): string
    {
        if ($this->seed !== null && $this->expandedKey !== null) {
            return Sequence::create(OctetString::create($this->seed), OctetString::create($this->expandedKey))
                ->toDER();
        }
        if ($this->seed !== null) {
            return ImplicitlyTaggedType::create(0, OctetString::create($this->seed))->toDER();
        }
        return OctetString::create((string) $this->expandedKey)->toDER();
    }

    public function toPEM(): PEM
    {
        return OneAsymmetricKey::create(
            $this->algo,
            $this->toDER(),
            $this->attributes,
            $this->embeddedPublicKey?->subjectPublicKey()
        )
            ->withVersion($this->version)
            ->toPEM();
    }

    /**
     * Derive the public key with the OpenSSL extension, which knows ML-DSA when it is built against OpenSSL 3.5 or
     * later, whatever the PHP version.
     */
    private function derivePublicKey(): MLDSAPublicKey
    {
        $details = false;
        if (function_exists('openssl_pkey_get_private')) {
            $key = @openssl_pkey_get_private(PrivateKeyInfo::create($this->algo, $this->toDER())->toPEM()->string());
            $details = $key === false ? false : openssl_pkey_get_details($key);
            while (openssl_error_string() !== false) {
            }
        }
        $pem = is_array($details) ? $details['key'] ?? null : null;
        if (! is_string($pem)) {
            throw new RuntimeException(sprintf(
                'The %s public key is not embedded and could not be derived from the private key: that needs an '
                . 'OpenSSL extension built against OpenSSL 3.5 or later, and a private key OpenSSL accepts.',
                $this->algo->name()
            ));
        }
        return MLDSAPublicKey::create(
            $this->algo,
            PublicKeyInfo::fromPEM(PEM::fromString($pem))->publicKeyData()->string()
        );
    }
}
