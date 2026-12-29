<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric;

use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Primitive\ObjectIdentifier;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AsymmetricCryptoAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\SpecificAlgorithmIdentifier;
use UnexpectedValueException;

/*
 * From RFC 5480 - 2.1.1.  Unrestricted Algorithm Identifier and Parameters:
 * The parameter for id-ecPublicKey is as follows and MUST always be
 * present:
 * ECParameters ::= CHOICE {
 * namedCurve         OBJECT IDENTIFIER
 * -- implicitCurve   NULL
 * -- specifiedCurve  SpecifiedECDomain
 * }
 */

/**
 * Algorithm identifier for the elliptic curve public key.
 *
 * @see https://tools.ietf.org/html/rfc5480#section-2.1.1
 */
final class ECPublicKeyAlgorithmIdentifier extends SpecificAlgorithmIdentifier implements AsymmetricCryptoAlgorithmIdentifier
{
    /**
     * prime192v1/secp192r1 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.1
     *
     * @var string
     */
    public const CURVE_PRIME192V1 = '1.2.840.10045.3.1.1';

    /**
     * prime192v2 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.2
     *
     * @var string
     */
    public const CURVE_PRIME192V2 = '1.2.840.10045.3.1.2';

    /**
     * prime192v3 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.3
     *
     * @var string
     */
    public const CURVE_PRIME192V3 = '1.2.840.10045.3.1.3';

    /**
     * prime239v1 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.4
     *
     * @var string
     */
    public const CURVE_PRIME239V1 = '1.2.840.10045.3.1.4';

    /**
     * prime239v2 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.5
     *
     * @var string
     */
    public const CURVE_PRIME239V2 = '1.2.840.10045.3.1.5';

    /**
     * prime239v3 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.6
     *
     * @var string
     */
    public const CURVE_PRIME239V3 = '1.2.840.10045.3.1.6';

    /**
     * prime256v1/secp256r1 curve OID.
     *
     * @see http://oid-info.com/get/1.2.840.10045.3.1.7
     *
     * @var string
     */
    public const CURVE_PRIME256V1 = '1.2.840.10045.3.1.7';

    /**
     * "SEC 2" recommended elliptic curve domain - secp112r1.
     *
     * @see http://www.oid-info.com/get/1.3.132.0.6
     *
     * @var string
     */
    public const CURVE_SECP112R1 = '1.3.132.0.6';

    /**
     * "SEC 2" recommended elliptic curve domain - secp112r2.
     *
     * @see http://oid-info.com/get/1.3.132.0.7
     *
     * @var string
     */
    public const CURVE_SECP112R2 = '1.3.132.0.7';

    /**
     * "SEC 2" recommended elliptic curve domain - secp128r1.
     *
     * @see http://oid-info.com/get/1.3.132.0.28
     *
     * @var string
     */
    public const CURVE_SECP128R1 = '1.3.132.0.28';

    /**
     * "SEC 2" recommended elliptic curve domain - secp128r2.
     *
     * @see http://oid-info.com/get/1.3.132.0.29
     *
     * @var string
     */
    public const CURVE_SECP128R2 = '1.3.132.0.29';

    /**
     * "SEC 2" recommended elliptic curve domain - secp160k1.
     *
     * @see http://oid-info.com/get/1.3.132.0.9
     *
     * @var string
     */
    public const CURVE_SECP160K1 = '1.3.132.0.9';

    /**
     * "SEC 2" recommended elliptic curve domain - secp160r1.
     *
     * @see http://oid-info.com/get/1.3.132.0.8
     *
     * @var string
     */
    public const CURVE_SECP160R1 = '1.3.132.0.8';

    /**
     * "SEC 2" recommended elliptic curve domain - secp160r2.
     *
     * @see http://oid-info.com/get/1.3.132.0.30
     *
     * @var string
     */
    public const CURVE_SECP160R2 = '1.3.132.0.30';

    /**
     * "SEC 2" recommended elliptic curve domain - secp192k1.
     *
     * @see http://oid-info.com/get/1.3.132.0.31
     *
     * @var string
     */
    public const CURVE_SECP192K1 = '1.3.132.0.31';

