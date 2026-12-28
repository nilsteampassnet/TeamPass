// Restoration assistant, without its display. The page prepares the restoration; the rest is done by
// commands run on the server (app/scripts/disaster-recovery.php). The page shows the next one, and
// follows its result through the public state of the job (public/install/recovery.php).

export const RECOVERY_STEPS = [
  { id: 'code', name: 'Authorization' },
  { id: 'kit', name: 'Backup and database' },
  { id: 'restore', name: 'Restoration' },
  { id: 'publish', name: 'Publication' },
  { id: 'finish', name: 'Going live' }
]

const REAUTHORIZE = ['OPERATOR_CODE_REQUIRED', 'OPERATOR_CODE_EXPIRED', 'OPERATOR_AUTHORIZATION_REQUIRED']
const DAMAGED = 'This file is damaged, or was not made by TeamPass.'
const ERRORS = {
  HTTPS_REQUIRED: 'Use HTTPS, or an SSH tunnel to this server, to send these secrets.',
  CSRF_INVALID: 'The page is too old, or the files are larger than what this server accepts. Load the page again; for large files, use storage/recovery/incoming/.',
  OPERATOR_CODE_REQUIRED: 'The restoration is not allowed on this server yet. Run the command, then enter its code.',
  OPERATOR_CODE_EXPIRED: 'The code has expired. Run the command again, then enter the new code.',
  OPERATOR_AUTHORIZATION_REQUIRED: 'A newer code was created on the server. Run the command again, then enter the new code.',
  OPERATOR_CODE_INVALID: 'This code is not the right one. Check it, or run the command again to get a new one.',
  OPERATOR_CODE_UNREADABLE: 'The code was created by another account, and PHP cannot read it. Correct the owner of storage/recovery, then run the command exactly as it is shown.',
  ARCHIVE_INPUT_INVALID: 'One of the two files was not received, or was not found in storage/recovery/incoming/.',
  ARCHIVE_AUTHENTICATION_FAILED: 'One of the two files cannot be opened: its passphrase or its key is not the right one, or the file is damaged.',
  ARCHIVE_INVALID: DAMAGED,
  MANIFEST_INVALID: DAMAGED,
  RECOVERY_ARCHIVE_INVALID: 'The Recovery Package is damaged.',
  RECOVERY_FORMAT_UNSUPPORTED: 'This file is not a Recovery Package this release can read.',
  RECOVERY_CONTENTS_INVALID: 'The Recovery Package is incomplete.',
  MASTER_KEY_INVALID: 'The Recovery Package does not hold a valid encryption key.',
  MASTER_KEY_DATABASE_MISMATCH: 'The key of the Recovery Package is not the one of this backup. Use the two files of the same instance.',
  BACKUP_HAS_WARNINGS: 'This backup was made with warnings, so it may be incomplete. Use another one.',
  DOCUMENTS_INCOMPLETE: 'Documents were already missing when this backup was made. Use another one.',
  DATABASE_CHECKSUM_REQUIRED: 'This backup has no checksum of its database, so it cannot be verified. Use another one.',
  SOURCE_VERSION_UNSUPPORTED: 'This backup comes from a version older than 3.2.2, which cannot be restored here.',
  DOWNGRADE_NOT_SUPPORTED: 'This backup comes from a version newer than the files of this server. Install the files of that version first.',
  RECOVERY_SPACE_INSUFFICIENT: 'A file is too large, or there is not enough free space on the server.',
  RECOVERY_ALREADY_RUNNING: 'Another restoration operation is running. Wait for its end.',
  RECOVERY_ALREADY_PREPARED: 'A restoration is already prepared on this server. Its number is in storage/recovery/pending.json: go on with it, or give it up with the option --discard.',
  RECOVERY_DESTINATION_UNWRITABLE: 'PHP cannot write in a destination folder. Check the permissions of the configuration, secrets, upload, attachments and avatars folders.',
  RECOVERY_DIRECTORY_UNWRITABLE: 'PHP cannot create or read a folder of the restoration. Check the permissions of storage/recovery.',
  RECOVERY_PATH_INVALID: 'A folder of the restoration holds a link or a file that is not expected there. Only the links of the official Docker image are accepted.',
  TARGET_ALREADY_INSTALLED: 'TeamPass is already installed here. A restoration needs new files, never installed.',
  TARGET_DATA_NOT_EMPTY: 'This server already holds TeamPass data: a key, documents or avatars. A restoration needs new files.',
  TARGET_DATABASE_CONFIG_INVALID: 'The settings of the database are not valid.',
  TARGET_DATABASE_UNREACHABLE: 'The database cannot be reached. Check its server, name, login and password.',
  TARGET_DATABASE_NOT_EMPTY: 'This database is not empty. Create another one for the restoration.',
  TARGET_DATABASE_VERSION_UNSUPPORTED: 'This database server is too old for this release.',
  TARGET_HTTPS_URL_REQUIRED: 'The address must start with https://.',
  RECOVERY_ACTIVATION_FAILED: 'The publication stopped before its end.',
  RECOVERY_CRYPTO_VERIFICATION_TIMEOUT: 'A part of the passwords took too long to check. What was checked is kept.',
  ITEM_DECRYPTION_FAILED: 'A password of the backup cannot be decrypted with the restored keys.',
  UPGRADE_FAILED: 'The upgrade of the restored database failed.',
  RECOVERY_INPUT_CHANGED: 'The files of the restoration, or those of TeamPass, have changed since they were checked.'
}

