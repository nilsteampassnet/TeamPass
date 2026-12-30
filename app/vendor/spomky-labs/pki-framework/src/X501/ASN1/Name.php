<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1;

use ArrayIterator;
use function count;
use Countable;
use IteratorAggregate;
use function preg_match;
use RangeException;
use const SORT_STRING;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Sequence;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\X501\ASN1\AttributeValue\AttributeValue;
use SpomkyLabs\Pki\X501\DN\DNParser;
use SpomkyLabs\Pki\X501\StringPrep\Exception\StringPreparationException;
use SpomkyLabs\Pki\X501\StringPrep\SpaceHandlingDeprecation;
use Stringable;
use function strlen;
use WeakMap;

/**
 * Implements *Name* ASN.1 type.
 *
 * Since *Name* is a CHOICE only supporting *RDNSequence* type, this class implements *RDNSequence* semantics as well.
 *
 * @see https://www.itu.int/ITU-T/formal-language/itu-t/x/x501/2012/InformationFramework.html#InformationFramework.Name
 */
final class Name implements Countable, IteratorAggregate, Stringable
{
    /**
     * Relative distinguished name components.
     *
     * @var RDN[]
     */
    private readonly array $rdns;

    /**
     * Comparison key of each name whose key has been computed.
     *
     * Null when some attribute has no key, or when a value cannot be prepared: such a name is compared attribute by
     * attribute. The keys are kept outside the objects, so that two names still compare equal with == whether or
     * not one of them has been compared before.
     *
     * @var null|WeakMap<self, array{null|string}>
     */
    private static ?WeakMap $comparisonKeys = null;

    /**
     * Key of each name found equal to another, as 2.0.0 will compute it.
     *
     * @var null|WeakMap<self, array{null|string}>
     */
    private static ?WeakMap $strictComparisonKeys = null;

