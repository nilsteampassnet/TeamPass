<!-- docs/manage/new-interface.md -->

## Overview

TeamPass has a new design. It is the display by default, and the former one stays available next to it.

| Who | How to choose |
|-----|---------------|
| Everyone, on the login page | Use the button under the form. The browser remembers your choice for up to a year. If your account uses a different design, it replaces that choice on the first page after sign-in. |
| A user | **New design**, in the menu of the account, on the new pages and on the former ones |
| An administrator | The button at the top of the pages, or **New design** in the menu of the account |

The choice of a user or of an administrator is kept with the account, and found again on another computer. It also becomes the one of the login page in this browser.

**New design for the users**, in **Settings → Options → System settings & maintenance**, **New design** block, is **on by default**. Turned off, the users and the login page have the former design, and the choice is no longer offered to them. Administrators keep their own choice.

These pages exist in the new design: login, passwords, profile, search, favourites, knowledge base, security posture, renewal, export, import, and the home of the administrators. The others stay the former ones, whatever the choice.

**Ask for opinions on the new pages**, in the same block, is on by default. It has an effect only on the new pages: see [Giving an opinion](#giving-an-opinion).

The new login page offers the same sign-in methods as the classic one: password, LDAP, OAuth2, passkeys, authenticator app, YubiKey and Duo Security. Your **Custom logo**, **Custom login background** and **Custom login text** are used by both.

When the web server provides the credentials (**Automatic login using http header credentials**), the classic page is used.

### Going from a page to another

At the top of every new page, the name of the page and its grid icon open the **panorama**: a tile for each page the user can open, in the new or the classic interface. The logo goes straight to the passwords.

- The tiles show the last opened items and the favourites, with a button to copy their password, the passwords to renew now and within 14 days, the security score, and the last modified article. Copying a password is written in the log of the item, as on its own page.
- The search field finds a page by its name, and an item by its name, login, address, tag or folder. `Enter` opens the first result.
- **New item**, **Send a secret** and **Generate a password** are offered when the user has the right to use them. The generated password goes straight to the clipboard.
- `Alt+P` opens and closes the panorama, and `Escape` closes it. Each user can choose another shortcut (see below).
- The circle next to the name of the page is the security score: a full green circle at 100, a red one at 0. The number after it is the number of passwords to renew now. Both are refreshed when the panorama is opened, and at least every ten minutes when changing page.

Administrators have no access to the items: their profile page has no panorama.

### Shortcuts

| Keys | Action |
|------|--------|
| `Ctrl+F` | Goes to the search field of the page. Pressed again from this field, or on a page without one, it is the search of the browser |
| `Ctrl+K` | Opens the [command palette](../features/command-palette.md), which searches the items, the folders, the articles of the knowledge base and the pages from anywhere. When the administrator has not enabled it, the panorama opens instead |
| `Alt+P` | Opens and closes the panorama |

On a Mac, `⌘` replaces `Ctrl`. The shortcut of the panorama is changed in **My profile → Settings → Keyboard shortcuts**: `Alt` with a letter or a digit, with or without `Shift`, or a function key from `F2` to `F10` except `F5`. The choice is kept by the browser. While a window is open, these shortcuts wait until it is closed.

### Appearance

**Appearance**, in the account menu, lets each user choose:

- a light or a dark display, or the one of the system;
- the main colour: the blue of TeamPass, black and white, or one of 17 others;
- the shade of the greys, and how round the corners are.

The choice is applied at once and kept by the browser, for all the new pages, the login page included. The classic pages only share the light or dark display.

### While a page is loading

The outline of what is coming is drawn in its place: folders, items, forms, articles, tiles of the panorama. Nothing moves when the answer arrives. An answer that comes at once shows no outline, and the browsers set to reduce motion show it without animation.

### Setup guide

**Setup guide**, in the account menu, lists the first things to do: create a folder, add a password, send a secret, import passwords, set up the browser extension. Each step has a button that opens the right place, except **Send a secret securely** when the notes are not allowed: a secret is then sent from an item.

- Only the steps the user can follow are listed. The folder step is for the managers. The extension step needs the API and the right to set the extension up.
- It opens by itself once, on the passwords page, at the first sign-in of a user.
- Administrators have no setup guide.

### Giving an opinion

On a wide screen, a tab on the edge of the new pages asks what the user thinks of the page. On every screen, **Your opinion** in the account menu does the same. The answer opens a form of the TeamPass project, on Google Forms, in a new tab.

- The address of the form holds the opinion, the name of the page (for example `items`) and the version of TeamPass. It never holds the address of the instance, the account, a folder or an item.
- TeamPass itself sends nothing. The answers are recorded only when the user sends the form.
- Each user can hide the tab. The browser remembers it.
- **Ask for opinions on the new pages**, in the settings, removes the tab and the entry of the menu for everyone.

### Passwords page

The new passwords page consults, creates and modifies items: folders, list, search, and the opened item with its password, one-time code, custom fields, attachments, previous passwords and history. The **…** menu of an opened item moves, copies, shares and deletes it. The **…** menu of a folder creates a subfolder, edits, copies and deletes the folder, and selects several items to move or delete them together. Access rights, logs and encryption are those of the classic page, because the same server handlers answer both.

- A click on a folder shows its items and unfolds it. A click on the folder already shown changes nothing, and the arrow at the end of the line folds or unfolds it without opening it.
- The filter above the folders keeps those whose name holds every word typed, with or without its accents, under the folders that lead to them. `Esc` clears it, and the list then goes to the folder in use.
- The path above the list of items, and the one of an opened item, open the parent folders. The arrow next to the name of the folder goes one level up.
- The **…** button that appears over a folder of the tree creates a subfolder in it, modifies, copies or deletes it, according to the rights of the user. A right click does the same, as does a long press on a touch screen.
- The top of the list has the colour of the folder. Each item has a coloured icon, a bar for the strength of its password, and a button to copy the password when **Enable copy password icon on item list** is enabled. The colour of an item is given by TeamPass and means nothing.
- While no item is opened, the page shows the folder at a glance, next to the list or under it on a narrow screen: its health, the passwords to renew now or within 14 days, the favourites already listed, and the last changes.
    - The health goes from 0 to 100 and is calculated as the security score, for the items of this folder only. It is shown when the security posture page is enabled, and the reused passwords are those found by its last analysis.
    - The changes are those of the history of the items: created, modified, moved, copied or restored. Who has read or copied a password is not shown.
    - Only the items the user can open are counted and named.
- On a wide screen, the edge of the folders and the edge of the list can be dragged, or moved with the arrow keys, to change their width. The browser remembers each of them, and a double-click brings the usual width back.
- A folder can have a colour, chosen next to its icon when it is created or edited. Like the icon, everyone sees it. The classic pages do not show it, and keep it when they modify the folder.
- While an item is being modified, nobody else can modify it, on either page. The lock is released when the form is closed.
- The description has the same buttons as the articles of the knowledge base: undo and redo, titles, lists, quote, block of code, bold, italic, underline, strikethrough, code in the text, link, image and alignment. The text of another site is pasted without its formatting.
- An image inserted in a description, chosen, pasted or dropped, is reduced to fit in it: a description holds 64 KB, images included. Add larger images as attachments.
- The tags of an item are chosen among those of the items the user can read, listed while typing, or typed as new ones. `Enter`, a space or a comma adds the typed tag. A tag holds 30 characters at most, in lower case.
- `Ctrl+S` saves. Leaving a form with unsaved changes asks for a confirmation.
- An item is shared in three ways: a copied link or an e-mail, both for someone who has an account and access to the folder, or a Secure Send for anyone, with the limits set by the administrator. The Secure Send window also lists the active links of the user, to revoke them.
- The actions on folders follow the rights of the classic page: only the possible ones are offered. A folder stays in the shared folders or in the personal ones when it is moved. Copying a folder copies the label, the description, the login, the password and the address of its items, as on the classic page.
- When several items are moved or deleted, those the user is not allowed to change stay where they are, and a message tells how many.
- With a mouse, an item can be dragged from the list to a folder, in the tree or above the list. A closed folder opens when the item is held over it. The move is immediate, except when it changes the renewal of the password or when the item enters or leaves a personal folder: a window then asks for a confirmation. **Disable item drag and drop**, in the settings, applies to the new page too.
- An item linked to a server by LAPR is marked in the list and once opened. The users who manage LAPR also see the server, the policy and the next change of the password, and can change it at once with **Rotate now**, under the same conditions as on the classic page.
- When the templates are enabled, the form can use a category of custom fields as the template of the item, as on the classic page: once the item is opened, its fields take the place of the login, the password and the web address.
- The options of the password generator are those of the classic page: kinds of characters, length, and for a passphrase the number of words, the separator and the capitals. What the folder requires is turned on and cannot be removed. The last choices are remembered in the browser, for both pages. Changing an option only replaces a password that has just been generated.
- **Insert in History** adds an entry to the history of an item, when the administrator allows it and the user can modify the item. The date and the time are those typed.
- **Email me the changes**, in the **…** menu of an item, sends an e-mail to the user when someone else changes it, as **Notify** does on the classic page.
- An attached image can be looked at without downloading it, and a passkey can be deleted by the users who can modify the item.
- When the check for leaked passwords is enabled, opening an item asks for a new check if the last result is older than the interval of the settings.
- The **Server** action of the classic page (**Enable server password change**) is not taken over: **LAPR** changes the passwords on the servers.
- The articles of the knowledge base linked to an item are listed under **About**. The link is made from the article.
- The notifications and the quick access (recent, most used and favourite items) are those of the classic page, with the same settings. The notifications are read again every two minutes.
- With the WebSocket server enabled, the page shows live who is reading or modifying an item, and reads again the folders, the list and the opened item when someone else changes them. A form being filled in is never replaced: a message tells that the item has changed. When the connection is lost, an icon appears in the header.
- **Send a secret**, above the folders, sends a note, a password or a file by Secure Send without creating an item, when the administrator allows the notes.
- **Payment cards**, above the folders too, opens the cards of the user, under the same conditions as on the classic page: HTTPS, personal folder and registered passkey. The recovery code and the cards are the same on both pages. The vault locks after two minutes, or as soon as the panel is closed.
- When the browser extension is installed but not set up, the page offers to do it once per browser session, or does it by itself on the managed computers, as the classic pages do.
- Administrators have their own [control centre](#control-centre-of-the-administrators). An account with an action left to do (keys to generate, expired password, items to migrate) and an account that loads its folders level by level (**sequential** in the profile) keep the classic page.

Each user can choose with **New design**, in the menu of the account, on both pages. When the new page opens the classic one for a single action, **Use the new page** at its top leads back.

### Profile page

The new profile page is served to everyone, administrators included. It shows the account, its roles, its activity counters and its last 40 actions, and changes:

- the name, the email address and the picture, the language and the time zone. What the administrator does not let the users change (**Users can no longer edit their profile**, and the same settings for the language and the time zone) is not offered;
- the password, for the accounts whose password is kept by TeamPass. The session goes on, and the open API connections are closed;
- the sign-in passkeys: add, rename and delete them, and let one sign in without the password. TeamPass asks for the password first;
- the browser extension: its set-up in one click, or with a file when it does not answer, and the tokens given to it;
- the external devices: pair one with a QR code, and revoke it;
- under **Help and advanced**, the API key, the open API connections and the check of the personal items. The API key is hidden until it is asked for, and replacing it asks for a confirmation.

**Show item details in page split view mode** is not offered: it only applies to the classic passwords page, and the choice made there is kept.

Each section is shown under the same conditions as on the classic page, and the same server handlers answer both.

The going back works as for the passwords page. An account with an action left to do keeps the classic page.

### Search page

The new search page finds the items and the folders the user can open, with the same rules as the classic one: the same server handler answers both.

- The results come while the user is typing, from 2 characters, or as soon as a filter is chosen. They are sorted by label, login, folder, tag or web address, and read 50 at a time.
- The filters are those of the classic page: folder, tags, shared or personal items, favourites, recent items, custom fields, attachments, dates, and the classification, the security and the rotation when these features are enabled. The ones in use are listed above the results, to be removed one by one. The last day of a period is included.
- An opened result shows its login, its password, its web address, its tags and its description. **Open the item** leads to the item itself, with everything else. Showing or copying a password is written in the log of the item.
- Several items can be moved or deleted together when the administrator allows it (**Allow user to perform massive move and delete operations**).
- The last search is found again after a visit to an item. It is forgotten when the tab is closed.
- Administrators, who do not have access to the items, and the accounts that keep the classic passwords page, keep the classic search page too.

The going back works as for the passwords page.

### Favourites page

The new favourites page lists the items the user has starred, when the favourites are enabled (**Enable favourites**). The same server handler as the classic page answers it.

- The favourites are shown as cards or as a list, sorted by date added, name, folder or last use, and can be grouped by folder. These choices are remembered in the browser, for both pages.
- The filter at the top looks for every word, with or without its accents, in the name, the login, the web address, the description, the folder and the tags.
- Each favourite copies its password and its login, shows its password, and opens its web address. Its name leads to the item. Showing or copying a password is written in the log of the item. One password is shown at a time, and hidden again after the delay of the settings.
- The star removes a favourite, and **Undo** puts it back for a few seconds.
- When some items were deleted, or can no longer be read, a message tells how many. **Details** lists them, to remove them one by one, and **Clean up** removes them all.

The accounts that keep the classic passwords page keep the classic favourites page too. Administrators have no favourites. The going back works as for the passwords page.

### Knowledge base page

The new knowledge base page lists, shows and edits the articles, when the [knowledge base](../features/knowledge-base.md) is enabled (`enable_kb`). The same server handler as the classic page answers it: who can modify or delete an article does not change.

- The list is filtered by category, and sorted by name or by last modification. The search looks for every word, with or without its accents, in the whole text of the articles, their name, their category and their author.
- An article has its own address, `index.php?page=kb&id=12`, on both pages. The links and the notifications already sent keep working.
- The editor offers titles, quotes, code, lists, links, images, alignment and tables, undo and redo, with the buttons to add or delete a row or a column. Pasted Markdown is formatted, and **Keep plain text** undoes it. **Markdown** shows the whole article as Markdown, to modify it there.
- An image inserted in the text is reduced to the size set for the uploaded images, or to 1200 × 900.
- The files are chosen at any time and sent when the article is saved. A refused file does not stop the others: the article is saved, and the file stays in the form with the reason. Deleting a file is immediate, after a confirmation.
- While an article is being modified, nobody else can modify it, on either page. Leaving the editor with unsaved changes asks for a confirmation.
- When the WebSocket server is enabled, the page shows who reads and who modifies an article, and the changes of the others appear by themselves.

The accounts that keep the classic passwords page keep the classic knowledge base page too. Administrators have no access to the articles, as on the classic page. The going back works as for the passwords page.

### Security posture page

The new [security posture](../features/security-posture.md) page shows the score, runs the scan and lists the passwords to fix, when the security posture dashboard is enabled (`security_dashboard_enabled`). The same server handler as the classic page answers it: the score, the issues and the scan are the same on both.

- The issues that lower the score come first, then the ones shown for information. A click on an indicator, or on one of the three things to fix, filters the list.
- The search, the folder, the issue and the order last as long as the tab, for the way back from an item. Both pages share them.
- **Fix the most urgent** and the pencil of a line open the form of the item, on the new passwords page too. They are offered under the same conditions as on the classic page.
- **Also check Have I Been Pwned** is only offered when the breach detection is enabled.

The score badge and the banner of the classic pages are not shown on the pages of the new interface yet. The accounts that keep the classic passwords page keep the classic security posture page too, and administrators have none, as before. The going back works as for the passwords page.

### Renewal page

The new [renewal](../features/renewal.md) page lists the items whose password must be changed, with their folder and their deadline. The same server handler as the classic page answers it, so both show the same items.

- The nearest deadlines come first. The list can also be sorted by the furthest deadline, by name or by folder, searched, and limited to the deadlines up to a date.
- A passed deadline and a deadline that comes soon are marked with a word and a colour.
- A line opens its item.

### Export page

The new [export](../features/export.md) page makes the same CSV, XML, HTML and PDF files as the classic page, under the same conditions: export enabled, and a role allowed to export.

- Ticking a folder ticks its subfolders. Each one can then be unticked. The search narrows the list, and **Select all** acts on the folders on display.
- The page says that the CSV and XML files are readable by anyone, and asks for a password for the HTML and PDF ones.
- A selection without any item gives a message instead of an empty file.

### Import page

The new [import](../features/import.md) page accepts the same files as the classic page: CSV, KeePass, Bitwarden, LastPass, 1Password and KeePassXC, when the import is enabled.

- The file is chosen or dropped on the page, then read: the number of items and folders is shown before anything is created.
- Only the folders where the account can write are offered as destination. An account that cannot create folders is told that all the items go into the chosen one.
- The page must stay open during the import. When the connection is lost, **Continue the import** goes on from the last item created, without creating any twice.
- The follow-up of the last imports is under the form.

For these three pages too, the accounts that keep the classic passwords page keep the classic page, and the going back works as for the passwords page.

### Linux servers page

For the users who manage [LAPR](../features/lapr.md), one page takes the place of the three classic ones (endpoints, accounts, policies). The same handlers answer it, under the same conditions.

- Each server says in one line what matters: its next change of password, or what stops it. The ones that need somebody come first, and **To look at** keeps only those. Open a server to see its accounts, then an account to see its policy, its item and its history.
- Adding a server starts with a test of the connection. When it fails, the page gives the commands to run on the server.
- When a server presents another key than the known one, nothing is sent to it and its passwords stop changing. The page shows both keys, and accepts the new one once you have checked with the person in charge of that server. These fingerprints are specific to TeamPass: they do not compare with those of `ssh-keygen`.
- A server just deleted can be restored from the message that says so. Its accounts have to be added again.

### Access reviews of the managers

A manager reviews the accesses to their own folders, one question a line, like the administrators. Beside each question stand the number of people who have the role, and how many of them opened something there in 90 days: numbers only, never a name. In a folder that the manager can only read, the access can be kept, but only an administrator can remove it.

### Rights and folders of the managers

**Rights and folders** gives a manager one page for the two classic ones, the same as the administrators', for the roles they may give and the folders they open. Painting the rights tells who gains or loses an access in their team, and how many accounts hold the roles touched, team or not. When somebody of the team holds roles the manager may not give, those roles count in what the page tells, without being named.

- A folder the manager can only read is shown, but neither the folder nor its rights can be changed.
- A new folder takes the rights of the folder that holds it when the administrator chose so. Otherwise the manager chooses what their roles can do in it.
- Creating a folder at the root asks for the right to do so. Protecting a folder from deletion, letting a role create folders at the root, and the rule that decides between several roles stay with the administrators.
- When a subfolder is not open to the manager, or only for reading, nothing is deleted and the page says why.

A read-only account sees the page, and changes nothing.

### Trash of the managers

A manager finds in **Trash** the items and folders deleted from their own folders, with the same tools as the administrators: period, search, putting back in place, erasing for good. The deleted articles of the knowledge base stay with the administrators. When a folder holds something its manager does not see, it is not erased, and the page says so: only an administrator can erase it. A read-only account sees the list, and changes nothing.

### Alert of a sign-in from a new browser

A user is told when their account is opened from a browser it was never opened from: an email, a notification in the bell, and a line `new_device_login` in the connections log. The email gives the date, the browser, the system and the IP address, and holds no link.

- A browser is recognised by a cookie, `teampass_device`, kept for 180 days and renewed at each sign-in. TeamPass stores a fingerprint of it, never its value, and the cookie gives no right by itself.
- A private window, or a browser whose cookies were cleared, counts as a new browser.
- The first browser of an account is recorded without an alert. So is the first sign-in of each user after the upgrade that brings this feature.
- A browser not seen for 180 days is forgotten, and an account keeps 20 browsers at most (200 for a [shared account](#shared-accounts)).
- Sign-ins through the API and the browser extension do not alert.
- An account without an email address only gets the notification.

The switch is **Alert a person when their account is opened from a new browser**, in the control centre of the administrators, with the sign-in rules and with the emails. It is on by default. The text of the email can be changed in the email templates (*Sign-in from a new browser*).

### Shared accounts

TeamPass signs a person out when somebody else signs in with the same account. A **shared account** is the exception: several people are signed in with it at the same time, each in their own session. It is meant for a team that shares a generic directory account and cannot be given personal ones.

> Prefer one account per person whenever you can: it keeps a personal history, a personal second factor, and an account you can close when that person leaves. With *Local and LDAP users* enabled, people without a directory account can get a local TeamPass account with the same role.

Two things are needed, both decided by an administrator in the control centre:

1. The rule **Let several people be signed in at once with the accounts designated for it**, with the sign-in rules. It is off by default.
2. The switch **Shared account** in the record of the account, under *Sign-in*.

An account can be shared only if it is **read-only**, and never if it belongs to an administrator, a manager or somebody who runs the Linux accounts. An account that stops meeting these conditions falls back to one person at a time, and whoever was signed in is signed out.

What changes for a shared account:

- Signing out, or a session that expires, ends one session and leaves the others alone. Up to 50 people can be signed in at once.
- The record lists who is **signed in now**, with the address, the browser and the times, and **Sign out** closes one session, with its real-time connection. *Disconnect* and closing or deleting the account still sign everybody out, and so does changing the switch.
- In the *Activity* of the account, each action on an item is signed **From** the address and the browser of the session that made it, for administrators. This tells apart workstations, not people.
- The payment cards and the pairing of a phone are not available.
- The alert of a sign-in from a new browser stays on, and is the main sign that somebody else uses the account: a newcomer no longer signs anybody out. Give the account a mailbox that somebody reads.
- After a person who knew the password leaves, change it in the directory **and** disconnect the account.

**Longest session.** In the same place, every account can be given its own longest session, within the general maximum. It holds when signing in and when extending the session, which can never go beyond that duration counted from now. For a shared account, 10 to 15 minutes works as a presence check: a session left open on a workstation closes by itself.

To look further than the activity page, the sessions are in the table `web_sessions` and the link with the item history in `log_items_web_sessions` (with the prefix of your installation):

```sql
SELECT FROM_UNIXTIME(l.date) AS at, l.action, i.label, s.ip_address, s.user_agent, FROM_UNIXTIME(s.created_at) AS signed_in
FROM teampass_log_items AS l
JOIN teampass_log_items_web_sessions AS ls ON ls.log_increment_id = l.increment_id
JOIN teampass_web_sessions AS s ON s.id = ls.web_session_id
JOIN teampass_items AS i ON i.id = l.id_item
WHERE l.id_user = 42 -- the shared account
ORDER BY l.date DESC;
```

### Content-Security-Policy

The pages of the new design are sent with a Content-Security-Policy: the browser only runs the scripts served by the instance itself, and loads nothing from another site. A script injected in a page, through a stored text for instance, is not run. The policy also covers the installation, upgrade and restoration assistants. The classic pages have none: they are made of inline scripts.

The rule is **Browsers ignore / report / block what the pages of the new design are not meant to load**, in the control centre of the administrators, with the sign-in rules (*Session*):

| Choice | Header sent | What happens |
| --- | --- | --- |
| **ignore** | none | No policy. |
| **report** (default) | `Content-Security-Policy-Report-Only` | Nothing is blocked. What the policy would block is written in the log. |
| **block** | `Content-Security-Policy` | The browser blocks it, and it is written in the log. |

The reports are in the logs, under *Errors*, as lines starting with `CSP`: the directive, what was blocked, the page and the script. Read them for a few days in the **report** mode, then choose **block** when none comes from TeamPass itself. A browser extension that injects content into the pages can produce reports of its own: they name a file that is not one of TeamPass.

- The same report is written once a day, and 60 reports an hour at most for the whole instance: a flood cannot fill the log.
- A report keeps no query string, apart from the name of the page, and never the refused code.
- The browsers post their reports to `csp-report.php`, at the root of the site, without a session. Let this address through a reverse proxy or a WAF that filters the paths.
- The assistants of `public/install/` always block, and report nowhere: nobody would read the log during an installation. If one of them does not start, its link to the former assistant opens the classic page.

The policy is the following, with the address of the WebSocket server when it is enabled:

```
default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:;
font-src 'self'; connect-src 'self' ws://<host> wss://<host>; manifest-src 'self'; form-action 'self';
base-uri 'none'; frame-ancestors 'self'; report-uri /csp-report.php
```

Styles keep `'unsafe-inline'`: the component library writes the sheet of the chosen colours in the page, and the descriptions, articles and e-mails written by users carry style attributes. With nothing allowed outside the instance, such a style cannot send anything away.

If your web server or reverse proxy already adds a `Content-Security-Policy` header to every answer, the browser applies both policies at once, and the stricter one wins on each point. Remove the one of the web server for the pages of TeamPass, or check that it allows what the policy above allows.

### Connections of the managers

**Right now** shows a manager who is connected in their team, and which items of their folders are being edited. A human resources account sees everybody except the administrators and the managers. The page looks again every 30 seconds.

- **Disconnect** closes a session, by the browser and by the API, after a confirmation: what is not saved is lost.
- **Free** lets somebody else modify an item. Its editor stays connected but can no longer save.

The items restricted to others and the personal items are not shown. The classic page follows the same limits, and a manager can no longer disconnect an administrator, a human resources account or another manager.

### Logs of the managers

**Logs** gives a manager the same page as the administrators, with the strip of the days, the search, the filters and the CSV export, for what is theirs to read:

- everything that happened to the items of their folders, whoever did it, except the personal items and the ones restricted to others,
- the sign-ins, the refused sign-ins and the payment cards of their team, with their own,
- what their team did on the accounts, and what was done to the accounts of the team.

The errors, the Secure Sends and the knowledge base stay with the administrators, like the settings and the clean-up of the logs. An export is written in the log. The classic page follows the same limits.

### Control centre of the administrators

The control centre replaces the dashboard the administrators arrive on. The pages of **People**, **Security**, **Server**, **Compliance** and **Customise** are part of it, and it opens the other pages of the administration, which stay the classic ones. Its menu goes by subject, and each line tells how its subject is before it is opened: the indicator the furthest from its goal, and the number of decisions waiting.

| Menu | What it holds |
|------|---------------|
| **Today** | A few sentences on the day, every decision waiting, the most urgent first, and the dial of the 16 indicators |
| **People** | Accounts used, locked, asleep, and new accounts ready |
| **Security** | Second factor, refused sign-ins, weak passwords, forgotten secret links |
| **Server** | Last backup, wait of a task, free space, failed tasks, and the map of the instance |
| **Compliance** | Accesses reviewed, expired passwords, roles able to export, logs kept |
| **Rules on trial** | Other rules replayed on the last 30 days, before they are applied |

**Open here from now on**, at the top of each page, makes it your opening page. It is kept for each administrator.

**The indicators** have a goal each, and a colour: green when it is reached, orange when it can be improved, red when it needs somebody. On the dial, a full petal is a goal reached. Opening an indicator shows its last 30 days, what it counts, and the decision about it.

| Indicator | Goal |
|-----------|------|
| Accounts used in the last 30 days | At least 80% of the accounts |
| Locked accounts, sleeping accounts (90 days), forgotten secret links (not opened after 2 days), failed tasks, expired passwords | None |
| New accounts ready | All those created in the last 7 days have their keys |
| Second factor | 100% of the accounts |
| Refused sign-ins | Fewer than 20 a day |
| Weak passwords | At most 5% of the shared items |
| Last backup | 24 hours at most |
| Wait of a task | 90 seconds at most |
| Free space | At least 20 GB |
| Accesses reviewed | A complete review every year |
| Roles able to export | Only the ones that use it |
| Logs kept | 365 days, or since the installation |

- The past of some indicators is read in the logs. For the others (locked and sleeping accounts, second factor, weak and expired passwords, free space), the background tasks keep one figure a day once the database is upgraded: their curve starts on that day.
- No password is opened to count the weak ones: the strength recorded with each item is used.

**The decisions** come one at a time. Each one tells what it rests on, what would change, and does it in one click, or leads to the page where it is done. A decision put off comes back after 7 days.

- Some decisions come from the state of the instance: maintenance mode, tasks that no longer run, missing backup, modified files, address insisting on the login page, locked accounts.
- Others come from the use of the last 30 days: lifetime of the Secure Send links, time a password stays on screen, export, API, sleeping accounts, second factor. Nothing is deduced from a few events, nor from logs shorter than 14 days.
- Others come from the server: number of tasks in parallel, Redis, AES-256-GCM encryption, WebSocket, syslog.

**Going anywhere**: `Ctrl+K` opens one field that searches the whole administration.

- It finds the pages, the actions, the decisions and the indicators, but also the accounts (name, login, address), the roles, the shared folders, the settings, the item fields, the texts of the emails, the reports and the searches you kept, the scheduled tasks, the blocked or allowed addresses, and the Linux servers.
- A setting is found by its sentence, its name or its technical name, such as `pw_life_duration`. Its value is shown beside it, except for a secret: only whether one is stored is told.
- Choosing a line opens the record, the role, the folder or the text itself. For a setting, the page opens on the right step and the line is outlined for a moment.
- Case and accents do not matter, and several words can be typed in any order. A group shows its 8 best answers, with the total beside its name: one more word narrows it.
- The former names of the pages still work: **LDAP** leads to **Directories**.
- The items themselves are not searched: an administrator has no access to them. Personal folders are left out.

This field is always there for the administrators: it does not depend on the **Command palette** setting.

**Accounts**, in **People**, lists who comes in and with which roles. A person can hold several roles, everywhere a role is chosen.

The page has three views.

- **People** is the list. It is narrowed by what is wrong with an account (locked, asleep, without a role, keys being prepared), by kind, by role, or by a few words. Several people can be changed at once, and **Copy rights** gives them everything somebody else has: what each person loses and receives is shown first.
- **Directory** reads the LDAP or OAuth2 directory and shows only what differs: people without an account, roles behind the groups, accounts closed or missing in the directory, groups without a role. Each difference is settled on its line. The connection itself is set in **Directories**.
- **Trash** holds the accounts thrown away. They can be restored, or deleted for good with their personal folders and their keys. That deletion cannot be undone.

The record of a person has four tabs.

- **Access** tells what the account is, in a sentence whose underlined words can be changed, its roles, and the folders opened or closed for this person only. The list of what all this opens follows each change, and nothing is written before **Apply**. The name, the login and the address are changed with **Edit**.
- **Sign-in** holds the origin of the password, a new password, new keys, the second factor, the passkeys and the API.
- **Activity** is what the person did, on the site and through the API.
- **Departure** lists the shared passwords the person can read, when the leaver rule is on. Those chosen are marked as to be changed, and the account is closed or put in the trash.

Changes of the card, the roles and the state of an account are in the journal, where an administrator can undo them. A new password, new keys, a change of origin and a deletion for good cannot be undone.

Managers have the same page, without the control centre: their own people only, the roles they may give, and neither the directory nor the trash. The server checks this scope for every account and every change.

**Rights and folders**, in **People**, is a grid of the folders and the roles. Choose a right, touch the cells: nothing is applied before **Apply**, and the number of people who gain or lose an access is told first. **Through the eyes of** shows what somebody really gets, all their roles together. The brushes and the names of the roles stay in place while the folders scroll. The cross of a column takes it away without touching the role, **+** brings others, and a column is moved by dragging it, or with the arrows of the keyboard on its handle; the browser remembers the choice. Three dots in a cell say that subfolders have other rights: pointing at the cell lists them, and says whether touching it replaces them. **Compare two roles** puts them side by side and marks the folders they do not open the same way. A new role can start from the rights of another one. Deleting a role tells first how many people lose it, and cannot be undone. The links with the groups of the directory are in **Directories**.

The second tab, **Folders**, lists the shared folders with their items, the strength they ask for and their renewal, narrowed by name, strength and depth. Open one to rename, move, copy or delete it, change its icon and its colour, or let items be weaker than asked. Several folders can be deleted together: the page names everything that goes with them, and the trash keeps it. A folder protected from deletion, or one that holds items linked to LAPR, stops the whole deletion.

**Directories**, in **People**, follows a sign-in through LDAP or OAuth2, step by step: touch a step to see what is set there. **Try a sign-in** makes a real one, and shows the step where it stops. The password typed is not kept. In LDAP, each group of the directory gives one role, and somebody in several groups gets all their roles.

**Sign-in**, in **Security**, shows the front door: where from, password, second factor, session. **See as** tells what a person would live with the rules on the page, even before they are applied.

**Blocks** lists the addresses that insist, the accounts and addresses locked, the block list and the allow list. Blocking an address turns the block list on. Your own address enters the allow list when you turn it on, and a change that would shut you out is refused.

**Life of a password** draws a password from its creation to its renewal, by your rules. **API and extension** has three tabs. **Access** tells who uses their access, who does not and who has none. **Rights** says what each person can do through it, and whether the extension asks them for a PIN; tick several people to change them together. Opening the access of somebody creates their key. These rights never give more than the roles do. **Extension** tells where the licence stands and lets you request the trial, or prepare a link when the server has no access to the Internet. The address of the server can no longer change once the licence is requested, and its key is only created once. The files that install the extension by group policy are there too. **Phones** lists the devices paired with a QR code and removes their access. The rules of each tab are at the bottom of it.

The control centre also asks each directory turned on whether it still accepts TeamPass, once an hour at most, without anybody signing in. One that no longer does (expired secret, refused login, no answer) is marked in the menu, on **Directories** with the reason and a button to check again, on the map of the server, and among the decisions of the day. An OAuth2 provider other than Microsoft Entra ID may refuse to tell: the page then says that only a real sign-in will.

**Server** opens on six pages of its own. **Health** puts each finding beside its repair: damaged passwords, files that differ from the published version, rights, scheduler. It also lists who is connected, by the browser or through the API, and can disconnect them. The passwords being edited are listed with their editor: **Free** lets somebody else modify one without disconnecting anybody, but its editor can no longer save. An editor that gave no sign of life for five minutes holds nothing any more and is not listed. The name of a personal item is not shown. **Repair the keys** takes the place of the former Tools page: the analysis counts the missing encryption keys, says what is repaired here, by whom the rest can be repaired, and what is lost. The repair is the one described in [Tools](tools.md). **Tasks** draws the 24 hours of the server: drag a task to change its hour, or use the arrows of the keyboard. Tasks that start almost together are shown, and **Spread them out** moves them. What was done says whom each task was about: the person an email went to, or the account it worked for. An email that has not left yet is sealed, so its recipient shows only afterwards. **How the tasks run**, on the same page, holds the path of PHP, the size of a batch and the time a run keeps starting tasks. **Backups** puts the last 30 nights side by side, with what going back to one of them would lose. The same page holds the hour, the folder and the retention of the planned backups, the copies sent elsewhere (folder or network share, SFTP, WebDAV, S3), the backups made with a key of your own, and every file: download, note, deletion. A backup signs everybody else out, so the page first says who is connected. Going back is a command to run on the server; nothing is restored from the browser. **Emails** follows the way of an email, tries it for real, and changes the text of each email with what is received beside it. **Linux accounts** names the people in charge of the servers, and sets the rules they work by.

**Compliance** opens on five pages of its own. **Access reviews** asks one question a line: does this role keep this folder? Beside it stand the number of people who have the role, and how many of them opened something there in 90 days. An answer is final, and a right removed goes at once; closed, a review can be exported as an evidence. **Reports** answers eight questions on screen before they leave as a CSV file: who has access to what, what changed, what is late. **Usage** tells what the vault is used for: how many people opened items, and how many items were opened, copied, displayed and created, against the period before. It ranks the roles and the items; the people are named on demand only, and the personal items are counted together, never named. The numbers follow the log of the items: without **Log password item views by users**, only the openings from the API are counted. Items erased for good are left out. **Logs** tells who did what, as far back as the logs go. Somebody who has several roles counts in each of them. **Trash** puts items and folders back in place, one by one or together, or erases them for good. Errors, details of the Secure Sends and the clean-up of the logs stay on the former page of the logs. The other figures of the former statistics stand where they are used: strength of the passwords and known leaks in the report **Is the vault solid?**, senders in the report of the Secure Sends, changes of passwords in **Linux accounts**, seats of the extension in **API and extension**.

These three pages choose a period the same way:

- The shortcuts draw today, 7, 30 or 90 days, a year, or everything. **Dates** takes any two days, and the arrows go to the period before or after.
- A bar stands for an hour, a day, a week, a month or a year, depending on the length of the period. Touch one, or drag over several: the list follows. **Zoom in** draws what is selected in more detail. With the keyboard, the arrows move, `Shift` and the arrows select, `Escape` frees the selection.
- The days are the ones of the server, set by its time zone.

The logs are narrowed by kind of event, person, role, folder (the ones below it included), shared or personal folders, action, and origin (site or API). The errors, the Secure Sends, the payment cards and the knowledge base are offered as soon as the period holds some.

**Clean up** erases exactly the lines the period and the filters keep, once their number is confirmed. Nothing written after the count is erased, and the clean-up leaves a line of its own. Erasing the changes of the items also erases their former passwords. The log of the Secure Sends is never cleaned up here: it follows its own delay, in the rules of the same page.

Touching a name in **Who acts the most** keeps the events of this person or role. The trash is narrowed by who deleted, and by folder. It also holds the deleted articles of the knowledge base, when it is on. The export holds what is on screen.

In **Reports**, an answer can be searched, narrowed by its columns, and sorted by the name of a column. A changed list is exported as it is shown; an unchanged one leaves with every column.

**New search**, on the same page, answers the questions that are not ready-made. Choose what to look for (shared items, accounts, or rights given by the roles), then the conditions, such as a weak password unchanged for a year. The first 200 results are shown, and the file holds them all. A search with a name is kept for you alone, 30 at most. Passwords are never read, and personal items are left out. Exporting a search is written in the logs.

**Customise** opens on four pages of its own. **Sharing and files** says what can leave TeamPass, and shows beside the rules what the person who receives a link will see. **Item fields** holds the groups of fields asked besides the password: a field is described in a sentence, dragged to its place, and the form is drawn as it will be filled in. A field can be seen by several roles. Whether its content is encrypted is chosen when it is created, and removing it erases for good what the items hold in it: the number of items is told first. **Identity** gives the name of the organisation, its words of welcome, its logo and its background, with the sign-in page drawn beside them. An image sent from there is made smaller, then kept in `public/assets/custom`, which the web server must be able to write in; otherwise the images are put there by hand. **Import** opens the import page, which administrators can use even when it is closed to the users.

**All settings**, in the same subject, finds any setting by a word of its name or by its technical name. The ones without a page of their own are changed there. The others are shown with their value, and lead to the page that holds them. The number of iterations of the recovery key (PBKDF2) is among them. Changing it makes the copies of the keys already made unreadable, so the page tells how many there are and asks once more.

These pages end with their rules, written as sentences: change the underlined words, then apply. Every change is kept in the journal, from where it can be undone. A password or a secret replaced is only told by its name, and cannot be brought back.

What is set rarely is with the rest: the keys of Duo and the options of the passkeys in **Sign-in**, the role in charge of the new accounts and the unusual attributes in **Directories**, the address of the links in **Emails**. The keys of Duo are stored encrypted and never shown again; **Try Duo** uses the ones stored. A change that would put passkeys out of use is confirmed first.

**The map of the instance**, in **Server**, draws its parts (database, tasks, backups, directory, email…), what works and what the server has but TeamPass does not use. **What if it failed?** shows what each failure would stop. Nothing is stopped.

**Rules on trial** tells how many people other rules would have stopped, and who would have noticed nothing. The rules can also be observed for 7 days without being imposed. The people are anonymous. Their names are shown on request, and asking for them is written in the logs.

**Journal of the settings** keeps each change made here or in **Settings → Options**, with the value it replaced and who made it. Those made from the control centre can be undone, as long as the setting has not changed since. The passwords, secrets and keys are never written in it.

The control centre needs two tables that come with the upgrade of the database: until then, the classic dashboard is served. The maintenance operations of the classic dashboard are still launched from it: **Back to the former design**, at the top of the page.

---

## Going back to the classic page

An unusable login page must never lock you out:

- **For one browser**, open `https://teampass.example.com/index.php?ui=classic`. No sign-in is needed. `index.php?ui=new` brings the new page back. Once signed in, the same parameter works on every page (`index.php?page=items&ui=classic`), and the choice is kept with the account.
- **For every user, from the interface**, turn **New design for the users** off in **Settings → Options**.
- **For everyone, from the server**, add this line to `app/config/settings.php`:

```php
define('TEAMPASS_CLASSIC_UI', true);
```

TeamPass also falls back by itself: the classic page is served when the files of the new one are missing from `public/dist/`, and a link to it appears when the new page does not start in the browser.

---

## For contributors

The sources are in `frontend/` (Vue, Nuxt UI, Tailwind CSS). The result of the build is committed in `public/dist/`, so an installation never needs Node.js, and the browser loads nothing from outside the instance.

The bar at the top of the pages, the panorama and the appearance are in `frontend/src/frame/`, shared by every signed-in page. The server prepares their data in `uiV2Frame()` (`app/sources/ui_v2_frame.php`), which also decides the pages offered.

Anything that waits for the server is outlined with `LoadingBones.vue` (`rows`, `lines`, `cards`, `details`, `form`, `article` or `posture`), and must go away when the request fails too. Before the application starts, `uiV2Boot()` draws the bar and a few lines in the colours chosen by the user.

The pages are served with a [Content-Security-Policy](#content-security-policy) that refuses inline code. A page template (`app/core/*_v2.php`) therefore holds no `<script>` block, no `onclick=`-like attribute and no `style=` attribute: the only script loaded before the application is `frontend/static/boot.js`, copied as it is into `public/dist/`, and the data of the page travels in the `<script type="application/json" id="tp-data">` block, which the browser does not run. In a component, bind styles with `:style` (applied through the DOM, which the policy allows) and never build HTML holding a `<script>` or an event attribute. `tests/Unit/CspLogicTest.php` checks the templates, and each template calls `uiV2SendCsp()` right before it writes the page.

After any change in `frontend/`, with Node.js 22.12 or later:

```bash
cd frontend
npm ci
npm run build
```

Commit `public/dist/` with the sources: the **New interface build** check fails when they do not match. The licences of the bundled software are listed in `public/dist/THIRD-PARTY.txt`, written by the build.
