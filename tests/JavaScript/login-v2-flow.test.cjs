const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real sign-in logic of the new login page (frontend/src/login/flow.js) with a scripted
// server, browser store and navigation. Nothing leaves this process.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/login/flow.js')).href)

const STALE = '{"error":"ERROR SESSION EXPIRED"}'

async function createPage ({ config = {}, server = [], stored = {}, webauthn = null, resynced = false } = {}) {
  const { createLoginFlow, createLoginState } = await load()
  const page = {
    config: {
      sessionKey: 'KEY1',
      login: '',
      sessionDuration: '60',
      notice: '',
      upgradeRequired: false,
      passwordless: false,
      oauth2: { enabled: false, auto: false, user: null },
      duo: { code: '', state: '' },
      texts: new Proxy({}, { get: (target, key) => key }),
      ...config
    },
    requests: [],
    visited: [],
    stored: { ...stored },
    session: new Map(resynced ? [['teampassKeyResyncDone', '1']] : []),
    time: 1000000,
    timers: []
  }
  const codec = {
    encode: (data, key) => JSON.stringify({ key, data }),
    decode: (answer, key) => {
      const message = JSON.parse(answer)
      if (message.key !== key) throw new Error('unreadable')
      return message.data
    }
  }
  const pending = [...server]
  const state = createLoginState(page.config)
  const flow = createLoginFlow(state, page.config, {
    post: async (url, fields) => {
      const request = { url, ...fields, sent: fields.data ? JSON.parse(fields.data) : null }
      page.requests.push(request)
      const answer = pending.shift()
      assert.ok(answer !== undefined, 'Unexpected request: ' + fields.type)
      const value = typeof answer === 'function' ? answer(request) : answer
      if (value instanceof Error) throw value
      return typeof value === 'string' ? value : JSON.stringify(value)
    },
    codec,
    store: {
      get: name => page.stored[name],
      remove: name => { delete page.stored[name] },
      update: (name, fallback, change) => {
        page.stored[name] = page.stored[name] || { ...fallback }
        change(page.stored[name])
      }
    },
    sessionStore: {
      getItem: name => page.session.get(name) ?? null,
      setItem: (name, value) => page.session.set(name, value),
      removeItem: name => page.session.delete(name)
    },
    webauthn: () => webauthn,
    navigate: url => page.visited.push(url),
    toText: value => String(value ?? ''),
    hashUserId: id => 'hash-' + id,
    encodePassword: password => 'enc-' + password,
    randomString: length => 'r'.repeat(length),
    screenHeight: () => 900,
    pageUrl: 'https://teampass.example.com/index.php',
    isVisible: () => true,
    now: () => page.time,
    setInterval: callback => page.timers.push(callback),
    clearInterval: () => { page.timers.length = 0 }
  })
  return Object.assign(page, { state, flow, left: () => pending.length })
}

const answer = (data, key = 'KEY1') => ({ key, data })
const accepted = (data = {}) => ({ error: false, value: 'rrrrrrrrrr', user_admin: 0, ...data })
const typed = page => { page.state.login = 'jane'; page.state.pw = 'p<w>é' }
const identifications = page => page.requests.filter(request => request.type === 'identify_user')

test('empty credentials are flagged and nothing is sent', async () => {
  const page = await createPage()
  await page.flow.submit()
  assert.equal(page.state.missing, true)
  assert.equal(page.requests.length, 0)
})

test('a password sign-in opens the items, the requested page or the administration', async () => {
  for (const [data, target] of [
    [{}, './index.php?page=items'],
    [{ initial_url: 'index.php?page=items&id=4' }, 'index.php?page=items&id=4'],
    [{ user_admin: 1, initial_url: 'index.php?page=items' }, './index.php?page=admin']
  ]) {
    const page = await createPage({ server: [answer(accepted(data))] })
    typed(page)
    page.state.duration = '45'
    await page.flow.submit()
    assert.deepEqual(page.visited, [target])
    assert.equal(page.requests[0].sent.data.pw, 'enc-p<w>é')
    assert.equal(page.requests[0].sent.data.duree_session, '45')
    assert.equal(page.state.leaving, true)
  }
})

