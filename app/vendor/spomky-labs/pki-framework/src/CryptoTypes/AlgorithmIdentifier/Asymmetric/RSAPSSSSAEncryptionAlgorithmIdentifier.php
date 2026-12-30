<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric;

use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AsymmetricCryptoAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\SpecificAlgorithmIdentifier;

/**
 * Algorithm identifier of an RSA key restricted to RSASSA-PSS, without parameters.
 *
 * The parameters of id-RSASSA-PSS are either absent or RSASSA-PSS-params (RFC 4055 section 3.1): NULL is not one of
 * them, and OpenSSL refuses a key whose algorithm identifier carries it. A key without parameters may be used with any
 * RSASSA-PSS parameters. A key read with its parameters keeps the algorithm identifier it was read with instead.
 *
 * @see http://www.oid-info.com/get/1.2.840.113549.1.1.10
 * @see https://datatracker.ietf.org/doc/html/rfc4055#section-3.1
 * @see https://datatracker.ietf.org/doc/html/rfc8017#section-8.1
 */
final class RSAPSSSSAEncryptionAlgorithmIdentifier extends SpecificAlgorithmIdentifier implements AsymmetricCryptoAlgorithmIdentifier
{
    private function __construct()
    {
        parent::__construct(self::OID_RSASSA_PSS_ENCRYPTION);
    }

    public static function create(): self
    {
        return new self();
    }

    public function name(): string
    {
        return 'rsassa-pss';
    }

    /**
     * Absent parameters are read, and so is NULL, which earlier versions of this library wrote.
     *
     * @return self
     */
    public static function fromASN1Params(?UnspecifiedType $params = null): SpecificAlgorithmIdentifier
    {
        $params?->asNull();
        return self::create();
    }

    protected function paramsASN1(): ?Element
    {
        return null;
    }
}
