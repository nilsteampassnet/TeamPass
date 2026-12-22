# Cleaning up orphaned attachments and profile images

Older versions could leave files on disk when an administrator emptied the
recycle bin or permanently removed an account. A failed filesystem operation
after a successful database commit can also leave a file behind.

Upgrades do not run this command or install a scheduled task. Run it on the
server with the PHP CLI and the same filesystem permissions as TeamPass.

## Check the storage first

- Confirm that `path_to_upload_folder` and `public/assets/avatars` contain
  **only files from this installation**. The command consults one database.
  A file used by a different installation could look unreferenced.
- Both directories must exist, be distinct and readable, and must not be
  symbolic links. Applying the cleanup also requires write access.
- Take a verified backup covering the database and both directories before
  deleting anything. Choose a quiet period outside upgrades, imports, backups
  and restores. The command shares the TeamPass backup lock.

> **Before restoring a database, suspend any scheduled cleanup that uses
> `--apply`.** An older database has no references to files uploaded after
> the backup. Cleanup can delete those files as soon as their modification
> time is more than seven days old, even if you plan to switch back to the
> newer database. Once you have chosen which database to keep, run the
> command without `--apply` and review the report before resuming deletion.

## Review the report

From the TeamPass root, run

```sh
php -d register_argc_argv=1 app/scripts/cleanup_orphaned_files.php
```

The default mode only reports counts. The JSON output includes `mode`,
`attachment_rows` (confirmed records whose parent item no longer exists),
`attachments` (files), `avatars` (images and thumbnails counted separately),
`bytes` (file sizes) and `errors` (failed file removals). Several rows may
refer to the same file. The report contains no filenames or account details.

Only regular files with recognized TeamPass names and a modification time
**more than seven days old** qualify. This measures file age. A file written
last year and orphaned today can qualify immediately.

- Items in the recycle bin and accounts awaiting permanent deletion still
  protect their files. Pending attachment rows and API upload markers also
  protect the corresponding files.
- An orphaned attachment row and its sharekeys are removed together only if
  the corresponding file qualifies. Records for missing files remain for
  manual review. A file with another reference stays on disk.
- The scan skips subdirectories, links and unrecognized names. It does not
  clean up backups or replace the existing pending upload cleanup.

## Apply or schedule the cleanup

If the report matches your expectations, run

```sh
php -d register_argc_argv=1 app/scripts/cleanup_orphaned_files.php --apply
```

Each run performs a fresh scan. In apply mode the counts describe completed
removals. A failure can leave partial progress. Check storage and database
availability, then run the report again before retrying. Exit status 0 means
success, 1 indicates an operational failure or a busy lock, and 2 indicates
invalid or unavailable command-line arguments. If the command stops with a
generic error, check the PHP CLI error log for the exception class and message.

Schedule both reports and deletions **outside the backup window**. The command
holds the backup lock for the entire scan. A scheduled backup that starts
during the scan fails immediately without waiting for the lock.

For a weekly report, adapt the paths in this example crontab entry and
monitor the output and exit status. Add `--apply` only if you intend to
authorize recurring deletion.

```cron
15 3 * * 0 /usr/bin/php -d register_argc_argv=1 /srv/teampass/app/scripts/cleanup_orphaned_files.php
```
