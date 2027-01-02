/**
 * Sign-in logic of the login page, without any DOM: the component renders `state`, and everything
 * that touches the browser is injected. It speaks the protocol of app/sources/identify.php and
 * keeps the behaviour of the classic page (app/core/login.js.php), which stays the reference while
 * both exist.
 */

const IDENTIFY = 'sources/identify.php'
const PAGE = './index.php'
// Bound session housekeeping without limiting the LDAP/MFA authentication request
const HOUSEKEEPING_TIMEOUT = 10000
const KEY_CHECK_INTERVAL = 300000
// An older passwordless challenge is replaced, not signed: the server forgets it after 300 s
// (TP_WEBAUTHN_LOGIN_CEREMONY_TTL) and the browser gives the user up to 120 s to answer.
const CHALLENGE_MAX_AGE = 150000
// Order in which the second factors are proposed
const METHODS = ['webauthn', 'google', 'yubico', 'duo']

/**
 * Initial state of the page.
 *
 * @param {object} config Data block written by login_v2.php
 * @returns {object}
 */
export function createLoginState (config) {
  return {
    // credentials | webauthn | google | yubico | duo | wait | refresh
    screen: 'credentials',
    busy: false,
    leaving: false,
    login: config.login,
    pw: '',
    duration: config.sessionDuration,
    missing: false,
    notice: null,
    methods: [],
    code: '',
    codeKind: 'app',
    badCode: false,
    qrText: '',
    yubicoKey: '',
    yubicoUserId: '',
    yubicoUserKey: '',
    forgotPassword: false,
    countdown: 0
  }
}

/**
 * Tell whether the browser may be sent to this address: web pages only.
 *
 * @param {string} url Address, relative to the page or absolute
 * @param {string} base Address of the page
 * @returns {boolean}
 */
export function isWebAddress (url, base) {
  try {
    return ['http:', 'https:'].includes(new URL(url, base).protocol)
  } catch (error) {
    return false
  }
}

/**
 * @param {object} state State made by createLoginState(), reactive in the page
 * @param {object} config Data block written by login_v2.php
 * @param {object} deps Browser side: post, codec, store, sessionStore, webauthn, navigate, toText,
 *   hashUserId, encodePassword, randomString, screenHeight, pageUrl, isVisible, now, setInterval,
 *   clearInterval
 * @returns {object} Actions of the page
 */
