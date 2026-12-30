// Installation assistant, without its display. The answers of the forms stay in this page: nothing
// is kept by the browser. Requests go to the scripts of public/install/install-steps, one at a time.
import { sortChecks } from './checks.js'
import { explain } from './request.js'

export const INSTALL_STEPS = [
  { id: 'check', name: 'Server' },
  { id: 'base', name: 'Database' },
  { id: 'admin', name: 'Administrator' },
  { id: 'run', name: 'Installation' },
  { id: 'finish', name: 'Going live' }
]

const folder = (id, path, optional = false, owner = !optional) => ({
  id,
  optional,
  fix: `${owner ? `chown www-data:www-data ${path} && ` : ''}chmod 0750 ${path}`,
  data: root => ({ type: 'directory', path: `${root}${path}/` })
})
const extension = (name, optional = false) => ({ id: `upg-chk-${name}`, optional, data: () => ({ type: 'extension', name }) })
const other = (id, type, optional = false, more = {}) => ({ id, optional, data: () => ({ type, ...more }) })

/** What run.step2.php can answer. The words of each one are in checks.js. */
export const SERVER_CHECKS = [
  folder('upg-chk-config', 'app/config'),
  folder('upg-chk-csrfp-libs', 'app/includes/libraries/csrfp/libs'),
  folder('upg-chk-csrfp-log', 'app/includes/libraries/csrfp/log'),
  folder('upg-chk-files', 'storage/files'),
  folder('upg-chk-upload', 'storage/upload', true),
  folder('upg-chk-avatars', 'public/assets/avatars', true),
  ...['mbstring', 'openssl', 'bcmath', 'xml', 'curl'].map(name => extension(name)),
  extension('posix', true),
  extension('pcntl', true),
  other('upg-chk-php-version', 'php_version'),
  other('upg-chk-exec-time', 'execution_time', false, { limit: 30 }),
  other('upg-chk-opcache', 'opcache', true),
  other('upg-chk-fpm', 'php_fpm', true),
  other('upg-chk-apcu', 'apcu', true),
  extension('redis', true)
]

const PREPARE = ['utf8', 'migrateToUtf8mb4', 'checkAndSetInnoDBEngine']
const LAST = {
  secureFile: 'Create the encryption key',
  chmod: 'Set the permissions of the folders',
  settingsFile: 'Write the configuration',
  csrf: 'Turn on the CSRF protection',
  cronJob: 'Schedule the background tasks',
  cleanInstall: 'Remove the temporary data'
}

/**
 * @param {{step5: string[], step6: string[]}} actions Actions accepted by the server, in order
 * @returns {Array<{name: string, file: string, actions: string[]}>} Lines of the progress
 */
export const installPlan = ({ step5, step6 }) => [
  { name: 'Prepare the database', file: 'run.step5.php', actions: step5.filter(action => PREPARE.includes(action)) },
  { name: 'Create the tables', file: 'run.step5.php', actions: step5.filter(action => !PREPARE.includes(action)) },
  ...step6.map(action => ({ name: LAST[action] ?? action, file: 'run.step6.php', actions: [action] }))
]

/** Same rules as isPasswordStrongEnough() in run.step4.php. */
export function passwordRules ({ name, lastname, email, pw }) {
  const [account = '', domain = ''] = email.split('@')
  const organisation = domain.includes('.') ? domain.split('.')[0] : ''
  const words = ['admin', name, lastname, ...(email.split('@').length === 2 ? [account, organisation] : [])].filter(word => word !== '')
  return [
    { text: '10 characters or more', good: new TextEncoder().encode(pw).length >= 10 },
    { text: 'an uppercase and a lowercase letter', good: /[A-Z]/.test(pw) && /[a-z]/.test(pw) },
    { text: 'a number or a special character', good: /[0-9]|[^A-Za-z0-9]/.test(pw) },
    { text: 'neither “admin”, nor your names, nor a part of your e-mail address', good: pw !== '' && !words.some(word => pw.toLowerCase().includes(word.toLowerCase())) }
  ]
}

/** @param {object} config Data written by install_v2.php */
export const createInstallState = config => ({
  screen: config.closed ? 'closed' : config.finish ? 'finish' : 'home',
  busy: false,
  error: null,
  path: config.path ?? '',
  url: config.url ?? '',
  checks: null,
  base: { host: 'localhost', port: '3306', name: '', login: '', pw: '', prefix: 'teampass_' },
  admin: { name: '', lastname: '', email: '', pw: '', confirm: '' },
  running: false,
  // Operations already done, and the optional ones that failed
  done: 0,
  skipped: [],
  doing: '',
  stopped: null,
  finished: false
})

/** @returns {{rows: object[], done: number, total: number}} */
export function installProgress (plan, state) {
  let seen = 0
  const rows = plan.map(({ name, actions }) => {
    const from = seen
    seen += actions.length
    const current = state.done >= from && state.done < seen
    return {
      name,
      size: actions.length,
      done: Math.min(Math.max(state.done - from, 0), actions.length),
      status: state.done >= seen
        ? actions.some(action => state.skipped.some(skipped => skipped.action === action)) ? 'skipped' : 'done'
        : current && state.stopped !== null ? 'stopped' : current && state.running ? 'current' : 'waiting'
    }
  })
  return { rows, done: state.done, total: seen }
}

const slash = text => text.endsWith('/') ? text : `${text}/`

/**
 * @param {object} state Reactive object of createInstallState()
 * @param {object} config Data written by install_v2.php
 * @param {object} env post(file, data) returning the answer of createPost(), leave, toText
 */
