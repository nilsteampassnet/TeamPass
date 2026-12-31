<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\StringPrep;

use Closure;
use const E_USER_DEPRECATED;
use function preg_match;

/**
 * Comparisons that the space handling of 2.0.0 will decide otherwise.
 *
 * RFC 4518 section 2.6.1 counts a SPACE as a space only when no combining mark follows it, but the preparation
 * handles every SPACE as a space: two values that differ only in the spaces before a combining mark compare equal.
 * 2.0.0 will keep such a SPACE as it is and tell the two values apart.
 *
 * @internal
 *
 * @see https://tools.ietf.org/html/rfc4518#section-2.6.1
 */
final class SpaceHandlingDeprecation
{
    /**
     * Null when no comparison is deferring the notice, otherwise whether one of its parts has raised it.
     */
    private static ?bool $deferred = null;

    /**
     * Whether a prepared string carries a space followed by a combining mark, without which the strict handling
     * gives the same string.
     */
    public static function concerns(string $prepared): bool
    {
        return preg_match('/ \p{M}/u', $prepared) === 1;
    }

    /**
     * Run a comparison made of several others and raise the notice they raise only if it ends equal.
     *
     * A part found equal only because of the space handling is different in 2.0.0, so the whole comparison is: when
     * another part makes it different anyway, 2.0.0 gives the same result and the notice would be wrong.
     *
     * @param Closure(): bool $comparison
     */
    public static function deferUntilEqual(Closure $comparison): bool
    {
        $outer = self::$deferred;
        self::$deferred = false;
        try {
            $equal = $comparison();
            $raised = self::$deferred;
        } finally {
            self::$deferred = $outer;
        }
        if ($equal && $raised === true) {
            self::trigger();
        }

        return $equal;
    }

    public static function trigger(): void
    {
        if (self::$deferred !== null) {
            self::$deferred = true;

            return;
        }
        @trigger_error(
            'Two values that differ only in the spaces before a combining mark compare equal. This is deprecated: '
            . 'in 2.0.0, a space followed by a combining mark will be kept as it is, and such values will compare '
            . 'different.',
            E_USER_DEPRECATED
        );
    }
}
