<?php

/** @noinspection ALL */

declare(strict_types=1);

namespace SpomkyLabs\Pki\ASN1\Type;

use ArrayIterator;
use function count;
use Countable;
use function in_array;
use IteratorAggregate;
use LogicException;
use OutOfBoundsException;
use SpomkyLabs\Pki\ASN1\Component\Identifier;
use SpomkyLabs\Pki\ASN1\Component\Length;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Exception\DecodeException;
use SpomkyLabs\Pki\ASN1\Feature\ElementBase;
use function sprintf;

/**
 * Base class for the constructed types.
 */
abstract class Structure extends Element implements Countable, IteratorAggregate
{
    use UniversalClass;

    /**
     * Array of elements in the structure.
     *
     * @var Element[]
     */
    protected array $elements;

    /**
     * Lookup table for the tagged elements.
     *
     * @var null|Element[]
     */
    private ?array $taggedMap = null;

    /**
     * Cache variable of elements wrapped into `UnspecifiedType` objects.
     *
     * @var null|UnspecifiedType[]
     */
    private ?array $unspecifiedTypes = null;

    /**
     * @param ElementBase ...$elements Any number of elements
     */
    protected function __construct(int $typeTag, ElementBase ...$elements)
    {
        parent::__construct($typeTag);
        $this->elements = array_map(static fn (ElementBase $el) => $el->asElement(), $elements);
    }

    /**
     * Clone magic method.
     */
    public function __clone()
    {
        // clear cache-variables
        $this->taggedMap = null;
        $this->unspecifiedTypes = null;
    }

    public function isConstructed(): bool
    {
        return true;
    }

    /**
     * Explode DER structure to DER encoded components that it contains.
     *
     * @return string[]
     */
    public static function explodeDER(string $data): array
    {
        $offset = 0;
        $identifier = Identifier::fromDER($data, $offset);
        if (! $identifier->isConstructed()) {
            throw new DecodeException('Element is not constructed.');
        }
        $length = Length::expectFromDER($data, $offset);
        if ($length->isIndefinite()) {
            throw new DecodeException('Explode not implemented for indefinite length encoding.');
        }
        $end = $offset + $length->intLength();
        $parts = [];
        while ($offset < $end) {
            // start of the element
            $idx = $offset;
            // skip identifier
            Identifier::fromDER($data, $offset);
            // decode element length
            $length = Length::expectFromDER($data, $offset)->expectIntLength();
            // extract der encoding of the element
            $parts[] = mb_substr($data, $idx, $offset - $idx + $length, '8bit');
            // update offset over content
            $offset += $length;
        }
        return $parts;
    }

    /**
     * Get self with an element at the given index replaced by another.
     *
     * @param int $idx Element index
     * @param Element $el New element to insert into the structure
     */
    public function withReplaced(int $idx, Element $el): self
    {
        if (! isset($this->elements[$idx])) {
            throw new OutOfBoundsException("Structure doesn't have element at index {$idx}.");
        }
        $obj = clone $this;
        $obj->elements[$idx] = $el;
        return $obj;
    }

    /**
     * Get self with an element inserted before the given index.
     *
     * @param int $idx Element index
     * @param Element $el New element to insert into the structure
     */
    public function withInserted(int $idx, Element $el): self
    {
        if (count($this->elements) < $idx || $idx < 0) {
            throw new OutOfBoundsException("Index {$idx} is out of bounds.");
        }
        $obj = clone $this;
        array_splice($obj->elements, $idx, 0, [$el]);
        return $obj;
    }

    /**
     * Get self with an element appended to the end.
     *
     * @param Element $el Element to insert into the structure
     */
    public function withAppended(Element $el): self
    {
        $obj = clone $this;
        array_push($obj->elements, $el);
        return $obj;
    }

    /**
     * Get self with an element prepended in the beginning.
     *
     * @param Element $el Element to insert into the structure
     */
    public function withPrepended(Element $el): self
    {
        $obj = clone $this;
        array_unshift($obj->elements, $el);
        return $obj;
    }

    /**
     * Get self with an element at the given index removed.
     *
     * @param int $idx Element index
     */
    public function withoutElement(int $idx): self
    {
        if (! isset($this->elements[$idx])) {
            throw new OutOfBoundsException("Structure doesn't have element at index {$idx}.");
        }
        $obj = clone $this;
        array_splice($obj->elements, $idx, 1);
        return $obj;
    }

    /**
     * Get elements in the structure.
     *
     * @return UnspecifiedType[]
     */
    public function elements(): array
    {
        $this->unspecifiedTypes ??= array_map(UnspecifiedType::create(...), $this->elements);
        return $this->unspecifiedTypes;
    }

