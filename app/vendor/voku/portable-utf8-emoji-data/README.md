# portable-utf8-emoji-data

The emoji map for [`voku/portable-utf8`](https://github.com/voku/portable-utf8)
(`UTF8::emoji_encode()` / `UTF8::emoji_decode()`), as a separate package so that
applications that do not need it can leave it out.

PHP >= 7.1, no extensions or other dependencies.

```php
$map = \Voku\PortableUtf8EmojiData\EmojiMap::load(); // ['CHARACTER_GRINNING_FACE' => '😀', ...]
```

The map is sorted by name length (longest first, stable), and the tests keep that order
fixed. portable-utf8 does not depend on it: it replaces emoji with `strtr()`, which takes the
longest match at each position. `data/emoji.php` is a plain PHP array literal, so with
OPcache loading it costs no CPU. A caller's changes to the returned array do not affect
later loads. A damaged installation (missing data file) throws a `RuntimeException`.

Since 1.1.0 the package also ships the placeholders that `UTF8::emoji_encode($str, true)`
uses, precomputed, so portable-utf8 doesn't have to build all 2789 of them on first use:

```php
$placeholders = \Voku\PortableUtf8EmojiData\EmojiMap::loadReversiblePlaceholders();
// ['_-_PORTABLE_UTF8_-_937158618_-_816851739_-_8FTU_ELBATROP_-_', ...]: one per name of load(), same order
```

portable-utf8 owns the placeholder format; `data/emoji_reversible.php` is only a cache of it,
generated together with `data/emoji.php` and checked against the format in both repositories.
portable-utf8 uses it when it is there and builds the placeholders itself with 1.0.

## Leaving the emoji map out

Starting with portable-utf8 7.0.0, portable-utf8 requires this package, so a normal
installation always contains it. An application that never encodes emoji can drop it in its
root `composer.json`. Older portable-utf8 versions bundle the emoji map themselves and don't
use this package, so the `replace` entry below has no effect there:

```json
{
    "replace": {
        "voku/portable-utf8-emoji-data": "*"
    }
}
```

Without this package:

- `UTF8::emoji_encode()` and `UTF8::emoji_decode()` throw a `RuntimeException` that names
  this package; there is no native replacement for the `CHARACTER_*` names.
- Everything else keeps working. `UTF8::is_html()` and `UTF8::strrev()`, which use the
  emoji map internally, work without it: `is_html()` recognizes emoji tag names (e.g.
  `<😃>`) with a character class instead, and `strrev()` keeps emoji intact via `intl`
  grapheme functions when `intl` is installed.

Only opt out if your application (including its dependencies) does not call
`emoji_encode()` / `emoji_decode()`.

## Updating the data

`build/data/emoji.php` is the readable source (one entry per line).
`data/emoji.php` and `data/emoji_reversible.php` are generated from it:

```sh
composer install
php build/generate.php   # writes data/emoji.php and data/emoji_reversible.php
composer check-data      # fails if a data/ file is outdated
composer test            # exact key/value/order and placeholder contract
```

A change to the map changes `tests/fixtures/*.json` on purpose; update them in the same
review. `PROVENANCE.json` records where the source came from.

CI tests PHP 7.1, 7.4, 8.4 and 8.5, the exact arrays, the placeholder format, mutation isolation, the
missing-file guard and the exported archive. `build/`, `tests/` and CI files are excluded from
the dist archive that Composer installs by default (`export-ignore`).
