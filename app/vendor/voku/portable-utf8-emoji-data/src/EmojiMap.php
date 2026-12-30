<?php

namespace Voku\PortableUtf8EmojiData;

/**
 * Emoji names and values, sorted by name length (longest first, stable). The
 * order is fixed (the contract tests pin it), but portable-utf8 does not depend
 * on it: it replaces with strtr(), longest match first. Encoding policy remains
 * in portable-utf8.
 */
final class EmojiMap
{
    /** @return array<string, string> */
    public static function load(): array
    {
        return self::includeData('emoji.php');
    }

    /**
     * The placeholders that portable-utf8 uses for UTF8::emoji_encode($str, true),
     * precomputed: one per entry of load(), in the same order.
     *
     * portable-utf8 owns the format and checks this list against it in its own
     * tests; it is shipped here only so that OPcache can keep it in memory
     * instead of portable-utf8 building it on every first use.
     *
     * @return list<string>
     *
     * @since 1.1.0
     */
    public static function loadReversiblePlaceholders(): array
    {
        return self::includeData('emoji_reversible.php');
    }

    /** @return array<array-key, string> */
    private static function includeData(string $file): array
    {
        $path = \dirname(__DIR__) . '/data/' . $file;
        if (!\is_file($path)) {
            throw new \RuntimeException('Emoji data is incomplete. Reinstall voku/portable-utf8-emoji-data.');
        }

        return include $path;
    }
}
