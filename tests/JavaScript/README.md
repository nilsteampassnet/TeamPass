# JavaScript regression tests

Run from the repository root with Node.js 22 or newer; no npm dependencies are needed:

```sh
node --test tests/JavaScript/*.test.cjs
```

`folder-special-options.test.cjs` executes the folder creation form's parent-change
handler and submission mapping. It covers all parent option combinations, changing
parents, returning to root, and explicit overrides of inherited defaults. Before
release, check the same flows in the browser and verify that the newly inserted
folder row and its edit sidebar display the values actually saved by the server.

## Secure Send usage statistics

`secure-send-statistics.test.cjs` executes the shipped card renderer and dashboard
request handling. It covers zero versus unavailable data, loading/failure cleanup,
disabled-feature history, sender identity escaping and account fallbacks, exact
top-five display, and overlapping/failed requests without stale cached values.
`SecureSendStatisticsPresentationTest` renders the real PHP fragments in both
catalogs, including dynamic metric labels and hostile HTML/script translations.

In a configured administrator session, check Statistics → Users with long sender
names, small screens and dark mode, and exercise period changes, tab switches,
disabled Secure Send, missing journal and network failures. The Personal/API
toggles must not change this card's period-only scope. Automated adapters and
isolated previews do not replace this live installation check.

## Renewal previews

`renewal-preview.test.cjs` runs the shipped shared notice renderer and request handling
with controlled DOM and HTTP adapters. It covers folder changes with out-of-order
responses, creation estimates, expired and unknown dates, safe label rendering,
individual policies with folder expiration disabled, item form reset/toggle behavior,
copy inheritance and cancellation/failure of move previews. LAPR-linked items show
an exclusion notice and keep their dormant period without enabling its controls.

The same suite checks safe renewal badge rendering and clearing the previous badge
when another item opens. `renewal-page.test.cjs` executes the page initialization,
date filtering and clear action with controlled DataTables and datepicker adapters.

In a configured browser, also check the folder banner (including empty folders),
creation, editing, copying, drag-and-drop moves and bulk moves from Search. Moving
an old password into a shorter-period folder must show its existing age and warn
when it would already be expired. These tests do not exercise a live database or
the browser's native confirmation dialog.

## KB category navigation

`kb-categories.test.cjs` runs the shipped category model and the production list loader.
It covers exact category identities, active article counts, natural sorting, legacy
uncategorized articles, labels containing markup, returning to the complete list,
live category changes, and responses arriving out of order. It also checks that
direct article links still open the viewer and request failures preserve navigation.

In a configured browser, check **List / Categories**, card selection and **All categories**,
search and pagination within a category, the disappearance of its last article, and
WebSocket lock/presence badges after pagination and refresh. Check keyboard navigation,
long category names, a small screen and the dark theme. The automated Node tests do not
exercise a live database or a rendered browser.

## KB Markdown

`kb-markdown.test.cjs` runs the shipped markdown-it build and `public/assets/js/kb-markdown.js`
in one VM context, without a DOM. It covers paste detection (AI answers converted; prose, scripts,
YAML, INI and JSON left alone), heading levels mapped to the `h2`–`h4` range of the KB sanitizers,
escaping of raw HTML and `javascript:` links, the GFM output used by AI answers, image placeholder
restoration and the "Keep plain text" rendering. Table cells written by "Edit as Markdown" keep their
pipes and backslashes, in text and code spans, without splitting the row: every pipe gets one backslash
and existing backslashes are never doubled (CodeQL `js/incomplete-sanitization` flags this; it is a
false positive, and its suggested fix makes this test fail).

`htmlToMarkdown()` and `clampHtmlHeadings()` need a DOM (`DOMParser`, Turndown) and are not run
here. Before release, check in Chrome and Firefox, in light and dark theme:

- Paste an AI answer copied with the assistant's **Copy** button: it is formatted and a toast offers
  **Keep plain text**, which restores the literal text with its line breaks. Copying the rendered
  answer with the mouse, Ctrl/Cmd+Shift+V, a shell script, a YAML or JSON file, and a clipboard image
  keep the native paste. Typing after the paste closes the toast.
- **Edit as Markdown** on an article built from an AI answer: closing it without edits leaves the
  HTML (`</>`) unchanged. On a table without header, a merged cell, underline and a resized image, the
  notice lists the four simplifications; an edit applies them and keeps the image. Saving while the
  view is open saves the rendered Markdown; cancelling discards the view and re-enables the toolbar.
