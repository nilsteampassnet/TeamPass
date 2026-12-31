---
paths:
  - "app/api/**"
  - "public/api/**"
  - "tests/Unit/Api/**"
  - "docs/api/**"
---

# API Reference

## Entry Points

- **Public entry:** `public/api/index.php` (proxies to `app/api/index.php`)
- **App entry:** `app/api/index.php` — router, CORS, network ACL, JWT validation
- **Bootstrap:** `app/api/inc/bootstrap.php` — DB, autoloader, CRUD rights check
- **JWT utils:** `app/api/inc/jwt_utils.php` — `is_jwt_valid()`, `getApiJwtSigningKey()`
- **Controllers:** `app/api/Controller/Api/`
- **Models:** `app/api/Model/`

---

## Versioning

Routes are available both with and without the `v1` prefix — `BaseController::getUriSegments()` strips only `/v1/`:

```
GET /api/item/get          # legacy, treated as v1
GET /api/v1/item/get       # explicit v1
GET /api/v2/item/get       # unknown version → 404 "Unknown route"
```

All responses include `X-Api-Version: 1`.

**Authenticated discovery** — `GET /api/v1/misc/capabilities` runs after session,
source-token and CRUD checks and before building the folder cache. Keep its explicit
allow-list in `ApiCapabilitiesModel` in sync with OpenAPI and the actual permission
predicates. The flags describe global eligibility only. Never return credentials,
settings arrays, role lists or object data. The extension settings route stays independent.
A new route must be mapped in `ROUTE_FEATURES` (`tests/Unit/Api/ApiCapabilitiesTest.php`).
`item_leases` is announced from `ItemController::leaseAction`: rename both together.

**OpenAPI contract:** `GET /api/v1/openapi.json` serves the machine-readable OpenAPI 3.1 spec (static file `app/api/openapi.json`, no JWT required, gated by the global `api` setting). The sentinel test `tests/Unit/Api/OpenApiContractTest.php` keeps the spec and the controllers in sync (every documented path ↔ a `*Action` method).

---

## Error envelope (RFC 9457)

All error responses use `Content-Type: application/problem+json`:

```json
{ "type": "about:blank", "title": "Bad Request", "status": 400, "detail": "<message>", "error": "<message>" }
```

The legacy `error` member duplicates `detail` and is kept for backward compatibility (browser extension, scripts) for one major version. Extension members go through the 4th parameter of `BaseController::sendProblem()` (`$extraMembers`), which can never override the standard ones — the Secure Send endpoints use it for their `reason` code. Status lines use standard reason phrases only. `405` responses carry an `Allow:` header listing the supported methods. Empty collections return `200` + `[]` (never a 204 with a body). Exposed headers for browser clients: `Access-Control-Expose-Headers: X-Api-Version, X-Total-Count, Location, Allow, Idempotency-Replayed, Retry-After, Content-Disposition, X-TeamPass-Recovery-Generation`.

---

## Transport & throttling

**HTTPS enforcement** — setting `api_require_https` (Settings → API; **`1` on new installs, `0` after an upgrade** so existing HTTP integrations keep working — a health-check warning is raised instead). When enabled, any API request over plain HTTP gets `403` + problem body. `X-Forwarded-Proto: https` is honoured for TLS-terminating reverse proxies.

**Trusted TLS certificate required for browser clients** — the browser extension (and any `fetch()`-based browser client) only completes a request over HTTPS when the server presents a **fully trusted certificate whose CN/SAN matches the FQDN** the client targets. With a self-signed, expired, or FQDN-mismatched certificate the browser **silently drops the connection and the `Authorization` header** in the background: the request never reaches PHP, so there is **no server-side log**, and the client sees `Failed to fetch` / missing-auth errors. This is a **server/environment** issue, not an application bug — install a CA-trusted certificate matching the configured `cpassman_url` / `browser_extension_fqdn`. (Field-confirmed: a test environment with an untrusted/mismatched cert failed while the same build worked on a production server with a valid certificate.)

**Rate limiting** — setting `api_rate_limit_per_minute` (Settings → API; **`120` on new installs, `0` = disabled after an upgrade**). Sliding-window counter applied **per user and per IP** on every authenticated endpoint, after JWT validation (`teampass_api_rate_limit` table). Above the limit: `429` + `Retry-After: <seconds>` + problem body. `/authorize*` stays covered by the anti-bruteforce lock instead.

---

## Authentication

### `POST /api/authorize`

Generates a JWT. Does **not** require an existing JWT.

**Request body (JSON or form-data):**
```json
{ "login": "user", "password": "s3cr3t", "apikey": "<user api key>" }
```
Credentials must be in the body — query string is rejected (400).

**Response 200:**
```json
{
  "token": "<jwt>",
  "teampass_version": "3.2.1.0",
  "teampass_version_major": "3.2.1",
  "teampass_version_minor": "0"
}
```

**Server version** — `teampass_version` is `TP_VERSION . '.' . TP_VERSION_MINOR`; the two parts are also returned separately so a client needs no parsing. Added by `AuthModel::issueJwtForUser()`, so **both** `/authorize` and `/authorizeToken` return it. It is deliberately **not** a JWT claim: the token stays a pure credential, and an instance upgraded during a token's lifetime reports its new version at the next authentication instead of at token expiry. The same three keys are also served by `GET|POST /api/misc/refreshExtensionSettings` for clients that need to refresh the value without re-authenticating.

**Error responses:**

| Status | Condition |
|---|---|
| 400 | Missing parameters or credentials in query string |
| 401 | Invalid credentials (uniform message — no enumeration) |
| 401 | Account temporarily locked (bruteforce) |
| 503 | API disabled in settings |
| 500 | Internal error |

**Anti-bruteforce:** Failed attempts are recorded in `teampass_auth_failures` using the same thresholds as the web interface (`nb_bad_authentication`, `nb_bad_authentication_by_ip`, `bruteforce_lock_duration`). Events are logged in `teampass_log_system` with `tp_src=api`.

**Refusal causes (log only):** every refusal answers the same `401 Invalid credentials`; the cause goes to `log_system.label` through the single exit `AuthModel::refuseApiAuth()`. Labels and their precedence live in the DB-free `app/sources/api_auth_logic.php` (`apiAuthFailureLabels()`, also the list the logs page uses to classify API rows — a label missing there shows as Web): `api_user_unknown`, `api_user_disabled`, `api_access_not_enabled`, `api_token_auth_type_not_allowed`, `api_invalid_password`, `api_invalid_password_ldap` (the API compares with the hash saved at the last **web** sign-in, never the directory), `api_invalid_password_oauth2`, `api_private_key_needs_recrypt` (`users.special = recrypt-private-key`), `api_private_key_unavailable`, `api_invalid_apikey`, `api_invalid_token`, `api_token_decrypt_failed`, `api_token_key_outdated`. **Rule: never make the HTTP answer depend on the cause, and count the failure for every cause** — skipping it when the password is correct turns the lockout into a password oracle. The account-state checks run before the password is verified, so `api_access_not_enabled` says nothing about the password.

### `POST /api/authorizeToken`

Generates a JWT for an **OAuth2 (SSO) user** using a **Personal Access Token (PAT)** instead of a password + API key. Does **not** require an existing JWT.

OAuth2 users have no usable cleartext password (their stored `pw` is a hash of the non-secret Azure object id), so they cannot use `/api/authorize`. The PAT, generated from the web profile, carries a server-stored copy of the user's private key re-wrapped under a key derived from the token — letting the API unwrap it without the password. See `architecture-encryption.md` → "Personal Access Tokens".

**Gate:** requires the admin toggle **`oauth2_api_enabled`** (Settings → OAuth2, default off) **in addition to** the global `api` setting. Disabled → uniform 401 (`OAuth2 API access is disabled`).

**Request body (JSON or form-data):**
```json
{ "login": "user", "token": "<64-hex-char extension token>" }
```
Credentials must be in the body — query string is rejected (400). The token must match `^[a-f0-9]{64}$`.

**Response 200:** identical shape to `/api/authorize` — `{ "token": "<jwt>" }` plus the `teampass_version*` keys. The returned JWT is used exactly the same way (`Authorization: Bearer <jwt>`).

**Error responses:**

| Status | Condition |
|---|---|
| 400 | Missing parameters or credentials in query string |
| 401 | Invalid/expired token, unknown login, non-OAuth2 user, API access disabled (uniform message — no enumeration) |
| 401 | Account temporarily locked (bruteforce) |
| 503 | Global API disabled in settings |
| 500 | Internal error |

