<?php

declare(strict_types=1);

namespace voku\helper;

use const ENT_DISALLOWED;
use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const HTML_ENTITIES;

/**
 * AntiXSS - ported from "CodeIgniter"
 *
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
 * @copyright   Copyright (c) 2008 - 2014, EllisLab, Inc. (http://ellislab.com/)
 * @copyright   Copyright (c) 2014 - 2015, British Columbia Institute of Technology (http://bcit.ca/)
 * @copyright   Copyright (c) 2015 - 2020, Lars Moelleken (https://moelleken.org/)
 * @license     http://opensource.org/licenses/MIT	MIT License
 */
final class AntiXSS
{
    private const MAX_SANITIZATION_PASSES = 100;

    /**
     * Max. passes of the main loop in "_do()" for one "xss_clean()"-call.
     *
     * INFO: every pass runs all filters on the whole string, and crafted input can be built to lose only one
     *       layer per pass (e.g. "windowwindow.location.location"), so without a (low) limit ~1 KB of nesting
     *       multiplies the runtime of the whole string by 100; of input that needs more passes only plain text
     *       is kept, see "_failClosedPlainText()"
     */
    private const MAX_MAIN_LOOP_PASSES = 10;

    /**
     * Max. depth of nested "xss_clean()"-calls (via a clone) for attribute values.
     *
     * INFO: without a limit the runtime is exponential in the nesting depth of crafted input
     */
    private const MAX_NESTED_CLEAN_DEPTH = 2;

    /**
     * Regex for an encoded tab or newline: the browser removes these chars from a URL (like the not encoded ones),
     * so they can be anywhere in a URL scheme like "javascript:".
     */
    private const ENCODED_URL_WHITESPACE_REGEX = '&tab;|&newline;|&\#0*+(?:9|10|13)(?:;|(?![0-9]))|&\#x0*+[9ad](?:;|(?![0-9a-f]))';

    /**
     * Regex for an encoded control char or space: the browser ignores these chars in front of a URL.
     */
    private const ENCODED_URL_LEADING_CHARS_REGEX = '&tab;|&newline;|&\#0*+(?:[12]?[0-9]|3[0-2])(?:;|(?![0-9]))|&\#x0*+(?:1?[0-9a-f]|20)(?:;|(?![0-9a-f]))';

    /**
     * Max. bytes at the start of a string (without the spaces in front of it) that are checked for an encoded URL scheme
     * like "javascript:".
     */
    private const MAX_ENCODED_URL_SCHEME_BYTES = 256;

    /**
     * Max. encoded chars that are read to find one encoded URL scheme like "javascript:".
     *
     * INFO: every step reads one encoded char and creates max. one new string, and no string is longer than
     *       "MAX_ENCODED_URL_SCHEME_BYTES", so this limits the runtime and the memory
     */
    private const MAX_ENCODED_URL_SCHEME_STEPS = 256;

    /**
     * Regex for the encoded chars that "_isEncodedNeverAllowedUrl()" decodes: the first group is a complete encoded char, and
     * without this group it is the start of an encoded char that needs the next encoded char, e.g. "%7" in "%7%36".
     */
    private const ENCODED_CHAR_REGEX = '~\G(?:'
        . '(%[0-9a-f]{2}|%u[0-9a-f]{4}|&\#[0-9]++;?+|&\#x[0-9a-f]++;?+|&amp;?+|&[a-z][a-z0-9]*+;|\x00++)'
        . '|[%&][a-z0-9\#]*+(?=[%&\x00]|\z)'
        . ')~i';

    /**
     * Regex for a ":" that can be encoded.
     */
    private const ENCODED_COLON_REGEX = '(?::|&colon;|&\#0*+58(?:;|(?![0-9]))|&\#x0*+3a(?:;|(?![0-9a-f])))';

    /**
     * The name (key) of the "never allowed"-rule for "data:...base64,", as in older versions.
     */
    private const NEVER_ALLOWED_REGEX_DATA_BASE64 = "([\"'])?d[\t\n\r]*+a[\t\n\r]*+t[\t\n\r]*+a\\s*:\\s*(?!image\\s*+\\/\\s*+(?!s[\t\n\r]*+v[\t\n\r]*+g))[^\1]*?base64[^\1]*?,[^\1]*?\1?";

    /**
     * The name (key) of the "never allowed"-rule for 'src="...js"', as in older versions.
     */
    private const NEVER_ALLOWED_REGEX_SRC_JS = 'src\\=(?<wrapper>[\'|"]).*\\.js(?:\\g{wrapper})';

    /**
     * The regexes that are used for these rules: the names stay the same (so that "removeNeverAllowedRegex()" with
     * the name still removes the rule), but the regexes are faster.
     *
     * INFO: "data:": "(*COMMIT)" -> if there is no "base64" + "," after one "data:", then there is none after the
     *       following ones, so the rest of the string is scanned only once (and not again from every "data:");
     *       and only the first "base64" is used, a "," after a later one is also a "," after the first one. The
     *       same goes for "ba\tse64", "_compact_exploded_javascript()" does not re-join that word in front of a
     *       space (e.g. "data:text/html;ba\tse64 ,...", the browser ignores the space before the ",").
     *
     * INFO: "src=": one regex per wrapper + "(*COMMIT)" -> if there is no '.js"' after one 'src="', then there is
     *       none after the following ones, so the rest of the string is scanned only once
     */
    private const NEVER_ALLOWED_REGEX_IMPLEMENTATIONS = [
        self::NEVER_ALLOWED_REGEX_DATA_BASE64 => [
            "([\"'])?d[\t\n\r]*+a[\t\n\r]*+t[\t\n\r]*+a\\s*:\\s*(?!image\\s*+\\/\\s*+(?!s[\t\n\r]*+v[\t\n\r]*+g))(*COMMIT)(?>.*?b[\t\n\r]*+a[\t\n\r]*+s[\t\n\r]*+e[\t\n\r]*+6[\t\n\r]*+4).*?,",
        ],
        self::NEVER_ALLOWED_REGEX_SRC_JS => [
            'src\\="(*COMMIT).*\\.js"',
            'src\\=\'(*COMMIT).*\\.js\'',
            'src\\=\\|(*COMMIT).*\\.js\\|',
        ],
    ];

    /**
     * Max. number of cached results of nested "xss_clean()"-calls (per "xss_clean()"-call).
     *
     * INFO: an entry needs ~100 bytes + its clean value; the values that do not fit into the cache anymore (see
     *       also "MAX_NESTED_CLEAN_CACHE_BYTES") are cleaned on every pass again (like without the cache)
     */
    private const MAX_NESTED_CLEAN_CACHE_SIZE = 50000;

    /**
     * Max. bytes of the clean values (+ ~100 bytes per entry) in the cache of nested "xss_clean()"-calls.
     *
     * INFO: also not more than the input of the "xss_clean()"-call has (but at least
     *       "MIN_NESTED_CLEAN_CACHE_BYTES"): the clean value of a long attribute value is mostly only needed once (the
     *       next pass gets the clean value, not the cached one), but it was kept for the rest of the call, e.g. ~7
     *       bytes per input byte for a tag with one long value with many "<" (see
     *       "FuzzTest::testRandomInputsNeedLinearMemory()")
     */
    private const MAX_NESTED_CLEAN_CACHE_BYTES = 8388608;

    /**
     * Min. value for the max. bytes in the cache of nested "xss_clean()"-calls (see "MAX_NESTED_CLEAN_CACHE_BYTES").
     */
    private const MIN_NESTED_CLEAN_CACHE_BYTES = 65536;

    /**
     * Placeholders for "&lt;" and "&gt;", while the rest of a tag is decoded.
     *
     * INFO: They must not be longer than "&lt;" / "&gt;": the decoding works on several copies of the string, so
     *       with the old 18-byte placeholders ("voku::anti-xss::lt") a tag with many "<" needed ~66x its size
     *       (2 MB exceeded a "memory_limit" of 128M). These are Unicode non-characters, which are removed from
     *       the input (see "UTF8::remove_invisible_characters()" in "_do()") and which the decoding does not change.
     */
    private const PLACEHOLDER_LT = "\u{FDD0}";

    private const PLACEHOLDER_GT = "\u{FDD1}";

    /**
     * Placeholder for a quoted attribute, while the rest of a tag is decoded (see "_decode_entity()"), also a
     * Unicode non-character.
     */
    private const PLACEHOLDER_QUOTED_ATTRIBUTE = "\u{FDD2}";

    /**
     * @deprecated will be removed in future versions
     */
    const VOKU_ANTI_XSS_GT = 'voku::anti-xss::gt';

    /**
     * All printable ASCII chars ("!" - "~").
     *
     * @var string
     */
    const PRINTABLE_ASCII_CHARS = '!"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';

    /**
     * @deprecated will be removed in future versions
     */
    const VOKU_ANTI_XSS_LT = 'voku::anti-xss::lt';

    /**
     * @deprecated will be removed in future versions
     */
    const VOKU_ANTI_XSS_STYLE = 'voku::anti-xss::STYLE';

    /**
     * List of never allowed regex replacements.
     *
     * @var string[]
     */
    private $_never_allowed_regex = [];

    /**
     * The regexes (as keys) that were added without their own replacement, see "addNeverAllowedRegex()".
     *
     * @var array<int|string, true>
     */
    private $_never_allowed_regex_without_replacement = [];

    /**
     * List of html tags that will not close automatically.
     *
     * @var string[]
     */
    private $_do_not_close_html_tags = [];

    /**
     * List of never allowed call statements.
     *
     * @var string[]
     */
    private $_never_allowed_js_callback_regex = [
        '\(?window\)?\.',
        '\(?history\)?\.',
        '\(?location\)?\.',
        '\(?document\)?\.',
        '\(?cookie\)?\.',
        '\(?ScriptElement\)?\.',
        'd\s*a\s*t\s*a\s*:',
    ];
    
    /**
     * List of simple never allowed call statements.
     *
     * @var string[]
     */
    private $_never_allowed_call_strings = [
        // default javascript
        'javascript',
        // Java: jar-protocol is an XSS hazard
        'jar',
        // Mac (will not run the script, but open it in AppleScript Editor)
        'applescript',
        // IE: https://www.owasp.org/index.php/XSS_Filter_Evasion_Cheat_Sheet#VBscript_in_an_image
        'vbscript',
        'vbs',
        // IE, surprise!
        'wscript',
        // IE
        'jscript',
        // https://html5sec.org/#behavior
        'behavior',
        // old Netscape
        'mocha',
        // old Netscape
        'livescript',
        // default view source
        'view-source',
    ];

    /**
     * @var string[]
     */
    private $_never_allowed_str_afterwards = [
        '&lt;script&gt;',
        '&lt;/script&gt;',
    ];

    /**
     * List of never allowed strings, afterwards.
     *
     * @var string[]
     */
    private $_never_allowed_on_events_afterwards = [
        'onAbort',
        'onActivate',
        'onAddTrack',
        'onAttribute',
        'onAfterPrint',
        'onAfterScriptExecute',
        'onAfterUpdate',
        'onAnimationCancel',
        'onAnimationEnd',
        'onAnimationIteration',
        'onAnimationStart',
        'onAppInstalled',
        'onAriaRequest',
        'onAutoComplete',
        'onAutoCompleteError',
        'onAutoFill',
        'onAuxClick',
        'onBeforeActivate',
        'onBeforeCopy',
        'onBeforeCut',
        'onBeforeInput',
        'onBeforeInstallPrompt',
        'onBeforeMatch',
        'onBeforePrint',
        'onBeforeDeactivate',
        'onBeforeEditFocus',
        'onBeforeFilter',
        'onBeforePaste',
        'onBeforePrint',
        'onBeforeScriptExecute',
        'onBeforeToggle',
        'onBeforeUnload',
        'onBeforeUpdate',
        'onBeforeXRSelect',
        'onBegin',
        'onBlocked',
        'onBlur',
        'onBounce',
        'onCancel',
        'onCanPlay',
        'onCanPlayThrough',
        'onCellChange',
        'onChange',
        'onClick',
        'onClose',
        'onCommand',
        'onCompassNeedsCalibration',
        'onComplete',
        'onConnect',
        'onContentVisibilityAutoStateChange',
        'onContextLost',
        'onContextRestored',
        'onContextMenu',
        'onControlSelect',
        'onCopy',
        'onCueChange',
        'onCurrentEntryChange',
        'onCut',
        'onDataAvailable',
        'onDataSetChanged',
        'onDataSetComplete',
        'onDblClick',
        'onDeactivate',
        'onDeviceChange',
        'onDeviceLight',
        'onDeviceMotion',
        'onDeviceOrientation',
        'onDeviceOrientationAbsolute',
        'onDeviceProximity',
        'onDispose',
        'onDrag',
        'onDragDrop',
        'onDragEnd',
        'onDragExit',
        'onDragEnter',
        'onDragLeave',
        'onDragOver',
        'onDragStart',
        'onDrop',
        'onDurationChange',
        'onEmptied',
        'onEnd',
        'onEnded',
        'onEnter',
        'onEnterPictureInPicture',
        'onError',
        'onErrorUpdate',
        'onExit',
        'onFilterChange',
        'onFinish',
        'onFocus',
        'onFocusIn',
        'onFocusOut',
        'onFormChange',
        'onFormData',
        'onFormInput',
        'onFullScreenChange',
        'onFullScreenError',
        'onGamepadConnected',
        'onGamepadDisconnected',
        'onGotPointerCapture',
        'onHashChange',
        'onHelp',
        'onInput',
        'onInstallResult',
        'onInvalid',
        'onKeyDown',
        'onKeyPress',
        'onKeyUp',
        'onLanguageChange',
        'onLayoutComplete',
        'onLeavePictureInPicture',
        'onLoad',
        'onLoadEnd',
        'onLoadedData',
        'onLoadedMetaData',
        'onLoadStart',
        'onLocation',
        'onLoseCapture',
        'onLostPointerCapture',
        'onMediaComplete',
        'onMediaError',
        'onMessage',
        'onMessageError',
        'onMouseDown',
        'onMouseEnter',
        'onMouseLeave',
        'onMouseMove',
        'onMouseOut',
        'onMouseOver',
        'onMouseUp',
        'onMouseWheel',
        'onMove',
        'onMoveEnd',
        'onMoveStart',
        'onNavigate',
        'onNavigateError',
        'onNavigateSuccess',
        'onMozFullScreenChange',
        'onMozFullScreenError',
        'onMozPointerLockChange',
        'onMozPointerLockError',
        'onMsContentZoom',
        'onMsFullScreenChange',
        'onMsFullScreenError',
        'onMsGestureChange',
        'onMsGestureDoubleTap',
        'onMsGestureEnd',
        'onMsGestureHold',
        'onMsGestureStart',
        'onMsGestureTap',
        'onMsGotPointerCapture',
        'onMsInertiaStart',
        'onMsLostPointerCapture',
        'onMsManipulationStateChanged',
        'onMsPointerCancel',
        'onMsPointerDown',
        'onMsPointerEnter',
        'onMsPointerLeave',
        'onMsPointerMove',
        'onMsPointerOut',
        'onMsPointerOver',
        'onMsPointerUp',
        'onMsSiteModeJumpListItemRemoved',
        'onMsThumbnailClick',
        'onOffline',
        'onOnline',
        'onOpen',
        'onOpenerChange',
        'onOrientationChange',
        'onOutOfSync',
        'onOverScrollCancel',
        'onOverScrollChanging',
        'onOverScrollEnd',
        'onOverScrollStart',
        'onPage',
        'onPageHide',
        'onPageReveal',
        'onPageShow',
        'onPageSwap',
        'onPaste',
        'onPayerDetailChange',
        'onPaymentMethodChange',
        'onPause',
        'onPlay',
        'onPlaying',
        'onPointerCancel',
        'onPointerDown',
        'onPointerEnter',
        'onPointerLeave',
        'onPointerLockChange',
        'onPointerLockError',
        'onPointerMove',
        'onPointerOut',
        'onPointerOver',
        'onPointerRawUpdate',
        'onPointerUp',
        'onPopState',
        'onProgress',
        'onPromptAction',
        'onPromptDismiss',
        'onPropertyChange',
        'onqt_error',
        'onRateChange',
        'onReadyStateChange',
        'onReceived',
        'onRejectionHandled',
        'onRemoveTrack',
        'onRepeat',
        'onReset',
        'onResize',
        'onResizeEnd',
        'onResizeStart',
        'onResume',
        'onReverse',
        'onRowDelete',
        'onRowEnter',
        'onRowExit',
        'onRowInserted',
        'onRowsDelete',
        'onRowsEnter',
        'onRowsExit',
        'onRowsInserted',
        'onScroll',
        'onScrollEnd',
        'onScrollSnapChange',
        'onScrollSnapChanging',
        'onSearch',
        'onSeek',
        'onSeeked',
        'onSeeking',
        'onShippingAddressChange',
        'onShippingOptionChange',
        'onSecurityPolicyViolation',
        'onSelect',
        'onSelectionChange',
        'onSelectStart',
        'onSlotChange',
        'onStalled',
        'onStorage',
        'onStorageCommit',
        'onStream',
        'onStart',
        'onStop',
        'onShow',
        'onSyncRestored',
        'onSubmit',
        'onSuccess',
        'onSuspend',
        'onSynchRestored',
        'onTimeError',
        'onTimeUpdate',
        'onTimeZoneChange',
        'onTimer',
        'onTrack',
        'onTrackChange',
        'onTransitionEnd',
        'onTransitionRun',
        'onTransitionStart',
        'onToggle',
        'onTouchCancel',
        'onTouchEnd',
        'onTouchLeave',
        'onTouchMove',
        'onTouchStart',
        'onTransitionCancel',
        'onTransitionEnd',
        'onUnload',
        'onUnhandledRejection',
        'onUpgradeNeeded',
        'onURLFlip',
        'onUserProximity',
        'onValidationStatusChange',
        'onVersionChange',
        'onVisibilityChange',
        'onVRDisplayActivate',
        'onVRDisplayConnect',
        'onVRDisplayDeactivate',
        'onVRDisplayDisconnect',
        'onVRDisplayPresentChange',
        'onVolumeChange',
        'onWaiting',
        'onWebKitAnimationEnd',
        'onWebKitAnimationIteration',
        'onWebKitAnimationStart',
        'onWebKitFullScreenChange',
        'onWebKitFullScreenError',
        'onWebKitTransitionEnd',
        'onWheel',
    ];

    /**
     * https://www.owasp.org/index.php/XSS_Filter_Evasion_Cheat_Sheet#Event_Handlers
     *
     * @var string[]
     */
    private $_evil_attributes_regex = [
        'style',
        // declarative shadow DOM: "<template shadowrootmode=open>" can hide the rest of the page
        'shadowrootmode',
        'shadowroot',
        // "<iframe srcdoc=...>" is a whole document in the origin of the page, in which escaped markup (e.g.
        // "&lt;img src=x onerror&#61;...&gt;") is live again
        'srcdoc',
        'xmlns:xdp',
        'formaction',
        'form',
        'xlink:href',
        'seekSegmentTime',
        'FSCommand',
    ];

    /**
     * @var string[]
     */
    private $_evil_html_tags = [
        'applet',
        'audio',
        'basefont',
        'base',
        'behavior',
        'bgsound',
        'blink',
        'body',
        'camera',
        'embed',
        'eval',
        'expression',
        'fencedframe',
        'form',
        'frameset',
        'frame',
        'geolocation',
        'head',
        'html',
        'ilayer',
        'iframe',
        'input',
        'install',
        'button',
        'select',
        'isindex',
        'layer',
        'link',
        'meta',
        'microphone',
        'keygen',
        'object',
        'permission',
        'plaintext',
        'portal',
        'style',
        'script',
        'textarea',
        'title',
        'math',
        'noscript',
        'event-source',
        'vmlframe',
        'video',
        'source',
        'svg',
        'usermedia',
        'xml',
    ];

    /**
     * JavaScript-specific keywords that are essentially never used in natural-language prose before a
     * parenthesis. These are matched even when whitespace appears between the keyword and "(" so that
     * patterns like "eval (variable)" are still caught.
     *
     * @var string[]
     */
    private $_naughty_javascript_patterns = [
        'eval',
        'execScript',
        'setTimeout',
        'setInterval',
        'setImmediate',
        'cmd',
        'passthru',
        'exec',
        'fopen',
        'fsockopen',
        'file_get_contents',
        'readfile',
        'unlink',
    ];

    /**
     * Keywords that are also common English words, making them prone to false positives when whitespace
     * precedes the opening parenthesis (e.g. "operating system (Linux)"). These are only matched when
     * the keyword is followed immediately by "(" with no intervening whitespace.
     *
     * @var string[]
     */
    private $_naughty_javascript_patterns_strict = [
        'alert',
        'prompt',
        'confirm',
        'expression',
        'system',
        'file',
    ];

    /**
     * @var string
     */
    private $_spacing_regex = '(?:\s|"|\'|\+|&#x0[9A-F];|%0[9a-f])*?';

    /**
     * The replacement-string for not allowed strings.
     *
     * @var string
     */
    private $_replacement = '';

    /**
     * The same replacement-string, but for "preg_replace()": there e.g. "$1" or "\0" is a part of the match.
     *
     * @var string
     */
    private $_replacement_quoted = '';

    /**
     * List of never allowed strings.
     *
     * @var string[]
     */
    private $_never_allowed_str = [];

    /**
     * If your DB (MySQL) encoding is "utf8" and not "utf8mb4", then
     * you can't save 4-Bytes chars from UTF-8 and someone can create stored XSS-attacks.
     *
     * @var bool
     */
    private $_stripe_4byte_chars = false;

    /**
     * @var bool|null
     */
    private $_xss_found;

    /**
     * @var bool
     */
    private $_keep_pre_and_code_tag_content = false;

    /**
     * Depth of nested "xss_clean()"-calls via a clone (0 === not nested).
     *
     * @var int
     */
    private $_nested_clean_depth = 0;

    /**
     * Number of passes that removed script-tags in "_remove_disallowed_javascript()" for the current string of
     * "xss_clean()", over all passes of the main loop in "_do()".
     *
     * @var int
     */
    private $_script_tag_removal_passes = 0;

    /**
     * Tags that "_js_removal_callback()" did not change, for the loop in "_remove_disallowed_javascript()":
     * true === seen in the current pass of the loop, false === only in the pass before (null === the tags are
     * not collected).
     *
     * @var array<string, bool>|null
     */
    private $_cache_js_removal_unchanged_tags;

    /**
     * Passes of the main loop in "_do()" since the start of the current "xss_clean()"-call.
     *
     * @var int
     */
    private $_main_loop_passes = 0;

    /**
     * Results of the nested "xss_clean()"-calls of the current "xss_clean()"-call (hash of the value => clean
     * value or "false", if no XSS was found); an object, so that it is shared with the clones.
     *
     * @var \ArrayObject<string, string|false>|null
     */
    private $_cache_nested_clean;

    /**
     * Bytes in "_cache_nested_clean" (key "bytes"); an object, so that it is shared with the clones.
     *
     * @var \ArrayObject<string, int>|null
     */
    private $_cache_nested_clean_bytes;

    /**
     * Max. bytes in "_cache_nested_clean" for the current "xss_clean()"-call (see "MAX_NESTED_CLEAN_CACHE_BYTES").
     *
     * @var int
     */
    private $_cache_nested_clean_max_bytes = self::MAX_NESTED_CLEAN_CACHE_BYTES;

    /**
     * @var string
     */
    private $_cache_evil_attributes_regex_string = '';

    /**
     * The regexes with the replacement of this instance, in the order in which they are used: as many as possible are
     * combined, see "_rebuildNeverAllowedRegexCache()".
     *
     * @var string[]
     */
    private $_cache_never_allowed_regexes = [];

    /**
     * @var string
     */
    private $_cache__evil_html_tags_str = '';

    /**
     * @var array<string, array{chunk: string, split: string[], regex: string}>
     */
    private $_cache_compact_exploded_words = [];

    /**
     * @var array<string, string>
     */
    private $_cache_never_allowed_call_strings_encoded_regex = [];

    /**
     * @var string[] <p>regexes for a string that starts with a URL scheme from "_never_allowed_call_strings"</p>
     */
    private $_cache_never_allowed_url_schemes_regexes = [];

    /**
     * @var array<int|string, list<string>>|null <p>the URL schemes from "_never_allowed_call_strings", by their first char</p>
     */
    private $_cache_never_allowed_url_schemes;

    /**
     * @var array<string, list<string>>|null
     */
    private $_cache_never_allowed_on_events_afterwards_chunks;

    /**
     * @var string
     */
    private $_cache_never_allowed_on_events_afterwards_regex = '';

    /**
     * @var array<string, string>
     */
    private $_cache_never_allowed_regex_replacements = [];

    /**
     * @var string[]
     */
    private $_cache_evil_attributes_quick_checks = [];

    /**
     * @var bool
     */
    private $_cache_can_short_circuit_evil_attributes = true;

    /**
     * The "_evil_attributes_regex" entries that are a plain attribute name and not a regex (lowercase name => true),
     * so that "_remove_event_handler_attributes()" can find them with the rules of the HTML tokenizer, too.
     *
     * @var array<string, true>
     */
    private $_cache_evil_attributes_names = [];

    /**
     * The evil attributes from "addEvilAttributes()": these are also removed if they have no value (e.g. "download"),
     * the default ones (e.g. "style") do nothing without a value.
     *
     * @var string[]
     */
    private $_added_evil_attributes_regex = [];

    /**
     * Event handler attributes that were explicitly allowed via "removeNeverAllowedOnEventsAfterwards()"
     * (lowercase name => true), so that "_remove_event_handler_attributes()" keeps them, too.
     *
     * @var array<string, true>
     */
    private $_allowed_on_event_attributes = [];

    public function __construct()
    {
        $this->_initNeverAllowedStr();
        $this->_initNeverAllowedRegex();
        
        $this->_rebuildEvilAttributesQuickChecksCache();
    }

    /**
     * Compact any exploded words.
     *
     * <p>
     * <br />
     * INFO: This corrects words like:  j a v a s c r i p t
     * <br />
     * These words are compacted back to their correct state.
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _compact_exploded_javascript($str)
    {
        $words = [
            'javascript',
            '<script',
            '</script>',
            'base64',
            'document',
            'eval',
        ];

        // check if we need to perform the regex-stuff
        if (\strlen($str) <= 30) {
            $useStrPos = true;
        } else {
            $useStrPos = false;
        }

        foreach ($words as $word) {
            if (!isset($this->_cache_compact_exploded_words[$word])) {
                $splitWord = \str_split($word);
                $chunkWord = \implode(
                    $this->_spacing_regex,
                    \array_map(
                        static function ($char) {
                            return \preg_quote($char, '~');
                        },
                        $splitWord
                    )
                );

                $this->_cache_compact_exploded_words[$word] = [
                    'chunk' => $chunkWord,
                    'split' => $splitWord,
                    // INFO: "(?<!%0)" -> never start a word on the last char of an url-encoded spacing-token
                    //       (e.g. the "d" in "%0d", the "e" in "%0e" or the "b" in "%0b"), otherwise a long run of
                    //       these tokens makes every single token a possible match start (quadratic runtime / ReDoS)
                    'regex' => '~(?<before>[^\p{L}]|^)(?<!%0)(?<word>' . $chunkWord . ')(?<after>[^\p{L}@.!?\' ]|$)~ius',
                ];
            }

            if ($useStrPos) {
                foreach ($this->_cache_compact_exploded_words[$word]['split'] as $charTmp) {
                    if (\stripos($str, $charTmp) === false) {
                        continue 2;
                    }
                }
            }

            // We only want to do this when it is followed by a non-word character.
            // And if there are no char at the start of the string.
            //
            // That way valid stuff like "dealer to!" does not become "dealerto".

            $tmp = \preg_replace_callback(
                $this->_cache_compact_exploded_words[$word]['regex'],
                [$this, '_compact_exploded_words_callback'],
                $str
            );
            $str = $tmp ?? $this->_failClosedNeutralize($str);
        }

        return $str;
    }

    /**
     * Compact exploded words.
     *
     * <p>
     * <br />
     * INFO: Callback method for xss_clean() to remove whitespace from things like 'j a v a s c r i p t'.
     * </p>
     *
     * @param string[] $matches
     *
     * @return  string
     */
    private function _compact_exploded_words_callback($matches)
    {
        $word = \preg_replace(
            '/' . $this->_spacing_regex . '/ius',
            '',
            $matches['word']
        );
        if ($word === null) {
            // PCRE failed: fail closed (remove the word)
            $this->_xss_found = true;
            $word = '';
        }

        return $matches['before'] . $word . $matches['after'];
    }

