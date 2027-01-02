<!-- docs/features/backups.md -->


## Generalities

Teampass provides a complete backup and restore solution to protect your password database. Three backup modes are available:

- **On the fly**: Manual backup and restore operations
- **Scheduled**: Automated backups with configurable frequency and retention
- **Externalized**: Automated or manual copies to an external destination

All backups are encrypted. For an on-the-fly backup, the administrator can keep the suggested
instance backup key or choose another key for that file. Scheduled and externalized backups
use the Teampass instance key automatically.

> ⚠️ Only administrators have access to the backup functionality.

On filesystems that enforce Unix modes, newly generated local backups and their `.meta.json` files have at most
`0640` permissions. Owner-only `0600` permissions are preserved, and temporary
plaintext SQL dumps use `0600`. This applies to on-the-fly, scheduled and local
externalized backups without changing PHP's process-wide `umask`. Windows uses
the existing filesystem ACLs. A refused or disabled `chmod()` blocks the write.
If a filesystem accepts `chmod()` but reports unchanged permissions, Teampass
logs a warning and continues; protection then depends on mount options and ACLs.
Temporary decrypted restore files and SQL extracted from packages also request
owner-only `0600` permissions before writing. Failed decryption attempts remove
their temporary output before trying another key.

New decrypted restore files also live in private `0700` staging directories,
removed after use. Maintenance removes abandoned staging and old flat restore
remnants after a day, and expired, abandoned recovery downloads after a day.
Recovery Package downloads are created with owner-only `0600` permissions.
Persistent archives and their metadata are excluded from the generic seven-day
files-directory purge; the configured backup retention is responsible for them.

Existing backup archives are not changed automatically. The System Health file
integrity permission repair plan can restrict them; the CLI option
`--deep-permissions` also checks the contents of `storage/backups`.
The web Health scan checks the contents of `storage/onthefly`, but skips those
of `storage/backups`; use the deep CLI scan to inspect scheduled backup files.


## On the fly backup

### Performing a backup

The on-the-fly backup allows you to create an immediate backup of your database.

In the control centre, choose **Back up now**. The form suggests the same instance backup key
as the classic interface. Use the eye button to show it, or enter or generate a different key
for this backup only. Optionally add a note and include documents, then choose **Back up**.
The download link appears and the **By hand** list shows the new file. This backup stays until
you delete it and sends no scheduled backup report.

To run the scheduled job immediately, choose **Run scheduled backup** or start it from **Tasks**.
It uses the instance key and the configured retention, verification, external copy and email settings.

In the classic interface, follow these steps.

1. Navigate to `Backups` in the left menu
2. Stay on the `On the fly` tab
3. Keep the suggested **encryption key**, enter your own or generate a new one
4. Optionally enter a **comment**
5. Optionally enable **Include documents**
6. Click `Perform backup`

> 💡 Store your encryption key in a safe place. Without it, you will not be able to restore the backup.

Manual encryption keys are used exactly as entered, including special characters.
The server refuses an empty key and a key longer than 4,096 bytes. A manual backup
also refuses to start while background tasks are running: retry once they have
finished. Restore also tries the historical HTML-encoded
form for backups created by older releases. New SQL dumps preserve newlines,
literal backslashes and binary bytes; this cannot repair data already changed
inside an older dump.

Some historical manual-backup requests also passed the key through input
purification, which could strip tag-like fragments such as `<...>`. The original
typed key and its HTML-encoded form cannot reproduce that lossy transformation
in every case. For such an old archive, supply the effective key used by the
historical release or recover it with that release; retain the original archive.

When **Include documents** is enabled, Teampass creates a `.tpbackup` package containing the database and supported document files. Otherwise, it creates a legacy encrypted SQL backup.

The backup file will be stored on the server and will appear in the **Server backups** table below.

### Server backups list

All on-the-fly backups stored on the server are displayed in a table showing:

