const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the notifications and of the quick access (frontend/src/items/panels.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/items/panels.js')).href)

const texts = new Proxy({
  notification_type_security_nudge: '%s to treat',
  notification_type_local_password_expiring: 'in %s days',
  notification_type_kb_article_created: 'New: %s',
  notification_type_new_device_login: 'New browser: %s'
}, { get: (target, key) => target[key] ?? String(key) })
const decode = value => String(value ?? '').replaceAll('&amp;', '&')

async function createPage ({ answers = {}, settings = {}, scope = null } = {}) {
  const { createPanels } = await load()
  const page = { sent: [], reports: [], opened: [], scopes: [] }
  const answer = async (type, data) => {
    page.sent.push([type, data])
    const value = await (typeof answers[type] === 'function' ? answers[type](data) : answers[type])
    if (value instanceof Error) throw value
    return value
  }
  page.state = {
    bell: { unread: 0, rows: [] },
    quick: { open: false, scope: 'recent', rows: [], loading: false, problem: '' }
  }
  const config = { sessionKey: 'KEY', settings: { notifications: true, favorites: true, ...settings }, texts }
  page.panels = createPanels(page.state, config, {
    decodeEntities: decode,
    toText: String,
    codec: { encode: JSON.stringify },
    post: async (url, body) => JSON.stringify(await answer(body.type, JSON.parse(body.data))),
    navigate: url => page.opened.push(url),
    rememberedScope: () => scope,
    rememberScope: value => page.scopes.push(value)
  }, {
    ask: (type, data, fields, url) => {
      assert.deepEqual([fields, url], [{ type_category: 'action_user' }, 'sources/main.queries.php'])
      return answer(type, data)
    },
    read: (text, parse) => parse(text),
    report: error => page.reports.push(error.message),
    isOver: () => false
  })
  return page
}

test('each notification says what happened, and where to go', async () => {
  const { readNotification } = await load()
  const read = (type, payload) => readNotification({ id: '4', type, payload, created_at: 100, is_read: 0 }, texts, decode)
  assert.deepEqual(read('security_nudge', { total: 3 }), {
    link: 'index.php?page=dashboard', title: 'notification_theme_security', detail: '3 to treat', id: 4, date: 100, read: false
  })
  assert.equal(read('task_completed', { item_label: 'R&amp;D', status: 'failed' }).detail, 'R&D — notification_type_task_failed')
  assert.equal(read('task_completed', { status: 'completed' }).title, 'notification_theme_task')
  assert.equal(read('local_password_expiring', { days_remaining: 0 }).detail, 'notification_type_local_password_expired')
  assert.equal(read('local_password_expiring', { days_remaining: 1 }).detail, 'notification_type_local_password_expires_tomorrow')
  assert.equal(read('local_password_expiring', { days_remaining: 5 }).detail, 'in 5 days')
  const article = read('kb_article_created', { kb_id: '7&x=1', label: 'A $& B' })
  assert.deepEqual([article.link, article.detail], ['index.php?page=kb&id=7', 'New: A $& B'])
  const place = read('new_device_login', { browser: 'Firefox, Windows', ip: '203.0.113.42' })
  assert.deepEqual([place.title, place.link], ['notification_theme_sign_in', 'index.php?page=profile'])
  assert.ok(place.detail.includes('Firefox, Windows — 203.0.113.42'))
  assert.ok(read('new_device_login', {}).detail.includes('new_device_unknown_browser'))
  assert.equal(read('unknown', {}), null)
  assert.equal(read('toString', {}), null)
})

test('reading a notification empties the count, then follows its link', async () => {
  const page = await createPage({
    answers: {
      notifications_list: { unread: 2, rows: [{ id: 1, type: 'security_nudge', is_read: 0 }, { id: 2, type: 'user_keys_ready', is_read: 0 }] },
      notifications_mark_read: data => ({ unread: data.all ? 0 : 1 })
    }
  })
  await page.panels.loadBell()
  assert.equal(page.state.bell.unread, 2)
  await page.panels.openNotification(page.state.bell.rows[0])
  assert.deepEqual(page.sent.at(-1), ['notifications_mark_read', { ids: [1] }])
  assert.deepEqual([page.state.bell.unread, page.state.bell.rows.map(row => row.read)], [1, [true, false]])
  assert.deepEqual(page.opened, ['index.php?page=dashboard'])
  await page.panels.readAll()
  assert.deepEqual([page.state.bell.unread, page.state.bell.rows.map(row => row.read)], [0, [true, true]])
  assert.equal(page.opened.length, 1)
})

test('nothing is asked when the notifications are off, and a failure stays silent', async () => {
  const off = await createPage({ settings: { notifications: false } })
  await off.panels.loadBell()
  assert.deepEqual(off.sent, [])
  const page = await createPage({ answers: { notifications_list: new Error('network') } })
  await page.panels.loadBell()
  assert.deepEqual(page.reports, [])
})

test('the quick access opens on the tab used last, unless it is gone', async () => {
  const rows = [{ id: '3', tree_id: '9', label: 'A', login: null, folder: 'F', icon: '', metric: 5 }]
  const answers = { refresh_list_items_seen: { error: '', html_json: rows } }
  const page = await createPage({ answers, scope: 'starred' })
  await page.panels.openQuick()
  assert.deepEqual(page.sent, [['refresh_list_items_seen', { scope: 'starred' }]])
  assert.deepEqual(page.state.quick.rows, [{ id: 3, folder: 9, label: 'A', login: '', path: 'F', icon: '', metric: 5 }])
  assert.equal(page.state.quick.open, true)

  for (const [scope, settings] of [['starred', { favorites: false }], ['other', {}], [null, {}]]) {
    const other = await createPage({ answers, scope, settings })
    await other.panels.openQuick()
    assert.equal(other.state.quick.scope, 'recent')
  }
})

test('the answer of a tab left meanwhile is ignored', async () => {
  const release = {}
  const page = await createPage({
    answers: { refresh_list_items_seen: ({ scope }) => new Promise(resolve => { release[scope] = resolve }) }
  })
  const first = page.panels.chooseScope('recent')
  const second = page.panels.chooseScope('frequent')
  await new Promise(resolve => setImmediate(resolve))
  release.frequent({ error: '', html_json: [{ id: 2, tree_id: 1, label: 'used', metric: 4 }] })
  await second
  release.recent({ error: '', html_json: [{ id: 1, tree_id: 1, label: 'seen', metric: 4 }] })
  await first
  assert.deepEqual(page.state.quick.rows.map(row => row.label), ['used'])
  assert.deepEqual([page.state.quick.loading, page.scopes], [false, ['recent', 'frequent']])
})

test('the time is told in the language of the page', async () => {
  const { relativeTime } = await load()
  assert.equal(relativeTime(1000, 1000 + 7300, 'en'), '2 hours ago')
  assert.equal(relativeTime(1000, 1000 + 86400, 'fr'), 'hier')
  assert.equal(relativeTime(2000, 1000, 'en'), 'now')
  assert.equal(relativeTime(0, 1000, 'en'), '')
})
