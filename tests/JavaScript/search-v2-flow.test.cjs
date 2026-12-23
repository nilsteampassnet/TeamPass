const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new search page (frontend/src/search).
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/search', file)).href)

const row = (id, change = {}) => ({ id, folder: 3, label: `Item ${id}`, selectable: true, overdue: false, favourite: false, ...change })
const page50 = (first, total) => ({ recordsFiltered: total, data: Array.from({ length: Math.min(50, total - first) }, (unused, index) => row(first + index + 1)) })
const TREE = { tree: [
  { id: 'li_3', parent: '#', text: 'Team', a_attr: { class: 'folder' }, title: 'Team', is_pf: 0, can_create: 1 }
] }

async function createPage ({ answers = {}, saved = null, term = 'item' } = {}) {
  const { createSearchFlow, createSearchState } = await load('flow.js')
  const page = { sent: [], notices: [], copied: [], remembered: [], timers: [], clock: 1000000 }
  const config = {
    sessionKey: 'KEY',
    serverTime: 1000,
    sessionEnd: 4600,
    user: { id: 7, readOnly: false },
    settings: { showDelay: 10, clipboardDelay: 30, several: true },
    texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  const answer = async (type, data) => {
    const value = typeof answers[type] === 'function' ? await answers[type](data) : answers[type]
    if (value instanceof Error) throw value
    return JSON.stringify(value ?? { error: false })
  }
  page.state = createSearchState(config, saved)
  if (!saved) page.state.term = term
  page.flow = createSearchFlow(page.state, config, {
    get: () => answer('tree'),
    post: (url, body) => {
      const sent = body.data === undefined ? body : JSON.parse(body.data)
      page.sent.push([url, body.type, sent])
      return answer(body.type, sent)
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? '').replace(/<[^>]+>/g, ''),
    decodeEntities: value => String(value ?? '').replaceAll('&#039;', '\'').replaceAll('&amp;', '&'),
    fromBase64: value => Buffer.from(value, 'base64').toString(),
    copy: async (value, clearAfter) => { page.copied.push([value, clearAfter]); return true },
    notify: (kind, text, help) => page.notices.push([kind, text, help]),
    navigate: () => {},
    remember: search => page.remembered.push(JSON.parse(JSON.stringify(search))),
    now: () => page.clock,
    setTimeout: (callback, delay) => page.timers.push({ callback, delay, on: true }),
    clearTimeout: id => { if (page.timers[id - 1]) page.timers[id - 1].on = false }
  })
  page.sentAs = type => page.sent.filter(call => call[1] === type).map(call => call[2])
  return page
}

test('the filters are sent as the classic page does, the unused ones left out', async () => {
  const { DEFAULT_FIELDS, hasCriteria, noFilters, searchPayload } = await load('filters.js')
  assert.deepEqual(searchPayload(' vpn ', noFilters()), { term: 'vpn', fields: DEFAULT_FIELDS })
  const payload = searchPayload('', {
    ...noFilters(), classification: [0, 3], health: ['weak', 'reused'], extensions: '.pdf, key;;txt', folder: { value: 4, label: 'x' },
    tags: ['a'], scope: 'personal', rotationPending: true, customField: 21, customValue: ' acme '
  })
  assert.deepEqual(payload, {
    term: '', fields: DEFAULT_FIELDS, classification: [0, 3], health: ['weak'], health_scan: ['reused'],
    attachment_extensions: ['pdf', 'key', 'txt'], rotation_status: ['pending'], folder: [4], tags: ['a'], scope_perso: 'personal',
    custom_field_value: 'acme', custom_field_id: [21]
  })
  assert.equal(hasCriteria(payload), true)
  // A field without a value bounds nothing
  assert.equal(hasCriteria(searchPayload('a b', { ...noFilters(), customField: 21 })), false)
  assert.equal(hasCriteria(searchPayload('a é1', noFilters())), true)
})

test('a period goes from the first second of its first day to the last one of its last day', async () => {
  const { noFilters, searchPayload } = await load('filters.js')
  const { created_from: from, created_to: to } = searchPayload('', { ...noFilters(), createdFrom: '2026-12-31', createdTo: '2026-12-31' })
  assert.equal(from, new Date(2026, 11, 31).getTime() / 1000)
  assert.equal(to, new Date(2027, 0, 1).getTime() / 1000 - 1)
})

test('the filters in use are listed and removed one by one', async () => {
  const { activeFilters, noFilters, withoutFilter } = await load('filters.js')
  const filters = { ...noFilters(), tags: ['a', 'b'], recent: true, customField: 3 }
  const list = activeFilters(filters, (key, value) => `${key}:${value}`)
  assert.deepEqual(list.map(entry => entry.label), ['tags:a', 'tags:b', 'recent:true'])
  assert.deepEqual(withoutFilter(filters, list[0]).tags, ['b'])
  assert.equal(withoutFilter(filters, list[2]).recent, false)
})

test('what the browser kept is only used when it has the expected shape', async () => {
  const { noFilters, restoreFilters } = await load('filters.js')
  assert.deepEqual(restoreFilters(null), noFilters())
  assert.deepEqual(restoreFilters({ tags: 'x', recent: 1, folder: { value: 'z' }, other: 1, scope: 'shared' }), { ...noFilters(), scope: 'shared' })
  const page = await createPage({ saved: { term: 5, sort: { by: 'constructor' } } })
  assert.deepEqual([page.state.term, page.state.sort], ['', { by: 'label', reverse: false }])
})

test('the results are read page by page, in the chosen order', async () => {
  const page = await createPage({ answers: { search: sent => page50(Number(sent.start), 120) } })
  await page.flow.search()
  assert.deepEqual([page.state.rows.length, page.state.total, page.flow.hasMore()], [50, 120, true])
  await page.flow.loadMore()
  await page.flow.loadMore()
  assert.deepEqual([page.state.rows.length, page.flow.hasMore()], [120, false])
  await page.flow.setSort({ by: 'path', reverse: true })
  const last = page.sentAs('search').at(-1)
  assert.deepEqual([last.format, last.start, last.length, last['order[0][column]'], last['order[0][dir]']], ['rows', 0, 50, 6, 'desc'])
  assert.equal(page.remembered.at(-1).sort.by, 'path')
})

test('an answer that arrives after a newer search is ignored', async () => {
  let release
  const page = await createPage({
    answers: { search: sent => JSON.parse(sent.filters).term === 'slow' ? new Promise(resolve => { release = () => resolve({ data: [row(1)], recordsFiltered: 1 }) }) : { data: [row(2)], recordsFiltered: 1 } }
  })
  page.state.term = 'slow'
  const slow = page.flow.search()
  page.state.term = 'fast'
  await page.flow.search()
  release()
  await slow
  assert.deepEqual([page.state.rows.map(item => item.id), page.state.loading], [[2], false])
})

test('typing waits for a pause, and nothing is asked without a criterion', async () => {
  const page = await createPage({ answers: { search: page50(0, 1) } })
  page.flow.searchSoon()
  page.state.term = 'items'
  page.flow.searchSoon()
  assert.deepEqual(page.timers.map(timer => timer.on), [false, true])
  await page.timers[1].callback()
  // The change of the page itself does not search twice
  page.flow.searchSoon()
  assert.equal(page.timers.filter(timer => timer.on).length, 0)
  page.state.term = 'i'
  await page.flow.search()
  assert.deepEqual([page.sentAs('search').length, page.state.searching, page.state.rows], [1, false, []])
})

test('a folder kept by the browser takes its current name, or goes away', async () => {
  const saved = { term: '', filters: { folder: { value: 4, label: 'Old' } } }
  const page = await createPage({ saved, answers: { filter_options: { folder: { id: 4, text: 'New' } }, search: page50(0, 1) } })
  await page.flow.start()
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(page.state.filters.folder.label, 'New')
  const gone = await createPage({ saved, answers: { filter_options: { folder: null }, search: page50(0, 1) } })
  await gone.flow.start()
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual([gone.state.filters.folder, gone.state.rows], [null, []])
})

test('an opened item is decoded, and its password is hidden again', async () => {
  const page = await createPage({ answers: {
    show_details_item: { error: false, show_details: 1, show_detail_option: 0, login: 'a&amp;b', url: '', description: '', tags: ['x', ''], pw_length: 6 },
    get_item_password: { error: false, password: Buffer.from('sécret').toString('base64') }
  } })
  await page.flow.openItem(row(1))
  assert.deepEqual([page.state.item.login, page.state.item.tags, page.state.item.hasPassword], ['a&b', ['x'], true])
  await page.flow.showSecret()
  assert.equal(page.state.secret, 'sécret')
  assert.equal(page.timers.at(-1).delay, 10000)
  page.timers.at(-1).callback()
  assert.equal(page.state.secret, '')
  await page.flow.copyPassword(1)
  assert.deepEqual(page.copied, [['sécret', 30]])
  assert.deepEqual(page.sentAs('get_item_password').map(sent => sent.action), ['at_password_shown', 'at_password_copied'])
  assert.equal(page.state.secret, '')
})

test('a refused item says why, and shows nothing', async () => {
  const page = await createPage({ answers: { show_details_item: { error: false, show_details: 0 } } })
  await page.flow.openItem(row(1))
  assert.deepEqual([page.state.item, page.state.itemProblem], [null, 'not_allowed_to_see_pw'])
})

test('a favourite changes once the server has accepted it', async () => {
  const page = await createPage({ answers: { add_fav: { error: true, message: 'No' } } })
  const item = row(1)
  await page.flow.toggleFavourite(item)
  assert.deepEqual([item.favourite, page.notices[0][0], page.state.starring], [false, 'error', []])
})

test('only the items the user can modify are moved, and the others stay', async () => {
  const page = await createPage({ answers: {
    search: { data: [row(1), row(2, { selectable: false }), row(4, { folder: 9 })], recordsFiltered: 3 }, tree: TREE, mass_move_items: { error: false }
  } })
  await page.flow.search()
  page.flow.setSelecting(true)
  page.flow.selectAll(true)
  assert.deepEqual(page.state.selection, [1, 4])
  await page.flow.openMany('move')
  await page.flow.performMany()
  assert.equal(page.sentAs('mass_move_items').length, 0)
  await page.flow.chooseTarget(9)
  await page.flow.performMany()
  // Item 4 is already there
  assert.deepEqual(page.sentAs('mass_move_items'), [{ item_ids: '1', folder_id: 9 }])
  assert.deepEqual([page.state.dialog, page.state.selection, page.notices.at(-1)[1]], [null, null, 'vault_moved'])
})