    /**
     * "SEC 2" recommended elliptic curve domain - secp224k1.
     *
     * @see http://oid-info.com/get/1.3.132.0.32
     *
     * @var string
     */
    public const CURVE_SECP224K1 = '1.3.132.0.32';

    /**
     * "SEC 2" recommended elliptic curve domain - secp224r1.
     *
     * @see http://oid-info.com/get/1.3.132.0.33
     *
     * @var string
     */
    public const CURVE_SECP224R1 = '1.3.132.0.33';

    /**
     * "SEC 2" recommended elliptic curve domain - secp256k1.
     *
     * @see http://oid-info.com/get/1.3.132.0.10
     *
     * @var string
     */
    public const CURVE_SECP256K1 = '1.3.132.0.10';

    /**
     * National Institute of Standards and Technology (NIST) 384-bit elliptic curve.
     *
     * @see http://oid-info.com/get/1.3.132.0.34
     *
     * @var string
     */
    public const CURVE_SECP384R1 = '1.3.132.0.34';

    /**
     * National Institute of Standards and Technology (NIST) 512-bit elliptic curve.
     *
     * @see http://oid-info.com/get/1.3.132.0.35
     *
     * @var string
     */
    public const CURVE_SECP521R1 = '1.3.132.0.35';

    /**
     * Mapping from curve OID to field bit size.
     *
     * The field, not the group order, sets the size of a point coordinate: 66 bytes on P-521.
     *
     * @internal
     *
     * @var array<string, int>
     */
    public const MAP_CURVE_TO_SIZE = [
        self::CURVE_PRIME192V1 => 192,
        self::CURVE_PRIME192V2 => 192,
        self::CURVE_PRIME192V3 => 192,
        self::CURVE_PRIME239V1 => 239,
        self::CURVE_PRIME239V2 => 239,
        self::CURVE_PRIME239V3 => 239,
        self::CURVE_PRIME256V1 => 256,
        self::CURVE_SECP112R1 => 112,
        self::CURVE_SECP112R2 => 112,
        self::CURVE_SECP128R1 => 128,
        self::CURVE_SECP128R2 => 128,
        self::CURVE_SECP160K1 => 160,
        self::CURVE_SECP160R1 => 160,
        self::CURVE_SECP160R2 => 160,
        self::CURVE_SECP192K1 => 192,
        self::CURVE_SECP224K1 => 224,
        self::CURVE_SECP224R1 => 224,
        self::CURVE_SECP256K1 => 256,
        self::CURVE_SECP384R1 => 384,
        self::CURVE_SECP521R1 => 521,
        // X9.62 binary curves
        '1.2.840.10045.3.0.1' => 163, // c2pnb163v1
        '1.2.840.10045.3.0.2' => 163, // c2pnb163v2
        '1.2.840.10045.3.0.3' => 163, // c2pnb163v3
        '1.2.840.10045.3.0.4' => 176, // c2pnb176v1
        '1.2.840.10045.3.0.5' => 191, // c2tnb191v1
        '1.2.840.10045.3.0.6' => 191, // c2tnb191v2
        '1.2.840.10045.3.0.7' => 191, // c2tnb191v3
        '1.2.840.10045.3.0.10' => 208, // c2pnb208w1
        '1.2.840.10045.3.0.11' => 239, // c2tnb239v1
        '1.2.840.10045.3.0.12' => 239, // c2tnb239v2
        '1.2.840.10045.3.0.13' => 239, // c2tnb239v3
        '1.2.840.10045.3.0.16' => 272, // c2pnb272w1
        '1.2.840.10045.3.0.17' => 304, // c2pnb304w1
        '1.2.840.10045.3.0.18' => 359, // c2tnb359v1
        '1.2.840.10045.3.0.19' => 368, // c2pnb368w1
        '1.2.840.10045.3.0.20' => 431, // c2tnb431r1
        // SEC 2 binary curves
        '1.3.132.0.4' => 113, // sect113r1
        '1.3.132.0.5' => 113, // sect113r2
        '1.3.132.0.22' => 131, // sect131r1
        '1.3.132.0.23' => 131, // sect131r2
        '1.3.132.0.1' => 163, // sect163k1
        '1.3.132.0.2' => 163, // sect163r1
        '1.3.132.0.15' => 163, // sect163r2
        '1.3.132.0.24' => 193, // sect193r1
        '1.3.132.0.25' => 193, // sect193r2
        '1.3.132.0.26' => 233, // sect233k1
        '1.3.132.0.27' => 233, // sect233r1
        '1.3.132.0.3' => 239, // sect239k1
        '1.3.132.0.16' => 283, // sect283k1
        '1.3.132.0.17' => 283, // sect283r1
        '1.3.132.0.36' => 409, // sect409k1
        '1.3.132.0.37' => 409, // sect409r1
        '1.3.132.0.38' => 571, // sect571k1
        '1.3.132.0.39' => 571, // sect571r1
        // Brainpool
        '1.3.36.3.3.2.8.1.1.1' => 160, // brainpoolP160r1
        '1.3.36.3.3.2.8.1.1.2' => 160, // brainpoolP160t1
        '1.3.36.3.3.2.8.1.1.3' => 192, // brainpoolP192r1
        '1.3.36.3.3.2.8.1.1.4' => 192, // brainpoolP192t1
        '1.3.36.3.3.2.8.1.1.5' => 224, // brainpoolP224r1
        '1.3.36.3.3.2.8.1.1.6' => 224, // brainpoolP224t1
        '1.3.36.3.3.2.8.1.1.7' => 256, // brainpoolP256r1
        '1.3.36.3.3.2.8.1.1.8' => 256, // brainpoolP256t1
        '1.3.36.3.3.2.8.1.1.9' => 320, // brainpoolP320r1
        '1.3.36.3.3.2.8.1.1.10' => 320, // brainpoolP320t1
        '1.3.36.3.3.2.8.1.1.11' => 384, // brainpoolP384r1
        '1.3.36.3.3.2.8.1.1.12' => 384, // brainpoolP384t1
        '1.3.36.3.3.2.8.1.1.13' => 512, // brainpoolP512r1
        '1.3.36.3.3.2.8.1.1.14' => 512, // brainpoolP512t1
        // WAP WTLS
        '2.23.43.1.4.1' => 113, // wap-wsg-idm-ecid-wtls1
        '2.23.43.1.4.3' => 163, // wap-wsg-idm-ecid-wtls3
        '2.23.43.1.4.4' => 113, // wap-wsg-idm-ecid-wtls4
        '2.23.43.1.4.5' => 163, // wap-wsg-idm-ecid-wtls5
        '2.23.43.1.4.6' => 112, // wap-wsg-idm-ecid-wtls6
        '2.23.43.1.4.7' => 160, // wap-wsg-idm-ecid-wtls7
        '2.23.43.1.4.8' => 112, // wap-wsg-idm-ecid-wtls8
        '2.23.43.1.4.9' => 160, // wap-wsg-idm-ecid-wtls9
        '2.23.43.1.4.10' => 233, // wap-wsg-idm-ecid-wtls10
        '2.23.43.1.4.11' => 233, // wap-wsg-idm-ecid-wtls11
        '2.23.43.1.4.12' => 224, // wap-wsg-idm-ecid-wtls12
        // SM2
        '1.2.156.10197.1.301' => 256, // SM2
    ];

    /**
     * @param string $namedCurve Curve identifier
     */
    private function __construct(
        private readonly string $namedCurve
    ) {
        parent::__construct(self::OID_EC_PUBLIC_KEY);
    }

    public static function create(string $namedCurve): self
    {
        return new self($namedCurve);
    }

    public function name(): string
    {
        return 'ecPublicKey';
    }

    /**
     * @return self
     */
    public static function fromASN1Params(?UnspecifiedType $params = null): SpecificAlgorithmIdentifier
    {
        if (! isset($params)) {
            throw new UnexpectedValueException('No parameters.');
        }
        $named_curve = $params->asObjectIdentifier()
            ->oid();
        return self::create($named_curve);
    }

    /**
     * Get OID of the named curve.
     */
    public function namedCurve(): string
    {
        return $this->namedCurve;
    }

    /**
     * @return ObjectIdentifier
     */
    protected function paramsASN1(): Element
    {
        return ObjectIdentifier::create($this->namedCurve);
    }
}