/** @returns {{text: string, code: string}} What went wrong, and the code to give to the support */
export const recoveryError = code => ({ text: ERRORS[code] ?? 'The operation stopped. The terminal and the documentation say more about this code.', code })

/** @param {object} config Data written by recovery_v2.php */
export const createRecoveryState = config => ({
  screen: config.closed ? 'closed' : config.initial ? 'job' : config.authorized ? 'kit' : 'code',
  busy: false,
  error: null,
  operator: '',
  backup: { file: null, server: '', password: '' },
  kit: { file: null, server: '', password: '' },
  target: { host: 'localhost', port: '3306', database: '', user: '', password: '', url: config.url ?? '' },
  job: config.initial ?? null,
  // Given up on the server, or removed
  gone: false,
  // The two choices that must be made here before their command is shown
  acceptKey: false,
  reviewed: false
})

const encryptionOf = job => typeof job.encryption?.tp_key_status === 'string' ? job.encryption : null

/**
 * What to show for a job, and the only command to run now.
 *
 * @param {object} job Public state of the job
 * @param {{command: string, cleanup: string|null, cleanupContainer: string|null}} config
 * @param {{acceptKey: boolean, reviewed: boolean}} choices
 */
export function recoveryView (job, config, choices) {
  const order = (action, more = '') => `${config.command} --${action}=${job.id}${more}`
  const { status } = job
  const resumed = status === 'resumed'
  const published = resumed || status === 'complete'
  const cleaning = published && job.cleanup_pending === true
  const encryption = encryptionOf(job)
  const badKey = encryption?.tp_key_status === 'unusable'
  const askKey = badKey && !job.unusable_tp_key_acknowledged_at

  const review = job.permissions ?? { status: 'not_checked' }
  const manual = review.status === 'manual'
  const commands = Array.isArray(review.commands) ? review.commands : []
  const rights = review.status === 'passed' || manual
  const confirmed = !manual || Number.isInteger(review.manual_acknowledged_at)
  const final = resumed && rights && confirmed && !cleaning

  const screen = cleaning || ['verified', 'activating'].includes(status) ? 'publish' : published ? 'finish' : 'restore'
  let command = ''
  if (screen === 'restore' && ['prepared', 'verifying'].includes(status)) {
    command = order('run')
  } else if (screen === 'publish' && (!askKey || choices.acceptKey)) {
    command = order('activate', badKey ? ' --acknowledge-unusable-tp-key' : '')
  } else if (screen === 'finish' && !final) {
    if (review.status === 'issues') {
      command = commands.length > 0 ? ['(', 'set -e', ...commands, order('check-permissions'), ')'].join('\n') : ''
    } else if (!rights) {
      command = order('check-permissions')
    } else if (!manual || choices.reviewed) {
      command = order('resume', manual ? ' --acknowledge-manual-permissions' : '')
    }
  }

  return {
    screen,
    command,
    // Phase of the last screen: rights, resume, final
    phase: final ? 'final' : rights ? 'resume' : 'rights',
    final,
    cleaning,
    encryption,
    badKey,
    askKey: askKey && screen === 'publish',
    // Findings without any command: to be corrected by hand
    byHand: screen === 'finish' && review.status === 'issues' && commands.length === 0,
    issues: review.issues ?? 0,
    askReview: screen === 'finish' && manual && !final,
    recheck: order('check-permissions'),
    // Until the publication, the job keeps the password of the database and the keys on the disk
    discard: published ? '' : order('discard'),
    stopped: status === 'failed' || (['verifying', 'activating'].includes(status) && !!job.error),
    cleanup: (review.manual_reason === 'container' ? config.cleanupContainer : config.cleanup) || ''
  }
}

