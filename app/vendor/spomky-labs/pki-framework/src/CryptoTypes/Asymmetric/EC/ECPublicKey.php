<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\Asymmetric\EC;

use function array_key_exists;
use const E_USER_DEPRECATED;
use function in_array;
use InvalidArgumentException;
use LogicException;
use function mb_strlen;
use function ord;
use RuntimeException;
use SpomkyLabs\Pki\ASN1\Type\Primitive\BitString;
use SpomkyLabs\Pki\ASN1\Type\Primitive\Integer;
use SpomkyLabs\Pki\ASN1\Type\Primitive\OctetString;
use SpomkyLabs\Pki\CryptoEncoding\PEM;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\ECPublicKeyAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\AlgorithmIdentifierType;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKey;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKeyInfo;
use function sprintf;
use UnexpectedValueException;

/**
 * Implements elliptic curve public key type as specified by RFC 5480.
 *
 * @see https://tools.ietf.org/html/rfc5480#section-2.2
 */
final class ECPublicKey extends PublicKey
{
    /**
     * Curves whose size fromCoordinates() used before 1.7.0: a coordinate larger than their field is refused.
     *
     * @var list<string>
     */
    private const CURVES_REFUSING_LARGE_COORDINATES = [
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME192V1,
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME192V2,
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME192V3,
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME239V1,
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME239V2,
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME239V3,
        ECPublicKeyAlgorithmIdentifier::CURVE_PRIME256V1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP112R1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP112R2,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP128R1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP128R2,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP160K1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP160R1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP160R2,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP192K1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP224K1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP224R1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP256K1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP384R1,
        ECPublicKeyAlgorithmIdentifier::CURVE_SECP521R1,
    ];

    /**
     * Elliptic curve public key.
     */
    private readonly string $ecPoint;

    /**
     * @param null|string $namedCurve Named curve OID
     */
    private function __construct(
        string $ecPoint,
        private readonly ?string $namedCurve
    ) {
        // first octet must be 0x04 for uncompressed form, and 0x02 or 0x03
        // for compressed form.
        if (($ecPoint === '') || ! in_array(ord($ecPoint[0]), [2, 3, 4], true)) {
            throw new InvalidArgumentException('Invalid ECPoint.');
        }
        $this->ecPoint = $ecPoint;
        $this->checkLength();
    }

    public static function create(string $ecPoint, ?string $namedCurve = null): self
    {
        return new self($ecPoint, $namedCurve);
    }

    /**
     * Initialize from curve point coordinates.
     *
     * Without `$bits`, the coordinates are padded to the field size of a known curve. On a curve sized since 1.7.0,
     * a coordinate larger than the field is still kept unpadded, as before, with a deprecation notice, and will be
     * refused in 2.0.0.
     *
     * @param int|string $x X coordinate as a base10 number
     * @param int|string $y Y coordinate as a base10 number
     * @param null|string $named_curve Named curve OID
     * @param null|int $bits Size of *p* in bits
     */
    public static function fromCoordinates(
        int|string $x,
        int|string $y,
        ?string $named_curve = null,
        ?int $bits = null
    ): self {
        $mlen = null;
        if (isset($bits)) {
            $mlen = (int) ceil($bits / 8);
        } elseif (isset($named_curve)) {
            $mlen = self::coordinateLength($named_curve, $x, $y);
        }
        $x_os = ECConversion::integerToOctetString(Integer::create($x), $mlen)->string();
        $y_os = ECConversion::integerToOctetString(Integer::create($y), $mlen)->string();
        $ec_point = "\x4{$x_os}{$y_os}";
        return self::create($ec_point, $named_curve);
    }

