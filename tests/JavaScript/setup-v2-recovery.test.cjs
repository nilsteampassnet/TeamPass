const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new restoration assistant (frontend/src/setup) with a fake server.
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/setup', file)).href)
const COMMAND = "sudo -u 'www-data' -- '/usr/bin/php8.5' '/srv/TeamPass Lab/app/scripts/disaster-recovery.php'"
const ID = 'a'.repeat(32)
const CONFIG = {
  csrf: 'CSRF', closed: false, authorized: true, initial: null, url: 'https://tp.example', command: COMMAND,
  cleanup: "sudo rm -rf -- '/srv/TeamPass Lab/public/install'", cleanupContainer: 'docker compose restart teampass',
  limits: { file: 100, total: 150 }
}
const job = (status, more = {}) => ({
  id: ID, status, error: '', tables: 80, documents: 3, plan: { source_version: '3.2.2.7', target_version: '3.2.5.2' }, encryption: [], ...more
})
const NONE = { acceptKey: false, reviewed: false }
const encryption = more => ({ tp_key_status: 'ok', total_items: 101, checked_items: 101, missing_tp_sharekeys: 0, skipped_items: 0, complete: true, ...more })
const view = async (value, choices = NONE, config = CONFIG) => (await load('recovery.js')).recoveryView(value, config, choices)
const ok = result => ({ kind: 'ok', status: 200, body: { success: true, result }, text: '' })
const refused = error => ({ kind: 'http', status: 400, body: { success: false, error }, text: '' })

async function assistant (answers = [], change = {}, config = CONFIG) {
  const { createRecoveryFlow, createRecoveryState } = await load('recovery.js')
  const page = { sent: [], state: createRecoveryState(config) }
  Object.assign(page.state, {
    backup: { file: { size: 60 }, server: '', password: '' },
    kit: { file: { size: 10 }, server: '', password: 'phrase' },
    target: { host: 'localhost', port: '3306', database: 'new', user: 'tp', password: 'pw', url: 'https://tp.example' }
  }, change)
  page.flow = createRecoveryFlow(page.state, config, {
    formData: () => new Map(),
    post: async data => {
      page.sent.push(Object.fromEntries(data))
      assert.notEqual(answers.length, 0, 'Unexpected request')
      return answers.shift()
    }
  })
  return page
}

test('the code opens the form, without loading the page again', async () => {
  const page = await assistant([refused('OPERATOR_CODE_INVALID'), ok({ unlocked: true })], { screen: 'code', operator: ' abc\n' })
  await page.flow.unlock()
  assert.equal(page.state.screen, 'code')
  assert.equal(page.state.error.code, 'OPERATOR_CODE_INVALID')
  await page.flow.unlock()
  assert.deepEqual(page.sent[1], { action: 'unlock', operator: 'abc', csrf: 'CSRF' })
  assert.equal(page.state.screen, 'kit')
  assert.equal(page.state.operator, '')
})

test('sends the files or their names, then forgets the passwords', async () => {
  const page = await assistant([ok(job('prepared'))])
  page.state.kit.server = 'my.tprecovery'
  await page.flow.prepare()
  const sent = page.sent[0]
  assert.equal(sent.kit_server, 'my.tprecovery')
  assert.equal('kit' in sent, false)
  assert.deepEqual(sent.backup, { size: 60 })
  assert.deepEqual([sent.host, sent.port, sent.database, sent.user, sent.password, sent.url, sent.kit_password], ['localhost', '3306', 'new', 'tp', 'pw', 'https://tp.example', 'phrase'])
  assert.deepEqual([page.state.backup.password, page.state.kit.password, page.state.target.password], ['', '', ''])
  assert.equal(page.state.job.id, ID)
})

