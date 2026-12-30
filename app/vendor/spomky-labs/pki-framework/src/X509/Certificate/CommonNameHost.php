<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\Certificate;

use function preg_match;
use function rtrim;
use SpomkyLabs\Pki\X501\ASN1\AttributeTypeAndValue;
use SpomkyLabs\Pki\X501\StringPrep\Exception\StringPreparationException;
use SpomkyLabs\Pki\X501\StringPrep\TranscodeStep;
use function str_contains;
use function str_ends_with;
use function substr;
use function trim;

/**
 * Reads a common name of the subject as a host name.
 *
 * The path validator checks these host names against the dNSName constraints, and the legacy common name fallback of
 * HostNameMatcher matches them: both read a common name here, so that the fallback never matches a common name the
 * validator did not check.
 *
 * @internal
 */
final class CommonNameHost
{
    /**
     * Read a common name as text, whatever its string type, without its trailing NUL characters.
     *
     * A value that is no character string, or none that reads as text, cannot be a host name: null is returned. The
     * text may still hold a NUL character, which the caller refuses.
     */
    public static function text(AttributeTypeAndValue $attribute): ?string
    {
        $value = $attribute->value();
        $tag = $value->toASN1()
            ->tag();
        if (! TranscodeStep::isTypeSupported($tag)) {
            return null;
        }
        try {
            return rtrim(TranscodeStep::create($tag)->apply($value->stringValue()), "\0");
        } catch (StringPreparationException) {
            return null;
        }
    }

    /**
     * The host name a common name holds as text, without one trailing dot, or null when the text has not the syntax of
     * a host name: two labels or more, of letters, digits, underscores and wildcards, with hyphens inside a label.
     * OpenSSL takes no wildcard, but a client may match one. A single label is no host name here, so that the names of
     * people are not taken for hosts.
     *
     * The neighbours of the dots and hyphens are checked without a backtracking pattern, as the name has no bound.
     */
    public static function host(string $text): ?string
    {
        $name = str_ends_with($text, '.') ? substr($text, 0, -1) : $text;
        $isHostName = preg_match('/\A[A-Za-z0-9_*.-]++\z/', $name) === 1 && trim($name, '.-') === $name
            && str_contains($name, '.') && ! str_contains($name, '..')
            && ! str_contains($name, '.-') && ! str_contains($name, '-.');

        return $isHostName ? $name : null;
    }
}