/** Lines of the screen “Restoration”. */
export function recoveryRows (job) {
  const { status } = job
  const encryption = encryptionOf(job)
  const imported = ['verifying', 'verified'].includes(status)
  const failedLater = status === 'failed' && encryption !== null
  const versions = job.plan.source_version === job.plan.target_version ? 'Import the database' : `Import the database, and upgrade it from ${job.plan.source_version} to ${job.plan.target_version}`
  return [
    { name: 'Check the files', status: 'done', text: `${job.tables} tables, ${job.documents} documents` },
    {
      name: versions,
      status: imported || failedLater ? 'done' : status === 'failed' ? 'stopped' : ['importing', 'upgrading'].includes(status) ? 'current' : 'waiting',
      text: { importing: 'Importing', upgrading: 'Upgrading' }[status]
    },
    {
      name: 'Check the encryption',
      status: failedLater ? 'stopped' : status === 'verifying' ? job.error ? 'stopped' : 'current' : status === 'verified' ? 'done' : 'waiting',
      text: encryption ? `${encryption.checked_items} of ${encryption.total_items} passwords` : undefined
    }
  ]
}

/** @param {number} bytes */
const size = bytes => `${Math.floor(bytes / 1048576)} MB`

/**
 * What is missing or wrong before the preparation.
 *
 * @param {object} state
 * @param {{file: number, total: number}} limits Sizes accepted by PHP, 0 without limit
 * @returns {string[]}
 */
export function recoveryProblems ({ backup, kit, target }, limits) {
  const problems = []
  const total = (backup.server.trim() ? 0 : backup.file?.size ?? 0) + (kit.server.trim() ? 0 : kit.file?.size ?? 0)
  for (const [name, source, extension] of [['backup', backup, 'tpbackup'], ['Recovery Package', kit, 'tprecovery']]) {
    const typed = source.server.trim()
    if (typed === '' && source.file === null) {
      problems.push(`Choose the ${name}, or give its name in storage/recovery/incoming/.`)
    } else if (typed !== '' && !new RegExp(`^[a-zA-Z0-9_.-]+\\.${extension}$`).test(typed)) {
      problems.push(`The name of the ${name} must end with .${extension}, without any folder, space or accent.`)
    } else if (typed === '' && limits.file > 0 && source.file.size > limits.file) {
      problems.push(`The ${name} is larger than what this server accepts (${size(limits.file)}). Put it in storage/recovery/incoming/ and give its name.`)
    }
  }
  if (problems.length === 0 && limits.total > 0 && total > limits.total) {
    problems.push(`The two files together are larger than what this server accepts (${size(limits.total)}). Put the backup in storage/recovery/incoming/ and give its name.`)
  }
  if (kit.password === '') {
    problems.push('Enter the passphrase of the Recovery Package.')
  }
  for (const [field, name] of [['host', 'server'], ['database', 'name'], ['user', 'login']]) {
    if (target[field].trim() === '') {
      problems.push(`Enter the ${name} of the database.`)
    }
  }
  if (!/^\d+$/.test(target.port.trim()) || Number(target.port) < 1 || Number(target.port) > 65535) {
    problems.push('The port must be a number between 1 and 65535.')
  }
  if (!/^https:\/\/[^/\s]/i.test(target.url.trim())) {
    problems.push('The web address must start with https://.')
  }
  return problems
}