- Ctrl/Cmd+1, 5 and 6 produce `h2`, `h4` and `h4`, still headings after save. An HTML sample in a
  code block is saved and displayed as text.

## Login submission

The suite executes the login template's JavaScript functions and event handlers.
Form controls, HTTP responses, navigation and timers are simulated so failures and
overlapping actions can be tested deterministically. PHP substitutions use inert
values. The tests do not contact LDAP, an OAuth2 provider or a Duo service.

`Missing login source section` means the harness could not locate a JavaScript
declaration or event registration in `app/core/login.js.php`. If that code moved
or was renamed, update the corresponding anchors in the harness. Comment wording
is not used as an anchor. The lightweight PHP substitution assumes no PHP string
literal contains `?>`; it is not a PHP parser.

Translation escaping is tested with real PHP rendering by
`tests/Unit/LoginJavascriptTranslationTest.php`, in the PHPUnit suite.

Before release, also verify these flows in a configured browser environment:

- Local and LDAP login: rapid Enter/click submissions send one `identify_user`
  request; a refusal restores the form, and success keeps it locked until navigation.
- Network failure: an error is visible and the form can be submitted again.
- MFA: Google enrollment and verification, YubiKey input, and changing MFA methods
  between attempts retain focus and remain usable. Method selectors are visibly
  inactive and ignore clicks while an attempt is pending.
- Duo and OAuth2: provider redirects and callbacks complete; failures restore the form.
  Returning with the browser Back button reloads a cached, locked login page.
  When Duo is the user's only MFA method, a single click on **Log in** reaches the
  Duo prompt (issue #5401).
- Expired session: renewal replays the pending credentials once while the form stays
  locked; failed renewal leads to the existing refresh dialog.
- Returning to an idle tab: a pending session check completes before login is sent.
  Each session check or key-renewal request times out after 10 seconds. A timed-out
  check allows the login attempt to continue; a timed-out renewal opens the refresh
  dialog. This timeout does not apply to the authentication request itself.

This is a client-side duplicate-submission guard. Server-side authentication and
brute-force controls remain necessary.

## LAPR endpoints

`lapr-endpoints.test.cjs` runs the shipped endpoint list renderer and its action buttons.
An endpoint whose SSH credential is unusable shows an escaped explanation and only the
Delete action; usable endpoints keep check, pause/resume and delete. The server side of
the same lifecycle (account release, replacement on re-enrollment) is exercised against
MariaDB by `tests/Integration/lapr_endpoint_lifecycle_database.php`.

## OAuth "Test a user"

`oauth2-test-user.test.cjs` runs the shipped renderers of the OAuth page results panel (*Test a
user*, *Check the allowed groups*). Its DOM adapter refuses any markup other than a constant empty
element, so a directory value (display name, UPN, group name) or a server message can only ever be
inserted as text. It also covers the outcome icons, the allowed groups in bold, groups without a
name, the roles of an account the sign-in would create and the fallback role. The verdicts
themselves come from `oauth2_test_user_logic.php` (`Oauth2TestUserLogicTest`). Check the panel in
the browser against a real Entra tenant before release.

## OAuth2 user synchronization search

`oauth2-sync-search.test.cjs` runs the shipped `refreshListUsersOAuth2()` renderer and the
`filterDirectoryUsersTable()` filter shared with the LDAP page, with controlled jQuery and HTTP
adapters. It covers matching on the login, display name, given name, surname, mail, UPN and
groups (case and surrounding spaces ignored), the query reapplied after a refresh, the empty-result
notice, the clear button, directory names holding `&`, quotes or `<...>` shown as text and never
matched by their entity spelling, and the first and last name handed to the add-user dialog.
`LdapSynchronizationSearchTest` guards the markup of both toolbars. In a configured browser,
check the page against a real Entra tenant with a long user list, the role creation card hiding
the search, and the add-user dialog.

## Item attachment preview

`item-image-preview.test.cjs` runs the shipped `.preview-image` click handler and `previewImage()`
with controlled jQuery, DOM and HTTP adapters. It covers the image built directly in the preview
dialog (issue #5485), the escaped card filename used as the title, the response filename fallback,
the image removed when the dialog closes, and an error response that opens no dialog. In a
configured browser, check PNG and JPEG previews from the item view and the edit form, a long or
special-character filename, a small screen and the dark theme.
