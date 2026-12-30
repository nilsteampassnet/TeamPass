const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new upgrade assistant (frontend/src/setup) with a fake server.
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/setup', file)).href)
const base64 = { encode: text => btoa(text), decode: text => atob(text) }
const rev = letter => letter.repeat(32)
const ok = body => ({ kind: 'ok', status: 200, body: { error: '', ...body }, text: '' })
const lost = { kind: 'timeout', status: 0, body: null, text: '' }
const script = (change = {}) => ({ state: 'ready', phase: 'manifest', file: 'upgrade_run_3.2.4.php', operation: '', index: 1, start: 0, total: 3, batch: 1, revision: rev('a'), ...change })
const COMPLETE = { state: 'ready', phase: 'complete', revision: rev('f'), restartRevision: rev('e') }
const CONFIG = {
  url: 'https://tp.example', batch: 100, sessionSalt: 'SALT', finish: false, moveFiles: false,
  plan: [{ name: 'Version 3.1', size: 1 }, { name: 'Version 3.2.4', size: 2 }]
}

/** `answers` are given in order; each may be a function of the request. */
async function assistant (answers, change = {}) {
  const { createUpgradeFlow, createUpgradeState } = await load('flow.js')
  const page = { sent: [], left: [], waits: 0 }
  page.state = Object.assign(createUpgradeState(CONFIG), { agreed: true, root: '/srv/teampass' }, change)
  page.flow = createUpgradeFlow(page.state, CONFIG, {
    post: async (file, data) => {
      page.sent.push({ file, ...data })
      assert.notEqual(answers.length, 0, `Unexpected request: ${file} ${JSON.stringify(data)}`)
      const answer = answers.shift()
      return typeof answer === 'function' ? answer(data) : answer
    },
    wait: async () => { page.waits++ },
    encryptPassword: text => `<${text}>`,
    base64,
    leave: url => page.left.push(url),
    toText: html => html.replace(/<[^>]*>/g, '')
  })
  page.rest = answers
  return page
}

test('signs in, keeps the tokens and reads the server', async () => {
  const page = await assistant([
    ok({ csrf: 'CSRF', proof: 'PROOF', info: 'INFO', root: '/srv/teampass', secrets: '/srv/teampass/secrets' }),
    ok({ checks: [{ id: 'upg-chk-files', status: 'error', fix: 'chown www-data storage/files' }, { id: 'upg-chk-app-safe', status: 'warning', fix: 'chmod -R g-w app' }, { id: 'upg-chk-redis', status: 'info', fix: '' }, { id: 'upg-chk-curl', status: 'ok', fix: '' }] })
  ], { login: 'admin', pw: 'secret', root: '' })
  await page.flow.signIn()
  assert.equal(page.sent[0].pwd, '<secret>')
  assert.equal(page.state.pw, '')
  assert.equal(page.sent[1].upgrade_csrf, 'CSRF')
  assert.equal(page.sent[1].abspath, '/srv/teampass')
  assert.equal(page.state.secrets, '/srv/teampass/secrets')
  assert.equal(page.state.screen, 'check')
  assert.deepEqual(page.state.checks.blocking.map(({ id }) => id), ['upg-chk-files'])
  assert.deepEqual(page.state.checks.advice.map(({ id }) => id), ['upg-chk-app-safe'])
  assert.deepEqual(page.state.checks.options.map(({ id }) => id), ['upg-chk-redis'])
  assert.equal(page.state.checks.commands, "cd '/srv/teampass'\nchown www-data storage/files\nchmod -R g-w app")
})

test('refused credentials stay on the first screen', async () => {
  const page = await assistant([ok({ error: 'User is not allowed' })], { login: 'bob', pw: 'x' })
  await page.flow.signIn()
  assert.equal(page.state.screen, 'login')
  assert.match(page.state.error.text, /not those of an administrator/)
})

test('a missing requirement still shows the checks', async () => {
  const page = await assistant([ok({ error: 'Something is wrong', checks: [{ id: 'upg-chk-curl', status: 'error', fix: '' }] })])
  await page.flow.readServer()
  assert.equal(page.state.error, null)
  assert.equal(page.state.checks.blocking.length, 1)
})

test('each check has a title, and says what was found on the server', async () => {
  const { CHECKS, byGroup, sortChecks } = await load('checks.js')
  const sorted = sortChecks(Object.keys(CHECKS).map(id => ({ id, status: 'ok', fix: '' })), '/srv')
  const groups = byGroup(sorted.good)
  assert.deepEqual(groups.map(({ name }) => name), ['Folders and files', 'PHP', 'Database', 'TeamPass'])
  assert.equal(groups.flatMap(({ checks }) => checks).length, Object.keys(CHECKS).length)
  const { blocking, good } = sortChecks([
    { id: 'upg-chk-exec-time', status: 'error', fix: '', found: '20 seconds' }, { id: 'upg-chk-curl', status: 'ok', fix: '' }, { id: 'unknown', status: 'ok' }
  ], '/srv')
  assert.equal(blocking[0].found, '20 seconds')
  assert.equal(good[0].found, '')
  assert.equal(byGroup(good).flatMap(({ checks }) => checks).length, 2)
})