    /**
     * HTML-Entity decode callback.
     *
     * @param string[] $match
     *
     * @return string
     */
    private function _decode_entity($match)
    {
        // init
        $str = $match[0];

        // protect GET variables without XSS in URLs
        $needProtection = true;
        if (
            \strpos($str, '=') !== false
            &&
            $this->_nested_clean_depth < self::MAX_NESTED_CLEAN_DEPTH
        ) {
            // INFO: "(?<![\p{L}...])" -> an attribute name only starts at its first char, otherwise every char of a long
            //       name (or unquoted value) is a new start, that reads the rest of it (quadratic runtime without PCRE-JIT)
            $matchesTmp = $this->_find_quoted_attribute_values($str, $strMasked, $quotedAttributes);

            // The encoded unquoted values are quoted first (the browser reads the same values), if one of them contains
            // something that could end it after the decoding, so that they are cleaned like the other values below,
            // otherwise e.g. a decoded "&#32;" ends the value and the rest of it becomes new attributes of the tag.
            //
            // INFO: that's all but visible ASCII chars (e.g. U+00A0 and U+3000 are replaced by a space), the quotes,
            //       "<" (the start of another tag) and ">", the "=" (the next attribute can be taken for its value),
            //       the "+" of a UTF-7 sequence and the "\" of e.g. "\u0020"
            //
            // INFO: the names are read like the HTML tokenizer does it, otherwise e.g. the "/y=" in the value of
            //       "a&b=x/y=z" is taken for an attribute; a placeholder (it starts with "\xEF") ends a name, because the
            //       "=" behind a quoted value is the start of the next name
            //
            // INFO: not if there is a quoted string in it, e.g. '<area href=d&#97;ta:...#x=\'y\'>' (see below), and not if
            //       the tag has another quoted value (e.g. of the name "a&#9;"): the "=" can be in that value
            //
            // INFO: if PCRE fails here ("false"), nothing is quoted: the next filters check the decoded tag anyway
            if (
                $matchesTmp !== null
                &&
                \preg_match('/=[\t\n\f\r ]*+["\']/', $strMasked) === 0
            ) {
                $needQuotes = false;
                $strQuoted = \preg_replace_callback(
                    '/(?:[\t\n\f\r \/]|' . self::PLACEHOLDER_QUOTED_ATTRIBUTE . ')'
                    . '(=?+(?:[^\t\n\f\r >\/=\xEF]++|(?!' . self::PLACEHOLDER_QUOTED_ATTRIBUTE . ')\xEF)++)[\t\n\f\r ]*+=[\t\n\f\r ]*+\K[^\t\n\f\r >"\'][^\t\n\f\r >]*+/',
                    function ($matches) use (&$needQuotes) {
                        if (
                            \preg_match('/[^!-~]|[&%\\\\]/', $matches[0]) === 0
                            ||
                            \strpbrk($matches[1], '"\'') !== false
                            ||
                            \strpos($matches[0], self::PLACEHOLDER_QUOTED_ATTRIBUTE) !== false
                        ) {
                            return $matches[0];
                        }

                        if ($needQuotes === false) {
                            $value = \str_replace(['&lt;', '&gt;'], '', $matches[0]);
                            $value = $this->_entity_decode($this->_failClosedVendorCall([UTF8::class, 'rawurldecode'], $value));
                            // INFO: if PCRE fails here ("false"), the value is quoted (the browser reads the same value) or
                            //       not (the next filters check the decoded tag)
                            $needQuotes = \preg_match('/[^!-~]/', $matches[0] . $value) !== 0
                                || \preg_match_all('/["\'<>=+\\\\]/', $value) > \preg_match_all('/["\'<>=+\\\\]/', $matches[0]);
                        }

                        return '"' . \str_replace('"', '&quot;', $matches[0]) . '"';
                    },
                    $strMasked
                );

                if ($strQuoted === null) {
                    $matchesTmp = null;
                } elseif ($needQuotes) {
                    $strQuoted = self::_unmask_quoted_attributes($strQuoted, $quotedAttributes, $matchesTmp);
                    if ($strQuoted !== null) {
                        $str = $strQuoted;
                        $matchesTmp = $this->_find_quoted_attribute_values($str, $strMasked, $quotedAttributes);
                    }
                }
            }

            if ($matchesTmp === null) {
                // PCRE failed: fail closed (the attributes behind the failure were not collected, so the whole tag is
                // decoded below, like a tag without quoted attributes)
                $this->_xss_found = true;
            } elseif ($matchesTmp !== []) {
                $needProtection = false;

                // The html entities in the unquoted values of the tag (outside of the quoted attributes) are decoded
                // once, like the browser does it. Otherwise a match in an unquoted value hid every entity of the tag
                // from the next rules, e.g. the encoded "data:" in '<area href=d&#97;ta:...#x=\'y\'>' (a browser reads
                // "#x='y'" as a part of the unquoted value).
                //
                // INFO: an unquoted value ends at whitespace or ">" (so a placeholder can be in it), the names are not
                //       decoded (also not by the browser, e.g. "o&#x6e;click=" is no event handler), the values are not
                //       url-decoded (also not by the browser), and if the decoding returns another number of
                //       placeholders (e.g. from "&#xFDD2;"), then the whole tag is decoded (fail closed)
                if (\strpos($strMasked, '&') !== false) {
                    $strMasked = \preg_replace_callback(
                        '/=[\t\n\f\r ]*+\K[^\t\n\f\r >"\'][^\t\n\f\r >]*+/',
                        function ($matches) {
                            if (\strpos($matches[0], '&') === false) {
                                return $matches[0];
                            }

                            $value = \str_replace(['&lt;', '&gt;'], [self::PLACEHOLDER_LT, self::PLACEHOLDER_GT], $matches[0]);
                            $value = $this->_entity_decode(\html_entity_decode($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));

                            return \str_replace([self::PLACEHOLDER_LT, self::PLACEHOLDER_GT], ['&lt;', '&gt;'], $value);
                        },
                        $strMasked
                    );

                    // PCRE failed: fail closed (the whole tag is decoded)
                    $strUnmasked = $strMasked === null
                        ? null
                        : self::_unmask_quoted_attributes($strMasked, $quotedAttributes, $matchesTmp);
                    if ($strUnmasked === null) {
                        $this->_xss_found = true;

                        $needProtection = true;
                        $matchesTmp = [];
                    } else {
                        $str = $strUnmasked;
                    }
                }

                foreach ($matchesTmp as $attrKey => $attr) {
                    if ($attr !== '') {
                        $urlPartClean = $this->_nested_clean($attr);

                        if ($urlPartClean !== false) {
                            $this->_xss_found = true;

                            // INFO: a URL ("href" / "src", also e.g. "xlink:href") with XSS in it is emptied, like in
                            //       "_js_removal_callback()": what the filters keep of it is still a URL, e.g.
                            //       "javascript&colon;x=1//evil.example" was changed to "//evil.example" (a link to
                            //       another host) and "javascript:alert(1)" to "(1)"; a "?", "&" or "|" in front of the
                            //       name is a parameter of a URL in the text, not an attribute
                            //
                            // INFO: if PCRE fails ("false"), the value is emptied, too (fail closed)
                            if (\preg_match('/^\x00?(?:href|src)\s*=/i', (string) $attrKey) !== 0) {
                                $urlPartClean = $this->_replacement;
                            }

                            $urlPartClean = \str_replace(['&lt;', '&gt;'], [self::PLACEHOLDER_LT, self::PLACEHOLDER_GT], $urlPartClean);
                            $urlPartClean = $this->_failClosedVendorCall([UTF8::class, 'rawurldecode'], $urlPartClean);
                            $urlPartClean = \str_replace([self::PLACEHOLDER_LT, self::PLACEHOLDER_GT], ['&lt;', '&gt;'], $urlPartClean);

                            // INFO: the value is still a value: escape the chars again that were encoded in it, otherwise
                            //       e.g. a decoded "&quot;" ends it and the rest of it becomes new attributes of the tag
                            foreach (['"' => '&quot;', '\'' => '&#039;', '<' => '&lt;', '>' => '&gt;'] as $char => $charEscaped) {
                                if (\strpos($attr, $char) === false) {
                                    $urlPartClean = \str_replace($char, $charEscaped, $urlPartClean);
                                }
                            }

                            $str = \str_ireplace($attr, $urlPartClean, $str);
                        }
                    }
                }
            }
        }

        if ($needProtection) {
            $str = \str_replace(['&lt;', '&gt;'], [self::PLACEHOLDER_LT, self::PLACEHOLDER_GT], $str);
            $str = $this->_entity_decode($this->_failClosedVendorCall([UTF8::class, 'rawurldecode'], $str));
            $str = \str_replace([self::PLACEHOLDER_LT, self::PLACEHOLDER_GT], ['&lt;', '&gt;'], $str);
        }

        return $str;
    }

    /**
     * Clone this instance for a nested "xss_clean()"-call (e.g. for an attribute value).
     *
     * @return self
     */
    private function _clone_for_nested_clean()
    {
        $tmpAntiXss = clone $this;
        ++$tmpAntiXss->_nested_clean_depth;

        return $tmpAntiXss;
    }

    /**
     * Nested "xss_clean()"-call via a clone (e.g. for an attribute value), only once per value and nesting depth.
     *
     * <p>
     * <br />
     * INFO: A value without XSS is not changed, so without the cache every pass of "xss_clean()" / "_do()" cleaned
     *       the same value again, and every pass of that nested call the values in there: the (input-chosen) pass
     *       counts of all nesting levels were multiplied. The key is a hash and a value without XSS is not stored,
     *       so that the cache does not keep a copy of every value (see also "MAX_NESTED_CLEAN_CACHE_SIZE").
     * </p>
     *
     * @param string $str
     *
     * @return false|string <p>The clean value or "false", if no XSS was found.</p>
     */
    private function _nested_clean($str)
    {
        if ($this->_cache_nested_clean === null || $this->_cache_nested_clean_bytes === null) {
            $this->_cache_nested_clean = new \ArrayObject();
            $this->_cache_nested_clean_bytes = new \ArrayObject(['bytes' => 0]);
        }
        $cache = $this->_cache_nested_clean;
        $cacheBytes = $this->_cache_nested_clean_bytes;

        // the result also depends on the depth (see "MAX_NESTED_CLEAN_DEPTH")
        $cacheKey = $this->_nested_clean_depth . \hash('sha256', $str, true);
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $tmpAntiXss = $this->_clone_for_nested_clean();
        $strClean = (string) $tmpAntiXss->xss_clean($str);
        if ($tmpAntiXss->isXssFound() !== true) {
            $strClean = false;
        }

        $bytes = $cacheBytes['bytes'] + 100 + ($strClean === false ? 0 : \strlen($strClean));
        if (
            \count($cache) < self::MAX_NESTED_CLEAN_CACHE_SIZE
            &&
            $bytes <= $this->_cache_nested_clean_max_bytes
        ) {
            $cache[$cacheKey] = $strClean;
            $cacheBytes['bytes'] = $bytes;
        }

        return $strClean;
    }

    /**
     * Decode the html-tags but keep links without XSS.
     *
     * @param string $str
     *
     * @return string
     */
    private function _decode_string($str)
    {
        if (\strpos($str, '<') !== false) {
            $result = '';
            $offset = 0;
            foreach ($this->_find_html_tags($str) as $tag) {
                $result .= \substr($str, $offset, $tag[0] - $offset);
                $result .= $this->_decode_entity([(string) \substr($str, $tag[0], $tag[1] - $tag[0])]);
                $offset = $tag[1];
            }

            if ($offset > 0) {
                return $result . \substr($str, $offset);
            }
        }

        return $this->_failClosedVendorCall([UTF8::class, 'rawurldecode'], $str);
    }

    /**
     * Find html-tags ("<" + letter ... ">", where a ">" inside of quotes does not end the tag).
     *
     * <p>
     * <br />
     * INFO: This replaces the regex '/<\p{L}+(?:[^>"\']|(["\']).*\1)*>/usU', which was exponential on runs
     *       of quotes without a reachable ">" (ReDoS). This scan follows all ways the regex could match at
     *       once (a quote can be closed by any later quote of the same kind) and returns the first ">" that
     *       is reachable outside of quotes. States that a previous scan already visited are remembered in a
     *       bitmap, so that no part of the string is scanned twice in the same state: linear time and linear
     *       memory. The tags are yielded one by one, so that no list of all tags is built.
     *
     * INFO: A scan only stops at a ">", '"' or "'", so the bitmap has one byte per such char (and not per byte of
     *       the string): its index is the number of these chars in front of the offset. The start of a scan never
     *       moves back, so these chars are counted only once ("substr_count()" from the last start on), and
     *       every step of a scan goes to the next such char (index + 1).
     * </p>
     *
     * @param string $str
     *
     * @return \Generator<int, array{0: int, 1: int}>
     *                                                  <p>[start, end) offsets of the tags</p>
     */
    private function _find_html_tags($str)
    {
        // no tag can end after the last ">"
        $lastGt = \strrpos($str, '>');
        if ($lastGt === false) {
            return;
        }

        $length = \strlen($str);

        // bitmap: bit "state" is set for a relevant char ('>', '"' or "'"), if a scan already was there in this state
        $visited = null;

        // cache for the first relevant char after a tag name (no '>', '"' or "'" in [$cacheFrom, $cacheTo)) + its
        // index in the bitmap (-1: not counted yet)
        $cacheFrom = -1;
        $cacheTo = -1;
        $cacheToIndex = -1;

        // the number of relevant chars in [0, $countedTo)
        $countedTo = 0;
        $counted = 0;

        $pos = 0;
        while (($start = \strpos($str, '<', $pos)) !== false && $start < $lastGt) {
            $pos = $start + 1;

            // INFO: only check the next char (max. 4 bytes) and not "$str" with an offset, because with "/u"
            //       PHP validates the whole subject on every call (quadratic runtime)
            //
            // INFO: "$pos" is always valid here, because "$start < $lastGt"
            //
            // INFO: the 1st byte of a UTF-8 char tells its length:
            //         0x00-0x7F  1 byte (ASCII)
            //         0xC0-0xDF  2 bytes, e.g. "é"
            //         0xE0-0xEF  3 bytes, e.g. "€"
            //         0xF0-0xF7  4 bytes, e.g. "😀"
            //       (0x80-0xBF is never a 1st byte. For invalid UTF-8 "preg_match()" returns false and not 0, so
            //       it's still checked as a possible tag start: fail closed)
            $leadByte = \ord($str[$pos]);
            if ($leadByte < 0x80) {
                // ASCII: only "<" + "A"-"Z" (0x41-0x5A) or "a"-"z" (0x61-0x7A) can be the start of a tag here
                $charLength = 1;
                if (!(($leadByte >= 0x41 && $leadByte <= 0x5A) || ($leadByte >= 0x61 && $leadByte <= 0x7A))) {
                    continue;
                }
            } else {
                // non-ASCII: get the whole char and check if it's a letter ("\p{L}", e.g. "<é...>")
                if ($leadByte < 0xE0) {
                    $charLength = 2;
                } elseif ($leadByte < 0xF0) {
                    $charLength = 3;
                } else {
                    $charLength = 4;
                }
                if (\preg_match('/^\p{L}$/u', (string) \substr($str, $pos, $charLength)) === 0) {
                    continue;
                }
            }

            $cursor = $pos + $charLength;
            if ($cursor < $cacheFrom || $cursor > $cacheTo) {
                $cacheFrom = $cursor;
                $cacheTo = $cursor + \strcspn($str, '>"\'', $cursor);
                $cacheToIndex = -1;
            }
            $next = $cacheTo;
            $index = $cacheToIndex;

            // state: is the next relevant char reachable outside of quotes + was a quote of this kind opened
            $reachable = true;
            $openDouble = false;
            $openSingle = false;

            $end = null;
            while ($next < $length) {
                if ($reachable && $openDouble && $openSingle) {
                    // INFO: from this state on, every quote keeps the state "reachable" (both kinds of quotes
                    //       are open, so every quote can close one), so the tag ends at the next ">"
                    $gt = \strpos($str, '>', $next);
                    $end = $gt === false ? null : $gt + 1;

                    break;
                }

                if ($index === -1) {
                    // INFO: "$next" is the first relevant char of this scan ("$cacheTo"), it's never in front of
                    //       "$countedTo" (see above)
                    if ($next > $countedTo) {
                        $counted += \substr_count($str, '>', $countedTo, $next - $countedTo)
                                    + \substr_count($str, '"', $countedTo, $next - $countedTo)
                                    + \substr_count($str, "'", $countedTo, $next - $countedTo);
                        $countedTo = $next;
                    }
                    $index = $counted;
                    $cacheToIndex = $index;
                }

                $stateBit = 1 << (($reachable ? 4 : 0) | ($openDouble ? 2 : 0) | ($openSingle ? 1 : 0));
                if ($visited === null) {
                    $visited = \str_repeat("\0", \substr_count($str, '>') + \substr_count($str, '"') + \substr_count($str, "'"));
                } elseif ((\ord($visited[$index]) & $stateBit) !== 0) {
                    // INFO: a previous scan was here in the same state and did not find the end of a tag
                    //       (a successful scan only visits offsets in front of the next start)
                    break;
                }
                $visited[$index] = \chr(\ord($visited[$index]) | $stateBit);

                $char = $str[$next];
                if ($char === '>') {
                    if ($reachable) {
                        $end = $next + 1;

                        break;
                    }
                } elseif ($char === '"') {
                    // quote: it can close any already opened quote of this kind (".*\1" can be extended to any
                    //        later quote), and it opens a new quote if it's reachable outside of quotes
                    $nextReachable = $openDouble;
                    $openDouble = $openDouble || $reachable;
                    $reachable = $nextReachable;
                } else {
                    $nextReachable = $openSingle;
                    $openSingle = $openSingle || $reachable;
                    $reachable = $nextReachable;
                }

                $next += 1 + \strcspn($str, '>"\'', $next + 1);
                ++$index;
            }

            if ($end === null) {
                continue;
            }

            yield [$start, $end];

            $pos = $end;
        }
    }

    /**
     * @param string $str
     *
     * @return string
     */
    private function _do($str)
    {
        $str = (string) $str;
        if (
            !$str
            ||
            (\is_numeric($str) && ((string) (int) $str === $str || (string) (float) $str === $str))
        ) {
            // no xss found
            if ($this->_xss_found !== true) {
                $this->_xss_found = false;
            }

            return $str;
        }

        // terminate numeric character references without ";" (e.g. "&#x3a" or "&#58"), before the next steps
        // remove or decode the chars after it, otherwise e.g. "&#x3a%0bfetch(1)" would become "&#x3afetch(1)"
        // here (U+3AFE), but "javascript:%0bfetch(1)" in the browser
        //
        // INFO: this must be the first step, because already the removal of invalid UTF-8 bytes below joins the
        //       chars around them: "&#58\xE91" would become "&#581" here (U+0245), but "\xE9" is a letter on a page
        //       in e.g. windows-1252, so it is ":é1" in the browser (the regex works on bytes, not on UTF-8)
        if (\strpos($str, '&#') !== false) {
            $tmp = \preg_replace('/&#(?:[xX][0-9a-fA-F]++|[0-9]++)(?!;)/', '$0;', $str);
            $str = $tmp ?? $this->_failClosedNeutralize($str);
        }

        // remove the BOM from UTF-8 / UTF-16 / UTF-32 strings
        $str = UTF8::remove_bom($str);

        // check an evil tag with a non-ASCII XML namespace prefix as "<x:...>": on XHTML pages nearly every non-ASCII
        // char is allowed in a prefix, but the rules below only know letters and numbers, and the next steps remove
        // some of these chars (e.g. U+200C, U+FFFD) or replace them by a space (e.g. U+1680, U+FFA0), so that e.g.
        // "<x\u{1680}:script>" was checked as "<x :script>", but returned as it is
        //
        // INFO: the regex works on bytes (the string can still contain invalid UTF-8) and a prefix can not contain
        //       "<", so no part of the string is scanned for a prefix more than once; other prefixed tags (e.g.
        //       "<é:p>" or "<é:scripts>") are not changed
        if (\strpos($str, ':') !== false) {
            $tmp = \preg_replace(
                '#<(/?)(?=[a-zA-Z0-9_.-]*+[\x80-\xFF])(?![0-9.-])[a-zA-Z0-9_.\x80-\xFF-]++:(?=(?:' . \implode('|', $this->_evil_html_tags) . ')(?![a-zA-Z0-9_.:\x80-\xFF-]))#',
                '<$1x:',
                $str
            );
            $str = $tmp ?? $this->_failClosedNeutralize($str);
        }

        // replace the diamond question mark (�) and invalid-UTF8 chars
        $str = UTF8::replace_diamond_question_mark($str, '');

        // remove invisible characters (also url-encoded ones like "%00")
        //
        // INFO: also the ones that a removal forms (e.g. "%0%000"), a form feed (whitespace in HTML) becomes a "\n" /
        //       "%0C" a space and a vertical tab a "\t", so that e.g. "<img\fsrc=x\fonerror=foo()>" keeps its attributes
        $str = $this->_failClosedVendorCall(
            static function ($str) {
                return UTF8::remove_invisible_characters($str, true, '', false);
            },
            $str
        );

        // decode UTF-7 characters
        $str = $this->_repack_utf7($str);

        // decode the string
        $str = $this->_decode_string($str);

        // remove the 4-byte chars again (if needed), e.g. "&#128512;" was decoded above
        $str = $this->_strip_4byte_chars($str);

        // backup the string (for later comparison)
        $str_backup = $str;
        
        // process
        do {
            // too many passes (e.g. nested strings, where every pass only removes one layer): fail closed
            if (++$this->_main_loop_passes > self::MAX_MAIN_LOOP_PASSES) {
                $str = $this->_failClosedPlainText($str);

                break;
            }

            // backup the string (for the loop)
            $str_backup_loop = $str;

            // correct words before the browser will do it
            $str = $this->_compact_exploded_javascript($str);
    
            // remove disallowed javascript calls in links, images etc.
            $str = $this->_remove_disallowed_javascript($str);
    
            // remove strings that are never allowed
            $str = $this->_do_callback_outside_of_pre_and_code_tags($str, [$this, '_do_never_allowed']);
    
            // remove all event handler attributes ("on" + any name), also unknown / future events, and the evil
            // attributes (e.g. "style") of every possible start tag
            $str = $this->_remove_event_handler_attributes($str);

            // remove the evil attribute "srcdoc", also outside of html-tags (e.g. '<b>" srcdoc="..."')
            $str = $this->_remove_srcdoc_attributes($str);

            // remove evil attributes such as style, onclick and xmlns
            $str = $this->_remove_evil_attributes($str);
    
            // sanitize naughty JavaScript elements
            $str = $this->_do_callback_outside_of_pre_and_code_tags($str, [$this, '_sanitize_naughty_javascript']);
    
            // sanitize naughty HTML elements
            $str = $this->_sanitize_naughty_html($str);
    
            // final clean up
            //
            // -> This adds a bit of extra precaution in case something got through the above filters.
            $str = $this->_do_callback_outside_of_pre_and_code_tags($str, [$this, '_do_never_allowed_afterwards']);
        } while ($str_backup_loop !== $str);

        // check for xss
        if ($this->_xss_found !== true) {
            $this->_xss_found = !($str_backup === $str);
        }
        
        return $str;
    }