/**
 * @param {object} state Reactive object of createRecoveryState()
 * @param {object} config Data written by recovery_v2.php
 * @param {object} env post(data) returning the answer of createPost(), formData()
 */
export function createRecoveryFlow (state, config, env) {
  /** @returns {Promise<{result: object|null, code: string}>} */
  const send = async values => {
    const data = env.formData()
    for (const [name, value] of Object.entries({ ...values, csrf: config.csrf })) {
      data.set(name, value)
    }
    const answer = await env.post(data)
    if (answer.kind === 'ok' && answer.body.success) {
      return { result: answer.body.result, code: '' }
    }
    return { result: null, code: typeof answer.body?.error === 'string' ? answer.body.error : { network: 'NO_ANSWER', timeout: 'NO_ANSWER' }[answer.kind] ?? `HTTP_${answer.status}` }
  }

  const fail = code => {
    state.error = {
      NO_ANSWER: { text: 'The server did not answer.', code: '' },
      HTTP_413: { text: 'The web server refused the files: they are too large. Put them in storage/recovery/incoming/ and give their names.', code: '' }
    }[code] ?? recoveryError(code)
  }

  const show = job => {
    if (state.job?.id !== job.id) {
      Object.assign(state, { acceptKey: false, reviewed: false })
    }
    Object.assign(state, { job, screen: 'job', gone: false, error: null })
  }

  const alone = action => async () => {
    if (state.busy) {
      return
    }
    state.busy = true
    state.error = null
    try {
      await action()
    } finally {
      state.busy = false
    }
  }

  const view = () => recoveryView(state.job, config, state)
  const read = async quiet => {
    const { result, code } = await send({ action: 'status' })
    if (result) {
      show(result)
    } else if (code === 'RECOVERY_JOB_INVALID') {
      state.gone = true
    } else if (!quiet) {
      fail(code)
    }
  }

  return {
    unlock: alone(async () => {
      if (state.operator.trim() === '') {
        state.error = { text: 'Enter the code printed by the command.', code: '' }
        return
      }
      const { result, code } = await send({ action: 'unlock', operator: state.operator.trim() })
      if (result) {
        Object.assign(state, { operator: '', screen: 'kit' })
      } else {
        fail(code)
      }
    }),
    prepare: alone(async () => {
      const problems = recoveryProblems(state, config.limits)
      if (problems.length > 0) {
        state.error = { text: problems.join('\n'), code: '' }
        return
      }
      const { backup, kit, target } = state
      const values = { action: 'prepare', kit_password: kit.password, backup_password: backup.password, ...target, port: target.port.trim(), url: target.url.trim() }
      for (const [name, source] of Object.entries({ backup, kit })) {
        if (source.server.trim() !== '') {
          values[`${name}_server`] = source.server.trim()
        } else {
          values[name] = source.file
        }
      }
      const { result, code } = await send(values)
      if (result) {
        backup.password = kit.password = target.password = ''
        show(result)
      } else {
        fail(code)
        if (REAUTHORIZE.includes(code)) {
          // The rest of the form is kept for the way back
          state.screen = 'code'
        }
      }
    }),
    refresh: alone(() => read(false)),
    /** Follows the command that runs in the terminal. After the last one, the server may have removed this page. */
    follow: async () => {
      if (state.busy || state.screen !== 'job' || state.gone || state.job.status === 'failed' || view().final) {
        return
      }
      state.busy = true
      try {
        await read(true)
      } finally {
        state.busy = false
      }
    },
    back: () => { Object.assign(state, { screen: 'code', error: null }) }
  }
}