test('nothing starts before the disclaimer is accepted', async () => {
  const page = await assistant([], { agreed: false })
  await page.flow.start()
  assert.equal(page.sent.length, 0)
})

test('runs every operation once, in the order given by the server', async () => {
  const page = await assistant([
    ok({ checkpoint: script() }),
    ok({ finish: '0', checkpoint: script({ start: 1000, batch: 2, revision: rev('b') }) }),
    ok({ finish: '1', checkpoint: script({ phase: 'categories', file: 'upgrade_ajax.php', operation: 'user_id', revision: rev('c') }) }),
    ok({ checkpoint: { state: 'ready', phase: 'finalize', revision: rev('d') } }),
    ok({ info: btoa(JSON.stringify([{ id: 'x', html: '<i class="text-success"></i>' }])), checkpoint: COMPLETE })
  ], { maintenance: false })
  await page.flow.start()
  assert.deepEqual(page.sent.map(({ type, revision, start, nb }) => [type, revision, start, nb]), [
    ['step2', undefined, undefined, undefined], ['', rev('a'), 0, 1000], ['', rev('b'), 1000, 1000],
    ['user_id', rev('c'), 0, 1000], ['step5', rev('d'), undefined, undefined]
  ])
  assert.equal(page.sent[0].no_maintenance_mode, 1)
  assert.equal(page.sent[1].file, 'upgrade_run_3.2.4.php')
  assert.equal(page.state.done, true)
  assert.deepEqual(page.left, ['upgrade.php?step=6'])
})

test('a report to read keeps the page', async () => {
  const page = await assistant([
    ok({ checkpoint: { state: 'ready', phase: 'finalize', revision: rev('d') } }),
    ok({ info: btoa(JSON.stringify([{ id: 'x', html: '<span class="text-danger">Cron failed</span>' }])), checkpoint: COMPLETE })
  ])
  await page.flow.start()
  assert.deepEqual(page.state.notices, ['Cron failed'])
  assert.deepEqual(page.left, [])
})

test('a lost answer asks the server, waits, and replays an untouched operation only once', async () => {
  const page = await assistant([
    ok({ checkpoint: script() }), lost, ok({ state: 'busy' }), ok(script()),
    { kind: 'parse', status: 200, body: null, text: 'Fatal error: Unknown column' }, ok(script())
  ])
  await page.flow.start()
  assert.equal(page.sent.filter(({ file }) => file === 'upgrade_run_3.2.4.php').length, 2)
  assert.equal(page.waits, 1)
  assert.equal(page.rest.length, 0)
  assert.equal(page.state.stopped.title, 'A script does not finish')
  assert.match(page.state.stopped.excerpt, /upgrade_run_3\.2\.4\.php.*\nFatal error: Unknown column/)
  assert.equal(page.state.running, false)
})

test('a lost answer goes on when the server had finished', async () => {
  const page = await assistant([ok({ checkpoint: script() }), lost, ok(COMPLETE)])
  await page.flow.start()
  assert.equal(page.state.done, true)
  assert.equal(page.sent.filter(({ file }) => file === 'upgrade_run_3.2.4.php').length, 1)
})

test('an unconfirmed script stops, and only restarts with the revision of the server', async () => {
  const page = await assistant([
    ok({ checkpoint: script({ state: 'review', restartRevision: rev('9') }) }),
    ok({ checkpoint: script({ revision: rev('8') }) }),
    ok({ checkpoint: COMPLETE })
  ])
  await page.flow.start()
  assert.equal(page.sent.length, 1)
  assert.match(page.state.stopped.text, /not run again/)
  await page.flow.restart()
  assert.equal(page.sent[1].type, 'wizard_restart')
  assert.equal(page.sent[1].revision, rev('9'))
  assert.equal(page.state.done, true)
})

test('an error of a script stops without any replay', async () => {
  const page = await assistant([ok({ checkpoint: script() }), ok({ error: 'Column missing' })])
  await page.flow.start()
  assert.equal(page.sent.length, 2)
  assert.match(page.state.stopped.excerpt, /Column missing/)
})

test('an upgrade already done offers to finish or to start again', async () => {
  const page = await assistant([ok({ checkpoint: COMPLETE })])
  await page.flow.start()
  assert.equal(page.state.already, true)
  assert.deepEqual(page.left, [])
})