test('the browser never follows an address that is not a web page', async () => {
  const { isWebAddress } = await load()
  const base = 'https://teampass.example.com/index.php'
  assert.equal(isWebAddress('index.php?page=items', base), true)
  assert.equal(isWebAddress('https://duo.example.com/x', base), true)
  assert.equal(isWebAddress('javascript:alert(1)', base), false)
  assert.equal(isWebAddress(' java\nscript:alert(1)', base), false)
  assert.equal(isWebAddress('data:text/html,x', base), false)

  const page = await createPage({ server: [answer(accepted({ initial_url: 'javascript:alert(1)' }))] })
  typed(page)
  await page.flow.submit()
  assert.deepEqual(page.visited, [])
  assert.equal(page.state.notice.color, 'error')
})

test('two quick submissions send one request', async () => {
  const page = await createPage({ server: [answer(accepted())] })
  typed(page)
  await Promise.all([page.flow.submit(), page.flow.submit()])
  assert.equal(page.requests.length, 1)
})

test('a refused password keeps the form, and offers the recovery when it is available', async () => {
  const page = await createPage({
    server: [answer({ error: true, message: 'Bad credentials', forgot_password_available: true, primary_auth_failed: true })]
  })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.screen, 'credentials')
  assert.equal(page.state.notice.text, 'Bad credentials')
  assert.equal(page.state.forgotPassword, true)
  page.flow.credentialsEdited()
  assert.equal(page.state.forgotPassword, false)
})

test('an unreachable server unlocks the form', async () => {
  const page = await createPage({ server: [new Error('network')] })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.busy, false)
  assert.equal(page.state.notice.text, 'server_answer_error')
})

test('an expired session gets a new key and the same submission is replayed once', async () => {
  const page = await createPage({ server: [STALE, { key: 'KEY2' }, answer(accepted(), 'KEY2')] })
  typed(page)
  await page.flow.submit()
  assert.deepEqual(page.requests.map(request => request.type), ['identify_user', 'refresh_session_key', 'identify_user'])
  assert.equal(page.requests[2].sent.key, 'KEY2')
  assert.deepEqual(page.requests[2].sent.data, page.requests[0].sent.data)
  assert.deepEqual(page.visited, ['./index.php?page=items'])
})

test('a session that keeps expiring ends on the refresh screen, without storing the password', async () => {
  const page = await createPage({ server: [STALE, { key: 'KEY2' }, STALE] })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.screen, 'refresh')
  assert.equal(JSON.stringify(page.stored).includes('p<w>'), false)
  assert.equal(page.stored.teampassUser.login, 'jane')
  for (let second = 0; second < 5; second++) page.timers[0]?.()
  assert.deepEqual(page.visited, ['./index.php'])
})

test('an unreadable answer reloads the page once, then reports the error', async () => {
  const first = await createPage({ server: [answer(accepted(), 'OTHER')] })
  typed(first)
  await first.flow.submit()
  assert.deepEqual(first.visited, ['./index.php'])
  assert.equal(first.session.get('teampassKeyResyncDone'), '1')

  const second = await createPage({ server: [answer(accepted(), 'OTHER')], resynced: true })
  typed(second)
  await second.flow.submit()
  assert.deepEqual(second.visited, [])
  assert.equal(second.state.notice.color, 'error')
})

test('coming back after a long absence checks the key: reload when empty, silent renewal otherwise', async () => {
  const empty = await createPage({ server: [{ valid: false }] })
  empty.time += 300000
  await empty.flow.checkSessionKey()
  assert.deepEqual(empty.visited, ['./index.php'])

  const filled = await createPage({ server: [{ valid: false }, { key: 'KEY2' }, answer(accepted(), 'KEY2')] })
  typed(filled)
  filled.time += 300000
  await filled.flow.checkSessionKey()
  assert.deepEqual(filled.visited, [])
  await filled.flow.submit()
  assert.equal(identifications(filled)[0].sent.key, 'KEY2')
})

test('the second factor is asked by the server, then sent with the same credentials', async () => {
  const page = await createPage({
    server: [
      answer({ error: '2fa_not_set', mfa_methods: { google: true, yubico: true } }),
      answer({ error: true, message: 'Wrong code', ga_bad_code: true }),
      answer(accepted())
    ]
  })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.screen, 'google')
  await page.flow.submit()
  assert.equal(page.state.badCode, true)
  assert.equal(page.requests.length, 1)
  page.state.code = '123456'
  await page.flow.submit()
  assert.equal(page.state.badCode, true)
  assert.equal(page.state.code, '')
  assert.equal(page.state.screen, 'google')
  page.state.code = '654321'
  await page.flow.submit()
  assert.equal(page.requests[2].sent.data.GACode, '654321')
  assert.equal(page.requests[2].sent.data.user_2fa_selection, 'google')
  assert.equal(page.requests[2].sent.data.pw, 'enc-p<w>é')
})