**Restrictions:** only `auth_type = 'oauth2'` users are accepted; local/LDAP users are rejected (they keep using `/api/authorize`). Same bruteforce protection and `tp_src=api` logging as the password path. On success, `teampass_api_tokens.last_used_at` is updated.

### `POST /api/auth/logout`

Revokes the **current API session** (requires `Authorization: Bearer <jwt>`). The `teampass_api_sessions` row matching the token's `jti` is flagged `revoked_at` — the JWT is then rejected with `401` on **every** endpoint until it expires. Legacy tokens without a session row wipe the user's single-row `teampass_api` session instead.

**Response 200:** `{ "error": false, "message": "Session revoked" }`. Only POST is accepted (405 + `Allow: POST` otherwise).

### API sessions (one per token)

Every `/authorize*` call inserts a row in `teampass_api_sessions` keyed by the JWT's `jti`: per-token wrapped private key (`encrypted_private_key` + `session_aes_key`), `key_tempo`, `user_agent`, `created_at`/`expires_at`/`last_used_at`/`revoked_at`. This enables **concurrent API clients on the same account** (each token decrypts with its own session row), per-token revocation, and the **"Active API sessions"** list in the user profile (list/revoke — handlers `list_api_sessions`/`revoke_api_session` in `users.queries.php`; key material is never returned). Per-request check in `api/index.php`: a revoked or expired session row → uniform `401`. Tokens issued before the table existed have no row and fall back to the legacy single-row session until expiry (max 24h). Expired rows are purged opportunistically at each authentication (24h grace).

### JWT Structure

- Algorithm: HS256
- Signing key: `api_jwt_secret` in `teampass_misc` (256-bit hex, lazy-generated on first use — **distinct from DB password**)
- Expiry: `api_token_duration` **minutes** (configurable in Settings → API, default 60). The server computes `exp = now + duration * 60`. The claim is carried in the JWT payload as the raw number so clients can compute `token_expiry = issue_time + api_token_duration * 60 * 1000` ms.
- Standard claims: `iss` (instance `cpassman_url`), `aud` (`teampass-api`), `iat`, `nbf`, `jti` (random 128-bit). `iss`/`aud` are validated only when present so pre-3.2.1 tokens keep working until expiry. Decode leeway: 60s.
- Administrators get `403` on every `/api/item/*` route: `itemAction()` (`app/api/inc/bootstrap.php`) refuses them before the controller is loaded. A new item endpoint must go through it.
- A session opened with an extension PAT carries `extension_token_id` (a paired device carries `source_token_id`); the PAT and its gates are rechecked on every request and by the WebSocket daemon (`apiExtensionSessionSourceAllowed()`).
- Key claims: `id`, `username`, `exp`, `key_tempo`, `is_admin`, `is_manager`, `allowed_to_create`, `allowed_to_read`, `allowed_to_update`, `allowed_to_delete`, `folders_list`

**Per-request revalidation:** `api/index.php` re-reads `disabled`/`deleted_at`/`api.enabled` and overrides `is_admin`, `is_manager` and the 4 CRUD claims from the DB on every request — disabling a user or revoking API rights takes effect immediately, not at token expiry. It also sets `is_read_only` from `users.read_only`, which is **not** a JWT claim; a consumer must treat a missing value as read-only (fail closed).

**Private key architecture:** User private key is encrypted with a per-session AES-256-GCM key (`session_aes_key`) stored server-side in the token's `teampass_api_sessions` row (legacy tokens without a row: the single-row `teampass_api`). The JWT carries only `key_tempo` (a reference) and `jti`. A stolen JWT alone cannot decrypt the private key. Read the key pair with `get_user_keys($userId, $keyTempo, $jti)`.

**No refresh token.** Re-authenticate via `/authorize` when expired.

---

## Item Endpoints

All require `Authorization: Bearer <jwt>`.

### `POST`, `PUT`, `DELETE /api/v1/item/lease?id=…`

An optional reservation requires a live API session, update permission and current
edit access. POST returns `token`, `revision` and `expires_at` (Unix seconds).
Keep the opaque token in memory. Send it only in `X-TeamPass-Item-Lease` with
the same Bearer session on PUT to renew, DELETE to cancel or a write to that item.
Never put the token in URLs or logs. Treat the lease as consumed after a successful write.
If post-update cleanup fails, the save still succeeds and the lease can remain until expiry.
Logout, revocation and expiry invalidate it. If the acquisition response is lost,
wait for expiry before acquiring again.

An editing browser tab blocks API writes even from the same account. A crashed
tab can hold the reservation for the heartbeat timeout (normally five minutes).
Two API logins of that account also have separate ownership. Reads remain available.

A live editor or invalid lease returns `423` with `code` set to `item_locked` on
`/item/lease`, `/item/update`, `/item/delete`, `/webauthn/create`, `/webauthn/delete`
and attachment uploads and removals. A blocked attachment write without a token
includes `Retry-After` in seconds. Never discard an invalid token and retry implicitly.
Keep the original revision when updating or deleting an item. Stale revisions and a busy
short-lived database guard still return `409`.

### `GET /api/item/summaries`

Browse without opening items. Requires `allowed_to_read`. Supply `folders` (comma-separated
positive IDs, optionally bracketed, no recursion), `label` (literal substring of the
displayed label, ignoring case and accents), or both for their intersection. Use query
parameters only. Empty pairs and unknown options are ignored. Duplicate supported
parameters, malformed filters and missing filters return `400`. Use unsigned decimal
integers without leading zeros. `limit` defaults to 50 (1–500) and `offset` to 0.

`label_mode=all` (announced by `supported.item_summary_label_terms`) requires every
whitespace-separated term of `label`, in any order, before counting and paging. It takes
1 to 5 terms of at most 100 characters. More terms, any other mode or a missing `label`
return `400`, so a client sending raw user input needs a fallback.

Returns an array of `{ id, folder_id, label, revision, login, url, has_otp, favicon_url, fa_icon, tags }` ordered by decoded label then ID,
with `Cache-Control: no-store` and `X-Total-Count` before pagination. The same live folder
and item restrictions as `item/get` apply. Only items with a stored password and a
non-empty sharekey for the caller qualify. Unknown and inaccessible folders contribute
no rows. This path does not load private keys, decrypt items, migrate keys or log
`at_shown`. Keep query strings out of logs. Open the selected item explicitly with
`item/get?id=…`. Never fall back to automatic full reads on older servers.

---

### `GET /api/item/get`

Get items by ID, label or description.

**Compatibility change.** Reads and search totals now exclude inactive items
(`inactif = 1`), items in missing or unreadable folders and personal items outside the
caller's own personal tree. The server rechecks folder permissions even for items in
`restricted_items_list`. An invisible ID yields `200` and `[]`.

**Params:** `id` (int) OR `label` (string) OR `description` (string), optional `limit` (default 50, max 500) and `offset` (default 0) for searches. Missing all three → `400`.

**Pagination:** label/description searches return `X-Total-Count` (total matches in accessible folders, before per-item sharekey filtering).

**Response:** array of full item objects including `id`, `revision`, `revision_changed_at`, `label`, `description`, `login`, `email`, `url`, `pwd`, `path`, `id_tree`, `folder_label`, `totp`, `favicon_url`, `tags` and `fields`.

**`revision`** — monotonic item revision, allocated from the `teampass_items_revisions` journal on every content change (item row, custom fields, tags, attachments, OTP, move, delete, restore). `0` = never changed since the column was introduced. Also returned by `item/inFolders`, `item/findByUrl`, `item/create` and `item/update`. See `architecture-item-revisions.md`.

**`revision_changed_at`** — Unix UTC timestamp in seconds paired with `revision`. It changes only
when a functional content revision is allocated, never on a read or ciphertext-only rewrite.
`null` means the exact date is not known, notably for revision 0 or when an upgrade could not find
the current revision in the prunable journal. Returned everywhere `revision` is returned.

**Custom fields:** `fields` is an array of `{ id, title, type, masked, value }` for the item's folder-associated categories. Encrypted values are decrypted via `decryptUserObjectKeyWithMigration()` on `sharekeys_fields` (+ `base64_decode`); empty when no sharekey is available yet. Only present when `item_extra_fields` is enabled. Also returned by `item/inFolders`.

**Field role visibility:** a field restricted via `categories.role_visibility` (Custom Fields → "Restrict Visibility to") is **omitted entirely** from `fields` for a user holding none of those roles — its value is never decrypted nor returned. `role_visibility = 'all'` (or a role the user holds) ⇒ returned. The check uses the requesting user's `fonction_id` and mirrors the web item card (`core.php` *LOAD CATEGORIES*); there is **no admin bypass**. Enforced in `ItemModel::getItemCustomFields()`.