    /**
     * @see PublicKey::fromPEM()
     */
    public static function fromPEM(PEM $pem): self
    {
        if ($pem->type() !== PEM::TYPE_PUBLIC_KEY) {
            throw new UnexpectedValueException('Not a public key.');
        }
        $pki = PublicKeyInfo::fromDER($pem->data());
        $algo = $pki->algorithmIdentifier();
        if ($algo->oid() !== AlgorithmIdentifier::OID_EC_PUBLIC_KEY
            || ! ($algo instanceof ECPublicKeyAlgorithmIdentifier)) {
            throw new UnexpectedValueException('Not an elliptic curve key.');
        }
        // ECPoint is directly mapped into public key data. Read from an encoding, a point the constructor refuses
        // is malformed key data rather than a bad argument.
        try {
            return self::create($pki->publicKeyData()->string(), $algo->namedCurve());
        } catch (InvalidArgumentException $e) {
            throw new UnexpectedValueException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Get ECPoint value.
     */
    public function ECPoint(): string
    {
        return $this->ecPoint;
    }

    /**
     * Get curve point coordinates.
     *
     * @return string[] Tuple of X and Y coordinates as base-10 numbers
     */
    public function curvePoint(): array
    {
        return array_map(ECConversion::octetsToNumber(...), $this->curvePointOctets());
    }

    /**
     * Get curve point coordinates in octet string representation.
     *
     * A point with an odd number of bytes after its first one is still split ignoring its last byte, with a
     * deprecation notice, and will be refused in 2.0.0.
     *
     * @return string[] tuple of X and Y field elements as a string
     */
    public function curvePointOctets(): array
    {
        if ($this->isCompressed()) {
            throw new RuntimeException('EC point compression not supported.');
        }
        $str = mb_substr($this->ecPoint, 1, null, '8bit');
        $length = (int) floor(mb_strlen($str, '8bit') / 2);
        if ($length < 1) {
            throw new RuntimeException('Invalid EC point.');
        }
        if (mb_strlen($str, '8bit') % 2 !== 0) {
            @trigger_error(sprintf(
                'Reading the coordinates of an uncompressed EC point of %d bytes is deprecated and will be refused '
                . 'in 2.0.0. They cannot have the same length: the last byte is ignored.',
                mb_strlen($this->ecPoint, '8bit')
            ), E_USER_DEPRECATED);
        }
        [$x, $y] = mb_str_split($str, $length, '8bit');
        return [$x, $y];
    }

    /**
     * Whether ECPoint is in compressed form.
     */
    public function isCompressed(): bool
    {
        $c = ord($this->ecPoint[0]);
        return $c !== 4;
    }

    /**
     * Whether named curve is present.
     */
    public function hasNamedCurve(): bool
    {
        return isset($this->namedCurve);
    }

    /**
     * Get named curve OID.
     */
    public function namedCurve(): string
    {
        if (! $this->hasNamedCurve()) {
            throw new LogicException('namedCurve not set.');
        }
        return $this->namedCurve;
    }

    public function algorithmIdentifier(): AlgorithmIdentifierType
    {
        return ECPublicKeyAlgorithmIdentifier::create($this->namedCurve());
    }

    /**
     * Generate ASN.1 element.
     */
    public function toASN1(): OctetString
    {
        return OctetString::create($this->ecPoint);
    }

    public function toDER(): string
    {
        return $this->toASN1()
            ->toDER();
    }

    /**
     * @see https://tools.ietf.org/html/rfc5480#section-2.2
     */
    public function subjectPublicKey(): BitString
    {
        // ECPoint is directly mapped to subjectPublicKey
        return BitString::create($this->ecPoint);
    }

    /**
     * A point on a curve whose field takes n bytes is encoded in 1 + 2n bytes uncompressed and in 1 + n bytes
     * compressed (SEC 1 section 2.3.3, RFC 5480 section 2.2). Another length on a curve of known size is still
     * accepted, with a deprecation notice, and will be refused in 2.0.0.
     */
    private function checkLength(): void
    {
        if ($this->namedCurve === null) {
            return;
        }
        $bits = self::_curveSize($this->namedCurve);
        if ($bits === null) {
            return;
        }
        $fieldSize = (int) ceil($bits / 8);
        $compressed = $this->isCompressed();
        $expected = $compressed ? 1 + $fieldSize : 1 + 2 * $fieldSize;
        $length = mb_strlen($this->ecPoint, '8bit');
        if ($length !== $expected) {
            @trigger_error(sprintf(
                'An EC point of %d bytes in %s form on curve %s is deprecated and will be refused in 2.0.0. This '
                . 'curve takes %d bytes in that form.',
                $length,
                $compressed ? 'compressed' : 'uncompressed',
                $this->namedCurve,
                $expected
            ), E_USER_DEPRECATED);
        }
    }

    /**
     * Length fromCoordinates() pads the coordinates to on a named curve, null to keep them unpadded. The constructor
     * reports an unpadded point of another length than the curve's; one of the same length is reported here.
     */
    private static function coordinateLength(string $namedCurve, int|string $x, int|string $y): ?int
    {
        $bits = self::_curveSize($namedCurve);
        if ($bits === null) {
            return null;
        }
        $mlen = (int) ceil($bits / 8);
        if (in_array($namedCurve, self::CURVES_REFUSING_LARGE_COORDINATES, true)) {
            return $mlen;
        }
        $xLength = mb_strlen(ECConversion::numberToOctets($x), '8bit');
        $yLength = mb_strlen(ECConversion::numberToOctets($y), '8bit');
        if (max($xLength, $yLength) <= $mlen) {
            return $mlen;
        }
        if ($xLength + $yLength === 2 * $mlen) {
            @trigger_error(sprintf(
                'A coordinate of %d bytes on curve %s is deprecated and will be refused in 2.0.0. This curve takes '
                . '%d bytes per coordinate.',
                max($xLength, $yLength),
                $namedCurve,
                $mlen
            ), E_USER_DEPRECATED);
        }
        return null;
    }

    /**
     * Get the curve size *p* in bits.
     *
     * @param string $oid Curve OID
     */
    private static function _curveSize(string $oid): ?int
    {
        if (! array_key_exists($oid, ECPublicKeyAlgorithmIdentifier::MAP_CURVE_TO_SIZE)) {
            return null;
        }
        return ECPublicKeyAlgorithmIdentifier::MAP_CURVE_TO_SIZE[$oid];
    }
}