test('first TOTP setup with another method is explicit, retryable and resumes after a lost response', async () => {
  const challenge = step => answer({ error: '2fa_not_set',
    mfa_methods: { google: true, webauthn: true, google_enrollment: step } })
  const page = await createPage({ server: [challenge('new'), answer({ error: true, mfa_setup_error: true, message: 'Unavailable' }), challenge('temporary')] })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.screen, 'webauthn')
  page.flow.chooseMethod('google')
  assert.equal(page.state.codeKind, 'setup')
  assert.equal(page.requests.length, 1)
  await page.flow.submit()
  assert.equal(page.requests[1].sent.data.start_totp, true)
  assert.equal(page.requests[1].sent.data.GACode, undefined)
  assert.equal(page.state.notice.text, 'Unavailable')
  assert.equal(page.state.codeKind, 'setup')
  page.flow.chooseMethod('webauthn')
  page.flow.chooseMethod('google')
  await page.flow.submit()
  assert.equal(page.state.screen, 'google')
  assert.equal(page.state.codeKind, 'temporary')
  page.flow.changeAccount()
  assert.equal(page.state.codeKind, 'app')
})

test('the temporary code of a first enrolment leads to the QR code', async () => {
  const page = await createPage({
    server: [
      answer({ error: '2fa_not_set', mfa_methods: { google: true }, mfa_enrollment_started: true, email_result: 'Sent' }),
      answer({ error: false, value: '', mfaStatus: 'ga_temporary_code_correct', qr_text: 'otpauth://totp/x' })
    ]
  })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.codeKind, 'temporary')
  assert.equal(page.state.notice.text, 'Sent')
  page.state.code = 'abcdef123456'
  await page.flow.submit()
  assert.equal(page.state.qrText, 'otpauth://totp/x')
  assert.equal(page.state.codeKind, 'app')
  assert.equal(page.state.code, '')
})

test('a new temporary code is asked with the password encoded, as for the sign-in', async () => {
  const page = await createPage({ server: [answer({ error: false, email_result: 'Sent' })] })
  typed(page)
  await page.flow.sendTemporaryCode()
  const { pwd, pwd_is_b64: encoded } = page.requests[0].sent.data
  assert.deepEqual([page.requests[0].type, pwd, encoded], ['ga_generate_qr', 'enc-p<w>é', 1])
  assert.equal(page.state.codeKind, 'temporary')
})

test('changing account leaves nothing of the previous attempt', async () => {
  const page = await createPage({ server: [answer({ error: '2fa_not_set', mfa_methods: { yubico: true } })] })
  typed(page)
  await page.flow.submit()
  page.state.yubicoKey = 'otp'
  page.flow.changeAccount()
  assert.deepEqual(
    [page.state.screen, page.state.pw, page.state.yubicoKey, page.state.methods],
    ['credentials', '', '', []]
  )
})

test('Duo alone continues by itself, and never loops when it is refused', async () => {
  const page = await createPage({
    server: [
      answer({ error: '2fa_not_set', mfa_methods: { duo: true } }),
      answer({ error: false, duo_url_ready: true, duo_redirect_url: 'https://duo.example.com/auth' })
    ]
  })
  typed(page)
  await page.flow.submit()
  assert.equal(page.requests[1].sent.data.duo_status, 'start_duo_auth')
  assert.deepEqual(page.visited, ['https://duo.example.com/auth'])

  const again = await createPage({
    server: [
      answer({ error: '2fa_not_set', mfa_methods: { duo: true } }),
      answer({ error: '2fa_not_set', mfa_methods: { duo: true } })
    ]
  })
  typed(again)
  await again.flow.submit()
  assert.equal(again.requests.length, 2)
  assert.equal(again.state.screen, 'duo')
})

test('the return from Duo finishes the sign-in', async () => {
  const page = await createPage({ config: { duo: { code: 'c', state: 's' } }, server: [answer(accepted())] })
  await page.flow.start()
  assert.equal(page.requests[0].sent.data.duo_code, 'c')
  assert.equal(page.requests[0].sent.data.duo_state, 's')
  assert.equal(page.requests[0].sent.data.user_2fa_selection, 'duo')
  assert.deepEqual(page.visited, ['./index.php?page=items'])
})

