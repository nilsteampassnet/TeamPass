<?php

declare(strict_types=1);

namespace CBOR\Tag;

use CBOR\ByteStringObject;
use CBOR\CBORObject;
use CBOR\Decoder;
use CBOR\DecoderInterface;
use CBOR\IndefiniteLengthByteStringObject;
use CBOR\StringStream;
use CBOR\Tag;
use InvalidArgumentException;
use function strlen;
use function substr_compare;

/**
 * Tag 63: a byte string holding an encoded CBOR sequence (RFC 8742), i.e. zero or more data items one after the
 * other, with no enclosing array.
 *
 * It is to a sequence what tag 24 is to a single data item. The bytes are not decoded on the way in -- the tag
 * only says what they are -- so getSequence() is where a caller opts into parsing them.
 *
 * @see \CBOR\Test\Tag\CBORSequenceTagTest
 */
final class CBORSequenceTag extends Tag
{
    public function __construct(int $additionalInformation, ?string $data, CBORObject $object)
    {
        if (! $object instanceof ByteStringObject && ! $object instanceof IndefiniteLengthByteStringObject) {
            throw new InvalidArgumentException('This tag only accepts a Byte String object.');
        }

        parent::__construct($additionalInformation, $data, $object);
    }

    public static function getTagId(): int
    {
        return self::TAG_ENCODED_CBOR_SEQUENCE;
    }

    public static function createFromLoadedData(int $additionalInformation, ?string $data, CBORObject $object): Tag
    {
        return new self($additionalInformation, $data, $object);
    }

    public static function create(CBORObject $object): self
    {
        [$ai, $data] = self::determineComponents(self::TAG_ENCODED_CBOR_SEQUENCE);

        return new self($ai, $data, $object);
    }

    /**
     * Decodes the sequence the byte string holds.
     *
     * A CBOR sequence carries no framing, so the only way to find where an item ends is to decode it. Every item is
     * read from one stream over the whole value, which the decoder leaves right after the item it read. The stream
     * abstraction of this library cannot report how far it was consumed, so each item is also re-encoded, compared
     * with the bytes at the current offset, and the offset moves past them. Every object of this library reproduces
     * the head it was decoded from, which makes the round trip exact; a mismatch would mean the item was rewritten on
     * the way out, so it is reported rather than silently used to advance past the wrong number of bytes.
     *
     * The value is never cut: dropping each item from the front copied everything left after it, which made the cost
     * grow with the square of the number of items.
     *
     * @return CBORObject[] the items, in the order they appear; an empty byte string is an empty sequence
     */
    public function getSequence(?DecoderInterface $decoder = null): array
    {
        /** @var ByteStringObject|IndefiniteLengthByteStringObject $object */
        $object = $this->object;
        $bytes = $object->getValue();
        $total = strlen($bytes);
        $decoder ??= Decoder::create();
        $stream = StringStream::create($bytes);

        $items = [];
        $offset = 0;
        while ($offset < $total) {
            $item = $decoder->decode($stream);
            $encoded = (string) $item;
            $length = strlen($encoded);
            // substr_compare() is not zero either when the item runs past the end of the value.
            if ($length === 0 || substr_compare($bytes, $encoded, $offset, $length) !== 0) {
                throw new InvalidArgumentException('Invalid data. The sequence cannot be decoded.');
            }
            $items[] = $item;
            $offset += $length;
        }

        return $items;
    }
}