| Column | Description |
|--------|-------------|
| Date | When the backup was created |
| Size | File size of the backup |
| Teampass version | Version of Teampass that created the backup |
| Comment | Optional administrator note |

Available actions for each backup:
- **Download**: Download the backup file to your local machine
- **Use for restore**: Select this backup in the restore form
- **Edit comment**: Update the optional backup comment
- **Delete**: Remove the backup from the server

If a backup contains documents, an indicator is displayed next to the backup date.

The [command-line upgrade](../install/upgrade.md) also stores its pre-upgrade backup here
(`pre-upgrade-*.sql`, with the comment *Before upgrade X to Y*). It is encrypted with the
Teampass instance key, shown by a key icon next to its date: restore it without entering an
encryption key. Like every on-the-fly backup, it is kept until you delete it. Its schema level
and Teampass version are those of the release it was taken from, so it can only be restored
once the code of that release is deployed again.

### Restoring from a backup

To restore your database from a backup:

1. Navigate to `Backups` in the left menu
2. In the **Restore** section, enter the **encryption key** used during backup
3. Select a backup file:
   - **From server**: Click on a backup in the server backups table
   - **From file**: Click `Choose file` to upload a `.sql` or `.tpbackup` backup file
4. Click `Prepare restore`

> ⚠️ A restore operation will replace your current database. All connected users will be disconnected and you will be logged out automatically.

Web preparation checks archive decryption, package integrity and document targets
before creating an authorization bound to the archive's SHA256 digest. It does
not parse the SQL dump. The CLI validates its complete dialect, schema and original
instance key before changing any table, collecting SQL inventory and embedded
metadata in one streaming pass. Compatible
schema levels can be restored across patch releases; an external metadata file
alone is not proof of compatibility. Backups from another master key require
the [disaster-recovery procedure](../install/disaster-recovery.md).

The CLI refuses to start while a backup or background handler is running. During
import a persistent hold blocks web/API access and scheduled processing even
while configuration tables are replaced. After successful import it invalidates
web/API credentials (including legacy API keys and session material), pairing and
temporary tokens, queued tasks, idempotency results and Secure Send links (with
lifecycle audit), and resets offline sync's
generation. Backup schedules and LAPR are disabled; maintenance remains enabled.
Review decryption, documents, permissions and authentication before reopening,
issuing new API tokens, pairing devices and enabling schedules deliberately.

A failed or killed import can leave a partial database: DDL is not globally
rollbackable. The private `storage/logs/teampass_restore.pending` hold remains in
that case. Keep cron stopped and complete an operator-controlled recovery before
removing that hold; never remove it merely to dismiss a maintenance message.
Keep the original encrypted archive and the original authorization token. Retry
the same command with `--resume`, using the same operating-system account (or an
authorized root operator). This restarts the entire import, rechecking the archive
digest, schema and master key. The private hold contains the original authorization,
settings and encrypted key candidates, so retry works even if the database's
authorization/settings tables have already been replaced. The original token's
initial expiry does not prevent continuation through that private journal.
Other tokens and changed archives are refused. A successful CLI run removes its
hold. A handled failure before the first import statement releases a newly created
hold automatically and restores the preceding maintenance state. An already-held
interrupted restore remains closed on a failed resume attempt.

### Exclusive mode

Before starting a backup or restore operation, Teampass checks if other users are connected. If so, a dialog will appear allowing you to:

- View the list of connected users
- Disconnect individual users
- Disconnect all users at once
- Continue once no other users are connected

This ensures data integrity during backup and restore operations.


## Scheduled backups

Scheduled backups automate the backup process, running at specified times without manual intervention.

### Configuration

Navigate to the `Scheduled` tab to configure automated backups:

