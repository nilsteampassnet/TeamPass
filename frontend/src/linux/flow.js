// The page of the Linux servers: what it asks the server, and the tasks it follows. The servers are only reached by
// background tasks: the page starts one, then asks where it is.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { fill } from '../admin/flow.js'
import { count } from '../admin/pages.js'
import { createClient, sessionLeft } from '../shared/client.js'
import { offered, readAccount, readRule, readServer, whyOf, writeRule } from './servers.js'

const SERVERS = 'sources/lapr_endpoints.queries.php'
const ACCOUNTS = 'sources/lapr_accounts.queries.php'
const RULES = 'sources/lapr_policies.queries.php'
/** Lines of the history of an account asked at once. */
export const PAST = 20
// As on the classic pages: a connection is quick, a change waits for its turn
const CONNECTION = { delay: 1500, tries: 200 }
const CHANGE = { delay: 2000, tries: 300 }

/**
 * @param {object} config Data written by app/core/linux_v2.php
 * @returns {object}
 */
export const createLinuxState = config => ({
  sessionLeft: sessionLeft(config),
  tab: config.tab,
  loaded: false,
  problem: '',
  servers: [],
  accounts: [],
  rules: [],
  // What is being asked, nothing else can start meanwhile
  busy: '',
  // Servers being checked, accounts whose password is changing: the page stays usable
  checking: [],
  changing: [],
  // Server opened in the list
  open: 0,
  // By server, the key it shows instead of the known one
  keys: {},
  // {server, loading, problem, rows} while accounts are looked for on a server
  finding: null,
  // {phase: 'running'|'failed'|'passed', step, code, system, isSelf, snapshot, sig} of the server being added
  test: null,
  // By account, {total, rows}
  past: {}
})