    /**
     * Check whether the structure has an element at the given index, optionally satisfying given tag expectation.
     *
     * @param int $idx Index 0..n
     * @param null|int $expectedTag Optional type tag expectation
     */
    public function has(int $idx, ?int $expectedTag = null): bool
    {
        if (! isset($this->elements[$idx])) {
            return false;
        }
        if (isset($expectedTag)) {
            if (! $this->elements[$idx]->isType($expectedTag)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Get the element at the given index, optionally checking that the element has a given tag.
     *
     * @param int $idx Index 0..n
     */
    public function at(int $idx): UnspecifiedType
    {
        if (! isset($this->elements[$idx])) {
            throw new OutOfBoundsException("Structure doesn't have an element at index {$idx}.");
        }
        return UnspecifiedType::create($this->elements[$idx]);
    }

    /**
     * Check whether the structure contains a context specific element with a given tag.
     *
     * @param int $tag Tag number
     */
    public function hasTagged(int $tag): bool
    {
        // lazily build lookup map
        if (! isset($this->taggedMap)) {
            $this->taggedMap = [];
            foreach ($this->elements as $element) {
                // an APPLICATION or PRIVATE element is another field altogether, even with the same tag number
                if (self::isContextSpecific($element)) {
                    $this->taggedMap[$element->tag()] = $element;
                }
            }
        }
        return isset($this->taggedMap[$tag]);
    }

    /**
     * Assert that no two elements of the structure carry the same context specific tag.
     *
     * hasTagged() and getTagged() build a lookup keyed by tag number, so the last element with a given tag wins and
     * the earlier ones are never seen. That is harmless for a SEQUENCE OF, where repeated tags are the point, and
     * wrong for a template whose tagged fields are OPTIONAL and distinct: a second copy of a field silently replaces
     * the first. Templates of the second kind call this before reading their fields.
     *
     * @param string $what Name of the type, used in the error message
     *
     * @throws DecodeException If a context specific tag occurs more than once.
     */
    public function assertUniqueTaggedElements(string $what): void
    {
        $seen = [];
        foreach ($this->elements as $element) {
            if (! self::isContextSpecific($element)) {
                continue;
            }
            $tag = $element->tag();
            if (isset($seen[$tag])) {
                throw new DecodeException(sprintf('%s has more than one [%d] element.', $what, $tag));
            }
            $seen[$tag] = true;
        }
    }

    /**
     * Assert that every element from the given index on is a context specific field of the template: one of the
     * given tags, each at most once, in ascending order.
     *
     * Templates whose trailing fields are all OPTIONAL and tagged read them with hasTagged() and getTagged(), which
     * find a field wherever it sits and keep its last copy, so nothing looks at an element the template does not
     * define, a field given twice, or fields out of order. The encoding then means something else to a decoder that
     * follows the template, which refuses it. Such templates call this before reading their fields.
     *
     * @param string $what Name of the type, used in the error message
     * @param int $offset Index of the first tagged field
     * @param int ...$tags Tags of the fields the template defines from that index on
     *
     * @throws DecodeException If any other element is present.
     */
    public function assertTaggedFields(string $what, int $offset, int ...$tags): void
    {
        $previous = -1;
        $count = count($this->elements);
        for ($idx = $offset; $idx < $count; ++$idx) {
            $element = $this->elements[$idx];
            $tag = self::isContextSpecific($element) ? $element->tag() : -1;
            if ($tag <= $previous || ! in_array($tag, $tags, true)) {
                throw new DecodeException(sprintf('%s has an unexpected element at index %d.', $what, $idx));
            }
            $previous = $tag;
        }
    }

    /**
     * Get a context specific element tagged with a given tag.
     */
    public function getTagged(int $tag): TaggedType
    {
        if (! $this->hasTagged($tag)) {
            throw new LogicException("No tagged element for tag {$tag}.");
        }
        return $this->taggedMap[$tag];
    }

    /**
     * Whether the element is tagged in the context specific class, the only class X.509 templates use for their
     * tagged fields.
     */
    private static function isContextSpecific(Element $element): bool
    {
        return $element->isTagged() && $element->typeClass() === Identifier::CLASS_CONTEXT_SPECIFIC;
    }

    /**
     * @see \Countable::count()
     */
    public function count(): int
    {
        return count($this->elements);
    }

    /**
     * Get an iterator for the `UnspecifiedElement` objects.
     *
     * @see \IteratorAggregate::getIterator()
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->elements());
    }

    protected function encodedAsDER(): string
    {
        $data = '';
        foreach ($this->elements as $element) {
            $data .= $element->toDER();
        }
        return $data;
    }
}
