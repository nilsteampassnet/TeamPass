const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new renewal page (frontend/src/renewal/flow.js) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/renewal/flow.js')).href)
const settle = () => new Promise(resolve => setImmediate(resolve))
const raw = (id, change = {}) => ({ id, folder: 3, label: `Item ${id}`, path: ['A', 'B'], expires: 2000, ...change })

async function createPage (answer) {
  const { createRenewalFlow, createRenewalState } = await load()
  const page = { sent: [], notices: [], timers: [] }
  const config = { sessionKey: 'KEY', serverTime: 1000, sessionEnd: 4600, user: { id: 7 }, texts: new Proxy({}, { get: (target, key) => String(key) }) }
  page.state = createRenewalState(config)
  page.flow = createRenewalFlow(page.state, config, {
    post: async (url, fields) => {
      page.sent.push([url, fields])
      return JSON.stringify(await answer(fields))
    },
    notify: (...notice) => page.notices.push(notice),
    navigate: () => {},
    now: () => 1000000,
    setTimeout: callback => page.timers.push(callback),
    clearTimeout: timer => { if (timer) page.timers[timer - 1] = null }
  })
  return page
}

test('a deadline is passed, close or far', async () => {
  const { urgency } = await load()
  assert.deepEqual([urgency(100, 100, 30), urgency(100 + 30 * 86400, 100, 30), urgency(101 + 30 * 86400, 100, 30)], ['expired', 'soon', 'later'])
})

test('the list is asked as data, the nearest deadline first', async () => {
  const page = await createPage(() => ({ data: [raw(1), raw(2, { path: ['7', 'Bank'] })], recordsFiltered: 2 }))
  await page.flow.start()
  const [url, fields] = page.sent[0]
  assert.equal(url, 'sources/expired.datatables.php')
  assert.deepEqual([fields.format, fields.start, fields['order[0][column]'], fields['order[0][dir]'], 'dateCriteria' in fields], ['rows', 0, 1, 'asc', false])
  assert.deepEqual(page.state.rows.map(row => row.path), ['A › B', 'vault_personal_folder › Bank'])
  assert.deepEqual([page.state.total, page.state.loaded, page.state.loading], [2, true, false])
})

test('the limit is the chosen day of the user, and the filters can be removed together', async () => {
  const page = await createPage(() => ({ data: [], recordsFiltered: 0 }))
  await page.flow.setFilters({ until: '2026-12-31', sort: 'latest' })
  const [, fields] = page.sent[0]
  assert.equal(fields.dateCriteria, new Date(2026, 11, 31).getTime())
  assert.equal(fields['order[0][dir]'], 'desc')
  assert.equal(page.flow.isFiltered(), true)
  await page.flow.clearFilters()
  assert.deepEqual([page.flow.isFiltered(), 'dateCriteria' in page.sent[1][1], page.state.sort], [false, false, 'latest'])
})

test('the search is asked after a pause, once', async () => {
  const page = await createPage(() => ({ data: [], recordsFiltered: 0 }))
  page.flow.type('a')
  page.flow.type('ab ')
  assert.equal(page.sent.length, 0)
  page.timers.filter(Boolean).forEach(callback => callback())
  await settle()
  assert.deepEqual(page.sent.map(([, fields]) => fields['search[value]']), ['ab'])
})

test('a late answer never replaces the one of the current filters', async () => {
  const waiting = []
  const page = await createPage(fields => new Promise(resolve => waiting.push(() => resolve({ data: [raw(fields['order[0][column]'])], recordsFiltered: 1 }))))
  const first = page.flow.setFilters({ sort: 'label' })
  const second = page.flow.setFilters({ sort: 'folder' })
  await settle()
  waiting[1]()
  await second
  waiting[0]()
  await first
  assert.deepEqual([page.state.rows[0].id, page.state.loading], [2, false])
})

test('the next lines are added without repeating any, and the end is reached', async () => {
  const page = await createPage(({ start }) => ({ data: start === 0 ? [raw(1), raw(2)] : start === 2 ? [raw(2), raw(3)] : [raw(3)], recordsFiltered: 4 }))
  await page.flow.start()
  await page.flow.loadMore()
  assert.deepEqual([page.state.rows.map(row => row.id), page.state.total], [[1, 2, 3], 4])
  await page.flow.loadMore()
  assert.deepEqual([page.state.rows.length, page.state.total, page.state.loadingMore], [3, 3, false])
})

test('an unreadable answer is told on the page', async () => {
  const page = await createPage(() => ({}))
  await page.flow.start()
  assert.deepEqual([page.state.problem, page.state.loading, page.state.loaded], ['server_answer_error', false, false])
})