test('the OAuth2 identity goes with the first submission only', async () => {
  const user = { oauth2TokenUsed: false, userPrincipalName: 'jane.doe@example.com', id: '42', groups: ['a'] }
  const page = await createPage({
    config: { oauth2: { enabled: true, auto: true, user } },
    server: [
      answer({ error: '2fa_not_set', mfa_methods: { google: true } }),
      answer(accepted())
    ]
  })
  await page.flow.start()
  const first = page.requests[0].sent.data
  assert.deepEqual([first.login, first.pw, first.oauth2TokenUsed, first.groups], ['jane.doe', 'enc-hash-42', true, ['a']])
  page.state.code = '123456'
  await page.flow.submit()
  assert.equal(page.requests[1].sent.data.groups, undefined)
  assert.equal(page.requests[1].sent.data.login, 'jane.doe')
})

test('the automatic OAuth2 sign-in stops when the provider has just failed or an upgrade waits', async () => {
  const oauth2 = { enabled: true, auto: true, user: null }
  const normal = await createPage({ config: { oauth2 } })
  await normal.flow.start()
  assert.deepEqual(normal.visited, ['includes/core/login.oauth2.php'])

  for (const extra of [{ notice: 'Provider error' }, { upgradeRequired: true }]) {
    const page = await createPage({ config: { oauth2, ...extra } })
    await page.flow.start()
    assert.deepEqual(page.visited, [])
    assert.equal(page.state.notice.color, 'error')
  }
})

test('nothing is sent while an upgrade waits', async () => {
  const page = await createPage({ config: { upgradeRequired: true } })
  typed(page)
  await page.flow.submit()
  assert.equal(page.requests.length, 0)
})

const authenticator = (outcomes = []) => {
  const calls = []
  return {
    calls,
    supported: () => true,
    errorKind: error => error.kind,
    signalUnknown: () => {},
    assert: async options => {
      calls.push(options)
      const outcome = outcomes.shift()
      if (outcome instanceof Error) throw outcome
      return { credential: { rawId: 'id' }, prf_output: 'prf' }
    }
  }
}
const cancelled = () => Object.assign(new Error('x'), { kind: 'cancelled' })
const options = challenge => answer({ error: false, options: { challenge, rpId: 'x' }, prf_input: 'i' })

test('a cancelled passkey can be used again without a new challenge', async () => {
  const webauthn = authenticator([cancelled()])
  const page = await createPage({
    config: { passwordless: true }, webauthn, server: [options('A'), answer(accepted())]
  })
  await page.flow.prefetchChallenge(false)
  await page.flow.signInWithPasskey()
  assert.equal(page.state.notice.text, 'webauthn_login_2fa_retry_passwordless')
  await page.flow.signInWithPasskey()
  assert.deepEqual(webauthn.calls.map(call => call.challenge), ['A', 'A'])
  assert.equal(page.requests[1].type, 'webauthn_login_verify')
  assert.equal(page.requests[1].sent.data.prf_output, 'prf')
  assert.deepEqual(page.visited, ['./index.php?page=items'])
})

test('a challenge older than the server accepts is replaced before signing', async () => {
  const webauthn = authenticator()
  const page = await createPage({
    config: { passwordless: true }, webauthn, server: [options('A'), options('B'), answer(accepted())]
  })
  await page.flow.prefetchChallenge(false)
  page.time += 150000
  await page.flow.signInWithPasskey()
  assert.deepEqual(webauthn.calls.map(call => call.challenge), ['B'])
})

test('a passkey as second factor keeps its challenge when the browser wants a click first', async () => {
  const webauthn = authenticator([cancelled()])
  const page = await createPage({
    webauthn,
    server: [
      answer({ error: '2fa_not_set', mfa_methods: { webauthn: true } }),
      answer({ error: false, value: '', webauthn_options: { challenge: 'A' } }),
      answer(accepted())
    ]
  })
  typed(page)
  await page.flow.submit()
  assert.equal(page.state.screen, 'webauthn')
  await page.flow.submit()
  assert.equal(page.state.notice.text, 'webauthn_login_2fa_retry')
  await page.flow.submit()
  assert.equal(webauthn.calls.length, 2)
  assert.deepEqual(page.requests[2].sent.data.webauthn_assertion, { rawId: 'id' })
  assert.deepEqual(page.visited, ['./index.php?page=items'])
})
