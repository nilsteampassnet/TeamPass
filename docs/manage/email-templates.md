<!-- docs/manage/email-templates.md -->

## Overview

**Configuration → Email templates** lets an administrator rewrite the subject and the body of every email TeamPass sends, for each installed language, without touching the files shipped with the application.

TeamPass stores customizations separately from the language files. Upgrades preserve your changes and can update the text shipped with TeamPass.

---

## How resolution works

TeamPass looks up the subject and body independently. For each field, it stops at the first match.

1. your customization **in the recipient's language**;
2. your customization **in English**;
3. the text shipped with TeamPass **in that language**;
4. the text shipped with TeamPass **in English**.

Two consequences worth remembering:

- **Customizing only English is enough to change every language.** Users who read TeamPass in German get your English text until you write a German version.
- **Emptying a field removes its customization.** The next source in the list applies.
- **Only the field you change is stored.** If you rewrite the body and leave an inherited subject as it is, the subject keeps following its source.

### Removing a customization

Select the language and email, then choose **Remove customization**. In the control centre, open **Emails → What they say** to find the same action. The confirmation shows which source will supply each field after removal. It also warns you if removing a shared subject affects other emails. Removal is available only when the selected language has its own customization for this email.

For example, after removing a French backup report, you may still see an older report saved under English. Both editors identify which fields come from English. In the classic editor, **Show the text shipped with TeamPass** lets you compare the current French translation with the active text.

To restore the shipped translations for languages that inherit this report, select **English** and remove the customization for that report too. This affects all languages that use it. If other recipients still need that English customization, you can instead save a French copy of the shipped text. That copy becomes a customization and will keep its wording across upgrades.

---

## Editing an email

1. Pick the **language** you want to write. The list on the left shows a dot next to every email already customized *in that language*, and a counter per section.
2. Click the email you want to change.
3. Edit the **subject** and the **body**. The body editor has a *code view* button if you prefer writing HTML directly.
4. **Save**.

### Placeholders

Placeholders such as `#login#` or `#reset_url#` are replaced with real values when the email is prepared. Click a chip below the editor to insert one where the cursor is.

- **Highlighted chips are required.** Saving a body that dropped one is refused: without `#password#`, `#reset_url#`, `#enc_code#` or `#2FACode#`, the recipient has nothing to act on.
- Dropping an *optional* placeholder is allowed; TeamPass only warns you which ones are no longer used.
- A placeholder that is not in the list for that email is **not** replaced — it goes out as literal text.

> :warning: `#password#` and `#enc_code#` are replaced when the message is actually **sent**, not when it is prepared. They cannot be previewed and appear as a placeholder marker in the preview.

### Preview and test

- **Preview** renders the content currently in the editor — unsaved changes included — with sample values, after the same sanitizing the real send applies. What you see is what would leave the server.
- **Send a test** mails that same rendering to **your own address**, taken from your profile. The recipient can never be chosen; if your account has no email address the action is refused.

### Subject and body are stored separately

Several emails share the same subject. Changing the subject of *Encryption keys ready* also changes it for *Password changed by an administrator* and *Account created by an administrator*, and the editor lists which ones when it happens.

Some subjects ship with a prefix that is not part of the translation (`TEAMPASS - `, `[Teampass] `). The editor shows the complete line, prefix included, and the whole of it is yours to edit — remove the prefix and it disappears from the emails sent. The prefix returns when TeamPass uses the shipped subject again.

---

## Rules applied when saving

| Field | What TeamPass does |
|---|---|
| Subject | Markup removed, line breaks collapsed into spaces. A subject travels in a mail header, so it must stay plain text. |
| Body | Sanitized against XSS (scripts and event handlers removed), line breaks removed. The formatting tags emails rely on — `<p>`, `<b>`, `<i>`, `<u>`, `<br>`, `<ul>`, `<ol>`, `<li>`, `<a href>` — are kept. Inline styles are **not**: the same sanitizing runs when the email is sent, and it drops every `style` attribute. That is why the editor offers no colour, no highlighting and no alignment — they would look right in the editor and never reach the recipient. |
| Both | Refused above 64 KB. |

