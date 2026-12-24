// The passkeys the user signs in with. The ceremonies are run by webauthn-login.js, shared with the
// classic pages, and every decision is taken by the server.

/** @returns {object} State of the passkeys, to make reactive */
export const createPasskeysState = () => ({ loaded: false, failed: false, list: [], notices: [], canWrap: false, label: '', busy: false })

/**
 * @param {object} state Reactive state, from createPasskeysState()
 * @param {object} page Texts and exchanges of the page: texts, ask, report, env, prompt
 * @returns {object} Actions on the passkeys
 */
export function createPasskeys (state, { texts, ask, report, env, prompt }) {
  const NOTICES = {
    not_asked: texts.webauthn_login_notice_not_asked,
    single_device: texts.webauthn_login_notice_single_device
  }
  const FAILURES = {
    cancelled: texts.webauthn_login_cancelled,
    exists: texts.webauthn_login_already_registered,
    security: texts.webauthn_login_security_error,
    failed: texts.webauthn_login_verification_failed
  }

  const load = async () => {
    state.failed = false
    try {
      const answer = await ask('webauthn_login_list', {})
      state.list = answer.credentials
      state.notices = answer.notices.filter(name => name in NOTICES).map(name => ({ name, text: NOTICES[name] }))
      state.canWrap = answer.can_wrap === true
      state.loaded = true
      // The passkey managers of this device drop the passkeys deleted here
      if (answer.signal && env.passkeys?.supported()) {
        env.passkeys.signalAccepted(answer.signal)
      }
    } catch (error) {
      state.failed = true
      report(error)
    }
  }

  const isSupported = () => {
    const supported = env.passkeys?.supported() === true
    if (!supported) {
      env.notify('error', texts.webauthn_login_browser_unsupported)
    }
    return supported
  }

  const ceremonyFailed = error => {
    const kind = env.passkeys.errorKind(error)
    env.notify(kind === 'cancelled' ? 'info' : 'error', FAILURES[kind] ?? FAILURES.failed)
  }

  // An open session alone must not plant a passkey: the server asks for the password, unless it
  // has just been typed
  const begin = async (type, data) => {
    let password = ''
    let problem = ''
    let asked = false
    for (;;) {
      try {
        return await ask(type, { ...data, current_password: password })
      } catch (error) {
        if (error.answer?.stepup !== 'password') {
          throw error
        }
        problem = asked ? error.message : ''
      }
      asked = true
      password = await prompt({
        kind: 'password',
        title: texts.webauthn_login_stepup_title,
        text: texts.webauthn_login_stepup_prompt,
        action: texts.confirm,
        problem
      })
      if (password === null) {
        return null
      }
    }
  }

  const run = async action => {
    if (state.busy) {
      return
    }
    state.busy = true
    try {
      await action()
    } catch (error) {
      report(error)
    } finally {
      state.busy = false
    }
  }

  // One gesture proves the passkey is at hand, and gives what protects the copy of the user's key
  const letSignIn = async (id, justAdded) => {
    const start = await begin('webauthn_login_passwordless_options', { id })
    if (start === null) {
      return
    }
    let result
    try {
      result = await env.passkeys.assert(start.options, start.prf_input)
    } catch (error) {
      if (justAdded) {
        // Some browsers allow one gesture per click: the button is there for the second one
        env.notify('info', texts.webauthn_login_finish_later)
      } else {
        ceremonyFailed(error)
      }
      return
    }
    try {
      await ask('webauthn_login_passwordless_verify', { id, credential: result.credential, prf_output: result.prf_output })
      env.notify('success', texts.webauthn_login_passwordless_enabled)
    } finally {
      await load()
    }
  }

  const add = () => isSupported() && run(async () => {
    const start = await begin('webauthn_login_register_options', {})
    if (start === null) {
      return
    }
    let result
    try {
      result = await env.passkeys.register(start.options, start.prf_input)
    } catch (error) {
      ceremonyFailed(error)
      return
    }
    const done = await ask('webauthn_login_register_verify', { label: state.label, ...result })
    state.label = ''
    env.notify(done.notice ? 'warning' : 'success', done.notice ? env.toText(done.notice) : texts.webauthn_login_added)
    await load()
    if (done.finish_passwordless === true) {
      await letSignIn(done.id, true)
    }
  })

  const enable = id => isSupported() && run(() => letSignIn(id, false))

  // Read again after a refusal too: the list may be out of date
  const change = (question, send, message) => run(async () => {
    const answer = await prompt(question)
    if (answer === null) {
      return
    }
    try {
      await send(answer)
      env.notify('success', message)
    } finally {
      await load()
    }
  })

  const disable = id => change({
    title: texts.webauthn_login_passwordless_disable,
    text: texts.webauthn_login_passwordless_disable_confirm,
    action: texts.confirm
  }, () => ask('webauthn_login_passwordless_disable', { id }), texts.done)

  const rename = passkey => change({
    kind: 'text',
    title: texts.webauthn_login_rename,
    value: passkey.label,
    action: texts.webauthn_login_rename
  }, label => ask('webauthn_login_rename', { id: passkey.id, label }), texts.vault_saved)

  const remove = passkey => change({
    title: texts.webauthn_login_delete,
    subject: passkey.label,
    text: texts.webauthn_login_delete_confirm,
    action: texts.delete,
    color: 'error'
  }, () => ask('webauthn_login_delete', { id: passkey.id }), texts.done)

  return { load, add, enable, disable, rename, remove }
}