    /**
     * @param RDN ...$rdns RDN components
     */
    private function __construct(RDN ...$rdns)
    {
        $this->rdns = $rdns;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public static function create(RDN ...$rdns): self
    {
        return new self(...$rdns);
    }

    /**
     * Initialize from ASN.1.
     */
    public static function fromASN1(Sequence $seq): self
    {
        $rdns = array_map(static fn (UnspecifiedType $el) => RDN::fromASN1($el->asSet()), $seq->elements());
        return self::create(...$rdns);
    }

    /**
     * Initialize from distinguished name string.
     *
     * @see https://tools.ietf.org/html/rfc1779
     */
    public static function fromString(string $str): self
    {
        $rdns = [];
        foreach (DNParser::parseString($str) as $nameComponent) {
            $attribs = [];
            foreach ($nameComponent as [$name, $val]) {
                $type = AttributeType::fromName($name);
                // hexstrings are parsed to ASN.1 elements
                if ($val instanceof Element) {
                    $el = $val;
                } else {
                    $el = AttributeType::asn1StringForType($type->oid(), $val);
                }
                $value = AttributeValue::fromASN1ByOID($type->oid(), $el->asUnspecified());
                $attribs[] = AttributeTypeAndValue::create($type, $value);
            }
            $rdns[] = RDN::create(...$attribs);
        }
        return self::create(...$rdns);
    }

    /**
     * Generate ASN.1 structure.
     */
    public function toASN1(): Sequence
    {
        $elements = array_map(static fn (RDN $rdn) => $rdn->toASN1(), $this->rdns);
        return Sequence::create(...$elements);
    }

    /**
     * Get distinguised name string conforming to RFC 2253.
     *
     * @see https://tools.ietf.org/html/rfc2253#section-2.1
     */
    public function toString(): string
    {
        $parts = array_map(static fn (RDN $rdn) => $rdn->toString(), array_reverse($this->rdns));
        return implode(',', $parts);
    }

    /**
     * Whether name is semantically equal to other.
     *
     * Comparison conforms to RFC 4518 string preparation algorithm, except that a space followed by a combining mark
     * is handled like any other space. When two names are equal only because of it, a deprecation notice is raised:
     * 2.0.0 will tell them apart.
     *
     * @see https://tools.ietf.org/html/rfc4518
     *
     * @param Name $other Object to compare to
     */
    public function equals(self $other): bool
    {
        // if RDN count doesn't match
        if (count($this) !== count($other)) {
            return false;
        }
        // the path builder compares one issuer name with every candidate subject at every step, and a name holds
        // as many attributes as the peer cares to put in it. Comparing them one by one each time cost work in
        // proportion to the size of the name for every comparison; the key of each name is computed once instead.
        $key = $this->comparisonKey();
        if ($key !== null) {
            $otherKey = $other->comparisonKey();
            if ($otherKey !== null) {
                if ($key !== $otherKey) {
                    return false;
                }
                $strictKey = $this->strictComparisonKey();
                if ($strictKey !== null && $strictKey !== $other->strictComparisonKey()) {
                    SpaceHandlingDeprecation::trigger();
                }

                return true;
            }
        }

        return SpaceHandlingDeprecation::deferUntilEqual(fn (): bool => $this->rdnsEqual($other));
    }

    /**
     * Get all RDN objects.
     *
     * @return RDN[]
     */
    public function all(): array
    {
        return $this->rdns;
    }

    /**
     * Get the first AttributeValue of given type.
     *
     * Relative name components shall be traversed in encoding order, which is reversed in regards to the string
     * representation. Multi-valued RDN with multiple attributes of the requested type is ambiguous and shall throw an
     * exception.
     *
     * @param string $name Attribute OID or name
     */
    public function firstValueOf(string $name): AttributeValue
    {
        $oid = AttributeType::attrNameToOID($name);
        foreach ($this->rdns as $rdn) {
            $tvs = $rdn->allOf($oid);
            if (count($tvs) > 1) {
                throw new RangeException("RDN with multiple {$name} attributes.");
            }
            if (count($tvs) === 1) {
                return $tvs[0]->value();
            }
        }
        throw new RangeException("Attribute {$name} not found.");
    }

    /**
     * @see \Countable::count()
     */
    public function count(): int
    {
        return count($this->rdns);
    }

    /**
     * Get the number of attributes of given type.
     *
     * @param string $name Attribute OID or name
     */
    public function countOfType(string $name): int
    {
        $oid = AttributeType::attrNameToOID($name);
        return array_sum(array_map(static fn (RDN $rdn): int => count($rdn->allOf($oid)), $this->rdns));
    }

    /**
     * @see \IteratorAggregate::getIterator()
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->rdns);
    }

    /**
     * Get a key that two names share exactly when they are equal, or null when the name cannot be keyed.
     *
     * An RDN is a set, so its key is made of the keys of its attributes in sorted order; the name is the sequence
     * of its RDNs. Each part is prefixed with its length, so that no two different names produce the same key.
     */
    private function comparisonKey(): ?string
    {
        self::$comparisonKeys ??= new WeakMap();
        if (! isset(self::$comparisonKeys[$this])) {
            try {
                $key = $this->computeComparisonKey();
            } catch (StringPreparationException) {
                // a name holding a value that cannot be prepared is compared attribute by attribute, as it always
                // was, so that it fails where it did
                $key = null;
            }
            self::$comparisonKeys[$this] = [$key];
        }

        return self::$comparisonKeys[$this][0];
    }

    /**
     * Whether each RDN equals the RDN of the other name at the same position.
     */
    private function rdnsEqual(self $other): bool
    {
        for ($i = count($this) - 1; $i >= 0; --$i) {
            $rdn1 = $this->rdns[$i];
            $rdn2 = $other->rdns[$i];
            if (! $rdn1->equals($rdn2)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Get the key comparisonKey() will return in 2.0.0, where a space followed by a combining mark is kept as it is,
     * or null when the key of today has no space followed by an octet outside ASCII, a combining mark never being
     * ASCII: that key then decides.
     *
     * Called once comparisonKey() has given a key, so that every value prepares. Two names with the same key of
     * today both get null or both get a key.
     */
    private function strictComparisonKey(): ?string
    {
        self::$strictComparisonKeys ??= new WeakMap();
        self::$strictComparisonKeys[$this] ??= [
            preg_match('/ [\x80-\xFF]/', (string) $this->comparisonKey()) === 1
                ? $this->computeComparisonKey(true)
                : null,
        ];

        return self::$strictComparisonKeys[$this][0];
    }

    /**
     * @param bool $strict Whether to key the attributes as 2.0.0 will, keeping a space followed by a combining mark
     */
    private function computeComparisonKey(bool $strict = false): ?string
    {
        $key = '';
        foreach ($this->rdns as $rdn) {
            $attributeKeys = [];
            foreach ($rdn->all() as $attribute) {
                $attributeKey = $strict ? $attribute->strictComparisonKey() : $attribute->comparisonKey();
                if ($attributeKey === null) {
                    return null;
                }
                $attributeKeys[] = $attributeKey;
            }
            sort($attributeKeys, SORT_STRING);
            $rdnKey = '';
            foreach ($attributeKeys as $attributeKey) {
                $rdnKey .= pack('N', strlen($attributeKey)) . $attributeKey;
            }
            $key .= pack('N', strlen($rdnKey)) . $rdnKey;
        }

        return $key;
    }
}
