// Decisions of the page of the backups: the place of the copies, the files, what a restore asks for.
// Nothing here touches the DOM nor the server, so the tests run in Node.

/** Where the copies can leave to, with the icon of each place. */
export const PLACES = { local_directory: 'i-lucide-hard-drive', sftp: 'i-lucide-server', webdav: 'i-lucide-cloud', s3: 'i-lucide-database' }

/** Lists of files: how each one is read and emptied (backups.queries.php). */
export const LISTS = {
  scheduled: { read: 'scheduled_list_backups', drop: 'scheduled_delete_backup', scope: 'scheduled' },
  hand: { read: 'onthefly_list_backups', drop: 'onthefly_delete_backup', scope: '' },
  away: { read: 'externalized_list_backups', drop: 'externalized_delete_backup', scope: 'externalized' }
}

/**
 * Wait for the connected users check. Only trim the key to check for an empty input.
 *
 * @param {string} key Key entered by the administrator
 * @param {string} comment Optional note
 * @param {boolean} documents Include attachments and avatars
 * @param {Array<object>|null} people Other connected users, null until known
 * @returns {object|null} Payload for onthefly_backup, or null until ready
 */
export function manualBackupRequest (key, comment, documents, people) {
  if (key.trim() === '' || people?.length !== 0) return null
  return { encryptionKey: key, comment, include_documents: documents ? 1 : 0 }
}

/** Secrets of a place, with where the server says that it holds one. */
const SECRETS = {
  sftp_password: ['sftp', 'has_password'],
  sftp_private_key: ['sftp', 'has_private_key'],
  sftp_private_key_passphrase: ['sftp', 'has_private_key_passphrase'],
  webdav_password: ['webdav', 'has_password'],
  s3_secret_key: ['s3', 'has_secret_key']
}

/**
 * @param {object} settings Settings of the copies, from externalized_get_settings
 * @returns {object} What the form of the place holds. A secret stored never comes back
 */
export const placeForm = ({ destination_type: type, target_dir: folder, sftp, webdav, s3 }) => ({
  destination_type: type,
  target_dir: folder,
  allow_http: webdav.allow_http === 1,
  sftp_host: sftp.host,
  sftp_port: String(sftp.port || 22),
  sftp_host_key_sha256: sftp.host_key_sha256,
  sftp_username: sftp.username,
  sftp_auth_type: sftp.auth_type || 'password',
  webdav_url: webdav.url,
  webdav_username: webdav.username,
  s3_endpoint: s3.endpoint,
  s3_region: s3.region || 'us-east-1',
  s3_bucket: s3.bucket,
  s3_access_key: s3.access_key,
  s3_path_style: String(s3.path_style),
  ...Object.fromEntries(Object.keys(SECRETS).map(name => [name, '']))
})

/** @param {object} settings Settings of the copies @returns {Array<string>} The secrets already stored */
export const keptSecrets = settings => Object.entries(SECRETS).filter(([, [place, held]]) => settings[place][held]).map(([name]) => name)

/**
 * What is sent to save the place. The server writes everything at once: what this form does not hold goes back as it is.
 *
 * @param {object} settings Settings of the copies, just read
 * @param {object} form From placeForm()
 * @param {boolean} on The copies are made
 * @returns {object}
 */
export const placeRequest = (settings, form, on) => ({
  ...Object.fromEntries(['run_after_scheduled', 'schedule_enabled', 'schedule_frequency', 'schedule_time', 'schedule_dow', 'schedule_dom', 'backup_format', 'include_documents', 'retention_days', 'retention_count', 'retry_attempts', 'retry_delay_seconds'].map(name => [name, settings[name]])),
  ...form,
  allow_http: form.allow_http ? 1 : 0,
  enabled: on ? 1 : 0
})

/** @param {object} file File of a list @returns {boolean} It holds the attached files */
export const hasPapers = ({ backup_type: type }) => ['db_documents', 'database_documents'].includes(type)

/** States of a restore verification: icon, colour and text of each. */
const PROOFS = {
  ok: ['i-lucide-shield-check', 'text-success', 'pilot_verify_ok'],
  failed: ['i-lucide-shield-alert', 'text-error', 'pilot_verify_failed'],
  pending: ['i-lucide-loader-circle', 'text-primary', 'pilot_verify_pending'],
  none: ['i-lucide-shield', 'text-muted', 'pilot_verify_none']
}

/**
 * What the restore verification of a backup says. Only the nightly backups are verified.
 *
 * @param {object} file File of a list
 * @param {object} texts Texts of the page
 * @param {Function} when Seconds => date as it is read
 * @returns {{state: string, icon: string, tone: string, line: string}|null} Null when the list is not verified
 */
export function proofOf (file, texts, when) {
  if (!file.verification) return null
  const state = PROOFS[file.verification.state] ? file.verification.state : 'none'
  const [icon, tone, text] = PROOFS[state]
  return { state, icon, tone, line: texts[text].replaceAll('#at#', () => when(file.verification.at)).replaceAll('#why#', () => file.verification.why ?? '').trim() }
}

/** @param {string} name Backup of this server @returns {string} Name of its copy elsewhere (tpBackupCopyScheduledArchive) */
export const copyOf = name => name.replace(/^scheduled-/, 'externalized-')

/**
 * Name a file is sent with. The restore reads the level of the database in it, the rest is not kept.
 *
 * @param {string} name Name on the computer
 * @param {string} random Random part
 * @returns {string|null} Null when it is not a backup
 */
export function sentName (name, random) {
  const end = name.split('.').pop().toLowerCase()
  if (!name.includes('.') || !['sql', 'tpbackup'].includes(end)) return null
  const level = name.match(/-sl(\d+)(?!\d)/)
  return `${random}${level ? level[0] : ''}.${end}`
}

/**
 * @param {{list: string, name: string, operation: number}} source File to go back to: of a list, or sent from the computer
 * @param {string} key Key typed, may be empty
 * @returns {object} What prepare_restore_cli takes
 */
export function restoreRequest ({ list, name, operation }, key) {
  if (operation) return { operation_id: operation, encryptionKey: key }
  const { scope } = LISTS[list]
  // The nightly backups use the key of the server: another one is only typed after a move
  return { serverScope: scope, serverFile: name, ...(scope === '' ? { encryptionKey: key } : { overrideKey: key }) }
}
