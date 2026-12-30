<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\StringPrep;

/**
 * Implements 'Insignificant Space Handling' step of the Internationalized String Preparation as specified by RFC 4518.
 *
 * This variant handles input strings that are non-substring assertion values.
 *
 * @see https://tools.ietf.org/html/rfc4518#section-2.6.1
 */
final class InsignificantNonSubstringSpaceStep implements PrepareStep
{
    private const SPACES = '\p{Zs}+';

    /**
     * RFC 4518 section 2.6.1 counts a SPACE as a space only when no combining mark follows it.
     */
    private const STRICT_SPACES = '(?:\p{Zs}(?!\p{M}))+';

    /**
     * @param bool $strict Whether a space followed by a combining mark is kept as it is, as RFC 4518 requires,
     * rather than handled like any other space. It will always be kept in 2.0.0.
     */
    public function __construct(
        private readonly bool $strict = false
    ) {
    }

    /**
     * @param string $string UTF-8 encoded string
     */
    public function apply(string $string): string
    {
        // if value contains no non-space characters
        if (preg_match('/^\p{Zs}*$/u', $string) === 1) {
            return '  ';
        }
        $spaces = $this->strict ? self::STRICT_SPACES : self::SPACES;
        // trim leading and trailing spaces
        $string = preg_replace('/^' . $spaces . '/u', '', $string);
        $string = preg_replace('/\p{Zs}+$/u', '', (string) $string);
        // convert inner space sequences to two U+0020 characters
        $string = preg_replace('/' . $spaces . '/u', '  ', (string) $string);
        return " {$string} ";
    }
}
