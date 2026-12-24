// External devices: the list, and the pairing of a new one (sources/device_pairing.queries.php).
// Same exchange as device-pairing.js on the classic page.

const PAIRING = 'sources/device_pairing.queries.php'
const RANKS = {
  awaiting_scan: 0, awaiting_approval: 1, approved: 2, delivered: 3, completed: 4, rejected: 4, cancelled: 4, expired: 4
}
const DELAY = 2000

/** @param {string} step Step of a pairing @returns {boolean} Whether nothing more can happen */
export const isFinished = step => RANKS[step] === 4

/**
 * An answer that comes late never brings a pairing back to an earlier step.
 *
 * @param {string} from Current step, '' when there is none
 * @param {string} to Step told by the server
 * @returns {boolean}
 */
export const canAdvance = (from, to) => to in RANKS &&
  (from === '' || (isFinished(from) ? from === to : RANKS[to] >= RANKS[from]))

const emptyPairing = () => ({
  open: false, step: '', message: '', problem: '', qr: '', left: 0, device: '', code: '', busy: false, askPassword: false, password: '', blocked: false
})

/** @returns {object} State of the devices, to make reactive */
export const createDevicesState = () => ({ loaded: false, failed: false, list: [], search: '', pairing: emptyPairing() })

/**
 * @param {object} state Reactive state, from createDevicesState()
 * @param {object} page Texts and exchanges of the page: texts, config, read, env, prompt
 * @returns {object} Actions on the devices
 */
