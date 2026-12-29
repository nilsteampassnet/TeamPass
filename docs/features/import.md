<!-- docs/features/import.md -->


## Generalities

Teampass permits to import items. Items can be imported from:

* `CSV` files (TeamPass generic format),
* `XML (Keepass 2)` files,
* and directly from the export of another password manager: **Bitwarden**, **LastPass**, **1Password** and **KeePassXC** (see [Importing from another password manager](#importing-from-another-password-manager)).

## Importing using CSV file

### Enable `Import`

Importing items is not allowed by default, it requires to be allowed.

While logged in as an administrator,

* select `Options` in left menu
* write `import` in top right search bar
* set your own set up

![1](../../_media/tp3_export_1.png)

### CSV structure

In order to be imported, the CSV requires to be build following a specific format.

* The first line must be a header naming the columns,
* The separator character is a comma `,`,
* The enclosure character is a double quote `"`,
* Expected columns are: `label` , `login` , `password` , `url` , `comments` , `folder` (is optional).

Columns are matched by name, not by position, so their order does not matter:

* Header names are case-insensitive (`Label` and `label` are the same column), and the byte order mark written by Excel's *CSV UTF-8* format is ignored.
* `description` is accepted instead of `comments`, and `pw` instead of `password`. These are the names written by the TeamPass CSV export, so an exported file can be imported again; its other columns (`id`, `email`, `tag`, `totp`, ...) are ignored.
* The `label` column is mandatory. A file without it is rejected with an error. A row with an empty label is skipped.
* The password is imported exactly as written, including leading and trailing spaces.

#### Example with folder

```
label,login,password,url,comments,folder
"My nice item","MyLogin","MyPassword","http://www.mydomain.com","This is an example 1","Folder #1"
"My nice subitem","My1Login","My1Password","http://www.mydomain.com","This is an example 1.1","Folder #1/Sub Folder #1"
"My nice item 2","My2Login","My2Password","http://www.mydomain2.com","This is an example 2","Folder #2"
"My nice item 3","My3Login","My3Password","http://www.mydomain3.com","This is an example 3","Folder #3"
```

#### Example without folder

```
label,login,password,url,comments
"My nice item","MyLogin","MyPassword","http://www.mydomain.com","This is an example 1"
"My nice subitem","My1Login","My1Password","http://www.mydomain.com","This is an example 1.1"
"My nice item 2","My2Login","My2Password","http://www.mydomain2.com","This is an example 2"
"My nice item 3","My3Login","My3Password","http://www.mydomain3.com","This is an example 3"
```

### Implemented rules

* Folders will only be imported if user has any `manager` role.
* If not, the items will be imported directly in the destination folder


## Importing using Keepass2 XML file

> 🚧 Under construction

### TOTP secrets

A KeePass group named with only a number is created with a leading underscore (`2024` becomes `_2024`).

A KeePass entry's TOTP is imported with it and enabled on the new item. Three layouts are recognized; when an entry holds several, the first one in this list wins:

| Written by | Entry fields |
| --- | --- |
| KeePassXC, KeeWeb | `otp`, holding an `otpauth://totp/…` URI |
| KeePass 2.47+ | `TimeOtp-Secret-Base32`, with optional `TimeOtp-Length`, `TimeOtp-Period` and `TimeOtp-Algorithm` |
| Pleasant Password Server | `TOTPSecret`, with optional `TOTPDigits` and `TOTPPeriod` |

A TOTP that TeamPass cannot use (invalid Base32 secret, code length other than 6 or 8, unsupported algorithm) is skipped: the item itself is still imported, without its TOTP.


## Importing from another password manager

TeamPass can import directly from the export files produced by the most common password managers, so migrating in does not require building a TeamPass CSV by hand.

Supported sources:

| Source | Export file | How to produce it |
| --- | --- | --- |
| **Bitwarden** | `.json` (unencrypted) | Tools → *Export vault* → file format `json`. Do **not** tick "Password protected". |
| **LastPass** | `.csv` | Advanced Options → *Export* → save the CSV file. |
| **1Password** | `.csv` | Desktop app → File → *Export* → CSV. |
| **KeePassXC** | `.csv` | Database → *Export* → *Export to CSV*. |

### How to import

1. Open `Import` from the left menu (the feature must be enabled by an administrator, see [Enable Import](#enable-import)).
2. In the **source** selector, pick the password manager you are migrating from (Bitwarden, LastPass, 1Password or KeePassXC). The page shows the exact export steps for that source.
3. Upload the export file.
4. Choose the options (target folder, keys generation strategy, access rights, …) and click `Perform`.

### What is imported

For every entry, TeamPass maps:

* the **title / name** → item label,
* the **username / login** → item login,
* the **password** → item password, imported exactly as exported (spaces, quotes, `&`, backslashes and non-Latin characters included),
* the **URL** → item URL,
* the **notes** → item description,
* the **folder / group / grouping** → folder path (created on import).

In the CSV exports of LastPass, 1Password and KeePassXC, a quote inside a value is marked by doubling it; a backslash is kept as a plain character, so a value ending with `\` is imported whole.

Folder handling follows the same rule as the CSV import: **folders are created only when the user has a `Manager` role**; otherwise items are imported flat into the selected target folder.

Source-specific notes:

* **Bitwarden** – folders are rebuilt from the `folders` section of the export. Data TeamPass has no dedicated field for — the TOTP secret, card and identity fields, and custom fields (one `name: value` line each; linked fields are skipped, as they hold no value) — is appended to the item description so nothing is lost. The description is not encrypted like the password: after the import, move the secret values it received (TOTP secret, card security code, hidden custom fields such as a PIN or an API key) to the password or to a [custom field](custom-fields.md) with **Encrypted data** enabled. Encrypted exports are rejected — export without encryption.
* **LastPass** – nested folders use the `\` separator (`Folder\Subfolder`). Secure notes (sentinel URL `http://sn`) are imported without a URL.
* **1Password** – the CSV export has no folder column; when present, the **first tag** is used as the destination folder, otherwise items are imported flat.
* **KeePassXC** – the group path uses the `/` separator. A leading `Root/` segment is stripped to avoid a redundant top-level folder.

### Import follow-up

Every import is tracked. The **Import follow-up** panel at the bottom of the Import page lists your recent imports with, for each one:

* the **source** (CSV, Keepass, Bitwarden, …),
* the **status** (Analyzing, Ready, Creating folders, Importing items, Completed, Failed),
* the number of **items** imported versus the total detected,
* the number of **failed** items,
* the number of **folders** detected,
* the **date** of the import.

The panel refreshes automatically when an import completes, and can be refreshed manually with the refresh button.

### Unfinished imports

Between the analysis of a file (CSV or another password manager) and the creation of the items, the rows are kept in a staging table. Passwords are encrypted there with the instance key. The rows are deleted when the import completes. If the import is not finished, the background tasks delete them after 24 hours; start the import again from the file. An upgrade also empties the staging table.