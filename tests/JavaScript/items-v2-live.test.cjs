const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the live updates (frontend/src/items/live.js) with a fake connection.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/items/live.js')).href)
const settle = () => new Promise(resolve => setImmediate(resolve))

async function createPage ({ live = { url: '/ws', token: 'T' }, state = {}, revision = '1', subscribe = () => ({}) } = {}) {
  const { createLive } = await load()
  const page = { done: [], sent: [], notices: [], time: 1000000, connected: false, handlers: {}, revision }
  page.state = {
    folderId: 1,
    searching: false,
    rows: [{ id: 10, folder: 1 }],
    openId: 0,
    item: null,
    form: null,
    dialog: null,
    listLoading: false,
    itemLoading: false,
    foldersReady: true,
    live: { lost: false, failed: false, locks: {}, viewers: {} },
    ...state
  }
  const client = {
    on: (name, handler) => { page.handlers[name] = handler },
    onOpen: callback => { page.open = () => { page.connected = true; callback() } },
    onClose: callback => { page.close = () => { page.connected = false; callback() } },
    connect: async () => { page.connections = (page.connections ?? 0) + 1 },
    isConnectedNow: () => page.connected,
    subscribeToFolder: async id => { page.sent.push(['subscribe', id]); const answer = subscribe(id); if (answer.error_code) throw answer; return answer },
    unsubscribeFromFolder: async id => { page.sent.push(['unsubscribe', id]) },
    send: async message => { page.sent.push([message.action, message.data.item_id]) }
  }
  const did = name => async () => { page.done.push(name) }
  page.live = createLive(page.state, {
    live, user: { id: 7 }, texts: new Proxy({}, { get: (target, key) => String(key) })
  }, {
    now: () => page.time,
    notify: (...notice) => page.notices.push(notice),
    reload: () => {},
    connectLive: () => client
  }, {
    ask: async (type, data, fields) => {
      assert.equal(type, 'refreshItemAttachments')
      page.done.push('check ' + fields.id)
      if (page.revision === null) throw Object.assign(new Error('refused'), { answer: { view_unavailable: true } })
      return { item_revision: page.revision }
    },
    folder: id => ({ 1: { blocked: false }, 2: { blocked: false }, 3: { blocked: true } })[id],
    closeItem: () => { page.state.item = null; page.state.openId = 0; page.done.push('close') },
    reloadItem: async () => { page.state.item = { ...page.state.item, revision: page.revision }; page.done.push('reload') },
    refreshList: did('list'),
    refreshFolders: did('folders'),
    loadBell: did('bell'),
    syncSession: did('session')
  })
  page.live.start()
  page.tell = async (name, data = {}) => { page.handlers[name](data); await page.live.tick(); await settle() }
  page.tick = async () => { await page.live.tick(); await settle() }
  return page
}
const opened = (more = {}) => ({ openId: 10, item: { id: 10, folder: 1, revision: '1', ready: true, ...more } })

test('the address follows the page: proxy, secure page, unusable setting', async () => {
  const { socketUrl } = await import(pathToFileURL(join(__dirname, '../../frontend/src/shared/socket.js')).href)
  const secure = { protocol: 'https:', host: 'tp.test' }
  assert.equal(socketUrl('/ws', secure), 'wss://tp.test/ws')
  assert.equal(socketUrl('/ws', { protocol: 'http:', host: 'tp.test:8080' }), 'ws://tp.test:8080/ws')
  assert.equal(socketUrl('ws://push.test:9000', secure), 'wss://push.test:9000/ws')
  assert.equal(socketUrl('ws://:bad:', secure), 'wss://tp.test/ws')
})

test('nothing happens when the live updates are off, and a second start keeps one connection', async () => {
  const off = await createPage({ live: null })
  await off.tick()
  assert.deepEqual([off.connections, off.sent, off.state.live.lost], [undefined, [], false])
  const page = await createPage()
  page.live.start()
  assert.equal(page.connections, 1)
})

test('the page follows the displayed folder and the one of the opened item, never a closed one', async () => {
  const page = await createPage({ state: { item: { id: 20, folder: 2 } } })
  page.open()
  await page.tick()
  await page.tick()
  assert.deepEqual(page.sent, [['subscribe', 1], ['subscribe', 2], ['start_item_view', 20]])
  page.sent.length = 0
  Object.assign(page.state, { folderId: 3, item: null })
  await page.tick()
  assert.deepEqual(page.sent, [['unsubscribe', 1], ['unsubscribe', 2], ['stop_item_view', 20]])
})

test('a refused folder is not asked again, unless the rights could not be checked or have changed', async () => {
  let code = 'forbidden'
  const page = await createPage({ subscribe: () => ({ error_code: code }) })
  page.open()
  await page.tick()
  page.time += 60000
  await page.tick()
  assert.equal(page.sent.length, 1)
  code = 'auth_unavailable'
  await page.tell('folder_permission_changed')
  assert.equal(page.sent.length, 2)
  await page.tick()
  assert.equal(page.sent.length, 2)
  page.time += 6000
  await page.tick()
  assert.equal(page.sent.length, 3)
})

