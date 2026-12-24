const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new favourites page (frontend/src/favourites/flow.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/favourites/flow.js')).href)

const raw = (id, change = {}) => ({
  id, label: `Item ${id}`, description: '', login: 'ann', url: '', folder_id: 3, folder: 'Team', icon: '', perso: 0, tags: [],
  expired: 0, added_at: id, last_used: 0, views: 0, ...change
})
const list = (items, unavailable = []) => ({ error: false, items, unavailable: unavailable.length, unavailable_items: unavailable })

async function createPage ({ answers = {}, saved = {} } = {}) {
  const { createFavouritesFlow, createFavouritesState } = await load()
  const page = { sent: [], notices: [], copied: [], remembered: [], timers: [] }
  const config = {
    sessionKey: 'KEY',
    serverTime: 1000,
    sessionEnd: 4600,
    user: { id: 7 },
    settings: { showDelay: 10, clipboardDelay: 30 },
    texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  page.state = createFavouritesState(config, saved)
  page.flow = createFavouritesFlow(page.state, config, {
    post: async (url, body) => {
      const { type, key, ...fields } = body
      page.sent.push([type, fields])
      const value = typeof answers[type] === 'function' ? await answers[type](fields) : answers[type]
      return typeof value === 'string' ? value : JSON.stringify(value ?? { error: false })
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? '').replace(/<[^>]+>/g, ''),
    fromBase64: value => Buffer.from(value, 'base64').toString(),
    copy: async (value, clearAfter) => { page.copied.push([value, clearAfter]); return true },
    notify: (...notice) => page.notices.push(notice),
    navigate: () => {},
    remember: display => page.remembered.push(display),
    now: () => 1000000,
    setTimeout: (callback, delay) => page.timers.push({ callback, delay }),
    clearTimeout: () => {}
  })
  page.ids = () => page.state.items.map(item => item.id)
  return page
}

test('the favourites are filtered on every word, without the accents, and sorted', async () => {
  const { arrange } = await load()
  const page = await createPage({ answers: { get_favorites: list([
    raw(1, { label: 'Électricité', tags: ['Prod'] }), raw(2, { label: 'Zoé', folder: 'Alpha', last_used: 5 }), raw(3, { label: 'alpha 10' }), raw(4, { label: 'Alpha 2' })
  ]) } })
  await page.flow.load()
  const ids = (term, sort = 'recent') => arrange(page.state.items, term, sort).map(item => item.id)
  assert.deepEqual(ids(''), [4, 3, 2, 1])
  assert.deepEqual(ids('', 'label'), [4, 3, 1, 2])
  assert.deepEqual(ids('', 'folder'), [2, 4, 3, 1])
  assert.equal(ids('', 'used')[0], 2)
  assert.deepEqual(ids(' electricite  PROD '), [1])
  assert.deepEqual(ids('electricite dev'), [])
  // The list itself keeps its order
  assert.deepEqual(page.ids(), [1, 2, 3, 4])
})

test('two folders of the same name are not merged', async () => {
  const { groupByFolder } = await load()
  const groups = groupByFolder([{ folderId: 3, folder: 'A' }, { folderId: 4, folder: 'A' }, { folderId: 3, folder: 'A' }])
  assert.deepEqual(groups.map(group => [group.id, group.items.length]), [[3, 2], [4, 1]])
})

test('the display is shared with the classic page, whatever the browser holds', async () => {
  const page = await createPage({ saved: { sort: 'used', view: 'list', group: '1' } })
  assert.deepEqual([page.state.sort, page.state.view, page.state.grouped], ['used', 'list', true])
  page.flow.setDisplay({ grouped: false })
  assert.deepEqual(page.remembered, [{ sort: 'used', view: 'list', group: '0' }])
  const other = await createPage({ saved: { sort: 'constructor', view: null } })
  assert.deepEqual([other.state.sort, other.state.view, other.state.grouped], ['recent', 'grid', false])
})

test('a removed favourite can be put back, an unavailable one cannot', async () => {
  let stored = list([raw(1), raw(2)], [{ id: 9, added_at: 5 }])
  const page = await createPage({ answers: { get_favorites: () => stored } })
  await page.flow.load()
  page.state.showUnavailable = true
  await page.flow.remove(9)
  assert.deepEqual([page.state.unavailable, page.state.showUnavailable], [[], false])
  assert.deepEqual(page.notices.pop(), ['info', 'favorites_removed'])
  await page.flow.remove(1)
  assert.deepEqual([page.ids(), page.state.busy], [[2], []])
  const [, , label, undo, duration] = page.notices.pop()
  assert.deepEqual([label, duration], ['favorites_undo', 8000])
  stored = list([raw(1), raw(2)])
  await undo()
  assert.deepEqual(page.sent.at(-2), ['add_fav', { id: 1 }])
  assert.deepEqual(page.ids(), [1, 2])
})

test('a refused removal changes nothing', async () => {
  const page = await createPage({ answers: { get_favorites: list([raw(1)]), del_fav: { error: true, message: '<b>No</b>' } } })
  await page.flow.load()
  await page.flow.remove(1)
  assert.deepEqual([page.ids(), page.notices, page.state.busy], [[1], [['error', 'No']], []])
})

test('a list asked before a removal does not bring the item back', async () => {
  let release
  const page = await createPage({ answers: { get_favorites: list([raw(1), raw(2)]) } })
  await page.flow.load()
  const late = await createPage({ answers: { get_favorites: () => new Promise(resolve => { release = () => resolve(list([raw(1), raw(2)])) }) } })
  late.state.items = page.state.items
  late.state.loaded = true
  const loading = late.flow.load()
  await late.flow.remove(1)
  release()
  await loading
  assert.deepEqual(late.ids(), [2])
})

test('one password is shown at a time, and hidden again', async () => {
  const page = await createPage({ answers: { get_item_password: ({ item_id: id }) => ({ error: false, password: Buffer.from(id === 3 ? '' : `sécret${id}`).toString('base64') }) } })
  await page.flow.toggleSecret(1)
  assert.deepEqual([page.state.secret, page.timers.at(-1).delay], [{ id: 1, value: 'sécret1' }, 10000])
  await page.flow.toggleSecret(2)
  assert.equal(page.state.secret.value, 'sécret2')
  page.timers.at(-1).callback()
  assert.equal(page.state.secret.value, '')
  // Hidden before the answer: it must not come up afterwards
  const asked = page.flow.toggleSecret(1)
  await page.flow.toggleSecret(3)
  await asked
  assert.deepEqual([page.state.secret.value, page.notices], ['', [['info', 'password_is_empty']]])
  assert.equal(await page.flow.copyPassword(1), true)
  assert.equal(await page.flow.copyPassword(3), false)
  assert.deepEqual(page.copied, [['sécret1', 30]])
  assert.deepEqual([...new Set(page.sent.map(call => call[1].action))], ['at_password_shown', 'at_password_copied'])
})

test('the clean-up removes the unavailable favourites only', async () => {
  const page = await createPage({ answers: { get_favorites: list([raw(1)], [{ id: 9, added_at: 5 }]) } })
  await page.flow.load()
  await page.flow.cleanUp()
  assert.deepEqual([page.ids(), page.state.unavailable, page.state.cleaning, page.sent.at(-1)[0]], [[1], [], false, 'cleanup_unavailable'])
})

test('a first load that fails says why, and can be tried again', async () => {
  let answer = 'not json'
  const page = await createPage({ answers: { get_favorites: () => answer } })
  await page.flow.load()
  assert.deepEqual([page.state.loaded, page.state.problem], [false, 'server_answer_error'])
  answer = list([raw(1)])
  await page.flow.load()
  assert.deepEqual([page.state.loaded, page.state.problem, page.ids()], [true, '', [1]])
})
