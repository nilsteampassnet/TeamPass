// Exchanges of a signed-in page with the handlers, and the life of its session.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

const MAIN = 'sources/main.queries.php'
const EXPIRED = /For security reason, you have been disconnected|ERROR NOT ALLOWED|ERROR SESSION EXPIRED/
const SYNC_DELAY = 120000

/** The session ended on the server: the page is already leaving, nothing to tell the user. */
class SessionOver extends Error {}

/**
 * @param {object} config Data written by the server for the page
 * @returns {number} Seconds left before the end of the session
 */
export const sessionLeft = config => config.sessionEnd > 0 ? config.sessionEnd - config.serverTime : 0

/**
 * @param {object} state Reactive state of the page: `sessionLeft` is kept up to date
 * @param {object} config Data written by the server for the page
 * @param {object} env Access to the browser and to the server
 * @param {string} handler Handler asked by default
 * @returns {object} Requests and session of the page
 */
export function createClient (state, config, env, handler) {
  const { texts, sessionKey } = config
  let sessionEnd = env.now() + state.sessionLeft * 1000
  let lastSync = env.now()
  let leaving = false

  const sessionIsOver = () => {
    if (!leaving) {
      leaving = true
      env.navigate('index.php?session=expired')
    }
    throw new SessionOver()
  }

  const read = (answer, parse) => {
    try {
      return parse(answer)
    } catch (error) {
      if (EXPIRED.test(answer)) {
        sessionIsOver()
      }
      throw new Error(texts.server_answer_error)
    }
  }

  const request = async send => {
    try {
      return await send()
    } catch (error) {
      throw new Error(texts.server_answer_error)
    }
  }

  // A refusal carries a message, sometimes with markup
  const refuse = answer => {
    if (answer.error !== undefined && answer.error !== false && answer.error !== '' && answer.error !== 0) {
      const error = new Error(env.toText(answer.message) || texts.error_not_allowed_to)
      error.answer = answer
      throw error
    }
    return answer
  }

  const ask = async (type, data = null, fields = {}, url = handler) => {
    const body = { type, key: sessionKey, ...fields }
    if (data !== null) {
      body.data = env.codec.encode(data, sessionKey)
    }
    const answer = await request(() => env.post(url, body))
    return refuse(read(answer, text => env.codec.decode(text, sessionKey)))
  }

  const isOver = error => error instanceof SessionOver

  const report = error => {
    if (!isOver(error)) {
      env.notify('error', error.message)
    }
  }

  // The clock of the browser may be wrong: only its difference with the server's is used
  const offset = env.now() - config.serverTime * 1000
  const setSessionEnd = end => {
    sessionEnd = end * 1000 + offset
    state.sessionLeft = Math.floor((sessionEnd - env.now()) / 1000)
  }

  const extendSession = async () => {
    try {
      const answer = read(
        await request(() => env.post(MAIN, {
          type: 'increase_session_time', type_category: 'action_user', duration: 3600, key: sessionKey
        })),
        text => JSON.parse(text)
      )
      const end = Number(answer?.[0]?.new_value)
      if (!end) {
        sessionIsOver()
      }
      setSessionEnd(end)
      env.notify('success', texts.vault_session_extended)
    } catch (error) {
      report(error)
    }
  }

  // The session can be extended or shortened from another tab
  const syncSession = async () => {
    lastSync = env.now()
    try {
      const answer = await ask('user_get_session_time', { user_id: config.user.id }, { type_category: 'action_user' }, MAIN)
      if (Number(answer.timestamp) > 0) {
        setSessionEnd(Number(answer.timestamp))
      }
    } catch (error) {
      // Asked again two minutes later
    }
  }

  /**
   * To run every second.
   *
   * @returns {{over: boolean, synced: boolean}} Whether the page is leaving, whether the session was read again
   */
  const tick = () => {
    if (leaving) {
      return { over: true, synced: false }
    }
    state.sessionLeft = Math.floor((sessionEnd - env.now()) / 1000)
    if (state.sessionLeft <= 0) {
      leaving = true
      env.navigate('index.php?session=expired')
      return { over: true, synced: false }
    }
    const synced = env.now() - lastSync > SYNC_DELAY
    if (synced) {
      syncSession()
    }
    return { over: false, synced }
  }

  return { ask, read, request, refuse, report, isOver, isLeaving: () => leaving, extendSession, syncSession, tick }
}