The administration tab in **Utilities → Logs** records each save and each removal that actually deleted a customization, with the email and language concerned.

---

## Common layout

Every email is wrapped in the same card: a `TeamPass` header, the subject as the title (without a
leading `TEAMPASS - ` or `[Teampass]`), the body, and a footer asking not to reply, with a link to
the instance. A template only holds the body: do not repeat the title or that notice in it.

Inline `style` attributes are not supported in a body: the sending filter treats them as unsafe and
the recipient would receive the HTML source as text.

The **Preview** button shows the body alone. Use the test email to see the full layout.

## The list of emails

Placeholders in **Required** must stay in the body.

### Users

| Email | Required | Placeholders |
|---|---|---|
| New user: credentials | `#password#` | `#login#` `#password#` |
| Encryption keys ready: credentials | `#password#` | `#lastname#` `#firstname#` `#login#` `#password#` |
| Account ready (external authentication) | — | `#lastname#` `#firstname#` `#login#` `#tp_link#` |
| Password changed by an administrator | `#password#` | `#lastname#` `#firstname#` `#login#` `#password#` |
| Encryption keys ready | — | `#lastname#` `#firstname#` `#login#` |
| Account created by an administrator | `#password#` | `#lastname#` `#firstname#` `#login#` `#password#` |
| Account created from the directory | `#enc_code#` | `#tp_login#` `#enc_code#` `#tp_link#` |
| Temporary password | `#enc_code#` | `#enc_code#` |
| Inactive account notice | — | `#login#` `#firstname#` `#lastname#` `#inactivity_days#` `#grace_days#` `#action#` `#url#` |

> :bulb: In the account emails, `#lastname#` historically carries the **first** name. `#firstname#` was added later and holds the same value. Prefer `#firstname#` in new texts.

The default **Account ready (external authentication)** email links to the server URL configured on the Emails page, or to the main TeamPass URL when that field is blank. A customized body can use `#tp_link#` to place the same link.

### Authentication

| Email | Required | Placeholders |
|---|---|---|
| Two-factor code by email | `#2FACode#` | `#2FACode#` |
| Password recovery link | `#reset_url#` | `#name#` `#lastname#` `#login#` `#reset_url#` |
| Password recovery: temporary password | `#password#` | `#name#` `#lastname#` `#login#` `#password#` `#tp_link#` |

### Security

| Email | Required | Placeholders |
|---|---|---|
| User login notification | — | `#tp_user#` `#tp_date#` `#tp_time#` |
| Account locked notification | — | `#tp_user#` `#tp_name#` `#tp_email#` `#tp_ip#` `#tp_date#` `#tp_time#` `#tp_unlock_at#` |
| Account locked: unlock link | `#reset_url#` | `#name#` `#reset_url#` `#unlock_at#` |
| Security summary | — | `#breached#` `#weak#` `#reused#` `#overdue#` `#total#` `#url#` |
| Passkey saved | `#rp_name#` | `#rp_name#` `#user_name#` `#item_label#` `#link#` `#tp_date#` `#tp_time#` |
| Sign-in passkey added | — | `#passkey_label#` `#tp_date#` `#tp_time#` `#tp_ip#` |
| LAPR rotation failure | `#endpoint#` `#error_code#` | `#endpoint#` `#hostname#` `#username#` `#error_code#` `#trigger#` `#state#` `#retry_at#` `#url#` |

### Items

| Email | Required | Placeholders |
|---|---|---|
| Item created | — | `#label#` `#link#` |
| Item updated | — | `#item_label#` `#item_category#` `#item_id#` `#url#` `#name#` `#lastname#` `#folder_name#` `#changes#` |
| Item opened notification | — | `#tp_user#` `#tp_item#` `#tp_link#` |
| Item shared | `#tp_link#` | `#tp_link#` `#tp_user#` `#tp_item#` |
| Secure Send invitation | `#link#` `#expires#` | `#link#` `#expires#` `#sender#` `#sender_prefix#` |

