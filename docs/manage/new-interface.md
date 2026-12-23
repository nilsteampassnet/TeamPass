<!-- docs/manage/new-interface.md -->

## Overview

The interface of TeamPass is being replaced one page at a time. Each new page has its own setting, **off by default**, and the classic page stays available next to it.

| Page | Setting (**Settings → Options**) |
|------|-------------|
| Login page | **New login page** |

The new login page offers the same sign-in methods as the classic one: password, LDAP, OAuth2, passkeys, authenticator app, YubiKey and Duo Security. Your **Custom logo**, **Custom login background** and **Custom login text** are used by both.

When the web server provides the credentials (**Automatic login using http header credentials**), the classic page is used.

---

## Going back to the classic page

An unusable login page must never lock you out:

- **For one browser**, open `https://teampass.example.com/index.php?ui=classic`. No sign-in is needed. The classic page is kept until the browser session ends; `index.php?ui=new` brings the new page back.
- **For everyone, from the interface**, turn the setting off in **Settings → Options**.
- **For everyone, from the server**, add this line to `app/config/settings.php`:

```php
define('TEAMPASS_CLASSIC_UI', true);
```

TeamPass also falls back by itself: the classic page is served when the files of the new one are missing from `public/dist/`, and a link to it appears when the new page does not start in the browser.

---

## For contributors

The sources are in `frontend/` (Vue, Nuxt UI, Tailwind CSS). The result of the build is committed in `public/dist/`, so an installation never needs Node.js, and the browser loads nothing from outside the instance.

After any change in `frontend/`, with Node.js 22.12 or later:

```bash
cd frontend
npm ci
npm run build
```

Commit `public/dist/` with the sources: the **New interface build** check fails when they do not match. The licences of the bundled software are listed in `public/dist/THIRD-PARTY.txt`, written by the build.
