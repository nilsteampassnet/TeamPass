<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1;

use function count;
use const E_USER_DEPRECATED;
use SpomkyLabs\Pki\ASN1\Type\Constructed\Set;
use SpomkyLabs\Pki\ASN1\Type\Structure;
use function sprintf;
use function strcmp;

/**
 * Order of the elements of a SET OF in a structure that must be DER encoded.
 *
 * X.690 section 11.6 sorts the elements of a SET OF in ascending order of their encodings. A SET and a SET OF share
 * their tag, so the ASN.1 decoder cannot check it: the templates of the DER structures do. The elements are
 * compared as `Set::sortedSetOf()` compares them when encoding, so the library never reports its own output.
 *
 * @internal
 */
final class SetOfOrder
{
    /**
     * Raise a deprecation notice when the elements of the set are not sorted.
     *
     * @param string $elements What the elements are, and where, for the notice
     */
    public static function check(Set $set, string $elements): void
    {
        if (count($set) < 2) {
            return;
        }
        $previous = null;
        foreach ($set->elements() as $element) {
            $encoding = $element->asElement()
                ->toDER();
            if ($previous !== null && strcmp($previous, $encoding) > 0) {
                @trigger_error(sprintf(
                    'Unsorted %s are deprecated and will be refused in 2.0.0. They must be in ascending order of '
                    . 'their encodings.',
                    $elements
                ), E_USER_DEPRECATED);

                return;
            }
            $previous = $encoding;
        }
    }

    /**
     * Run the check on the values of each decoded Attribute of a collection.
     *
     * @param string $where Structure holding the attributes, for the notice
     */
    public static function checkAttributeValues(Structure $attributes, string $where): void
    {
        foreach ($attributes->elements() as $element) {
            $attribute = $element->asSequence();
            self::check($attribute->at(1)->asSet(), sprintf(
                'values of attribute %s in %s',
                $attribute->at(0)
                    ->asObjectIdentifier()
                    ->oid(),
                $where
            ));
        }
    }
}
