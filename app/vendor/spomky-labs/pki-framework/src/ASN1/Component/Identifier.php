<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\ASN1\Component;

use function array_key_exists;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use function func_num_args;
use function is_int;
use function mb_strlen;
use function ord;
use const PHP_INT_MAX;
use SpomkyLabs\Pki\ASN1\Exception\DecodeException;
use SpomkyLabs\Pki\ASN1\Feature\Encodable;
use function sprintf;

/**
 * Class to represent BER/DER identifier octets.
 * @see \SpomkyLabs\Pki\Test\ASN1\Component\IdentifierTest
 */
final class Identifier implements Encodable
{
    /**
     * Largest number of octets a base 128 field may span.
     *
     * Each octet carries seven bits, so nine of them already exceed the range of a PHP integer. A tag number or a
     * sub-identifier beyond that can never name a type or an arc this library implements, and accepting more of them
     * is not free: the accumulator is a BigInteger that is rebuilt on every step, so an unbounded run of continuation
     * octets costs work quadratic in its length. A few kilobytes of them are minutes of CPU, spent before any
     * signature is checked.
     *
     * @var int
     */
    private const MAX_BASE128_OCTETS = 9;

    // Type class enumerations
    public const CLASS_UNIVERSAL = 0b00;

    public const CLASS_APPLICATION = 0b01;

    public const CLASS_CONTEXT_SPECIFIC = 0b10;

    public const CLASS_PRIVATE = 0b11;

    // P/C enumerations
    public const PRIMITIVE = 0b0;

    public const CONSTRUCTED = 0b1;

    /**
     * Mapping from type class to human readable name.
     *
     * @internal
     *
     * @var array<int, string>
     */
    private const MAP_CLASS_TO_NAME = [
        self::CLASS_UNIVERSAL => 'UNIVERSAL',
        self::CLASS_APPLICATION => 'APPLICATION',
        self::CLASS_CONTEXT_SPECIFIC => 'CONTEXT SPECIFIC',
        self::CLASS_PRIVATE => 'PRIVATE',
    ];

    /**
     * Type class.
     */
    private int $_class;

    /**
     * Primitive or Constructed.
     */
    private readonly int $_pc;

    /**
     * Content type tag.
     *
     * An int whenever the number fits in one: a BigInteger for each decoded element costs about 180 bytes. Only a
     * number beyond the int range is kept as a BigInteger: one given to create(), or a decoded one on a 32-bit
     * platform.
     */
    private int|BigInteger $_tag;

    /**
     * @param int $class Type class
     * @param int $pc Primitive / Constructed
     * @param BigInteger|int $tag Type tag number
     */
    private function __construct(int $class, int $pc, BigInteger|int $tag)
    {
        $this->_class = 0b11 & $class;
        $this->_pc = 0b1 & $pc;
        $this->_tag = self::compactTag($tag);
    }

    public static function create(int $class, int $pc, BigInteger|int $tag): self
    {
        return new self($class, $pc, $tag);
    }

    /**
     * Decode identifier component from DER data.
     *
     * @param string $data DER encoded data
     * @param null|int $offset Reference to the variable that contains offset
     * into the data where to start parsing.
     * Variable is updated to the offset next to the
     * parsed identifier. If null, start from offset 0.
     */
    public static function fromDER(string $data, ?int &$offset = null): self
    {
        $idx = $offset ?? 0;
        $datalen = mb_strlen($data, '8bit');
        if ($idx >= $datalen) {
            throw new DecodeException('Invalid offset.');
        }
        $byte = ord($data[$idx++]);
        // bits 8 and 7 (class)
        // 0 = universal, 1 = application, 2 = context-specific, 3 = private
        $class = (0b11000000 & $byte) >> 6;
        // bit 6 (0 = primitive / 1 = constructed)
        $pc = (0b00100000 & $byte) >> 5;
        // bits 5 to 1 (tag number)
        $tag = (0b00011111 & $byte);
        // long-form identifier
        if ($tag === 0x1F) {
            $tag = self::decodeLongFormTag($data, $idx);
        }
        if (func_num_args() > 1) {
            $offset = $idx;
        }
        return self::create($class, $pc, $tag);
    }

    public function toDER(): string
    {
        $byte = $this->_class << 6 | $this->_pc << 5;
        if (is_int($this->_tag) && $this->_tag < 0x1F) {
            return pack('C', $byte | $this->_tag);
        }
        $bytes = [];
        $tag = BigInteger::of($this->_tag);
        if ($tag->isLessThan(0x1F)) {
            $bytes[] = $byte | $tag->toInt();
        } // long-form identifier
        else {
            $bytes[] = $byte | 0x1F;
            $octets = [];
            for (; $tag->isGreaterThan(0); $tag = $tag->shiftedRight(7)) {
                $octets[] = 0x80 | $tag->and(0x7F)->toInt();
            }
            // last octet has bit 8 set to zero
            $octets[0] &= 0x7F;
            foreach (array_reverse($octets) as $octet) {
                $bytes[] = $octet;
            }
        }
        return pack('C*', ...$bytes);
    }