/**
 * @param {object} state From createLinuxState()
 * @param {object} config Data written by app/core/linux_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createLinuxFlow (state, config, env) {
  const { texts } = config
  const client = createClient(state, config, env, SERVERS)
  const text = value => env.decodeEntities(value ?? '')
  let tried = 0
  const without = (list, id) => list.filter(other => other !== id)

  const refresh = async () => {
    const servers = (await client.ask('list_endpoints')).data
    const accounts = (await client.ask('list_accounts', null, {}, ACCOUNTS)).data
    const rules = (await client.ask('list_policies', null, {}, RULES)).data
    state.servers = servers.map(row => readServer(row, text))
    state.accounts = accounts.map(row => readAccount(row, text))
    state.rules = rules.map(row => readRule(row, text))
    state.loaded = true
  }

  const load = async () => {
    state.problem = ''
    try {
      await refresh()
    } catch (error) {
      if (!client.isOver(error)) state.problem = error.message
    }
  }

  // The page shows what it has when it cannot be read again: the action itself is done
  const again = async () => {
    try {
      await refresh()
    } catch (error) {
      client.report(error)
    }
  }

  // One action at a time
  const perform = async (name, act) => {
    if (state.busy !== '') return null
    state.busy = name
    try {
      return await act()
    } catch (error) {
      client.report(error)
      return null
    } finally {
      state.busy = ''
    }
  }

  // The end of a task, or null when it lasts too long
  const follow = async (type, task, url, { delay, tries }, onStep = () => {}) => {
    for (let turn = 0; turn < tries; turn++) {
      await env.wait(delay)
      try {
        const answer = await client.ask(type, { task_id: task }, {}, url)
        if (answer.finished === true) return answer
        onStep(answer.step)
      } catch (error) {
        // A lost answer does not stop the task: only a refusal ends the wait
        if (error.answer || client.isOver(error)) throw error
      }
    }
    return null
  }

  // These notices come long after the click: they wait for the reader
  const warn = message => env.notify('error', message, texts.pilot_close, () => {})

  const check = async (server, isResume = false) => {
    if (state.checking.includes(server.id)) return
    const answer = await perform('check', () => client.ask(isResume ? 'resume_endpoint' : 'start_check', { id: server.id }))
    if (!answer) return
    state.checking.push(server.id)
    try {
      const end = await follow('check_status', answer.task_id, SERVERS, CONNECTION)
      delete state.keys[server.id]
      if (end === null) env.notify('warning', texts.linux_too_long)
      else if (end.hostkey) {
        state.keys[server.id] = end.hostkey
        warn(fill(texts.linux_check_key, { name: server.name }))
      } else if (!end.success) warn(fill(texts.linux_check_failed, { name: server.name, why: whyOf(end.error_code, texts) }))
      else if (isResume && end.resumed) env.notify('success', fill(texts.linux_resumed, { name: server.name }), end.due_accounts ? count(texts, 'linux_due', end.due_accounts) : '')
      else env.notify('success', fill(texts.linux_check_fine, { name: server.name }))
      await again()
    } catch (error) {
      client.report(error)
    }
    state.checking = without(state.checking, server.id)
  }

  const restore = async server => {
    const answer = await perform('restore', async () => {
      const done = await client.ask('restore_endpoint', { id: server.id })
      await again()
      return done
    })
    if (!answer) return
    state.open = server.id
    env.notify('success', fill(texts.linux_restored, { name: server.name }))
    await check(server)
  }

  const discover = async server => {
    const mine = { server: server.id, loading: true, problem: '', rows: [] }
    state.finding = mine
    const isShown = () => state.finding?.server === mine.server && state.finding.loading
    try {
      const { task_id: task } = await client.ask('start_discover', { endpoint_id: server.id }, {}, ACCOUNTS)
      const end = await follow('discover_status', task, ACCOUNTS, CONNECTION)
      if (!isShown()) return
      if (end === null || !end.success) {
        state.finding = { ...mine, loading: false, problem: end === null ? texts.linux_too_long : whyOf(end.error_code, texts) }
        return
      }
      const managed = state.accounts.filter(account => account.server === server.id)
      const rows = []
      for (const found of offered(end.accounts, [], managed)) {
        // Asked by login: the list of every item of the vault is cut
        const { data } = await client.ask('list_manageable_items', { login: found.login }, {}, ACCOUNTS)
        const items = data.map(item => ({ id: Number(item.id), label: text(item.label), login: text(item.login) }))
        rows.push(offered([{ username: found.login, uid: found.about }], items, [])[0])
      }
      if (isShown()) state.finding = { ...mine, loading: false, rows }
    } catch (error) {
      if (client.isOver(error) || !isShown()) return
      state.finding = { ...mine, loading: false, problem: error.message }
    }
  }

  const followChange = async (account, task) => {
    state.changing.push(account.id)
    try {
      const end = await follow('rotation_status', task, ACCOUNTS, CHANGE)
      if (end === null) env.notify('warning', texts.linux_too_long)
      else if (end.success) env.notify('success', fill(texts.linux_password_changed, { login: account.login }))
      else {
        const isApart = { MANUAL_RESYNC_REQUIRED: 'ERR_ITEM_UPDATE_FAILED', SSH_CREDENTIAL_RESYNC_REQUIRED: 'ERR_SSH_CREDENTIAL_SYNC_FAILED' }[end.message_code]
        warn(fill(texts.linux_password_kept, { login: account.login, why: whyOf(isApart ?? end.error_code, texts) }))
      }
      delete state.past[account.id]
      await again()
    } catch (error) {
      client.report(error)
    }
    state.changing = without(state.changing, account.id)
  }

  // A short action on an account or a server, then the page as it became
  const act = (name, url, type, data, said) => perform(name, async () => {
    const answer = await client.ask(type, data, {}, url)
    if (said) env.notify('success', said)
    await again()
    return answer
  })

  return {
    load,
    start: load,
    check: server => check(server),
    resume: server => check(server, true),
    pause: (server, reason) => act('pause', SERVERS, 'pause_endpoint', { id: server.id, reason }, fill(texts.linux_paused_now, { name: server.name })),
    /** Accepts the key a check has shown, then checks the server with it. */
    trust: async server => {
      const { snapshot, snapshot_sig: sig } = state.keys[server.id]
      const done = await act('trust', SERVERS, 'trust_hostkey', { id: server.id, snapshot, snapshot_sig: sig }, fill(texts.linux_key_accepted, { name: server.name }))
      delete state.keys[server.id]
      if (done) await check(server)
    },
    remove: async server => {
      const done = await act('remove', SERVERS, 'delete_endpoint', { id: server.id }, '')
      if (!done) return
      state.open = 0
      if (state.finding?.server === server.id) state.finding = null
      // Without its credential, it could not come back
      if (server.isLost) env.notify('success', fill(texts.linux_removed, { name: server.name }))
      else env.notify('success', fill(texts.linux_removed, { name: server.name }), texts.linux_restore, () => restore(server))
    },
    discover,
    stopFinding: () => { state.finding = null },
    /** Manages an account found on a server. */
    take: async (server, row, rule) => {
      const done = await act('take', ACCOUNTS, 'add_account', { endpoint_id: server.id, item_id: row.item, policy_id: rule }, '')
      if (!done) return
      if (state.finding?.server === server.id) state.finding.rows = state.finding.rows.filter(({ login }) => login !== row.login)
      env.notify('success', fill(texts.linux_taken, { login: row.login }), done.rotation_queued ? texts.linux_taken_changing : done.rotation_skipped_manual_only ? texts.linux_next_by_hand : '')
      if (done.rotation_queued && done.task_id) await followChange({ id: Number(done.id), login: row.login }, done.task_id)
    },
    setRule: (account, rule) => act('rule', ACCOUNTS, 'update_account_policy', { id: account.id, policy_id: rule }, fill(texts.linux_rule_set, { login: account.login })),
    leave: account => act('leave', ACCOUNTS, 'delete_account', { id: account.id }, fill(texts.linux_left, { login: account.login })),
    reset: account => act('reset', ACCOUNTS, 'reset_account', { id: account.id }, fill(texts.linux_account_resumed, { login: account.login })),
    /** Changes a password now. @param {object} account Account @param {boolean} isPaused The reader knows that its server is paused */
    change: async (account, isPaused) => {
      const answer = await perform('change', () => client.ask('start_rotation', { id: account.id, confirm_endpoint_paused: isPaused ? 1 : 0 }, {}, ACCOUNTS))
      if (answer) await followChange(account, answer.task_id)
    },
    readPast: async account => {
      const known = state.past[account.id]?.rows ?? []
      try {
        const { total, rows } = await client.ask('list_account_history', { account_id: account.id, limit: PAST, offset: known.length }, {}, ACCOUNTS)
        state.past[account.id] = { total, rows: [...known, ...rows.map(row => ({ ...row, user_login: text(row.user_login) }))] }
      } catch (error) {
        client.report(error)
      }
    },
    findItems: async term => {
      try {
        const { results } = await client.ask('search_credential_items', { term })
        return results.map(item => ({ value: Number(item.id), label: text(item.text), description: [text(item.login), text(item.path)].filter(Boolean).join(', ') }))
      } catch (error) {
        client.report(error)
        return []
      }
    },
    forgetTest: () => { state.test = null },
    /** Tries the connection of the server being added. @param {object} form Form */
    test: async form => {
      state.test = { phase: 'running', step: 'connecting' }
      // The form may change, or close, while the server is tried
      const mine = ++tried
      const isMine = () => state.test?.phase === 'running' && mine === tried
      try {
        const { task_id: task } = await client.ask('start_test', {
          hostname: form.host.trim(), port: Number(form.port), ssh_username: form.user.trim(), ssh_auth_method: form.method, credential_item_id: form.item
        })
        const end = await follow('test_status', task, SERVERS, CONNECTION, step => { if (isMine()) state.test.step = step })
        if (!isMine()) return
        const isFine = end?.success === true && end.can_rotate === true
        state.test = {
          phase: isFine ? 'passed' : 'failed',
          isReached: end?.success === true,
          code: end === null ? 'ERR_TIMEOUT' : end.success ? (end.can_rotate ? '' : 'ERR_CANNOT_ROTATE') : end.error_code,
          system: end?.os_info ?? {},
          isSelf: end?.self_target?.is_self === true,
          snapshot: end?.snapshot ?? null,
          sig: end?.snapshot_sig ?? ''
        }
      } catch (error) {
        if (isMine()) state.test = null
        client.report(error)
      }
    },
    /** @param {object} form Form, tried @returns {Promise<boolean>} */
    add: async form => {
      const { snapshot, sig } = state.test
      const answer = await act('add', SERVERS, 'add_endpoint', {
        label: form.name.trim(), skip_hostkey_verification: form.isBlind ? 1 : 0, self_management_ack: form.isKnown ? 1 : 0, snapshot, snapshot_sig: sig
      }, fill(texts.linux_added, { name: form.name.trim() }))
      if (!answer) return false
      state.test = null
      state.open = Number(answer.id)
      const server = state.servers.find(({ id }) => id === state.open)
      if (server) discover(server)
      return true
    },
    /** @param {object} rule Policy, new without an id @returns {Promise<object|null>} */
    saveRule: rule => act('save', RULES, rule.id ? 'update_policy' : 'create_policy', writeRule(rule), fill(texts.linux_rule_saved, { name: rule.name.trim() })),
    dropRule: rule => act('drop', RULES, 'delete_policy', { id: rule.id }, fill(texts.linux_rule_dropped, { name: rule.name })),
    /** @param {object} rule Policy being written @returns {Promise<string>} A password it would give */
    sample: async rule => {
      try {
        return (await client.ask('preview_password', writeRule(rule), {}, RULES)).password
      } catch (error) {
        client.report(error)
        return ''
      }
    },
    extendSession: client.extendSession,
    tick: client.tick
  }
}
