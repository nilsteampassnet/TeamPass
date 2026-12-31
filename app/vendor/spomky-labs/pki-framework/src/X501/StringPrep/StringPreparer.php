<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\StringPrep;

use function preg_match;
use SpomkyLabs\Pki\X501\StringPrep\Exception\StringPreparationException;
use function sprintf;

/**
 * Implement Internationalized String Preparation as specified by RFC 4518.
 *
 * @see https://tools.ietf.org/html/rfc4518
 */
final class StringPreparer
{
    public const STEP_TRANSCODE = 1;

    public const STEP_MAP = 2;

    public const STEP_NORMALIZE = 3;

    public const STEP_PROHIBIT = 4;

    public const STEP_CHECK_BIDI = 5;

    public const STEP_INSIGNIFICANT_CHARS = 6;

    /**
     * Longest run of combining marks a string may carry when it is normalised.
     *
     * The stream-safe text format of UAX #15 allows no more than 30 non-starters in a row: no text needs more, and
     * the canonical reordering that normalisation performs on such a run costs time quadratic in its length.
     *
     * @see https://www.unicode.org/reports/tr15/#Stream_Safe_Text_Format
     */
    private const MAX_COMBINING_MARKS = 30;

    /**
     * A code point the normalisation may turn into combining marks.
     *
     * Besides the marks, the halfwidth katakana sound marks normalise to the combining ones, and a code point the
     * regular expression library does not know yet may be a mark to a newer normaliser: the marks added to Unicode
     * after the version PCRE was built with are unassigned to it.
     */
    private const COMBINING_MARK = '[\p{M}\p{Cn}\x{FF9E}\x{FF9F}]';

    /**
     * @param PrepareStep[] $_steps Preparation steps to apply
     */
    private function __construct(
        /**
         * Preparation steps.
         */
        private array $_steps
    ) {
    }

    /**
     * Get default instance for given string type.
     *
     * @param int $string_type ASN.1 string type tag.
     */
    public static function forStringType(int $string_type): self
    {
        $steps = [
            self::STEP_TRANSCODE => TranscodeStep::create($string_type),
            self::STEP_MAP => MapStep::create(),
            self::STEP_NORMALIZE => new NormalizeStep(),
            self::STEP_PROHIBIT => new ProhibitStep(),
            self::STEP_CHECK_BIDI => new CheckBidiStep(),
            // @todo Vary by string type
            self::STEP_INSIGNIFICANT_CHARS => new InsignificantNonSubstringSpaceStep(),
        ];
        return new self($steps);
    }

    /**
     * Get self with case folding set.
     *
     * @param bool $fold True to apply case folding
     */
    public function withCaseFolding(bool $fold): self
    {
        $obj = clone $this;
        $obj->_steps[self::STEP_MAP] = MapStep::create($fold);
        $obj->_steps[self::STEP_NORMALIZE] = new NormalizeStep($fold);
        return $obj;
    }

    /**
     * Get self with a space followed by a combining mark kept as it is, as RFC 4518 section 2.6.1 requires, or
     * handled like any other space, which is the default until 2.0.0.
     *
     * @see https://tools.ietf.org/html/rfc4518#section-2.6.1
     */
    public function withStrictSpaceHandling(bool $strict): self
    {
        $obj = clone $this;
        $obj->_steps[self::STEP_INSIGNIFICANT_CHARS] = new InsignificantNonSubstringSpaceStep($strict);
        return $obj;
    }

    /**
     * Prepare string.
     */
    public function prepare(string $string): string
    {
        foreach ($this->_steps as $index => $step) {
            if ($index === self::STEP_NORMALIZE) {
                self::assertStreamSafe($string);
            }
            $string = $step->apply($string);
        }
        return $string;
    }

    /**
     * Refuse a string carrying a run of combining marks longer than any text needs.
     *
     * The normalisation puts each run of combining marks in canonical order, which ICU does in time quadratic in
     * the length of the run: one attribute value of 40 kilobytes of alternating marks cost a quarter of a second
     * to prepare, and four times as much at twice the length, in a name a peer chooses.
     *
     * @param string $string UTF-8 encoded string, as the steps before the normalisation leave it
     *
     * @throws StringPreparationException If the string is not stream-safe.
     */
    private static function assertStreamSafe(string $string): void
    {
        $found = preg_match('/' . self::COMBINING_MARK . '{' . (self::MAX_COMBINING_MARKS + 1) . '}/u', $string);
        if ($found === false) {
            throw new StringPreparationException('Failed to scan a string that is not valid UTF-8.');
        }
        if ($found === 1) {
            throw new StringPreparationException(sprintf(
                'String carries a run of more than %d combining marks.',
                self::MAX_COMBINING_MARKS
            ));
        }
    }
}
