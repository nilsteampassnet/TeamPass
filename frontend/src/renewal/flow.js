// Data and decisions of the renewal page: list of the deadlines, filters, order.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'

const HANDLER = 'sources/expired.datatables.php'
const PAGE = 50
const TYPING = 400
const DAY = 86400

// Column of the server and direction
const ORDERS = { date: [1, 'asc'], latest: [1, 'desc'], label: [0, 'asc'], folder: [2, 'asc'] }
export const SORTS = Object.keys(ORDERS)

/**
 * @param {number} deadline Seconds
 * @param {number} now Seconds
 * @param {number} soonDays Days before the deadline from which it is close
 * @returns {string} 'expired', 'soon' or 'later'
 */
export const urgency = (deadline, now, soonDays) => deadline <= now ? 'expired' : deadline - now <= soonDays * DAY ? 'soon' : 'later'

/**
 * @param {object} config Data written by app/core/renewal_v2.php
 * @returns {object} State of the page, to make reactive
 */
export function createRenewalState (config) {
  return {
    rows: [],
    total: 0,
    term: '',
    // Such as "2026-12-31", empty for every deadline
    until: '',
    sort: SORTS[0],
    loaded: false,
    loading: false,
    loadingMore: false,
    problem: '',
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createRenewalState()
 * @param {object} config Data written by app/core/renewal_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createRenewalFlow (state, config, env) {
  const client = createClient(state, config, env, HANDLER)
  let turn = 0
  let typing = null

  const readRow = row => {
    // The personal folder is titled with the id of its owner
    const [root, ...below] = row.path
    const path = [root === String(config.user.id) ? config.texts.vault_personal_folder : root, ...below]
    return { id: Number(row.id), folder: Number(row.folder), label: row.label, path: path.join(' › '), expires: Number(row.expires) }
  }

  const ask = async start => {
    const [column, direction] = ORDERS[state.sort]
    const fields = {
      format: 'rows', draw: 1, start, length: PAGE, 'order[0][column]': column, 'order[0][dir]': direction, 'search[value]': state.term.trim()
    }
    if (state.until !== '') {
      const [year, month, day] = state.until.split('-').map(Number)
      // Midnight for the user: the server goes to the end of that day
      fields.dateCriteria = new Date(year, month - 1, day).getTime()
    }
    return client.read(await client.request(() => env.post(HANDLER, fields)), text => {
      const { data, recordsFiltered } = JSON.parse(text)
      return { rows: data.map(readRow), total: Number(recordsFiltered) }
    })
  }

  const load = async () => {
    env.clearTimeout(typing)
    const mine = ++turn
    state.loading = true
    state.loadingMore = false
    state.problem = ''
    try {
      const { rows, total } = await ask(0)
      if (mine !== turn) return
      Object.assign(state, { rows, total, loaded: true })
    } catch (error) {
      if (mine !== turn || client.isOver(error)) return
      state.problem = error.message
    }
    state.loading = false
  }

  const loadMore = async () => {
    if (state.loadingMore || state.loading) return
    const mine = turn
    state.loadingMore = true
    try {
      const { rows, total } = await ask(state.rows.length)
      if (mine !== turn) return
      // A password renewed meanwhile shifts the list: no item twice
      const known = new Set(state.rows.map(row => row.id))
      const added = rows.filter(row => !known.has(row.id))
      state.rows.push(...added)
      state.total = added.length === 0 ? state.rows.length : total
    } catch (error) {
      if (mine !== turn) return
      client.report(error)
    }
    state.loadingMore = false
  }

  const setFilters = change => {
    Object.assign(state, change)
    return load()
  }

  const type = term => {
    state.term = term
    env.clearTimeout(typing)
    typing = env.setTimeout(load, TYPING)
  }

  return {
    start: load,
    load,
    loadMore,
    setFilters,
    type,
    isFiltered: () => state.term.trim() !== '' || state.until !== '',
    clearFilters: () => setFilters({ term: '', until: '' }),
    extendSession: client.extendSession,
    tick: client.tick
  }
}