**Permissions:** `allowed_to_read`. Uses folder access constraint — IDOR protection via sharekey (item skipped if no sharekey found for user). An item without a password has no sharekey: it is returned with `pwd: ""`, and the folder scope and item restriction alone decide.

**Item-level restriction:** an item narrowed after creation to a subset of users (`items.restricted_to`) or of roles (`restriction_to_roles`) is **omitted** for a caller outside that subset, exactly like the web refuses to open it. Folder membership and the presence of a sharekey do not express the restriction — narrowing an item never revokes the sharekey an excluded user already holds — so this is a distinct check, enforced at the single read choke point `ItemModel::getItems()` and therefore shared by `item/get`, `item/inFolders` and `item/changes`. The `manager_edit` derogation is **not** honoured: it only ever widened the item card on the web, never the password itself. `X-Total-Count` counts the same predicate.

**LIKE search:** `label` and `description` use equality by default. Set `like=1` for a substring search. The `%` and `_` characters in the input are escaped.

---

### `GET /api/item/inFolders`

Get items in one or more folders.

**Compatibility change.** Lists and totals recheck current folder permissions and
exclude inactive items (`inactif = 1`), items in missing or unreadable folders and
personal items outside the caller's own personal tree. An entry in
`restricted_items_list` cannot override a revoked folder grant.

**Params:** `folders` (comma-separated or JSON array of folder IDs), optional `limit` (default unlimited, max 500) and `offset` (default 0; forces `limit=50` if no limit given). Returns `X-Total-Count`; empty result → `200` + `[]`.

**Permissions:** `allowed_to_read` + the item-level restriction described under `item/get`.

---

### `GET /api/item/findByUrl`

Find items by URL match.

