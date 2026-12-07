<!-- docs/features/items.md -->

## Overview

An **item** is the core object in Teampass. It stores credentials (login, password, URL) along with optional metadata: a description, custom fields, file attachments, and an OTP secret. Items always live inside a folder; the folder determines who can access them and with what permissions.

---

## Items list

When you open a folder, Teampass displays the list of items it contains. Each row shows the item label and, depending on your settings, quick-action icons (copy login, copy password, open URL).

Clicking a row expands it to reveal the full item details without leaving the list.

> 💡 To show items from sub-folders inside the same list, see [Show sub-directories](#show-sub-directories-with-items-list).

---

## Creating an item

1. Open the folder where you want to create the item.
2. Click the **New item** button (top of the list).
3. Fill in at minimum the **Label** field. All other fields are optional.
4. Click **Save**.

### Main fields

| Field | Description |
|-------|-------------|
| **Label** | Name of the item — the only required field |
| **Login** | Username or account identifier |
| **Password** | The credential. Use the built-in generator to produce a random password or passphrase that meets the folder's complexity requirements (see [Password generator](#password-generator)) |
| **URL** | Address of the associated service |
| **Description** | Free-text notes; supports basic formatting |
| **Tags** | Comma-separated keywords for filtering |
| **Icon** | FontAwesome icon code (see [Adding an icon](#adding-icon-to-item-or-folder)) |

### Details tab

The **Details** tab in the creation / edit form exposes additional fields:

| Field | Description |
|-------|-------------|
| **Custom fields** | Any fields defined by an administrator for the containing folder's category |
| **OTP secret key** | TOTP secret for two-factor authentication codes (see [OTP code](#otp-code-for-item)) |
| **Phone number** | Optional recovery phone number associated with the OTP |
| **Restricted to** | Limits who can see this item within the folder (specific users or roles) |

---

## Viewing an item

Click on an item row to expand it. The detail panel shows:

- Login, password (masked by default — click the eye icon to reveal), and URL.
- A **copy** icon next to each sensitive field.
- The password **strength indicator**.
- The **OTP code** if configured (rotating every 30 seconds).
- File attachments (download links).
- Item history (last modification date and author).

> 🔔 If **Log password item views** is enabled by the administrator, every time you reveal a password it is recorded in the audit log.

---

## Editing an item

1. Expand the item or open it via the action menu.
2. Click the **Edit** button (pencil icon).
3. Modify the fields you need.
4. Click **Save**.

> 🔔 Editing requires at least `W`, `ND`, or `NE` permission on the containing folder. Read-only (`R`) users see the item but the Edit button is hidden.

---

## Deleting an item

1. Open the item action menu (the `…` or gear icon on the item row).
2. Click **Delete**.
3. Confirm the deletion in the dialog.

> 🔔 Deletion requires `W` or `NE` permission. Users with `ND` (no delete) permission do not see the Delete option.

Deleted items may be recoverable by an administrator depending on the server's retention settings.

---

## Copying an item

Copying duplicates an item into the same folder or a different folder you have write access to.

1. Open the item action menu.
2. Click **Copy**.
3. Select the destination folder.
4. Confirm.

The copy is created as a new independent item. Changes to the copy do not affect the original.

---

## Moving an item

Moving transfers an item to another folder.

1. Open the item action menu.
2. Click **Move**.
3. Select the destination folder.
4. Confirm.

> 🔔 You need the **Delete** right on the source folder (the item leaves it) and the **Edit** right on the destination folder. A folder granted as `ND` does not let you move items out; a folder granted as `NE` or `NDNE` does not let you move items in. See [Rights management](rights.md#permission-types).

---

## File attachments

Items can have files attached to them (certificates, key files, documents, screenshots, etc.).

### Attaching a file

In the edit form, scroll to the **Files** section:

1. Click **Choose file** or drag and drop a file onto the drop zone.
2. The file uploads immediately.
3. Use **Remove attachment** on a newly uploaded file to discard it before saving.
4. Save the item to keep the remaining files, or cancel the form to discard its pending uploads.

To remove an attachment that was already saved, mark it for removal and save the item. Until then, you can undo the removal on the file card or cancel the form to keep it.

Saving attachment changes uses the item's normal validation. If the folder requires a stronger password or a mandatory field is missing, complete those changes before saving. If attachment storage fails after other changes were saved, Teampass shows a warning and reloads the item. Reopen the editor to retry the attachment changes.

The scheduled maintenance task discards unfinished uploads older than 24 hours, including uploads left behind when a tab closes or a session expires.

### Downloading an attachment

In the item detail view, attached files appear as download links in the **Attachments** section. Click the file name to download it.

TeamPass displays the filename in the item and in Secure Send. The attachment-name filter matches the name as displayed, including older names stored with HTML entities.

> 🔔 If **Secure image display** is enabled by the administrator, images are served through Teampass rather than as direct links, providing an additional layer of access control.

### Limits

The Web uploader assembles fragments in plaintext in the private
`.web-item-attachments` directory under the configured upload path. Completed
uploads remove the assembled plaintext after encryption. Abandoned fragments
become eligible for removal after five hours and are removed by the next
cleanup.

The maximum file size is defined by the administrator in **Settings**. Exceeding it will show an error at upload time.

---

## Password generator

The built-in generator sits below the **Password** field of the create / edit form. Pick a mode, adjust its options, and press **Generate** — the result always satisfies both your options and the minimum complexity required by the containing folder.

Two modes are selected with the toggle above the options:

- **Random** — a random string built from the selected character classes.
- **Passphrase** — a memorable sequence of words from a BIP39 wordlist.

Only the options of the selected mode are shown, and changing any option (or switching mode) regenerates the value immediately.

### Strength coaching

Below the strength bar, a short coaching line estimates the secret's entropy in bits and how long it would take to crack **offline**, then suggests how to reach a stronger level (for example, *"add 2 words"* or *"add 4 characters"*). The estimate is based on the generator's own entropy — the honest measure for a randomly generated secret.

### Complexity-aware generation

Each folder can have a minimum complexity level set by an administrator. The generator enforces these minimums automatically — if the folder requires uppercase letters and digits, they are included even if the user did not select those options.

| Complexity level | Minimum requirements |
|-----------------|----------------------|
| **None** (0) | No constraint — any character set, length ≥ 4 |
| **Low** (20) | Lowercase + digits, length ≥ 8 |
| **Medium** (38) | Lower + upper + digits, length ≥ 12 |
| **High** (48) | Lower + upper + digits, length ≥ 16 |
| **Very high** (60) | Lower + upper + digits + symbols, length ≥ 16 |

In **Random** mode the character classes required by the folder are pre-selected and **locked**, and lengths below the folder minimum are disabled — so the options always reflect what will actually be produced. The requested length is capped at the application-wide **Password maximum length** setting.

### BIP39 mnemonic passphrase

The **Passphrase** mode builds a passphrase from a BIP39 wordlist. Passphrases are easier to remember while remaining strong.

Wordlists are available in the following languages: English, French, Spanish, Italian, Czech, Portuguese, Japanese, and Chinese. The interface language is used automatically; all others fall back to English.

Passphrase mode also adapts to the folder's complexity: it raises the minimum number of words, capitalizes each word from **Medium** upward, and appends a digit and a symbol at **Very high** — so a passphrase can meet the folder requirement without switching to Random mode.

---

## Adding icon to Item or Folder

For each Item or Folder, it is possible to add an icon displayed as a prefix next to the label.

### FontAwesome icons

Teampass uses [FontAwesome Icons](https://fontawesome.com/search?o=r&m=free).

In edition mode:

* Set focus in the `Icon` field.
* Enter the FA code of the icon you want.
* Once you leave the field, the icon preview appears.

```
# Example — display a hippo icon
fa-solid fa-hippo
```

💡 You can also add FA modifier attributes such as `fa-xl`, `fa-rotate-90`. See [Styling with Font Awesome](https://fontawesome.com/docs/web/style/styling).

```
# Hippo icon, extra-large
fa-solid fa-hippo fa-xl
```

### Color themes

Icons are text-based, so you can apply a theme color using the CSS classes below:

| Name | Code |
| ---- | ---- |
| <span style="color:#007bff">Primary</span> | `text-primary` |
| <span style="color:#6c757d">Secondary</span> | `text-secondary` |
| <span style="color:#28a745">Success</span> | `text-success` |
| <span style="color:#17a2b8">Info</span> | `text-info` |
| <span style="color:#ffc107">Warning</span> | `text-warning` |
| <span style="color:#dc3545">Danger</span> | `text-danger` |
| <span style="color:#6610f2">Indigo</span> | `text-indigo` |
| <span style="color:#001f3f">Navy</span> | `text-navy` |
| <span style="color:#6f42c1">Purple</span> | `text-purple` |
| <span style="color:#f012be">Fuchsia</span> | `text-fuchsia` |
| <span style="color:#e83e8c">Pink</span> | `text-pink` |
| <span style="color:#d81b60">Maroon</span> | `text-maroon` |
| <span style="color:#fd7e14">Orange</span> | `text-orange` |
| <span style="color:#01ff70">Lime</span> | `text-lime` |
| <span style="color:#20c997">Teal</span> | `text-teal` |
| <span style="color:#3d9970">Olive</span> | `text-olive` |

```
# Hippo icon, extra-large, red
fa-solid fa-hippo fa-xl text-danger
```

In the items list, the icon is prefixed to the item label.

---

<a id="one-time-view"></a>

## Secure Send

> Secure Send (formerly One Time View, OTV) lets you share an item securely with someone who has no Teampass account.

Once enabled by the administrator (**User can propose One-Time-View links**), this feature generates a time-limited link for a single item, or for a standalone note when **Allow sending ad-hoc notes/secrets** is enabled. The link:

- Expires after the number of days the sender chooses, up to the administrator's maximum (default: 7 days).
- Is valid for the number of views the sender chooses, 1 by default, up to the administrator's maximum (default: 5).

An item link requires the sender to retain access to an active item. TeamPass
checks the sender's current permissions when creating the link and each time
the recipient opens it. A disabled/deleted sender, deleted item or revoked
permission prevents access, even if an old sharekey still exists. Inaccessible
item links and labels are also hidden from the sender's active-link list.
If the item cannot be decrypted, creation fails without storing a sharing link.

Administrator policy changes also apply to links that already exist:

- Enabling **Require a passphrase** (`secure_send_require_passphrase`) makes
  existing links without a passphrase unavailable; links already protected by
  a passphrase remain subject to their usual limits.
- Disabling **Allow secure notes** (`secure_send_allow_notes`) makes existing
  standalone note links unavailable as well as preventing new ones.
- A standalone note cannot be revealed once its sender is disabled or deleted.
  Its link is deleted when a recipient submits the confirmation POST; a GET
  alone neither deletes the link nor consumes a view.

Opening a sharing URL now displays a confirmation form. Only a confirmed POST
reveals the content and consumes a view, so link previews and scanners do not
use up the link. A passphrase, when configured, must be transmitted separately.
Views and failed attempts are reserved transactionally; five incorrect key or
passphrase attempts revoke the link. Invalid stored payloads and encryption
environment failures return a server error without consuming a view or attempt.
Responses prohibit caching, referrers and framing.

The recipient page keeps an existing visitor language preference. Without one
(for example in a private browser window), it uses the instance's default
language, with English as the fallback when no default is configured.

The recipient page can identify the sender using the account's first and last
name and the instance's optional public entity name. Publishing the profile name
is controlled by **Show the sender's profile name** (`secure_send_show_sender_name`).
It defaults to enabled on fresh installations and disabled when an existing instance
is upgraded, so administrators explicitly opt in. The name comes from the user's
profile and is only administrator-controlled when profile editing is disabled.
Logins and email addresses are never exposed. When profile names are disabled or
the account has no display name, only the entity is shown. A local custom logo from
`public/assets/custom/` is reused; remote logos
are ignored to preserve the page's restrictive CSP and avoid third-party
tracking. The sender sees a preview notice before generating a link, and the
public page retains a discreet **Powered by TeamPass** attribution.

Item automatic-deletion limits also apply to sharing links. The last permitted
view is revealed and the item is then made inactive in the same transaction,
with the usual automatic-deletion audit. An already exhausted budget or elapsed
deletion date deactivates the item without revealing it or consuming a link view.
All links to the inactive item are subsequently denied.
As with automatic deletion from the item viewer, TeamPass records the deletion
date, removes the item from the list cache and updates the folder counters.
The automatic-deletion settings are retained. These database changes roll back
with the view reservation if the operation fails.

New item links share an encrypted copy of the label, login, URL, description
and password as they were when the link was created. An enabled TOTP profile is
included only when an eligible sender explicitly selects **Include the current
TOTP code**; the option is unchecked by default and is not offered to read-only
accounts. The recipient receives only server-generated short-lived codes; the
shared seed is never rendered.

Later edits do not update a copied snapshot, but deletion or loss of the
sender's permissions still blocks access. Changing or disabling the item's TOTP
does not alter links that already contain its copied profile. Revoke those links
and create a new one whenever the shared TOTP configuration changes.

The existing sharing table stores hex-encoded ciphertext in a TEXT column
(65,535 bytes). If a copy would exceed that limit, only its description is
shortened at a UTF-8 boundary until the encoded payload fits. Sender and
recipient are warned, and the original item is unchanged. Credentials and TOTP
data are never truncated; if required fields alone are too large, no link is
created.
Passphrases are limited to 1,024 bytes, matching the recipient form. Malformed
fields and invalid note text are rejected before a link is created; requested
validity and view counts remain bounded by the administrator's policy.
Snapshot storage needs no schema upgrade: new copies use the existing send_type value space
with item_v2. Legacy item and note links remain readable. Do not roll back the
application while item_v2 links remain active.

If the administrator has defined a **public sharing address**, the sender may
select it explicitly for a link. New forms use the internal address by default,
and the preview always shows the address that will be used. DNS, TLS and routing
must also be configured; see [Public sharing address](../manage/settings.md#public-sharing-address).
Administrators who make this route Internet-facing should follow the complete
[Secure Send deployment and hardening guide](../install/secure-send.md).

When one or more valid Secure Send links exist for an item, a badge showing the count is displayed on the item row.

**To create a Secure Send link:**
1. Open the item action menu.
2. Click **Secure Send**.
3. Set validity, total views, public/internal address and an optional passphrase
   (or a required one if enforced by the administrator). For an item with an
   enabled TOTP, explicitly select **Include the current TOTP code** only when
   the recipient should receive both authentication factors.
4. Click **Generate link**, then **Copy**. Send any passphrase over a separate channel.

Changing the form clears the displayed link and disables its copy button.
Generate again to apply the new settings; this does not alter links already shown
or sent. Use **My secure sends** to revoke those links. If the form changes or
closes while generation is pending, a link created by the late response is
revoked on a best-effort basis and the active-link list is refreshed.

### Email invitations

To email a new sharing link, enter one address in **Email the link to** and choose
**Create and email**. This creates a separate share with the current options; it
does not resend an earlier link. The recipient receives a generic invitation,
with the link and expiration, without the shared item/note content or passphrase.
The expiration follows the instance's regional date and time formats and configured
timezone, with the timezone abbreviation included for the recipient.
Communicate the passphrase through a different channel. The sharing address must
use HTTPS and be reachable by the recipient. The public-address option remains
an explicit sender choice.

The form stays locked during this request, for at most 30 seconds. An emailed
creation is not automatically revoked when its response is late or lost: the
mail service may already hold the invitation. Use **My secure sends** to revoke
it explicitly if needed.

The invitation is queued after creation. **My secure sends** shows whether it is
awaiting submission, accepted by the mail service, unconfirmed or no longer
tracked. A **Not sent** state means the worker blocked submission because the link
was no longer usable or email invitations were disabled; it differs from an
unconfirmed provider outcome. Reopen the list to refresh this state; acceptance does not confirm inbox
delivery. If a response is lost or sending is unconfirmed, check the list and ask
an administrator to check the provider before creating another invitation.

Each sender may create ten emailed shares per rolling hour; pending and failed
invitations count too. Revoking a link does not refund that budget. **Generate
link** and clipboard sharing remain available independently of email configuration.
The administrator can customize the invitation under **Email templates**. Email
delivery requires the additive application upgrade described in
[Email delivery](../install/secure-send.md#email-delivery).

The default email subject reads **Jane Doe shared a secure message with you via
TeamPass** when **Show the sender's profile name** is enabled. Hidden or missing
names use the translated **Someone** instead; neither a login nor an email
address is used as a fallback. The worker reads the current policy and profile
before each submission, including a retry. Custom subjects can include `#sender#`
for that same permitted or anonymous identity, or `#sender_prefix#` for the permitted name
followed by ` — `, or nothing when names are hidden or empty. A custom subject
without that optional token remains unchanged. Names are not embedded when the
invitation is queued, so turning disclosure off also affects pending invitations.

---

## OTP code for Item

> Teampass can store and display a rotating TOTP code for an item, replacing the need for a separate authenticator app.

### Viewing the OTP code

When viewing an item that has OTP configured, the current code is shown and refreshes according to the configured RFC 6238 period. A progress indicator shows the time remaining before the next rotation.

### Setting up OTP on an item

1. Open the item in edit mode.
2. Select the **Details** tab.
3. Paste either the Base32 **Secret key** or the complete `otpauth://totp/...` provisioning URI supplied by the target service.
4. For a Base32 secret, select the expected algorithm (`SHA-1`, `SHA-256`, or `SHA-512`), code length (6 or 8 digits), and period. A provisioning URI fills these values automatically.
5. Optionally fill in **Phone number** (useful for account recovery).
6. Enable the **Show OTP** toggle.
7. Save the item.

The secret alone does not contain the algorithm. Bare secrets therefore default to the historical Teampass profile: SHA-1, 6 digits, and 30 seconds. Existing item OTP records keep this profile automatically after upgrade.

> **Note on the secret format** — services usually display the secret in readable groups, such as `JBSW Y3DP EHPK 3PXP` or `JBSWY3DP-EHPK-3PXP`. Spaces and hyphens are separators only: Teampass removes them, uppercases the value and drops any `=` padding before storing it. You can therefore paste the secret exactly as shown, with or without its groups. Any other character outside the Base32 alphabet is rejected with an explicit error, and nothing is saved.

The **Show OTP** toggle drives the display: an item whose secret is filled in but whose toggle is off stores the configuration without showing any code.

To remove the OTP secret, empty the **Secret key** field and save the item. Teampass turns off OTP for the item and keeps the recovery phone number if one was entered.

If the saved key is unreadable, enter a replacement or select **Remove the saved OTP key when saving**. Saving other changes leaves the unreadable key in place.

All users with access to the item will then see the same rotating code.

---

## Show sub-directories with Items list

Sub-folders can be shown inline inside the parent folder's item list, so you don't have to navigate into each sub-folder separately.

This feature is disabled by default. To enable it:

1. Open **My Profile** (top-right menu).
2. Open the **Preferences** section.
3. Enable **Show sub-directories in main items list**.
4. Save.

Once active, you can also toggle the sub-folder list on the fly from the item list toolbar: **Item menu → Show/Hide directories**.

---

## Item history

Every change to an item (creation, edit, password view, deletion) is recorded. The history is visible in the item detail panel under the **History** tab.

If the **Manual insertions in item history log** option is enabled by the administrator, you can also add a free-text note to the history manually.

---

## Restricted items

An item can be restricted to a subset of users within the folder. When a restriction is set, only the listed users (or members of the listed roles) can see the item — even if they otherwise have access to the folder.

Restrictions are configured in the edit form under the **Details** tab → **Restricted to** field.

What other folder members see depends on the kind of restriction:

- an item restricted to **users** is not listed for anyone else;
- an item restricted to **roles** is listed for members of other roles by its label only, with the restricted access icon, so they can request access. Its login, URL, email and description are not sent to them;
- the search returns neither of them.

Managers see restricted items when the administrator enables **Managers may edit or delete any items they can view**.

> 🔔 Item restrictions narrow access within a folder; they cannot expand it. A user who does not have folder access will never see the item regardless of restrictions.