    /**
     * Get class of the type.
     */
    public function typeClass(): int
    {
        return $this->_class;
    }

    public function pc(): int
    {
        return $this->_pc;
    }

    /**
     * Get the tag number.
     *
     * @return string Base 10 integer string
     */
    public function tag(): string
    {
        return is_int($this->_tag) ? (string) $this->_tag : $this->_tag->toBase(10);
    }

    /**
     * Get the tag as an integer.
     */
    public function intTag(): int
    {
        if (is_int($this->_tag)) {
            return $this->_tag;
        }
        try {
            return $this->_tag->toInt();
        } catch (MathException $e) {
            // a tag number that does not fit in an int can never name a type this decoder implements, and letting
            // brick/math's overflow exception escape would break the decoding contract of Element::fromDER()
            throw new DecodeException(sprintf('Tag number %s is too large.', $this->_tag->toBase(10)), 0, $e);
        }
    }

    /**
     * Check whether type is of an universal class.
     */
    public function isUniversal(): bool
    {
        return $this->_class === self::CLASS_UNIVERSAL;
    }

    /**
     * Check whether type is of an application class.
     */
    public function isApplication(): bool
    {
        return $this->_class === self::CLASS_APPLICATION;
    }

    /**
     * Check whether type is of a context specific class.
     */
    public function isContextSpecific(): bool
    {
        return $this->_class === self::CLASS_CONTEXT_SPECIFIC;
    }

    /**
     * Check whether type is of a private class.
     */
    public function isPrivate(): bool
    {
        return $this->_class === self::CLASS_PRIVATE;
    }

    /**
     * Check whether content is primitive type.
     */
    public function isPrimitive(): bool
    {
        return $this->_pc === self::PRIMITIVE;
    }

    /**
     * Check hether content is constructed type.
     */
    public function isConstructed(): bool
    {
        return $this->_pc === self::CONSTRUCTED;
    }

    /**
     * Get self with given type class.
     *
     * @param int $class One of `CLASS_*` enumerations
     */
    public function withClass(int $class): self
    {
        $obj = clone $this;
        $obj->_class = 0b11 & $class;
        return $obj;
    }

    /**
     * Get self with given type tag.
     *
     * @param int $tag Tag number
     */
    public function withTag(int $tag): self
    {
        $obj = clone $this;
        $obj->_tag = $tag;
        return $obj;
    }

    /**
     * Get human readable name of the type class.
     */
    public static function classToName(int $class): string
    {
        if (! array_key_exists($class, self::MAP_CLASS_TO_NAME)) {
            return "CLASS {$class}";
        }
        return self::MAP_CLASS_TO_NAME[$class];
    }

    private static function compactTag(BigInteger|int $tag): int|BigInteger
    {
        if (is_int($tag)) {
            return $tag;
        }
        try {
            return $tag->toInt();
        } catch (MathException) {
            return $tag;
        }
    }

    /**
     * Parse long form tag.
     *
     * The number is accumulated as an int while the next seven bits fit, which they always do on a 64-bit platform:
     * at most MAX_BASE128_OCTETS octets of seven bits are read, that is 63 bits. On a 32-bit platform, a longer number
     * goes on as a BigInteger instead of wrapping around.
     *
     * @param string $data DER data
     * @param int $offset Reference to the variable containing offset to data
     *
     * @return BigInteger|int Tag number
     */
    private static function decodeLongFormTag(string $data, int &$offset): BigInteger|int
    {
        $datalen = mb_strlen($data, '8bit');
        $tag = 0;
        $first = true;
        $octets = 0;
        while (true) {
            if ($offset >= $datalen) {
                throw new DecodeException('Unexpected end of data while decoding long form identifier.');
            }
            if (++$octets > self::MAX_BASE128_OCTETS) {
                throw new DecodeException('Long form identifier is too long.');
            }
            $byte = ord($data[$offset++]);
            // the first subsequent octet must not be 0x80: leading zero bits are not part of a minimal encoding
            // (X.690 sect. 8.1.2.4.2 c)
            if ($first && $byte === 0x80) {
                throw new DecodeException('Leading zero octet in a long form tag number.');
            }
            $first = false;
            if (is_int($tag) && $tag > PHP_INT_MAX >> 7) {
                $tag = BigInteger::of($tag);
            }
            $tag = is_int($tag) ? ($tag << 7) | (0x7F & $byte) : $tag->shiftedLeft(7)->or(0x7F & $byte);
            // last byte has bit 8 set to zero
            if ((0x80 & $byte) === 0) {
                break;
            }
        }
        // a tag number below 31 must use the short form (X.690 sect. 8.1.2.3)
        if (is_int($tag) && $tag < 0x1F) {
            throw new DecodeException('Tag number must be encoded in the short form.');
        }
        return $tag;
    }
}
