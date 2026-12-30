# Security Policy

## Supported Versions

TeamPass is maintained as a **single line**: only the latest published release receives security
fixes. There are no maintenance branches and no backports — a fix ships in the next release of the
current line, and nowhere else.

| Version                   | Supported          | Notes                                                        |
| ------------------------- | ------------------ | ------------------------------------------------------------ |
| 3.2.5.x                   | :white_check_mark: | Current maintenance line. Security fixes are released here.  |
| 3.2.4.x and earlier 3.2.x | :x:                | End of life — upgrade to the latest release.                 |
| 3.1.x                     | :x:                | End of life — upgrade to the latest release.                 |
| 3.0.x                     | :x:                | End of life — upgrade to the latest release.                 |
| 2.x and earlier           | :x:                | End of life — upgrade to the latest release.                 |

**Upgrading is the only supported remediation for an unsupported version.** No patch, hotfix or
backported release will be produced for a version that is no longer maintained, whatever the
severity of the issue.

If you run an unsupported version, assume you are affected by every advisory listed below whose
*Fixed in* column is later than the version you run — and by any issue that was fixed before this
list was started.

## Reporting a Vulnerability

For any vulnerability or potential security issue, please provide a complete description by filling
in a new advisory form from
<https://github.com/nilsteampassnet/TeamPass/security/advisories/new>.

This is the only supported reporting channel. Reports sent by email are not tracked and may be
filtered as spam before anyone sees them. **Please do not open a public issue, a discussion or a
pull request for a security bug** — use the advisory form so the report stays private until a fix
is available.

A useful report contains: the exact TeamPass version, the relevant configuration (authentication
mode, personal folders, API enabled…), a reproducible proof of concept, and the impact you
consider it has.

### Reports against an unsupported version

Reports are welcome even when they target a version that is no longer maintained. They are triaged
exactly like any other report, and the outcome depends on a single question: **is the issue still
present in the current release?**

| Situation                                                        | Outcome                                                                                                                                 |
| ---------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- |
| Still present in the current release                             | Normal handling — fix, release, advisory published naming the fixing version, CVE requested.                                             |
| Already fixed in an earlier release                              | No new release. An advisory is still published for the record, with the affected range and the version that fixed it. Reporter credited. |
| Reproducible only in an end-of-life version, not in the current one | Same as above. The remediation stated in the advisory is "upgrade"; no backported patch is issued.                                       |

Publishing an advisory for an end-of-life version is deliberate, not a formality: it is the only
mechanism that tells operators still running that version that they are exposed. It does **not**
put the version back into support.

Duplicates are declined and linked to the advisory that already covers the issue; when a duplicate
brings new analysis or a new attack path, the existing advisory is updated and its author is added
to the credits rather than a second advisory being published for the same flaw.

### Scope

**In scope** — anything in this repository that a remote attacker, or an authenticated user acting
beyond their granted rights, can abuse against a correctly deployed instance running the current
release: authentication and session handling, authorization and folder rights, the REST API,
encryption and key management, injection (SQL, XSS, path traversal, command), and the installer
and upgrade scripts.

**Out of scope**

- Self-XSS requiring the victim to paste a payload into their own browser.
- Findings produced by an automated scanner with no working proof of concept.
- Issues in third-party dependencies with no demonstrated exploit path in TeamPass — report those
  upstream.
- Anything that presupposes an already-compromised administrator account, shell access to the
  server, or direct database access.
- Denial of service through resource exhaustion on your own instance.
- Deliberately insecure deployments: TeamPass served over plain HTTP, the `install/` directory left
  in place after setup, debug output enabled, world-readable configuration files.
- Missing hardening headers or cookie flags that the deployment (web server / reverse proxy) is
  responsible for.
- Social engineering, phishing, physical access.

### Process and timeline

1. **Acknowledgement** — within 5 business days.
2. **Assessment** — the report is reproduced against the current release, and the version range
   actually affected is established from the code, not assumed from the version you tested on.