    /**
     * Process the string with the callback, but keep "pre" and "code" blocks (if this option is enabled).
     *
     * A block is only kept, if every browser reads its text as text and if the callback does not change any of the tags
     * (with all attributes) in the block, otherwise it is processed like the rest of the string.
     *
     * @param string   $str
     * @param callable $callback
     *
     * @return string
     */
    private function _do_callback_outside_of_pre_and_code_tags($str, callable $callback)
    {
        static $REGEX_NEXT_PRE_CODE_TAG = null;

        if ($this->_keep_pre_and_code_tag_content !== true) {
            return $callback($str);
        }

        if (
            \stripos($str, '<pre') === false
            &&
            \stripos($str, '<code') === false
        ) {
            return $callback($str);
        }

        if ($REGEX_NEXT_PRE_CODE_TAG === null) {
            // INFO: "\G" and only html that is read in the same way by every browser: everything behind e.g. a tag with
            //       broken quotes can be an attribute value or a tag, so no block behind it is kept
            $attributes = '(?:(?:[ \t\r\n\f]++|(?<=["\']))[^ \t\r\n\f"\'<>/=]++(?:[ \t\r\n\f]*+=[ \t\r\n\f]*+(?:"[^"]*+"|\'[^\']*+\'|[^ \t\r\n\f"\'<>=`]++))?+)*+[ \t\r\n\f]*+/?+>';
            $textOnlyTags = '(?:iframe|noembed|noframes|noscript|script|style|textarea|title|xmp)';
            $REGEX_NEXT_PRE_CODE_TAG = '~\G(?:(?!</?(?:pre|code)[ \t\r\n\f/>])(?:'
                . '[^<]++|<(?![a-z/!?_:\x80-\xFF])' // text
                . '|<!(?:doctype[^<>]*+|--[^<>]*+(?<=--))>' // doctype, comment
                . '|<(?<textOnlyTag>' . $textOnlyTags . ')' . $attributes . '[^<]*+</\k<textOnlyTag>[ \t\r\n\f]*+>' // the browser does not read tags in these tags
                . '|<(?!' . $textOnlyTags . '[ \t\r\n\f/>])[a-z][a-z0-9_:.-]*+' . $attributes // start tag
                . '|</[a-z][a-z0-9_:.-]*+[ \t\r\n\f]*+>' // end tag
                . '))*+(?<tag><(?<tagName>pre|code)' . $attributes . '|</(?<endTagName>pre|code)[ \t\r\n\f]*+>)~i';
        }

        // find all blocks: start => end
        $blocks = [];
        $openTags = [];
        $offset = 0;
        // INFO: if PCRE fails ("false"), no more blocks are kept, so the rest of the string is cleaned (fail closed)
        while (\preg_match($REGEX_NEXT_PRE_CODE_TAG, $str, $matches, \PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset += \strlen($matches[0][0]);

            if (!isset($matches['endTagName'])) {
                $openTags += [\strtolower($matches['tagName'][0]) => $matches['tag'][1]];

                continue;
            }

            $start = $openTags[\strtolower($matches['endTagName'][0])] ?? null;
            if ($start === null) {
                continue;
            }

            // this block also contains all blocks and open tags behind its start
            foreach ($openTags as $tagName => $openTagStart) {
                if ($openTagStart >= $start) {
                    unset($openTags[$tagName]);
                }
            }
            while (\end($blocks) !== false && \key($blocks) > $start) {
                \array_pop($blocks);
            }
            $blocks[$start] = $offset;
        }

        $result = '';
        $offset = 0;
        foreach ($blocks as $start => $end) {
            $block = (string) \substr($str, $start, $end - $start);

            // INFO: also the content of "script" and "style", because the browser does not read it as text
            if (\preg_match_all('~<(?=[a-z])((?:script|style)(?=[ \t\r\n\f/>]))?+(?:[^"\'>]++|"[^"]*+"|\'[^\']*+\')*+>(?(1)[^<]*+)~i', $block, $matches) === false) {
                // PCRE failed: fail closed (this block and the rest of the string are cleaned)
                break;
            }

            $tags = \implode('', $matches[0]);
            if ($tags !== $callback($tags)) {
                continue;
            }

            $result .= $callback((string) \substr($str, $offset, $start - $offset)) . $block;
            $offset = $end;
        }

        return $result . $callback((string) \substr($str, $offset));
    }

    /**
     * @param int    $iterations
     * @param string $context
     *
     * @return void
     */
    private function _guardAgainstNonConvergingLoop(&$iterations, $context)
    {
        ++$iterations;

        if ($iterations > self::MAX_SANITIZATION_PASSES) {
            throw new \RuntimeException(
                'AntiXSS detected a non-converging sanitization loop after '
                . self::MAX_SANITIZATION_PASSES
                . ' passes while running '
                . $context
                . '.'
            );
        }
    }

    /**
     * Regex for a string from "_never_allowed_call_strings" (e.g. "javascript") in not entity-decoded text: every
     * char can also be a numeric character reference (e.g. "&#97;", "&#x61;" or "&#097" for "a") and tabs and
     * newlines (also encoded) can be between the chars, because the browser removes them from a URL.
     *
     * @param string $call
     *
     * @return string
     */
    private function _never_allowed_call_string_encoded_regex($call)
    {
        if (!isset($this->_cache_never_allowed_call_strings_encoded_regex[$call])) {
            // INFO: without PCRE, because the regex is cached: if the split fails, every later call would only find the
            //       plain string (0x80-0xBF is never the first byte of an UTF-8 char)
            $callChars = [];
            foreach (\str_split($call) as $byte) {
                if ($callChars !== [] && (\ord($byte) & 0xC0) === 0x80) {
                    $callChars[\count($callChars) - 1] .= $byte;
                } else {
                    $callChars[] = $byte;
                }
            }

            $chars = [];
            foreach ($callChars as $char) {
                $charRegex = \preg_quote($char, '#');

                // INFO: a URL scheme is ASCII-only, so other chars are only matched as they are
                if (\strlen($char) === 1) {
                    $codePoints = \array_unique([\ord(\strtolower($char)), \ord(\strtoupper($char))]);
                    $charRegex .= '|&\#0*+(?:' . \implode('|', $codePoints) . ')(?:;|(?![0-9]))'
                                  . '|&\#x0*+(?:' . \implode('|', \array_map('dechex', $codePoints)) . ')(?:;|(?![0-9a-f]))';
                }

                $chars[] = '(?:' . $charRegex . ')';
            }

            $this->_cache_never_allowed_call_strings_encoded_regex[$call] = \implode(
                '(?:[\t\n\r]|' . self::ENCODED_URL_WHITESPACE_REGEX . ')*+',
                $chars
            );
        }

        return $this->_cache_never_allowed_call_strings_encoded_regex[$call];
    }

    /**
     * Check if a string is a URL with a scheme from "_never_allowed_call_strings" (e.g. "javascript:" or "vbscript:") for the
     * browser after the application decoded it.
     *
     * First the application decodes the string: replace one of these encoded chars with its ASCII char, as often as possible
     * and in every order (a function can also decode only some of them, e.g. "htmlspecialchars_decode()"):
     * - URL encoding: "%3A" and "%u003A" (nonstandard, only for old code with "unescape()")
     * - html: "&#58;", "&#58", "&#x3A;", "&#x3A", all names of "html_entity_decode()" and "&amp"
     * - NUL bytes: "innerHTML" removes them
     *
     * After that, all control chars and spaces are ignored, no matter where they are: the browser only ignores them in front of
     * a URL, and tabs and newlines in it, but code that compresses the html can remove the others ("javascript :"). A "+" is
     * a space after "urldecode()".
     *
     * All other chars stay as they are, so this does not find a scheme that needs another change of the string, e.g.
     * a string of JavaScript / JSON ("\u003A") or if the application removes other chars (also a no-break space), or if it
     * removes spaces, tabs or newlines before it decodes the string ("java%7\t3cript%3A").
     *
     * If the result is not clear (too long or too many ways to read the string), it is handled as such a URL.
     */
    private function _isEncodedNeverAllowedUrl(string $str): bool
    {
        // INFO: these chars are ignored anyway (see below), so a text behind many spaces or empty lines is not cut off here
        $str = \ltrim($str, "\x00..\x20+");

        $isCut = isset($str[self::MAX_ENCODED_URL_SCHEME_BYTES]);
        $str = (string) \substr($str, 0, self::MAX_ENCODED_URL_SCHEME_BYTES);
        $todo = [$str];
        $done = [$str => true];
        $steps = 0;

        if ($this->_cache_never_allowed_url_schemes === null) {
            $this->_cache_never_allowed_url_schemes = [];
            foreach ($this->_never_allowed_call_strings as $call) {
                // INFO: a "+" is removed from the decoded string (see below), so it is also removed here, e.g. for "web+foo"
                $scheme = \strtolower(\str_replace('+', '', $call)) . ':';
                $this->_cache_never_allowed_url_schemes[$scheme[0]][] = $scheme;
            }
        }
        $schemes = $this->_cache_never_allowed_url_schemes;

        while ($todo !== []) {
            // the browser ignores these chars in front of a URL ("+" is a space after "urldecode()")
            $str = \ltrim((string) \array_pop($todo), "\x00..\x20+");

            // the text in front of the first encoded char does not change anymore
            $offset = \strcspn($str, "%&\x00");
            $start = \preg_replace('#[\x00-\x20+]++#', '', (string) \substr($str, 0, $offset));

            // PCRE failed: fail closed
            if ($start === null) {
                return true;
            }

            // INFO: only the schemes with the same first char are checked, most strings do not start with one of them
            $isStartOfScheme = $start === '';
            foreach ($schemes[\strtolower($start[0] ?? '')] ?? [] as $scheme) {
                if (\strncasecmp($start, $scheme, \strlen($scheme)) === 0) {
                    return true;
                }
                $isStartOfScheme = $isStartOfScheme || \strncasecmp($start, $scheme, \strlen($start)) === 0;
            }
            if (!$isStartOfScheme) {
                continue;
            }
            if ($isCut && $offset === \strlen($str)) {
                return true;
            }

            while (($isFound = \preg_match(self::ENCODED_CHAR_REGEX, $str, $match, 0, $offset)) === 1) {
                if (++$steps > self::MAX_ENCODED_URL_SCHEME_STEPS) {
                    return true;
                }

                $encoded = $match[0];
                $end = $offset + \strlen($encoded);

                if (isset($match[1])) {
                    if ($encoded[0] === '&' && $encoded[1] !== '#') {
                        $char = \html_entity_decode(\rtrim($encoded, ';') . ';', \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
                        // INFO: "&fjlig;" is the only name for two ASCII chars
                        $isAscii = \strlen($char) === 1 || $char === 'fj';
                    } else {
                        // INFO: without "ctype_digit()", "ext-ctype" is not required by this library
                        $number = $encoded[0] === '&' && $encoded[2] !== 'x' && $encoded[2] !== 'X'
                            ? (int) \substr($encoded, 2)
                            : \hexdec(\trim($encoded, "\x00%&#xXuU;"));
                        $isAscii = $number < 128;
                        $char = $isAscii && $number > 0 ? \chr((int) $number) : '';
                    }

                    // this can not be a part of a URL scheme, also not with more digits
                    if (!$isAscii) {
                        break;
                    }

                    $strDecoded = \substr($str, 0, $offset) . $char . \substr($str, $end);
                    if (!isset($done[$strDecoded])) {
                        $done[$strDecoded] = true;
                        $todo[] = $strDecoded;
                    }

                    // only without the ";", the next encoded char can also be a part of this one, e.g. "&#5" in "&#5%38;"
                    if ($encoded[0] !== '&' || \substr($encoded, -1) === ';') {
                        break;
                    }
                }

                // the limit can be inside of this encoded char
                if ($isCut && $end === \strlen($str)) {
                    return true;
                }
                $offset = $end;
            }

            // PCRE failed: fail closed
            if ($isFound === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove never allowed strings.
     *
     * @param string $str
     *
     * @return string
     */
    private function _do_never_allowed($str)
    {
        static $NEVER_ALLOWED_CACHE = [];

        if (!isset($NEVER_ALLOWED_CACHE['keys'])) {
            $NEVER_ALLOWED_CACHE['keys'] = \array_keys($this->_never_allowed_str);
        }

        // INFO: repeat until nothing changes, so that nested strings like "docdocument.cookieument.cookie"
        //       are removed here and not only one layer per (expensive) pass of the main loop in "_do()"
        $iterations = 0;
        do {
            $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
            $strBefore = $str;
            $str = \str_ireplace(
                $NEVER_ALLOWED_CACHE['keys'],
                $this->_never_allowed_str,
                $str
            );
        } while ($strBefore !== $str);

        // ---

        // INFO: text between html-tags is not entity-decoded here, but the browser decodes it e.g. in an attribute
        //       value, so every char of e.g. "javascript:" can be encoded ("j&#97;vascript:", "javascript&colon;")
        //       and encoded tabs and newlines can be between these chars ("java&Tab;script:")
        $hasCharacterReferences = \strpos($str, '&#') !== false
                                  ||
                                  \stripos($str, '&tab;') !== false
                                  ||
                                  \stripos($str, '&newline;') !== false;
        $replaceNeverAllowedCall = [];
        foreach ($this->_never_allowed_call_strings as $call) {
            if ($hasCharacterReferences) {
                $replaceNeverAllowedCall[] = $this->_never_allowed_call_string_encoded_regex($call);
            } elseif (\stripos($str, $call) !== false) {
                $replaceNeverAllowedCall[] = \preg_quote($call, '#'); // e.g. "web+foo"
            }
        }
        if (\count($replaceNeverAllowedCall) > 0) {
            $colon = '(?:\s|' . self::ENCODED_URL_WHITESPACE_REGEX . ')*+' . self::ENCODED_COLON_REGEX;
            $call = '(?&call)'; // INFO: defined only once in the regex, because all encoded names are too long to repeat them
            // INFO: the browser ignores all (also encoded) control chars and spaces in front of a URL
            $scriptUrl = '^(?:\s|' . self::ENCODED_URL_LEADING_CHARS_REGEX . ')*+(?:'
                . ($hasCharacterReferences ? $this->_never_allowed_call_string_encoded_regex('javascript') : 'javascript')
                . ')' . $colon;

            // INFO: this is only about the text that is kept, and no security check: a returned string that starts with a
            //       never allowed URL scheme is always changed and reported at the end of "xss_clean()"
            //
            // A string that starts with "javascript:" is also a URL, and e.g. "javascript: name" is code. So here the
            // words behind it are only text (e.g. "JavaScript: The Good Parts"), if they are no code:
            // - two words in a row are a syntax error, if the first one is no keyword (e.g. "new") and the second one
            //   is not "in" / "instanceof"; the browser removes tabs and newlines from a URL, so they are no space,
            //   and "\p{L}{2}" because of e.g. "x%2520e1": "x%20e1" is a number for the browser
            // - a word and a "'" are also a syntax error (e.g. "What's new"), but in "href='...'" only the word is left
            // - otherwise only one line without "new", and one word alone must not start with a lower case letter
            //   (e.g. "JavaScript: Basics", but not the variable "name")
            // - or only words that do not start with a lower case letter, e.g. "Tips & Tricks"
            $space = '[^\S\t\r\n\x{2028}\x{2029}]';
            $title = '(?:'
                . '(?:\s*+|[\p{L}\p{N}\s.,:!?&+-]*?' . $space . ')'
                . '(?!(?-i:async|await|class|const|delete|do|else|function|in|instanceof|let|new|return|throw|typeof|using|var|void|yield)' . $space . ')'
                . '[\p{L}\p{N}]++' . $space . '++(?!(?-i:in|instanceof)' . $space . ')\p{L}{2}[\p{L}\p{N}]*+(?=' . $space . '|[<.,:!?\']|\s*$)'
                . '|\s*+(?!(?-i:\p{Ll}))[\p{L}\p{N}]++\''
                . '|\s*+(?!(?-i:\p{Ll})[\p{L}\p{N}]*+\s*$)(?:(?!(?-i:new)' . $space . ')[\p{L}\p{N}]++' . $space . '*+)*+\s*$'
                . '|\s(?:' . $space . '*+(?!(?-i:\p{Ll}))[\p{L}\p{N}]++' . $space . '*+[.,:!?&+-]?+)++\s*$'
                . ')';

            // the text behind the ":", but no function call, e.g. " The Good Parts (2nd edition)"
            $char = '[^<>={}()`\\\\]';
            $text = '(?=\s|</)(?:' . $char . '|(?<=\s)\(' . $char . '*+\))*+';

            // Text is no URL, if it is not at the start of an attribute value:
            // - text between tags: there is no "=" between the ">" (or the first letter of the string) and the text,
            //   but "values" (SVG) is a list, so a URL can be anywhere in its value
            // - the value of an attribute that is only shown as text
            // INFO: the atomic groups only check the first call, otherwise every other call would read the same text again
            $keep = $scriptUrl . '(?=' . $title . ')' . $text . '(?=[<>=]|$)';
            if (\preg_match('#values\s*+=#i', $str) === 0) {
                $keep .= '|(?:>|^[^\p{L}\p{N}&<>=]*+(?!' . $call . ')[\p{L}\p{N}])(?>[^<>={}]*?(?<!\p{L})' . $call . ')' . $text . '(?=[<>=]|$)';
            }
            foreach (['"', '\''] as $quote) {
                $keep .= '|(?<=[\s"\'/])(?:alt|aria-label|label|placeholder|summary|title)\s*+=\s*+' . $quote
                    . '(?=[^<>=' . $quote . ']*+' . $quote . ')(?>[^<>={}' . $quote . ']*?(?<!\p{L})' . $call . ')' . \str_replace('[^', '[^' . $quote, $text) . $quote;
            }

            // only words behind the ":" up to the end of the string are also text
            $keepWords = \preg_match('#' . $scriptUrl . '(?!' . $title . ')#iu', $str) === 0 ? '(?!\s[\p{L}\p{N}\s]*$)' : '';

            $tmp = \preg_replace(
                '#(?:' . $keep . ')(*SKIP)(*FAIL)|([^\p{L}]|^)' . $call . $keepWords . '(?:.*?([/\\\;()\'">]|$))'
                . '(?(DEFINE)(?<call>(?:' . \implode('|', $replaceNeverAllowedCall) . ')' . $colon . '))#ius',
                '${1}' . $this->_replacement_quoted . '$2',
                $str
            );
            $str = $tmp ?? $this->_failClosedNeutralize($str);
        }

        // ---

        foreach ($this->_cache_never_allowed_regex_replacements as $regex => $replacement) {
            $tmp = \preg_replace(
                '#' . $regex . '#iUus',
                $replacement,
                $str
            );
            $str = $tmp ?? $this->_failClosedNeutralize($str);
        }

        foreach ($this->_cache_never_allowed_regexes as $regex) {
            $tmp = \preg_replace(
                '#' . $regex . '#ius',
                $this->_replacement_quoted,
                $str
            );
            $str = $tmp ?? $this->_failClosedNeutralize($str);
        }

        return $str;
    }

    /**
     * @return array
     *
     * @phpstan-return array<string, list<string>>
     */
    private function _get_never_allowed_on_events_afterwards_chunks()
    {
        if ($this->_cache_never_allowed_on_events_afterwards_chunks !== null) {
            return $this->_cache_never_allowed_on_events_afterwards_chunks;
        }

        // init
        $array = [];
        $regexNames = [];

        foreach ($this->_never_allowed_on_events_afterwards as $event) {
            $array[\substr($event, 0, 3)][] = $event;
        }

        foreach ($array as $eventNameBeginning => $events) {
            // INFO: longest names first, so that e.g. "onLoadEnd" is not matched as "onLoad" + "End"
            \usort(
                $events,
                static function ($a, $b) {
                    return \strlen($b) <=> \strlen($a);
                }
            );

            // INFO: the lookahead is only a quick check (for ASCII names), so that not all names of all chunks
            //       are tried at every position
            $regexNames[] = (\preg_match('/^[a-z]{3}$/i', (string) $eventNameBeginning) === 1 ? '(?=' . $eventNameBeginning . ')' : '')
                            . '(?:' . \implode('|', $events) . ')';
        }

        // INFO: only the "before"-part and the event name are matched here, the "after"-part is checked
        //       in "_remove_never_allowed_on_events_afterwards()" without regex-backtracking
        //
        // INFO: one regex for the names of all chunks, because a name is often only removed after the removal
        //       of a following name from another chunk (e.g. "onclick onerror="), and per chunk that would be
        //       only one name per (expensive) pass of the main loop in "_do()"
        //
        // INFO: "\G" (= the end of the previous match) also matches a name directly behind the last letter of
        //       another name (e.g. the second one in "onclickonclick>"), which has no letter in front of it
        //       anymore, if the name in front of it is removed
        $this->_cache_never_allowed_on_events_afterwards_regex =
            '(?<before>[^\p{L}@.!?>-]|^|\G(?<=\p{L}))(?<name>' . \implode('|', $regexNames) . ')';

        $this->_cache_never_allowed_on_events_afterwards_chunks = $array;

        return $this->_cache_never_allowed_on_events_afterwards_chunks;
    }

    /**
     * Remove all event names (e.g. "onclick") that are followed by something that makes them usable as
     * an event handler ("(...)", "=", a ">" in the same tag or the end of the string).
     *
     * <p>
     * <br />
     * INFO: "In the same tag" means: the next "<" or ">" behind the name is a ">". Before, any later ">" in the
     *       string was enough, so that also a name in the text in front of another tag was removed (e.g. the
     *       second "onend" in "<p>onend</p> onend <p>x</p>"). Without an "=" behind it, such a name can not get
     *       a value in a tag, because a "<" there starts the next attribute name.
     * </p>
     *
     * <p>
     * <br />
     * INFO: This replaces a regex like "onclick(.*?>|=|$|...)", which removed only one name per ">" and per
     *       pass (so that e.g. 2000 names needed 2000 passes) and which was quadratic as a lookahead. Here the
     *       names are processed from the end of the string to the start, and the "after"-part of each name
     *       is checked against the text that follows it *after* the removal of the following names. So the
     *       result is the same as running the old regex until nothing changes, but in one linear pass.
     * </p>
     *
     * @param string $str
     * @param string $regexNames <p>regex for the "before"-part + event names</p>
     *
     * @return string
     */
    private function _remove_never_allowed_on_events_afterwards($str, $regexNames)
    {
        // INFO: "\x01" and "\x02" are used as markers below (control chars, already removed in "_do()")
        if (\strpos($str, "\x01") !== false || \strpos($str, "\x02") !== false) {
            $str = \str_replace(["\x01", "\x02"], '', $str);
        }

        // INFO: mark the event names via "preg_replace()" instead of "preg_match_all()", because the
        //       match-arrays of "preg_match_all()" need ~150x the memory of the input
        $count = 0;
        $marked = \preg_replace(
            '#' . $regexNames . '#ius',
            '${1}' . "\x01" . '${2}' . "\x02",
            $str,
            -1,
            $count
        );
        if ($marked === null) {
            return $this->_failClosedNeutralize($str);
        }
        if ($count === 0) {
            return $str;
        }

        // offsets of all names ("\x01" and "\x02"), packed into a string (8 bytes per name)
        $offsets = '';
        $offset = 0;
        while (($nameStart = \strpos($marked, "\x01", $offset)) !== false) {
            $nameEnd = (int) \strpos($marked, "\x02", $nameStart);
            $offsets .= \pack('NN', $nameStart, $nameEnd);
            $offset = $nameEnd + 1;
        }
        $count = (int) (\strlen($offsets) / 8);

        $length = \strlen($marked);
        $lastClosingParenthesis = \strrpos($marked, ')');

        // summary of the (already cleaned) text after the current event name
        $tail = $this->_events_tail_summary_empty();

        // one byte per name: "1" -> remove it
        $remove = \str_repeat('0', $count);

        // is a name still matched, if the name directly in front of it was replaced (see the "before"-part)?
        $replacementAllowsNameBehind = $this->_replacement === ''
            ||
            \preg_match('#[^\p{L}@.!?>-]$#u', $this->_replacement) !== 0;

        // the first "<" or ">" after the current event name ("" for none): only a name in a tag ("onclick ... >",
        // the next angle bracket is ">") can be an attribute, not a name in the text ("onclick <p>" or "</p> onclick <p>")
        $nextAngleBracket = '';

        $gapEnd = $length;
        for ($i = $count - 1; $i >= 0; --$i) {
            /** @var int[] $name */
            $name = \unpack('Nstart/Nend', \substr($offsets, $i * 8, 8));
            // offsets of the event name (without the markers)
            $nameStart = $name['start'] + 1;
            $nameEnd = $name['end'];

            $gap = (string) \substr($marked, $nameEnd + 1, $gapEnd - $nameEnd - 1);

            $angleBracketPosition = \strcspn($gap, '<>');
            if ($angleBracketPosition < \strlen($gap)) {
                $nextAngleBracket = $gap[$angleBracketPosition];
            }
            $isInTag = $nextAngleBracket === '>';

            $tailAfterName = $this->_events_tail_summary_compose($gap, $tail);

            // INFO: a name directly behind another name (e.g. "onclickonclick>") is only matched after the
            //       removal of the name in front of it, and that one is only removed because of a later ">"
            //       (the text after it starts with a letter), so that both of them are removed here and not
            //       only one name per call
            $isBehindName = $name['start'] > 0 && $marked[$name['start'] - 1] === "\x02";

            $isEvent = $isBehindName ? (
                $replacementAllowsNameBehind && $isInTag
            ) : (
                // "onclick ... >"
                $isInTag
                ||
                // "onclick(...)"
                (
                    $gap !== ''
                    &&
                    $gap[0] === '('
                    &&
                    $lastClosingParenthesis !== false
                    &&
                    $lastClosingParenthesis > $nameEnd
                )
                ||
                // "onclick=", "onclick&equals;", "onclick [foo] =", "onclick" at the end
                $tailAfterName['a']
                ||
                $tailAfterName['b']
                ||
                $tailAfterName['c']
            );

            // summary of the text starting at this event name (after cleaning) for the previous name
            if ($isEvent) {
                $remove[$i] = '1';
                $tail = $this->_replacement === ''
                    ? $tailAfterName
                    : $this->_events_tail_summary_compose($this->_replacement, $tailAfterName);
            } else {
                $tail = $this->_events_tail_summary_compose(
                    (string) \substr($marked, $nameStart, $nameEnd - $nameStart),
                    $tailAfterName
                );
            }

            $gapEnd = $name['start'];
        }

        // build the result (without the markers)
        $result = '';
        $offset = 0;
        for ($i = 0; $i < $count; ++$i) {
            /** @var int[] $name */
            $name = \unpack('Nstart/Nend', \substr($offsets, $i * 8, 8));

            $result .= \substr($marked, $offset, $name['start'] - $offset);
            if ($remove[$i] === '1') {
                $result .= $this->_replacement;
            } else {
                $result .= \substr($marked, $name['start'] + 1, $name['end'] - $name['start'] - 1);
            }
            $offset = $name['end'] + 1;
        }

        return $result . \substr($marked, $offset);
    }

    /**
     * @return array{a: bool, b: bool, bin: bool, c: bool, pre: string}
     */
    private function _events_tail_summary_empty()
    {
        return [
            'a'   => false,
            'b'   => false,
            'bin' => false,
            'c'   => true,
            'pre' => '',
        ];
    }

    /**
     * Summary of "$prefix . <text summarized by $tail>", without building that (maybe long) text.
     *
     * <p>
     * <br />
     * a   -> starts with "[^\p{L}]*?(?:=|&equals;)"<br />
     * b   -> starts with "(?:\s|\[[^\]]*\])*(?:=|&equals;)"<br />
     * bin -> like "b", but starting inside of "[...]"<br />
     * c   -> only whitespace<br />
     * pre -> the first bytes (to detect "&equals;" across the border)
     * </p>
     *
     * @param string $prefix
     * @param array{a: bool, b: bool, bin: bool, c: bool, pre: string} $tail
     *
     * @return array{a: bool, b: bool, bin: bool, c: bool, pre: string}
     */
    private function _events_tail_summary_compose($prefix, array $tail)
    {
        if ($prefix === '') {
            return $tail;
        }

        $prefixLength = \strlen($prefix);
        $str = $prefix . $tail['pre'];

        // a: "[^\p{L}]*?(?:=|&equals;)"
        // (invalid UTF-8 etc.: be strict)
        $matchA = \preg_match('/^(?>[^\p{L}=&]++|&(?!equals;))*+/iu', $str, $matchesA);
        $pos = $matchA === 1 ? \strlen($matchesA[0]) : 0;
        if ($matchA === false) {
            // PCRE failed: fail closed (remove the name)
            $a = true;
        } elseif ($pos >= $prefixLength) {
            $a = $tail['a'];
        } else {
            $a = $str[$pos] === '=' || $str[$pos] === '&';
        }

        // b: "(?:\s|\[[^\]]*\])*(?:=|&equals;)" (outside and inside of "[...]")
        $b = $this->_events_tail_scan_b($prefix, false, $tail);
        $bin = $this->_events_tail_scan_b($prefix, true, $tail);

        // c: only whitespace
        $c = $tail['c'] && \preg_match('/^\s*$/u', $prefix) !== 0;

        // the first chars (not bytes, so that we never cut an UTF-8 char)
        $pre = \preg_match('/^.{0,16}/us', $str, $matchesPre) === 1 ? $matchesPre[0] : '';

        return [
            'a'   => $a,
            'b'   => $b,
            'bin' => $bin,
            'c'   => $c,
            'pre' => $pre,
        ];
    }

    /**
     * @param string $prefix
     * @param bool   $inside
     * @param array{a: bool, b: bool, bin: bool, c: bool, pre: string} $tail
     *
     * @return bool
     */
    private function _events_tail_scan_b($prefix, $inside, array $tail)
    {
        $length = \strlen($prefix);
        $str = $prefix . $tail['pre'];

        for ($i = 0; $i < $length; ++$i) {
            $char = $str[$i];

            if ($inside) {
                if ($char === ']') {
                    $inside = false;
                }

                continue;
            }

            if ($char === '[') {
                $inside = true;

                continue;
            }

            if ($char === '=') {
                return true;
            }

            if ($char === '&') {
                return \stripos($str, '&equals;', $i) === $i;
            }

            if (\strpos(" \t\n\r\f\v", $char) !== false) {
                continue;
            }

            // INFO: non-ASCII whitespace (e.g. a non-breaking space) is already normalized in "_do()"
            return false;
        }

        return $inside ? $tail['bin'] : $tail['b'];
    }

    /**
     * Remove never allowed string, afterwards.
     *
     * <p>
     * <br />
     * INFO: clean-up also some string, if there is no html-tag
     * </p>
     *
     * @param string $str
     *
     * @return  string
     */
    private function _do_never_allowed_afterwards($str)
    {
        if (\stripos($str, 'on') !== false) {
            foreach ($this->_get_never_allowed_on_events_afterwards_chunks() as $eventNameBeginning => $events) {
                if (\stripos($str, (string) $eventNameBeginning) === false) {
                    continue;
                }

                foreach ($events as $event) {
                    if (\stripos($str, $event) === false) {
                        continue;
                    }

                    // INFO: the names of all chunks are removed at once, the chunks are only the quick check
                    $iterations = 0;
                    do {
                        $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
                        $strBefore = $str;

                        $str = $this->_remove_never_allowed_on_events_afterwards(
                            $str,
                            $this->_cache_never_allowed_on_events_afterwards_regex
                        );
                    } while ($strBefore !== $str);

                    break 2;
                }
            }
        }

        $str = (string) \str_ireplace(
            $this->_never_allowed_str_afterwards,
            $this->_replacement,
            $str
        );

        // also remove all other spellings of the encoded tags from "_never_allowed_str_afterwards" (e.g.
        // "&lt;script&gt;"), that a browser would decode into the same tag (e.g. in a "srcdoc"-attribute):
        // "&lt;script &gt;", "&lt;script/x&gt;", "&#60;script>", "&LTscript\t>", ...
        if (\strpos($str, '&') !== false) {
            $tagNames = [];
            foreach ($this->_never_allowed_str_afterwards as $neverAllowedStr) {
                $matchTagName = \preg_match('#^&lt;/?([a-z][a-z\d-]*+)&gt;$#i', $neverAllowedStr, $matchesTagName);
                if ($matchTagName === false) {
                    return $this->_failClosedNeutralize($str);
                }
                if ($matchTagName === 1) {
                    // INFO: a browser also decodes a numeric character reference for every single char of the
                    //       tag name (e.g. "&lt;scr&#105;pt&gt;", "&lt;&#x53;cript&gt;"), so the plain name is
                    //       only needed in the string, if there is no "&#"
                    $tagName = \strtolower($matchesTagName[1]);
                    if (
                        \stripos($str, $tagName) !== false
                        ||
                        \strpos($str, '&#') !== false
                    ) {
                        $tagNameRegex = '';
                        foreach (\str_split($tagName) as $char) {
                            $charCode = \ord($char);
                            $charCodes = $char >= 'a' && $char <= 'z' ? [$charCode, $charCode - 32] : [$charCode];

                            // the references end at the first char that is not a digit of the number
                            $tagNameRegex .= '(?:' . \preg_quote($char, '#')
                                             . '|&\#0*+(?:' . \implode('|', $charCodes) . ')(?!\d);?'
                                             . '|&\#x0*+(?:' . \implode('|', \array_map('dechex', $charCodes)) . ')(?![\da-f]);?)';
                        }
                        $tagNames[$tagName] = $tagNameRegex;
                    }
                }
            }

            if ($tagNames !== []) {
                $tmp = \preg_replace(
                    '#(?:&lt;?|&\#0*+60;?|&\#x0*+3c;?)(?:/|&sol;|&\#0*+47;?|&\#x0*+2f;?)?(?:' . \implode('|', $tagNames) . ')(?=[\s/>]|&(?:gt;?|sol;|tab;|newline;|\#0*+(?:62|47|9|10|12|13|32);?|\#x0*+(?:3e|2f|9|a|c|d|20);?))#i',
                    $this->_replacement_quoted,
                    $str
                );
                $str = $tmp ?? $this->_failClosedNeutralize($str);
            }
        }

        return $str;
    }

    /**
     * Entity-decoding.
     *
     * @param string $str
     *
     * @return string
     */
    private function _entity_decode($str)
    {
        static $HTML_ENTITIES_CACHE;

        $flags = ENT_QUOTES | ENT_HTML5 | ENT_DISALLOWED | ENT_SUBSTITUTE;

        // decode-again, for e.g. HHVM or miss configured applications ...
        //
        // INFO: only references with ";" are replaced below, so only these are collected: a name without ";" (e.g.
        //       "&amp ") was searched as "&amp;" in the whole string, and "str_ireplace()" then decoded one layer of
        //       e.g. "&aMp;aMp;aMp;" per call, so one (expensive) pass of the loop in "xss_clean()" per layer
        //
        // INFO: the names are matched one by one via "preg_match()" instead of "preg_match_all()", because the
        //       match-arrays of "preg_match_all()" need ~40x the memory of the input
        $regexEntity = '/&[A-Za-z]{2,};/';
        $entityMatch = \strpos($str, '&') !== false
            ? \preg_match($regexEntity, $str, $matches, \PREG_OFFSET_CAPTURE)
            : 0;
        if ($entityMatch === false) {
            return $this->_failClosedNeutralize($str);
        }
        if ($entityMatch === 1) {
            if ($HTML_ENTITIES_CACHE === null) {
                // links:
                // - http://dev.w3.org/html5/html-author/charref
                // - http://www.w3schools.com/charsets/ref_html_entities_n.asp
                $entitiesSecurity = [
                    '&#x00000;'          => '',
                    '&#0;'               => '',
                    '&#x00001;'          => '',
                    '&#1;'               => '',
                    '&nvgt;'             => '',
                    '&#61253;'           => '',
                    '&#x0EF45;'          => '',
                    '&shy;'              => '',
                    '&#x000AD;'          => '',
                    '&#173;'             => '',
                    '&colon;'            => ':',
                    '&#x0003A;'          => ':',
                    '&#58;'              => ':',
                    '&lpar;'             => '(',
                    '&#x00028;'          => '(',
                    '&#40;'              => '(',
                    '&rpar;'             => ')',
                    '&#x00029;'          => ')',
                    '&#41;'              => ')',
                    '&quest;'            => '?',
                    '&#x0003F;'          => '?',
                    '&#63;'              => '?',
                    '&sol;'              => '/',
                    '&#x0002F;'          => '/',
                    '&#47;'              => '/',
                    '&apos;'             => '\'',
                    '&#x00027;'          => '\'',
                    '&#039;'             => '\'',
                    '&#39;'              => '\'',
                    '&#x27;'             => '\'',
                    '&bsol;'             => '\'',
                    '&#x0005C;'          => '\\',
                    '&#92;'              => '\\',
                    '&comma;'            => ',',
                    '&#x0002C;'          => ',',
                    '&#44;'              => ',',
                    '&period;'           => '.',
                    '&#x0002E;'          => '.',
                    '&quot;'             => '"',
                    '&QUOT;'             => '"',
                    '&#x00022;'          => '"',
                    '&#34;'              => '"',
                    '&grave;'            => '`',
                    '&DiacriticalGrave;' => '`',
                    '&#x00060;'          => '`',
                    '&#96;'              => '`',
                    '&#46;'              => '.',
                    '&equals;'           => '=',
                    '&#x0003D;'          => '=',
                    '&#61;'              => '=',
                    '&newline;'          => "\n",
                    '&#x0000A;'          => "\n",
                    '&#10;'              => "\n",
                    '&tab;'              => "\t",
                    '&#x00009;'          => "\t",
                    '&#9;'               => "\t",
                ];

                $HTML_ENTITIES_CACHE = \array_merge(
                    $entitiesSecurity,
                    \array_flip(\get_html_translation_table(HTML_ENTITIES, $flags)),
                    \array_flip(self::_get_data('entities_fallback'))
                );
            }

            // INFO: only the known names are kept (each of them once), so these arrays are limited by the number
            //       of known entities and not by the input
            $search = [];
            $replace = [];
            do {
                $match = $matches[0][0];
                if (isset($HTML_ENTITIES_CACHE[$match])) {
                    $search[$match] = $match;
                    $replace[$match] = $HTML_ENTITIES_CACHE[$match];
                }

                $offset = $matches[0][1] + \strlen($matches[0][0]);
                $entityMatch = \preg_match($regexEntity, $str, $matches, \PREG_OFFSET_CAPTURE, $offset);
            } while ($entityMatch === 1);
            if ($entityMatch === false) {
                return $this->_failClosedNeutralize($str);
            }

            if (\count($replace) > 0) {
                $str = \str_ireplace($search, $replace, $str);
            }
        }

        return $str;
    }

    /**
     * Filters tag attributes for consistency and safety.
     *
     * @param string $str
     *
     * @return string
     */
    private function _filter_attributes($str)
    {
        if ($str === '') {
            return '';
        }

        if (\strpos($str, '=') !== false) {
            // INFO: The attributes are kept as they are, if every attribute of the tag is harmless, e.g.
            //       '<img src=a.png width=96>', '<a href="/a.pdf" download>' or '<a href="/a" >':
            //
            //       - a simple name, that is no event handler; and no "id" or "name" without quotes, because they can
            //         replace the properties of the document ("DOM clobbering")
            //       - an unquoted value without whitespace, quotes, control chars, brackets, backslashes and ";", that has a
            //         ":" only in "http(s)://", "mailto:" and "tel:", and a "=" or "&" only in the query string of a URL
            //
            //       Otherwise only the quoted attributes are kept, see below.
            //
            // INFO: the parts are possessive (linear runtime)
            $ws = '[\t\n\f\r ]';
            $end = '(?![^\t\n\f\r ])';
            $char = '[\p{L}\p{N}_.,~\/@+\-]|%[\da-f]{2}';
            if (
                \preg_match(
                    '/^(?:' . $ws . '*+(?<![^\t\n\f\r ])(?!on)(?-i:[a-zA-Z][a-zA-Z\d_\-]*+)(?:'
                    . $ws . '*+=' . $ws . '*+(?:"[^"<>]*+"|\'[^\'<>]*+\')' . $end . '|'
                    . '(?<![\t\n\f\r ]id|^id|[\t\n\f\r ]name|^name)(?:' . $ws . '*+=' . $ws . '*+(?=[^\t\n\f\r ])'
                    . '(?:https?:\/\/|mailto:|tel:)?+(?:' . $char . ')*+'
                    . '(?:[?\#](?:' . $char . '|[?=\#]|&(?:amp;)?+(?=[a-z][a-z\d_\-]*+=))*+)?+' . $end . ')?+'
                    . '))++' . $ws . '*+\/?$/Diu',
                    $str
                ) === 1
            ) {
                return $str;
            }

            // INFO: "(?<!\s)" + "(?<![\p{L}...])" -> see "_decode_entity()", the same for the whitespace before the name
            //
            // INFO: the value is read possessive (no ".*?"), otherwise PCRE fails for a value with more chars than
            //       "pcre.backtrack_limit" (1 million by default)
            $matchesTmp = $this->_find_quoted_attributes('(?<!\s)\s*(?<![\p{L}\d_\-\[\]])[\p{L}\d_\-\[\]]++[)$]?+\s*=\s*(?:"[^"\x01]*+"|\'[^\'\x01]*+\'|\\\"[^"]*+(?<=\\\)")', $str);
            if ($matchesTmp === null) {
                // PCRE failed: fail closed (remove all attributes of the tag)
                $this->_xss_found = true;

                return '';
            }
            $out = \implode('', $matchesTmp);
        } else {
            $out = $str;
        }

        return $out;
    }

    /**
     * Find the quoted attribute values of a html-tag in one pass over the string (see "_find_quoted_attributes()").
     *
     * <p>
     * <br />
     * INFO: Only the values are kept, not the whole attributes, so that a long value is not held twice (once in the
     *       attribute and once as the value) while it's cleaned (see "FuzzTest::testRandomInputsNeedLinearMemory()").
     *       The key of a short value is the whole attribute (like in "_find_quoted_attributes()"), the key of a
     *       long value is "\0" + the attribute in front of the value + the hash of the value: in both cases a
     *       repeated attribute is returned once, and the key starts like the attribute (after the "\0"), see
     *       "_quoted_attribute_from_key()".
     * </p>
     *
     * @param string        $str
     * @param string|null   $strMasked        <p>Returns the string, with "PLACEHOLDER_QUOTED_ATTRIBUTE" for every
     *                                        found attribute.</p>
     * @param string[]|null $quotedAttributes <p>Returns the key of every found attribute, in order.</p>
     *
     * @return string[]|null
     *                       <p>The values by key (see above), or null if PCRE failed.</p>
     *
     * @phpstan-param-out string $strMasked
     * @phpstan-param-out list<string> $quotedAttributes
     *
     * @phpstan-return array<string, string>|null
     */
    private function _find_quoted_attribute_values($str, &$strMasked = null, &$quotedAttributes = null)
    {
        // INFO: see "_find_quoted_attributes()"
        static $REGEX_NO_QUOTED_VALUE_LEFT = '\G[^"\']*+(?:"[^"\']*+\'?+|\'[^"\']*+"?+)?+[^"\']*+\z(*COMMIT)(*FAIL)';

        // INFO: "(?<![\p{L}...])" -> see "_decode_entity()"; "[)$]" -> names of template languages, e.g. "(name)", "name$"
        //
        // INFO: the value ends at the first quote of its kind; all parts are read possessive (no ".*?"), otherwise
        //       PCRE fails for a value with more chars than "pcre.backtrack_limit"
        static $REGEX_ATTRIBUTE = '(?<head>[?|&]?(?<![\p{L}\d_\-\[\]])[\p{L}\d_\-\[\]]++[)$]?+\s*+=\s*+(?<quote>["\']))(?<value>(?(?<=")[^"\x01]*+|[^\'\x01]*+))\k<quote>';

        $matchesTmp = [];
        $quotedAttributes = [];
        $result = \preg_replace_callback(
            '#' . $REGEX_NO_QUOTED_VALUE_LEFT . '|' . $REGEX_ATTRIBUTE . '#u',
            static function ($matches) use (&$matchesTmp, &$quotedAttributes) {
                $value = $matches['value'];
                if (\strlen($value) <= 64) {
                    $key = $matches[0];
                } else {
                    $key = "\0" . $matches['head'] . \hash('sha256', $value, true);
                }
                $matchesTmp[$key] = $value;
                $quotedAttributes[] = $key;

                return self::PLACEHOLDER_QUOTED_ATTRIBUTE;
            },
            $str
        );
        if ($result === null) {
            // PCRE failed: the caller fails closed ("null" must not be taken for "no more attributes")
            $strMasked = $str;
            $quotedAttributes = [];

            return null;
        }
        $strMasked = $result;

        return $matchesTmp;
    }

    /**
     * The whole attribute for a key of "_find_quoted_attribute_values()".
     *
     * @param string $key
     * @param string $value
     *
     * @return string
     */
    private static function _quoted_attribute_from_key($key, $value)
    {
        if ($key === '' || $key[0] !== "\0") {
            return $key;
        }

        // "\0" + the attribute in front of the value (it ends with the quote) + the hash of the value (32 bytes)
        $head = (string) \substr($key, 1, -32);

        return $head . $value . \substr($head, -1);
    }

    /**
     * Put the quoted attributes back into the string from "_find_quoted_attribute_values()".
     *
     * @param string                $strMasked
     * @param string[]              $quotedAttributes <p>The key of every attribute, in order.</p>
     * @param array<string, string> $values           <p>The values by key.</p>
     *
     * @return string|null
     *                     <p>null, if the string has another number of placeholders</p>
     */
    private static function _unmask_quoted_attributes($strMasked, array $quotedAttributes, array $values)
    {
        $parts = \explode(self::PLACEHOLDER_QUOTED_ATTRIBUTE, $strMasked);
        if (\count($parts) !== \count($quotedAttributes) + 1) {
            return null;
        }

        $str = $parts[0];
        foreach ($quotedAttributes as $i => $quotedAttribute) {
            $str .= self::_quoted_attribute_from_key($quotedAttribute, $values[$quotedAttribute]) . $parts[$i + 1];
        }

        return $str;
    }

    /**
     * Find the quoted attributes of a html-tag in one pass over the string.
     *
     * <p>
     * <br />
     * INFO: This replaces a loop that removed every found attribute from the string via "str_replace()" and
     *       searched again from the start ("preg_match()" + "substr_count()"), so that the whole tag was
     *       scanned for every attribute (quadratic runtime for a tag with many different attributes).
     * </p>
     *
     * @param string $regex <p>The regex for one attribute, without delimiters.</p>
     * @param string $str
     *
     * @return string[]|null
     *                       <p>The found attributes (the whole match) by match, so that a repeated attribute is
     *                       returned once, or null if PCRE failed.</p>
     *
     * @phpstan-return array<string, string>|null
     */
    private function _find_quoted_attributes($regex, $str)
    {
        // INFO: like the old loop, the search ends behind an attribute ("\G") if fewer than two '"' and fewer
        //       than two "'" are left ("(*COMMIT)(*FAIL)": no match, also not from a later start): no quoted
        //       value can follow, so the attribute regex is not tried on every char of the rest (e.g. on a
        //       long text behind the last attribute, see "tests/fixtures/image.html")
        static $REGEX_NO_QUOTED_VALUE_LEFT = '\G[^"\']*+(?:"[^"\']*+\'?+|\'[^"\']*+"?+)?+[^"\']*+\z(*COMMIT)(*FAIL)';

        // INFO: only one string per attribute is kept, the match-arrays need ~50x the memory of the input
        $matchesTmp = [];
        $result = \preg_replace_callback(
            '#' . $REGEX_NO_QUOTED_VALUE_LEFT . '|' . $regex . '#u',
            static function ($matches) use (&$matchesTmp) {
                $matchesTmp[$matches[0]] = $matches[0];

                return '';
            },
            $str
        );
        if ($result === null) {
            // PCRE failed: the caller fails closed ("null" must not be taken for "no more attributes")
            return null;
        }

        return $matchesTmp;
    }

    /**
     * get data from "/data/*.php"
     *
     * @param string $file
     *
     * @return string[]
     *
     * @phpstan-return array<string, string>
     */
    private static function _get_data($file)
    {
        return include __DIR__ . '/data/' . $file . '.php';
    }

    /**
     * initialize "$this->_never_allowed_str"
     *
     * @return void
     */
    private function _initNeverAllowedStr()
    {
        $this->_never_allowed_str = [
            'document.cookie'   => $this->_replacement,
            '(document).cookie' => $this->_replacement,
            'document.write'    => $this->_replacement,
            '(document).write'  => $this->_replacement,
            '.parentNode'       => $this->_replacement,
            '.innerHTML'        => $this->_replacement,
            '.appendChild'      => $this->_replacement,
            '-moz-binding'      => $this->_replacement,
            '<?'                => '&lt;?',
            '?>'                => '?&gt;',
            '<![CDATA['         => '&lt;![CDATA[',
            '<!ENTITY'          => '&lt;!ENTITY',
            '<!DOCTYPE'         => '&lt;!DOCTYPE',
            '<!ATTLIST'         => '&lt;!ATTLIST',
        ];
    }

    /**
     * initialize "$this->_never_allowed_regex"
     *
     * @return void
     */
    private function _initNeverAllowedRegex()
    {
        $this->_never_allowed_regex = $this->_getDefaultNeverAllowedRegex($this->_replacement);

        $this->_rebuildNeverAllowedRegexCache();
    }

    /**
     * @return array<string, string>
     */
    private function _getDefaultNeverAllowedRegex(string $replacement): array
    {
        return [
            // default javascript
            '(\(?:?document\)?|\(?:?window\)?(?:\.document)?)\.(?:location|on\w*)' => $replacement,
            // data-attribute + base64
            //
            // INFO: browsers remove tabs and newlines in URLs, so "da\tta:" is "data:" and "image/s\nvg" is "image/svg"
            //
            // INFO: the key is the name of the rule (for "removeNeverAllowedRegex()"), the regex that is used is in
            //       "NEVER_ALLOWED_REGEX_IMPLEMENTATIONS"
            self::NEVER_ALLOWED_REGEX_DATA_BASE64 => $replacement,
            // old IE, old Netscape
            'expres(?:\\\\|\s)*sion\s*(?:\(|&\#40;)' => $replacement,
            // src="js"
            //
            //
            // INFO: the key is the name of the rule (for "removeNeverAllowedRegex()"), the regexes that are used are
            //       in "NEVER_ALLOWED_REGEX_IMPLEMENTATIONS"
            self::NEVER_ALLOWED_REGEX_SRC_JS => $replacement,
            // comments
            '<!--(.*)-->' => '&lt;!--$1--&gt;',
            '<!--'        => '&lt;!--',
        ];
    }

    /**
     * @return void
     */
    private function _rebuildNeverAllowedRegexCache()
    {
        // init
        $regexCombined = [[]];
        $regexReplacements = [];
        $regexWithVerbs = [];
        // INFO: only the built-in rules (with the replacement of this instance) use the faster regexes, a rule
        //       that was added with the same regex and another replacement (e.g. with "$1") is used as it is
        $neverAllowedRegex = [];
        foreach ($this->_never_allowed_regex as $regex => $replacement) {
            $regexImplementations = $replacement === $this->_replacement
                ? (self::NEVER_ALLOWED_REGEX_IMPLEMENTATIONS[$regex] ?? [$regex])
                : [$regex];
            foreach ($regexImplementations as $regexImplementation) {
                $neverAllowedRegex[] = [$regexImplementation, $replacement];
            }
        }

        foreach ($neverAllowedRegex as [$regex, $replacement]) {
            if ($replacement === $this->_replacement) {
                if (\strpos((string) $regex, '(*') !== false) {
                    // INFO: a start-of-pattern directive (e.g. "(*UCP)") is only valid at the start of a pattern, and
                    //       a backtracking verb (e.g. "(*COMMIT)") would also end the search for the other regexes
                    $regexWithVerbs[] = (string) $regex;
                } elseif (\preg_match('~\\\\[1-9g]|\(\?(?:P>|\(|R|&|[+-]?\d)~', (string) $regex) !== 0) {
                    // INFO: a back reference (e.g. "\1"), a condition or a recursion depends on the numbers of all
                    //       groups, so it would use a group of another regex. The order of the regexes is kept: the
                    //       first one wins, if e.g. "foobar" and "(f)oo\1?" match.
                    $regexCombined[] = [$regex];
                    $regexCombined[] = [];
                } else {
                    $regexCombined[\count($regexCombined) - 1][] = $regex;
                }

                continue;
            }

            // INFO: without a "-->" behind the first "<!--" there is none behind the later ones either, so
            //       "(*COMMIT)" ends the search there, instead of scanning from every "<!--" to the end of the
            //       string (quadratic without the PCRE JIT). The key stays as it is, because it is the name of
            //       the rule for "removeNeverAllowedRegex()".
            if ($regex === '<!--(.*)-->') {
                $regex = '<!--(*COMMIT)(.*)-->';
            }

            $regexReplacements[$regex] = $replacement;
        }

        $this->_cache_never_allowed_regex_replacements = $regexReplacements;
        $this->_cache_never_allowed_regexes = [];
        foreach (\array_filter($regexCombined) as $regexes) {
            // INFO: every regex in its own group, so that e.g. an inline option like "(?-i)" in a custom regex
            //       does not change the following (built-in) regexes, and "(?J)" allows the same group name in more
            //       than one regex
            $this->_cache_never_allowed_regexes[] = '(?J)(?:' . \implode(')|(?:', $regexes) . ')';
        }
        foreach ($regexWithVerbs as $regex) {
            $this->_cache_never_allowed_regexes[] = $regex;
        }
    }

    /**
     * @return void
     */
    private function _resetNeverAllowedOnEventsAfterwardsCache()
    {
        // reset
        $this->_cache_never_allowed_on_events_afterwards_chunks = null;
        $this->_cache_never_allowed_on_events_afterwards_regex = '';
    }

    /**
     * @return void
     */
    private function _rebuildEvilAttributesQuickChecksCache()
    {
        // init
        $quickChecks = [];
        $canShortCircuit = true;
        $eventQuickChecks = [];
        $allEventsStartWithOn = true;

        foreach ($this->_evil_attributes_regex as $attribute) {
            if (\preg_match('/^[\p{L}\d:_-]+$/u', $attribute) !== 1) {
                $canShortCircuit = false;

                break;
            }

            $quickChecks[] = $attribute;
        }

        foreach ($this->_never_allowed_on_events_afterwards as $event) {
            if (\stripos($event, 'on') !== 0) {
                $allEventsStartWithOn = false;
            }

            $eventQuickChecks[] = (string) \substr($event, 0, \min(3, \strlen($event)));
        }

        if ($canShortCircuit) {
            $quickChecks[] = 'on';
            if ($eventQuickChecks !== [] && !$allEventsStartWithOn) {
                $quickChecks = \array_merge($quickChecks, $eventQuickChecks);
            }
        }

        $this->_cache_can_short_circuit_evil_attributes = $canShortCircuit;
        $this->_cache_evil_attributes_quick_checks = \array_values(\array_unique($quickChecks));

        // INFO: without PCRE, so that the names are also known if PCRE fails
        $this->_cache_evil_attributes_names = [];
        foreach ($this->_evil_attributes_regex as $attribute) {
            $attribute = \strtolower($attribute);
            if (
                $attribute !== ''
                &&
                \strspn($attribute, 'abcdefghijklmnopqrstuvwxyz0123456789:_-') === \strlen($attribute)
            ) {
                $this->_cache_evil_attributes_names[$attribute] = true;
            }
        }
    }

    /**
     * Callback method for xss_clean() to sanitize links.
     *
     * <p>
     * <br />
     * INFO: This limits the PCRE backtracks, making it more performance friendly
     * and prevents PREG_BACKTRACK_LIMIT_ERROR from being triggered in
     * PHP 5.2+ on link-heavy strings.
     * </p>
     *
     * @param string[] $match
     *
     * @return string
     */
    private function _js_link_removal_callback($match)
    {
        return $this->_js_removal_callback($match, 'href');
    }

    /**
     * Check whether an href/src value is URL-like enough to skip JS callback stripping.
     *
     * @param string $value  The extracted attribute value
     *
     * @return bool True for URL-like values that should bypass callback filtering, false otherwise
     */
    private function _isValidUrlForCallbackBypass($value)
    {
        $value = \str_replace(' ', '%20', $value);

        if (\filter_var($value, \FILTER_VALIDATE_URL) !== false) {
            return true;
        }

        if (
            \stripos($value, 'script') !== false
            ||
            \strpos($value, ':') !== false
        ) {
            return false;
        }

        return \strpbrk($value, '/?#') !== false;
    }

    /**
     * Callback method for xss_clean() to sanitize tags.
     *
     * <p>
     * <br />
     * INFO: This limits the PCRE backtracks, making it more performance friendly
     * and prevents PREG_BACKTRACK_LIMIT_ERROR from being triggered in
     * PHP 5.2+ on image tag heavy strings.
     * </p>
     *
     * @param string[]  $match
     * @param string $search
     *
     * @return string
     */
    private function _js_removal_callback($match, $search)
    {
        if (!$match[0]) {
            return '';
        }

        // INFO: the result only depends on the tag (and on the settings), so a tag that was already checked and
        //       not changed in this or in the previous pass of the loop in "_remove_disallowed_javascript()" is not
        //       checked again: otherwise every pass repeats the nested "xss_clean()"-calls below for all tags
        //
        // INFO: "$match[1]" can contain ">" (in a quoted value, see "_js_removal_tag_regex()"), so its length is a
        //       part of the key, too
        $cacheKey = $search . \strlen($match[1]) . ':' . $match[1] . $match[0];
        if (isset($this->_cache_js_removal_unchanged_tags[$cacheKey])) {
            $this->_cache_js_removal_unchanged_tags[$cacheKey] = true;

            return (string) $match[0];
        }

        // The quoted values of the other attributes are only text here, otherwise e.g. a "href=" or "data:" in a "title"
        // is taken for a part of the link and quotes are added or removed in the middle of the tag. So they are replaced
        // by placeholders in this method.
        //
        // INFO: the regex reads the attributes like the HTML tokenizer (so a real "$search" is never a part of another
        //       value), and it stops at a quote without an end. A value with a "<" or ">" is not replaced: it can be the
        //       start of the real tag, if the browser does not see a tag at this "<a", e.g. '<p title=\'<a x="\'><a ...'
        //
        // INFO: "(*SKIP)" -> a name without a value is read only once, otherwise every char of it is a new start
        //       (quadratic runtime without PCRE-JIT)
        //
        // INFO: A "data:"-URL in the "$search"-attribute is removed here, like the browser reads it: every char can be
        //       encoded (e.g. "data&colon;"), and control chars and spaces in front of a URL are ignored. The checks
        //       below only know "data:" as it is, and they take the first text that looks like the attribute, e.g. in
        //       '<a title="> href=\'/\'" href="...">'.
        $attributes = $match[1];
        $otherValues = [];
        $dataUrlRegex = '#^(?:\s|' . self::ENCODED_URL_LEADING_CHARS_REGEX . ')*+'
                        . $this->_never_allowed_call_string_encoded_regex('data')
                        . '(?:[\t\n\r]|' . self::ENCODED_URL_WHITESPACE_REGEX . ')*+' . self::ENCODED_COLON_REGEX . '#iu';
        if (
            $attributes !== ''
            &&
            \strpbrk((string) \strstr($match[0], $attributes, true), '="\'') === false
        ) {
            $attributesMasked = \preg_replace_callback(
                '/(=[^\t\n\f\r \/>=]*+|[^\t\n\f\r \/>=]++)'
                . '(?:[\t\n\f\r ]*+=[\t\n\f\r ]*+(?:("[^"]*+"|\'[^\']*+\')|[^\t\n\f\r >"\'][^\t\n\f\r >]*+|["\'].*+)|(*SKIP)(*FAIL))/s',
                function ($matches) use ($search, $dataUrlRegex, &$otherValues) {
                    if (!isset($matches[2])) {
                        return $matches[0];
                    }

                    $value = (string) \substr($matches[2], 1, -1);
                    if (\strcasecmp($matches[1], $search) === 0) {
                        if (
                            \preg_match($dataUrlRegex, $value) === 0
                            ||
                            (
                                $search === 'src'
                                &&
                                // INFO: the browser removes tabs and newlines from a URL
                                $this->_is_base64_image(\str_replace(["\t", "\n", "\r"], '', \html_entity_decode($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8')))
                            )
                        ) {
                            return $matches[0];
                        }

                        $this->_xss_found = true;

                        return \substr($matches[0], 0, -\strlen($matches[2])) . '"' . $this->_replacement . '"';
                    }

                    if (\strpbrk($value, '<>') !== false) {
                        return $matches[0];
                    }

                    // INFO: the same placeholder for the same value, so that a repeated attribute is still found
                    $otherValues[$value] = $otherValues[$value] ?? \count($otherValues);

                    return \substr($matches[0], 0, 1 - \strlen($matches[2]))
                        . self::PLACEHOLDER_QUOTED_ATTRIBUTE . $otherValues[$value] . self::PLACEHOLDER_QUOTED_ATTRIBUTE
                        . $matches[2][0];
                },
                \str_replace(self::PLACEHOLDER_QUOTED_ATTRIBUTE, '', $attributes)
            );
            if ($attributesMasked === null) {
                // PCRE failed: fail closed (remove all attributes of the tag)
                $this->_xss_found = true;
                $attributesMasked = '';
            }
            $attributes = $attributesMasked;
        }

        $replacer = $this->_filter_attributes($attributes);

        // filter for "$search"-attributes
        //
        // INFO: behind everything that can be in front of an attribute for the HTML tokenizer, e.g. also in a new line, but
        //       not at the end of another name, e.g. "data-href"
        $searchRegex = '(?<![^\t\n\f\r "\'\/])' . \preg_quote($search, '#');
        if (\preg_match('#' . $searchRegex . '[\t\n\f\r ]*+=#iu', $attributes) !== 0) {
            // 1: whitespace before "=", 2: whitespace after "=", 3: quote wrapper, 4: attribute value
            $pattern = '#' . $searchRegex . '([\t\n\f\r ]*)=([\t\n\f\r ]*)([\'"])(.*)(?:\3)#isU';
            $matchInner = [];
            $foundSomethingBad = false;
            $isValidAttributeUrl = false;
            $matchInnerResult = \preg_match($pattern, $attributes, $matchInner);
            if ($matchInnerResult === false) {
                // PCRE failed: fail closed (remove the attribute)
                $foundSomethingBad = true;
                $this->_xss_found = true;
                $replacer = $this->_failClosedRemoveAttributesByName($replacer, [$search]);
            } elseif ($matchInnerResult === 1) {
                $isValidAttributeUrl = $this->_isValidUrlForCallbackBypass($matchInner[4]);
                $needProtection = !$isValidAttributeUrl;

                if ($needProtection) {
                    if ($this->_nested_clean_depth >= self::MAX_NESTED_CLEAN_DEPTH) {
                        // too deeply nested for another clean: fail closed
                        $nestedXssFound = true;
                    } else {
                        $nestedXssFound = $this->_nested_clean((string) $matchInner[0]) !== false;
                    }

                    if ($nestedXssFound) {
                        $foundSomethingBad = true;
                        $this->_xss_found = true;

                        $tmp = \preg_replace(
                            $pattern,
                            $search . '${1}=${2}"' . $this->_replacement_quoted . '"',
                            $replacer
                        );
                        $replacer = $tmp ?? $this->_failClosedRemoveAttributesByName($replacer, [$search]);
                    }
                }
            }

            $shouldFilterJsCallbacks = !$foundSomethingBad && !$isValidAttributeUrl;

            if ($shouldFilterJsCallbacks) {
                // filter for javascript
                $patternTmp = '';
                foreach ($this->_never_allowed_call_strings as $callTmp) {
                    if (\stripos($match[0], $callTmp) !== false) {
                        $patternTmp .= \preg_quote($callTmp, '#') . ':|';
                    }
                }
                $patternTmp = '(?:' . $patternTmp . \implode('|', $this->_never_allowed_js_callback_regex) . ')';
                // INFO: a quoted value is replaced as a whole, otherwise the rest of it becomes new attributes
                //
                // INFO: "(*COMMIT)" limits the search to the first "$search=" without quotes: ".*" reaches everything
                //       behind it, so a later "$search=" can not match if this one does not, but without the PCRE-JIT
                //       every one of them did scan the rest of the tag again (quadratic runtime)
                $pattern = '#' . $searchRegex . '[\t\n\f\r ]*+=[\t\n\f\r ]*+(?:'
                    . '"[^"]*?' . $patternTmp . '[^"]*+(?:"|$)|'
                    . '\'[^\']*?' . $patternTmp . '[^\']*+(?:\'|$)|'
                    . '(?!["\'])(*COMMIT).*' . $patternTmp . ')#ius';
                $matchInner = [];
                $matchInnerResult = \preg_match($pattern, $attributes, $matchInner);
                if ($matchInnerResult !== 0) {
                    $tmp = $matchInnerResult === 1
                        ? \preg_replace(
                            $pattern,
                            $search . '="' . $this->_replacement_quoted . '"',
                            $replacer
                        )
                        : null;
                    if ($tmp === null) {
                        // PCRE failed: fail closed (remove the attribute)
                        $this->_xss_found = true;
                        $tmp = $this->_failClosedRemoveAttributesByName($replacer, [$search]);
                    }
                    $replacer = $tmp;
                }
            }
        }
        
        if (
            \substr($match[0], -3) === ' />'
            &&
            \substr($match[1], -2) === ' /'
            &&
            \substr($replacer, -2) !== ' /'
        ) {
            $replacer .= ' /';
        } elseif (
            \substr($match[0], -2) === '/>'
            &&
            \substr($match[1], -1) === '/'
            &&
            \substr($replacer, -1) !== '/'
        ) {
            $replacer .= '/';
        }
        
        
        if ($otherValues !== []) {
            $otherValues = \array_flip($otherValues);
            $replacer = \preg_replace_callback(
                '/' . self::PLACEHOLDER_QUOTED_ATTRIBUTE . '(\d++)' . self::PLACEHOLDER_QUOTED_ATTRIBUTE . '/',
                static function ($matches) use ($otherValues) {
                    return (string) $otherValues[(int) $matches[1]];
                },
                $replacer
            );
            if ($replacer === null) {
                // PCRE failed: fail closed (remove all attributes of the tag)
                $this->_xss_found = true;
                $replacer = '';
            }
        }

        $result = \str_ireplace($match[1], $replacer, (string) $match[0]);

        if ($this->_cache_js_removal_unchanged_tags !== null && $result === $match[0]) {
            $this->_cache_js_removal_unchanged_tags[$cacheKey] = true;
        }

        return $result;
    }

    /**
     * Callback method for xss_clean() to sanitize image tags.
     *
     * <p>
     * <br />
     * INFO: This limits the PCRE backtracks, making it more performance friendly
     * and prevents PREG_BACKTRACK_LIMIT_ERROR from being triggered in
     * PHP 5.2+ on image tag heavy strings.
     * </p>
     *
     * @param string[] $match
     *
     * @return string
     */
    private function _js_src_removal_callback(array $match)
    {
        return $this->_js_removal_callback($match, 'src');
    }

    /**
     * ASCII-only "is alphanumeric" check for a single byte, deliberately not using
     * "ctype_alnum()": "ext-ctype" is not declared in "composer.json" and is not
     * guaranteed to be enabled on every PHP build.
     *
     * @param string $byte exactly one byte
     *
     * @return bool
     */
    private function _isAsciiAlnumByte($byte)
    {
        return ($byte >= 'a' && $byte <= 'z')
            ||
            ($byte >= 'A' && $byte <= 'Z')
            ||
            ($byte >= '0' && $byte <= '9');
    }

    /**
     * Last-resort, backtracking-free removal of "<$tagName ...>" used only when the
     * normal regex-based removal above could not run at all (e.g. because
     * "pcre.backtrack_limit" was exhausted, which an attacker can trigger
     * deliberately with a pathological payload to try to bypass sanitization).
     *
     * <p>
     * <br />
     * We must never fall back to returning the untouched, still-dangerous input in
     * that case ("fail open"); instead every occurrence of the tag is destroyed
     * with the configured replacement ("fail closed"). This only uses "strpos()" and
     * plain byte comparisons, so it cannot itself be driven into catastrophic backtracking.
     * </p>
     *
     * @param string $str
     * @param string $tagName tag name without "<", e.g. "a", "img", "script"
     *
     * @return string
     */
    private function _failClosedRemoveTag($str, $tagName)
    {
        $needle = '<' . $tagName;
        $length = \strlen($str);
        $result = '';
        $offset = 0;

        while ($offset < $length && ($pos = \stripos($str, $needle, $offset)) !== false) {
            $afterName = $pos + \strlen($needle);
            $nextByte = $afterName < $length ? $str[$afterName] : '';

            if ($nextByte !== '' && $this->_isAsciiAlnumByte($nextByte)) {
                // e.g. "<audioplayer" is not "<audio"; keep scanning past the false positive
                $result .= \substr($str, $offset, $afterName - $offset);
                $offset = $afterName;

                continue;
            }

            $result .= \substr($str, $offset, $pos - $offset);

            $closePos = \strpos($str, '>', $afterName);
            if ($closePos === false) {
                // unterminated tag: drop the remainder rather than risk leaving it intact
                return $result . $this->_replacement;
            }

            $result .= $this->_replacement;
            $offset = $closePos + 1;
        }

        return $result . \substr($str, $offset);
    }

    /**
     * The terminal fail-closed fallback, if a sanitizing step could not run, because PCRE failed (e.g.
     * "pcre.backtrack_limit" exhausted, also with "pcre.jit" disabled). It does not use PCRE.
     *
     * <p>
     * <br />
     * Security invariant of the result (also if it's used in an attribute value):
     * - no "<", ">", '"', "'" -> no tag, no attribute, no attribute break-out
     * - no ":" -> no URL scheme (e.g. "javascript:"), also no encoded one: character references are decoded first
     *   and every remaining "&" is encoded, so e.g. "&#58;", "&#x3a", "&colon;" can not become a ":" in the browser
     * - no control chars, which could hide e.g. a "javascript:" from other filters
     * - no "+" -> no UTF-7 shift sequence (e.g. "+ADw-script+AD4-"), if the page is decoded as UTF-7
     *
     * It's lossy on purpose (only used, if a step could not run at all) and idempotent (encode(decode(result)) is the
     * result), so the cleaning loops still converge. It reports the input as XSS.
     *
     * INFO: PCRE can fail in every regex call of this class: "preg_replace()" and "preg_replace_callback()" return null
     *       then, "preg_match()" and "preg_match_all()" return false. This must never be taken for "nothing found":
     *       - null: check it ("?? $this->_failClosedNeutralize($str)" or an own strict result + "_xss_found"), never
     *         cast it to a string or go on with the unchecked string
     *       - false: compare with "=== 0" or "=== 1", so that a failure ends in the strict branch
     *       (see "PcreFailureTest::testEveryRegexCanFail()")
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _failClosedNeutralize($str)
    {
        $this->_xss_found = true;

        $str = \html_entity_decode($str, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $remove = [':', '+'];
        foreach (\array_merge(\range(0, 8), [11, 12], \range(14, 31), [127]) as $byte) {
            $remove[] = \chr($byte);
        }
        $str = \str_replace($remove, '', $str);

        // INFO: the character references were decoded above, and maybe no filter runs on the result anymore
        $str = $this->_strip_4byte_chars($str);

        // INFO: "double_encode" -> also every "&" of a not decoded reference (e.g. "&#58" without ";") is encoded
        $str = \htmlspecialchars($str, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML401, 'UTF-8', true);

        return $str;
    }

    /**
     * Remove all 4-byte chars, if this option is enabled, see "setStripe4byteChars()". It does not use PCRE.
     *
     * <p>
     * <br />
     * INFO: The first byte of a 4-byte char is removed together with all continuation bytes behind it, so that the
     *       removal can not form a new 4-byte char, also if the string is not valid UTF-8. Without a continuation byte
     *       it is no 4-byte char and it is kept (e.g. "\xF1" is a "ñ" in ISO-8859-1).
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _strip_4byte_chars($str)
    {
        static $CONTINUATION_BYTES = null;

        if (!$this->_stripe_4byte_chars) {
            return $str;
        }

        if ($CONTINUATION_BYTES === null) {
            $CONTINUATION_BYTES = \implode('', \array_map('chr', \range(0x80, 0xBF)));
        }

        $firstBytes = "\xF0\xF1\xF2\xF3\xF4";
        $result = '';
        $pos = 0;
        $length = \strlen($str);
        while ($pos < $length) {
            $textLength = \strcspn($str, $firstBytes, $pos);
            $firstBytesLength = \strspn($str, $firstBytes, $pos + $textLength);
            $continuationLength = \strspn($str, $CONTINUATION_BYTES, $pos + $textLength + $firstBytesLength);

            $result .= \substr($str, $pos, $textLength + ($continuationLength === 0 ? $firstBytesLength : 0));
            $pos += $textLength + $firstBytesLength + $continuationLength;
        }

        return $result;
    }

    /**
     * The fail-closed fallback, if a string is still not clean after "MAX_MAIN_LOOP_PASSES" passes of the main loop
     * in "_do()": only plain text is kept. It does not use PCRE.
     *
     * <p>
     * <br />
     * INFO: "_failClosedNeutralize()" alone is not enough here, because no filter runs on its result anymore: it
     *       decodes character references and removes e.g. ":", so that "on:click=" would be returned as "onclick="
     *       (an event handler in an unquoted attribute value) and "<scr:ipt>" as "&lt;script&gt;" (a tag again in
     *       e.g. a "srcdoc"-attribute). So the chars it encodes are removed here and "=" too: the result has no "<",
     *       ">", '"', "'", "&", "=", ":", "+" and no control chars, also not as character reference.
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _failClosedPlainText($str)
    {
        // INFO: every "&" in the neutralized string is the start of one of these character references
        return \str_replace(
            ['&lt;', '&gt;', '&quot;', '&#039;', '&amp;', '='],
            '',
            $this->_failClosedNeutralize($str)
        );
    }

    /**
     * Call a "portable-utf8" method, that uses PCRE internally, and fail closed, if PCRE failed in there.
     *
     * <p>
     * <br />
     * INFO: If PCRE fails in there (e.g. "pcre.backtrack_limit"), these methods return their input unchanged and
     *       "preg_last_error()" reports the failure; the input is then neutralized (it was not cleaned or decoded).
     * </p>
     *
     * @param callable $call <p>callable(string): string</p>
     * @param string   $str
     *
     * @return string
     */
    private function _failClosedVendorCall(callable $call, $str)
    {
        // reset "preg_last_error()" (only a successful PCRE call does that, its result is not needed)
        $resetLastError = \preg_match('/^/', '');
        unset($resetLastError);

        $result = (string) $call($str);

        if (\preg_last_error() !== \PREG_NO_ERROR) {
            return $this->_failClosedNeutralize($str);
        }

        return $result;
    }

    /**
     * The result of a sanitizing "preg_replace()" / "preg_replace_callback()", or the fail-closed fallback, if PCRE
     * failed ("null"), see "_failClosedNeutralize()".
     *
     * @param string|null $result
     * @param string      $str    <p>the input of the failed step</p>
     *
     * @return string
     */
    private function _failClosedOnNull($result, $str)
    {
        return $result ?? $this->_failClosedNeutralize($str);
    }

    /**
     * Last-resort, backtracking-free removal of dangerous attributes by name, used
     * only when the regex-based "_remove_evil_attributes()" could not run at all
     * (see "_failClosedRemoveTag()" for why we must not fail open in that case).
     *
     * @param string   $str
     * @param string[] $attrNames literal attribute names to strip, e.g. "onclick", "style"
     *
     * @return string
     */
    private function _failClosedRemoveAttributesByName($str, array $attrNames)
    {
        foreach ($attrNames as $attrName) {
            if ($attrName === '' || \stripos($str, $attrName) === false) {
                continue;
            }

            // INFO: "stripos()" converts the whole string to lowercase for every call (quadratic runtime)
            $strLower = \strtolower($str);
            $attrName = \strtolower($attrName);

            $length = \strlen($str);
            $needleLen = \strlen($attrName);
            $result = '';
            $offset = 0;

            while ($offset < $length && ($pos = \strpos($strLower, $attrName, $offset)) !== false) {
                $result .= \substr($str, $offset, $pos - $offset);
                $cursor = $pos + $needleLen;

                while ($cursor < $length && \strpos(" \t\r\n", $str[$cursor]) !== false) {
                    ++$cursor;
                }

                $consumedValue = false;
                if ($cursor < $length && $str[$cursor] === '=') {
                    ++$cursor;
                    while ($cursor < $length && \strpos(" \t\r\n", $str[$cursor]) !== false) {
                        ++$cursor;
                    }

                    $quote = $cursor < $length ? $str[$cursor] : '';
                    if ($quote === '"' || $quote === "'") {
                        $endQuote = \strpos($str, $quote, $cursor + 1);
                        if ($endQuote !== false) {
                            $result .= $this->_replacement;
                            $offset = $endQuote + 1;
                            $consumedValue = true;
                        }
                    }
                }

                if (!$consumedValue) {
                    // no safely-bounded quoted value found right after the name:
                    // still neutralize the bare name so it cannot act as an executable attribute
                    $result .= $this->_replacement;
                    $offset = $pos + $needleLen;
                }
            }

            $str = $result . \substr($str, $offset);
        }

        return $str;
    }

    /**
     * Check for a base64 encoded image ("data:image/...base64...,") in the attributes of an "<img>"-tag.
     *
     * <p>
     * <br />
     * INFO: This was a regex with adjacent unbounded quantifiers (".*" + "[^\1]*", where "\1" in a
     *       double-quoted PHP string is the byte 0x01), which was quadratic on many "data:image/" without a
     *       comma (ReDoS). The first "data:image/" has the most text after it, so it's enough to check that one.
     * </p>
     *
     * @param string $str
     *
     * @return bool
     */
    private function _is_base64_image($str)
    {
        if (\strpos($str, 'base64') === false) {
            return false;
        }

        if (\preg_match('/data\s*+:\s*+image\s*+\//iu', $str, $matches, \PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        $base64Pos = \strpos($str, 'base64', (int) $matches[0][1] + \strlen($matches[0][0]));
        if ($base64Pos === false) {
            return false;
        }

        return \strpos($str, ',', $base64Pos + 6) !== false;
    }

    /**
     * The regex for a start tag in "_remove_disallowed_javascript()"; group 1 are the attributes.
     *
     * <p>
     * <br />
     * INFO: The attributes are read with the states of the HTML tokenizer (WHATWG HTML, "Tokenization": tag name,
     *       before / after attribute name, attribute name, before attribute value, attribute value and self-closing
     *       start tag state), so that a ">" in a quoted attribute value does not end the tag. Before, the tag ended
     *       at the first ">", so that e.g. '<img src="a.png" alt="a > b">' was cut to '<img src="a.png" > b">' and
     *       reported as XSS ("_filter_attributes()" only keeps the quoted attributes of the part in front of it).
     *
     *       A quote only starts a value directly behind the "=" (+ whitespace); elsewhere it is a char of the
     *       attribute name or of an unquoted value, like for the browser (e.g. '<a title=x"y>z">' ends at the first
     *       ">"). So the match never ends behind the ">" that ends the tag for the browser.
     *
     *       Runtime: every part is possessive and every char is matched by one part only, so a match is linear and
     *       it always ends at the ">" (or at the end of the string).
     * </p>
     *
     * @param string $tagName <p>The tag name (a regex), e.g. "img".</p>
     * @param string $tail    <p>The regex behind the attributes, e.g. "(?:>|$)".</p>
     *
     * @return string
     */
    private static function _js_removal_tag_regex($tagName, $tail)
    {
        // INFO: "\v" is no whitespace for the HTML tokenizer (it is a char of the name or of the value)
        $ws = '\t\n\f\r ';
        $attribute = '[^' . $ws . '/>][^' . $ws . '/>=]*+'
                     . '(?:[' . $ws . ']*+=[' . $ws . ']*+(?:"[^"]*+(?:"|\z)|\'[^\']*+(?:\'|\z)|[^' . $ws . '>]*+))?+';

        // INFO: "(?=[^\p{L}@>])" + the rest of the tag name -> like the old "[^\p{L}@>]+" in front of the attributes
        return '#<' . $tagName . '(?=[^\p{L}@>])[^' . $ws . '/>]*+[' . $ws . '/]*+'
               . '((?:' . $attribute . '(?:[' . $ws . '/]*+' . $attribute . ')*+)?+[' . $ws . '/]*?)'
               . $tail . '#iu';
    }

    /**
     * Remove disallowed Javascript in links or img tags
     *
     * <p>
     * <br />
     * We used to do some version comparisons and use of stripos(),
     * but it is dog slow compared to these simplified non-capturing
     * preg_match(), especially if the pattern exists in the string
     * </p>
     *
     * <p>
     * <br />
     * Note: It was reported that not only space characters, but all in
     * the following pattern can be parsed as separators between a tag name
     * and its attributes: [\d\s"\'`;,\/\=\(\x00\x0B\x09\x0C]
     * ... however, UTF8::clean() above already strips the
     * hex-encoded ones, so we'll skip them below.
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _remove_disallowed_javascript($str)
    {
        // INFO: every pass of the loop runs the callbacks for all tags of the string, also if the pass before only
        //       changed a single tag. So the tags that the callbacks did not change are kept for the next pass: only
        //       for the next one, so that the memory usage stays linear, and not in the first pass, so that it costs
        //       nothing for a string without something to remove
        $this->_cache_js_removal_unchanged_tags = null;

        $iterations = 0;
        do {
            $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
            $original = $str;

            if (\stripos($str, '<a') !== false) {
                $strTmp = \preg_replace_callback(
                    self::_js_removal_tag_regex('a', '(?:>|$)'),
                    [$this, '_js_link_removal_callback'],
                    $str
                );
                if ($strTmp === null) {
                    $strTmp = \preg_replace_callback(
                        '#<a[^\p{L}@>]+([^>]*)(?:>|$)#iu',
                        [$this, '_js_link_removal_callback'],
                        $str
                    );
                }
                $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'a');
            }

            if (\stripos($str, '<img') !== false) {
                $strTmp = \preg_replace_callback(
                    self::_js_removal_tag_regex('img', '(?:\s?/?>|$)'),
                    function ($matches) {
                        if ($this->_is_base64_image($matches[1])) {
                            return $matches[0];
                        }

                        return $this->_js_src_removal_callback($matches);
                    },
                    $str
                );
                if ($strTmp === null) {
                    $strTmp = \preg_replace_callback(
                        '#<img[^\p{L}@>]+([^>]*)(?:\s?/?>|$)#iu',
                        function ($matches) {
                            if ($this->_is_base64_image($matches[1])) {
                                return $matches[0];
                            }

                            return $this->_js_src_removal_callback($matches);
                        },
                        $str
                    );
                }
                $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'img');
            }

            if (\stripos($str, '<audio') !== false) {
                $strTmp = \preg_replace_callback(
                    self::_js_removal_tag_regex('audio', '(?:\s?/?>|$)'),
                    [$this, '_js_src_removal_callback'],
                    $str
                );
                if ($strTmp === null) {
                    $strTmp = \preg_replace_callback(
                        '#<audio[^\p{L}@>]+([^>]*)(?:\s?/?>|$)#iu',
                        [$this, '_js_src_removal_callback'],
                        $str
                    );
                }
                $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'audio');
            }

            if (\stripos($str, '<video') !== false) {
                $strTmp = \preg_replace_callback(
                    self::_js_removal_tag_regex('video', '(?:\s?/?>|$)'),
                    [$this, '_js_src_removal_callback'],
                    $str
                );
                if ($strTmp === null) {
                    $strTmp = \preg_replace_callback(
                        '#<video[^\p{L}@>]+([^>]*)(?:\s?/?>|$)#iu',
                        [$this, '_js_src_removal_callback'],
                        $str
                    );
                }
                $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'video');
            }

            if (\stripos($str, '<source') !== false) {
                $strTmp = \preg_replace_callback(
                    self::_js_removal_tag_regex('source', '(?:\s?/?>|$)'),
                    [$this, '_js_src_removal_callback'],
                    $str
                );
                $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'source');
            }

            // INFO: repeat only the (cheap) removal of the script-tags until nothing changes, so that nested tags
            //       like "<sc<script @>ript @>" do not need one (expensive) pass of this loop per layer
            do {
                $strBeforeScript = $str;

                if (\stripos($str, 'script') !== false) {
                    // Removes "<script ...>" (also "%3Cscript", "¼script", "<x:script") up to and including its ">".
                    //
                    //   (?:%3C|¼|<)                              the "<": plain, URL-encoded or "¼" (see below)
                    //   \s*                                      optional whitespace, e.g. "< script>"
                    //   (?:[\p{L}_](?:(?!¼)[\p{L}\p{N}_.-])*+:)? optional namespace prefix, e.g. "x:" in "<x:script>"
                    //   script[^\p{L}@]+                         "script" + at least one non-letter ("<scripts>" is
                    //                                            no match)
                    //   (?:[^>]*)                                the rest of the tag ...
                    //   (?:\s?/?(?:%3E|¾|>)|$)                   ... up to its ">" (plain, URL-encoded or "¾"), or
                    //                                            the end of the string for an unclosed tag
                    //
                    // INFO: US-ASCII: ¼ === < and ¾ === > ("¼" is the byte 0xBC, without the 8th bit that's 0x3C,
                    //       so a page that is decoded as 7-bit US-ASCII reads it as "<"; same for "¾" 0xBE -> ">")
                    //
                    // INFO: "(?!¼)" -> "¼" is a "\p{N}", but it also starts a tag: the prefix of one start must not
                    //       scan over the next start (otherwise "¼a¼a¼a..." is quadratic)
                    $strTmp = \preg_replace(
                        '#(?:%3C|¼|<)\s*(?:[\p{L}_](?:(?!¼)[\p{L}\p{N}_.-])*+:)?script[^\p{L}@]+(?:[^>]*)(?:\s?/?(?:%3E|¾|>)|$)#iu',
                        $this->_replacement_quoted,
                        $str
                    );
                    $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'script');
                }

                if (\stripos($str, 'script') !== false) {
                    // Second, looser pass: catches the starts of script tags with junk in front of the name, which the
                    // regex above misses, e.g. "< / script>", "<____script >", "<%3Cx:script>", "¼¼_x:script¾".
                    //
                    //   (?:%3C|¼|<)                              the "<": plain, URL-encoded or "¼" (US-ASCII, see
                    //                                            above)
                    //   (?:(?!%3C)[^\p{L}@])*+                   the junk: any run of non-letters (incl. "/", "_",
                    //                                            whitespace, "<" and "¼"), but it stops in front of
                    //                                            a "%3C"
                    //   (*SKIP)                                  see "Why (*SKIP) is safe" below
                    //   (?:%3)?                                  for "<%3Cx:script>": the junk stops at the "%3C",
                    //                                            the "C" is the first letter of the prefix "Cx:"
                    //   (?:\p{L}(?:(?!¼)[\p{L}\p{N}_.-])*+:)?    optional namespace prefix, e.g. "x:" in "<x:script>"
                    //   (?:script[^\p{L}@]+)                     "script" + at least one non-letter ("<scripts>" is
                    //                                            no match)
                    //   .*(?:%3E|¾|>)?                           see "Flag U" below
                    //
                    // INFO: Flag "U" (ungreedy) turns "+", "*" and "?" lazy (but not the possessive "*+"), so the
                    //       match ends right behind "script" + ONE non-letter: the ".*(?:%3E|¾|>)?" at the end matches
                    //       nothing (except for e.g. "</script>", where that one non-letter is the ">"). That's fine:
                    //       the start of the tag is replaced, the rest of it is only text then, e.g.
                    //       "<script >alert(1)" -> "{$this->_replacement}>alert(1)"
                    //
                    // INFO: the non-letters (incl. "/") are matched once (possessive) and the prefix starts with a
                    //       letter, because the leading "_" of a prefix are non-letters too (otherwise every "_" of
                    //       "<____..." starts a prefix that scans the rest of the run -> quadratic)
                    //
                    // INFO: Why (*SKIP) is safe (no bypass): if the match fails behind the "(*SKIP)", PCRE does not
                    //       try again from the next char, but from the position of the "(*SKIP)" (the end of the
                    //       junk). So the starts INSIDE of the junk are never tried. That's OK, because they can't
                    //       match either: inside of the junk the only possible starts are a "<" or "¼" ("%3C" ends
                    //       the junk), and from there the possessive junk run ends at the SAME position, so the rest
                    //       of the regex sees the same chars and fails in the same way.
                    //       e.g. "<<<<__script >": the first "<" already matches, and for "<<<<__x" no "<" can match.
                    //
                    // WARNING: this only holds as long as the junk part is possessive ("*+") and cannot contain a
                    //          char that starts a match ("%3C"). If you change it, the starts inside of the junk
                    //          are lost -> XSS bypass. Without "(*SKIP)" the regex finds the same matches, it's only
                    //          slower (quadratic for "<____...<____..."), so compare both versions in a fuzz test.
                    $strTmp = \preg_replace(
                        '#(?:%3C|¼|<)(?:(?!%3C)[^\p{L}@])*+(*SKIP)(?:%3)?(?:\p{L}(?:(?!¼)[\p{L}\p{N}_.-])*+:)?(?:script[^\p{L}@]+).*(?:%3E|¾|>)?#iUus',
                        $this->_replacement_quoted,
                        $str
                    );
                    $str = $strTmp ?? $this->_failClosedRemoveTag($str, 'script');
                }

                // INFO: the limit is per string and not per call (this method is called in every pass of the main
                //       loop in "_do()"), otherwise layers that only show up in a later pass get a new limit
                if ($strBeforeScript !== $str) {
                    $this->_guardAgainstNonConvergingLoop($this->_script_tag_removal_passes, __METHOD__);
                }
            } while ($strBeforeScript !== $str);

            // keep only the unchanged tags of this pass (for the next one)
            if ($this->_cache_js_removal_unchanged_tags === null) {
                $this->_cache_js_removal_unchanged_tags = [];
            } else {
                foreach ($this->_cache_js_removal_unchanged_tags as $cacheKey => &$isFromThisPass) {
                    if ($isFromThisPass) {
                        $isFromThisPass = false;
                    } else {
                        unset($this->_cache_js_removal_unchanged_tags[$cacheKey]);
                    }
                }
                unset($isFromThisPass);
            }
        } while ($original !== $str);

        $this->_cache_js_removal_unchanged_tags = null;

        return (string) $str;
    }

    /**
     * Remove every attribute whose name starts with "on" (e.g. "onclick", but also event handlers that are not
     * on the "_never_allowed_on_events_afterwards" list, like "ongesturestart" or events that browsers add later)
     * and every evil attribute that is a plain name (e.g. "style", see "_evil_attributes_regex").
     *
     * <p>
     * <br />
     * INFO: The attributes are found with the states of the HTML tokenizer (WHATWG HTML, "Tokenization": tag open,
     *       tag name, before / after attribute name, attribute name, before attribute value, attribute value and
     *       self-closing start tag state), so that only attribute *names* are matched and not text or attribute
     *       values like 'data-onclick="..."', 'title="onclick ..."' or 'class="onboarding"'.
     *
     *       The tokenizer starts at *every* "<" + ASCII letter (also inside of attribute values, comments,
     *       "<textarea>", "<script>", ...), because what a "<" means depends on markup that is not parsed here,
     *       e.g. '<textarea><p title="</textarea><img onfoo=...>">'. So every possible start tag is checked.
     *
     *       It also starts at "<" + ":", "_" or a non-ASCII char: that is text for the HTML tokenizer, but the XML
     *       parser of an XHTML page starts a tag at every name start char, e.g. '<é:p xmlns:é="..." onfoo="...">'.
     *
     *       Runtime: a scan stops at a "before attribute name" position that an earlier scan already reached (the
     *       rest of the tag is the same), and a start inside an already scanned tag name is skipped. If the scanned
     *       bytes or the number of found attributes still exceed a linear budget, all 'on...=' after whitespace,
     *       "/" or a quote are removed instead ("fail closed", see "_remove_event_handler_attributes_fail_closed()").
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _remove_event_handler_attributes($str)
    {
        // quick check: an attribute name starts after whitespace, "/" or a quote (after a quoted value), and an event
        // handler attribute is "on" + ASCII letters + optional whitespace + "=" (without a value it does nothing);
        // the same applies to the evil attributes, but the ones from "addEvilAttributes()" are also removed without a
        // value
        //
        // INFO: only "0" (no match) skips the scan; if PCRE fails ("false"), the scan runs ("fail closed"), it does
        //       not use PCRE itself
        if (
            \strpos($str, '<') === false
            ||
            (
                \preg_match('#[\t\n\f\r /"\'](?:' . $this->_get_structural_attribute_names_regex() . ')[\t\n\f\r ]*+=#i', $str) === 0
                &&
                (
                    $this->_added_evil_attributes_regex === []
                    ||
                    \preg_match('/[\t\n\f\r \/"\'](?:' . \implode('|', $this->_added_evil_attributes_regex) . ')(?:[\t\n\f\r \/>]|$)/ius', $str) === 0
                )
            )
        ) {
            return $str;
        }

        $evilNames = $this->_cache_evil_attributes_names;
        $length = \strlen($str);
        $whitespace = " \t\n\f\r";
        $budget = 8 * $length + 4096;

        /** @var array<int, int> $ranges start => end (exclusive) offsets of the attributes */
        $ranges = [];

        // number of the "$ranges" without a value: they are not limited, because the fallback can not tell them from
        // text (if there are too many others, the next pass of the loop in "_do()" removes them)
        $rangesWithoutValue = 0;

        // bitmap: "\1" at the positions where a scan was in the "before attribute name" state
        $visited = null;

        $tagNameEnd = -1;
        $pos = 0;
        while (($lt = \strpos($str, '<', $pos)) !== false) {
            $pos = $lt + 1;
            if ($pos >= $length) {
                break;
            }

            // "tag open state": "<" + ASCII letter starts a start tag
            //
            // INFO: the XML parser of an XHTML page ("application/xhtml+xml") also starts a tag at "<" + any other
            //       name start char (":", "_" or a non-ASCII char), e.g. '<é:p xmlns:é="..." ongesturestart="...">'
            //
            // So the char behind the "<" can start a tag, if it is:
            //   0x41-0x5A  "A"-"Z"
            //   0x61-0x7A  "a"-"z"
            //   0x3A       ":"
            //   0x5F       "_"
            //   >= 0x80    the 1st byte of a multibyte UTF-8 char (e.g. "é"); not checked if it's a letter: a start
            //              too much only costs time, a start too little is a bypass
            // Everything else ("<" + whitespace, digit, "/", "!", ...) is no start tag -> next "<".
            $byte = \ord($str[$pos]);
            if (
                !(($byte >= 0x41 && $byte <= 0x5A) || ($byte >= 0x61 && $byte <= 0x7A)) // no ASCII letter
                &&
                $byte !== 0x3A // no ":"
                &&
                $byte !== 0x5F // no "_"
                &&
                $byte < 0x80 // no non-ASCII char (UTF-8 multibyte)
            ) {
                continue;
            }

            // a start inside of an already scanned tag name has the same tag name end -> same attributes
            if ($pos < $tagNameEnd) {
                continue;
            }

            // "tag name state"
            $i = $pos + \strcspn($str, $whitespace . '/>', $pos);
            $tagNameEnd = $i;
            $budget -= $i - $pos;

            while ($i < $length) {
                if ($budget < 0 || \count($ranges) - $rangesWithoutValue > 10000) {
                    return $this->_remove_event_handler_attributes_fail_closed($str, $budget < 0);
                }

                // "before attribute name", "self-closing start tag" and "after attribute value (quoted)" state
                //
                // INFO: every scanned byte is charged against the budget (+ 1 per step for the constant work)
                $skipped = \strspn($str, $whitespace . '/', $i);
                $i += $skipped;
                $budget -= $skipped + 1;
                if ($i >= $length || $str[$i] === '>') {
                    break;
                }

                if ($visited === null) {
                    $visited = \str_repeat("\0", $length);
                } elseif ($visited[$i] !== "\0") {
                    // an earlier scan was here in the same state, so it already checked the rest of this tag
                    break;
                }
                $visited[$i] = "\1";

                // "attribute name state" (the first char can be "=")
                $nameStart = $i;
                $i += 1 + \strcspn($str, $whitespace . '/>=', $i + 1);
                $nameLength = $i - $nameStart;

                // "after attribute name state"
                $i += \strspn($str, $whitespace, $i);
                $budget -= $i - $nameStart;
                if ($i >= $length || $str[$i] !== '=') {
                    // no value: the next attribute, "/" or ">" (an event handler without a value does nothing)
                    if (
                        $this->_added_evil_attributes_regex !== []
                        &&
                        \preg_match('/^(?:' . \implode('|', $this->_added_evil_attributes_regex) . ')$/Dius', (string) \substr($str, $nameStart, $nameLength)) !== 0
                    ) {
                        $ranges[$nameStart] = $nameStart + $nameLength;
                        ++$rangesWithoutValue;
                    }

                    continue;
                }

                // "before attribute value state"
                $equalsSign = $i;
                ++$i;
                $i += \strspn($str, $whitespace, $i);
                $valueStart = $i;
                $closingQuote = null;
                if ($i >= $length) {
                    $valueEnd = $length;
                } elseif ($str[$i] === '"' || $str[$i] === '\'') {
                    // "attribute value (double-quoted / single-quoted) state"
                    $closingQuote = \strpos($str, $str[$i], $i + 1);
                    $valueEnd = $closingQuote === false ? $length : $closingQuote + 1;
                } elseif ($str[$i] === '>') {
                    // missing value: the ">" ends the tag
                    $valueEnd = $i;
                } else {
                    // "attribute value (unquoted) state"
                    $valueEnd = $i + \strcspn($str, $whitespace . '>', $i);
                }
                $budget -= $valueEnd - $equalsSign;
                $i = $valueEnd;

                // INFO: every event handler attribute is "on" + ASCII letters; lookalikes like "on:click",
                //       "on_load" or "on-click" are never executed by a browser, so they are kept
                if (
                    $nameLength > 2
                    &&
                    \substr_compare($str, 'on', $nameStart, 2, true) === 0
                    &&
                    \strspn($str, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $nameStart + 2, $nameLength - 2) === $nameLength - 2
                    &&
                    !isset($this->_allowed_on_event_attributes[\strtolower((string) \substr($str, $nameStart, $nameLength))])
                ) {
                    $ranges[$nameStart] = $valueEnd;
                } elseif (isset($evilNames[\strtolower((string) \substr($str, $nameStart, $nameLength))])) {
                    // INFO: an evil attribute (e.g. "style") is also found here, if a quoted value in front of it
                    //       contains a ">", e.g. '<p title=">" style="...">' ("_remove_evil_attributes()" only looks
                    //       at '<[^>]+'); without a closing quote, the value ends at whitespace or ">", like there
                    $ranges[$nameStart] = $closingQuote === false
                        ? $valueStart + \strcspn($str, $whitespace . '>', $valueStart)
                        : $valueEnd;
                }
            }
        }

        // INFO: if the budget was exceeded in the last scan, the scan is already done and the result is exact

        if ($ranges === []) {
            return $str;
        }

        // the scans of different starts can find overlapping attributes: remove the union of all ranges
        \ksort($ranges);

        $result = '';
        $offset = 0;
        foreach ($ranges as $start => $end) {
            if ($end <= $offset) {
                continue;
            }

            if ($start >= $offset) {
                $result .= \substr($str, $offset, $start - $offset) . $this->_replacement;
            }
            $offset = $end;
        }

        return $result . \substr($str, $offset);
    }

    /**
     * The attribute names for "_remove_event_handler_attributes()" as regex: "on" + ASCII letters and the evil
     * attributes that are a plain name (e.g. "style").
     *
     * @return string
     */
    private function _get_structural_attribute_names_regex()
    {
        return \implode('|', \array_merge(['on[a-z]++'], \array_keys($this->_cache_evil_attributes_names)));
    }

    /**
     * Conservative variant of "_remove_event_handler_attributes()" for inputs that exceed its runtime budget:
     * remove every "on" + ASCII letters (or evil attribute name) + "=" + value after whitespace, "/" or a quote,
     * also outside of tags.
     *
     * <p>
     * <br />
     * INFO: All quantifiers are possessive and the names end at a quote, so the regex runs in linear time. If
     *       PCRE still fails, "_failClosedNeutralize()" is used (the same terminal fallback as everywhere else).
     *
     *       An allowed event handler is not matched at all (instead of matched and kept): where a tag or a value
     *       starts is not known here, so what looks like its value can be anything, e.g. the rest of the tag in
     *       '<p title=\' onabort="\' onfoo=...>'. This way, the other event handlers in there are still removed.
     * </p>
     *
     * @param string $str
     * @param bool   $withoutValue <p>Also remove the names from "addEvilAttributes()" without a value.</p>
     *
     * @return string
     */
    private function _remove_event_handler_attributes_fail_closed($str, $withoutValue)
    {
        $replacement = $this->_replacement;

        $notAllowed = '';
        if ($this->_allowed_on_event_attributes !== []) {
            $allowed = [];
            foreach (\array_keys($this->_allowed_on_event_attributes) as $name) {
                $allowed[] = \preg_quote((string) $name, '#');
            }
            $notAllowed = '(?!(?:' . \implode('|', $allowed) . ')(?![a-z]))';
        }

        $tmp = \preg_replace_callback(
            '#(?<=[\t\n\f\r /"\'])' . $notAllowed . '(?:' . $this->_get_structural_attribute_names_regex() . ')[\t\n\f\r ]*+=[\t\n\f\r ]*+(?:"[^"]*+"?|\'[^\']*+\'?|[^\t\n\f\r >]*+)#i',
            static function () use ($replacement) {
                return $replacement;
            },
            $str
        );

        if ($withoutValue && $tmp !== null && $this->_added_evil_attributes_regex !== []) {
            $tmp = \preg_replace(
                '/(?<=[\t\n\f\r \/"\'])(?:' . \implode('|', $this->_added_evil_attributes_regex) . ')(?=[\t\n\f\r \/>]|$)/ius',
                $this->_replacement_quoted,
                $tmp
            );
        }

        // INFO: if PCRE fails here, too, use the terminal fallback (no markup at all)
        return $tmp ?? $this->_failClosedNeutralize($str);
    }

    /**
     * Remove the evil attribute "srcdoc", also where "_remove_evil_attributes()" does not look: outside of html-tags
     * and after a ">" in a quoted attribute value.
     *
     * <p>
     * <br />
     * INFO: An iframe's "srcdoc" is a whole document in the origin of the page, in which the browser decodes escaped
     *       markup (e.g. "&lt;img src=x onerror&#61;...&gt;") into live markup again. So the attribute is removed
     *       wherever a browser would start an attribute name (at the start, after whitespace, "/" or a quote), e.g.
     *       also in '<b>" srcdoc="..."', if the application prints that into '<iframe src="...">'. It is kept, if
     *       "srcdoc" was removed from the evil attributes ("removeEvilAttributes(['srcdoc'])").
     *
     *       A "srcdoc" without a value directly in front of it is removed with it (e.g. "srcdoc srcdoc=x =y"),
     *       otherwise the removal leaves a new attribute ("srcdoc =y") for the next pass. Without any value nothing
     *       is removed (e.g. "the srcdoc attribute"). All quantifiers are possessive, so the regex runs in linear
     *       time.
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _remove_srcdoc_attributes($str)
    {
        if (
            \stripos($str, 'srcdoc') === false
            ||
            !\in_array('srcdoc', $this->_evil_attributes_regex, true)
        ) {
            return $str;
        }

        $replacement = $this->_replacement;

        $tmp = \preg_replace_callback(
            '#(?<=^|[\t\n\f\r /"\'])srcdoc(?:[\t\n\f\r ]++srcdoc)*+[\t\n\f\r ]*+(=[\t\n\f\r ]*+(?:"[^"]*+"?|\'[^\']*+\'?|[^\t\n\f\r >]*+))?+#i',
            static function ($matches) use ($replacement) {
                return isset($matches[1]) ? $replacement : $matches[0];
            },
            $str
        );

        return $tmp ?? $this->_failClosedNeutralize($str);
    }

    /**
     * Apply the attribute filters of "_do()" to the original (not normalized and not decoded) string.
     *
     * <p>
     * <br />
     * INFO: "_remove_event_handler_attributes()" and "_remove_evil_attributes()" only look for attribute names
     *       inside of a tag, and where a tag or an attribute value ends is not the same in the decoded copy and in
     *       the original: e.g. '<p a=&quot; ongesturestart=... b=&quot;>' is one quoted value in the copy and
     *       '<p a=&#62; style=...>' ends at the decoded ">" there, but the browser sees both attributes.
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _remove_attributes_from_original($str)
    {
        if (\strpos($str, '<') === false) {
            return $str;
        }

        $str = $this->_remove_event_handler_attributes($str);

        // INFO: the regexes of "_remove_evil_attributes()" need valid UTF-8, so invalid bytes are replaced by U+FFFD
        //       for them (like the browser does it, no byte is removed), but the original bytes are kept, if
        //       nothing was found
        $strValid = UTF8::replace_invalid_utf8($str);
        $strTmp = $this->_remove_evil_attributes($strValid);

        return $strTmp === $strValid ? $str : $strTmp;
    }

    /**
     * Remove Evil HTML Attributes (like event handlers and style).
     *
     * It removes the evil attribute and either:
     *
     *  - Everything up until a space. For example, everything between the pipes:
     *
     * <code>
     *   <a |style=document.write('hello');alert('world');| class=link>
     * </code>
     *
     *  - Everything inside the quotes. For example, everything between the pipes:
     *
     * <code>
     *   <a |style="document.write('hello'); alert('world');"| class="link">
     * </code>
     *
     * @param string $str <p>The string to check.</p>
     *
     * @return string
     *                <p>The string with the evil attributes removed.</p>
     */
    private function _remove_evil_attributes($str)
    {
        if (
            \strpos($str, '<') === false
            ||
            \strpos($str, '=') === false
        ) {
            return $str;
        }

        if ($this->_cache_can_short_circuit_evil_attributes) {
            $hasPossibleEvilAttribute = false;
            foreach ($this->_cache_evil_attributes_quick_checks as $quickCheck) {
                if (\stripos($str, $quickCheck) !== false) {
                    $hasPossibleEvilAttribute = true;

                    break;
                }
            }

            if ($hasPossibleEvilAttribute === false) {
                return $str;
            }
        }

        // replace style-attribute, first (if needed)
        if (
            \stripos($str, 'style') !== false
            &&
            \in_array('style', $this->_evil_attributes_regex, true)
        ) {
            $quoted = '(?:"[^"]*+"|\'[^\']*+\')';
            $openQuote = '';
            $removeStyle = function ($matches) use (&$openQuote) {
                // INFO: the empty group "2" is only set if the match goes on behind the last match in the same tag
                $openQuote = self::_open_quote_in_tag($matches[1], isset($matches[2]) ? $openQuote : '');
                $style = (string) \substr($matches[0], \strlen($matches[1]));

                // the closing quote of the value with this name in it is not the start of a new value, e.g.
                // 'title="a style=" class="b"' (the name is removed from the value below)
                if ($openQuote !== '' && \strpos($style, $openQuote) !== false) {
                    $openQuote = self::_open_quote_in_tag($style, $openQuote);

                    return $matches[0];
                }

                return $matches[1] . $this->_replacement;
            };
            $iterations = 0;
            do {
                $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
                $original = $str;

                // INFO: all quoted style-attributes of a tag are removed in one call, from the left to the right
                //       ("\G": go on behind the last match, up to the ">" of the same tag), otherwise a tag with
                //       many of them needs one pass of this loop per attribute. Every "style=" directly in front
                //       of a match and every "=" + quoted string directly behind it is removed with it, otherwise
                //       they are the next match in the next pass (e.g. 'style style="1" ="2"' => 'style  ="2"').
                //
                // INFO: "<[^>]*+(*SKIP)(*FAIL)": if there is no match from a "<", then there is also none from the
                //       next "<" in front of the same ">" (it reads a part of the same chars), so the search goes on
                //       behind them; otherwise every "<" of a long tag without ">" read the rest of it again
                //       (quadratic runtime with the PCRE of PHP < 7.3, e.g. for "<iframe <title=style=&aa<title=...")
                //
                //       How it works: this 2nd alternative is only tried when the 1st one failed at this "<". It
                //       reads up to the next ">" ("[^>]*+"), "(*SKIP)" marks that position and "(*FAIL)" makes the
                //       match fail on purpose: so it never matches anything, it only tells PCRE "go on from here".
                //
                //       Why that's safe (no bypass): a match from a later "<" (in front of the same ">") is also a
                //       match from this "<", because "<[^>]+?" can read over that later "<" ("[^>]" includes "<").
                //       So the 1st alternative already found every match a skipped "<" could have. ("\G" can't
                //       point into the skipped part either, it's always the end of the last match.)
                //
                // WARNING: this only holds as long as the 1st alternative starts with "<[^>]..." (it can read over
                //          every "<" up to the ">"). If it gets a char class without "<", skipped starts are lost.
                $tmp = \preg_replace_callback(
                    '/(\G(?!^)()[^>]*?|<[^>]+?)(?<!\p{L})(?:style\s*+=\s*+)++' . $quoted . '(?:\s*+=\s*+' . $quoted . ')*+|<[^>]*+(*SKIP)(*FAIL)/iu',
                    $removeStyle,
                    $str
                );
                if ($tmp === null) {
                    // e.g. "pcre.backtrack_limit" was reached in a very long tag: this regex needs fewer steps
                    // there, but it removes only the last style-attribute of every tag per pass
                    $tmp = \preg_replace_callback(
                        '/(<[^>]+)(?<!\p{L})(?:style\s*=\s*"(?:[^"]*?)"|style\s*=\s*\'(?:[^\']*?)\')/iu',
                        $removeStyle,
                        $str
                    );
                }
                $str = $tmp ?? $this->_failClosedNeutralize($str);
            } while ($str !== $original);
        }

        if (!$this->_cache_evil_attributes_regex_string) {
            $this->_cache_evil_attributes_regex_string = \implode('|', $this->_evil_attributes_regex);
            // INFO: the suffix stops at a ":" that starts a new "on..." name, otherwise a long run like
            //       ":onclick:onclick:onclick..." makes every name a match start whose suffix runs to the end
            //       of the run (quadratic backtracking / ReDoS); "onclick:onerror=" is still matched via "onerror"
            $this->_cache_evil_attributes_regex_string .= '|(?<![\w-])(?:' . \implode('|', $this->_never_allowed_on_events_afterwards) . ')(?:[\w-]|:(?!on))*+';
        }

        $iterations = 0;
        do {
            $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
            $count = $temp_count = 0;

            // find occurrences of illegal attribute strings with quotes (" and ' are octal quotes)
            $strTmp = $this->_remove_quoted_evil_attributes_in_tags($str, $temp_count);
            if ($strTmp === null) {
                $temp_count = 0;
                $strTmp = \preg_replace(
                    '/(?:' . $this->_cache_evil_attributes_regex_string . ')(?:\s*=\s*)(?:\'(?:.*?)\'|"(?:.*?)")/ius',
                    $this->_replacement_quoted,
                    $str,
                    -1,
                    $temp_count
                );
            }
            if ($strTmp === null) {
                // both regex attempts failed (e.g. "pcre.backtrack_limit" exhausted): never fall
                // back to the untouched, still-dangerous input ("fail open"); destroy the
                // dangerous attributes with a bounded, non-regex scan instead ("fail closed")
                $strFailClosed = $this->_failClosedRemoveAttributesByName(
                    $str,
                    \array_merge($this->_evil_attributes_regex, $this->_never_allowed_on_events_afterwards)
                );
                $count += ($strFailClosed !== $str) ? 1 : 0;
                $str = $strFailClosed;
            } else {
                $str = $strTmp;
                $count += $temp_count;
            }

            // INFO: all attributes of a tag are removed in one call (the regex runs once for every "<..." up to
            //       the next ">"), otherwise a tag with many of them needs one pass over the whole string per
            //       attribute (CPU DoS). "(?<=..)": at least one char between the "<" and the name, as before.
            //       Every "=" + value directly behind a match is removed with it, otherwise it is the value of a
            //       name in front of the match in the next pass (e.g. "form form=1 =2" => "form  =2").
            //
            // INFO: a quoted value is checked on its own, otherwise a name in it (e.g. 'title="a style=b"') is removed
            //       with the closing quote, and the next quoted value of the tag is then outside of the quotes
            $regexInTag = '(?<!\p{L})(?:' . $this->_cache_evil_attributes_regex_string . ')(?:\s*+=\s*+[^\s>]*+)++';
            $regexInValue = '/' . $regexInTag . '/ius';
            $regexInTag = '/=\s*+(?:"[^"]*+"|\'[^\']*+\')|(?<=..)' . $regexInTag . '/ius';
            $replacement = $this->_replacement;
            $replacementQuoted = $this->_replacement_quoted;
            $temp_count = 0;
            $pcreFailed = false;
            $strTmp = \preg_replace_callback(
                '/<[^>]++/u',
                static function ($matches) use ($regexInTag, $regexInValue, $replacement, $replacementQuoted, &$temp_count, &$pcreFailed) {
                    $countInTag = 0;
                    $tag = \preg_replace_callback(
                        $regexInTag,
                        static function ($matches) use ($regexInValue, $replacement, $replacementQuoted, &$countInTag, &$pcreFailed) {
                            if ($matches[0][0] !== '=') {
                                ++$countInTag;

                                return $replacement;
                            }

                            if (\strpos($matches[0], '=', 1) === false) {
                                return $matches[0];
                            }

                            $quote = \substr($matches[0], -1);
                            $start = (int) \strpos($matches[0], $quote) + 1;
                            $value = \preg_replace($regexInValue, $replacementQuoted, (string) \substr($matches[0], $start, -1), -1, $countInValue);
                            if ($value === null) {
                                $pcreFailed = true;

                                return $matches[0];
                            }
                            $countInTag += $countInValue;

                            return $countInValue === 0 ? $matches[0] : \substr($matches[0], 0, $start) . $value . $quote;
                        },
                        $matches[0]
                    );
                    if ($tag === null) {
                        $pcreFailed = true;

                        return $matches[0];
                    }
                    $temp_count += $countInTag;

                    return $tag;
                },
                $str
            );
            if ($pcreFailed) {
                $strTmp = null;
            }
            if ($strTmp === null) {
                $temp_count = 0;
                $strTmp = \preg_replace(
                    '/(?<![\p{L}=])(?:' . $this->_cache_evil_attributes_regex_string . ')\s*=\s*(?:[^\s>]*)/ius',
                    $this->_replacement_quoted,
                    $str,
                    -1,
                    $temp_count
                );
            }
            if ($strTmp === null) {
                $strFailClosed = $this->_failClosedRemoveAttributesByName(
                    $str,
                    \array_merge($this->_evil_attributes_regex, $this->_never_allowed_on_events_afterwards)
                );
                $count += ($strFailClosed !== $str) ? 1 : 0;
                $str = $strFailClosed;
            } else {
                $str = $strTmp;
                $count += $temp_count;
            }
        } while ($count);

        return (string) $str;
    }

    /**
     * Remove every evil attribute with a quoted value (e.g. 'srcdoc="..."'), whose name is in a tag: behind a "<" and
     * at least one other char, without a ">" in front of it. The quoted value can contain a ">".
     *
     * <p>
     * <br />
     * INFO: The regex "(.*)(<[^>]+(?<!\p{L}))(?:evil)\s*=\s*(?:'.*?'|".*?")(.*)" did the same, but it removed only the
     *       last match per call, and every "<" was a start, from which "[^>]+" ran up to the next ">" and then back
     *       over every char. So for a long run of "<" without a ">" and an evil name without a quoted value (no
     *       match), every call needed the whole "pcre.backtrack_limit" (about 0.25 s per value, e.g. for every
     *       quoted attribute value, that is cleaned with a nested call). Here every name is found once, and the
     *       "<" and ">" in front of the names are found in one pass over the string.
     * </p>
     *
     * @param string $str
     * @param int    $count <p>the number of removed attributes</p>
     *
     * @return string|null <p>null, if a regex failed</p>
     */
    private function _remove_quoted_evil_attributes_in_tags($str, &$count)
    {
        $count = 0;

        // INFO: the value is in a lookahead, so that a value does not hide a name in it, if the name of the value is
        //       no attribute name of a tag (e.g. 'x srcdoc="<b srcdoc=\'1\'>"')
        //
        // INFO: the value is the last group (it always matches), not the group "1": an evil attribute added via
        //       "addEvilAttributes()" can be a regex with groups
        $regex = '/(?<!\p{L})(?:' . $this->_cache_evil_attributes_regex_string . ')(?=(\s*+=\s*+(?:\'[^\']*+\'|"[^"]*+")))/ius';

        $result = '';
        $offset = 0;
        $scanned = 0;
        $lastLt = -1;
        $secondLastLt = -1;
        $lastGt = -1;
        $tagStart = -1;
        $quoteFrom = -1;
        $openQuote = '';
        $removeMatch = function ($start, $length, $value) use ($str, &$count, &$result, &$offset, &$scanned, &$lastLt, &$secondLastLt, &$lastGt, &$tagStart, &$quoteFrom, &$openQuote) {
            // the positions of the last "<" (and the one in front of it) and of the last ">" in front of the name
            while (($scanned += \strcspn($str, '<>', $scanned)) < $start) {
                if ($str[$scanned] === '<') {
                    if ($tagStart <= $lastGt) {
                        $tagStart = $scanned;
                    }
                    $secondLastLt = $lastLt;
                    $lastLt = $scanned;
                } else {
                    $lastGt = $scanned;
                }
                ++$scanned;
            }

            // "<" + at least one char + the name, and no ">" in between (the char directly in front of the name can
            // be a "<", if there is another "<" in front of it)
            $lt = $lastLt < $start - 1 ? $lastLt : $secondLastLt;
            if ($lt === -1 || $lt < $lastGt || $start < $offset) {
                return;
            }

            // the closing quote of the value with this name in it is not the start of a new value, e.g.
            // 'title="a formaction=" class="b"' (the caller removes the name from the value)
            if ($quoteFrom < $tagStart) {
                $quoteFrom = $tagStart;
                $openQuote = '';
            }
            $openQuote = self::_open_quote_in_tag((string) \substr($str, $quoteFrom, $start - $quoteFrom), $openQuote);
            $quoteFrom = $start;
            if ($openQuote !== '' && \strpos($value, $openQuote) !== false) {
                return;
            }

            $result .= \substr($str, $offset, $start - $offset) . $this->_replacement;
            $offset = $start + $length;
            ++$count;
        };

        if (\PHP_VERSION_ID >= 70400) {
            // INFO: one match after the other (with its offset), "preg_match_all()" keeps ~650 bytes of arrays per
            //       match, e.g. ~30 bytes per input byte for a tag full of short quoted evil attributes (see
            //       "FuzzTest::testRandomInputsNeedLinearMemory()")
            $found = \preg_replace_callback(
                $regex,
                static function ($matches) use ($removeMatch) {
                    $value = $matches[\count($matches) - 1];
                    $removeMatch($matches[0][1], \strlen($matches[0][0]) + \strlen($value[0]), $value[0]);

                    return '';
                },
                $str,
                -1,
                $foundCount,
                \PREG_OFFSET_CAPTURE
            );
            if ($found === null) {
                $count = 0;

                return null;
            }
        } else {
            // INFO: "PREG_PATTERN_ORDER" needs fewer arrays per match than "PREG_SET_ORDER"
            $found = \preg_match_all($regex, $str, $matches, \PREG_PATTERN_ORDER | \PREG_OFFSET_CAPTURE);
            if ($found === false) {
                return null;
            }

            $values = $matches[\count($matches) - 1];
            foreach ($matches[0] as $i => $match) {
                $removeMatch($match[1], \strlen($match[0]) + \strlen($values[$i][0]), $values[$i][0]);
            }
        }

        return $count === 0 ? $str : $result . \substr($str, $offset);
    }

    /**
     * The quote of the attribute value, that is still open at the end of a part of a html-tag.
     *
     * @param string $part
     * @param string $openQuote <p>The quote that is open in front of the part, or "".</p>
     *
     * @return string
     *                <p>'"', "'" or "" (not in a quoted value)</p>
     */
    private static function _open_quote_in_tag($part, $openQuote)
    {
        if ($openQuote !== '') {
            $end = \strpos($part, $openQuote);
            if ($end === false) {
                return $openQuote;
            }

            $part = (string) \substr($part, $end + 1);
        }

        $part = \preg_replace('/=[\t\n\f\r ]*+(?:"[^"]*+"|\'[^\']*+\')/', '=x', $part);
        if ($part === null) {
            // PCRE failed: fail closed (the attribute is only kept, if it is in a quoted value)
            return '';
        }

        return \preg_match('/=[\t\n\f\r ]*+(["\'])/', $part, $matches) === 1 ? $matches[1] : '';
    }

    /**
     * UTF-7 decoding function.
     *
     * @param string $str <p>HTML document for recode ASCII part of UTF-7 back to ASCII.</p>
     *
     * @return string
     */
    private function _repack_utf7($str)
    {
        static $REGEX_FOR_CONTENT = '\+([\p{L}\d]+)-';

        if (\strpos($str, '-') === false || \strpos($str, '+') === false) {
            return $str;
        }

        // INFO: in a quoted value, the decoded quotes (and "<", ">") are escaped, otherwise e.g. "+ACI-" ends the value
        return $this->_failClosedOnNull(\preg_replace_callback(
            '#=\s*+(?:"[^"]*+"|\'[^\']*+\')|' . $REGEX_FOR_CONTENT . '#iu',
            function ($matches) use ($REGEX_FOR_CONTENT) {
                if ($matches[0][0] !== '=') {
                    return $this->_repack_utf7_callback($matches);
                }

                return $this->_failClosedOnNull(\preg_replace_callback(
                    '#' . $REGEX_FOR_CONTENT . '#iu',
                    function ($matches) {
                        $char = $this->_repack_utf7_callback($matches);
                        $charEscaped = \str_replace(['"', '\'', '<', '>'], ['&quot;', '&#039;', '&lt;', '&gt;'], $char);
                        if (\strpbrk($char, '"\'<') !== false) {
                            $this->_xss_found = true;
                        }

                        return $charEscaped;
                    },
                    $matches[0]
                ), $matches[0]);
            },
            $str
        ), $str);
    }

    /**
     * Additional UTF-7 decoding function.
     *
     * @param string[] $strings <p>Array of strings for recode ASCII part of UTF-7 back to ASCII.</p>
     *
     * @return string
     */
    private function _repack_utf7_callback($strings)
    {
        $strTmp = \base64_decode($strings[1], true);

        if ($strTmp === false) {
            return $strings[0];
        }

        if (\rtrim(\base64_encode($strTmp), '=') !== \rtrim($strings[1], '=')) {
            return $strings[0];
        }

        $string = \preg_replace_callback(
            '/^((?:\x00.)*?)((?:[^\x00].)+)/us',
            [$this, '_repack_utf7_callback_back'],
            $strTmp
        );
        if ($string !== null) {
            $string = \preg_replace(
                '/\x00(.)/us',
                '$1',
                $string
            );
        }

        // INFO: not decodable (invalid UTF-8) -> "" (like before), but if PCRE failed for another reason (e.g.
        //       "pcre.backtrack_limit" exhausted), the sequence must not disappear unchecked ("fail closed")
        if ($string === null && \preg_last_error() !== \PREG_BAD_UTF8_ERROR) {
            return $this->_failClosedNeutralize($strings[0]);
        }

        return (string) $string;
    }

    /**
     * Additional UTF-7 encoding function.
     *
     * @param string[] $matches <p>Matches for recode ASCII part of UTF-7 back to ASCII.</p>
     *
     * @return string
     */
    private function _repack_utf7_callback_back($matches)
    {
        return $matches[1] . '+' . \rtrim(\base64_encode($matches[2]), '=') . '-';
    }

    /**
     * Sanitize naughty HTML elements.
     *
     * <p>
     * <br />
     *
     * If a tag containing any of the words in the list
     * below is found, the tag gets converted to entities.
     *
     * <br /><br />
     *
     * So this: <blink>
     * <br />
     * Becomes: &lt;blink&gt;
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _sanitize_naughty_html($str)
    {
        // init
        $strEnd = '';

        $iterations = 0;
        do {
            $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
            $original = $str;

            if (
                \strpos($str, '<') === false
                &&
                \strpos($str, '>') === false
            ) {
                return $str;
            }

            if (!$this->_cache__evil_html_tags_str) {
                // INFO: longest names first, otherwise e.g. a short name added via "addEvilHtmlTags(['s'])"
                //       would match "<style>" as "s" + "tyle" and the "skip some edge-cases"-check in
                //       "_sanitize_naughty_html_callback()" would keep the tag
                $evilHtmlTags = \array_values(\array_unique($this->_evil_html_tags));
                \usort(
                    $evilHtmlTags,
                    static function ($a, $b) {
                        return \strlen($b) <=> \strlen($a);
                    }
                );
                $this->_cache__evil_html_tags_str = \implode('|', $evilHtmlTags);
            }

            $str = $this->_failClosedOnNull(\preg_replace_callback(
                // INFO: "rest" must not consume the "<" of a following tag (e.g. "<header><style>"), otherwise
                //       that tag is skipped by this pass
                //
                // INFO: "prefix" -> XML namespace prefix (e.g. "<x:script>"), that is a real "script"-element on
                //       XHTML pages (application/xhtml+xml), if "x" is bound to the XHTML namespace
                '#<(?<start>/*\s*)(?<prefix>(?:[\p{L}_][\p{L}\p{N}_.-]*+:)?)(?<tagName>' . $this->_cache__evil_html_tags_str . ')(?<end>[^><]*)(?<rest>>*+(?:<(?![\p{L}/!?])>*+)*+)#ius',
                [$this, '_sanitize_naughty_html_callback'],
                $str
            ), $str);

            if (\strpos($str, '<') === false) {
                return $str;
            }

            if (
                $this->_xss_found
                &&
                \trim($str) === '<'
            ) {
                return '';
            }

            $str = $this->_failClosedOnNull(\preg_replace_callback(
                // INFO: "<![" (e.g. "<![endif]>") is only skipped together with its ">": without one the browser
                //       reads it as a bogus comment, that ends at the next ">" of the page behind this string, so
                //       it is encoded like every other tag that is still open at the end of the string
                //
                // INFO: "(*SKIP)" continues behind that ">", a lookahead would scan from every "<![" to the
                //       next ">" again (quadratic for e.g. "<![<![<![ ... >")
                //
                //       How it works: "<!\[[^>]*+>(*SKIP)(*FAIL)" reads "<![" up to the next ">", then "(*FAIL)"
                //       drops the match (so it's not passed to the callback = not encoded) and "(*SKIP)" makes
                //       PCRE go on behind that ">". So everything in "<![ ... >" is left as it is.
                //
                //       Why that's safe (no bypass), e.g. for "<![ <img src=x onerror=...>": the skipped part ends
                //       at the FIRST ">", the same as for the browser:
                //       - HTML: "<![" starts a "bogus comment", which ends at the first ">", so a tag inside of it
                //         is only comment text
                //       - SVG / MathML: "<![CDATA[" is text up to "]]>", so it ends at the same or a later ">"
                //         than the skipped part; everything skipped is text, and all after the first ">" is still
                //         checked here
                //
                // WARNING: don't let the skipped part go further than the first ">" (e.g. up to "]]>"), otherwise
                //          a tag behind that ">" is markup for the HTML parser, but never checked here.
                //
                // INFO: a "<" + whitespace is always text for the HTML tokenizer (only a "<" + ASCII letter, "/",
                //       "!" or "?" starts markup), so it's no tag here: otherwise e.g. "a < (b)" was encoded and
                //       reported as XSS, and in "<p>1 < 2</p><b>x</b>" the "<" of every following tag was encoded
                '#<!\[[^>]*+>(*SKIP)(*FAIL)|<(?![\t\n\f\r ]|!--)((?<start>/*\s*)((?<tagName>[\p{L}:][\p{L}\p{N}:._-]*+)(?=[^\p{L}]|$|)|.+)[^\s"\'\p{L}>/=]*[^>]*)(?<closeTag>>)?#iusS', // tags without comments
                function ($matches) {
                    if (
                        $this->_do_not_close_html_tags !== []
                        &&
                        isset($matches['tagName'])
                        &&
                        \in_array(\strtolower($matches['tagName']), $this->_do_not_close_html_tags, true)
                    ) {
                        return $matches[0];
                    }

                    return $this->_close_html_callback($matches);
                },
                $str
            ), $str);

            if ($str === $strEnd) {
                return (string) $str;
            }

            $strEnd = $str;
        } while ($original !== $str);

        return (string) $str;
    }

    /**
     * @param string[] $matches
     *
     * @return string
     */
    private function _close_html_callback($matches)
    {
        if (empty($matches['closeTag'])) {
            // allow e.g. "< $2.20" and e.g. "< 1 year" and e.g. "< 35kg Gross" and e.g. "< subject1"
            if (\preg_match('/^[ .,\d=%€$₢₣£₤₶ℳ₥₦₧₨රුரூ௹रू₹૱₩₪₸₫֏₭₺₼₮₯₰₷₱﷼₲₾₳₴₽₵₡¢¥円৳元៛₠¤฿؋]*$|^[ .,\d=%€$₢₣£₤₶ℳ₥₦₧₨රුரூ௹रू₹૱₩₪₸₫֏₭₺₼₮₯₰₷₱﷼₲₾₳₴₽₵₡¢¥円৳元៛₠¤฿؋]+[\p{L}\d\s]*$/u', $matches[1])) {
                return '<' . \str_replace(['>', '<'], ['&gt;', '&lt;'], $matches[1]);
            }

            return '&lt;' . \str_replace(['>', '<'], ['&gt;', '&lt;'], $matches[1]);
        }

        return '<' . \str_replace(['>', '<'], ['&gt;', '&lt;'], $matches[1]) . '>';
    }

    /**
     * Encode the "<" of every html-tag that is still open at the end of the string (e.g. "<a &gt;" or "<b title='>"),
     * otherwise whatever the page prints next (e.g. the next cleaned value) would become a part of this tag.
     *
     * <p>
     * <br />
     * INFO: The check in "_sanitize_naughty_html()" works on the decoded string and takes the first ">" as the end
     *       of a tag. But for the browser e.g. "&gt;", "%3E" or "+AD4-" is no ">", and a ">" inside of a quoted
     *       attribute value does not close the tag. So the string that "xss_clean()" returns is checked here, with the
     *       states of the HTML tokenizer (WHATWG HTML, "Tokenization") and without PCRE.
     *
     *       Like in "_remove_event_handler_attributes()", the tokenizer starts at *every* "<" or "</" + ASCII letter
     *       (also inside of attribute values, comments, "<xmp>", ...), because what a "<" means depends on markup
     *       that is not parsed here, e.g. an unclosed "<xmp>" in the value that the page prints in front of this one.
     *       The same for every bogus comment ("<!", "<?" and "</" + no ASCII letter, e.g. "<![x&gt;"), comment and
     *       CDATA section, that is not closed.
     *
     *       Runtime: a scan stops at a "before attribute name" position that an earlier scan already reached (the
     *       rest of the tag is the same), and a start inside of an already scanned tag name has the same result. If
     *       the scanned bytes still exceed a linear budget, every "<" from there on is encoded ("fail closed").
     *
     *       "<xmp>", "<noembed>", "<noframes>" and "<template>" are also encoded, if their end tag is missing: the
     *       end tags of the page around the output do not close them, so the rest of the page would be hidden. This
     *       check uses PCRE, if it fails, every "<" that is not known to be closed is encoded ("fail closed").
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _encode_open_html_tags($str)
    {
        $tagNames = \array_diff(['xmp', 'noembed', 'noframes', 'template'], $this->_do_not_close_html_tags);
        $regexTagsToClose = '~<(?=(?:' . \implode('|', $tagNames) . ')[ \t\r\n\f/>])~i';
        if ($tagNames !== [] && \preg_match($regexTagsToClose, $str) !== 0) {
            // Read the tokens like WHATWG HTML, "Tokenization": this stops at the first tag, comment or text-only tag
            // that is still open at the end of the string, so all of these tags in front of this position are closed.
            $attributes = '(?:[ \t\r\n\f/]++|[^ \t\r\n\f/>][^ \t\r\n\f/>=]*+(?:[ \t\r\n\f]*+=[ \t\r\n\f]*+(?:"[^"]*+"|\'[^\']*+\'|(?!["\'])[^ \t\r\n\f>]*+)|(?![ \t\r\n\f]*+=)))*+>';
            $textOnlyTags = '(?:iframe|noembed|noframes|noscript|script|style|textarea|title|xmp)(?=[ \t\r\n\f/>])';
            $regexTokens = '~\G(?:'
                . '[^<]++|<(?![a-z/!?])|</>' // text
                . '|<!--(?:-?+>|.*?--!?+>)|<(?:!(?!--)|\?|/(?![a-z>]))[^>]*+>' // comment
                . '|<(?<textOnlyTag>' . $textOnlyTags . ')' . $attributes . '.*?</\k<textOnlyTag>(?=[ \t\r\n\f/>])' . $attributes
                . '|<(?!template[ \t\r\n\f/>]|' . $textOnlyTags . ')[a-z][^ \t\r\n\f/>]*+' . $attributes // start tag
                . '|</(?!template[ \t\r\n\f/>])[a-z][^ \t\r\n\f/>]*+' . $attributes // end tag
                // everything behind an open tag is text, if this tag is allowed ("_do_not_close_html_tags")
                . '|<(?!(?:' . \implode('|', $tagNames) . ')[ \t\r\n\f/>])(?:xmp|noembed|noframes)(?=[ \t\r\n\f/>])' . $attributes . '.*+'
                . ')*+(?<template><(?<end>/?+)template(?=[ \t\r\n\f/>])' . $attributes . ')?+~is';

            $closedUntil = 0;
            $openTemplates = [];
            // INFO: if PCRE fails ("false"), all of these tags in the rest of the string are encoded (fail closed)
            while (\preg_match($regexTokens, $str, $matches, \PREG_OFFSET_CAPTURE, $closedUntil) === 1) {
                $closedUntil += \strlen($matches[0][0]);
                if (!isset($matches['template'], $matches['end'])) {
                    break;
                }

                if ($matches['end'][0] === '/') {
                    \array_pop($openTemplates);
                } elseif (\in_array('template', $tagNames, true)) {
                    $openTemplates[] = $matches['template'][1];
                }
            }
            $closedUntil = $openTemplates[0] ?? $closedUntil;

            // INFO: all of them, because if e.g. "<template title='<xmp>'>" is encoded, "<xmp>" becomes a tag
            $strOpen = (string) \substr($str, $closedUntil);
            $strTmp = \preg_replace($regexTagsToClose, '&lt;', $strOpen);
            $str = \substr($str, 0, $closedUntil) . ($strTmp ?? \str_replace('<', '&lt;', $strOpen));
        }

        $length = \strlen($str);
        $whitespace = " \t\n\f\r";
        $budget = 8 * $length + 4096;

        // INFO: a longer tag name can not be in "_do_not_close_html_tags"
        $doNotCloseMaxLength = 0;
        foreach ($this->_do_not_close_html_tags as $doNotCloseHtmlTag) {
            $doNotCloseMaxLength = \max($doNotCloseMaxLength, \strlen((string) $doNotCloseHtmlTag));
        }

        // bitmap: "\1" (closed) or "\2" (open) at the positions where a scan was in the "before attribute name" state
        $visited = null;

        $result = '';
        $offset = 0;
        $tagNameEnd = -1;
        $tagState = "\1";
        $pos = 0;
        // the start of the last end of a bogus comment (">"), a comment ("-->", "--!>") and a CDATA section ("]]>")
        $lastEnds = null;

        while (($lt = \strpos($str, '<', $pos)) !== false) {
            $pos = $lt + 1;

            // "markup declaration open", "bogus comment" and "comment" state: "<!", "<?" and "</" + a char that is
            // no ASCII letter and no ">" (e.g. "<![x", "<?x", "</ x") end at the next ">" (a comment at "-->" or
            // "--!>", a CDATA section in SVG / MathML at "]]>"). Without it they swallow the start of what the page
            // prints behind this string, like a tag that is still open. E.g. "<![x&gt;" looked closed for the check
            // in "_sanitize_naughty_html()", that works on the decoded string.
            //
            // INFO: the last end of each kind is enough to decide, if a start is closed (linear runtime)
            $char = $str[$pos] ?? '';
            $charNext = $str[$pos + 1] ?? '';
            if (
                $char === '!'
                ||
                $char === '?'
                ||
                (
                    $char === '/'
                    &&
                    $charNext !== '>'
                    &&
                    !(($charNext >= 'a' && $charNext <= 'z') || ($charNext >= 'A' && $charNext <= 'Z'))
                )
            ) {
                if ($lastEnds === null) {
                    $lastEnds = [];
                    foreach (['>', '-->', '--!>', ']]>'] as $end) {
                        $lastEnd = \strrpos($str, $end);
                        $lastEnds[$end] = $lastEnd === false ? -1 : $lastEnd;
                    }
                }

                if (\substr($str, $pos, 3) === '!--') {
                    // INFO: "<!-->" and "<!--->" are closed comments, "<!--!>" and "<!---!>" are not
                    $closed = $lastEnds['-->'] >= $lt + 2 || $lastEnds['--!>'] >= $lt + 4;
                } elseif (\substr($str, $pos, 8) === '![CDATA[') {
                    $closed = $lastEnds[']]>'] >= $lt + 9;
                } else {
                    $closed = $lastEnds['>'] > $pos;
                }

                if (!$closed) {
                    $result .= \substr($str, $offset, $lt - $offset) . '&lt;';
                    $offset = $pos;
                }

                continue;
            }

            // "tag open" and "end tag open state": only "<" or "</" + ASCII letter starts a tag
            $nameStart = $char === '/' ? $pos + 1 : $pos;
            $char = $str[$nameStart] ?? '';
            if (!(($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z'))) {
                continue;
            }

            // "tag name state": a start inside of an already scanned tag name has the same tag name end -> same result
            if ($nameStart >= $tagNameEnd) {
                $tagNameEnd = $nameStart + \strcspn($str, $whitespace . '/>', $nameStart);
                $budget -= $tagNameEnd - $nameStart;

                // INFO: the first run looks for the ">" of this tag, the second run saves the result at its positions
                for ($run = 0; $run < 2; ++$run) {
                    $i = $tagNameEnd;
                    while (true) {
                        if ($budget < 0) {
                            $result .= \substr($str, $offset, $lt - $offset);

                            return $result . \str_replace('<', '&lt;', \substr($str, $lt));
                        }

                        // "before attribute name", "self-closing start tag" and "after attribute value (quoted)" state
                        $attrStart = $i;
                        $i += \strspn($str, $whitespace . '/', $i);
                        if ($i >= $length || $str[$i] === '>') {
                            $tagState = $i >= $length ? "\2" : "\1";

                            break;
                        }

                        if ($visited === null) {
                            $visited = \str_repeat("\0", $length);
                        } elseif ($visited[$i] !== "\0") {
                            // an earlier scan was here in the same state, so it already checked the rest of this tag
                            $tagState = $visited[$i];

                            break;
                        }

                        if ($run === 1) {
                            $visited[$i] = $tagState;
                        }

                        // "attribute name" (the first char can be "=") and "after attribute name state"
                        $i += 1 + \strcspn($str, $whitespace . '/>=', $i + 1);
                        $i += \strspn($str, $whitespace, $i);
                        if ($i < $length && $str[$i] === '=') {
                            // "before attribute value state"
                            ++$i;
                            $i += \strspn($str, $whitespace, $i);
                            if (
                                $i < $length
                                &&
                                ($str[$i] === '"' || $str[$i] === '\'')
                            ) {
                                // "attribute value (double-quoted / single-quoted) state": a ">" is a part of the value
                                $closingQuote = \strpos($str, $str[$i], $i + 1);
                                $i = $closingQuote === false ? $length : $closingQuote + 1;
                            } else {
                                // "attribute value (unquoted) state"
                                $i += \strcspn($str, $whitespace . '>', $i);
                            }
                        }

                        // INFO: every scanned byte is charged against the budget (+ 1 per step for the constant work)
                        $budget -= $i - $attrStart + 1;
                    }
                }
            }

            // INFO: the tags from "addDoNotCloseHtmlTags()" are kept, like in "_sanitize_naughty_html()"
            $tagNameLength = $tagNameEnd - $nameStart;
            if (
                $tagState === "\2"
                &&
                (
                    $tagNameLength > $doNotCloseMaxLength
                    ||
                    !\in_array(\strtolower(\substr($str, $nameStart, $tagNameLength)), $this->_do_not_close_html_tags, true)
                )
            ) {
                $result .= \substr($str, $offset, $lt - $offset) . '&lt;';
                $offset = $pos;
            }
        }

        return $offset === 0 ? $str : $result . \substr($str, $offset);
    }

    /**
     * Sanitize naughty HTML.
     *
     * <p>
     * <br />
     * Callback method for AntiXSS->sanitize_naughty_html() to remove naughty HTML elements.
     * </p>
     *
     * @param string[] $matches
     *
     * @return string
     */
    private function _sanitize_naughty_html_callback($matches)
    {
        // init
        $fullMatch = $matches[0];

        // A tag with an XML namespace prefix (e.g. "<x:script>") is only an XHTML element, if the local name
        // is exactly the (lowercase) element name: XML names are case-sensitive and end at a non-name char.
        // So e.g. "<o:Title>" (Word), "<x:Selected/>" or "<x:Header>" (Excel) are no evil tags.
        if (
            ($matches['prefix'] ?? '') !== ''
            &&
            (
                !\in_array($matches['tagName'], $this->_evil_html_tags, true)
                ||
                \preg_match('/^[\p{L}\p{N}_.:-]/u', $matches['end']) === 1
            )
        ) {
            return $fullMatch;
        }

        // A longer tag name that only starts with an evil tag name is another element (the name ends at whitespace,
        // "/" or ">"), e.g. "<header class="x">" ("head"), "<metadata id="x">" ("meta") or "<styled-box x>"
        // ("style"). Only name chars are skipped here, so e.g. "<script/src=...>" or "<script\v...>" are still encoded.
        if (\preg_match('/^[\p{L}\p{N}_.-]/u', $matches['end']) === 1) {
            return $fullMatch;
        }

        // skip some edge-cases
        /** @noinspection NotOptimalIfConditionsInspection */
        if (
            (
                \strpos($fullMatch, '=') === false
                &&
                \preg_match('/\s/', $fullMatch) === 0
                &&
                \strpos($fullMatch, ':') === false
                &&
                \strpos($fullMatch, '/') === false
                &&
                \strpos($fullMatch, '\\') === false
                &&
                \stripos($fullMatch, '<' . $matches['tagName'] . '>') !== 0
                &&
                \stripos($fullMatch, '</' . $matches['tagName'] . '>') !== 0
                &&
                \stripos($fullMatch, '<' . $matches['tagName'] . '<') !== 0
            )
            ||
            \preg_match('/<\/?' . $matches['tagName'] . '\p{L}+>/ius', $fullMatch) === 1
        ) {
            return $fullMatch;
        }

        return '&lt;' . $matches['start'] . ($matches['prefix'] ?? '') . $matches['tagName'] . $matches['end'] // encode opening brace
               // encode captured opening or closing brace to prevent recursive vectors
               . \str_replace(
                   [
                       '>',
                   ],
                   [
                       '&gt;',
                   ],
                   $matches['rest']
               );
    }

    /**
     * Sanitize naughty scripting elements
     *
     * <p>
     * <br />
     *
     * Similar to above, only instead of looking for
     * tags it looks for PHP and JavaScript commands
     * that are disallowed. Rather than removing the
     * code, it simply converts the parenthesis to entities
     * rendering the code un-executable.
     *
     * <br /><br />
     *
     * For example:  <pre>eval('some code')</pre>
     * <br />
     * Becomes:      <pre>eval&#40;'some code'&#41;</pre>
     * </p>
     *
     * @param string $str
     *
     * @return string
     */
    private function _sanitize_naughty_javascript($str)
    {
        if (\strpos($str, '(') !== false) {
            // Pass 1 – JS-specific keywords: match even when whitespace separates the keyword from "(".
            $found = false;
            foreach ($this->_naughty_javascript_patterns as $pattern) {
                // INFO: a regex from "addNaughtyJavascriptPatterns()" (e.g. "\$\.ajax") can not be found like this
                if (\strpos($str, $pattern) !== false || \strpbrk($pattern, '\\[(|?*+{^') !== false) {
                    $found = true;

                    break;
                }
            }

            if ($found === true) {
                $str = $this->_replace_up_to_last_closing_parenthesis(
                    $this->_naughtyJavascriptRegex($this->_naughty_javascript_patterns),
                    $str
                );
            }

            // Pass 2 – English-word keywords: only match when "(" follows immediately (no whitespace),
            // to avoid false positives such as "operating system (Linux)" or "file (attachment)".
            $found = false;
            foreach ($this->_naughty_javascript_patterns_strict as $pattern) {
                if (\strpos($str, $pattern) !== false) {
                    $found = true;

                    break;
                }
            }

            if ($found === true) {
                $str = $this->_replace_up_to_last_closing_parenthesis(
                    '#(?<!\p{L})(?:' . \implode('|', $this->_naughty_javascript_patterns_strict) . ')\K\(.*\)#uisU',
                    $str
                );
            }
        }

        return (string) $str;
    }

    /**
     * @param string[] $patterns
     *
     * @return string
     */
    private function _naughtyJavascriptRegex(array $patterns): string
    {
        // INFO: "(?J)" allows the same group name in more than one regex
        return '#(?J)(?<!\p{L})(?:' . \implode('|', $patterns) . ')\s*\K\(.*\)#uisU';
    }

    /**
     * Encode the parentheses around every match of the regex (it has to match from the "(" to the ")", see "\K"): only
     * the part of the string up to its last ")" is searched, the rest is appended unchanged.
     *
     * <p>
     * <br />
     * INFO: No match can end after the last ")", but with the regex alone every keyword + "(" behind it is
     *       scanned to the end of the string for a ")" (quadratic runtime, e.g. for "eval(eval(eval(..."); PCRE
     *       only skips that scan by itself, if not more than ~500 KB follow (with "pcre.jit=1"). If PCRE fails,
     *       the whole string is neutralized, see "_failClosedNeutralize()".
     * </p>
     *
     * @param string $regex
     * @param string $str
     *
     * @return string
     */
    private function _replace_up_to_last_closing_parenthesis($regex, $str)
    {
        // no match can end after the last ")"
        $lastClosingParenthesis = \strrpos($str, ')');
        if ($lastClosingParenthesis === false) {
            return $str;
        }

        // INFO: no "$1" here, because a regex from "addNaughtyJavascriptPatterns()" can have its own groups
        $tmp = \preg_replace_callback(
            $regex,
            static function (array $matches): string {
                return '&#40;' . \substr($matches[0], 1, -1) . '&#41;';
            },
            (string) \substr($str, 0, $lastClosingParenthesis + 1)
        );
        if ($tmp === null) {
            return $this->_failClosedNeutralize($str);
        }

        return $tmp . \substr($str, $lastClosingParenthesis + 1);
    }

    /**
     * Add some strings to the "_evil_attributes"-array.
     *
     * <p>
     * <br />
     * INFO: These attributes are also removed if they have no value (e.g. "download").
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addEvilAttributes(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // reset
        $this->_cache_evil_attributes_regex_string = '';

        $strings = $this->_normalizeNames($strings);
        $this->_evil_attributes_regex = \array_merge(
            $strings,
            $this->_evil_attributes_regex
        );
        $this->_added_evil_attributes_regex = \array_merge($strings, $this->_added_evil_attributes_regex);

        $this->_rebuildEvilAttributesQuickChecksCache();

        return $this;
    }

    /**
     * Add some strings to the "_evil_html_tags"-array.
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addEvilHtmlTags(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // reset
        $this->_cache__evil_html_tags_str = '';

        $this->_evil_html_tags = \array_merge(
            $strings,
            $this->_evil_html_tags
        );

        return $this;
    }

    /**
     * Add some strings to the "_never_allowed_regex"-array.
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addNeverAllowedRegex(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $neverAllowedRegex = [];
        foreach ($strings as $key => $value) {
            if (\is_int($key)) {
                $neverAllowedRegex[(string) $value] = $this->_replacement;
                $this->_never_allowed_regex_without_replacement[(string) $value] = true;
            } else {
                $neverAllowedRegex[$key] = $value;
                unset($this->_never_allowed_regex_without_replacement[$key]);
            }
        }

        $this->_never_allowed_regex = $neverAllowedRegex + $this->_never_allowed_regex;

        $this->_rebuildNeverAllowedRegexCache();

        return $this;
    }

    /**
     * Remove some strings from the "_never_allowed_regex"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeNeverAllowedRegex(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // INFO: the regex is the key, the value is only the replacement (and the same for most of the regexes),
        //       so ['regex' => 'replacement'] (like for "addNeverAllowedRegex()") removes only "regex"
        //       and not every other regex with the same replacement
        foreach ($strings as $key => $value) {
            if (\is_string($key)) {
                unset($this->_never_allowed_regex[$key]);

                continue;
            }

            if (isset($this->_never_allowed_regex[$value])) {
                unset($this->_never_allowed_regex[$value]);

                continue;
            }

            // BC: a list of replacements
            $this->_never_allowed_regex = \array_filter(
                $this->_never_allowed_regex,
                static function ($replacement) use ($value) {
                    return $replacement !== $value;
                }
            );
        }

        $this->_rebuildNeverAllowedRegexCache();

        return $this;
    }

    /**
     * Add some strings to the "_never_allowed_on_events_afterwards"-array.
     *
     * <p>
     * <br />
     * INFO: You don't need this for new browser events: every attribute "on" + ASCII letters (e.g. "onclick", but
     *       also "ongesturestart" or a future event) is removed anyway. Use it for other names, or to disallow an
     *       event again, that was allowed via "removeNeverAllowedOnEventsAfterwards()".
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addNeverAllowedOnEventsAfterwards(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // reset
        $this->_cache_evil_attributes_regex_string = '';
        $this->_resetNeverAllowedOnEventsAfterwardsCache();

        $this->_never_allowed_on_events_afterwards = \array_merge(
            $strings,
            $this->_never_allowed_on_events_afterwards
        );

        foreach ($strings as $string) {
            unset($this->_allowed_on_event_attributes[\strtolower($string)]);
        }

        $this->_rebuildEvilAttributesQuickChecksCache();

        return $this;
    }

    /**
     * Add some strings to the "_never_allowed_str_afterwards"-array.
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addNeverAllowedStrAfterwards(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_never_allowed_str_afterwards = \array_merge(
            $strings,
            $this->_never_allowed_str_afterwards
        );

        return $this;
    }

    /**
     * Add some strings to the "_do_not_close_html_tags"-array.
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addDoNotCloseHtmlTags(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_do_not_close_html_tags = \array_merge(
            $this->_normalizeNames($strings),
            $this->_do_not_close_html_tags
        );

        return $this;
    }

    /**
     * Add some strings to the "_never_allowed_js_callback_regex"-array.
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addNeverAllowedJsCallbackRegex(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_never_allowed_js_callback_regex = \array_merge(
            $strings,
            $this->_never_allowed_js_callback_regex
        );

        return $this;
    }
    
    /**
     * Add some strings to the "_never_allowed_call_strings"-array.
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addNeverAllowedCallStrings(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_never_allowed_call_strings = \array_merge(
            $strings,
            $this->_never_allowed_call_strings
        );
        $this->_cache_never_allowed_url_schemes_regexes = [];
        $this->_cache_never_allowed_url_schemes = null;

        return $this;
    }

    /**
     * Remove some strings from the "_do_not_close_html_tags"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeDoNotCloseHtmlTags(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_do_not_close_html_tags = \array_diff_key(
            $this->_do_not_close_html_tags,
            $this->_findNames($this->_do_not_close_html_tags, $strings)
        );

        return $this;
    }

    /**
     * Add some strings to the "_naughty_javascript_patterns"-array.
     *
     * <p>
     * <br />
     * INFO: An entry is the name of a function (e.g. "myFunction") or a regex for it, so e.g. "$.ajax" must be escaped:
     *       "\$\.ajax". If the regex is not valid (e.g. "$("), it is used as text.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function addNaughtyJavascriptPatterns(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        foreach ($strings as $key => $string) {
            // INFO: one invalid regex (e.g. "$(") would break the regex for all patterns, so that every string with
            //       a "(" is neutralized; the "(" at the end is not needed, because it is always added to the pattern
            //
            // INFO: the regex must also be valid alone, because "a)(b" is only valid between the brackets of the
            //       combined regex, and there it would disable the other patterns (e.g. "eval")
            if (
                @\preg_match('#(?J)' . $string . '#u', '') === false
                ||
                @\preg_match($this->_naughtyJavascriptRegex([$string]), '') === false
            ) {
                $strings[$key] = \preg_quote(\rtrim($string, '( '), '#');
            }
        }

        $this->_naughty_javascript_patterns = \array_merge(
            $strings,
            $this->_naughty_javascript_patterns
        );

        return $this;
    }

    /**
     * Check if the "AntiXSS->xss_clean()"-method found an XSS attack in the last run.
     *
     * @return bool|null
     *                   <p>Will return null if the "xss_clean()" wasn't running at all.</p>
     */
    public function isXssFound()
    {
        return $this->_xss_found;
    }

    /**
     * Convert the names (with their keys) to lower case.
     *
     * <p>
     * <br />
     * INFO: The names of tags and attributes are case-insensitive in HTML. An entry can also be a regex, and there the
     * case can matter: "\d" is not "\D" and "[A-z]" is not "[a-z]". So an entry with a "\", "(" or "[" is not changed.
     * </p>
     *
     * @param string[] $names
     *
     * @return string[]
     */
    private function _normalizeNames(array $names): array
    {
        return \array_map(
            static function ($name): string {
                $name = (string) $name;

                return \strpbrk($name, '\\([') === false ? \strtolower($name) : $name;
            },
            $names
        );
    }

    /**
     * Get the entries of the list (with their keys) that are in the strings, too, see "_normalizeNames()".
     *
     * @param string[] $list
     * @param string[] $strings
     *
     * @return string[]
     */
    private function _findNames(array $list, array $strings): array
    {
        return \array_intersect_key(
            $list,
            \array_intersect($this->_normalizeNames($list), $this->_normalizeNames($strings))
        );
    }

    /**
     * Remove some strings from the "_evil_attributes"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeEvilAttributes(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // reset
        $this->_cache_evil_attributes_regex_string = '';

        $this->_evil_attributes_regex = \array_diff_key(
            $this->_evil_attributes_regex,
            $this->_findNames($this->_evil_attributes_regex, $strings)
        );
        $this->_added_evil_attributes_regex = \array_diff_key(
            $this->_added_evil_attributes_regex,
            $this->_findNames($this->_added_evil_attributes_regex, $strings)
        );

        $this->_rebuildEvilAttributesQuickChecksCache();

        return $this;
    }

    /**
     * Remove some strings from the "_evil_html_tags"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeEvilHtmlTags(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // reset
        $this->_cache__evil_html_tags_str = '';

        $this->_evil_html_tags = \array_diff_key(
            $this->_evil_html_tags,
            $this->_findNames($this->_evil_html_tags, $strings)
        );

        return $this;
    }

    /**
     * Remove some strings from the "_never_allowed_on_events_afterwards"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * <br />
     * INFO: A removed event (e.g. "onAbort") is also allowed as an attribute ("onabort=..."), only names that
     *       are on the list can be allowed. All other "on" + ASCII letters attributes are always removed.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeNeverAllowedOnEventsAfterwards(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        // reset
        $this->_cache_evil_attributes_regex_string = '';
        $this->_resetNeverAllowedOnEventsAfterwardsCache();

        $removed = $this->_findNames($this->_never_allowed_on_events_afterwards, $strings);

        $this->_never_allowed_on_events_afterwards = \array_diff_key(
            $this->_never_allowed_on_events_afterwards,
            $removed
        );

        // INFO: also keep these event handler attributes in "_remove_event_handler_attributes()"
        foreach ($removed as $string) {
            $this->_allowed_on_event_attributes[\strtolower($string)] = true;
        }

        $this->_rebuildEvilAttributesQuickChecksCache();

        return $this;
    }

    /**
     * Remove some strings from the "_never_allowed_str_afterwards"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeNeverAllowedStrAfterwards(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_never_allowed_str_afterwards = \array_udiff($this->_never_allowed_str_afterwards, $strings, 'strcasecmp');

        return $this;
    }

    /**
     * Remove some strings from the "_never_allowed_call_strings"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeNeverAllowedCallStrings(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_never_allowed_call_strings = \array_udiff($this->_never_allowed_call_strings, $strings, 'strcasecmp');
        $this->_cache_never_allowed_url_schemes_regexes = [];
        $this->_cache_never_allowed_url_schemes = null;

        return $this;
    }

    /**
     * Remove some strings from the "_never_allowed_js_callback_regex"-array.
     *
     * <p>
     * <br />
     * WARNING: Use this method only if you have a really good reason.
     * </p>
     *
     * @param string[] $strings
     *
     * @return $this
     */
    public function removeNeverAllowedJsCallbackRegex(array $strings): self
    {
        if ($strings === []) {
            return $this;
        }

        $this->_never_allowed_js_callback_regex = \array_diff(
            $this->_never_allowed_js_callback_regex,
            \array_intersect($strings, $this->_never_allowed_js_callback_regex)
        );

        return $this;
    }

    /**
     * Set the replacement-string for not allowed strings.
     *
     * @param string $string
     *
     * @return $this
     */
    public function setReplacement($string): self
    {
        $defaultNeverAllowedRegex = $this->_getDefaultNeverAllowedRegex($this->_replacement);
        // INFO: also the default rules with another replacement, see "addNeverAllowedRegex()"
        $customNeverAllowedRegex = \array_diff_assoc($this->_never_allowed_regex, $defaultNeverAllowedRegex);
        $removedNeverAllowedRegex = \array_diff_key($defaultNeverAllowedRegex, $this->_never_allowed_regex);

        $this->_replacement = (string) $string;
        $this->_replacement_quoted = \addcslashes($this->_replacement, '\\$');

        // INFO: a regex with another replacement than "$this->_replacement" is matched ungreedy, so with the old
        //       replacement e.g. "secret=.+" would only remove the first char of the value
        foreach (\array_intersect_key($this->_never_allowed_regex, $this->_never_allowed_regex_without_replacement) as $regex => $replacement) {
            $customNeverAllowedRegex[$regex] = $this->_replacement;
        }

        $this->_initNeverAllowedStr();
        $this->_initNeverAllowedRegex();

        if ($removedNeverAllowedRegex !== []) {
            $this->_never_allowed_regex = \array_diff_key($this->_never_allowed_regex, $removedNeverAllowedRegex);
        }

        if ($customNeverAllowedRegex !== []) {
            // INFO: no "array_merge()", it would renumber a regex like "123" (PHP uses an integer as the key)
            $this->_never_allowed_regex = $customNeverAllowedRegex + $this->_never_allowed_regex;
        }

        if ($removedNeverAllowedRegex !== [] || $customNeverAllowedRegex !== []) {
            $this->_rebuildNeverAllowedRegexCache();
        }

        return $this;
    }

    /**
     * Set the option to preserve content inside "pre" and "code" tags.
     *
     * <p>
     * <br />
     * WARNING: Enable this only if you explicitly want literal code-like text in "pre" / "code" blocks to remain untouched.
     * <br />
     * Only text is preserved: a block with a tag or an attribute that the filter would change, and all blocks behind malformed
     * html (e.g. a tag with broken quotes), are sanitized as usual. Use the output only as html content, not in an attribute.
     * </p>
     *
     * @param bool $bool
     *
     * @return $this
     */
    public function setKeepPreAndCodeTagContent($bool): self
    {
        $this->_keep_pre_and_code_tag_content = (bool) $bool;

        return $this;
    }

    /**
     * Set the option to stripe 4-Byte chars.
     *
     * <p>
     * <br />
     * INFO: use it if your DB (MySQL) can't use "utf8mb4" -> preventing stored XSS-attacks
     * <br />
     * INFO: The chars (e.g. emojis) are removed from every string, also if no XSS was found. Only removing these chars
     *       is no XSS, so "isXssFound()" still returns "false" in this case.
     * </p>
     *
     * @param bool $bool
     *
     * @return $this
     */
    public function setStripe4byteChars($bool): self
    {
        $this->_stripe_4byte_chars = (bool) $bool;

        return $this;
    }

    /**
     * XSS Clean
     *
     * <p>
     * <br />
     * Sanitizes data so that "Cross Site Scripting" hacks can be
     * prevented. This method does a fair amount of work but
     * it is extremely thorough, designed to prevent even the
     * most obscure XSS attempts. But keep in mind that nothing
     * is ever 100% foolproof...
     * </p>
     *
     * <p>
     * <br />
     * <strong>Note:</strong> Should only be used to deal with data upon submission.
     *   It's not something that should be used for general
     *   runtime processing.
     * </p>
     *
     * @see http://channel.bitflux.ch/wiki/XSS_Prevention
     *    Based in part on some code and ideas from Bitflux.
     * @see http://ha.ckers.org/xss.html
     *    To help develop this script I used this great list of
     *    vulnerabilities along with a few other hacks I've
     *    harvested from examining vulnerabilities in other programs.
     *
     * @param string|string[] $str
     *                             <p>input data e.g. string or array of strings</p>
     *
     * @return string|string[]
     *
     * @phpstan-param string|string[] $str
     * @phpstan-return ($str is string ? string : string[])
     */
    public function xss_clean($str)
    {
        // reset
        $this->_xss_found = null;

        // check for an array of strings
        if (\is_array($str)) {
            // also for an empty array: "xss_clean()" did run, so "isXssFound()" returns false and not null
            $this->_xss_found = false;

            foreach ($str as &$value) {
                /* @phpstan-ignore-next-line | _xss_found is maybe changed via "xss_clean" */
                if ($this->_xss_found === true) {
                    $alreadyFoundXss = true;
                } else {
                    $alreadyFoundXss = false;
                }
                
                $value = $this->xss_clean($value);

                /* @phpstan-ignore-next-line | _xss_found is maybe changed via "xss_clean" */
                if ($alreadyFoundXss === true) {
                    $this->_xss_found = true;
                }
            }

            return $str;
        }

        // remove the 4-byte chars (if needed) before the checks, so that they are also removed if there isn't any XSS
        // attack (the original string is returned then), and so that the checked string is the returned one
        $strTmp = $this->_strip_4byte_chars((string) $str);
        if ($strTmp !== (string) $str) {
            $str = $strTmp;
        }

        $old_str_backup = $str;

        // the results of the nested calls are only valid for this call (the settings can be changed afterwards)
        if ($this->_nested_clean_depth === 0) {
            $this->_cache_nested_clean = null;
            $this->_cache_nested_clean_bytes = null;
            $this->_cache_nested_clean_max_bytes = \min(
                self::MAX_NESTED_CLEAN_CACHE_BYTES,
                \max(self::MIN_NESTED_CLEAN_CACHE_BYTES, \strlen((string) $str))
            );
        }

        try {
            // process
            $this->_script_tag_removal_passes = 0;
            $this->_main_loop_passes = 0;
            $iterations = 0;
            do {
                $this->_guardAgainstNonConvergingLoop($iterations, __METHOD__);
                $old_str = $str;
                $str = $this->_do($str);
            } while (
                $old_str !== $str
                &&
                // INFO: otherwise only plain text is left ("_failClosedPlainText()"), and "_do()" would just decode
                //       it again and again (e.g. one layer of "%%:3A3A" per call)
                $this->_main_loop_passes <= self::MAX_MAIN_LOOP_PASSES
            );
            $str_checked = $str;

            // A raw ESC byte is removed by the cleaning above, but on pages decoded as ISO-2022-JP the browser
            // also drops its escape sequences ("ESC ( B", "ESC ( J", "ESC ( I", "ESC $ @", "ESC $ B"), so that e.g.
            // "<scr\x1B(Bipt>" becomes "<script>" there. So we must not return the original (unchecked) bytes in
            // this case. Other ESC sequences (e.g. ANSI colors "ESC [ 32 m") are shown as U+FFFD, so they are kept.
            if (
                \strpos((string) $old_str_backup, "\x1B") !== false
                &&
                \preg_match('/\x1B[($]/', (string) $old_str_backup) !== 0
            ) {
                $this->_xss_found = true;
            }

            // keep the old value, if there wasn't any XSS attack
            if ($this->isXssFound() !== true) {
                $str = $old_str_backup;

                // INFO: the filters ran on the normalized and decoded copy, in which e.g. "&quot;", "%3E" or a no-break
                //       space became a quote, a ">" or a space, so that in the original (which the browser gets) a tag
                //       or an attribute value can end somewhere else: the attribute filters depend on that, so they
                //       must not find anything in the original, too
                $str_original = (string) $old_str_backup;
                if ($str_original !== $str_checked) {
                    $strTmp = $this->_remove_attributes_from_original($str_original);
                    if ($strTmp !== $str_original) {
                        // removing the attributes formed new ones: fail closed (so that the recursion is limited)
                        if ($this->_remove_attributes_from_original($strTmp) !== $strTmp) {
                            $strTmp = $this->_failClosedNeutralize($strTmp);
                        }

                        $str = $this->xss_clean($strTmp);
                        $this->_xss_found = true;
                    }
                }
            }

            // INFO: the next two steps are not for a nested "xss_clean()"-call, its result (e.g. an attribute value) is
            //       a part of the string that is checked here, and it does not end there
            if (
                $this->_nested_clean_depth === 0
                &&
                /* @phpstan-ignore-next-line | the input is not checked against the phpdoc type (e.g. an int) */
                \is_string($str)
                &&
                \strpos($str, '<') !== false
            ) {
                // encode the html-tags that are still open at the end of the returned string
                $strTmp = $this->_encode_open_html_tags($str);
                if ($strTmp !== $str) {
                    $this->_xss_found = true;
                    $str = $strTmp;
                }

                // A "<" as the last char is no tag for "_sanitize_naughty_html()" (there is nothing behind it), but the
                // page continues behind the returned string: if the next output starts with a tag name, e.g. a second
                // cleaned string like 'script src=//example.com/x.js>', then both form a tag that neither call has
                // seen. So it's encoded like every other tag that is still open at the end of the string (e.g. "<b"),
                // also if nothing else was found and the original string would be returned.
                if (\substr($str, -1) === '<') {
                    $this->_xss_found = true;
                    $str = \substr($str, 0, -1) . '&lt;';
                }
            }

            // The filters keep a title like "JavaScript: The Good Parts", but the browser runs it as code, if it is the URL of
            // a link, and the text does not show if that is harmless (e.g. "javascript: Foo" shows the variable "Foo" as
            // html). So a returned string that starts with "javascript:" is always reported as XSS, no matter what is behind
            // it, and the ":" is replaced: then it is no URL scheme anymore, also if something removes the whitespace. A
            // "javascript :" is no URL scheme for the browser, but it is one if the html is compressed after that.
            //
            // The same applies to the other never allowed URL schemes: only words behind e.g. "vbscript:" are kept by the
            // filters, but words are also code (e.g. "vbscript: msgbox 1").
            //
            // INFO: the text from "setReplacement()" is not used here, it could form a new URL with the text behind it
            if (
                $this->_nested_clean_depth === 0
                &&
                $this->_never_allowed_call_strings !== []
            ) {
                // Match leading URL whitespace and control characters,
                // including their supported encoded representations.
                //
                // INFO: one regex per scheme, because one regex for all of them is too large for PCRE, if some schemes are
                //       added via "addNeverAllowedCallStrings()": then every string would be reported
                if ($this->_cache_never_allowed_url_schemes_regexes === []) {
                    foreach ($this->_never_allowed_call_strings as $call) {
                        $this->_cache_never_allowed_url_schemes_regexes[] = '#^((?:[\x00-\x20]|' . self::ENCODED_URL_LEADING_CHARS_REGEX . ')*+'
                            . $this->_never_allowed_call_string_encoded_regex($call) . ')'
                            . '(?:[\x00-\x20]|' . self::ENCODED_URL_LEADING_CHARS_REGEX . ')*+' . self::ENCODED_COLON_REGEX . '#i';
                    }
                }

                $strTmp = \preg_replace($this->_cache_never_allowed_url_schemes_regexes, '$1 -', (string) $str);

                if ($strTmp === null) {
                    // PCRE failed: fail closed (with the "- " from below)
                    $strTmp = '- ' . $this->_failClosedNeutralize((string) $str);
                }

                // The string that is returned is always checked, also if the ":" was already replaced.
                //
                // INFO: the decoded string is never returned, because it can contain new html-tags, and the "- " in front of
                //       the string is no part of a URL scheme, no matter how often it is decoded
                if (
                    $this->_isEncodedNeverAllowedUrl($strTmp)
                    ||
                    ($strTmp === (string) $str && $this->_isEncodedNeverAllowedUrl((string) $str_checked))
                ) {
                    $strTmp = '- ' . $strTmp;
                }

                if ($strTmp !== (string) $str) {
                    $this->_xss_found = true;
                    $str = $strTmp;
                }
            }

            return $str;
        } finally {
            // the caches are not needed anymore (and must not keep e.g. the values of a big document after the call,
            // also if a loop guard threw an exception)
            //
            // INFO: the clones of the nested calls are dropped after their call, so only this instance matters
            if ($this->_nested_clean_depth === 0) {
                $this->_cache_nested_clean = null;
                $this->_cache_nested_clean_bytes = null;
                $this->_cache_js_removal_unchanged_tags = null;
            }
        }
    }
}