> :bulb: *Item created* historically used `#label` and `#link` without their closing `#`. Translations that were never updated still contain that form and keep working — TeamPass substitutes both — but write the canonical `#label#` / `#link#` in new texts.
>
> `#changes#` is only filled by one of the two places that send *Item updated*; do not build the message around it.
>
> *Secure Send invitation* resolves `#sender#` and `#sender_prefix#` just before each submission, from the sender's profile name when **Show the sender's profile name** allows it (otherwise *Someone*, and nothing for `#sender_prefix#`). See [Secure Send email delivery](../install/secure-send.md#email-delivery).

### Maintenance

| Email | Required | Placeholders |
|---|---|---|
| Scheduled backup report | — | `#tp_status#` `#tp_datetime#` `#tp_message#` `#tp_file#` `#tp_size#` `#tp_output_dir#` `#tp_retention_days#` `#tp_purge_deleted#` `#tp_externalized_report#` |
| Scheduled backup: externalization block | — | `#tp_externalized_status#` `#tp_externalized_message#` `#tp_externalized_destination#` `#tp_externalized_target#` `#tp_externalized_file#` `#tp_externalized_size#` `#tp_externalized_retention_days#` `#tp_externalized_retention_count#` `#tp_externalized_purge_deleted#` `#tp_externalized_retry#` |
| Command-line upgrade report | `#tp_next_action#` | `#tp_status#` `#tp_datetime#` `#tp_server#` `#tp_from#` `#tp_to#` `#tp_backup#` `#tp_log#` `#tp_message#` `#tp_next_action#` |

*Scheduled backup: externalization block* is not an email on its own — it is inserted into the backup report through `#tp_externalized_report#`, which is why it has no subject.

Only a few placeholders also work in a **subject**: `#tp_status#` in the backup report and the command-line upgrade report, and `#sender#` / `#sender_prefix#` in the Secure Send invitation.

### Licence

| Email | Required | Placeholders |
|---|---|---|
| Offline trial request link | `#tp_trial_link#` | `#tp_fqdn#` `#tp_contact_email#` `#tp_trial_link#` |

`#tp_trial_link#` carries the licence key of the instance: a body without it is useless to the recipient.

---

## Known limitations

### Editing a template does not change the emails already queued

TeamPass renders an email when it is *queued*, not when it is sent. Messages already waiting in the sending queue keep the text they were created with. Only `#password#` is resolved later.

### Which language an email uses is not always the recipient's

Some emails are written in the **recipient's** language (account notifications, inactive account notice, backup report, security summary, *Passkey saved*, *Sign-in passkey added*, *New user: credentials*, *Temporary password*), others in the language of the **user who triggered the action** (item created, item updated, item shared). So a French user acting on an item may send a French notification to an English colleague.

This predates the customization feature and is unchanged by it, but it becomes visible once you maintain several languages: keep an English version of the item emails up to date.

---

## Turning the feature off

The setting `emails_templates_enabled` is a global switch. Set it to `0` and TeamPass ignores every stored template and sends the shipped texts again — your customizations are **not** deleted and come back as soon as you set it to `1`.

```sql
UPDATE teampass_misc SET valeur = '0'
WHERE type = 'admin' AND intitule = 'emails_templates_enabled';
```

The page shows a warning banner while the switch is off. Settings are cached in APCu for 60 seconds, so allow up to a minute for the change to reach every PHP worker.

---

## Troubleshooting

### My change is not taken into account

- Check that you edited the **language the recipient reads**, not your own. An English-only customization does apply everywhere, but a French one only reaches French users.
- Check that the email was not already queued before the change (see the limitation above).
- Check the `emails_templates_enabled` switch.

### A placeholder appears as literal text in the received email

The placeholder is not in the list for that email. Only the chips shown under the editor are replaced; anything else goes out verbatim.

### Saving is refused

The body lost a required placeholder — the message names which ones. Insert it back with its chip, or use **Reset to default** and start again from the shipped text.

### I want to start over completely

Reset the templates one by one, or empty the table:

```sql
DELETE FROM teampass_emails_templates;
```

An empty table restores the exact behaviour of a fresh installation.