3. **Fix** — target of 90 days for a confirmed issue in the current release; critical
   authentication or authorization bypasses are handled faster.
4. **Disclosure** — the advisory is published when the fixing release is out. When the issue turns
   out to be already fixed, it is published as soon as the analysis is confirmed.
5. **Credit** — reporters are credited in the advisory unless they ask not to be. TeamPass runs no
   bug bounty and offers no monetary reward.
6. **CVE** — requested through GitHub for every published advisory.

Please keep the report private until the advisory is published.

## Published Security Advisories

Vulnerabilities that have been fixed and publicly disclosed. The GitHub Security Advisory (GHSA) is the authoritative record for each entry. `pending` means a CVE ID has been requested but not yet assigned; the advisory is updated automatically once it is.

Each entry is fixed in the version listed and in every later release. **Always upgrade to the latest release** rather than to the exact version named here.

| CVE            | Advisory                                                                                                   | Summary                                                                                                           | Fixed in |
| -------------- | ---------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- | -------- |
| _pending_      | [GHSA-5942-97xr-q79c](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-5942-97xr-q79c) | Pre-authentication SQL injection in `getUserInfo()` via the client-supplied `fields` parameter.                   | 3.1.1    |
| _pending_      | [GHSA-9fj9-cmq5-j26h](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9fj9-cmq5-j26h) | Pre-authentication arbitrary password reset through the `initialize_user_password` handler.                       | 3.1.1    |
| _pending_      | [GHSA-hg4g-5x44-rp2c](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-hg4g-5x44-rp2c) | Pre-authentication server configuration file disclosure through the `generate_bug_report` handler.                | 3.1.1    |
| _pending_      | [GHSA-jjj4-rw8f-337p](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-jjj4-rw8f-337p) | Pre-authentication account reactivation through the `user_is_ready` handler.                                      | 3.1.1    |
| _pending_      | [GHSA-m56v-2qvj-8c2j](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-m56v-2qvj-8c2j) | Pre-authentication access-control bypass in the `main.queries.php` dispatch guard, exposing internal handlers.    | 3.1.1    |
| _pending_      | [GHSA-8fg2-3gpc-x8m7](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-8fg2-3gpc-x8m7) | Sixteen stored XSS issues across the web UI, API and log tables.                                                  | 3.2.0.3  |
| CVE-2026-149006 | [GHSA-cpgh-9h3x-r8gm](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-cpgh-9h3x-r8gm) | Stored XSS in the One-Time View page via an unescaped URL field.                                                  | 3.2.0.4  |
| _pending_      | [GHSA-fhm7-pf6p-prgg](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-fhm7-pf6p-prgg) | Inverted admin authorization check making critical admin functions inaccessible.                                  | 3.2.0.4  |
| CVE-2026-68936 | [GHSA-x8jf-9g87-j232](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-x8jf-9g87-j232) | Mass assignment in user management leading to privilege escalation.                                               | 3.2.0.8  |
| CVE-2026-68937 | [GHSA-2mvr-v9w8-34c7](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-2mvr-v9w8-34c7) | OAuth2 authentication bypass.                                                                                     | 3.2.0.8  |
| CVE-2026-68938 | [GHSA-fqg6-xvv8-w228](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-fqg6-xvv8-w228) | SQL injection in the user logs datatable ordering.                                                                | 3.2.0.8  |
| CVE-2026-149007 | [GHSA-wwxq-c766-v93w](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-wwxq-c766-v93w) | Authenticated path traversal in the file-upload handler leading to remote code execution.                         | 3.2.0.8  |
| _pending_      | [GHSA-3f3c-cw29-xxm7](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-3f3c-cw29-xxm7) | Decoupled authorization in `downloadFile.php` allowing arbitrary file download.                                   | 3.2.1.0  |
| CVE-2026-149004 | [GHSA-58ph-5gg6-h2v8](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-58ph-5gg6-h2v8) | Manager takeover of managed accounts through the legacy user update handler.                                      | 3.2.1.0  |
| CVE-2026-149005 | [GHSA-6x6x-v79m-v5x3](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6x6x-v79m-v5x3) | Unauthenticated 2FA-secret reset, username enumeration and password-verification oracle.                          | 3.2.1.0  |
| _pending_      | [GHSA-cm5h-m2xm-5pxr](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-cm5h-m2xm-5pxr) | Unauthenticated forced password reset and brute-force lockout wipe.                                               | 3.2.1.0  |
| CVE-2026-149003 | [GHSA-gjc5-pmxw-58p4](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-gjc5-pmxw-58p4) | Insufficient role-assignment scoping in `save_user_change`.                                                       | 3.2.1.0  |
| _pending_      | [GHSA-hjhc-6g7v-8jxr](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-hjhc-6g7v-8jxr) | Folder authorization bypass in `show_details_item` exposing item metadata.                                        | 3.2.1.0  |
| _pending_      | [GHSA-qhff-v9qj-75wc](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-qhff-v9qj-75wc) | Cross-user audit-log disclosure via an arbitrary `userId` in the user-logs datatable.                             | 3.2.1.0  |
| CVE-2026-148994 | [GHSA-r298-6mxv-j9hc](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-r298-6mxv-j9hc) | Stored XSS in the recycle-bin listing via API-created item labels.                                                | 3.2.1.0  |
| _pending_      | [GHSA-cgcj-f9rx-c8r4](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-cgcj-f9rx-c8r4) | Import module authorization flaws enabling cross-user credential theft.                                           | 3.2.1.1  |
| CVE-2026-103035 | [GHSA-66q9-mxf2-xqw6](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-66q9-mxf2-xqw6) | Missing authorization in `update_folder`, letting any user re-parent or hide any folder.                          | 3.2.1.2  |
| _pending_      | [GHSA-g797-4rh6-m2xp](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-g797-4rh6-m2xp) | Authorization bypass through a user-controlled key.                                                               | 3.2.1.5  |
| _pending_      | [GHSA-xrjw-r5hx-29rj](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-xrjw-r5hx-29rj) | Broken access control in `do_items_list_in_folder` exposing item metadata from folders the user cannot access.    | 3.2.1.5  |
| _pending_      | [GHSA-9g8h-6qg5-cmhx](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9g8h-6qg5-cmhx) | Stored XSS through item labels, folder titles and directory-supplied attributes.                                  | 3.2.1.6  |
| _pending_      | [GHSA-mwxw-gg4p-8xpc](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-mwxw-gg4p-8xpc) | Second-order stored XSS in the item history detail.                                                               | 3.2.2.1  |
| _pending_      | [GHSA-5vf9-rxqv-g8wp](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-5vf9-rxqv-g8wp) | Stored XSS in the search-results expand card via item label, login and URL.                                       | 3.2.2.1  |
| _pending_      | [GHSA-47xg-w656-j4v4](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-47xg-w656-j4v4) | Stored XSS in the item login field rendered as markup.                                                            | 3.2.2.1  |
| _pending_      | [GHSA-9823-p8pg-rfm4](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9823-p8pg-rfm4) | API `item/changes` leaking instance-wide item change metadata to callers with no folder access.                   | 3.2.2.1  |
| _pending_      | [GHSA-mq4w-p2gw-pqp4](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-mq4w-p2gw-pqp4) | LAPR: missing endpoint authorization allowing any operator to rotate arbitrary privileged Linux accounts.         | 3.2.2.1  |
| _pending_      | [GHSA-h25r-8cc9-2cg8](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-h25r-8cc9-2cg8) | LAPR: SSH host key verified after authentication, disclosing the privileged credential to a man-in-the-middle.    | 3.2.2.1  |
| _pending_      | [GHSA-v7hq-28rv-qh3p](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-v7hq-28rv-qh3p) | LAPR: missing folder authorization in `delete_account` and `update_account_policy`.                               | 3.2.2.1  |
| _pending_      | [GHSA-fpv9-jxph-qg96](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-fpv9-jxph-qg96) | Unauthenticated HTTP access to the background scheduler entry point.                                              | 3.2.2.2  |
| _pending_      | [GHSA-gxc6-rgv6-wx99](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-gxc6-rgv6-wx99) | REST API ignoring item-level restrictions, exposing the password and TOTP secret of a restricted item.            | 3.2.2.4  |
| _pending_      | [GHSA-jr9q-x7pj-8qh9](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-jr9q-x7pj-8qh9) | Item access check accepting blocked ancestor folders, letting a subfolder grant read the parent folder passwords. | 3.2.2.4  |
| _pending_      | [GHSA-q47m-rvr6-jqw7](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-q47m-rvr6-jqw7) | Folder copy writing into inaccessible folders and copying restricted items; API item move ignoring no-delete.     | 3.2.2.5  |
| _pending_      | [GHSA-vxv5-cr34-5q7g](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-vxv5-cr34-5q7g) | Item edit form checking move rights on the destination folder instead of the item's source folder.                | 3.2.2.5  |
| _pending_      | [GHSA-6rq2-hf9c-cxh2](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6rq2-hf9c-cxh2) | Personal-item key reset trusting a client-supplied user id, letting any user wipe another user's item keys.       | 3.2.2.6  |
| _pending_      | [GHSA-chpj-3vff-555v](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-chpj-3vff-555v) | Secure Send link creation checking only sharekey possession, exposing the password of any shared item.            | 3.2.2.6  |
| _pending_      | [GHSA-ghj3-wppx-w8j3](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-ghj3-wppx-w8j3) | `delete_item` also deleting any item matching a client-supplied key, without checking rights on it.               | 3.2.2.6  |
| _pending_      | [GHSA-6mg2-rh62-rr3g](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6mg2-rh62-rr3g) | MFA required by role skipped for users who hold that role through an AD group mapping.                            | 3.2.2.7  |
| _pending_      | [GHSA-fv78-jwjv-pj25](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-fv78-jwjv-pj25) | Private key backup recoverable from a database dump alone, without the instance secret file.                      | 3.2.2.7  |
| _pending_      | [GHSA-4462-cjq3-pcxv](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-4462-cjq3-pcxv) | Password change handler storing the submitted current password in plain text in `users.last_pw`.                  | 3.2.3.0  |
| _pending_      | [GHSA-j3ph-4847-695h](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-j3ph-4847-695h) | Managers able to grant any role access to any folder, and to edit, delete or AD-map any role.                     | 3.2.3.0  |
| _pending_      | [GHSA-8xp7-fh3p-5pcr](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-8xp7-fh3p-5pcr) | Unauthenticated remote code execution through a re-runnable installer.                                            | 3.2.3.1  |
| _pending_      | [GHSA-988j-pf6f-2m2r](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-988j-pf6f-2m2r) | Unauthenticated remote code execution through a pre-authentication access-control bypass.                         | 3.2.3.1  |
| _pending_      | [GHSA-pxjv-6qgf-xhcg](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-pxjv-6qgf-xhcg) | Fresh installation of 3.2.3.1 failing at the database step, the installer allowlist rejecting 35 tables.          | 3.2.3.2  |
| _pending_      | [GHSA-r6r4-5mr3-rppm](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-r6r4-5mr3-rppm) | Read-only users able to delete the attachments of items in the folders they can read.                             | 3.2.3.3  |
| _pending_      | [GHSA-6x8j-28p6-mmfm](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6x8j-28p6-mmfm) | Installer step endpoints accepting a pre-install session after setup, allowing `settings.php` to be rewritten.    | 3.2.4.0  |
| _pending_      | [GHSA-75qw-h7p8-ppr3](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-75qw-h7p8-ppr3) | Item history and TOTP code ignoring the per-item restriction, exposing previous passwords and the one-time code.  | 3.2.4.1  |
| _pending_      | [GHSA-jxj9-mcx4-h34j](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-jxj9-mcx4-h34j) | Image preview handler letting any authenticated user read the attachments of every shared item.                   | 3.2.4.1  |
| _pending_      | [GHSA-h66m-8w9q-86r2](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-h66m-8w9q-86r2) | Role-based item restrictions bypassed by the item details request and the exports.                                | 3.2.4.1  |
| _pending_      | [GHSA-jgmv-3gr2-fjpw](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-jgmv-3gr2-fjpw) | Item creation writing its role restriction onto a client-supplied item id, restricting any existing item.         | 3.2.4.1  |
| _pending_      | [GHSA-p84q-3h9h-qvh6](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-p84q-3h9h-qvh6) | Password change and password recovery not ending the sessions opened before them.                                 | 3.2.4.1  |
| _pending_      | [GHSA-2vf9-2qw7-8hmr](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-2vf9-2qw7-8hmr) | Key generation replacing the caller's own password without the current one, and returning the new password.       | 3.2.4.1  |
| _pending_      | [GHSA-vrhq-38vx-9vjp](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-vrhq-38vx-9vjp) | Managers and HR managers able to grant any shared folder to an account they create or manage, and read its items. | 3.2.4.2  |
| _pending_      | [GHSA-7wvw-wxqx-v364](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-7wvw-wxqx-v364) | Administration actions skipping the session-key check, exposing them to same-site forged requests.                | 3.2.4.2  |
| _pending_      | [GHSA-5cwc-6hfp-2mr7](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-5cwc-6hfp-2mr7) | Users administration list gated on the Items page right, letting any user list the accounts their roles manage.   | 3.2.4.2  |
| _pending_      | [GHSA-28mq-vx4v-72h8](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-28mq-vx4v-72h8) | Folder-rights view of the Users page letting a manager read the folder rights of accounts they do not administer. | 3.2.4.2  |
| _pending_      | [GHSA-57ww-wx2c-hx7x](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-57ww-wx2c-hx7x) | Rights propagation letting a manager or HR account grant the administrator-only root-folder creation right.       | 3.2.4.2  |
| _pending_      | [GHSA-5mff-6g7v-9v6v](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-5mff-6g7v-9v6v) | Items folder list returning the title and path of any folder id, including folders the caller cannot access.      | 3.2.4.2  |
| _pending_      | [GHSA-9f44-82r9-8878](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9f44-82r9-8878) | SSO users named `Admin`, `tp`, `otv` or `api` signed in to the administrator or an internal account.              | 3.2.4.3  |
| _pending_      | [GHSA-rwmr-96mp-w36x](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-rwmr-96mp-w36x) | SSO sign-in taking over the local or LDAP account holding the same login, its private key included.               | 3.2.4.3  |
| _pending_      | [GHSA-grv6-m9pj-4cf2](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-grv6-m9pj-4cf2) | OAuth2 self-registration group list never enforced, letting every provider user create an account.                | 3.2.4.3  |
| _pending_      | [GHSA-32hp-p55x-wr8v](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-32hp-p55x-wr8v) | Read-only folder role not preventing a user from renaming a shared folder and changing its settings.              | 3.2.4.3  |
| _pending_      | [GHSA-6q46-mfmg-f8ph](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6q46-mfmg-f8ph) | Network whitelist and blacklist bypassed by login and AJAX requests and by a forged `X-Forwarded-For` header.     | 3.2.4.4  |
| _pending_      | [GHSA-xp38-wccv-8v49](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-xp38-wccv-8v49) | Change proposals overwriting the encryption keys of an unrelated item, making its password unrecoverable.         | 3.2.4.5  |
| _pending_      | [GHSA-4hrh-wjp5-wrph](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-4hrh-wjp5-wrph) | Manual history entries accepted from users without edit rights on the item, forging its audit history.            | 3.2.4.5  |
| _pending_      | [GHSA-ccc7-vc5r-qp79](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-ccc7-vc5r-qp79) | Automatic password update frequency of any item changeable by any signed-in user, without item rights.            | 3.2.4.5  |
| _pending_      | [GHSA-6qg7-w2p8-7rw4](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6qg7-w2p8-7rw4) | Share-by-email action ignoring per-item restrictions, sending a restricted item's label, path and link.           | 3.2.4.5  |
| _pending_      | [GHSA-9375-g3m3-9jvg](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9375-g3m3-9jvg) | Change notifications ignoring per-item restrictions, emailing restricted item changes to excluded members.        | 3.2.4.5  |
| _pending_      | [GHSA-4jq3-w38q-6wrq](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-4jq3-w38q-6wrq) | Recycle bin letting managers and HR managers permanently delete any live item and act on every recycled element.  | 3.2.4.6  |
| _pending_      | [GHSA-c2rh-qwj7-9m7j](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-c2rh-qwj7-9m7j) | Folder move and copy placing a folder at the root for accounts without the root-folder right.                     | 3.2.4.6  |
| _pending_      | [GHSA-hwm8-qrw4-3q9w](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-hwm8-qrw4-3q9w) | Upgrade migration scripts and a recovery diagnostic answering unauthenticated requests through `public/install`.  | 3.2.4.7  |
| _pending_      | [GHSA-9r39-r99w-3494](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9r39-r99w-3494) | Quick search and folder listing sending the login, URL, email and description of restricted items.                | 3.2.4.7  |
| _pending_      | [GHSA-4gx4-crgv-x5q8](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-4gx4-crgv-x5q8) | Key migration progress request reading other users' background tasks and sharekey counts.                         | 3.2.4.7  |
| _pending_      | [GHSA-g5pv-mpf4-9855](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-g5pv-mpf4-9855) | Items-to-treat request returning the sharekey count of any user.                                                  | 3.2.4.7  |
| _pending_      | [GHSA-qqcv-qjgf-j483](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-qqcv-qjgf-j483) | Attachment upload token used as a session attribute name, letting any user become administrator.                  | 3.2.5.0  |
| _pending_      | [GHSA-5qwm-6wv4-742v](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-5qwm-6wv4-742v) | LAPR ignoring item restrictions, letting an operator send a restricted item's password to their own host.         | 3.2.5.0  |
| _pending_      | [GHSA-6cjc-vq4r-59x9](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-6cjc-vq4r-59x9) | Authenticated SQL injection through the folder id list of the Items page.                                         | 3.2.5.0  |
| _pending_      | [GHSA-4hpx-r6m9-fpq3](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-4hpx-r6m9-fpq3) | Items page returning the subfolder titles of folders the user cannot access.                                      | 3.2.5.0  |
| _pending_      | [GHSA-xwqw-84jc-7mvr](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-xwqw-84jc-7mvr) | Data classification readable and changeable despite item restrictions and "no edit" folder rights.                | 3.2.5.0  |
| _pending_      | [GHSA-28mw-m2v3-q64v](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-28mw-m2v3-q64v) | Knowledge base articles listing the labels of restricted items to excluded users.                                 | 3.2.5.0  |
| _pending_      | [GHSA-pwcw-pj5m-g5wj](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-pwcw-pj5m-g5wj) | Real-time events sending the labels of restricted items to excluded users.                                        | 3.2.5.0  |
| _pending_      | [GHSA-q8c5-7v66-2cwp](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-q8c5-7v66-2cwp) | REST API letting an administrator read, change and delete shared items, one-time codes included.                  | 3.2.5.1  |
| _pending_      | [GHSA-xxvx-c753-328h](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-xxvx-c753-328h) | Unfinished CSV and third-party imports leaving clear-text passwords in the database and its backups.              | 3.2.5.1  |
| _pending_      | [GHSA-4pg8-h3wr-vqp3](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-4pg8-h3wr-vqp3) | Real-time copy event sending the identifier of the source item to users who cannot access it.                     | 3.2.5.1  |
| _pending_      | [GHSA-3j5x-crmx-2xrq](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-3j5x-crmx-2xrq) | Administrators able to run system commands through the schedule of a maintenance task.                           | 3.2.5.2  |
| _pending_      | [GHSA-7q4p-48h8-c6wc](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-7q4p-48h8-c6wc) | Takeover by a manager of an account outside their scope, administrators included.                                | 3.2.5.2  |
| _pending_      | [GHSA-jgjc-6wf6-9g9x](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-jgjc-6wf6-9g9x) | Stored XSS in the users list through the address saved at sign-in.                                               | 3.2.5.2  |
| _pending_      | [GHSA-q2fx-pxj8-7f89](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-q2fx-pxj8-7f89) | REST API letting read-only accounts change and delete shared items.                                              | 3.2.5.2  |
| _pending_      | [GHSA-7gv3-cfr8-qh3v](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-7gv3-cfr8-qh3v) | Unfinished PDF exports leaving clear-text passwords in the database.                                             | 3.2.5.2  |
| _pending_      | [GHSA-m8rh-x95w-9jhv](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-m8rh-x95w-9jhv) | Read-only accounts able to change, create, copy and delete shared folders in the web interface.                  | 3.2.5.2  |
| _pending_      | [GHSA-rrpm-v24w-5p4x](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-rrpm-v24w-5p4x) | REST API root folder creation right giving access to folders the user cannot open.                               | 3.2.5.2  |
| _pending_      | [GHSA-qw74-x3jf-j5mc](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-qw74-x3jf-j5mc) | Upgrade wizard writing a full database dump at the request of a visitor who is not signed in.                    | 3.2.5.3  |
| _pending_      | [GHSA-445p-4v47-v849](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-445p-4v47-v849) | Managers able to give, themselves included, more rights on a folder than they have.                              | 3.2.5.3  |
| _pending_      | [GHSA-9hj5-7vx6-4m56](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9hj5-7vx6-4m56) | PHP code execution by an administrator through the site address of the upgrade wizard.                           | 3.2.5.3  |
| _pending_      | [GHSA-hrj3-rj88-gj4j](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-hrj3-rj88-gj4j) | Personal items of a new user readable by a user who prepared a folder named after their id.                      | 3.2.5.3  |
| _pending_      | [GHSA-q9x2-77gv-3g46](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-q9x2-77gv-3g46) | TOTP secret of a restricted item sent to managers excluded from it.                                              | 3.2.5.3  |
| _pending_      | [GHSA-7hc5-xh2q-r92j](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-7hc5-xh2q-r92j) | Custom fields limited to roles readable and writable by users without these roles.                               | 3.2.5.3  |
| _pending_      | [GHSA-32gx-r42w-f3ww](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-32gx-r42w-f3ww) | Folder deletion erasing subfolders the user cannot access.                                                       | 3.2.5.3  |
| _pending_      | [GHSA-3c3p-85xh-499x](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-3c3p-85xh-499x) | Shared folders renamed by users without the folder management right.                                             | 3.2.5.3  |
| _pending_      | [GHSA-fg3p-572q-w2j3](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-fg3p-572q-w2j3) | REST API returning the TOTP code of an item in the recycle bin.                                                  | 3.2.5.3  |
| _pending_      | [GHSA-5hwp-qw6c-87rw](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-5hwp-qw6c-87rw) | Read-only accounts able to write, change, comment and delete knowledge base articles.                            | 3.2.5.4  |
| _pending_      | [GHSA-9m78-w4xr-qh5p](https://github.com/nilsteampassnet/TeamPass/security/advisories/GHSA-9m78-w4xr-qh5p) | CSV export of items letting a spreadsheet run the text of an item as a formula.                                  | 3.2.5.4  |
