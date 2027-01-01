# Changelog

### 4.2.6 (2026-12-31)

**Security release:** please update, if you use a string from "xss_clean()" as a link (e.g. in `href`), or if you only check "isXssFound()" and then use the original string. Thanks to [Inanna Malick](https://github.com/inanna-malick) for the report, and for the review of the fix!

- fix: the returned string never starts with "javascript:" (plain or encoded) anymore, and "isXssFound()" is always true for such a string. Since 4.2.2, text that looks like a title was kept and not reported, but the browser runs it, if the string itself is used as a link, e.g. `javascript: foo: break foo ; ...`, `javascript: 0 in%0bwindow ? ...` or `javascript: Foo` (shows the variable "Foo" as html). Older versions, also 4.1.x, only kept it, if there are only words behind the ":", e.g. `javascript: Foo`. Links in cleaned html were not affected
- fix: this is also checked for an object with "__toString()", if PCRE fails and with every "setReplacement()"
- fix: a "javascript:" that is encoded more than once, e.g. `javascript&amp;colon; Foo` or `javascript%253A Foo`, is also found, because the application can decode the string again. This works for html entities, URL encoding and "%u003A", no matter in which order they are decoded and also if only some chars are decoded, e.g. `javascript&amp;#58&#49;` with "htmlspecialchars_decode()". The string gets a "- " in front of it, the decoded text is never returned
- fix: this also works for a string with spaces or control chars in the "javascript:", e.g. `javascript : Foo`. The browser does not run it, but many simple functions that compress html remove whitespace, and then it is a "javascript:" URL
- fix: the same applies to the other never allowed URL schemes at the start of the string ("vbscript:", "vbs:", "jscript:", "wscript:", "livescript:", "mocha:", "jar:", "applescript:", "view-source:", "behavior:" and the ones from "addNeverAllowedCallStrings()"). Only words behind such a scheme were kept and not reported, but words are also code, e.g. `vbscript: msgbox 1` or `jscript: name` in old browsers
- fix: three places did not fail closed, if PCRE failed. The attributes of "<a>" and "<img>" were not filtered, if a quoted value with "<", ">" or `\"` had more chars than "pcre.backtrack_limit" (1 million by default), so that e.g. "id" and "name" were kept and not reported (no event handlers, "style" or "javascript:" URLs: other filters remove them). After a call with a very low "pcre.backtrack_limit", the same instance did not find e.g. `java&#10;script:` in text anymore. And the check for "data:" URLs with encoded chars could be skipped
- tests: most regex calls of the class (63 of 94) fail once, and this must never be taken for "nothing found"
- docs: "xss_clean()" does not validate URLs, so the application must do that separately, with its own rules for the place where the URL is used
- docs: "xss_clean()" does not clean or report the keys of an array, only the values. This is not new, but it was not documented
- tests: the browser tests use cleaned strings as links, also in compressed html

**Compatibility, titles:** this also changes harmless titles, but only at the start of the string: "JavaScript: The Good Parts" and "JavaScript : The Good Parts" are now "JavaScript - The Good Parts", "JavaScript%3A The Good Parts" is now "- JavaScript%3A The Good Parts" and "isXssFound()" is true, because nobody can tell such a title from code. The same applies to the other schemes, if only words are behind them: e.g. "Mocha: tests" is now "Mocha - tests" (with other chars, e.g. "Mocha: tests.", the text was already removed before). Titles behind other text or html, e.g. `<p>JavaScript: The Good Parts</p>`, are not changed. A string is also reported, if it is not clear after the first 256 bytes (without the spaces and newlines in front of the text) or after 256 encoded chars that it is no "javascript:", e.g. "%20%20%20...". `removeNeverAllowedCallStrings(['javascript'])` turns this off for "javascript:", but do not use it for html from a user: then a link like `<a href="javascript: Foo">` is kept, too.

### 4.2.5 (2026-12-27)

- Laravel: projects with Laravel can install anti-xss 4.2 without an alias in their "composer.json", because "voku/portable-ascii" 2.1.2 is allowed, next to 3.x. Before, Composer kept them on 4.1.x. The filter gives the same results with both versions, and the slugs of Laravel stay the same. For all other projects nothing changes

### 4.2.4 (2026-12-25)

- fix: "addNeverAllowedRegex()" also takes a list, e.g. `['foo123']`: a match is replaced with the replacement from "setReplacement()", also if that is set later. Before, every "0" in the text was replaced instead (#260, #265)
- fix: "addNeverAllowedRegex()" can change the replacement of a regex that was already added or is a default one, e.g. `['<!--' => '[comment]']`: before, the new replacement was ignored (#260). "setReplacement()" keeps it, too (#264)
- fix: "removeNeverAllowedOnEventsAfterwards()" (#261), "removeEvilHtmlTags()" (#262) and "removeEvilAttributes()" (#264) find a name in any case, e.g. "onabort" for "onAbort" or "STYLE" for "style": before, such a call did nothing. So check your calls: if the case was different until now, the event handler, tag or attribute is allowed after the update
- fix: "removeNeverAllowedCallStrings()", "removeNeverAllowedStrAfterwards()", "addDoNotCloseHtmlTags()" and "removeDoNotCloseHtmlTags()" find a name in any case, too, and `addEvilAttributes(['SRCDOC'])` uses the same checks as "srcdoc". So `<B` is also kept after `addDoNotCloseHtmlTags(['b'])` (#266)
- fix: "addDoNotCloseHtmlTags()" works for names with a digit, a "-", "_" or ".", e.g. "h1" or "my-tag" (#266)
- fix: "addNeverAllowedCallStrings()" works for names like "web+foo": before, the string was used as a regex, so that "web+foo:" was never found (#266)
- fix: "addNaughtyJavascriptPatterns()" works for a regex, e.g. `['\$\.ajax']` for "$.ajax(...)", also if it has groups: before, "eval(1)" lost its "1" then (#266). An entry that is no valid regex, e.g. "$(" or "foo[]", is used as text: before, a string with it was encoded completely, with PHP warnings (#268)
- fix: more than one regex with a back reference (e.g. "\1") or a named group can be used in "addNeverAllowedRegex()": before, such a regex was never found or everything was encoded (#266)
- fix: "setReplacement()" works for strings like "US$1", "\0" or "404": before, a part of the removed string was inserted again or the char in front of it was lost (#266)
- fix: no PHP warnings for names with less than three chars in "addNeverAllowedOnEventsAfterwards()" (#266)

### 4.2.3 (2026-12-24)

- fix: harmless attributes without quotes or without a value are kept in "a", "img", "audio", "video" and "source" tags (e.g. `<img src=a.png width=96>` or `<a href="/a.pdf" download>`): before, only the quoted attributes were kept and the input was reported as XSS. All attributes of the tag have to be harmless, and "id" and "name" still need quotes
- fix: a tag with only harmless attributes is not changed anymore because of a space before the ">" or a repeated attribute (e.g. `<a href="/x" >`), and it is not reported as XSS
- fix: a "data:" address in the "href" / "src" of these tags is also removed if some of its chars are encoded, or if a quoted value in front of it contains a ">" (images like "data:image/png;base64,..." in the "src" are still kept)
- fix: attributes from "addEvilAttributes()" are also removed if they have no value, from every tag (e.g. `<p download>`)
- fix: the "href" / "src" of these tags is also checked in a new line, directly behind another attribute, with whitespace in front of the "=" and behind a similar name (e.g. "data-href")
- fix: text in "data-href" / "data-src" is not taken for a link anymore, e.g. `<a data-href="window.foo" href="/x">` is kept
- tests: add the html from the test suites of three other sanitizers (OWASP Java HTML Sanitizer, OWASP AntiSamy and HtmlSanitizer for .NET), also as a browser test

### 4.2.2 (2026-12-23)

- fix: "setStripe4byteChars(true)" removes the 4-byte chars (e.g. emojis) from every returned string: before, they were kept if no XSS was found, because the original string was returned (this option is disabled by default)
- fix: a string that starts with "javascript:" (also behind an encoded control char) is only kept as text if the words behind it are no code (a title like "JavaScript: The Good Parts" is still kept)
- fix: a text like "JavaScript: basics" is kept between html tags (e.g. `<li>JavaScript: basics</li>`), in attributes that are only shown as text (e.g. "title" and "alt") and with punctuation: before, the text and a part of the next tag were removed
- fix: "xmp", "noembed", "noframes" and "template" tags without an end tag are encoded, otherwise they hide the rest of the page (use "addDoNotCloseHtmlTags()" to keep them)
- change: the html tags "usermedia", "install" and "fencedframe" are encoded by default (use "removeEvilHtmlTags()" to allow them)
- fix: "setKeepPreAndCodeTagContent(true)" preserves only the text of "pre" and "code" blocks: a block with a tag or an attribute that the filter would change, and all blocks behind malformed html, are now sanitized as usual (this option is disabled by default)
- fix: the text of an attribute value stays a part of this value: correctly escaped chars (e.g. `&quot;` or `%22` in a quoted value, `&#32;` or `&gt;` in an unquoted value) were decoded without escaping them again, so that the rest of the text could become new attributes of the tag; the same is fixed for a text that ends with a removed name (e.g. `title="... style="`) and for a text like `data:` or `document.` in another attribute of a link or image
- change: if something was removed, an unquoted value with encoded chars can be returned in quotes (e.g. `title=a&#32;b` => `title="a&#32;b"`), and a `href` / `src` is no longer emptied because of the text of another attribute

### 4.2.1 (2026-12-18)

- fix: the Composer dist archive no longer ships "infection.json5.dist" and "phpunit9.xml"

### 4.2.0 (2026-12-17)

## **anti-xss 4.2 – What's changed?**

- **Security hardening:** Fixed multiple XSS filter bypasses, including malformed HTML, encoded URLs, nested attributes, and unexpected PCRE failures.
- **Denial-of-service protection:** Eliminated quadratic processing in several code paths and bounded sanitization loops.
- **Lower memory consumption:** Significantly reduced memory usage when processing large or malicious inputs.
- **Fewer false positives:** Preserve harmless HTML, custom elements, multilingual text, and ordinary text that previously triggered XSS detection.
- **More accurate HTML processing:** Improved attribute and tag handling based on browser tokenizer rules.
- **Less technical debt:** Removed internal workarounds by upgrading to `portable-utf8 ^7.0` and `portable-ascii ^3.0`.
- **Better quality assurance:** Added extensive fuzz testing, security regression tests, differential testing, and runtime and memory limits.

**Breaking changes:** Unsafe URL attributes are now cleared entirely, `srcdoc` is blocked by default, and incomplete HTML markup is neutralized.

The goal is simple: **Reject malicious input without destroying legitimate content or exhausting server resources.**

**PS:** The following detailed changelog was generated by AI agents. Less duplicated code, fewer bugs, more tests — that's the kind of AI-generated code I actually want. 😜

#### Upgrade Notes

- **New dependency versions (#232):** Requires `voku/portable-utf8` `^7.0` (was `~6.1.0`) and now also `voku/portable-ascii` `^3.0` directly (plus their new data packages `voku/portable-utf8-emoji-data` and `voku/portable-ascii-mapping-data`). PHP >= 7.1 as before.
- **Laravel:** `illuminate/support` (Laravel 13) still requires `voku/portable-ascii` `^2.0.2`, so Composer keeps Laravel projects on anti-xss 4.1.x until Laravel allows portable-ascii 3.
- **Far fewer "non-converging sanitization loop" exceptions:** Input that needs more than 10 passes of the main filter loop (e.g. `windowwindow.location.location` nested more than 10 times) is reduced to plain text and reported as XSS. Other internal loops keep their limit of 100 passes, so crafted input (e.g. more than 100 nested script tags) can still throw this `RuntimeException`.
- **Stored or compared output:** Review the behavior changes below if you compare or store `xss_clean()` output.

#### Behavior Changes

- **Quoted `href` / `src` with XSS (also e.g. `xlink:href`):** The value is emptied (or set to `setReplacement()`). Before, only the dangerous part was removed and the rest could still be a working URL, e.g. `href="javascript&colon;x=1//evil.example"` → `href="//evil.example"`. Other attributes (e.g. `title`, `data-src`) keep what is left, as before.
- **`srcdoc`:** Removed instead of cleaned, also on allowed iframes (`removeEvilHtmlTags(['iframe'])`). `removeEvilAttributes(['srcdoc'])` allows it again.
- **Unclosed markup at the end:** A string that ends with `<` or inside a tag is changed and reported (`a <` → `a &lt;`).
- **Named entities:** Decoded only with their `;` (a bare name elsewhere in the string no longer decodes e.g. `&COLON;`).
- **Evil attributes without quotes:** The rules of the HTML tokenizer decide what the value is, e.g. for `<b form form=1 =2>`.

#### Security: XSS Filter Bypasses

- **Unquoted attribute values:** If a value contained something like a quoted attribute (e.g. an entity-encoded `data:text/html;base64` link with `#x='y'` behind it), the entities of the tag were not decoded at all and the URL was returned unchanged.
- **`srcdoc` in text next to HTML tags:** If the application prints such text into an attribute of an `<iframe>`, the browser decodes every escaped tag in it again. It is now removed wherever an attribute name can start.
- **PCRE failure in the entity decoding:** A quoted value of ~1 MB (or a bare word of ~500 kB) exhausted `pcre.backtrack_limit`, which was taken for "no more attributes". It fails closed now.
- **URL schemes:** Every character can be a numeric character reference, with tabs / newlines (also encoded) between them (`j&#97;vascript:`, `java&#13;script:`).
- **Numeric references without `;`:** Terminated before invalid UTF-8 bytes are removed (`&#58\xE9...` on a Windows-1252 page).
- **XHTML pages:** Evil tags with a non-ASCII XML namespace prefix are checked like `<x:script>`, and event handlers are removed from tags with non-ASCII names.
- **`>` in a quoted value:** Evil attributes behind it are removed, too (`<p title=">" style="...">`).
- **Already removed attributes:** Values are checked as they are in the tag. Before, they were checked without the attributes removed in front of them, so an encoded `javascript:` could stay.
- **Original string:** The attribute filters also run on it, if only the decoded copy was clean (e.g. `<p a=&quot; ongesturestart=... b=&quot;>`).
- **Without ext-mbstring:** Raw form feeds / vertical tabs are handled as whitespace. Before, they were deleted before the filters ran (`<img\fsrc=x\fonerror=...>` was returned unchanged).
- **Encoded or split payloads:** `data:` URLs with a tab-split `base64` in front of a space, and encoded script tags with a numeric character reference in their name, are detected.
- **Markup that is still open at the end of the output:** Tags, a trailing `<`, bogus comments, comments and CDATA sections are encoded and reported (e.g. `<a &gt;`, `<b title='>`, `a<![x&gt;`). The page continues behind the string, so the browser would close them only at the next `>` of the page. Closed ones (e.g. `<![endif]>`, `<?x?>`) are kept.

#### Security: Denial of Service

- **One layer or item per pass:** Bare entity names (`&amp &aMp;aMp;...`), repeated evil attributes (`form=x form=x ...`), adjacent event names (`oncutoncut...`), nested script tags and leading Windows-1252 BOMs could need minutes of CPU for < 100 kB. Nested attribute values were cleaned again in every pass; these results are cached per call now.
- **Main loop:** Limited to 10 passes per `xss_clean()` call (before: 100 per loop, multiplied by nested loops).
- **One tag with many attributes:** The attributes are found in one pass (26 kB needed 20 seconds).
- **Many quoted values with a long run of `<`:** Evil attributes are removed in one linear pass (400 kB needed 9.6 seconds).
- **`style` attributes:** The regex needed quadratic time with the PCRE of PHP < 7.3 (512 kB: 29.7 s → 0.16 s).
- **ReDoS:** Fixed in the script-tag (regression from 4.1.47), `data:`, `src="...js"` and `eval(` rules, and without PCRE JIT for long attribute names, unclosed `<!--` and repeated `href=` / `src=`.
- **Memory amplification (regressions from 4.1.47):** A tag with many `<` needed ~66x its size, one with many `&name` ~40x.

#### Performance

- **Less memory for large inputs (#233):** At 128 kB, PHP 8 needs 21.3 instead of 37.5 bytes per input byte, PHP 7.1 29.4 instead of 53.5. The worst inputs at 2 MB need 20.0 instead of 31.2. The output is unchanged.

#### Bug Fixes: Fewer False Positives

- **`>` in a quoted value:** No longer ends `<a>`, `<img>`, `<audio>`, `<video>` and `<source>` (e.g. `<img src="a.png" alt="a > b">`).
- **`<` + whitespace:** Is text, as in the HTML tokenizer (`a < (b)`, `<p>1 < 2</p>`). This also keeps e.g. zero-width joiners next to it.
- **Tag names that only start with an evil tag name:** Are other elements (`<header>`, `<metadata-list>`, `<styled-box>`).
- **Harmless attributes:** No longer cut out of the rest of the tag (`<img src="a.png" data-src="a.png">` stays as it is), and the rest is not glued together to a new attribute.
- **Event names as words in text (#235, thanks to the test cases of the `a-sadr/anti-xss` fork):** "the onload event handler" is no longer removed and reported just because a tag follows later in the string. The name is still removed in a tag, with `=` or `(...)` behind it, at the end of the string, or as a quoted attribute value.

#### Bug Fixes: API

- **`isXssFound()`:** Is `false` (not `null`) after cleaning an empty array.
- **`addEvilAttributes()`:** An evil attribute added as a regex with a group (e.g. `data(x|y)evil`) is removed with its quoted value. Before, the value was left in the tag.

#### Internal & QA

- **Removed workarounds (#232):** The fixed `voku/portable-utf8` / `voku/portable-ascii` methods are called instead of local copies (BOM runs, nested URL-encoded control characters, `%uXXXX` decoding, invalid UTF-8, form feed without mbstring). PCRE failures in them are still neutralized and reported (fail closed).
- **New `FuzzTest`:** Seeded random HTML must come out without anything executable, also when PCRE fails. Random inputs must need linear time and memory. Harmless HTML and text must be returned unchanged and not reported. `ANTI_XSS_FUZZ_SEED` (a number or `random`) and `ANTI_XSS_FUZZ_RUNS` (a multiplier) run other or more inputs.
- **Regression tests:** Added for the fixes above. The differential corpus (2000 inputs) was regenerated and every changed result reviewed.

### 4.1.50 (2026-11-19)

- security: "xss_clean()" fails closed, if PCRE fails (e.g. "pcre.backtrack_limit" exhausted, also with "pcre.jit" disabled): before, e.g. "pcre.jit=0" + "pcre.backtrack_limit=1" returned '<script>alert(1)</script>' unchanged with "isXssFound() === false", because a failed "preg_replace()" erased the string before the backup (also inside "portable-utf8", e.g. "UTF8::rawurldecode()" / "UTF8::remove_invisible_characters()"), and other steps kept the unfiltered string ("$tmp ?? $str"); every PCRE call on the cleaning path was checked: a failed guard now runs its step, a failed removal uses a non-regex fallback ("_failClosedRemoveAttributesByName()" or the one terminal fallback "_failClosedNeutralize()": decode character references, remove ":", "+" and control chars, HTML-encode everything incl. every remaining "&", so that the result has no tag and no URL scheme, also in a quoted attribute), the "portable-utf8" calls are checked via "preg_last_error()", and "%uXXXX" is decoded without PCRE (a failure in "portable-utf8" there was hidden by a later successful PCRE call)
- tests: add "PcreFailureTest" (every "pcre.jit" 0 / 1 + "pcre.backtrack_limit" 1 - 1000 setting in a separate PHP process, also for the code coverage; the existing test only used a tight limit with the JIT enabled, which hides most failures) and direct tests of the fail-closed fallbacks
- security: remove every event handler attribute ("on" + ASCII letters as attribute name, e.g. "ongesturestart", "onwebkitmouseforcedown" or a future event), not only the names on "_never_allowed_on_events_afterwards"; the attributes are found with the rules of the HTML tokenizer (from every possible start tag), so text and attribute values like 'title="onreading mode"', 'data-onclick' or "on:click" are kept (WebKit gesture / force-touch events were not on the list and stayed executable in Safari)
- security: with the old list, 264 - 281 (depending on the payload) of 514 event names known to the specs and browser engines survived "xss_clean()"; now none does (checked in PHP and in Chromium, also for random unknown names)
- fix: an event name directly after a "-" is not removed from text and attribute names anymore (e.g. 'data-onclick="..."' was changed to 'data-="..."', 'aria-onfocus-hint' to 'aria--hint')
- breaking (security): unknown "on..." attributes with a value are removed now, e.g. '<x onxxx=1>' (they were kept as unknown names before); "removeNeverAllowedOnEventsAfterwards()" still allows the removed names
- tests: add "EventHandlerAttributeTest" (contract, syntax variations, seeded random event names, parser contexts, public API, runtime budget / fail-closed fallback), benign content cases and a Chromium browser test ("tests/browser/event-handler-attributes.php", also in CI)
- tests: add "tests/fixtures/browser-event-handlers.txt" (514 names, generated from pinned upstream revisions by "build/event-handlers/extract.py") as a test resource; the runtime list is unchanged; names that start with "on" but are not "on" + ASCII letters are listed there as "excluded" (currently none), so that a new one shows up in the check
- tests: regenerate the differential corpus (18 of 2000 results changed, all reviewed)

### 4.1.49 (2026-11-18)

- fix regression from 4.1.47: harmless HTML from Microsoft Word / Excel (e.g. "<o:Title>", "<x:Selected/>", "<x:Header>", "<x:FormulaHidden/>") was encoded and reported as XSS; a tag with an XML namespace prefix is now only treated as an evil tag, if its local name is exactly the (lowercase) evil tag name (e.g. "<x:script>")
- fix regression from 4.1.47: ANSI color codes (e.g. "ESC [ 32 m") were removed and reported as XSS; only the ISO-2022-JP escape sequences ("ESC (" and "ESC $") are treated as XSS now
- tests: add a regression test for harmless real-world content (unchanged + not reported as XSS, like in 4.1.46)
- tests: the browser tests initialize their "payload executed" flags before any payload is rendered
- tests: add a deterministic differential corpus (2,000 seeded inputs, compared with the results of 4.1.48 / 4.1.47)
- ci: raise the Infection gate for changed lines from 65% to 70% MSI (measured: 73.7% for 4.1.47, 97% for 4.1.48)

### 4.1.48 (2026-11-18)

- security: fix a memory-amplification (denial of service) regression from 4.1.47: the event-handler removal needed ~150x and the html-tag scan ~35x the memory of the input (e.g. 1.5 MB of " onclick" needed > 200 MB); both now need ~4x (like 4.1.46)
- add memory-budget regression tests (in a separate PHP process with a fixed "memory_limit")
- add a Chromium browser test for the XSS-filter bypasses fixed in 4.1.47 (GHSA-v42h-26cv-jpgq), incl. a raw negative control

### 4.1.47 (2026-11-17)

- security: fix an XSS-filter bypass via a numeric character reference without ";" (e.g. "&#x3a" / "&#58") followed by a char that is removed before decoding (e.g. "%0b", "%0c", U+FEFF)
- security: fix an XSS-filter bypass on XHTML pages via namespace-prefixed tags (e.g. "<x:script>")
- security: fix an XSS-filter bypass via other spellings of encoded script-tags (e.g. "&lt;script &gt;", "&lt;script/x&gt;", "&#60;script>")
- security: fix an XSS-filter bypass on ISO-2022-JP pages via ESC-sequences (e.g. "ESC ( B") inside of keywords
- security: fix an XSS-filter bypass via "javascript" + an encoded ":" (e.g. "javascript&colon;") in text next to html-tags
- security: fix an XSS-filter bypass where an evil tag directly after a look-alike tag (e.g. "<header><style>") was not encoded
- security: fix several denial-of-service issues (quadratic / exponential runtime on crafted input): compacting of exploded words, event-handler removal, the base64-image check, the html-tag decoding, nested attribute cleaning and the removal of nested url-encoded control chars
- fix: "addEvilHtmlTags()" with a short name (e.g. "s") does not shadow built-in evil tags (e.g. "style") anymore
- fix: content after an "<img>" / "<audio>" / "<video>" / "<source>" tag without attributes is not deleted anymore
- fix: many event names in front of one ">" do not throw a "non-converging sanitization loop"-exception anymore
- fix: an inline option (e.g. "(?-i)") in a regex from "addNeverAllowedRegex()" does not change the built-in regexes anymore
- fix: "removeNeverAllowedRegex(['regex' => 'replacement'])" removes only this regex (and not every regex with the same replacement)
- fix: remove the "shadowrootmode" attribute (declarative shadow DOM)
- fix: detect "data:" URLs split by tabs / newlines (e.g. "da\tta:", "image/s\nvg")
- "%0C" (url-encoded form feed) is now replaced by a space instead of being removed
- add regression tests for all findings (GHSA-v42h-26cv-jpgq), thanks to Anthropic's OSS Scanner
- ci: lower the Infection gate for changed lines (MSI 100% -> 65%, max. 40 timeouts)

### 4.1.46 (2026-11-07)

- security: fix XSS-filter bypass via missing HTML tags (e.g. "<geolocation>", "<permission>", "<camera>", "<microphone>", "<portal>") and missing modern DOM event handlers (e.g. "onvalidationstatuschange", "onpromptaction", "onpromptdismiss", "onnavigate*", "onvisibilitychange", ...) (GHSA-28pp-7fjp-8v32)

### 4.1.45 (2026-10-09)

- security: fix an XSS-filter bypass where an evil tag followed by a tab, CR, LF or FF instead of a space (e.g. "<style\t>", "<svg\n>", "<math\r>", "<frameset\f>") was emitted unencoded; a raw "<style>" stayed open (its closing tag is encoded) and allowed CSS injection (e.g. "@import", "url()" exfiltration) and swallowed the following page content
- add OSS Scanner configuration (".oss-scanner/") and document how to run the tests

### 4.1.44 (2026-07-10)

- add more modern DOM event handlers to the blacklist (e.g. "onAppInstalled", "onBeforeInstallPrompt", "onFormData", "onGamepadConnected/Disconnected", "onMessageError", "onScrollEnd", "onSecurityPolicyViolation", "onSlotChange", "onVRDisplay*", ...)
- harden detection of hyphen-/colon-suffixed event-handler lookalikes (e.g. "onmessageerror-foo") so the whole attribute is removed instead of leaving a broken attribute with leftover payload text
- fix regression: the lookalike-hardening above could also strip the value of unrelated, legitimate compound attributes that merely contain an event name after a hyphen (e.g. "data-onchange-debounce="300""); only real handler-lookalikes are removed now
- harden CSS "expression(...)" detection, incl. escaped and uppercase variants, and fix a regex backtracking risk
- add a hard cap on internal sanitization retry-loops (throws "RuntimeException" instead of looping forever if a loop can't converge)
- preserve custom / removed "_never_allowed_regex" entries across "setReplacement()" calls
- fix: several tag/attribute-stripping steps silently wiped the whole string to "" when "preg_replace()"/"preg_replace_callback()" hit "pcre.backtrack_limit" (or its fallback also failed); they now fail closed via a bounded, non-regex removal of the specific dangerous tag/attribute instead of discarding unrelated content or falling back to the still-dangerous raw input
- add regression test for issue #201 (template + slot "onslotchange" XSS)
- add mutation testing (Infection) to CI with a diff MSI gate

### 4.1.43 (2026-04-22)

- 10-50% better performance
- add "addNaughtyJavascriptPatterns()"
- add "setKeepPreAndCodeTagContent()" to preserve content inside "pre" and "code" tags
- fix regression when sanitizing text inside "pre" / "code" tags
- fix false-positives for valid "href" / "src" URLs and plain text such as "system (...)", "behavior:", "< abc" and "< 35kg"
- improve detection of obfuscated style / attribute payloads and JSON-escaped HTML attributes
- keep valid base64 payloads ending with "==" and avoid blank output if "preg_replace()" returns "null"
- update "portable-utf8" to "~6.1.0"
- improve CI / test compatibility (incl. PHP 8.5 + PHPUnit 12)

### 4.1.42 (2023-07-03)

- add more js events e.g. "onbeforetoggle"

### 4.1.41 (2023-02-12)

- remove debug call (thx @gharlan [Gregor Harlan]

### 4.1.40 (2023-02-11)

- fix xss bypass (issue 115 | thx @thanosgn [Thanos Giannopoulos])
- add more blacklisted js calls (thx @peter-mw [Peter Ivanov])
- fix false positive on self-close tags (issue 111 | thx @genetus [Maxim Antonov])

### 4.1.39 (2022-03-08)

- "To people of Russia": There is a war in Ukraine right now. The forces of the Russian Federation are attacking civilians.

### 4.1.38 (2022-03-07)

- optimize "_sanitize_naughty_javascript" (issue 99 | thx @Fahl-Design)
- optimize "_do_never_allowed_afterwards", at least for strings in tags

### 4.1.37 (2022-02-15)

- move more static data into the object
  - allow to modify the "_never_allowed_call_strings"-data"
  - allow to modify the "_never_allowed_js_callback_regex"-data"

### 4.1.36 (2022-01-27)

- update "portable-utf8"

### 4.1.35 (2021-12-08)

- update "portable-utf8"

### 4.1.34 (2021-11-29)

- allow e.g. "< 1 year" (issue 83)
- fix false-positive issue (issue 85 | thx @gharlan)

### 4.1.33 (2021-10-04)

- fix errors in large strings
- fix "_xss_found" if xss string was found in array value

### 4.1.32 (2021-03-29)

- micro-optimize performance
- optimize phpdocs + use phpstan-syntax


### 4.1.31 (2020-12-02)

- optimize performance (thx @staabm)
- update vendor lib (Portable UTF-8)


### 4.1.30 (2020-11-12)

- update vendor lib (Portable UTF-8)


### 4.1.29 (2020-11-09)

- allow e.g. "<35%" (issue #62)
- allow to skip some html tags from auto closing (issue #63)
- run tests with PHP 8.0 rc3


### 4.1.28 (2020-08-28)

- fix allow base64 encoded images in <img>-tags (issue #61)
- fix performance issue of regex with "preg_match_all"


### 4.1.27 (2020-08-23)

- allow e.g. "< $2.20" (issue #60)
- optimize protection against HTML "script" tag stripping evasion
- auto-generate the api documentation into the README


### 4.1.26 (2020-08-08)

- allow base64 encoded images in <img>-tags (issue #59)


### 4.1.25 (2020-06-12)

- fix false-positive (issue #58)


### 4.1.24 (2020-03-08)

- allow to change the "_never_allowed_str_afterwards" (issue #56)
- fix false-positive (issue #55)


### 4.1.23 (2020-03-06)

- use some more bad strings from "https://github.com/s0md3v/AwesomeXSS"
- optimize some regex (use strpos before the regex)


### 4.1.22 (2020-02-06)

- fix false-positive (issue #54)
- optimize internal caching of strings


### 4.1.21 (2019-12-30)

- fix false-positive (issue #53)
- fix for "server-sent events"
- optimize regex for encoded script-tags (%3C && %3E)


### 4.1.20 (2019-12-07)

- fix additional false positives in string (issue #52)
- remove support for "Netscape 4 JS entities"


### 4.1.19 (2019-11-11)

- keep more non XSS content from html input


### 4.1.18 (2019-11-11)

- fix open tags problem e.g. "<img/"


### 4.1.17 (2019-11-08)

- add "addNeverAllowedRegex()"
- add "removeNeverAllowedRegex()"


### 4.1.16 (2019-11-03)

- fix replacing of "-->" (issue #50)
- update vendor lib (Portable UTF-8)


### 4.1.15 (2019-09-26)

- optimize regex
- update vendor lib (Portable UTF-8)


### 4.1.14 (2019-06-27)

- add "removeNeverAllowedOnEventsAfterwards()" && "addNeverAllowedOnEventsAfterwards()"
- update "_never_allowed_on_events_afterwards" -> add "onTouchend" + "onTouchLeave" + "onTouchMove" (thx @DmytroChymyrys)
- optimize phpdoc for array => string[]


### 4.1.13 (2019-06-08)

- fix replacing of false-positive xss words e.g. "<script@gmail.com>" (issue #44)


### 4.1.12 (2019-05-31)

- fix replacing of false-positive xss words e.g. "<video@gmail.com>" (issue #44)


### 4.1.11 (2019-05-28)

- fix replacing of false-positive xss words e.g. "<styler_tester@gmail.com>" (issue #44)


### 4.1.10 (2019-04-19)

- fix replacing of false-positive xss words e.g. "ANAMNESI E VAL!DEFINITE BREVI ORTO" (issue #43)


### 4.1.9 (2019-04-19)

- optimize the spacing regex


### 4.1.8 (2019-04-19)

- fix replacing of false-positive xss words e.g. "MONDRAGÓN" (issue #43)


### 4.1.7 (2019-04-19)

- fix replacing of false-positive xss words e.g. "DE VAL HERNANDEZ" (issue #43)


### 4.1.6 (2019-04-12)

- fix replacing of false-positive xss words e.g. "Mondragon" (issue #43)


### 4.1.5 (2019-02-13)

- fix issue with "()" in some html attributes (issue #41)


### 4.1.4 (2019-01-22)

- use new version of "Portable UTF8"


### 4.1.3 (2018-10-28)

- fix for url-decoded stored-xss
- fix return type (?string -> string)


### 4.1.2 (2018-09-13)

- use new version of "Portable UTF8"
- add some more event listener
- use PHPStan


### 4.1.1 (2018-04-26)

- "UTF7 repack corrected" | thx @alechner #34


### 4.1.0 (2018-04-17)

- keep the input value (+ encoding), if no xss was detected #32


### 4.0.3 (2018-04-12)

- fix "href is getting stripped" #30


### 4.0.2 (2018-02-14)

- fix "URL escaping bug" #29


### 4.0.1 (2018-01-07)

- fix usage of "Portable UTF8"


### 4.0.0 (2017-12-23)
- update "Portable UTF8" from v4 -> v5

  -> this is a breaking change without API-changes - but the requirement
     from "Portable UTF8" has been changed (it no longer requires all polyfills from Symfony)


### 3.1.0 (2017-11-21)
- add "_evil_html_tags" -> so you can remove / add html-tags


### 3.0.1 (2017-11-19)
- "php": ">=7.0"
  * use "strict_types"
- simplify a regex


### 3.0.0 (2017-11-19)
- "php": ">=7.0"
  * drop support for PHP < 7.0
