<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1;

use function count;
use const E_USER_DEPRECATED;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\X501\ASN1\AttributeValue\AttributeValue;
use SpomkyLabs\Pki\X501\MatchingRule\BinaryMatch;
use SpomkyLabs\Pki\X501\MatchingRule\MatchingRule;
use SpomkyLabs\Pki\X501\MatchingRule\StringPrepMatchingRule;
use SpomkyLabs\Pki\X501\StringPrep\SpaceHandlingDeprecation;
use Stringable;
use WeakMap;

/**
 * Implements *AttributeTypeAndValue* ASN.1 type.
 *
 * @see https://www.itu.int/ITU-T/formal-language/itu-t/x/x501/2012/InformationFramework.html#InformationFramework.AttributeTypeAndValue
 */
final class AttributeTypeAndValue implements Stringable
{
    /**
     * Comparison key of each attribute whose key has been computed.
     *
     * The attribute never changes, so neither does its key, and a certification path compares the same names over
     * and over: the builder compares an issuer name with every candidate at every step, and checks whether every
     * candidate is self-issued. The keys are kept outside the objects, so that two attributes still compare equal
     * with == whether or not one of them has been compared before.
     *
     * @var null|WeakMap<self, array{null|string}>
     */
    private static ?WeakMap $comparisonKeys = null;

    /**
     * Key of each attribute found equal to another, as 2.0.0 will compute it.
     *
     * @var null|WeakMap<self, array{null|string}>
     */
    private static ?WeakMap $strictComparisonKeys = null;

    /**
     * @param AttributeType $type Attribute type
     * @param AttributeValue $value Attribute value
     */
    private function __construct(
        private readonly AttributeType $type,
        private readonly AttributeValue $value
    ) {
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public static function create(AttributeType $type, AttributeValue $value): self
    {
        return new self($type, $value);
    }

    /**
     * Initialize from ASN.1.
     *
     * AttributeTypeAndValue has two fields (RFC 5280 section 4.1.2.4). Elements after them are ignored, with a
     * deprecation notice, and will be refused in 2.0.0.
     */
    public static function fromASN1(Sequence $seq): self
    {
        $type = AttributeType::fromASN1($seq->at(0)->asObjectIdentifier());
        $value = AttributeValue::fromASN1ByOID($type->oid(), $seq->at(1));
        if (count($seq) > 2) {
            @trigger_error(
                'An AttributeTypeAndValue with ' . count($seq) . ' elements is deprecated and will be refused in '
                . '2.0.0. Only the first 2 elements are read.',
                E_USER_DEPRECATED
            );
        }
        return self::create($type, $value);
    }

    /**
     * Convenience method to initialize from attribute value.
     *
     * @param AttributeValue $value Attribute value
     */
    public static function fromAttributeValue(AttributeValue $value): self
    {
        return self::create(AttributeType::create($value->oid()), $value);
    }

    /**
     * Get attribute value.
     */
    public function value(): AttributeValue
    {
        return $this->value;
    }

    /**
     * Generate ASN.1 structure.
     */
    public function toASN1(): Sequence
    {
        return Sequence::create($this->type->toASN1(), $this->value->toASN1());
    }

    /**
     * Get attributeTypeAndValue string conforming to RFC 2253.
     *
     * @see https://tools.ietf.org/html/rfc2253#section-2.3
     */
    public function toString(): string
    {
        return $this->type->typeName() . '=' . $this->value->rfc2253String();
    }

    /**
     * Check whether attribute is semantically equal to other.
     *
     * @param AttributeTypeAndValue $other Object to compare to
     */
    public function equals(self $other): bool
    {
        // check that attribute types match
        if ($this->oid() !== $other->oid()) {
            return false;
        }
        $matcher = $this->value->equalityMatchingRule();
        $otherMatcher = $other->value->equalityMatchingRule();
        // two values held under rules of different kinds, a character string and a value of another type for
        // instance, are not the same value. Comparing them under one side's rule let a string spelling the
        // hexadecimal form of an encoding stand for that encoding.
        if ($matcher::class !== $otherMatcher::class) {
            return false;
        }
        // RFC 5280 section 7.1 compares two attribute values after each has been prepared under its own syntax.
        // Taking the rule from one side alone pushed the other side's octets through the wrong transcoder, so the
        // same name written as a BMPString and as a PrintableString compared as two different names, and a
        // directoryName excluded by a name constraint was reachable by re-encoding it.
        if ($matcher instanceof StringPrepMatchingRule && $otherMatcher instanceof StringPrepMatchingRule) {
            $prepared = $matcher->prepare($this->value->stringValue());
            if ($prepared !== $otherMatcher->prepare($other->value->stringValue())) {
                return false;
            }
            if (SpaceHandlingDeprecation::concerns($prepared)
                && $this->strictComparisonKey() !== $other->strictComparisonKey()) {
                SpaceHandlingDeprecation::trigger();
            }

            return true;
        }

        return $matcher->compare($this->comparedValue($matcher), $other->comparedValue($otherMatcher)) === true;
    }

    /**
     * Get a key that stands for this attribute under its own matching rule, or null when it has none.
     *
     * Two attributes are equal exactly when their keys are identical: the type OID has to match, the rules have to
     * be of the same kind, and each value is prepared under its own syntax, which is what equals() does pair by
     * pair.
     */
    public function comparisonKey(): ?string
    {
        // preparing a value is what a comparison costs, so it is done once per attribute rather than once per
        // comparison. A value that cannot be prepared throws every time, which stops the caller at the first one.
        self::$comparisonKeys ??= new WeakMap();
        if (isset(self::$comparisonKeys[$this])) {
            return self::$comparisonKeys[$this][0];
        }
        $matcher = $this->value->equalityMatchingRule();
        $key = $matcher->comparisonKey($this->comparedValue($matcher));
        if ($key === null) {
            self::$comparisonKeys[$this] = [null];
            return null;
        }
        $key = $this->oid() . "\0" . $matcher::class . "\0" . $key;
        self::$comparisonKeys[$this] = [$key];

        return $key;
    }

    /**
     * Get the key comparisonKey() will return in 2.0.0, where a space followed by a combining mark is kept as it is.
     *
     * @internal
     */
    public function strictComparisonKey(): ?string
    {
        self::$strictComparisonKeys ??= new WeakMap();
        self::$strictComparisonKeys[$this] ??= [$this->computeStrictComparisonKey()];

        return self::$strictComparisonKeys[$this][0];
    }

    private function computeStrictComparisonKey(): ?string
    {
        $key = $this->comparisonKey();
        if ($key === null || ! SpaceHandlingDeprecation::concerns($key)) {
            return $key;
        }
        $matcher = $this->value->equalityMatchingRule();
        if (! $matcher instanceof StringPrepMatchingRule) {
            return $key;
        }

        return $this->oid() . "\0" . $matcher::class . "\0" . $matcher->prepareStrictly($this->value->stringValue());
    }

    /**
     * Get the form of the value a matching rule is given.
     *
     * A rule comparing octets is given the whole encoding, tag included: the string form of a value carries no
     * type, so the content octets of two string types, or a string and a value of another type written in
     * hexadecimal, would otherwise compare equal.
     */
    private function comparedValue(MatchingRule $matcher): string
    {
        if ($matcher instanceof BinaryMatch) {
            return $this->value->toASN1()
                ->toDER();
        }

        return $this->value->stringValue();
    }

    /**
     * Get attribute type.
     */
    public function type(): AttributeType
    {
        return $this->type;
    }

    /**
     * Get OID of the attribute.
     */
    public function oid(): string
    {
        return $this->type->oid();
    }
}