test('the users get their keys, then their codes, with a new revision each time', async () => {
  let number = 0
  const next = body => data => ok({ finish: '0', data: '', rest: '', ...body, checkpoint: { state: 'ready', phase: 'users_active', revision: String(++number).padStart(32, '0') }, seen: data })
  const user = (id, login) => btoa(JSON.stringify({ id, login, otp: `code${id}`, public_key: 'P', private_key: 'S', name: 'N', lastname: 'L' }))
  const page = await assistant([
    ok({ checkpoint: { state: 'ready', phase: 'users', revision: rev('a') } }),
    next({ next: 'step1', data: user(5, 'ann'), rest: btoa('[6]') }),
    next({ next: 'step1', data: user(6, 'bob') }),
    next({ next: 'step2' }),
    next({ next: 'step2' }), next({ next: 'step3' }), next({ next: 'step4' }), next({ next: 'step5' }), next({ next: 'step6' }), next({ next: 'nextUser' }),
    next({ next: 'step3' }), next({ next: 'step4' }), next({ next: 'step5' }), next({ next: 'step6' }), next({ next: 'nextUser' }),
    next({ finish: '1' }), next({ finish: '1' }),
    ok({ checkpoint: { state: 'ready', phase: 'finalize', revision: rev('d') } }),
    ok({ info: '', checkpoint: COMPLETE })
  ])
  await page.flow.start()
  assert.equal(page.state.stopped, null)
  assert.deepEqual(page.state.codes, [{ login: 'ann', name: 'N L', otp: 'code5' }, { login: 'bob', name: 'N L', otp: 'code6' }])
  const steps = page.sent.filter(({ file }) => file === 'upgrade_run_3.0.0_users.php')
  assert.equal(steps[0].revision, rev('a'))
  steps.slice(1).forEach(({ revision }, index) => assert.equal(revision, String(index + 1).padStart(32, '0')))
  assert.deepEqual(steps.slice(0, 5).map(({ step, start, tp_user_done, extra }) => [step, start, tp_user_done, extra]), [
    ['step1', 0, 0, ''], ['step1', 0, 1, ''], ['step1', 0, 1, 'all_users_created'], ['step2', 0, 1, ''], ['step2', 100, 1, '']
  ])
  assert.deepEqual(page.left, [])
})

test('an answer that cannot be read stops the upgrade, and says so', async () => {
  const page = await assistant([
    ok({ checkpoint: { state: 'ready', phase: 'users', revision: rev('a') } }),
    ok({ finish: '0', next: 'step1', data: '%%%', rest: '', checkpoint: { state: 'ready', phase: 'users_active', revision: rev('b') } })
  ])
  await page.flow.start()
  assert.equal(page.state.running, false)
  assert.equal(page.state.stopped.title, 'The upgrade has stopped')
})

test('only a full address is accepted, and it is sent without its last slash', async () => {
  const { isAddress } = await load('flow.js')
  assert.deepEqual(['https://tp.example', ' http://10.0.0.1:8080/teampass/ ', 'tp.example', '', 'ftp://tp.example', 'https://', 'javascript:alert(1)'].map(isAddress), [true, true, false, false, false, false, false])
  const page = await assistant([ok({ checkpoint: script({ phase: 'finalize', index: 3 }) }), ok({ info: '', checkpoint: COMPLETE })], { url: ' https://tp.example/ ' })
  await page.flow.start()
  assert.deepEqual([page.sent[0].fullurl, page.sent[1].url_path], ['https://tp.example', 'https://tp.example'])
})

test('the progress follows the manifest', async () => {
  const { progress } = await load('flow.js')
  const view = progress(CONFIG.plan, { checkpoint: script({ index: 2 }), stopped: null, done: false })
  assert.deepEqual(view.rows.map(({ status, done }) => [status, done]), [['done', 1], ['current', 1], ['waiting', 0]])
  assert.equal(progress(CONFIG.plan, { checkpoint: COMPLETE, stopped: null, done: true }).done, 4)
})

test('an error never shows a secret', async () => {
  const { explain } = await load('request.js')
  const answer = text => explain({ kind: 'parse', status: 200, body: null, text }).excerpt
  assert.equal(answer('Warning: password = abc'), '')
  assert.equal(answer(`Fatal ${'a'.repeat(60)}`), 'Fatal [redacted]')
  assert.equal(answer('Fatal error\nStack trace:\n#0 x'), 'Fatal error')
})

test('the permissions are confirmed before the removal command is shown', async () => {
  const { createPermissionsFlow, createPermissionsState } = await load('permissions.js')
  const state = createPermissionsState()
  const sent = []
  const answers = [{ success: true, review: { status: 'manual' } }, { success: true, finalized: true, review: { status: 'manual' }, cleanup: 'rm x' }]
  const flow = createPermissionsFlow(state, 'upgrade', 'T', async (token, data) => { sent.push(data); return answers.shift() })
  await flow.check()
  assert.equal(flow.canFinish(), false)
  state.reviewed = true
  assert.equal(flow.canFinish(), true)
  await flow.finish()
  assert.deepEqual(sent[1], { flow: 'upgrade', action: 'finalize', acknowledge_manual: '1' })
  assert.equal(state.cleanup, 'rm x')
})