**Params:** `url` (non-empty string, otherwise `400`), encoded once by the client. `getQueryStringParams()` already decodes it: never call `urldecode()` on it again, or `+` and `%2B` stop matching. The `\`, `%` and `_` characters are escaped before the LIKE query.

**Response:** array of `{ id, revision, revision_changed_at, label, login, url, folder_id, has_otp, favicon_url }`. Empty result → `200` + `[]`.

**Permissions:** `allowed_to_read` + the item-level restriction described under `item/get` (this endpoint builds its own query, so the predicate is applied there).

---

### `GET /api/item/getOtp`

Get current TOTP code for an item.

**Params:** `id` (int, required).

**Response 200:**
```json
{ "otp_code": "123456", "expires_in": 25, "item_id": 123 }
```

**Error codes:** 400 (missing id), 403 (access denied / OTP not enabled), 404 (item not found / OTP not configured), 500 (decrypt failed).

**Permissions:** `allowed_to_read` + folder access + item-level restriction check (`403` when the caller is outside `restricted_to` / `restriction_to_roles`; evaluated **before** the TOTP secret is decrypted).

---

### `GET /api/sync/state`

Advertised by `supported.sync_state` and `permissions.synchronization.state`.
Compare the last `state_tag` using `previous`. Use `include=folders` for the
authorized tree. Resolve live grants without populating the folder cache.
An unchanged tag still requires item reconciliation because an individual
restriction or a late sharekey can change visibility independently.

### `GET /api/item/changes`

**Access tracking.** With `supported.scope_sync`, use `mode=scope` and its own
`ac1_` cursor chain. Follow the catalogue acknowledgement rules below.
Each readable entry includes a catalogue-local `ref`. Removals carry only that
reference. Derive the completed cycle's `state` in the same snapshot as the
final visibility comparison. Revalidate the session and grants after acquiring
the catalogue lock. See [access change tracking](../../docs/api/api-basic.md#scope-sync).

**Catalogue protocol.** Announced by `supported.summary_sync` in `misc/capabilities`. Use `mode=summary` without `since` or `generation`. Start
without `cursor`, then send the last opaque cursor with every page and poll.
Never retry as a full read. A server unaware of the mode rejects the missing
`since`. The client commits the cursor with its page and follows `has_more`,
including empty pages. A reset requires a fresh catalogue. See
[the protocol and error handling](../../docs/api/api-basic.md#item-summary-sync).
The closed summary entry has `id`, `folder_id`, `label`, `revision` and nullable
`revision_changed_at`, not the other fields of `item/summaries`
(the catalogue fingerprints do not cover them). Only acknowledged IDs can appear in `removed`, without a reason.
The controller dispatches before any private key retrieval. The catalogue
requires an active API session and the same read permissions as summaries.

**Full items (mode omitted).**

Delta feed for offline clients (mobile vault). Answers "what must I apply since revision N".

**Params:** `since` (int, **required**, exclusive; `0` on a first sync), `limit` (default 200, max 1000).

**Generation support is required for every offline client.** Send `generation`
(32 lowercase hexadecimal characters after recovery, omit the parameter before the first recovery)
adopted from the full-sync response on every delta request. Every response includes the current generation
(empty before the first recovery). A missing/mismatched generation or a cursor
beyond the current journal forces a full sync, including when the restored
sequence has subsequently caught up with an old client's cursor. Persist cursor
and generation together only after rebuilding the cache. A client that does not
persist and resend this value receives `full_sync_required` on every request after
recovery and cannot resume delta synchronization; repeatedly rebuilding the cache
without adopting the generation does not resolve that loop.

**Response:** `{ cursor, generation, has_more, full_sync_required, changed[], removed[] }`. `changed` carries full item payloads (same shape and same code path as `item/get`); `removed` is `{ id, revision, revision_changed_at, reason }` with `reason` in `deleted` | `purged` | `out_of_scope`. The revision/date pair comes from the winning journal row after deduplication.

**Cursor-based, not offset-based** — a change feed has no stable total, so no `X-Total-Count`. Store `cursor`, resend it as `since`, repeat while `has_more`.

**`full_sync_required: true`** when `since === 0` or `since < MIN(revision) - 1`. Covers a first sync (items untouched since the column was introduced are at revision `0` and have **no journal entry**, so a delta would miss them), a client older than the sync window, and an empty journal. The client reads the vault via `item/inFolders` and adopts the returned `cursor`.

**The journal is the scan target, not `items`** — it is the only place where a hard-deleted item, or one that left the caller's folders, still leaves a trace. `items_revisions.previous_folder_id` (set on move) is what makes `out_of_scope` detectable without leaking any item id the caller never had access to.

**Rule: the cursor stops before an undeliverable change.** An item whose sharekeys are still being distributed by the background task is visible but not readable; advancing past it would hide it from that client permanently. `has_more` stays true and it is offered again. An item without a password is not in that case: clearing the password deletes its sharekeys, so it is delivered at once with `pwd: ""`. Skipping it froze the cursor for good, with every later change.

**Rule: an item the caller has been restricted from leaves as a tombstone, not as a hole.** The item-level restriction is applied to the delta's *visibility* clause, not only to its payload, so narrowing an item reports it once in `removed` with `reason: out_of_scope` and the offline client drops its cached copy. Applying it to the payload alone would leave the item permanently "visible but undeliverable" and freeze the cursor.

**Not covered:** losing access to a whole folder produces **no** journal entry (nothing changed on the items). Clients must also reconcile against `folder/writableFolders` and drop cached items whose folder disappeared.

**Permissions:** `allowed_to_read` (`'changes'` is in the `checkUSerCRUDRights()` read whitelist, `api/inc/bootstrap.php`).

---

### `GET /api/item/allTags`

Get all distinct item tags accessible to the user.

**Response:** array of tag strings.

**Scope:** tags of non-deleted items in the caller's accessible folders only, minus any foreign personal tree and any item the caller is restricted from — the same authorization as the item reads. Before 3.2.2.4 the handler did a bare `SELECT DISTINCT tag` over the whole table and disclosed the tags of every folder in the instance, contradicting this endpoint's own contract. A sharekey is **not** required: tags are metadata, and requiring one would make the list flicker while the background fan-out runs.

**Permissions:** `allowed_to_read`.

---

### `POST /api/item/create`

Create a new item.

**Body:** `label`, `password`, `folder_id`, optional `description`, `login`, `email`, `url`, `tags`, `totp`, `fields`, `restricted_to`, `restricted_to_roles`.

**Item restriction on creation (#5476):** `restricted_to` (user ids) and `restricted_to_roles`
(role ids) write `items.restricted_to` and `restriction_to_roles` inside the create transaction.
Syntax is normalized in the controller **before** the idempotency reservation
(`itemRestrictionNormalizeRequestedIds()`, DB-free, max 100 ids); the model
(`ItemModel::resolveCreateRestriction()`) then refuses with `422`: setting `restricted_to` off (or
`restricted_to_roles` off for roles), a personal folder, a user who is unknown, disabled, admin, a
system account or cannot open the folder (`getUserCompleteData()` + `buildUserFoldersList()`, the
same resolution as that user's own API session), a role without a `roles_values` row on the folder.
**Rule: the author is always added to `restricted_to` when any restriction is set**
(`itemRestrictionUsersWithAuthor()`) — otherwise the caller would get `403` on its own item.
The restriction changes no sharekey (the background fan-out still keys every folder member), exactly
like the web. Non-empty lists only enter the idempotency fingerprint, so legacy fingerprints match.
Also on `PUT /item/update` (see there).

**Optional idempotency:** `Idempotency-Key: <opaque-key>` (1–128 visible ASCII characters,
without spaces). Its identity is scoped to the authenticated user and `item.create`. The first
accepted request returns the normal `201`; an identical replay within the configured offline-sync
window (`offline_sync_window_days`, 90 days by default, `0` for no limit) returns the exact stored
result and `Idempotency-Replayed: true` without repeating any write or side effect. Reusing the key
with a different functional payload returns `409`. A concurrent request still holding the key's
processing lease also returns `409` with `Retry-After`. The fingerprint covers every functional
create field, including credential, TOTP and custom-field values, but is a server-secret HMAC:
neither those values, the request body nor the raw key is persisted.

**Custom fields:** `fields` = array of `{ id, value }` (field id + value). Encrypt-before-INSERT for encrypted categories; creator sharekey created synchronously, other users via the `new_item` background task. Only fields tied to the folder are stored; empty values ignored. Requires `item_extra_fields`.

**Response 201:** `{ error: false, message, newId, revision, revision_changed_at }` + `Location: /api/v1/item/get?id=<newId>` (path-absolute reference). An idempotent replay preserves both. Validation failures → `422`; missing fields or invalid idempotency key → `400`; folder not allowed / read-only → `403`.

**Permissions:** `allowed_to_create`. Blocked with 403 if folder is read-only for user.

---

### Item attachments

| Route | Request and result | Permission |
|---|---|---|
| `POST /api/item/attachments?id=N` | One `application/octet-stream` body with a known `Content-Length`, a required `Idempotency-Key` and the percent-encoded UTF-8 name in `X-Attachment-Name`. Returns `201` with `id`, `item_id`, and the download `Location`. | API update and current item edit access. |
| `GET /api/item/attachments?id=N` | Returns confirmed files as an array of `{id, name, size}`, with byte sizes. | API read and current item read access. |
| `GET /api/item/attachment?id=N&file_id=M` | Returns the original bytes with `Content-Disposition` and `Cache-Control: no-store`. | API read, current item read access, and a usable sharekey for encrypted files. |
| `DELETE /api/item/attachment?id=N&file_id=M` | Remove one confirmed file with no body. Send `Idempotency-Key` and the generation from the list, including `initial`. Returns `200` with `{"item_id":42,"id":17,"deleted":true}` for item 42 and file 17. | Current API session, API update and current item edit access. |

Use the item ID returned by `POST /api/item/create`. Calculate SHA-256 on the original
file and independently on the downloaded response body. The API preserves file bytes
including images. The instance size and extension settings apply to new writes.
Proxy and PHP body limits also apply to replays. Empty files return `422`.
A new upload is rejected before TeamPass copies its body to temporary storage if
it exceeds the configured limit (`413`) or if the limit is missing, invalid or zero
(`503`). When the size policy now blocks a previously accepted upload, a replay
still verifies the actual bytes without creating an application staging file.

Before the initial upload, list the item's attachments and save the response header
`X-TeamPass-Recovery-Generation` (initially `initial`). Send that value on the upload
and preserve it on every retry. Recovery clears the replay journal and changes the
generation. The previous generation returns `409` with the current generation, so
verify the item identity and reconcile attachment names and SHA-256 values before
starting a new upload with the new generation. Once the first recovery has taken
place, an upload without this header also returns `409`.

Retry the complete upload with the same account, item, key, generation, exact filename
and bytes. The exact input name participates in replay matching. The stored and
displayed name drops leading and trailing spaces and uses the Web attachment format.
If the TeamPass upload limit is missing or unusable, its effective limit falls back
to PHP's positive upload limits. Use a fresh JWT if
necessary. A completed retry in the same generation and the configured offline
synchronization window returns the original `201`, ID and `Location` with
`Idempotency-Replayed: true`.
A conflict with `Retry-After` can be retried after that delay. A conflict caused by a
different request under the same key requires a different key. Current access is
required on replays. Replaying the **upload** of a removed attachment returns `404`.

For removal, check `supported.attachment_delete`, `permissions.attachments.delete`
and `policies.attachment_delete_idempotency`. Within the replay window, retry after a
lost response with the same account, key, IDs and saved `X-TeamPass-Recovery-Generation`.
After rechecking access, the API returns the original `200` with
`Idempotency-Replayed: true`. A new key for the missing file returns `404`.
If the generation changes, stop retrying, list again and confirm the selection
before starting any new removal.

### `PUT /api/item/update`

Update an existing item. **Only PUT is accepted** — POST returns 405.

**Body:** `id` (required), at least one of: `label`, `password`, `description`, `login`, `email`, `url`, `tags`, `anyone_can_modify`, `icon`, `folder_id`, `totp`, `fields`, `restricted_to`, `restricted_to_roles`.

**Restriction change (#5476)** — `ItemModel::resolveUpdateRestriction()`. Each list sent **replaces**
the stored one, `[]` clears it, absent/`null` keeps it. **Rule: only the entries the request adds
are validated** (`assertRestrictionEntriesAllowed()`, same checks as create, against the folder the
item ends up in) — a read-modify-write client resending the current lists must never be refused
because a listed user was disabled since, and lifting a restriction is always allowed. The caller is
kept in `restricted_to` whenever a restriction remains (web edit form parity). A no-op (same sets
after the caller rule) writes nothing. An effective change writes `items.restricted_to` and replaces
`restriction_to_roles` in **one transaction**, then logs `at_modification` / `at_restriction :
<previous> => <new>` (names, like the web) — that entry bumps the revision, which is what lets
`item/changes` send the `out_of_scope` tombstone to a user just excluded. Excluded from the generic
`at_modification` entry like `at_pw`. Part of the personal→shared conflict list (`422`).

**Optimistic concurrency — `revision` (optional).** The revision the client's edit was based on. When it differs from `items.revision`, the update is rejected with `409` and **nothing is written**; omitting it keeps last-writer-wins, so existing clients are unaffected. It is a **precondition, not an updatable field**: it is absent from the `$updateableFields` list in `ItemController::updateAction()`, so `{id, revision}` alone still answers `400 'At least one supported field to update must be provided.'`, and it never triggers the personal→shared move conflict guard.

**Password history.** When a non-empty `password` is supplied, the server decrypts the current
value before any mutation and compares it with `hash_equals()`. An unchanged password is a password
no-op: by itself it causes no ciphertext rewrite, sharekey fan-out, password-history row or revision. A real change stores the
previous value in `log_items.old_value`, encrypted with the application master key and tagged
`at_pw`, exactly like the web UI. Failure to recover or prepare the old value aborts before mutation.

**Rule: a password update needs a usable sharekey and fails closed without one** — this is a
behaviour change, clients must handle it. When the caller holds no `sharekeys_items` row for the
item, or the row cannot be decrypted, the update is rejected with **`422`** and nothing is written;
previously it silently succeeded and left a hole in the password history. The common transient
cause is the FUNC-1 background fan-out: after another user creates or updates a public item, only
that editor holds a sharekey until the background task distributes the rest. **Retry** — the
message says so — and only treat it as permanent if it survives the encryption-keys repair task.
Every other field stays updatable in the meantime; only `password` needs the current value.

**Custom fields:** `fields` = array of `{ id, value }`. Created if absent, updated only when the value changed (current value decrypted for comparison); encrypted fields re-encrypted and sharekeys refreshed synchronously for all eligible users (consistent with the password path). Empty values ignored. Requires `item_extra_fields`.

**Move (`folder_id` change).** A `folder_id` equal to the current one is a no-op, not a move. Any real move now emits the same side effects as the web UI — `at_moved` audit log, item cache refresh, source/destination folder counters, and an `item_moved` WebSocket event to both folders — for **every** transition type, not only personal→shared.

**Move rights — same rule as the web `move_item`** (GHSA-q47m-rvr6-jqw7): a real move needs **delete** on the source folder (`canDeleteInFolder()` — `ND`/`NDNE` refused) and **edit** on the target folder (`canEditInFolder()` — `NE`/`NDNE`/`R` refused), both answered `403` before anything is written. Taking an item out of a folder is a removal from it, and a move can carry content fields in the same request (every transition but personal→shared), so "not read-only" is not enough on either side. Before 3.2.2.5 the source only needed edit and the target only needed "not read-only".

**Personal → shared** is special: the item's object keys must be recovered and redistributed to every eligible user, which `movePersonalItemToSharedFolderSynchronously()` (`sources/main.functions.php`) does in its own transaction. Consequences for clients:

| Condition | Status |
|---|---|
| Combined with a field that would also be written (`label`, `password`, `description`, `login`, `email`, `url`, `tags`, `anyone_can_modify`, `icon`, `fields`, `totp*`, `restricted_to*`) | `422` — submit the move as a dedicated request |
| A source encryption key is missing or unusable | `422` — the item stays personal, nothing is destroyed |
| The item was moved or re-encrypted concurrently | `409` — retry |

Unknown extra keys in the payload are **not** a conflict: the guard keys off the fields that would actually be written, exactly like the rest of `updateItem()`. **Shared → personal** narrows the keys to the new owner: every sharekey of the item, its custom fields, its attachments and its log entries that does not belong to the caller or to a TeamPass system account (TP_USER above all, the recovery key) is deleted in the same transaction as the folder change — the invariant the web move and SEC-8 already enforce. When the caller does not hold a key on the item or on one of its encrypted objects (typically while the background fan-out is still running), the move answers `422` and nothing is written: narrowing anyway would leave that object with the recovery key alone. Shared→shared and personal→personal keep their previous behaviour.

**LAPR-owned items** (Linux Account Password Rotation, see `architecture-lapr.md`). Two independent guards, both returning `409` and both **inactive when the LAPR module is disabled**:

| Condition | Status |
|---|---|
| The item is a LAPR **managed target** and `login` or `password` would actually change | `409` — rotate through LAPR or remove the managed account first |
| The item is a managed target **or** an SSH credential and `folder_id` points to a **personal** folder | `409` — LAPR reads the item as the server, which only works in a shared folder |

The password guard compares against the **decrypted** current value, so resending the unchanged password (typical read-modify-write client) is not a conflict; a password that cannot be decrypted fails closed. Every other field (`label`, `description`, `url`, `tags`, custom fields, …) stays editable on a managed item, and a move between shared folders is unaffected.

**Error bodies:** validation failures (`InvalidArgumentException` / `UnexpectedValueException`) return their message with `422`. Every other internal failure returns a generic `500` — the exception message is written to the server log only, never to the client.

**Item-level restriction:** a caller outside the item's `restricted_to` / `restriction_to_roles` subset gets `403` and **nothing is written**, mirroring the web `update_item` handler, which refuses in the same case. This matters beyond confidentiality: a password written by an excluded user is then redistributed to every folder member by the sharekey fan-out.

**Permissions:** `allowed_to_update`. Source folder must allow edit (`canEditInFolder()` — refuses `R`, `NE`, `NDNE`). If `folder_id` changes (move), the **source folder** must also allow delete (`canDeleteInFolder()` — refuses `ND`, `NDNE`) and the **target folder** must allow edit (`canEditInFolder()` — refuses `R`, `NE`, `NDNE`), like the web `move_item` (GHSA-q47m-rvr6-jqw7).

---

### `DELETE /api/item/delete`

Soft-delete an item.

**Params:** `id` (int), optional `revision` (unsigned 32-bit integer). When supplied, `revision`
is an optimistic-concurrency precondition checked against the locked item row immediately before
the mutation. A mismatch returns `409` with no delete, audit, revision, cache change or WebSocket
event. Omitting it or sending an empty query value preserves the historical last-writer-wins
behavior.

**Optional idempotency:** `Idempotency-Key` follows the same syntax and configured replay window as
create, scoped to the authenticated user and `item.delete`. Its fingerprint contains the item id
and the expected revision (including omission). A replay returns the original successful result
with `Idempotency-Replayed: true`; it never deletes again, so a later restoration is not undone.
The same key with another item or revision returns `409`; an in-progress request returns `409` and
`Retry-After`.

**Response 200:** `{ error: false, message, item_id, revision, revision_changed_at }`. The
revision/date pair is the deletion revision later exposed by `GET /item/changes`.

**LAPR:** `409` while the item is still referenced by a non-deleted managed account or enrolled endpoint — remove the managed account or reconfigure the endpoint first. The relationship has no FK, so deleting the item would orphan it and break rotation or endpoint authentication. Inactive when the LAPR module is disabled.

**Item-level restriction:** a caller outside the item's `restricted_to` / `restriction_to_roles` subset gets `403`. It is evaluated before the `Idempotency-Key` reservation, so a refused delete never consumes the key, and again under the item row lock inside the transaction so a concurrent restriction change cannot slip through.

**Permissions:** `allowed_to_delete`. Blocked with 403 if folder is read-only.

---

## Folder Endpoints

### `GET /api/folder/listFolders`

List all folders accessible to the authenticated user.

**Params:** optional `limit`/`offset` — applied to the **root-level** entries of the hierarchical tree; `X-Total-Count` is the number of root entries.

**Response:** array of folder objects with hierarchy info (`{ id, title, isVisible, complexity, childrens[] }`). No accessible folder → `200` + `[]`.

**`complexity`** — minimum password strength required in the folder (`0` | `20` | `38` | `48` | `60`, the `TP_PW_STRENGTH_*` scale). Read from `misc` (`type='complex'`, `intitule=<folder id>`) via a LEFT JOIN; `0` when the folder has no row (personal roots).

**Permissions:** `allowed_to_read`.

---

### `GET /api/folder/writableFolders`

List all folders accessible to the user with label, level, and read-only flag, **as a flat list in tree order**.

**Response:** array of `{ id, label, level, parent_id, first_position, position, complexity, is_readonly, access_type, can_create, can_edit, can_delete, is_personal, is_personal_root, deletion_protected, contains_deletion_protected, can_create_subfolder, can_rename_folder, can_move_folder, can_delete_folder }`.

- `complexity` — minimum password strength required in the folder (`0` | `20` | `38` | `48` | `60`, the `TP_PW_STRENGTH_*` scale). LEFT JOIN on `misc` (`type='complex'`, `intitule=<folder id>`); `0` when no row exists (personal roots). Same field as in `listFolders`.
- `access_type` — effective level resolved across every role with the configured multi-role rule (restrictive by default): `W` | `ND` | `NE` | `NDNE` | `R`
- `is_readonly: 1` ⟺ `access_type === 'R'` (no create, no edit, no delete)
- `can_create` / `can_edit` / `can_delete` — **item rights** on the folder's contents. **`is_readonly: 0` does not mean full write**: `ND` blocks delete, `NE` blocks edit, `NDNE` blocks both. Clients must read the granular flags or they will hit surprise `403`s on update/delete.
- `position` — the folder's `nested_tree.nleft`; rows are sorted `ORDER BY nleft ASC` (MPTT pre-order), so `parent_id` + `level` + `position` rebuild the exact hierarchy **including sibling order**. Before 3.2.2 the ordering was `nlevel ASC, title ASC` (alphabetical, sibling order lost).

**Folder-management capabilities** (added 3.2.2) — a second family, about the **folder itself**, not its items. `can_delete: 0` + `can_delete_folder: 1` on an `ND` folder is the canonical illustration of why the two must not be conflated.

- `is_personal` — `nested_tree.personal_folder`. Only the caller's own personal tree is ever listed (`AuthModel::buildUserFoldersList()` adds personal folders by `title = <user id>`; admins get `personal_folder = 0` only), so `1` means "mine" in practice.
- `is_personal_root` — `is_personal && parent_id === 0`. Never renamable / movable / deletable.
- `deletion_protected` — direct administrative protection on this folder. Only an administrator may change it through `folder/update`.
- `contains_deletion_protected` — direct or descendant protection; when `1`, `can_delete_folder` is `0` and the delete route returns `409`.
- `can_create_subfolder` / `can_rename_folder` / `can_move_folder` / `can_delete_folder` — computed by `FolderAccessModel::getFolderManagementCapabilities()` from: effective access + `!is_readonly` + the global folder-management gate (`hasFolderManagementPrivilege()`) + `!is_personal_root` (except create) + the matching API CRUD claim (`allowed_to_create` / `allowed_to_update` / `allowed_to_delete`).

**Rule: these four flags are UI hints, never an authorization decision.** `FolderModel::createFolder()/updateFolder()/deleteFolder()` re-run every check on mutation. In particular `can_move_folder` describes the **source only** — `updateFolder()` separately validates the destination (access, read-only, self/descendant cycle, personal ↔ shared boundary, root permission), so a `1` can still end in `403`/`422`.

**Global folder-management gate** — `FolderAccessModel::hasFolderManagementPrivilege($userData, $isPersonal, $enableUserCanCreateFolders)`: true when the folder is personal **or** the user is admin / manager / `user_can_manage_all_users` / `user_can_create_root_folder`, **or** the `enable_user_can_create_folders` setting is on. Reused by the three mutation adapters *and* by the capability evaluator, so the hint cannot drift from the route. `FolderManager::canCreateFolder()` (`sources/folders.class.php`) evaluates the same rule and stays the authoritative backstop on create — the adapter's copy is a documented fail-fast mirror. **The `$isPersonal` argument short-circuits the whole gate**, so callers must first establish the folder really belongs to the caller (`canUseFolder()` → `isFolderInsideAllowedPersonalRoot()`).

**Note:** the name is historical — the endpoint returns all accessible folders, not only writable ones. This is the endpoint to point API clients at when they need "the whole folder tree in one call" — `listFolders` returns a nested tree but carries no access rights.

**Known cost:** the access level is resolved per folder by `FolderAccessModel::getFolderAccessLevelForUser()` (up to 3 queries per folder, one resolution feeding all four item flags). The management capabilities add **no** query — they are pure computation over that resolution plus the JWT claims, and `getAllSettings()` is called once outside the loop. A batch resolver is a pending optimization.

**Known limitation:** `user_can_create_root_folder` and `user_can_manage_all_users` are **not** refreshed per request by `api/index.php` (unlike `is_admin`, `is_manager` and the four CRUD claims) — they stay frozen in the JWT until it expires. Both the hints and the mutation routes read the same stale claim, so they never disagree; revoking those two rights simply takes effect at the next authentication.

**Permissions:** `allowed_to_read`.

---

### `POST /api/folder/create`

Create a new folder (shared or personal, root or subfolder). Delegates to the shared `FolderManager` create engine — the same one used by the web UI — so the new folder is fully wired: nested tree rebuilt, `roles_values` populated, and same-role users' `cache_tree` refreshed. A WebSocket `folder_created` event is emitted.

**Body:** `title`, `parent_id`, `complexity` (required → `400` listing missing fields), `duration`, `create_auth_without`, `edit_auth_without`, `icon`, `icon_selected`, `access_rights`, `private`.

- **`personal_folder` is never accepted from the client** — it is derived server-side from the resolved parent. A `parent_id` inside the caller's own personal tree yields a personal folder.
- **`private` (optional boolean):** convenience for the extension to create a personal folder without knowing the personal-root id. When `true`: personal folders must be enabled for the user (`403` otherwise); `parent_id` is optional (defaults to the caller's personal root) and, when given, must be inside the caller's own personal tree (`422` otherwise); `complexity` is optional (personal folders skip the complexity ceiling).
- Creating **inside a read-only parent** or **another user's personal tree** → `403`.

**Response 201:** `{ error: false, newId }` — no `Location` header (no folder get-by-id endpoint yet). Invalid `complexity`/`access_rights`, numeric title, duplicate title, or complexity below the parent ceiling → `422`.

**Permissions:** `allowed_to_create` + admin/manager checks. Returns 403 if not allowed, or if the user has no accessible folders.

---

### `PUT /api/folder/update`

Update an existing folder. **Only PUT is accepted** — other methods return 405 + `Allow: PUT`. Delegates the write to `FolderManager::updateFolder()`; a WebSocket `folder_updated` event is emitted.

**Body:** `id` (required); every other field optional — **partial update**, unspecified fields keep their current value: `title`, `parent_id` (move), `complexity`, `duration`, `create_auth_without`, `edit_auth_without`, `deletion_protected`, `icon`, `icon_selected`. At least one updatable field must be present → else `400 'Nothing to update'`.

- **`access_rights` is not updatable here** — editing the rights of an existing folder is a roles-management operation (`roles_values`), not a folder-form field (mirrors the web `update_folder`, which also ignores it on update).
- **`personal_folder` is derived**, never client-controlled.
- **Personal ROOT folders cannot be renamed or moved** → `403`.
- **Move guards:** a folder cannot be moved into itself or into one of its descendants (`422`); the target parent must be accessible, not read-only, and inside the caller's own personal tree (`403`). **Cross-domain moves (personal ↔ shared) are rejected** with `422 'Moving a folder between personal and shared trees is not supported'`.
- Numeric title, duplicate title (when `duplicate_folder = 0`), or complexity below the parent ceiling → `422`.

**Response 200:** `{ error: false, message: "Folder updated", id }`.

**Permissions:** `allowed_to_update`. The folder (and, on a move, the target parent) must not be read-only for the user.

---

### `DELETE /api/folder/delete`

Soft-delete a folder and **all its descendants** into the recycle bin; every contained item is soft-deleted. The `nested_tree` rows are removed but preserved as JSON in `misc` (`type='folder_deleted'`), restorable from **Utilities → Recycled bin** — the byte-compatible format the web delete produces. **Only DELETE is accepted** — other methods return 405 + `Allow: DELETE`. A WebSocket `folder_deleted` event is emitted per removed folder.

**Params:** `id` (single folder id — query string `?id=N` or JSON body). `id = 0` (root) is rejected with `400`.

- **Personal ROOT folders cannot be deleted** → `403`.
- Inaccessible / read-only / another user's personal tree → `403`.
- A folder protected against accidental deletion, or an ancestor selection containing a protected descendant, returns `409` before any mutation.
- While LAPR is enabled, a subtree containing an active managed item or endpoint credential returns `409`; move or unlink those items first.

**Response 200:** `{ error: false, message: "Folder deleted", deleted_folders: [57, 58, 61], deleted_items_count: 12 }` — `deleted_folders` lists the folder plus every descendant that was removed.

**Sharekeys note:** soft-deleted items keep their `sharekeys_items` rows so a restore works — no sharekey work is performed.

**Permissions:** `allowed_to_delete`. Blocked with 403 if the folder is read-only.

---

## User Endpoints

### `GET`, `PUT`, `DELETE /api/v1/user/favorites`

See the [bookmark protocol](../../docs/api/api-basic.md#user-favorites).
Dispatch before the folder cache, with a verified API session. Check the live
account, feature and read grants again after locking. GET and PUT use the
summary predicate. DELETE can remove a stale preference without revealing its
previous state. Keep the web and API writers under the same account lock.
Bookmarks do not open items, change revisions or acquire editing leases.
Only `include_favorite=1` on summaries, get, inFolders and findByUrl adds
`is_favorite`. Keep both summary schemas closed. The opt-in response contains
all nine fields of `ItemListEntry` plus `is_favorite`. The catalogue stays unchanged.

### `GET /api/user/list`

List users. **Admin only** (`is_admin = 1` in JWT).

**Params:** `limit` (default 10, max 500).

**Response:** array of `{ id, login, name, lastname, email, admin, gestionnaire, disabled, last_connection_time, is_ready_for_usage, personal_folder, auth_type }`. Sensitive columns (`pw`, `private_key`, `api_key`, `mfa_secret`, etc.) are never returned.

**Permissions:** `is_admin = 1`. Returns 403 for non-admin users.

---

## Misc Endpoints

### `GET|POST /api/misc/refreshExtensionSettings`

Returns browser extension connection settings.

**Response:** `{ extension_fqdn, extension_key, extension_url, teampass_version, teampass_version_major, teampass_version_minor }`.

The key is `extension_url` (value = `cpassman_url`) — the doc previously named it `cpassman_url`, which never matched the code. The `teampass_version*` keys are the same ones returned by `/authorize`, so a long-lived client can refresh the server version without re-authenticating.

**Permissions:** any valid JWT.

---

## Secure Send Endpoints

> Client contract: `docs/api/secure-send.md`. Lifecycle/audit: `architecture-secure-send-audit.md`.
> Design: `workReadmeFiles/secure-send-api-plan.md`.

`GET /api/v1/secureSend/policy`, `POST /api/v1/secureSend/create`, `GET /api/v1/secureSend/list`
and `DELETE /api/v1/secureSend/revoke` — controller `SecureSendController`, decisions in the
DB-free `app/sources/secure_send_api_logic.php`, creation by `secureSendCreateLink()`
(`app/sources/secure_send_create.php`), inventory by `secureSendActiveLinks()` +
`secureSendEmailStatuses()` and revocation by `secureSendRevokeLink()`
(`app/sources/secure_send_storage.php`), the functions the web `generate_OTV_url` /
`list_secure_sends` / `revoke_secure_send` handlers also use.

**Routing and rights:** `secureSendAction()` (`api/inc/bootstrap.php`) → `checkSecureSendCRUDRights()`:
`policy`, `create`, `list` and `revoke` need `allowed_to_read` (a link discloses what `item/get`
already returns; whoever may create a link may list and revoke it — `allowed_to_delete` is about
items); any other action → `403`. The feature gate is **inside** the controller —
`secureSendApiEnabled()` = `otv_is_enabled` **and** `secure_send_api_enabled` (Settings → API,
default `0` on install and upgrade) — so `policy` always answers `200` with `enabled: false`
instead of an error, and `create` answers `503` `secure_send_disabled`. **`revoke` has no feature
gate** (web parity: removing a link only narrows exposure), and **`list` ignores
`secure_send_api_enabled`** so a client can find links to revoke; `secureSendActiveLinks()` itself
returns `[]` while `otv_is_enabled` is off (links cannot be opened then).

**Rule: the API reaches link creation only through `secureSendCreateLink()`.** Never call
`secureSendStoreLink()`, `cryption()` or the snapshot helpers from the controller: the orchestrator
owns the policy checks, `secureSendReadItem()` (the access authority — it refuses administrators,
inactive users, deleted items and item restrictions), the migration-aware decryption, the audit
event and the email queue. The controller's pre-check (item `inactif = 0` and not deleted → `404`
`not_found`; `FolderAccessModel::canAccessItemInFolder()` + `satisfiesItemRestriction()` → `403`
`not_allowed`, same pattern as `item/getOtp`) only produces clearer statuses.

**Rule: the body's `type` selects the send, and each type refuses the other's members.**
`secureSendApiCreateInput()` maps `type: item` (default) to `send_type = 'item'` + `id`, and
`type: note` to `send_type = 'note'` + `payload` (`secureSendApiNotePayload()`: object of string
members `title|secret|note|login|url`, null = omitted). A note carrying `item_id` or
`include_totp`, or an item carrying `note`, is `400`, like unknown members — the web's
`send_type`/`payload`/`id` names are refused too. It normalizes `include_totp` / `public_address`
(JSON bool or 0/1) to integers because `secureSendShouldIncludeTotp()` compares with `=== 1`.
Emptiness stays the orchestrator's `empty_note`; `notes_not_allowed` follows
`secure_send_allow_notes`, for administrators too (web parity — a note touches no item).

**Rule: a note send never reaches the vault.** The controller runs the item visibility pre-check
and `get_user_keys()` only inside `if ($input['send_type'] === 'item')`; a note passes empty keys
to the orchestrator, which never uses them on that branch. **Rule: `note_max_bytes` (16000, the
sum of the members' UTF-8 bytes) is derived from the `otv.encrypted` bound** — Defuse hex =
`2 × (84 + JSON bytes) ≤ 65535`, and JSON escaping at most doubles quotes/backslashes/line breaks.
Raising it needs that computation redone; `SecureSendControllerTest` stores notes at the bound.

**Rule: revocation is owner-only and indistinguishable on refusal.** `revokeAction()` reads
`?id=N` only (`secureSendApiRevokeId()`: digits, ≤ 2147483647, no other parameter, no body,
`Idempotency-Key` → `400`) and passes `(int) $userData['id']` as the owner — never a request
member. `secureSendRevokeLink()` locks the row, checks `originator`, records `revoked` /
`sender_revoked` with the sender as actor and deletes, in one transaction. Unknown, expired,
already revoked and foreign links all answer the same `404 not_found` (no id probing); a retry
after a lost response therefore answers `404`.

**Rule: the inventory is the web one, owner-scoped, through an allowlist.** `listAction()` passes
`(int) $userData['id']` to `secureSendActiveLinks($settings, $ownerId, null, null, true)` (labels
mode: usable links + policy-suspended ones, item links re-checked against the sender's current
access with `securityPostureItemAccessSql()`, newest first) and to `secureSendEmailStatuses()`, then
shapes rows with `secureSendApiListBody()` — never copy a row: it also carries `originator`, and
the allowlist keeps the response stable if the SELECT grows. Note `label` is `null` (the title is inside the ciphertext). Pagination is in PHP
(`secureSendApiListWindow()`: `limit` 1–500 default 100, `offset`, nothing else → `400`),
`X-Total-Count` = all rows. Like the web list it runs `secureSendPurgeExpiredLinks()` first
(log-and-continue) only when `otv_is_enabled`; `Cache-Control: no-store`; activity marked only
for a non-empty page, like item reads.

**Rule: the response URL is a bearer secret.** Every answer of `create`, refusals included, is sent
with `Cache-Control: no-store` + `Pragma: no-cache`; the only log line carries the exception class.
**No `Idempotency-Key`** (`400`): replaying would mean storing the URL in
`api_idempotency.response_body`, which `architecture-api-idempotency.md` forbids. Query-string
parameters and non-JSON bodies are refused (`400`).

**Rule: TOTP inclusion keys on `is_read_only`,** re-read per request; the controller passes
`read_only = true` when it is missing. `markApiFunctionalActivity()` runs only after a successful
create or revoke, or a non-empty list — reading the policy is a settings refresh.

**Errors:** problem+json + `reason`. `secureSendApiRefusalStatuses()` maps every
`SecureSendCreateRefusal::CODES` entry plus the adapter's `not_found` and `secure_send_disabled`:
`400` invalid_payload, invalid_email, empty_note · `403` not_allowed, email_not_allowed,
notes_not_allowed · `404` not_found · `422` passphrase_required, cannot_decrypt (retryable while the
sharekey fan-out runs), totp_unusable, email_requires_https · `429` email_rate_limited (10 per
sender per rolling hour, no `Retry-After`) · `500` server_error · `503` secure_send_disabled,
email_not_configured, invalid_public_url. **Rule: a new orchestrator code needs an entry in that
map and in the OpenAPI `SecureSendProblem.reason` enum** — `tests/Unit/Api/SecureSendApiTest.php`
fails otherwise. A response without `reason` comes from the API layer (401, 403 right missing, 405,
429 rate limiter, 503 API disabled).

**Policy fields are derived from `secureSendLimits()`**, never re-read from the settings, so the
published bounds cannot drift from the enforced ones; `passphrase_max_bytes` (1024) is pinned to
`secureSendValidateInput()` by the same test, `note_max_bytes` to `secureSendApiNoteMaxBytes()`.
`note_send_allowed` = `enabled` **and** `secure_send_allow_notes` (no admin exclusion, unlike
`item_send_allowed`). The 201 body carries `type` (`item`|`note`); `item_id` is `null` for a note.

**Tests:** `tests/Unit/Api/SecureSendApiTest.php` (DB-free decisions, OpenAPI contract, source
sentinels) and `tests/Unit/Api/SecureSendControllerTest.php` (the real controller on the memory
DB with real Defuse encryption and the production recipient path — seams: protected
`settings()` / `currentRequest()` / `sendOutput()`, fixture `tests/Fixtures/secure_send_api_controller.php`).

---

## Offline Vault Endpoint

> User guide: `docs/api/offline-vault.md`.

`GET /api/v1/offlineVault/policy` — controller `OfflineVaultController`, decisions in the DB-free
`app/sources/offline_vault_api_logic.php` (`offlineVaultApiPolicy()`). The browser extension keeps
an encrypted copy of the user's items on their computer; this endpoint says whether it may, and
within which limits. The copy itself is read through `item/inFolders` (first sync) and
`item/changes` (deltas) — no new read path, so every item delivered is logged `at_shown` like any
other API read.

**Routing and rights:** `offlineVaultAction()` (`api/inc/bootstrap.php`) → `checkOfflineVaultRights()`:
`policy` needs `allowed_to_read`; any other action → `403`. The feature gate is **inside** the
controller, so `policy` always answers `200` (`Cache-Control: no-store`).

**Response:** `{ enabled, allowed, reason, retention_days: {max, default}, totp_allowed,
personal_folders_allowed, min_sync_interval_minutes }`. `reason` is `null` or one of `disabled`,
`admin`, `role_not_allowed`.

**Rule: fails closed.** A missing `offline_vault_enabled` row reads as off; administrators are
refused (no item access); a non-empty `offline_vault_roles` list refuses a caller holding none of
them (roles from the token's `roles` claim, so a role change applies at the next token). A
read-only account may keep a copy — reading is all it does.

**Rule: the extension acts on the answer.** `allowed: false` erases the copy at once; a copy that
gets no successful answer for `retention_days.max` days erases itself. The server cannot recall a
copy that never reconnects — the retention is the only bound there.

**Settings** (Settings → API → *Browser extension*, seeded off in `run.step5.php` and
`upgrade_run_3.2.4.php`, clamped on save by `offlineVaultRetentionDays()` / `offlineVaultMinSyncMinutes()`):
`offline_vault_enabled` (0), `offline_vault_roles` (empty = every role), `offline_vault_max_retention_days`
(14, 1–365), `offline_vault_min_sync_minutes` (60, 15–1440), `offline_vault_personal_folders` (1),
`offline_vault_totp_allowed` (0 — the extension drops TOTP secrets before storing).

Tests: `tests/Unit/OfflineVaultApiTest.php`.

---

## HTTP Status Codes

| Code | Meaning in API context |
|---|---|
| 200 | Success (collections return `[]` when empty — 204 is no longer used) |
| 201 | Resource created (`item/create` adds a `Location` header) |
| 400 | Missing or invalid parameters |
| 401 | `"Missing Authorization header"` — no bearer token received (check webserver vhost passes Authorization on GET). `"Invalid or expired token"` — token present but rejected (bad signature, expired, malformed). Match on HTTP 401 status rather than the body string. |
| 403 | Permission denied (folder read-only, admin required, CRUD rights missing, item move without delete on the source or edit on the target folder, caller outside the item's `restricted_to` / `restriction_to_roles` subset) |
| 404 | Resource not found / unknown route |
| 405 | HTTP method not supported for this endpoint (`Allow:` header lists supported methods) |
| 409 | The supplied `revision` no longer matches the item (`item/update` or `item/delete`), an idempotency key was reused with another request or is still processing, the resource changed while the request was being processed (concurrent personal→shared item move), or the operation conflicts with a LAPR relationship (managed login/password update, move to a personal folder, delete of a linked item) |
| 422 | Validation failed (password rules, invalid complexity/access_rights, personal→shared move combined with another update or with unrecoverable keys, current password not recoverable on a password update — retryable while the sharekey fan-out is still running) |
| 429 | Rate limit exceeded (`api_rate_limit_per_minute`) — `Retry-After` header gives the wait in seconds |
| 500 | Internal server error (details logged server-side, not returned to client) |
| 503 | API disabled in TeamPass settings; Secure Send disabled for API clients or misconfigured (`reason` member) |

---

## CORS

Behaviour depends on the **Allowed CORS origins** field in Settings → API (`api_cors_origins` in `teampass_misc`):

| Field value | Behaviour |
|---|---|
| **Empty** (default) | `Access-Control-Allow-Origin: *` — all origins accepted. JWT is the real auth layer. |
| **Comma-separated origins** | Only listed origins get the header. Unlisted browser clients are blocked. |

When a whitelist is active, the server echoes the matching `Origin` back (`Access-Control-Allow-Origin: <origin>`) and adds `Vary: Origin`. Browser tool and curl calls without an `Origin` header receive the server's own host.

Security headers on all responses: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'`.

