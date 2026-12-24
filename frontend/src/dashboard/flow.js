// Data and decisions of the security posture page: score, indicators, list to fix, scan.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'

const DASHBOARD = 'sources/dashboard.queries.php'
const PAGE = 100
const CHUNK = 50
const SEARCH_DELAY = 350

/** Issues that lower the score, worst first, then the ones shown for information. */
export const SCORED = ['breached', 'reused', 'weak', 'overdue']
export const INFORMATIVE = ['orphaned', 'unassessed', 'no_expiry', 'overshared']
export const FLAGS = [...SCORED, ...INFORMATIVE]
export const SORTS = ['severity', 'oldest', 'label', 'folder']

/**
 * @param {number} id Item
 * @param {number} folder Its folder
 * @param {boolean} edit Open its form too
 * @returns {string}
 */
export const itemAddress = (id, folder, edit = false) =>
  `index.php?page=items&group=${folder}&id=${id}${edit ? '&action=edit' : ''}`

/**
 * @param {object} saved Filters kept by the tab, in the format of the classic page
 * @returns {{flag: string, folder: number, text: string, sort: string}}
 */
export const readFilters = saved => ({
  flag: FLAGS.includes(saved?.flag) ? saved.flag : '',
  folder: Number.parseInt(saved?.folder, 10) || 0,
  text: typeof saved?.text === 'string' ? saved.text : '',
  sort: SORTS.includes(saved?.sort) ? saved.sort : SORTS[0]
})

/**
 * @param {object} config Data written by app/core/dashboard_v2.php
 * @param {object} saved Filters kept by the tab, shared with the classic page
 * @returns {object} State of the page, to make reactive
 */
