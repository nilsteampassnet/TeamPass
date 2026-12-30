<!-- docs/install/upgrade.md -->

> :warning: **MySQL 8.0.13 or MariaDB 10.2.1 is the minimum.** The upgrade stops on an older database server, MySQL 5.7 included. Check yours with `SELECT VERSION();` **before copying the new files**: once they are in place, TeamPass stays closed until the upgrade has run. If the server is too old, back up the database, upgrade the database server by following the guide of its publisher, then upgrade TeamPass.

## Upgrading an existing 3.2.x installation

> You are **already running 3.2.x** and want to move to a newer 3.2.x release (e.g. `3.2.0.4` → `3.2.0.5`). This is the common, recurring case.

The 3.2.0 directory layout (`app/` / `public/` / `storage/` / `secrets/`) is already in place, so the procedure is short — only three of the steps from [Upgrading to version 3.2.x](#upgrading-to-version-32x) apply:

1. [**Step 1 — Back up your instance**](#step-1--back-up-your-instance)
2. [**Step 2 — Get the new code**](#step-2--get-the-new-code)
3. [**Step 4a — Run the web-based upgrade wizard**](#step-4a--run-the-web-based-upgrade-wizard), or its shell equivalent [**Step 4c — Command-line upgrade**](#step-4c--command-line-upgrade) — followed by [Step 4b](#step-4b--restart-websocket-daemon-if-websocket-is-enabled) only if the WebSocket feature is enabled.
4. [**Step 5b — Remove the install directory**](#step-5b--remove-the-install-directory)

There is **nothing else to do.** The following 3.2.0-only steps must be **skipped** because your installation has already been migrated:

| Skipped step | Why it no longer applies |
|---|---|
| [Step 3 — Filesystem migration (`migrate_3.2.x.php`)](#step-3--run-the-filesystem-migration-script-320-only) | The `app/` / `storage/` layout is already in place |
| [Step 5 — Apache / Nginx `DocumentRoot` change](#step-5--update-apache--nginx-configuration-320-only) | Your `DocumentRoot` already points to `public/` |

> The web-based wizard only applies the database schema deltas between your current patch release and the new one — no file moves, no permission changes, no web server reconfiguration.

> Do not run Composer after replacing the code: the release ships every PHP dependency in `app/vendor/`. Running `composer install` regenerates Composer's own files, which the file integrity check then reports as modified.

---

## Upgrading to version 3.2.x

> You want to upgrade your current Teampass installation to the latest 3.2.x release.

### Overview of 3.2.0 directory layout change

TeamPass 3.2.0 reorganises the codebase into separate trees. Your web server's `DocumentRoot` must now point to `public/`, not to the project root.

| Directory   | Purpose                                                        | Web-accessible |
|-------------|----------------------------------------------------------------|----------------|
| `app/`      | Application source code, configuration, Composer dependencies  | No             |
| `public/`   | Webroot — Apache/Nginx `DocumentRoot` must point here          | Yes            |
| `storage/`  | Runtime data: uploads, task files, SQL backups                 | No             |
| `secrets/`  | Encryption key file (`teampass-seckey.txt`)                    | No             |

---

### Step 1 — Back up your instance

Before anything else:

1. Put your Teampass instance in **Maintenance mode** (Admin → Utilities → Maintenance)
2. Create a **database dump**
3. Create a **zip archive** of the entire Teampass folder
4. Clear your browser cache (`Ctrl + F5`)

---

### Step 2 — Get the new code

> **Recommended for 3.1.x → 3.2.0 upgrades: use the release archive (Option A).**
>
> `git pull` removes files that were deleted from the repository between 3.1.x and 3.2.0 (language files, library stubs, template files, etc.).  Your **user data** is safe because it lives in gitignored directories (`files/`, `upload/`, `backups/`, `includes/config/`), but the deletion of other tracked files can leave the repository in an inconsistent state that is harder to reason about.
>
> Extracting the release archive over the existing installation is simpler and unambiguous: it **adds** new files and **overwrites** existing ones without deleting anything, so the filesystem migration script (Step 3) always finds what it expects.

#### Option A — Release archive (recommended)

1. Download the latest release from [TeamPass releases](https://github.com/nilsteampassnet/TeamPass/releases/latest)
2. Extract the archive **over** your existing TeamPass folder:

```bash
cd /var/www/html   # parent of your TeamPass folder

# Download (adjust version and folder name as needed)
wget https://github.com/nilsteampassnet/TeamPass/archive/refs/tags/3.2.0.zip

# Extract to a temp directory, then rsync into place
unzip -q 3.2.0.zip -d /tmp/tp-new
rsync -av --no-perms --no-owner --no-group /tmp/tp-new/TeamPass-3.2.0/ teampass/

# Clean up
rm -rf /tmp/tp-new 3.2.0.zip

# Check that the web server user can still read the configuration (adjust www-data)
sudo -u www-data test -r teampass/app/config/settings.php && echo "settings.php: OK"
```

> :warning: **Keep `--no-owner --no-group`.** `-a` includes `-o -g`: run as root, it gives every directory shipped in the archive — `app/config/`, `storage/`, `secrets/`, `app/includes/libraries/csrfp/libs/` — to the owner of the extracted files, `root`. With `root:root` and `0750`, PHP loses access: the root URL redirects to `install/install.php` and `install/upgrade.php` fails. If that happened, restore the [permission model](file-permissions.md#quick-setup-commands), retaining a non-web code owner and PHP read access, then temporarily unlock the wizard paths. **Do not run the installer**, which would replace your encryption key. A `root:PHP-group` code or secrets directory in `0750` is valid and must not be confused with inaccessible `root:root`.

> `rsync` copies new and updated files without deleting anything, and leaves the owner and mode of your existing directories unchanged. Updated code files become owned by `root`, as they should be. Any old 3.1.x code files that were removed from the repository will simply remain on disk — they are harmless because after Step 3 the web server DocumentRoot will point to `public/`, leaving the old root-level code outside the webroot.

> Libraries removed by a newer release also remain under `app/vendor/`, and the file integrity scan reports them as unknown files. After the upgrade, run a new scan from **Utilities → System Health → File integrity** and use its **SSH cleanup plan** to quarantine them.

#### Option B — Git (existing git-based deployments)

```bash
cd /path/to/teampass
git pull
git checkout HEAD -- public/install
```

> :warning: **Do not skip `git checkout HEAD -- public/install`.** `public/install` is removed at the end of each installation or upgrade, and `git pull` (or `git checkout <release>`) only writes back the files that changed between the two releases. The directory then looks present but is incomplete, and the upgrade fails with an error such as `Failed opening required 'libs/aesctr.php'`. `git status --short public/install` must print nothing before you start the upgrade. Once the upgrade is finished, remove `public/install` again: administrators cannot sign in while it exists.

> **Important:** `git pull` will delete files that were removed from the repository. Your user data is safe only if all data directories (`files/`, `upload/`, `backups/`, `includes/config/`, `includes/avatars/`) are listed in `.gitignore`. If you have any doubt, use Option A instead.

---

### Step 3 — Run the filesystem migration script (3.2.0 only)

> **Required when upgrading from any version earlier than 3.2.0 (including all 3.1.x releases).**
> Skip this step if you are already on 3.2.x.

TeamPass 3.2.0 moves user data from the old flat layout to the new `app/` / `storage/` structure. This migration **must** be done from the command line before the web-based upgrade wizard is launched.

```bash
cd /path/to/teampass
php migrate_3.2.x.php
```

**Available options:**

| Option               | Description                                              |
|----------------------|----------------------------------------------------------|
| `--check`            | Inspect prerequisites and show what will be migrated, without making any change |
| `--dry-run`          | Simulate every step in detail without making any change  |
| `--web-user=USER`    | Web server user for permission setup (default: `www-data`) |
| `--web-group=GROUP`  | Web server group for permission setup (default: primary group of `--web-user`). Useful on systems where the user and group names differ (e.g. openSUSE: `wwwrun` / `www`) |
| `--no-color`         | Disable ANSI colour output                               |

> **Tip:** Run `--check` first for a quick pre-flight summary, then `--dry-run` for a full step-by-step simulation, and finally run without flags to apply the migration.

**What the script does:**

1. Moves `includes/config/settings.php` → `app/config/settings.php`
2. Moves `files/` → `storage/files/`
3. Moves `upload/` → `storage/upload/`
4. Moves `backups/` → `storage/backups/`
5. Copies user avatars to `public/assets/avatars/`
6. Adjusts file ownership and permissions for the web server user/group

> **Tip:** Run with `--dry-run` first to preview all operations, then run again without the flag to apply them.

> **Important:** If the upgrade page detects that the database version is still below 3.2.0 while the code is already at 3.2.0, it will display a blocking warning and refuse to start until this script has been executed.

Once the script completes successfully, refresh the upgrade page and proceed to Step 4a.

---

### Step 4a — Run the web-based upgrade wizard

Both the wizard and the command line first compare the PHP files of `app/` and `public/` with `app/files_reference.txt`, and stop with the list of missing or different files. Copy the release files again, then restart PHP to clear the OPcache. If you changed these files on purpose, use the *continue anyway* link of the wizard, or the `--skip-file-check` option of the command line.

On a hardened non-Docker installation, first grant the [temporary configuration write access](file-permissions.md#temporary-installupgrade-write-access) needed by the wizard. Once it completes, restore the [normal-runtime plan](file-permissions.md#quick-setup-commands) and verify access as the actual PHP account. The Docker entrypoint manages its own upgrade permissions; do not apply host `www-data` commands inside the image.

* Browse to `https://<your_teampass_instance>/install/upgrade.php`
* Authenticate with your **Administrator** account
* Follow the five steps: **Sign in**, **Checks**, **Backup**, **Upgrade**, **Back in service**

The assistant has the new design. The former one stays available: use the link under the sign-in form, or open `https://<your_teampass_instance>/install/upgrade.php?ui=classic`. It is also served by itself when the files of the new design are missing, or when the constant `TEAMPASS_CLASSIC_UI` is set (see [New interface](../manage/new-interface.md)). Both use the same scripts and the same checkpoint, so an upgrade started with one can be finished with the other.

The step **Backup** can save the database into `storage/files/`. This backup is optional, but the upgrade only starts once you have ticked the box that says TeamPass cannot be held responsible for any loss of data.

> 🔔 When a release changes the database, TeamPass stays closed from the moment the new files are in place until the wizard has run: the login page announces the upgrade and refuses sign-in, and users already signed in are signed out at their next page load. Background tasks wait as well. Run the wizard right after replacing the files. The Docker image applies the same steps by itself when the container starts.

The wizard enables maintenance mode while it runs and restores the previous value at the end of step 5, unless you switch off *Close TeamPass to the users* (*Don't activate the Maintenance mode* in the former assistant). The final permission review does not retain maintenance mode. Correct the proposed permission findings, check again and finalize before removing `public/install` with the command displayed. Unsupported audits require an explicit, recorded manual ACL/deployment review. If the database upgrade stops on an error, maintenance remains enabled; finish the authorized database upgrade before reopening the instance. If your hosting model prevents the permission review from passing, see [File system permissions](file-permissions.md); `public/install` must still be removed manually.

If a request loses its response, the wizard checks the database checkpoint before sending another migration request. While another request holds the upgrade lock, the status check reports that the upgrade is busy without waiting for the other request's PHP session. The migration page polls for progress and continues from the next confirmed batch after the request finishes. If the browser closes, sign in to the wizard again and follow the preparation step to find the existing checkpoint. Keep the same tab and session for upgrades that migrate legacy user keys or send one-time codes.

If the wizard displays **The server did not confirm a script** (**Review required** in the former assistant), keep the instance in maintenance and check the named script or batch in the web server and PHP logs. An interrupted script may have changed part of the database. The wizard automatically retries a batch only when it can verify that replay is safe or that the batch has yet to start.

After you address the cause and verify your pre-upgrade backup, select **Start again from the first script** (**Restart from the first script** in the former assistant) and confirm. This replaces the saved checkpoint and starts preparation for the files currently deployed, so it also works after deploying a fixed release over an interrupted upgrade. The wizard preserves the maintenance mode recorded before the interrupted run. The preparation step also offers a restart after a completed upgrade of the same version. If the database is inconsistent and you cannot resolve it, restore the pre-upgrade database and file backups before running the wizard again.

If the wizard itself cannot load, stop all web and command-line upgrade processes, keep the instance in maintenance, and check that you have a usable backup. In the TeamPass database, record the original maintenance value and clear the web checkpoint. Replace `teampass_` with your configured table prefix.

```sql
SELECT JSON_UNQUOTE(JSON_EXTRACT(valeur, '$.maintenance')) AS maintenance_before
FROM teampass_misc
WHERE type = 'upgrade' AND intitule = 'web_checkpoint';

DELETE FROM teampass_misc
WHERE type = 'upgrade' AND intitule = 'web_checkpoint';
```

Finish the upgrade before reopening the instance. Restore the recorded maintenance setting afterward if needed. The command-line upgrade stops when it finds an unfinished web checkpoint and directs you to the same recovery procedure.

---

### Step 4c — Command-line upgrade

The same upgrade can run from a shell or a cron job with `app/scripts/upgrade-cli.php`, once the new files are in place. It accepts databases at **3.2.2 or later**; older ones go through the wizard (Step 4a).

A recorded schema level below the release requirement triggers the full upgrade path, including the pre-upgrade backup, even if the last upgrade ran after the release cutoff. When the database has no numeric schema level, the upgrade timestamp is the fallback.

Run it as the PHP service account (the account PHP-FPM or Apache runs as), never as root: the files it creates must stay readable by the web server.

```bash
cd /var/www/html/teampass
sudo -u www-data php app/scripts/upgrade-cli.php check    # tells whether an upgrade is waiting; changes nothing
sudo -u www-data php app/scripts/upgrade-cli.php run      # asks for confirmation, then upgrades
```

`run` performs, in this order:

1. the comparison of the deployed files described in Step 4a, then the checks of `check` (PHP version and extensions, database engine and charset, upgrade scripts and the files they load present, disk space, backup key...);
2. maintenance mode on, a 60-second pause so the web server sees it, then every web and API session closed;
3. an encrypted backup of the database (`storage/onthefly/pre-upgrade-*.sql`), decrypted once to prove it can be restored. It is listed under *Administration > Backups*, in the **On the fly** tab, and is kept until an administrator deletes it;
4. the upgrade scripts, one by one;
5. a final verification, then the maintenance mode back to its previous value.

Background tasks are held while it runs. Each run writes a log under `storage/upgrade/logs/` and a journal under `storage/upgrade/runs/`. The administrators are e-mailed the outcome when SMTP is configured, and it is recorded in the administration logs.

**On failure**, the database is restored from the backup by default (`--on-failure=revert`). TeamPass then stays in maintenance, because the files deployed are still those of the new release:

1. restore the code of the previous release (`git checkout <previous release>`, or redeploy its archive);
2. sign in as an administrator and disable the maintenance mode.

With `--on-failure=stop`, the run stops instead and can be continued once the cause is fixed. A run interrupted by Ctrl-C finishes its current script, then stops the same way. Two failures stop the run this way even with `--on-failure=revert`, because the database is still as the upgrade left it: an unexpected error during the final verification (every script already succeeded, so `resume` only verifies again), and a restore that could not even start.

```bash
sudo -u www-data php app/scripts/upgrade-cli.php status             # journal of the latest run
sudo -u www-data php app/scripts/upgrade-cli.php resume <run-id>    # continue a stopped run
sudo -u www-data php app/scripts/upgrade-cli.php revert <run-id>    # restore its pre-upgrade backup
```

A pending database restore blocks both the web wizard and CLI upgrades until
the restore finishes. Browser requests receive HTTP 503 if the restore hold is
already present when TeamPass loads. The wizard returns HTTP 409 if it finds the
hold when acquiring the upgrade lock.

For an interrupted CLI rollback, run `upgrade-cli.php revert <run-id>` again with
the same run ID and the original pre-upgrade backup in place. The import restarts
from that verified backup, including when part of the settings table has already
been replaced. Keep the instance in maintenance until the previous release's
files are in place.

For an interrupted classic restore, repeat the original `restore.php` command
with `--resume` and the original archive and authorization token. See
[Restoring from a backup](../features/backups.md#restoring-from-a-backup).

| Exit code | Meaning |
|---|---|
| 0 | Up to date, or upgrade completed |
| 2 | Usage error, or cancelled |
| 10 | `check`: an upgrade is waiting |
| 20 | Blocked by a check — nothing changed |
| 30 | Backup failed — nothing changed |
| 40 | Database restored to its pre-upgrade state (maintenance on) |
| 41 | Upgrade failed or interrupted, resumable (maintenance on) |
| 50 | Restore failed (maintenance on) |
| 60 | Another run is in progress, or an unfinished run must be resumed or reverted first |

From cron, `--yes` replaces the confirmation. The recommended use is a check that e-mails the administrators once per release waiting to be applied:

```cron
*/30 * * * * www-data php /var/www/html/teampass/app/scripts/upgrade-cli.php check --notify >/dev/null 2>&1
```

A fully automatic upgrade, right after an automated deployment, is opt-in:

```cron
30 3 * * * www-data php /var/www/html/teampass/app/scripts/upgrade-cli.php run --yes
```

> Over SSH, run `run` inside `tmux` or `screen`: a dropped connection no longer kills a running script, but the terminal output is lost.
>
> When the database was last upgraded by a release older than 3.2.3.3, the backup cannot record its schema level: the command line can still restore it, but *Administration → Backups* will refuse it. The log says so.
>
> Like the wizard, the upgrade scripts connect to the database without SSL: an SSL-only database cannot be upgraded this way.

---

### Step 4b — Restart WebSocket daemon (if WebSocket is enabled)

> Skip this step if the WebSocket feature is disabled in your instance (Admin → Settings → WebSocket → `websocket_enabled = 0`).

Any upgrade that modifies files under `app/websocket/src/` requires a daemon restart. Without it, the running process continues to use the old code and silently ignores new client actions (e.g., `start_item_view`).

```bash
sudo systemctl restart teampass-websocket.service
```

Check that the service restarted cleanly:

```bash
sudo systemctl status teampass-websocket.service
```

**Hard browser refresh recommended** if the application version number is unchanged between releases, because `teampass-websocket-init.js` is cached using the version as a query string. Use `Ctrl + Shift + R` (or `Cmd + Shift + R` on macOS) to bypass the cache.

---

### Step 5 — Update Apache / Nginx configuration (3.2.0 only)

If upgrading from 3.1.x, update your virtual host so `DocumentRoot` points to the `public/` subdirectory.

**Apache example:**

```apache
DocumentRoot /var/www/html/teampass/public
<Directory /var/www/html/teampass/public>
    AllowOverride All
    Require all granted
</Directory>
```

Enable `mod_rewrite` if not already active:

```bash
sudo a2enmod rewrite
sudo systemctl reload apache2
```

> :warning: **`AllowOverride All` is required.** TeamPass ships `.htaccess` files that handle URL rewriting, PHP execution control, and access restrictions. Without it, these rules are silently ignored.

**Nginx example:**

The Nginx configuration must route requests for the web UI through `index.php` and API requests through `api/index.php`. It must also block direct access to `core.php`.

```nginx
server {
    listen 443 ssl;
    server_name teampass.yourdomain.com;
    root /var/www/html/teampass/public;
    index index.php;

    # Block direct access to the bootstrap include
    location ~* /core\.php$ {
        deny all;
        return 403;
    }

    # Never execute a script from the static directories (assets/ holds writable
    # folders). Keep it before the PHP location: regex locations match in order.
    location ~* ^/(assets|plugins)/.*\.php$ {
        deny all;
    }

    # API — route through the API front controller
    location /api/ {
        try_files $uri $uri/ /api/index.php?$query_string;
    }

    # Web UI — route through the main front controller
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

**Subdirectory install (Apache Alias)**

If TeamPass is served from a sub-path such as `https://example.com/teampass/`, adjust `RewriteBase` in `public/.htaccess`:

```apache
RewriteBase /teampass/
```

Reload your web server after making the change.

---

### Step 5b — Remove the install directory

After **every** upgrade, from the wizard or the command line, remove `public/install`. Administrators cannot sign in while it exists, and its scripts must not stay on a running instance.

```bash
cd /path/to/teampass
sudo rm -rf public/install
```

The wizard displays this command with the actual path once the permission review is approved. With the official Docker image, restart the container instead: its entrypoint removes the directory.

The next upgrade needs the directory again: a release archive contains it, and git deployments restore it as described in [Step 2, Option B](#option-b--git-existing-git-based-deployments).

As an additional protection while the directory is present, HTTP access to it can be denied in the web server configuration; allow it again before running the web wizard. This does not replace the removal.

**Apache** — in the virtual host:

```apache
<Directory /path/to/teampass/public/install>
    Require all denied
</Directory>
```

**Nginx** — add a location block before the catch-all:

```nginx
location /install/ {
    deny all;
    return 403;
}
```

---

## Upgrading from 2.x or 3.0.x

> You want to migrate a legacy Teampass v2 or early v3 installation to the current version.

### Prerequisites

* Set your Teampass instance in `Maintenance` mode
* Your current Teampass instance is 2.1.27.36 or a 3.0.x release
* Perform a **database backup**
* Save the main folder

### Steps

1. Rename the current Teampass folder (e.g. `teampass_old`)
2. Download the latest release from [Teampass releases](https://github.com/nilsteampassnet/TeamPass/releases/latest)
3. Unzip and place the new folder at the same web path (e.g. `teampass`)
4. Copy the following files from the old folder to the new one:

```
# Old path (2.x / 3.0.x)      →  New path (3.2.x)
./includes/config/settings.php →  ./app/config/settings.php
./includes/libraries/csrfp/libs/csrfp.config.php
                                →  ./app/includes/libraries/csrfp/libs/csrfp.config.php
./includes/teampass-seckey.txt  →  ./secrets/teampass-seckey.txt
./assets/avatars/*              →  ./public/assets/avatars/
./files/*                       →  ./storage/files/
./upload/*                      →  ./storage/upload/
```

5. Edit `./app/config/settings.php`:
   * Set `define("DB_ENCODING", "utf8mb4");`
   * Add `define('SECUREFILE', 'teampass-seckey.txt');` if missing

6. Ensure writable directories have correct permissions (see [installation guide](install/installation.md))

7. Browse to `https://<your_teampass_instance>/install/upgrade.php` and run all steps

8. After the wizard completes, remove the install directory (see [Step 5b](#step-5b--remove-the-install-directory) above).

#### How it works

The password encryption library changed in v3. On first login after the upgrade, all item keys are migrated to the new encryption library automatically.

The background task system also changed. After authenticating with the **Admin** account, check the Tasks parameters page and adjust `task_maximum_run_time` if a warning is displayed with a suggested value.

---

## Known issues

### Undefined constant "SECUREFILE"

```
Fatal error: Uncaught Error: Undefined constant "SECUREFILE" in .../sources/main.functions.php
```

* Open `./app/config/settings.php`
* After the `define("TEAMPASS_SECRETS", "...");` line, add:
  ```php
  define("SECUREFILE", "teampass-seckey.txt");
  ```

### Unknown column 'created_at' in 'SELECT'

```
Fatal error: Uncaught MeekroDBException: Unknown column 'created_at' in 'SELECT'
```

Connect to MySQL and run:

```sql
ALTER TABLE teampass_misc ADD COLUMN created_at VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE teampass_misc ADD COLUMN updated_at VARCHAR(255) NULL DEFAULT NULL;
```

### Attachments and profile images from older installations

Upgrading does not delete files left behind by earlier purges. Use the
[orphaned file report](file-cleanup.md) to review the counts and decide whether
to schedule a cleanup on dedicated storage.

### Background task timeout

The default background task timeout is 600 seconds. Adjust it to match your data volume:

```sql
UPDATE `teampass_misc` SET `valeur` = '<YOUR_VALUE>' WHERE `intitule` = 'task_maximum_run_time';
```
