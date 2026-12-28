const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new installation assistant (frontend/src/setup) with a fake server.
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/setup', file)).href)
const answer = (success, message = '') => ({ kind: 'ok', status: 200, body: { success, message }, text: '' })
const good = answer(true)
const lost = { kind: 'network', status: 0, body: null, text: '' }
const CONFIG = {
  path: '/srv/teampass/public', url: 'https://tp.example', root: '/srv/teampass', closed: false, finish: false,
  actions: { step5: ['utf8', 'migrateToUtf8mb4', 'checkAndSetInnoDBEngine', 'users', 'items'], step6: ['secureFile', 'settingsFile', 'cronJob', 'cleanInstall'] }
}
const BASE = { host: 'localhost', port: '3306', name: 'tp', login: 'tp', pw: 'a&b<c>', prefix: 'teampass_' }
const ADMIN = { name: 'Ada', lastname: 'Lovelace', email: 'ada@example.org', pw: 'Str0ng&<enough>', confirm: 'Str0ng&<enough>' }

/** `reply` gives the answer of a request; good by default. */
async function assistant (reply = () => good, change = {}) {
  const { createInstallFlow, createInstallState } = await load('install.js')
  const page = { sent: [], left: [] }
  page.state = Object.assign(createInstallState(CONFIG), { base: { ...BASE }, admin: { ...ADMIN } }, change)
  page.flow = createInstallFlow(page.state, CONFIG, {
    post: async (file, data) => {
      page.sent.push({ file: file.replace('install-steps/', ''), ...data })
      return reply(page.sent.at(-1), page.sent.length) ?? good
    },
    leave: url => page.left.push(url),
    toText: html => html.replace(/<[^>]*>/g, '')
  })
  page.actions = () => page.sent.filter(({ action }) => action).map(({ action }) => action)
  return page
}

test('checks the server as soon as the installation is chosen', async () => {
  const { SERVER_CHECKS } = await load('install.js')
  const page = await assistant(({ type, path, name }) => type === 'directory' && path === '/srv/teampass/storage/files/' ? answer(false) : name === 'redis' ? answer(false) : good)
  await page.flow.begin()
  assert.equal(page.state.screen, 'check')
  assert.equal(page.sent[0].absolutePath, '/srv/teampass/public')
  assert.equal(page.sent.length, SERVER_CHECKS.length + 1)
  assert.deepEqual(page.state.checks.blocking.map(({ id }) => id), ['upg-chk-files'])
  assert.equal(page.state.checks.commands, "cd '/srv/teampass'\nchown www-data:www-data storage/files && chmod 0750 storage/files")
})

test('every check has its words', async () => {
  const { SERVER_CHECKS } = await load('install.js')
  const { CHECKS } = await load('checks.js')
  for (const { id } of SERVER_CHECKS) {
    assert.ok(CHECKS[id], id)
  }
})

test('a closed secrets folder is one more thing to correct', async () => {
  const page = await assistant(({ file }) => file === 'run.step1.php' ? answer(false, 'Secrets directory is not writable: /srv/teampass/secrets.') : good)
  await page.flow.readServer()
  assert.equal(page.state.error, null)
  assert.deepEqual(page.state.checks.blocking.map(({ id }) => id), ['setup-secrets'])
})

test('a wrong public folder stops the checks', async () => {
  const page = await assistant(({ file }) => file === 'run.step1.php' ? answer(false, 'Path /x/public is not a folder!') : good)
  await page.flow.readServer()
  assert.equal(page.sent.length, 1)
  assert.equal(page.state.error.text, 'Path /x/public is not a folder!')
})

test('the database is tried before going on', async () => {
  const page = await assistant(() => answer(false, 'This database already holds <code>a</code> TeamPass'), { screen: 'base' })
  await page.flow.tryBase()
  assert.equal(page.state.screen, 'base')
  assert.equal(page.state.error.text, 'This database already holds a TeamPass')
  assert.equal(page.sent[0].dbPw, 'a&b<c>')
  assert.equal(page.sent[0].teampassUrl, 'https://tp.example/')
  assert.equal(page.sent[0].teampassAbsolutePath, '/srv/teampass/public/')
})