export function createInstallFlow (state, config, env) {
  const operations = config.actions ? installPlan(config.actions).flatMap(({ file, actions }) => actions.map(action => ({ file, action }))) : []

  /** @returns {Promise<{success: boolean, text: string, excerpt: string}>} */
  const send = async (file, data) => {
    const answer = await env.post(`install-steps/${file}`, data)
    if (answer.kind === 'ok' && answer.body.success === true) {
      return { success: true, text: '', excerpt: '' }
    }
    const message = typeof answer.body?.message === 'string' ? env.toText(answer.body.message) : ''
    return { success: false, status: answer.status, ...(message !== '' ? { text: message, excerpt: '' } : explain(answer)) }
  }

  const alone = action => async () => {
    if (state.busy || state.running) {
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

  const checkPath = () => send('run.step1.php', { absolutePath: state.path.trim().replace(/\/+$/, ''), urlPath: state.url })

  const readServer = async () => {
    const root = state.path.trim().replace(/public\/*$/i, '')
    const place = await checkPath()
    const found = []
    if (/^Secrets directory/.test(place.text)) {
      found.push({ id: 'setup-secrets', status: 'error', fix: 'chown www-data:www-data secrets && chmod 0750 secrets' })
    } else if (!place.success) {
      state.error = place
      return
    }
    for (const { id, optional, fix = '', data } of SERVER_CHECKS) {
      const answer = await env.post('install-steps/run.step2.php', data(root))
      if (answer.kind !== 'ok') {
        state.error = explain(answer)
        return
      }
      found.push({ id, status: answer.body.success === true ? 'ok' : optional ? 'warning' : 'error', fix, found: answer.body.found })
    }
    state.checks = sortChecks(found, root.replace(/\/+$/, ''))
  }

  const leaveServer = async () => {
    const place = await checkPath()
    if (place.success) {
      state.screen = 'base'
    } else {
      state.error = place
    }
  }

  const base = () => ({
    dbHost: state.base.host.trim(),
    dbName: state.base.name.trim(),
    dbLogin: state.base.login.trim(),
    dbPw: state.base.pw,
    dbPort: state.base.port.trim(),
    tablePrefix: state.base.prefix.trim()
  })

  const tryBase = async () => {
    const values = base()
    if (Object.values(values).includes('')) {
      state.error = { text: 'Fill in every field.', excerpt: '' }
    } else if (!/^\w+$/.test(values.tablePrefix)) {
      // Refused by the server too, but only at the end
      state.error = { text: 'The prefix of the tables only holds letters, digits and underscores.', excerpt: '' }
    } else {
      const answer = await send('run.step3.php', { ...values, teampassAbsolutePath: slash(state.path.trim()), teampassUrl: slash(state.url.trim()) })
      if (answer.success) {
        state.screen = 'admin'
      } else {
        state.error = answer
      }
    }
  }

  /** Goes on from the first operation that is not done. */
  const run = async () => {
    if (state.running) {
      return
    }
    // The last operation closes the installation: when its answer was lost, the server refuses it the second time
    const again = state.stopped?.action
    Object.assign(state, { running: true, stopped: null, screen: 'run' })
    while (state.done < operations.length) {
      const { file, action } = operations[state.done]
      state.doing = action
      const answer = await send(file, { action, ...base() })
      const closed = action === 'cleanInstall' && again === action && answer.status === 403
      if (!answer.success && !closed && action !== 'cronJob') {
        state.stopped = { ...answer, action }
        break
      }
      if (!answer.success && !closed) {
        state.skipped.push({ action, text: answer.text })
      }
      state.done++
    }
    Object.assign(state, { running: false, doing: '', finished: state.done === operations.length })
    if (state.finished) {
      state.base.pw = ''
      Object.assign(state.admin, { pw: '', confirm: '' })
      if (state.skipped.length === 0) {
        env.leave('install.php?step=7')
      }
    }
  }

  const createAdmin = async () => {
    const { name, lastname, email, pw, confirm } = state.admin
    if ([name, lastname, email].some(value => value.trim() === '')) {
      state.error = { text: 'Fill in every field.', excerpt: '' }
    } else if (!/^[^\s@]+@[^\s@]+$/.test(email.trim())) {
      state.error = { text: 'This e-mail address is not valid.', excerpt: '' }
    } else if (passwordRules(state.admin).some(({ good }) => !good)) {
      state.error = { text: 'The password does not follow all the rules.', excerpt: '' }
    } else if (pw !== confirm) {
      state.error = { text: 'The two passwords are not the same.', excerpt: '' }
    } else {
      const answer = await send('run.step4.php', { adminPassword: pw, adminEmail: email.trim(), adminName: name.trim(), adminLastname: lastname.trim(), ...base() })
      if (!answer.success) {
        state.error = answer
        return
      }
      // Another database may have been chosen since the last attempt
      Object.assign(state, { done: 0, skipped: [] })
      return true
    }
  }

  // Before the first file is written, the tables can be created again elsewhere
  const canChangeBase = () => state.stopped !== null && operations[state.done]?.file === 'run.step5.php'

  const goTo = screen => {
    if (!state.busy && !state.running) {
      Object.assign(state, { screen, error: null, stopped: null })
    }
  }

  return {
    goTo,
    canChangeBase,
    begin: () => {
      goTo('check')
      return alone(readServer)()
    },
    readServer: alone(readServer),
    leaveServer: alone(leaveServer),
    tryBase: alone(tryBase),
    install: async () => {
      let accepted = false
      await alone(async () => { accepted = await createAdmin() })()
      if (accepted) {
        await run()
      }
    },
    retry: run,
    finish: () => env.leave('install.php?step=7')
  }
}