On HTTPS: `Strict-Transport-Security: max-age=31536000; includeSubDomains`.

---

## Security Architecture Notes

1. **JWT secret** is stored in `teampass_misc` (key: `api_jwt_secret`, type: `admin`), lazily generated on first call. Rotation: delete or update the row + wait for existing tokens to expire.
2. **User private key** never leaves the server unencrypted. The JWT carries only `key_tempo` (a reference). The server-side `session_aes_key` of the token's `teampass_api_sessions` row (legacy: `teampass_api`) is required to decrypt the private key on each request.
3. **Sharekey decryption** uses `decryptUserObjectKeyWithMigration()` — transparently upgrades phpseclib v1 (SHA-1) sharekeys to v3 (SHA-256) on access.
4. **Bruteforce** thresholds: `nb_bad_authentication` (default 10), `nb_bad_authentication_by_ip` (default 30), `bruteforce_lock_duration` (default 10 min). Configure in TeamPass admin settings.
5. **Folder rights parity with the web** (see `docs/features/rights.md`): `FolderAccessModel::getFolderAccessLevelForUser()` is the single API resolver. It passes the whole **set** of role types on the folder to `resolveFolderAccessTypes()` — the same function the web uses in `getRoleBasedAccess()` — which applies the rule of the admin setting `roles_access_resolution`: `restrictive` (default, `R` > `NDNE` > `NE` = `ND` > `W`) or `permissive` (`W` > `NE` = `ND` > `NDNE` > `R`); `ND` + `NE` is `NDNE` in both. Never fold the types pairwise: the permissive rule is not associative. Several folders at once: `resolveFolderAccessTypesByFolder()`. A direct per-user grant (`users_groups`) always yields `W` and overrides a role restriction, exactly like `identUser()`. Roles of **both** sources count (manual + AD/LDAP): filtering on `source = "manual"` used to hide folders *and* make a role-granted `R` folder look unrestricted.
   - `isFolderReadOnlyForUser()` ⟺ resolved type is `R`. It gates operations that only need *create* semantics: item create and folder create/update/delete.
   - `canEditInFolder()` / `canDeleteInFolder()` gate `PUT /item/update` and `DELETE /item/delete` — `ND`/`NE`/`NDNE` are writable but restricted, which the read-only boolean alone cannot express. An item move uses both: delete on the source, edit on the target, exactly like the web `move_item` / `mass_move_items` / `update_item`.
   - **`AuthModel::buildUserFoldersList()` is a visibility list only**, never a rights list. It mirrors `identifyUserRights()`: an administrator gets every shared folder (`identAdmin()`) and is exempt from the deny list; for everyone else `users_groups_forbidden` (`groupes_interdits`) is subtracted **last** — a denial beats every grant. The cache-rebuild query in `api/index.php` must select `admin`, `groupes_interdits` and `roles_from_ad_groups` so it resolves identically to the `/authorize` path.
