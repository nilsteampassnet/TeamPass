const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new knowledge base page (frontend/src/kb/) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/kb/flow.js')).href)
const settle = () => new Promise(resolve => setImmediate(resolve))

const raw = (id, change = {}) => ({
  id, label: `Article ${id}`, description: '<p>Text</p>', description_html: '<p>Text</p>', description_excerpt: 'Text',
  category_id: 1, category: 'Network', author: 'ann', anyone_can_modify: 0, allow_comments: 1, created_at: 100 + id, updated_at: null,
  created_at_label: 'c', updated_at_label: '', created_date_label: 'c', updated_date_label: '', items_count: 0, associated_items: [],
  attachments: [], comments: [], comments_count: 0, can_comment: true, can_edit: true, can_delete: true, ...change
})
const refused = (message, more = {}) => ({ error: true, message, ...more })
const file = (name, size = 10) => ({ name, size })

async function createPage ({ answers = {}, live = null, leaves = true } = {}) {
  const { createKbFlow, createKbState } = await load()
  const page = { sent: [], files: [], last: [], notices: [], addresses: [], questions: 0, content: '<p>New</p>', time: 1000000, handlers: {}, connected: true, orders: [] }
  const config = {
    sessionKey: 'KEY',
    serverTime: 1000,
    sessionEnd: 4600,
    live,
    user: { id: 7 },
    settings: { fileTypes: ['txt', 'pdf'], emptyFiles: false },
    texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  const answer = async (type, data) => {
    const value = typeof answers[type] === 'function' ? await answers[type](data) : answers[type]
    return JSON.stringify(value ?? { error: false, categories: [], entries: [] })
  }
  page.state = createKbState(config)
  page.flow = createKbFlow(page.state, config, {
    post: (url, { type, data }) => {
      page.sent.push([type, JSON.parse(data)])
      return answer(type, JSON.parse(data))
    },
    postFile: (url, fields, name, sent) => {
      page.files.push([fields.kb_id, fields.edition_lease_id, name, sent.name])
      return answer('upload_attachment', sent)
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? ''),
    decodeEntities: value => String(value ?? '').replaceAll('&lt;', '<').replaceAll('&amp;', '&'),
    cleanText: value => value.includes('<') ? value.replaceAll('&', '&amp;').replaceAll('<', '&lt;') : value,
    raw: value => value,
    readContent: () => page.content,
    confirmLeave: async () => { page.questions++; return leaves },
    sendLast: (type, data) => page.last.push([type, data]),
    notify: (...notice) => page.notices.push(notice),
    setAddress: (id, push) => page.addresses.push([id, push]),
    navigate: () => {},
    now: () => page.time,
    connectLive: () => ({
      on: (name, handler) => { page.handlers[name] = handler },
      onOpen: handler => { page.opened = handler },
      onClose: handler => { page.closed = handler },
      connect: async () => {},
      isConnectedNow: () => page.connected,
      subscribeToKb: async () => ({ locked_kbs: [{ kb_id: 2, user_login: 'bob' }], viewing_kbs: [{ kb_id: 1, viewers: [{ user_id: 7, user_login: 'me' }, { user_id: 8, user_display_name: 'Bob B' }] }] }),
      send: async order => { page.orders.push([order.action, order.data.kb_id]) }
    })
  })
  page.types = () => page.sent.map(([type]) => type)
  page.lastSent = type => page.sent.findLast(([sent]) => sent === type)?.[1]
  return page
}
const locked = (id, change = {}) => ({ error: false, edition_locked: false, entry: raw(id, { edition_version: 'V1', edition_lease_id: 5, ...change }) })

test('the list is filtered on the whole text, by category, and sorted', async () => {
  const { arrange, categoriesOf } = await load()
  const page = await createPage({ answers: { list_kbs: { error: false, entries: [
    raw(1, { label: 'Zoé 10', description_html: '<p>Une <b>procédure</b></p><p>longue</p>', category_id: 4, category: 'R&amp;D' }),
    raw(2, { label: 'zoé 2', updated_at: 900 }), raw(3, { label: 'Alpha', category_id: 9, category: '' })
  ] } } })
  await page.flow.start(0)
  const { entries } = page.state
  const ids = (term, category = null, sort = 'label') => arrange(entries, { term, category, sort }).map(entry => entry.id)
  assert.deepEqual(ids(''), [3, 2, 1])
  assert.deepEqual(ids('', null, 'recent'), [2, 3, 1])
  assert.deepEqual(ids(' PROCEDURE  zoe '), [1])
  assert.deepEqual(ids('', 4), [1])
  assert.equal(entries[0].excerpt, 'Une procédure longue')
  assert.deepEqual(categoriesOf(entries), [{ id: 1, label: 'Network', count: 1 }, { id: 4, label: 'R&D', count: 1 }, { id: 0, label: '', count: 1 }])
})

test('the address opens an article, and an unknown one leads to the list', async () => {
  const page = await createPage({ answers: { get_kb: ({ id }) => id === 1 ? { error: false, entry: raw(1) } : refused('gone') } })
  await page.flow.start(1)
  assert.equal(page.state.article.id, 1)
  assert.deepEqual([page.lastSent('get_kb'), page.addresses], [{ id: 1, log_view: 1 }, [[1, null]].slice(1)])
  await page.flow.restore(9)
  assert.equal(page.state.article, null)
  assert.deepEqual(page.addresses, [[0, false]])
  assert.deepEqual(page.notices, [['error', 'gone']])
})

test('nothing is lost when an article is saved as it was, and nothing is sent', async () => {
  const page = await createPage({ answers: { get_kb: ({ id }) => locked(id) } })
  await page.flow.edit(1)
  assert.equal(page.state.form.leaseId, 5)
  await page.flow.save()
  assert.equal(page.state.form, null)
  assert.ok(!page.types().includes('save_kb'))
  assert.deepEqual(page.lastSent('handle_kb_edition_lock'), { kb_id: 1, action: 'release_lock', edition_lease_id: 5 })
  assert.equal(page.questions, 0)
})

test('what the user did not change is sent as it is stored', async () => {
  const stored = { label: 'a &lt; b', category: 'R&amp;D', category_id: 4, description: 'plain & old', description_html: '<p>plain &amp; old</p>', associated_items: [{ id: 3, label: 'x', tree_id: 1 }] }
  const page = await createPage({ answers: { get_kb: ({ id }) => locked(id, stored), save_kb: { error: false, id: 1, entry: raw(1) } } })
  await page.flow.edit(1)
  page.state.form.values.everyone = true
  await page.flow.save()
  assert.deepEqual(page.lastSent('save_kb'), {
    id: 1, edition_version: 'V1', edition_lease_id: 5, label: 'a &lt; b', category: 'R&amp;D', description: 'plain & old',
    anyone_can_modify: 1, allow_comments: 1, associated_items: [3], keep_lock_after_save: 0
  })
  // The server has released the lock
  assert.ok(!page.types().includes('handle_kb_edition_lock'))
  assert.equal(page.state.article.id, 1)
})

test('a new article needs a name, a category and a text, and joins the category of the same name', async () => {
  const page = await createPage({ answers: {
    list_kbs: { error: false, entries: [raw(1, { category_id: 4, category: 'R&amp;D' })] }, save_kb: { error: false, id: 8, entry: raw(8) }
  } })
  await page.flow.load()
  page.content = ''
  await page.flow.create()
  page.state.form.textChanged = true
  await page.flow.save()
  assert.deepEqual(Object.keys(page.state.form.errors), ['label', 'category', 'content'])
  page.content = 'x'.repeat(4 * 1024 * 1024 + 1)
  Object.assign(page.state.form.values, { label: ' New <1> ', category: 'R&D' })
  await page.flow.save()
  assert.deepEqual(Object.keys(page.state.form.errors), ['content'])
  assert.ok(!page.types().includes('save_kb'))
  page.content = '<p>ok</p>'
  await page.flow.save()
  const sent = page.lastSent('save_kb')
  assert.deepEqual([sent.id, sent.label, sent.category], [0, 'New &lt;1>', 'R&amp;D'])
  assert.deepEqual(page.addresses, [[8, true]])
})

test('the files follow the article, and a refused one stays in the form', async () => {
  let refuse = true
  const page = await createPage({ answers: {
    save_kb: ({ keep_lock_after_save: keep }) => ({ error: false, id: 8, entry: raw(8, keep ? { edition_version: 'V2', edition_lease_id: 6 } : {}) }),
    upload_attachment: sent => sent.name === 'b.pdf' && refuse ? refused('no room') : { error: false, entry: raw(8, { attachments: [{ id: 'z', name: sent.name, size: 1 }] }) }
  } })
  await page.flow.create()
  Object.assign(page.state.form.values, { label: 'New', category: 'Network' })
  page.state.form.textChanged = true
  page.flow.addFiles([file('a.TXT'), file('b.pdf'), file('c.exe'), file('d'), file('empty.txt', 0)])
  assert.equal(page.state.form.uploads.length, 2)
  assert.deepEqual(page.notices.map(notice => notice[2]), ['vault_file_type', 'vault_file_type', 'vault_file_empty'])
  await page.flow.save()
  assert.deepEqual(page.files, [[8, 6, 'attachments[]', 'a.TXT'], [8, 6, 'attachments[]', 'b.pdf']])
  const { form } = page.state
  assert.deepEqual([form.id, form.isNew, form.problem, form.files.length, form.uploads[0].failed], [8, false, 'kb_files_failed', 1, 'no room'])
  // Tried again, with the version and the lock of the first saving
  refuse = false
  await page.flow.save()
  assert.deepEqual([page.lastSent('save_kb').id, page.lastSent('save_kb').edition_version, page.lastSent('save_kb').edition_lease_id], [8, 'V2', 6])
  assert.equal(page.state.form, null)
  assert.equal(page.lastSent('handle_kb_edition_lock').action, 'release_lock')
})

test('an article someone else modifies is not opened, and the user is told when it is free', async () => {
  const page = await createPage({ live: {}, answers: { get_kb: { error: false, edition_locked: true, edition_locked_delay: 42 } } })
  await page.flow.start(0)
  await page.flow.edit(2)
  assert.equal(page.state.form, null)
  assert.deepEqual(page.notices, [['error', 'kb_currently_being_updated', 'remaining_lock_time : 42 seconds']])
  page.handlers.kb_edition_stopped({ kb_id: 3 })
  page.handlers.kb_edition_stopped({ kb_id: 2 })
  page.handlers.kb_edition_stopped({ kb_id: 2 })
  assert.deepEqual(page.notices.slice(1), [['info', 'kb_now_available', 'kb_edition_released']])
})

test('the lock is renewed, and once lost nothing is sent any more', async () => {
  const page = await createPage({ answers: {
    get_kb: ({ id }) => locked(id), handle_kb_edition_lock: ({ action }) => action === 'renew_lock' ? refused('', { edition_lock_lost: true }) : { error: false }
  } })
  await page.flow.edit(1)
  page.time += 9000
  page.flow.tick()
  assert.equal(page.lastSent('handle_kb_edition_lock'), undefined)
  page.time += 1000
  page.flow.tick()
  await settle()
  assert.equal(page.lastSent('handle_kb_edition_lock').action, 'renew_lock')
  assert.deepEqual([page.state.form.lockLost, page.state.form.problem], [true, 'edition_lock_lost'])
  page.state.form.textChanged = true
  await page.flow.save()
  assert.ok(!page.types().includes('save_kb'))
  page.flow.abandon()
  assert.deepEqual(page.last, [])
})

test('leaving asks before losing a text, and always frees the article', async () => {
  const stays = await createPage({ leaves: false, answers: { get_kb: ({ id }) => locked(id) } })
  await stays.flow.edit(1)
  stays.state.form.textChanged = true
  await stays.flow.restore(0)
  assert.equal(stays.questions, 1)
  assert.ok(stays.state.form)
  assert.deepEqual(stays.addresses, [[0, true]])
  stays.flow.abandon()
  assert.deepEqual(stays.last, [['handle_kb_edition_lock', { kb_id: 1, action: 'release_lock', edition_lease_id: 5 }]])

  // Closed while the server was still answering
  let answer
  const slow = await createPage({ answers: { get_kb: () => new Promise(resolve => { answer = resolve }) } })
  const opening = slow.flow.edit(1)
  await settle()
  await slow.flow.leave()
  answer(locked(1))
  await opening
  assert.equal(slow.state.form, null)
  assert.deepEqual(slow.lastSent('handle_kb_edition_lock'), { kb_id: 1, action: 'release_lock', edition_lease_id: 5 })
})

test('comments are added and deleted, and the draft survives a failure', async () => {
  let fails = true
  const page = await createPage({ answers: {
    get_kb: { error: false, entry: raw(1) },
    add_comment: () => fails ? refused('no') : { error: false, entry: raw(1, { comments: [{ id: 4, author: 'me', created_at_label: '', content_html: 'x', can_delete: true }] }) },
    delete_comment: { error: false, entry: raw(1) }
  } })
  await page.flow.open(1)
  await page.flow.addComment()
  assert.deepEqual(page.notices.pop(), ['error', 'kb_comment_required'])
  page.state.comment = ' hello '
  await page.flow.addComment()
  assert.equal(page.state.comment, ' hello ')
  fails = false
  await page.flow.addComment()
  assert.deepEqual(page.lastSent('add_comment'), { kb_id: 1, comment: 'hello' })
  assert.deepEqual([page.state.comment, page.state.article.thread.length], ['', 1])
  page.flow.askDeletion('comment', 4)
  await page.flow.confirmDeletion()
  assert.deepEqual(page.lastSent('delete_comment'), { comment_id: 4, kb_id: 1 })
  assert.deepEqual([page.state.dialog, page.state.article.thread.length], [null, 0])
})

test('a deleted article leads to the list, a locked one stays', async () => {
  let isLocked = true
  const page = await createPage({ answers: { get_kb: { error: false, entry: raw(1) }, delete_kb: () => isLocked ? refused('busy', { edition_locked: true }) : { error: false } } })
  await page.flow.open(1)
  page.flow.askDeletion('article', 1)
  await page.flow.confirmDeletion()
  assert.deepEqual([page.state.article.id, page.state.refusedId, page.notices.pop()[1]], [1, 1, 'kb_currently_being_updated'])
  isLocked = false
  page.flow.askDeletion('article', 1)
  await page.flow.confirmDeletion()
  assert.deepEqual([page.state.article, page.addresses.at(-1)], [null, [0, true]])
})

test('the page follows the others: readers, writer, changes, without writing the reading twice', async () => {
  const page = await createPage({ live: {}, answers: { get_kb: ({ id }) => id === 1 ? { error: false, entry: raw(1) } : locked(id) } })
  await page.flow.start(1)
  page.opened()
  await page.flow.tickLive()
  await settle()
  assert.deepEqual(page.state.live.viewers, { 1: ['Bob B'] })
  assert.deepEqual(page.state.live.locks, { 2: 'bob' })
  assert.deepEqual(page.orders, [['start_kb_view', 1]])
  page.sent.length = 0
  page.handlers.kb_updated({ kb_id: 1 })
  page.handlers.kb_updated({ kb_id: 1 })
  await page.flow.tickLive()
  assert.deepEqual(page.sent, [['list_kbs', {}], ['get_kb', { id: 1, log_view: 0 }]])
  // Whoever writes is not a reader, and the editor is left alone
  await page.flow.edit(3)
  page.sent.length = 0
  page.handlers.kb_updated({ kb_id: 1 })
  await page.flow.tickLive()
  assert.deepEqual(page.types(), ['list_kbs'])
  assert.deepEqual(page.orders.at(-1), ['stop_kb_view', 1])
  page.closed()
  page.connected = false
  page.time += 6000
  await page.flow.tickLive()
  assert.deepEqual([page.state.live.lost, page.state.live.viewers], [true, {}])
})

test('an article that is gone closes, a failure of the network does not close it', async () => {
  let gone = false
  const page = await createPage({ live: {}, answers: { get_kb: ({ log_view: view }) => {
    if (view === 1) return { error: false, entry: raw(1) }
    if (gone) return refused('gone')
    throw new Error('offline')
  } } })
  await page.flow.open(1)
  page.flow.start(0)
  await settle()
  page.handlers.kb_deleted({ kb_id: 1 })
  await page.flow.tickLive()
  assert.equal(page.state.article.id, 1)
  gone = true
  page.handlers.kb_deleted({ kb_id: 1 })
  await page.flow.tickLive()
  assert.equal(page.state.article, null)
  assert.deepEqual(page.notices.pop(), ['warning', 'gone'])
})

test('the address of a link is completed, and only the web and the mail are accepted', async () => {
  const { linkAddress } = await import(pathToFileURL(join(__dirname, '../../frontend/src/editor/content.js')).href)
  for (const [typed, address] of [
    [' https://a.b/c?d=1 ', 'https://a.b/c?d=1'], ['www.example.org', 'https://www.example.org'], ['example.org:8080/x', 'https://example.org:8080/x'],
    ['ann@example.org', 'mailto:ann@example.org'], ['mailto:ann@example.org', 'mailto:ann@example.org'],
    ['javascript:alert(1)', ''], ['data:text/html,x', ''], ['//evil.test', ''], ['two words.org', ''], ['word', ''], ['', '']
  ]) {
    assert.equal(linkAddress(typed), address, typed)
  }
})

test('an article opened by its address is awaited until its answer or its failure', async () => {
  for (const [get, shown] of [[{ error: false, entry: raw(4) }, 4], [refused('No'), undefined]]) {
    const page = await createPage({ answers: { get_kb: get } })
    const started = page.flow.start(4)
    assert.equal(page.state.opening, true)
    await started
    assert.deepEqual([page.state.opening, page.state.article?.id], [false, shown])
  }
})
