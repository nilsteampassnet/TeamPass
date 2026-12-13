<?php

declare(strict_types=1);

namespace CBOR\Tag;

use function array_values;
use CBOR\CBORObject;
use CBOR\IndefiniteLengthListObject;
use CBOR\ListObject;
use CBOR\Normalizable;
use CBOR\Tag;
use CBOR\Tag\TypedArray\AbstractTypedArrayTag;
use CBOR\UnsignedIntegerObject;
use function count;
use InvalidArgumentException;
use function is_array;
use function sprintf;

/**
 * Common behaviour of the two multi-dimensional array tags of RFC 8746: 40 (row-major) and 1040 (column-major).
 *
 * The content is the two element array [dimensions, values], where the values are a flat array -- a plain CBOR
 * array, one of the typed array tags or a homogeneous array -- and the dimensions say how to fold it. Only the order
 * in which the flat positions are walked separates the two tags, which is what getStrides() describes.
 */
abstract class AbstractMultiDimensionalArrayTag extends Tag implements Normalizable
{
    /**
     * The most dimensions normalize() folds the values into, as many as NumPy arrays can have. Each one is a level
     * of nesting, and a dimension of size 1 adds one without changing how many values the shape holds.
     */
    public const MAX_DIMENSIONS = 64;

    /**
     * How many arrays normalize() may build per value, on top of one per dimension. A shape whose sizes are all 2 or
     * more needs fewer arrays than values, and a dimension of size 1 adds one array per position of the dimensions
     * before it, i.e. up to one per value. Any shape with a single dimension of size 1 fits, and so does [n, 1, 1];
     * [n, 1, ..., 1] with k ones would need k arrays per value.
     */
    public const MAX_ARRAYS_PER_VALUE = 2;

    public function __construct(int $additionalInformation, ?string $data, CBORObject $object)
    {
        if (! $object instanceof ListObject && ! $object instanceof IndefiniteLengthListObject) {
            throw new InvalidArgumentException('This tag only accepts a List object.');
        }
        if (count($object) !== 2) {
            throw new InvalidArgumentException('This tag only accepts a List object that contains 2 items.');
        }

        $dimensions = $object->get(0);
        if (! $dimensions instanceof ListObject && ! $dimensions instanceof IndefiniteLengthListObject) {
            throw new InvalidArgumentException('Invalid dimensions. Expected a List object.');
        }
        if (count($dimensions) === 0) {
            throw new InvalidArgumentException('Invalid dimensions. Expected at least one dimension.');
        }
        foreach ($dimensions as $dimension) {
            if (! $dimension instanceof UnsignedIntegerObject) {
                throw new InvalidArgumentException('Invalid dimensions. Expected Unsigned Integer objects.');
            }
        }

        $values = $object->get(1);
        // A typed array tag is the other half of RFC 8746 and the reason the values are not always a plain array.
        if (! $values instanceof ListObject && ! $values instanceof IndefiniteLengthListObject && ! ($values instanceof TagInterface && $values instanceof Normalizable)) {
            throw new InvalidArgumentException('Invalid values. Expected a List object or a typed array tag.');
        }

        parent::__construct($additionalInformation, $data, $object);
    }

    /**
     * @return array<int, int> the size of each dimension, outermost first
     */
    public function getDimensions(): array
    {
        /** @var IndefiniteLengthListObject|ListObject $object */
        $object = $this->object;
        /** @var IndefiniteLengthListObject|ListObject $dimensions */
        $dimensions = $object->get(0);

        $result = [];
        foreach ($dimensions as $dimension) {
            /** @var UnsignedIntegerObject $dimension */
            $value = $dimension->normalize();
            $asInteger = (int) $value;
            // A CBOR unsigned integer goes up to 2^64-1; such a dimension could not be built anyway, and
            // silently wrapping it would produce a shape that has nothing to do with the document.
            if ((string) $asInteger !== $value) {
                throw new InvalidArgumentException('Invalid dimensions. The value is too large.');
            }
            $result[] = $asInteger;
        }

        return $result;
    }

    /**
     * @return array<int, mixed> the values as they are laid out in the document, before folding
     */
    public function getFlatValues(): array
    {
        /** @var IndefiniteLengthListObject|ListObject $object */
        $object = $this->object;
        $values = $object->get(1);
        // RFC 8746 section 3.1.1 allows a plain array, a typed array or a homogeneous array: each value is then an
        // item, or an element, of the document. Any other tag may hold a multi-dimensional array that is already
        // folded, whose values are arrays this one would wrap again at no cost in the document, level after level.
        if (! $values instanceof ListObject && ! $values instanceof IndefiniteLengthListObject && ! $values instanceof HomogeneousArrayTag && ! ($values instanceof AbstractTypedArrayTag && $values instanceof Normalizable)) {
            throw new InvalidArgumentException('Invalid values. Expected a List object, a typed array tag or a homogeneous array tag.');
        }
        $normalized = $values->normalize();
        if (! is_array($normalized)) {
            throw new InvalidArgumentException('Invalid values. Expected a List object or a typed array tag.');
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, mixed> the values folded into as many nested arrays as there are dimensions
     */
    public function normalize(): array
    {
        $dimensions = $this->getDimensions();
        if (count($dimensions) > self::MAX_DIMENSIONS) {
            throw new InvalidArgumentException(sprintf(
                'Invalid dimensions. A multi-dimensional array shall not have more than %d dimensions.',
                self::MAX_DIMENSIONS
            ));
        }
        $values = $this->getFlatValues();

        // fold() builds one array for each position of the dimensions above the current one, so the product of the
        // dimensions alone does not bound its cost: [n, 1, 1, ..., 1] holds n values and needs n arrays per 1.
        $budget = self::MAX_ARRAYS_PER_VALUE * count($values) + count($dimensions);
        $arrays = 0;
        $expected = 1;
        foreach ($dimensions as $dimension) {
            $arrays += $expected;
            if ($arrays > $budget) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid dimensions. Folding %d values into this shape would build more than %d arrays.',
                    count($values),
                    $budget
                ));
            }
            $expected *= $dimension;
            if ($expected > count($values)) {
                throw new InvalidArgumentException('Invalid data. The dimensions do not match the number of values.');
            }
        }
        if ($expected !== count($values)) {
            throw new InvalidArgumentException('Invalid data. The dimensions do not match the number of values.');
        }

        return self::fold($values, $dimensions, static::getStrides($dimensions), 0, 0);
    }

    /**
     * The distance between two consecutive positions along each dimension.
     *
     * @param array<int, int> $dimensions
     *
     * @return array<int, int>
     */
    abstract protected static function getStrides(array $dimensions): array;

    /**
     * @param array<int, mixed> $values
     * @param array<int, int>   $dimensions
     * @param array<int, int>   $strides
     *
     * @return array<int, mixed>
     */
    private static function fold(array $values, array $dimensions, array $strides, int $level, int $offset): array
    {
        $isLast = $level === count($dimensions) - 1;
        $result = [];
        for ($index = 0; $index < $dimensions[$level]; ++$index) {
            $position = $offset + $index * $strides[$level];
            $result[] = $isLast ? $values[$position] : self::fold($values, $dimensions, $strides, $level + 1, $position);
        }

        return $result;
    }
}