| Setting | Description |
|---------|-------------|
| Enable | Turn scheduled backups on or off |
| Frequency | `Daily`, `Weekly`, or `Monthly` |
| Time | Time of day to run the backup (e.g., 02:00) |
| Day of week | For weekly frequency, which day to run |
| Day of month | For monthly frequency, which day to run |
| Retention days | Number of days to keep old backups (1-3650) |
| Output directory | Custom directory for backup files (optional) |
| Include documents | Include item attachments, knowledge base attachments, and avatars in the `.tpbackup` package |

> 💡 The output directory must stay inside the Teampass backup storage area or inside the configured files folder.

When **Include documents** is enabled, scheduled backups are generated as `.tpbackup` packages. Otherwise, they use the legacy encrypted SQL format.

A requested document backup fails if its inventory is incomplete or cannot be
read; it does not publish a package presented as complete. SQL backups require
their metadata write to succeed. If that write fails after encryption, the SQL
archive is retained and the operation reports failure. A retention failure is
also reported, even when the new archive was created successfully; it does not
prevent the externalized copy of that new archive, which is queued before
retention runs. Failed backup
runs do not purge previous archives: retention only runs after a successful new
backup. Repair the reported storage or document problem before retrying.

### Email notifications

You can enable email reports for scheduled backups:

| Setting | Description |
|---------|-------------|
| Enable email report | Send email notifications about backup status |
| Only on failures | Only send emails when backups fail |

> 💡 Email settings must be configured in Teampass options for notifications to work.

When externalized backups are configured to run after scheduled backups, Teampass sends a single consolidated report after the externalized step completes. No separate scheduled-only email is sent for that run.

The externalized step copies that exact encrypted archive and verifies its SHA256
digest while staging; it does not run another database dump or disconnect users
again. Retries use the same archive. Its format and document selection come from
the scheduled backup, regardless of the independent externalized format options.
Those options still apply to manual or independently scheduled externalized runs.
Previously queued post-backup jobs without a source digest fail safely after an
upgrade: run a new scheduled backup to queue a verified copy.

When the in-app notification centre is enabled, every active administrator also receives a durable alert if a scheduled backup fails, an externalized backup exhausts its retries, or a successful scheduled backup cannot queue its configured externalization. These alerts are independent of the optional email report settings and link directly to the Backups page. Successful backups do not generate in-app alerts.

### Buttons

| Button | Description |
|--------|-------------|
| Save | Save the current configuration |
| Run now | Execute a backup immediately |
| Refresh | Reload settings and backup list |

### Status information

The status card displays information about scheduled backup operations:

| Field | Description |
|-------|-------------|
| Next run at | When the next backup is scheduled |
| Last run at | When the last backup was executed |
| Last status | Status of the last backup (success/error) |
| Last message | Details about the last operation |
| Last purge at | When old backups were last cleaned up |
| Last purge deleted | Number of old backups removed |

### Scheduled backups list

All scheduled backups are displayed in a table showing the backup date, size, Teampass version, and available actions.

To restore from a scheduled backup:

1. Click on a backup in the list to select it
2. The backup will be highlighted and shown in the restore section
3. Click `Prepare restore`

> 💡 Scheduled backups use the **instance encryption key** automatically. No manual key entry is required for restore.

### Restore verification

A backup that cannot be restored is usually found on the day it is needed. After each scheduled backup, TeamPass therefore checks that the file it has just written could be restored on this instance. It runs in a background task of its own: the backup neither waits for it nor fails because of it.

The verification replays every control a restore runs before it touches the database, and imports nothing:

- the file is decrypted with the instance encryption key;
- the archive and its checksums are valid, the attached files included when the backup holds them;
- the whole dump is read, statement by statement;
- it was made for the current database schema;
- it belongs to the instance key of this server, so its passwords could be read here;
- every table of the instance is in it.

What it does not prove: that the database server accepts each statement (only a real import does), and that the externalized copy is readable.

The result is kept with the backup and shown in the control centre of the administrators (*Backups*): `Verified on …`, or the reason of the failure. The `Verify` button starts it again on any scheduled backup. On-the-fly backups, whose key the server does not hold, and externalized copies are not verified.

