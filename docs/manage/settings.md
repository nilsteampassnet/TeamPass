<!-- docs/manage/settings.md -->

## Overview

The **Settings** page (Options) is the central configuration area for administrators. It contains all global parameters that control how Teampass behaves.

---

## Finding an option

With over 100 settings available, use the **search box** at the top right of the page to filter by keyword. For example, typing `password` narrows the list to all password-related options across every category.

![Searching for options](../../_media/tp3_settings_keyword_search.png)

You can also **star** individual settings to pin them to the **Favourites** section at the top of the navigation, creating a personal quick-access list for the options you adjust most often.

---

## General Info

Basic installation paths and branding.

| Option | Description |
|--------|-------------|
| **TeamPass installation directory** | Absolute server path where Teampass is installed |
| **TeamPass URL** | Public URL used to generate links (e.g. One Time View links, email links). Email links use **Emails → Customize URL for links** instead when it is set, and Secure Send links use the **Public sharing address** when the sender selects it |
| **Path to upload folder** | Server path for temporary uploads |
| **Path to files folder** | Server path for item file attachments |
| **Favicon URL** | Custom favicon path or URL |
| **Public entity name** | Organisation name displayed to Secure Send recipients |
| **Custom logo** | Replaces the Teampass logo on the login page and, when stored locally, on Secure Send pages — see [Public branding](#public-branding) |
| **Custom login background** | Replaces the background image of the login page — see [Public branding](#public-branding) |
| **Custom login text** | Message displayed on the login page |

### Public branding

The **Public entity name** is plain text used to identify the organisation on Secure Send pages.

The **Custom logo** and **Custom login background** options each take one of:

- **the name of an image placed in `public/assets/custom/`**, for example `logo.png` or `background.jpg`. Enter the file name alone, without any folder: TeamPass looks for it in that folder. Accepted formats are PNG, JPG, GIF and WebP;
- **a full URL**, for an image hosted elsewhere. The background only accepts an absolute `http://` or `https://` URL.

Leave an option empty to keep the image shipped with TeamPass.

Secure Send only uses a logo stored in `public/assets/custom/`. A remote logo remains available
to the login page but is deliberately ignored on secret-sharing pages, so opening a link never
notifies an external image host and the restrictive public-page CSP remains unchanged.

The `public/assets/custom/` folder exists for these images. TeamPass only ships a `README.md` and an `.htaccess` file there, so an upgrade never replaces your images, and the file integrity check does not report them. Do not replace the shipped images or `public/assets/css/teampass.css` instead: the next upgrade overwrites them.

> `public/` is the web root: it never appears in a URL. If you prefer a URL to an image of the folder, write `https://teampass.example.com/assets/custom/logo.png`, not `.../public/assets/custom/logo.png`. The latter does not exist, and the server answers it with the TeamPass page itself, which the browser cannot display as an image.

The logo is resized to the width of the login box, up to 150 pixels high.

With Docker, mount the images into the container: see [Custom login logo and background](../install/docker.md#custom-login-logo-and-background).

---

## System

General behaviour and defaults.

| Option | Description |
|--------|-------------|
| **Maintenance mode** | When enabled, only administrators can log in. Use during upgrades or maintenance. While it is on, administrators see an indicator in the top bar of every page and a banner on the dashboard with a button to turn it off; the button is unavailable while a restore or a backup imposes the maintenance |
| **Default session expiration** | Session duration in minutes for a standard user (default: 60) |
| **Maximum session expiration** | Hard cap on session duration regardless of user activity |
| **Timezone** | Server timezone used for dates, logs, and scheduled tasks |
| **Date format** | Display format for dates across the interface |
| **Time format** | Display format for times |
| **Default language** | Language applied to new accounts and the login page |
| **Get TeamPass info** | Allows Teampass to check for available updates |
| **Password maximum length** | Upper bound on password length for items |
| **Password default length** | Pre-filled length in the password generator. The generator enforces the folder's minimum complexity, so the effective length may be higher than this value |

### New design (beta)

| Setting | Description |
|---------|-------------|
| **New login page** | Serves the login page of the new interface to everyone. Default: off. See [New interface](new-interface.md) |
| **New passwords page** | Serves the passwords page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New profile page** | Serves the profile page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New search page** | Serves the search page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New favourites page** | Serves the favourites page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New knowledge base page** | Serves the knowledge base page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New security posture page** | Serves the security posture page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New renewal page** | Serves the renewal page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New export page** | Serves the export page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New import page** | Serves the import page of the new interface. Default: off. See [New interface](new-interface.md) |
| **New administrator home** | Serves the control centre of the administrators. Default: off. See [New interface](new-interface.md#control-centre-of-the-administrators) |

---

## Security

Access control, encryption, and session security parameters.

| Option | Description |
|--------|-------------|
| **Encrypt client-server communication** | Encrypts AJAX payloads between browser and server (AES) |
| **Enable HTTP request login** | Allows authentication via HTTP request parameters (use with caution) |
| **Enable STS/HSTS** | Adds the `Strict-Transport-Security` HTTP header; requires HTTPS |
| **Password life duration** | Number of days before a user's login password expires (0 = never) |
| **Maximum login attempts before account lockout** | Maximum failed logins before the account is locked. Default: 10; `0` disables the lockout |
| **Secure image display** | Serves item attachments through Teampass instead of direct URLs |
| **Password overview delay** | Seconds a revealed password stays visible before being masked again |
| **Activate item expiration** | Enables password expiration tracking on items (see [Renewal](../features/renewal.md)) |
| **Delete after consultation** | Marks items for deletion after a user views them (one-shot credentials) |
| **Clipboard password lifetime** | Seconds before TeamPass attempts to clear a copied password. Set to 0 to disable the timed cleanup. |
| **Restrict item access to roles** | Item access is further restricted to explicitly listed roles |
| **Enable local password recovery** | Shows a *Forgot password?* link on the login page. Users can recover account access without contacting an administrator, using a PBKDF2-derived key. LDAP and OAuth2 accounts are excluded (see [Local password recovery](../features/keys.md#local-password-recovery)) |
| **PBKDF2 iterations** | Number of iterations for the PBKDF2 key derivation used by local password recovery. Higher values increase brute-force resistance at the cost of slightly longer key derivation time (default is suitable for most deployments) |

---

## WebSocket / Realtime

Real-time synchronisation between browser tabs and users.

### WebSocket

| Option | Description |
|--------|-------------|
| **Enable WebSocket** | Activates real-time item and folder change notifications |
| **WebSocket host** | Host the WebSocket daemon listens on (default: `127.0.0.1`) |
| **WebSocket port** | Port for the WebSocket daemon (default: `8080`) |

See [WebSocket](../install/websocket.md) for the full server setup guide.

### Redis session storage

| Option | Description |
|--------|-------------|
| **Enable Redis sessions** | Stores PHP sessions in Redis instead of the filesystem |
| **Redis host** | Redis server address (default: `127.0.0.1`) |
| **Redis port** | Redis port (default: `6379`) |
| **Redis key prefix** | Prefix for session keys in Redis (default: `teampass_sess_`) |

See [Performance](../install/performance.md) for when and how to enable Redis sessions.

---

## Logging

Audit trail and email notification settings.

| Option | Description |
|--------|-------------|
| **Log item access** | Records every time a user opens an item in the audit log |
| **Send email on user login** | Sends a notification email to the user when they log in |
| **Send email when item is shown** | Sends an email when a user views an item's password |
| **Send email on password change** | Notifies the user by email when their login password changes |
| **Manual history entries** | Allows users to add free-text notes to an item's history |

---

## Integration

External service connections.

| Option | Description |
|--------|-------------|
| **Enable Syslog** | Forwards audit events to a remote syslog server |
| **Syslog host** | Hostname or IP of the syslog receiver |
| **Syslog port** | UDP port for syslog (typically 514) |

---

## API

Options governing the REST API and the clients built on it (browser extension, mobile application). The endpoints themselves are described in the [API documentation](api/api-basic.md).

| Option | Description |
|--------|-------------|
| **Allow Secure Send from API clients** (`secure_send_api_enabled`) | Lets the browser extension, paired mobile devices and API scripts create Secure Send links for items the user can read, and for notes when notes are allowed, under the same policy as the web interface. Listing and revoking links through the API do not depend on it. Also requires **User can propose One-Time-View links**. Default: off. See [Secure Send through the API](../api/secure-send.md) |
| **Offline synchronization window (days)** (`offline_sync_window_days`) | How long a mobile device may stay offline and still catch up incrementally when it reconnects. Beyond this delay the device rebuilds its local cache instead. Default: 90. Set to 0 for no limit |
| **Allow the browser extension to save passkeys** (`webauthn_provider_enabled`) | *Browser Extension* tab. Lets the extension keep the passkeys of third-party sites in items and sign in with them. Default: off. See [Passkeys](../features/passkeys.md) |
| **Notify users when a passkey is saved** (`webauthn_email_on_add`) | *Browser Extension* tab. Emails the user who saved a passkey. Default: on |
| **Enable API access for new users** (`api_enabled_for_new_users`) | Accounts created from now on (manual, LDAP, OAuth2, directory import) get API access, with the read right. Existing accounts are not changed: use **Apply to all users** on the *Users* tab. Default: off |
| **New users can create items through the API** (`api_new_users_can_create`) | Adds the create right to those new accounts, needed to save credentials from the browser extension. Default: off |
| **New users can update items through the API** (`api_new_users_can_update`) | Adds the update right to those new accounts. Default: off |
| **New users must protect the browser extension with a PIN** (`api_new_users_pin_required`) | New accounts have to create a PIN in the browser extension before it gives access to their passwords. Existing accounts are not changed: use **Apply to all users** on the *Users* tab. Default: off. See [Requiring a PIN](../misc/extension.md#requiring-a-pin) |

The *Browser Extension* tab also generates the files that [deploy the extension to managed computers](../misc/extension.md#deploying-to-a-fleet).

> 🔔 **The synchronization window is not a data retention.** Lowering it deletes no item, no password and no history — item history and audit logs are governed separately and are never affected. It only bounds how far back the incremental catch-up reaches: a device outside the window downloads its vault again instead of downloading only what changed. Raising it costs database space; lowering it costs bandwidth for devices that were offline a long time.

---

## Items

Item and folder behaviour.

| Option | Description |
|--------|-------------|
| **Allow folder duplication** | Users can duplicate entire folders |
| **Allow item duplication** | Users can copy items to another folder |
| **Allow item duplication in same folder** | Users can copy an item within the same folder |
| **Show only accessible folders** | Hides folders the user has no access to, instead of greying them out |
| **Create items without password** | Allows saving an item with an empty password field |
| **Maximum last items** | Number of recently viewed items shown in the widget (default: 7) |
| **Edition lock release delay** | Seconds of inactivity before an item's edit lock is automatically released (default: 9) |
| **Allow users to create folders** | Standard users can create sub-folders within their accessible tree |
| **Enable favourites** | Activates the Favourites feature (see [Favourites](../features/favourites.md)) |
| **Show copy icons** | Displays quick copy-to-clipboard icons on the item list row |
| **Show a New badge on items and knowledge base articles** | Marks accessible items and articles for 24 hours after creation in their lists and in item search results. Default: off |
| **Show item description** | Displays the description field in the item list |
| **Show counters in folder tree** | Shows three numbers next to each folder: items in the folder, items including its subfolders, and subfolders. A folder reached only through individual item access shows the number of items the user can open there. The option applies to every folder, read-only ones included. Changing it rebuilds each user's cached tree on their next folder load |
| **Restricted search by default** | Search is scoped to a subset of folders unless the user explicitly widens it |
| **Highlight selected items** | Highlights the currently selected item row |
| **Highlight favourite items** | Applies a visual marker to favourite items in the item list |

---

## Users

User account and permission behaviour.

| Option | Description |
|--------|-------------|
| **Manager can edit items** | Allows managers to edit items in folders they manage |
| **Manager can move items** | Allows managers to move items between folders they manage |
| **Subfolders inherit parent rights** | A sub-folder automatically inherits the permission configuration of its parent |
| **Anyone can modify items** | All users with folder access can edit items regardless of permission type |
| **Users can create root folders** | Standard users can create top-level folders |
| **Enable massive operations** | Allows bulk move and delete on multiple items at once |
| **Disable profile editing** | Prevents users from changing their name, last name, and email |
| **Disable language preference** | Locks the interface language to the system default for all users |
| **Disable timezone preference** | Locks the timezone to the system default for all users |
| **Disable tree load strategy preference** | Removes the user's ability to choose between lazy and full folder tree loading |
| **Disable drag-and-drop** | Prevents reordering items or folders via drag-and-drop |
| **Enable personal folders** | Each user gets a private folder visible only to them (see [Folders](../features/folders.md#personal-folders)) |
| **Allow storage of payment cards** | Disabled by default. Adds a **Payment cards** entry to an eligible user's personal folder. Unlocking the vault, saving and deleting cards require HTTPS and a registered TeamPass passkey. |

### Personal payment cards

Run the normal TeamPass upgrade to install the card store on an existing instance. Enable personal folders and the TeamPass passkey feature before turning on payment cards. Users register their passkey in their web profile.

The browser generates a recovery code when the owner creates their first card. Save it independently of TeamPass and confirm with **I have saved my recovery code**. Keep card numbers and other sensitive values out of the label. The browser uses the recovery code to encrypt and decrypt cardholder names, card numbers and expiry dates. TeamPass stores the encrypted data, the labels and the last four digits. The card form has no fields for security codes or PINs.

Select **Unlock the card vault**, enter the recovery code and verify the passkey once. The browser keeps the encryption key in memory and requests encrypted card details as the owner opens them. Read access expires after two minutes or when the owner closes or locks the vault. When the timer expires, the editor clears any unsaved changes and explains why it closed. A save already encrypted can finish with its own passkey confirmation. Saving or deleting a card asks for a fresh passkey confirmation.

In the unlocked list, **Copy card number** copies the digits to the clipboard in supported browsers. The list continues to display only the last four digits. As with copied passwords, TeamPass attempts to clear the current clipboard after the configured delay. Automatic cleanup needs the TeamPass tab to have focus when the delay expires and the browser to allow the write. If TeamPass does not have focus at that moment or the browser refuses the write, use **Clear it now!** when the notification appears. A newer TeamPass copy cancels the previous cleanup. The device manages its own clipboard history separately.

The owner's recovery code also works on another compatible browser after sign-in and passkey verification. If the code is lost, the owner can delete the cards with their passkey, then create a new vault by adding a card with a new recovery code. A password reset or ordinary item-key recovery cannot restore the code.

The vault assumes a trusted TeamPass deployment and browser. Someone who can modify the JavaScript served by TeamPass or control the browser can capture card data or the recovery code when the owner uses them.

Disabling the setting immediately blocks new requests and hides the entry when the item page is loaded. It retains the encrypted cards for later reactivation. Soft-deleted accounts lose access and final account deletion purges their cards from the live database. Review database-backup retention and the effect of restoring a backup before enabling cards in production. Review [PCI DSS scope and encrypted data](https://www.pcisecuritystandards.org/faqs/1086/) for the intended deployment.

Cards are available in the web interface. They are excluded from normal item exports, sharing and offline synchronization.

In **Monitoring → Logs**, choose **Payment cards** to review vault unlocks, reads, creations, edits and deletions. Filter by action, outcome, date or user, or search the translated event text. A read records the release of encrypted data to the owner. It does not confirm that the browser displayed or copied the number. Unlocks apply to the whole vault and have no card ID.

The source retains the same log viewing permissions and remains available when the vault is disabled. Existing entries stay in `log_system` and continue to appear in per-user activity. No migration or Syslog change is required. A **System** purge excludes card events. To remove them, an administrator must select **Payment cards**, set both dates and confirm the filtered scope. Clear free-text searches before purging.

The card form can show an indicative Visa, Mastercard or American Express icon while the full number is in the browser. The browser uses bundled icons and public number patterns. The locked list shows a generic icon. Unlocking the vault loads separate encrypted network and bank previews for the list. Opening an older card makes its icons visible during the current unlock. Save that card once to create its preview for future unlocks. [Card number patterns](https://design.visa.com/patterns/card-input/)

The optional **Bank** selector searches a single local catalogue covering multiple countries. A selected bank uses its bundled logo when one is available and a generic bank icon otherwise. The browser stores the selected bank identifier inside the card's encrypted data. It downloads the same catalogue for everyone and does not resolve banks using the card number. Cards saved before the option was added can be opened as usual and assigned a bank when edited.

To update the catalogue, keep existing bank IDs stable and use two-letter country codes for the institution's primary market. Include a small embedded PNG only when its rights and source have been checked. The initial logos come from files documented as simple public-domain logos on Wikimedia Commons. The provenance and rights notes are stored alongside each PNG. Logos are used to identify their institutions and remain subject to applicable trademark rights. [Local bank catalogue](../../public/assets/data/payment-card-banks.json) · [Wikimedia Commons logo licensing](https://commons.wikimedia.org/wiki/Template:PD-textlogo)

---

## Collaboration

Sharing, export, and content features.

| Option | Description |
|--------|-------------|
| **User can propose One-Time-View links** | Enables Secure Send: users can generate time-limited sharing links for items (see [Items — Secure Send](../features/items.md#secure-send)) |
| **One-time-view (OTV) links expire after XX days** | Maximum validity of a Secure Send link, in days, also proposed by default in the sender form (default: 7) |
| **Public sharing address** | HTTPS base URL used for external item and note links, when the sender selects **Use public address**. Any HTTPS hostname is accepted, inside or outside the TeamPass domain. The item **Share** email does not use it: its links follow **Emails → Customize URL for links**. The existing `otv_subdomain` setting also accepts a hostname or legacy short prefix; see below. |
| **Secure Send maximum number of views per link** | Upper bound that a sender may assign to one link; use `1` unless the use case explicitly requires more |
| **Secure Send audit retention (days)** | `0` keeps all audit events (default); `1`–`36500` opts into irreversible deletion of older events, up to 1000 per scheduled run of the **Items integrity scan** maintenance task. Statistics may become incomplete; see [Audit retention](../install/secure-send.md#audit-retention). Backups and external logs retain separate policies. |
| **Force a passphrase on every Secure Send link** | Requires the sender to protect every new link with a separate passphrase; recommended for Internet-facing links |
| **Allow sending ad-hoc notes/secrets** | Permits links that are not attached to an item or folder; leave disabled unless that independent lifecycle is required |
| **Allow Secure Send email invitations** | Disabled by default on fresh and upgraded instances. Allows users to send links to external recipients through the organization mailbox. Disabling it hides the email controls and stops pending/deferred invitations before submission. |
| **Show the sender’s profile name** | Publishes the sender’s first and last name on the public page before passphrase entry and in the default invitation email subject. Queued invitations use the policy and profile current at submission. Enabled on fresh installs; existing instances must opt in after upgrading. |
| **Allow printing** | Enables the print / export-to-PDF feature |
| **Roles allowed to print** | Restricts the print feature to selected roles |
| **Allow import** | Enables CSV and KeePass2 XML import (see [Import](../features/import.md)) |
| **Enable offline mode** | Users can export an encrypted HTML snapshot for offline consultation |
| **Offline mode key complexity** | Minimum password complexity required to protect an offline export |
| **Enable knowledge base** | Activates the built-in knowledge base feature. When enabled, the Knowledge Base entry appears in the navigation menu for all users (see [Knowledge Base](../features/knowledge-base.md)) |
| **Enable suggestions** | Users can submit password change suggestions to administrators |

### Public sharing address

Prefer an explicit HTTPS base URL, for example `https://share.example.com` or
`https://share.example.com:9443/vault`. This allows the public route to differ from
the main TeamPass route, including its port and installation path.

For a main address of `https://vault.example.com:8443/team`:

| Setting value | Public base address |
| --- | --- |
| `share` (legacy prefix) | `https://share.vault.example.com:8443/team` |
| `share.example.com` (hostname) | `https://share.example.com:8443/team` |
| `https://share.example.com` (full URL) | `https://share.example.com` |
| Empty | No public address; links use the main TeamPass URL |

A legacy prefix replaces a leading `www.` only. Public addresses use HTTPS;
the internal/main address retains its configured scheme for existing LAN installations.
Credentials, query parameters, fragments and unsafe paths are rejected when saving
the public setting. No DNS lookup or reachability probe is performed, so DNS setup
order cannot cause a silent fallback. Reload an already-open item page after changing
the setting to refresh its address preview.

#### Upgrading from a short prefix

Existing `otv_subdomain` values are resolved differently for newly generated links:

- Public links now always use HTTPS, even when the main TeamPass URL uses HTTP.
- A short prefix now retains the main URL's port and installation path. Verify that
  the public virtual host serves that path, or configure an explicit HTTPS base URL
  matching the public route.
- A dotted value such as `share.dmz` is now treated as a complete hostname. It is no
  longer prepended to the main TeamPass hostname.

Existing links remain usable when their hostname is unchanged because redemption
checks the host, not the URL path. If a dotted legacy value changes the resolved
hostname, verify or regenerate the affected links. Check the public route after the
upgrade; an explicit URL such as `https://share.example.com/vault` removes ambiguity.

Create DNS for the **resolved hostname**, configure a matching TLS certificate and
route that host/path to TeamPass's `public/` directory. DNS alone does not configure
the web server. For public links, the proxy must preserve the public `Host` header; arbitrary
`X-Forwarded-Host` values are not accepted as proof of the destination hostname.
Changing the configured hostname also changes where existing links may be redeemed;
regenerate links when changing public routing. Internal links do not require an exact
Host match, preserving reverse-proxy rewrites, DNS aliases and LAN names containing
underscores.

The public hostname is not an isolation boundary for the full TeamPass application.
If the vault should remain private, configure the public virtual host/reverse proxy
to expose only the exact generated OTV GET query, the `index.php?otv=1`
confirmation POST and required static assets, while retaining the internal route
for authenticated use. Do not redirect
public OTV requests to the private hostname. Never log link query parameters or
recipient POST bodies, which contain sharing credentials.

For deny-by-default Apache, Nginx/PHP-FPM and reverse-proxy examples, operating
system differences, validation tests and operational policy, see
[Secure Send deployment and hardening](../install/secure-send.md).

---

## Security posture & breach detection

Password hygiene features, all disabled by default. They are described in [Security posture](../features/security-posture.md).

| Option | Description |
|--------|-------------|
| **Enable HaveIBeenPwned password check** (`hibp_enabled`) | Checks item passwords against the Have I Been Pwned Pwned Passwords API when they are opened, using k-anonymity: only the first 5 characters of the password's SHA-1 hash leave the server |
| **Re-check interval (days)** (`hibp_check_interval_days`) | Days before a password is checked again when its item is opened. Default: 7 (1 to 365) |
| **Security posture dashboard** (`security_dashboard_enabled`) | Enables the per-user Security posture page and the security score badge |
| **Widely-shared threshold (users)** (`security_dashboard_overshared_threshold`) | An item shared with more users than this is flagged as widely shared. Default: 10 |
| **Minimum password length (characters)** (`security_dashboard_min_password_length`) | A shorter password is reported as weak. Default: 12 |
| **Proactive health nudges** (`security_nudges_enabled`) | In-app banner and item list marker for breached, weak, reused or overdue passwords (requires the Security posture dashboard) |
| **Email digest of at-risk passwords** (`security_nudges_email_enabled`) | Periodic counts-only email to each user concerned |
| **Email digest frequency (days)** (`security_nudges_email_frequency_days`) | Minimum number of days between two digests for a user. Default: 7 |
| **Stale scan threshold (days)** (`security_nudges_stale_scan_days`) | Beyond this age, the banner invites the user to run a new scan. Default: 14 |

> 🔔 Breach detection needs outbound HTTPS access to `api.pwnedpasswords.com`. Verify it if your server operates behind a strict firewall.

---

## Inactive Users

Automated management of accounts without recent web login or functional API/extension activity.

| Option | Description |
|--------|-------------|
| **Enable inactive user management** | Activates the automatic inactivity handling |
| **Inactivity threshold** | Days without recorded activity before an account is considered inactive (default: 90) |
| **Grace period** | Additional days before the action is applied (default: 7) |
| **Action** | What happens at threshold + grace period: `Disable`, `Soft delete`, or `Hard delete` |
| **Execution time** | Time of day at which the background job runs (default: 02:00) |

The **Run now** button executes the inactive user check immediately. The status panel shows the last run time, result, and a summary of affected accounts.

Functional API/extension activity includes user-visible item actions such as item reads, item search results, OTP retrieval, creations, updates, deletions, and imports. Authentication, token refresh, settings refresh, and folder list refreshes do not count as activity on their own.

> 🔔 **Hard delete** permanently removes the account and all its data. Use `Disable` or `Soft delete` if you may need to restore inactive accounts.
