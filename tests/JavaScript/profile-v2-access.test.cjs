const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new profile page: passkeys, browser extension, devices, API.
const load = name => import(pathToFileURL(join(__dirname, '../../frontend/src/', name)).href)
const settle = async () => { for (let i = 0; i < 20; i++) await new Promise(resolve => setImmediate(resolve)) }

async function createPage ({ answers = {}, passkeys, typed = [], extension, api = { key: 'OLD' }, section = 'overview' } = {}) {
  const { createProfileFlow, createProfileState } = await load('profile/flow.js')
  const page = { sent: [], notices: [], posted: [], saved: [], questions: [], waits: [], clock: 1000000, first: true }
  const config = {
    sessionKey: 'KEY',
    serverTime: 1000,
    sessionEnd: 4600,
    section,
    user: { id: 7 },
    rights: {},
    values: {},
    picture: {},
    api,
    passkeys: passkeys === undefined ? null : { mode: 2 },
    extension: extension === undefined ? null : { allowed: true, apiAccess: true },
    texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  page.state = createProfileState(config)
  page.flow = createProfileFlow(page.state, config, {
    post: async (url, body) => {
      const data = body.data === undefined ? null : JSON.parse(body.data)
      page.sent.push([body.type, data])
      const value = typeof answers[body.type] === 'function' ? await answers[body.type](data, body, url) : answers[body.type]
      return typeof value === 'string' ? value : JSON.stringify(value ?? { error: false })
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? ''),
    decodeEntities: value => String(value ?? '').replaceAll('&amp;', '&'),
    notify: (kind, text, label, action) => page.notices.push(action ? [kind, text, label, action] : [kind, text]),
    navigate: () => {},
    setSection: () => {},
    passkeys,
    wait: delay => new Promise(resolve => page.waits.push([delay, resolve])),
    bridge: {
      id: () => 'R' + page.posted.length,
      send: message => {
        page.posted.push(message)
        const answer = extension?.(message)
        if (answer) page.receive({ source: 'teampass-extension', requestId: message.requestId, ...answer })
      },
      listen: callback => { page.receive = message => queueMicrotask(() => callback(message)) },
      wait: delay => delay > 1000 && extension?.never !== true ? new Promise(() => {}) : new Promise(resolve => setImmediate(resolve)),
      isFirstTime: () => { const first = page.first; page.first = false; return first },
      save: (name, text) => page.saved.push([name, JSON.parse(text)])
    },
    now: () => page.clock
  })
  // The questions are answered in turn: a value, or null to give up
  page.reply = async action => {
    const done = action()
    for (const value of typed) {
      await settle()
      if (!page.state.dialog.open) break
      page.questions.push([page.state.dialog.kind, page.state.dialog.problem])
      if (value === null) {
        page.flow.giveUp()
      } else {
        page.state.dialog.value = value
        page.flow.confirm()
      }
    }
    await done
  }
  page.types = () => page.sent.map(([type]) => type)
  return page
}

const LIST = { error: false, credentials: [{ id: 3, label: 'Phone' }], notices: ['single_device', 'later'], can_wrap: true, signal: { rp_id: 'x' } }
const helper = change => ({
  supported: () => true,
  signalAccepted: () => {},
  errorKind: error => error.kind,
  register: async () => ({ credential: 'C', prf_state: 'enabled', prf_output: '' }),
  assert: async () => ({ credential: 'A', prf_output: 'P' }),
  ...change
})
const guarded = answer => data => data.current_password === 'good'
  ? answer
  : { error: true, stepup: 'password', message: data.current_password === '' ? 'ask' : 'wrong' }

test('adding a passkey asks for the password until it is right, then lets it sign in alone', async () => {
  const page = await createPage({
    passkeys: helper(),
    typed: ['bad', 'good'],
    answers: {
      webauthn_login_list: LIST,
      webauthn_login_register_options: guarded({ error: false, options: {}, prf_input: 'I' }),
      webauthn_login_register_verify: { error: false, id: 3, finish_passwordless: true },
      webauthn_login_passwordless_options: { error: false, options: {}, prf_input: 'I' }
    }
  })
  page.state.passkeys.label = 'Phone'
  await page.reply(page.flow.passkeys.add)
  assert.deepEqual(page.questions, [['password', ''], ['password', 'wrong']])
  assert.deepEqual(page.sent.find(([type]) => type === 'webauthn_login_register_verify')[1],
    { label: 'Phone', credential: 'C', prf_state: 'enabled', prf_output: '' })
  assert.deepEqual(page.sent.find(([type]) => type === 'webauthn_login_passwordless_verify')[1], { id: 3, credential: 'A', prf_output: 'P' })
  assert.deepEqual(page.notices, [['success', 'webauthn_login_added'], ['success', 'webauthn_login_passwordless_enabled']])
  assert.deepEqual([page.state.passkeys.label, page.state.passkeys.busy, page.state.dialog.value], ['', false, ''])
  assert.deepEqual(page.state.passkeys.notices, [{ name: 'single_device', text: 'webauthn_login_notice_single_device' }])
})

test('giving up, an unsupported browser and a cancelled gesture add nothing', async () => {
  const answers = { webauthn_login_register_options: guarded({ error: false }) }
  const left = await createPage({ passkeys: helper(), typed: [null], answers })
  await left.reply(left.flow.passkeys.add)
  assert.deepEqual([left.types(), left.notices, left.state.passkeys.busy], [['webauthn_login_register_options'], [], false])

  const old = await createPage({ passkeys: helper({ supported: () => false }) })
  await old.flow.passkeys.add()
  assert.deepEqual([old.sent, old.notices], [[], [['error', 'webauthn_login_browser_unsupported']]])

  const cancelled = await createPage({
    passkeys: helper({ register: async () => { throw Object.assign(new Error('x'), { kind: 'cancelled' }) } }),
    answers: { webauthn_login_register_options: { error: false } }
  })
  await cancelled.flow.passkeys.add()
  assert.deepEqual([cancelled.types(), cancelled.notices], [['webauthn_login_register_options'], [['info', 'webauthn_login_cancelled']]])
})

test('a passkey is renamed and deleted after a question, a refusal is told', async () => {
  const page = await createPage({ passkeys: helper(), typed: ['Laptop'], answers: { webauthn_login_list: LIST, webauthn_login_delete: { error: true, message: 'No' } } })
  await page.reply(() => page.flow.passkeys.rename({ id: 3, label: 'Phone' }))
  await page.reply(() => page.flow.passkeys.remove({ id: 3, label: 'Phone' }))
  assert.deepEqual(page.sent, [
    ['webauthn_login_rename', { id: 3, label: 'Laptop' }], ['webauthn_login_list', {}],
    ['webauthn_login_delete', { id: 3 }], ['webauthn_login_list', {}]
  ])
  assert.deepEqual(page.notices, [['success', 'vault_saved'], ['error', 'No']])
})

const bundle = { build_extension_autoconfig: { error: false, bundle: { version: 1 } }, list_extension_tokens: { error: false, tokens: [] } }

test('an extension that is not set up is offered it once, and gets no access before the user agrees', async () => {
  const page = await createPage({
    answers: bundle,
    extension: ({ type }) => type === 'TP_EXT_PING' ? { type: 'TP_EXT_PONG', configured: false } : { type: 'TP_EXT_APPLY_RESULT', ok: true, pending: true }
  })
  page.flow.start()
  await settle()
  assert.deepEqual([page.sent, page.notices[0].slice(0, 3)], [[], ['info', 'extension_autoconfig_prompt', 'extension_autoconfig_button']])
  await page.notices[0][3]()
  assert.deepEqual(page.posted.at(-1).bundle, { version: 1 })
  assert.deepEqual([page.notices[1], page.state.extension.configured], [['info', 'extension_autoconfig_confirm_pending'], false])
  page.flow.start()
  await settle()
  assert.equal(page.notices.length, 2)
})

test('a managed computer sets the extension up by itself, a page of another program is ignored', async () => {
  const page = await createPage({
    answers: bundle,
    extension: ({ type }) => type === 'TP_EXT_PING' ? { type: 'TP_EXT_PONG', silent: true } : { type: 'TP_EXT_APPLY_RESULT', ok: true }
  })
  page.receive({ source: 'other', type: 'TP_EXT_PONG', configured: true })
  page.flow.start()
  await settle()
  assert.deepEqual([page.notices, page.state.extension.configured], [[['success', 'extension_autoconfig_success']], true])
})

test('without extension, no access is created until the file is asked for', async () => {
  const page = await createPage({ answers: bundle, extension: () => null })
  await page.flow.extension.configure()
  assert.equal(page.types().includes('build_extension_autoconfig'), false)
  assert.deepEqual([page.notices, page.state.extension.detected], [[['info', 'extension_autoconfig_not_detected']], false])
  await page.flow.extension.download()
  assert.deepEqual([page.saved, page.state.extension.fileSaved], [[['teampass-extension-config.json', { version: 1 }]], true])
})

test('an extension that stops answering is reported', async () => {
  const extension = Object.assign(({ type }) => type === 'TP_EXT_PING' ? { type: 'TP_EXT_PONG' } : null, { never: true })
  const page = await createPage({ answers: bundle, extension })
  await page.flow.extension.configure()
  assert.deepEqual([page.notices, page.state.extension.detected, page.state.extension.busy], [[['warning', 'extension_autoconfig_failed']], false, false])
})

test('a token is shown once, and leaving before closing it is asked about', async () => {
  const page = await createPage({
    typed: ['', null],
    answers: { generate_extension_token: { error: false, token: 'T0K' }, list_extension_tokens: { error: false, tokens: [{ id: '4', label: 'a &amp; b' }] } }
  })
  await page.flow.access.createToken()
  assert.deepEqual([page.state.access.tokens.created, page.state.access.tokens.list[0].label, page.flow.mustAsk()], ['T0K', 'a & b', true])
  page.state.access.tokens.created = ''
  assert.equal(page.flow.mustAsk(), false)
  await page.reply(() => page.flow.access.revokeToken('4'))
  assert.deepEqual(page.sent.at(-2), ['revoke_extension_token', { id: 4 }])
})

test('the API key is only replaced after a question', async () => {
  const answers = { generate_password: { key: ['N3W'], error: '' } }
  const kept = await createPage({ typed: [null], answers })
  await kept.reply(kept.flow.access.renewKey)
  assert.deepEqual([kept.sent, kept.state.access.apiKey.value], [[], 'OLD'])

  const page = await createPage({ typed: [''], answers })
  await page.reply(page.flow.access.renewKey)
  assert.deepEqual(page.sent.at(-1), ['save_user_change', { field: 'user_api_key', value: 'N3W', user_id: 7, context: '' }])
  assert.equal(page.state.access.apiKey.value, 'N3W')

  const refused = await createPage({ typed: [''], answers: { ...answers, save_user_change: { error: true, message: 'No' } } })
  await refused.reply(refused.flow.access.renewKey)
  assert.deepEqual([refused.state.access.apiKey.value, refused.notices], ['OLD', [['error', 'No']]])
})

test('the check of the personal items goes through every part, and stops when it does not advance', async () => {
  const page = await createPage({
    answers: { seed_personal_sharekeys: ({ scope, lastId }) => ({ error: false, seeded: scope === 'items' ? 25 : 0, failed: scope === 'files' ? 1 : 0, lastId: lastId + 25, finished: scope !== 'items' || lastId > 0 }) }
  })
  await page.flow.access.checkItems()
  assert.deepEqual(page.sent.map(([, data]) => [data.scope, data.lastId]), [['items', 0], ['items', 25], ['fields', 0], ['files', 0], ['webauthn', 0]])
  assert.deepEqual([page.state.access.repair.failed, page.state.access.repair.busy], [true, false])

  const stuck = await createPage({ answers: { seed_personal_sharekeys: { error: false, seeded: 0, failed: 0, lastId: 0, finished: false } } })
  await stuck.flow.access.checkItems()
  assert.deepEqual([stuck.sent.length, stuck.state.access.repair.result], [1, 'server_answer_error'])
})

test('an API client is named after its browser', async () => {
  const { clientName } = await load('profile/access.js')
  assert.equal(clientName('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120.0 Safari/537.36 Edg/120.0'), 'Edge · Windows')
  assert.equal(clientName('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Version/17.0 Safari/604.1'), 'Safari · iOS')
  assert.equal(clientName('curl/8.5'), 'curl/8.5')
  assert.equal(clientName(null), '')
})

const step = (state, change) => ({ error: false, pairing_id: 'P1', state, server_time: 1000, expires_at: 1120, claim_id: 'C', key_fingerprint: 'F', comparison_code: '', device_label: '', ...change })

test('a device is paired once its code is confirmed, with the password when it is asked for', async () => {
  let current = step('awaiting_scan')
  const page = await createPage({
    answers: {
      create: { ...current, qr: { pairing_secret: 'S' } },
      status: () => current,
      approve: data => data.current_password === 'good' ? step('approved') : { error: true, stepup: 'password', message: 'ask' },
      list: { error: false, devices: [{ id: '9' }] }
    }
  })
  const next = async () => { page.waits.shift()[1](); await settle() }
  await page.flow.devices.start()
  const { devices } = page.state
  assert.deepEqual([devices.pairing.qr, devices.pairing.left, devices.pairing.busy], ['{"pairing_secret":"S"}', 120, false])
  current = step('awaiting_approval', { comparison_code: '123', device_label: 'Phone' })
  await next()
  assert.deepEqual([devices.pairing.qr, devices.pairing.code], ['', '123'])
  await page.flow.devices.decide('approve')
  assert.deepEqual([devices.pairing.askPassword, devices.pairing.problem], [true, ''])
  devices.pairing.password = 'good'
  await page.flow.devices.decide('approve')
  assert.deepEqual(page.sent.at(-1), ['approve', { pairing_id: 'P1', claim_id: 'C', key_fingerprint: 'F', current_password: 'good' }])
  assert.deepEqual([devices.pairing.step, devices.pairing.password], ['approved', ''])
  // A late answer never goes back
  await next()
  assert.equal(devices.pairing.step, 'approved')
  current = step('completed')
  await next()
  assert.deepEqual([devices.pairing.step, devices.list.length, page.waits.length], ['completed', 1, 0])
  page.flow.devices.close()
  assert.equal(page.types().includes('cancel'), false)
})

test('closing cancels the invitation, and the end of the session stops the pairing', async () => {
  const page = await createPage({ answers: { create: { ...step('awaiting_scan'), qr: {} } } })
  await page.flow.devices.start()
  page.clock += 121000
  page.flow.tick()
  assert.deepEqual([page.state.devices.pairing.left, page.state.devices.pairing.qr], [0, ''])
  page.flow.devices.close()
  await settle()
  assert.deepEqual(page.sent.at(-1), ['cancel', { pairing_id: 'P1' }])
  page.waits.shift()[1]()
  await settle()
  assert.equal(page.types().includes('status'), false)

  const refuse = (status, answer, retryAfter) => () => { throw Object.assign(new Error('HTTP'), { status, answer: JSON.stringify(answer), retryAfter }) }
  const ended = await createPage({ answers: { create: refuse(403, { reason: 'invalid_proof', message: 'x' }) } })
  await ended.flow.devices.start()
  const { pairing } = ended.state.devices
  assert.deepEqual([pairing.problem, pairing.blocked, pairing.busy], ['device_pairing_session_ended', true, false])

  const slow = await createPage({ answers: { create: { ...step('awaiting_scan'), qr: {} }, status: refuse(429, { reason: 'rate_limited', message: 'Wait' }, 30) } })
  await slow.flow.devices.start()
  slow.waits.shift()[1]()
  await settle()
  assert.deepEqual([slow.state.devices.pairing.problem, slow.waits[0][0]], ['Wait', 30000])
})

test('a list that cannot be read is no longer awaited', async () => {
  const no = { error: true, message: 'No' }
  const answers = { webauthn_login_list: no, list_extension_tokens: no, list_api_sessions: no }
  for (const [section, find] of [['security', state => state.passkeys], ['extension', state => state.access.tokens], ['advanced', state => state.access.sessions], ['devices', state => state.devices]]) {
    const page = await createPage({ passkeys: helper(), section, answers: { ...answers, list: () => { throw new Error('down') } } })
    page.flow.start()
    await settle()
    const { loaded, failed } = find(page.state)
    assert.deepEqual([loaded, failed], [false, true], section)
  }
})