6. **Logging**: successful logins logged as `user_connection` with `tp_src=api`. Failed auth logged as `failed_auth` with `tp_src=api`. Visible in Admin > Logs.
7. **Input sanitization**: body and query-string params are trimmed only — no HTML encoding — so passwords containing `<>&"'` are stored correctly. Exception: the `password` of `/authorize` is never trimmed (JSON or form) and must be a string. SQL injection is prevented by MeekroDB placeholders throughout.
8. **Personal Access Tokens (OAuth2)**: `teampass_api_tokens` stores only `sha256(token)` + the private key wrapped under `HKDF-SHA256(token, salt)` (AES-256-GCM). The raw token is never persisted, so a DB dump alone cannot decrypt. The token is 256-bit (bypassing the weak 64-bit `hashUserId(oid)` derivation), revocable per device, optionally time-limited (`expires_at`), and gated by `oauth2_api_enabled` (or `extension_token_all_auth_types` for every auth type). A token is tied to the key pair it wrapped: `handleUserKeys()` deletes the user's tokens when the key pair changes, and `getUserAuthByToken()` refuses any token whose private key no longer matches `users.public_key` (`api_token_key_outdated`). User purges delete `api_tokens` and `api_sessions`. Generation requires the cleartext private key to be present in the web session — the security gate on issuance. Audit: `extension_token_generated` / `extension_token_revoked` (`user_mngt`), failed token auth as `failed_auth` (`tp_src=api`).

---

## Known Gaps (Vague 3 Roadmap)

**Items:** move, copy, history, request_access, edition_lock.

**Secure Send:** channel attribution in the journal (plan §8). ~~item links, note sends, inventory, revocation~~ — done (`/secureSend/policy`, `/secureSend/create`, `/secureSend/list`, `/secureSend/revoke`).

**Folders:** copy. ~~update, delete~~ — done (`PUT /api/v1/folder/update`, `DELETE /api/v1/folder/delete`).

**Users (admin scope):** create, update, delete, disable, folder_rights.

**Auth:** refresh token (`POST /api/v1/auth/refresh`), JWT scopes (`scope=full|extension|mobile|readonly`). ~~logout/revoke~~ — done (`POST /api/v1/auth/logout` + profile sessions list/revoke).

**Discovery:** unified search (`GET /api/v1/search?q=...`). ~~OpenAPI 3.1 spec~~ — done (`/api/v1/openapi.json`).