export function createDashboardState (config, saved = null) {
  const filters = readFilters(saved)
  return {
    filters,
    // What is being typed: it reaches the filters after a short pause
    term: filters.text,
    loaded: false,
    loading: false,
    loadingMore: false,
    problem: '',
    counts: Object.fromEntries(FLAGS.map(flag => [flag, 0])),
    itemsCount: 0,
    lastScan: 0,
    folders: [],
    rows: [],
    total: 0,
    score: null,
    scan: { running: false, percent: 0, hibp: false },
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createDashboardState()
 * @param {object} config Data written by app/core/dashboard_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createDashboardFlow (state, config, env) {
  const { texts } = config
  const client = createClient(state, config, env, DASHBOARD)
  const { ask, report, isOver } = client
  let loadTurn = 0
  let typing = null

  // The root of the personal folders is stored under the id of its owner
  const pathOf = value => {
    const path = env.decodeEntities(value).split(' › ')
    if (path[0] === String(config.user.id)) {
      path[0] = texts.vault_personal_folder
    }
    return path.join(' › ')
  }

  const readRow = raw => ({
    id: Number(raw.id),
    folder: Number(raw.folder_id),
    label: env.decodeEntities(raw.label),
    path: pathOf(raw.path),
    changed: Number(raw.last_change),
    flags: FLAGS.filter(flag => Number(raw['flag_' + flag]) === 1),
    canFix: Number(raw.can_fix) === 1
  })

  const askList = offset => ask('get_summary', null, {
    offset,
    limit: PAGE,
    filter_flag: state.filters.flag,
    filter_folder: state.filters.folder,
    filter_text: state.filters.text,
    sort: state.filters.sort
  })

  const isFiltered = () => state.filters.flag !== '' || state.filters.folder > 0 || state.filters.text !== ''

  const load = async () => {
    const turn = ++loadTurn
    state.loading = true
    state.loadingMore = false
    state.problem = ''
    try {
      const answer = await askList(0)
      if (turn !== loadTurn) return
      state.folders = answer.folders.map(folder => ({ id: Number(folder.id), path: pathOf(folder.path) }))
      // Its last item was fixed meanwhile, or the filter comes from an earlier visit
      if (state.filters.folder > 0 && !state.folders.some(folder => folder.id === state.filters.folder)) {
        state.filters.folder = 0
        env.remember({ ...state.filters })
        await load()
        return
      }
      for (const flag of FLAGS) {
        state.counts[flag] = Number(answer.counts[flag]) || 0
      }
      state.itemsCount = Number(answer.counts.total) || 0
      state.lastScan = Number(answer.last_scan) || 0
      state.rows = answer.list.map(readRow)
      state.total = Number(answer.list_total) || 0
      state.loaded = true
    } catch (error) {
      if (turn !== loadTurn || isOver(error)) return
      if (state.loaded) {
        report(error)
      } else {
        state.problem = error.message
      }
    }
    state.loading = false
  }

  const loadMore = async () => {
    if (state.loadingMore || state.loading) return
    const turn = loadTurn
    state.loadingMore = true
    try {
      const answer = await askList(state.rows.length)
      if (turn !== loadTurn) return
      const known = new Set(state.rows.map(row => row.id))
      const rows = answer.list.map(readRow)
      state.rows.push(...rows.filter(row => !known.has(row.id)))
      // Nothing left, whatever the total said
      state.total = rows.length ? Number(answer.list_total) || 0 : state.rows.length
    } catch (error) {
      if (turn !== loadTurn) return
      report(error)
    }
    state.loadingMore = false
  }

  const loadScore = async () => {
    try {
      const answer = await ask('get_score')
      const worst = answer.worst_item
      state.score = {
        value: Number(answer.score) || 0,
        band: String(answer.band),
        scanned: answer.scanned === true,
        delta: Number(answer.delta) || 0,
        weights: answer.weights ?? {},
        top: (answer.top3 ?? []).filter(({ key }) => FLAGS.includes(key)).map(({ key, count }) => ({ flag: key, count: Number(count) })),
        worst: Number(worst?.id) > 0 ? itemAddress(Number(worst.id), Number(worst.folder_id), true) : ''
      }
    } catch (error) {
      report(error)
    }
  }

  const setFilters = change => {
    Object.assign(state.filters, change)
    env.remember({ ...state.filters })
    return load()
  }

  const toggleFlag = flag => setFilters({ flag: state.filters.flag === flag ? '' : flag })

  const applyTerm = () => {
    env.clearTimeout(typing)
    const text = state.term.trim()
    if (text !== state.filters.text) {
      setFilters({ text })
    }
  }

  const type = term => {
    state.term = term
    env.clearTimeout(typing)
    typing = env.setTimeout(applyTerm, SEARCH_DELAY)
  }

  // The order is a preference, not a filter
  const clearFilters = () => {
    env.clearTimeout(typing)
    state.term = ''
    return setFilters({ flag: '', folder: 0, text: '' })
  }

  // The passwords are read by the server with the keys of this session, a few at a time
  const scan = async () => {
    if (state.scan.running) return
    Object.assign(state.scan, { running: true, percent: 0 })
    const includeHibp = config.settings.hibp && state.scan.hibp ? 1 : 0
    let offset = 0
    let skipped = 0
    try {
      for (let done = false; !done;) {
        const answer = await ask('deep_scan_chunk', null, { offset, limit: CHUNK, include_hibp: includeHibp })
        const next = Number(answer.next_offset) || 0
        skipped += Number(answer.skipped_count) || 0
        state.scan.percent = Number(answer.total) > 0 ? Math.min(100, Math.round(next / Number(answer.total) * 100)) : 100
        done = answer.done === true || next <= offset
        offset = next
      }
      await ask('finalize_scan')
      env.notify(
        skipped > 0 ? 'warning' : 'success',
        skipped > 0 ? texts.security_dashboard_scan_done_skipped.replace('#count#', skipped) : texts.security_dashboard_scan_done
      )
    } catch (error) {
      if (isOver(error)) return
      env.notify('error', texts.security_dashboard_scan_failed, error.message === texts.server_answer_error ? '' : error.message)
    }
    state.scan.running = false
    await Promise.all([load(), loadScore()])
  }

  return {
    start: () => Promise.all([load(), loadScore()]),
    load,
    loadMore,
    toggleFlag,
    setFilters,
    type,
    applyTerm,
    clearFilters,
    isFiltered,
    scan,
    extendSession: client.extendSession,
    tick: client.tick
  }
}
