<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\ASN1\Type\Primitive;

use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use function gettype;
use InvalidArgumentException;
use function is_int;
use function is_scalar;
use function is_string;
use function mb_strlen;
use function ord;
use const PHP_INT_SIZE;
use SpomkyLabs\Pki\ASN1\Component\Identifier;
use SpomkyLabs\Pki\ASN1\Component\Length;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Exception\DecodeException;
use SpomkyLabs\Pki\ASN1\Feature\ElementBase;
use SpomkyLabs\Pki\ASN1\Type\PrimitiveType;
use SpomkyLabs\Pki\ASN1\Type\UniversalClass;
use SpomkyLabs\Pki\ASN1\Util\BigInt;
use function sprintf;

/**
 * Implements *INTEGER* type.
 */
class Integer extends Element
{
    use UniversalClass;
    use PrimitiveType;

    /**
     * The number, as the minimal two's complement octets of its encoding.
     *
     * brick/math keeps numbers in base 10, so converting octets costs more than linear time in their count: without
     * gmp or bcmath, a kilobyte takes seconds. A decoded number is therefore kept as it was received, re-encoded as
     * is, and only converted when its value is read.
     */
    private string $_octets;

    /**
     * @param BigInteger|int|string $number Base 10 integer
     */
    final protected function __construct(BigInteger|int|string $number, int $typeTag)
    {
        parent::__construct($typeTag);
        if (! self::validateNumber($number)) {
            $var = is_scalar($number) ? (string) $number : gettype($number);
            throw new InvalidArgumentException("'{$var}' is not a valid number.");
        }
        $this->_octets = BigInt::create($number)->signedOctets();
    }

    public static function create(BigInteger|int|string $number): static
    {
        return new static($number, self::TYPE_INTEGER);
    }

    /**
     * Get the number as a base 10.
     *
     * @return string Integer as a string
     */
    public function number(): string
    {
        return BigInt::fromSignedOctets($this->_octets)->base10();
    }

    public function getValue(): BigInteger
    {
        return BigInt::fromSignedOctets($this->_octets)->getValue();
    }

    /**
     * Get the number as an integer type.
     */
    public function intNumber(): int
    {
        // an arbitrary length integer is decoded happily, but a caller asking for an int is reading a field that has
        // to fit in one. The octets are minimal, so a number of more octets than an int does not fit, and is refused
        // before it is converted. Letting brick/math's overflow exception escape would break the decoding contract
        // of Element::fromDER() for every structure that reads a field this way.
        $length = mb_strlen($this->_octets, '8bit');
        if ($length > PHP_INT_SIZE) {
            throw new DecodeException(sprintf('Integer of %d octets is too large.', $length));
        }
        try {
            return BigInt::fromSignedOctets($this->_octets)->toInt();
        } catch (MathException $e) {
            throw new DecodeException('Integer is too large.', 0, $e);
        }
    }

    protected function encodedAsDER(): string
    {
        return $this->_octets;
    }

    protected static function decodeFromDER(Identifier $identifier, string $data, int &$offset): ElementBase
    {
        $idx = $offset;
        $length = Length::expectFromDER($data, $idx)->expectIntLength();
        if ($length === 0) {
            throw new DecodeException('Integer must have at least one content octet.');
        }
        $bytes = mb_substr($data, $idx, $length, '8bit');
        self::checkMinimalEncoding($bytes);
        $idx += $length;
        $offset = $idx;
        // late static binding since enumerated extends integer type
        $obj = static::create(0);
        $obj->_octets = $bytes;
        return $obj;
    }

    /**
     * Check that the content octets are the minimal two's complement encoding of the value (X.690 sect. 8.3.2).
     *
     * Without the check `02 02 00 01` and `02 01 01` both decode to 1, so a signed structure has more than one
     * valid encoding.
     */
    private static function checkMinimalEncoding(string $bytes): void
    {
        if (mb_strlen($bytes, '8bit') < 2) {
            return;
        }
        $first = ord($bytes[0]);
        $second = ord($bytes[1]);
        if (($first === 0x00 && ($second & 0x80) === 0) || ($first === 0xFF && ($second & 0x80) !== 0)) {
            throw new DecodeException('Integer value must be encoded in the minimum number of octets.');
        }
    }

    /**
     * Test that number is valid for this context.
     */
    private static function validateNumber(mixed $num): bool
    {
        if (is_int($num)) {
            return true;
        }
        if (is_string($num) && preg_match('/\A-?\d+\z/', $num) === 1) {
            return true;
        }
        if ($num instanceof BigInteger) {
            return true;
        }
        return false;
    }
}
