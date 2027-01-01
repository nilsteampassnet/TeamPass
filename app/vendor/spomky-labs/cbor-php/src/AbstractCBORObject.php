<?php

declare(strict_types=1);

namespace CBOR;

use function chr;
use function hash_update;
use HashContext;

abstract class AbstractCBORObject implements CBORObject
{
    public function __construct(
        private int $majorType,
        protected int $additionalInformation
    ) {
    }

    public function __toString(): string
    {
        // A CBOR head is a single byte: three bits of major type followed by five of additional information. The
        // mask is what chr() already applies to an out-of-range codepoint, and it lets the byte be typed as one.
        return chr(($this->majorType << 5 | $this->additionalInformation) & 0xFF);
    }

    public function getMajorType(): int
    {
        return $this->majorType;
    }

    public function getAdditionalInformation(): int
    {
        return $this->additionalInformation;
    }

    /**
     * Adds the encoding of the item to the digest that identifies a map key. A container adds its items one by one,
     * and a map stands for a key it holds by the digest it already has, so that nothing below that key is read again.
     */
    protected function updateDigest(HashContext $context): void
    {
        hash_update($context, (string) $this);
    }

    final protected static function updateDigestWith(HashContext $context, CBORObject $item): void
    {
        if ($item instanceof self) {
            $item->updateDigest($context);
        } else {
            hash_update($context, (string) $item);
        }
    }
}
