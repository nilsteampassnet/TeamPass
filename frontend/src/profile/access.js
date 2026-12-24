// What other programs use to reach TeamPass in the user's name: tokens of the browser extension,
// API key and open API connections. And the check of the personal items.

const MAIN = 'sources/main.queries.php'
// Edge and Opera also say Chrome, Chrome also says Safari, Android also says Linux, iOS also says Mac OS X
const BROWSERS = [['Edg/', 'Edge'], ['OPR/', 'Opera'], ['Firefox/', 'Firefox'], ['Chrome/', 'Chrome'], ['Safari/', 'Safari']]
const SYSTEMS = [
  ['Windows', 'Windows'], ['Android', 'Android'], ['iPhone', 'iOS'], ['iPad', 'iOS'], ['Mac OS X', 'macOS'],
  ['CrOS', 'ChromeOS'], ['Linux', 'Linux']
]
const SCOPES = ['items', 'fields', 'files', 'webauthn']

/**
 * @param {object} config Data written by app/core/profile_v2.php
 * @returns {object} State of the accesses, to make reactive
 */
export const createAccessState = config => ({
  tokens: { loaded: false, failed: false, list: [], busy: false, created: '' },
  sessions: { loaded: false, failed: false, list: [] },
  apiKey: { value: config.api?.key ?? '', busy: false },
  repair: { busy: false, result: '', failed: false }
})

/**
 * @param {string|null} userAgent What the client says of itself
 * @returns {string} "Chrome · Windows", or the user agent itself when it is not a browser's
 */
export function clientName (userAgent) {
  const agent = String(userAgent ?? '')
  const find = names => names.find(([mark]) => agent.includes(mark))?.[1]
  const browser = find(BROWSERS)
  return browser ? [browser, find(SYSTEMS)].filter(Boolean).join(' · ') : agent
}

/**
 * @param {object} state Reactive state, from createAccessState()
 * @param {object} page Texts and exchanges of the page: texts, config, ask, report, isOver, env, prompt
 * @returns {object} Actions on the accesses
 */
export function createAccess (state, { texts, config, ask, report, isOver, env, prompt }) {
  const loadTokens = async () => {
    state.tokens.failed = false
    try {
      const answer = await ask('list_extension_tokens', {})
      state.tokens.list = answer.tokens.map(token => ({ ...token, label: env.decodeEntities(token.label ?? '') }))
      state.tokens.loaded = true
    } catch (error) {
      state.tokens.failed = true
      report(error)
    }
  }

  const loadSessions = async () => {
    state.sessions.failed = false
    try {
      const answer = await ask('list_api_sessions', {})
      state.sessions.list = answer.sessions.map(session => ({ ...session, name: clientName(session.user_agent) }))
      state.sessions.loaded = true
    } catch (error) {
      state.sessions.failed = true
      report(error)
    }
  }

  const createToken = async () => {
    if (state.tokens.busy) {
      return
    }
    state.tokens.busy = true
    try {
      // Only given now: the server keeps its hash
      state.tokens.created = (await ask('generate_extension_token', { label: '' })).token
      await loadTokens()
    } catch (error) {
      report(error)
    } finally {
      state.tokens.busy = false
    }
  }

  const revoke = async (type, id, title, text, load) => {
    if (await prompt({ title, text, action: texts.extension_token_revoke, color: 'error' }) === null) {
      return
    }
    try {
      await ask(type, { id: Number(id) })
      env.notify('success', texts.done)
    } catch (error) {
      report(error)
    }
    await load()
  }

  const renewKey = async () => {
    const { apiKey } = state
    if (apiKey.busy || (apiKey.value !== '' && await prompt({
      title: texts.profile_api_key_generate, text: texts.me_api_key_replace, action: texts.profile_api_key_generate, color: 'error'
    }) === null)) {
      return
    }
    apiKey.busy = true
    try {
      const drawn = await ask('generate_password', null, {
        type_category: 'action_user', size: 39, lowercase: true, numerals: true, capitalize: true, symbols: false, secure: false
      }, MAIN)
      const value = String([].concat(drawn.key)[0] ?? '')
      if (value === '') {
        throw new Error(texts.server_answer_error)
      }
      await ask('save_user_change', { field: 'user_api_key', value, user_id: config.user.id, context: '' }, { isprofileupdate: true })
      apiKey.value = value
      env.notify('success', texts.done)
    } catch (error) {
      report(error)
    } finally {
      apiKey.busy = false
    }
  }

  // In small parts: the key of the user only lives in the session, no background task can do it
  const checkItems = async () => {
    const { repair } = state
    if (repair.busy) {
      return
    }
    Object.assign(repair, { busy: true, result: '', failed: false })
    let seeded = 0
    let failed = 0
    try {
      for (const scope of SCOPES) {
        let part = { lastId: 0, finished: false }
        while (part.finished !== true) {
          const previous = Number(part.lastId)
          part = await ask('seed_personal_sharekeys', { scope, lastId: previous })
          seeded += Number(part.seeded) || 0
          failed += Number(part.failed) || 0
          if (part.finished !== true && !(Number(part.lastId) > previous)) {
            throw new Error(texts.server_answer_error)
          }
        }
      }
      repair.failed = failed > 0
      repair.result = seeded + failed === 0
        ? texts.personal_sharekeys_selfrepair_none
        : texts.personal_sharekeys_selfrepair_report.replace('#seeded#', seeded).replace('#failed#', failed)
    } catch (error) {
      if (!isOver(error)) {
        repair.failed = true
        repair.result = error.message
      }
    } finally {
      repair.busy = false
    }
  }

  return {
    loadTokens,
    loadSessions,
    createToken,
    revokeToken: id => revoke('revoke_extension_token', id, texts.extension_token_revoke, texts.extension_token_revoke_confirm, loadTokens),
    revokeSession: id => revoke('revoke_api_session', id, texts.api_session_revoke, texts.api_session_revoke_confirm, loadSessions),
    renewKey,
    checkItems
  }
}
