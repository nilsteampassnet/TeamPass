// What the server checks before an upgrade (upgrade_ajax.php, step1) or an installation, in words.
// `command` tells that the fix sent by the server can be run as it is. `group` is the title under
// which a check that passed is listed.

const PHP_INI = 'Change it in the configuration of PHP, then restart PHP.'
const EXTENSION = 'Install this PHP extension, then restart PHP.'

const folder = (name, say) => ({ name, say, command: true, group: 'Folders and files' })
const extension = name => ({ name: `PHP extension ${name}`, say: EXTENSION, group: 'PHP' })

export const CHECKS = {
  'setup-secrets': folder('secrets cannot be written', 'The encryption key is created there.'),
  'upg-chk-settings': folder('app/config/settings.php cannot be written', 'It holds the encrypted database credentials.'),
  'upg-chk-config': folder('app/config cannot be written', 'The configuration is written there, during installations and upgrades only.'),
  'upg-chk-csrfp-libs': folder('app/includes/libraries/csrfp/libs cannot be written', 'The configuration of the CSRF protection is written there.'),
  'upg-chk-csrfp-log': folder('app/includes/libraries/csrfp/log cannot be written', 'The CSRF protection writes its log there.'),
  'upg-chk-avatars': folder('public/assets/avatars cannot be written', 'Only needed for the pictures of the users.'),
  'upg-chk-files': folder('storage/files cannot be written', 'Used by the background tasks and the backups.'),
  'upg-chk-upload': folder('storage/upload cannot be written', 'Only needed for the attachments.'),
  'upg-chk-backups': folder('storage/backups cannot be written', 'Used by the backups made before some changes of the database.'),
  'upg-chk-storage-writable': folder('storage cannot be written', 'PHP creates folders there while TeamPass is running.'),
  'upg-chk-secrets-readable': folder('secrets cannot be read', 'It holds the encryption key.'),
  'upg-chk-app-safe': folder('app can be modified by the web server', 'Security advice: the code should be read-only for PHP. This does not prevent the upgrade.'),
  'upg-chk-public-safe': folder('public can be modified by the web server', 'Security advice: it should be read-only for PHP. This does not prevent the upgrade.'),
  'upg-chk-openssl': extension('openssl'),
  'upg-chk-mbstring': extension('mbstring'),
  'upg-chk-bcmath': extension('bcmath'),
  'upg-chk-xml': extension('xml'),
  'upg-chk-curl': extension('curl'),
  'upg-chk-exec-time': { group: 'PHP', name: 'PHP time limit', say: `max_execution_time must be 30 seconds or more. ${PHP_INI}` },
  'upg-chk-php-version': { group: 'PHP', name: 'PHP version', say: 'PHP is too old for this release.' },
  'upg-chk-mysql-version': { group: 'Database', name: 'Database server version', say: 'MySQL or MariaDB is too old for this release. Upgrade the database server first.' },
  'upg-chk-db-engine': { group: 'Database', name: 'Tables that do not use InnoDB', say: 'Convert each one with ALTER TABLE <table> ENGINE=InnoDB;', detail: true },
  'upg-chk-encrypt-key': { group: 'TeamPass', name: 'Encryption key', say: 'The key file is missing from the secrets folder, or PHP cannot read it.' },
  'upg-chk-tasks': { group: 'TeamPass', name: 'Background tasks are running', say: 'Wait a few minutes until they finish, then check again.' },
  'upg-chk-passwords': { group: 'TeamPass', name: 'Older password hashes', say: 'Some accounts still have one. This does not prevent the upgrade.' },
  'upg-chk-posix': { group: 'PHP', name: 'PHP extension posix', say: 'Needed by the live updates (WebSocket).' },
  'upg-chk-pcntl': { group: 'PHP', name: 'PHP extension pcntl', say: 'Needed by the live updates (WebSocket).' },
  'upg-chk-opcache': { group: 'PHP', name: 'OPcache', say: 'Strongly recommended, with 128 MB or more: the pages are served faster.' },
  'upg-chk-fpm': { group: 'PHP', name: 'PHP-FPM', say: 'Recommended with many users.' },
  'upg-chk-apcu': { group: 'PHP', name: 'APCu', say: 'Keeps the settings in memory.' },
  'upg-chk-redis': { group: 'PHP', name: 'Redis', say: 'Only useful to keep the sessions there.' }
}

// Security advice: shown with the problems, although it blocks nothing
const ADVICE = ['upg-chk-app-safe', 'upg-chk-public-safe']

/**
 * @param {Array<{id: string, status: string, fix: *, found: *}>} checks Answer of the server
 * @param {string} root Folder of TeamPass, where the commands are run
 * @returns {{blocking: object[], advice: object[], options: object[], good: object[], commands: string}}
 */
export function sortChecks (checks, root) {
  const all = checks.map(({ id, status, fix, found }) => {
    const known = CHECKS[id] ?? { name: id, say: '', group: 'TeamPass' }
    return { id, status, name: known.name, group: known.group, say: known.say, found: typeof found === 'string' ? found : '', detail: known.detail && fix ? String(fix) : '', fix: known.command && fix ? String(fix) : '' }
  })
  const blocking = all.filter(({ status }) => status === 'error')
  const advice = all.filter(({ id, status }) => status === 'warning' && ADVICE.includes(id))
  const options = all.filter(({ id, status }) => ['warning', 'info'].includes(status) && !ADVICE.includes(id))
  const fixes = [...blocking, ...advice].map(({ fix }) => fix).filter(fix => fix !== '')
  return {
    blocking,
    advice,
    options,
    good: all.filter(({ status }) => status === 'ok'),
    commands: fixes.length > 0 ? [`cd '${root.replaceAll("'", "'\\''")}'`, ...fixes].join('\n') : ''
  }
}

const GROUPS = ['Folders and files', 'PHP', 'Database', 'TeamPass']

/**
 * @param {object[]} checks Checks that passed
 * @returns {Array<{name: string, checks: object[]}>} The same ones under their titles, none empty
 */
export const byGroup = checks => GROUPS
  .map(name => ({ name, checks: checks.filter(({ group }) => group === name) }))
  .filter(group => group.checks.length > 0)

/** Name of a check that passed: the names above say what is wrong. */
export const goodName = name => name.replace(/ cannot be (written|read)$| can be modified by the web server$/, '')
  .replace('Background tasks are running', 'Background tasks')
  .replace('Tables that do not use InnoDB', 'Tables in InnoDB')
  .replace('Older password hashes', 'Password hashes')