- **When a verification fails**, administrators get a notification, and the email report when it is enabled.
- **The last verified backup is never purged**, even when it is older than the retention: an old backup that restores is better than recent ones nobody could verify.
- **A warning appears on the dashboard** when backups have been made for more than 7 days and none of them passed the verification.
- **After an upgrade that changes the database schema**, earlier backups no longer count as verified: they cannot be restored on the new version. The next scheduled backup is verified as usual.

The verification needs temporary space of the size of the backup, and takes about as long as the backup itself. It is on by default; the switch is **Each backup is verified once it is made**, with the rules of the backups.

### Using a different encryption key

If you are restoring a backup from a different Teampass instance (migration scenario), you may need to provide the original encryption key:

1. Select the backup to restore
2. Click `Use another key` link
3. Enter the encryption key from the original instance
4. Proceed with the restore


## Externalized backups

Externalized backups allow Teampass to copy encrypted backups to a destination outside the standard server backup storage.

### Configuration

Navigate to the `Externalized` tab to configure the external destination:

| Setting | Description |
|---------|-------------|
| Enable externalization | Turn externalized backups on or off |
| Destination | Local directory, SFTP, WebDAV, or S3 |
| Target directory / remote path / object prefix | Where externalized backup files are stored |
| Format | `.tpbackup` package or `Legacy encrypted SQL` |
| Include documents | Force the `.tpbackup` format and include supported document files |
| Run after scheduled backup | After each successful scheduled backup, copy that exact encrypted archive to the destination (see [Email notifications](#email-notifications) for the details) |
| Schedule externalized backups | Run externalized backups using their own schedule |
| Frequency | `Daily`, `Weekly`, or `Monthly` |
| Time | Time of day to run the externalized backup |
| Retention days | Number of days to keep old externalized backups (1-3650) |
| Max files | Maximum number of externalized backups to keep |
| Attempts | Number of retry attempts if the backup fails |
| Delay between attempts | Delay between retries, in seconds |

> 💡 `Run after scheduled backup` and `Schedule externalized backups` are mutually exclusive. Enabling one trigger disables the other because both use the same external destination, backup list, status, and retention settings.

### Destination types

| Destination | Required information |
|-------------|----------------------|
| Local directory / mounted share | A writable directory outside Teampass directories |
| SFTP | Host, port, server host key fingerprint (SHA256), username, authentication method, and writable remote path |
| WebDAV | WebDAV URL, username, password, and writable remote path; *Allow an unencrypted HTTP endpoint* only for an `http://` URL on a trusted private network |
| S3 | Endpoint, region, bucket, access key, secret key, path-style option, and optional object prefix; *Allow an unencrypted HTTP endpoint* only for an `http://` endpoint on a trusted private network |

For SMB/CIFS shares without Unix permission support, configure restrictive mount
options such as `file_mode=0600,dir_mode=0700`, with `uid`/`gid` matching the PHP
worker account and appropriate server-side ACLs. Local externalized backups
also stage their temporary plaintext SQL dump on that destination.

For SFTP, the remote directory must already exist. For WebDAV, the remote path must already exist and be writable. For S3, the bucket must already exist and the credentials must allow listing, uploading, downloading, and deleting objects in the configured prefix.

SFTP requires the server's **OpenSSH SHA256 host key fingerprint**, obtained from
its administrator over a trusted channel (for example, `ssh-keygen -lf server_host_key.pub -E sha256`).
Verify the fingerprint independently before saving it. Existing configurations
must supply it after upgrading; there is no automatic first-use trust. The key
is checked before password or private-key authentication on every connection.
A key rotation requires independent verification and an explicit settings update.
If the server offers several host key algorithms, configure the fingerprint of
the key negotiated by the client; do not accept a new key merely to clear an error.

WebDAV and custom S3 endpoints use HTTPS by default. An administrator can explicitly
enable **Allow an unencrypted HTTP endpoint** for trusted LAN/Docker endpoints
(for example a private MinIO service). This opt-in is off by default; loopback
development endpoints remain supported. HTTP exposes traffic, metadata and WebDAV
Basic credentials to network observers. S3 signs requests rather than sending its
secret key, and archives remain authenticated-encrypted, but HTTPS is recommended
for both transports. URLs containing embedded credentials are always refused;
use the dedicated credential fields. TLS certificate verification and redirect
protections remain enabled independently of this opt-in.

> 💡 Leave the S3 endpoint empty when using AWS S3. Set it when using an S3-compatible provider.

### Buttons

| Button | Description |
|--------|-------------|
| Save | Save the current externalized configuration |
| Test | Check that the destination is reachable and writable |
| Run now | Queue an externalized backup immediately |
| Refresh | Reload settings, status, and backup list |

### Status information

The status card displays information about externalized backup operations:

| Field | Description |
|-------|-------------|
| Last test | When the destination was last tested |
| Next run | When the next externalized backup is scheduled |
| Last run | When the last externalized backup was queued |
| Last completed | When the last externalized backup completed |
| Last status | Status of the last operation |
| Last message | Details about the last operation |
| Last file | Name of the last externalized backup |
| Last file size | Size of the last externalized backup |
| Last purge | When old externalized backups were last cleaned up |
| Last purge deleted | Number of old externalized backups removed |
| Configured format | Current externalized backup format |
| Configured destination | Current externalized destination path or prefix |

### Externalized backups list

All backups found in the configured externalized destination are displayed in a table with the same columns as scheduled backups.

Available actions for each backup:
- **Download**: Download the encrypted backup file
- **Delete**: Remove the backup from the externalized destination
- **Use for restore**: Select the backup for restore

To restore from an externalized backup:

1. Click on a backup in the externalized backups list
2. The backup will be highlighted and shown in the restore section
3. Click `Prepare restore`

> 💡 Externalized backups use the **instance encryption key** automatically. If the backup comes from another Teampass instance, click `Use another key` before restoring.

For remote destinations, Teampass temporarily stages the selected backup locally before starting the restore process.


## Recovery Package

For a fresh-server recovery, see [Disaster recovery](../install/disaster-recovery.md).
The installation assistant accepts a complete `.tpbackup` and the original kit,
checks them together, and applies supported database upgrades before activation.

The `Recovery Package` tab generates an encrypted emergency package containing sensitive recovery material such as the secret file, minimal configuration data, and the backup instance key.

1. Navigate to the `Recovery Package` tab
2. Enter and confirm a passphrase of at least 12 characters
3. Click `Generate and download`

> ⚠️ The Recovery Package is not a database backup. Store it offline, protect its passphrase, and do not send it to an automatic externalized destination.

The administrator dashboard shows a non-dismissible notice in **Actions required**
until a download of the current kit is recorded. The action opens the Recovery
Package tab directly. One administrator's download covers the whole instance.
Existing installations initially show "no download recorded": downloads made
before this tracking was introduced cannot be identified.

The Recovery Package tab shows the last recorded kit download date/time using the
instance timezone and configured display formats. It also indicates whether that
kit is current or needs updating. This information refreshes briefly after starting
a download; generating a kit or opening the tab does not fabricate a download date.

Generating a kit alone does not clear the notice. TeamPass records the administrator,
time and protected fingerprints after the server sends the complete file, and adds
**Recovery Package downloaded** to the administration log. The receipt and audit
are written in one transaction; a failed audit leaves the notice pending. This
records a server-side transfer, not proof that the browser saved the file or that
the administrator retained it offline. Check the saved file and keep its passphrase
separately. Expired, unauthorized and incomplete transfers do not acknowledge a kit.
An entirely sent older kit is audited but cannot clear the renewal notice.

Generate another kit after changing the scheduled-backup key, master/legacy recovery
material, or the kit format. Deployment changes (database connection, instance URL
or storage paths) produce a separate recommendation to update its configuration
snapshot; they do not necessarily make earlier kits unusable. A disaster recovery
generation, when provided by the recovery engine, also invalidates the imported
receipt, even when the destination reuses the same URL and paths. Keep previous
kits and their passphrases with the corresponding historical backups.

Ordinary item/user changes, user password changes, scheduled-backup timing and the
application version alone do not require a new kit. Re-encrypting the same scheduled
backup key does not require one either. The dashboard only reads a stored status
and compares inexpensive markers for the backup-key setting, recovery generation
and deployment settings. It does not read recovery files or decrypt keys.
The complete check runs on the Backups page, its status refresh endpoint, and after
a completed download (inside the receipt/audit transaction). Application changes
to the backup key or deployment settings invalidate the stored status. A missing
backup key reports a missing kit; unreadable or invalid recovery material raises a check
notice; downloading a new kit cannot repair a broken encryption chain.

Changes outside TeamPass, such as editing `settings.php` by hand or replacing
`SECUREFILE`, are detected on the next visit to the Backups page, not immediately
on the dashboard. No download date is created by refreshing the stored status.

The receipt is created lazily in the existing configuration table. No database
schema migration or recovery archive format change is needed. No secret,
passphrase, download token, or archive payload is stored in the receipt or audit.


## Storage usage

A progress bar in the page header shows the current disk usage for backup storage:

| Color | Usage level |
|-------|-------------|
| Green | Less than 75% |
| Yellow | 75% to 89% |
| Red | 90% or more |

> ⚠️ Monitor disk usage and adjust retention settings if storage becomes full.

Remote externalized destinations are not included in this local storage usage indicator.


## Best practices

1. **Regular backups**: Enable scheduled backups with daily frequency for critical installations
2. **Off-site storage**: Use externalized backups or periodically download backups and store them in a separate location
3. **Test restores**: Keep the restore verification of the scheduled backups on, and still run a real restore on a test server from time to time: only an import proves that the database server accepts the backup
4. **Secure keys**: Store encryption keys securely, separate from the backup files
5. **Monitor notifications**: Enable the in-app notification centre for administrator alerts, and optionally enable email reports for backup failures
6. **Retention policy**: Balance storage space with your recovery requirements
7. **Destination tests**: Use the externalized destination test before relying on a remote target
8. **Recovery Package**: Generate a Recovery Package and keep it in a secure offline location


## Compatibility notes

When restoring a backup:

- The backup must be from a compatible Teampass version
- Backups from older versions may require an upgrade after restore
- Backups from significantly different versions may not be compatible
- `.tpbackup` packages may contain documents and require package support to be available on the target instance

If a version mismatch is detected, an error message will display the backup version and the expected version.


## Troubleshooting

### Backup fails

- Check available disk space
- Verify write permissions on the backup directory
- Check PHP error logs for detailed error messages

### Restore fails

- Verify the encryption key is correct
- Ensure the backup file is not corrupted
- Check that no other users are connected during restore
- Verify database connection settings

### Scheduled backups not running

- Ensure the background task handler is configured (cron job)
- Check that scheduled backups are enabled
- Verify the output directory exists and is writable

### Externalized destination test fails

- Verify the destination configuration and credentials
- Ensure the target directory, remote path, or S3 bucket already exists
- Check that the destination is writable
- For SFTP, ensure phpseclib is available
- For WebDAV, ensure Guzzle is available
- For S3, ensure the PHP cURL extension is enabled

### Externalized backups not running

- Ensure externalization is enabled
- If using `Run after scheduled backup`, check that the scheduled backup completed successfully
- If using the externalized schedule, check that it is enabled
- Ensure the background task handler is configured (cron job)
- Check the externalized status message for the latest error