test('locks and readers are shown without the user, and forgotten with the folder', async () => {
  const page = await createPage({
    subscribe: () => ({
      locked_items: [{ item_id: 10, user_login: 'ann' }],
      viewing_items: [{ item_id: 11, viewers: [{ user_id: 7, user_login: 'me' }, { user_id: 8, user_display_name: 'Bob B' }] }]
    })
  })
  page.open()
  await page.tick()
  assert.deepEqual(page.state.live.locks, { 10: { folder: 1, name: 'ann' } })
  assert.deepEqual(page.state.live.viewers, { 11: { folder: 1, names: ['Bob B'] } })
  await page.tell('item_edition_stopped', { item_id: 10 })
  await page.tell('item_edition_started', { item_id: 12, folder_id: 1, user_id: 7, user_login: 'me' })
  assert.deepEqual(page.state.live.locks, {})
  await page.tell('item_viewers_changed', { item_id: 11, folder_id: 1, viewers: [{ user_id: 7 }] })
  assert.deepEqual(page.state.live.viewers, {})
  await page.tell('item_edition_started', { item_id: 12, folder_id: 1, user_id: 8, user_login: 'bob' })
  page.state.folderId = 2
  await page.tick()
  assert.deepEqual(Object.keys(page.state.live.locks), ['10'])
})

test('a burst of events reads the list once, and only the one displayed', async () => {
  const page = await createPage()
  page.open()
  page.handlers.item_created({ item_id: 30, folder_id: 1 })
  page.handlers.item_updated({ item_id: 31, folder_id: 1 })
  await page.tell('item_deleted', { item_id: 32, folder_id: 1 })
  assert.deepEqual(page.done, ['list'])
  await page.tell('item_updated', { item_id: 33, folder_id: 2 })
  page.state.searching = true
  await page.tell('item_updated', { item_id: 33, folder_id: 1 })
  assert.deepEqual(page.done, ['list'])
  await page.tell('item_updated', { item_id: 10, folder_id: 1 })
  assert.deepEqual(page.done, ['list', 'list'])
})

test('the opened item is read again only when its version changed', async () => {
  const page = await createPage({ state: opened() })
  page.open()
  await page.tell('item_updated', { item_id: 10, folder_id: 1 })
  assert.deepEqual(page.done, ['list', 'check 10'])
  page.revision = '2'
  await page.tell('folder_items_changed', { folder_id: 1 })
  assert.equal(page.done.at(-1), 'reload')
  assert.deepEqual(page.notices, [['info', 'ws_item_reloading']])
  page.revision = null
  await page.tell('item_deleted', { item_id: 10, folder_id: 1 })
  assert.equal(page.done.at(-1), 'close')
  assert.deepEqual(page.notices.at(-1), ['warning', 'ws_item_unavailable'])
})

test('a window about the item delays the reading, and a form is never replaced', async () => {
  const page = await createPage({ state: { ...opened(), dialog: {} }, revision: '2' })
  page.open()
  await page.tell('item_updated', { item_id: 10, folder_id: 1 })
  assert.deepEqual(page.done, ['list'])
  page.state.dialog = null
  page.state.form = { id: 10, revision: '1', loading: false, saving: true, sending: 0, changed: '' }
  await page.tick()
  assert.deepEqual(page.done, ['list'])
  page.state.form.saving = false
  await page.tick()
  assert.deepEqual(page.done, ['list', 'check 10'])
  assert.equal(page.state.form.changed, 'ws_item_draft_conflict')
  page.revision = null
  await page.tell('item_deleted', { item_id: 10, folder_id: 1 })
  assert.equal(page.state.form.changed, 'ws_item_unavailable')
  assert.equal(page.state.openId, 10)
})

test('a moved item is followed in its new folder', async () => {
  const page = await createPage({ state: opened() })
  page.open()
  await page.tick()
  await page.tell('item_moved', { item_id: 10, from_folder_id: 1, to_folder_id: 2 })
  assert.equal(page.state.item.folder, 2)
  assert.deepEqual(page.sent.slice(-2), [['subscribe', 2], ['start_item_view', 10]])
  assert.deepEqual(page.done, ['folders', 'list', 'check 10'])
})

test('a connection found again reads everything, a lost one is shown after a few seconds', async () => {
  const page = await createPage({ state: opened() })
  page.open()
  await page.tick()
  assert.deepEqual(page.done, [])
  page.state.live.locks = { 10: { folder: 1, name: 'ann' } }
  page.close()
  await page.tick()
  assert.deepEqual([page.state.live.lost, page.state.live.locks], [false, {}])
  page.time += 6000
  await page.tick()
  assert.equal(page.state.live.lost, true)
  page.sent.length = 0
  page.open()
  await page.tick()
  assert.equal(page.state.live.lost, false)
  assert.deepEqual(page.done, ['folders', 'list', 'check 10', 'bell'])
  assert.deepEqual(page.sent, [['subscribe', 1], ['start_item_view', 10]])
  await page.tell('reconnect_failed')
  assert.deepEqual([page.state.live.lost, page.done.at(-1)], [true, 'session'])
})

test('the keys of the opened item becoming ready read it again', async () => {
  const page = await createPage({ state: opened({ ready: false }) })
  page.open()
  await page.tell('task_completed', { item_id: 10 })
  assert.deepEqual(page.done, ['check 10', 'reload', 'bell'])
})
