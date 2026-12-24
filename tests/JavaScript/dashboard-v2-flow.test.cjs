const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new security posture page (frontend/src/dashboard/flow.js) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/dashboard/flow.js')).href)
const settle = () => new Promise(resolve => setImmediate(resolve))

const raw = (id, change = {}) => ({ id, folder_id: 3, label: `Item ${id}`, path: 'A › B', last_change: 100, can_fix: 1, flag_weak: 1, ...change })
const summary = (list = [raw(1)], change = {}) => ({
  error: false, list, list_total: list.length, counts: { total: 12, weak: 4, reused: 2 }, last_scan: 500, folders: [{ id: 3, path: 'A › B' }], ...change
})
const SCORE = {
  error: false, score: 72, band: 'good', scanned: true, delta: -4, weights: { weak: 3 },
  top3: [{ key: 'weak', count: 4 }, { key: 'other', count: 1 }], worst_item: { id: 9, folder_id: 3 }
}

async function createPage ({ answers = {}, saved = null, hibp = true } = {}) {
  const { createDashboardFlow, createDashboardState } = await load()
  const page = { sent: [], notices: [], remembered: [], timers: [], visited: [], time: 1000000 }
  const config = {
    sessionKey: 'KEY', serverTime: 1000, sessionEnd: 4600, user: { id: 7 }, settings: { hibp }, texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  page.state = createDashboardState(config, saved)
  page.flow = createDashboardFlow(page.state, config, {
    post: async (url, { type, key, ...fields }) => {
      page.sent.push([type, fields])
      const defaults = { get_summary: summary(), get_score: SCORE, finalize_scan: { error: false } }
      const answer = answers[type] ?? defaults[type]
      return JSON.stringify(typeof answer === 'function' ? await answer(fields) : answer)
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? ''),
    decodeEntities: value => String(value ?? '').replaceAll('&lt;', '<').replaceAll('&eacute;', 'é'),
    notify: (...notice) => page.notices.push(notice),
    navigate: url => page.visited.push(url),
    remember: filters => page.remembered.push(filters),
    now: () => page.time,
    setTimeout: callback => page.timers.push(callback),
    clearTimeout: timer => { if (timer) page.timers[timer - 1] = null }
  })
  page.asked = type => page.sent.filter(([sent]) => sent === type).map(([, fields]) => fields)
  return page
}

test('the page shows the counts, the list and the score', async () => {
  const page = await createPage({ answers: { get_summary: summary([
    raw(1, { label: '&lt;caf&eacute;>', path: '7 › Sub', flag_breached: 1, flag_no_expiry: 1, can_fix: 0 }), raw(2, { path: '71 › 7' })
  ]) } })
  await page.flow.start()
  const [first, second] = page.state.rows
  assert.deepEqual([first.label, first.path, first.flags, first.canFix], ['<café>', 'vault_personal_folder › Sub', ['breached', 'weak', 'no_expiry'], false])
  assert.deepEqual([second.path, second.canFix], ['71 › 7', true])
  assert.deepEqual([page.state.counts.weak, page.state.counts.breached, page.state.itemsCount, page.state.lastScan], [4, 0, 12, 500])
  const { value, band, delta, top, worst } = page.state.score
  assert.deepEqual([value, band, delta, top], [72, 'good', -4, [{ flag: 'weak', count: 4 }]])
  assert.equal(worst, 'index.php?page=items&group=3&id=9&action=edit')
})

test('no link to fix is offered when nothing can be edited', async () => {
  const page = await createPage({ answers: { get_score: { ...SCORE, worst_item: null, delta: null } } })
  await page.flow.start()
  assert.deepEqual([page.state.score.worst, page.state.score.delta], ['', 0])
})

test('the filters come back with the tab, and unknown values are ignored', async () => {
  const { readFilters } = await load()
  assert.deepEqual(readFilters(null), { flag: '', folder: 0, text: '', sort: 'severity' })
  assert.deepEqual(readFilters({ flag: 'x', folder: 'y', text: 4, sort: 'z' }), { flag: '', folder: 0, text: '', sort: 'severity' })
  const page = await createPage({ saved: { flag: 'weak', folder: 3, text: 'abc', sort: 'oldest' } })
  assert.equal(page.state.term, 'abc')
  await page.flow.load()
  assert.deepEqual(page.asked('get_summary'), [{ offset: 0, limit: 100, filter_flag: 'weak', filter_folder: 3, filter_text: 'abc', sort: 'oldest' }])
  await page.flow.clearFilters()
  assert.deepEqual(page.remembered.at(-1), { flag: '', folder: 0, text: '', sort: 'oldest' })
  assert.deepEqual([page.state.term, page.flow.isFiltered()], ['', false])
})

test('a folder without anything left to fix is dropped, and the list asked again', async () => {
  const page = await createPage({ saved: { folder: 8 } })
  await page.flow.load()
  assert.deepEqual(page.asked('get_summary').map(fields => fields.filter_folder), [8, 0])
  assert.deepEqual([page.state.filters.folder, page.state.loading, page.state.rows.length], [0, false, 1])
})

test('an indicator filters, and a second click shows everything again', async () => {
  const page = await createPage()
  await page.flow.toggleFlag('weak')
  await page.flow.toggleFlag('weak')
  assert.deepEqual(page.asked('get_summary').map(fields => fields.filter_flag), ['weak', ''])
})

test('the text is asked after a pause, once, or at once with Enter', async () => {
  const page = await createPage()
  page.flow.type('a')
  page.flow.type('ab ')
  assert.equal(page.sent.length, 0)
  page.timers.filter(Boolean).forEach(callback => callback())
  await settle()
  page.flow.applyTerm()
  assert.deepEqual(page.asked('get_summary').map(fields => fields.filter_text), ['ab'])
})

test('a late answer never replaces the one of the current filters', async () => {
  const waiting = []
  const page = await createPage({ answers: { get_summary: fields => new Promise(resolve => waiting.push(() => resolve(summary([raw(fields.filter_flag === 'weak' ? 1 : 2)])))) } })
  const first = page.flow.setFilters({ flag: 'weak' })
  const second = page.flow.setFilters({ flag: 'reused' })
  await settle()
  waiting[1]()
  await second
  waiting[0]()
  await first
  assert.deepEqual([page.state.rows[0].id, page.state.loading], [2, false])
})

test('the next lines are added without repeating any', async () => {
  const page = await createPage({ answers: { get_summary: ({ offset }) => offset === 0
    ? summary([raw(1), raw(2)], { list_total: 4 })
    : offset === 2 ? { error: false, list: [raw(2), raw(3)], list_total: 4 } : { error: false, list: [], list_total: 4 } } })
  await page.flow.load()
  await page.flow.loadMore()
  assert.deepEqual(page.state.rows.map(row => row.id), [1, 2, 3])
  await page.flow.loadMore()
  assert.deepEqual([page.state.total, page.state.loadingMore], [3, false])
})

test('the scan goes to the end by parts, then everything is read again', async () => {
  const page = await createPage({ answers: { deep_scan_chunk: ({ offset }) => ({ error: false, next_offset: offset + 50, total: 120, done: offset === 100, skipped_count: 1 }) } })
  page.state.scan.hibp = true
  const scanning = page.flow.scan()
  page.flow.scan()
  await scanning
  assert.deepEqual(page.asked('deep_scan_chunk').map(fields => [fields.offset, fields.limit, fields.include_hibp]), [[0, 50, 1], [50, 50, 1], [100, 50, 1]])
  assert.deepEqual(page.sent.map(([type]) => type).slice(3), ['finalize_scan', 'get_summary', 'get_score'])
  assert.deepEqual(page.notices, [['warning', 'security_dashboard_scan_done_skipped']])
  assert.deepEqual([page.state.scan.running, page.state.scan.percent], [false, 100])
})

test('the breach detection is never asked when the administrator disabled it', async () => {
  const page = await createPage({ hibp: false, answers: { deep_scan_chunk: { error: false, next_offset: 0, total: 0, done: true } } })
  page.state.scan.hibp = true
  await page.flow.scan()
  assert.deepEqual(page.asked('deep_scan_chunk').map(fields => fields.include_hibp), [0])
})

test('a scan that does not move forward stops, a refused one says why', async () => {
  const still = await createPage({ answers: { deep_scan_chunk: { error: false, next_offset: 0, total: 10, done: false } } })
  await still.flow.scan()
  assert.equal(still.asked('deep_scan_chunk').length, 1)
  const refused = await createPage({ answers: { deep_scan_chunk: { error: true, message: 'no key' } } })
  await refused.flow.scan()
  assert.deepEqual(refused.notices, [['error', 'security_dashboard_scan_failed', 'no key']])
  assert.deepEqual([refused.asked('finalize_scan').length, refused.state.scan.running], [0, false])
})

test('a first failure fills the page, a later one keeps the list', async () => {
  let fails = true
  const page = await createPage({ answers: { get_summary: () => fails ? { error: true, message: 'down' } : summary() } })
  await page.flow.load()
  assert.deepEqual([page.state.problem, page.state.loaded], ['down', false])
  fails = false
  await page.flow.load()
  fails = true
  await page.flow.load()
  assert.deepEqual([page.state.problem, page.state.rows.length, page.notices], ['', 1, [['error', 'down']]])
})
