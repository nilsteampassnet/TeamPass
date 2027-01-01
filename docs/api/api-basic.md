<!-- docs/api/api-basic.md -->

# Teampass API Documentation

## Table of Contents

1. [Generalities](#generalities)
   - [Apache Configuration](#apache-configuration)
   - [Teampass Setup](#teampass-setup)
   - [Request Structure](#request-structure)
2. [Authentication](#authentication)
   - [Discover server capabilities](#capabilities)
   - [Manage personal favorites](#user-favorites)
   - [Get JWT Token](#authorize)
   - [Get JWT Token for OAuth2 users (Personal Access Token)](#authorize-token)
3. [Items Endpoints](#items-endpoints)
   - [Display item and folder text](#item-display-text)
   - [Browse item summaries](#item-summaries)
   - [Synchronize a metadata catalogue](#item-summary-sync)
   - [List items in folders](#list-items-folders)
   - [Get item by ID](#get-item-id)
   - [Search by label](#get-item-label)
   - [Search by description](#get-item-description)
   - [Search by URL](#find-item-url)
   - [Get OTP code](#get-otp)
   - [Create an item](#create-item)
   - [Remove one attachment](#remove-attachment)
   - [Reserve an item for editing](#item-lease)
   - [Update an item](#update-item)
     - [Moving an item](#update-item-move)
   - [Delete an item](#delete-item)
   - [List Tags](#list-tags)
   - [Synchronize a cache](#item-changes)
4. [Folders Endpoints](#folders-endpoints)
   - [List accessible folders](#list-folders)
   - [List folders with access rights](#writable-folders)
     - [Item rights vs folder capabilities](#item-rights-vs-folder-capabilities)
   - [Create a folder](#create-folder)
   - [Update a folder](#folder-update)
   - [Delete a folder](#folder-delete)
5. [Secure Send Endpoints](#secure-send-endpoints)
6. [Error Handling](#error-handling)
7. [Best Practices](#best-practices)
8. [Command-line client](#cli)

---

## Generalities {#generalities}

Teampass v3 comes with an API permitting several operations on items and folders.

**Key Features:**
- JWT token-based authentication
- API disabled by default
- Requires a valid account and API key

> ⚠️ **Prerequisites**: API usage requires <mark>a valid account and a valid API key</mark>.

### Apache Configuration {#apache-configuration}

Before starting using Teampass API, it is requested to change the default value `LimitRequestFieldSize` directive in Apache settings.

This directive defines the limit on the allowed size of an HTTP request-header field below the normal input buffer size compiled with the server.

> 📝 **Required Configuration**: Set `LimitRequestFieldSize 200000` in `apache2.conf` file.

### Teampass Setup {#teampass-setup}

1. Enable API in the administration interface
2. Set the token validity duration (default: 60 seconds)
3. Create an API key

> 💡 **Tip**: Provide a descriptive label for each API key to identify its usage context.

### Request Structure {#request-structure}

**Base URL:** `<Teampass URL>/api/index.php/<action criteria>`

**Response Format:** JSON

**Authentication:** Bearer Token in `Authorization` header

---

## Authentication {#authentication}

### Manage personal favorites {#user-favorites}

Check `supported.user_favorites`, `enabled.user_favorites` and the session's
`permissions.user_favorites` flags (`read`, `add`, `remove`). A missing flag means
unavailable. The web app and REST clients share the same bookmarks. A reader
can change personal preferences even without item write access. Administrators
cannot use these routes. Use a current Bearer session and query parameters only.

| Request | Successful response |
| --- | --- |
| `GET /api/v1/user/favorites?limit=50&offset=0` | 200 and an array, newest bookmarks first, or `[]` |
| `PUT /api/v1/user/favorites?id=42` | 200 and `{"id":42,"is_favorite":true}`, including retries |
| `DELETE /api/v1/user/favorites?id=42` | 204 with no body, including already absent or inaccessible bookmarks |

An example list follows.

```json
[{"id":42,"folder_id":12,"label":"R&D","revision":83,"added_at":1797748800}]
```

`added_at` is the bookmark creation time in Unix seconds (possibly the migration
time for old bookmarks), or null if unknown. Repeating PUT keeps this time.
Concurrent operations on an account are serialized. Do not retry an obsolete
request after a contrary choice. Fetch the latest list if the outcome is uncertain.
The item revision, audit of item views and editing reservations are unaffected.

GET and PUT follow the same visibility and key availability rules as item
summaries. An unavailable item disappears without losing the preference and
returns when readable again, unless explicitly removed or cleaned up on the web.
Treat labels as plain text. No password, custom field or OTP is requested.

Pagination defaults to 50 entries (range 1–500) starting at offset 0.
`X-Total-Count` counts only visible bookmarks. `X-TeamPass-Favorites-Tag`
identifies that account's entire visible list including metadata and recovery
generation. Compare a `limit=1` response with the last completed tag on reconnect,
on returning to the app and periodically. Rebuild when it differs. Commit pages
together only if the tags agree and the distinct ID count matches the total.
Otherwise restart with backoff. Respect `Retry-After` on 429. Keep this state
separate from `item/changes` cursors. Never automatically open items as a fallback.

When `permissions.websocket.user_favorites_changed` is true, listen for
`user_favorites_changed` on your authenticated connection. No folder subscription
is needed. The event invalidates the account's list and carries no item details.
Coalesce repeated events and refresh via GET. A lost event or a disabled socket
must not prevent reconciliation.

When `supported.item_favorite_flag` and `permissions.user_favorites.read` are true,
append `&include_favorite=1` to an existing query on `item/summaries`, `item/get`,
`item/inFolders` or `item/findByUrl`. Each result then carries a boolean
`is_favorite`. Omit the parameter to keep the original response. An absent
field means unknown. Any value other than `1` (including `include_favorite=0`)
or a repeated parameter returns HTTP 400, even if both values are `1`.
URL matches with the option are limited to items eligible for
summaries. Full reads still open and audit items. Use summaries to browse.

Use each parameter once as unsigned decimal digits without leading zeros.
Only the shown options and an optional `_` cache buster are accepted. Invalid
requests return 400, invalid sessions 401, missing permission or disabled
favorites 403, and unavailable PUT targets 404. Drop stale results after
authorization loss. Other methods return 405 with `Allow`. Errors use the
standard problem envelope. No schema upgrade is required.

### Discover server capabilities {#capabilities}

After signing in, send `GET /api/v1/misc/capabilities` with the current Bearer JWT.
The unversioned path also works. No parameters or item read grant are needed.
The request uses the normal API quota and requires a current API session.
A token issued before TeamPass recorded API sessions gets a `401` here, even if other
routes still accept it until it expires (24 hours at most). Sign in again to use discovery.
The existing sign-in responses and both methods of `misc/refreshExtensionSettings`
remain available to the browser extension without a discovery request.

The response carries `teampass_version`, `api_version` (the `X-Api-Version` value)
and `capabilities_version` (integer `1`). Use the flags directly instead of comparing
release numbers. The complete response is defined in `ApiCapabilities` in
`GET /api/v1/openapi.json`.

| Member | How to use it |
|---|---|
| `supported` | Check which features the installed API implements, including item summaries, revisions, optional edit reservations and incremental sync. |
| `enabled` | Check instance switches. For example, a server can implement passkeys with its provider turned off. |
| `permissions` | Check the current caller's global eligibility for each action. A false flag rules it out. A true flag still requires authorization on the target. |
| `limits` | Check request and page limits, byte limits and the sync window. Null indicates an unavailable or inapplicable limit. Zero means no rate limit or no time-based journal pruning, respectively. |
| `policies` | Check access to detailed policies and which write operations support idempotency or revision preconditions. |

For example, show an upload action only when `permissions.attachments.upload`
is true and the target allows editing. Use `folder/writableFolders` for folder rights.
Personal folders, account restrictions, item restrictions, active editors and stale
revisions can still affect an operation. Always handle a refusal from the target route.

The flags follow the API rights of the account, not its read-only status. A read-only
account can see `permissions.items.update` as true: it may change its own personal
folder, while every write in a shared folder is refused. `folder/writableFolders`
reports these shared folders with `is_readonly` set to `1`.

- Use `secureSend/policy` for creation options. Listing and revoking owned links
  have separate flags and can remain available when creation is disabled.
- Check `offlineVault/policy` before storing data locally. Access to `item/changes`
  alone never authorizes offline storage. Follow `full_sync_required` on that route.
- WebSocket flags describe configuration and eligibility. The connection and
  subscription still have to succeed. Reconcile missed changes after reconnecting.

The response uses `Cache-Control: no-store`. Refresh after signing in again or when
permissions change. Ignore unknown members and treat missing capabilities as unavailable.
On an older server returning `404`, check its OpenAPI document for route support only.
Keep automatic browsing disabled if summaries are absent. A full item read can disclose
secrets and record an audit event. Handle `401` as a session failure, respect `403`,
honor `Retry-After` on `429` and defer discovery on service errors.

### Get JWT Token {#authorize}

> 📋 Returns the JWT token required for subsequent API queries

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `authorize` |
| **Method** | POST |
| **URL** | `<Teampass URL>/api/index.php/authorize` |
| **Content-Type** | `application/json` or `application/x-www-form-urlencoded` |

Send the password exactly as entered, including any leading or trailing spaces.
In JSON, `password` must be a string: a number is refused with `400`, even for an all-digit password.
For form data, encode a literal `+` as `%2B` to distinguish it from a space.

**Request Body (JSON):**
```json
{
  "apikey": "your-generated-api-key",
  "login": "teampass-user-login",
  "password": "user-password"
}
```

**Response (success):**
```json
{
  "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...",
  "teampass_version": "3.2.1.2",
  "teampass_version_major": "3.2.1",
  "teampass_version_minor": "2",
  "extension_pin_required": false
}
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `token` | string | The JWT to send as `Authorization: Bearer <token>` on every other endpoint |
| `teampass_version` | string | Complete server release, `<major>.<minor>.<patch>.<revision>` |
| `teampass_version_major` | string | Base server version, `<major>.<minor>.<patch>` |
| `teampass_version_minor` | string | Final release revision component |
| `extension_pin_required` | boolean | The administrator requires this user to protect the browser extension with a PIN. Applied by the extension; other clients can ignore it. Since 3.2.5.2 |

> The three `teampass_version*` fields are returned in the **response body**, not as JWT claims: the token stays a pure credential, and a server upgraded during a token's lifetime reports its new version at the next authentication rather than at token expiry. A long-lived client that needs to refresh the value without re-authenticating can read the same three fields from `misc/refreshExtensionSettings`.

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Authentication successful, token generated |
| 400 | Missing parameters or credentials passed in the query string |
| 401 | Invalid credentials — the same answer for every cause, see [Troubleshooting a refused authentication](#authorize-troubleshooting) |
| 401 | Account temporarily locked (bruteforce protection) |
| 503 | Global API disabled in settings |
| 500 | Server error |

**Example:**
```bash
curl -X POST "https://your-teampass.com/api/index.php/authorize" \
  -H "Content-Type: application/json" \
  -d '{
    "apikey": "your-api-key",
    "login": "username",
    "password": "password"
  }'
```

---

### Get JWT Token for OAuth2 users (Personal Access Token) {#authorize-token}

> 📋 Returns a JWT token for **OAuth2 (SSO) users**, using a Personal Access Token (PAT) instead of a password + API key.

OAuth2/SSO users have no usable password (their stored credential is a hash of the non-secret identity provider object id), so they cannot use [`authorize`](#authorize). Instead, they generate a **Personal Access Token** from their profile (**Profile → Browser extension → Access given to the extension → Generate a new token**). The token is displayed **only once** — copy it immediately. The resulting JWT is used exactly like the one from `authorize` (`Authorization: Bearer <jwt>`).

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `authorizeToken` |
| **Method** | POST |
| **URL** | `<Teampass URL>/api/index.php/authorizeToken` |
| **Content-Type** | `application/json` |

> ⚙️ **Prerequisite**: the administrator must enable **Allow OAuth2 users to access the API** (Settings → OAuth2, `oauth2_api_enabled`) **in addition to** the global API setting. When disabled, every request returns `401`.

**Request Body (JSON):**
```json
{
  "login": "teampass-user-login",
  "token": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
}
```

> The `token` must be a 64-character hexadecimal string (`^[a-f0-9]{64}$`). Credentials must be sent in the body — query-string credentials are rejected with `400`.

**Response (success):** identical in shape to [`authorize`](#authorize) — the JWT, the three server version fields and `extension_pin_required`.
```json
{
  "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...",
  "teampass_version": "3.2.1.2",
  "teampass_version_major": "3.2.1",
  "teampass_version_minor": "2",
  "extension_pin_required": false
}
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Authentication successful, token generated |
| 400 | Missing parameters or credentials passed in the query string |
| 401 | Invalid/expired token, unknown login, non-OAuth2 user, or OAuth2 API access disabled (uniform message) |
| 401 | Account temporarily locked (bruteforce protection) |
| 503 | Global API disabled in settings |
| 500 | Server error |

**Restrictions:** only `auth_type = 'oauth2'` users are accepted, unless the administrator enables **Allow extension auto-configuration for all users** (Settings → API → Browser Extension, `extension_token_all_auth_types`), in which case local and LDAP users can use tokens too. The same bruteforce protection and `tp_src=api` logging apply.

The token and these settings are checked again on every request and on open WebSocket connections. Revoking the token, letting it expire or turning the setting off therefore ends the sessions it opened at once, without waiting for the JWT to expire.

A token carries the encryption key the user had when it was generated. When the user's encryption keys are regenerated, their tokens are deleted, and any token still predating the new keys is refused: generate a new one.

**Example:**
```bash
curl -X POST "https://your-teampass.com/api/index.php/authorizeToken" \
  -H "Content-Type: application/json" \
  -d '{
    "login": "username",
    "token": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
  }'
```

---

### Troubleshooting a refused authentication {#authorize-troubleshooting}

`authorize` and `authorizeToken` answer every refusal with the same `401 Login failed. (Invalid credentials)`. This is deliberate: a more precise answer would let anyone find out which logins exist.

The exact cause is written to the logs, for administrators only. Open **Logs**, filter on the *Failed logins* type and the *API / Extension* channel, and look for the rows of the login concerned:

| Log entry | Cause | What to do |
| --------- | ----- | ---------- |
| API login refused: unknown login | No active account has this login | Check the login configured in the client |
| API login refused: account disabled | The account is disabled in TeamPass | Re-enable the account |
| API login refused: API access is not enabled for this account | New accounts, including those created from LDAP or OAuth2, have no API access by default | Enable it in **Settings → API → Users**, for one user or with **Apply to all users**; **Enable API access for new users** covers later accounts. The user's profile shows the same warning |
| API login refused: wrong password | Local account, password does not match | Check the password configured in the client |
| API login refused: wrong password, or directory password changed since the last web sign-in | LDAP account. The API compares with the password TeamPass saw at the user's last **web** sign-in; it never contacts the directory | After a directory password change, the user must sign in once in the browser |
| API login refused: an OAuth2 account must use an extension token, not a password | OAuth2 accounts have no password they know | Use a token and [`authorizeToken`](#authorize-token) |
| API login refused: the encryption key awaits re-encryption after a directory password change | The directory password changed and TeamPass could not re-encrypt the user's key on its own | The user signs in to the web interface and completes the prompt asking for the previous password. Pending accounts are listed on the administration dashboard |
| API login refused: the password does not unlock the encryption key | The user's keys are still being generated, or out of sync | Wait for the key generation task, or regenerate the user's keys |
| Invalid API key | Password correct, API key different | Copy the key again from the user's profile |
| API login refused: extension tokens are only allowed for OAuth2 accounts | `authorizeToken` used by a local or LDAP account while the all-users toggle is off | Enable the toggle, or use `authorize` |
| Invalid API token | Unknown, expired or revoked token, or a token belonging to another login | Generate a new token |
| API login refused: the extension token predates a regeneration of the encryption keys | The user's keys were regenerated after the token was issued | Generate a new token |

Every refusal also counts toward the bruteforce protection, which is shared with the web sign-in. A client that keeps retrying locks the user's **web** sign-in too: stop it first, then remove the lock from **Logs → Manage active authentication lockouts**.

---

## Items Endpoints {#items-endpoints}

> **Administrator accounts are refused.** Since 3.2.5.1 every `item/*` endpoint answers `403` to an administrator, as the web interface does: administrators manage the vault but never open shared items. Use a non-administrator account for integrations. Administrators keep the endpoints meant for them, such as `user/list`.

### Display item and folder text {#item-display-text}

When a browser extension switches from a list to an open item, the same label
can have two different representations. Choose the display rule by endpoint
and field after parsing JSON. Keep the original value separate from any preview.

| Response | Text returned to the client |
| --- | --- |
| `item/summaries` | `label`, `login`, `url`, `favicon_url`, `fa_icon` and the comma-separated `tags` are display text. The server decodes one layer of HTML entities. Use the fields present in the response. |
| `user/favorites` and `item/changes?mode=summary` or `mode=scope` | The item `label` is already display text. These entries do not include the rich description. |
| `item/findByUrl` | `label`, `login`, `url` and `favicon_url` retain their stored representation. No password, description or custom field values are included. |
| `item/get`, `item/inFolders` and full `item/changes` entries | `label`, `login`, `folder_label` and joined `tags` can contain stored HTML entities. The server returns `email`, `url`, `favicon_url` and `description` as stored. Each folder name in `path` is escaped for HTML. |
| `folder/listFolders` and `folder/writableFolders` | `title` and `label` respectively can contain stored entities. The writable list uses the account login for the personal root. The folder tree returns its stored title, which is the user ID. |
| `sync/state?include=folders` | Folder labels are display text. The personal root uses the account login. |

For example, the stored label `R&amp;D &amp;amp;` appears as `R&D &amp;` in a
summary. Display the summary as received. Decoding it again would change the
literal text `&amp;` to `&`. For a known entity-encoded field on a full item,
decode at most one layer for display. Older values may already be plain text.
Do not infer the encoding from the presence of an ampersand.

Render text with a text-only operation such as `textContent`. Check URL schemes
before opening links or loading icons. Keep URL percent escapes separate from
HTML entity handling. Treat passwords, OTP secrets and custom field values as
opaque data. Never apply a general text decoder to an entire response.

If a stored sharekey is present but a password or visible encrypted field
cannot be decrypted, `item/get`, `item/inFolders` and full-item `item/changes`
return HTTP 500. Keep the last complete page and cursor and retry after
the failure is resolved. A successfully decrypted empty string is valid.
Items awaiting sharekey distribution still hold back the full-item cursor.

The web editor can store rich descriptions with paragraphs, line breaks, lists
and links. For a plain preview, preserve line breaks and extract text without
inserting the source HTML into the page. Sanitize any rich rendering for its
destination. A preview is lossy. When changing another field, omit
`description` from the partial `PUT /item/update` to preserve the original.

The same applies to `label`, `login` and `tags`: omit the ones you do not change.
If you resend one unchanged, send the original value and not its display text. The
server keeps existing entities, so the display text `R&D &amp;` would be stored as
`R&D &`. Up to 3.2.5.3, resent `tags` were encoded a second time: always omit
unchanged tags with these versions.

### Check permissions and folders {#sync-state}

When `supported.sync_state` and `permissions.synchronization.state` are true,
use `GET /api/v1/sync/state` with a current Bearer session. The response has
`state_version` 1 and opaque tags scoped to this account and installation.
Compare tags only for equality. They never authorize a read or a write.

| Field | When it changes |
|---|---|
| `generation` | Recovery or replacement of the instance secret. Discard the old catalogue. |
| `permissions_tag` | Roles, effective folder grants, account or API privileges, or applicable policy change. Refresh capabilities and check the offline policy again. |
| `folders_tag` | The authorized folder projection changes, including empty folders. |
| `state_tag` | Any of the above changes. Save it with the corresponding local state. |

Send the last `state_tag` as `previous`. The server sets `reconciliation_required`
when the tag is absent or different. **Always synchronize items separately**.
This lightweight request does not scan items. An individual restriction or a
newly available sharekey can change visibility while all these tags stay equal.

Add `include=folders` to receive `folders` in tree order in the same snapshot.
An inaccessible parent is represented by a null parent ID. Treat labels as plain
text. The folder access type precedes account, API and object-specific checks.
Do not treat it as permission to edit, move or delete an object.

### Browse item summaries {#item-summaries}

Use `GET /api/v1/item/summaries` to populate a folder or search box in a browser extension
or mobile client. The caller needs a valid bearer token and API read permission.
Check for `/item/summaries` in the server's OpenAPI document before enabling automatic
browsing. On older servers, leave it disabled. Never silently substitute `item/inFolders`
or a label search on `item/get`. Both can return decrypted secrets and log each disclosure.

| Query parameter | Meaning |
| --- | --- |
| `folders` | Positive decimal folder IDs, e.g. `12`, `12,34` or `[12,34]`. Subfolders are excluded unless listed. |
| `label` | A non-blank UTF-8 substring of the displayed label. Matching ignores case and accents. Encode query values once, e.g. `R%26D` for `R&D`. Both `%25` and `_` match literal characters. |
| `label_mode` | Optional. With `all`, every whitespace-separated term must appear in the label, in any order. Without it, the entire label filter is one substring. |
| `limit` | Page size from 1 to 500, default 50. |
| `offset` | Number of visible matches to skip, default 0. |

Use `label_mode=all` only if `misc/capabilities` reports both
`supported.item_summary_label_terms` and `permissions.items.summaries`.
Older servers can ignore unknown parameters. For example,
`?label=orbi%20demo&label_mode=all` matches both `Orbit Demo` and
`Démo Orbit`, even when the words are far apart. Only the displayed label
counts. All terms are applied before counting and paging.

This mode requires a label with 1 to 5 terms of at most 100 Unicode characters
each. Repeated spaces and non-breaking spaces separate terms. Control characters
remain invalid. Invalid modes, missing labels and out-of-range terms return `400`.

Send a GET request without a body. Supply at least one filter in the query string.
When both are present the label must match within a listed folder. Empty pairs and
unknown parameters such as `_=123` are ignored. Use each supported parameter once
and write integers in decimal without signs or leading zeros. Other methods
return `405` with `Allow: GET`. A request body, repeated filters, array keys such as
`folders[]`, malformed lists, empty filters and
out-of-range pagination return `400`. A missing, expired or revoked token returns `401`,
missing API read permission returns `403` and rate limiting returns `429` with `Retry-After`.

~~~http
GET /api/v1/item/summaries?folders=12&label=mail&limit=50&offset=0
~~~

~~~http
HTTP/1.1 200 OK
Content-Type: application/json
Cache-Control: no-store
X-Total-Count: 1

[{"id":42,"folder_id":12,"label":"Demo mailbox","revision":7,"login":"demo","url":"https://mail.example.com","has_otp":1,"favicon_url":"","fa_icon":"fa-solid fa-envelope","tags":"demo, mail"}]
~~~

Only active, readable items with a stored password and a sharekey for the caller qualify.
Folder permissions, personal trees and item restrictions apply before counting. Unknown
and inaccessible folders contribute no rows, even in a mixed list. Results sort by
display label then ID. `X-Total-Count` covers all visible matches. A search with no match
returns `[]` and zero. An offset past the last match returns `[]` with the original total.
Pages reflect current permissions and data on each request.

All text fields are plain text. Render them as text, escaping them for the output context,
and check the scheme of `url` and `favicon_url` before using them. `login`, `url`,
`favicon_url` and `fa_icon` are empty when the item has none. `has_otp` is `1` when a
one-time code is enabled on the item, else `0`. TeamPass 3.2.5.1 only sends `id`,
`folder_id`, `label` and `revision`. A server that answers
[`misc/capabilities`](#capabilities) sends every field. The `label` filter never searches them.
`revision` is the integer item revision and can be zero before the first tracked change.
Browsing does not decrypt secrets, migrate keys or record an `at_shown` event.
A sharekey can exist even if the item cannot be decrypted. Only call
[`item/get?id=42`](#get-item-id) when the user explicitly opens the item. That request
checks access again, may return all secrets and retains the normal disclosure audit.
If access fails or the item is absent, discard the selection and refresh the list.

**Protect search terms and summaries.** Use HTTPS and disable query-string logging on the
client, web server, reverse proxies and monitoring services. For example, log the path
with Nginx `$uri` or Apache `%U` and omit the full request line, query string, authorization
header and response body. Verify this with a synthetic search at each hop before enabling
the feature. `Cache-Control: no-store` does not prevent access logging.

### List items in folders {#list-items-folders}

> 📋 Returns a list of items belonging to the provided folders (taking into account the user access rights)

**Compatibility note.** Lists and totals now omit inactive items (`inactif = 1`),
items in missing or unreadable folders and personal items outside the caller's own
personal tree. The server rechecks folder access on each request. An entry in
`restricted_items_list` cannot restore access to a folder.

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/inFolders` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/inFolders?folders=[590,12]` |
| **Parameters** | `folders`: array of folder IDs (format: [id1,id2,...]) |
| **Headers** | `Authorization: Bearer <token>` |

**Response (success):**
```json
[
  {
    "id": 1027,
    "label": "Teampass production",
    "description": "Use for administration",
    "pwd": "Ajdh-652Syw-625sWW-Ca18",
    "url": "https://teampass.net",
    "login": "tpAdmin",
    "email": "nils@teampass.net",
    "viewed_no": 54,
    "fa_icon": null,
    "inactif": 0,
    "perso": 0
  }
]
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | List returned successfully |
| 400 | Missing or invalid folders parameter |
| 401 | Invalid or expired token |
| 403 | Access denied to requested folders |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/inFolders?folders=[1,2,3]" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Get item by ID {#get-item-id}

> 📋 Returns the item definition based upon its ID (taking into account the user access rights)

**Compatibility note.** ID lookups and searches by label or description now omit
inactive items (`inactif = 1`), items in missing or unreadable folders and personal
items outside the caller's own personal tree. A cached grant or an entry in
`restricted_items_list` cannot override current folder permissions. An ID lookup
returns `200` with `[]` when the item is no longer visible. Search totals also exclude it.

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/get` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/get?id=2052` |
| **Parameters** | `id`: item ID (required) |
| **Headers** | `Authorization: Bearer <token>` |

**Response (success):**
```json
[{
  "id": 2052,
  "revision": 4127,
  "revision_changed_at": 1787563378,
  "label": "new object for #3500 v3",
  "description": "<p>bla bla</p>",
  "pwd": "SK^dsf123s_6A}]V$t^]",
  "url": "",
  "login": "Me",
  "email": "",
  "viewed_no": 2,
  "fa_icon": "",
  "inactif": 0,
  "perso": 0,
  "id_tree": 670,
  "folder_label": "MACHINES",
  "path": "issue3317>issue 3325>ITI 2>PROD"
}]
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `id` | integer | Unique item ID |
| `revision` | integer | Monotonic revision, bumped on every content change of the item or its custom fields, tags, attachments and OTP. Compare it against a cached copy to detect staleness; the larger value is the newer one. `0` means the item has not changed since revision tracking was installed. |
| `revision_changed_at` | integer or null | Unix UTC timestamp in seconds paired with `revision`. It changes on functional content revisions, never on reads or ciphertext-only rewrites. `null` means the exact date is unknown. |
| `label` | string | Item label |
| `description` | string | Description (may contain HTML) |
| `pwd` | string | Password (decrypted according to rights) |
| `url` | string | Associated URL |
| `login` | string | Login identifier |
| `email` | string | Email address |
| `viewed_no` | integer | Number of views |
| `fa_icon` | string | Custom FontAwesome icon |
| `inactif` | integer | Inactive item (0/1) |
| `perso` | integer | Personal item (0/1) |
| `id_tree` | integer | Parent folder ID |
| `folder_label` | string | Parent folder name |
| `path` | string | Full folder path |
| `fields` | array | Custom fields: array of `{ id, title, type, masked, value }` (value decrypted; empty when no sharekey is available yet). Present only when the *item extra fields* feature is enabled. |

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Item returned successfully |
| 400 | Missing id parameter |
| 401 | Invalid or expired token |
| 403 | Access denied to this item |
| 404 | Item not found |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/get?id=123" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Search by label {#get-item-label}

> 📋 Returns an item list definition based upon its LABEL (taking into account the user access rights)

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/get` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/get?label="some text"&like=0` |
| **Parameters** | `label`: text to search (required)<br>`like`: search mode (0=exact, 1=pattern with %) |
| **Headers** | `Authorization: Bearer <token>` |

**Search patterns with `like=1`:**

| Pattern | Result |
| ------- | ------ |
| `label="%text"` | Labels ending with "text" |
| `label="%text%"` | Labels containing "text" |
| `label="text%"` | Labels starting with "text" |

**Response (success):**
```json
[
  {
    "id": 21,
    "label": "bug 1",
    "description": "",
    "pwd": "Voici un é1",
    "url": "",
    "login": "",
    "email": "",
    "viewed_no": 13,
    "fa_icon": "",
    "inactif": 0,
    "perso": 0,
    "id_tree": 1,
    "folder_label": "F1",
    "path": ""
  }
]
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Results returned successfully (empty array if no results) |
| 400 | Missing label parameter |
| 401 | Invalid or expired token |
| 403 | Access denied |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/get?label=%25production%25&like=1" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Search by description {#get-item-description}

> 📋 Returns an item list definition based upon its DESCRIPTION (taking into account the user access rights)

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/get` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/get?description="some text"&like=0` |
| **Parameters** | `description`: text to search (required)<br>`like`: search mode (0=exact, 1=pattern with %) |
| **Headers** | `Authorization: Bearer <token>` |

**Response (success):**
```json
[
  {
    "id": 21,
    "label": "bug 1",
    "description": "some text",
    "pwd": "Voici un é1",
    "url": "",
    "login": "",
    "email": "",
    "viewed_no": 13,
    "fa_icon": "",
    "inactif": 0,
    "perso": 0,
    "id_tree": 1,
    "folder_label": "F1",
    "path": ""
  }
]
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Results returned successfully |
| 400 | Missing description parameter |
| 401 | Invalid or expired token |
| 403 | Access denied |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/get?description=%25server%25&like=1" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Search by URL {#find-item-url}

> 📋 Find items by URL (taking into account the user access rights)

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/findByUrl` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/findByUrl?url=https://example.com` |
| **Parameters** | `url`: URL or literal URL fragment to search for (required) |
| **Headers** | `Authorization: Bearer <token>` |

Encode the query parameter once. For example, send `url=a%2Bb` to find `a+b` and
`url=a%252Bb` to find `a%2Bb`. With `URLSearchParams`, pass the original value
directly. Remove any extra encoding used to compensate for earlier servers.
Percent signs and underscores match literal characters.

**Response (success):**
```json
[
  {
    "id": 123,
    "revision": 4127,
    "revision_changed_at": 1787563378,
    "label": "Example Login",
    "login": "user@example.com",
    "url": "https://example.com",
    "folder_id": 5,
    "has_otp": 1
  }
]
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `id` | integer | Item ID |
| `revision` | integer | Monotonic content revision |
| `revision_changed_at` | integer or null | Unix UTC timestamp in seconds paired with `revision`; `null` when unknown |
| `label` | string | Label |
| `login` | string | Login identifier |
| `url` | string | URL |
| `folder_id` | integer | Parent folder ID |
| `has_otp` | integer | OTP enabled (0/1) |

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Results returned successfully |
| 400 | Missing url parameter |
| 401 | Invalid or expired token |
| 403 | Access denied |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/findByUrl?url=https://example.com" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Get OTP code {#get-otp}

> 📋 Returns the current TOTP (Time-based One-Time Password) code for an item with OTP enabled

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/getOtp` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/getOtp?id=123` |
| **Parameters** | `id`: item ID (required) |
| **Headers** | `Authorization: Bearer <token>` |

**Response (success):**
```json
{
  "otp_code": "123456",
  "expires_in": 25,
  "item_id": 123,
  "algorithm": "sha512",
  "digits": 6,
  "period": 30
}
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `otp_code` | string | Current 6- or 8-digit TOTP code |
| `expires_in` | integer | Seconds until code expires |
| `item_id` | integer | Item ID |
| `algorithm` | string | HMAC algorithm: `sha1`, `sha256`, or `sha512` |
| `digits` | integer | Code length: 6 or 8 |
| `period` | integer | Rotation period in seconds |

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | OTP code generated successfully |
| 400 | Missing item ID |
| 403 | Access denied or OTP not enabled for this item |
| 404 | Item or OTP configuration not found |
| 500 | Decryption or generation failure |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/getOtp?id=123" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Create an item {#create-item}

> 📋 Creates a new item based upon provided parameters

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/create` |
| **Method** | POST |
| **URL** | `<Teampass URL>/api/index.php/item/create` |
| **Content-Type** | `application/json` |
| **Headers** | `Authorization: Bearer <token>`; optional `Idempotency-Key: <opaque-key>` |

`Idempotency-Key` accepts 1–128 visible ASCII characters without spaces. It is scoped to the
authenticated user and this operation. TeamPass keeps the completed result for the configured
offline synchronization window (`offline_sync_window_days`, 90 days by default, `0` for no limit):
retrying the same functional request returns the original `201`, `Location` and body without
creating anything again, and adds `Idempotency-Replayed: true`. Reusing the key with a changed
payload returns `409`. A duplicate request still processing returns `409` and `Retry-After`.

**Request Body (JSON):**
```json
{
  "label": "My new item",
  "folder_id": 5,
  "password": "SecureP@ss123",
  "description": "Item description",
  "login": "username",
  "email": "user@example.com",
  "url": "https://example.com",
  "tags": "api,test,production",
  "anyone_can_modify": 0,
  "icon": "fa-solid fa-key",
  "totp": "otpauth://totp/Example:user?secret=BASE32SECRET&algorithm=SHA512&digits=6&period=30"
}
```

**Body Parameters:**

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `label` | string | ✅ | Item label |
| `folder_id` | integer | ✅ | Parent folder ID |
| `password` | string | ✅ | Password (will be encrypted) |
| `description` | string | ❌ | Detailed description |
| `login` | string | ✅ | Login identifier, or an empty string. |
| `email` | string | ✅ | ASCII email address, or an empty string. See [item addresses](#item-addresses). |
| `url` | string | ✅ | ASCII URL, or an empty string. See [item addresses](#item-addresses). |
| `tags` | string | ✅ | Tags separated by spaces or commas, or an empty string. Each tag is lowercased and capped at 30 characters. |
| `anyone_can_modify` | integer | ✅ | Whether anyone can modify the item (0 or 1). |
| `renewal_period` | integer | ❌ | Individual password renewal period in days (1–36500); 0 disables it (default). Works for personal and shared items even when folder expiration is disabled. The shortest active item/folder period applies. |
| `icon` | string | ❌ | FontAwesome icon code |
| `totp` | string | ❌ | Base32 TOTP secret or `otpauth://totp` provisioning URI. Spaces and hyphens are separators and are stripped, so the secret can be sent exactly as the service displays it |
| `totp_algorithm` | string | ❌ | Algorithm for a bare secret: `sha1` (default), `sha256`, or `sha512`; ignored when supplied by a URI |
| `totp_digits` | integer | ❌ | Code length for a bare secret: 6 (default) or 8 |
| `totp_period` | integer | ❌ | Period for a bare secret: 30 seconds by default, from 1 to 86400 |
| `fields` | array | ❌ | Custom fields: array of `{ "id": <field_id>, "value": "<text>" }`. Only fields tied to the item's folder are stored; empty values are ignored. Requires the *item extra fields* feature to be enabled. |
| `restricted_to` | array | ❌ | Restrict the item to these user IDs (at most 100). See *Item restriction* below. |
| `restricted_to_roles` | array | ❌ | Restrict the item to the members of these role IDs (at most 100). See *Item restriction* below. |

**Item restriction:** `restricted_to` and `restricted_to_roles` do on creation what the *Restricted
to* field of the web form does: only the listed users, and the members of the listed roles, can then
open the item, even though the whole folder can see it. An empty or absent list means no restriction.

- The account creating the item is always added to `restricted_to` when a restriction is set, so it
  keeps access to the item it created (the web form does the same).
- Every listed user must be able to open the target folder; disabled users and administrators are
  refused. Every listed role must have access to the folder.
- The folder must not be personal, the *Restricted to* setting must be enabled, and the *Restricted
  to roles* setting as well for `restricted_to_roles`.
- Any of these failures returns `422` and creates nothing.

An administrator token can list user IDs with `GET /api/index.php/user/list`.

```json
{
  "label": "VPN - jdoe",
  "folder_id": 5,
  "password": "SecureP@ss123",
  "login": "jdoe",
  "email": "",
  "url": "",
  "tags": "",
  "anyone_can_modify": 0,
  "restricted_to": [42]
}
```

**Response (success):**
```json
{
  "error": false,
  "message": "Item created successfully",
  "newId": 658,
  "revision": 4127,
  "revision_changed_at": 1787563378
}
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 201 | Item created successfully (including an idempotent replay) |
| 400 | Missing/invalid parameters or invalid `Idempotency-Key` |
| 401 | Invalid token or expired session |
| 403 | Create permission denied or access denied to folder |
| 409 | Key already used with another payload, or an identical request is still processing |
| 422 | Item validation failed, or the requested restriction cannot be applied |
| 500 | Server error |

**Example:**
```bash
curl -X POST "https://your-teampass.com/api/index.php/item/create" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 550e8400-e29b-41d4-a716-446655440000" \
  -d '{
    "label": "My new item",
    "folder_id": 5,
    "password": "SecureP@ss123",
    "description": "Item created via API",
    "login": "apiuser",
    "email": "api@example.com",
    "url": "https://example.com",
    "tags": "api,test",
    "anyone_can_modify": 0,
    "icon": "fa-solid fa-key"
  }'
```

Run the same command again to replay its result. Keeping the key but changing, for example,
`label` or `password` demonstrates the `409` key/payload conflict. TeamPass stores only
server-secret HMACs of the key and functional payload, never the raw key, body, password, TOTP
secret or custom-field values.

---

### Remove one attachment {#remove-attachment}

Check `GET /api/v1/misc/capabilities` before offering removal. Require
`supported.attachment_delete` and `permissions.attachments.delete` to be true.
Treat a missing flag on older servers as unavailable. The flag
`policies.attachment_delete_idempotency` advertises replay support. Check
the target's edit rights separately and handle a refusal if they change.

Removing a confirmed attachment edits its parent, just like uploading a file or
saving a removal in the browser. The caller needs API **update** permission and
current edit access to that item. Use a current API session as for discovery.
A folder with no item deletion rights (`ND`)
can still allow this edit. Read access alone is insufficient. Shared items are
read-only for a read-only account, which may still edit its own personal items.
Administrators have no item access.

1. List confirmed files with `GET /api/v1/item/attachments?id=42` (API read
   permission). Save the response header `X-TeamPass-Recovery-Generation` with
   the selected file ID, parent ID, account and a new idempotency key before
   sending the request. A filename can occur more than once.
2. Send each ID once as decimal digits (1–2147483647) without a request body.
   Leading zeros are accepted. Empty query segments and unrelated parameters
   such as `_=123` are ignored. Repeated IDs, arrays, signs and spaces return
   `400`. Use the **singular** route. The collection rejects DELETE and
   `/item/delete` deletes the entire item.

```http
DELETE /api/v1/item/attachment?id=42&file_id=17 HTTP/1.1
Authorization: Bearer <token>
Idempotency-Key: 3ebb1685-ab95-4f43-9653-9bdd67142618
X-TeamPass-Recovery-Generation: initial
```

The first successful response identifies the removed attachment as `id`.
Other attachments and pending uploads are untouched. Refresh the item's
revision and attachment list after success.

```http
HTTP/1.1 200 OK
Cache-Control: no-store
Content-Type: application/json
X-TeamPass-Recovery-Generation: initial

{"item_id":42,"id":17,"deleted":true}
```

**Lost response.** Repeat the same request with the saved IDs, key and
generation. A fresh token for the same account works. During the offline sync
window (90 days by default, 0 for unlimited), a completed retry rechecks edit
access and returns the original result, even if a new file has the same name.
An old upload retry for a removed file returns `404`. Outside the window, list
and reconcile before taking any new action.

```http
HTTP/1.1 200 OK
Idempotency-Replayed: true
X-TeamPass-Recovery-Generation: initial
Cache-Control: no-store
Content-Type: application/json

{"item_id":42,"id":17,"deleted":true}
```

**Recovery conflict.** Compare the response generation with the saved one.
If it changed, stop automatic retries. List again, verify the item and obtain
a new selection before using a new key. Reusing the old IDs with the new
generation could target different data.

```http
HTTP/1.1 409 Conflict
X-TeamPass-Recovery-Generation: 20cf734f87cf42ce9c62ea9a2c2932d7
Cache-Control: no-store
Content-Type: application/problem+json

{"type":"about:blank","title":"Conflict","status":409,"detail":"The vault was restored. Verify the current attachments before retrying.","error":"The vault was restored. Verify the current attachments before retrying."}
```

| HTTP status | Client action |
|---|---|
| 400 | Correct the URL or remove the body. Both headers are mandatory. The key must contain 1–128 visible ASCII characters without spaces. The generation must be `initial` or 32 lowercase hexadecimal digits. |
| 401, 403 | Reauthenticate when needed and check current update and item edit rights. |
| 404 | Refresh the list. An unavailable item, a missing, pending or foreign file, or a fresh removal of an already removed file cannot be used. |
| 405 | Use GET or DELETE on the singular resource. |
| 409, unchanged generation | If `Retry-After` is present, wait that many seconds and resend unchanged. Otherwise check for a key reused with a different target. Removal keys are independent of upload and item deletion keys. |
| 423 | Respect the [edit reservation](#item-lease). Include `X-TeamPass-Item-Lease` if held. A successful write consumes it. |
| 429 | Wait for `Retry-After` before retrying the same request. |

---

### Reserve an item for editing {#item-lease}

The API and the browser share the same edit reservations. A reservation is optional.
It requires a current API session, the update permission and edit access to the item.
Readers can still open the item. Another browser tab or API session cannot use an API
reservation, even if it belongs to the same account.

**Compatibility.** A browser tab editing an item blocks API writes even from the
same account. If the tab closes without releasing its reservation, the block can
last until the heartbeat timeout (normally five minutes after the last heartbeat).
Clients must now handle HTTP `423` (`item_locked`) on `PUT /item/update`,
`DELETE /item/delete`, `POST /webauthn/create` and `DELETE /webauthn/delete`.
For `POST /item/attachments`, a live editor previously caused `409` and now causes
`423`. An upload without a lease token receives `Retry-After` in seconds while an
editor holds the item. A renewal can extend that delay. An invalid or expired
token gets no retry hint because waiting cannot make it valid.

1. Send `POST /api/v1/item/lease?id=123`. The response contains an opaque `token`,
   the current `revision` and an `expires_at` Unix timestamp. Compare the revision
   with the one you opened before editing.
2. Keep the token in memory and send it as `X-TeamPass-Item-Lease` with the same
   Bearer session. Never put it in a URL or log. Renew before the deadline with
   `PUT /api/v1/item/lease?id=123`. The token stays the same.
3. Include the header when updating or deleting the item, uploading or removing an attachment,
   or adding or deleting a passkey. Discard the token after a successful write.
   If releasing the reservation fails after an update, the saved revision is still
   returned and the reservation can remain until expiry. Do not repeat the save.
   Include the original `revision` on update or delete. A stale revision still returns
   `409` and leaves the reservation available for conflict resolution.
4. To cancel, send `DELETE /api/v1/item/lease?id=123` with the header. Logout and
   session revocation invalidate the reservation. Access is checked again on use.
   Without renewal the reservation expires after the web heartbeat timeout (normally
   five minutes) or when the session expires, whichever comes first.

A competing editor or an invalid reservation returns `423` with `code` set to
`item_locked`. A busy short-lived database guard returns `409`. After a lost
acquisition response, wait for expiry and acquire again. After a lost save response,
reconcile the current revision or replay an eligible idempotent request before
resuming edits. Never retry by silently dropping a lease header.

### Item addresses {#item-addresses}

When creating an item or changing its `email` or `url`, supply ASCII addresses.
The API returns `422` for raw non-ASCII characters so that a save cannot silently
drop them. No existing items are converted.

- Use the ASCII domain name (Punycode), e.g. `xn--cole-9oa.test` for `école.test`.
- Percent-encode UTF-8 bytes within URL components, e.g.
  `https://example.test/%C3%A9t%C3%A9?q=a+b&x=%2B` for a path of `/été`.
  Leave existing escapes intact.
- A mailbox such as `eleve+test@example.test` is supported. A non-ASCII local
  part such as `élève` requires SMTPUTF8 and cannot be saved as a new address.
  Do not remove accents or apply Punycode to the local part.

On a partial update, omit unchanged fields. An existing international address
sent back byte for byte is also preserved.

### Update an item {#update-item}

> 📋 Updates an existing item based upon provided parameters and item ID

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/update` |
| **Method** | PUT |
| **URL** | `<Teampass URL>/api/index.php/item/update` |
| **Content-Type** | `application/json` |
| **Headers** | `Authorization: Bearer <token>` |

**Request Body (JSON):**
```json
{
  "id": 123,
  "label": "Updated label",
  "password": "NewSecureP@ss456",
  "description": "Updated description"
}
```

**Body Parameters:**

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `id` | integer | ✅ | Item ID to update |
| `revision` | integer | ❌ | Precondition, not an updatable field: the revision the edit was based on. The update is refused with `409` when the server has moved on since — see [Synchronize a cache](#item-changes). Omitting it keeps the previous last-writer-wins behaviour. |
| `label` | string | ❌ | New label |
| `password` | string | ❌ | New password |
| `description` | string | ❌ | New description |
| `login` | string | ❌ | New login identifier |
| `email` | string | ❌ | New ASCII email address. See [item addresses](#item-addresses). |
| `url` | string | ❌ | New ASCII URL. See [item addresses](#item-addresses). |
| `tags` | string | ❌ | New tags, separated by spaces or commas (replaces existing tags). Each tag is lowercased and capped at 30 characters. |
| `anyone_can_modify` | integer | ❌ | Anyone can modify (0/1) |
| `renewal_period` | integer | ❌ | Individual password renewal period in days (1–36500); 0 disables only the individual policy. Omission preserves it. Changing the period does not reset password age. While LAPR is enabled, changes are rejected with HTTP 409 for managed account items and endpoint credential items; omitting or resending the current value is allowed. |
| `icon` | string | ❌ | New FontAwesome icon code |
| `folder_id` | integer | ❌ | Move to new folder. Needs the delete right on the current folder and the edit right on the new one — see [Moving an item](#update-item-move) |
| `totp` | string | ❌ | Base32 TOTP secret, `otpauth://totp` URI, or an empty string to remove TOTP. Spaces and hyphens are stripped from the secret. Omit the field to change only the profile: the stored secret is reused |
| `totp_algorithm` | string | ❌ | TOTP algorithm: `sha1`, `sha256`, or `sha512` |
| `totp_digits` | integer | ❌ | TOTP code length: 6 or 8 |
| `totp_period` | integer | ❌ | TOTP period in seconds, from 1 to 86400 |
| `fields` | array | ❌ | Custom fields to set: array of `{ "id": <field_id>, "value": "<text>" }`. A field is created if absent and updated when its value changes; empty values are ignored. Requires the *item extra fields* feature. |
| `restricted_to` | array | ❌ | User IDs the item is restricted to, replacing the current list; `[]` removes the user restriction. See *Changing the restriction* below. |
| `restricted_to_roles` | array | ❌ | Role IDs the item is restricted to, replacing the current list; `[]` removes the role restriction. See *Changing the restriction* below. |

> ⚠️ **Important**: At least one field to update must be provided in addition to the ID.

#### Changing the restriction {#update-item-restriction}

`restricted_to` and `restricted_to_roles` work like on [creation](#create-item), with these
differences:

- Each list you send replaces the stored one. A list you omit (or send as `null`) is kept as it is.
  Send both as `[]` to lift the restriction entirely.
- Only the users and roles you **add** are checked. Entries already on the item are kept even if, for
  example, a listed user was disabled since, so resending the current lists never fails.
- You must already be allowed to open the item (otherwise the whole update answers `403`), and you
  are kept in `restricted_to` whenever a restriction remains, like in the web edit form.
- An effective change is recorded in the item history (`at_restriction`, previous and new lists) and
  allocates a new revision: a user who has just been excluded receives the item as removed
  (`out_of_scope`) from [`item/changes`](#item-changes). Resending the current lists changes nothing.

#### Moving an item {#update-item-move}

Sending a `folder_id` different from the item's current folder moves the item. The rights are the same as in the web interface:

| Folder | Right needed | Refused on |
| ------ | ------------ | ---------- |
| Current folder of the item | **Delete** (the item leaves the folder) | `ND`, `NDNE`, `R` |
| Target folder | **Edit** | `NE`, `NDNE`, `R` |

Both are checked before anything is written: a refused move answers `403` and leaves the item untouched, including the other fields of the request. Read `can_delete` on the current folder and `can_edit` on the target folder in [`folder/writableFolders`](#writable-folders) to know in advance whether a move is allowed.

> ⚠️ **Moving an item out of a personal folder into a shared one must be a request of its own.** That move re-encrypts the item's keys for every user who will now have access, and it is committed immediately. Combining it with any other updatable field (`label`, `password`, `description`, `login`, `email`, `url`, `tags`, `anyone_can_modify`, `icon`, `fields`, `totp*`, `restricted_to*`) is rejected with `422` — send `{ "id": ..., "folder_id": ... }` alone, then send the rest in a second request. All other moves (shared → shared, shared → personal, personal → personal) can still be combined freely with other fields.

**Response (success):**
```json
{
  "error": false,
  "message": "Item updated successfully",
  "item_id": 123,
  "revision": 4128,
  "revision_changed_at": 1787563378
}
```

When `password` is present, TeamPass compares it with the current cleartext value server-side.
Resending the same value is a password no-op: by itself it does not rewrite the ciphertext,
redistribute sharekeys, create a password-history entry, or allocate a revision. A real change stores the previous password
encrypted in the existing `at_pw` history; the client never sends or receives that previous value.

Because the current value must be read first, a password update requires your account to already
hold the item's encryption key. If it does not, the request is refused with `422` and **nothing is
written** — no half-applied update. This is usually temporary: right after another user creates or
changes a shared item, keys are distributed to the other users by a background task. Retry the
request; every other field remains updatable in the meantime. If it keeps failing, ask an
administrator to run the encryption keys repair task.

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Item updated successfully |
| 400 | Missing ID or no fields to update |
| 401 | Invalid session or user keys not found |
| 403 | Update permission denied or access denied — including a folder granted as `R`, `NE` or `NDNE` (check `can_edit` on [`folder/writableFolders`](#writable-folders)). A move (`folder_id`) is also refused without the delete right on the item's current folder (`ND`, `NDNE` — check `can_delete`) or without the edit right on the target folder (`R`, `NE`, `NDNE` — check `can_edit`) — see [Moving an item](#update-item-move) |
| 404 | Item not found |
| 405 | HTTP method not supported (only `PUT` is accepted) |
| 423 | An editor holds a live reservation (`code: item_locked`). Wait for release and recheck the revision. |
| 409 | The supplied `revision` no longer matches the item — someone changed it since; resolve the conflict instead of retrying blindly. Also returned when the item was moved or re-encrypted by another request while this move was being prepared, which is a plain retry |
| 422 | Validation failed: a personal → shared move combined with another field, or one of the item's encryption keys could not be recovered — including the current password on a password update (the item is left untouched; retry while keys are still being distributed) |
| 500 | Server error |

**Example - Update password and description:**
```bash
curl -X PUT "https://your-teampass.com/api/index.php/item/update" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "id": 123,
    "password": "NewSecureP@ss456",
    "description": "Updated description"
  }'
```

**Example - Move to another folder:**
```bash
curl -X PUT "https://your-teampass.com/api/index.php/item/update" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "id": 123,
    "folder_id": 5
  }'
```

---

### Delete an item {#delete-item}

> 📋 Deletes an existing item based upon its ID

> ⚠️ **Warning**: This action is irreversible!

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/delete` |
| **Method** | DELETE |
| **URL** | `<Teampass URL>/api/index.php/item/delete?id=<id>&revision=<revision>` |
| **Content-Type** | Not required (parameters are in the query string) |
| **Headers** | `Authorization: Bearer <token>`; optional `Idempotency-Key: <opaque-key>` |

**Query Parameters:**

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `id` | integer | ✅ | Item ID to delete |
| `revision` | integer | ❌ | Current unsigned item revision. A mismatch returns `409` before any mutation. Omitting it or sending an empty value retains the historical last-writer-wins behavior. |

The optional idempotency key uses the same syntax, user/operation scope and configured window as
create. Its fingerprint includes both `id` and the optional `revision`. A replay returns the
original success body plus `Idempotency-Replayed: true` without a second delete, audit, revision,
cache update or WebSocket event. It therefore cannot delete an item again after a later restore.

**Response (success):**
```json
{
  "error": false,
  "message": "Item deleted successfully",
  "item_id": 123,
  "revision": 4128,
  "revision_changed_at": 1787563490
}
```

The revision/date pair is the delete tombstone subsequently returned by `GET /item/changes`.

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Item deleted successfully |
| 400 | Missing ID, invalid revision or invalid idempotency key |
| 403 | Delete permission denied or access denied — including a folder granted as `R`, `ND` or `NDNE` (check `can_delete` on [`folder/writableFolders`](#writable-folders)) |
| 404 | Item not found |
| 405 | HTTP method not supported (must be DELETE) |
| 409 | Stale revision, LAPR protection, key/request conflict, or identical request still processing |
| 423 | An editor holds a live reservation (`code: item_locked`). Reads remain available. |
| 500 | Server error |

**Example:**
```bash
curl -X DELETE "https://your-teampass.com/api/index.php/item/delete?id=123&revision=4127" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Idempotency-Key: 8fe52f47-6f72-4a1a-b0d8-68a01c884d41"
```

---

### Get all tags {#all-tags}

> 📋 Returns the unique tags carried by the items you can read

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/allTags` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/allTags` |
| **Parameters** | None |
| **Headers** | `Authorization: Bearer <token>` |

The list is scoped to your own read access: only tags carried by non-deleted items sitting in
folders you can access, excluding items you have been restricted from. Two users of the same
instance therefore do not necessarily get the same list.

**Response (success):**
```json
["confidential", "finance", "infra", "web"]
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | List of tags returned successfully |
| 422 | HTTP method not supported (must be GET) |
| 500 | Server error |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/allTags" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

### Synchronize a metadata catalogue {#item-summary-sync}

Use this protocol to browse a local catalogue without opening items. Check that
`supported.summary_sync` is `true` in [`misc/capabilities`](#capabilities) before
enabling it. An older server may ignore unknown options.
**Never include `since` or `generation` in a catalogue request.** Never fall back
to a full item read automatically. Use [item/summaries](#item-summaries) for
interactive searches and open an item explicitly with `item/get`.

Start a new catalogue with a current Bearer session and API read permission.
Send the parameters once each, in the query string of a GET without a body.

```http
GET /api/v1/item/changes?mode=summary&limit=200
Authorization: Bearer YOUR_JWT_TOKEN
```

For subsequent pages and later polls, include `mode=summary&cursor=YOUR_SAVED_CURSOR`.
The optional decimal `limit` ranges from 1 to 1000 and defaults to 200. It bounds
initial entries, journal entries before deduplication, or reconciliation results.
There is no offset, search filter, folder filter or total count.

Example response during a later poll (the cursor is illustrative).

```json
{
  "mode": "summary",
  "phase": "delta",
  "cursor": "sc1_0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
  "has_more": false,
  "full_sync_required": false,
  "changed": [
    {"id": 27, "folder_id": 4, "label": "R&D", "revision": 103, "revision_changed_at": 1797652800}
  ],
  "removed": [{"id": 19}]
}
```

1. Build an empty temporary catalogue during `phase: initial`. Pages start in ID
   order and include items at revision zero. The server then catches up with
   concurrent changes and checks current visibility. A label is plain display
   text. Escape it for HTML. The timestamp is Unix UTC seconds or null.
2. Replace entries by ID from `changed` and erase IDs in `removed`. Apply even
   same-revision changes. A removal means the ID previously delivered to this
   catalogue must disappear, including after a move, loss of access or deletion.
   The server discloses no further details about it.
3. Save the edits and the opaque cursor **atomically**. Sending the cursor
   acknowledges that page. Continue while `has_more` is true, even for empty
   pages. Publish the initial catalogue only after the first false value.
   Subsequent polls use the same cursor chain and report `phase: delta`.
4. Allow one outstanding request per catalogue. After a lost response retry with
   the last saved cursor. Rights are checked again, so the replacement page can
   differ. Ignore late responses. A lost first response can be restarted without
   a cursor. WebSocket events may trigger a poll. Also poll after reconnecting.
5. On `full_sync_required: true`, the cursor is null and both lists are empty.
   Discard the catalogue and start again without a cursor. This includes stale,
   foreign or evicted cursors, recovery and an expired synchronization window.
   An account can keep up to 16 independent catalogues. A new one replaces the
   least recently used at capacity. Never share cursors across catalogues.

Malformed options return 400. On 401 or 403 stop serving cached entries until
authorized and reconciled. Respect `Retry-After` on 429. After a server error
keep the last saved cursor. A client cannot learn about a revocation while
disconnected. Treat labels as confidential, protect local storage, and omit
query strings from logs. HTTP responses use `Cache-Control: no-store`.

The server stores per-catalogue IDs, fingerprints and progress, including one
unacknowledged page. Apply the 3.2.5 database upgrade before use. Inactive
catalogues expire with the offline synchronization window (0 disables expiry).
Account purge and database recovery clear the corresponding state.

### Track access changes with a catalogue {#scope-sync}

Check `supported.scope_sync`, `supported.access_scope_tracking` and
`permissions.synchronization.changes` before using this protocol. Start with
`GET /api/v1/item/changes?mode=scope`. Follow the [metadata catalogue
protocol](#item-summary-sync), keeping `mode=scope` on every request.
Use a separate cursor chain per local catalogue. Cursors starting with
`ac1_` cannot be used with `mode=summary` or the full item feed.

* Each readable entry in `changed` carries a stable, opaque `ref`. Save it with
  the entry. Each member of `removed` contains only the previously issued
  `ref`. Delete the corresponding local copy, attachments and search entries.
  Never correlate references across accounts or catalogues.
* Apply each page and its cursor atomically. Use a single request at a time,
  discard late replies and retry a lost response with the last saved cursor.
  On `full_sync_required`, retire the old catalogue and its references and
  restart without a cursor. The initial result may be empty.
* `state` is null during pagination and on reset. A completed cycle returns
  the [state tags](#sync-state) from the final visibility check together with
  `access_scope` and `scope_changed`. The latter is true on first completion
  and when the tags or observed catalogue membership have changed since the
  previous acknowledged cycle. A content edit alone does not advance it.
  Always apply `changed` and `removed`, even if `scope_changed` is false.
* When the folder tag changes, request `sync/state?include=folders`. Compare
  its `state_tag` with the completed page before publishing the local snapshot.
  On mismatch keep new entries staged, apply removals immediately and run
  another cycle. A different generation requires rebuilding. Recheck global
  capabilities and offline policy on permission changes.
* Poll after reconnecting even when no WebSocket event arrived. A notification
  can prompt an earlier poll. Authorization can change after any response.
  Stop using affected data on denial. A transport failure does not refresh
  the offline validity period. A disconnected device cannot be remotely
  purged by this protocol.

The server stores opaque tags in the existing catalogue positions. No item
revisions are allocated for permission changes. The final comparison still
checks the visible set in both directions, including on an idle poll. The
lightweight state endpoint alone cannot replace this comparison.

TeamPass recovery rotates the generation and clears catalogues. Scope cursors
also check the journal bounds and a server-side fingerprint of the last
processed revision while it is retained. A replaced entry triggers a reset
even if the journal has already grown past the cursor. Normal pruning through
the cursor is allowed. A database copy that restores the same generation,
catalogue and journal entry cannot be distinguished from the original.
Use the TeamPass recovery procedure for restores. After an out-of-band
replacement, invalidate old catalogues before resuming synchronization.

### Synchronize a cache {#item-changes}

> 🔄 Returns what changed since a given revision — the endpoint an offline client polls instead of re-downloading the whole vault

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `item/changes` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/item/changes` |
| **Parameters** | `since` (required for full items), `generation`, `limit` |
| **Headers** | `Authorization: Bearer <token>` |

**Parameters:**

| Parameter | Type | Required | Description |
| --------- | ---- | -------- | ----------- |
| `since` | integer | Yes | Cursor returned by the previous call, exclusive. `0` on a first synchronization. |
| `generation` | string | After recovery | Save it with the cursor after rebuilding. Omit it while empty. A missing or mismatched recovery generation requires a rebuild. |
| `limit` | integer | No | Journal entries scanned in one call. Default 200, maximum 1000. |

**Response (success):**
```json
{
  "cursor": 12345,
  "generation": "",
  "has_more": false,
  "full_sync_required": false,
  "changed": [
    { "id": 77, "revision": 12340, "revision_changed_at": 1787563378, "label": "Prod database", "pwd": "…", "fields": [] }
  ],
  "removed": [
    { "id": 91, "revision": 12331, "revision_changed_at": 1787563100, "reason": "deleted" }
  ]
}
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `cursor` | integer | Store it and send it as `since` on the next call |
| `generation` | string | Empty before recovery, otherwise 32 lowercase hexadecimal characters |
| `has_more` | boolean | More changes are waiting — call again with the returned cursor |
| `full_sync_required` | boolean | The cursor cannot be served: rebuild the cache and adopt the returned cursor |
| `changed` | array | Items to upsert, same shape as `item/get` |
| `removed` | array | Items to drop, with `id`, `revision`, `revision_changed_at` and `reason` |

The `revision` and `revision_changed_at` values always come from the same winning change. For a
tombstone, the timestamp comes from the journal because a permanently deleted item has no row left.

`reason` is one of `deleted` (soft deleted), `purged` (permanently removed) or `out_of_scope` (the item still exists but the caller can no longer read it, typically after a move into a folder they have no access to).

**Synchronization protocol:**

1. **First run** — call with `since=0`. The answer is always `full_sync_required: true` plus a cursor: items untouched since revision tracking was installed are still at revision `0` and have no journal entry, so a delta would silently miss them. Read the vault through [item/inFolders](#list-items-folders), store each item with its `revision`, and store the cursor.
2. **Reconnect** — call with the stored cursor. Upsert `changed`, delete `removed`, store the new cursor, and repeat while `has_more` is true. A `full_sync_required: true` sends you back to step 1 — it also happens when the client has been offline longer than the journal retention.
3. **Offline edits** — send the `revision` the edit was based on in [item/update](#update-item). A `409` means the server moved on: resolve the conflict instead of overwriting.
4. **Folder scope** — also refresh [item rights](#writable-folders) and drop any cached item whose folder is no longer listed. Losing access to a folder changes nothing on the items themselves, so it produces no entry in this feed.

**How far back the feed reaches:**

The server keeps its change journal for the duration set in **Settings → API → Offline synchronization window** (`offline_sync_window_days`, 90 days by default, `0` for no limit). A device that reconnects within that window catches up incrementally; one that has been offline longer is answered `full_sync_required` and rebuilds its cache.

> 🔔 This window is **not** a data retention. It deletes no item, no password and no history — those are governed separately and are never affected. It only bounds how far back the incremental catch-up reaches, so the only cost of a short window is bandwidth for devices that were offline a long time.

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Changes returned successfully |
| 400 | Missing `since` parameter |
| 401 | Invalid or expired token |
| 405 | HTTP method not supported (must be GET) |
| 500 | Server error |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/item/changes?since=12300" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

## Folders Endpoints {#folders-endpoints}

### List accessible folders {#list-folders}

> 📋 Returns the list of folders accessible to the authenticated user

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `folder/listFolders` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/folder/listFolders` |
| **Parameters** | None |
| **Headers** | `Authorization: Bearer <token>` |

| **Query parameters** | `limit`, `offset` (optional, applied to the root-level entries) |

**Response (success):** a nested tree. Each node carries its own children in `childrens`.

```json
[
  {
    "id": 1,
    "title": "Production",
    "isVisible": true,
    "complexity": 38,
    "childrens": [
      {
        "id": 2,
        "title": "Servers",
        "isVisible": true,
        "complexity": 48,
        "childrens": []
      }
    ]
  }
]
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `id` | integer | Unique folder ID |
| `title` | string | Folder name |
| `isVisible` | boolean | `false` when the folder is only returned to carry accessible children |
| `complexity` | integer | Minimum password strength required in this folder (see table below) |
| `childrens` | array | Child nodes, same structure |

**Complexity levels:**

| Value | Level |
| ----- | ----- |
| `0` | Weak |
| `20` | Medium |
| `38` | Strong |
| `48` | Very strong |
| `60` | Heavy |

`0` is also returned when the folder carries no complexity rule (for example a personal root folder).

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | List returned successfully (empty list when no accessible folder) |
| 401 | Invalid or expired token |
| 403 | Access denied |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/folder/listFolders" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

> 💡 Need the access rights on each folder, or a flat list that is easier to iterate? Use [`folder/writableFolders`](#writable-folders) instead.

---

### List folders with access rights {#writable-folders}

> 📋 Returns every folder accessible to the authenticated user as a **flat list in tree order**, with the read-only flag on each entry

The name is historical: the endpoint returns **all** accessible folders, not only the writable ones — check `is_readonly` on each entry.

Rows are sorted by `position` (the folder tree's own order, siblings included), so `parent_id` + `level` + `position` are enough to rebuild the exact hierarchy in a single call.

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `folder/writableFolders` |
| **Method** | GET |
| **URL** | `<Teampass URL>/api/index.php/folder/writableFolders` |
| **Parameters** | None |
| **Headers** | `Authorization: Bearer <token>` |

**Response (success):**

> The example below is the response seen by a user who passes the global folder-management gate (administrator, manager, or the `enable_user_can_create_folders` setting turned on) and holds the three API CRUD permissions. A standard user who does not pass that gate gets `0` on every `can_*_folder` field of the **shared** folders, while keeping them on his own personal tree.

```json
[
  {
    "id": 12,
    "label": "jdoe",
    "level": 1,
    "parent_id": 0,
    "first_position": 1,
    "position": 23,
    "complexity": 0,
    "is_readonly": 0,
    "access_type": "W",
    "can_create": 1,
    "can_edit": 1,
    "can_delete": 1,
    "is_personal": 1,
    "is_personal_root": 1,
    "deletion_protected": 0,
    "contains_deletion_protected": 0,
    "can_create_subfolder": 1,
    "can_rename_folder": 0,
    "can_move_folder": 0,
    "can_delete_folder": 0
  },
  {
    "id": 1,
    "label": "Production",
    "level": 1,
    "parent_id": 0,
    "first_position": 0,
    "position": 41,
    "complexity": 38,
    "is_readonly": 0,
    "access_type": "ND",
    "can_create": 1,
    "can_edit": 1,
    "can_delete": 0,
    "is_personal": 0,
    "is_personal_root": 0,
    "deletion_protected": 0,
    "contains_deletion_protected": 0,
    "can_create_subfolder": 1,
    "can_rename_folder": 1,
    "can_move_folder": 1,
    "can_delete_folder": 1
  },
  {
    "id": 2,
    "label": "Servers",
    "level": 2,
    "parent_id": 1,
    "first_position": 0,
    "position": 42,
    "complexity": 48,
    "is_readonly": 1,
    "access_type": "R",
    "can_create": 0,
    "can_edit": 0,
    "can_delete": 0,
    "is_personal": 0,
    "is_personal_root": 0,
    "deletion_protected": 0,
    "contains_deletion_protected": 0,
    "can_create_subfolder": 0,
    "can_rename_folder": 0,
    "can_move_folder": 0,
    "can_delete_folder": 0
  }
]
```

**Response Fields:**

| Field | Type | Description |
| ----- | ---- | ----------- |
| `id` | integer | Unique folder ID |
| `label` | string | Folder name (the user's login for their personal root folder) |
| `level` | integer | Depth level in the tree |
| `parent_id` | integer | Parent folder ID (0 for root) |
| `first_position` | integer | `1` for the user's personal root folder, to be listed first |
| `position` | integer | Tree position; the list is already sorted on it |
| `complexity` | integer | Minimum password strength required in this folder: `0` Weak, `20` Medium, `38` Strong, `48` Very strong, `60` Heavy (`0` also when no rule is set) |
| `is_readonly` | integer | `1` = read access only (`access_type` is `R`), `0` = the user can write |
| `access_type` | string | Effective access level: `W`, `ND`, `NE`, `NDNE` or `R` |
| `can_create` | integer | **Item right** — `1` when the user may create items in this folder. Does **not** authorize creating a subfolder |
| `can_edit` | integer | **Item right** — `1` when the user may edit existing items (`0` for `NE`, `NDNE`, `R`). Does **not** authorize renaming or moving the folder |
| `can_delete` | integer | **Item right** — `1` when the user may delete items (`0` for `ND`, `NDNE`, `R`). Does **not** authorize deleting the folder |
| `is_personal` | integer | `1` when the folder is part of a personal folder tree, `0` for the shared domain. Only your own personal folders are ever listed |
| `is_personal_root` | integer | `1` for the root of your personal tree. A personal root can never be renamed, moved or deleted |
| `deletion_protected` | integer | `1` when this folder itself is protected against accidental deletion |
| `contains_deletion_protected` | integer | `1` when this folder or one of its descendants is protected, so deleting this subtree is blocked |
| `can_create_subfolder` | integer | **Folder capability** — `1` when [`folder/create`](#create-folder) may use this folder as its `parent_id` |
| `can_rename_folder` | integer | **Folder capability** — `1` when this folder is eligible for a rename through [`folder/update`](#folder-update) |
| `can_move_folder` | integer | **Folder capability** — `1` when this folder is eligible to be moved. Describes the **source only**, see the warning below |
| `can_delete_folder` | integer | **Folder capability** — `1` when this folder is eligible for deletion through [`folder/delete`](#folder-delete), including the absence of administrative protection in its subtree |

> ⚠️ `is_readonly: 0` does **not** mean full write access. A folder granted as `ND`, `NE` or `NDNE` is writable but restricts deletion and/or edition — rely on `can_edit` / `can_delete` rather than on `is_readonly` alone, otherwise a legitimate call will come back as `403`.
>
> When several roles grant different levels on the same folder, they are combined with the rule selected in **Settings → Users → Permissions** (most restrictive by default: `R` > `NDNE` > `NE` = `ND` > `W`), exactly like the web interface. See [Rights management](../features/rights.md).

#### Item rights vs folder capabilities {#item-rights-vs-folder-capabilities}

The two families answer different questions and are **not** interchangeable:

| | `can_create` / `can_edit` / `can_delete` | `can_create_subfolder` / `can_rename_folder` / `can_move_folder` / `can_delete_folder` |
| --- | --- | --- |
| Scope | The **items stored in** the folder | The **folder itself** |
| Driven by | The folder access level (`W`, `ND`, `NE`, `NDNE`, `R`) | Access level **+** the global folder-management gate **+** personal-root protection |

A folder granted as `ND` illustrates the difference: `can_delete: 0` (you may not delete the items it contains) while `can_delete_folder: 1` (you may delete the folder itself).

The global folder-management gate is passed when **any** of these is true: you are an administrator, a manager, you hold *manage all users* or *create root folder*, the `enable_user_can_create_folders` setting is on, or the folder belongs to your personal tree.

> ⚠️ These four fields are **UI hints**. The server stays authoritative and re-runs every check when the mutation is actually attempted — never treat a `1` as a guarantee of success.
>
> ⚠️ `can_move_folder` qualifies the **source folder only**. [`folder/update`](#folder-update) separately validates the chosen destination: accessibility, read-only state, move into itself or into one of its own descendants, personal ↔ shared boundary, and the permission to move to the root. A `can_move_folder: 1` can therefore still be answered with a `403` or `422` depending on the destination you pick.

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | List returned successfully (empty list when no accessible folder) |
| 401 | Invalid or expired token |
| 403 | Access denied |
| 405 | HTTP method not supported (must be GET) |
| 500 | Server error |

**Example:**
```bash
curl -X GET "https://your-teampass.com/api/index.php/folder/writableFolders" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

Print `id`, depth, name and access on one line per folder, already in tree order:
```bash
curl -s -X GET "https://your-teampass.com/api/index.php/folder/writableFolders" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  | jq -r '.[] | [.id, .level, .label, (if .is_readonly == 1 then "read-only" else "write" end)] | @tsv'
```

---

### Create a folder {#create-folder}

> 📋 Creates a new folder based upon provided parameters

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `folder/create` |
| **Method** | POST |
| **URL** | `<Teampass URL>/api/index.php/folder/create` |
| **Content-Type** | `application/json` |
| **Headers** | `Authorization: Bearer <token>` |

**Request Body (JSON):**
```json
{
  "title": "New folder",
  "parent_id": 1,
  "complexity": 38,
  "duration": 0,
  "create_auth_without": 0,
  "edit_auth_without": 0,
  "icon": "fa-folder",
  "icon_selected": "fa-folder-open",
  "access_rights": "W"
}
```

**Body Parameters:**

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `title` | string | ✅ | Folder name |
| `parent_id` | integer | ✅¹ | Parent folder ID (0 for root if authorized) |
| `complexity` | integer | ✅¹ | Complexity level: 0 (Weak), 20 (Medium), 38 (Strong), 48 (Heavy), 60 (Very heavy) |
| `private` | boolean | ❌ | Create a personal (private) folder under your personal root. When `true`, `parent_id` and `complexity` become optional. Personal folders must be enabled for your account. |
| `duration` | integer | ❌ | Expiration delay in minutes (0 = no expiration) |
| `create_auth_without` | integer | ❌ | Allow item creation below the folder's minimum password strength (0/1). Omitted: inherit the parent's value, or 0 at root. Explicit 0 disables the exception. |
| `edit_auth_without` | integer | ❌ | Allow item editing below the folder's minimum password strength (0/1). Omitted: inherit the parent's value, or 0 at root. Explicit 0 disables the exception. |
| `icon` | string | ❌ | FontAwesome icon code (closed state) |
| `icon_selected` | string | ❌ | FontAwesome icon code (open/selected state) |
| `access_rights` | string | ❌ | Access type granted to your roles on the new folder: R (Read), W (Write), ND (No deletion), NE (No edit), NDNE (No deletion and No edit). **Defaults to `W`** when omitted. |

> ¹ `parent_id` and `complexity` are required for a **shared** folder. When `private` is `true` (personal folder), both are optional — `parent_id` defaults to your personal root and the complexity ceiling does not apply. The `personal_folder` flag is always derived server-side; it is never accepted from the client.
>
> A `title` made only of whitespace is rejected with `422`.

**Possible values for `complexity`:**

| Value | Level |
| ----- | ----- |
| 0 | Weak |
| 20 | Medium |
| 38 | Strong |
| 48 | Heavy |
| 60 | Very heavy |

**Possible values for `access_rights`:**

| Value | Description |
| ----- | ----------- |
| R | Read only |
| W | Read and write |
| ND | No deletion |
| NE | No edit |
| NDNE | No deletion and no edit |

**Response (success):**
```json
{
  "error": false,
  "message": "",
  "newId": "148"
}
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 201 | Folder created successfully |
| 400 | Missing required parameters |
| 401 | Invalid token or expired session |
| 403 | Create permission denied / personal folders disabled / read-only or foreign parent |
| 422 | Invalid parameters, numeric title, duplicate title, or complexity below parent |
| 500 | Server error |

**Example:**
```bash
curl -X POST "https://your-teampass.com/api/index.php/folder/create" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "title": "New folder",
    "parent_id": 1,
    "complexity": 38,
    "duration": 0,
    "create_auth_without": 0,
    "edit_auth_without": 0,
    "icon": "fa-folder",
    "icon_selected": "fa-folder-open",
    "access_rights": "W"
  }'
```

**Example (private folder):**
```bash
curl -X POST "https://your-teampass.com/api/index.php/folder/create" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{ "title": "My private folder", "private": true }'
```

---

### Update a folder {#folder-update}

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `folder/update` |
| **Method** | PUT |
| **URL** | `<Teampass URL>/api/index.php/folder/update` |
| **Content-Type** | `application/json` |
| **Headers** | `Authorization: Bearer <token>` |

Partial update: only `id` is required; any field you omit keeps its current value. Only `PUT` is accepted (other methods return `405`).

**Request Body (JSON):**
```json
{
  "id": 57,
  "title": "Renamed folder",
  "parent_id": 12,
  "complexity": 38
}
```

**Body Parameters:**

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `id` | integer | ✅ | Folder ID to update |
| `title` | string | ❌ | New folder name |
| `parent_id` | integer | ❌ | New parent ID (move). Cross-domain personal ↔ shared moves are rejected. |
| `complexity` | integer | ❌ | New complexity level. Must be one of 0, 20, 38, 48, 60 — any other value is rejected with `422`. |
| `duration` | integer | ❌ | Expiration delay in minutes |
| `create_auth_without` | integer | ❌ | Allow item creation below the folder's minimum password strength (0/1). Omitted: preserve the current value. |
| `edit_auth_without` | integer | ❌ | Allow item editing below the folder's minimum password strength (0/1). Omitted: preserve the current value. |
| `deletion_protected` | integer | ❌ | Administrative deletion protection (0/1). Only a TeamPass administrator may change it. |
| `icon` | string | ❌ | FontAwesome icon code (closed state) |
| `icon_selected` | string | ❌ | FontAwesome icon code (open/selected state) |

> `access_rights` cannot be changed here — folder rights are a roles-management concern. Personal **root** folders cannot be renamed or moved. At least one updatable field must be provided. An empty or whitespace-only `title` is rejected with `422`.

**Response (success):**
```json
{
  "error": false,
  "message": "Folder updated",
  "id": 57
}
```

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Folder updated successfully |
| 400 | Missing `id` or nothing to update |
| 401 | Invalid token or expired session |
| 403 | Update permission denied / read-only folder / personal root rename or move |
| 404 | Folder not found |
| 405 | Method not allowed (use PUT) |
| 422 | Empty or numeric title, duplicate title, invalid complexity level, circular/descendant move, cross-domain move, or complexity below parent |
| 500 | Server error |

**Example:**
```bash
curl -X PUT "https://your-teampass.com/api/index.php/folder/update" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{ "id": 57, "title": "Renamed folder" }'
```

---

### Delete a folder {#folder-delete}

| Info | Description |
| ---- | ----------- |
| **Endpoint** | `folder/delete` |
| **Method** | DELETE |
| **URL** | `<Teampass URL>/api/index.php/folder/delete?id=57` |
| **Headers** | `Authorization: Bearer <token>` |

Soft-deletes the folder **and all its descendants** into the recycle bin (restorable from **Utilities → Recycled bin**); every contained item is soft-deleted too. Only `DELETE` is accepted (other methods return `405`).

**Parameters:**

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `id` | integer | ✅ | Folder ID to delete (query string `?id=N` or JSON body). `0` (root) is rejected. |

**Response (success):**
```json
{
  "error": false,
  "message": "Folder deleted",
  "deleted_folders": [57, 58, 61],
  "deleted_items_count": 12
}
```

`deleted_folders` lists the folder plus every descendant that was removed.

**Response Codes:**

| Code | Description |
| ---- | ----------- |
| 200 | Folder deleted successfully |
| 400 | Missing or invalid `id` (including `0`) |
| 401 | Invalid token or expired session |
| 403 | Delete permission denied / read-only folder / personal root / a subfolder is read-only or not accessible |
| 404 | Folder not found |
| 405 | Method not allowed (use DELETE) |
| 409 | Folder or descendant protected against deletion, or active LAPR relationship in the subtree |
| 500 | Server error |

**Example:**
```bash
curl -X DELETE "https://your-teampass.com/api/index.php/folder/delete?id=57" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

---

## Secure Send Endpoints {#secure-send-endpoints}

> 📋 Create limited-view, expiring links to an item or a note for someone who has no TeamPass account

| Endpoint | Method | Description |
| -------- | ------ | ----------- |
| `secureSend/policy` | GET | Limits and options of the instance, to build the form |
| `secureSend/create` | POST | Creates a link for an item the user can read, or for a note |
| `secureSend/list` | GET | Lists the user's links that can still be opened |
| `secureSend/revoke` | DELETE | Revokes one of the user's links |

All four need the **read** right. Creating a link also needs **User can propose One-Time-View
links** and **Allow Secure Send from API clients** (Settings → API, off by default), and
**Allow sending ad-hoc notes/secrets** for a note; listing and revoking do not depend on *Allow
Secure Send from API clients*. The returned link is a secret. See
[Secure Send through the API](secure-send.md) for the payloads, the error codes and the rules
every client must follow.

---

## Error Handling {#error-handling}

All API endpoints may return the following standard HTTP error codes:

| HTTP Code | Description |
| --------- | ----------- |
| 200 | Request processed successfully |
| 201 | Resource created |
| 400 | Missing or invalid parameters |
| 401 | Missing, invalid or expired JWT token |
| 403 | User doesn't have permission to perform the action |
| 404 | Resource not found or unknown route |
| 405 | HTTP method not supported (the `Allow` header lists the supported one) |
| 409 | Conflict (stale `revision`, idempotency key reused or still processing) |
| 422 | Validation failed |
| 423 | Item reserved for editing or invalid edit reservation (`item_locked`) |
| 429 | Rate limit exceeded (`Retry-After` header) |
| 500 | Internal server error |
| 503 | API disabled in TeamPass settings |

**Error Response Format** (RFC 9457 `application/problem+json`):
```json
{
  "type": "about:blank",
  "title": "Forbidden",
  "status": 403,
  "detail": "Access denied to this item",
  "error": "Access denied to this item"
}
```

The `error` member repeats `detail` for older clients. Some endpoints add their own members,
such as the `reason` code of the [Secure Send endpoints](secure-send.md#errors).

---

## Best Practices {#best-practices}

### Security

1. **Token Management**
   - Store JWT tokens securely
   - Refresh tokens before expiration
   - Never share tokens in plain text

2. **API Keys**
   - Never commit API keys to version control
   - Use environment variables
   - Create separate API keys per usage context

3. **HTTPS**
   - Always use HTTPS in production
   - Avoid API requests over unsecured connections
   - **Use a fully trusted certificate whose FQDN matches the API URL.** Browser-based clients
     (the browser extension, any `fetch()` call) silently drop the connection **and the
     `Authorization` header** when the certificate is self-signed, expired, or its CN/SAN does
     not match the host — this usually surfaces as a `Failed to fetch` error. With an untrusted
     or mismatched certificate the request never reaches Teampass, so there is **no server-side
     log**. Command-line tools (`curl`) can bypass this with `-k`, but browsers cannot — this is a
     server/environment requirement, not an application bug.

### Performance

1. **Rate Limiting**
   - Respect request frequency limits
   - Implement retry mechanism with exponential backoff
   - Avoid intensive API call loops

2. **Caching**
   - Cache responses when appropriate
   - Respect data validity durations

### Development

1. **Parameter Encoding**
   - Properly encode all URL parameters
   - Use JSON for complex request bodies
   - Handle special characters in passwords

2. **Error Handling**
   - Always check HTTP response codes
   - Implement robust error handling
   - Log errors for debugging

3. **Permissions**
   - Verify the account has necessary permissions
   - Test with different access right levels

---

## Command-line client {#cli}

Teampass ships a small command-line client that wraps the JWT authentication and the most common endpoints. Two equivalent implementations are provided:

| Script | Platform | Requirements |
|---|---|---|
| `app/scripts/teampass-cli.sh` | Linux / macOS / any Bash shell | `curl` and `jq` |
| `app/scripts/teampass-cli.ps1` | Windows (native PowerShell) | PowerShell 5.1+ (built-in `Invoke-RestMethod`) |

The PowerShell version provides full feature parity with the Bash one — same commands, same options, same output — so Windows environments no longer need WSL, Git Bash or any third-party Bash runtime to use the API from the command line, Task Scheduler or an automation script.

**Configuration** — environment variables, or a configuration file (`~/.config/teampass/config` on Bash, `%LOCALAPPDATA%\teampass\config` on PowerShell):

```bash
export TEAMPASS_URL="https://your-teampass.com"
export TEAMPASS_LOGIN="jdoe"

# password mode
export TEAMPASS_PASSWORD="..."
export TEAMPASS_APIKEY="..."

# ...or token mode (Personal Access Token, see /authorizeToken)
export TEAMPASS_TOKEN="..."
```

On PowerShell, the same variables are set with `$ENV:TEAMPASS_URL = "https://your-teampass.com"`, or written as `TEAMPASS_URL="https://your-teampass.com"` lines in the configuration file.

**Commands (Bash):**

```bash
./app/scripts/teampass-cli.sh folders --tree          # folder tree with access rights
./app/scripts/teampass-cli.sh read 25                 # read an item
./app/scripts/teampass-cli.sh create 5 "My Server" "admin" "S3cr3t!" "Root credentials"
./app/scripts/teampass-cli.sh update 25 label "Updated Server"
./app/scripts/teampass-cli.sh search "server"         # by label
./app/scripts/teampass-cli.sh search "192.168." --by-desc
./app/scripts/teampass-cli.sh search "https://app" --by-url
```

**Commands (PowerShell):**

```powershell
.\app\scripts\teampass-cli.ps1 folders --tree         # folder tree with access rights
.\app\scripts\teampass-cli.ps1 read 25                # read an item
.\app\scripts\teampass-cli.ps1 create 5 "My Server" "admin" "S3cr3t!" "Root credentials"
.\app\scripts\teampass-cli.ps1 update 25 label "Updated Server"
.\app\scripts\teampass-cli.ps1 search "server"        # by label
.\app\scripts\teampass-cli.ps1 search "192.168." --by-desc
.\app\scripts\teampass-cli.ps1 search "https://app" --by-url
```

`folders --tree` renders the hierarchy directly, because [`folder/writableFolders`](#writable-folders) already returns the folders in tree order:

```
jdoe [12]
Production [1]
  Servers [2] (read-only)
    Databases [3] (read-only)
```

**Notes:**
- The JWT is requested **once per invocation** and kept in memory — never written to disk. Each authentication opens a server-side API session, so a script must not re-authenticate on every request.
- A `429` answer is retried once, honouring the `Retry-After` header.
- The configuration file holds credentials in clear text: keep it at `chmod 600` (Bash) or restrict its NTFS permissions to the current user (PowerShell).
- On Windows, an execution policy may block the script. Run it in the current session with `powershell -ExecutionPolicy Bypass -File .\app\scripts\teampass-cli.ps1 <command>`, or unblock the file with `Unblock-File .\app\scripts\teampass-cli.ps1`.
