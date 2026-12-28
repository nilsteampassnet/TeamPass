// Upgrade assistant, without its display. The server keeps the checkpoint and only accepts the next
// operation (UpgradeWizardCheckpoint): this file follows it and never decides to replay a script.
import { sortChecks } from './checks.js'
import { explain } from './request.js'
import { migrateUsers } from './users.js'

const AJAX = 'upgrade_ajax.php'
const STATUS = 'upgrade_scripts_manager.php'
const USERS = 'upgrade_run_3.0.0_users.php'
const PAUSE = 2000
const STATUS_TRIES = 5
const REVISION = /^[0-9a-f]{32}$/
// The outcome is unknown: the server is asked where it is
const UNSURE = answer => ['timeout', 'network', 'parse'].includes(answer.kind) || [502, 503, 504].includes(answer.status)

export const STEPS = [
  { id: 'login', name: 'Sign in' },
  { id: 'check', name: 'Checks' },
  { id: 'backup', name: 'Backup' },
  { id: 'run', name: 'Upgrade' },
  { id: 'finish', name: 'Back in service' }
]

/**
 * @param {object} config Data written by upgrade_v2.php
 * @returns {object}
 */
export const createUpgradeState = config => ({
  screen: config.finish ? 'finish' : config.moveFiles ? 'move' : 'login',
  busy: false,
  error: null,
  login: '',
  pw: '',
  url: config.url,
  // Paths of the server, known once signed in
  root: '',
  secrets: '',
  checks: null,
  dump: '',
  agreed: false,
  maintenance: true,
  keepTables: true,
  // Upgrade itself
  running: false,
  doing: '',
  waiting: false,
  checkpoint: null,
  stopped: null,
  asking: false,
  done: false,
  already: false,
  codes: [],
  notices: []
})

/** The scripts of every page are loaded from this address: a wrong one closes TeamPass to everybody. */
export function isAddress (text) {
  try {
    return /^https?:\/\//i.test(text.trim()) && new URL(text.trim()).hostname !== ''
  } catch {
    return false
  }
}

/**
 * Lines of the progress: the scripts of the plan, grouped by version.
 *
 * @param {Array<{name: string, size: number}>} groups Groups of the plan, in order
 * @param {object} state
 * @returns {{rows: object[], done: number, total: number}}
 */
export function progress (groups, state) {
  const scripts = groups.reduce((sum, { size }) => sum + size, 0)
  const phase = state.checkpoint?.phase
  const done = state.done ? scripts + 1 : ['categories', 'users', 'users_active', 'finalize'].includes(phase) ? scripts : phase === 'manifest' ? state.checkpoint.index : 0
  let seen = 0
  const rows = [...groups, { name: 'Final tasks', size: 1 }].map(({ name, size }) => {
    const from = seen
    seen += size
    const current = done >= from && done < seen
    return {
      name,
      size,
      done: Math.min(Math.max(done - from, 0), size),
      status: done >= seen ? 'done' : current && state.stopped !== null ? 'stopped' : current && state.checkpoint !== null ? 'current' : 'waiting'
    }
  })
  return { rows, done, total: scripts + 1 }
}

/**
 * @param {object} state Reactive object of createUpgradeState()
 * @param {object} config Data written by upgrade_v2.php
 * @param {object} env post, wait, encryptPassword, base64, leave, toText
 */