export function createDevices (state, { texts, config, read, isOver, env, prompt }) {
  const MESSAGES = {
    awaiting_scan: texts.device_pairing_state_awaiting_scan,
    awaiting_approval: texts.device_pairing_state_awaiting_approval,
    approved: texts.device_pairing_state_approved,
    delivered: texts.device_pairing_state_delivered,
    completed: texts.device_pairing_state_completed,
    rejected: texts.device_pairing_state_rejected,
    cancelled: texts.device_pairing_state_cancelled,
    expired: texts.device_pairing_state_expired
  }
  // The pairing in progress: the answers of a closed or replaced one are ignored
  let current = null

  // A refusal comes with an HTTP status, unlike those of the other handlers
  const ask = async (type, data = {}) => {
    let raw
    try {
      raw = await env.post(PAIRING, { type, key: config.sessionKey, data: env.codec.encode(data, config.sessionKey) }, 15000)
    } catch (error) {
      let answer = {}
      try {
        answer = JSON.parse(error.answer)
      } catch (unreadable) {
        // No connection, or the answer of a proxy
      }
      throw Object.assign(new Error(answer?.message ? env.toText(answer.message) : texts.device_pairing_network), {
        ended: [401, 403].includes(error.status) && answer?.reason === 'invalid_proof',
        retryAfter: error.status === 429 ? error.retryAfter : 0
      })
    }
    return read(raw, JSON.parse)
  }

  const load = async () => {
    state.failed = false
    try {
      const answer = await ask('list')
      state.list = answer.devices ?? []
      state.loaded = true
    } catch (error) {
      state.failed = true
      if (!isOver(error)) {
        env.notify('error', error.message)
      }
    }
  }

  const show = answer => {
    const { pairing } = state
    if (!canAdvance(pairing.step, answer.state)) {
      return
    }
    pairing.step = answer.state
    pairing.message = MESSAGES[answer.state]
    pairing.device = answer.device_label ?? ''
    pairing.code = answer.comparison_code ?? ''
    current.claim = { claim_id: answer.claim_id, key_fingerprint: answer.key_fingerprint }
    current.end = env.now() + Math.max(0, answer.expires_at - answer.server_time) * 1000
    if (answer.state !== 'awaiting_scan') {
      pairing.qr = ''
    }
    if (answer.state !== 'awaiting_approval') {
      pairing.askPassword = false
      pairing.password = ''
    }
    if (answer.state === 'completed') {
      load()
    }
    tick()
  }

  const fail = error => {
    const { pairing } = state
    if (isOver(error)) {
      return
    }
    pairing.problem = error.message
    if (error.ended) {
      pairing.problem = texts.device_pairing_session_ended
      pairing.blocked = true
      pairing.qr = ''
      pairing.step = ''
      pairing.message = ''
      pairing.password = ''
      current = null
    }
  }

  const follow = async attempt => {
    let delay = DELAY
    while (current === attempt && !isFinished(state.pairing.step)) {
      await env.wait(delay)
      if (current !== attempt || isFinished(state.pairing.step)) {
        return
      }
      try {
        const answer = await ask('status', { pairing_id: attempt.id })
        if (current === attempt && answer.pairing_id === attempt.id) {
          show(answer)
        }
        delay = DELAY
      } catch (error) {
        if (current === attempt) {
          fail(error)
          delay = Math.min(60000, Math.max(DELAY, (error.retryAfter || 0) * 1000))
        }
      }
    }
  }

  const cancel = async id => {
    try {
      const answer = await ask('cancel', { pairing_id: id })
      // The device was faster
      if (answer.state === 'completed') {
        await load()
      }
    } catch (error) {
      // The invitation expires by itself
    }
  }

  const start = async () => {
    const attempt = { id: '', end: 0, claim: {} }
    // The server cancels the one it replaces
    current = attempt
    state.pairing = { ...emptyPairing(), open: true, busy: true, message: texts.device_pairing_loading }
    try {
      const answer = await ask('create')
      if (current !== attempt) {
        cancel(answer.pairing_id)
        return
      }
      attempt.id = answer.pairing_id
      state.pairing.qr = JSON.stringify(answer.qr)
      show(answer)
      follow(attempt)
    } catch (error) {
      if (current === attempt) {
        state.pairing.message = ''
        fail(error)
      }
    } finally {
      if (state.pairing.open && (current === attempt || current === null)) {
        state.pairing.busy = false
      }
    }
  }

  const close = () => {
    const attempt = current
    const finished = isFinished(state.pairing.step)
    current = null
    state.pairing = { ...emptyPairing(), blocked: state.pairing.blocked }
    if (attempt?.id && !finished) {
      cancel(attempt.id)
    }
  }

  const decide = async action => {
    const { pairing } = state
    const attempt = current
    if (attempt === null || pairing.busy || pairing.step !== 'awaiting_approval') {
      return
    }
    const data = { pairing_id: attempt.id, ...attempt.claim }
    if (action === 'approve') {
      data.current_password = pairing.password
      pairing.password = ''
    }
    pairing.busy = true
    try {
      const answer = await ask(action, data)
      if (current !== attempt) {
        return
      }
      if (answer.error) {
        // The field says what is expected the first time
        pairing.problem = answer.stepup === 'password' && !pairing.askPassword ? '' : env.toText(answer.message)
        pairing.askPassword = pairing.askPassword || answer.stepup === 'password'
        return
      }
      pairing.problem = ''
      show(answer)
    } catch (error) {
      if (current === attempt) {
        fail(error)
      }
    } finally {
      if (current === attempt || current === null) {
        state.pairing.busy = false
      }
    }
  }

  const revoke = async device => {
    if (await prompt({
      title: texts.device_pairing_revoke_title,
      subject: device.label || texts.device_pairing_unnamed,
      text: texts.device_pairing_revoke_confirm,
      action: texts.device_pairing_revoke,
      color: 'error'
    }) === null) {
      return
    }
    try {
      await ask('revoke', { id: Number(device.id) })
      env.notify('success', texts.done)
    } catch (error) {
      if (!isOver(error)) {
        env.notify('error', error.message)
      }
    }
    await load()
  }

  /** To run every second. */
  const tick = () => {
    if (current !== null) {
      state.pairing.left = Math.max(0, Math.ceil((current.end - env.now()) / 1000))
      if (state.pairing.left === 0) {
        state.pairing.qr = ''
      }
    }
  }

  return { load, start, close, decide, revoke, tick }
}
