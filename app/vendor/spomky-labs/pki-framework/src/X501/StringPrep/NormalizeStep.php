<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\StringPrep;

use function function_exists;
use const MB_CASE_FOLD;
use Normalizer;
use SpomkyLabs\Pki\X501\StringPrep\Exception\StringPreparationException;

/**
 * Implements 'Normalize' step of the Internationalized String Preparation as specified by RFC 4518.
 *
 * @see https://tools.ietf.org/html/rfc4518#section-2.3
 */
final class NormalizeStep implements PrepareStep
{
    /**
     * @param bool $fold Whether the string is case folded, in which case the folding is completed after the
     * normalisation
     */
    public function __construct(
        private readonly bool $fold = false
    ) {
    }

    /**
     * @param string $string UTF-8 encoded string
     */
    public function apply(string $string): string
    {
        $normalized = self::normalize($string);
        if ($this->fold) {
            // the case folding of RFC 3454 appendix B.2 also folds the characters whose compatibility form is a
            // capital letter, such as the mathematical and the fullwidth alphabets and the squared abbreviations.
            // Folding before NFKC only left those capitals in place, so a name spelled with them compared as a
            // different name. Folding the normalised string again, and normalising the result, reaches the same
            // prepared string as B.2.
            $normalized = self::normalize(mb_convert_case($normalized, MB_CASE_FOLD, 'UTF-8'));
        }

        return $normalized;
    }

    /**
     * Normalise to NFKC with the intl extension, or with symfony/polyfill-intl-normalizer where intl is missing.
     *
     * The library requires the polyfill, but an application whose autoloader skips the files of its dependencies
     * does not load it. Calling the missing function would raise an Error, which escapes every catch (Exception) a
     * caller wrote around the comparison, so its absence is reported like any other failure to prepare the string.
     *
     * @throws StringPreparationException If neither intl nor the polyfill is loaded, or if the normalisation fails.
     */
    private static function normalize(string $string): string
    {
        if (! function_exists('normalizer_normalize')) {
            throw new StringPreparationException(
                'Cannot normalize a string for comparison: normalizer_normalize() is not available. Install the intl'
                . ' extension or load symfony/polyfill-intl-normalizer.'
            );
        }
        $normalized = normalizer_normalize($string, Normalizer::NFKC);
        if ($normalized === false) {
            // declared as returning a string, so a failure here would surface as a TypeError, which is an Error
            // and escapes every catch (Exception) a caller wrote around the comparison
            throw new StringPreparationException('Failed to normalize a string for comparison.');
        }

        return $normalized;
    }
}