export function createUpgradeFlow (state, config, env) {
  let csrf = ''
  let proof = ''
  let info = ''
  let revision = ''

  const fail = answer => { state.error = explain(answer) }
  const call = (data, file = AJAX) => env.post(file, { ...data, upgrade_csrf: csrf })
  const succeeded = answer => answer.kind === 'ok' && answer.body.error === ''

  /** One request at a time, and the error of the previous one goes away. */
  const alone = action => async (...values) => {
    if (state.busy || state.running) {
      return
    }
    state.busy = true
    state.error = null
    try {
      await action(...values)
    } finally {
      state.busy = false
    }
  }

  const address = () => state.url.trim().replace(/\/+$/, '')

  const readServer = async () => {
    const answer = await call({ type: 'step1', abspath: state.root, fullurl: address() })
    if (answer.kind !== 'ok' || !Array.isArray(answer.body.checks)) {
      return fail(answer)
    }
    state.checks = sortChecks(answer.body.checks, state.root)
  }

  const signIn = async () => {
    if (state.login === '' || state.pw === '') {
      state.error = { text: 'Enter the login and the password of an administrator.', excerpt: '' }
      return
    }
    const answer = await env.post(AJAX, { type: 'step0', login: state.login, pwd: env.encryptPassword(state.pw) })
    if (!succeeded(answer)) {
      state.error = answer.kind === 'ok' ? { text: answer.body.error === 'User is not allowed' ? 'These credentials are not those of an administrator.' : answer.body.error, excerpt: '' } : explain(answer)
      return
    }
    csrf = answer.body.csrf
    proof = answer.body.proof
    info = answer.body.info
    state.root = answer.body.root
    state.secrets = answer.body.secrets
    state.pw = ''
    state.screen = 'check'
    await readServer()
  }

  const backup = async () => {
    const answer = await call({ type: 'perform_database_dump' })
    if (succeeded(answer) && answer.body.filename) {
      state.dump = `storage/files/${answer.body.filename}`
    } else {
      fail(answer)
    }
  }

  // --- The upgrade -------------------------------------------------------------------------------

  const stop = (title, text, { excerpt = '', restart = '' } = {}) => {
    state.stopped = { title, text, excerpt, restart }
  }

  const context = checkpoint => checkpoint.file ? `${checkpoint.file} (${checkpoint.operation}, batch ${checkpoint.batch})` : checkpoint.operation

  /** `answer`: what the script said before the server was asked where it is. */
  const block = (checkpoint, answer = null) => {
    const said = answer === null ? '' : explain(answer).excerpt
    const excerpt = [checkpoint?.operation === undefined ? '' : context(checkpoint), said].filter(line => line !== '').join('\n')
    if (checkpoint?.phase) {
      state.checkpoint = checkpoint
    }
    const restart = REVISION.test(checkpoint?.restartRevision) ? checkpoint.restartRevision : ''
    if (checkpoint?.state === 'review') {
      stop('The server did not confirm a script', 'It was not run again, so that no change is applied twice. Read the logs of PHP and of the web server before you go on.', { excerpt, restart })
    } else if (checkpoint?.state === 'ready' && answer !== null) {
      stop('A script does not finish', 'It was sent twice, and the server recorded nothing. Read the logs of PHP and of the web server, correct the cause, then go on.', { excerpt })
    } else if (checkpoint?.state === 'idle') {
      stop('No upgrade has been started', 'Go back to the backup, then start the upgrade.')
    } else {
      stop('The next step is not known', 'Read the logs of PHP and of the web server before you go on.', { excerpt, restart })
    }
  }

  const interrupt = (answer, what) => {
    const { text, excerpt } = explain(answer)
    stop('The upgrade has stopped', `${text} Read the logs of PHP and of the web server, then ask where the upgrade is.`, { excerpt: excerpt === '' ? what : `${what}\n${excerpt}` })
  }

  /** Waits for the server to say where it is. @returns {Promise<object|null>} The next checkpoint to run */
  const locate = async (previous, retries, lost = null) => {
    for (let failures = 0; ;) {
      const answer = await env.post(STATUS, { upgrade_csrf: csrf, upgrade_status_proof: proof }, 5000)
      const checkpoint = answer.kind === 'ok' ? answer.body : null
      if (checkpoint === null || !['ready', 'busy', 'idle', 'review'].includes(checkpoint.state)) {
        if (previous === null || answer.status === 403 || failures++ >= STATUS_TRIES) {
          state.waiting = false
          interrupt(answer, 'Status of the upgrade')
          return null
        }
      } else if (checkpoint.state !== 'busy') {
        state.waiting = false
        // Nothing was written by the last request: it is sent once more, not twice
        if (checkpoint.state !== 'ready' || (previous?.revision === checkpoint.revision && retries.count++ >= 1)) {
          block(checkpoint, lost)
          return null
        }
        return checkpoint
      } else {
        failures = 0
        state.waiting = true
      }
      await env.wait(PAUSE)
    }
  }

  const operation = checkpoint => {
    switch (checkpoint.phase) {
      case 'conversion':
        return { type: 'step3', prefix_before_convert: state.keepTables }
      case 'finalize':
        return { type: 'step5', url_path: address() }
      default:
        return {
          type: checkpoint.operation,
          start: checkpoint.start,
          total: checkpoint.start,
          nb: 1000,
          session_salt: config.sessionSalt,
          info: checkpoint.operation === 'user_id' ? info : ''
        }
    }
  }

  const DOING = { conversion: 'Converting the database to UTF-8', categories: 'Updating the folders', finalize: 'Writing the configuration' }

  /** What the final tasks say, when the administrator has something to do. */
  const readReport = encoded => {
    try {
      return JSON.parse(env.base64.decode(encoded))
        .filter(({ html }) => html.includes('text-danger') || html.includes('<b>'))
        .map(({ html }) => env.toText(html).trim())
    } catch {
      return []
    }
  }

  /** The keys of the users. @returns {Promise<object|null>} The next checkpoint */
  const treatUsers = async () => {
    let last = null
    const isDone = await migrateUsers({
      base64: env.base64,
      batch: config.batch,
      info,
      tell: text => { state.doing = text },
      codes: list => { state.codes = list },
      send: async data => {
        last = await env.post(USERS, { ...data, upgrade_csrf: csrf, revision })
        const next = last.body?.checkpoint
        if (!succeeded(last) || !['0', '1'].includes(last.body.finish) || next?.phase !== 'users_active' || !REVISION.test(next.revision)) {
          return null
        }
        revision = next.revision
        return last.body
      }
    })
    if (isDone) {
      last = await call({ type: 'wizard_users_done', revision })
      if (succeeded(last) && last.body.checkpoint?.phase === 'finalize') {
        return last.body.checkpoint
      }
    }
    interrupt(last, USERS)
    return null
  }

  const follow = async first => {
    let checkpoint = first
    const retries = { count: 0 }
    while (checkpoint !== null) {
      if (checkpoint?.state !== 'ready' || !REVISION.test(checkpoint.revision)) {
        return block(checkpoint)
      }
      state.checkpoint = checkpoint
      revision = checkpoint.revision
      if (checkpoint.phase === 'complete') {
        state.done = true
        return
      }
      if (checkpoint.phase === 'prepare') {
        state.screen = 'backup'
        return
      }
      if (checkpoint.phase === 'users') {
        checkpoint = await treatUsers()
        continue
      }
      state.doing = DOING[checkpoint.phase] ?? context(checkpoint)
      const answer = await call({ ...operation(checkpoint), revision }, checkpoint.file)
      if (succeeded(answer) && answer.body.checkpoint) {
        if (checkpoint.phase === 'finalize') {
          state.notices = readReport(answer.body.info)
        }
        retries.count = 0
        checkpoint = answer.body.checkpoint
      } else if (UNSURE(answer)) {
        checkpoint = await locate(checkpoint, retries, answer)
      } else {
        return interrupt(answer, context(checkpoint))
      }
    }
  }

  /** Nothing else can be started meanwhile. */
  const run = async work => {
    if (state.running) {
      return
    }
    Object.assign(state, { running: true, stopped: null, asking: false, done: false, already: false, error: null, screen: 'run' })
    try {
      await work()
    } catch (error) {
      // An answer that cannot be read must not leave a page that waits for nothing
      stop('The upgrade has stopped', 'An answer of the server could not be read. Read the logs of PHP and of the web server, then ask where the upgrade is.', { excerpt: String(error?.message ?? error) })
    } finally {
      Object.assign(state, { running: false, waiting: false, doing: '' })
    }
    // Something to read keeps the page; the last step has its own address, found again after a reload
    if (state.done && !state.already && state.codes.length === 0 && state.notices.length === 0) {
      env.leave('upgrade.php?step=6')
    }
  }

  const start = async () => {
    if (state.busy || !state.agreed) {
      return
    }
    await run(async () => {
      const answer = await call({ type: 'step2', abspath: state.root, fullurl: address(), no_maintenance_mode: state.maintenance ? 0 : 1 })
      if (!succeeded(answer) || !answer.body.checkpoint) {
        return interrupt(answer, 'Preparation of the upgrade')
      }
      state.already = answer.body.checkpoint.phase === 'complete'
      await follow(answer.body.checkpoint)
    })
  }

  return {
    signIn: alone(signIn),
    readServer: alone(readServer),
    backup: alone(backup),
    start,
    /** Asks the server where it is, then goes on from there. */
    resume: () => run(async () => { await follow(await locate(null, { count: 0 })) }),
    restart: async () => {
      const wanted = state.stopped?.restart || (state.already ? state.checkpoint?.restartRevision : '')
      if (!wanted) {
        return
      }
      await run(async () => {
        const answer = await call({ type: 'wizard_restart', revision: wanted, no_maintenance_mode: state.maintenance ? 0 : 1 })
        const next = answer.body?.checkpoint
        if (!succeeded(answer) || next?.state !== 'ready' || !['conversion', 'manifest'].includes(next.phase)) {
          return interrupt(answer, 'New start of the upgrade')
        }
        await follow(next)
      })
    },
    goTo: screen => {
      if (!state.busy && !state.running) {
        Object.assign(state, { screen, error: null, stopped: null })
      }
    },
    finish: () => env.leave('upgrade.php?step=6')
  }
}