export function createLoginFlow (state, config, deps) {
  const texts = config.texts
  let sessionKey = config.sessionKey
  // A single silent recovery is attempted, any further failure falls back to the refresh screen
  let keyRecoveryDone = false
  let lastKeyCheck = deps.now()
  let keyCheckRequest = null
  let oauth2Info = null
  let pendingAssertion = null
  // Passwordless sign-in: the challenge is fetched ahead of the click, so that the click itself
  // starts the ceremony, a gesture some browsers require
  let challenge = null
  let challengeRequest = null
  let challengeAskedAt = 0
  let prefetchEnabled = true

  const notify = (color, text, title = '') => {
    state.notice = { color, title: deps.toText(title), text: deps.toText(text) }
  }
  const notifyServerError = () => notify('error', texts.server_answer_error, texts.caution)

  const leave = url => {
    if (isWebAddress(url, deps.pageUrl) !== true) {
      notifyServerError()
      return
    }
    state.leaving = true
    deps.navigate(url)
  }

  const resetSecondFactor = () => {
    state.screen = 'credentials'
    state.methods = []
    state.code = ''
    state.codeKind = 'app'
    state.badCode = false
    state.qrText = ''
    state.yubicoKey = state.yubicoUserId = state.yubicoUserKey = ''
    pendingAssertion = null
  }

  // One attempt at a time. The form stays locked while the browser leaves the page.
  const attempt = async action => {
    if (state.busy === true || state.leaving === true) {
      return
    }
    state.busy = true
    state.notice = null
    state.missing = false
    state.badCode = false
    try {
      // A key renewal started by a focus event must not race this submission
      await keyCheckRequest
      if (state.leaving !== true) {
        await action()
      }
    } catch (error) {
      notifyServerError()
    } finally {
      state.busy = false
      // Never leave the user on the waiting screen once the attempt is over
      if (state.screen === 'wait' && state.leaving !== true) {
        state.screen = 'credentials'
      }
    }
  }

  // ---- Encryption key shared with the server ----

  // The password is never persisted
  const storeFormState = () => {
    deps.store.update('teampassUser', {}, user => {
      user.login = state.login
      user.sessionDurationSelected = state.duration
      user.page_reload = 1
    })
  }

  const showRefreshScreen = () => {
    storeFormState()
    state.leaving = true
    state.notice = null
    state.screen = 'refresh'
    state.countdown = 5
    const timer = deps.setInterval(() => {
      state.countdown--
      if (state.countdown <= 0) {
        deps.clearInterval(timer)
        deps.navigate(PAGE)
      }
    }, 1000)
  }

  const isStaleKeyAnswer = answer => typeof answer === 'string' && answer.includes('ERROR SESSION EXPIRED')

  // The page outlived the server-side session: get its new key, then replay the pending action
  const recoverFromStaleKey = async replay => {
    if (keyRecoveryDone === true) {
      showRefreshScreen()
      return
    }
    keyRecoveryDone = true
    let key = ''
    try {
      key = JSON.parse(await deps.post(IDENTIFY, { type: 'refresh_session_key' }, HOUSEKEEPING_TIMEOUT)).key
    } catch (error) {
      key = ''
    }
    if (typeof key !== 'string' || key === '') {
      showRefreshScreen()
      return
    }
    sessionKey = key
    lastKeyCheck = deps.now()
    return replay()
  }

  /**
   * Repair the page when its tab comes back to the foreground after the server-side session was
   * garbage collected (computer sleep, long idle time).
   */
  const checkSessionKey = () => {
    if (state.busy === true || state.leaving === true || keyCheckRequest !== null ||
      (deps.now() - lastKeyCheck) < KEY_CHECK_INTERVAL) {
      return
    }
    const check = async () => {
      try {
        const answer = JSON.parse(await deps.post(
          IDENTIFY, { type: 'is_session_key_valid', key: sessionKey }, HOUSEKEEPING_TIMEOUT
        ))
        lastKeyCheck = deps.now()
        if (answer.valid === true) {
          return
        }
        // Nothing typed yet: a plain refresh is the cleanest recovery
        if (state.pw === '') {
          storeFormState()
          state.leaving = true
          deps.navigate(PAGE)
          return
        }
        keyRecoveryDone = false
        await recoverFromStaleKey(() => {})
      } catch (error) {
        // Background housekeeping: the next submission repairs the page itself
      } finally {
        keyCheckRequest = null
      }
    }
    keyCheckRequest = check()
    return keyCheckRequest
  }

  // ---- Password and second factor ----

  const completeSignIn = data => {
    deps.store.update('teampassUser', {}, user => {
      user.sessionDuration = 3600
      user.sessionStartTimestamp = deps.now()
      user.sessionKey = data.session_key
      user.user_id = data.user_id
      user.user_has_psk = data.has_psk
      user.special = data.special
      user.auth_type = ''
      user.location_stored = 0
      user.mfaSelector = false
      user.mfaCode = ''
      user.page_reload = 0
      user.split_view_mode = data.split_view_mode
      user.show_subfolders = data.show_subfolders
      user.validite_pw = data.validite_pw === true ? 1 : 0
      user.num_days_before_exp = data.num_days_before_exp
    })
    if (parseInt(data.user_admin) === 1) {
      leave('./index.php?page=admin')
    } else if (data.initial_url) {
      leave(data.initial_url)
    } else {
      leave('./index.php?page=items')
    }
  }

  const browserData = randomstring => ({
    duree_session: String(state.duration),
    screenHeight: deps.screenHeight(),
    randomstring,
    TimezoneOffset: new Date().getTimezoneOffset() * 60,
    client: ''
  })

  const buildSubmission = duoReturn => {
    const method = METHODS.includes(state.screen) ? state.screen : ''
    const data = {
      ...browserData(deps.randomString(10)),
      login: state.login,
      pw: state.pw,
      user_2fa_selection: method
    }
    if (duoReturn === true) {
      Object.assign(data, {
        duo_code: config.duo.code, duo_state: config.duo.state, user_2fa_selection: 'duo'
      })
    } else if (method === 'google') {
      if (state.codeKind === 'setup') data.start_totp = true
      else data.GACode = state.code
    } else if (method === 'yubico') {
      Object.assign(data, {
        yubico_key: state.yubicoKey,
        yubico_user_id: state.yubicoUserId,
        yubico_user_key: state.yubicoUserKey
      })
    } else if (method === 'duo') {
      data.duo_status = 'start_duo_auth'
    }
    return data
  }

  const identify = duoReturn => {
    ['teampassApplication', 'teampassSettings', 'teampassUser', 'teampassItem', 'userOauth2Info']
      .forEach(name => deps.store.remove(name))
    // The OAuth2 identity goes with the first submission only: the server then holds it
    const identity = oauth2Info || {}
    oauth2Info = null
    return sendIdentify(buildSubmission(duoReturn), identity)
  }

  const sendIdentify = async (data, identity) => {
    const shared = { ...data, pw: deps.encodePassword(data.pw), ...identity }
    const answer = await deps.post(IDENTIFY, {
      type: 'identify_user',
      login: shared.login,
      data: deps.codec.encode(shared, sessionKey)
    })
    if (isStaleKeyAnswer(answer) === true) {
      return recoverFromStaleKey(() => sendIdentify(data, identity))
    }
    keyRecoveryDone = false

    let result
    try {
      result = deps.codec.decode(answer, sessionKey)
    } catch (error) {
      // The key may have been renewed since the page was rendered: reload once to resync it
      if (deps.sessionStore.getItem('teampassKeyResyncDone') !== '1') {
        deps.sessionStore.setItem('teampassKeyResyncDone', '1')
        storeFormState()
        state.leaving = true
        deps.navigate(PAGE)
        return
      }
      throw error
    }
    deps.sessionStore.removeItem('teampassKeyResyncDone')
    return handleIdentifyAnswer(result, data, identity)
  }

  const handleIdentifyAnswer = (result, data, identity) => {
    if (result.error === false && result.value === data.randomstring) {
      return completeSignIn(result)
    }
    if (result.value === '2fa_not_set' || result.error === '2fa_not_set') {
      return askSecondFactor(result, data)
    }
    // Typed or touched once, never valid twice
    state.yubicoKey = ''

    if (result.error === false && result.mfaStatus === 'ga_temporary_code_correct') {
      state.screen = 'google'
      state.qrText = result.qr_text
      state.codeKind = 'app'
      state.code = ''
      return
    }
    if (result.error === false && result.webauthn_options) {
      state.screen = 'webauthn'
      pendingAssertion = {
        options: result.webauthn_options,
        replay: assertion => sendIdentify({ ...data, webauthn_assertion: assertion }, identity)
      }
      return signSecondFactor(true)
    }
    if (result.error === false && result.duo_url_ready === true) {
      notify('info', texts.duo_redirect_uri)
      return leave(result.duo_redirect_url)
    }

    if (result.error === 'maintenance_mode_enabled') {
      resetSecondFactor()
      notify('warning', texts.index_maintenance_mode_admin, texts.caution)
      return
    }
    if (result.error === true && result.extra === 'ad_user_created') {
      resetSecondFactor()
      notify('info', texts.ad_user_created_automatically, texts.your_attention_please)
      return
    }
    if (result.error === true && result.extra === 'oauth2_user_created') {
      resetSecondFactor()
      notify('info', texts.oauth2_user_created_automatically, texts.your_attention_please)
      return
    }
    if (result.primary_auth_failed === true) {
      resetSecondFactor()
    }
    state.code = ''
    state.badCode = result.ga_bad_code === true
    state.forgotPassword = result.forgot_password_available === true && state.login.trim() !== ''
    if (result.message) {
      notify('error', result.message, texts.caution)
    } else {
      notifyServerError()
    }
  }

  // The server asks for a second factor only once the first one is validated
  const askSecondFactor = (result, data) => {
    if (result.mfa_methods) {
      state.methods = METHODS.filter(method => result.mfa_methods[method] === true)
    }
    if (state.methods.length === 0) {
      resetSecondFactor()
      notifyServerError()
      return
    }
    state.code = ''
    const step = result.mfa_methods?.google_enrollment
    state.codeKind = step === 'new' ? 'setup' : step === 'temporary' ? 'temporary' : 'app'
    state.screen = data.start_totp && state.methods.includes('google') ? 'google' : state.methods[0]
    if (result.mfa_enrollment_started === true) {
      // A temporary code has just been sent by e-mail: this is the one to type
      if (state.methods.includes('google')) {
        state.screen = 'google'
        state.codeKind = 'temporary'
      }
      notify('success', result.email_result || result.mfa_enrollment_message, texts.success)
    }
    // Duo alone asks for nothing on this page: continue (#5401), but never chain two starts
    if (state.methods.length === 1 && state.screen === 'duo' && data.duo_status !== 'start_duo_auth') {
      return identify(false)
    }
  }

  const ceremonyFailure = (error, cancelledText) => {
    const kind = deps.webauthn().errorKind(error)
    if (kind === 'cancelled') {
      notify('info', cancelledText)
    } else {
      notify('error', kind === 'security' ? texts.webauthn_login_security_error : texts.webauthn_login_verification_failed)
    }
  }

  const passkeysSupported = () => Boolean(deps.webauthn()) && deps.webauthn().supported() === true

  const signSecondFactor = async automatic => {
    const pending = pendingAssertion
    if (passkeysSupported() !== true) {
      notify('error', texts.webauthn_login_browser_unsupported, texts.caution)
      return
    }
    notify('info', texts.webauthn_login_2fa_touch)
    let signed
    try {
      signed = await deps.webauthn().assert(pending.options, '')
    } catch (error) {
      // Safari refuses a ceremony no click started: the challenge is kept for the button
      ceremonyFailure(error, automatic === true ? texts.webauthn_login_2fa_retry : texts.webauthn_login_cancelled)
      return
    }
    pendingAssertion = null
    state.notice = null
    return pending.replay(signed.credential)
  }

  /** Submit the current screen: credentials, code, YubiKey, passkey or Duo. */
  const submit = () => {
    if (state.busy === true || state.leaving === true || config.upgradeRequired === true) {
      return
    }
    if (state.login === '' || state.pw === '') {
      state.missing = true
      return
    }
    if (state.screen === 'google' && state.codeKind !== 'setup') {
      state.code = state.code.trim()
      if (state.code === '') {
        state.badCode = true
        return
      }
    }
    if (state.screen === 'yubico' && state.yubicoKey === '') {
      state.badCode = true
      return
    }
    // A pending challenge is signed straight from the click, a gesture Safari requires
    if (state.screen === 'webauthn' && pendingAssertion !== null) {
      return attempt(() => signSecondFactor(false))
    }
    return attempt(() => identify(false))
  }

  /** Show another second factor. */
  const chooseMethod = method => {
    if (state.busy === true || state.leaving === true || state.methods.includes(method) !== true) {
      return
    }
    state.screen = method
    state.notice = null
    state.badCode = false
    state.code = ''
    pendingAssertion = null
  }

  /** Back to the credentials, with nothing left of the previous attempt. */
  const changeAccount = () => {
    if (state.busy === true || state.leaving === true) {
      return
    }
    resetSecondFactor()
    state.pw = ''
    state.notice = null
  }

  /** The credentials changed: what the server said about the previous ones no longer applies. */
  const credentialsEdited = () => {
    state.missing = false
    state.forgotPassword = false
  }

  /** E-mail a new temporary code to link an authenticator app. */
  const sendTemporaryCode = () => attempt(async () => {
    const result = deps.codec.decode(await deps.post('sources/main.queries.php', {
      type: 'ga_generate_qr',
      type_category: 'action_user',
      data: deps.codec.encode({
        login: state.login,
        pwd: deps.encodePassword(state.pw),
        pwd_is_b64: 1,
        send_email: 1,
        token: deps.randomString(100)
      }, sessionKey),
      key: sessionKey
    }), sessionKey)
    if (result.error !== false) {
      notify('error', result.message, texts.caution)
      return
    }
    state.qrText = ''
    state.code = ''
    state.codeKind = 'temporary'
    notify('success', result.email_result, texts.success)
  })

  /** Ask for a password recovery of a local account. */
  const forgotLocalPassword = () => attempt(async () => {
    const result = deps.codec.decode(await deps.post(IDENTIFY, {
      type: 'request_forgot_local_password',
      data: deps.codec.encode({ login: state.login.trim() }, sessionKey)
    }), sessionKey)
    if (result.error === true) {
      notify('error', result.message, texts.caution)
      return
    }
    state.pw = ''
    state.forgotPassword = false
    notify('success', result.message)
  })

  /** Leave for the OAuth2 provider. */
  const startOauth2 = () => {
    if (state.busy !== true && state.leaving !== true && config.upgradeRequired !== true) {
      leave('includes/core/login.oauth2.php')
    }
  }

  // ---- Passwordless sign-in ----

  const challengeIsFresh = () => challenge !== null && (deps.now() - challenge.fetchedAt) < CHALLENGE_MAX_AGE

  // Each challenge is signed once
  const takeChallenge = () => {
    const taken = challengeIsFresh() === true ? challenge : null
    challenge = null
    return taken
  }

  // A request on its way is shared: the server only remembers the last challenge it handed out
  const requestChallenge = () => {
    if (challengeRequest !== null) {
      return challengeRequest
    }
    challengeAskedAt = deps.now()
    const ask = async () => {
      try {
        await keyCheckRequest
        const answer = await deps.post(IDENTIFY, { type: 'webauthn_login_options' })
        let start = null
        try {
          start = deps.codec.decode(answer, sessionKey)
        } catch (error) {
          start = null
        }
        if (start !== null && start.error !== false) {
          prefetchEnabled = false
        }
        challenge = start !== null && start.error === false
          ? {
              options: start.options,
              prfInput: start.prf_input,
              randomstring: deps.randomString(10),
              fetchedAt: deps.now(),
              ahead: true
            }
          : null
        return start
      } finally {
        challengeRequest = null
      }
    }
    challengeRequest = ask()
    return challengeRequest
  }

  /** Keep a passwordless challenge ready before the button is clicked. Fails silently. */
  const prefetchChallenge = async force => {
    if (config.passwordless !== true || prefetchEnabled !== true || config.upgradeRequired === true ||
      state.busy === true || state.leaving === true || deps.isVisible() !== true ||
      challengeIsFresh() === true || passkeysSupported() !== true ||
      (force !== true && challengeAskedAt !== 0 && (deps.now() - challengeAskedAt) < CHALLENGE_MAX_AGE)) {
      return
    }
    try {
      await requestChallenge()
    } catch (error) {
      // The click asks for a challenge itself
    }
  }

  const signNewChallenge = async () => {
    const start = await requestChallenge()
    const pending = takeChallenge()
    if (pending === null) {
      notify('error', (start && start.message) || texts.server_answer_error, texts.caution)
      return
    }
    // Asked for this very attempt: the server still holds it if the session key is renewed
    pending.ahead = false
    return runPasswordless(pending)
  }

  const runPasswordless = async pending => {
    notify('info', texts.webauthn_login_2fa_touch)
    let signed
    try {
      signed = await deps.webauthn().assert(pending.options, pending.prfInput)
    } catch (error) {
      pending.ahead = true
      challenge = pending
      ceremonyFailure(error, texts.webauthn_login_2fa_retry_passwordless)
      return
    }
    state.notice = null
    const send = async () => {
      const answer = await deps.post(IDENTIFY, {
        type: 'webauthn_login_verify',
        // Encoded at each call, so that a replay uses the renewed key
        data: deps.codec.encode({
          ...browserData(pending.randomstring),
          credential: signed.credential,
          prf_output: signed.prf_output
        }, sessionKey)
      })
      if (isStaleKeyAnswer(answer) === true) {
        // Fetched ahead of the click, the challenge went with the session that held it
        return recoverFromStaleKey(pending.ahead === true ? signNewChallenge : send)
      }
      keyRecoveryDone = false
      const result = deps.codec.decode(answer, sessionKey)
      if (result.value === pending.randomstring) {
        return completeSignIn(result)
      }
      if (result.error === 'maintenance_mode_enabled') {
        notify('warning', texts.index_maintenance_mode_admin, texts.caution)
        return
      }
      // Deleted from TeamPass, still on the device: let its passkey manager drop it
      if (result.unknown_credential === true) {
        deps.webauthn().signalUnknown(pending.options.rpId, signed.credential.rawId)
      }
      notify('error', result.message || texts.server_answer_error, texts.caution)
    }
    return send()
  }

  /** Sign in with a passkey alone. */
  const signInWithPasskey = async () => {
    if (state.busy === true || state.leaving === true || config.upgradeRequired === true) {
      return
    }
    if (passkeysSupported() !== true) {
      notify('error', texts.webauthn_login_browser_unsupported, texts.caution)
      return
    }
    const pending = takeChallenge()
    await attempt(() => pending !== null ? runPasswordless(pending) : signNewChallenge())
    prefetchChallenge(true)
  }

  // ---- Page load ----

  /** Resume what the page was opened for: reload, OAuth2 or Duo return, automatic sign-in. */
  const start = () => {
    const stored = deps.store.get('teampassUser')
    if (stored && stored.page_reload === 1) {
      state.login = String(stored.login || '')
      if (stored.sessionDurationSelected) {
        state.duration = String(stored.sessionDurationSelected)
      }
      deps.store.update('teampassUser', {}, user => { user.page_reload = 0 })
      if (state.login !== '') {
        notify('info', texts.login_page_refreshed_retype_password)
      }
    }
    if (config.notice !== '') {
      notify('error', config.notice, texts.caution)
    }
    if (config.upgradeRequired === true) {
      notify('error', texts.upgrade_requested_more, texts.upgrade_requested)
      return
    }

    const identity = config.oauth2.user
    if (identity && identity.oauth2TokenUsed === false) {
      const login = String(identity.userPrincipalName || '').split('@')[0]
      oauth2Info = { ...identity, oauth2TokenUsed: true, login }
      state.login = login
      state.pw = deps.hashUserId(String(identity.id ?? identity.sub ?? ''))
      state.screen = 'wait'
      return attempt(() => identify(false))
    }
    if (config.duo.code !== '' && config.duo.state !== '') {
      state.screen = 'wait'
      return attempt(() => identify(true))
    }
    if (config.oauth2.enabled === true && config.oauth2.auto === true && config.notice === '') {
      state.screen = 'wait'
      return startOauth2()
    }
    prefetchChallenge(false)
  }

  return {
    start,
    submit,
    chooseMethod,
    changeAccount,
    credentialsEdited,
    sendTemporaryCode,
    forgotLocalPassword,
    startOauth2,
    signInWithPasskey,
    prefetchChallenge,
    checkSessionKey,
    refreshNow: () => deps.navigate(PAGE)
  }
}