test('an empty field or a bad prefix is refused without a request', async () => {
  for (const base of [{ ...BASE, name: ' ' }, { ...BASE, prefix: 'tp-' }]) {
    const page = await assistant(undefined, { screen: 'base', base })
    await page.flow.tryBase()
    assert.equal(page.sent.length, 0)
    assert.notEqual(page.state.error, null)
  }
})

test('the rules of the password are those of the server', async () => {
  const { passwordRules } = await load('install.js')
  const accepts = pw => passwordRules({ ...ADMIN, pw }).every(({ good }) => good)
  assert.ok(accepts('Str0ngEnough'))
  assert.ok(accepts('Strong-enough'))
  for (const pw of ['', 'Short1', 'alllowercase1', 'NoNumberHere', 'xxADMINxx1a', 'Lovelace-123', 'Example-12345']) {
    assert.equal(accepts(pw), false, pw)
  }
})

test('two different passwords start nothing', async () => {
  const page = await assistant(undefined, { admin: { ...ADMIN, confirm: 'other' } })
  await page.flow.install()
  assert.equal(page.sent.length, 0)
})

test('runs every action once, in the order of the server, then forgets the passwords', async () => {
  const page = await assistant()
  await page.flow.install()
  assert.deepEqual(page.actions(), [...CONFIG.actions.step5, ...CONFIG.actions.step6])
  assert.deepEqual([...new Set(page.sent.map(({ file }) => file))], ['run.step4.php', 'run.step5.php', 'run.step6.php'])
  assert.deepEqual(page.left, ['install.php?step=7'])
  assert.deepEqual([page.state.base.pw, page.state.admin.pw, page.state.admin.confirm], ['', '', ''])
})

test('a failure stops, then goes on from the same action', async () => {
  let broken = true
  const page = await assistant(({ action }) => action === 'users' && broken ? answer(false, 'Query error') : good)
  await page.flow.install()
  const { installPlan, installProgress } = await load('install.js')
  assert.equal(page.state.stopped.text, 'Query error')
  assert.equal(page.flow.canChangeBase(), true)
  assert.deepEqual(installProgress(installPlan(CONFIG.actions), page.state).rows.slice(0, 3).map(({ status }) => status), ['done', 'stopped', 'waiting'])
  broken = false
  await page.flow.retry()
  assert.equal(page.actions().filter(action => action === 'utf8').length, 1)
  assert.equal(page.actions().filter(action => action === 'users').length, 2)
  assert.equal(page.state.finished, true)
})

test('a crontab that cannot be written is said, and does not stop', async () => {
  const page = await assistant(({ action }) => action === 'cronJob' ? answer(false, 'No crontab') : good)
  await page.flow.install()
  assert.deepEqual(page.state.skipped, [{ action: 'cronJob', text: 'No crontab' }])
  assert.equal(page.state.finished, true)
  assert.deepEqual(page.left, [])
})

test('the last action refused after a lost answer was done', async () => {
  let count = 0
  const page = await assistant(({ action }) => action !== 'cleanInstall' ? good : count++ === 0 ? lost : { kind: 'http', status: 403, body: { success: false, message: 'rejected' }, text: '' })
  await page.flow.install()
  assert.equal(page.state.stopped.action, 'cleanInstall')
  assert.equal(page.flow.canChangeBase(), false)
  await page.flow.retry()
  assert.equal(page.state.finished, true)
})

test('another refusal is never taken for a success', async () => {
  const page = await assistant(({ action }) => action === 'cleanInstall' ? { kind: 'http', status: 403, body: { success: false, message: 'rejected' }, text: '' } : good)
  await page.flow.install()
  assert.equal(page.state.finished, false)
  assert.equal(page.state.stopped.text, 'rejected')
})

test('the permission review says which assistant asks', async () => {
  const { createPermissionsFlow, createPermissionsState } = await load('permissions.js')
  const sent = []
  const flow = createPermissionsFlow(createPermissionsState(), 'install', 'T', async (csrf, data) => { sent.push(data); return { success: true, review: { status: 'passed' } } })
  await flow.check()
  assert.equal(sent[0].flow, 'install')
})