test('what is missing is said without any request', async () => {
  for (const [part, change, words] of [
    ['kit', { password: '' }, /passphrase/], ['kit', { file: null }, /Recovery Package/], ['backup', { server: '../x.tpbackup' }, /without any folder/],
    ['backup', { file: { size: 101 } }, /larger/], ['target', { database: ' ' }, /name of the database/],
    ['target', { port: '65536' }, /between 1 and 65535/], ['target', { url: 'http://tp.example' }, /https:\/\//]
  ]) {
    const page = await assistant()
    Object.assign(page.state[part], change)
    await page.flow.prepare()
    assert.match(page.state.error.text, words)
    assert.equal(page.sent.length, 0)
  }
})

test('two files that are too large together are refused before they are sent', async () => {
  const page = await assistant([], { kit: { file: { size: 95 }, server: '', password: 'x' } })
  await page.flow.prepare()
  assert.match(page.state.error.text, /together/)
  const { recoveryProblems } = await load('recovery.js')
  assert.deepEqual(recoveryProblems(page.state, { file: 0, total: 0 }), [])
})

test('a lost authorization goes back to the code and keeps the form', async () => {
  for (const code of ['OPERATOR_CODE_REQUIRED', 'OPERATOR_CODE_EXPIRED', 'OPERATOR_AUTHORIZATION_REQUIRED']) {
    const page = await assistant([refused(code)])
    await page.flow.prepare()
    assert.equal(page.state.screen, 'code')
    assert.equal(page.state.error.code, code)
    assert.equal(page.state.kit.password, 'phrase')
  }
  const page = await assistant([refused('ARCHIVE_AUTHENTICATION_FAILED')])
  await page.flow.prepare()
  assert.equal(page.state.screen, 'kit')
})

test('each state offers the only command to run', async () => {
  for (const [value, screen, command] of [
    [job('prepared'), 'restore', `${COMMAND} --run=${ID}`],
    [job('importing'), 'restore', ''], [job('upgrading'), 'restore', ''], [job('failed'), 'restore', ''],
    [job('verifying', { error: 'RECOVERY_CRYPTO_VERIFICATION_TIMEOUT' }), 'restore', `${COMMAND} --run=${ID}`],
    [job('verified', { encryption: encryption() }), 'publish', `${COMMAND} --activate=${ID}`],
    [job('activating', { error: 'RECOVERY_WRITE_FAILED' }), 'publish', `${COMMAND} --activate=${ID}`],
    [job('complete', { cleanup_pending: true, permissions: { status: 'passed' } }), 'publish', `${COMMAND} --activate=${ID}`],
    [job('complete'), 'finish', `${COMMAND} --check-permissions=${ID}`],
    [job('complete', { permissions: { status: 'passed' } }), 'finish', `${COMMAND} --resume=${ID}`],
    [job('resumed', { permissions: { status: 'passed' } }), 'finish', '']
  ]) {
    const shown = await view(value)
    assert.deepEqual([shown.screen, shown.command], [screen, command], value.status)
  }
})

test('a PowerShell command is kept whole', async () => {
  const command = "& 'C:/PHP/php.exe' 'C:/TeamPass Lab/app/scripts/disaster-recovery.php'"
  assert.equal((await view(job('prepared'), NONE, { ...CONFIG, command })).command, `${command} --run=${ID}`)
})

test('an unusable internal key asks for a choice before the publication', async () => {
  const value = job('verified', { encryption: encryption({ tp_key_status: 'unusable', checked_items: 0 }) })
  assert.deepEqual([(await view(value)).askKey, (await view(value)).command], [true, ''])
  assert.equal((await view(value, { ...NONE, acceptKey: true })).command, `${COMMAND} --activate=${ID} --acknowledge-unusable-tp-key`)
  const after = await view({ ...value, status: 'resumed', permissions: { status: 'passed' }, unusable_tp_key_acknowledged_at: 1 })
  assert.deepEqual([after.badKey, after.askKey, after.final], [true, false, true])
})

test('missing keys do not prevent the publication', async () => {
  const shown = await view(job('verified', { encryption: encryption({ missing_tp_sharekeys: 1 }) }))
  assert.equal(shown.encryption.missing_tp_sharekeys, 1)
  assert.equal(shown.command, `${COMMAND} --activate=${ID}`)
})

test('the corrections and their check are one block, that stops at the first failure', { skip: process.platform !== 'linux' }, async () => {
  const value = commands => job('complete', { permissions: { status: 'issues', issues: 2, commands } })
  const shown = await view(value(["sudo chown 'root:www-data' '/srv/O\\'Brien'"]))
  assert.equal(shown.command, `(\nset -e\nsudo chown 'root:www-data' '/srv/O\\'Brien'\n${COMMAND} --check-permissions=${ID}\n)`)
  assert.deepEqual([shown.phase, shown.issues, shown.byHand], ['rights', 2, false])
  const block = (await view(value(['false']), NONE, { ...CONFIG, command: 'audit' })).command
  const result = require('node:child_process').spawnSync('sh', ['-c', `audit() { echo ran; };\n${block}`], { encoding: 'utf8' })
  assert.deepEqual([result.status, result.stdout], [1, ''])
})

test('findings without a command are to be corrected by hand', async () => {
  const shown = await view(job('complete', { permissions: { status: 'issues', issues: 2, commands: [] } }))
  assert.deepEqual([shown.byHand, shown.command, shown.recheck], [true, '', `${COMMAND} --check-permissions=${ID}`])
})

test('a review by hand is confirmed before its command, then recorded', async () => {
  for (const status of ['complete', 'resumed']) {
    const value = job(status, { permissions: { status: 'manual' } })
    assert.deepEqual([(await view(value)).final, (await view(value)).askReview, (await view(value)).command], [false, true, ''])
    assert.equal((await view(value, { ...NONE, reviewed: true })).command, `${COMMAND} --resume=${ID} --acknowledge-manual-permissions`)
  }
  const done = await view(job('resumed', { permissions: { status: 'manual', manual_reason: 'container', manual_acknowledged_at: 1 } }))
  assert.deepEqual([done.final, done.cleanup], [true, CONFIG.cleanupContainer])
})

test('an instance resumed before the review existed still needs it', async () => {
  const shown = await view(job('resumed'))
  assert.deepEqual([shown.final, shown.phase], [false, 'rights'])
})

test('the temporary files can be removed until the publication only', async () => {
  assert.equal((await view(job('failed'))).discard, `${COMMAND} --discard=${ID}`)
  assert.equal((await view(job('failed'))).stopped, true)
  assert.equal((await view(job('complete'))).discard, '')
})

test('the page follows the commands, and never asks after the end', async () => {
  const page = await assistant([ok(job('verified')), refused('RECOVERY_ALREADY_RUNNING'), ok(job('resumed', { permissions: { status: 'passed' } }))], { screen: 'job', job: job('prepared') })
  for (let time = 0; time < 5; time++) {
    await page.flow.follow()
  }
  assert.equal(page.sent.length, 3)
  assert.equal(page.state.job.status, 'resumed')
  assert.equal(page.state.error, null)
})

test('after a failure, the page sees that the temporary files were removed', async () => {
  const page = await assistant([ok(job('failed')), refused('RECOVERY_JOB_INVALID')], { screen: 'job', job: job('failed') })
  for (let time = 0; time < 4; time++) {
    await page.flow.follow()
  }
  assert.equal(page.sent.length, 2)
  assert.equal(page.state.gone, true)
})

test('another job forgets the choices, and a removed one is said', async () => {
  const page = await assistant([ok(job('verified')), ok(job('verified', { id: 'b'.repeat(32) })), refused('RECOVERY_JOB_INVALID')], { screen: 'job', job: job('verified'), acceptKey: true })
  await page.flow.refresh()
  assert.equal(page.state.acceptKey, true)
  await page.flow.refresh()
  assert.equal(page.state.acceptKey, false)
  await page.flow.refresh()
  assert.equal(page.state.gone, true)
})

test('the lines follow the restoration', async () => {
  const { recoveryRows } = await load('recovery.js')
  const states = value => recoveryRows(value).map(({ status }) => status)
  assert.deepEqual(states(job('prepared')), ['done', 'waiting', 'waiting'])
  assert.deepEqual(states(job('upgrading')), ['done', 'current', 'waiting'])
  assert.deepEqual(states(job('verifying', { encryption: encryption({ checked_items: 1 }) })), ['done', 'done', 'current'])
  assert.deepEqual(states(job('failed')), ['done', 'stopped', 'waiting'])
  assert.deepEqual(states(job('failed', { encryption: encryption() })), ['done', 'done', 'stopped'])
})

test('an unknown code is still shown', async () => {
  const { recoveryError } = await load('recovery.js')
  assert.equal(recoveryError('SQL_TRUNCATED').code, 'SQL_TRUNCATED')
  assert.notEqual(recoveryError('SQL_TRUNCATED').text, '')
})

test('a prepared job is found again when the page is opened', async () => {
  const { createRecoveryState } = await load('recovery.js')
  assert.equal(createRecoveryState({ ...CONFIG, initial: job('prepared') }).screen, 'job')
  assert.equal(createRecoveryState({ ...CONFIG, authorized: false }).screen, 'code')
  assert.equal(createRecoveryState({ closed: true }).screen, 'closed')
})
