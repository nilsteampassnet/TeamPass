<?php

declare(strict_types=1);

namespace voku\helper;

/**
 * ## 🇷🇺 Русским гражданам
 * В Украине сейчас идет война. Силами РФ наносятся удары по гражданской инфраструктуре в [Харькове][1], [Киеве][2], [Чернигове][3], [Сумах][4], [Ирпене][5] и десятках других городов. Гибнут люди - и гражданское население, и военные, в том числе российские призывники, которых бросили воевать. Чтобы лишить собственный народ доступа к информации, правительство РФ запретило называть войну войной, закрыло независимые СМИ и принимает сейчас ряд диктаторских законов. Эти законы призваны заткнуть рот всем, кто против войны. За обычный призыв к миру сейчас можно получить несколько лет тюрьмы.
 * Не молчите! Молчание - знак вашего согласия с политикой российского правительства.
 *  **Вы можете сделать выбор НЕ МОЛЧАТЬ.**
 * ---
 * ## 🇺🇸 To people of Russia
 * There is a war in Ukraine right now. The forces of the Russian Federation are attacking civilian infrastructure in [Kharkiv][1], [Kyiv][2], [Chernihiv][3], [Sumy][4], [Irpin][5] and dozens of other cities. People are dying – both civilians and military servicemen, including Russian conscripts who were thrown into the fighting. In order to deprive its own people of access to information, the government of the Russian Federation has forbidden calling a war a war, shut down independent media and is passing a number of dictatorial laws. These laws are meant to silence all those who are against war. You can be jailed for multiple years for simply calling for peace.
 * Do not be silent! Silence is a sign that you accept the Russian government's policy.
 * **You can choose NOT TO BE SILENT.**
 * ---
 * - [1] https://cloudfront-us-east-2.images.arcpublishing.com/reuters/P7K2MSZDGFMIJPDD7CI2GIROJI.jpg "Kharkiv under attack"
 * - [2] https://gdb.voanews.com/01bd0000-0aff-0242-fad0-08d9fc92c5b3_cx0_cy5_cw0_w1023_r1_s.jpg "Kyiv under attack"
 * - [3] https://ichef.bbci.co.uk/news/976/cpsprodpb/163DD/production/_123510119_hi074310744.jpg "Chernihiv under attack"
 * - [4] https://www.youtube.com/watch?v=8K-bkqKKf2A "Sumy under attack"
 * - [5] https://cloudfront-us-east-2.images.arcpublishing.com/reuters/K4MTMLEHTRKGFK3GSKAT4GR3NE.jpg "Irpin under attack"
 *
 * @immutable
 */
final class UTF8
{
    /**
     * The chars of "\\s" in "mb_ereg_replace()" (Oniguruma, UTF-8), as a PCRE char class: the default chars of
     * "UTF8::trim()", "UTF8::ltrim()" and "UTF8::rtrim()" (PCRE "\\s" with "/u" also matches U+180E).
     *
     * @var string
     */
    private const TRIM_WHITESPACE = '[\t-\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

    /**
     * "strtr()" with these does not depend on the locale, unlike "strtolower()" / "strtoupper()" before PHP 8.2.
     */
    private const ASCII_LOWER = 'abcdefghijklmnopqrstuvwxyz';

    private const ASCII_UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * The encodings with a fixed number of bytes: mbstring counts and cuts these bytes, also a byte order mark.
     *
     * @var array<string, int>
     */
    private const BYTES_PER_CHARACTER = [
        'UCS-2' => 2, 'UCS-2BE' => 2, 'UCS-2LE' => 2,
        'UCS-4' => 4, 'UCS-4BE' => 4, 'UCS-4LE' => 4,
        'UTF-32' => 4, 'UTF-32BE' => 4, 'UTF-32LE' => 4,
    ];

    /**
     * For UTF8::swapCase(): blocks and single characters with letters whose other case has another number of bytes
     * (e.g. "ı" -> "I", "ﬁ" -> "FI", "Ⱥ" -> "ⱥ") or that have both a lower- and an uppercase (the titlecase "ǅ").
     */
    private const SWAP_CASE_SPECIAL_REGEX = '/[\x{130}\x{131}\x{149}\x{17F}\x{19B}\x{1C4}-\x{1CC}\x{1F0}-\x{1F3}\x{23A}-\x{2AF}\x{390}\x{3B0}\x{587}'
        . '\x{1C80}-\x{1C8F}\x{1E9E}\x{1F50}-\x{1FFF}\x{2126}-\x{212B}\x{2C60}-\x{2C7F}\x{A78D}-\x{A7FF}\x{FB00}-\x{FB17}]/u';

    /**
     * See "haystack_with_complete_end()": since PHP 8.0, fixed in PHP 8.4.27 and 8.5.12 (https://github.com/php/php-src/issues/23106).
     */
    private const MB_STRPOS_READS_BEHIND_THE_END = \PHP_VERSION_ID >= 80000
        && (\PHP_VERSION_ID < 80427 || (\PHP_VERSION_ID >= 80500 && \PHP_VERSION_ID < 80512));

    /**
     * see "regex_class()"
     *
     * @var array{lower: string, upper: string, alpha: string}|null
     */
    private static $REGEX_CLASSES;

    /**
     * Bom => Byte-Length
     *
     * INFO: https://en.wikipedia.org/wiki/Byte_order_mark
     *
     * @var array<string, int>
     */
    private static $BOM = [
        "\xef\xbb\xbf"     => 3, // UTF-8 BOM
        'ï»¿'              => 6, // UTF-8 BOM as "WINDOWS-1252" (one char has [maybe] more then one byte ...)
        "\x00\x00\xfe\xff" => 4, // UTF-32 (BE) BOM
        '  þÿ'             => 6, // UTF-32 (BE) BOM as "WINDOWS-1252"
        "\xff\xfe\x00\x00" => 4, // UTF-32 (LE) BOM
        'ÿþ  '             => 6, // UTF-32 (LE) BOM as "WINDOWS-1252"
        "\xfe\xff"         => 2, // UTF-16 (BE) BOM
        'þÿ'               => 4, // UTF-16 (BE) BOM as "WINDOWS-1252"
        "\xff\xfe"         => 2, // UTF-16 (LE) BOM
        'ÿþ'               => 4, // UTF-16 (LE) BOM as "WINDOWS-1252"
    ];

    /**
     * Numeric code point => UTF-8 Character
     *
     * url: http://www.w3schools.com/charsets/ref_utf_punctuation.asp
     *
     * @var array<int, string>
     */
    private static $WHITESPACE = [
        // NULL Byte
        0 => "\x0",
        // Tab
        9 => "\x9",
        // New Line
        10 => "\xa",
        // Vertical Tab
        11 => "\xb",
        // Carriage Return
        13 => "\xd",
        // Ordinary Space
        32 => "\x20",
        // NO-BREAK SPACE
        160 => "\xc2\xa0",
        // OGHAM SPACE MARK
        5760 => "\xe1\x9a\x80",
        // MONGOLIAN VOWEL SEPARATOR
        6158 => "\xe1\xa0\x8e",
        // EN QUAD
        8192 => "\xe2\x80\x80",
        // EM QUAD
        8193 => "\xe2\x80\x81",
        // EN SPACE
        8194 => "\xe2\x80\x82",
        // EM SPACE
        8195 => "\xe2\x80\x83",
        // THREE-PER-EM SPACE
        8196 => "\xe2\x80\x84",
        // FOUR-PER-EM SPACE
        8197 => "\xe2\x80\x85",
        // SIX-PER-EM SPACE
        8198 => "\xe2\x80\x86",
        // FIGURE SPACE
        8199 => "\xe2\x80\x87",
        // PUNCTUATION SPACE
        8200 => "\xe2\x80\x88",
        // THIN SPACE
        8201 => "\xe2\x80\x89",
        // HAIR SPACE
        8202 => "\xe2\x80\x8a",
        // LINE SEPARATOR
        8232 => "\xe2\x80\xa8",
        // PARAGRAPH SEPARATOR
        8233 => "\xe2\x80\xa9",
        // NARROW NO-BREAK SPACE
        8239 => "\xe2\x80\xaf",
        // MEDIUM MATHEMATICAL SPACE
        8287 => "\xe2\x81\x9f",
        // HALFWIDTH HANGUL FILLER
        65440 => "\xef\xbe\xa0",
        // IDEOGRAPHIC SPACE
        12288 => "\xe3\x80\x80",
    ];

    /**
     * @var array<string, string>
     */
    private static $WHITESPACE_TABLE = [
        'SPACE'                     => "\x20",
        'NO-BREAK SPACE'            => "\xc2\xa0",
        'OGHAM SPACE MARK'          => "\xe1\x9a\x80",
        'EN QUAD'                   => "\xe2\x80\x80",
        'EM QUAD'                   => "\xe2\x80\x81",
        'EN SPACE'                  => "\xe2\x80\x82",
        'EM SPACE'                  => "\xe2\x80\x83",
        'THREE-PER-EM SPACE'        => "\xe2\x80\x84",
        'FOUR-PER-EM SPACE'         => "\xe2\x80\x85",
        'SIX-PER-EM SPACE'          => "\xe2\x80\x86",
        'FIGURE SPACE'              => "\xe2\x80\x87",
        'PUNCTUATION SPACE'         => "\xe2\x80\x88",
        'THIN SPACE'                => "\xe2\x80\x89",
        'HAIR SPACE'                => "\xe2\x80\x8a",
        'LINE SEPARATOR'            => "\xe2\x80\xa8",
        'PARAGRAPH SEPARATOR'       => "\xe2\x80\xa9",
        'ZERO WIDTH SPACE'          => "\xe2\x80\x8b",
        'NARROW NO-BREAK SPACE'     => "\xe2\x80\xaf",
        'MEDIUM MATHEMATICAL SPACE' => "\xe2\x81\x9f",
        'IDEOGRAPHIC SPACE'         => "\xe3\x80\x80",
        'HALFWIDTH HANGUL FILLER'   => "\xef\xbe\xa0",
    ];

    /**
     * @var array
     *
     * @phpstan-var array{upper: string[], lower: string[]}
     */
    private static $COMMON_CASE_FOLD = [
        'upper' => [
            'µ',
            'ſ',
            "\xCD\x85",
            'ς',
            'ẞ',
            "\xCF\x90",
            "\xCF\x91",
            "\xCF\x95",
            "\xCF\x96",
            "\xCF\xB0",
            "\xCF\xB1",
            "\xCF\xB5",
            "\xE1\xBA\x9B",
            "\xE1\xBE\xBE",
            "\u{1C80}",
            "\u{1C81}",
            "\u{1C82}",
            "\u{1C83}",
            "\u{1C84}",
            "\u{1C85}",
            "\u{1C86}",
            "\u{1C87}",
            "\u{1C88}",
        ],
        'lower' => [
            'μ',
            's',
            'ι',
            'σ',
            'ß',
            'β',
            'θ',
            'φ',
            'π',
            'κ',
            'ρ',
            'ε',
            "\xE1\xB9\xA1",
            'ι',
            'в',
            'д',
            'о',
            'с',
            'т',
            'т',
            'ъ',
            'ѣ',
            "\u{A64B}",
        ],
    ];

    /**
     * @var array
     *
     * @phpstan-var array<string, mixed>
     */
    private static $SUPPORT = [];

    /**
     * @var bool
     */
    private static $supportInfoTransliteratorListPending = false;

    /**
     * Whether intl's grapheme clusters keep emoji sequences together (null = not checked yet).
     *
     * @var bool|null
     */
    private static $INTL_GRAPHEME_KEEPS_EMOJI = null;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<string, string>|null
     */
    private static $BROKEN_UTF8_FIX;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<int, string>|null
     */
    private static $WIN1252_TO_UTF8;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<int ,string>|null
     */
    private static $INTL_TRANSLITERATOR_LIST;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<string>|null
     */
    private static $ENCODINGS;

    /**
     * The case mappings of Unicode 15.1 that "mb_strtolower()" / "mb_strtoupper()" lack here (an older mbstring or
     * symfony/polyfill-mbstring), and whether "mb_strtolower()" knows the Final Sigma rule.
     *
     * @var array{lower: array<string, string>, upper: array<string, string>, final_sigma: bool}|null
     */
    private static $CASE_SUPPLEMENT;

    /**
     * A cheap check whether UTF8::strtolower() has to add to "mb_strtolower()" here: a regex of the first bytes of
     * the missing mappings (and of Σ, without the Final Sigma rule in mbstring); '': nothing. Until the first string
     * with other characters than ASCII, it is not known what is missing.
     *
     * @var string
     */
    private static $CASE_LOWER_CHECK = '/[\x80-\xFF]/';

    /**
     * The same for UTF8::strtoupper() and "mb_strtoupper()".
     *
     * @var string
     */
    private static $CASE_UPPER_CHECK = '/[\x80-\xFF]/';

    /**
     * @var array{sigma: string, cased: string, ignorable: string}|null
     */
    private static $FINAL_SIGMA_REGEX;

    /**
     * Which strings "mb_convert_case()" does not titlecase like PHP >= 8.3 here: a regex (as for UTF8::strtolower());
     * '': none; null: not checked yet.
     *
     * @var string|null
     */
    private static $TITLECASE_CHECK;

    /**
     * What "mb_convert_case()" gets right for UTF8::titlecase() since PHP 7.3 (words and full mappings) and since
     * PHP 8.3 (the Final Sigma rule and the letters of Unicode 14).
     *
     * @var array<string, string>
     */
    private static $TITLECASE_PROBES = [
        "o'neill a,b ǆa ßa ﬃ ᾀ ა" => "O'neill A,B ǅa Ssa Ffi ᾈ ა",
        'ΑΣ ꟁa 𐖗a'                => 'Ας Ꟁa 𐕰a',
    ];

    /**
     * A word for UTF8::titlecase(): a cased letter, and the cased and case-ignorable characters after it; or an iota
     * subscript (U+0345) outside of a word.
     *
     * @var string|null
     */
    private static $TITLECASE_WORD_REGEX;

    /**
     * The titlecase mappings that differ from the uppercase ones ("data/case_title.php").
     *
     * @var array<string, string>
     */
    private static $CASE_TITLE = [];

    /**
     * @var string[]|null
     *
     * @phpstan-var array<string, string>|null
     */
    private static $EMOJI;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<string>|null
     */
    private static $EMOJI_VALUES_CACHE;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<string>|null
     */
    private static $EMOJI_KEYS_CACHE;

    /**
     * @var string[]|null
     *
     * @phpstan-var array<string>|null
     */
    private static $EMOJI_KEYS_REVERSIBLE_CACHE;

    /**
     * The strtr() maps of emoji_encode() / emoji_decode(), built on first use.
     *
     * @var array<string, array<string, string>>
     */
    private static $EMOJI_REPLACEMENTS_CACHE = [];

    /**
     * __construct()
     */
    public function __construct()
    {
    }

    /**
     * Return the character at the specified position: $str[1] like functionality.
     *
     * EXAMPLE: <code>UTF8::access('fòô', 1); // 'ò'</code>
     *
     * @param string $str      <p>A UTF-8 string.</p>
     * @param int    $pos      <p>The position of character to return.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>Single multi-byte character.</p>
     */
    public static function access(string $str, int $pos, string $encoding = 'UTF-8'): string
    {
        if ($str === '' || $pos < 0) {
            return '';
        }

        if ($encoding === 'UTF-8') {
            return (string) \mb_substr($str, $pos, 1, 'UTF-8');
        }

        return (string) self::substr($str, $pos, 1, $encoding);
    }

    /**
     * Prepends UTF-8 BOM character to the string and returns the whole string.
     *
     * INFO: If BOM already existed there, the Input string is returned.
     *
     * EXAMPLE: <code>UTF8::add_bom_to_string('fòô'); // "\xEF\xBB\xBF" . 'fòô'</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return non-empty-string
     *                           <p>The output string that contains BOM.</p>
     */
    public static function add_bom_to_string(string $str): string
    {
        if (!self::string_has_bom($str)) {
            $str = self::bom() . $str;
        }

        \assert($str !== '');

        return $str;
    }

    /**
     * Changes all keys in an array.
     *
     * @param array<string, mixed> $array    <p>The array to work on</p>
     * @param int                  $case     [optional] <p> Either <strong>CASE_UPPER</strong><br>
     *                                       or <strong>CASE_LOWER</strong> (default)</p>
     * @param string               $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string[]
     *                  <p>An array with its keys lower- or uppercased.</p>
     */
    public static function array_change_key_case(
        array $array,
        int $case = \CASE_LOWER,
        string $encoding = 'UTF-8'
    ): array {
        if (
            $case !== \CASE_LOWER
            &&
            $case !== \CASE_UPPER
        ) {
            $case = \CASE_LOWER;
        }

        $return = [];
        foreach ($array as $key => &$value) {
            $key = $case === \CASE_LOWER
                ? self::strtolower($key, $encoding)
                : self::strtoupper($key, $encoding);

            $return[$key] = $value;
        }

        return $return;
    }

    /**
     * Returns the substring between $start and $end, if found, or an empty
     * string. An optional offset may be supplied from which to begin the
     * search for the start string.
     *
     * @param string $str
     * @param string $start    <p>Delimiter marking the start of the substring.</p>
     * @param string $end      <p>Delimiter marking the end of the substring.</p>
     * @param int    $offset   [optional] <p>Index from which to begin the search. Default: 0</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function between(
        string $str,
        string $start,
        string $end,
        int $offset = 0,
        string $encoding = 'UTF-8'
    ): string {
        if (
            $encoding === 'UTF-8'
            &&
            (!self::MB_STRPOS_READS_BEHIND_THE_END || \mb_check_encoding($str, 'UTF-8'))
        ) {
            $start_position = \mb_strpos($str, $start, $offset, 'UTF-8');
            if ($start_position === false) {
                return '';
            }

            $substr_index = $start_position + (int) \mb_strlen($start, 'UTF-8');
            $end_position = \mb_strpos($str, $end, $substr_index, 'UTF-8');
            if (
                $end_position === false
                ||
                $end_position === $substr_index
            ) {
                return '';
            }

            return (string) \mb_substr($str, $substr_index, $end_position - $substr_index, 'UTF-8');
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        $start_position = self::strpos($str, $start, $offset, $encoding);
        if ($start_position === false) {
            return '';
        }

        $substr_index = $start_position + (int) self::strlen($start, $encoding);
        $end_position = self::strpos($str, $end, $substr_index, $encoding);
        if (
            $end_position === false
            ||
            $end_position === $substr_index
        ) {
            return '';
        }

        return (string) self::substr(
            $str,
            $substr_index,
            $end_position - $substr_index,
            $encoding
        );
    }

    /**
     * Convert binary into a string.
     *
     * @see UTF8::str_to_binary() Opposite operation
     *
     * EXAMPLE: <code>UTF8::binary_to_str('11110000100111111001100010000011'); // '😃'</code>
     *
     * @param string $bin 1|0
     *
     *
     * @return string
     */
    public static function binary_to_str($bin): string
    {
        if (!isset($bin[0])) {
            return '';
        }

        $convert = \base_convert($bin, 2, 16);
        if ($convert === '0') {
            return '';
        }

        return \pack('H*', $convert);
    }

    /**
     * Returns the UTF-8 Byte Order Mark Character.
     *
     * INFO: take a look at UTF8::$bom for e.g. UTF-16 and UTF-32 BOM values
     *
     * EXAMPLE: <code>UTF8::bom(); // "\xEF\xBB\xBF"</code>
     *
     *
     * @return non-empty-string
     *                           <p>UTF-8 Byte Order Mark.</p>
     */
    public static function bom(): string
    {
        return "\xef\xbb\xbf";
    }

    /**
     * @alias of UTF8::chr_map()
     *
     * @param callable(string): string $callback
     * @param string   $str
     *
     *
     * @return string[]
     *
     * @see   UTF8::chr_map()
     */
    public static function callback($callback, string $str): array
    {
        return self::chr_map($callback, $str);
    }

    /**
     * Returns the character at $index, with indexes starting at 0.
     *
     * @param string      $str        <p>The input string.</p>
     * @param int         $index      <p>Position of the character, a negative position counts from the end.</p>
     * @param string      $encoding   [optional] <p>Default is UTF-8</p>
     *
     *
     * @return string
     *                <p>The character at $index.</p>
     */
    public static function char_at(string $str, int $index, string $encoding = 'UTF-8'): string
    {
        if ($encoding === 'UTF-8') {
            return (string) \mb_substr($str, $index, 1, 'UTF-8');
        }

        return (string) self::substr($str, $index, 1, $encoding);
    }

    /**
     * Returns an array consisting of the characters in the string.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string[]
     *                  <p>An array of chars.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-list<string> : list<string>)
     */
    public static function chars(string $str, string $encoding = 'UTF-8'): array
    {
        return self::str_split($str, 1, false, true, $encoding);
    }

    /**
     * This method will auto-detect your server environment for UTF-8 support.
     *
     * @return true|null
     *
     * @internal <p>You don't need to run it manually, it will be triggered if it's needed.</p>
     */
    public static function checkForSupport()
    {
        if (!isset(self::$SUPPORT['already_checked_via_portable_utf8'])) {
            self::$SUPPORT['already_checked_via_portable_utf8'] = true;
            $autoEncodingChangeDisabled = Bootup::isAutoEncodingChangeDisabled();

            // http://php.net/manual/en/book.mbstring.php
            self::$SUPPORT['mbstring'] = self::mbstring_loaded();
            $mbstringInternalEncoding = null;
            if (\function_exists('mb_internal_encoding')) {
                $mbstringInternalEncodingTmp = \mb_internal_encoding();
                $mbstringInternalEncoding = $mbstringInternalEncodingTmp !== false ? $mbstringInternalEncodingTmp : null; // @phpstan-ignore notIdentical.alwaysTrue
            }

            // PHP 8.3+ has the Final Sigma rule and all case mappings of "data/case_supplement.php"
            if (self::$SUPPORT['mbstring'] === true && \PHP_VERSION_ID >= 80300) {
                self::$CASE_LOWER_CHECK = '';
                self::$CASE_UPPER_CHECK = '';
            }

            self::$SUPPORT['mbstring_func_overload'] = self::mbstring_overloaded();
            self::$SUPPORT['mbstring_regex'] = !Bootup::is_php('8.6')
                && \function_exists('mb_ereg_match');
            if (
                self::$SUPPORT['mbstring'] === true
                &&
                $autoEncodingChangeDisabled === false
            ) {
                \mb_internal_encoding('UTF-8');

                if (
                    self::$SUPPORT['mbstring_regex'] === true
                    &&
                    \function_exists('mb_regex_encoding')
                ) {
                    \mb_regex_encoding('UTF-8');
                }

                $mbstringInternalEncoding = 'UTF-8';
            }

            // http://php.net/manual/en/book.iconv.php
            self::$SUPPORT['iconv'] = self::iconv_loaded();

            // http://php.net/manual/en/book.intl.php
            self::$SUPPORT['intl'] = self::intl_loaded();

            // http://php.net/manual/en/class.intlchar.php
            self::$SUPPORT['intlChar'] = self::intlChar_loaded();

            // http://php.net/manual/en/book.ctype.php
            self::$SUPPORT['ctype'] = self::ctype_loaded();

            // http://php.net/manual/en/class.finfo.php
            self::$SUPPORT['finfo'] = self::finfo_loaded();

            // http://php.net/manual/en/book.json.php
            self::$SUPPORT['json'] = self::json_loaded();

            // http://php.net/manual/en/book.pcre.php
            self::$SUPPORT['pcre_utf8'] = self::pcre_utf8_support();

            self::$SUPPORT['symfony_polyfill_used'] = self::symfony_polyfill_used();
            if (
                self::$SUPPORT['symfony_polyfill_used'] === true
                &&
                $autoEncodingChangeDisabled === false
                &&
                \function_exists('mb_internal_encoding')
            ) {
                \mb_internal_encoding('UTF-8');
                $mbstringInternalEncoding = 'UTF-8';
            }

            self::$SUPPORT['mbstring_internal_encoding'] = $mbstringInternalEncoding;

            return true;
        }

        return null;
    }

    /**
     * Generates a UTF-8 encoded character from the given code point.
     *
     * @see UTF8::ord() Opposite operation
     *
     * EXAMPLE: <code>UTF8::chr(0x2603); // '☃'</code>
     *
     * @param int    $code_point <p>The code point for which to generate a character.</p>
     * @param string $encoding   [optional] <p>The encoding of the result. Default is UTF-8</p>
     *
     *
     * @return string|null
     *                     <p>The character, or null on failure: a code point below 0 or above U+10FFFF, or an unknown
     *                     encoding. A surrogate (U+D800 to U+DFFF) gives three bytes in UTF-8, like
     *                     "IntlChar::chr()", and null in another encoding.</p>
     */
    public static function chr($code_point, string $encoding = 'UTF-8')
    {
        if ($encoding !== 'UTF-8') {
            return self::chr_in_encoding($code_point, $encoding);
        }

        // computed, not cached: no difference in a typical request (see "voku/portable-utf8-benchmark")

        // no character below 0 and above U+10FFFF: "null" like "IntlChar::chr()"
        if (
            !\is_int($code_point) /* @phpstan-ignore-line | hack for bad inputs */
            ||
            $code_point < 0
            ||
            $code_point > 0x10FFFF
        ) {
            return null;
        }

        if ($code_point < 0x80) {
            return \chr($code_point);
        }

        if ($code_point < 0x800) {
            return \chr(0xC0 | ($code_point >> 6)) . \chr(0x80 | ($code_point & 0x3F));
        }

        if ($code_point < 0x10000) {
            return \chr(0xE0 | ($code_point >> 12)) .
                   \chr(0x80 | (($code_point >> 6) & 0x3F)) .
                   \chr(0x80 | ($code_point & 0x3F));
        }

        return \chr(0xF0 | ($code_point >> 18)) .
               \chr(0x80 | (($code_point >> 12) & 0x3F)) .
               \chr(0x80 | (($code_point >> 6) & 0x3F)) .
               \chr(0x80 | ($code_point & 0x3F));
    }

    /**
     * "UTF8::chr()" for an encoding other than UTF-8.
     *
     * @param int    $code_point
     * @param string $encoding
     *
     * @return string|null
     */
    private static function chr_in_encoding($code_point, string $encoding)
    {
        if ($encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding === 'UTF-8') {
                return self::chr($code_point);
            }
        }

        if (
            $encoding !== 'ISO-8859-1'
            &&
            $encoding !== 'WINDOWS-1252'
            &&
            self::$SUPPORT['mbstring'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::chr() without mbstring cannot handle "' . $encoding . '" encoding', \E_USER_WARNING);
        }

        $chr = self::chr($code_point);

        if ($chr === null || ($code_point >= 0xD800 && $code_point <= 0xDFFF)) {
            return null; // no character, also a surrogate
        }

        return self::convert_chr($chr, 'UTF-8', $encoding);
    }

    /**
     * Converts a character from one known encoding to another: without the detection of "UTF8::encode()", which costs
     * about 100 times as much as the conversion, and the same on PHP 7 and 8 for an unknown encoding.
     *
     * @param string $chr
     * @param string $from
     * @param string $to
     *
     * @return string|null "?" for a character that the encoding does not have, null for an unknown encoding
     */
    private static function convert_chr(string $chr, string $from, string $to)
    {
        if (\in_array($from === 'UTF-8' ? $to : $from, ['ISO-8859-1', 'HTML-ENTITIES', 'JSON', 'BASE64'], true)) {
            return self::encode($to, $chr, false, $from);
        }

        return self::convert_mbstring($chr, $from, $to) ?? self::convert_chr_iconv($chr, $from, $to);
    }

    /**
     * "mb_convert_encoding()", the same on PHP 7 and 8 for an unknown encoding.
     *
     * @param string $str
     * @param string $from
     * @param string $to
     *
     * @return string|null null without mbstring and for an encoding that it does not know: maybe iconv knows it
     */
    private static function convert_mbstring(string $str, string $from, string $to)
    {
        if (self::$SUPPORT['mbstring'] !== true) {
            return null;
        }

        if (\PHP_VERSION_ID >= 80000 && $from !== 'HTML' && $to !== 'HTML') {
            try {
                return (string) \mb_convert_encoding($str, $to, $from);
            } catch (\ValueError $exception) {
                return null;
            }
        }

        // an unknown encoding gives a warning, and "HTML" is deprecated since PHP 8.2: with "@", the error handler of the
        // application would still get it
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            // for an unknown "$from", PHP 7 would convert from the internal encoding
            $return = \mb_check_encoding('', $from) ? \mb_convert_encoding($str, $to, $from) : false;
        } finally {
            \restore_error_handler();
        }

        return \is_string($return) ? $return : null;
    }

    /**
     * Converts a string from or to UTF-8, for the methods that need UTF-8 internally.
     *
     * - ASCII is UTF-8, so nothing is converted, e.g. "…" as the default of $str_add_on; an invalid byte becomes a
     *   character for private use, from U+10FF80 to U+10FFFF. If the text has such a character, it becomes one from
     *   U+DFF80 to U+DFFFF, which Unicode does not assign; if it has one of these, its bytes become four characters.
     * - HTML-ENTITIES: the entity of an ASCII character, e.g. "&lt;", never becomes this character, but a placeholder:
     *   one character for private use, so it counts as one like in mbstring, and it is no letter and has no other case.
     *   Other bytes are UTF-8, or ISO-8859-1 as in mbstring.
     *
     * @param string $str
     * @param string $from
     * @param string $to
     *
     * @return string "?" for a character that $to does not have, "\u{FFFD}" for bytes that $from does not define
     */
    private static function convert_string(string $str, string $from, string $to): string
    {
        // other names that "normalize_encoding()" leaves as they are
        $names = ['US-ASCII' => 'ASCII', '7BIT' => 'ASCII', 'HTML' => 'HTML-ENTITIES'];
        $from = $names[$from] ?? $from;
        $to = $names[$to] ?? $to;

        if ($str === '' || $from === $to) {
            return $str;
        }

        if ($to === 'ASCII') {
            return (string) \preg_replace_callback(
                '/(\xF4\x8F|\xF3\x9F)([\xBE\xBF])([\x80-\xBF])/',
                static function (array $match): string {
                    return $match[1] === "\xF3\x9F"
                        ? "\xF4\x8F" . $match[2] . $match[3]
                        : \chr($match[2] === "\xBE" ? \ord($match[3]) : \ord($match[3]) + 0x40);
                },
                $str
            );
        }

        if ($from === 'ASCII') {
            if (\preg_match('/[\x80-\xFF]/', $str) === 0) {
                return $str;
            }

            $str = (string) \preg_replace_callback(
                '/(\xF4\x8F|\xF3\x9F)([\xBE\xBF][\x80-\xBF])/',
                static function (array $match): string {
                    return $match[1] === "\xF4\x8F"
                        ? "\xF3\x9F" . $match[2]
                        : \implode('', \array_map([self::class, 'invalid_bytes_as_characters'], \str_split($match[0])));
                },
                $str
            );

            if (\preg_match('//u', $str) === 1) {
                return $str;
            }
            self::reset_preg_last_error();

            return self::invalid_bytes_as_characters($str);
        }

        if ($from === 'HTML-ENTITIES') {
            if (\preg_match('//u', $str) !== 1) {
                self::reset_preg_last_error();
                $str = self::convert_string($str, 'ISO-8859-1', 'UTF-8');
            }

            return (string) \preg_replace_callback(
                '/&(?!apos;)(?:#([0-9]+)|#[xX]([0-9a-fA-F]+)|[a-zA-Z][a-zA-Z0-9]*);/', // mbstring does not know "&apos;"
                static function (array $match): string {
                    // XHTML allows "&#128;" to "&#159;", too
                    $chr = \html_entity_decode($match[0], \ENT_QUOTES | \ENT_XHTML, 'UTF-8');
                    if ($chr === $match[0] && isset($match[1])) { // but not e.g. "&#1;"
                        $code_point = isset($match[2]) ? \hexdec($match[2]) : (float) $match[1];
                        if ($code_point >= 0xD800 && $code_point <= 0xDFFF) {
                            $chr = "\u{FFFD}";
                        } elseif ($code_point <= 0x10FFFF) {
                            $chr = (string) self::chr((int) $code_point);
                        }
                    }

                    return isset($chr[1]) ? $chr : (string) self::chr(0x10FF00 + \ord($chr));
                },
                $str
            );
        }

        if ($to === 'HTML-ENTITIES') {
            // "&uuml;" and the like for the characters that have a name, "&#27721;" for the others
            return self::html_encode(
                (string) \preg_replace_callback(
                    '/[^\x00-\x7F]/u',
                    static function (array $match): string {
                        $code_point = self::ord($match[0]) - 0x10FF00;
                        if ($code_point < 0 || $code_point > 0x7F) {
                            return \htmlentities($match[0], \ENT_NOQUOTES | \ENT_HTML401, 'UTF-8');
                        }

                        // the entity of an ASCII character, see above
                        $chr = \chr($code_point);
                        $entity = \htmlspecialchars($chr, \ENT_COMPAT | \ENT_HTML401, 'UTF-8');

                        return $entity === $chr ? '&#' . $code_point . ';' : $entity;
                    },
                    $str
                ),
                true
            );
        }

        if ($to === 'UTF-8' && self::$SUPPORT['mbstring'] === true) {
            // bytes that $from does not define are no "?" of the text
            $substitute_character = \mb_substitute_character();
            $last_substitute_character = \is_string($substitute_character) ? self::last_substitute_character() : null;
            \mb_substitute_character(0xFFFD);
            $return = self::convert_mbstring($str, $from, $to);
            if ($last_substitute_character !== null) {
                \mb_substitute_character($last_substitute_character);
            }
            \mb_substitute_character($substitute_character);
        } else {
            $return = self::convert_mbstring($str, $from, $to);
        }
        if ($return !== null) {
            // UCS-2 and UCS-4: mbstring makes invalid UTF-8 of a surrogate
            return $to === 'UTF-8' && \strpos($from, 'UCS') === 0
                ? (string) \preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', "\u{FFFD}", $return)
                : $return;
        }

        // big-endian, or what the byte order mark says, as in mbstring: iconv takes the byte order of the machine
        $marks = ['UTF-16' => "\xFE\xFF", 'UCS-2' => "\xFE\xFF", 'UTF-32' => "\0\0\xFE\xFF", 'UCS-4' => "\0\0\xFE\xFF"];
        if (isset($marks[$to])) {
            $to .= 'BE';
        } elseif (isset($marks[$from])) {
            $mark = $marks[$from];
            $start = (string) \substr($str, 0, \strlen($mark));
            $from .= $start === \strrev($mark) ? 'LE' : 'BE';
            if ($start === $mark || $start === \strrev($mark)) {
                $str = (string) \substr($str, \strlen($mark));
            }
        }

        // the same, but iconv makes invalid UTF-8 of a value above U+10FFFF in UCS-4
        $from = \str_replace('UCS-4', 'UTF-32', $from);

        /** @noinspection PhpUsageOfSilenceOperatorInspection */
        // skipcq: PHP-W1078 - a notice for an unknown encoding (PHP 8: a warning) or character, "false" is handled below
        $return = @\iconv($from, $to, $str);
        if ($return !== false) {
            return $return;
        }

        // the bytes of the shortest character
        $unit = \preg_match('/^(?:UTF-|UCS-)(16|32|2|4)/', $from, $match) === 1 ? ['16' => 2, '2' => 2, '32' => 4, '4' => 4][$match[1]] : 1;

        /** @noinspection PhpUsageOfSilenceOperatorInspection */
        // skipcq: PHP-W1078 - the same for an unknown encoding (the polyfill of iconv accepts every encoding for '')
        if (@\iconv($from, $to, $unit === 1 ? 'a' : "\0\0\0\0") === false) {
            // an unknown encoding, e.g. "utf8mb4": valid UTF-8 stays as it is
            if (\preg_match('//u', $str) === 1) {
                return $str;
            }
            self::reset_preg_last_error();

            if (self::$SUPPORT['mbstring'] === false) {
                /**
                 * @psalm-suppress ImpureFunctionCall - this is only a warning
                 */
                \trigger_error('UTF8 without mbstring cannot handle "' . $from . '" encoding', \E_USER_WARNING);

                return $str;
            }

            // otherwise an exception on PHP 8, and a warning on PHP 7
            $return = \mb_convert_encoding($str, $to, $from);

            /* @phpstan-ignore-next-line | "false" is possible on PHP 7 */
            return \is_string($return) ? $return : $str;
        }

        // iconv fails for the whole string if one of the characters is invalid or has no counterpart
        $return = '';
        if ($from === 'UTF-8') {
            foreach (self::str_split($str) as $chr) {
                $return .= self::convert_chr_iconv($chr, $from, $to);
            }

            return $return;
        }

        // these encodings have only 7-bit bytes, and an escape sequence is for all characters after it
        if (\preg_match('/^(?:UTF-7|ISO-2022-|HZ)/', $from) === 1) {
            /** @noinspection PhpUsageOfSilenceOperatorInspection */
            // skipcq: PHP-W1078 - the same for the whole string
            $return_tmp = @\iconv($from, $to, (string) \preg_replace('/[\x80-\xFF]/', '?', $str));
            if ($return_tmp !== false) {
                return $return_tmp;
            }
        }

        // the shortest sequence of bytes that is a character, otherwise one byte (UTF-16: two, UTF-32: four) is invalid
        for ($i = 0, $length = \strlen($str); $i < $length; $i += $bytes) {
            for ($bytes = $unit; $bytes <= 4; $bytes += $unit) {
                // skipcq: PHP-W1078 - the same for a character
                $chr = @\iconv($from, $to, \substr($str, $i, $bytes));
                if ($chr !== false) {
                    $return .= $chr;

                    continue 2;
                }
            }
            $return .= "\u{FFFD}";
            $bytes = $unit;
        }

        return $return;
    }

    /**
     * The result of a method that worked in UTF-8, in the encoding of the input.
     *
     * A letter whose other case the encoding does not have stays as it is, e.g. "ÿ" and "µ" in ISO-8859-1.
     *
     * @param string $result     the result in UTF-8
     * @param string $encoding
     * @param string $input      the input in $encoding
     * @param string $input_utf8 the input in UTF-8
     *
     * @return string
     */
    private static function result_in_encoding(string $result, string $encoding, string $input, string $input_utf8): string
    {
        // nothing changed: bytes that $encoding does not have stay, too
        if ($result === $input_utf8) {
            return $input;
        }

        if (\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
            return self::convert_string($result, 'UTF-8', $encoding);
        }

        $return = self::convert_string($result, 'UTF-8', $encoding);
        if (self::convert_string($return, $encoding, 'UTF-8') === $result) {
            return $return;
        }

        // the first form of the letter that $encoding has
        $replace = [];
        \preg_match_all('/[^\x00-\x7F]\p{M}*|[a-z]\p{M}+/iu', $result, $matches);
        foreach (\array_unique($matches[0]) as $char) {
            // $encoding has it: the normalization below would change e.g. "\u{2126}" and compatibility ideographs
            if (self::convert_string(self::convert_string($char, 'UTF-8', $encoding), $encoding, 'UTF-8') === $char) {
                continue;
            }

            $upper = self::strtoupper($char);
            $candidates = [
                $char,
                // "İ", "ı" (Turkish), "Μ" and "μ" for "µ"; "i̇" and with an accent e.g. "i̇́" (Lithuanian) without the dot
                ["\u{0130}" => 'i', "\u{0131}" => 'I', "\u{039C}" => "\u{00B5}", "\u{03BC}" => "\u{00B5}"][$char]
                    ?? (string) \preg_replace('/(?<=[ijį])\x{307}+/iu', '', $char),
                self::strtolower($char),
                self::strtolower($upper),
                $upper,
            ];
            foreach ($candidates as $candidate) {
                $candidate = (string) \Normalizer::normalize($candidate, \Normalizer::NFC);
                if (self::convert_string(self::convert_string($candidate, 'UTF-8', $encoding), $encoding, 'UTF-8') === $candidate) {
                    $replace[$char] = $candidate;

                    break;
                }
            }
        }

        // otherwise the letter of the input, e.g. "\u{212B}" in SJIS, which has neither "å" nor "Å" (U+00C5)
        \preg_match_all('/[^\x00-\x7F]/u', $input_utf8, $matches);
        foreach (\array_unique($matches[0]) as $char) {
            $lower = self::strtolower($char);
            foreach ([$lower, self::strtoupper($char), self::strtoupper($lower), self::strtocasefold($char)] as $form) {
                if (self::convert_string(self::convert_string($form, 'UTF-8', $encoding), $encoding, 'UTF-8') !== $form) {
                    $replace += [$form => $char];
                }
            }
        }

        $result = \strtr($result, $replace);

        return $result === $input_utf8 ? $input : self::convert_string($result, 'UTF-8', $encoding);
    }

    /**
     * The parts of a string that a method split in UTF-8, in the encoding of the input.
     *
     * @param string[] $parts      the parts in UTF-8
     * @param string   $encoding
     * @param string   $input      the input in $encoding
     * @param string   $input_utf8 the input in UTF-8
     *
     * @return string[]
     *
     * @phpstan-param list<string> $parts
     * @phpstan-return list<string>
     */
    private static function parts_in_encoding(array $parts, string $encoding, string $input, string $input_utf8): array
    {
        // the same bytes in both encodings, e.g. only ASCII characters
        if ($input === $input_utf8) {
            return $parts;
        }

        // nothing was split (other parts are empty): bytes that $encoding does not define stay, too
        if (\in_array($input_utf8, $parts, true)) {
            return \str_replace($input_utf8, $input, $parts);
        }

        // A part has only characters of the input, so "result_in_encoding()" with its search for the other case is not
        // needed. In one call, if mbstring knows the encoding.
        if (
            \PHP_VERSION_ID >= 70200
            &&
            !\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT', 'HTML', 'HTML-ENTITIES'], true)
            &&
            self::convert_mbstring('', $encoding, 'UTF-8') !== null
        ) {
            $return = \mb_convert_encoding($parts, $encoding, 'UTF-8');
            if ($return !== false) {
                return $return;
            }
        }

        $return = [];
        $converted = [];
        foreach ($parts as $part) {
            $return[] = $converted[$part] = $converted[$part] ?? self::convert_string($part, 'UTF-8', $encoding);
        }

        return $return;
    }

    /**
     * $str_add_on in the encoding of the string: the default "…" is UTF-8 (and stays, if $encoding does not have it).
     *
     * @param string $str_add_on
     * @param string $encoding
     *
     * @return string
     */
    private static function add_on_in_encoding(string $str_add_on, string $encoding): string
    {
        if ($str_add_on !== '…') {
            return $str_add_on;
        }

        $return = self::convert_string('…', 'UTF-8', $encoding);

        return self::convert_string($return, $encoding, 'UTF-8') === '…' ? $return : $str_add_on;
    }

    /**
     * "convert_chr()" with iconv.
     *
     * @param string $chr
     * @param string $from
     * @param string $to
     *
     * @return string|null
     */
    private static function convert_chr_iconv(string $chr, string $from, string $to)
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            $return = \iconv($from, $to, $chr);
            if ($return === false) {
                $return = \iconv($from, $to, '?');
            }
        } finally {
            \restore_error_handler();
        }

        return $return === false ? null : $return;
    }

    /**
     * The character of a code point in the charset of a search (an integer needle of "strpos()", "strrpos()" and
     * "strripos()"), or null if the code point has no character there.
     *
     * @param int    $code_point
     * @param string $encoding
     *
     * @return string|null
     */
    private static function code_point_needle(int $code_point, string $encoding)
    {
        $utf8 = self::chr($code_point);

        if ($utf8 !== null && $encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($utf8 === null || $encoding === 'UTF-8') {
            return $utf8;
        }

        if (self::$SUPPORT['mbstring'] === false) {
            $chr = self::convert_string($utf8, 'UTF-8', $encoding);

            return self::convert_string($chr, $encoding, 'UTF-8') === $utf8 ? $chr : null;
        }

        $chr = (string) \mb_convert_encoding($utf8, $encoding, 'UTF-8');

        // a code point without a character in $encoding does not come back (but the substitute character, or nothing)
        return (string) \mb_convert_encoding($chr, 'UTF-8', $encoding) === $utf8 ? $chr : null;
    }

    /**
     * Applies callback to all characters of a string.
     *
     * EXAMPLE: <code>UTF8::chr_map([UTF8::class, 'strtolower'], 'Κόσμε'); // ['κ','ό', 'σ', 'μ', 'ε']</code>
     *
     * @param callable(string): string $callback <p>The callback function.</p>
     * @param string   $str      <p>UTF-8 string to run callback on.</p>
     *
     *
     * @return string[]
     *                  <p>The outcome of the callback, as array.</p>
     */
    public static function chr_map($callback, string $str): array
    {
        return \array_map(
            $callback,
            self::str_split($str)
        );
    }

    /**
     * Generates an array of byte length of each character of a Unicode string.
     *
     * 1 byte => U+0000  - U+007F
     * 2 byte => U+0080  - U+07FF
     * 3 byte => U+0800  - U+FFFF
     * 4 byte => U+10000 - U+10FFFF
     *
     * EXAMPLE: <code>UTF8::chr_size_list('中文空白-test'); // [3, 3, 3, 3, 1, 1, 1, 1, 1]</code>
     *
     * @param string $str <p>The original unicode string.</p>
     *
     *
     * @return int[]
     *               <p>An array of byte lengths of each character.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-list<1|2|3|4> : list<1|2|3|4>)
     */
    public static function chr_size_list(string $str): array
    {
        if ($str === '') {
            return [];
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            /* @phpstan-ignore-next-line | str_split only give one char, so that we only got int<1,4> */
            return \array_map(
                static function (string $data): int {
                    // "mb_" is available if overload is used, so use it ...
                    return \mb_strlen($data, 'CP850'); // 8-BIT
                },
                self::str_split($str)
            );
        }

        /* @phpstan-ignore-next-line | str_split only give one char, so that we only got int<1,4> */
        return \array_map('\strlen', self::str_split($str));
    }

    /**
     * Get a decimal code representation of a specific character.
     *
     * @see UTF8::decimal_to_chr() Opposite operation
     *
     * EXAMPLE: <code>UTF8::chr_to_decimal('§'); // 167</code>
     *
     * @param string $char <p>The input character.</p>
     *
     *
     * @return int
     *             <p>The same as "UTF8::ord()".</p>
     */
    public static function chr_to_decimal(string $char): int
    {
        return self::ord($char);
    }

    /**
     * Get hexadecimal code point (U+xxxx) of a UTF-8 encoded character.
     *
     * @see UTF8::hex_to_chr() Opposite operation
     *
     * EXAMPLE: <code>UTF8::chr_to_hex('§'); // U+00a7</code>
     *
     * @param int|string $char   <p>The input character</p>
     * @param string     $prefix [optional]
     *
     *
     * @return string
     *                <p>The code point encoded as U+xxxx.</p>
     */
    public static function chr_to_hex($char, string $prefix = 'U+'): string
    {
        if ($char === '') {
            return '';
        }

        if ($char === '&#0;') {
            $char = '';
        }

        return self::int_to_hex(self::ord((string) $char), $prefix);
    }

    /**
     * Splits a string into smaller chunks and multiple lines, using the specified line ending character.
     *
     * EXAMPLE: <code>UTF8::chunk_split('ABC-ÖÄÜ-中文空白-κόσμε', 3); // "ABC\r\n-ÖÄ\r\nÜ-中\r\n文空白\r\n-κό\r\nσμε"</code>
     *
     * @param string      $str          <p>The original string to be split.</p>
     * @param int<1, max> $chunk_length [optional] <p>The maximum character length of a chunk.</p>
     * @param string      $end          [optional] <p>The character(s) to be inserted at the end of each chunk.</p>
     *
     *
     * @return string
     *                <p>The chunked string.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function chunk_split(string $str, int $chunk_length = 76, string $end = "\r\n"): string
    {
        return \implode($end, self::str_split($str, $chunk_length));
    }

    /**
     * Accepts a string and removes all non-UTF-8 characters from it + extras if needed.
     *
     * EXAMPLE: <code>UTF8::clean("\xEF\xBB\xBF„Abcdef\xc2\xa0\x20…” — 😃 - DÃ¼sseldorf", true, true); // '„Abcdef  …” — 😃 - DÃ¼sseldorf'</code>
     *
     * @param string $str                                     <p>The string to be sanitized.</p>
     * @param bool   $remove_bom                              [optional] <p>Set to true, if you need to remove
     *                                                        UTF-BOM.</p>
     * @param bool   $normalize_whitespace                    [optional] <p>Set to true, if you need to normalize the
     *                                                        whitespace.</p>
     * @param bool   $normalize_msword                        [optional] <p>Set to true, if you need to normalize MS
     *                                                        Word chars e.g.: "…"
     *                                                        => "..."</p>
     * @param bool   $keep_non_breaking_space                 [optional] <p>Set to true, to keep non-breaking-spaces,
     *                                                        in
     *                                                        combination with
     *                                                        $normalize_whitespace</p>
     * @param bool   $replace_diamond_question_mark           [optional] <p>Set to true, if you need to remove diamond
     *                                                        question mark e.g.: "�"</p>
     * @param bool   $remove_invisible_characters             [optional] <p>Set to false, if you not want to remove
     *                                                        invisible characters e.g.: "\0"</p>
     * @param bool   $remove_invisible_characters_url_encoded [optional] <p>Set to true, if you not want to remove
     *                                                        invisible url encoded characters e.g.: "%0B"<br> WARNING:
     *                                                        maybe contains false-positives e.g. aa%0Baa -> aaaa.
     *                                                        </p>
     *
     *
     * @return string
     *                <p>An clean UTF-8 encoded string.</p>
     */
    public static function clean(
        string $str,
        bool $remove_bom = false,
        bool $normalize_whitespace = false,
        bool $normalize_msword = false,
        bool $keep_non_breaking_space = false,
        bool $replace_diamond_question_mark = false,
        bool $remove_invisible_characters = true,
        bool $remove_invisible_characters_url_encoded = false
    ): string {
        // INFO: every byte that is not part of a valid UTF-8 sequence is removed, also overlong forms (e.g. "\xC0\xBC"
        //       for "<"), UTF-16 surrogates ("\xED\xA0\x80") and code points above U+10FFFF (before, the regex
        //       accepted any lead byte with the right number of continuation bytes, so these were kept); valid UTF-8
        //       is checked once and not copied, and a PCRE failure is handled byte by byte
        $str = self::scrub_utf8($str, '');

        if ($replace_diamond_question_mark) {
            $str = self::replace_diamond_question_mark($str);
        }

        if ($remove_invisible_characters) {
            $str_tmp = self::remove_invisible_characters($str, $remove_invisible_characters_url_encoded);
            // INFO: "ASCII::remove_invisible_characters()" returns "" if PCRE fails: keep the (valid UTF-8) text then
            if ($str_tmp !== '' || \preg_last_error() === \PREG_NO_ERROR) {
                $str = $str_tmp;
            }
        }

        if ($normalize_whitespace) {
            $str = self::normalize_whitespace($str, $keep_non_breaking_space);
        }

        if ($normalize_msword) {
            $str = self::normalize_msword($str);
        }

        if ($remove_bom) {
            $str = self::remove_bom($str);
        }

        return $str;
    }

    /**
     * With an offset, "mb_strpos()" and "mb_strrpos()" skip as many bytes as the first byte of a character says. If the
     * last character is not complete, some versions of PHP read the memory behind the string: a random position, or PHP
     * crashes. So put some bytes there that $needle does not have.
     *
     * @param string $haystack
     * @param string $needle
     * @param int    $offset   <p>A negative offset is counted from the new end afterwards.</p>
     *
     * @return string
     */
    private static function haystack_with_complete_end(string $haystack, string $needle, int &$offset): string
    {
        if (
            \mb_check_encoding($haystack, 'UTF-8')
            ||
            // not contained in the string: still an error
            $offset > (int) \preg_match_all('/[\xC2-\xDF].?|[\xE0-\xEF].{0,2}|[\xF0-\xF4].{0,3}|./s', $haystack)
        ) {
            return $haystack;
        }

        if ($offset < 0) {
            $offset -= 3;
        }

        return $haystack . \str_repeat(\substr((string) \count_chars($needle, 4), 0, 1), 3);
    }

    /**
     * "$clean_utf8" of the search methods: removes invalid UTF-8 (and e.g. NUL) from $haystack and $needle, because
     * "mb_strpos()" and "iconv_strpos()" return wrong positions if invalid characters come before the needle.
     *
     * @param string $haystack
     * @param string $needle
     *
     * @return bool
     *              <p>false if clean() removed the whole needle: it is not found then (and not searched as "", which
     *              is found everywhere)</p>
     */
    private static function clean_haystack_and_needle(string &$haystack, string &$needle): bool
    {
        $haystack = self::clean($haystack);

        if ($needle === '') {
            return true;
        }

        $needle = self::clean($needle);

        return $needle !== '';
    }

    /**
     * Clean-up a string and show only printable UTF-8 chars at the end  + fix UTF-8 encoding.
     *
     * EXAMPLE: <code>UTF8::cleanup("\xEF\xBB\xBF„Abcdef\xc2\xa0\x20…” — 😃 - DÃ¼sseldorf"); // '„Abcdef  …” — 😃 - Düsseldorf'</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return string
     */
    public static function cleanup($str): string
    {
        // init
        $str = (string) $str;

        if ($str === '') {
            return '';
        }

        // fixed ISO <-> UTF-8 Errors
        $str = self::fix_simple_utf8($str);

        // remove all none UTF-8 symbols
        // && remove diamond question mark (�)
        // && remove remove invisible characters (e.g. "\0")
        // && remove BOM
        // && normalize whitespace chars (but keep non-breaking-spaces)
        return self::clean(
            $str,
            true,
            true,
            false,
            true,
            true
        );
    }

    /**
     * Accepts a string or an array of chars and returns an array of Unicode code points.
     *
     * @see UTF8::string() Opposite operation
     *
     * EXAMPLE: <code>
     * UTF8::codepoints('κöñ'); // array(954, 246, 241)
     * // ... OR ...
     * UTF8::codepoints('κöñ', true); // array('U+03ba', 'U+00f6', 'U+00f1')
     * </code>
     *
     * @param string|string[] $arg         <p>A UTF-8 encoded string or an array of such chars.</p>
     * @param bool            $use_u_style <p>If True, will return code points in U+xxxx format,
     *                                     default, code points will be returned as integers.</p>
     *
     *
     * @return int[]|string[]
     *                        <p>
     *                        The array of code points:<br>
     *                        int[] for $u_style === false<br>
     *                        string[] for $u_style === true<br>
     *                        </p>
     *
     * @template T as string|string[]
     * @phpstan-param T $arg
     * @phpstan-return (T is non-empty-string ? ($use_u_style is true ? non-empty-list<string> : non-empty-list<int>) : ($use_u_style is true ? list<string> : list<int>))
     */
    public static function codepoints($arg, bool $use_u_style = false): array
    {
        if (\is_string($arg)) {
            if ($arg === '') {
                return [];
            }

            // valid UTF-8: all at once, "unpack()" gives only false if the format string contains errors
            $code_points = null;
            if (\preg_match('/[\x80-\xFF]/', $arg) === 0) {
                /** @var list<int> $code_points */
                $code_points = \array_values((array) \unpack('C*', $arg));
            } elseif (self::$SUPPORT['mbstring'] === true && \preg_match('//u', $arg) === 1) {
                /** @var list<int> $code_points */
                $code_points = \array_values((array) \unpack('N*', (string) \mb_convert_encoding($arg, 'UTF-32BE', 'UTF-8')));
            }
            if ($code_points !== null) {
                return $use_u_style ? \array_map([self::class, 'int_to_hex'], $code_points) : $code_points;
            }

            $arg = self::str_split($arg);
        }

        /**
         * @psalm-suppress DocblockTypeContradiction
         * @phpstan-ignore-next-line hack for bad inputs
         */
        if (!\is_array($arg)) {
            return [];
        }

        if ($arg === []) {
            return [];
        }

        $arg = \array_map(
            [
                self::class,
                'ord',
            ],
            $arg
        );

        if ($use_u_style) {
            $arg = \array_map(
                [
                    self::class,
                    'int_to_hex',
                ],
                $arg
            );
        }

        /* @phpstan-ignore-next-line | FP? */
        return $arg;
    }

    /**
     * Trims the string and replaces consecutive whitespace characters with a
     * single space. This includes tabs and newline characters, as well as
     * multibyte whitespace such as the thin space and ideographic space.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string
     *                <p>A string with trimmed $str and condensed whitespace.</p>
     */
    public static function collapse_whitespace(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::collapse_whitespace($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return \trim(self::mb_ereg_replace_utf8('[[:space:]]+', ' ', $str));
        }

        return \trim(self::regex_replace($str, self::TRIM_WHITESPACE . '+', ' '));
    }

    /**
     * Returns count of characters used in a string.
     *
     * EXAMPLE: <code>UTF8::count_chars('κaκbκc'); // array('κ' => 3, 'a' => 1, 'b' => 1, 'c' => 1)</code>
     *
     * @param string $str                     <p>The input string.</p>
     * @param bool   $clean_utf8              [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param bool   $try_to_use_mb_functions [optional] <p>Set to false, if you don't want to use
     *
     *
     * @return int[]
     *               <p>An associative array of Character as keys and
     *               their count as values.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-array<string, int> : array<string, int>)
     */
    public static function count_chars(
        string $str,
        bool $clean_utf8 = false,
        bool $try_to_use_mb_functions = true
    ): array {
        return \array_count_values(
            self::str_split(
                $str,
                1,
                $clean_utf8,
                $try_to_use_mb_functions
            )
        );
    }

    /**
     * Create a valid CSS identifier for e.g. "class"- or "id"-attributes.
     *
     * EXAMPLE: <code>UTF8::css_identifier('123foo/bar!!!'); // _23foo-bar</code>
     *
     * copy&paste from https://github.com/drupal/core/blob/8.8.x/lib/Drupal/Component/Utility/Html.php#L95
     *
     * @param string   $str        <p>INFO: if no identifier is given e.g. " " or "", we will create a unique string automatically</p>
     * @param string[] $filter
     * @param bool     $strip_tags
     * @param bool     $strtolower
     *
     *
     * @return string
     *
     * @phpstan-param array<string,string> $filter
     */
    public static function css_identifier(
        string $str = '',
        array $filter = [
            ' ' => '-',
            '/' => '-',
            '[' => '',
            ']' => '',
        ],
        bool $strip_tags = false,
        bool $strtolower = true
    ): string {
        // We could also use strtr() here but its much slower than str_replace(). In
        // order to keep '__' to stay '__' we first replace it with a different
        // placeholder after checking that it is not defined as a filter.
        $double_underscore_replacements = 0;

        $str = \trim($str);
        if ($str) {
            $str = self::clean($str, true);
        }

        if ($strip_tags) {
            $str = \strip_tags($str);
        }

        $str = \trim($str);
        // fallback (1)
        if ($str === '') {
            $str = \uniqid('auto-generated-css-class', true);
        }

        if ($strtolower) {
            $str = \strtolower($str);
        }

        if (!isset($filter['__'])) {
            $str = \str_replace('__', '##', $str, $double_underscore_replacements);
        }

        $str = \str_replace(\array_keys($filter), \array_values($filter), $str);
        // Replace temporary placeholder '##' with '__' only if the original
        // $identifier contained '__'.
        if ($double_underscore_replacements > 0) {
            $str = \str_replace('##', '__', $str);
        }

        // Valid characters in a CSS identifier are:
        // - the hyphen (U+002D)
        // - a-z (U+0030 - U+0039)
        // - A-Z (U+0041 - U+005A)
        // - the underscore (U+005F)
        // - 0-9 (U+0061 - U+007A)
        // - ISO 10646 characters U+00A1 and higher
        // We strip out any character not in the above list.
        $str = (string) \preg_replace('/[^\x{002D}\x{0030}-\x{0039}\x{0041}-\x{005A}\x{005F}\x{0061}-\x{007A}\x{00A1}-\x{FFFF}]/u', '', $str);
        // Identifiers cannot start with a digit, two hyphens, or a hyphen followed by a digit.
        $str = (string) \preg_replace(['/^[0-9]/', '/^(-[0-9])|^(--)/'], ['_', '__'], $str);

        return \trim($str, '-');
    }

    /**
     * Remove css media-queries.
     *
     * @param string $str
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string
     */
    public static function css_stripe_media_queries(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::css_stripe_media_queries($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        return (string) \preg_replace(
            '#@media\\s+(?:only\\s)?(?:[\\s{(]|screen|all)\\s?[^{]+{.*}\\s*}\\s*#isumU',
            '',
            $str
        );
    }

    /**
     * Checks whether ctype is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function ctype_loaded(): bool
    {
        return \extension_loaded('ctype');
    }

    /**
     * Converts an int value into a UTF-8 character.
     *
     * @see UTF8::chr_to_decimal() Opposite operation
     *
     * EXAMPLE: <code>UTF8::decimal_to_chr(931); // 'Σ'</code>
     *
     * @param int|string $int
     *
     * @phpstan-param int|numeric-string $int
     *
     *
     * @return string
     *                <p>The character, or "" if the value is no Unicode scalar value (a surrogate, below 0 or above
     *                U+10FFFF) or no integer.</p>
     */
    public static function decimal_to_chr($int): string
    {
        if (\is_int($int)) {
            $code_point = $int;
        } elseif (\preg_match('/^\s*\d+\s*$/D', (string) $int) === 1) { // digits only, e.g. '0931' (not '65.0000000000000001')
            $code_point = (int) $int;
        } else {
            return '';
        }

        // the same with and without mbstring (before: "mb_convert_encoding('&#…;', 'UTF-8', 'HTML-ENTITIES')", which
        // gave invalid UTF-8 for a surrogate with mbstring and the entity as text without it, or above U+10FFFF)
        if ($code_point >= 0xD800 && $code_point <= 0xDFFF) {
            return '';
        }

        return (string) self::chr($code_point);
    }

    /**
     * Decodes a MIME header field
     *
     * @see UTF8::encode_mimeheader() Opposite operation
     *
     * @param string $str
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return false|string
     *                      <p>A decoded MIME field on success,
     *                      or false if an error occurs during the decoding.</p>
     */
    public static function decode_mimeheader($str, string $encoding = 'UTF-8')
    {
        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($encoding !== 'HTML-ENTITIES' && self::convert_chr('a', 'UTF-8', $encoding) === null) {
            return false;
        }

        // a line break before a space or a tab only folds the header (RFC 5322)
        $str = \preg_replace('/(?:\r\n?|\n)(?=[ \t])/', '', (string) $str);
        if ($str === null) {
            return false;
        }

        // "=?charset*language?Q?text?=" (RFC 2047 and 2231), but not with the names of mbstring that are no charset; an array
        // of 1. the text before it, 2. the whole word, 3. its charset, 4. "Q" or "B", 5. its text, and again 1. the text ...
        $parts = \preg_split(
            '/(=\?(?!(?:HTML|BASE64|UUENCODE|QUOTED|QPRINT|[78]BIT|BINARY|JSON|AUTO|UNKNOWN|PASS|WCHAR|BYTE))([\w.:+-]++)(?:\*[^?\s]*+)?\?([QB])\?((?:[^?=\r\n]++|=(?!\?[^=])|\?(?!=))*+)\?=)/i',
            $str,
            -1,
            \PREG_SPLIT_DELIM_CAPTURE
        );
        if ($parts === false) {
            return false;
        }

        // mail programs use the first name also for characters that only the second one has, as in the "Encoding Standard" of
        // the browsers, and "-I" and "-E" are only for the direction of the text (RFC 1556)
        $charsets = [
            'ASCII'          => 'UTF-8',
            'US-ASCII'       => 'UTF-8',
            'ISO-8859-1'     => 'WINDOWS-1252',
            'ISO-8859-6-E'   => 'ISO-8859-6',
            'ISO-8859-6-I'   => 'ISO-8859-6',
            'ISO-8859-8-E'   => 'ISO-8859-8',
            'ISO-8859-8-I'   => 'ISO-8859-8',
            'GB2312'         => 'GBK',
            'KS_C_5601-1987' => 'CP949',
            // names that not every "iconv" knows, e.g. the one of PHP for Windows
            'CSWINDOWS31J'   => 'CP932',
            'WINDOWS-31J'    => 'CP932',
            'X-SJIS'         => 'SJIS',
        ];

        $word_charsets = [];
        foreach ($parts as $i => $part) {
            if ($i % 5 === 2) {
                $charset = self::normalize_encoding($part);
                $charset = $charsets[$charset] ?? $charset;
                $word_charsets[$i] = $charset !== '' && self::convert_chr('a', 'UTF-8', $charset) !== null ? $charset : '';
            } elseif ($i % 5 < 2 && !self::is_utf8($part)) {
                // bytes without a charset, but a "\u0041" is text here
                $parts[$i] = \implode('\\u', \array_map([self::class, 'to_utf8_string'], \explode('\\u', $part)));
            }
        }

        $return = $parts[0];
        $space = '';
        for ($i = 1; isset($parts[$i]); $i += 5) {
            $charset = $word_charsets[$i + 1];
            if ($charset === '') {
                // an unknown charset: the word stays as it is
                $return .= $space . $parts[$i] . $parts[$i + 4];
                $space = '';

                continue;
            }

            // the bytes of all words with this charset that follow one another, because a character can be in two of them, but only
            // for charsets without a byte order mark or escape sequences, which every word has for itself
            $is_joined = \preg_match('/^(?:UTF-8|GB|BIG|EUC|SJIS|SHIFT_JIS|MS_KANJI|UHC|JOHAB|CP(?:9|1361|51932))/', $charset) === 1;
            $bytes = '';
            while (true) {
                $bytes .= \strtoupper($parts[$i + 2]) === 'B'
                    ? \implode('', \array_map('base64_decode', \explode('=', $parts[$i + 3])))
                    : \rawurldecode((string) \preg_replace('/=(?=[0-9A-F]{2})/i', '%', \str_replace(['%', '_'], ['%25', ' '], $parts[$i + 3])));

                $is_next = isset($parts[$i + 6]) && \trim($parts[$i + 4], " \t") === '';
                if (!$is_next || !$is_joined || $word_charsets[$i + 6] !== $charset) {
                    break;
                }
                $i += 5;
            }

            $text = self::replace_invalid_utf8(self::convert_string($bytes, $charset, 'UTF-8'));
            // before PHP 8.1, mbstring keeps the byte order mark as a character
            $return .= \in_array($charset, ['UTF-32', 'UCS-2', 'UCS-4'], true) ? self::remove_left($text, "\u{FEFF}") : $text;

            // the space between two words is no text, if both can be decoded
            $space = $is_next ? $parts[$i + 4] : '';
            $return .= $is_next ? '' : $parts[$i + 4];
        }

        return self::convert_string($return, 'UTF-8', $encoding);
    }

    /**
     * Convert any two-letter country code (ISO 3166-1) to the corresponding Emoji.
     *
     * @see https://en.wikipedia.org/wiki/ISO_3166-1
     *
     * @param string $country_code_iso_3166_1 <p>e.g. DE</p>
     *
     * @return string
     *                <p>Emoji or empty string on error.</p>
     */
    public static function emoji_from_country_code(string $country_code_iso_3166_1): string
    {
        if (\preg_match('/^[a-zA-Z]{2}$/D', $country_code_iso_3166_1) !== 1) {
            return '';
        }

        $country_code_iso_3166_1 = \strtoupper($country_code_iso_3166_1);

        $flagOffset = 0x1F1E6;
        $asciiOffset = 0x41;

        return (self::chr((self::ord($country_code_iso_3166_1[0]) - $asciiOffset + $flagOffset)) ?? '') .
               (self::chr((self::ord($country_code_iso_3166_1[1]) - $asciiOffset + $flagOffset)) ?? '');
    }

    /**
     * Decodes a string which was encoded by "UTF8::emoji_encode()".
     *
     * @see UTF8::emoji_encode() Opposite operation
     *
     * EXAMPLE: <code>
     * UTF8::emoji_decode('foo CHARACTER_OGRE', false); // 'foo 👹'
     * //
     * UTF8::emoji_decode('foo _-_PORTABLE_UTF8_-_308095726_-_627590803_-_8FTU_ELBATROP_-_', true); // 'foo 👹'
     * </code>
     *
     * @param string $str                            <p>The input string.</p>
     * @param bool   $use_reversible_string_mappings [optional] <p>
     *                                               When <b>TRUE</b>, we se a reversible string mapping
     *                                               between "emoji_encode" and "emoji_decode".</p>
     *
     *
     * @throws \RuntimeException if "voku/portable-utf8-emoji-data" is not installed
     *
     * @return string
     */
    public static function emoji_decode(
        string $str,
        bool $use_reversible_string_mappings = false
    ): string {
        if (self::$EMOJI_KEYS_CACHE === null) {
            /** @phpstan-ignore-next-line - we need to load the data first */
            self::initEmojiData();
        }

        return \strtr($str, self::getEmojiReplacements($use_reversible_string_mappings, false));
    }

    /**
     * Encode a string with emoji chars into a non-emoji string.
     *
     * @see UTF8::emoji_decode() Opposite operation
     *
     * EXAMPLE: <code>
     * UTF8::emoji_encode('foo 👹', false); // 'foo CHARACTER_OGRE'
     * //
     * UTF8::emoji_encode('foo 👹', true); // 'foo _-_PORTABLE_UTF8_-_308095726_-_627590803_-_8FTU_ELBATROP_-_'
     * </code>
     *
     * @param string $str                            <p>The input string</p>
     * @param bool   $use_reversible_string_mappings [optional] <p>
     *                                               when <b>TRUE</b>, we use a reversible string mapping
     *                                               between "emoji_encode" and "emoji_decode"</p>
     *
     *
     * @throws \RuntimeException if "voku/portable-utf8-emoji-data" is not installed
     *
     * @return string
     */
    public static function emoji_encode(
        string $str,
        bool $use_reversible_string_mappings = false
    ): string {
        if (self::$EMOJI_KEYS_CACHE === null) {
            /** @phpstan-ignore-next-line - we need to load the data first */
            self::initEmojiData();
        }

        return \strtr($str, self::getEmojiReplacements($use_reversible_string_mappings, true));
    }

    /**
     * Encode a string with a new charset-encoding.
     *
     * INFO:  This function will also try to fix broken / double encoding,
     *        so you can call this function also on a UTF-8 string and you don't mess up the string.
     *
     * EXAMPLE: <code>
     * UTF8::encode('ISO-8859-1', '-ABC-中文空白-'); // '-ABC-????-'
     * //
     * UTF8::encode('UTF-8', '-ABC-中文空白-'); // '-ABC-中文空白-'
     * //
     * UTF8::encode('HTML', '-ABC-中文空白-'); // '-ABC-&#20013;&#25991;&#31354;&#30333;-'
     * //
     * UTF8::encode('BASE64', '-ABC-中文空白-'); // 'LUFCQy3kuK3mlofnqbrnmb0t'
     * </code>
     *
     * @param string $to_encoding                   <p>e.g. 'UTF-16', 'UTF-8', 'ISO-8859-1', etc.</p>
     * @param string $str                           <p>The input string</p>
     * @param bool   $auto_detect_the_from_encoding [optional] <p>Force the new encoding (we try to fix broken / double
     *                                              encoding for UTF-8)<br> otherwise we auto-detect the current
     *                                              string-encoding</p>
     * @param string $from_encoding                 [optional] <p>e.g. 'UTF-16', 'UTF-8', 'ISO-8859-1', etc.<br>
     *                                              A empty string will trigger the autodetect anyway.</p>
     * @param bool   $keep_utf8                     [optional] <p>From ISO-8859-1 or WINDOWS-1252 to UTF-8: keep the
     *                                              bytes that are already UTF-8. Use false if you know that $str is
     *                                              in $from_encoding: "ß«" in ISO-8859-1 has the bytes of one
     *                                              character in UTF-8. The conversion is then the same as in the
     *                                              methods with a parameter $encoding, but "&lt;" in HTML-ENTITIES
     *                                              becomes "<". It needs $auto_detect_the_from_encoding = false,
     *                                              and has no effect from BASE64, and to BASE64 only from
     *                                              HTML-ENTITIES.</p>
     *
     *
     * @return string
     *
     * @psalm-suppress InvalidReturnStatement
     */
    public static function encode(
        string $to_encoding,
        string $str,
        bool $auto_detect_the_from_encoding = true,
        string $from_encoding = '',
        bool $keep_utf8 = true
    ): string {
        if ($str === '' || $to_encoding === '') {
            return $str;
        }

        if ($to_encoding !== 'UTF-8' && $to_encoding !== 'CP850') {
            $to_encoding = self::normalize_encoding($to_encoding, 'UTF-8');
        }

        if ($from_encoding && $from_encoding !== 'UTF-8' && $from_encoding !== 'CP850') {
            $from_encoding = self::normalize_encoding($from_encoding);
        }

        // otherwise the encoding is detected
        $keep_utf8 = $keep_utf8 || $auto_detect_the_from_encoding || $from_encoding === '' || $from_encoding === 'BASE64';

        if (!$keep_utf8) {
            // the same as in the methods with a parameter "$encoding": ASCII is UTF-8, and invalid bytes stay
            $names = ['ASCII' => 'UTF-8', 'US-ASCII' => 'UTF-8', '7BIT' => 'UTF-8', 'HTML' => 'HTML-ENTITIES'];
            $from_encoding = $names[$from_encoding] ?? $from_encoding;
            $to_encoding = $names[$to_encoding] ?? $to_encoding;
        }

        if (
            $to_encoding
            &&
            $from_encoding
            &&
            $from_encoding === $to_encoding
        ) {
            return $str;
        }

        // decoded HTML-ENTITIES and JSON are UTF-8, but by default the encoding is detected
        $from_encoding_decoded = $keep_utf8 ? '' : 'UTF-8';

        if ($from_encoding === 'JSON') {
            $str = self::json_decode($str);
            $from_encoding = $from_encoding_decoded;
        }

        if ($from_encoding === 'BASE64') {
            $str_decoded = \base64_decode($str, true);
            if ($str_decoded === false) {
                throw new \InvalidArgumentException('The input string [' . $str . '] can not be used for base64_decode().');
            }

            $str = $str_decoded;
            $from_encoding = '';
        }

        if ($from_encoding === 'HTML-ENTITIES') {
            $str = $from_encoding_decoded === ''
                /* @phpstan-ignore-next-line | $str has manybe changed */
                ? self::html_entity_decode($str, \ENT_COMPAT)
                : self::convert_strings($str, '', $from_encoding)[0];
            $from_encoding = $from_encoding_decoded;
        }

        if (
            !$keep_utf8
            &&
            ($to_encoding === 'JSON' || $to_encoding === 'HTML-ENTITIES')
        ) {
            $str = self::convert_string($str, $from_encoding, 'UTF-8');
        }

        if ($to_encoding === 'JSON') {
            $return = self::json_encode($str);
            if ($return === false) {
                throw new \InvalidArgumentException('The input string [' . $str . '] can not be used for json_encode().');
            }

            return $return;
        }

        if ($to_encoding === 'BASE64') {
            return \base64_encode($str);
        }

        if ($to_encoding === 'HTML-ENTITIES') {
            /* @phpstan-ignore-next-line | $str has manybe changed */
            return self::html_encode($str, true);
        }

        if (
            $auto_detect_the_from_encoding
            ||
            !$from_encoding
        ) {
            $from_encoding_auto_detected = self::str_detect_encoding($str);
        } else {
            $from_encoding_auto_detected = false;
        }

        // DEBUG
        //var_dump($to_encoding, $from_encoding, $from_encoding_auto_detected, $str, "\n\n");

        if ($from_encoding_auto_detected !== false) {
            $from_encoding = $from_encoding_auto_detected;
        } elseif ($auto_detect_the_from_encoding) {
            // fallback for the "autodetect"-mode
            /* @phpstan-ignore-next-line | $str has manybe changed */
            return self::to_utf8($str);
        }

        if (
            !$from_encoding
            ||
            $from_encoding === $to_encoding
        ) {
            return $str;
        }

        // "convert_string()" is only for from or to UTF-8; an unknown $to_encoding is an error below, as by default
        if (
            !$keep_utf8
            &&
            (
                $from_encoding === 'UTF-8'
                ||
                $to_encoding === 'UTF-8'
                ||
                self::convert_chr('a', 'UTF-8', $to_encoding) !== null
            )
        ) {
            return self::convert_string(self::convert_string($str, $from_encoding, 'UTF-8'), 'UTF-8', $to_encoding);
        }

        if (
            $to_encoding === 'UTF-8'
            &&
            (
                $from_encoding === 'WINDOWS-1252'
                ||
                $from_encoding === 'ISO-8859-1'
            )
        ) {
            /* @phpstan-ignore-next-line | $str has manybe changed */
            return self::to_utf8($str);
        }

        if (
            $to_encoding === 'ISO-8859-1'
            &&
            (
                $from_encoding === 'WINDOWS-1252'
                ||
                $from_encoding === 'UTF-8'
            )
        ) {
            /* @phpstan-ignore-next-line | $str has manybe changed */
            return self::to_iso8859($str);
        }

        if (
            $to_encoding !== 'UTF-8'
            &&
            $to_encoding !== 'ISO-8859-1'
            &&
            $to_encoding !== 'WINDOWS-1252'
            &&
            self::$SUPPORT['mbstring'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::encode() without mbstring cannot handle "' . $to_encoding . '" encoding', \E_USER_WARNING);
        }

        if (self::$SUPPORT['mbstring'] === true) {
            $str_encoded = \mb_convert_encoding(
                $str,
                $to_encoding,
                $from_encoding
            );

            if ($str_encoded) {
                \assert(\is_string($str_encoded));

                return $str_encoded;
            }
        }

        /** @noinspection PhpUsageOfSilenceOperatorInspection - Detected an incomplete multibyte character in input string */
        $return = @\iconv($from_encoding, $to_encoding, $str);
        if ($return !== false) {
            return $return;
        }

        return $str;
    }

    /**
     * @see UTF8::decode_mimeheader() Opposite operation
     *
     * @param string      $str
     * @param string      $from_charset      [optional] <p>Set the input charset.</p>
     * @param string      $to_charset        [optional] <p>Set the output charset.</p>
     * @param string      $transfer_encoding [optional] <p>Set the transfer encoding.</p>
     * @param string      $linefeed          [optional] <p>Set the used linefeed.</p>
     * @param int<1, max> $indent            [optional] <p>Set the max length indent.</p>
     *
     *
     * @return false|string
     *                      <p>An encoded MIME field on success,
     *                      or false if an error occurs during the encoding.</p>
     */
    public static function encode_mimeheader(
        string $str,
        string $from_charset = 'UTF-8',
        string $to_charset = 'UTF-8',
        string $transfer_encoding = 'Q',
        string $linefeed = "\r\n",
        int $indent = 76
    ) {
        if ($from_charset !== 'UTF-8' && $from_charset !== 'CP850') {
            $from_charset = self::normalize_encoding($from_charset, 'UTF-8');
        }

        if ($to_charset !== 'UTF-8' && $to_charset !== 'CP850') {
            $to_charset = self::normalize_encoding($to_charset, 'UTF-8');
        }

        // always fallback via symfony polyfill
        return \iconv_mime_encode(
            '',
            $str,
            [
                'scheme'           => $transfer_encoding,
                'line-length'      => $indent,
                'input-charset'    => $from_charset,
                'output-charset'   => $to_charset,
                'line-break-chars' => $linefeed,
            ]
        );
    }

    /**
     * Create an extract from a sentence, so if the search-string was found, it tries to center in the output.
     *
     * @param string   $str                       <p>The input string.</p>
     * @param string   $search                    <p>The searched string.</p>
     * @param int|null $length                    [optional] <p>Default: null === text->length / 2</p>
     * @param string   $replacer_for_skipped_text [optional] <p>Default: …</p>
     * @param string   $encoding                  [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function extract_text(
        string $str,
        string $search = '',
        ?int $length = null,
        string $replacer_for_skipped_text = '…',
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            if ($encoding !== 'UTF-8') { // the words and sentences are split by UTF-8 characters
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::extract_text(
                        $str_utf8,
                        self::convert_string($search, $encoding, 'UTF-8'),
                        $length,
                        self::convert_string(self::add_on_in_encoding($replacer_for_skipped_text, $encoding), $encoding, 'UTF-8')
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        $trim_chars = "\t\r\n -_()!~?=+/*\\,.:;\"'[]{}`&";
        // see "haystack_with_complete_end()", and "mb_strlen()" can count more characters in invalid UTF-8 than "mb_strpos()"
        $haystack = $str . \str_repeat("\0", \strlen($str) + 3);

        if ($length === null) {
            $length = (int) \round((int) self::strlen($str) / 2);
        }

        if ($search === '') {
            if ($length > 0) {
                $string_length = (int) self::strlen($str);
                $end = ($length - 1) > $string_length ? $string_length : ($length - 1);
            } else {
                $end = 0;
            }

            $pos = (int) \min(
                \mb_strpos($haystack, ' ', $end, 'UTF-8'),
                \mb_strpos($haystack, '.', $end, 'UTF-8')
            );

            if ($pos) {
                return \rtrim(\mb_substr($str, 0, $pos, 'UTF-8'), $trim_chars) . $replacer_for_skipped_text;
            }

            return $str;
        }

        $word_position = (int) \mb_stripos($str, $search, 0, 'UTF-8');
        $half_side = (int) ($word_position - $length / 2 + (int) \mb_strlen($search, 'UTF-8') / 2);

        $pos_start = 0;
        if ($half_side > 0) {
            $half_text = \mb_substr($str, 0, $half_side, 'UTF-8');
            $pos_start = (int) \max(
                \mb_strrpos($half_text, ' ', 0, 'UTF-8'),
                \mb_strrpos($half_text, '.', 0, 'UTF-8')
            );
        }

        if ($word_position && $half_side > 0) {
            $offset = $pos_start + $length - 1;
            $real_length = (int) self::strlen($str);

            if ($offset > $real_length) {
                $offset = $real_length;
            } elseif ($offset < 0) {
                $haystack = $str;
            }

            $pos_end = (int) \min(
                \mb_strpos($haystack, ' ', $offset, 'UTF-8'),
                \mb_strpos($haystack, '.', $offset, 'UTF-8')
            ) - $pos_start;

            if (!$pos_end || $pos_end <= 0) {
                $extract = $replacer_for_skipped_text
                           . \ltrim(\mb_substr($str, $pos_start, null, 'UTF-8'), $trim_chars);
            } else {
                $extract = $replacer_for_skipped_text
                           . \trim(\mb_substr($str, $pos_start, $pos_end, 'UTF-8'), $trim_chars)
                           . $replacer_for_skipped_text;
            }
        } else {
            $offset = $length - 1;
            $true_length = (int) self::strlen($str);

            if ($offset > $true_length) {
                $offset = $true_length;
            } elseif ($offset < 0) {
                $haystack = $str;
            }

            $pos_end = (int) \min(
                \mb_strpos($haystack, ' ', $offset, 'UTF-8'),
                \mb_strpos($haystack, '.', $offset, 'UTF-8')
            );

            if ($pos_end) {
                $extract = \rtrim(\mb_substr($str, 0, $pos_end, 'UTF-8'), $trim_chars) . $replacer_for_skipped_text;
            } else {
                $extract = $str;
            }
        }

        return $extract;
    }

    /**
     * Reads entire file into a string.
     *
     * EXAMPLE: <code>UTF8::file_get_contents('utf-16-le.txt'); // ...</code>
     *
     * WARNING: Do not use UTF-8 Option ($convert_to_utf8) for binary files (e.g.: images) !!!
     *
     * @see http://php.net/manual/en/function.file-get-contents.php
     *
     * @param string        $filename         <p>
     *                                        Name of the file to read.
     *                                        </p>
     * @param bool          $use_include_path [optional] <p>
     *                                        Prior to PHP 5, this parameter is called
     *                                        use_include_path and is a bool.
     *                                        As of PHP 5 the FILE_USE_INCLUDE_PATH can be used
     *                                        to trigger include path
     *                                        search.
     *                                        </p>
     * @param resource|null $context          [optional] <p>
     *                                        A valid context resource created with
     *                                        stream_context_create. If you don't need to use a
     *                                        custom context, you can skip this parameter by &null;.
     *                                        </p>
     * @param int|null      $offset           [optional] <p>
     *                                        The offset where the reading starts.
     *                                        </p>
     * @param int<0, max>|null $max_length       [optional] <p>
     *                                        Maximum length of data read. The default is to read until end
     *                                        of file is reached.
     *                                        </p>
     * @param int           $timeout          <p>The time in seconds for the timeout.</p>
     * @param bool          $convert_to_utf8  <strong>WARNING!!!</strong> <p>Maybe you can't use this option for
     *                                        some files, because they used non default utf-8 chars. Binary files
     *                                        like images or pdf will not be converted. Without Fileinfo and
     *                                        without an explicit source encoding, the bytes are returned unchanged.</p>
     * @param string        $from_encoding    [optional] <p>e.g. 'UTF-16', 'UTF-8', 'ISO-8859-1', etc.<br>
     *                                        A empty string will trigger the autodetect anyway.</p>
     *
     *
     * @return false|string
     *                      <p>The function returns the read data as string or <b>false</b> on failure.</p>
     */
    public static function file_get_contents(
        string $filename,
        bool $use_include_path = false,
        $context = null,
        ?int $offset = null,
        ?int $max_length = null,
        int $timeout = 10,
        bool $convert_to_utf8 = true,
        string $from_encoding = ''
    ) {
        // init
        /** @noinspection CallableParameterUseCaseInTypeContextInspection - is ok here */
        $filename = Bootup::filter_sanitize_string_polyfill($filename);
        if ($filename === false) {
            return false;
        }

        if ($timeout && $context === null) {
            $context = \stream_context_create(
                [
                    'http' => [
                        'timeout' => $timeout,
                    ],
                ]
            );
        }

        if ($offset === null) {
            $offset = 0;
        }

        if (\is_int($max_length)) {
            /* @phpstan-ignore-next-line | we do not trust the phpdoc check */
            if ($max_length < 0) {
                $max_length = 0;
            }

            $data = \file_get_contents($filename, $use_include_path, $context, $offset, $max_length);
        } else {
            $data = \file_get_contents($filename, $use_include_path, $context, $offset);
        }

        // return false on error
        if ($data === false) {
            return false;
        }

        // The fallback binary heuristic cannot establish that file bytes are safe to transform.
        if ($convert_to_utf8 && self::$SUPPORT['finfo'] === false && $from_encoding === '') {
            return $data;
        }

        if (
            $convert_to_utf8
            &&
            (
                !self::is_binary($data, true)
                ||
                self::is_utf16($data, false) !== false
                ||
                self::is_utf32($data, false) !== false
            )
        ) {
            $data = self::encode('UTF-8', $data, false, $from_encoding);
            $data = self::cleanup($data);
        }

        return $data;
    }

    /**
     * Checks if a file starts with BOM (Byte Order Mark) character.
     *
     * EXAMPLE: <code>UTF8::file_has_bom('utf8_with_bom.txt'); // true</code>
     *
     * @param string $file_path <p>Path to a valid file.</p>
     *
     * @throws \RuntimeException if file_get_contents() returned false
     *
     * @return bool
     *              <p><strong>true</strong> if the file has BOM at the start, <strong>false</strong> otherwise</p>
     *
     */
    public static function file_has_bom(string $file_path): bool
    {
        $file_content = \file_get_contents($file_path);
        if ($file_content === false) {
            throw new \RuntimeException('file_get_contents() returned false for:' . $file_path);
        }

        return self::string_has_bom($file_content);
    }

    /**
     * Normalizes to UTF-8 NFC, converting from WINDOWS-1252 when needed.
     *
     * EXAMPLE: <code>UTF8::filter(array("\xE9", 'à', 'a')); // array('é', 'à', 'a')</code>
     *
     * @param array|object|string $var
     * @param int                 $normalization_form
     * @param string              $leading_combining
     *
     *
     * @return mixed
     *
     * @template TFilter
     * @phpstan-param TFilter $var
     * @phpstan-return TFilter
     */
    public static function filter(
        $var,
        int $normalization_form = \Normalizer::NFC,
        string $leading_combining = '◌'
    ) {
        switch (\gettype($var)) {
            case 'object':
            case 'array':
                /* @phpstan-ignore-next-line | object & array are both iterable */
                foreach ($var as &$v) {
                    $v = self::filter($v, $normalization_form, $leading_combining);
                }
                unset($v);

                break;
            case 'string':

                if (\strpos($var, "\r") !== false) {
                    $var = self::normalize_line_ending($var);
                }

                if (!ASCII::is_ascii($var)) {
                    if (\Normalizer::isNormalized($var, $normalization_form)) {
                        $n = '-';
                    } else {
                        $n = \Normalizer::normalize($var, $normalization_form);

                        if ($n && isset($n[0])) {
                            $var = $n;
                        } else {
                            $var = self::encode('UTF-8', $var);
                        }
                    }

                    \assert(\is_string($var));
                    if (
                        $n
                        &&
                        $var[0] >= "\x80"
                        &&
                        isset($n[0], $leading_combining[0])
                        &&
                        \preg_match('/^\\p{Mn}/u', $var)
                    ) {
                        // Prevent leading combining chars
                        // for NFC-safe concatenations.
                        $var = $leading_combining . $var;
                    }
                }

                break;
            default:
                // nothing
        }

        /** @noinspection PhpSillyAssignmentInspection */
        /** @phpstan-var TFilter $var */
        $var = $var;

        return $var;
    }

    /**
     * "filter_input()"-wrapper with normalizes to UTF-8 NFC, converting from WINDOWS-1252 when needed.
     *
     * Gets a specific external variable by name and optionally filters it.
     *
     * EXAMPLE: <code>
     * // _GET['foo'] = 'bar';
     * UTF8::filter_input(INPUT_GET, 'foo', FILTER_UNSAFE_RAW); // 'bar'
     * </code>
     *
     * @see http://php.net/manual/en/function.filter-input.php
     *
     * @param int            $type          <p>
     *                                      One of <b>INPUT_GET</b>, <b>INPUT_POST</b>,
     *                                      <b>INPUT_COOKIE</b>, <b>INPUT_SERVER</b>, or
     *                                      <b>INPUT_ENV</b>.
     *                                      </p>
     * @param string         $variable_name <p>
     *                                      Name of a variable to get.
     *                                      </p>
     * @param int            $filter        [optional] <p>
     *                                      The ID of the filter to apply. The
     *                                      manual page lists the available filters.
     *                                      </p>
     * @param int|int[]|null $options       [optional] <p>
     *                                      Associative array of options or bitwise disjunction of flags. If filter
     *                                      accepts options, flags can be provided in "flags" field of array.
     *                                      </p>
     *
     *
     * @return mixed
     *               <p>
     *               Value of the requested variable on success, <b>FALSE</b> if the filter fails, or <b>NULL</b> if the
     *               <i>variable_name</i> variable is not set. If the flag <b>FILTER_NULL_ON_FAILURE</b> is used, it
     *               returns <b>FALSE</b> if the variable is not set and <b>NULL</b> if the filter fails.
     *               </p>
     *
     * @phpstan-param 0|1|2|4|5 $type
     */
    public static function filter_input(
        int $type,
        string $variable_name,
        int $filter = \FILTER_DEFAULT,
        $options = null
    ) {
        /**
         * @psalm-suppress ImpureFunctionCall - we use func_num_args only for args count matching here
         */
        if ($options === null || \func_num_args() < 4) {
            $var = \filter_input($type, $variable_name, $filter);
        } else {
            $var = \filter_input($type, $variable_name, $filter, $options);
        }

        return self::filter($var);
    }

    /**
     * "filter_input_array()"-wrapper with normalizes to UTF-8 NFC, converting from WINDOWS-1252 when needed.
     *
     * Gets external variables and optionally filters them.
     *
     * EXAMPLE: <code>
     * // _GET['foo'] = 'bar';
     * UTF8::filter_input_array(INPUT_GET, array('foo' => FILTER_UNSAFE_RAW)); // array('bar')
     * </code>
     *
     * @see http://php.net/manual/en/function.filter-input-array.php
     *
     * @param int                       $type       <p>
     *                                              One of <b>INPUT_GET</b>, <b>INPUT_POST</b>,
     *                                              <b>INPUT_COOKIE</b>, <b>INPUT_SERVER</b>, or
     *                                              <b>INPUT_ENV</b>.
     *                                              </p>
     * @param array<string, mixed>|null $definition [optional] <p>
     *                                              An array defining the arguments. A valid key is a string
     *                                              containing a variable name and a valid value is either a filter type, or an array
     *                                              optionally specifying the filter, flags and options. If the value is an
     *                                              array, valid keys are filter which specifies the
     *                                              filter type,
     *                                              flags which specifies any flags that apply to the
     *                                              filter, and options which specifies any options that
     *                                              apply to the filter. See the example below for a better understanding.
     *                                              </p>
     *                                              <p>
     *                                              This parameter can be also an integer holding a filter constant. Then all values in the
     *                                              input array are filtered by this filter.
     *                                              </p>
     * @param bool                      $add_empty  [optional] <p>
     *                                              Add missing keys as <b>NULL</b> to the return value.
     *                                              </p>
     *
     *
     * @return array<string, mixed>|false|null
     *                                         <p>
     *                                         An array containing the values of the requested variables on success, or <b>FALSE</b> on failure.
     *                                         An array value will be <b>FALSE</b> if the filter fails, or <b>NULL</b> if the variable is not
     *                                         set. Or if the flag <b>FILTER_NULL_ON_FAILURE</b> is used, it returns <b>FALSE</b> if the variable
     *                                         is not set and <b>NULL</b> if the filter fails.
     *                                         </p>
     *
     * @phpstan-param 0|1|2|4|5 $type
     */
    public static function filter_input_array(
        int $type,
        $definition = null,
        bool $add_empty = true
    ) {
        /**
         * @psalm-suppress ImpureFunctionCall - we use func_num_args only for args count matching here
         */
        if ($definition === null || \func_num_args() < 2) {
            $a = \filter_input_array($type);
        } else {
            $a = \filter_input_array($type, $definition, $add_empty);
        }

        /* @phpstan-ignore-next-line | magic frm self::filter :/ */
        return self::filter($a);
    }

    /**
     * "filter_var()"-wrapper with normalizes to UTF-8 NFC, converting from WINDOWS-1252 when needed.
     *
     * Filters a variable with a specified filter.
     *
     * EXAMPLE: <code>UTF8::filter_var('-ABC-中文空白-', FILTER_VALIDATE_URL); // false</code>
     *
     * @see http://php.net/manual/en/function.filter-var.php
     *
     * @param float|int|string|null $variable <p>
     *                                        Value to filter.
     *                                        </p>
     * @param int                   $filter   [optional] <p>
     *                                        The ID of the filter to apply. The
     *                                        manual page lists the available filters.
     *                                        </p>
     * @param int|int[]             $options  [optional] <p>
     *                                        Associative array of options or bitwise disjunction of flags. If filter
     *                                        accepts options, flags can be provided in "flags" field of array. For
     *                                        the "callback" filter, callable type should be passed. The
     *                                        callback must accept one argument, the value to be filtered, and return
     *                                        the value after filtering/sanitizing it.
     *                                        </p>
     *                                        <p>
     *                                        <code>
     *                                        // for filters that accept options, use this format
     *                                        $options = array(
     *                                        'options' => array(
     *                                        'default' => 3, // value to return if the filter fails
     *                                        // other options here
     *                                        'min_range' => 0
     *                                        ),
     *                                        'flags' => FILTER_FLAG_ALLOW_OCTAL,
     *                                        );
     *                                        $var = filter_var('0755', FILTER_VALIDATE_INT, $options);
     *                                        // for filter that only accept flags, you can pass them directly
     *                                        $var = filter_var('oops', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
     *                                        // for filter that only accept flags, you can also pass as an array
     *                                        $var = filter_var('oops', FILTER_VALIDATE_BOOLEAN,
     *                                        array('flags' => FILTER_NULL_ON_FAILURE));
     *                                        // callback validate filter
     *                                        function foo($value)
     *                                        {
     *                                        // Expected format: Surname, GivenNames
     *                                        if (strpos($value, ", ") === false) return false;
     *                                        list($surname, $givennames) = explode(", ", $value, 2);
     *                                        $empty = (empty($surname) || empty($givennames));
     *                                        $notstrings = (!is_string($surname) || !is_string($givennames));
     *                                        if ($empty || $notstrings) {
     *                                        return false;
     *                                        } else {
     *                                        return $value;
     *                                        }
     *                                        }
     *                                        $var = filter_var('Doe, Jane Sue', FILTER_CALLBACK, array('options' => 'foo'));
     *                                        </code>
     *                                        </p>
     *
     *
     * @return mixed
     *               <p>The filtered data, or <b>FALSE</b> if the filter fails.</p>
     */
    public static function filter_var(
        $variable,
        int $filter = \FILTER_DEFAULT,
        $options = 0
    ) {
        /**
         * @psalm-suppress ImpureFunctionCall - we use func_num_args only for args count matching here
         */
        if (\func_num_args() < 3) {
            $variable = \filter_var($variable, $filter);
        } else {
            $variable = \filter_var($variable, $filter, $options);
        }

        return self::filter($variable);
    }

    /**
     * "filter_var_array()"-wrapper with normalizes to UTF-8 NFC, converting from WINDOWS-1252 when needed.
     *
     * Gets multiple variables and optionally filters them.
     *
     * EXAMPLE: <code>
     * $filters = [
     *     'name'  => ['filter'  => FILTER_CALLBACK, 'options' => [UTF8::class, 'ucwords']],
     *     'age'   => ['filter'  => FILTER_VALIDATE_INT, 'options' => ['min_range' => 1, 'max_range' => 120]],
     *     'email' => FILTER_VALIDATE_EMAIL,
     * ];
     *
     * $data = [
     *     'name' => 'κόσμε',
     *     'age' => '18',
     *     'email' => 'foo@bar.de'
     * ];
     *
     * UTF8::filter_var_array($data, $filters, true); // ['name' => 'Κόσμε', 'age' => 18, 'email' => 'foo@bar.de']
     * </code>
     *
     * @see http://php.net/manual/en/function.filter-var-array.php
     *
     * @param array<string, mixed>          $data       <p>
     *                                                  An array with string keys containing the data to filter.
     *                                                  </p>
     * @param array<string, mixed>|int      $definition [optional] <p>
     *                                                  An array defining the arguments. A valid key is a string
     *                                                  containing a variable name and a valid value is either a
     *                                                  filter type, or an
     *                                                  array optionally specifying the filter, flags and options.
     *                                                  If the value is an array, valid keys are filter
     *                                                  which specifies the filter type,
     *                                                  flags which specifies any flags that apply to the
     *                                                  filter, and options which specifies any options that
     *                                                  apply to the filter. See the example below for a better understanding.
     *                                                  </p>
     *                                                  <p>
     *                                                  This parameter can be also an integer holding a filter constant. Then all values
     *                                                  in the input array are filtered by this filter.
     *                                                  </p>
     * @param bool                          $add_empty  [optional] <p>
     *                                                  Add missing keys as <b>NULL</b> to the return value.
     *                                                  </p>
     *
     *
     * @return array<string, mixed>|false|null
     *                                         <p>
     *                                         An array containing the values of the requested variables on success, or <b>FALSE</b> on failure.
     *                                         An array value will be <b>FALSE</b> if the filter fails, or <b>NULL</b> if the variable is not
     *                                         set.
     *                                         </p>
     */
    public static function filter_var_array(
        array $data,
        $definition = 0,
        bool $add_empty = true
    ) {
        /**
         * @psalm-suppress ImpureFunctionCall - we use func_num_args only for args count matching here
         */
        if (\func_num_args() < 2) {
            $a = \filter_var_array($data);
        } else {
            $a = \filter_var_array($data, $definition, $add_empty);
        }

        /* @phpstan-ignore-next-line | magic frm self::filter :/ */
        return self::filter($a);
    }

    /**
     * Checks whether finfo is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function finfo_loaded(): bool
    {
        return \class_exists('finfo');
    }

    /**
     * Returns the first $n characters of the string.
     *
     * @param string      $str      <p>The input string.</p>
     * @param int         $n        <p>Number of characters to retrieve from the start, 0 or less: an empty string.</p>
     * @param string      $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return ($n is int<1, max> ? (T is non-empty-string ? non-empty-string : string) : string)
     */
    public static function first_char(
        string $str,
        int $n = 1,
        string $encoding = 'UTF-8'
    ): string {
        if (
            $str === ''
            ||
            $n <= 0
        ) {
            return '';
        }

        if ($encoding === 'UTF-8') {
            return (string) \mb_substr($str, 0, $n, 'UTF-8');
        }

        return (string) self::substr($str, 0, $n, $encoding);
    }

    /**
     * Check if the number of Unicode characters isn't greater than the specified integer.
     *
     * EXAMPLE: <code>UTF8::fits_inside('κόσμε', 6); // false</code>
     *
     * @param string $str      the original string to be checked
     * @param int    $box_size the size in number of chars to be checked against string
     *
     *
     * @return bool
     *              <p><strong>TRUE</strong> if string is less than or equal to $box_size, <strong>FALSE</strong> otherwise.</p>
     */
    public static function fits_inside(string $str, int $box_size): bool
    {
        return (int) self::strlen($str) <= $box_size;
    }

    /**
     * Try to fix simple broken UTF-8 strings.
     *
     * INFO: Take a look at "UTF8::fix_utf8()" if you need a more advanced fix for broken UTF-8 strings.
     *
     * EXAMPLE: <code>UTF8::fix_simple_utf8('DÃ¼sseldorf'); // 'Düsseldorf'</code>
     *
     * If you received an UTF-8 string that was converted from Windows-1252 as it was ISO-8859-1
     * (ignoring Windows-1252 chars from 80 to 9F) use this function to fix it.
     * See: http://en.wikipedia.org/wiki/Windows-1252
     *
     * @param string $str <p>The input string</p>
     *
     *
     * @return string
     */
    public static function fix_simple_utf8(string $str): string
    {
        if ($str === '') {
            return '';
        }

        /**
         * @psalm-suppress ImpureStaticVariable
         *
         * @var array<mixed>|null
         */
        static $BROKEN_UTF8_TO_UTF8_KEYS_CACHE = null;

        /**
         * @psalm-suppress ImpureStaticVariable
         *
         * @var array<mixed>|null
         */
        static $BROKEN_UTF8_TO_UTF8_VALUES_CACHE = null;

        if ($BROKEN_UTF8_TO_UTF8_KEYS_CACHE === null) {
            if (self::$BROKEN_UTF8_FIX === null) {
                self::$BROKEN_UTF8_FIX = self::getData('utf8_fix');
            }

            $BROKEN_UTF8_TO_UTF8_KEYS_CACHE = \array_keys(self::$BROKEN_UTF8_FIX ?: []);
            $BROKEN_UTF8_TO_UTF8_VALUES_CACHE = self::$BROKEN_UTF8_FIX;
        }

        \assert(\is_array($BROKEN_UTF8_TO_UTF8_VALUES_CACHE));

        return \str_replace($BROKEN_UTF8_TO_UTF8_KEYS_CACHE, $BROKEN_UTF8_TO_UTF8_VALUES_CACHE, $str);
    }

    /**
     * Fix a broken, double or multiple encoded UTF8 string.
     *
     * EXAMPLE: <code>UTF8::fix_utf8('FÃÂÂÂÂ©dÃÂÂÂÂ©ration'); // 'Fédération'</code>
     *
     * @param mixed $str you can use a string or an array of strings
     *
     *
     * @return mixed
     *                <p>Will return the fixed input-"array" or
     *                the fixed input-"string".</p>
     *
     * @template TFixUtf8 as string|string[]
     * @phpstan-param TFixUtf8 $str
     * @phpstan-return TFixUtf8
     */
    public static function fix_utf8($str)
    {
        if (\is_array($str)) {
            foreach ($str as &$v) {
                $v = self::fix_utf8($v);
            }
            unset($v);

            /**
             * @psalm-suppress InvalidReturnStatement
             */
            return $str;
        }

        $str = (string) $str; /* @phpstan-ignore-line | TFixUtf8 is string here */

        // Fix Windows-1252 mojibake (e.g. "Ãœ") first: the decode loop below can
        // otherwise break it apart, depending on how the PHP version counts
        // invalid UTF-8 (mbstring changed that in PHP 8.3).
        $str = self::fix_simple_utf8_mojibake($str);

        $last = '';
        while ($last !== $str) {
            $last = $str;
            /**
             * @psalm-suppress PossiblyInvalidArgument
             */
            $str = self::to_utf8(
                self::utf8_decode($str, true)
            );
        }

        $str = self::fix_simple_utf8_mojibake($str);

        /**
         * @psalm-suppress InvalidReturnStatement
         */
        return $str;
    }

    /**
     * Replace multi-character mojibake sequences (e.g. "Ãœ" => "Ü"),
     * but keep standalone C1 control characters untouched.
     *
     * @param string $str
     *
     * @return string
     */
    private static function fix_simple_utf8_mojibake(string $str): string
    {
        if ($str === '') {
            return '';
        }

        /**
         * @psalm-suppress ImpureStaticVariable
         *
         * @var array<string, string>|null
         */
        static $MOJIBAKE_TO_UTF8_CACHE = null;

        if ($MOJIBAKE_TO_UTF8_CACHE === null) {
            if (self::$BROKEN_UTF8_FIX === null) {
                self::$BROKEN_UTF8_FIX = self::getData('utf8_fix');
            }

            $MOJIBAKE_TO_UTF8_CACHE = [];
            foreach (self::$BROKEN_UTF8_FIX ?: [] as $broken => $fixed) {
                if (\strlen((string) $broken) > 2) {
                    $MOJIBAKE_TO_UTF8_CACHE[(string) $broken] = (string) $fixed;
                }
            }
        }

        return \strtr($str, $MOJIBAKE_TO_UTF8_CACHE);
    }

    /**
     * Get character of a specific character.
     *
     * EXAMPLE: <code>UTF8::getCharDirection('ا'); // 'RTL'</code>
     *
     * @param string $char
     *
     *
     * @return string
     *                <p>'RTL' or 'LTR'.</p>
     */
    public static function getCharDirection(string $char): string
    {
        if (self::$SUPPORT['intlChar'] === true) {
            $tmp_return = \IntlChar::charDirection($char);

            // from "IntlChar"-Class
            $char_direction = [
                'RTL' => [1, 13, 14, 15, 21],
                'LTR' => [0, 11, 12, 20],
            ];

            if (\in_array($tmp_return, $char_direction['LTR'], true)) {
                return 'LTR';
            }

            if (\in_array($tmp_return, $char_direction['RTL'], true)) {
                return 'RTL';
            }
        }

        $c = static::chr_to_decimal($char);

        if (!($c >= 0x5be && $c <= 0x10b7f)) {
            return 'LTR';
        }

        if ($c <= 0x85e) {
            if ($c === 0x5be ||
                $c === 0x5c0 ||
                $c === 0x5c3 ||
                $c === 0x5c6 ||
                ($c >= 0x5d0 && $c <= 0x5ea) ||
                ($c >= 0x5f0 && $c <= 0x5f4) ||
                $c === 0x608 ||
                $c === 0x60b ||
                $c === 0x60d ||
                $c === 0x61b ||
                ($c >= 0x61e && $c <= 0x64a) ||
                ($c >= 0x66d && $c <= 0x66f) ||
                ($c >= 0x671 && $c <= 0x6d5) ||
                ($c >= 0x6e5 && $c <= 0x6e6) ||
                ($c >= 0x6ee && $c <= 0x6ef) ||
                ($c >= 0x6fa && $c <= 0x70d) ||
                $c === 0x710 ||
                ($c >= 0x712 && $c <= 0x72f) ||
                ($c >= 0x74d && $c <= 0x7a5) ||
                $c === 0x7b1 ||
                ($c >= 0x7c0 && $c <= 0x7ea) ||
                ($c >= 0x7f4 && $c <= 0x7f5) ||
                $c === 0x7fa ||
                ($c >= 0x800 && $c <= 0x815) ||
                $c === 0x81a ||
                $c === 0x824 ||
                $c === 0x828 ||
                ($c >= 0x830 && $c <= 0x83e) ||
                ($c >= 0x840 && $c <= 0x858) ||
                $c === 0x85e
            ) {
                return 'RTL';
            }
        } elseif ($c === 0x200f) {
            return 'RTL';
        } elseif ($c >= 0xfb1d) {
            if ($c === 0xfb1d ||
                ($c >= 0xfb1f && $c <= 0xfb28) ||
                ($c >= 0xfb2a && $c <= 0xfb36) ||
                ($c >= 0xfb38 && $c <= 0xfb3c) ||
                $c === 0xfb3e ||
                ($c >= 0xfb40 && $c <= 0xfb41) ||
                ($c >= 0xfb43 && $c <= 0xfb44) ||
                ($c >= 0xfb46 && $c <= 0xfbc1) ||
                ($c >= 0xfbd3 && $c <= 0xfd3d) ||
                ($c >= 0xfd50 && $c <= 0xfd8f) ||
                ($c >= 0xfd92 && $c <= 0xfdc7) ||
                ($c >= 0xfdf0 && $c <= 0xfdfc) ||
                ($c >= 0xfe70 && $c <= 0xfe74) ||
                ($c >= 0xfe76 && $c <= 0xfefc) ||
                ($c >= 0x10800 && $c <= 0x10805) ||
                $c === 0x10808 ||
                ($c >= 0x1080a && $c <= 0x10835) ||
                ($c >= 0x10837 && $c <= 0x10838) ||
                $c === 0x1083c ||
                ($c >= 0x1083f && $c <= 0x10855) ||
                ($c >= 0x10857 && $c <= 0x1085f) ||
                ($c >= 0x10900 && $c <= 0x1091b) ||
                ($c >= 0x10920 && $c <= 0x10939) ||
                $c === 0x1093f ||
                $c === 0x10a00 ||
                ($c >= 0x10a10 && $c <= 0x10a13) ||
                ($c >= 0x10a15 && $c <= 0x10a17) ||
                ($c >= 0x10a19 && $c <= 0x10a33) ||
                ($c >= 0x10a40 && $c <= 0x10a47) ||
                ($c >= 0x10a50 && $c <= 0x10a58) ||
                ($c >= 0x10a60 && $c <= 0x10a7f) ||
                ($c >= 0x10b00 && $c <= 0x10b35) ||
                ($c >= 0x10b40 && $c <= 0x10b55) ||
                ($c >= 0x10b58 && $c <= 0x10b72) ||
                ($c >= 0x10b78)
            ) {
                return 'RTL';
            }
        }

        return 'LTR';
    }

    /**
     * Check for php-support.
     *
     * @param string|null $key
     *
     *
     * @return mixed
     *               Return the full support-"array", if $key === null<br>
     *               return bool-value, if $key is used and available<br>
     *               otherwise return <strong>null</strong>
     */
    public static function getSupportInfo(?string $key = null)
    {
        if ($key === null && !self::$supportInfoTransliteratorListPending) {
            return self::$SUPPORT;
        }

        if ($key === null || $key === 'intl__transliterator_list_ids') {
            if (self::$INTL_TRANSLITERATOR_LIST === null) {
                self::$INTL_TRANSLITERATOR_LIST = self::getData('transliterator_list');
            }
            self::$SUPPORT['intl__transliterator_list_ids'] = self::$INTL_TRANSLITERATOR_LIST;
            self::$supportInfoTransliteratorListPending = false;
        } elseif (!\array_key_exists('intl__transliterator_list_ids', self::$SUPPORT)) {
            // Reserve the historical key position, but defer the unrelated data
            // include until the list or the complete support result is requested.
            self::$SUPPORT['intl__transliterator_list_ids'] = null;
            self::$supportInfoTransliteratorListPending = true;
        } elseif (!self::$supportInfoTransliteratorListPending) {
            // Keyed queries historically restore the cached list even after a
            // caller changes a reference exposed by showSupport().
            self::$SUPPORT['intl__transliterator_list_ids'] = self::$INTL_TRANSLITERATOR_LIST;
        }

        return $key === null ? self::$SUPPORT : (self::$SUPPORT[$key] ?? null);
    }

    /**
     * Warning: this method only works for some file-types (png, jpg)
     *          if you need more supported types, please use e.g. "finfo"
     *
     * @param string                                                        $str
     * @param array{ext: null|string, mime: null|string, type: null|string} $fallback
     *
     * @return array{ext: null|string, mime: null|string, type: null|string}
     *
     */
    public static function get_file_type(
        string $str,
        array $fallback = [
            'ext'  => null,
            'mime' => 'application/octet-stream',
            'type' => null,
        ]
    ): array {
        if ($str === '') {
            return $fallback;
        }

        /** @var false|string $str_info - needed for PhpStan (stubs error) */
        $str_info = \substr($str, 0, 2);
        if ($str_info === false || \strlen($str_info) !== 2) {
            return $fallback;
        }

        // DEBUG
        //var_dump($str_info);

        $str_info = \unpack('C2chars', $str_info);

        if ($str_info === false) {
            return $fallback;
        }
        $type_code = (int) ($str_info['chars1'] . $str_info['chars2']);

        // DEBUG
        //var_dump($type_code);

        //
        // info: https://en.wikipedia.org/wiki/Magic_number_%28programming%29#Format_indicator
        //
        switch ($type_code) {
            // WARNING: do not add too simple comparisons, because of false-positive results:
            //
            // 3780 => 'pdf', 7790 => 'exe', 7784 => 'midi', 8075 => 'zip',
            // 8297 => 'rar', 7173 => 'gif', 7373 => 'tiff' 6677 => 'bmp', ...
            //
            case 255216:
                $ext = 'jpg';
                $mime = 'image/jpeg';
                $type = 'binary';

                break;
            case 13780:
                $ext = 'png';
                $mime = 'image/png';
                $type = 'binary';

                break;
            default:
                return $fallback;
        }

        return [
            'ext'  => $ext,
            'mime' => $mime,
            'type' => $type,
        ];
    }

    /**
     * @param int<1, max> $length         <p>Length of the random string.</p>
     * @param string      $possible_chars [optional] <p>Characters string for the random selection.</p>
     * @param string      $encoding       [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     * @return string
     *
     * @template T as string
     * @phpstan-param T $possible_chars
     * @phpstan-return (T is non-empty-string ? non-empty-string : '')
     */
    public static function get_random_string(
        int $length,
        string $possible_chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789',
        string $encoding = 'UTF-8'
    ): string {
        // init
        $i = 0;
        $str = '';

        //
        // add random chars
        //

        if ($encoding === 'UTF-8') {
            $max_length = (int) \mb_strlen($possible_chars, 'UTF-8');
            if ($max_length === 0) {
                return '';
            }

            while ($i < $length) {
                try {
                    $rand_int = \random_int(0, $max_length - 1);
                } catch (\Exception $e) {
                    $rand_int = \mt_rand(0, $max_length - 1);
                }
                $char = \mb_substr($possible_chars, $rand_int, 1, 'UTF-8');
                /* @phpstan-ignore-next-line | "false" was at least the return type in the past, or? */
                if ($char !== false) {
                    $str .= $char;
                    ++$i;
                }
            }
        } else {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            $max_length = (int) self::strlen($possible_chars, $encoding);
            if ($max_length === 0) {
                return '';
            }

            while ($i < $length) {
                try {
                    $rand_int = \random_int(0, $max_length - 1);
                } catch (\Exception $e) {
                    $rand_int = \mt_rand(0, $max_length - 1);
                }
                $char = self::substr($possible_chars, $rand_int, 1, $encoding);
                if ($char !== false) {
                    $str .= $char;
                    ++$i;
                }
            }
        }

        return $str;
    }

    /**
     * @param int|string $extra_entropy [optional] <p>Extra entropy via a string or int value.</p>
     * @param bool       $use_md5       [optional] <p>Return the unique identifier as md5-hash? Default: true</p>
     *
     * @return non-empty-string
     */
    public static function get_unique_string($extra_entropy = '', bool $use_md5 = true): string
    {
        try {
            $rand_int = \random_int(0, \mt_getrandmax());
        } catch (\Exception $e) {
            $rand_int = \mt_rand(0, \mt_getrandmax());
        }

        $unique_helper = $rand_int .
                         \session_id() .
                         ($_SERVER['REMOTE_ADDR'] ?? '') .
                         ($_SERVER['SERVER_ADDR'] ?? '') .
                         $extra_entropy;

        $unique_string = \uniqid($unique_helper, true);

        if ($use_md5) {
            $unique_string = \md5($unique_string . $unique_helper);
        }

        return $unique_string;
    }

    /**
     * Returns true if the string contains a lower case char, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not the string contains a lower case character.</p>
     */
    public static function has_lowercase(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('.*[[:lower:]]', $str);
        }

        return self::str_matches_pattern($str, self::regex_class('lower'));
    }

    /**
     * Returns true if the string contains whitespace, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not the string contains whitespace.</p>
     */
    public static function has_whitespace(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('.*[[:space:]]', $str);
        }

        return self::str_matches_pattern($str, self::TRIM_WHITESPACE);
    }

    /**
     * Returns true if the string contains an upper case char, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not the string contains an upper case character.</p>
     */
    public static function has_uppercase(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('.*[[:upper:]]', $str);
        }

        return self::str_matches_pattern($str, self::regex_class('upper'));
    }

    /**
     * Converts a hexadecimal value into a UTF-8 character.
     *
     * @see UTF8::chr_to_hex() Opposite operation
     *
     * EXAMPLE: <code>UTF8::hex_to_chr('U+00a7'); // '§'</code>
     *
     * @param string $hexdec <p>The hexadecimal value.</p>
     *
     *
     * @return string
     *                      <p>One single UTF-8 character.</p>
     */
    public static function hex_to_chr(string $hexdec)
    {
        /** @noinspection PhpUsageOfSilenceOperatorInspection - Invalid characters passed for attempted conversion, these have been ignored */
        return self::decimal_to_chr((int) @\hexdec($hexdec));
    }

    /**
     * Converts hexadecimal U+xxxx code point representation to integer.
     *
     * @see UTF8::int_to_hex() Opposite operation
     *
     * EXAMPLE: <code>UTF8::hex_to_int('U+00f1'); // 241</code>
     *
     * @param string $hexdec <p>The hexadecimal code point representation.</p>
     *
     *
     * @return false|int
     *                   <p>The code point, or false on failure.</p>
     */
    public static function hex_to_int($hexdec)
    {
        // init
        $hexdec = (string) $hexdec;

        if ($hexdec === '') {
            return false;
        }

        if (\preg_match('/^(?:\\\u|U\+|)([a-fA-F0-9]{4,6})$/D', $hexdec, $match)) {
            return \intval($match[1], 16);
        }

        return false;
    }

    /**
     * Converts a UTF-8 string to a series of HTML numbered entities.
     *
     * @see UTF8::html_entity_decode() Opposite operation
     *
     * EXAMPLE: <code>UTF8::html_encode('中文空白'); // '&#20013;&#25991;&#31354;&#30333;'</code>
     *
     * @param string $str              <p>The Unicode string to be encoded as numbered entities.</p>
     * @param bool   $keep_ascii_chars [optional] <p>Keep ASCII chars.</p>
     * @param string $encoding         [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>HTML numbered entities.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function html_encode(
        string $str,
        bool $keep_ascii_chars = false,
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        // INFO: http://stackoverflow.com/questions/35854535/better-explanation-of-convmap-in-mb-encode-numericentity
        if (self::$SUPPORT['mbstring'] === true) {
            if ($keep_ascii_chars) {
                $start_code = 0x80;
            } else {
                $start_code = 0x00;
            }

            if ($encoding === 'UTF-8') {
                /** @var false|string|null $return - needed for PhpStan (stubs error) */
                $return = \mb_encode_numericentity(
                    $str,
                    [$start_code, 0xfffff, 0, 0xfffff],
                    'UTF-8'
                );
                if ($return !== null && $return !== false) {
                    return $return;
                }
            }

            /** @var false|string|null $return - needed for PhpStan (stubs error) */
            $return = \mb_encode_numericentity(
                $str,
                [$start_code, 0xfffff, 0, 0xfffff],
                $encoding
            );
            if ($return !== null && $return !== false) {
                return $return;
            }
        }

        //
        // fallback via vanilla php
        //

        return \implode(
            '',
            \array_map(
                static function (string $chr) use ($keep_ascii_chars, $encoding): string {
                    return self::single_chr_html_encode($chr, $keep_ascii_chars, $encoding);
                },
                self::str_split($str)
            )
        );
    }

    /**
     * UTF-8 version of html_entity_decode()
     *
     * The reason we are not using html_entity_decode() by itself is because
     * while it is not technically correct to leave out the semicolon
     * at the end of an entity most browsers will still interpret the entity
     * correctly. html_entity_decode() does not convert entities without
     * semicolons, so we are left with our own little solution here. Bummer.
     *
     * Convert all HTML entities to their applicable characters.
     *
     * @see UTF8::html_encode() Opposite operation
     *
     * EXAMPLE: <code>UTF8::html_entity_decode('&#20013;&#25991;&#31354;&#30333;'); // '中文空白'</code>
     *
     * @see http://php.net/manual/en/function.html-entity-decode.php
     *
     * @param string   $str      <p>
     *                           The input string.
     *                           </p>
     * @param int|null $flags    [optional] <p>
     *                           A bitmask of one or more of the following flags, which specify how to handle quotes
     *                           and which document type to use. The default is ENT_COMPAT | ENT_HTML401.
     *                           <table>
     *                           Available <i>flags</i> constants
     *                           <tr valign="top">
     *                           <td>Constant Name</td>
     *                           <td>Description</td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_COMPAT</b></td>
     *                           <td>Will convert double-quotes and leave single-quotes alone.</td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_QUOTES</b></td>
     *                           <td>Will convert both double and single quotes.</td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_NOQUOTES</b></td>
     *                           <td>Will leave both double and single quotes unconverted.</td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_HTML401</b></td>
     *                           <td>
     *                           Handle code as HTML 4.01.
     *                           </td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_XML1</b></td>
     *                           <td>
     *                           Handle code as XML 1.
     *                           </td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_XHTML</b></td>
     *                           <td>
     *                           Handle code as XHTML.
     *                           </td>
     *                           </tr>
     *                           <tr valign="top">
     *                           <td><b>ENT_HTML5</b></td>
     *                           <td>
     *                           Handle code as HTML 5.
     *                           </td>
     *                           </tr>
     *                           </table>
     *                           </p>
     * @param string   $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The decoded string.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function html_entity_decode(
        string $str,
        ?int $flags = null,
        string $encoding = 'UTF-8'
    ): string {
        if (
            !isset($str[3]) // examples: &; || &x;
            ||
            \strpos($str, '&') === false // no "&"
        ) {
            return $str;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($flags === null) {
            $flags = \ENT_QUOTES | \ENT_HTML5;
        }

        if (
            $encoding !== 'UTF-8'
            &&
            $encoding !== 'ISO-8859-1'
            &&
            $encoding !== 'WINDOWS-1252'
            &&
            self::$SUPPORT['mbstring'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::html_entity_decode() without mbstring cannot handle "' . $encoding . '" encoding', \E_USER_WARNING);
        }

        $str_input = $str;
        do {
            $str_compare = $str;

            if (\strpos($str, '&') !== false) {
                if (\strpos($str, '&#') !== false) {
                    // decode also numeric & UTF16 two byte entities
                    $str = \preg_replace(
                        '/(&#(?:x0*[0-9a-fA-F]{2,6}(?![0-9a-fA-F;])|(?:0*\d{2,6}(?![0-9;]))))/S',
                        '$1;',
                        $str_compare
                    );
                    if ($str === null) {
                        // INFO: PCRE failed (e.g. "pcre.backtrack_limit"): the input is returned unchanged (before:
                        //       ""), and without another PCRE call, so that "preg_last_error()" tells the caller about it
                        return $str_input;
                    }
                }

                $str = \html_entity_decode(
                    $str,
                    $flags,
                    $encoding
                );
            }
        } while ($str_compare !== $str);

        return $str;
    }

    /**
     * Create an escaped HTML version of the string via `UTF8::htmlspecialchars()`.
     *
     * @param string $str
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function html_escape(string $str, string $encoding = 'UTF-8'): string
    {
        return self::htmlspecialchars(
            $str,
            \ENT_QUOTES | \ENT_SUBSTITUTE,
            $encoding
        );
    }

    /**
     * Remove empty html-tag.
     *
     * e.g.: <pre><tag></tag></pre>
     *
     * @param string $str
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string
     */
    public static function html_stripe_empty_tags(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::html_stripe_empty_tags($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        return (string) \preg_replace(
            '/<[^\\/>]*?>\\s*?<\\/[^>]*?>/u',
            '',
            $str
        );
    }

    /**
     * Convert all applicable characters to HTML entities: UTF-8 version of htmlentities().
     *
     * EXAMPLE: <code>UTF8::htmlentities('<白-öäü>'); // '&lt;&#30333;-&ouml;&auml;&uuml;&gt;'</code>
     *
     * @see http://php.net/manual/en/function.htmlentities.php
     *
     * @param string $str           <p>
     *                              The input string.
     *                              </p>
     * @param int    $flags         [optional] <p>
     *                              A bitmask of one or more of the following flags, which specify how to handle
     *                              quotes, invalid code unit sequences and the used document type. The default is
     *                              ENT_COMPAT | ENT_HTML401.
     *                              <table>
     *                              Available <i>flags</i> constants
     *                              <tr valign="top">
     *                              <td>Constant Name</td>
     *                              <td>Description</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_COMPAT</b></td>
     *                              <td>Will convert double-quotes and leave single-quotes alone.</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_QUOTES</b></td>
     *                              <td>Will convert both double and single quotes.</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_NOQUOTES</b></td>
     *                              <td>Will leave both double and single quotes unconverted.</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_IGNORE</b></td>
     *                              <td>
     *                              Silently discard invalid code unit sequences instead of returning
     *                              an empty string. Using this flag is discouraged as it
     *                              may have security implications.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_SUBSTITUTE</b></td>
     *                              <td>
     *                              Replace invalid code unit sequences with a Unicode Replacement Character
     *                              U+FFFD (UTF-8) or &#38;#38;#FFFD; (otherwise) instead of returning an empty
     *                              string.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_DISALLOWED</b></td>
     *                              <td>
     *                              Replace invalid code points for the given document type with a
     *                              Unicode Replacement Character U+FFFD (UTF-8) or &#38;#38;#FFFD;
     *                              (otherwise) instead of leaving them as is. This may be useful, for
     *                              instance, to ensure the well-formedness of XML documents with
     *                              embedded external content.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_HTML401</b></td>
     *                              <td>
     *                              Handle code as HTML 4.01.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_XML1</b></td>
     *                              <td>
     *                              Handle code as XML 1.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_XHTML</b></td>
     *                              <td>
     *                              Handle code as XHTML.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_HTML5</b></td>
     *                              <td>
     *                              Handle code as HTML 5.
     *                              </td>
     *                              </tr>
     *                              </table>
     *                              </p>
     * @param string $encoding      [optional] <p>
     *                              Like <b>htmlspecialchars</b>,
     *                              <b>htmlentities</b> takes an optional third argument
     *                              <i>encoding</i> which defines encoding used in
     *                              conversion.
     *                              Although this argument is technically optional, you are highly
     *                              encouraged to specify the correct value for your code.
     *                              </p>
     * @param bool   $double_encode [optional] <p>
     *                              When <i>double_encode</i> is turned off PHP will not
     *                              encode existing html entities. The default is to convert everything.
     *                              </p>
     *
     *
     * @return string
     *                <p>
     *                The encoded string.
     *                <br><br>
     *                If the input <i>string</i> contains an invalid code unit
     *                sequence within the given <i>encoding</i> an empty string
     *                will be returned, unless either the <b>ENT_IGNORE</b> or
     *                <b>ENT_SUBSTITUTE</b> flags are set.
     *                </p>
     */
    public static function htmlentities(
        string $str,
        int $flags = \ENT_COMPAT,
        string $encoding = 'UTF-8',
        bool $double_encode = true
    ): string {
        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        $str = \htmlentities(
            $str,
            $flags,
            $encoding,
            $double_encode
        );

        /**
         * PHP doesn't replace a backslash to its html entity since this is something
         * that's mostly used to escape characters when inserting in a database. Since
         * we're using a decent database layer, we don't need this shit and we're replacing
         * the double backslashes by its' html entity equivalent.
         *
         * https://github.com/forkcms/library/blob/master/spoon/filter/filter.php#L303
         */
        $str = \str_replace('\\', '&#92;', $str);

        return self::html_encode($str, true, $encoding);
    }

    /**
     * Convert only special characters to HTML entities: UTF-8 version of htmlspecialchars()
     *
     * INFO: Take a look at "UTF8::htmlentities()"
     *
     * EXAMPLE: <code>UTF8::htmlspecialchars('<白-öäü>'); // '&lt;白-öäü&gt;'</code>
     *
     * @see http://php.net/manual/en/function.htmlspecialchars.php
     *
     * @param string $str           <p>
     *                              The string being converted.
     *                              </p>
     * @param int    $flags         [optional] <p>
     *                              A bitmask of one or more of the following flags, which specify how to handle
     *                              quotes, invalid code unit sequences and the used document type. The default is
     *                              ENT_COMPAT | ENT_HTML401.
     *                              <table>
     *                              Available <i>flags</i> constants
     *                              <tr valign="top">
     *                              <td>Constant Name</td>
     *                              <td>Description</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_COMPAT</b></td>
     *                              <td>Will convert double-quotes and leave single-quotes alone.</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_QUOTES</b></td>
     *                              <td>Will convert both double and single quotes.</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_NOQUOTES</b></td>
     *                              <td>Will leave both double and single quotes unconverted.</td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_IGNORE</b></td>
     *                              <td>
     *                              Silently discard invalid code unit sequences instead of returning
     *                              an empty string. Using this flag is discouraged as it
     *                              may have security implications.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_SUBSTITUTE</b></td>
     *                              <td>
     *                              Replace invalid code unit sequences with a Unicode Replacement Character
     *                              U+FFFD (UTF-8) or &#38;#38;#FFFD; (otherwise) instead of returning an empty
     *                              string.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_DISALLOWED</b></td>
     *                              <td>
     *                              Replace invalid code points for the given document type with a
     *                              Unicode Replacement Character U+FFFD (UTF-8) or &#38;#38;#FFFD;
     *                              (otherwise) instead of leaving them as is. This may be useful, for
     *                              instance, to ensure the well-formedness of XML documents with
     *                              embedded external content.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_HTML401</b></td>
     *                              <td>
     *                              Handle code as HTML 4.01.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_XML1</b></td>
     *                              <td>
     *                              Handle code as XML 1.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_XHTML</b></td>
     *                              <td>
     *                              Handle code as XHTML.
     *                              </td>
     *                              </tr>
     *                              <tr valign="top">
     *                              <td><b>ENT_HTML5</b></td>
     *                              <td>
     *                              Handle code as HTML 5.
     *                              </td>
     *                              </tr>
     *                              </table>
     *                              </p>
     * @param string $encoding      [optional] <p>
     *                              Defines encoding used in conversion.
     *                              </p>
     *                              <p>
     *                              For the purposes of this function, the encodings
     *                              ISO-8859-1, ISO-8859-15,
     *                              UTF-8, cp866,
     *                              cp1251, cp1252, and
     *                              KOI8-R are effectively equivalent, provided the
     *                              <i>string</i> itself is valid for the encoding, as
     *                              the characters affected by <b>htmlspecialchars</b> occupy
     *                              the same positions in all of these encodings.
     *                              </p>
     * @param bool   $double_encode [optional] <p>
     *                              When <i>double_encode</i> is turned off PHP will not
     *                              encode existing html entities, the default is to convert everything.
     *                              </p>
     *
     *
     * @return string
     *                <p>The converted string.</p>
     *                <p>
     *                If the input <i>string</i> contains an invalid code unit
     *                sequence within the given <i>encoding</i> an empty string
     *                will be returned, unless either the <b>ENT_IGNORE</b> or
     *                <b>ENT_SUBSTITUTE</b> flags are set.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function htmlspecialchars(
        string $str,
        int $flags = \ENT_COMPAT,
        string $encoding = 'UTF-8',
        bool $double_encode = true
    ): string {
        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        return \htmlspecialchars(
            $str,
            $flags,
            $encoding,
            $double_encode
        );
    }

    /**
     * Checks whether iconv is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function iconv_loaded(): bool
    {
        return \extension_loaded('iconv');
    }

    /**
     * Converts Integer to hexadecimal U+xxxx code point representation.
     *
     * @see UTF8::hex_to_int() Opposite operation
     *
     * EXAMPLE: <code>UTF8::int_to_hex(241); // 'U+00f1'</code>
     *
     * @param int    $int    <p>The integer to be converted to hexadecimal code point.</p>
     * @param string $prefix [optional]
     *
     *
     * @return string the code point, or empty string on failure
     */
    public static function int_to_hex(int $int, string $prefix = 'U+'): string
    {
        $hex = \dechex($int);

        $hex = (\strlen($hex) < 4 ? \substr('0000' . $hex, -4) : $hex);

        return $prefix . $hex . '';
    }

    /**
     * Checks whether intl-char is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function intlChar_loaded(): bool
    {
        return \class_exists('IntlChar');
    }

    /**
     * Checks whether intl is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function intl_loaded(): bool
    {
        return \extension_loaded('intl');
    }

    /**
     * Returns true if the string contains only alphabetic chars, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only alphabetic chars.</p>
     */
    public static function is_alpha(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('^[[:alpha:]]*$', $str);
        }

        return self::str_matches_pattern($str, '^' . self::regex_class('alpha') . '*$');
    }

    /**
     * Returns true if the string contains only alphabetic and numeric chars, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only alphanumeric chars.</p>
     */
    public static function is_alphanumeric(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('^[[:alnum:]]*$', $str);
        }

        return self::str_matches_pattern($str, '^' . self::regex_class('alnum') . '*$');
    }

    /**
     * Returns true if the string contains only punctuation chars, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only punctuation chars.</p>
     */
    public static function is_punctuation(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if (!\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
                $str = self::convert_strings($str, '', $encoding)[0];
            }
        }

        return self::str_matches_pattern($str, '^[[:punct:]]*$');
    }

    /**
     * Returns true if the string contains only printable (non-invisible) chars, false otherwise.
     *
     * @param string $str                       <p>The input string.</p>
     * @param bool   $ignore_control_characters [optional] <p>Ignore control characters like [LRM] or [LSEP].</p>
     * @param string $encoding                  [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only printable (non-invisible) chars.</p>
     */
    public static function is_printable(string $str, bool $ignore_control_characters = false, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if (!\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
                $str = self::convert_strings($str, '', $encoding)[0];
            }
        }

        return self::remove_invisible_characters($str, false, '', $ignore_control_characters) === $str;
    }

    /**
     * Checks if a string is 7 bit ASCII.
     *
     * EXAMPLE: <code>UTF8::is_ascii('白'); // false</code>
     *
     * @param string $str <p>The string to check.</p>
     *
     *
     * @return bool
     *              <p>
     *              <strong>true</strong> if it is ASCII<br>
     *              <strong>false</strong> otherwise
     *              </p>
     */
    public static function is_ascii(string $str): bool
    {
        return ASCII::is_ascii($str);
    }

    /**
     * Returns true if the string is base64 encoded, false otherwise.
     *
     * EXAMPLE: <code>UTF8::is_base64('4KSu4KWL4KSo4KS/4KSa'); // true</code>
     *
     * @param string|null $str                   <p>The input string.</p>
     * @param bool        $empty_string_is_valid [optional] <p>Is an empty string valid base64 or not?</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str is base64 encoded.</p>
     */
    public static function is_base64($str, bool $empty_string_is_valid = false): bool
    {
        if (
            !$empty_string_is_valid
            &&
            $str === ''
        ) {
            return false;
        }

        if (!\is_string($str)) {
            return false;
        }

        $base64String = \base64_decode($str, true);

        return $base64String !== false && \base64_encode($base64String) === $str;
    }

    /**
     * Check if the input is binary... (is look like a hack).
     *
     * EXAMPLE: <code>UTF8::is_binary(01); // true</code>
     *
     * @param int|string $input
     * @param bool       $strict
     *
     *
     * @return bool
     */
    public static function is_binary($input, bool $strict = false): bool
    {
        $input = (string) $input;
        if ($input === '') {
            return false;
        }

        if (\preg_match('~^[01]+$~', $input)) {
            return true;
        }

        $ext = self::get_file_type($input);
        if ($ext['type'] === 'binary') {
            return true;
        }

        if (!$strict) {
            $test_length = self::strlen_in_byte($input);
            $test_null_counting = (int) self::substr_count_in_byte($input, "\x0");
            if (($test_null_counting / $test_length) > 0.25) {
                return true;
            }
        }

        if ($strict) {
            $binary_control_pattern = '/[\x00-\x06\x0E-\x1A\x1C-\x1F\x7F]/';
            if (self::$SUPPORT['finfo'] === false) {
                // With no libmagic, retain the signature checks above and use the control-byte heuristic.
                return \preg_match($binary_control_pattern, $input) === 1;
            }

            // INFO: libmagic (finfo) only says "binary" for three or more bytes if one of them is a control char that
            //       is never in text (NUL, \x01-\x06, \x0E-\x1A, \x1C-\x1F, \x7F): skip the slow call (about 0.5 ms,
            //       also for a short string) for all other strings, e.g. every UTF-8 text from "UTF8::encode()"; some
            //       libmagic versions (e.g. of PHP 8.1 and 8.2) say "binary" for every string of one or two bytes
            if (\strlen($input) > 2 && \preg_match($binary_control_pattern, $input) === 0) {
                return false;
            }

            /**
             * @psalm-suppress ImpureMethodCall - it will return the same result for the same file ...
             */
            $finfo_encoding = (new \finfo(\FILEINFO_MIME_ENCODING))->buffer($input);
            if ($finfo_encoding && $finfo_encoding === 'binary') {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the file is binary.
     *
     * EXAMPLE: <code>UTF8::is_binary_file('./utf-16-le.txt'); // true</code>
     *
     * @param string $file
     *
     * @return bool
     */
    public static function is_binary_file($file): bool
    {
        // init
        $block = '';

        $fp = \fopen($file, 'rb');
        if (\is_resource($fp)) {
            $block = \fread($fp, 512);
            \fclose($fp);
        }

        if ($block === '' || $block === false) {
            return false;
        }

        return self::is_binary($block, true);
    }

    /**
     * Returns true if the string contains only whitespace chars, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only whitespace characters.</p>
     */
    public static function is_blank(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('^[[:space:]]*$', $str);
        }

        return self::str_matches_pattern($str, '^' . self::TRIM_WHITESPACE . '*$');
    }

    /**
     * Checks if the given string is equal to any "Byte Order Mark".
     *
     * WARNING: Use "UTF8::string_has_bom()" if you will check BOM in a string.
     *
     * EXAMPLE: <code>UTF8::is_bom("\xef\xbb\xbf"); // true</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return bool
     *              <p><strong>true</strong> if the $utf8_chr is Byte Order Mark, <strong>false</strong> otherwise.</p>
     */
    public static function is_bom($str): bool
    {
        /** @noinspection PhpUnusedLocalVariableInspection */
        foreach (self::$BOM as $bom_string => &$bom_byte_length) {
            if ($str === $bom_string) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the string is considered to be empty.
     *
     * A variable is considered empty if it does not exist or if its value equals FALSE.
     * empty() does not generate a warning if the variable does not exist.
     *
     * @param array<array-key, mixed>|float|int|string $str
     *
     *
     * @return bool
     *              <p>Whether or not $str is empty().</p>
     */
    public static function is_empty($str): bool
    {
        return empty($str);
    }

    /**
     * Returns true if the string contains only hexadecimal chars, false otherwise.
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only hexadecimal chars.</p>
     */
    public static function is_hexadecimal(string $str): bool
    {
        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('^[[:xdigit:]]*$', $str);
        }

        return self::str_matches_pattern($str, '^[[:xdigit:]]*$');
    }

    /**
     * Check if the string contains any HTML tags.
     *
     * EXAMPLE: <code>UTF8::is_html('<b>lall</b>'); // true</code>
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains html elements.</p>
     */
    public static function is_html(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if ($str === '') {
            return false;
        }

        // init
        $matches = [];

        if (self::hasEmojiData()) {
            $str = self::emoji_encode($str); // hack for emoji support :/

            \preg_match("/<\\/?\\w+(?:(?:\\s+\\w+(?:\\s*=\\s*(?:\".*?\"|'.*?'|[^'\">\\s]+))?)*\\s*|\\s*)\\/?>/u", $str, $matches);
        } else {
            // without "voku/portable-utf8-emoji-data": also accept emoji (blocks, ZWJ, VS16, tags) in names,
            // but not the whitespace in U+2000-U+2BFF (U+2000-200A, 2028, 2029, 202F, 205F): "\\s" already
            // matches it as a separator, and the overlap makes the regex backtrack catastrophically
            $name = '[\\w\\x{200B}-\\x{2027}\\x{202A}-\\x{202E}\\x{2030}-\\x{205E}\\x{2060}-\\x{2BFF}\\x{3030}\\x{303D}\\x{3297}\\x{3299}\\x{FE0F}\\x{1F000}-\\x{1FAFF}\\x{E0020}-\\x{E007F}]+';

            \preg_match('/<\\/?' . $name . '(?:(?:\\s+' . $name . "(?:\\s*=\\s*(?:\".*?\"|'.*?'|[^'\">\\s]+))?)*\\s*|\\s*)\\/?>/u", $str, $matches);
        }

        return $matches !== [];
    }

    /**
     * Check if $url is an correct url.
     *
     * @param string $url
     * @param bool   $disallow_localhost
     *
     *
     * @return bool
     */
    public static function is_url(string $url, bool $disallow_localhost = false): bool
    {
        if ($url === '') {
            return false;
        }

        // WARNING: keep this as hack protection
        if (!self::str_istarts_with_any($url, ['http://', 'https://'])) {
            return false;
        }

        // e.g. -> the server itself connect to "https://foo.localhost/phpmyadmin/...
        if ($disallow_localhost) {
            if (self::str_istarts_with_any(
                $url,
                [
                    'http://localhost', // NOSONAR: local URLs to reject, not a request
                    'https://localhost',
                    'http://127.0.0.1', // NOSONAR: local URLs to reject, not a request
                    'https://127.0.0.1',
                    'http://::1', // NOSONAR: local URLs to reject, not a request
                    'https://::1',
                ]
            )) {
                return false;
            }

            $regex = '/^(?:http(?:s)?:\/\/).*?(?:\.localhost)/iu';
            if (\preg_match($regex, $url)) {
                return false;
            }
        }

        // INFO: this is needed for e.g. "http://müller.de/" (internationalized domain names) and non ASCII-parameters
        $regex = '/^(?:http(?:s)?:\\/\\/)(?:[\p{L}0-9][\p{L}0-9_-]*(?:\\.[\p{L}0-9][\p{L}0-9_-]*))(?:\\d+)?(?:\\/\\.*)?/iu';
        if (\preg_match($regex, $url)) {
            return true;
        }

        return \filter_var($url, \FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Try to check if "$str" is a JSON-string.
     *
     * EXAMPLE: <code>UTF8::is_json('{"array":[1,"¥","ä"]}'); // true</code>
     *
     * @param string $str                                    <p>The input string.</p>
     * @param bool   $only_array_or_object_results_are_valid [optional] <p>Only array and objects are valid json
     *                                                       results.</p>
     *
     * @return bool
     *              <p>Whether or not the $str is in JSON format.</p>
     */
    public static function is_json(string $str, bool $only_array_or_object_results_are_valid = true): bool
    {
        if ($str === '') {
            return false;
        }

        if (self::$SUPPORT['json'] === false) {
            throw new \RuntimeException('ext-json: is not installed');
        }

        $jsonOrNull = self::json_decode($str);
        if ($jsonOrNull === null && \strtoupper($str) !== 'NULL') {
            return false;
        }

        if (
            $only_array_or_object_results_are_valid
            &&
            !\is_object($jsonOrNull)
            &&
            !\is_array($jsonOrNull)
        ) {
            return false;
        }

        return \json_last_error() === \JSON_ERROR_NONE;
    }

    /**
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only lowercase chars.</p>
     */
    public static function is_lowercase(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('^[[:lower:]]*$', $str);
        }

        return self::str_matches_pattern($str, '^' . self::regex_class('lower') . '*$');
    }

    /**
     * Returns true if the string is serialized, false otherwise.
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str is serialized.</p>
     */
    public static function is_serialized(string $str): bool
    {
        if ($str === '') {
            return false;
        }

        /** @noinspection PhpUsageOfSilenceOperatorInspection */
        // "allowed_classes" => false: "$str" can be any input, so no object from it is created
        return $str === 'b:0;'
               ||
               @\unserialize($str, ['allowed_classes' => false]) !== false;
    }

    /**
     * Returns true if the string contains only lower case chars, false
     * otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains only lower case characters.</p>
     */
    public static function is_uppercase(string $str, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $str = self::convert_string($str, self::normalize_encoding($encoding, 'UTF-8'), 'UTF-8');
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            return self::mb_ereg_match_utf8('^[[:upper:]]*$', $str);
        }

        return self::str_matches_pattern($str, '^' . self::regex_class('upper') . '*$');
    }

    /**
     * Check if the string is UTF-16.
     *
     * EXAMPLE: <code>
     * UTF8::is_utf16(file_get_contents('utf-16-le.txt')); // 1
     * //
     * UTF8::is_utf16(file_get_contents('utf-16-be.txt')); // 2
     * //
     * UTF8::is_utf16(file_get_contents('utf-8.txt')); // false
     * </code>
     *
     * @param string $str                       <p>The input string.</p>
     * @param bool   $check_if_string_is_binary
     *
     *
     * @return false|int
     *                   <strong>false</strong> if is't not UTF-16,<br>
     *                   <strong>1</strong> for UTF-16LE,<br>
     *                   <strong>2</strong> for UTF-16BE
     */
    public static function is_utf16($str, bool $check_if_string_is_binary = true)
    {
        return self::is_utf16_or_utf32((string) $str, 16, $check_if_string_is_binary);
    }

    /**
     * Check if the string is UTF-32.
     *
     * EXAMPLE: <code>
     * UTF8::is_utf32(file_get_contents('sample-utf-32-le-bom.txt')); // 1
     * //
     * UTF8::is_utf32(file_get_contents('sample-utf-32-be-bom.txt')); // 2
     * //
     * UTF8::is_utf32(file_get_contents('utf-8.txt')); // false
     * </code>
     *
     * @param string $str                       <p>The input string.</p>
     * @param bool   $check_if_string_is_binary
     *
     *
     * @return false|int
     *                   <strong>false</strong> if is't not UTF-32,<br>
     *                   <strong>1</strong> for UTF-32LE,<br>
     *                   <strong>2</strong> for UTF-32BE
     */
    public static function is_utf32($str, bool $check_if_string_is_binary = true)
    {
        return self::is_utf16_or_utf32((string) $str, 32, $check_if_string_is_binary);
    }

    /**
     * Check if the string is UTF-16 or UTF-32 (see "is_utf16()" and "is_utf32()").
     *
     * @param string $str
     * @param int    $bits                      <p>16 or 32</p>
     * @param bool   $check_if_string_is_binary
     *
     * @return false|int
     *                   <strong>false</strong> if is't not UTF-16 / UTF-32,<br>
     *                   <strong>1</strong> for little-endian,<br>
     *                   <strong>2</strong> for big-endian
     */
    private static function is_utf16_or_utf32(string $str, int $bits, bool $check_if_string_is_binary)
    {
        // fix for the "binary"-check
        if ($check_if_string_is_binary !== false && self::string_has_bom($str)) {
            $check_if_string_is_binary = false;
        }

        if (
            $check_if_string_is_binary
            &&
            !self::is_binary($str, true)
        ) {
            return false;
        }

        if (self::$SUPPORT['mbstring'] === false) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::is_utf' . $bits . '() without mbstring may did not work correctly', \E_USER_WARNING);
        }

        // the byte order of a BOM (a UTF-32LE BOM also starts like a UTF-16LE BOM)
        $bom_order = null;
        if ($bits === 16) {
            if (\strncmp($str, "\xFF\xFE", 2) === 0 && \strncmp($str, "\xFF\xFE\x00\x00", 4) !== 0) {
                $bom_order = 'LE';
            } elseif (\strncmp($str, "\xFE\xFF", 2) === 0) {
                $bom_order = 'BE';
            }
        } elseif (\strncmp($str, "\xFF\xFE\x00\x00", 4) === 0) {
            $bom_order = 'LE';
        } elseif (\strncmp($str, "\x00\x00\xFE\xFF", 4) === 0) {
            $bom_order = 'BE';
        }

        // INFO: only the BOM of this byte order, because "remove_bom()" also removes e.g. a UTF-8 BOM behind it,
        //       and then the rest of the text would not be validated in its byte alignment
        if ($bom_order !== null) {
            $bom_length = \intdiv($bits, 8);
            $str = (string) self::substr_in_byte($str, $bom_length, self::strlen_in_byte($str) - $bom_length);
        } else {
            $str = self::remove_bom($str);
        }

        // ignore an incomplete last character (e.g. from reading a file with an offset or a length limit): an
        // incomplete code unit and, for UTF-16, a high surrogate without its low surrogate
        //
        // INFO: "*_in_byte()", because "strlen()" and "substr()" count chars with "mbstring.func_overload" (PHP 7)
        $str_length = self::strlen_in_byte($str);
        $str = (string) self::substr_in_byte($str, 0, $str_length - ($str_length % \intdiv($bits, 8)));
        $str_length = self::strlen_in_byte($str);

        $str_chars = [];
        $maybe = ['LE' => 0, 'BE' => 0];
        $valid = ['LE' => false, 'BE' => false];
        foreach ($bom_order !== null ? [$bom_order] : ['LE', 'BE'] as $byte_order) {
            $encoding = 'UTF-' . $bits . $byte_order;

            $str_complete = $str;
            if (
                $bits === 16
                &&
                $str_length >= 2
                &&
                (\ord($str[$byte_order === 'LE' ? $str_length - 1 : $str_length - 2]) & 0xFC) === 0xD8
            ) {
                $str_complete = (string) self::substr_in_byte($str, 0, $str_length - 2);
            }

            $valid[$byte_order] = $str_complete !== '' && \mb_check_encoding($str_complete, $encoding);

            // a BOM decides the byte order, if the text behind it is valid in it (not the other byte order, and
            // without the character count below, e.g. for a long run of BOMs)
            if ($bom_order !== null) {
                if ($valid[$byte_order]) {
                    return $byte_order === 'LE' ? 1 : 2;
                }

                return false;
            }

            $maybe[$byte_order] = 0;
            $test = \mb_convert_encoding($str_complete, 'UTF-8', $encoding);
            if ($test) {
                $test2 = \mb_convert_encoding($test, $encoding, 'UTF-8');
                $test3 = \mb_convert_encoding((string) $test2, 'UTF-8', $encoding);
                if ($test3 === $test) {
                    if ($str_chars === []) {
                        $str_chars = self::count_chars($str, true, false);
                    }
                    foreach (self::count_chars($test3) as $test3char => &$test3charEmpty) {
                        // count the ASCII characters that are also raw bytes of the input (e.g. "a\x00" in UTF-16LE)
                        if (self::strlen_in_byte((string) $test3char) === 1 && isset($str_chars[$test3char])) {
                            ++$maybe[$byte_order];
                        }
                    }
                    unset($test3charEmpty);
                }
            }
        }

        // without a BOM, the byte order with more ASCII characters (see above) wins, but binary data (e.g. a PDF) can also
        // favour one byte order: so only valid UTF-16 / UTF-32 is accepted (also if the other byte order is invalid,
        // because e.g. random bytes are often valid in one byte order)
        if ($maybe['LE'] > $maybe['BE'] && $valid['LE']) {
            return 1;
        }

        if ($maybe['BE'] > $maybe['LE'] && $valid['BE']) {
            return 2;
        }

        return false;
    }

    /**
     * Checks whether the passed input contains only byte sequences that appear valid UTF-8.
     *
     * EXAMPLE: <code>
     * UTF8::is_utf8(['Iñtërnâtiônàlizætiøn', 'foo']); // true
     * //
     * UTF8::is_utf8(["Iñtërnâtiônàlizætiøn\xA0\xA1", 'bar']); // false
     * </code>
     *
     * @param int|string|string[]|null $str    <p>The input to be checked.</p>
     * @param bool                     $strict <p>Check also if the string is not UTF-16 or UTF-32.</p>
     *
     *
     * @return bool
     */
    public static function is_utf8($str, bool $strict = false): bool
    {
        if (\is_array($str)) {
            foreach ($str as &$v) {
                if (!self::is_utf8($v, $strict)) {
                    return false;
                }
            }

            return true;
        }

        return self::is_utf8_string((string) $str, $strict);
    }

    /**
     * (PHP 5 &gt;= 5.2.0, PECL json &gt;= 1.2.0)<br/>
     * Decodes a JSON string
     *
     * EXAMPLE: <code>UTF8::json_decode('[1,"\u00a5","\u00e4"]'); // array(1, '¥', 'ä')</code>
     *
     * @see http://php.net/manual/en/function.json-decode.php
     *
     * @param string $json    <p>
     *                        The <i>json</i> string being decoded.
     *                        </p>
     *                        <p>
     *                        This function only works with UTF-8 encoded strings.
     *                        </p>
     *                        <p>PHP implements a superset of
     *                        JSON - it will also encode and decode scalar types and <b>NULL</b>. The JSON standard
     *                        only supports these values when they are nested inside an array or an object.
     *                        </p>
     * @param bool   $assoc   [optional] <p>
     *                        When <b>TRUE</b>, returned objects will be converted into
     *                        associative arrays.
     *                        </p>
     * @param int    $depth   [optional] <p>
     *                        User specified recursion depth.
     *                        </p>
     * @param int    $options [optional] <p>
     *                        Bitmask of JSON decode options. Currently only
     *                        <b>JSON_BIGINT_AS_STRING</b>
     *                        is supported (default is to cast large integers as floats)
     *                        </p>
     *
     *
     * @return mixed
     *               <p>The value encoded in <i>json</i> in appropriate PHP type. Values true, false and
     *               null (case-insensitive) are returned as <b>TRUE</b>, <b>FALSE</b> and <b>NULL</b> respectively.
     *               <b>NULL</b> is returned if the <i>json</i> cannot be decoded or if the encoded data
     *               is deeper than the recursion limit.</p>
     */
    public static function json_decode(
        string $json,
        bool $assoc = false,
        int $depth = 512,
        int $options = 0
    ) {
        $json = self::filter($json);

        if (self::$SUPPORT['json'] === false) {
            throw new \RuntimeException('ext-json: is not installed');
        }

        if ($depth < 1) {
            $depth = 1;
        }

        return \json_decode($json, $assoc, $depth, $options);
    }

    /**
     * (PHP 5 &gt;= 5.2.0, PECL json &gt;= 1.2.0)<br/>
     * Returns the JSON representation of a value.
     *
     * EXAMPLE: <code>UTF8::json_encode(array(1, '¥', 'ä')); // '[1,"\u00a5","\u00e4"]'</code>
     *
     * @see http://php.net/manual/en/function.json-encode.php
     *
     * @param mixed $value   <p>
     *                       The <i>value</i> being encoded. Can be any type except
     *                       a resource.
     *                       </p>
     *                       <p>
     *                       All string data must be UTF-8 encoded.
     *                       </p>
     *                       <p>PHP implements a superset of
     *                       JSON - it will also encode and decode scalar types and <b>NULL</b>. The JSON standard
     *                       only supports these values when they are nested inside an array or an object.
     *                       </p>
     * @param int   $options [optional] <p>
     *                       Bitmask consisting of <b>JSON_HEX_QUOT</b>,
     *                       <b>JSON_HEX_TAG</b>,
     *                       <b>JSON_HEX_AMP</b>,
     *                       <b>JSON_HEX_APOS</b>,
     *                       <b>JSON_NUMERIC_CHECK</b>,
     *                       <b>JSON_PRETTY_PRINT</b>,
     *                       <b>JSON_UNESCAPED_SLASHES</b>,
     *                       <b>JSON_FORCE_OBJECT</b>,
     *                       <b>JSON_UNESCAPED_UNICODE</b>. The behaviour of these
     *                       constants is described on
     *                       the JSON constants page.
     *                       </p>
     * @param int   $depth   [optional] <p>
     *                       Set the maximum depth. Must be greater than zero.
     *                       </p>
     *
     *
     * @return false|string
     *                      <p>A JSON encoded <strong>string</strong> on success or<br>
     *                      <strong>FALSE</strong> on failure.</p>
     */
    public static function json_encode($value, int $options = 0, int $depth = 512)
    {
        $value = self::filter($value);

        if (self::$SUPPORT['json'] === false) {
            throw new \RuntimeException('ext-json: is not installed');
        }

        if ($depth < 1) {
            $depth = 1;
        }

        return \json_encode($value, $options, $depth);
    }

    /**
     * Checks whether JSON is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function json_loaded(): bool
    {
        return \function_exists('json_decode');
    }

    /**
     * Makes string's first char lowercase.
     *
     * EXAMPLE: <code>UTF8::lcfirst('ÑTËRNÂTIÔNÀLIZÆTIØN'); // ñTËRNÂTIÔNÀLIZÆTIØN</code>
     *
     * @param string      $str                           <p>The input string</p>
     * @param string      $encoding                      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     *                <p>The resulting string.</p>
     */
    public static function lcfirst(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        if ($clean_utf8) {
            $str = self::clean($str);
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($encoding === 'UTF-8') {
            // ASCII: upper- and lowercase letters differ in one bit
            if ($lang === null && $str !== '' && $str[0] < "\x80") {
                return $str[0] >= 'A' && $str[0] <= 'Z' ? ($str[0] | "\x20") . \substr($str, 1) : $str;
            }

            $str_part_one = (string) \mb_substr($str, 0, 1, 'UTF-8');
            $length = \strlen($str_part_one);
            $str_part_two = \strncmp($str, $str_part_one, $length) === 0
                ? (string) \substr($str, $length) // "mb_substr()" replaces invalid bytes (PHP 8.3+)
                : (string) \mb_substr($str, 1, null, 'UTF-8');
        } else {
            $str_part_one = (string) self::substr($str, 0, 1, $encoding);
            $str_utf8 = self::convert_string($str_part_one, $encoding, 'UTF-8');

            return self::result_in_encoding(
                self::strtolower($str_utf8, 'UTF-8', false, $lang, $try_to_keep_the_string_length),
                $encoding,
                $str_part_one,
                $str_utf8
            ) . self::substr($str, 1, null, $encoding);
        }

        return self::strtolower($str_part_one, 'UTF-8', false, $lang, $try_to_keep_the_string_length) . $str_part_two;
    }

    /**
     * Lowercase for all words in the string.
     *
     * @param string      $str                           <p>The input string.</p>
     * @param string[]    $exceptions                    [optional] <p>Exclusion for some words.</p>
     * @param string      $char_list                     [optional] <p>Additional chars that contains to words and do
     *                                                   not start a new word.</p>
     * @param string      $encoding                      [optional] <p>Set the charset.</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     */
    public static function lcwords(
        string $str,
        array $exceptions = [],
        string $char_list = '',
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // "UTF8::str_to_words()" needs UTF-8
                foreach ($exceptions as $key => $word) {
                    $exceptions[$key] = self::convert_string((string) $word, $encoding, 'UTF-8');
                }

                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::lcwords(
                        $str_utf8,
                        $exceptions,
                        self::convert_string($char_list, $encoding, 'UTF-8'),
                        'UTF-8',
                        $clean_utf8,
                        $lang,
                        $try_to_keep_the_string_length
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        $words = self::str_to_words($str, $char_list);
        $use_exceptions = $exceptions !== [];

        $words_str = '';
        foreach ($words as $word) {
            if (
                !$use_exceptions
                ||
                !\in_array($word, $exceptions, true)
            ) {
                $words_str .= self::lcfirst($word, 'UTF-8', $clean_utf8, $lang, $try_to_keep_the_string_length);
            } else {
                $words_str .= $word;
            }
        }

        return $words_str;
    }

    /**
     * Calculate Levenshtein distance between two strings.
     *
     * For better performance, in a real application with a single input string
     * matched against many strings from a database, you will probably want to pre-
     * encode the input only once and use \levenshtein().
     *
     * Source: https://github.com/KEINOS/mb_levenshtein
     *
     * @see https://www.php.net/manual/en/function.levenshtein
     *
     * @param string $str1            <p>One of the strings being evaluated for Levenshtein distance.</p>
     * @param string $str2            <p>One of the strings being evaluated for Levenshtein distance.</p>
     * @param int    $insertionCost   [optional] <p>Defines the cost of insertion.</p>
     * @param int    $replacementCost [optional] <p>Defines the cost of replacement.</p>
     * @param int    $deletionCost    [optional] <p>Defines the cost of deletion.</p>
     *
     * @return int
     */
    public static function levenshtein(
        string $str1,
        string $str2,
        int $insertionCost = 1,
        int $replacementCost = 1,
        int $deletionCost = 1
    ): int {
        $result = ASCII::to_ascii_remap($str1, $str2);

        return \levenshtein($result[0], $result[1], $insertionCost, $replacementCost, $deletionCost);
    }

    /**
     * Strip whitespace or other characters from the beginning of a UTF-8 string.
     *
     * EXAMPLE: <code>UTF8::ltrim('　中文空白　 '); // '中文空白　 '</code>
     *
     * @param string      $str      <p>The string to be trimmed</p>
     * @param string|null $chars    <p>Optional characters to be stripped</p>
     * @param string      $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return string the string with unwanted characters stripped from the left
     */
    public static function ltrim(string $str = '', ?string $chars = null, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::ltrim($str_utf8, $chars === null ? null : self::convert_string($chars, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '') {
            return '';
        }

        if ($chars === null) {
            // invalid UTF-8: "", like "mb_ereg_replace()" and "preg_replace()" before
            if (\preg_match('//u', $str) !== 1) {
                return '';
            }

            // INFO: ASCII whitespace via "ltrim()"; PCRE only if a multibyte whitespace char can be at the start
            //       (lead byte \xC2, \xE1, \xE2 or \xE3): about 50 times faster than "mb_ereg_replace()" for 2 KB
            $str = \ltrim($str, " \t\n\r\x0B\x0C");
            if ($str !== '' && \strpos("\xC2\xE1\xE2\xE3", $str[0]) !== false) {
                $str = (string) \preg_replace('/^' . self::TRIM_WHITESPACE . '+/u', '', $str);
            }

            return $str;
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            /** @noinspection PregQuoteUsageInspection */
            $chars = \preg_quote($chars);
            $pattern = "^[{$chars}]+";

            return self::mb_ereg_replace_utf8($pattern, '', $str);
        }

        $chars = \preg_quote($chars, '/');
        $pattern = "^[{$chars}]+";

        return self::regex_replace($str, $pattern, '');
    }

    /**
     * Returns the UTF-8 character with the maximum code point in the given data.
     *
     * EXAMPLE: <code>UTF8::max('abc-äöü-中文空白'); // 'ø'</code>
     *
     * @param string|string[] $arg <p>A UTF-8 encoded string or an array of such strings.</p>
     *
     *
     * @return string|null the character with the highest code point than others, returns null on failure or empty input
     */
    public static function max($arg)
    {
        if (\is_array($arg)) {
            $arg = \implode('', $arg);
        }

        $codepoints = self::codepoints($arg);
        if ($codepoints === []) {
            return null;
        }

        $codepoint_max = \max($codepoints);

        return self::chr((int) $codepoint_max);
    }

    /**
     * Calculates and returns the maximum number of bytes taken by any
     * UTF-8 encoded character in the given string.
     *
     * EXAMPLE: <code>UTF8::max_chr_width('Intërnâtiônàlizætiøn'); // 2</code>
     *
     * @param string $str <p>The original Unicode string.</p>
     *
     *
     * @return int
     *             <p>Max byte lengths of the given chars.</p>
     *
     * @phpstan-return 0|1|2|3|4
     */
    public static function max_chr_width(string $str): int
    {
        $bytes = self::chr_size_list($str);
        if ($bytes !== []) {
            return (int) \max($bytes);
        }

        return 0;
    }

    /**
     * The chars of Oniguruma's "[[:lower:]]", "[[:upper:]]", "[[:alpha:]]" or "[[:alnum:]]" (mbregex) as a PCRE char
     * class: PCRE's classes of the same names lack e.g. "ª", "Ⅷ" and the vowel signs of Indic scripts, and its
     * "[[:alnum:]]" has "½".
     *
     * @param string $name <p>"lower", "upper", "alpha" or "alnum"</p>
     *
     * @return string
     */
    private static function regex_class(string $name): string
    {
        if (self::$REGEX_CLASSES === null) {
            /** @var array{lower: string, upper: string, alpha: string} $classes */
            $classes = self::getData('regex_classes');
            self::$REGEX_CLASSES = $classes;
        }

        return $name === 'alnum'
            ? '[' . self::$REGEX_CLASSES['alpha'] . '\p{Nd}]'
            : '[' . self::$REGEX_CLASSES[$name] . ']';
    }

    /**
     * "mb_ereg_match()" for UTF-8: "mb_ereg_*()" / "mb_split()" read the pattern and the string in
     * "mb_regex_encoding()", which the application may have changed (or not let us set, see
     * "PORTABLE_UTF8__DISABLE_AUTO_ENCODING"), so it is UTF-8 for the call and restored afterwards.
     */
    private static function mb_ereg_match_utf8(string $pattern, string $str): bool
    {
        $regex_encoding = \mb_regex_encoding();
        if ($regex_encoding === 'UTF-8') {
            return \mb_ereg_match($pattern, $str);
        }

        \mb_regex_encoding('UTF-8');

        try {
            return \mb_ereg_match($pattern, $str);
        } finally {
            \mb_regex_encoding((string) $regex_encoding);
        }
    }

    /**
     * "mb_ereg_replace()" for UTF-8, see "mb_ereg_match_utf8()".
     */
    private static function mb_ereg_replace_utf8(string $pattern, string $replacement, string $str): string
    {
        $regex_encoding = \mb_regex_encoding();
        if ($regex_encoding === 'UTF-8') {
            return (string) \mb_ereg_replace($pattern, $replacement, $str);
        }

        \mb_regex_encoding('UTF-8');

        try {
            return (string) \mb_ereg_replace($pattern, $replacement, $str);
        } finally {
            \mb_regex_encoding((string) $regex_encoding);
        }
    }

    /**
     * "mb_split()" for UTF-8, see "mb_ereg_match_utf8()".
     *
     * @return false|list<string>
     */
    private static function mb_split_utf8(string $pattern, string $str)
    {
        $regex_encoding = \mb_regex_encoding();
        if ($regex_encoding === 'UTF-8') {
            return \mb_split($pattern, $str);
        }

        \mb_regex_encoding('UTF-8');

        try {
            return \mb_split($pattern, $str);
        } finally {
            \mb_regex_encoding((string) $regex_encoding);
        }
    }

    /**
     * Checks whether mbstring is available on the server.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if available, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function mbstring_loaded(): bool
    {
        return \extension_loaded('mbstring');
    }

    /**
     * Returns the UTF-8 character with the minimum code point in the given data.
     *
     * EXAMPLE: <code>UTF8::min('abc-äöü-中文空白'); // '-'</code>
     *
     * @param string|string[] $arg <strong>A UTF-8 encoded string or an array of such strings.</strong>
     *
     *
     * @return string|null
     *                     <p>The character with the lowest code point than others, returns null on failure or empty input.</p>
     */
    public static function min($arg)
    {
        if (\is_array($arg)) {
            $arg = \implode('', $arg);
        }

        $codepoints = self::codepoints($arg);
        if ($codepoints === []) {
            return null;
        }

        $codepoint_min = \min($codepoints);

        return self::chr((int) $codepoint_min);
    }

    /**
     * Normalize the encoding-"name" input.
     *
     * EXAMPLE: <code>UTF8::normalize_encoding('UTF8'); // 'UTF-8'</code>
     *
     * @param mixed $encoding <p>e.g.: ISO, UTF8, WINDOWS-1251 etc.</p>
     * @param mixed $fallback <p>e.g.: UTF-8</p>
     *
     *
     * @return mixed|string
     *                      <p>e.g.: ISO-8859-1, UTF-8, WINDOWS-1251 etc.<br>Will return a empty string as fallback (by default)</p>
     *
     * @template TNormalizeEncodingFallback
     * @phpstan-param string|TNormalizeEncodingFallback $fallback
     * @phpstan-return string|TNormalizeEncodingFallback
     */
    public static function normalize_encoding($encoding, $fallback = '')
    {
        /**
         * @psalm-suppress ImpureStaticVariable
         *
         * @var array<string,string>
         */
        static $STATIC_NORMALIZE_ENCODING_CACHE = [];

        // init
        $encoding = (string) $encoding;

        if (!$encoding) {
            return $fallback;
        }

        if (
            $encoding === 'UTF-8'
            ||
            $encoding === 'UTF8'
        ) {
            return 'UTF-8';
        }

        if (
            $encoding === '8BIT'
            ||
            $encoding === 'BINARY'
        ) {
            return 'CP850';
        }

        if (
            $encoding === 'HTML'
            ||
            $encoding === 'HTML-ENTITIES'
        ) {
            return 'HTML-ENTITIES';
        }

        if (
            $encoding === 'ISO'
            ||
            $encoding === 'ISO-8859-1'
        ) {
            return 'ISO-8859-1';
        }

        // only a fallback, for non "strict_types" usage ...
        if ($encoding === '1') {
            return $fallback;
        }

        // Keep repeated names cheap without retaining arbitrary caller input indefinitely.
        $cacheable = !isset($encoding[45]);
        if ($cacheable && isset($STATIC_NORMALIZE_ENCODING_CACHE[$encoding])) {
            return $STATIC_NORMALIZE_ENCODING_CACHE[$encoding];
        }
        if ($cacheable && \count($STATIC_NORMALIZE_ENCODING_CACHE) >= 1024) {
            $STATIC_NORMALIZE_ENCODING_CACHE = [];
        }

        if (self::$ENCODINGS === null) {
            self::$ENCODINGS = self::getData('encodings');
        }

        if (\in_array($encoding, self::$ENCODINGS, true)) {
            if ($cacheable) {
                $STATIC_NORMALIZE_ENCODING_CACHE[$encoding] = $encoding;
            }

            return $encoding;
        }

        $encoding_original = $encoding;
        $encoding = \strtoupper($encoding);
        $encoding_upper_helper = (string) \preg_replace('/[^a-zA-Z0-9]/u', '', $encoding);

        $equivalences = [
            'ISO8859'     => 'ISO-8859-1',
            'ISO88591'    => 'ISO-8859-1',
            'ISO'         => 'ISO-8859-1',
            'LATIN'       => 'ISO-8859-1',
            'LATIN1'      => 'ISO-8859-1', // Western European
            'ISO88592'    => 'ISO-8859-2',
            'LATIN2'      => 'ISO-8859-2', // Central European
            'ISO88593'    => 'ISO-8859-3',
            'LATIN3'      => 'ISO-8859-3', // Southern European
            'ISO88594'    => 'ISO-8859-4',
            'LATIN4'      => 'ISO-8859-4', // Northern European
            'ISO88595'    => 'ISO-8859-5',
            'ISO88596'    => 'ISO-8859-6', // Greek
            'ISO88597'    => 'ISO-8859-7',
            'ISO88598'    => 'ISO-8859-8', // Hebrew
            'ISO88599'    => 'ISO-8859-9',
            'LATIN5'      => 'ISO-8859-9', // Turkish
            'ISO885911'   => 'ISO-8859-11',
            'TIS620'      => 'ISO-8859-11', // Thai
            'ISO885910'   => 'ISO-8859-10',
            'LATIN6'      => 'ISO-8859-10', // Nordic
            'ISO885913'   => 'ISO-8859-13',
            'LATIN7'      => 'ISO-8859-13', // Baltic
            'ISO885914'   => 'ISO-8859-14',
            'LATIN8'      => 'ISO-8859-14', // Celtic
            'ISO885915'   => 'ISO-8859-15',
            'LATIN9'      => 'ISO-8859-15', // Western European (with some extra chars e.g. €)
            'ISO885916'   => 'ISO-8859-16',
            'LATIN10'     => 'ISO-8859-16', // Southeast European
            'CP1250'      => 'WINDOWS-1250',
            'WIN1250'     => 'WINDOWS-1250',
            'WINDOWS1250' => 'WINDOWS-1250',
            'CP1251'      => 'WINDOWS-1251',
            'WIN1251'     => 'WINDOWS-1251',
            'WINDOWS1251' => 'WINDOWS-1251',
            'CP1252'      => 'WINDOWS-1252',
            'WIN1252'     => 'WINDOWS-1252',
            'WINDOWS1252' => 'WINDOWS-1252',
            'CP1253'      => 'WINDOWS-1253',
            'WIN1253'     => 'WINDOWS-1253',
            'WINDOWS1253' => 'WINDOWS-1253',
            'CP1254'      => 'WINDOWS-1254',
            'WIN1254'     => 'WINDOWS-1254',
            'WINDOWS1254' => 'WINDOWS-1254',
            'CP1255'      => 'WINDOWS-1255',
            'WIN1255'     => 'WINDOWS-1255',
            'WINDOWS1255' => 'WINDOWS-1255',
            'CP1256'      => 'WINDOWS-1256',
            'WIN1256'     => 'WINDOWS-1256',
            'WINDOWS1256' => 'WINDOWS-1256',
            'CP1257'      => 'WINDOWS-1257',
            'WIN1257'     => 'WINDOWS-1257',
            'WINDOWS1257' => 'WINDOWS-1257',
            'CP1258'      => 'WINDOWS-1258',
            'WIN1258'     => 'WINDOWS-1258',
            'WINDOWS1258' => 'WINDOWS-1258',
            'UCS2'        => 'UCS-2',
            'UCS4'        => 'UCS-4',
            'UTF16'       => 'UTF-16',
            'UTF32'       => 'UTF-32',
            'UTF8'        => 'UTF-8',
            'UTF'         => 'UTF-8',
            'UTF7'        => 'UTF-7',
            '8BIT'        => 'CP850',
            'BINARY'      => 'CP850',
        ];

        if (!empty($equivalences[$encoding_upper_helper])) {
            $encoding = $equivalences[$encoding_upper_helper];
        }

        if ($cacheable) {
            $STATIC_NORMALIZE_ENCODING_CACHE[$encoding_original] = $encoding;
        }

        return $encoding;
    }

    /**
     * Standardize line ending to unix-like.
     *
     * @param string          $str      <p>The input string.</p>
     * @param string|string[] $replacer <p>The replacer char e.g. "\n" (Linux) or "\r\n" (Windows). You can also use \PHP_EOL
     *                                  here.</p>
     *
     *
     * @return string
     *                <p>A string with normalized line ending.</p>
     */
    public static function normalize_line_ending(string $str, $replacer = "\n"): string
    {
        return \str_replace(["\r\n", "\r", "\n"], $replacer, $str);
    }

    /**
     * Normalize some MS Word special characters.
     *
     * EXAMPLE: <code>UTF8::normalize_msword('„Abcdef…”'); // '"Abcdef..."'</code>
     *
     * @param string $str <p>The string to be normalized.</p>
     *
     *
     * @return string
     *                <p>A string with normalized characters for commonly used chars in Word documents.</p>
     */
    public static function normalize_msword(string $str): string
    {
        return ASCII::normalize_msword($str);
    }

    /**
     * Normalize the whitespace.
     *
     * EXAMPLE: <code>UTF8::normalize_whitespace("abc-\xc2\xa0-öäü-\xe2\x80\xaf-\xE2\x80\xAC", true); // "abc-\xc2\xa0-öäü- -"</code>
     *
     * @param string $str                          <p>The string to be normalized.</p>
     * @param bool   $keep_non_breaking_space      [optional] <p>Set to true, to keep non-breaking-spaces.</p>
     * @param bool   $keep_bidi_unicode_controls   [optional] <p>Set to true, to keep non-printable (for the web)
     *                                             bidirectional text chars.</p>
     * @param bool   $normalize_control_characters [optional] <p>Set to true, to convert e.g. LINE-, PARAGRAPH-SEPARATOR with "\n" and LINE TABULATION with "\t".</p>
     *
     *
     * @return string
     *                <p>A string with normalized whitespace.</p>
     */
    public static function normalize_whitespace(
        string $str,
        bool $keep_non_breaking_space = false,
        bool $keep_bidi_unicode_controls = false,
        bool $normalize_control_characters = false
    ): string {
        return ASCII::normalize_whitespace(
            $str,
            $keep_non_breaking_space,
            $keep_bidi_unicode_controls,
            $normalize_control_characters
        );
    }

    /**
     * Calculates Unicode code point of the given UTF-8 encoded character.
     *
     * @see UTF8::chr() Opposite operation
     *
     * EXAMPLE: <code>UTF8::ord('☃'); // 0x2603</code>
     *
     * @param string $chr      <p>The character of which to calculate code point (of a longer string: the first one).</p>
     * @param string $encoding [optional] <p>The encoding of the character. A valid UTF-8 character is also accepted with
     *                         another encoding: 63 ("?") if that encoding does not have it. Default is UTF-8</p>
     *
     *
     * @return int
     *             <p>Unicode code point of the given character, 0 for an empty string or an unknown encoding.<br>
     *             An invalid UTF-8 byte sequence gives the value of its first byte (0x80 to 0xFF).</p>
     */
    public static function ord($chr, string $encoding = 'UTF-8'): int
    {
        // init
        $chr = (string) $chr;

        if ($encoding !== 'UTF-8') {
            return self::ord_in_encoding($chr, $encoding);
        }

        // UTF-8: computed, not cached (no difference in a typical request, see
        // "voku/portable-utf8-benchmark")

        if (!isset($chr[1])) {
            // "" and one byte (also with "mbstring.func_overload")
            return $chr === '' ? 0 : \ord($chr);
        }

        $first = \ord($chr[0]);
        if ($first < 0xC2 || $first > 0xF4) {
            return $first;
        }

        // the 6 bits of a continuation byte (0x80 to 0xBF): above 0x3F for any other byte
        $second = \ord($chr[1]) ^ 0x80;
        if ($second > 0x3F) {
            return $first;
        }

        if ($first < 0xE0) {
            return ($first & 0x1F) << 6 | $second;
        }

        $third = \ord($chr[2] ?? "\0") ^ 0x80;
        if ($third > 0x3F) {
            return $first;
        }

        if ($first < 0xF0) {
            $code_point = ($first & 0x0F) << 12 | $second << 6 | $third;

            return $code_point < 0x800 ? $first : $code_point;
        }

        $fourth = \ord($chr[3] ?? "\0") ^ 0x80;
        $code_point = ($first & 0x07) << 18 | $second << 12 | $third << 6 | $fourth;

        return $fourth > 0x3F || $code_point < 0x10000 || $code_point > 0x10FFFF ? $first : $code_point;
    }

    /**
     * "UTF8::ord()" for an encoding other than UTF-8.
     *
     * @param string $chr
     * @param string $encoding
     *
     * @return int
     */
    private static function ord_in_encoding(string $chr, string $encoding): int
    {
        if ($encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding === 'UTF-8') {
                return self::ord($chr);
            }
        }

        if (!self::is_utf8_string($chr)) {
            // these are ASCII texts, so a broken sequence is none of them
            $is_text_encoding = \in_array($encoding, ['HTML-ENTITIES', 'JSON', 'BASE64'], true);

            return self::ord($is_text_encoding ? $chr : self::convert_chr($chr, $encoding, 'UTF-8') ?? '');
        }

        $code_point = self::ord($chr);
        $converted = self::convert_chr((string) self::chr($code_point), 'UTF-8', $encoding);
        if ($converted === null) {
            return 0;
        }

        // "?" is the default "mb_substitute_character()"
        return $converted === '?' ? 0x3F : $code_point;
    }

    /**
     * Parses the string into an array (into the the second parameter).
     *
     * WARNING: Unlike "parse_str()", this method does not (re-)place variables in the current scope,
     *          if the second parameter is not set!
     *
     * EXAMPLE: <code>
     * UTF8::parse_str('Iñtërnâtiônéàlizætiøn=測試&arr[]=foo+測試&arr[]=ການທົດສອບ', $array);
     * echo $array['Iñtërnâtiônéàlizætiøn']; // '測試'
     * </code>
     *
     * @see http://php.net/manual/en/function.parse-str.php
     *
     * @param string               $str        <p>The input string.</p>
     * @param array<int|string, mixed> $result <p>The result will be returned into this reference parameter.</p>
     * @param bool                 $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return bool
     *              <p>Will return <strong>false</strong> if php can't parse the string and we haven't any $result.</p>
     */
    public static function parse_str(string $str, &$result, bool $clean_utf8 = false): bool
    {
        if ($clean_utf8) {
            $str = self::clean($str);
        }

        if (self::$SUPPORT['mbstring'] === true && \mb_internal_encoding() === 'UTF-8') {
            // "mb_parse_str()" converts the values to mb_internal_encoding()
            $return = \mb_parse_str($str, $result);

            return $return !== false && $result !== [];
        }

        /**
         * @psalm-suppress ImpureFunctionCall - we use the second parameter, so we don't change variables by magic
         */
        \parse_str($str, $result);

        return $result !== [];
    }

    /**
     * Checks if \u modifier is available that enables Unicode support in PCRE.
     *
     *
     * @return bool
     *              <p>
     *              <strong>true</strong> if support is available,<br>
     *              <strong>false</strong> otherwise
     *              </p>
     */
    public static function pcre_utf8_support(): bool
    {
        /** @noinspection PhpUsageOfSilenceOperatorInspection */
        return (bool) @\preg_match('//u', '');
    }

    /**
     * Create an array containing a range of UTF-8 characters.
     *
     * EXAMPLE: <code>UTF8::range('κ', 'ζ'); // array('κ', 'ι', 'θ', 'η', 'ζ',)</code>
     *
     * @param int|string $var1      <p>A numeric ("0" is U+0000, not the digit) or hexadecimal ("U+0041" or 4 to 6 digits)
     *                              code point, or a UTF-8 character to start from.</p>
     * @param int|string $var2      <p>The same, to end at.</p>
     * @param bool       $use_ctype <p>use ctype to detect numeric and hexadecimal, otherwise we will use a simple
     *                              "is_numeric"</p>
     * @param string     $encoding  [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param float|int  $step      [optional] <p>
     *                              If a step value is given, it will be used as the
     *                              increment between elements in the sequence. step
     *                              should be given as a positive number. If not specified,
     *                              step will default to 1.
     *                              </p>
     *
     *
     * @return list<string>
     */
    public static function range(
        $var1,
        $var2,
        bool $use_ctype = true,
        string $encoding = 'UTF-8',
        $step = 1
    ): array {
        if ($step !== 1) {
            /**
             * @psalm-suppress RedundantConditionGivenDocblockType
             * @psalm-suppress DocblockTypeContradiction
             * @phpstan-ignore-next-line | ignore wrong inputs
             */
            if (!\is_numeric($step)) {
                throw new \InvalidArgumentException('$step need to be a number, type given: ' . \gettype($step));
            }

            /**
             * @psalm-suppress RedundantConditionGivenDocblockType - false-positive from psalm?
             */
            if ($step <= 0) {
                throw new \InvalidArgumentException('$step need to be a positive number, given: ' . $step);
            }
        }

        if ($use_ctype && self::$SUPPORT['ctype'] === false) {
            throw new \RuntimeException('ext-ctype: is not installed');
        }

        // "0050" is hexadecimal next to "004A" or "U+0041", otherwise decimal
        $is_hex = $use_ctype && (self::is_hex_code_point($var1) || self::is_hex_code_point($var2));
        // "1" is the digit next to a character ("z"), otherwise the code point
        $is_digit = $use_ctype && !$is_hex && !(
            (\is_int($var1) || \ctype_digit((string) $var1))
            &&
            (\is_int($var2) || \ctype_digit((string) $var2))
        );
        $start = self::range_code_point($var1, $use_ctype, $is_hex, $is_digit);
        $end = self::range_code_point($var2, $use_ctype, $is_hex, $is_digit);
        if ($start === null || $end === null) {
            return [];
        }

        $array = [];
        foreach (\range($start, $end, $step) as $i) {
            $chr = self::chr((int) $i, $encoding);
            if ($chr !== null) {
                $array[] = $chr;
            }
        }

        return $array;
    }

    /**
     * The code point of one end of "UTF8::range()".
     *
     * @param int|string $var
     * @param bool       $use_ctype
     * @param bool       $is_hex
     * @param bool       $is_digit  <p>a string with one digit is this character</p>
     *
     * @return int|null null for empty input
     */
    private static function range_code_point($var, bool $use_ctype, bool $is_hex, bool $is_digit)
    {
        if (\is_int($var)) {
            return $var;
        }

        $var = (string) $var;
        if ($var === '') {
            return null;
        }

        $code_point = $is_hex ? self::hex_to_int($var) : false;
        if ($code_point !== false) {
            return $code_point;
        }

        if (
            !($is_digit && !isset($var[1]))
            &&
            ($use_ctype ? \ctype_digit($var) : \is_numeric($var))
        ) {
            return (int) $var;
        }

        return self::ord($var);
    }

    /**
     * Whether it is a code point like "U+0041" or "004A" ("0041" can also be decimal).
     *
     * @param int|string $var
     *
     * @return bool
     */
    private static function is_hex_code_point($var): bool
    {
        return !\ctype_digit((string) $var) && self::hex_to_int((string) $var) !== false;
    }

    /**
     * Get data from an array via array like string.
     *
     * EXAMPLE: <code>$array['foo'][123] = 'lall'; UTF8::getUrlParamFromArray('foo[123]', $array); // 'lall'</code>
     *
     * @param array<array-key, mixed> $data
     *
     * @return mixed
     */
    public static function getUrlParamFromArray(string $param, array $data)
    {
        /**
         * @param array<array-key, mixed> $searchArray
         * @param array<array-key, mixed> $array
         *
         * @return mixed
         */
        $getUrlArgFromArrayHelper = static function (array $searchArray, array $array) use (&$getUrlArgFromArrayHelper) {
            foreach ($searchArray as $key => $value) {
                if (isset($array[$key])) {
                    if (\is_array($value) && \is_array($array[$key])) {
                        return $getUrlArgFromArrayHelper($value, $array[$key]);
                    }

                    return $array[$key];
                }
            }

            return null;
        };

        /**
         * @param string $string
         * @return array|null
         */
        $getUrlKeyArgsFromString = static function (string $string) {
            if (!self::str_contains($string, '?')) {
                $string = '?' . $string;
            }

            $args = parse_url($string, PHP_URL_QUERY);
            if ($args) {
                $query = [];
                parse_str($args, $query);

                return $query;
            }

            return null;
        };

        if (isset($data[$param])) {
            return $data[$param];
        }

        $paramKeys = $getUrlKeyArgsFromString($param);
        if ($paramKeys !== null) {
            return $getUrlArgFromArrayHelper($paramKeys, $data);
        }

        return null;
    }

    /**
     * Multi decode HTML entity + fix urlencoded-win1252-chars.
     *
     * EXAMPLE: <code>UTF8::rawurldecode('tes%20öäü%20\u00edtest+test'); // 'tes öäü ítest+test'</code>
     *
     * e.g:
     * 'test+test'                     => 'test+test'
     * 'D&#252;sseldorf'               => 'Düsseldorf'
     * 'D%FCsseldorf'                  => 'Düsseldorf'
     * 'D&#xFC;sseldorf'               => 'Düsseldorf'
     * 'D%26%23xFC%3Bsseldorf'         => 'Düsseldorf'
     * 'DÃ¼sseldorf'                   => 'Düsseldorf'
     * 'D%C3%BCsseldorf'               => 'Düsseldorf'
     * 'D%C3%83%C2%BCsseldorf'         => 'Düsseldorf'
     * 'D%25C3%2583%25C2%25BCsseldorf' => 'Düsseldorf'
     *
     * @param string $str          <p>The input string.</p>
     * @param bool   $multi_decode <p>Decode as often as possible.</p>
     *
     *
     * @return string
     *                <p>The decoded URL, as a string.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function rawurldecode(string $str, bool $multi_decode = true): string
    {
        if ($str === '') {
            return '';
        }

        $str_input = $str;
        $str = self::urldecode_unicode_helper($str);

        do {
            $str_compare = $str;

            // INFO: "to_utf8()" always starts with a PCRE call, so "preg_last_error()" is about this step only
            $str = self::to_utf8($str);
            if (\preg_last_error() === \PREG_NO_ERROR) {
                $str = self::html_entity_decode($str, \ENT_QUOTES | \ENT_HTML5);
            }

            if (\preg_last_error() !== \PREG_NO_ERROR) {
                // INFO: PCRE failed (e.g. "pcre.backtrack_limit"): the input is returned unchanged (before: "" or a
                //       partly decoded string, and a later PCRE call reset "preg_last_error()"), and without another
                //       PCRE call, so that "preg_last_error()" tells the caller about it
                return $str_input;
            }

            // INFO: "\rawurldecode()" always returns a new string, so it's only called if there is a "%" (the loop
            //       holds the string of the last step, too); "to_utf8()" and "html_entity_decode()" return a string
            //       without anything to change as it is
            if (\strpos($str, '%') !== false) {
                $str = \rawurldecode($str);
            }
        } while ($multi_decode && $str_compare !== $str);

        return self::fix_simple_utf8($str);
    }

    /**
     * Reset "preg_last_error()" to "PREG_NO_ERROR" (a successful PCRE call does it).
     *
     * @return bool
     *              <p>false, if even this PCRE call failed</p>
     *
     * @phpstan-impure - it resets "preg_last_error()"
     */
    private static function reset_preg_last_error(): bool
    {
        return \preg_match('/^/', '') === 1;
    }

    /**
     * Replaces all occurrences of $pattern in $str by $replacement.
     *
     * @param string $str         <p>The input string.</p>
     * @param string $pattern     <p>The regular expression pattern.</p>
     * @param string $replacement <p>The string to replace with.</p>
     * @param string $options     [optional] <p>Matching conditions to be used.</p>
     * @param string $delimiter   [optional] <p>Delimiter the the regex. Default: '/'</p>
     * @param string $encoding    [optional] <p>The encoding of $str, $pattern and $replacement. Default is UTF-8</p>
     *
     *
     * @return string
     */
    public static function regex_replace(
        string $str,
        string $pattern,
        string $replacement,
        string $options = '',
        string $delimiter = '/',
        string $encoding = 'UTF-8'
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::regex_replace(
                        $str_utf8,
                        self::convert_string($pattern, $encoding, 'UTF-8'),
                        self::convert_string($replacement, $encoding, 'UTF-8'),
                        $options,
                        $delimiter
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($options === 'msr') {
            $options = 'ms';
        }

        // fallback
        if (!$delimiter) {
            $delimiter = '/';
        }

        return (string) \preg_replace(
            $delimiter . $pattern . $delimiter . 'u' . $options,
            $replacement,
            $str
        );
    }

    /**
     * Remove the BOM from UTF-8 / UTF-16 / UTF-32 strings.
     *
     * All BOMs at the start of the string are removed, also a run of them (e.g. "\xEF\xBB\xBF\xEF\xBB\xBF"), in
     * linear time.
     *
     * EXAMPLE: <code>UTF8::remove_bom("\xEF\xBB\xBFΜπορώ να"); // 'Μπορώ να'</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return string
     *                <p>A string without UTF-BOM.</p>
     */
    public static function remove_bom(string $str): string
    {
        if ($str === '') {
            return '';
        }

        // INFO: the list is checked again until no BOM is left (before, every BOM of the list was removed at most once
        //       per call); only an offset is moved, so the string is copied once at most
        $str_length = self::strlen_in_byte($str);
        $offset = 0;
        do {
            $offset_before = $offset;

            // INFO: every BOM of the list starts with one of these bytes, so most strings need no "substr_compare()"
            //       ("strspn()" also works at the end of the string, and "mbstring.func_overload" does not change it)
            if (\strspn($str, "\xEF\xC3\x00\x20\xFF\xFE", $offset, 1) === 0) {
                break;
            }

            foreach (self::$BOM as $bom_string => $bom_byte_length) {
                if (
                    $offset + $bom_byte_length <= $str_length
                    &&
                    \substr_compare($str, (string) $bom_string, $offset, $bom_byte_length) === 0
                ) {
                    $offset += $bom_byte_length;

                    // start again with the first BOM of the list (the UTF-32 BOMs come before the UTF-16 BOMs), so
                    // that e.g. the UTF-16 (LE) BOM does not take the start of an UTF-32 (LE) BOM
                    break;
                }
            }
        } while ($offset !== $offset_before);

        if ($offset === 0) {
            return $str;
        }

        // INFO: with a length, so that a string of only BOMs gives "" (with "mbstring.func_overload", "mb_substr()" gives
        //       false for an offset at the end)
        return self::substr_in_byte($str, $offset, $str_length - $offset);
    }

    /**
     * Removes duplicate occurrences of a string in another string.
     *
     * EXAMPLE: <code>UTF8::remove_duplicates('öäü-κόσμεκόσμε-äöü', 'κόσμε'); // 'öäü-κόσμε-äöü'</code>
     *
     * @param string          $str  <p>The base string.</p>
     * @param string|string[] $what <p>String to search for in the base string.</p>
     *
     *
     * @return string
     *                <p>A string with removed duplicates.</p>
     */
    public static function remove_duplicates(string $str, $what = ' '): string
    {
        if (\is_string($what)) {
            $what = [$what];
        }

        /**
         * @psalm-suppress RedundantConditionGivenDocblockType
         * @phpstan-ignore-next-line | ignore wrong inputs
         */
        if (\is_array($what)) {
            foreach ($what as $item) {
                // possessive, so that PCRE does not run out of its stack for thousands of repetitions
                $str = (string) \preg_replace('/(' . \preg_quote($item, '/') . ')++/u', '$1', $str);
            }
        }

        return $str;
    }

    /**
     * Remove html via "strip_tags()" from the string.
     *
     * @param string $str            <p>The input string.</p>
     * @param string $allowable_tags [optional] <p>You can use the optional second parameter to specify tags which
     *                               should not be stripped. Default: null
     *                               </p>
     *
     *
     * @return string
     *                <p>A string with without html tags.</p>
     */
    public static function remove_html(string $str, string $allowable_tags = ''): string
    {
        return \strip_tags($str, $allowable_tags);
    }

    /**
     * Remove all breaks [<br> | \r\n | \r | \n | ...] from the string.
     *
     * @param string $str         <p>The input string.</p>
     * @param string $replacement [optional] <p>Default is a empty string.</p>
     *
     *
     * @return string
     *                <p>A string without breaks.</p>
     */
    public static function remove_html_breaks(string $str, string $replacement = ''): string
    {
        return (string) \preg_replace("#/\r\n|\r|\n|<br.*/?>#isU", $replacement, $str);
    }

    /**
     * Remove invisible characters from a string.
     *
     * e.g.: This prevents sandwiching null characters between ascii characters, like Java\0script.
     *
     * EXAMPLE: <code>UTF8::remove_invisible_characters("κόσ\0με"); // 'κόσμε'</code>
     *
     * copy&paste from https://github.com/bcit-ci/CodeIgniter/blob/develop/system/core/Common.php
     *
     * @param string $str                           <p>The input string.</p>
     * @param bool   $url_encoded                   [optional] <p>
     *                                              Try to remove url encoded control character.
     *                                              WARNING: maybe contains false-positives e.g. aa%0Baa -> aaaa.
     *                                              <br>
     *                                              Default: false
     *                                              </p>
     * @param string $replacement                   [optional] <p>The replacement character.</p>
     * @param bool   $keep_basic_control_characters [optional] <p>Keep control characters like [LRM] or [LSEP].</p>
     *
     *
     * @return string
     *                <p>A string without invisible chars.</p>
     */
    public static function remove_invisible_characters(
        string $str,
        bool $url_encoded = false,
        string $replacement = '',
        bool $keep_basic_control_characters = true
    ): string {
        return ASCII::remove_invisible_characters(
            $str,
            $url_encoded,
            $replacement,
            $keep_basic_control_characters
        );
    }

    /**
     * Returns a new string with the prefix $substring removed, if present.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $substring <p>The prefix to remove.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     *                <p>A string without the prefix $substring.</p>
     */
    public static function remove_left(
        string $str,
        string $substring,
        string $encoding = 'UTF-8'
    ): string {
        return self::str_replace_beginning($str, $substring, '');
    }

    /**
     * Returns a new string with the suffix $substring removed, if present.
     *
     * @param string $str
     * @param string $substring <p>The suffix to remove.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     *                <p>A string having a $str without the suffix $substring.</p>
     */
    public static function remove_right(
        string $str,
        string $substring,
        string $encoding = 'UTF-8'
    ): string {
        return self::str_replace_ending($str, $substring, '');
    }

    /**
     * Returns a new string with the suffix $substring removed, if present and case-insensitive.
     *
     * @param string $str
     * @param string $substring <p>The suffix to remove.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     *                <p>A string having a $str without the suffix $substring.</p>
     */
    public static function remove_iright(
        string $str,
        string $substring,
        string $encoding = 'UTF-8'
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($substring !== '' && self::str_iends_with($str, $substring, $encoding)) {
            if ($encoding === 'UTF-8') {
                // by bytes, because "mb_substr()" makes "?" of invalid bytes in the rest
                $length = \count(self::str_split_invalid_utf8($substring));
                $end = \array_slice(self::str_split_invalid_utf8((string) self::substr_in_byte($str, -4 * $length)), -$length);

                return (string) self::substr_in_byte($str, 0, -self::strlen_in_byte(\implode('', $end)));
            }

            return (string) self::substr(
                $str,
                0,
                (int) self::strlen($str, $encoding) - (int) self::strlen($substring, $encoding),
                $encoding
            );
        }

        return $str;
    }

    /**
     * Returns a new string with the prefix $substring removed, if present and case-insensitive.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $substring <p>The prefix to remove.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     *                <p>A string without the prefix $substring.</p>
     */
    public static function remove_ileft(
        string $str,
        string $substring,
        string $encoding = 'UTF-8'
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        // in UTF-8: $encoding may not have the uppercase letter
        [$str_utf8, $substring_utf8] = self::to_comparable_utf8($str, $substring, $encoding, false);
        $length = (int) \mb_strlen($substring_utf8, 'UTF-8');
        $start = (string) \mb_substr($str_utf8, 0, $length, 'UTF-8');
        if (
            $substring !== ''
            &&
            \mb_strlen($start, 'UTF-8') === $length
            &&
            self::strcmp(self::strtocasefold($start), self::strtocasefold($substring_utf8)) === 0
        ) {
            if ($encoding === 'UTF-8') {
                // by bytes, because "mb_substr()" makes "?" of invalid bytes in the rest
                $start = \array_slice(self::str_split_invalid_utf8((string) self::substr_in_byte($str, 0, 4 * $length)), 0, $length);

                return (string) self::substr_in_byte($str, self::strlen_in_byte(\implode('', $start)));
            }

            return (string) self::substr(
                $str,
                (int) self::strlen($substring, $encoding),
                null,
                $encoding
            );
        }

        return $str;
    }

    /**
     * Replaces all occurrences of $search in $str by $replacement.
     *
     * @param string $str            <p>The input string.</p>
     * @param string $search         <p>The needle to search for.</p>
     * @param string $replacement    <p>The string to replace with.</p>
     * @param bool   $case_sensitive [optional] <p>Whether or not to enforce case-sensitivity. Default: true</p>
     * @param string $encoding       [optional] <p>Set the charset for e.g. "mb_" function: only used to ignore the case</p>
     *
     *
     * @return string
     *                <p>A string with replaced parts.</p>
     */
    public static function replace(
        string $str,
        string $search,
        string $replacement,
        bool $case_sensitive = true,
        string $encoding = 'UTF-8'
    ): string {
        if ($case_sensitive) {
            return \str_replace($search, $replacement, $str);
        }

        return self::replace_all($str, [$search], $replacement, false, $encoding);
    }

    /**
     * Replaces all occurrences of $search in $str by $replacement.
     *
     * @param string          $str            <p>The input string.</p>
     * @param string[]        $search         <p>The elements to search for.</p>
     * @param string|string[] $replacement    <p>The string to replace with.</p>
     * @param bool            $case_sensitive [optional] <p>Whether or not to enforce case-sensitivity. Default: true</p>
     * @param string          $encoding       [optional] <p>Set the charset for e.g. "mb_" function: only used to ignore the case</p>
     *
     *
     * @return string
     *                <p>A string with replaced parts.</p>
     */
    public static function replace_all(
        string $str,
        array $search,
        $replacement,
        bool $case_sensitive = true,
        string $encoding = 'UTF-8'
    ): string {
        if ($case_sensitive) {
            return \str_replace($search, $replacement, $str);
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $to_utf8 = static function ($str) use ($encoding): string {
                    return self::convert_string((string) $str, $encoding, 'UTF-8');
                };
                $str_utf8 = $to_utf8($str);
                $search_utf8 = \array_map($to_utf8, $search);

                if (
                    \strpos(\implode('', $search_utf8), "\u{FFFD}") !== false
                    &&
                    self::strlen($str_utf8) === \strlen($str)
                ) {
                    // one byte for each character: a byte that $encoding does not define gets a character of its own,
                    // as it is only the same as itself
                    $characters = [];
                    foreach (\array_unique(\str_split($str . \implode('', $search) . \implode('', (array) $replacement))) as $byte) {
                        $chr = $to_utf8($byte);
                        $characters[$byte] = $chr === '' || $chr === "\u{FFFD}" ? (string) self::chr(0x10FF00 + \ord($byte)) : $chr;
                    }
                    $to_characters = static function ($str) use ($characters): string {
                        return \strtr((string) $str, $characters);
                    };

                    return \strtr(
                        self::str_ireplace(
                            \array_map($to_characters, $search),
                            \is_array($replacement) ? \array_map($to_characters, $replacement) : $to_characters($replacement),
                            $to_characters($str)
                        ),
                        \array_flip($characters)
                    );
                }

                return self::result_in_encoding(
                    self::str_ireplace(
                        $search_utf8,
                        \is_array($replacement) ? \array_map($to_utf8, $replacement) : $to_utf8($replacement),
                        $str_utf8
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        return self::str_ireplace($search, $replacement, $str);
    }

    /**
     * Replace every invalid UTF-8 byte sequence with U+FFFD (�), like a browser does it.
     *
     * The invalid sequences are replaced like by the UTF-8 decoder of the WHATWG Encoding Standard (one U+FFFD per
     * "maximal subpart", e.g. "\xF0\x9F" => one U+FFFD, "\xED\xA0\x80" (a surrogate) => three), so no byte is
     * removed without a replacement, and the result does not depend on "mbstring". Valid UTF-8 (also U+FFFD itself)
     * is returned as it is.
     *
     * EXAMPLE: <code>UTF8::replace_invalid_utf8("a\xE4b"); // 'a�b'</code>
     *
     * @param string $str <p>The input string.</p>
     *
     * @return string
     *                <p>A valid UTF-8 string.</p>
     */
    public static function replace_invalid_utf8(string $str): string
    {
        return self::scrub_utf8($str, "\u{FFFD}");
    }

    /**
     * Replaces each invalid UTF-8 sequence (maximal subpart) with $replacement: "\u{FFFD}" for
     * "UTF8::replace_invalid_utf8()", "" for "UTF8::clean()".
     *
     * @param string $str
     * @param string $replacement
     *
     * @return string
     */
    private static function scrub_utf8(string $str, string $replacement): string
    {
        if ($str === '') {
            return '';
        }

        if (\preg_match('//u', $str) === 1) {
            return $str;
        }

        // INFO: the UTF-8 decoder of "mbstring" in PHP >= 8.3 also replaces each maximal subpart, and it is about three
        //       times faster than PCRE; older versions differ (e.g. PHP 8.1.0 gives one "\u{FFFD}" for "\xDF\xC0"),
        //       and the polyfill is slower; "none" removes the invalid bytes
        if (
            \PHP_VERSION_ID >= 80300
            &&
            self::$SUPPORT['mbstring'] === true
            &&
            ($replacement === "\u{FFFD}" || $replacement === '')
            &&
            \function_exists('mb_scrub') // e.g. "disable_functions" without the polyfill: PCRE below
        ) {
            $substitute_character = \mb_substitute_character();
            $last_substitute_character = null;
            if ($replacement === '') {
                \mb_substitute_character('none');
            } else {
                $last_substitute_character = \is_string($substitute_character) ? self::last_substitute_character() : null;
                \mb_substitute_character(0xFFFD);
            }

            try {
                $result = \mb_scrub($str, 'UTF-8');
            } finally {
                // the setting is for the whole request: restore it also if "mb_scrub()" throws (e.g. disabled)
                if ($last_substitute_character !== null) {
                    \mb_substitute_character($last_substitute_character);
                }
                \mb_substitute_character($substitute_character);
            }

            // invalid UTF-8 is no PCRE failure here
            self::reset_preg_last_error();

            return $result;
        }

        // INFO: all ASCII bytes (for "strspn()"), and for each lead byte of UTF-8 the number of continuation bytes and
        //       the range of the first one (WHATWG Encoding Standard, "UTF-8 decoder"); only needed if PCRE fails
        /**
         * @psalm-suppress ImpureStaticVariable
         *
         * @var array{0: string, 1: array<string, array{0: int, 1: int, 2: int}>}|null
         */
        static $TABLES = null;

        // INFO: byte offsets, also with "mbstring.func_overload"
        $length = self::strlen_in_byte($str);
        $result = '';
        $offset = 0;
        while ($offset < $length) {
            // INFO: chunks of at most 64 KiB, so that one "preg_replace()" call stays far below "pcre.backtrack_limit"
            //       (each valid char is one repetition). Each valid sequence and each maximal subpart starts with a
            //       byte that is no continuation byte, followed by at most three continuation bytes, so a chunk
            //       ends before such a byte, or before a continuation byte that follows three others.
            $end = $offset + 65536;
            if ($end < $length) {
                $back = 0;
                while ($back <= 3 && (\ord($str[$end - $back]) & 0xC0) === 0x80) {
                    ++$back;
                }

                if ($back <= 3) {
                    $end -= $back;
                }
            } else {
                $end = $length;
            }

            $chunk = self::substr_in_byte($str, $offset, $end - $offset);
            $offset = $end;

            // INFO: valid UTF-8 is skipped ("(*SKIP)(*FAIL)"); then a lead byte with the valid start of its sequence
            //       (a maximal subpart) or any other byte that is no ASCII is one U+FFFD
            $replaced = \preg_replace(
                '/(?:[\x00-\x7F]++|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++(*SKIP)(*FAIL)'
                . '|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]|\xED[\x80-\x9F]|\xF0[\x90-\xBF][\x80-\xBF]?|[\xF1-\xF3][\x80-\xBF]{1,2}|\xF4[\x80-\x8F][\x80-\xBF]?|[\x80-\xFF]/',
                $replacement,
                $chunk
            );
            if ($replaced !== null) {
                $result .= $replaced;

                continue;
            }

            // INFO: PCRE failed (e.g. a low "pcre.backtrack_limit"): the same byte by byte
            if ($TABLES === null) {
                $ascii_bytes = '';
                for ($byte = 0; $byte < 0x80; ++$byte) {
                    $ascii_bytes .= \chr($byte);
                }

                $lead_bytes = [];
                for ($byte = 0xC2; $byte <= 0xF4; ++$byte) {
                    if ($byte <= 0xDF) {
                        $lead_bytes[\chr($byte)] = [1, 0x80, 0xBF];
                    } elseif ($byte <= 0xEF) {
                        $lead_bytes[\chr($byte)] = [2, $byte === 0xE0 ? 0xA0 : 0x80, $byte === 0xED ? 0x9F : 0xBF];
                    } else {
                        $lead_bytes[\chr($byte)] = [3, $byte === 0xF0 ? 0x90 : 0x80, $byte === 0xF4 ? 0x8F : 0xBF];
                    }
                }

                $TABLES = [$ascii_bytes, $lead_bytes];
            }

            [$ascii_bytes, $lead_bytes] = $TABLES;

            $chunk_length = self::strlen_in_byte($chunk);
            $start = 0;
            $i = 0;
            while ($i < $chunk_length) {
                $i += \strspn($chunk, $ascii_bytes, $i);
                if ($i >= $chunk_length) {
                    break;
                }

                if (!isset($lead_bytes[$chunk[$i]])) {
                    // no lead byte: one $replacement for this byte
                    $result .= self::substr_in_byte($chunk, $start, $i - $start) . $replacement;
                    $start = ++$i;

                    continue;
                }

                [$needed, $lower, $upper] = $lead_bytes[$chunk[$i]];

                $j = $i + 1;
                $k = 0;
                for (; $k < $needed; ++$k, ++$j) {
                    if ($j >= $chunk_length) {
                        break;
                    }

                    $continuation = \ord($chunk[$j]);
                    if ($continuation < $lower || $continuation > $upper) {
                        break;
                    }

                    $lower = 0x80;
                    $upper = 0xBF;
                }

                if ($k === $needed) {
                    $i = $j;

                    continue;
                }

                // one $replacement for the lead byte and the valid continuation bytes behind it, the next byte is read again
                $result .= self::substr_in_byte($chunk, $start, $i - $start) . $replacement;
                $i = $j;
                $start = $i;
            }

            $result .= self::substr_in_byte($chunk, $start);
        }

        // invalid UTF-8 is no PCRE failure here, and a failed "preg_replace()" above is handled
        self::reset_preg_last_error();

        return $result;
    }

    /**
     * Replace the diamond question mark (�) and invalid-UTF8 chars with the replacement.
     *
     * EXAMPLE: <code>UTF8::replace_diamond_question_mark('中文空白�', ''); // '中文空白'</code>
     *
     * @param string $str                        <p>The input string</p>
     * @param string $replacement_char           <p>The replacement character.</p>
     * @param bool   $process_invalid_utf8_chars <p>Convert invalid UTF-8 chars </p>
     *
     *
     * @return string
     *                <p>A string without diamond question marks (�).</p>
     */
    public static function replace_diamond_question_mark(
        string $str,
        string $replacement_char = '',
        bool $process_invalid_utf8_chars = true
    ): string {
        if ($str === '') {
            return '';
        }

        if ($process_invalid_utf8_chars) {
            // INFO: each invalid UTF-8 sequence becomes "\u{FFFD}" (one per maximal subpart, as the WHATWG Encoding Standard says),
            //       with and without "mbstring" and on every PHP version (the decoder of "mbstring" differs between
            //       PHP versions, e.g. PHP 8.1.0 gives one "\u{FFFD}" for "\xDF\xC0"); the "str_replace()" below
            //       inserts the whole $replacement_char (before: the char of the code point "ord($replacement_char)",
            //       e.g. "Ã" for "é", and only "X" for "XYZ"; without "mbstring", the invalid bytes were removed)
            $str = self::replace_invalid_utf8($str);
        }

        // INFO: one search string ("\xEF\xBF\xBD" is "\u{FFFD}"), so a $replacement_char that contains "\u{FFFD}" is
        //       not replaced again
        return \str_replace("\u{FFFD}", $replacement_char, $str);
    }

    /**
     * Strip whitespace or other characters from the end of a UTF-8 string.
     *
     * EXAMPLE: <code>UTF8::rtrim('-ABC-中文空白-  '); // '-ABC-中文空白-'</code>
     *
     * @param string      $str      <p>The string to be trimmed.</p>
     * @param string|null $chars    <p>Optional characters to be stripped.</p>
     * @param string      $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return string
     *                <p>A string with unwanted characters stripped from the right.</p>
     */
    public static function rtrim(string $str = '', ?string $chars = null, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::rtrim($str_utf8, $chars === null ? null : self::convert_string($chars, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '') {
            return '';
        }

        if ($chars === null) {
            // invalid UTF-8: "", like "mb_ereg_replace()" and "preg_replace()" before
            if (\preg_match('//u', $str) !== 1) {
                return '';
            }

            // INFO: ASCII whitespace via "rtrim()"; PCRE over the string only if it ends with a multibyte whitespace
            //       char (the bytes of U+0085, U+00A0, U+1680, U+2000-U+200A, U+2028, U+2029, U+202F, U+205F or U+3000)
            $str = \rtrim($str, " \t\n\r\x0B\x0C");
            if ($str !== '' && \preg_match('/(?:\xC2[\x85\xA0]|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xA8\xA9\xAF]|\xE2\x81\x9F|\xE3\x80\x80)\z/', \substr($str, -3)) === 1) {
                $str = (string) \preg_replace('/' . self::TRIM_WHITESPACE . '+\z/u', '', $str);
            }

            return $str;
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            /** @noinspection PregQuoteUsageInspection */
            $chars = \preg_quote($chars);
            $pattern = "[{$chars}]+\\z";

            return self::mb_ereg_replace_utf8($pattern, '', $str);
        }

        $chars = \preg_quote($chars, '/');
        $pattern = "[{$chars}]+\\z";

        return self::regex_replace($str, $pattern, '');
    }

    /**
     * WARNING: Print native UTF-8 support (libs) by default, e.g. for debugging.
     *
     * @param bool $useEcho
     *
     *
     * @return string
     */
    public static function showSupport(bool $useEcho = true)
    {
        // init
        $html = '';

        if (self::$supportInfoTransliteratorListPending) {
            self::getSupportInfo();
        }

        $html .= '<pre>';
        foreach (self::$SUPPORT as $key => &$value) {
            $html .= $key . ' - ' . \print_r($value, true) . "\n<br>";
        }
        $html .= '</pre>';

        if ($useEcho) {
            echo $html;
        }

        return $html;
    }

    /**
     * Converts a UTF-8 character to HTML Numbered Entity like "&#123;".
     *
     * EXAMPLE: <code>UTF8::single_chr_html_encode('κ'); // '&#954;'</code>
     *
     * @param string $char             <p>The Unicode character to be encoded as numbered entity.</p>
     * @param bool   $keep_ascii_chars <p>Set to <strong>true</strong> to keep ASCII chars.</>
     * @param string $encoding         [optional] <p>The encoding of the character, if it is not UTF-8.</p>
     *
     *
     * @return string
     *                <p>The HTML numbered entity for the given character (always its Unicode code point).</p>
     *
     * @template T as string
     * @phpstan-param T $char
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function single_chr_html_encode(
        string $char,
        bool $keep_ascii_chars = false,
        string $encoding = 'UTF-8'
    ): string {
        if ($char === '') {
            return '';
        }

        if (
            $keep_ascii_chars
            &&
            ASCII::is_ascii($char)
        ) {
            return $char;
        }

        if ($encoding !== 'UTF-8' && self::is_utf8_string($char)) {
            $encoding = 'UTF-8';
        }

        return '&#' . self::ord($char, $encoding) . ';';
    }

    /**
     * @param string      $str
     * @param int<0, max> $tab_length
     *
     *
     * @return string
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function spaces_to_tabs(string $str, int $tab_length = 4): string
    {
        if ($tab_length === 4) {
            $tab = '    ';
        } elseif ($tab_length === 2) {
            $tab = '  ';
        } else {
            $tab = \str_repeat(' ', $tab_length);
        }

        return \str_replace($tab, "\t", $str);
    }

    /**
     * Returns a camelCase version of the string. Trims surrounding spaces,
     * capitalizes letters following digits, spaces, dashes and underscores,
     * and removes spaces, dashes, as well as underscores.
     *
     * @param string      $str                           <p>The input string.</p>
     * @param string      $encoding                      [optional] <p>Default: 'UTF-8'</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     */
    public static function str_camelize(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // the regular expressions need UTF-8
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_camelize(
                        $str_utf8,
                        'UTF-8',
                        $clean_utf8,
                        $lang,
                        $try_to_keep_the_string_length
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($clean_utf8) {
            $str = self::clean($str);
        }

        // the regular expressions need valid UTF-8
        $str = self::scrub_utf8($str, '?');

        if (\preg_match('/[-_\s\d]/u', $str) && !self::has_lowercase($str)) {
            $str = self::strtolower($str);
        }

        $str = self::lcfirst(
            \trim($str),
            'UTF-8',
            false,
            $lang,
            $try_to_keep_the_string_length
        );
        $str = (string) \preg_replace('/^[-_]+/', '', $str);

        $str = (string) \preg_replace_callback(
            '/[-_\\s]+(.)?/u',
            /**
             * @param array $match
             *
                     *
             * @return string
             */
            static function (array $match) use ($lang, $try_to_keep_the_string_length): string {
                return self::strtoupper($match[1] ?? '', 'UTF-8', false, $lang, $try_to_keep_the_string_length);
            },
            $str
        );

        return (string) \preg_replace_callback(
            '/[\\p{N}]+(.)?/u',
            /**
             * @param array $match
             *
                     *
             * @return string
             */
            static function (array $match) use ($lang, $try_to_keep_the_string_length): string {
                return self::strtoupper($match[0], 'UTF-8', false, $lang, $try_to_keep_the_string_length);
            },
            $str
        );
    }

    /**
     * Returns the string with the first letter of each word capitalized,
     * except for when the word is a name which shouldn't be capitalized.
     *
     * @param string $str
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string
     *                <p>A string with $str capitalized.</p>
     */
    public static function str_capitalize_name(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::str_capitalize_name($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        return self::str_capitalize_name_helper(
            self::str_capitalize_name_helper(
                self::collapse_whitespace($str),
                ' '
            ),
            '-'
        );
    }

    /**
     * Returns true if the string contains $needle, false otherwise. By default
     * the comparison is case-sensitive, but can be made insensitive by setting
     * $case_sensitive to false.
     *
     * @param string $haystack       <p>The input string.</p>
     * @param string $needle         <p>Substring to look for.</p>
     * @param bool   $case_sensitive [optional] <p>Whether or not to enforce case-sensitivity. Default: true</p>
     * @param string $encoding       [optional] <p>Set the charset, for the case-insensitive search.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $haystack contains $needle.</p>
     */
    public static function str_contains(
        string $haystack,
        string $needle,
        bool $case_sensitive = true,
        string $encoding = 'UTF-8'
    ): bool {
        if ($case_sensitive) {
            if (\PHP_VERSION_ID >= 80000) {
                return \str_contains($haystack, $needle);
            }

            return \strpos($haystack, $needle) !== false;
        }

        return self::stripos($haystack, $needle, 0, $encoding) !== false;
    }

    /**
     * Returns true if the string contains all $needles, false otherwise. By
     * default, the comparison is case-sensitive, but can be made insensitive by
     * setting $case_sensitive to false.
     *
     * @param string   $haystack       <p>The input string.</p>
     * @param scalar[] $needles        <p>SubStrings to look for.</p>
     * @param bool     $case_sensitive [optional] <p>Whether or not to enforce case-sensitivity. Default: true</p>
     * @param string   $encoding       [optional] <p>Set the charset, for the case-insensitive search.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $haystack contains $needle.</p>
     */
    public static function str_contains_all(
        string $haystack,
        array $needles,
        bool $case_sensitive = true,
        string $encoding = 'UTF-8'
    ): bool {
        if ($haystack === '' || $needles === []) {
            return false;
        }

        foreach ($needles as $needle) {
            $needle = (string) $needle;
            if ($needle === '' || !self::str_contains($haystack, $needle, $case_sensitive, $encoding)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns true if the string contains any $needles, false otherwise. By
     * default the comparison is case-sensitive, but can be made insensitive by
     * setting $case_sensitive to false.
     *
     * @param string   $haystack       <p>The input string.</p>
     * @param scalar[] $needles        <p>SubStrings to look for.</p>
     * @param bool     $case_sensitive [optional] <p>Whether or not to enforce case-sensitivity. Default: true</p>
     * @param string   $encoding       [optional] <p>Set the charset, for the case-insensitive search.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str contains $needle.</p>
     */
    public static function str_contains_any(
        string $haystack,
        array $needles,
        bool $case_sensitive = true,
        string $encoding = 'UTF-8'
    ): bool {
        if ($haystack === '' || $needles === []) {
            return false;
        }

        foreach ($needles as $needle) {
            $needle = (string) $needle;
            if ($needle !== '' && self::str_contains($haystack, $needle, $case_sensitive, $encoding)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a lowercase and trimmed string separated by dashes. Dashes are
     * inserted before uppercase characters (with the exception of the first
     * character of the string), and in place of spaces as well as underscores.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function str_dasherize(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            return self::str_delimit($str, self::convert_string('-', 'UTF-8', $encoding), $encoding);
        }

        return self::str_delimit($str, '-');
    }

    /**
     * Returns a lowercase and trimmed string separated by the given delimiter.
     *
     * Delimiters are inserted before uppercase characters (with the exception
     * of the first character of the string), and in place of spaces, dashes,
     * and underscores. Alpha delimiters are not converted to lowercase.
     *
     * EXAMPLE: <code>
     * UTF8::str_delimit('test case, '#'); // 'test#case'
     * UTF8::str_delimit('test -case', '**'); // 'test**case'
     * </code>
     *
     * @param string      $str                           <p>The input string.</p>
     * @param string      $delimiter                     <p>Sequence used to separate parts of the string.</p>
     * @param string      $encoding                      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ ->
     *                                                   ß</p>
     *
     *
     * @return string
     */
    public static function str_delimit(
        string $str,
        string $delimiter,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // the regular expressions need UTF-8
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_delimit(
                        $str_utf8,
                        self::convert_string($delimiter, $encoding, 'UTF-8'),
                        'UTF-8',
                        $clean_utf8,
                        $lang,
                        $try_to_keep_the_string_length
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            $str = self::mb_ereg_replace_utf8('\\B(\\p{Lu})', '-\1', \trim($str));
        } else {
            $str = (string) \preg_replace('/\\B(\\p{Lu})/u', '-\1', \trim($str));
        }

        $str = self::strtolower($str, 'UTF-8', $clean_utf8, $lang, $try_to_keep_the_string_length);

        // One character class: a repeated group runs out of the JIT stack of PCRE for thousands of characters.
        // A callback, because "$0" or "\0" in the delimiter is no back reference.
        return (string) \preg_replace_callback(
            '/[\\-_' . \substr(self::TRIM_WHITESPACE, 1) . '+/u',
            static function () use ($delimiter): string {
                return $delimiter;
            },
            $str
        );
    }

    /**
     * Optimized "mb_detect_encoding()"-function -> with support for UTF-16 and UTF-32.
     *
     * EXAMPLE: <code>
     * UTF8::str_detect_encoding('中文空白'); // 'UTF-8'
     * UTF8::str_detect_encoding('Abc'); // 'ASCII'
     * </code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return false|string
     *                      <p>
     *                      The detected string-encoding e.g. UTF-8 or UTF-16BE,<br>
     *                      otherwise it will return false e.g. for BINARY or not detected encoding.
     *                      </p>
     */
    public static function str_detect_encoding($str)
    {
        // init
        $str = (string) $str;

        //
        // 1.) check binary strings (010001001...) like UTF-16 / UTF-32 / PDF / Images / ...
        //

        // INFO: a byte order mark of UTF-16 or UTF-32 is enough, because e.g. Japanese text has only a few NUL bytes
        $has_utf16_or_utf32_bom = \preg_match('/^(?:\xFF\xFE|\xFE\xFF|\x00\x00\xFE\xFF)/', $str) === 1;
        $is_binary = self::is_binary($str, self::string_has_bom($str) ? false : true);

        if ($has_utf16_or_utf32_bom || $is_binary) {
            $is_utf32 = self::is_utf32($str, false);
            if ($is_utf32 === 1) {
                return 'UTF-32LE';
            }
            if ($is_utf32 === 2) {
                return 'UTF-32BE';
            }

            $is_utf16 = self::is_utf16($str, false);
            if ($is_utf16 === 1) {
                return 'UTF-16LE';
            }
            if ($is_utf16 === 2) {
                return 'UTF-16BE';
            }

            // is binary but not "UTF-16" or "UTF-32"
            if ($is_binary) {
                return false;
            }
        }

        //
        // 2.) simple check for ASCII chars
        //

        if (ASCII::is_ascii($str)) {
            return 'ASCII';
        }

        //
        // 3.) simple check for UTF-8 chars
        //

        if (self::is_utf8_string($str)) {
            return 'UTF-8';
        }

        //
        // 4.) check via "mb_detect_encoding()"
        //
        // INFO: UTF-16, UTF-32, UCS2 and UCS4, encoding detection will fail always with "mb_detect_encoding()"

        $encoding_detecting_order = [
            'ISO-8859-1',
            'ISO-8859-2',
            'ISO-8859-3',
            'ISO-8859-4',
            'ISO-8859-5',
            'ISO-8859-6',
            'ISO-8859-7',
            'ISO-8859-8',
            'ISO-8859-9',
            'ISO-8859-10',
            'ISO-8859-13',
            'ISO-8859-14',
            'ISO-8859-15',
            'ISO-8859-16',
            'WINDOWS-1251',
            'WINDOWS-1252',
            'WINDOWS-1254',
            'CP932',
            'CP936',
            'CP950',
            'CP866',
            'CP850',
            'CP51932',
            'CP50220',
            'CP50221',
            'CP50222',
            'ISO-2022-JP',
            'ISO-2022-KR',
            'JIS',
            'JIS-ms',
            'EUC-CN',
            'EUC-JP',
        ];

        if (self::$SUPPORT['mbstring'] === true) {
            // info: do not use the symfony polyfill here
            $encoding = \mb_detect_encoding($str, $encoding_detecting_order, true);
            if ($encoding) {
                return $encoding;
            }
        }

        //
        // 5.) check via "iconv()"
        //

        if (self::$ENCODINGS === null) {
            self::$ENCODINGS = self::getData('encodings');
        }

        foreach (self::$ENCODINGS as $encoding_tmp) {
            // INFO: //IGNORE but still throw notice
            /** @noinspection PhpUsageOfSilenceOperatorInspection */
            if ((string) @\iconv($encoding_tmp, $encoding_tmp . '//IGNORE', $str) === $str) {
                return $encoding_tmp;
            }
        }

        return false;
    }

    /**
     * Check if the string ends with the given substring.
     *
     * EXAMPLE: <code>
     * UTF8::str_ends_with('BeginMiddleΚόσμε', 'Κόσμε'); // true
     * UTF8::str_ends_with('BeginMiddleΚόσμε', 'κόσμε'); // false
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     *
     *
     * @return bool
     */
    public static function str_ends_with(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        if ($haystack === '') {
            return false;
        }

        if (\PHP_VERSION_ID >= 80000) {
            return \str_ends_with($haystack, $needle);
        }

        return self::substr_in_byte($haystack, -self::strlen_in_byte($needle)) === $needle;
    }

    /**
     * Returns true if the string ends with any of $substrings, false otherwise.
     *
     * - case-sensitive
     *
     * @param string   $str        <p>The input string.</p>
     * @param string[] $substrings <p>Substrings to look for.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str ends with $substring.</p>
     */
    public static function str_ends_with_any(string $str, array $substrings): bool
    {
        if ($substrings === []) {
            return false;
        }

        foreach ($substrings as &$substring) {
            // an empty string only at the end of an empty string
            if ($substring === '' ? $str === '' : self::str_ends_with($str, $substring)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ensures that the string begins with $substring. If it doesn't, it's
     * prepended.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $substring <p>The substring to add if not present.</p>
     *
     *
     * @template T as string
     * @template TSub as string
     * @phpstan-param T $str
     * @phpstan-param TSub $substring
     * @phpstan-return (TSub is non-empty-string ? non-empty-string : (T is non-empty-string ? non-empty-string : string))
     */
    public static function str_ensure_left(string $str, string $substring): string
    {
        if (
            $substring !== ''
            &&
            self::str_starts_with($str, $substring)
        ) {
            return $str;
        }

        return $substring . $str;
    }

    /**
     * Ensures that the string ends with $substring. If it doesn't, it's appended.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $substring <p>The substring to add if not present.</p>
     *
     *
     * @return string
     *
     * @template T as string
     * @template TSub as string
     * @phpstan-param T $str
     * @phpstan-param TSub $substring
     * @phpstan-return (TSub is non-empty-string ? non-empty-string : (T is non-empty-string ? non-empty-string : string))
     */
    public static function str_ensure_right(string $str, string $substring): string
    {
        if (
            $str === ''
            ||
            $substring === ''
            ||
            !self::str_ends_with($str, $substring)
        ) {
            $str .= $substring;
        }

        return $str;
    }

    /**
     * Capitalizes the first word of the string, replaces underscores with
     * spaces, and strips '_id'.
     *
     * @param string $str
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string
     */
    public static function str_humanize($str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string((string) $str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::str_humanize($str_utf8), $encoding, (string) $str, $str_utf8);
            }
        }

        $str = \str_replace(
            [
                '_id',
                '_',
            ],
            [
                '',
                ' ',
            ],
            $str
        );

        return self::ucfirst(\trim($str));
    }

    /**
     * Check if the string ends with the given substring, case-insensitive.
     *
     * EXAMPLE: <code>
     * UTF8::str_iends_with('BeginMiddleΚόσμε', 'Κόσμε'); // true
     * UTF8::str_iends_with('BeginMiddleΚόσμε', 'κόσμε'); // true
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return bool
     */
    public static function str_iends_with(string $haystack, string $needle, string $encoding = 'UTF-8'): bool
    {
        if ($needle === '') {
            return true;
        }

        if ($haystack === '') {
            return false;
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        [$haystack, $needle] = self::to_comparable_utf8($haystack, $needle, $encoding, true);
        $length = (int) \mb_strlen($needle, 'UTF-8');
        $end = (string) \mb_substr($haystack, -$length, null, 'UTF-8');

        // by characters, as in "UTF8::str_istarts_with()", because e.g. "ẞ" and "ß" do not have the same number of bytes
        return \mb_strlen($end, 'UTF-8') === $length
               &&
               self::strcmp(self::strtocasefold($end), self::strtocasefold($needle)) === 0;
    }

    /**
     * Returns true if the string ends with any of $substrings, false otherwise.
     *
     * - case-insensitive
     *
     * @param string   $str        <p>The input string.</p>
     * @param string[] $substrings <p>Substrings to look for.</p>
     * @param string   $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str ends with $substring.</p>
     */
    public static function str_iends_with_any(string $str, array $substrings, string $encoding = 'UTF-8'): bool
    {
        if ($substrings === []) {
            return false;
        }

        foreach ($substrings as &$substring) {
            if (self::str_iends_with($str, $substring, $encoding)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inserts $substring into the string at the $index provided.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $substring <p>String to be inserted.</p>
     * @param int    $index     <p>The index at which to insert the substring.</p>
     * @param string $encoding  [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function str_insert(
        string $str,
        string $substring,
        int $index,
        string $encoding = 'UTF-8'
    ): string {
        if ($encoding === 'UTF-8') {
            $len = (int) \mb_strlen($str, 'UTF-8');
            if ($index > $len) {
                return $str;
            }

            /** @noinspection UnnecessaryCastingInspection */
            return (string) \mb_substr($str, 0, $index, 'UTF-8') .
                   $substring .
                   (string) \mb_substr($str, $index, $len, 'UTF-8');
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        $len = (int) self::strlen($str, $encoding);
        if ($index > $len) {
            return $str;
        }

        return ((string) self::substr($str, 0, $index, $encoding)) .
               $substring .
               ((string) self::substr($str, $index, $len, $encoding));
    }

    /**
     * Case-insensitive and UTF-8 safe version of <function>str_replace</function>.
     *
     * EXAMPLE: <code>
     * UTF8::str_ireplace('lIzÆ', 'lise', 'Iñtërnâtiônàlizætiøn'); // 'Iñtërnâtiônàlisetiøn'
     * </code>
     *
     * @see http://php.net/manual/en/function.str-ireplace.php
     *
     * @param string|string[] $search      <p>
     *                                     Every replacement with search array is
     *                                     performed on the result of previous replacement.
     *                                     </p>
     * @param string|string[] $replacement <p>The replacement.</p>
     * @param string|string[] $subject     <p>
     *                                     If subject is an array, then the search and
     *                                     replace is performed with every entry of
     *                                     subject, and the return value is an array as
     *                                     well.
     *                                     </p>
     * @param int             $count       [optional] <p>
     *                                     The number of matched and replaced needles will
     *                                     be returned in count which is passed by
     *                                     reference.
     *                                     </p>
     *
     *
     * @return string|string[]
     *                         <p>A string or an array of replacements.</p>
     *
     * @template TStrIReplaceSubject
     * @phpstan-param TStrIReplaceSubject $subject
     * @phpstan-return TStrIReplaceSubject
     */
    public static function str_ireplace($search, $replacement, $subject, &$count = null)
    {
        $search = (array) $search;

        $patterns = [];
        foreach ($search as $key => $s) {
            $s = (string) $s;
            $patterns[$key] = '/' . \preg_quote($s, '/') . '/ui';
            // nothing to search: an empty string, or invalid UTF-8, which is no pattern (and in no valid subject)
            if ($s === '' || \preg_match('//u', $s) !== 1) {
                self::reset_preg_last_error();
                $patterns[$key] = '/^(?<=.)$/u';
            }
        }

        // fallback
        if ($replacement === null) {
            $replacement = '';
        }
        if ($subject === null) {
            $subject = '';
        }

        // "$1" or "\1" is text here, no back reference
        $replacement_quoted = \is_array($replacement)
            ? \array_map(
                static function ($s): string {
                    return \addcslashes((string) $s, '\\$');
                },
                $replacement
            )
            : \addcslashes((string) $replacement, '\\$');

        $return = \preg_replace($patterns, $replacement_quoted, $subject, -1, $count);

        // a subject with invalid UTF-8 (in an array, "preg_replace()" leaves it out): byte by byte, so nothing is lost
        // and only ASCII letters are case-insensitive
        if ($return === null || (\is_array($subject) && \count((array) $return) !== \count($subject))) {
            $invalid = \is_array($subject) ? \array_diff_key($subject, (array) $return) : [$subject];

            // an invalid replacement: some were already counted before the error
            \preg_replace($patterns, $replacement_quoted, $invalid, -1, $count_before_error);
            if (\PHP_VERSION_ID < 70300) {
                // "str_ireplace()" does not find a single byte that is no ASCII character
                foreach ($search as $key => $s) {
                    $s = (string) $s;
                    $patterns[$key] = $s === '' ? '/(?!)/' : '/' . \preg_quote($s, '/') . '/i';
                }
                $in_bytes = \array_replace($invalid, (array) \preg_replace($patterns, $replacement_quoted, $invalid, -1, $count_in_bytes));
            } else {
                $in_bytes = \str_ireplace($search, $replacement, $invalid, $count_in_bytes);
            }
            self::reset_preg_last_error();
            $return = \is_array($subject) ? \array_replace($subject, (array) $return, $in_bytes) : \implode('', $in_bytes);
            $count += $count_in_bytes - $count_before_error;
        }

        /** @phpstan-var TStrIReplaceSubject $return */
        return $return;
    }

    /**
     * Replaces $search from the beginning of string with $replacement.
     *
     * @param string $str         <p>The input string.</p>
     * @param string $search      <p>The string to search for.</p>
     * @param string $replacement <p>The replacement.</p>
     *
     *
     * @return string
     *                <p>The string after the replacement.</p>
     */
    public static function str_ireplace_beginning(string $str, string $search, string $replacement): string
    {
        if ($str === '') {
            if ($replacement === '') {
                return '';
            }

            if ($search === '') {
                return $replacement;
            }
        }

        if ($search === '') {
            return $replacement . $str;
        }

        $searchLength = self::strlen_in_byte($search);
        if (\strncasecmp($str, $search, $searchLength) === 0) {
            return $replacement . self::substr_in_byte($str, $searchLength);
        }

        // PHP only knows the other case of ASCII letters
        $rest = self::remove_ileft($str, $search);

        return $rest === $str ? $str : $replacement . $rest;
    }

    /**
     * Replaces $search from the ending of string with $replacement.
     *
     * @param string $str         <p>The input string.</p>
     * @param string $search      <p>The string to search for.</p>
     * @param string $replacement <p>The replacement.</p>
     *
     *
     * @return string
     *                <p>The string after the replacement.</p>
     */
    public static function str_ireplace_ending(string $str, string $search, string $replacement): string
    {
        if ($search === '') {
            return $str . $replacement;
        }

        $searchLength = self::strlen_in_byte($search);
        if (\strcasecmp((string) self::substr_in_byte($str, -$searchLength), $search) === 0) {
            return self::substr_in_byte($str, 0, -$searchLength) . $replacement;
        }

        // PHP only knows the other case of ASCII letters
        $rest = self::remove_iright($str, $search);

        return $rest === $str ? $str : $rest . $replacement;
    }

    /**
     * Check if the string starts with the given substring, case-insensitive.
     *
     * EXAMPLE: <code>
     * UTF8::str_istarts_with('ΚόσμεMiddleEnd', 'Κόσμε'); // true
     * UTF8::str_istarts_with('ΚόσμεMiddleEnd', 'κόσμε'); // true
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return bool
     */
    public static function str_istarts_with(string $haystack, string $needle, string $encoding = 'UTF-8'): bool
    {
        if ($needle === '') {
            return true;
        }

        if ($haystack === '') {
            return false;
        }

        return self::stripos($haystack, $needle, 0, $encoding) === 0;
    }

    /**
     * Returns true if the string begins with any of $substrings, false otherwise.
     *
     * - case-insensitive
     *
     * @param string   $str        <p>The input string.</p>
     * @param scalar[] $substrings <p>Substrings to look for.</p>
     * @param string   $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str starts with $substring.</p>
     */
    public static function str_istarts_with_any(string $str, array $substrings, string $encoding = 'UTF-8'): bool
    {
        if ($str === '') {
            return false;
        }

        if ($substrings === []) {
            return false;
        }

        foreach ($substrings as &$substring) {
            if (self::str_istarts_with($str, (string) $substring, $encoding)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gets the substring after the first occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_isubstr_after_first_separator(
        string $str,
        string $separator,
        string $encoding = 'UTF-8'
    ): string {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_isubstr_after_first_separator($str_utf8, self::convert_string($separator, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        $offset = self::stripos($str, $separator);
        if ($offset === false) {
            return '';
        }

        return (string) \mb_substr(
            $str,
            $offset + (int) \mb_strlen($separator, 'UTF-8'),
            null,
            'UTF-8'
        );
    }

    /**
     * Gets the substring after the last occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_isubstr_after_last_separator(
        string $str,
        string $separator,
        string $encoding = 'UTF-8'
    ): string {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_isubstr_after_last_separator($str_utf8, self::convert_string($separator, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        $offset = self::strripos($str, $separator);
        if ($offset === false) {
            return '';
        }

        return (string) \mb_substr(
            $str,
            $offset + (int) \mb_strlen($separator, 'UTF-8'),
            null,
            'UTF-8'
        );
    }

    /**
     * Gets the substring before the first occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_isubstr_before_first_separator(
        string $str,
        string $separator,
        string $encoding = 'UTF-8'
    ): string {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_isubstr_before_first_separator($str_utf8, self::convert_string($separator, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        $offset = self::stripos($str, $separator);
        if ($offset === false) {
            return '';
        }

        return (string) \mb_substr($str, 0, $offset, 'UTF-8');
    }

    /**
     * Gets the substring before the last occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_isubstr_before_last_separator(
        string $str,
        string $separator,
        string $encoding = 'UTF-8'
    ): string {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_isubstr_before_last_separator($str_utf8, self::convert_string($separator, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        $offset = self::strripos($str, $separator);
        if ($offset === false) {
            return '';
        }

        return (string) \mb_substr($str, 0, $offset, 'UTF-8');
    }

    /**
     * Gets the substring after (or before via "$before_needle") the first occurrence of the "$needle".
     *
     * @param string $str           <p>The input string.</p>
     * @param string $needle        <p>The string to look for.</p>
     * @param bool   $before_needle [optional] <p>Default: false</p>
     * @param string $encoding      [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_isubstr_first(
        string $str,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8'
    ): string {
        if (
            $needle === ''
            ||
            $str === ''
        ) {
            return '';
        }

        $part = self::stristr(
            $str,
            $needle,
            $before_needle,
            $encoding
        );
        if ($part === false) {
            return '';
        }

        return $part;
    }

    /**
     * Gets the substring after (or before via "$before_needle") the last occurrence of the "$needle".
     *
     * @param string $str           <p>The input string.</p>
     * @param string $needle        <p>The string to look for.</p>
     * @param bool   $before_needle [optional] <p>Default: false</p>
     * @param string $encoding      [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_isubstr_last(
        string $str,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8'
    ): string {
        if (
            $needle === ''
            ||
            $str === ''
        ) {
            return '';
        }

        $part = self::strrichr(
            $str,
            $needle,
            $before_needle,
            $encoding
        );
        if ($part === false) {
            return '';
        }

        return $part;
    }

    /**
     * Returns the last $n characters of the string.
     *
     * @param string $str      <p>The input string.</p>
     * @param int    $n        <p>Number of characters to retrieve from the end.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function str_last_char(
        string $str,
        int $n = 1,
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '' || $n <= 0) {
            return '';
        }

        if ($encoding === 'UTF-8') {
            return (string) \mb_substr($str, -$n, null, 'UTF-8');
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        return (string) self::substr($str, -$n, null, $encoding);
    }

    /**
     * Limit the number of characters in a string.
     *
     * @param string      $str        <p>The input string.</p>
     * @param int         $length     [optional] <p>Default: 100, 0 or less: an empty string</p>
     * @param string      $str_add_on [optional] <p>Default: …</p>
     * @param string      $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return ($length is int<1, max> ? (T is non-empty-string ? non-empty-string : string) : string)
     */
    public static function str_limit(
        string $str,
        int $length = 100,
        string $str_add_on = '…',
        string $encoding = 'UTF-8'
    ): string {
        if (
            $str === ''
            ||
            $length <= 0
        ) {
            return '';
        }

        if ($encoding === 'UTF-8') {
            if ((int) \mb_strlen($str, 'UTF-8') <= $length) {
                return $str;
            }

            return \mb_substr($str, 0, \max(0, $length - (int) \mb_strlen($str_add_on, 'UTF-8')), 'UTF-8') . $str_add_on;
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        if ((int) self::strlen($str, $encoding) <= $length) {
            return $str;
        }

        // the default "…" is one character, also if it stays UTF-8
        $length -= $str_add_on === '…' ? 1 : (int) self::strlen($str_add_on, $encoding);

        return self::substr($str, 0, \max(0, $length), $encoding) . self::add_on_in_encoding($str_add_on, $encoding);
    }

    /**
     * Limit the number of characters in a string in bytes.
     *
     * @param string      $str        <p>The input string.</p>
     * @param int         $length     [optional] <p>Default: 100, 0 or less: an empty string</p>
     * @param string      $str_add_on [optional] <p>Default: ...</p>
     * @param string      $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return ($length is int<1, max> ? (T is non-empty-string ? non-empty-string : string) : string)
     */
    public static function str_limit_in_byte(
        string $str,
        int $length = 100,
        string $str_add_on = '...',
        string $encoding = 'UTF-8'
    ): string {
        if (
            $str === ''
            ||
            $length <= 0
        ) {
            return '';
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        /* @phpstan-ignore-next-line | legacy signature usage */
        if ((int) self::strlen_in_byte($str, $encoding) <= $length) {
            return $str;
        }

        /* @phpstan-ignore-next-line | legacy signature usage */
        return ((string) self::substr_in_byte($str, 0, \max(0, $length - (int) self::strlen_in_byte($str_add_on)), $encoding)) . $str_add_on;
    }

    /**
     * Limit the number of characters in a string, but also after the next word.
     *
     * EXAMPLE: <code>UTF8::str_limit_after_word('fòô bàř fòô', 8, ''); // 'fòô bàř'</code>
     *
     * @param string      $str        <p>The input string.</p>
     * @param int         $length     [optional] <p>Default: 100, 0 or less: an empty string</p>
     * @param string      $str_add_on [optional] <p>Default: …</p>
     * @param string      $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function str_limit_after_word(
        string $str,
        int $length = 100,
        string $str_add_on = '…',
        string $encoding = 'UTF-8'
    ): string {
        if (
            $str === ''
            ||
            $length <= 0
        ) {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            if ($encoding !== 'UTF-8') { // the words are split by an UTF-8 space
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_limit_after_word(
                        $str_utf8,
                        $length,
                        self::convert_string(self::add_on_in_encoding($str_add_on, $encoding), $encoding, 'UTF-8')
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ((int) \mb_strlen($str, 'UTF-8') <= $length) {
            return $str;
        }

        if (\mb_substr($str, $length - 1, 1, 'UTF-8') === ' ') {
            return \mb_substr($str, 0, $length - 1, 'UTF-8') . $str_add_on;
        }

        $str = \mb_substr($str, 0, $length, 'UTF-8');

        $array = \explode(' ', $str, -1);
        $new_str = \implode(' ', $array);

        if ($new_str === '') {
            return \mb_substr($str, 0, $length - 1, 'UTF-8') . $str_add_on;
        }

        return $new_str . $str_add_on;
    }

    /**
     * Returns the longest common prefix between the $str1 and $str2.
     *
     * @param string $str1     <p>The input sting.</p>
     * @param string $str2     <p>Second string for comparison.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function str_longest_common_prefix(
        string $str1,
        string $str2,
        string $encoding = 'UTF-8'
    ): string {
        // INFO: valid UTF-8 (the usual case): the common bytes, without the start of a char whose bytes are not all
        //       common (one comparison in C instead of "mb_substr()" for every char, which scans from the start)
        if (
            $encoding === 'UTF-8'
            &&
            \preg_match('//u', $str1) === 1
            &&
            \preg_match('//u', $str2) === 1
        ) {
            $length = \strspn($str1 ^ $str2, "\0");
            while ($length > 0 && isset($str1[$length]) && (\ord($str1[$length]) & 0xC0) === 0x80) {
                --$length;
            }

            return self::substr_in_byte($str1, 0, $length);
        }

        // invalid UTF-8 is no PCRE failure here
        self::reset_preg_last_error();

        // init
        $longest_common_prefix = '';

        if ($encoding === 'UTF-8') {
            $max_length = (int) \min(
                \mb_strlen($str1, 'UTF-8'),
                \mb_strlen($str2, 'UTF-8')
            );

            for ($i = 0; $i < $max_length; ++$i) {
                $char = \mb_substr($str1, $i, 1, 'UTF-8');

                if (
                    $char !== false /* @phpstan-ignore-line | old polyfill will return false, or? */
                    &&
                    $char === \mb_substr($str2, $i, 1, 'UTF-8')
                ) {
                    $longest_common_prefix .= $char;
                } else {
                    break;
                }
            }
        } else {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            $max_length = (int) \min(
                self::strlen($str1, $encoding),
                self::strlen($str2, $encoding)
            );

            for ($i = 0; $i < $max_length; ++$i) {
                $char = self::substr($str1, $i, 1, $encoding);

                if (
                    $char !== false
                    &&
                    $char === self::substr($str2, $i, 1, $encoding)
                ) {
                    $longest_common_prefix .= $char;
                } else {
                    break;
                }
            }
        }

        return $longest_common_prefix;
    }

    /**
     * Returns the longest common substring between the $str1 and $str2.
     * In the case of ties, it returns that which occurs first.
     *
     * @param string $str1
     * @param string $str2     <p>Second string for comparison.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>A string with its $str being the longest common substring.</p>
     */
    public static function str_longest_common_substring(
        string $str1,
        string $str2,
        string $encoding = 'UTF-8'
    ): string {
        if ($str1 === '' || $str2 === '') {
            return '';
        }

        // Uses dynamic programming to solve
        // http://en.wikipedia.org/wiki/Longest_common_substring_problem

        if ($encoding === 'UTF-8') {
            $str_length = (int) \mb_strlen($str1, 'UTF-8');
            $other_length = (int) \mb_strlen($str2, 'UTF-8');
        } else {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            $str_length = (int) self::strlen($str1, $encoding);
            $other_length = (int) self::strlen($str2, $encoding);
        }

        // Return if either string is empty
        if ($str_length === 0 || $other_length === 0) {
            return '';
        }

        $len = 0;
        $end = 0;
        $table = \array_fill(
            0,
            $str_length + 1,
            \array_fill(0, $other_length + 1, 0)
        );

        if ($encoding === 'UTF-8') {
            for ($i = 1; $i <= $str_length; ++$i) {
                for ($j = 1; $j <= $other_length; ++$j) {
                    $str_char = \mb_substr($str1, $i - 1, 1, 'UTF-8');
                    $other_char = \mb_substr($str2, $j - 1, 1, 'UTF-8');

                    if ($str_char === $other_char) {
                        $table[$i][$j] = $table[$i - 1][$j - 1] + 1;
                        if ($table[$i][$j] > $len) {
                            $len = $table[$i][$j];
                            $end = $i;
                        }
                    } else {
                        $table[$i][$j] = 0;
                    }
                }
            }
        } else {
            for ($i = 1; $i <= $str_length; ++$i) {
                for ($j = 1; $j <= $other_length; ++$j) {
                    $str_char = self::substr($str1, $i - 1, 1, $encoding);
                    $other_char = self::substr($str2, $j - 1, 1, $encoding);

                    if ($str_char === $other_char) {
                        $table[$i][$j] = $table[$i - 1][$j - 1] + 1;
                        if ($table[$i][$j] > $len) {
                            $len = $table[$i][$j];
                            $end = $i;
                        }
                    } else {
                        $table[$i][$j] = 0;
                    }
                }
            }
        }

        if ($encoding === 'UTF-8') {
            return (string) \mb_substr($str1, $end - $len, $len, 'UTF-8');
        }

        return (string) self::substr($str1, $end - $len, $len, $encoding);
    }

    /**
     * Returns the longest common suffix between the $str1 and $str2.
     *
     * @param string $str1
     * @param string $str2     <p>Second string for comparison.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     */
    public static function str_longest_common_suffix(
        string $str1,
        string $str2,
        string $encoding = 'UTF-8'
    ): string {
        if ($str1 === '' || $str2 === '') {
            return '';
        }

        // INFO: valid UTF-8 (the usual case): the common bytes at the end, from the first char whose bytes are all
        //       common (one comparison in C instead of "mb_substr()" for every char, which scans from the start)
        if (
            $encoding === 'UTF-8'
            &&
            \preg_match('//u', $str1) === 1
            &&
            \preg_match('//u', $str2) === 1
        ) {
            $length1 = self::strlen_in_byte($str1);
            $length2 = self::strlen_in_byte($str2);
            $min_length = \min($length1, $length2);
            $length = \strspn(
                \strrev(self::substr_in_byte($str1, $length1 - $min_length) ^ self::substr_in_byte($str2, $length2 - $min_length)),
                "\0"
            );
            while ($length > 0 && (\ord($str1[$length1 - $length]) & 0xC0) === 0x80) {
                --$length;
            }

            return $length === 0 ? '' : self::substr_in_byte($str1, $length1 - $length);
        }

        // invalid UTF-8 is no PCRE failure here
        self::reset_preg_last_error();

        if ($encoding === 'UTF-8') {
            $max_length = (int) \min(
                \mb_strlen($str1, $encoding),
                \mb_strlen($str2, $encoding)
            );

            $longest_common_suffix = '';
            for ($i = 1; $i <= $max_length; ++$i) {
                $char = \mb_substr($str1, -$i, 1, 'UTF-8');

                if (
                    $char !== false /* @phpstan-ignore-line | old polyfill will return false, or? */
                    &&
                    $char === \mb_substr($str2, -$i, 1, 'UTF-8')
                ) {
                    $longest_common_suffix = $char . $longest_common_suffix;
                } else {
                    break;
                }
            }
        } else {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            $max_length = (int) \min(
                self::strlen($str1, $encoding),
                self::strlen($str2, $encoding)
            );

            $longest_common_suffix = '';
            for ($i = 1; $i <= $max_length; ++$i) {
                $char = self::substr($str1, -$i, 1, $encoding);

                if (
                    $char !== false
                    &&
                    $char === self::substr($str2, -$i, 1, $encoding)
                ) {
                    $longest_common_suffix = $char . $longest_common_suffix;
                } else {
                    break;
                }
            }
        }

        return $longest_common_suffix;
    }

    /**
     * Returns true if $str matches the supplied pattern, false otherwise.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $pattern  <p>Regex pattern to match against.</p>
     * @param string $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str matches the pattern.</p>
     */
    public static function str_matches_pattern(string $str, string $pattern, string $encoding = 'UTF-8'): bool
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            $str = self::convert_string($str, $encoding, 'UTF-8');
            $pattern = self::convert_string($pattern, $encoding, 'UTF-8');
        }

        return (bool) \preg_match('/' . $pattern . '/u', $str);
    }

    /**
     * Returns whether or not a character exists at an index. Offsets may be
     * negative to count from the last character in the string. Implements
     * part of the ArrayAccess interface.
     *
     * @param string $str      <p>The input string.</p>
     * @param int    $offset   <p>The index to check.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return bool
     *              <p>Whether or not the index exists.</p>
     */
    public static function str_offset_exists(string $str, int $offset, string $encoding = 'UTF-8'): bool
    {
        // init
        $length = $encoding === 'UTF-8' ? (int) \mb_strlen($str, 'UTF-8') : (int) self::strlen($str, $encoding);

        if ($offset >= 0) {
            return $length > $offset;
        }

        return $length >= \abs($offset);
    }

    /**
     * Returns the character at the given index. Offsets may be negative to
     * count from the last character in the string. Implements part of the
     * ArrayAccess interface, and throws an OutOfBoundsException if the index
     * does not exist.
     *
     * @param string      $str      <p>The input string.</p>
     * @param int         $index    <p>The <strong>index</strong> from which to retrieve the char.</p>
     * @param string      $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     * @throws \OutOfBoundsException if the positive or negative offset does not exist
     *
     * @return string
     *                <p>The character at the specified index.</p>
     *
     */
    public static function str_offset_get(string $str, int $index, string $encoding = 'UTF-8'): string
    {
        if (!self::str_offset_exists($str, $index, $encoding)) {
            throw new \OutOfBoundsException('No character exists at the index');
        }

        return self::char_at($str, $index, $encoding);
    }

    /**
     * Pad a UTF-8 string to a given length with another string.
     *
     * EXAMPLE: <code>UTF8::str_pad('中文空白', 10, '_', STR_PAD_BOTH); // '___中文空白___'</code>
     *
     * @param string     $str        <p>The input string.</p>
     * @param int        $pad_length <p>The length of return string.</p>
     * @param string     $pad_string [optional] <p>String to use for padding the input string.</p>
     * @param int|string $pad_type   [optional] <p>
     *                               Can be <strong>STR_PAD_RIGHT</strong> (default), [or string "right"]<br>
     *                               <strong>STR_PAD_LEFT</strong> [or string "left"] or<br>
     *                               <strong>STR_PAD_BOTH</strong> [or string "both"]
     *                               </p>
     * @param string     $encoding   [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     *                <p>Returns the padded string.</p>
     */
    public static function str_pad(
        string $str,
        int $pad_length,
        string $pad_string = ' ',
        $pad_type = \STR_PAD_RIGHT,
        string $encoding = 'UTF-8'
    ): string {
        if ($pad_length === 0 || $pad_string === '') {
            return $str;
        }

        if ($pad_type !== (int) $pad_type) {
            if ($pad_type === 'left') {
                $pad_type = \STR_PAD_LEFT;
            } elseif ($pad_type === 'right') {
                $pad_type = \STR_PAD_RIGHT;
            } elseif ($pad_type === 'both') {
                $pad_type = \STR_PAD_BOTH;
            } else {
                throw new \InvalidArgumentException(
                    'Pad expects $pad_type to be "STR_PAD_*" or ' . "to be one of 'left', 'right' or 'both'"
                );
            }
        }

        if ($encoding === 'UTF-8') {
            $str_length = (int) \mb_strlen($str, 'UTF-8');

            if ($pad_length >= $str_length) {
                switch ($pad_type) {
                    case \STR_PAD_LEFT:
                        $ps_length = (int) \mb_strlen($pad_string, 'UTF-8');

                        $diff = ($pad_length - $str_length);

                        $pre = (string) \mb_substr(
                            \str_repeat($pad_string, (int) \ceil($diff / $ps_length)),
                            0,
                            $diff,
                            'UTF-8'
                        );
                        $post = '';

                        break;

                    case \STR_PAD_BOTH:
                        $diff = ($pad_length - $str_length);

                        $ps_length_left = (int) \floor($diff / 2);

                        $ps_length_right = (int) \ceil($diff / 2);

                        $pre = (string) \mb_substr(
                            \str_repeat($pad_string, $ps_length_left),
                            0,
                            $ps_length_left,
                            'UTF-8'
                        );
                        $post = (string) \mb_substr(
                            \str_repeat($pad_string, $ps_length_right),
                            0,
                            $ps_length_right,
                            'UTF-8'
                        );

                        break;

                    case \STR_PAD_RIGHT:
                    default:
                        $ps_length = (int) \mb_strlen($pad_string, 'UTF-8');

                        $diff = ($pad_length - $str_length);

                        $post = (string) \mb_substr(
                            \str_repeat($pad_string, (int) \ceil($diff / $ps_length)),
                            0,
                            $diff,
                            'UTF-8'
                        );
                        $pre = '';
                }

                return $pre . $str . $post;
            }

            return $str;
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        $str_length = (int) self::strlen($str, $encoding);

        if ($pad_length >= $str_length) {
            switch ($pad_type) {
                case \STR_PAD_LEFT:
                    $ps_length = (int) self::strlen($pad_string, $encoding);

                    $diff = ($pad_length - $str_length);

                    $pre = (string) self::substr(
                        \str_repeat($pad_string, (int) \ceil($diff / $ps_length)),
                        0,
                        $diff,
                        $encoding
                    );
                    $post = '';

                    break;

                case \STR_PAD_BOTH:
                    $diff = ($pad_length - $str_length);

                    $ps_length_left = (int) \floor($diff / 2);

                    $ps_length_right = (int) \ceil($diff / 2);

                    $pre = (string) self::substr(
                        \str_repeat($pad_string, $ps_length_left),
                        0,
                        $ps_length_left,
                        $encoding
                    );
                    $post = (string) self::substr(
                        \str_repeat($pad_string, $ps_length_right),
                        0,
                        $ps_length_right,
                        $encoding
                    );

                    break;

                case \STR_PAD_RIGHT:
                default:
                    $ps_length = (int) self::strlen($pad_string, $encoding);

                    $diff = ($pad_length - $str_length);

                    $post = (string) self::substr(
                        \str_repeat($pad_string, (int) \ceil($diff / $ps_length)),
                        0,
                        $diff,
                        $encoding
                    );
                    $pre = '';
            }

            return $pre . $str . $post;
        }

        return $str;
    }

    /**
     * Returns a new string of a given length such that both sides of the
     * string are padded. Alias for "UTF8::str_pad()" with a $pad_type of 'both'.
     *
     * @param string $str
     * @param int    $length   <p>Desired string length after padding.</p>
     * @param string $pad_str  [optional] <p>String used to pad, defaults to space. Default: ' '</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The string with padding applied.</p>
     */
    public static function str_pad_both(
        string $str,
        int $length,
        string $pad_str = ' ',
        string $encoding = 'UTF-8'
    ): string {
        return self::str_pad(
            $str,
            $length,
            $pad_str,
            \STR_PAD_BOTH,
            $encoding
        );
    }

    /**
     * Returns a new string of a given length such that the beginning of the
     * string is padded. Alias for "UTF8::str_pad()" with a $pad_type of 'left'.
     *
     * @param string $str
     * @param int    $length   <p>Desired string length after padding.</p>
     * @param string $pad_str  [optional] <p>String used to pad, defaults to space. Default: ' '</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The string with left padding.</p>
     */
    public static function str_pad_left(
        string $str,
        int $length,
        string $pad_str = ' ',
        string $encoding = 'UTF-8'
    ): string {
        return self::str_pad(
            $str,
            $length,
            $pad_str,
            \STR_PAD_LEFT,
            $encoding
        );
    }

    /**
     * Returns a new string of a given length such that the end of the string
     * is padded. Alias for "UTF8::str_pad()" with a $pad_type of 'right'.
     *
     * @param string $str
     * @param int    $length   <p>Desired string length after padding.</p>
     * @param string $pad_str  [optional] <p>String used to pad, defaults to space. Default: ' '</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The string with right padding.</p>
     */
    public static function str_pad_right(
        string $str,
        int $length,
        string $pad_str = ' ',
        string $encoding = 'UTF-8'
    ): string {
        return self::str_pad(
            $str,
            $length,
            $pad_str,
            \STR_PAD_RIGHT,
            $encoding
        );
    }

    /**
     * Repeat a string.
     *
     * EXAMPLE: <code>UTF8::str_repeat("°~\xf0\x90\x28\xbc", 2); // '°~ð(¼°~ð(¼'</code>
     *
     * @param string      $str   <p>
     *                           The string to be repeated.
     *                           </p>
     * @param int<1, max> $multiplier <p>
     *                           Number of time the input string should be
     *                           repeated.
     *                           </p>
     *                           <p>
     *                           multiplier has to be greater than or equal to 0.
     *                           If the multiplier is set to 0, the function
     *                           will return an empty string.
     *                           </p>
     *
     *
     * @return string
     *                <p>The repeated string.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function str_repeat(string $str, int $multiplier): string
    {
        $str = self::filter($str);

        return \str_repeat($str, $multiplier);
    }

    /**
     * INFO: This is only a wrapper for "str_replace()"  -> the original functions is already UTF-8 safe.
     *
     * Replace all occurrences of the search string with the replacement string
     *
     * @see http://php.net/manual/en/function.str-replace.php
     *
     * @param string|string[] $search  <p>
     *                                 The value being searched for, otherwise known as the needle.
     *                                 An array may be used to designate multiple needles.
     *                                 </p>
     * @param string|string[] $replace <p>
     *                                 The replacement value that replaces found search
     *                                 values. An array may be used to designate multiple replacements.
     *                                 </p>
     * @param string|string[] $subject <p>
     *                                 The string or array of strings being searched and replaced on,
     *                                 otherwise known as the haystack.
     *                                 </p>
     *                                 <p>
     *                                 If subject is an array, then the search and
     *                                 replace is performed with every entry of
     *                                 subject, and the return value is an array as
     *                                 well.
     *                                 </p>
     * @param int|null        $count   [optional] <p>
     *                                 If passed, this will hold the number of matched and replaced needles.
     *                                 </p>
     *
     *
     * @return string|string[]
     *                         <p>This function returns a string or an array with the replaced values.</p>
     *
     * @template TStrReplaceSubject
     * @phpstan-param TStrReplaceSubject $subject
     * @phpstan-return TStrReplaceSubject
     *
     * @deprecated please use \str_replace() instead
     */
    public static function str_replace(
        $search,
        $replace,
        $subject,
        ?int &$count = null
    ) {
        /**
         * @psalm-suppress PossiblyNullArgument
         * @phpstan-var TStrReplaceSubject $return;
         */
        $return = \str_replace(
            $search,
            $replace,
            $subject,
            $count
        );

        return $return;
    }

    /**
     * Replaces $search from the beginning of string with $replacement.
     *
     * @param string $str         <p>The input string.</p>
     * @param string $search      <p>The string to search for.</p>
     * @param string $replacement <p>The replacement.</p>
     *
     *
     * @return string
     *                <p>A string after the replacements.</p>
     */
    public static function str_replace_beginning(
        string $str,
        string $search,
        string $replacement
    ): string {
        if ($str === '') {
            if ($replacement === '') {
                return '';
            }

            if ($search === '') {
                return $replacement;
            }
        }

        if ($search === '') {
            return $replacement . $str;
        }

        $searchLength = self::strlen_in_byte($search);
        if (\strncmp($str, $search, $searchLength) === 0) {
            return $replacement . self::substr_in_byte($str, $searchLength);
        }

        return $str;
    }

    /**
     * Replaces $search from the ending of string with $replacement.
     *
     * @param string $str         <p>The input string.</p>
     * @param string $search      <p>The string to search for.</p>
     * @param string $replacement <p>The replacement.</p>
     *
     *
     * @return string
     *                <p>A string after the replacements.</p>
     */
    public static function str_replace_ending(
        string $str,
        string $search,
        string $replacement
    ): string {
        if ($search === '') {
            return $str . $replacement;
        }

        if (self::str_ends_with($str, $search)) {
            $str = self::substr_in_byte($str, 0, -self::strlen_in_byte($search)) . $replacement;
        }

        return $str;
    }

    /**
     * Replace the first "$search"-term with the "$replace"-term.
     *
     * @param string $search
     * @param string $replace
     * @param string $subject
     *
     *
     * @return string
     *
     * @psalm-suppress InvalidReturnType
     */
    public static function str_replace_first(
        string $search,
        string $replace,
        string $subject
    ): string {
        if ($search === '') {
            return \PHP_VERSION_ID < 80000 ? $subject : $replace . $subject;
        }

        // bytes are enough: UTF-8 has no match inside a character, and ISO-8859-1 & Co. work, too
        $pos = self::strpos_in_byte($subject, $search);

        return $pos === false ? $subject : \substr_replace($subject, $replace, $pos, self::strlen_in_byte($search));
    }

    /**
     * Replace the last "$search"-term with the "$replace"-term.
     *
     * @param string $search
     * @param string $replace
     * @param string $subject
     *
     *
     * @return string
     *
     * @psalm-suppress InvalidReturnType
     */
    public static function str_replace_last(
        string $search,
        string $replace,
        string $subject
    ): string {
        if ($search === '') {
            return \PHP_VERSION_ID < 80000 ? $subject : $subject . $replace;
        }

        // bytes are enough: UTF-8 has no match inside a character, and ISO-8859-1 & Co. work, too
        $pos = self::strrpos_in_byte($subject, $search);

        return $pos === false ? $subject : \substr_replace($subject, $replace, $pos, self::strlen_in_byte($search));
    }

    /**
     * Shuffles all the characters in the string.
     *
     * INFO: uses random algorithm which is weak for cryptography purposes
     *
     * EXAMPLE: <code>UTF8::str_shuffle('fòô bàř fòô'); // 'àòôřb ffòô '</code>
     *
     * @param string $str      <p>The input string</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     * @return string
     *                <p>The shuffled string.</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function str_shuffle(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding === 'UTF-8') {
            $indexes = \range(0, (int) \mb_strlen($str, 'UTF-8') - 1);
            \shuffle($indexes);

            // init
            $shuffled_str = '';

            foreach ($indexes as &$i) {
                $tmp_sub_str = \mb_substr($str, $i, 1, 'UTF-8');
                if ($tmp_sub_str !== false) { /* @phpstan-ignore-line | old polyfill will return false, or? */
                    $shuffled_str .= $tmp_sub_str;
                }
            }
        } else {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            $indexes = \range(0, (int) self::strlen($str, $encoding) - 1);
            \shuffle($indexes);

            // init
            $shuffled_str = '';

            foreach ($indexes as &$i) {
                $tmp_sub_str = self::substr($str, $i, 1, $encoding);
                if ($tmp_sub_str !== false) {
                    $shuffled_str .= $tmp_sub_str;
                }
            }
        }

        return $shuffled_str;
    }

    /**
     * Returns the substring beginning at $start, and up to, but not including
     * the index specified by $end. If $end is omitted, the function extracts
     * the remaining string. If $end is negative, it is computed from the end
     * of the string.
     *
     * @param string   $str
     * @param int      $start    <p>Initial index from which to begin extraction.</p>
     * @param int|null $end      [optional] <p>Index at which to end extraction. Default: null</p>
     * @param string   $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return false|string
     *                      <p>The extracted substring.</p><p>If <i>str</i> is shorter than <i>start</i>
     *                      characters long, <b>FALSE</b> will be returned.
     */
    public static function str_slice(
        string $str,
        int $start,
        ?int $end = null,
        string $encoding = 'UTF-8'
    ) {
        if ($encoding === 'UTF-8') {
            if ($start < 0) {
                $start = \max(0, (int) \mb_strlen($str, 'UTF-8') + $start);
            }

            if ($end === null) {
                $length = (int) \mb_strlen($str, 'UTF-8');
            } else {
                if ($end < 0) {
                    $end += (int) \mb_strlen($str, 'UTF-8');
                }

                if ($end <= $start) {
                    return '';
                }

                $length = $end - $start;
            }

            return \mb_substr($str, $start, $length, 'UTF-8');
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        if ($start < 0) {
            $start = \max(0, (int) self::strlen($str, $encoding) + $start);
        }

        if ($end === null) {
            $length = (int) self::strlen($str, $encoding);
        } else {
            if ($end < 0) {
                $end += (int) self::strlen($str, $encoding);
            }

            if ($end <= $start) {
                return '';
            }

            $length = $end - $start;
        }

        return self::substr($str, $start, $length, $encoding);
    }

    /**
     * Convert a string to e.g.: "snake_case"
     *
     * @param string $str
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>A string in snake_case.</p>
     */
    public static function str_snakeize(string $str, string $encoding = 'UTF-8'): string
    {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // the regular expressions need UTF-8
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::str_snakeize($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        $str = \str_replace(
            '-',
            '_',
            self::normalize_whitespace($str)
        );

        $str = (string) \preg_replace_callback(
            '/([\\p{N}|\\p{Lu}])/u',
            /**
             * @param string[] $matches
             *
                     *
             * @return string
             */
            static function (array $matches): string {
                $match = $matches[1];
                $match_int = (int) $match;

                if ((string) $match_int === $match) {
                    return '_' . $match . '_';
                }

                return '_' . self::strtolower($match);
            },
            $str
        );

        $str = (string) \preg_replace(
            [
                '/\\s+/u',        // convert spaces to "_"
                '/^\\s+|\\s+$/u', // trim leading & trailing spaces
                '/_+/',           // remove double "_"
            ],
            [
                '_',
                '',
                '_',
            ],
            $str
        );

        return \trim(\trim($str, '_')); // trim leading & trailing "_" + whitespace
    }

    /**
     * Sort all characters according to code points.
     *
     * EXAMPLE: <code>UTF8::str_sort('  -ABC-中文空白-  '); // '    ---ABC中文白空'</code>
     *
     * @param string $str    <p>A UTF-8 string.</p>
     * @param bool   $unique <p>Sort unique. If <strong>true</strong>, repeated characters are ignored.</p>
     * @param bool   $desc   <p>If <strong>true</strong>, will sort characters in reverse code point order.</p>
     *
     *
     * @return string
     *                <p>A string of sorted characters.</p>
     */
    public static function str_sort(string $str, bool $unique = false, bool $desc = false): string
    {
        /** @var int[] $array */
        $array = self::codepoints($str);

        if ($unique) {
            $array = \array_flip(\array_flip($array));
        }

        if ($desc) {
            \arsort($array);
        } else {
            \asort($array);
        }

        return self::string($array);
    }

    /**
     * Convert a string to an array of Unicode characters.
     *
     * EXAMPLE: <code>
     * UTF8::str_split_array(['中文空白', 'test'], 2); // [['中文', '空白'], ['te', 'st']]
     * </code>
     *
     * @param int[]|string[] $input                   <p>The string[] or int[] to split into array.</p>
     * @param int<1, max>    $length                  [optional] <p>Max character length of each array
     *                                                element.</p>
     * @param bool           $clean_utf8              [optional] <p>Remove non UTF-8 chars from the
     *                                                string.</p>
     * @param bool           $try_to_use_mb_functions [optional] <p>Set to false, if you don't want to use
     *                                                "mb_substr"</p>
     * @param string         $encoding                [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return list<list<string>>
     *                            <p>An array containing chunks of the input.</p>
     */
    public static function str_split_array(
        array $input,
        int $length = 1,
        bool $clean_utf8 = false,
        bool $try_to_use_mb_functions = true,
        string $encoding = 'UTF-8'
    ): array {
        foreach ($input as &$v) {
            $v = self::str_split(
                $v,
                $length,
                $clean_utf8,
                $try_to_use_mb_functions,
                $encoding
            );
        }

        /** @var list<list<string>> $input */
        return $input;
    }

    /**
     * Convert a string to an array of unicode characters.
     *
     * EXAMPLE: <code>UTF8::str_split('中文空白'); // array('中', '文', '空', '白')</code>
     *
     * @param int|string  $str                     <p>The string or int to split into array.</p>
     * @param int<1, max> $length                  [optional] <p>Max character length of each array
     *                                            element.</p>
     * @param bool        $clean_utf8              [optional] <p>Remove non UTF-8 chars from the
     *                                            string.</p>
     * @param bool        $try_to_use_mb_functions [optional] <p>Set to false, if you don't want to use
     *                                            "mb_substr"</p>
     * @param string      $encoding                [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return list<string>
     *                      <p>An array containing chunks of chars from the input.</p>
     */
    public static function str_split(
        $str,
        int $length = 1,
        bool $clean_utf8 = false,
        bool $try_to_use_mb_functions = true,
        string $encoding = 'UTF-8'
    ): array {
        /* @phpstan-ignore-next-line | we do not trust the phpdoc check */
        if ($length <= 0) {
            return [];
        }

        // this is only an old fallback
        /** @noinspection PhpSillyAssignmentInspection - hack for phpstan */
        /** @phpstan-ignore-next-line - old code :/ */
        $str = $str;
        /** @phpstan-ignore-next-line - old code :/ */
        if (\is_array($str)) {
            /** @psalm-suppress InvalidReturnStatement */
            /** @phpstan-ignore-next-line - old code :/ */
            return self::str_split_array(
                $str,
                $length,
                $clean_utf8,
                $try_to_use_mb_functions,
                $encoding
            );
        }

        // init
        $str = (string) $str;

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::parts_in_encoding(
                    self::str_split($str_utf8, $length, $clean_utf8, $try_to_use_mb_functions),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '') {
            return [];
        }

        if ($clean_utf8) {
            $str = self::clean($str);
        }

        $use_mb_functions = $try_to_use_mb_functions && self::$SUPPORT['mbstring'] === true;
        if (
            $use_mb_functions
            &&
            self::$SUPPORT['pcre_utf8'] === true
            &&
            !(
                // the strict UTF-8 check of mbstring (PHP 8.1+) is much cheaper than "preg_match('//u')"
                \PHP_VERSION_ID >= 80100
                    ? \mb_check_encoding($str, 'UTF-8')
                    : \preg_match('//u', $str) === 1
            )
        ) {
            $ret = self::str_split_invalid_utf8($str);
        } elseif ($use_mb_functions) {
            if (\function_exists('mb_str_split')) {
                try {
                    /**
                     * @psalm-suppress ImpureFunctionCall - why?
                     */
                    $return = \mb_str_split($str, $length, 'UTF-8');
                } catch (\Error $e) {
                    // PHP >= 8.0 : mb_str_split() will now throw ValueError on error. Previously, mb_str_split() returned false instead.
                    $return = false;
                }
                if ($return !== false) {
                    return $return;
                }
            }

            $i_max = \mb_strlen($str, 'UTF-8');
            if ($i_max <= 127) {
                $ret = [];
                for ($i = 0; $i < $i_max; ++$i) {
                    $ret[] = \mb_substr($str, $i, 1, 'UTF-8');
                }
            } else {
                $return_array = [];
                \preg_match_all('/./us', $str, $return_array);
                /** @phpstan-ignore-next-line - old code :/ */
                $ret = $return_array[0] ?? [];
            }
        } elseif (self::$SUPPORT['pcre_utf8'] === true) {
            $return_array = [];
            // false: invalid UTF-8
            $ret = \preg_match_all('/./us', $str, $return_array) === false
                ? self::str_split_invalid_utf8($str)
                : $return_array[0];
        } else {
            // fallback

            $ret = [];
            $len = \strlen($str);

            for ($i = 0; $i < $len; ++$i) {
                if (($str[$i] & "\x80") === "\x00") {
                    $ret[] = $str[$i];
                } elseif (
                    isset($str[$i + 1])
                    &&
                    ($str[$i] & "\xE0") === "\xC0"
                ) {
                    if (($str[$i + 1] & "\xC0") === "\x80") {
                        $ret[] = $str[$i] . $str[$i + 1];

                        ++$i;
                    }
                } elseif (
                    isset($str[$i + 2])
                    &&
                    ($str[$i] & "\xF0") === "\xE0"
                ) {
                    if (
                        ($str[$i + 1] & "\xC0") === "\x80"
                        &&
                        ($str[$i + 2] & "\xC0") === "\x80"
                    ) {
                        $ret[] = $str[$i] . $str[$i + 1] . $str[$i + 2];

                        $i += 2;
                    }
                } elseif (
                    isset($str[$i + 3])
                    &&
                    ($str[$i] & "\xF8") === "\xF0"
                ) {
                    if (
                        ($str[$i + 1] & "\xC0") === "\x80"
                        &&
                        ($str[$i + 2] & "\xC0") === "\x80"
                        &&
                        ($str[$i + 3] & "\xC0") === "\x80"
                    ) {
                        $ret[] = $str[$i] . $str[$i + 1] . $str[$i + 2] . $str[$i + 3];

                        $i += 3;
                    }
                }
            }
        }

        if ($length > 1) {
            return \array_map(
                static function (array $item): string {
                    return \implode('', $item);
                },
                \array_chunk($ret, $length)
            );
        }

        if (isset($ret[0]) && $ret[0] === '') {
            return [];
        }

        return $ret;
    }

    /**
     * "stripos()" or "strripos()" for a needle that is invalid UTF-8.
     *
     * @param string $haystack
     * @param string $needle
     * @param bool   $last
     *
     * @return false|int a position for "mb_substr()", which takes the bytes of an incomplete character as one
     */
    private static function position_of_invalid_utf8(string $haystack, string $needle, bool $last)
    {
        if (\preg_match('//u', $haystack) === 1) {
            return false;
        }

        $haystack_valid = self::invalid_bytes_as_characters($haystack);
        $needle_valid = self::invalid_bytes_as_characters($needle);
        $pos = $last ? self::strripos($haystack_valid, $needle_valid) : self::stripos($haystack_valid, $needle_valid);
        if ($pos === false || self::$SUPPORT['mbstring'] !== true) {
            return $pos;
        }

        return (int) \mb_strlen(\implode('', \array_slice(self::str_split_invalid_utf8($haystack), 0, $pos)), 'UTF-8');
    }

    /**
     * Two strings in UTF-8, to search one in the other or to compare them: with HTML-ENTITIES, "&lt;" is the same as
     * "<", like in mbstring.
     *
     * @param string $str1
     * @param string $str2
     * @param string $encoding
     *
     * @return string[]
     */
    private static function convert_strings(string $str1, string $str2, string $encoding): array
    {
        $strings = [self::convert_string($str1, $encoding, 'UTF-8'), self::convert_string($str2, $encoding, 'UTF-8')];
        if ($encoding !== 'HTML-ENTITIES' && $encoding !== 'HTML') {
            return $strings;
        }

        // the characters from U+10FF00 to U+10FF7F, see "convert_string()"
        return (array) \preg_replace_callback(
            '/\xF4\x8F([\xBC\xBD])([\x80-\xBF])/',
            static function (array $match): string {
                return \chr(\ord($match[2]) - ($match[1] === "\xBC" ? 0x80 : 0x40));
            },
            $strings
        );
    }

    /**
     * Two strings in valid UTF-8, to compare them ignoring the case: an invalid byte is only the same as itself, but
     * mbstring makes "?" of each.
     *
     * @param string $str
     * @param string $substring
     * @param string $encoding
     * @param bool   $at_end    <p>Compare the end of $str, otherwise the start: a long $str is cut to this part.</p>
     *
     * @return string[]
     */
    private static function to_comparable_utf8(string $str, string $substring, string $encoding, bool $at_end): array
    {
        if ($encoding !== 'UTF-8') {
            [$str, $substring] = self::convert_strings($str, $substring, $encoding);
        }

        // a character has at most 4 bytes, and the cut can leave up to 3 bytes of another one; to cut a short string would
        // cost more than to compare it
        $length = 4 * \strlen($substring) + 100;
        if (isset($str[$length])) {
            $str = $at_end
                ? (string) \preg_replace('/^[\x80-\xBF]{1,3}/', '', (string) \substr($str, -$length))
                : (string) \preg_replace('/[\xC0-\xFF][\x80-\xBF]{0,2}$/D', '', (string) \substr($str, 0, $length));
        }

        if (\preg_match('//u', $str . ' ' . $substring) === 1) {
            return [$str, $substring];
        }

        return [self::invalid_bytes_as_characters($str), self::invalid_bytes_as_characters($substring)];
    }

    /**
     * The character that mbstring takes for invalid bytes if the application has set "entity" (PHP 8: also "long"): the
     * last one that was set before, which "mb_substitute_character()" does not tell.
     *
     * Call it only to restore this character: the setting is "entity" afterwards.
     *
     * @return int
     */
    private static function last_substitute_character(): int
    {
        \mb_substitute_character('entity');
        $chr = (string) \mb_convert_encoding("\xFF", 'UTF-8', 'UTF-8');
        $code_point = $chr === '' ? 0x3F : (int) self::ord($chr);

        // the ini setting can have a surrogate, and on PHP 7 also 0: "mb_substitute_character()" refuses them
        return ($code_point >= 0xD800 && $code_point <= 0xDFFF) || ($code_point === 0 && \PHP_VERSION_ID < 80000) ? 0x3F : $code_point;
    }

    /**
     * Valid UTF-8 for a case-insensitive search: each invalid byte becomes a character for private use, so it is only
     * the same as itself.
     */
    private static function invalid_bytes_as_characters(string $str): string
    {
        $return = '';
        foreach (self::str_split_invalid_utf8($str) as $chr) {
            $return .= $chr < "\x80" || isset($chr[1]) ? $chr : (string) self::chr(0x10FF00 + \ord($chr));
        }

        return $return;
    }

    /**
     * str_split() of invalid UTF-8: each valid character, and each byte that is not part of one, on its own, so
     * nothing is lost and the result is the same on every PHP version, with and without mbstring (before:
     * mb_str_split() took a lead byte together with the next bytes, also a valid "b" after "\xC3"; on PHP 7.1 - 7.3
     * and without mbstring, parts of the string or all of it were missing).
     *
     * @return list<string>
     *
     * @psalm-pure
     */
    private static function str_split_invalid_utf8(string $str): array
    {
        if (\preg_match_all(
            '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|[\x80-\xFF]/',
            $str,
            $matches
        ) === false) {
            // not expected (no "u" modifier, no backtracking): bytes, so that nothing gets lost
            return \str_split($str);
        }

        return $matches[0];
    }

    /**
     * Splits the string with the provided regular expression, returning an
     * array of strings. An optional integer $limit will truncate the
     * results.
     *
     * @param string $str
     * @param string $pattern  <p>The regex with which to split the string: Oniguruma syntax with mbregex, otherwise (always
     *                         from PHP 8.6 on) PCRE. Use only what both know, e.g. no intersection in a character class:
     *                         "[a-z&&[^aeiou]]" means something else in PCRE, "(?![aeiou])[a-z]" means the same in both.</p>
     * @param int    $limit    [optional] <p>Maximum number of results to return. Default: -1 === no limit</p>
     * @param string $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return string[]
     *                  <p>An array of strings.</p>
     *
     * @phpstan-return list<string>
     */
    public static function str_split_pattern(string $str, string $pattern, int $limit = -1, string $encoding = 'UTF-8'): array
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::parts_in_encoding(
                    self::str_split_pattern($str_utf8, self::convert_string($pattern, $encoding, 'UTF-8'), $limit),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($limit === 0) {
            return [];
        }

        if ($pattern === '') {
            return [$str];
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            if ($limit >= 0) {
                $result_tmp = self::mb_split_utf8($pattern, $str);
                if ($result_tmp === false) {
                    return [];
                }

                $result = [];
                foreach ($result_tmp as $item_tmp) {
                    if ($limit === 0) {
                        break;
                    }
                    --$limit;

                    $result[] = $item_tmp;
                }

                return $result;
            }

            $result = self::mb_split_utf8($pattern, $str);
            if ($result === false) {
                return [];
            }

            return $result;
        }

        if ($limit > 0) {
            ++$limit;
        } else {
            $limit = -1;
        }

        if (\strpos($pattern, '/') !== false) {
            // Skip backslash-escaped pairs before escaping an unescaped delimiter.
            $pattern = \preg_replace('~\\\\.(*SKIP)(*F)|/~s', '\/', $pattern);
            if ($pattern === null) {
                return [];
            }
        }

        $array = \preg_split('/' . $pattern . '/u', $str, $limit);
        if ($array === false) {
            return [];
        }

        if ($limit > 0 && \count($array) === $limit) {
            \array_pop($array);
        }

        return $array;
    }

    /**
     * Check if the string starts with the given substring.
     *
     * EXAMPLE: <code>
     * UTF8::str_starts_with('ΚόσμεMiddleEnd', 'Κόσμε'); // true
     * UTF8::str_starts_with('ΚόσμεMiddleEnd', 'κόσμε'); // false
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     *
     *
     * @return bool
     */
    public static function str_starts_with(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        if ($haystack === '') {
            return false;
        }

        if (\PHP_VERSION_ID >= 80000) {
            return \str_starts_with($haystack, $needle);
        }

        return \strncmp($haystack, $needle, self::strlen_in_byte($needle)) === 0;
    }

    /**
     * Returns true if the string begins with any of $substrings, false otherwise.
     *
     * - case-sensitive
     *
     * @param string   $str        <p>The input string.</p>
     * @param scalar[] $substrings <p>Substrings to look for.</p>
     *
     *
     * @return bool
     *              <p>Whether or not $str starts with $substring.</p>
     */
    public static function str_starts_with_any(string $str, array $substrings): bool
    {
        if ($str === '') {
            return false;
        }

        if ($substrings === []) {
            return false;
        }

        foreach ($substrings as &$substring) {
            if (self::str_starts_with($str, (string) $substring)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gets the substring after the first occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_substr_after_first_separator(string $str, string $separator, string $encoding = 'UTF-8'): string
    {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            $offset = \mb_strpos($str, $separator, 0, 'UTF-8');
            if ($offset === false) {
                return '';
            }

            return (string) \mb_substr(
                $str,
                $offset + (int) \mb_strlen($separator, 'UTF-8'),
                null,
                'UTF-8'
            );
        }

        $offset = self::strpos($str, $separator, 0, $encoding);
        if ($offset === false) {
            return '';
        }

        return (string) self::substr(
            $str,
            $offset + (int) self::strlen($separator, $encoding),
            null,
            $encoding
        );
    }

    /**
     * Gets the substring after the last occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_substr_after_last_separator(
        string $str,
        string $separator,
        string $encoding = 'UTF-8'
    ): string {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            $offset = \mb_strrpos($str, $separator, 0, 'UTF-8');
            if ($offset === false) {
                return '';
            }

            return (string) \mb_substr(
                $str,
                $offset + (int) \mb_strlen($separator, 'UTF-8'),
                null,
                'UTF-8'
            );
        }

        $offset = self::strrpos($str, $separator, 0, $encoding);
        if ($offset === false) {
            return '';
        }

        return (string) self::substr(
            $str,
            $offset + (int) self::strlen($separator, $encoding),
            null,
            $encoding
        );
    }

    /**
     * Gets the substring before the first occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_substr_before_first_separator(
        string $str,
        string $separator,
        string $encoding = 'UTF-8'
    ): string {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            $offset = \mb_strpos($str, $separator, 0, 'UTF-8');
            if ($offset === false) {
                return '';
            }

            return (string) \mb_substr(
                $str,
                0,
                $offset,
                'UTF-8'
            );
        }

        $offset = self::strpos($str, $separator, 0, $encoding);
        if ($offset === false) {
            return '';
        }

        return (string) self::substr(
            $str,
            0,
            $offset,
            $encoding
        );
    }

    /**
     * Gets the substring before the last occurrence of a separator.
     *
     * @param string $str       <p>The input string.</p>
     * @param string $separator <p>The string separator.</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_substr_before_last_separator(string $str, string $separator, string $encoding = 'UTF-8'): string
    {
        if ($separator === '' || $str === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            $offset = \mb_strrpos($str, $separator, 0, 'UTF-8');
            if ($offset === false) {
                return '';
            }

            return (string) \mb_substr(
                $str,
                0,
                $offset,
                'UTF-8'
            );
        }

        $offset = self::strrpos($str, $separator, 0, $encoding);
        if ($offset === false) {
            return '';
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        return (string) self::substr(
            $str,
            0,
            $offset,
            $encoding
        );
    }

    /**
     * Gets the substring after (or before via "$before_needle") the first occurrence of the "$needle".
     *
     * @param string $str           <p>The input string.</p>
     * @param string $needle        <p>The string to look for.</p>
     * @param bool   $before_needle [optional] <p>Default: false</p>
     * @param string $encoding      [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_substr_first(
        string $str,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '' || $needle === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            if ($before_needle) {
                $part = \mb_strstr(
                    $str,
                    $needle,
                    $before_needle,
                    'UTF-8'
                );
            } else {
                $part = \mb_strstr(
                    $str,
                    $needle,
                    false,
                    'UTF-8'
                );
            }
        } else {
            $part = self::strstr(
                $str,
                $needle,
                $before_needle,
                $encoding
            );
        }

        return $part === false ? '' : $part;
    }

    /**
     * Gets the substring after (or before via "$before_needle") the last occurrence of the "$needle".
     *
     * @param string $str           <p>The input string.</p>
     * @param string $needle        <p>The string to look for.</p>
     * @param bool   $before_needle [optional] <p>Default: false</p>
     * @param string $encoding      [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     */
    public static function str_substr_last(
        string $str,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '' || $needle === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            if ($before_needle) {
                $part = \mb_strrchr(
                    $str,
                    $needle,
                    $before_needle,
                    'UTF-8'
                );
            } else {
                $part = \mb_strrchr(
                    $str,
                    $needle,
                    false,
                    'UTF-8'
                );
            }
        } else {
            $part = self::strrchr(
                $str,
                $needle,
                $before_needle,
                $encoding
            );
        }

        return $part === false ? '' : $part;
    }

    /**
     * Surrounds $str with the given substring.
     *
     * @param string $str
     * @param string $substring <p>The substring to add to both sides.</p>
     *
     *
     * @return string
     *                <p>A string with the substring both prepended and appended.</p>
     *
     * @template T as string
     * @template TSub as string
     * @phpstan-param T $str
     * @phpstan-param TSub $substring
     * @phpstan-return (T is non-empty-string ? non-empty-string : (TSub is non-empty-string ? non-empty-string : string))
     */
    public static function str_surround(string $str, string $substring): string
    {
        return $substring . $str . $substring;
    }

    /**
     * Returns a trimmed string with the first letter of each word capitalized.
     * Also accepts an array, $ignore, allowing you to list words not to be
     * capitalized.
     *
     * @param string        $str
     * @param string[]|null $ignore                        [optional] <p>An array of words not to capitalize or
     *                                                     null. Default: null</p>
     * @param string        $encoding                      [optional] <p>Default: 'UTF-8'</p>
     * @param bool          $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the
     *                                                     string.</p>
     * @param string|null   $lang                          [optional] <p>Set the language for special cases: az,
     *                                                     el, lt, tr</p>
     * @param bool          $try_to_keep_the_string_length [optional] <p>true === try to keep the string length:
     *                                                     e.g. ẞ -> ß</p>
     * @param bool          $use_trim_first                [optional] <p>true === trim the input string,
     *                                                     first</p>
     * @param string|null   $word_define_chars             [optional] <p>An string of chars that will be used as
     *                                                     whitespace separator === words.</p>
     *
     *
     * @return string
     *                <p>The titleized string.</p>
     */
    public static function str_titleize(
        string $str,
        ?array $ignore = null,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false,
        bool $use_trim_first = true,
        ?string $word_define_chars = null
    ): string {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // the regular expression needs UTF-8
                foreach ($ignore ?? [] as $key => $word) {
                    $ignore[$key] = self::convert_string((string) $word, $encoding, 'UTF-8');
                }

                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_titleize(
                        $str_utf8,
                        $ignore,
                        'UTF-8',
                        $clean_utf8,
                        $lang,
                        $try_to_keep_the_string_length,
                        $use_trim_first,
                        self::convert_string($word_define_chars ?? '', $encoding, 'UTF-8')
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($use_trim_first) {
            $str = \trim($str);
        }

        if ($clean_utf8) {
            $str = self::clean($str);
        }

        $word_define_chars = \preg_quote($word_define_chars ?? '', '/');

        if (
            \PHP_VERSION_ID >= 80200 // before, the native functions depend on the locale
            &&
            $lang === null
            &&
            $word_define_chars === ''
            &&
            ($ignore ?? []) === []
            &&
            \preg_match('/[\x80-\xFF]/', $str) === 0
        ) {
            return \ucwords(\strtolower($str), " \t\n\v\f\r");
        }

        $str = (string) \preg_replace_callback(
            '/([^\\s' . $word_define_chars . '])([^\\s' . $word_define_chars . ']*)/u',
            static function (array $match) use ($try_to_keep_the_string_length, $lang, $ignore): string {
                if ($ignore !== null && \in_array($match[0], $ignore, true)) {
                    return $match[0];
                }

                // the Final Sigma rule and the rules of some languages need the whole word
                if ($lang !== null || \strpos($match[2], 'Σ') !== false) {
                    return self::ucfirst(
                        self::strtolower($match[0], 'UTF-8', false, $lang, $try_to_keep_the_string_length),
                        'UTF-8',
                        false,
                        $lang,
                        $try_to_keep_the_string_length
                    );
                }

                return self::ucfirst($match[1], 'UTF-8', false, null, $try_to_keep_the_string_length)
                       . self::strtolower($match[2], 'UTF-8', false, null, $try_to_keep_the_string_length);
            },
            $str
        );

        return $str;
    }

    /**
     * Convert a string into a obfuscate string.
     *
     * EXAMPLE: <code>
     *
     * UTF8::str_obfuscate('lars@moelleken.org', 0.5, '*', ['@', '.']); // e.g. "l***@m**lleke*.*r*"
     * </code>
     *
     * @param string   $str
     * @param float    $percent
     * @param string   $obfuscateChar
     * @param string[] $keepChars
     *
     *
     * @return string
     *                <p>The obfuscate string.</p>
     */
    public static function str_obfuscate(
        string $str,
        float $percent = 0.5,
        string $obfuscateChar = '*',
        array $keepChars = []
    ): string {
        $obfuscateCharHelper = "\u{2603}";
        $str = \str_replace($obfuscateChar, $obfuscateCharHelper, $str);

        $chars = self::chars($str);
        $charsMax = \count($chars);
        // characters that already are $obfuscateChar are never counted below (only possible when it is
        // the helper char), so never ask for more than the rest, or the loop below would not end
        $charsChangeable = $charsMax;
        if ($obfuscateChar === $obfuscateCharHelper) {
            $charsChangeable -= \count(\array_keys($chars, $obfuscateChar, true));
        }
        $charsMaxChange = \min($charsChangeable, \round($charsMax * $percent));
        $charsCounter = 0;
        $charKeyDone = [];

        while ($charsCounter < $charsMaxChange) {
            foreach ($chars as $charKey => $char) {
                if (isset($charKeyDone[$charKey])) {
                    continue;
                }

                if (\random_int(0, 100) > 50) {
                    continue;
                }

                if ($char === $obfuscateChar) {
                    continue;
                }

                ++$charsCounter;
                $charKeyDone[$charKey] = true;

                if ($charsCounter > $charsMaxChange) {
                    break;
                }

                if (\in_array($char, $keepChars, true)) {
                    continue;
                }

                $chars[$charKey] = $obfuscateChar;
            }
        }

        $str = \implode('', $chars);

        return \str_replace($obfuscateCharHelper, $obfuscateChar, $str);
    }

    /**
     * Returns a trimmed string in proper title case.
     *
     * Also accepts an array, $ignore, allowing you to list words not to be
     * capitalized.
     *
     * Adapted from John Gruber's script.
     *
     * @see https://gist.github.com/gruber/9f9e8650d68b13ce4d78
     *
     * @param string   $str
     * @param string[] $ignore   <p>An array of words not to capitalize.</p>
     * @param string   $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The titleized string.</p>
     */
    public static function str_titleize_for_humans(
        string $str,
        array $ignore = [],
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // the regular expressions need UTF-8
                foreach ($ignore as $key => $word) {
                    $ignore[$key] = self::convert_string((string) $word, $encoding, 'UTF-8');
                }

                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::str_titleize_for_humans($str_utf8, $ignore), $encoding, $str, $str_utf8);
            }
        }

        $small_words = [
            '(?<!q&)a',
            'an',
            'and',
            'as',
            'at(?!&t)',
            'but',
            'by',
            'en',
            'for',
            'if',
            'in',
            'of',
            'on',
            'or',
            'the',
            'to',
            'v[.]?',
            'via',
            'vs[.]?',
        ];

        if ($ignore !== []) {
            $small_words = \array_merge($small_words, $ignore);
        }

        $small_words_rx = \implode('|', $small_words);
        $apostrophe_rx = '(?x: [\'’\x{92}\x{10FF27}] [[:lower:]\pM]* )?'; // U+0092 and U+10FF27: "&#146;" and "&#39;", see "str_to_words()"

        // "\b", but a combining mark belongs to its letter, e.g. in "é" as two characters (in "\b" only since PCRE 10.43)
        $boundary_rx = '(?:(?<![\pL\pN\pM_])(?=[\pL\pN_])|(?<=[\pL\pN\pM_])(?![\pL\pN\pM_]))';

        $str = \trim($str);

        if (!self::has_lowercase($str)) {
            $str = self::strtolower($str, $encoding);
        }

        // the main substitutions
        $str = (string) \preg_replace_callback(
            '~' . $boundary_rx . ' (_*) (?:                                                 # 1. Leading underscore and
                        ( (?<=[ ][/\\\\]) [[:alpha:]\pM]+ [-_[:alpha:]\pM/\\\\]+ |            # 2. file path or
                          [-_[:alpha:]\pM]+ [@.:] [-_[:alpha:]\pM@.:/]+ ' . $apostrophe_rx . ' )  #    URL, domain, or email
                        |                                                                   #
                        ( (?i: ' . $small_words_rx . ' ) ' . $apostrophe_rx . ' )           # 3. or small word (case-insensitive)
                        |                                                                   #
                        ( [[:alpha:]] [[:lower:]\pM\'’\x{92}\x{10FF27}()\[\]{}]* ' . $apostrophe_rx . ' )      # 4. or word w/o internal caps
                        |                                                                   #
                        ( [[:alpha:]] [[:alpha:]\pM\'’\x{92}\x{10FF27}()\[\]{}]* ' . $apostrophe_rx . ' )      # 5. or some other word
                      ) (_*) ' . $boundary_rx . '                                           # 6. With trailing underscore
                    ~ux',
            /**
             * @param string[] $matches
             *
                     *
             * @return string
             */
            static function (array $matches) use ($encoding): string {
                // preserve leading underscore
                $str = $matches[1];
                if ($matches[2] !== '') {
                    // preserve URLs, domains, emails and file paths
                    $str .= $matches[2];
                } elseif ($matches[3] !== '') {
                    // lower-case small words
                    $str .= self::strtolower($matches[3], $encoding);
                } elseif ($matches[4] !== '') {
                    // capitalize word w/o internal caps
                    $str .= static::ucfirst($matches[4], $encoding);
                } else {
                    // preserve other kinds of word (iPhone)
                    $str .= $matches[5];
                }
                // preserve trailing underscore
                $str .= $matches[6];

                return $str;
            },
            $str
        );

        // Exceptions for small words: capitalize at start of title...
        $str = (string) \preg_replace_callback(
            '~(  \\A [[:punct:]]*            # start of title...
                      |  [:.;?!][ ]+                # or of subsentence...
                      |  [ ][\'"“‘(\[][ ]* )        # or of inserted subphrase...
                      ( ' . $small_words_rx . ' ) ' . $boundary_rx . ' # ...followed by small word
                     ~uxi',
            /**
             * @param string[] $matches
             *
                     *
             * @return string
             */
            static function (array $matches) use ($encoding): string {
                return $matches[1] . static::ucfirst($matches[2], $encoding);
            },
            $str
        );

        // ...and end of title
        $str = (string) \preg_replace_callback(
            '~' . $boundary_rx . ' ( ' . $small_words_rx . ' ) # small word...
                      (?= [[:punct:]]* \Z          # ...at the end of the title...
                      |   [\'"’”)\]] [ ] )         # ...or of an inserted subphrase?
                     ~uxi',
            /**
             * @param string[] $matches
             *
                     *
             * @return string
             */
            static function (array $matches) use ($encoding): string {
                return static::ucfirst($matches[1], $encoding);
            },
            $str
        );

        // Exceptions for small words in hyphenated compound words.
        // e.g. "in-flight" -> In-Flight
        $str = (string) \preg_replace_callback(
            '~' . $boundary_rx . '
                        (?<! -)                   # Negative lookbehind for a hyphen; we do not want to match man-in-the-middle but do want (in-flight)
                        ( ' . $small_words_rx . ' )
                        (?= -[[:alpha:]]+)        # lookahead for "-someword"
                       ~uxi',
            /**
             * @param string[] $matches
             *
                     *
             * @return string
             */
            static function (array $matches) use ($encoding): string {
                return static::ucfirst($matches[1], $encoding);
            },
            $str
        );

        // e.g. "Stand-in" -> "Stand-In" (Stand is already capped at this point)
        $str = (string) \preg_replace_callback(
            '~' . $boundary_rx . '
                      (?<!…)                    # Negative lookbehind for a hyphen; we do not want to match man-in-the-middle but do want (stand-in)
                      ( [[:alpha:]\pM]+- )      # $1 = first word and hyphen, should already be properly capped
                      ( ' . $small_words_rx . ' ) # ...followed by small word
                      (?!	- )                 # Negative lookahead for another -
                     ~uxi',
            /**
             * @param string[] $matches
             *
                     *
             * @return string
             */
            static function (array $matches) use ($encoding): string {
                return $matches[1] . static::ucfirst($matches[2], $encoding);
            },
            $str
        );

        return $str;
    }

    /**
     * Get a binary representation of a specific string.
     *
     * @see UTF8::binary_to_str() Opposite operation
     *
     * EXAMPLE: <code>UTF8::str_to_binary('😃'); // '11110000100111111001100010000011'</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return false|string
     *                      <p>false on error</p>
     */
    public static function str_to_binary(string $str)
    {
        $value = \unpack('H*', $str);
        if ($value === false) {
            return false;
        }

        return \base_convert($value[1], 16, 2);
    }

    /**
     * @param string   $str
     * @param bool     $remove_empty_values <p>Remove empty values.</p>
     * @param int|null $remove_short_values <p>The min. string length or null to disable</p>
     * @param string   $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string[]
     *
     * @phpstan-return list<string>
     */
    public static function str_to_lines(
        string $str,
        bool $remove_empty_values = false,
        ?int $remove_short_values = null,
        string $encoding = 'UTF-8'
    ): array {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::parts_in_encoding(
                    self::str_to_lines($str_utf8, $remove_empty_values, $remove_short_values),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '') {
            return $remove_empty_values ? [] : [''];
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            $return = self::mb_split_utf8("[\r\n]{1,2}", $str);
        } else {
            $return = \preg_split("/[\r\n]{1,2}/u", $str);
        }

        if ($return === false) {
            return $remove_empty_values ? [] : [''];
        }

        if (
            $remove_short_values === null
            &&
            !$remove_empty_values
        ) {
            return $return;
        }

        return self::reduce_string_array(
            $return,
            $remove_empty_values,
            $remove_short_values
        );
    }

    /**
     * Convert a string into an array of words.
     *
     * EXAMPLE: <code>UTF8::str_to_words('中文空白 oöäü#s', '#') // array('', '中文空白', ' ', 'oöäü#s', '')</code>
     *
     * @param string   $str
     * @param string   $char_list           <p>Additional chars for the definition of "words".</p>
     * @param bool     $remove_empty_values <p>Remove empty values.</p>
     * @param int|null $remove_short_values <p>The min. string length or null to disable</p>
     * @param string   $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return list<string>
     *
     * @phpstan-return ($remove_empty_values is true ? list<string> : non-empty-list<string>)
     */
    public static function str_to_words(
        string $str,
        string $char_list = '',
        bool $remove_empty_values = false,
        ?int $remove_short_values = null,
        string $encoding = 'UTF-8'
    ): array {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::parts_in_encoding(
                    self::str_to_words(
                        $str_utf8,
                        self::convert_string($char_list, $encoding, 'UTF-8'),
                        $remove_empty_values,
                        $remove_short_values
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '') {
            return $remove_empty_values ? [] : [''];
        }

        // a word starts with a letter, and the combining marks and joiners behind a letter belong to it, e.g. the accent of
        // "é" as two characters, the vowel signs of "हिन्दी" and the ZERO WIDTH NON-JOINER of "می‌خواهم"
        $word = self::rxClass($char_list, '\pL') . self::rxClass($char_list, '\pL\pM\x{200C}\x{200D}') . '*';

        // U+0092, U+0096 and U+0097: "’", "–" and "—" as "&#146;", "&#150;" and "&#151;", or from WINDOWS-1252 text that
        // was read as ISO-8859-1; U+10FF27 and U+10FF2D: "&#39;" and "&#45;", see "convert_string()"
        $return = \preg_split("/({$word}(?:[\p{Pd}’'\x{92}\x{96}\x{97}\x{10FF27}\x{10FF2D}]{$word})*+)/u", $str, -1, \PREG_SPLIT_DELIM_CAPTURE);
        if ($return === false) {
            return $remove_empty_values ? [] : [''];
        }

        if (
            $remove_short_values === null
            &&
            !$remove_empty_values
        ) {
            return $return;
        }

        return \array_map(
            'strval',
            self::reduce_string_array($return, $remove_empty_values, $remove_short_values)
        );
    }

    /**
     * Truncates the string to a given length. If $substring is provided, and
     * truncating occurs, the string is further truncated so that the substring
     * may be appended without exceeding the desired length.
     *
     * @param string $str
     * @param int    $length    <p>Desired length of the truncated string.</p>
     * @param string $substring [optional] <p>The substring to append if it can fit. Default: ''</p>
     * @param string $encoding  [optional] <p>Default: 'UTF-8'</p>
     *
     *
     * @return string
     *                <p>A string after truncating.</p>
     */
    public static function str_truncate(
        string $str,
        int $length,
        string $substring = '',
        string $encoding = 'UTF-8'
    ): string {
        if ($str === '') {
            return '';
        }

        if ($encoding === 'UTF-8') {
            if ($length >= (int) \mb_strlen($str, 'UTF-8')) {
                return $str;
            }

            if ($substring !== '') {
                $length -= (int) \mb_strlen($substring, 'UTF-8');
                if ($length <= 0) {
                    return $substring;
                }

                /** @noinspection UnnecessaryCastingInspection */
                return (string) \mb_substr($str, 0, $length, 'UTF-8') . $substring;
            }

            return (string) \mb_substr($str, 0, $length, 'UTF-8');
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        if ($length >= (int) self::strlen($str, $encoding)) {
            return $str;
        }

        if ($substring !== '') {
            $length -= (int) self::strlen($substring, $encoding);
            if ($length <= 0) {
                return $substring;
            }
        }

        return (
            (string) self::substr(
                $str,
                0,
                $length,
                $encoding
            )
        ) . $substring;
    }

    /**
     * Truncates the string to a given length, while ensuring that it does not
     * split words. If $substring is provided, and truncating occurs, the
     * string is further truncated so that the substring may be appended without
     * exceeding the desired length.
     *
     * @param string $str
     * @param int    $length                                 <p>Desired length of the truncated string.</p>
     * @param string $substring                              [optional] <p>The substring to append if it can fit.
     *                                                       Default:
     *                                                       ''</p>
     * @param string $encoding                               [optional] <p>Default: 'UTF-8'</p>
     * @param bool   $ignore_do_not_split_words_for_one_word [optional] <p>Default: false</p>
     *
     *
     * @return string
     *                <p>A string after truncating.</p>
     */
    public static function str_truncate_safe(
        string $str,
        int $length,
        string $substring = '',
        string $encoding = 'UTF-8',
        bool $ignore_do_not_split_words_for_one_word = false
    ): string {
        if ($str === '' || $length <= 0) {
            return $substring;
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            if ($encoding !== 'UTF-8') { // the words are split by an UTF-8 space
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::str_truncate_safe(
                        $str_utf8,
                        $length,
                        self::convert_string($substring, $encoding, 'UTF-8'),
                        'UTF-8',
                        $ignore_do_not_split_words_for_one_word
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($length >= (int) \mb_strlen($str, 'UTF-8')) {
            return $str;
        }

        // need to further trim the string so we can append the substring
        $length -= (int) \mb_strlen($substring, 'UTF-8');
        if ($length <= 0) {
            return $substring;
        }

        /** @var false|string $truncated - needed for PhpStan (stubs error) */
        $truncated = \mb_substr($str, 0, $length, 'UTF-8');
        if ($truncated === false) {
            return '';
        }

        // if the last word was truncated (for the padding, see "extract_text()")
        $space_position = \mb_strpos($str . \str_repeat("\0", $length + 3), ' ', $length - 1, 'UTF-8');
        if ($space_position !== $length) {
            // find pos of the last occurrence of a space, get up to that
            $last_position = \mb_strrpos($truncated, ' ', 0, 'UTF-8');

            if (
                $last_position !== false
                ||
                (
                    $space_position !== false
                    &&
                    !$ignore_do_not_split_words_for_one_word
                )
            ) {
                $truncated = (string) \mb_substr($truncated, 0, (int) $last_position, 'UTF-8');
            }
        }

        return $truncated . $substring;
    }

    /**
     * Returns a lowercase and trimmed string separated by underscores.
     * Underscores are inserted before uppercase characters (with the exception
     * of the first character of the string), and in place of spaces as well as
     * dashes.
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The underscored string.</p>
     */
    public static function str_underscored(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            return self::str_delimit($str, self::convert_string('_', 'UTF-8', $encoding), $encoding);
        }

        return self::str_delimit($str, '_');
    }

    /**
     * Returns an UpperCamelCase version of the supplied string. It trims
     * surrounding spaces, capitalizes letters following digits, spaces, dashes
     * and underscores, and removes spaces, dashes, underscores.
     *
     * @param string      $str                           <p>The input string.</p>
     * @param string      $encoding                      [optional] <p>Default: 'UTF-8'</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     *                <p>A string in UpperCamelCase.</p>
     */
    public static function str_upper_camelize(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        return self::ucfirst(self::str_camelize($str, $encoding), $encoding, $clean_utf8, $lang, $try_to_keep_the_string_length);
    }

    /**
     * Get the number of words in a specific string.
     *
     * EXAMPLES: <code>
     * // format: 0 -> return only word count (int)
     * //
     * UTF8::str_word_count('中文空白 öäü abc#c'); // 4
     * UTF8::str_word_count('中文空白 öäü abc#c', 0, '#'); // 3
     *
     * // format: 1 -> return words (array)
     * //
     * UTF8::str_word_count('中文空白 öäü abc#c', 1); // array('中文空白', 'öäü', 'abc', 'c')
     * UTF8::str_word_count('中文空白 öäü abc#c', 1, '#'); // array('中文空白', 'öäü', 'abc#c')
     *
     * // format: 2 -> return words with offset (array)
     * //
     * UTF8::str_word_count('中文空白 öäü ab#c', 2); // array(0 => '中文空白', 5 => 'öäü', 9 => 'abc', 13 => 'c')
     * UTF8::str_word_count('中文空白 öäü ab#c', 2, '#'); // array(0 => '中文空白', 5 => 'öäü', 9 => 'abc#c')
     * </code>
     *
     * @param string $str       <p>The input string.</p>
     * @param int    $format    [optional] <p>
     *                          <strong>0</strong> => return a number of words (default)<br>
     *                          <strong>1</strong> => return an array of words<br>
     *                          <strong>2</strong> => return an array of words with word-offset as key
     *                          </p>
     * @param string $char_list [optional] <p>Additional chars that contains to words and do not start a new word.</p>
     *
     *
     * @return int|string[]
     *                      <p>The number of words in the string.</p>
     *
     * @phpstan-param 0|1|2 $format
     * @phpstan-return ($format is 2 ? array<int, string> : ($format is 1 ? list<string> : 0|positive-int))
     */
    public static function str_word_count(string $str, int $format = 0, string $char_list = '')
    {
        $str_parts = self::str_to_words($str, $char_list);

        $len = \count($str_parts);

        if ($format === 1) {
            $number_of_words = [];
            for ($i = 1; $i < $len; $i += 2) {
                $number_of_words[] = $str_parts[$i];
            }

            return $number_of_words;
        }

        if ($format === 2) {
            $number_of_words = [];
            $offset = (int) self::strlen($str_parts[0]);
            for ($i = 1; $i < $len; $i += 2) {
                $number_of_words[$offset] = $str_parts[$i];
                $offset += (int) self::strlen($str_parts[$i]) + (int) self::strlen($str_parts[$i + 1]);
            }

            return $number_of_words;
        }

        $number_of_words = (int) (($len - 1) / 2);

        /* @phpstan-ignore-next-line | it should be 0|positive-int, maybe nested "phpstan-return" is not working? */
        return $number_of_words;
    }

    /**
     * Case-insensitive string comparison.
     *
     * INFO: Case-insensitive version of UTF8::strcmp()
     *
     * EXAMPLE: <code>UTF8::strcasecmp("iñtërnâtiôn\nàlizætiøn", "Iñtërnâtiôn\nàlizætiøn"); // 0</code>
     *
     * @param string $str1     <p>The first string.</p>
     * @param string $str2     <p>The second string.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if str1 is less than str2;<br>
     *             <strong>&gt; 0</strong> if str1 is greater than str2,<br>
     *             <strong>0</strong> if they are equal
     */
    public static function strcasecmp(
        string $str1,
        string $str2,
        string $encoding = 'UTF-8'
    ): int {
        if ($encoding !== 'UTF-8') { // $encoding may not have the character that a letter is folded to
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$str1, $str2] = self::convert_strings($str1, $str2, $encoding);
        }

        return self::strcmp(
            self::comparable_case($str1),
            self::comparable_case($str2)
        );
    }

    /**
     * Case-sensitive string comparison.
     *
     * EXAMPLE: <code>UTF8::strcmp("iñtërnâtiôn\nàlizætiøn", "iñtërnâtiôn\nàlizætiøn"); // 0</code>
     *
     * @param string $str1 <p>The first string.</p>
     * @param string $str2 <p>The second string.</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if str1 is less than str2<br>
     *             <strong>&gt; 0</strong> if str1 is greater than str2<br>
     *             <strong>0</strong> if they are equal
     */
    public static function strcmp(string $str1, string $str2): int
    {
        if ($str1 === $str2) {
            return 0;
        }

        // "false" for invalid UTF-8 (and for strings in another encoding): the bytes as they are
        $str1_nfd = \Normalizer::normalize($str1, \Normalizer::NFD);
        $str2_nfd = \Normalizer::normalize($str2, \Normalizer::NFD);

        $cmp = \strcmp(
            \is_string($str1_nfd) ? $str1_nfd : $str1,
            \is_string($str2_nfd) ? $str2_nfd : $str2
        );

        /* @phpstan-ignore-next-line | legacy defensive check */
        if (!is_int($cmp)) {
            /* @phpstan-ignore-next-line | legacy defensive check */
            return $cmp < 0 ? -1 : ($cmp > 0 ? 1 : 0);
        }

        return $cmp === 0 ? 0 : ($cmp < 0 ? -1 : 1);
    }

    /**
     * Find length of initial segment not matching mask.
     *
     * @param string   $str
     * @param string   $char_list
     * @param int      $offset
     * @param int|null $length
     * @param string   $encoding  [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *
     * @phpstan-return 0|positive-int
     */
    public static function strcspn(
        string $str,
        string $char_list,
        int $offset = 0,
        ?int $length = null,
        string $encoding = 'UTF-8'
    ): int {
        if ($encoding !== 'UTF-8') { // the regex below needs UTF-8
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$str, $char_list] = self::convert_strings($str, $char_list, $encoding);
        }

        if ($offset || $length !== null) {
            $min = -self::strlen_in_byte($str);
            $offset = \max($offset, $min);
            if ($length !== null) {
                $length = \max($length, $min);
            }

            $str = (string) \mb_substr($str, $offset, $length, 'UTF-8');
        }

        if ($str === '') {
            return 0;
        }

        if ($char_list === '') {
            return (int) self::strlen($str);
        }

        $matches = [];
        if (\preg_match('/^(.*?)' . self::rxClass($char_list) . '/us', $str, $matches)) {
            $return = self::strlen($matches[1]);
            if ($return === false) {
                return 0;
            }

            return $return;
        }

        return (int) self::strlen($str);
    }

    /**
     * Create a UTF-8 string from code points.
     *
     * @see UTF8::codepoints() Opposite operation
     *
     * EXAMPLE: <code>UTF8::string(array(246, 228, 252)); // 'öäü'</code>
     *
     * @param int|int[]|string|string[] $intOrHex <p>Integer or Hexadecimal codepoints.</p>
     *
     * @phpstan-param int[]|numeric-string[]|int|numeric-string $intOrHex
     *
     *
     * @return string
     *                <p>A UTF-8 encoded string: a high surrogate directly followed by a low surrogate gives the code
     *                point of the pair; other surrogates and values below 0 or above U+10FFFF give "".</p>
     */
    public static function string($intOrHex): string
    {
        if (!\is_array($intOrHex)) {
            $intOrHex = [$intOrHex];
        }

        // a longer list: all at once, if there is nothing to join or to leave out (for a short list, the checks cost
        // more than they save)
        $count = \count($intOrHex);
        if ($count > 8) {
            $min = \min($intOrHex);
            $max = \max($intOrHex);
            if (
                \is_numeric($min) /* @phpstan-ignore-line | bad inputs: "null" and "false" would compare as boolean */
                &&
                $min >= 0
                &&
                (
                    $max < 0x80
                    ||
                    (
                        self::$SUPPORT['mbstring'] === true
                        &&
                        ($max < 0xD800 || ($max > 0xDFFF && $max <= 0x10FFFF))
                    )
                )
            ) {
                $str = '';
                $intOrHex = \array_values($intOrHex);
                for ($i = 0; $i < $count; $i += 4096) { // not too many arguments for "pack()"
                    $chunk = \array_slice($intOrHex, $i, 4096);
                    if ($max < 0x80) {
                        $str .= \pack('C*', ...$chunk);

                        continue;
                    }

                    $utf32 = \pack('N*', ...$chunk);
                    if ($max > 0xDFFF && !\mb_check_encoding($utf32, 'UTF-32BE')) { // a surrogate
                        $str = null;

                        break;
                    }
                    $str .= (string) \mb_convert_encoding($utf32, 'UTF-8', 'UTF-32BE');
                }

                if ($str !== null) {
                    return $str;
                }
            }
        }

        // the same with and without mbstring (before: "mb_convert_encoding('&#…;', 'UTF-8', 'HTML-ENTITIES')", which
        // gave invalid UTF-8 for surrogates with mbstring and the entities as text without it, or above U+10FFFF);
        // without a call of "UTF8::chr()" for every code point, which takes longer
        $str = '';
        $high = null;
        foreach ($intOrHex as $strPart) {
            $code_point = (int) $strPart;

            if ($code_point >= 0xD800 && $code_point <= 0xDFFF) {
                if ($code_point <= 0xDBFF) {
                    $high = $code_point;

                    continue;
                }
                if ($high === null) {
                    continue;
                }
                $code_point = (($high - 0xD800) << 10) + ($code_point - 0xDC00) + 0x10000;
            }
            $high = null;

            if ($code_point < 0x80) {
                if ($code_point >= 0) {
                    $str .= \chr($code_point);
                }
            } elseif ($code_point < 0x800) {
                $str .= \chr(0xC0 | $code_point >> 6)
                        . \chr(0x80 | $code_point & 0x3F);
            } elseif ($code_point < 0x10000) {
                $str .= \chr(0xE0 | $code_point >> 12)
                        . \chr(0x80 | $code_point >> 6 & 0x3F)
                        . \chr(0x80 | $code_point & 0x3F);
            } elseif ($code_point <= 0x10FFFF) {
                $str .= \chr(0xF0 | $code_point >> 18)
                        . \chr(0x80 | $code_point >> 12 & 0x3F)
                        . \chr(0x80 | $code_point >> 6 & 0x3F)
                        . \chr(0x80 | $code_point & 0x3F);
            }
        }

        return $str;
    }

    /**
     * Checks if string starts with "BOM" (Byte Order Mark Character) character.
     *
     * EXAMPLE: <code>UTF8::string_has_bom("\xef\xbb\xbf foobar"); // true</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return bool
     *              <p>
     *              <strong>true</strong> if the string has BOM at the start,<br>
     *              <strong>false</strong> otherwise
     *              </p>
     */
    public static function string_has_bom(string $str): bool
    {
        foreach (self::$BOM as $bom_string => &$bom_byte_length) {
            if (\strncmp($str, $bom_string, $bom_byte_length) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip HTML and PHP tags from a string + clean invalid UTF-8.
     *
     * EXAMPLE: <code>UTF8::strip_tags("<span>κόσμε\xa0\xa1</span>"); // 'κόσμε'</code>
     *
     * @see http://php.net/manual/en/function.strip-tags.php
     *
     * @param string      $str            <p>
     *                                    The input string.
     *                                    </p>
     * @param string|null $allowable_tags [optional] <p>
     *                                    You can use the optional second parameter to specify tags which should
     *                                    not be stripped.
     *                                    </p>
     *                                    <p>
     *                                    HTML comments and PHP tags are also stripped. This is hardcoded and
     *                                    can not be changed with allowable_tags.
     *                                    </p>
     * @param bool        $clean_utf8     [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return string
     *                <p>The stripped string.</p>
     */
    public static function strip_tags(
        string $str,
        ?string $allowable_tags = null,
        bool $clean_utf8 = false
    ): string {
        if ($str === '') {
            return '';
        }

        if ($clean_utf8) {
            $str = self::clean($str);
        }

        if ($allowable_tags === null) {
            return \strip_tags($str);
        }

        return \strip_tags($str, $allowable_tags);
    }

    /**
     * Strip all whitespace characters. This includes tabs and newline
     * characters, as well as multibyte whitespace such as the thin space
     * and ideographic space.
     *
     * EXAMPLE: <code>UTF8::strip_whitespace('   Ο     συγγραφέας  '); // 'Οσυγγραφέας'</code>
     *
     * @param string $str
     * @param string $encoding [optional] <p>The encoding of $str. Default is UTF-8</p>
     *
     *
     * @return string
     */
    public static function strip_whitespace(string $str, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::strip_whitespace($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        if ($str === '') {
            return '';
        }

        return (string) \preg_replace('/[[:space:]]+/u', '', $str);
    }

    /**
     * Find the position of the first occurrence of a substring in a string, case-insensitive.
     *
     * INFO: use UTF8::stripos_in_byte() for the byte-length
     *
     * EXAMPLE: <code>UTF8::stripos('aσσb', 'ΣΣ'); // 1</code> (σσ == ΣΣ)
     *
     * @see http://php.net/manual/en/function.mb-stripos.php
     *
     * @param string $haystack   <p>The string from which to get the position of the first occurrence of needle.</p>
     * @param string $needle     <p>The string to find in haystack.</p>
     * @param int    $offset     [optional] <p>The position in haystack to start searching.</p>
     * @param string $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|int
     *                   Return the <strong>(int)</strong> numeric position of the first occurrence of needle in the
     *                   haystack string,<br> or <strong>false</strong> if needle is not found
     *
     * @phpstan-return false|0|positive-int
     */
    public static function stripos(
        string $haystack,
        string $needle,
        int $offset = 0,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '') {
            if (\PHP_VERSION_ID >= 80000 && $needle === '') {
                return 0;
            }

            return false;
        }

        if ($needle === '' && \PHP_VERSION_ID < 80000) {
            return false;
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($encoding !== 'UTF-8') { // $encoding may not have the other case of a letter
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$haystack, $needle_utf8] = self::convert_strings($haystack, $needle, $encoding);
            if ($needle_utf8 === '' && $needle !== '') {
                return false; // no character, e.g. "\n" in UTF-16
            }
            $needle = $needle_utf8;
        }

        if (self::$SUPPORT['mbstring'] === true) {
            $return = \mb_stripos($haystack, $needle, $offset, 'UTF-8');
            if ($return === false || $offset !== 0 || \mb_check_encoding($needle, 'UTF-8')) {
                return $return;
            }
        }

        // invalid UTF-8: all invalid bytes are the same for mbstring, and PCRE gives a warning
        if ($offset === 0 && \preg_match('//u', $needle) !== 1) {
            return self::position_of_invalid_utf8($haystack, $needle, false);
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($haystack . $needle)) {
            return \stripos($haystack, $needle, $offset);
        }

        //
        // fallback via PCRE: "/iu" matches with the simple case folding, like "mb_stripos()", and finds the needle in
        // $haystack itself, so the position is the number of chars before it (no case conversion of $haystack)
        //

        if ($offset === 0) {
            $result = \preg_match('/' . \preg_quote($needle, '/') . '/iu', $haystack, $match, \PREG_OFFSET_CAPTURE);
            if ($result === 0) {
                return false;
            }

            if ($result === 1) {
                return (int) self::strlen(\substr($haystack, 0, $match[0][1]));
            }

            // invalid UTF-8 or a PCRE error: the vanilla code below
            self::reset_preg_last_error();
        }

        //
        // fallback via vanilla php
        //

        $haystack = self::strtocasefold($haystack, true, false, 'UTF-8', null, false);
        $needle = self::strtocasefold($needle, true, false, 'UTF-8', null, false);

        return self::strpos($haystack, $needle, $offset);
    }

    /**
     * Returns all of haystack starting from and including the first occurrence of needle to the end.
     *
     * EXAMPLE: <code>
     * $str = 'iñtërnâtiônàlizætiøn';
     * $search = 'NÂT';
     *
     * UTF8::stristr($str, $search); // 'nâtiônàlizætiøn'
     * UTF8::stristr($str, $search, true); // 'iñtër'
     * </code>
     *
     * @param string $haystack      <p>The input string. Must be valid UTF-8.</p>
     * @param string $needle        <p>The string to look for. Must be valid UTF-8.</p>
     * @param bool   $before_needle [optional] <p>
     *                              If <b>TRUE</b>, it returns the part of the
     *                              haystack before the first occurrence of the needle (excluding the needle).
     *                              </p>
     * @param string $encoding      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8    [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|string
     *                      <p>A sub-string,<br>or <strong>false</strong> if needle is not found.</p>
     */
    public static function stristr(
        string $haystack,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '') {
            if (\PHP_VERSION_ID >= 80000 && $needle === '') {
                return '';
            }

            return false;
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($needle === '') {
            if (\PHP_VERSION_ID >= 80000) {
                return $haystack;
            }

            return false;
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($encoding !== 'UTF-8') {
            if (\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT', 'BASE64', 'QUOTED-PRINTABLE', 'QPRINT', 'UUENCODE', 'SJIS-MAC'], true)) {
                // "UTF8::substr()" does not count the characters of UTF-8 here
                $haystack_utf8 = self::convert_string($haystack, $encoding, 'UTF-8');
                $return = self::stristr($haystack_utf8, self::convert_string($needle, $encoding, 'UTF-8'), $before_needle);

                return $return === false ? false : self::parts_in_encoding([$return], $encoding, $haystack, $haystack_utf8)[0];
            }

            // mbstring makes "<" of "&lt;", and before PHP 8.3 "?" of a letter whose other case $encoding does not have
            $pos = self::stripos($haystack, $needle, 0, $encoding);
            if ($pos === false) {
                return false;
            }

            return $before_needle
                ? (string) self::substr($haystack, 0, $pos, $encoding)
                : (string) self::substr($haystack, $pos, null, $encoding);
        }

        if (self::$SUPPORT['mbstring'] === true) {
            return \mb_stristr($haystack, $needle, $before_needle, 'UTF-8');
        }

        if (ASCII::is_ascii($needle . $haystack)) {
            return \stristr($haystack, $needle, $before_needle);
        }

        \preg_match('/^(.*?)' . \preg_quote($needle, '/') . '/usi', $haystack, $match);

        if (!isset($match[1])) {
            return false;
        }

        if ($before_needle) {
            return $match[1];
        }

        // the match is a byte prefix of $haystack: no need to count its chars
        return \substr($haystack, \strlen($match[1]));
    }

    /**
     * Get the string length, not the byte-length!
     *
     * INFO: use UTF8::strlen_in_byte() for the byte-length
     *
     * EXAMPLE: <code>UTF8::strlen('Iñtërnâtiônàlizætiøn'); // 20</code>
     *
     * @see http://php.net/manual/en/function.mb-strlen.php
     *
     * @param string $str        <p>The string being checked for length.</p>
     * @param string $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|int
     *                   <p>
     *                   The number <strong>(int)</strong> of characters in the string $str having character encoding
     *                   $encoding.
     *                   (One multi-byte character counted as +1).
     *                   <br>
     *                   Can return <strong>false</strong>, if e.g. mbstring is not installed and we process invalid
     *                   chars.
     *                   </p>
     *
     * @phpstan-return false|0|positive-int
     */
    public static function strlen(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($str === '') {
            return 0;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($encoding === 'HTML-ENTITIES' || $encoding === 'HTML') { // deprecated in mbstring, and iconv does not know it
            $str = self::convert_string($str, $encoding, 'UTF-8');
            $encoding = 'UTF-8';
        }

        if ($clean_utf8) {
            // "mb_strlen" and "\iconv_strlen" returns wrong length,
            // if invalid characters are found in $str
            $str = self::clean($str);
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                /** @noinspection PhpUsageOfSilenceOperatorInspection - ignore warnings, it's working anyway */
                return @\mb_strlen($str, 'UTF-8');
            }

            try {
                /** @noinspection PhpUsageOfSilenceOperatorInspection */
                // skipcq: PHP-W1078 - PHP 7 gives a warning for an unknown encoding, "false" is handled below
                $return_tmp = @\mb_strlen($str, $encoding);
            } catch (\ValueError $exception) {
                $return_tmp = false;
            }

            /* @phpstan-ignore-next-line | "false" was at least the return type in the past */
            return $return_tmp === false
                ? \mb_strlen(self::convert_string($str, $encoding, 'UTF-8'), 'UTF-8') // maybe iconv knows the encoding
                : $return_tmp;
        }

        //
        // fallback for binary || ascii only
        //

        if (\in_array($encoding, ['CP850', 'ASCII', 'US-ASCII', '7BIT'], true)) {
            return \strlen($str);
        }

        if (
            $encoding !== 'UTF-8'
            &&
            self::$SUPPORT['mbstring'] === false
            &&
            self::$SUPPORT['iconv'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::strlen() without mbstring / iconv cannot handle "' . $encoding . '" encoding', \E_USER_WARNING);
        }

        //
        // fallback via iconv (not for UTF-8: the vanilla code below is much faster than "iconv_*()" with glibc)
        //

        if (
            $encoding !== 'UTF-8'
            &&
            self::$SUPPORT['iconv'] === true
        ) {
            if (isset(self::BYTES_PER_CHARACTER[$encoding])) {
                return \intdiv(\strlen($str), self::BYTES_PER_CHARACTER[$encoding]); // as in mbstring
            }

            /** @noinspection PhpUsageOfSilenceOperatorInspection - a notice for an unknown encoding or character */
            // skipcq: PHP-W1078 - "false" is handled below (UTF-16: iconv would take the byte order of the machine)
            $return_tmp = $encoding === 'UTF-16' ? false : @\iconv_strlen($str, $encoding);
            if ($return_tmp !== false) {
                return $return_tmp;
            }

            $str = self::convert_string($str, $encoding, 'UTF-8'); // with a replacement for each invalid character
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($str)) {
            return \strlen($str);
        }

        //
        // fallback via vanilla php
        //

        // invalid UTF-8: false, like "preg_match_all('/./us')" before
        if (\preg_match('//u', $str) !== 1) {
            return false;
        }

        // INFO: every byte that is no continuation byte (\x80-\xBF) starts a char; "count_chars()" counts all bytes
        //       in one pass (2.9 KB: about 4 µs, "preg_match_all('/./us')" with the matches: about 100 µs)
        $length = \strlen($str);
        foreach (\count_chars($str, 1) as $byte => $count) {
            if ($byte >= 0x80 && $byte <= 0xBF) {
                $length -= $count;
            }
        }

        return $length;
    }

    /**
     * Get string length in byte.
     *
     * @param string $str
     *
     *
     * @return int
     *
     * @phpstan-return 0|positive-int
     */
    public static function strlen_in_byte(string $str): int
    {
        if ($str === '') {
            return 0;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_strlen($str, 'CP850'); // 8-BIT
        }

        return \strlen($str);
    }

    /**
     * Case-insensitive string comparisons using a "natural order" algorithm.
     *
     * INFO: natural order version of UTF8::strcasecmp()
     *
     * EXAMPLES: <code>
     * UTF8::strnatcasecmp('2', '10Hello WORLD 中文空白!'); // -1
     * UTF8::strcasecmp('2Hello world 中文空白!', '10Hello WORLD 中文空白!'); // 1
     *
     * UTF8::strnatcasecmp('10Hello world 中文空白!', '2Hello WORLD 中文空白!'); // 1
     * UTF8::strcasecmp('10Hello world 中文空白!', '2Hello WORLD 中文空白!'); // -1
     * </code>
     *
     * @param string $str1     <p>The first string.</p>
     * @param string $str2     <p>The second string.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if str1 is less than str2<br>
     *             <strong>&gt; 0</strong> if str1 is greater than str2<br>
     *             <strong>0</strong> if they are equal
     */
    public static function strnatcasecmp(string $str1, string $str2, string $encoding = 'UTF-8'): int
    {
        if ($encoding !== 'UTF-8') { // $encoding may not have the character that a letter is folded to
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$str1, $str2] = self::convert_strings($str1, $str2, $encoding);
        }

        return self::strnatcmp(
            self::comparable_case($str1),
            self::comparable_case($str2)
        );
    }

    /**
     * String comparisons using a "natural order" algorithm
     *
     * INFO: natural order version of UTF8::strcmp()
     *
     * EXAMPLES: <code>
     * UTF8::strnatcmp('2Hello world 中文空白!', '10Hello WORLD 中文空白!'); // -1
     * UTF8::strcmp('2Hello world 中文空白!', '10Hello WORLD 中文空白!'); // 1
     *
     * UTF8::strnatcmp('10Hello world 中文空白!', '2Hello WORLD 中文空白!'); // 1
     * UTF8::strcmp('10Hello world 中文空白!', '2Hello WORLD 中文空白!'); // -1
     * </code>
     *
     * @see http://php.net/manual/en/function.strnatcmp.php
     *
     * @param string $str1 <p>The first string.</p>
     * @param string $str2 <p>The second string.</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if str1 is less than str2;<br>
     *             <strong>&gt; 0</strong> if str1 is greater than str2;<br>
     *             <strong>0</strong> if they are equal
     */
    public static function strnatcmp(string $str1, string $str2): int
    {
        if ($str1 === $str2) {
            return 0;
        }

        return \strnatcmp(
            (string) self::strtonatfold($str1),
            (string) self::strtonatfold($str2)
        );
    }

    /**
     * Case-insensitive string comparison of the first n characters.
     *
     * EXAMPLE: <code>
     * UTF8::strcasecmp("iñtërnâtiôn\nàlizætiøn321", "iñtërnâtiôn\nàlizætiøn123", 5); // 0
     * </code>
     *
     * @see http://php.net/manual/en/function.strncasecmp.php
     *
     * @param string $str1     <p>The first string.</p>
     * @param string $str2     <p>The second string.</p>
     * @param int    $len      <p>The length of strings to be used in the comparison.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if <i>str1</i> is less than <i>str2</i>;<br>
     *             <strong>&gt; 0</strong> if <i>str1</i> is greater than <i>str2</i>;<br>
     *             <strong>0</strong> if they are equal
     */
    public static function strncasecmp(
        string $str1,
        string $str2,
        int $len,
        string $encoding = 'UTF-8'
    ): int {
        if ($encoding !== 'UTF-8') { // $encoding may not have the character that a letter is folded to
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$str1, $str2] = self::convert_strings($str1, $str2, $encoding);
        }

        return self::strncmp(
            self::comparable_case($str1),
            self::comparable_case($str2),
            $len
        );
    }

    /**
     * String comparison of the first n characters.
     *
     * EXAMPLE: <code>
     * UTF8::strncmp("Iñtërnâtiôn\nàlizætiøn321", "Iñtërnâtiôn\nàlizætiøn123", 5); // 0
     * </code>
     *
     * @see http://php.net/manual/en/function.strncmp.php
     *
     * @param string $str1     <p>The first string.</p>
     * @param string $str2     <p>The second string.</p>
     * @param int    $len      <p>Number of characters to use in the comparison.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if <i>str1</i> is less than <i>str2</i>;<br>
     *             <strong>&gt; 0</strong> if <i>str1</i> is greater than <i>str2</i>;<br>
     *             <strong>0</strong> if they are equal
     */
    public static function strncmp(
        string $str1,
        string $str2,
        int $len,
        string $encoding = 'UTF-8'
    ): int {
        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($encoding === 'UTF-8') {
            $str1 = (string) \mb_substr($str1, 0, $len, 'UTF-8');
            $str2 = (string) \mb_substr($str2, 0, $len, 'UTF-8');
        } else {
            $str1 = (string) self::substr($str1, 0, $len, $encoding);
            $str2 = (string) self::substr($str2, 0, $len, $encoding);
        }

        return self::strcmp($str1, $str2);
    }

    /**
     * Search a string for any of a set of characters.
     *
     * EXAMPLE: <code>UTF8::strpbrk('-中文空白-', '白'); // '白-'</code>
     *
     * @see http://php.net/manual/en/function.strpbrk.php
     *
     * @param string $haystack  <p>The string where char_list is looked for.</p>
     * @param string $char_list <p>This parameter is case-sensitive.</p>
     *
     *
     * @return false|string
     *                      <p>The string starting from the character found, or false if it is not found.</p>
     */
    public static function strpbrk(string $haystack, string $char_list)
    {
        if ($haystack === '' || $char_list === '') {
            return false;
        }

        if (\preg_match('/' . self::rxClass($char_list) . '/us', $haystack, $m)) {
            return \substr($haystack, (int) \strpos($haystack, $m[0]));
        }

        return false;
    }

    /**
     * Find the position of the first occurrence of a substring in a string.
     *
     * INFO: use UTF8::strpos_in_byte() for the byte-length
     *
     * EXAMPLE: <code>UTF8::strpos('ABC-ÖÄÜ-中文空白-中文空白', '中'); // 8</code>
     *
     * @see http://php.net/manual/en/function.mb-strpos.php
     *
     * @param string     $haystack   <p>The string from which to get the position of the first occurrence of needle.</p>
     * @param int|string $needle     <p>The string to find in haystack.<br>Or a code point as int.</p>
     * @param int        $offset     [optional] <p>The search offset. If it is not specified, 0 is used.</p>
     * @param string     $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool       $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|int
     *                   The <strong>(int)</strong> numeric position of the first occurrence of needle in the haystack
     *                   string.<br> If needle is not found it returns false.
     *
     * @phpstan-return false|0|positive-int
     */
    public static function strpos(
        string $haystack,
        $needle,
        int $offset = 0,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '') {
            if (\PHP_VERSION_ID >= 80000) {
                if ($needle === '') {
                    return 0;
                }
            } else {
                return false;
            }
        }

        // iconv and mbstring do not support integer $needle
        if ((int) $needle === $needle && ($needle = self::code_point_needle($needle, $encoding)) === null) {
            return false; // no character for this code point: never found
        }
        $needle = (string) $needle;

        if ($haystack === '') {
            if ($needle === '') {
                return 0;
            }

            return false;
        }

        if ($needle === '' && \PHP_VERSION_ID < 80000) {
            return false;
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if (\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
                // mbstring makes the same "?" of all other bytes
                /** @noinspection PhpUsageOfSilenceOperatorInspection - Offset not contained in string */
                return @\strpos($haystack, $needle, $offset);
            }
        }

        if ($encoding === 'HTML-ENTITIES' || $encoding === 'HTML') { // deprecated in mbstring, and iconv does not know it
            [$haystack, $needle] = self::convert_strings($haystack, $needle, $encoding);
            $encoding = 'UTF-8';
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                // no character has more than 4 bytes
                if (self::MB_STRPOS_READS_BEHIND_THE_END && $offset * 4 > \strlen($haystack)) {
                    $haystack = self::haystack_with_complete_end($haystack, $needle, $offset);
                }

                /** @noinspection PhpUsageOfSilenceOperatorInspection - Offset not contained in string */
                return @\mb_strpos($haystack, $needle, $offset, 'UTF-8');
            }

            /** @noinspection PhpUsageOfSilenceOperatorInspection - Offset not contained in string */
            return @\mb_strpos($haystack, $needle, $offset, $encoding);
        }

        //
        // fallback for binary only
        //

        if ($encoding === 'CP850') {
            return \strpos($haystack, $needle, $offset);
        }

        if ($encoding !== 'UTF-8') {
            [$haystack, $needle] = self::convert_strings($haystack, $needle, $encoding);
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($haystack . $needle)) {
            /** @noinspection PhpUsageOfSilenceOperatorInspection - Offset not contained in string */
            return @\strpos($haystack, $needle, $offset);
        }

        //
        // fallback via vanilla php
        //

        if ($offset < 0) {
            $offset = \max(0, (int) self::strlen($haystack) + $offset);
        }

        $haystack = (string) self::substr($haystack, $offset);

        $pos = \strpos($haystack, $needle);
        if ($pos === false) {
            return false;
        }

        return $offset + (int) self::strlen(\substr($haystack, 0, $pos));
    }

    /**
     * Find the position of the first occurrence of a substring in a string.
     *
     * @param string $haystack <p>
     *                         The string being checked.
     *                         </p>
     * @param string $needle   <p>
     *                         The position counted from the beginning of haystack.
     *                         </p>
     * @param int    $offset   [optional] <p>
     *                         The search offset. If it is not specified, 0 is used.
     *                         </p>
     *
     *
     * @return false|int
     *                   <p>The numeric position of the first occurrence of needle in the
     *                   haystack string. If needle is not found, it returns false.</p>
     *
     * @phpstan-return false|0|positive-int
     */
    public static function strpos_in_byte(string $haystack, string $needle, int $offset = 0)
    {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_strpos($haystack, $needle, $offset, 'CP850'); // 8-BIT
        }

        return \strpos($haystack, $needle, $offset);
    }

    /**
     * Find the position of the first occurrence of a substring in a string, case-insensitive.
     *
     * @param string $haystack <p>
     *                         The string being checked.
     *                         </p>
     * @param string $needle   <p>
     *                         The position counted from the beginning of haystack.
     *                         </p>
     * @param int    $offset   [optional] <p>
     *                         The search offset. If it is not specified, 0 is used.
     *                         </p>
     *
     *
     * @return false|int
     *                   <p>The numeric position of the first occurrence of needle in the
     *                   haystack string. If needle is not found, it returns false.</p>
     *
     * @phpstan-return false|0|positive-int
     */
    public static function stripos_in_byte(string $haystack, string $needle, int $offset = 0)
    {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_stripos($haystack, $needle, $offset, 'CP850'); // 8-BIT
        }

        return \stripos($haystack, $needle, $offset);
    }

    /**
     * Find the last occurrence of a character in a string within another.
     *
     * EXAMPLE: <code>UTF8::strrchr('κόσμεκόσμε-äöü', 'κόσμε'); // 'κόσμε-äöü'</code>
     *
     * @see http://php.net/manual/en/function.mb-strrchr.php
     *
     * @param string $haystack      <p>The string from which to get the last occurrence of needle.</p>
     * @param string $needle        <p>The string to find in haystack</p>
     * @param bool   $before_needle [optional] <p>
     *                              Determines which portion of haystack
     *                              this function returns.
     *                              If set to true, it returns all of haystack
     *                              from the beginning to the last occurrence of needle.
     *                              If set to false, it returns all of haystack
     *                              from the last occurrence of needle to the end,
     *                              </p>
     * @param string $encoding      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8    [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|string
     *                      <p>The portion of haystack or false if needle is not found.</p>
     */
    public static function strrchr(
        string $haystack,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                return \mb_strrchr($haystack, $needle, $before_needle, 'UTF-8');
            }

            // it makes "<" of "&lt;", and the same "?" of all other bytes than ASCII
            if (!\in_array($encoding, ['HTML-ENTITIES', 'HTML', 'ASCII', 'US-ASCII', '7BIT'], true)) {
                return \mb_strrchr($haystack, $needle, $before_needle, $encoding);
            }
        }

        //
        // fallback via vanilla php
        //

        $pos = self::strrpos($haystack, $needle, 0, $encoding);
        if ($pos === false) {
            return false;
        }

        if ($before_needle) {
            return self::substr($haystack, 0, $pos, $encoding);
        }

        return self::substr($haystack, $pos, null, $encoding);
    }

    /**
     * Reverses characters order in the string.
     *
     * EXAMPLE: <code>UTF8::strrev('κ-öäü'); // 'üäö-κ'</code>
     *
     * @param string $str      <p>The input string.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>The string with characters in the reverse sequence.</p>
     */
    public static function strrev(string $str, string $encoding = 'UTF-8'): string
    {
        if ($str === '') {
            return '';
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            if ($encoding !== 'UTF-8') { // the grapheme clusters and the emoji are in UTF-8
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::strrev($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        if (self::$SUPPORT['intl'] === true) {
            if (self::$INTL_GRAPHEME_KEEPS_EMOJI === null) {
                self::$INTL_GRAPHEME_KEEPS_EMOJI = \defined('INTL_ICU_VERSION')
                                                  &&
                                                  self::icu_keeps_emoji_sequences((string) \constant('INTL_ICU_VERSION'));
            }

            if (self::$INTL_GRAPHEME_KEEPS_EMOJI === true || !self::hasEmojiData()) {
                // grapheme clusters keep emoji sequences (ZWJ, skin tones, flags) intact, so
                // the emoji placeholders are not needed here: https://stackoverflow.com/questions/17496493/strrev-dosent-support-utf-8
                // (older ICU without "voku/portable-utf8-emoji-data": as good as the clusters get)
                return self::strrev_graphemes($str);
            }

            // older ICU: protect the emoji sequences with placeholders first
            return self::emoji_decode(self::strrev_graphemes(self::emoji_encode($str, true)), true);
        }

        // keep multi-code-point emoji together (needs "voku/portable-utf8-emoji-data")
        $hasEmojiData = self::hasEmojiData();
        if ($hasEmojiData) {
            $str = self::emoji_encode($str, true);
        }

        if (self::is_utf8_string($str)) {
            $reversed = \implode('', \array_reverse(self::str_split($str)));
        } else {
            // invalid UTF-8: the characters as mbstring sees them
            $reversed = '';
            $i = (int) \mb_strlen($str, 'UTF-8');
            while ($i--) {
                $reversed_tmp = \mb_substr($str, $i, 1, 'UTF-8');
                if ($reversed_tmp !== false) { /* @phpstan-ignore-line | old polyfill will return false, or? */
                    $reversed .= $reversed_tmp;
                }
            }
        }

        return $hasEmojiData ? self::emoji_decode($reversed, true) : $reversed;
    }

    /**
     * ICU 62 (Unicode 11) is the first version whose grapheme clusters keep all
     * emoji ZWJ sequences together; older versions split e.g. 👨‍👩‍👧‍👦 apart.
     *
     * @param string $icu_version <p>e.g. INTL_ICU_VERSION</p>
     *
     * @return bool
     */
    private static function icu_keeps_emoji_sequences(string $icu_version): bool
    {
        return \version_compare($icu_version, '62', '>=');
    }

    /**
     * Reverses a UTF-8 string by grapheme clusters (needs intl).
     *
     * @param string $str
     *
     * @return string
     */
    private static function strrev_graphemes(string $str): string
    {
        // invalid UTF-8: no grapheme clusters, as before
        if ((int) \grapheme_strlen($str) === 0) {
            return '';
        }

        // one pass over the clusters (grapheme_substr() per position would scan the string each time)
        $graphemes = [];
        $offset = 0;
        // byte length: grapheme_extract() works with byte offsets, also with mbstring.func_overload
        $length = self::strlen_in_byte($str);
        while (
            $offset < $length
            &&
            ($grapheme = \grapheme_extract($str, 1, \GRAPHEME_EXTR_COUNT, $offset, $next)) !== false
            &&
            $next > $offset
        ) {
            $graphemes[] = $grapheme;
            $offset = $next;
        }

        return \implode('', \array_reverse($graphemes));
    }

    /**
     * Find the last occurrence of a character in a string within another, case-insensitive.
     *
     * EXAMPLE: <code>UTF8::strrichr('Aκόσμεκόσμε-äöü', 'aκόσμε'); // 'Aκόσμεκόσμε-äöü'</code>
     *
     * @see http://php.net/manual/en/function.mb-strrichr.php
     *
     * @param string $haystack      <p>The string from which to get the last occurrence of needle.</p>
     * @param string $needle        <p>The string to find in haystack.</p>
     * @param bool   $before_needle [optional] <p>
     *                              Determines which portion of haystack
     *                              this function returns.
     *                              If set to true, it returns all of haystack
     *                              from the beginning to the last occurrence of needle.
     *                              If set to false, it returns all of haystack
     *                              from the last occurrence of needle to the end,
     *                              </p>
     * @param string $encoding      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8    [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|string
     *                      <p>The portion of haystack or<br>false if needle is not found.</p>
     */
    public static function strrichr(
        string $haystack,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        //
        // fallback via mbstring
        //

        // but not for other encodings, see "stristr()"
        if (self::$SUPPORT['mbstring'] === true && $encoding === 'UTF-8') {
            return \mb_strrichr($haystack, $needle, $before_needle, 'UTF-8');
        }

        if (\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT', 'BASE64', 'QUOTED-PRINTABLE', 'QPRINT', 'UUENCODE', 'SJIS-MAC'], true)) {
            // "UTF8::substr()" does not count the characters of UTF-8 here
            $haystack_utf8 = self::convert_string($haystack, $encoding, 'UTF-8');
            $return = self::strrichr($haystack_utf8, self::convert_string($needle, $encoding, 'UTF-8'), $before_needle);

            return $return === false ? false : self::parts_in_encoding([$return], $encoding, $haystack, $haystack_utf8)[0];
        }

        //
        // fallback via vanilla php
        //

        $pos = self::strripos($haystack, $needle, 0, $encoding);
        if ($pos === false) {
            return false;
        }

        if ($before_needle) {
            return self::substr($haystack, 0, $pos, $encoding);
        }

        return self::substr($haystack, $pos, null, $encoding);
    }

    /**
     * Find the position of the last occurrence of a substring in a string, case-insensitive.
     *
     * EXAMPLE: <code>UTF8::strripos('ABC-ÖÄÜ-中文空白-中文空白', '中'); // 13</code>
     *
     * @param string     $haystack   <p>The string to look in.</p>
     * @param int|string $needle     <p>The string to look for.</p>
     * @param int        $offset     [optional] <p>Number of characters to ignore in the beginning or end.</p>
     * @param string     $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool       $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|int
     *                   <p>The <strong>(int)</strong> numeric position of the last occurrence of needle in the haystack
     *                   string.<br>If needle is not found, it returns false.</p>
     */
    public static function strripos(
        string $haystack,
        $needle,
        int $offset = 0,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '') {
            if (\PHP_VERSION_ID >= 80000) {
                if ($needle === '') {
                    return 0;
                }
            } else {
                return false;
            }
        }

        // iconv and mbstring do not support integer $needle
        if ((int) $needle === $needle && $needle >= 0 && ($needle = self::code_point_needle($needle, $encoding)) === null) {
            return false; // no character for this code point: never found
        }
        $needle = (string) $needle;

        if ($haystack === '') {
            if ($needle === '') {
                return 0;
            }

            return false;
        }

        if ($needle === '' && \PHP_VERSION_ID < 80000) {
            return false;
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($encoding !== 'UTF-8') { // $encoding may not have the other case of a letter
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$haystack, $needle_utf8] = self::convert_strings($haystack, $needle, $encoding);
            if ($needle_utf8 === '' && $needle !== '') {
                return false; // no character, e.g. "\n" in UTF-16
            }
            $needle = $needle_utf8;
        }

        //
        // fallback via mbstrig
        //

        if (self::$SUPPORT['mbstring'] === true) {
            $return = \mb_strripos($haystack, $needle, $offset, 'UTF-8');
            if ($return === false || $offset !== 0 || \mb_check_encoding($needle, 'UTF-8')) {
                return $return;
            }
        }

        // invalid UTF-8 (see "UTF8::stripos()")
        if ($offset === 0 && \preg_match('//u', $needle) !== 1) {
            return self::position_of_invalid_utf8($haystack, $needle, true);
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($haystack . $needle)) {
            return \strripos($haystack, $needle, $offset);
        }

        //
        // fallback via PCRE (see "UTF8::stripos()"): the greedy ".*" finds the last match, also an overlapping one
        //

        if ($offset === 0) {
            $result = \preg_match('/.*(' . \preg_quote($needle, '/') . ')/ius', $haystack, $match, \PREG_OFFSET_CAPTURE);
            if ($result === 0) {
                return false;
            }

            if ($result === 1) {
                return (int) self::strlen(\substr($haystack, 0, $match[1][1]));
            }

            // invalid UTF-8 or a PCRE error: the vanilla code below
            self::reset_preg_last_error();
        }

        //
        // fallback via vanilla php
        //

        $haystack = self::strtocasefold($haystack);
        $needle = self::strtocasefold($needle);

        return self::strrpos($haystack, $needle, $offset, 'UTF-8', $clean_utf8);
    }

    /**
     * Finds position of last occurrence of a string within another, case-insensitive.
     *
     * @param string $haystack <p>
     *                         The string from which to get the position of the last occurrence
     *                         of needle.
     *                         </p>
     * @param string $needle   <p>
     *                         The string to find in haystack.
     *                         </p>
     * @param int    $offset   [optional] <p>
     *                         The position in haystack
     *                         to start searching.
     *                         </p>
     *
     *
     * @return false|int
     *                   <p>eturn the numeric position of the last occurrence of needle in the
     *                   haystack string, or false if needle is not found.</p>
     */
    public static function strripos_in_byte(string $haystack, string $needle, int $offset = 0)
    {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_strripos($haystack, $needle, $offset, 'CP850'); // 8-BIT
        }

        return \strripos($haystack, $needle, $offset);
    }

    /**
     * Find the position of the last occurrence of a substring in a string.
     *
     * EXAMPLE: <code>UTF8::strrpos('ABC-ÖÄÜ-中文空白-中文空白', '中'); // 13</code>
     *
     * @see http://php.net/manual/en/function.mb-strrpos.php
     *
     * @param string     $haystack   <p>The string being checked, for the last occurrence of needle</p>
     * @param int|string $needle     <p>The string to find in haystack.<br>Or a code point as int.</p>
     * @param int        $offset     [optional] <p>May be specified to begin searching an arbitrary number of characters
     *                               into the string. Negative values will stop searching at an arbitrary point prior to
     *                               the end of the string.
     *                               </p>
     * @param string     $encoding   [optional] <p>Set the charset.</p>
     * @param bool       $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|int
     *                   <p>The <strong>(int)</strong> numeric position of the last occurrence of needle in the haystack
     *                   string.<br>If needle is not found, it returns false.</p>
     */
    public static function strrpos(
        string $haystack,
        $needle,
        int $offset = 0,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '') {
            if (\PHP_VERSION_ID >= 80000) {
                if ($needle === '') {
                    return 0;
                }
            } else {
                return false;
            }
        }

        // iconv and mbstring do not support integer $needle
        if ((int) $needle === $needle && $needle >= 0 && ($needle = self::code_point_needle($needle, $encoding)) === null) {
            return false; // no character for this code point: never found
        }
        $needle = (string) $needle;

        if ($haystack === '') {
            if ($needle === '') {
                return 0;
            }

            return false;
        }

        if ($needle === '' && \PHP_VERSION_ID < 80000) {
            return false;
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if (\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
                // mbstring makes the same "?" of all other bytes
                return \strrpos($haystack, $needle, $offset);
            }
        }

        if ($encoding === 'HTML-ENTITIES' || $encoding === 'HTML') { // deprecated in mbstring, and iconv does not know it
            [$haystack, $needle] = self::convert_strings($haystack, $needle, $encoding);
            $encoding = 'UTF-8';
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                if (
                    self::MB_STRPOS_READS_BEHIND_THE_END
                    &&
                    ($offset < 0 || $offset * 4 > \strlen($haystack)) // no character has more than 4 bytes
                ) {
                    $haystack = self::haystack_with_complete_end($haystack, $needle, $offset);
                }

                return \mb_strrpos($haystack, $needle, $offset, 'UTF-8');
            }

            return \mb_strrpos($haystack, $needle, $offset, $encoding);
        }

        //
        // fallback for binary only
        //

        if ($encoding === 'CP850') {
            return \strrpos($haystack, $needle, $offset);
        }

        if ($encoding !== 'UTF-8') {
            [$haystack, $needle] = self::convert_strings($haystack, $needle, $encoding);
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($haystack . $needle)) {
            return \strrpos($haystack, $needle, $offset);
        }

        //
        // fallback via vanilla php
        //

        if ($offset > 0) {
            $haystack = (string) self::substr($haystack, $offset);
        } elseif ($offset < 0) {
            // the needle must start at this position or before it
            $length = $offset + (int) self::strlen($needle);
            $haystack = $length < 0 ? (string) self::substr($haystack, 0, $length) : $haystack;
            $offset = 0;
        }

        $pos = \strrpos($haystack, $needle);
        if ($pos === false) {
            return false;
        }

        /** @var false|string $str_tmp - needed for PhpStan (stubs error) */
        $str_tmp = \substr($haystack, 0, $pos);
        if ($str_tmp === false) {
            return false;
        }

        return $offset + (int) self::strlen($str_tmp);
    }

    /**
     * Find the position of the last occurrence of a substring in a string.
     *
     * @param string $haystack <p>
     *                         The string being checked, for the last occurrence
     *                         of needle.
     *                         </p>
     * @param string $needle   <p>
     *                         The string to find in haystack.
     *                         </p>
     * @param int    $offset   [optional] <p>May be specified to begin searching an arbitrary number of characters into
     *                         the string. Negative values will stop searching at an arbitrary point
     *                         prior to the end of the string.
     *                         </p>
     *
     *
     * @return false|int
     *                   <p>The numeric position of the last occurrence of needle in the
     *                   haystack string. If needle is not found, it returns false.</p>
     */
    public static function strrpos_in_byte(string $haystack, string $needle, int $offset = 0)
    {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_strrpos($haystack, $needle, $offset, 'CP850'); // 8-BIT
        }

        return \strrpos($haystack, $needle, $offset);
    }

    /**
     * Finds the length of the initial segment of a string consisting entirely of characters contained within a given
     * mask.
     *
     * EXAMPLE: <code>UTF8::strspn('iñtërnâtiônàlizætiøn', 'itñ'); // '3'</code>
     *
     * @param string   $str      <p>The input string.</p>
     * @param string   $mask     <p>The mask of chars</p>
     * @param int      $offset   [optional]
     * @param int|null $length   [optional]
     * @param string   $encoding [optional] <p>Set the charset.</p>
     *
     *
     * @return int
     */
    public static function strspn(
        string $str,
        string $mask,
        int $offset = 0,
        ?int $length = null,
        string $encoding = 'UTF-8'
    ) {
        if ($encoding !== 'UTF-8') { // the regex below needs UTF-8
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            [$str, $mask] = self::convert_strings($str, $mask, $encoding);
        }

        if ($offset || $length !== null) {
            $str = (string) \mb_substr($str, $offset, $length, 'UTF-8');
        }

        if ($str === '' || $mask === '') {
            return 0;
        }

        $matches = [];

        return \preg_match('/^' . self::rxClass($mask) . '+/u', $str, $matches) ? (int) self::strlen($matches[0]) : 0;
    }

    /**
     * Returns part of haystack string from the first occurrence of needle to the end of haystack.
     *
     * EXAMPLE: <code>
     * $str = 'iñtërnâtiônàlizætiøn';
     * $search = 'nât';
     *
     * UTF8::strstr($str, $search); // 'nâtiônàlizætiøn'
     * UTF8::strstr($str, $search, true); // 'iñtër'
     * </code>
     *
     * @param string $haystack      <p>The input string. Must be valid UTF-8.</p>
     * @param string $needle        <p>The string to look for. Must be valid UTF-8.</p>
     * @param bool   $before_needle [optional] <p>
     *                              If <b>TRUE</b>, strstr() returns the part of the
     *                              haystack before the first occurrence of the needle (excluding the needle).
     *                              </p>
     * @param string $encoding      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8    [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|string
     *                      <p>A sub-string,<br>or <strong>false</strong> if needle is not found.</p>
     */
    public static function strstr(
        string $haystack,
        string $needle,
        bool $before_needle = false,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($haystack === '') {
            if (\PHP_VERSION_ID >= 80000 && $needle === '') {
                return '';
            }

            return false;
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return false; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($needle === '') {
            if (\PHP_VERSION_ID >= 80000) {
                return $haystack;
            }

            return false;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if (\in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
                // mbstring makes the same "?" of all other bytes
                return \strstr($haystack, $needle, $before_needle);
            }
        }

        if ($encoding === 'HTML-ENTITIES' || $encoding === 'HTML') {
            // mbstring makes "<" of "&lt;"
            $pos = self::strpos($haystack, $needle, 0, $encoding);
            if ($pos === false) {
                return false;
            }

            return $before_needle
                ? (string) self::substr($haystack, 0, $pos, $encoding)
                : (string) self::substr($haystack, $pos, null, $encoding);
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                return \mb_strstr($haystack, $needle, $before_needle, 'UTF-8');
            }

            return \mb_strstr($haystack, $needle, $before_needle, $encoding);
        }

        //
        // fallback for binary only
        //

        if ($encoding === 'CP850') {
            return \strstr($haystack, $needle, $before_needle);
        }

        if (
            $encoding !== 'UTF-8'
            &&
            self::$SUPPORT['mbstring'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::strstr() without mbstring cannot handle "' . $encoding . '" encoding', \E_USER_WARNING);
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($haystack . $needle)) {
            return \strstr($haystack, $needle, $before_needle);
        }

        //
        // fallback via vanilla php
        //

        \preg_match('/^(.*?)' . \preg_quote($needle, '/') . '/us', $haystack, $match);

        if (!isset($match[1])) {
            return false;
        }

        if ($before_needle) {
            return $match[1];
        }

        // the match is a byte prefix of $haystack: no need to count its chars
        return \substr($haystack, \strlen($match[1]));
    }

    /**
     * Finds first occurrence of a string within another.
     *
     * @param string $haystack      <p>
     *                              The string from which to get the first occurrence
     *                              of needle.
     *                              </p>
     * @param string $needle        <p>
     *                              The string to find in haystack.
     *                              </p>
     * @param bool   $before_needle [optional] <p>
     *                              Determines which portion of haystack
     *                              this function returns.
     *                              If set to true, it returns all of haystack
     *                              from the beginning to the first occurrence of needle.
     *                              If set to false, it returns all of haystack
     *                              from the first occurrence of needle to the end,
     *                              </p>
     *
     *
     * @return false|string
     *                      <p>The portion of haystack,
     *                      or false if needle is not found.</p>
     */
    public static function strstr_in_byte(
        string $haystack,
        string $needle,
        bool $before_needle = false
    ) {
        if ($haystack === '' || $needle === '') {
            return false;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_strstr($haystack, $needle, $before_needle, 'CP850'); // 8-BIT
        }

        return \strstr($haystack, $needle, $before_needle);
    }

    /**
     * Unicode transformation for case-less matching.
     *
     * EXAMPLE: <code>UTF8::strtocasefold('ǰ◌̱'); // 'ǰ◌̱'</code>
     *
     * @see http://unicode.org/reports/tr21/tr21-5.html
     *
     * @param string      $str        <p>The input string.</p>
     * @param bool        $full       [optional] <p>
     *                                <b>true</b>, replace full case folding chars (default)<br>
     *                                <b>false</b>, use only limited static array [UTF8::$COMMON_CASE_FOLD]
     *                                </p>
     * @param bool        $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string      $encoding   [optional] <p>Set the charset.</p>
     * @param string|null $lang       [optional] <p>Set the language for special cases: az, el, lt, tr</p>
     * @param bool        $lower      [optional] <p>Use lowercase string, otherwise use uppercase string. PS: uppercase
     *                                is for some languages better ...</p>
     *
     *
     * @return string
     */
    public static function strtocasefold(
        string $str,
        bool $full = true,
        bool $clean_utf8 = false,
        string $encoding = 'UTF-8',
        ?string $lang = null,
        bool $lower = true
    ): string {
        if ($str === '') {
            return '';
        }

        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            if ($encoding !== 'UTF-8') { // the replacements below need UTF-8
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::strtocasefold($str_utf8, $full, false, 'UTF-8', $lang, $lower), $encoding, $str, $str_utf8);
            }
        }

        if ($lang !== null && $lower) {
            // the rules of the language first, e.g. "İ" is "i" in Turkish
            return self::fixStrCaseHelper(self::strtolower($str, 'UTF-8', false, $lang), true, $full);
        }

        $str = self::fixStrCaseHelper($str, $lower, $full);

        if ($lang === null) {
            if ($lower) {
                // "Σ" is always "σ" here, but "ς" is its lowercase letter at the end of a word (PHP 8.3+)
                return self::strtolower(\str_replace('Σ', 'σ', $str));
            }

            return self::strtoupper($str);
        }

        return self::strtoupper($str, 'UTF-8', false, $lang);
    }

    /**
     * Make a string lowercase.
     *
     * EXAMPLE: <code>UTF8::strtolower('DÉJÀ Σσς Iıİi'); // 'déjà σσς iıii'</code>
     *
     * @see http://php.net/manual/en/function.mb-strtolower.php
     *
     * @param string      $str                           <p>The string being lowercased.</p>
     * @param string      $encoding                      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     *                <p>String with all alphabetic characters converted to lowercase.</p>
     */
    public static function strtolower(
        $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        // init
        $str = (string) $str;

        if ($str === '') {
            return '';
        }

        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        // hack for old php version or for the polyfill ...
        if ($try_to_keep_the_string_length && $encoding === 'UTF-8') {
            $str = self::fixStrCaseHelper($str, true);
        }

        if ($lang === null && $encoding === 'UTF-8') {
            // ASCII: faster than "mb_strtolower()", except for short strings
            if (isset($str[31]) && \preg_match('/[\x80-\xFF]/', $str) === 0) {
                return \strtr($str, self::ASCII_UPPER, self::ASCII_LOWER);
            }

            if (self::$CASE_LOWER_CHECK !== '' && \preg_match(self::$CASE_LOWER_CHECK, $str) === 1) {
                $str = self::case_supplement_apply($str, true);
            }

            return \mb_strtolower($str, 'UTF-8');
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding === 'UTF-8') {
                return self::strtolower($str, 'UTF-8', false, $lang, $try_to_keep_the_string_length);
            }

            if ($lang !== null && self::$SUPPORT['intl'] === true) {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::strtolower($str_utf8, 'UTF-8', false, $lang, $try_to_keep_the_string_length),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($lang !== null) {
            if (self::$SUPPORT['intl'] === true) {
                if (self::$INTL_TRANSLITERATOR_LIST === null) {
                    self::$INTL_TRANSLITERATOR_LIST = self::getData('transliterator_list');
                }

                $language_code = $lang . '-Lower';
                if (!\in_array($language_code, self::$INTL_TRANSLITERATOR_LIST, true)) {
                    /**
                     * @psalm-suppress ImpureFunctionCall - this is only a warning
                     */
                    \trigger_error('UTF8::strtolower() cannot handle special language: ' . $lang . ' | supported: ' . \print_r(self::$INTL_TRANSLITERATOR_LIST, true), \E_USER_WARNING);

                    $language_code = 'Any-Lower';
                }

                return (string) \transliterator_transliterate($language_code, $str);
            }

            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::strtolower() without intl cannot handle the "lang" parameter: ' . $lang, \E_USER_WARNING);
        }

        if ($encoding === 'UTF-8') {
            return self::strtocase_utf8($str, true);
        }

        return self::strtocase_in_encoding($str, $encoding, \MB_CASE_LOWER, $try_to_keep_the_string_length);
    }

    /**
     * Make a string uppercase.
     *
     * EXAMPLE: <code>UTF8::strtoupper('Déjà Σσς Iıİi'); // 'DÉJÀ ΣΣΣ IIİI'</code>
     *
     * @see http://php.net/manual/en/function.mb-strtoupper.php
     *
     * @param string      $str                           <p>The string being uppercased.</p>
     * @param string      $encoding                      [optional] <p>Set the charset.</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     *                <p>String with all alphabetic characters converted to uppercase.</p>
     */
    public static function strtoupper(
        $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        // init
        $str = (string) $str;

        if ($str === '') {
            return '';
        }

        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        // hack for old php version or for the polyfill ...
        if ($try_to_keep_the_string_length && $encoding === 'UTF-8') {
            $str = self::fixStrCaseHelper($str);
        }

        if ($lang === null && $encoding === 'UTF-8') {
            // ASCII: faster than "mb_strtoupper()", except for short strings
            if (isset($str[31]) && \preg_match('/[\x80-\xFF]/', $str) === 0) {
                return \strtr($str, self::ASCII_LOWER, self::ASCII_UPPER);
            }

            if (self::$CASE_UPPER_CHECK !== '' && \preg_match(self::$CASE_UPPER_CHECK, $str) === 1) {
                $str = self::case_supplement_apply($str, false);
            }

            return \mb_strtoupper($str, 'UTF-8');
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding === 'UTF-8') {
                return self::strtoupper($str, 'UTF-8', false, $lang, $try_to_keep_the_string_length);
            }

            if ($lang !== null && self::$SUPPORT['intl'] === true) {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::strtoupper($str_utf8, 'UTF-8', false, $lang, $try_to_keep_the_string_length),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($lang !== null) {
            if (self::$SUPPORT['intl'] === true) {
                if (self::$INTL_TRANSLITERATOR_LIST === null) {
                    self::$INTL_TRANSLITERATOR_LIST = self::getData('transliterator_list');
                }

                $language_code = $lang . '-Upper';
                if (!\in_array($language_code, self::$INTL_TRANSLITERATOR_LIST, true)) {
                    /**
                     * @psalm-suppress ImpureFunctionCall - this is only a warning
                     */
                    \trigger_error('UTF8::strtoupper() without intl for special language: ' . $lang, \E_USER_WARNING);

                    $language_code = 'Any-Upper';
                }

                return (string) \transliterator_transliterate($language_code, $str);
            }

            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::strtoupper() without intl cannot handle the "lang" parameter: ' . $lang, \E_USER_WARNING);
        }

        if ($encoding === 'UTF-8') {
            return self::strtocase_utf8($str, false);
        }

        return self::strtocase_in_encoding($str, $encoding, \MB_CASE_UPPER, $try_to_keep_the_string_length);
    }

    /**
     * Translate characters or replace sub-strings.
     *
     * EXAMPLE:
     * <code>
     * $array = [
     *     'Hello'   => '○●◎',
     *     '中文空白' => 'earth',
     * ];
     * UTF8::strtr('Hello 中文空白', $array); // '○●◎ earth'
     * </code>
     *
     * @see http://php.net/manual/en/function.strtr.php
     *
     * @param string          $str  <p>The string being translated.</p>
     * @param string|string[] $from <p>The string replacing from.</p>
     * @param string|string[] $to   [optional] <p>The string being translated to to.</p>
     *
     *
     * @return string
     *                <p>This function returns a copy of str, translating all occurrences of each character in "from"
     *                to the corresponding character in "to".</p>
     */
    public static function strtr(string $str, $from, $to = ''): string
    {
        if ($str === '') {
            return '';
        }

        if ($from === $to) {
            return $str;
        }

        if ($to !== '') {
            if (!\is_array($from)) {
                $from = self::str_split($from);
            }

            if (!\is_array($to)) {
                $to = self::str_split($to);
            }

            $count_from = \count($from);
            $count_to = \count($to);

            if ($count_from !== $count_to) {
                if ($count_from > $count_to) {
                    $from = \array_slice($from, 0, $count_to);
                } elseif ($count_from < $count_to) {
                    $to = \array_slice($to, 0, $count_from);
                }
            }

            try {
                $from = \array_combine($from, $to);
            } catch (\Error $e) {
                // PHP >= 8.0 : array_combine() will now throw a ValueError if the number of elements for each array is not equal; previously this function returned false instead.
                $from = false;
            }
            if ($from === false) {
                throw new \InvalidArgumentException('The number of elements for each array isn\'t equal or the arrays are empty: (from: ' . \print_r($from, true) . ' | to: ' . \print_r($to, true) . ')');
            }
        }

        if (\is_string($from)) {
            return \str_replace($from, $to, $str);
        }

        return \strtr($str, $from);
    }

    /**
     * Return the width of a string.
     *
     * INFO: use UTF8::strlen_in_byte() for the byte-length
     *
     * EXAMPLE: <code>UTF8::strwidth('Iñtërnâtiônàlizætiøn'); // 20</code>
     *
     * @param string $str        <p>The input string.</p>
     * @param string $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return int
     *
     * @phpstan-return 0|positive-int
     */
    public static function strwidth(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ): int {
        if ($str === '') {
            return 0;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($clean_utf8) {
            // iconv and mbstring are not tolerant to invalid encoding
            // further, their behaviour is inconsistent with that of PHP's substr
            $str = self::clean($str);
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                return \mb_strwidth($str, 'UTF-8');
            }

            return \mb_strwidth($str, $encoding);
        }

        //
        // fallback via vanilla php
        //

        if ($encoding !== 'UTF-8') {
            $str = self::encode('UTF-8', $str, false, $encoding);
        }

        $wide = 0;
        $str = (string) \preg_replace('/[\x{1100}-\x{115F}\x{2329}\x{232A}\x{2E80}-\x{303E}\x{3040}-\x{A4CF}\x{AC00}-\x{D7A3}\x{F900}-\x{FAFF}\x{FE10}-\x{FE19}\x{FE30}-\x{FE6F}\x{FF00}-\x{FF60}\x{FFE0}-\x{FFE6}\x{20000}-\x{2FFFD}\x{30000}-\x{3FFFD}]/u', '', $str, -1, $wide);

        return ($wide * 2) + (int) self::strlen($str);
    }

    /**
     * Get part of a string.
     *
     * EXAMPLE: <code>UTF8::substr('中文空白', 1, 2); // '文空'</code>
     *
     * @see http://php.net/manual/en/function.mb-substr.php
     *
     * @param string   $str        <p>The string being checked.</p>
     * @param int      $offset     <p>The first position used in str.</p>
     * @param int|null $length     [optional] <p>The maximum length of the returned string.</p>
     * @param string   $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool     $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|string
     *                      The portion of <i>str</i> specified by the <i>offset</i> and
     *                      <i>length</i> parameters.</p><p>If <i>str</i> is shorter than <i>offset</i>
     *                      characters long, <b>FALSE</b> will be returned.
     */
    public static function substr(
        string $str,
        int $offset = 0,
        ?int $length = null,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        // empty string
        if ($str === '' || $length === 0) {
            return '';
        }

        if ($clean_utf8) {
            // iconv and mbstring are not tolerant to invalid encoding
            // further, their behaviour is inconsistent with that of PHP's substr
            $str = self::clean($str);
        }

        // whole string
        if (!$offset && $length === null) {
            return $str;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        //
        // fallback via mbstring
        //

        if (self::$SUPPORT['mbstring'] === true && $encoding === 'UTF-8') {
            if ($length === null) {
                return \mb_substr($str, $offset, null, 'UTF-8');
            }

            return \mb_substr($str, $offset, $length, 'UTF-8');
        }

        //
        // fallback for binary || ascii only
        //

        if (\in_array($encoding, ['CP850', 'ASCII', 'US-ASCII', '7BIT'], true)) {
            if ($length === null) {
                return \substr($str, $offset);
            }

            return \substr($str, $offset, $length);
        }

        if ($encoding === 'HTML-ENTITIES' || $encoding === 'HTML') { // mbstring would decode e.g. "&lt;", too
            return self::convert_string(
                (string) self::substr(self::convert_string($str, $encoding, 'UTF-8'), $offset, $length),
                'UTF-8',
                $encoding
            );
        }

        if (self::$SUPPORT['mbstring'] === true && $encoding !== 'BASE64') {
            // never more characters than bytes: before PHP 8.3, a larger length or null can be a fatal error (out of memory)
            $length_max = self::strlen_in_byte($str);

            try {
                /** @noinspection PhpUsageOfSilenceOperatorInspection - PHP 7: a warning and false for an unknown encoding */
                $return_tmp = @\mb_substr($str, $offset, $length === null || $length > $length_max ? $length_max : $length, $encoding);
                /* @phpstan-ignore-next-line | "false" was at least the return type in the past */
                if ($return_tmp !== false) {
                    return $return_tmp;
                }
            } catch (\ValueError $exception) {
                // PHP 8: an unknown encoding, maybe iconv knows it
            }
        }

        if (self::$SUPPORT['iconv'] === true && isset(self::BYTES_PER_CHARACTER[$encoding])) { // as in mbstring
            $bytes = self::BYTES_PER_CHARACTER[$encoding];
            $str_length = \intdiv(\strlen($str), $bytes);
            $offset = $offset < 0 ? \max(0, $str_length + $offset) : \min($offset, $str_length + 1);
            $length = $length ?? $str_length + 1; // also a part of a character at the end
            $length = $length < 0 ? \max(0, $str_length - $offset + $length) : \min($length, $str_length + 1);

            return (string) \substr($str, $offset * $bytes, $length * $bytes);
        }

        // otherwise we need the string-length
        $str_length = 0;
        if (
            $offset
            ||
            $length === null /* @phpstan-ignore-line | can be NULL here?! */
            ||
            ($length < 0 && $encoding !== 'UTF-8')
        ) {
            $str_length = self::strlen($str, $encoding);
        }

        // e.g.: invalid chars + mbstring not installed
        if ($str_length === false) {
            return false;
        }

        // empty string
        if ($offset === $str_length && !$length) {
            return '';
        }

        // impossible
        if ($offset && $offset > $str_length) {
            return '';
        }

        $length = $length ?? $str_length;

        // "iconv_substr()" can't handle a negative length
        if ($length < 0 && $encoding !== 'UTF-8') {
            $offset = $offset < 0 ? \max(0, $str_length + $offset) : $offset;
            $length = \max(0, $str_length - $offset + $length);
        }

        if (
            $encoding !== 'UTF-8'
            &&
            self::$SUPPORT['mbstring'] === false
            &&
            self::$SUPPORT['iconv'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::substr() without mbstring cannot handle "' . $encoding . '" encoding', \E_USER_WARNING);
        }

        //
        // fallback via iconv (not for UTF-8: the vanilla code below is much faster than "iconv_*()" with glibc)
        //

        if (
            $encoding !== 'UTF-8'
            &&
            self::$SUPPORT['iconv'] === true
        ) {
            /** @noinspection PhpUsageOfSilenceOperatorInspection - a notice for an unknown encoding or character */
            $return_tmp = $encoding === 'UTF-16' ? false : @\iconv_substr($str, $offset, $length, $encoding); // see "strlen()"
            if ($return_tmp !== false) {
                return $return_tmp;
            }

            if (self::$SUPPORT['mbstring'] === false) {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');
                if (self::strlen($str_utf8) === \strlen($str)) { // one byte for each character: also the undefined ones stay
                    return (string) \substr($str, $offset, $length);
                }

                // with a replacement for each invalid character
                return self::convert_string((string) self::substr($str_utf8, $offset, $length), 'UTF-8', $encoding);
            }
        }

        //
        // fallback for ascii only
        //

        if (ASCII::is_ascii($str)) {
            return \substr($str, $offset, $length);
        }

        //
        // fallback via vanilla php
        //

        // split to array, and remove invalid characters
        // &&
        // extract relevant part, and join to make sting again
        return \implode('', \array_slice(self::str_split($str), $offset, $length));
    }

    /**
     * Binary-safe comparison of two strings from an offset, up to a length of characters.
     *
     * EXAMPLE: <code>
     * UTF8::substr_compare("○●◎\r", '●◎', 0, 2); // -1
     * UTF8::substr_compare("○●◎\r", '◎●', 1, 2); // 1
     * UTF8::substr_compare("○●◎\r", '●◎', 1, 2); // 0
     * </code>
     *
     * @param string   $str1               <p>The main string being compared.</p>
     * @param string   $str2               <p>The secondary string being compared.</p>
     * @param int      $offset             [optional] <p>The start position for the comparison. If negative, it starts
     *                                     counting from the end of the string.</p>
     * @param int|null $length             [optional] <p>The length of the comparison. The default value is the largest
     *                                     of the length of the str compared to the length of main_str less the
     *                                     offset.</p>
     * @param bool     $case_insensitivity [optional] <p>If case_insensitivity is TRUE, comparison is case
     *                                     insensitive.</p>
     * @param string   $encoding           [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *             <strong>&lt; 0</strong> if str1 is less than str2;<br>
     *             <strong>&gt; 0</strong> if str1 is greater than str2,<br>
     *             <strong>0</strong> if they are equal
     */
    public static function substr_compare(
        string $str1,
        string $str2,
        int $offset = 0,
        ?int $length = null,
        bool $case_insensitivity = false,
        string $encoding = 'UTF-8'
    ): int {
        if (
            $offset !== 0
            ||
            $length !== null
        ) {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');

            $str1 = (string) self::substr($str1, $offset, $length, $encoding);
            $str2 = (string) self::substr($str2, 0, (int) self::strlen($str1, $encoding), $encoding);
        }

        if ($case_insensitivity) {
            return self::strcasecmp($str1, $str2, $encoding);
        }

        return self::strcmp($str1, $str2);
    }

    /**
     * Count the number of substring occurrences.
     *
     * EXAMPLE: <code>UTF8::substr_count('中文空白', '文空', 1, 2); // 1</code>
     *
     * @see http://php.net/manual/en/function.substr-count.php
     *
     * @param string   $haystack   <p>The string to search in.</p>
     * @param string   $needle     <p>The substring to search for.</p>
     * @param int      $offset     [optional] <p>The offset where to start counting.</p>
     * @param int|null $length     [optional] <p>
     *                             The maximum length after the specified offset to search for the
     *                             substring. It outputs a warning if the offset plus the length is
     *                             greater than the haystack length.
     *                             </p>
     * @param string   $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool     $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return false|int
     *                   <p>This functions returns an integer or false if there isn't a string.</p>
     */
    public static function substr_count(
        string $haystack,
        string $needle,
        int $offset = 0,
        ?int $length = null,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ) {
        if ($needle === '') {
            return false;
        }

        if ($haystack === '' || $length === 0) {
            return 0;
        }

        if ($encoding !== 'UTF-8' && $encoding !== 'CP850') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($clean_utf8 && !self::clean_haystack_and_needle($haystack, $needle)) {
            return 0; // clean() removed the whole needle (e.g. "\0"): not found
        }

        if ($offset || $length > 0) {
            if ($length === null) {
                $length_tmp = self::strlen($haystack, $encoding);
                if ($length_tmp === false) {
                    return false;
                }
                $length = $length_tmp;
            }

            if ($encoding === 'UTF-8') {
                $haystack = (string) \mb_substr($haystack, $offset, $length, 'UTF-8');
            } else {
                $haystack = (string) \mb_substr($haystack, $offset, $length, $encoding);
            }
        }

        if ($encoding !== 'UTF-8' && \in_array($encoding, ['ASCII', 'US-ASCII', '7BIT'], true)) {
            // mbstring makes the same "?" of all other bytes
            return \substr_count($haystack, $needle);
        }

        if (
            $encoding !== 'UTF-8'
            &&
            self::$SUPPORT['mbstring'] === false
        ) {
            /**
             * @psalm-suppress ImpureFunctionCall - this is only a warning
             */
            \trigger_error('UTF8::substr_count() without mbstring cannot handle "' . $encoding . '" encoding', \E_USER_WARNING);
        }

        if (self::$SUPPORT['mbstring'] === true) {
            if ($encoding === 'UTF-8') {
                return \mb_substr_count($haystack, $needle, 'UTF-8');
            }

            return \mb_substr_count($haystack, $needle, $encoding);
        }

        \preg_match_all('/' . \preg_quote($needle, '/') . '/us', $haystack, $matches, \PREG_SET_ORDER);

        return \count($matches);
    }

    /**
     * Count the number of substring occurrences.
     *
     * @param string   $haystack <p>
     *                           The string being checked.
     *                           </p>
     * @param string   $needle   <p>
     *                           The string being found.
     *                           </p>
     * @param int      $offset   [optional] <p>
     *                           The offset where to start counting
     *                           </p>
     * @param int|null $length   [optional] <p>
     *                           The maximum length after the specified offset to search for the
     *                           substring. It outputs a warning if the offset plus the length is
     *                           greater than the haystack length.
     *                           </p>
     *
     *
     * @return false|int
     *                   <p>The number of times the
     *                   needle substring occurs in the
     *                   haystack string.</p>
     */
    public static function substr_count_in_byte(
        string $haystack,
        string $needle,
        int $offset = 0,
        ?int $length = null
    ) {
        if ($haystack === '' || $needle === '') {
            return 0;
        }

        if (
            ($offset || $length !== null)
            &&
            self::$SUPPORT['mbstring_func_overload'] === true
        ) {
            if ($length === null) {
                $length_tmp = self::strlen($haystack);
                if ($length_tmp === false) {
                    return false;
                }
                $length = $length_tmp;
            }

            if (
                (
                    $length !== 0
                    &&
                    $offset !== 0
                )
                &&
                ($length + $offset) <= 0
                &&
                \PHP_VERSION_ID < 70100 // output from "substr_count()" have changed in PHP 7.1
            ) {
                return false;
            }

            /** @var false|string $haystack_tmp - needed for PhpStan (stubs error) */
            $haystack_tmp = \substr($haystack, $offset, $length);
            if ($haystack_tmp === false) {
                $haystack_tmp = '';
            }
            $haystack = (string) $haystack_tmp;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_substr_count($haystack, $needle, 'CP850'); // 8-BIT
        }

        if ($length === null) {
            return \substr_count($haystack, $needle, $offset);
        }

        return \substr_count($haystack, $needle, $offset, $length);
    }

    /**
     * Returns the number of occurrences of $substring in the given string.
     * By default, the comparison is case-sensitive, but can be made insensitive
     * by setting $case_sensitive to false.
     *
     * @param string $str            <p>The input string.</p>
     * @param string $substring      <p>The substring to search for.</p>
     * @param bool   $case_sensitive [optional] <p>Whether or not to enforce case-sensitivity. Default: true</p>
     * @param string $encoding       [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return int
     *
     * @phpstan-return 0|positive-int
     */
    public static function substr_count_simple(
        string $str,
        string $substring,
        bool $case_sensitive = true,
        string $encoding = 'UTF-8'
    ): int {
        if ($str === '' || $substring === '') {
            return 0;
        }

        if ($encoding === 'UTF-8') {
            if ($case_sensitive) {
                return (int) \mb_substr_count($str, $substring, 'UTF-8');
            }

            return (int) \mb_substr_count(
                self::comparable_case($str),
                self::comparable_case($substring),
                'UTF-8'
            );
        }

        $encoding = self::normalize_encoding($encoding, 'UTF-8');

        [$str, $substring] = self::convert_strings($str, $substring, $encoding);

        return self::substr_count_simple($str, $substring, $case_sensitive);
    }

    /**
     * Removes a prefix ($needle) from the beginning of the string ($haystack), case-insensitive.
     *
     * EXMAPLE: <code>
     * UTF8::substr_ileft('ΚόσμεMiddleEnd', 'Κόσμε'); // 'MiddleEnd'
     * UTF8::substr_ileft('ΚόσμεMiddleEnd', 'κόσμε'); // 'MiddleEnd'
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     *
     *
     * @return string
     *                <p>Return the sub-string.</p>
     */
    public static function substr_ileft(string $haystack, string $needle): string
    {
        if ($haystack === '') {
            return '';
        }

        if ($needle === '') {
            return $haystack;
        }

        if (self::str_istarts_with($haystack, $needle)) {
            $haystack = (string) \mb_substr($haystack, (int) self::strlen($needle), null, 'UTF-8');
        }

        return $haystack;
    }

    /**
     * Get part of a string process in bytes.
     *
     * @param string   $str    <p>The string being checked.</p>
     * @param int      $offset <p>The first position used in str.</p>
     * @param int|null $length [optional] <p>The maximum length of the returned string.</p>
     *
     *
     * @return string
     *                <p>The portion of <i>str</i> specified by the <i>offset</i> and
     *                <i>length</i> parameters.</p>
     */
    public static function substr_in_byte(string $str, int $offset = 0, ?int $length = null)
    {
        // empty string
        if ($str === '' || $length === 0) {
            return '';
        }

        // whole string
        if (!$offset && $length === null) {
            return $str;
        }

        if (self::$SUPPORT['mbstring_func_overload'] === true) {
            // "mb_" is available if overload is used, so use it ...
            return \mb_substr($str, $offset, $length, 'CP850'); // 8-BIT
        }

        return (string) \substr($str, $offset, $length ?? 2147483647);
    }

    /**
     * Removes a suffix ($needle) from the end of the string ($haystack), case-insensitive.
     *
     * EXAMPLE: <code>
     * UTF8::substr_iright('BeginMiddleΚόσμε', 'Κόσμε'); // 'BeginMiddle'
     * UTF8::substr_iright('BeginMiddleΚόσμε', 'κόσμε'); // 'BeginMiddle'
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     *
     *
     * @return string
     *                <p>Return the sub-string.<p>
     */
    public static function substr_iright(string $haystack, string $needle): string
    {
        if ($haystack === '') {
            return '';
        }

        if ($needle === '') {
            return $haystack;
        }

        if (self::str_iends_with($haystack, $needle)) {
            $haystack = (string) \mb_substr($haystack, 0, (int) self::strlen($haystack) - (int) self::strlen($needle), 'UTF-8');
        }

        return $haystack;
    }

    /**
     * Removes a prefix ($needle) from the beginning of the string ($haystack).
     *
     * EXAMPLE: <code>
     * UTF8::substr_left('ΚόσμεMiddleEnd', 'Κόσμε'); // 'MiddleEnd'
     * UTF8::substr_left('ΚόσμεMiddleEnd', 'κόσμε'); // 'ΚόσμεMiddleEnd'
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     *
     *
     * @return string
     *                <p>Return the sub-string.</p>
     */
    public static function substr_left(string $haystack, string $needle): string
    {
        if ($haystack === '') {
            return '';
        }

        if ($needle === '') {
            return $haystack;
        }

        if (self::str_starts_with($haystack, $needle)) {
            $haystack = (string) \mb_substr($haystack, (int) self::strlen($needle), null, 'UTF-8');
        }

        return $haystack;
    }

    /**
     * Replace text within a portion of a string.
     *
     * EXAMPLE: <code>UTF8::substr_replace(array('Iñtërnâtiônàlizætiøn', 'foo'), 'æ', 1); // array('Iæñtërnâtiônàlizætiøn', 'fæoo')</code>
     *
     * source: https://gist.github.com/stemar/8287074
     *
     * @param string|string[] $str         <p>The input string or an array of stings.</p>
     * @param string|string[] $replacement <p>The replacement string or an array of stings.</p>
     * @param int|int[]       $offset      <p>
     *                                     If start is positive, the replacing will begin at the start'th offset
     *                                     into string.
     *                                     <br><br>
     *                                     If start is negative, the replacing will begin at the start'th character
     *                                     from the end of string.
     *                                     </p>
     * @param int|int[]|null  $length      [optional] <p>If given and is positive, it represents the length of the
     *                                     portion of string which is to be replaced. If it is negative, it
     *                                     represents the number of characters from the end of string at which to
     *                                     stop replacing. If it is not given, then it will default to strlen(
     *                                     string ); i.e. end the replacing at the end of string. Of course, if
     *                                     length is zero then this function will have the effect of inserting
     *                                     replacement into string at the given start offset.</p>
     * @param string          $encoding    [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string|string[]
     *                         <p>The result string is returned. If string is an array then array is returned.</p>
     *
     * @template TSubstrReplace string|string[]
     * @phpstan-param TSubstrReplace $str
     * @phpstan-return TSubstrReplace
     */
    public static function substr_replace(
        $str,
        $replacement,
        $offset,
        $length = null,
        string $encoding = 'UTF-8'
    ) {
        if ($str === []) {
            return [];
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if (\is_array($str)) {
            $num = \count($str);

            // the replacement
            if (\is_array($replacement)) {
                $replacement = \array_slice($replacement, 0, $num);
            } else {
                $replacement = \array_pad([$replacement], $num, $replacement);
            }

            // the offset
            if (\is_array($offset)) {
                $offset = \array_slice($offset, 0, $num);
                foreach ($offset as &$value_tmp) {
                    $value_tmp = (int) $value_tmp === $value_tmp ? $value_tmp : 0;
                }
                unset($value_tmp);
            } else {
                $offset = \array_pad([$offset], $num, $offset);
            }

            // the length
            if ($length === null) {
                $length = \array_fill(0, $num, 0);
            } elseif (\is_array($length)) {
                $length = \array_slice($length, 0, $num);
                foreach ($length as &$value_tmp_V2) {
                    $value_tmp_V2 = (int) $value_tmp_V2 === $value_tmp_V2 ? $value_tmp_V2 : $num;
                }
                unset($value_tmp_V2);
            } else {
                $length = \array_pad([$length], $num, $length);
            }

            // recursive call
            /** @phpstan-ignore-next-line - phpstan currently can't handle recursive calls */
            return \array_map([self::class, 'substr_replace'], $str, $replacement, $offset, $length, \array_fill(0, $num, $encoding));
        }

        if (\is_array($replacement)) {
            if ($replacement !== []) {
                $replacement = $replacement[0];
            } else {
                $replacement = '';
            }
        }

        // init
        $str = (string) $str;
        $replacement = (string) $replacement;

        if (\is_array($length)) {
            throw new \InvalidArgumentException('Parameter "$length" can only be an array, if "$str" is also an array.');
        }

        if (\is_array($offset)) {
            throw new \InvalidArgumentException('Parameter "$offset" can only be an array, if "$str" is also an array.');
        }

        if ($str === '') {
            return $replacement;
        }

        $string_length = (int) self::strlen($str, $encoding);

        if ($offset < 0) {
            $offset = (int) \max(0, $string_length + $offset);
        } elseif ($offset > $string_length) {
            $offset = $string_length;
        }

        if ($length !== null && $length < 0) {
            $length = (int) \max(0, $string_length - $offset + $length);
        } elseif ($length === null || $length > $string_length) {
            $length = $string_length;
        }

        if (($offset + $length) > $string_length) {
            $length = $string_length - $offset;
        }

        return ((string) self::substr($str, 0, $offset, $encoding)) .
               $replacement .
               ((string) self::substr($str, $offset + $length, $string_length - $offset - $length, $encoding));
    }

    /**
     * Removes a suffix ($needle) from the end of the string ($haystack).
     *
     * EXAMPLE: <code>
     * UTF8::substr_right('BeginMiddleΚόσμε', 'Κόσμε'); // 'BeginMiddle'
     * UTF8::substr_right('BeginMiddleΚόσμε', 'κόσμε'); // 'BeginMiddleΚόσμε'
     * </code>
     *
     * @param string $haystack <p>The string to search in.</p>
     * @param string $needle   <p>The substring to search for.</p>
     * @param string $encoding [optional] <p>Set the charset for e.g. "mb_" function</p>
     *
     *
     * @return string
     *                <p>Return the sub-string.</p>
     */
    public static function substr_right(
        string $haystack,
        string $needle,
        string $encoding = 'UTF-8'
    ): string {
        if ($haystack === '') {
            return '';
        }

        if ($needle === '') {
            return $haystack;
        }

        if (
            $encoding === 'UTF-8'
            &&
            self::str_ends_with($haystack, $needle)
        ) {
            return (string) \mb_substr($haystack, 0, (int) \mb_strlen($haystack, 'UTF-8') - (int) \mb_strlen($needle, 'UTF-8'), 'UTF-8');
        }

        if (self::str_ends_with($haystack, $needle)) {
            return (string) self::substr(
                $haystack,
                0,
                (int) self::strlen($haystack, $encoding) - (int) self::strlen($needle, $encoding),
                $encoding
            );
        }

        return $haystack;
    }

    /**
     * Returns a case swapped version of the string.
     *
     * EXAMPLE: <code>UTF8::swapCase('déJÀ σσς iıII'); // 'DÉjà ΣΣΣ IIii'</code>
     *
     * @param string $str        <p>The input string.</p>
     * @param string $encoding   [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool   $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return string
     *                <p>Each character's case swapped.</p>
     */
    public static function swapCase(string $str, string $encoding = 'UTF-8', bool $clean_utf8 = false): string
    {
        if ($str === '') {
            return '';
        }

        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(self::swapCase($str_utf8), $encoding, $str, $str_utf8);
            }
        }

        $lower = self::strtolower($str);
        $upper = self::strtoupper($str);

        // the bytes of the other case: what is the same in two of the three strings cancels itself out
        // (the length: a newer PHP version can have more special characters)
        if (
            \preg_match(self::SWAP_CASE_SPECIAL_REGEX, $str) === 0
            &&
            \strlen($lower) === \strlen($str)
            &&
            \strlen($upper) === \strlen($str)
        ) {
            return $lower ^ $upper ^ $str;
        }

        // character by character, but the Final Sigma rule needs the whole string
        $valid = \preg_match('//u', $str) === 1;
        $return = '';
        $pos = 0;
        foreach (self::str_split($str) as $char) {
            if (!$valid && \preg_match('//u', $char) !== 1) {
                $return .= $char; // the invalid bytes stay as they are

                continue;
            }

            $char_lower = self::strtolower($char);
            if ($char_lower === $char) {
                $return .= self::strtoupper($char);
            } else {
                $return .= $valid ? \substr($lower, $pos, \strlen($char_lower)) : $char_lower;
            }
            $pos += \strlen($char_lower);
        }

        if (!$valid) {
            self::reset_preg_last_error();
        }

        return $return;
    }

    /**
     * Checks whether symfony-polyfills are used.
     *
     *
     * @return bool
     *              <p><strong>true</strong> if in use, <strong>false</strong> otherwise</p>
     *
     * @internal <p>Please do not use it anymore, we will make is private in next major version.</p>
     */
    public static function symfony_polyfill_used(): bool
    {
        // init
        $return = false;

        $return_tmp = \extension_loaded('mbstring');
        if (!$return_tmp && \function_exists('mb_strlen')) {
            $return = true;
        }

        $return_tmp = \extension_loaded('iconv');
        if (!$return_tmp && \function_exists('iconv')) {
            $return = true;
        }

        return $return;
    }

    /**
     * @param string $str
     * @param int    $tab_length
     *
     *
     * @return string
     */
    public static function tabs_to_spaces(string $str, int $tab_length = 4): string
    {
        if ($tab_length === 4) {
            $spaces = '    ';
        } elseif ($tab_length === 2) {
            $spaces = '  ';
        } else {
            $spaces = \str_repeat(' ', $tab_length);
        }

        return \str_replace("\t", $spaces, $str);
    }

    /**
     * Converts the first character of each word in the string to uppercase
     * and all other chars to lowercase.
     *
     * @param string      $str                           <p>The input string.</p>
     * @param string      $encoding                      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     *                <p>A string with all characters of $str being title-cased.</p>
     */
    public static function titlecase(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        if (
            $lang === null
            &&
            !$try_to_keep_the_string_length
        ) {
            if ($encoding !== 'UTF-8') {
                $encoding = self::normalize_encoding($encoding, 'UTF-8');
                if ($encoding !== 'UTF-8') {
                    return self::strtocase_in_encoding($str, $encoding, \MB_CASE_TITLE);
                }
            }

            if (self::$TITLECASE_CHECK === null) {
                $native = [];
                foreach (self::$TITLECASE_PROBES as $probe => $expected) {
                    $native[] = \mb_convert_case($probe, \MB_CASE_TITLE, 'UTF-8') === $expected;
                }

                if ($native === [true, true]) {
                    self::$TITLECASE_CHECK = '';
                } elseif ($native[0]) {
                    // PHP 7.3 - 8.2: only the characters that UTF8::strtolower() / UTF8::strtoupper() supplement
                    self::case_supplement_apply('', true);
                    self::$TITLECASE_CHECK = '/' . \implode('|', \array_filter([
                        \trim(self::$CASE_LOWER_CHECK, '/'),
                        \trim(self::$CASE_UPPER_CHECK, '/'),
                    ])) . '/';
                } else {
                    // another word rule or no titlecase mappings: all strings
                    self::$TITLECASE_CHECK = '//';
                }
            }

            if (
                self::$TITLECASE_CHECK === ''
                ||
                \preg_match(self::$TITLECASE_CHECK, $str) === 0
                ||
                self::$SUPPORT['pcre_utf8'] !== true
            ) {
                return \mb_convert_case($str, \MB_CASE_TITLE, 'UTF-8');
            }

            if (self::$TITLECASE_WORD_REGEX === null) {
                /** @var array{cased: string, ignorable: string} $context */
                $context = self::getData('case_context');
                self::$TITLECASE_WORD_REGEX = '/([' . $context['cased'] . '])[' . $context['cased'] . $context['ignorable'] . ']*|\x{345}/u';
                /** @var array<string, string> $title */
                $title = self::getData('case_title');
                self::$CASE_TITLE = $title;
            }

            // null: invalid UTF-8
            return \preg_replace_callback(
                self::$TITLECASE_WORD_REGEX,
                static function (array $match): string {
                    // the one case-ignorable character with a mapping (the Greek iota subscript), outside of a word
                    if (!isset($match[1])) {
                        return "\u{399}";
                    }

                    // the whole word in lowercase, as the Final Sigma rule needs the first letter
                    return (self::$CASE_TITLE[$match[1]] ?? self::strtocase_utf8($match[1], false))
                           . self::substr_in_byte(
                               self::strtocase_utf8($match[0], true),
                               self::strlen_in_byte(self::strtocase_utf8($match[1], true))
                           );
                },
                $str
            ) ?? \mb_convert_case($str, \MB_CASE_TITLE, 'UTF-8');
        }

        return self::str_titleize(
            $str,
            null,
            $encoding,
            false,
            $lang,
            $try_to_keep_the_string_length,
            false
        );
    }

    /**
     * Convert a string into ASCII.
     *
     * EXAMPLE: <code>UTF8::to_ascii('déjà σσς iıii'); // 'deja sss iiii'</code>
     *
     * @param string $str     <p>The input string.</p>
     * @param string $unknown [optional] <p>Character use if character unknown. (default is ?)</p>
     * @param bool   $strict  [optional] <p>Use "transliterator_transliterate()" from PHP-Intl | WARNING: bad
     *                        performance</p>
     *
     *
     * @return string
     */
    public static function to_ascii(
        string $str,
        string $unknown = '?',
        bool $strict = false
    ): string {
        return ASCII::to_transliterate($str, $unknown, $strict);
    }

    /**
     * @param bool|float|int|string $str
     *
     *
     * @return bool
     */
    public static function to_boolean($str): bool
    {
        // init
        $str = (string) $str;

        if ($str === '') {
            return false;
        }

        // Info: http://php.net/manual/en/filter.filters.validate.php
        $map = [
            'true'  => true,
            '1'     => true,
            'on'    => true,
            'yes'   => true,
            'false' => false,
            '0'     => false,
            'off'   => false,
            'no'    => false,
        ];

        if (isset($map[$str])) {
            return $map[$str];
        }

        $key = \strtolower($str);
        if (isset($map[$key])) {
            return $map[$key];
        }

        if (\is_numeric($str)) {
            return ((float) $str) > 0;
        }

        return (bool) \trim($str);
    }

    /**
     * Convert given string to safe filename (and keep string case).
     *
     * EXAMPLE: <code>UTF8::to_filename('My File/Logo 2026.png'); // 'My-FileLogo-2026.png'</code>
     *
     * @param string $str               <p>The input string.</p>
     * @param bool   $use_transliterate [optional] <p>Use ASCII::to_transliterate() first, otherwise (default) characters
     *                                  outside of ASCII are removed. Forbidden characters, e.g. "/", are removed in both
     *                                  cases.</p>
     * @param string $fallback_char     [optional] <p>Replaces whitespace and, with $use_transliterate, characters that
     *                                  have no ASCII form. It is also allowed in the name, so do not use a forbidden
     *                                  character such as "/". (default is "-")</p>
     *
     * @return string
     *                <p>A string that contains only ASCII letters, digits, ".", "-" and $fallback_char.</p>
     */
    public static function to_filename(
        string $str,
        bool $use_transliterate = false,
        string $fallback_char = '-'
    ): string {
        return ASCII::to_filename(
            $str,
            $use_transliterate,
            $fallback_char
        );
    }

    /**
     * Convert a string into "ISO-8859"-encoding (Latin-1).
     *
     * EXAMPLE: <code>UTF8::to_utf8(UTF8::to_iso8859('  -ABC-中文空白-  ')); // '  -ABC-????-  '</code>
     *
     * @param string|string[] $str
     *
     *
     * @return string|string[]
     *
     * @template TToIso8859 as string|string[]
     * @phpstan-param TToIso8859 $str
     * @phpstan-return (TToIso8859 is string ? string : string[])
     */
    public static function to_iso8859($str)
    {
        if (\is_array($str)) {
            foreach ($str as &$v) {
                $v = self::to_iso8859($v);
            }

            return $str;
        }

        /* @phpstan-ignore-next-line | FP? -> "Cannot cast TToIso8859 of array<string>|string to string." it's a string here */
        $str = (string) $str;
        if ($str === '') {
            return '';
        }

        return self::utf8_decode($str);
    }

    /**
     * This function leaves UTF-8 characters alone, while converting almost all non-UTF8 to UTF8.
     *
     * <ul>
     * <li>It decode UTF-8 codepoints and Unicode escape sequences.</li>
     * <li>It assumes that the encoding of the original string is either WINDOWS-1252 or ISO-8859.</li>
     * <li>WARNING: It does not remove invalid UTF-8 characters, so you maybe need to use "UTF8::clean()" for this
     * case.</li>
     * </ul>
     *
     * EXAMPLE: <code>UTF8::to_utf8(["\u0063\u0061\u0074"]); // array('cat')</code>
     *
     * @param string|string[] $str                        <p>Any string or array of strings.</p>
     * @param bool            $decode_html_entity_to_utf8 <p>Set to true, if you need to decode html-entities.</p>
     *
     *
     * @return string|string[]
     *                         <p>The UTF-8 encoded string</p>
     *
     * @template TToUtf8 as string|string[]
     * @phpstan-param TToUtf8 $str
     * @phpstan-return (TToUtf8 is string ? string : string[])
     */
    public static function to_utf8($str, bool $decode_html_entity_to_utf8 = false)
    {
        if (\is_array($str)) {
            $result = [];
            foreach ($str as $k => $v) {
                $result[$k] = self::to_utf8_string($v, $decode_html_entity_to_utf8);

                // INFO: PCRE failed (e.g. "pcre.backtrack_limit"): the input array is returned unchanged (and not
                //       partly converted), "preg_last_error()" tells the caller about it (a later element would reset
                //       it); "" needs no PCRE call, so an older error is no failure here
                if ($v !== '' && \preg_last_error() !== \PREG_NO_ERROR) {
                    return $str;
                }
            }

            return $result;
        }

        /* @phpstan-ignore-next-line | narrows generic template at runtime */
        \assert(\is_string($str));

        $str = self::to_utf8_string($str, $decode_html_entity_to_utf8);

        return $str;
    }

    /**
     * This function leaves UTF-8 characters alone, while converting almost all non-UTF8 to UTF8.
     *
     * <ul>
     * <li>It decode UTF-8 codepoints and Unicode escape sequences.</li>
     * <li>It assumes that the encoding of the original string is either WINDOWS-1252 or ISO-8859.</li>
     * <li>WARNING: It does not remove invalid UTF-8 characters, so you maybe need to use "UTF8::clean()" for this
     * case.</li>
     * </ul>
     *
     * EXAMPLE: <code>UTF8::to_utf8_string("\u0063\u0061\u0074"); // 'cat'</code>
     *
     * @param string $str                        <p>Any string.</p>
     * @param bool   $decode_html_entity_to_utf8 <p>Set to true, if you need to decode html-entities.</p>
     *
     *
     * @return string
     *                <p>The UTF-8 encoded string</p>
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function to_utf8_string(string $str, bool $decode_html_entity_to_utf8 = false): string
    {
        if ($str === '') {
            return $str;
        }

        // INFO: the loop below does not change valid UTF-8, so it is skipped (it copied the string byte by byte)
        if (\preg_match('//u', $str) === 1) {
            $buf = $str;
        } else {
            if (\preg_last_error() !== \PREG_BAD_UTF8_ERROR) {
                // INFO: PCRE failed (e.g. "pcre.backtrack_limit"), not because of invalid UTF-8: the input is
                //       returned unchanged, "preg_last_error()" tells the caller about it
                return $str;
            }

            // invalid UTF-8 is no PCRE failure here, see below; if even the reset fails, PCRE is not usable now
            if (!self::reset_preg_last_error()) {
                return $str;
            }

            // INFO: overlong forms ("\xC0\xBB" is "À»"), surrogates and code points above U+10FFFF are no valid UTF-8, so these
            //       bytes are converted like all the others
            $max = self::strlen_in_byte($str);
            $buf = '';

            for ($i = 0; $i < $max; ++$i) {
                $c1 = $str[$i];

                if ($c1 >= "\xC0") { // should be converted to UTF8, if it's not UTF8 already
                    if ($c1 <= "\xDF") { // looks like 2 bytes UTF8
                        $c2 = $i + 1 >= $max ? "\x00" : $str[$i + 1];

                        if ($c1 >= "\xC2" && $c2 >= "\x80" && $c2 <= "\xBF") { // yeah, almost sure it's UTF8 already
                            $buf .= $c1 . $c2;
                            ++$i;
                        } else { // not valid UTF8 - convert it
                            $buf .= self::to_utf8_convert_helper($c1);
                        }
                    } elseif ($c1 >= "\xE0" && $c1 <= "\xEF") { // looks like 3 bytes UTF8
                        $c2 = $i + 1 >= $max ? "\x00" : $str[$i + 1];
                        $c3 = $i + 2 >= $max ? "\x00" : $str[$i + 2];

                        if (
                            $c2 >= ($c1 === "\xE0" ? "\xA0" : "\x80")
                            &&
                            $c2 <= ($c1 === "\xED" ? "\x9F" : "\xBF")
                            &&
                            $c3 >= "\x80" && $c3 <= "\xBF"
                        ) { // yeah, almost sure it's UTF8 already
                            $buf .= $c1 . $c2 . $c3;
                            $i += 2;
                        } else { // not valid UTF8 - convert it
                            $buf .= self::to_utf8_convert_helper($c1);
                        }
                    } elseif ($c1 >= "\xF0" && $c1 <= "\xF4") { // looks like 4 bytes UTF8
                        $c2 = $i + 1 >= $max ? "\x00" : $str[$i + 1];
                        $c3 = $i + 2 >= $max ? "\x00" : $str[$i + 2];
                        $c4 = $i + 3 >= $max ? "\x00" : $str[$i + 3];

                        if (
                            $c2 >= ($c1 === "\xF0" ? "\x90" : "\x80")
                            &&
                            $c2 <= ($c1 === "\xF4" ? "\x8F" : "\xBF")
                            &&
                            $c3 >= "\x80" && $c3 <= "\xBF"
                            &&
                            $c4 >= "\x80" && $c4 <= "\xBF"
                        ) { // yeah, almost sure it's UTF8 already
                            $buf .= $c1 . $c2 . $c3 . $c4;
                            $i += 3;
                        } else { // not valid UTF8 - convert it
                            $buf .= self::to_utf8_convert_helper($c1);
                        }
                    } else { // doesn't look like UTF8, but should be converted
                        $buf .= self::to_utf8_convert_helper($c1);
                    }
                } elseif (($c1 & "\xC0") === "\x80") { // needs conversion
                    $buf .= self::to_utf8_convert_helper($c1);
                } else { // it doesn't need conversion
                    $buf .= $c1;
                }
            }
        }

        // decode unicode escape sequences + unicode surrogate pairs
        if (\strpos($buf, '\\u') !== false) {
            $buf = \preg_replace_callback(
                '/\\\\u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][cdefCDEF][\da-fA-F]{2})|\\\\u([0-9a-fA-F]{4})/',
                /**
                 * @param array $matches
                 *
                         *
                 * @return string
                 */
                static function (array $matches): string {
                    if (isset($matches[3])) {
                        $cp = (int) \hexdec($matches[3]);
                    } else {
                        // http://unicode.org/faq/utf_bom.html#utf16-4
                        $cp = ((int) \hexdec($matches[1]) << 10)
                              + (int) \hexdec($matches[2])
                              + 0x10000
                              - (0xD800 << 10)
                              - 0xDC00;
                    }

                    // https://github.com/php/php-src/blob/php-7.3.2/ext/standard/html.c#L471
                    //
                    // php_utf32_utf8(unsigned char *buf, unsigned k)

                    if ($cp < 0xA0) {
                        return (string) self::chr($cp);
                    }

                    // a lone surrogate ("\uD83D" without its pair) has no character: the escape stays as it was
                    // (before: invalid UTF-8 with mbstring, "&#55357;" without it)
                    $chr = self::decimal_to_chr($cp);

                    return $chr === '' ? $matches[0] : $chr;
                },
                $buf
            );
            if ($buf === null) {
                // INFO: PCRE failed (e.g. "pcre.backtrack_limit"): the input is returned unchanged (and not ""),
                //       "preg_last_error()" tells the caller about it
                return $str;
            }
        }

        // decode UTF-8 codepoints
        if ($decode_html_entity_to_utf8) {
            $buf = self::html_entity_decode($buf);
            if (\preg_last_error() !== \PREG_NO_ERROR) {
                // INFO: PCRE failed in "html_entity_decode()", which returns its own input then (here: maybe already
                //       converted): the input of this method is returned unchanged
                return $str;
            }
        }

        return $buf;
    }

    /**
     * Returns the given string as an integer, or null if the string isn't numeric.
     *
     * @param string $str
     *
     *
     * @return int|null
     *                  <p>null if the string isn't numeric</p>
     */
    public static function to_int(string $str)
    {
        if (\is_numeric($str)) {
            return (int) $str;
        }

        return null;
    }

    /**
     * Returns the given input as string, or null if the input isn't int|float|string
     * and do not implement the "__toString()" method.
     *
     * @param float|int|object|string|null $input
     *
     *
     * @return string|null
     *                     <p>null if the input isn't int|float|string and has no "__toString()" method</p>
     */
    public static function to_string($input)
    {
        if ($input === null) {
            return null;
        }

        $input_type = \gettype($input);

        /* @phpstan-ignore-next-line | gettype() handling is intentionally explicit */
        if (
            $input_type === 'string'
            ||
            $input_type === 'integer'
            ||
            $input_type === 'float' /* @phpstan-ignore-line | legacy gettype branch */
            ||
            $input_type === 'double'
        ) {
            /* @phpstan-ignore-next-line | "gettype" is not supported by phpstan?! */
            return (string) $input;
        }

        /** @phpstan-ignore-next-line - "gettype": FP? */
        if ($input_type === 'object' && \method_exists($input, '__toString')) {
            return (string) $input;
        }

        return null;
    }

    /**
     * Strip whitespace or other characters from the beginning and end of a UTF-8 string.
     *
     * INFO: This is slower then "trim()"
     *
     * We can only use the original-function, if we use <= 7-Bit in the string / chars
     * but the check for ASCII (7-Bit) cost more time, then we can safe here.
     *
     * EXAMPLE: <code>UTF8::trim('   -ABC-中文空白-  '); // '-ABC-中文空白-'</code>
     *
     * @param string      $str      <p>The string to be trimmed</p>
     * @param string|null $chars    [optional] <p>Optional characters to be stripped</p>
     * @param string      $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return string
     *                <p>The trimmed string.</p>
     */
    public static function trim(string $str = '', ?string $chars = null, string $encoding = 'UTF-8'): string
    {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::trim($str_utf8, $chars === null ? null : self::convert_string($chars, $encoding, 'UTF-8')),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '') {
            return '';
        }

        if ($chars === null) {
            return self::rtrim(self::ltrim($str));
        }

        if (self::$SUPPORT['mbstring_regex'] === true) {
            /** @noinspection PregQuoteUsageInspection */
            $chars = \preg_quote($chars);
            $pattern = "^[{$chars}]+|[{$chars}]+\\z";

            return self::mb_ereg_replace_utf8($pattern, '', $str);
        }

        $chars = \preg_quote($chars, '/');
        $pattern = "^[{$chars}]+|[{$chars}]+\\z";

        return self::regex_replace($str, $pattern, '');
    }

    /**
     * Makes string's first char uppercase.
     *
     * EXAMPLE: <code>UTF8::ucfirst('ñtërnâtiônàlizætiøn foo'); // 'Ñtërnâtiônàlizætiøn foo'</code>
     *
     * @param string      $str                           <p>The input string.</p>
     * @param string      $encoding                      [optional] <p>Set the charset for e.g. "mb_" function</p>
     * @param bool        $clean_utf8                    [optional] <p>Remove non UTF-8 chars from the string.</p>
     * @param string|null $lang                          [optional] <p>Set the language for special cases: az, el, lt,
     *                                                   tr</p>
     * @param bool        $try_to_keep_the_string_length [optional] <p>true === try to keep the string length: e.g. ẞ
     *                                                   -> ß</p>
     *
     *
     * @return string
     *                <p>The resulting string with with char uppercase.</p>
     */
    public static function ucfirst(
        string $str,
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false,
        ?string $lang = null,
        bool $try_to_keep_the_string_length = false
    ): string {
        if ($str === '') {
            return '';
        }

        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
        }

        if ($encoding === 'UTF-8') {
            // ASCII: upper- and lowercase letters differ in one bit
            if ($lang === null && $str !== '' && $str[0] < "\x80") {
                return $str[0] >= 'a' && $str[0] <= 'z' ? ($str[0] & "\xDF") . \substr($str, 1) : $str;
            }

            $str_part_one = (string) \mb_substr($str, 0, 1, 'UTF-8');
            $length = \strlen($str_part_one);
            $str_part_two = \strncmp($str, $str_part_one, $length) === 0
                ? (string) \substr($str, $length) // "mb_substr()" replaces invalid bytes (PHP 8.3+)
                : (string) \mb_substr($str, 1, null, 'UTF-8');
        } else {
            $str_part_one = (string) self::substr($str, 0, 1, $encoding);
            $str_utf8 = self::convert_string($str_part_one, $encoding, 'UTF-8');

            return self::result_in_encoding(
                self::ucfirst($str_utf8, 'UTF-8', false, $lang, $try_to_keep_the_string_length),
                $encoding,
                $str_part_one,
                $str_utf8
            ) . self::substr($str, 1, null, $encoding);
        }

        if ($lang === null && !$try_to_keep_the_string_length) {
            // e.g. "ß" is "Ss" and "ǆ" is "ǅ" at the start of a word, and Georgian letters stay as they are
            return self::titlecase($str_part_one) . $str_part_two;
        }

        return self::strtoupper($str_part_one, 'UTF-8', false, $lang, $try_to_keep_the_string_length) . $str_part_two;
    }

    /**
     * Uppercase for all words in the string.
     *
     * EXAMPLE: <code>UTF8::ucwords('iñt ërn âTi ônà liz æti øn'); // 'Iñt Ërn ÂTi Ônà Liz Æti Øn'</code>
     *
     * @param string   $str        <p>The input string.</p>
     * @param string[] $exceptions [optional] <p>Exclusion for some words.</p>
     * @param string   $char_list  [optional] <p>Additional chars that contains to words and do not start a new
     *                             word.</p>
     * @param string   $encoding   [optional] <p>Set the charset.</p>
     * @param bool     $clean_utf8 [optional] <p>Remove non UTF-8 chars from the string.</p>
     *
     *
     * @return string
     */
    public static function ucwords(
        string $str,
        array $exceptions = [],
        string $char_list = '',
        string $encoding = 'UTF-8',
        bool $clean_utf8 = false
    ): string {
        if ($str === '') {
            return '';
        }

        // INFO: mb_convert_case($str, MB_CASE_TITLE);
        // -> MB_CASE_TITLE didn't only uppercase the first letter, it also lowercase all other letters

        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                // "UTF8::str_to_words()" needs UTF-8
                foreach ($exceptions as $key => $word) {
                    $exceptions[$key] = self::convert_string((string) $word, $encoding, 'UTF-8');
                }

                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::ucwords(
                        $str_utf8,
                        $exceptions,
                        self::convert_string($char_list, $encoding, 'UTF-8'),
                        'UTF-8',
                        $clean_utf8
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($clean_utf8) {
            // "mb_strpos()" and "iconv_strpos()" returns wrong position,
            // if invalid characters are found in $haystack before $needle
            $str = self::clean($str);
        }

        $use_php_default_functions = $char_list . \implode('', $exceptions) === '';

        if (
            $use_php_default_functions
            &&
            // ASCII, or placeholders of "convert_string()", which are not at the start of a word, either, e.g. "it&#39;s"
            \preg_match('/[^\x00-\x7F\x{10FF00}-\x{10FF7F}]/u', $str) === 0
        ) {
            return \ucwords($str);
        }

        $words = self::str_to_words($str, $char_list);
        $use_exceptions = $exceptions !== [];

        $words_str = '';
        foreach ($words as $word) {
            if (
                !$use_exceptions
                ||
                !\in_array($word, $exceptions, true)
            ) {
                $words_str .= self::ucfirst($word);
            } else {
                $words_str .= $word;
            }
        }

        return $words_str;
    }

    /**
     * Multi decode HTML entity + fix urlencoded-win1252-chars.
     *
     * EXAMPLE: <code>UTF8::urldecode('tes%20öäü%20\u00edtest+test'); // 'tes öäü ítest test'</code>
     *
     * e.g:
     * 'test+test'                     => 'test test'
     * 'D&#252;sseldorf'               => 'Düsseldorf'
     * 'D%FCsseldorf'                  => 'Düsseldorf'
     * 'D&#xFC;sseldorf'               => 'Düsseldorf'
     * 'D%26%23xFC%3Bsseldorf'         => 'Düsseldorf'
     * 'DÃ¼sseldorf'                   => 'Düsseldorf'
     * 'D%C3%BCsseldorf'               => 'Düsseldorf'
     * 'D%C3%83%C2%BCsseldorf'         => 'Düsseldorf'
     * 'D%25C3%2583%25C2%25BCsseldorf' => 'Düsseldorf'
     *
     * @param string $str          <p>The input string.</p>
     * @param bool   $multi_decode <p>Decode as often as possible.</p>
     *
     *
     * @return string
     *
     * @template T as string
     * @phpstan-param T $str
     * @phpstan-return (T is non-empty-string ? non-empty-string : string)
     */
    public static function urldecode(string $str, bool $multi_decode = true): string
    {
        if ($str === '') {
            return '';
        }

        $str = self::urldecode_unicode_helper($str);

        if ($multi_decode) {
            do {
                $str_compare = $str;

                /**
                 * @psalm-suppress PossiblyInvalidArgument
                 */
                $str = \urldecode(
                    self::html_entity_decode(
                        self::to_utf8($str),
                        \ENT_QUOTES | \ENT_HTML5
                    )
                );
            } while ($str_compare !== $str);
        } else {
            /**
             * @psalm-suppress PossiblyInvalidArgument
             */
            $str = \urldecode(
                self::html_entity_decode(
                    self::to_utf8($str),
                    \ENT_QUOTES | \ENT_HTML5
                )
            );
        }

        return self::fix_simple_utf8($str);
    }

    /**
     * Decodes a UTF-8 string to ISO-8859-1.
     *
     * @see UTF8::utf8_encode() Opposite operation
     *
     * EXAMPLE: <code>UTF8::encode('UTF-8', UTF8::utf8_decode('-ABC-中文空白-')); // '-ABC-????-'</code>
     *
     * @param string $str             <p>The input string.</p>
     * @param bool   $keep_utf8_chars
     *
     *
     * @return string
     */
    public static function utf8_decode(string $str, bool $keep_utf8_chars = false): string
    {
        if ($str === '') {
            return '';
        }

        // save for later comparision
        $str_backup = $str;
        $len = self::strlen_in_byte($str);

        for ($i = 0, $j = 0; $i < $len; ++$i, ++$j) {
            $byte = $str[$i];
            if ($byte < "\xC0") {
                $str[$j] = $byte;

                continue;
            }

            // INFO: "?" is for a character that is not in ISO-8859-1, for an incomplete one (the character behind it stays), and
            //       for "\xC0" and "\xC1", which are in no character: "\xC0\xBC" is no other way to write "<"
            $char = '?';
            $continuation_bytes = $byte < "\xE0" ? (int) ($byte >= "\xC2") : ($byte < "\xF0" ? 2 : 3);
            for (; $continuation_bytes > 0 && $i + 1 < $len && ($str[$i + 1] & "\xC0") === "\x80"; --$continuation_bytes) {
                ++$i;
                if ($byte === "\xC3") {
                    $char = $str[$i] | "\x40";
                } elseif ($byte === "\xC2") {
                    $char = $str[$i];
                }
            }
            $str[$j] = $char;
        }

        /** @var false|string $return - needed for PhpStan (stubs error) */
        /** @phpstan-ignore-next-line | loop always initializes $j for non-empty input */
        $return = self::substr_in_byte($str, 0, $j);
        if ($return === false) {
            $return = '';
        }

        if (
            $keep_utf8_chars
            &&
            (int) self::strlen($return) >= (int) self::strlen($str_backup)
        ) {
            return $str_backup;
        }

        return $return;
    }

    /**
     * Encodes an ISO-8859-1 string to UTF-8.
     *
     * @see UTF8::utf8_decode() Opposite operation
     *
     * EXAMPLE: <code>UTF8::utf8_decode(UTF8::utf8_encode('-ABC-中文空白-')); // '-ABC-中文空白-'</code>
     *
     * @param string $str <p>The input string.</p>
     *
     *
     * @return string
     */
    public static function utf8_encode(string $str): string
    {
        if ($str === '') {
            return '';
        }

        if (\PHP_VERSION_ID < 80200) {
            $str = @\utf8_encode($str);
        } else {
            // Duplicate the string to avoid overwriting characters in-place
            $str .= $str;

            $len = self::strlen_in_byte($str);
            $halfLen = $len >> 1;
            for ($i = $halfLen, $j = 0; $i < $len; ++$i, ++$j) {
                switch (true) {
                    case $str[$i] < "\x80":
                        $str[$j] = $str[$i];
                        break;
                    case $str[$i] < "\xC0":
                        $str[$j] = "\xC2";
                        $str[++$j] = $str[$i];
                        break;
                    default:
                        $str[$j] = "\xC3";
                        $str[++$j] = \chr(\ord($str[$i]) - 64);
                        break;
                }
            }

            /** @phpstan-ignore-next-line | loop always initializes $j for non-empty input */
            $str = self::substr_in_byte($str, 0, $j);
        }

        /** @phpstan-ignore-next-line | runtime fallback kept for legacy behavior */
        if ($str === false) {
            return '';
        }

        return $str;
    }

    /**
     * Returns an array with all utf8 whitespace characters.
     *
     * @see http://www.bogofilter.org/pipermail/bogofilter/2003-March/001889.html
     *
     *
     * @return string[]
     *                  An array with all known whitespace characters as values and the type of whitespace as keys
     *                  as defined in above URL
     */
    public static function whitespace_table(): array
    {
        return self::$WHITESPACE_TABLE;
    }

    /**
     * Limit the number of words in a string.
     *
     * EXAMPLE: <code>UTF8::words_limit('fòô bàř fòô', 2, ''); // 'fòô bàř'</code>
     *
     * @param string      $str        <p>The input string.</p>
     * @param int         $limit      <p>The limit of words as integer, 0 or less: an empty string.</p>
     * @param string      $str_add_on <p>Replacement for the stripped string.</p>
     *
     *
     * @return string
     */
    public static function words_limit(
        string $str,
        int $limit = 100,
        string $str_add_on = '…'
    ): string {
        if (
            $str === ''
            ||
            $limit <= 0
        ) {
            return '';
        }

        \preg_match('/^\\s*+(?:[^\\s]++\\s*+){1,' . $limit . '}/u', $str, $matches);

        if (
            !isset($matches[0])
            ||
            \mb_strlen($str, 'UTF-8') === (int) \mb_strlen($matches[0], 'UTF-8')
        ) {
            return $str;
        }

        return self::rtrim($matches[0]) . $str_add_on;
    }

    /**
     * Wraps a string to a given number of characters
     *
     * EXAMPLE: <code>UTF8::wordwrap('Iñtërnâtiônàlizætiøn', 2, '<br>', true); // 'Iñ<br>të<br>rn<br>ât<br>iô<br>nà<br>li<br>zæ<br>ti<br>øn'</code>
     *
     * @see http://php.net/manual/en/function.wordwrap.php
     *
     * @param string      $str      <p>The input string.</p>
     * @param int<1, max> $width    [optional] <p>The column width.</p>
     * @param string      $break    [optional] <p>The line is broken using the optional break parameter.</p>
     * @param bool        $cut      [optional] <p>
     *                         If the cut is set to true, the string is
     *                         always wrapped at or before the specified width. So if you have
     *                         a word that is larger than the given width, it is broken apart.
     *                         </p>
     * @param string      $encoding [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return string
     *                <p>The given string wrapped at the specified column.</p>
     */
    public static function wordwrap(
        string $str,
        int $width = 75,
        string $break = "\n",
        bool $cut = false,
        string $encoding = 'UTF-8'
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

                return self::result_in_encoding(
                    self::wordwrap($str_utf8, $width, $break === "\n" ? $break : self::convert_string($break, $encoding, 'UTF-8'), $cut),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($str === '' || $break === '') {
            return '';
        }

        $str_split = \explode($break, $str);

        /** @var string[] $charsArray */
        $charsArray = [];
        $word_split = '';
        foreach ($str_split as $i => $i_value) {
            if ($i) {
                $charsArray[] = $break;
                $word_split .= '#';
            }

            foreach (self::str_split($i_value) as $c) {
                $charsArray[] = $c;
                if ($c === ' ') {
                    $word_split .= ' ';
                } else {
                    $word_split .= '?';
                }
            }
        }

        $str_return = '';
        $j = 0;
        $b = -1;
        $i = -1;
        $word_split = \wordwrap($word_split, $width, '#', $cut);

        // only "?", "#" and spaces: bytes are characters here, and an offset in bytes needs no scan from the start
        $max = \strlen($word_split) - 1;
        /** @noinspection PhpAssignmentInConditionInspection - is ok here */
        while (($b = \strpos($word_split, '#', $b + 1)) !== false) {
            for (++$i; $i < $b; ++$i) {
                if (isset($charsArray[$j])) {
                    $str_return .= $charsArray[$j];
                    unset($charsArray[$j]);
                }
                ++$j;

                // prevent endless loop, e.g. if there is a error in the "mb_*" polyfill
                if ($i > $max) {
                    break 2;
                }
            }

            if (
                isset($charsArray[$j])
                &&
                (
                    $break === $charsArray[$j]
                    ||
                    $charsArray[$j] === ' '
                )
            ) {
                unset($charsArray[$j++]);
            }

            $str_return .= $break;

            // prevent endless loop, e.g. if there is a error in the "mb_*" polyfill
            if ($b > $max) {
                break;
            }
        }

        return $str_return . \implode('', $charsArray);
    }

    /**
     * Line-Wrap the string after $limit, but split the string by "$delimiter" before ...
     *    ... so that we wrap the per line.
     *
     * @param string      $str             <p>The input string.</p>
     * @param int<1, max> $width           [optional] <p>The column width.</p>
     * @param string      $break           [optional] <p>The line is broken using the optional break parameter.</p>
     * @param bool        $cut             [optional] <p>
     *                                     If the cut is set to true, the string is
     *                                     always wrapped at or before the specified width. So if you have
     *                                     a word that is larger than the given width, it is broken apart.
     *                                     </p>
     * @param bool        $add_final_break [optional] <p>
     *                                     If this flag is true, then the method will add a $break at the end
     *                                     of the result string.
     *                                     </p>
     * @param non-empty-string|null $delimiter       [optional] <p>
     *                                     You can change the default behavior, where we split the string by newline.
     *                                     </p>
     * @param string      $encoding        [optional] <p>The encoding of the strings. Default is UTF-8</p>
     *
     *
     * @return string
     */
    public static function wordwrap_per_line(
        string $str,
        int $width = 75,
        string $break = "\n",
        bool $cut = false,
        bool $add_final_break = true,
        ?string $delimiter = null,
        string $encoding = 'UTF-8'
    ): string {
        if ($encoding !== 'UTF-8') {
            $encoding = self::normalize_encoding($encoding, 'UTF-8');
            if ($encoding !== 'UTF-8') {
                $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');
                if ($delimiter !== null) {
                    $delimiter = self::convert_string($delimiter, $encoding, 'UTF-8');
                    if ($delimiter === '') {
                        // no character, e.g. "\n" in UTF-16 on PHP 7: a byte that is not in UTF-8 is not found
                        $delimiter = "\xFF";
                    }
                }

                return self::result_in_encoding(
                    self::wordwrap_per_line(
                        $str_utf8,
                        $width,
                        $break === "\n" ? $break : self::convert_string($break, $encoding, 'UTF-8'),
                        $cut,
                        $add_final_break,
                        $delimiter
                    ),
                    $encoding,
                    $str,
                    $str_utf8
                );
            }
        }

        if ($delimiter === null) {
            $strings = \preg_split('/\\r\\n|\\r|\\n/', $str);
        } else {
            $strings = \explode($delimiter, $str);
        }

        $string_helper_array = [];
        if ($strings !== false) {
            foreach ($strings as $value) {
                $string_helper_array[] = self::wordwrap($value, $width, $break, $cut);
            }
        }

        if ($add_final_break) {
            $final_break = $break;
        } else {
            $final_break = '';
        }

        return \implode($delimiter ?? "\n", $string_helper_array) . $final_break;
    }

    /**
     * Returns an array of Unicode White Space characters.
     *
     *
     * @return string[]
     *                  <p>An array with numeric code point as key and White Space Character as value.</p>
     */
    public static function ws(): array
    {
        return self::$WHITESPACE;
    }

    /**
     * Checks whether the passed string contains only byte sequences that are valid UTF-8 characters.
     *
     * EXAMPLE: <code>
     * UTF8::is_utf8_string('Iñtërnâtiônàlizætiøn']); // true
     * //
     * UTF8::is_utf8_string("Iñtërnâtiônàlizætiøn\xA0\xA1"); // false
     * </code>
     *
     * @see          http://hsivonen.iki.fi/php-utf8/
     *
     * @param string $str    <p>The string to be checked.</p>
     * @param bool   $strict <p>Check also if the string is not UTF-16 or UTF-32.</p>
     *
     *
     * @return bool
     */
    private static function is_utf8_string(string $str, bool $strict = false)
    {
        if ($str === '') {
            return true;
        }

        if ($strict) {
            $is_binary = self::is_binary($str, true);

            if ($is_binary && self::is_utf16($str, false) !== false) {
                return false;
            }

            if ($is_binary && self::is_utf32($str, false) !== false) {
                return false;
            }
        }

        if (self::$SUPPORT['pcre_utf8']) {
            // If even just the first character can be matched, when the /u
            // modifier is used, then it's valid UTF-8. If the UTF-8 is somehow
            // invalid, nothing at all will match, even if the string contains
            // some valid sequences
            return \preg_match('/^./us', $str) === 1;
        }

        $mState = 0; // cached expected number of octets after the current octet
        // until the beginning of the next UTF8 character sequence
        $mUcs4 = 0; // cached Unicode character
        $mBytes = 1; // cached expected number of octets in the current sequence

        $len = \strlen($str);
        for ($i = 0; $i < $len; ++$i) {
            $in = \ord($str[$i]);

            if ($mState === 0) {
                // When mState is zero we expect either a US-ASCII character or a
                // multi-octet sequence.
                if ((0x80 & $in) === 0) {
                    // US-ASCII, pass straight through.
                    $mBytes = 1;
                } elseif ((0xE0 & $in) === 0xC0) {
                    // First octet of 2 octet sequence.
                    $mUcs4 = $in;
                    $mUcs4 = ($mUcs4 & 0x1F) << 6;
                    $mState = 1;
                    $mBytes = 2;
                } elseif ((0xF0 & $in) === 0xE0) {
                    // First octet of 3 octet sequence.
                    $mUcs4 = $in;
                    $mUcs4 = ($mUcs4 & 0x0F) << 12;
                    $mState = 2;
                    $mBytes = 3;
                } elseif ((0xF8 & $in) === 0xF0) {
                    // First octet of 4 octet sequence.
                    $mUcs4 = $in;
                    $mUcs4 = ($mUcs4 & 0x07) << 18;
                    $mState = 3;
                    $mBytes = 4;
                } elseif ((0xFC & $in) === 0xF8) {
                    /* First octet of 5 octet sequence.
                     *
                     * This is illegal because the encoded codepoint must be either
                     * (a) not the shortest form or
                     * (b) outside the Unicode range of 0-0x10FFFF.
                     * Rather than trying to resynchronize, we will carry on until the end
                     * of the sequence and let the later error handling code catch it.
                     */
                    $mUcs4 = $in;
                    $mUcs4 = ($mUcs4 & 0x03) << 24;
                    $mState = 4;
                    $mBytes = 5;
                } elseif ((0xFE & $in) === 0xFC) {
                    // First octet of 6 octet sequence, see comments for 5 octet sequence.
                    $mUcs4 = $in;
                    $mUcs4 = ($mUcs4 & 1) << 30;
                    $mState = 5;
                    $mBytes = 6;
                } else {
                    // Current octet is neither in the US-ASCII range nor a legal first
                    // octet of a multi-octet sequence.
                    return false;
                }
            } elseif ((0xC0 & $in) === 0x80) {
                // When mState is non-zero, we expect a continuation of the multi-octet
                // sequence

                // Legal continuation.
                $shift = ($mState - 1) * 6;
                $tmp = $in;
                $tmp = ($tmp & 0x0000003F) << $shift;
                $mUcs4 |= $tmp;
                // Prefix: End of the multi-octet sequence. mUcs4 now contains the final
                // Unicode code point to be output.
                if (--$mState === 0) {
                    // Check for illegal sequences and code points.
                    //
                    // From Unicode 3.1, non-shortest form is illegal
                    if (
                        ($mBytes === 2 && $mUcs4 < 0x0080)
                        ||
                        ($mBytes === 3 && $mUcs4 < 0x0800)
                        ||
                        ($mBytes === 4 && $mUcs4 < 0x10000)
                        ||
                        ($mBytes > 4)
                        ||
                        // From Unicode 3.2, surrogate characters are illegal.
                        (($mUcs4 & 0xFFFFF800) === 0xD800)
                        ||
                        // Code points outside the Unicode range are illegal.
                        ($mUcs4 > 0x10FFFF)
                    ) {
                        return false;
                    }
                    // initialize UTF8 cache
                    $mState = 0;
                    $mUcs4 = 0;
                    $mBytes = 1;
                }
            } else {
                // ((0xC0 & (*in) != 0x80) && (mState != 0))
                // Incomplete multi-octet sequence.
                return false;
            }
        }

        return $mState === 0;
    }

    /**
     * Lower-, upper- or titlecase a string in another encoding than UTF-8.
     *
     * @param string $str
     * @param string $encoding
     * @param int    $mode     MB_CASE_LOWER, MB_CASE_UPPER or MB_CASE_TITLE
     *
     * @return string
     */
    private static function strtocase_in_encoding(string $str, string $encoding, int $mode, bool $keep_length = false): string
    {
        // mbstring is faster, but it makes "?" of a letter whose other case $encoding does not have, e.g. "ÿ" in ISO-8859-1
        if (
            \PHP_VERSION_ID >= 80300 // before, it lacks mappings, see "strtocase_utf8()"
            &&
            self::$SUPPORT['mbstring'] === true
            &&
            !$keep_length
            &&
            // the application can set another character than "?"
            \mb_substitute_character() === 0x3F
            &&
            // "<" for "&lt;", and encodings where the byte of "?" can be a part of another character
            \preg_match('/^(?:HTML|HZ|ISO-2022-|JIS|CP5022)/', $encoding) !== 1
        ) {
            try {
                // an invalid character can include the byte of "?", so that the number of "?" does not change
                if (\mb_check_encoding($str, $encoding)) {
                    $return = \mb_convert_case($str, $mode, $encoding);
                    if (\substr_count($return, '?') === \substr_count($str, '?')) {
                        return $return;
                    }
                }
            } catch (\ValueError $exception) {
                // mbstring does not know the encoding
            }
        }

        $str_utf8 = self::convert_string($str, $encoding, 'UTF-8');

        // the Turkish rules for ISO-8859-9, as in mbstring; "İ" in lowercase is "i̇"
        $is_turkish = \in_array($encoding, ['ISO-8859-9', 'ISO8859-9', 'LATIN5'], true);
        $result = $is_turkish ? \strtr($str_utf8, ['I' => "\u{0131}", 'i' => "\u{0130}"]) : $str_utf8;
        if ($keep_length) {
            $result = self::fixStrCaseHelper($result, $mode === \MB_CASE_LOWER);
        }

        // no word ends at the entity of an apostrophe, ".", ":", "^" and "`" (see "convert_string()"), as in "don&#039;t":
        // for the conversion they become a tag, which is case-ignorable, too
        $tag = "\u{E0027}";
        $characters = [];
        if (
            ($encoding === 'HTML-ENTITIES' || $encoding === 'HTML')
            &&
            \preg_match_all('/[\x{10FF27}\x{10FF2E}\x{10FF3A}\x{10FF5E}\x{10FF60}' . $tag . ']/u', $result, $matches) > 0
        ) {
            $characters = $matches[0];
            $result = \str_replace(\array_unique($characters), $tag, $result);
        }
        $result = $mode === \MB_CASE_TITLE ? self::titlecase($result) : self::strtocase_utf8($result, $mode === \MB_CASE_LOWER);
        if ($characters !== []) {
            // in the same order
            $result = \vsprintf(\str_replace(['%', $tag], ['%%', '%s'], $result), $characters);
        }
        if ($is_turkish) {
            $result = \str_replace("i\u{0307}", 'i', $result);
        }

        return self::result_in_encoding($result, $encoding, $str, $str_utf8);
    }

    /**
     * Lower- or uppercase an UTF-8 string with the default case mappings of Unicode 15.1, on every PHP version and
     * also with symfony/polyfill-mbstring: "mb_strtolower()" / "mb_strtoupper()" do the work, the mappings that they
     * lack here come from "data/case_supplement.php", and the Final Sigma rule (Σ at the end of a word -> ς) is
     * applied if "mb_strtolower()" does not know it (before PHP 8.3).
     *
     * UTF8::strtolower() and UTF8::strtoupper() have the same check inline for the default case (no extra call).
     *
     * @param string $str
     * @param bool   $lower
     *
     * @return string
     */
    private static function strtocase_utf8(string $str, bool $lower): string
    {
        $check = $lower ? self::$CASE_LOWER_CHECK : self::$CASE_UPPER_CHECK;
        if ($check !== '' && \preg_match($check, $str) === 1) {
            $str = self::case_supplement_apply($str, $lower);
        }

        return $lower ? \mb_strtolower($str, 'UTF-8') : \mb_strtoupper($str, 'UTF-8');
    }

    /**
     * Add what "mb_strtolower()" / "mb_strtoupper()" lack here (see UTF8::strtocase_utf8()) to the string before they
     * map it: the Final Sigma rule (lower) and the missing mappings of "data/case_supplement.php".
     *
     * @param string $str
     * @param bool   $lower
     *
     * @return string
     */
    private static function case_supplement_apply(string $str, bool $lower): string
    {
        if (self::$CASE_SUPPLEMENT === null) {
            self::$CASE_SUPPLEMENT = self::case_supplement();

            // the first two bytes of the missing characters (e.g. "\xE2[\xB0]" for Ⱟ, not every "\xE2" like in "–"):
            // whether "strtr()" can have anything to do
            $first_bytes = static function (array $mappings): string {
                $bytes = [];
                foreach (\array_keys($mappings) as $char) {
                    $char = (string) $char;
                    $bytes[\sprintf('\\x%02X', \ord($char[0]))][\sprintf('\\x%02X', \ord($char[1] ?? ''))] = true;
                }
                $alternatives = [];
                foreach ($bytes as $first => $second) {
                    $alternatives[] = $first . '[' . \implode('', \array_keys($second)) . ']';
                }

                return \implode('|', $alternatives);
            };
            $lower_check = \implode('|', \array_filter([
                $first_bytes(self::$CASE_SUPPLEMENT['lower']),
                self::$CASE_SUPPLEMENT['final_sigma'] ? '' : '\xCE\xA3',
            ]));
            $upper_check = $first_bytes(self::$CASE_SUPPLEMENT['upper']);
            self::$CASE_LOWER_CHECK = $lower_check === '' ? '' : '/' . $lower_check . '/';
            self::$CASE_UPPER_CHECK = $upper_check === '' ? '' : '/' . $upper_check . '/';
        }

        if ($lower) {
            if (self::$CASE_SUPPLEMENT['final_sigma'] === false && \strpos($str, "\xCE\xA3") !== false) {
                $str = self::final_sigma($str);
            }

            // "strtr()" prepares all of its keys on each call, also if none of them is in the string
            return self::$CASE_SUPPLEMENT['lower'] === [] ? $str : \strtr($str, self::$CASE_SUPPLEMENT['lower']);
        }

        return self::$CASE_SUPPLEMENT['upper'] === [] ? $str : \strtr($str, self::$CASE_SUPPLEMENT['upper']);
    }

    /**
     * Find out once which mappings of "data/case_supplement.php" "mb_strtolower()" / "mb_strtoupper()" lack here
     * (with one call each) and whether "mb_strtolower()" knows the Final Sigma rule.
     *
     * @return array{lower: array<string, string>, upper: array<string, string>, final_sigma: bool}
     */
    private static function case_supplement(): array
    {
        /** @var array{lower: array<string, string>, upper: array<string, string>} $data */
        $data = self::getData('case_supplement');

        $supplement = [
            'lower'       => [],
            'upper'       => [],
            'final_sigma' => false,
        ];
        foreach (['lower', 'upper'] as $kind) {
            $chars = \array_map('strval', \array_keys($data[$kind]));
            // "\n" has no case mapping and is no letter, so each character is mapped on its own
            $joined = \implode("\n", $chars);
            if ($kind === 'lower') {
                $mapped = \explode("\n", \mb_strtolower($joined . "\nA\u{3A3}", 'UTF-8'));
                $supplement['final_sigma'] = \array_pop($mapped) === "a\u{3C2}";
            } else {
                $mapped = \explode("\n", \mb_strtoupper($joined, 'UTF-8'));
            }
            foreach ($chars as $i => $char) {
                if (($mapped[$i] ?? null) !== $data[$kind][$char]) {
                    $supplement[$kind][$char] = $data[$kind][$char];
                }
            }
        }

        return $supplement;
    }

    /**
     * Replace each Σ that ends a word with ς, as the Final Sigma rule of Unicode's SpecialCasing.txt says: a Σ that
     * follows a cased letter and is not followed by one (case-ignorable characters in between do not count).
     *
     * @param string $str
     *
     * @return string
     */
    private static function final_sigma(string $str): string
    {
        if (self::$SUPPORT['pcre_utf8'] !== true) {
            return $str;
        }

        if (self::$FINAL_SIGMA_REGEX === null) {
            /** @var array{cased: string, ignorable: string} $context */
            $context = self::getData('case_context');
            self::$FINAL_SIGMA_REGEX = [
                // a Σ that is not followed by a cased letter: PCRE only tries the Σ in the string
                'sigma'     => '/\x{3A3}(?![' . $context['ignorable'] . ']*[' . $context['cased'] . '])/u',
                'cased'     => '/^[' . $context['cased'] . ']$/u',
                'ignorable' => '/^[' . $context['ignorable'] . ']$/u',
            ];
        }

        // false: invalid UTF-8
        if (!\preg_match_all(self::$FINAL_SIGMA_REGEX['sigma'], $str, $matches, \PREG_OFFSET_CAPTURE)) {
            return $str;
        }

        foreach ($matches[0] as $match) {
            $offset = $match[1];

            // the Σ must follow a cased letter (case-ignorable characters in between do not count)
            $end = $offset;
            while ($end > 0) {
                $start = $end - 1;
                while ($start > 0 && (\ord($str[$start]) & 0xC0) === 0x80) {
                    --$start;
                }
                $char = self::substr_in_byte($str, $start, $end - $start);

                if (\preg_match(self::$FINAL_SIGMA_REGEX['ignorable'], $char) === 1) {
                    $end = $start;

                    continue;
                }

                if (\preg_match(self::$FINAL_SIGMA_REGEX['cased'], $char) === 1) {
                    // Σ (CE A3) -> ς (CF 82): the same length, so the other offsets stay valid
                    $str[$offset] = "\xCF";
                    $str[$offset + 1] = "\x82";
                }

                break;
            }
        }

        return $str;
    }

    /**
     * The uppercase form of all cases of a letter, for a comparison, e.g. "SS" for "ß", "ẞ" and "ss".
     *
     * @param string $str
     *
     * @return string
     */
    private static function comparable_case(string $str): string
    {
        // these letters have the lowercase form of another letter, but stay as they are in "UTF8::strtoupper()":
        // U+03F4, U+1E9E, OHM SIGN, KELVIN SIGN and ANGSTROM SIGN
        return self::strtoupper(
            \str_replace(["\u{3F4}", "\u{1E9E}", "\u{2126}", "\u{212A}", "\u{212B}"], ['θ', 'ß', 'ω', 'k', "\u{E5}"], $str)
        );
    }

    /**
     * @param string $str
     * @param bool   $use_lowercase      <p>Use uppercase by default, otherwise use lowercase.</p>
     * @param bool   $use_full_case_fold <p>Convert not only common cases.</p>
     *
     *
     * @return string
     */
    private static function fixStrCaseHelper(
        string $str,
        bool $use_lowercase = false,
        bool $use_full_case_fold = false
    ) {
        $upper = self::$COMMON_CASE_FOLD['upper'];
        $lower = self::$COMMON_CASE_FOLD['lower'];

        if ($use_lowercase) {
            $str = \str_replace(
                $upper,
                $lower,
                $str
            );
        } else {
            $str = \str_replace(
                $lower,
                $upper,
                $str
            );
        }

        if ($use_full_case_fold) {
            /**
             * @psalm-suppress ImpureStaticVariable
             *
             * @var array<mixed>|null
             */
            static $FULL_CASE_FOLD = null;
            if ($FULL_CASE_FOLD === null) {
                $FULL_CASE_FOLD = self::getData('caseFolding_full');
            }

            if ($use_lowercase) {
                $str = \str_replace($FULL_CASE_FOLD[0], $FULL_CASE_FOLD[1], $str);
            } else {
                $str = \str_replace($FULL_CASE_FOLD[1], $FULL_CASE_FOLD[0], $str);
            }
        }

        return $str;
    }

    /**
     * get data from "/data/*.php"
     *
     * @param string $file
     *
     *
     * @return array<array-key, mixed>
     */
    private static function getData(string $file)
    {
        /** @noinspection PhpIncludeInspection */
        /** @noinspection UsingInclusionReturnValueInspection */
        /** @psalm-suppress UnresolvableInclude */
        return include __DIR__ . '/data/' . $file . '.php';
    }

    /**
     *
     * @return true|null
     */
    private static function initEmojiData()
    {
        if (self::$EMOJI_KEYS_CACHE === null) {
            if (self::$EMOJI === null) {
                if (!self::hasEmojiData()) {
                    throw new \RuntimeException('UTF8::emoji_encode() and UTF8::emoji_decode() need the package "voku/portable-utf8-emoji-data".');
                }

                self::$EMOJI = \Voku\PortableUtf8EmojiData\EmojiMap::load();
            }

            self::$EMOJI_KEYS_CACHE = \array_keys(self::$EMOJI);
            self::$EMOJI_VALUES_CACHE = self::$EMOJI;

            return true;
        }

        return null;
    }

    /**
     * Whether "voku/portable-utf8-emoji-data" is installed. Applications can
     * leave it out via "replace" in their root composer.json; resolved once.
     */
    private static function hasEmojiData(): bool
    {
        static $HAS_EMOJI_DATA = null;

        if ($HAS_EMOJI_DATA === null) {
            $HAS_EMOJI_DATA = \class_exists(\Voku\PortableUtf8EmojiData\EmojiMap::class);
        }

        return $HAS_EMOJI_DATA;
    }

    /**
     * The replacements of emoji_encode() ($encode) or emoji_decode(), as a map
     * for strtr(): at each position strtr() replaces the longest match and never
     * looks at replaced text again, so an emoji sequence that contains a shorter
     * emoji (e.g. "🤽🏼‍♀️" contains "🤽🏼") is replaced as a whole, whatever the
     * order of the map.
     *
     * @return array<string, string>
     */
    private static function getEmojiReplacements(bool $use_reversible_string_mappings, bool $encode): array
    {
        $cache_key = ($use_reversible_string_mappings ? 'reversible_' : '') . ($encode ? 'encode' : 'decode');

        if (!isset(self::$EMOJI_REPLACEMENTS_CACHE[$cache_key])) {
            $names = $use_reversible_string_mappings ? self::getEmojiKeysReversible() : (array) self::$EMOJI_KEYS_CACHE;
            $emoji = \array_values((array) self::$EMOJI_VALUES_CACHE);

            $replacements = [];
            foreach ($names as $i => $name) {
                if ($encode) {
                    $replacements[$emoji[$i]] = $name;
                } else {
                    $replacements[$name] = $emoji[$i];
                }
            }

            self::$EMOJI_REPLACEMENTS_CACHE[$cache_key] = $replacements;
        }

        return self::$EMOJI_REPLACEMENTS_CACHE[$cache_key];
    }

    /**
     * The reversible placeholders are only needed for
     * "$use_reversible_string_mappings", so we load them on first use.
     *
     * "voku/portable-utf8-emoji-data" ships them precomputed, in the order of
     * EmojiMap::load(), so OPcache can keep them in shared memory. They hold the
     * crc32() values of 64-bit PHP; 32-bit PHP (where crc32() can be negative)
     * builds its own, as before.
     *
     * @return string[]
     */
    private static function getEmojiKeysReversible(): array
    {
        if (self::$EMOJI_KEYS_REVERSIBLE_CACHE === null) {
            $keys = (array) self::$EMOJI_KEYS_CACHE;

            $precomputed = \PHP_INT_SIZE >= 8 ? \Voku\PortableUtf8EmojiData\EmojiMap::loadReversiblePlaceholders() : [];
            self::$EMOJI_KEYS_REVERSIBLE_CACHE = \count($precomputed) === \count($keys) ? $precomputed : self::buildEmojiKeysReversible($keys);
        }

        return self::$EMOJI_KEYS_REVERSIBLE_CACHE;
    }

    /**
     * @param string[] $keys
     *
     * @return string[]
     */
    private static function buildEmojiKeysReversible(array $keys): array
    {
        $placeholders = [];
        foreach ($keys as $key) {
            $tmp_key = \crc32($key);
            $placeholders[] = '_-_PORTABLE_UTF8_-_' . $tmp_key . '_-_' . \strrev((string) $tmp_key) . '_-_8FTU_ELBATROP_-_';
        }

        return $placeholders;
    }

    /**
     * Checks whether mbstring "overloaded" is active on the server.
     *
     *
     * @return bool
     */
    private static function mbstring_overloaded(): bool
    {
        /**
         * INI directive 'mbstring.func_overload' is deprecated since PHP 7.2
         */

        /** @noinspection PhpComposerExtensionStubsInspection */
        /** @noinspection PhpUsageOfSilenceOperatorInspection */
        /** @noinspection DeprecatedIniOptionsInspection */
        return \defined('MB_OVERLOAD_STRING')
            &&
            ((int) @\ini_get('mbstring.func_overload') & \MB_OVERLOAD_STRING);
    }

    /**
     * @param string[] $strings
     * @param bool     $remove_empty_values
     * @param int|null $remove_short_values
     *
     *
     * @return list<string>
     */
    private static function reduce_string_array(
        array $strings,
        bool $remove_empty_values,
        ?int $remove_short_values = null
    ) {
        // init
        $return = [];

        foreach ($strings as &$str) {
            if (
                $remove_short_values !== null
                &&
                \mb_strlen($str, 'UTF-8') <= $remove_short_values
            ) {
                continue;
            }

            if (
                $remove_empty_values
                &&
                \trim($str) === ''
            ) {
                continue;
            }

            $return[] = $str;
        }

        return $return;
    }

    /**
     * rxClass
     *
     * @param string $s
     * @param string $class
     *
     * @return string
     *
     */
    private static function rxClass(string $s, string $class = '')
    {
        /**
         * @psalm-suppress ImpureStaticVariable
         *
         * @var array<string,string>
         */
        static $RX_CLASS_CACHE = [];

        // Bound the complete key (including the separator) before concatenating it.
        $cache_key = self::strlen_in_byte($s) + self::strlen_in_byte($class) < 256 ? $s . '_' . $class : null;

        if ($cache_key !== null && isset($RX_CLASS_CACHE[$cache_key])) {
            return $RX_CLASS_CACHE[$cache_key];
        }

        $class_array = [];
        $class_array[] = $class;

        /** @noinspection SuspiciousLoopInspection */
        /** @noinspection AlterInForeachInspection */
        foreach (self::str_split($s) as &$s) {
            if ($s === '-') {
                $class_array[0] = '\-' . $class_array[0];
            } elseif (!isset($s[2])) {
                $class_array[0] .= \preg_quote($s, '/');
            } elseif (self::strlen($s) === 1) {
                $class_array[0] .= $s;
            } else {
                $class_array[] = $s;
            }
        }

        if ($class_array[0]) {
            $class_array[0] = '[' . $class_array[0] . ']';
        }

        if (\count($class_array) === 1) {
            $return = $class_array[0];
        } else {
            $return = '(?:' . \implode('|', $class_array) . ')';
        }

        if ($cache_key !== null) {
            if (\count($RX_CLASS_CACHE) >= 1024) {
                $RX_CLASS_CACHE = [];
            }
            $RX_CLASS_CACHE[$cache_key] = $return;
        }

        return $return;
    }

    /**
     * Personal names such as "Marcus Aurelius" are sometimes typed incorrectly using lowercase ("marcus aurelius").
     *
     * @param string $names
     * @param string $delimiter
     * @param string $encoding
     *
     * @phpstan-param non-empty-string $delimiter
     *
     *
     * @return string
     */
    private static function str_capitalize_name_helper(
        string $names,
        string $delimiter,
        string $encoding = 'UTF-8'
    ) {
        // init
        try {
            $name_helper_array = \explode($delimiter, $names);
        } catch (\Error $e) {
            // PHP >= 8.0 : explode() will now throw ValueError when separator parameter is given an empty string (""). Previously, explode() returned false instead.
            $name_helper_array = false;
        }
        if ($name_helper_array === false) {
            return '';
        }

        $special_cases = [
            'names' => [
                'ab',
                'af',
                'al',
                'and',
                'ap',
                'bint',
                'binte',
                'da',
                'de',
                'del',
                'den',
                'der',
                'di',
                'dit',
                'ibn',
                'la',
                'mac',
                'nic',
                'of',
                'ter',
                'the',
                'und',
                'van',
                'von',
                'y',
                'zu',
            ],
            'prefixes' => [
                'al-',
                "d'",
                'ff',
                "l'",
                'mac',
                'mc',
                'nic',
            ],
        ];

        foreach ($name_helper_array as &$name) {
            if (\in_array($name, $special_cases['names'], true)) {
                continue;
            }

            $continue = false;

            if ($delimiter === '-') {
                foreach ((array) $special_cases['names'] as &$beginning) {
                    if (\strncmp($name, $beginning, \strlen($beginning)) === 0) {
                        $continue = true;

                        break;
                    }
                }
                unset($beginning);
            }

            foreach ((array) $special_cases['prefixes'] as &$beginning) {
                if (\strncmp($name, $beginning, \strlen($beginning)) === 0) {
                    $continue = true;

                    break;
                }
            }
            unset($beginning);

            if ($continue) {
                continue;
            }

            $name = self::ucfirst($name, $encoding);
        }

        return \implode($delimiter, $name_helper_array);
    }

    /**
     * Generic case-sensitive transformation for collation matching.
     *
     * @param string $str <p>The input string</p>
     *
     *
     * @return string|null
     */
    private static function strtonatfold(string $str)
    {
        $str = \Normalizer::normalize($str, \Normalizer::NFD);
        if ($str === false) {
            return '';
        }

        return \preg_replace(
            '/\p{Mn}+/u',
            '',
            $str
        );
    }

    /**
     * @param int|string $input
     *
     *
     * @return string
     */
    private static function to_utf8_convert_helper($input)
    {
        // init
        $buf = '';

        if (self::$WIN1252_TO_UTF8 === null) {
            self::$WIN1252_TO_UTF8 = self::getData('win1252_to_utf8');
        }

        $ordC1 = \ord((string) $input);
        if (isset(self::$WIN1252_TO_UTF8[$ordC1])) { // found in Windows-1252 special cases
            $buf .= self::$WIN1252_TO_UTF8[$ordC1];
        } else {
            $cc1 = \chr($ordC1 >> 6) | "\xC0";
            $cc2 = ((string) $input & "\x3F") | "\x80";
            $buf .= $cc1 . $cc2;
        }

        return $buf;
    }

    /**
     * @param string $str
     *
     *
     * @return string
     */
    private static function urldecode_unicode_helper(string $str)
    {
        if (\strpos($str, '%u') === false) {
            return $str;
        }

        // INFO: like "preg_replace('/%u([0-9a-fA-F]{3,4})/', '&#x\\1;', $str)", but without PCRE: before, the
        //       escapes were only decoded if a "preg_match()" with the same regex succeeded, so a PCRE failure
        //       (e.g. "pcre.backtrack_limit") silently kept them, and a later PCRE call hid the error
        // INFO: byte offsets, also with "mbstring.func_overload"
        $result = '';
        $offset = 0;
        while (($pos = self::strpos_in_byte($str, '%u', $offset)) !== false) {
            $hex_length = \strspn($str, '0123456789abcdefABCDEF', $pos + 2, 4);
            if ($hex_length < 3) {
                $result .= self::substr_in_byte($str, $offset, $pos + 2 - $offset);
                $offset = $pos + 2;

                continue;
            }

            $result .= self::substr_in_byte($str, $offset, $pos - $offset) . '&#x' . self::substr_in_byte($str, $pos + 2, $hex_length) . ';';
            $offset = $pos + 2 + $hex_length;
        }

        return $result . self::substr_in_byte($str, $offset);
    }
}
