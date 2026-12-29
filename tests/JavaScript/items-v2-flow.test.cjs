const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new passwords page (frontend/src/items/flow.js) with a scripted server.
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/items', file)).href)

const node = (id, parent, title, extra = {}) => ({
  id: 'li_' + id,
  parent: parent ? 'li_' + parent : '#',
  text: `<i class="x" data-folder="fas fa-folder"></i>${title}<span class="badge items_count">3</span>`,
  a_attr: { 'data-title': title, onclick: `ListerItems(${id}, 1, 0, 1, true)` },
  is_pf: 0,
  ...extra
})
const row = (id, label, extra = {}) => ({
  item_id: id, tree_id: 1, label, login: 'me', rights: 70, user_restriction_allowed_for_user: true, ...extra
})
const details = (id, extra = {}) => ({ show_details: 1, id, folder: 1, label: 'Item ' + id, pw_length: 8, item_ready: true, user_can_modify: 1, hibp_status: 1, hibp_checked_at: '5000', ...extra })

async function createPage ({ answers = {}, tree = [node(1, 0, 'One'), node(2, 1, 'Two')], config = {}, remembered = 0, stay = false, env = {} } = {}) {
  const { createItemsFlow, createItemsState } = await load('flow.js')
  const page = { requests: [], visited: [], notices: [], addresses: [], copies: [], timers: [], time: 5000000, remembered }
  const settings = { pageSize: 2, limitedSearch: false, showDelay: 4, clipboardDelay: 10, breachCheck: true, breachDays: 7 }
  const full = {
    sessionKey: 'KEY',
    serverTime: 1000,
    sessionEnd: 4600,
    user: { id: 7, readOnly: false },
    settings,
    fields: { 5: { title: 'Port', category: 'Net' } },
    texts: new Proxy({}, { get: (target, key) => String(key) }),
    ...config
  }
  const defaults = {
    do_items_list_in_folder: { error: 0, html_json: { 10: row(10, 'b'), 11: row(11, 'a') }, list_to_be_continued: 0 },
    check_current_access_rights: { error: false, access: true, edit: true },
    show_details_item: request => details(request.sent.id),
    folder_overview: { error: false, health: null, renewal: { expired: 0, soon: 0 }, activity: [] },
    showDetailsStep2: { error: '', favourite: 0, otp_for_item_enabled: 0 },
    load_item_history: { error: '', history: [], previous_passwords: [] },
    get_item_password: { password: Buffer.from('s3cret').toString('base64'), password_error: '' },
    user_get_session_time: { timestamp: 9000 },
    check_hibp_password: { error: false, status: 'safe' }
  }
  const serve = async (url, fields) => {
    const request = { url, ...fields, sent: fields.data ? JSON.parse(fields.data) : null }
    page.requests.push(request)
    if (url.endsWith('tree.php')) return typeof tree === 'string' ? tree : JSON.stringify({ tree })
    const answer = answers[fields.type] ?? defaults[fields.type]
    assert.ok(answer !== undefined, 'Unexpected request: ' + fields.type)
    const value = await (typeof answer === 'function' ? answer(request) : answer)
    if (value instanceof Error) throw value
    return typeof value === 'string' ? value : JSON.stringify(value)
  }
  page.state = createItemsState(full)
  page.flow = createItemsFlow(page.state, full, {
    get: serve,
    post: serve,
    codec: { encode: data => JSON.stringify(data), decode: text => JSON.parse(text) },
    toText: value => String(value ?? '').replace(/<[^>]*>/g, '').trim(),
    decodeEntities: value => String(value ?? '').replaceAll('&lt;', '<').replaceAll('&amp;', '&'),
    fromBase64: value => Buffer.from(String(value ?? ''), 'base64').toString(),
    compare: (a, b) => a.localeCompare(b),
    copy: async (value, clearAfter) => { page.copies.push([value, clearAfter]); return true },
    notify: (...notice) => page.notices.push(notice),
    navigate: url => page.visited.push(url),
    setAddress: (place, push) => page.addresses.push({ ...place, push: !!push }),
    rememberedFolder: () => page.remembered,
    rememberFolder: id => { page.remembered = id },
    now: () => page.time,
    setTimeout: (callback, delay) => page.timers.push([callback, delay]),
    clearTimeout: () => {},
    confirmLeave: async () => { page.questions = (page.questions ?? 0) + 1; return !stay },
    ...env
  })
  page.asked = type => page.requests.filter(request => request.type === type)
  return page
}
const START = { folder: 0, item: 0, itemFolder: 0, query: '' }

test('folders keep their tree, and one with an unknown parent moves to the top', async () => {
  const { buildFolders, folderPath } = await load('flow.js')
  const { roots, byId } = buildFolders([
    node(1, 0, 'One &lt;b>'), node(2, 1, 'Two', { text: '<i data-folder="" data-color="sky"></i>Two' }), node(3, 99, 'Orphan'), node(4, 0, 'Closed', { a_attr: undefined })
  ], { decode: v => String(v ?? '').replace('&lt;', '<'), toText: v => v.replace(/<[^>]*>/g, ''), readOnlyAccount: false, access: { 2: 15 } })
  assert.deepEqual(roots.map(folder => folder.id), [1, 3, 4])
  assert.equal(byId.get(1).title, 'One <b>')
  assert.equal(byId.get(4).blocked, true)
  assert.deepEqual([byId.get(1).color, byId.get(2).color], ['', 'sky'])
  assert.deepEqual([byId.get(1).access, byId.get(2).access], [30, 15], 'only the unusual levels are sent')
  assert.equal(byId.get(1).count, 3)
  assert.deepEqual(folderPath(byId, 2).map(folder => folder.id), [1, 2])
})

test('only web and file transfer addresses open', async () => {
  const { openableUrl } = await load('flow.js')
  for (const url of ['https://a.test/?b=1&c=2', 'HTTP://a.test', 'ftp://a.test']) assert.equal(openableUrl(url), url)
  for (const url of ['javascript:alert(1)', ' javascript://x', 'data:text/html,x', 'a.test', 'file:///etc', '', 'java\nscript:x']) {
    assert.equal(openableUrl(url), '')
  }
})

test('the page starts on the folder of the address, then on the last one used', async () => {
  const first = await createPage({ remembered: 1 })
  await first.flow.start({ ...START, folder: 2 })
  assert.equal(first.state.folderId, 2)
  // The folder in sight is the one found at the next sign-in, even when a link opened it
  assert.equal(first.remembered, 2)
  const second = await createPage({ remembered: 2 })
  await second.flow.start(START)
  assert.equal(second.state.folderId, 2)
  assert.deepEqual(second.state.rows.map(item => item.label), ['a', 'b'])
})

test('rows the user may not see are left out, and the next pages do not repeat any', async () => {
  const page = await createPage({
    answers: {
      do_items_list_in_folder: request => request.sent.start === 0
        ? { error: 0, html_json: { 1: row(1, 'a'), 2: row(2, 'x', { rights: 0 }), 3: row(3, 'y', { user_restriction_allowed_for_user: false }) }, next_start: 2, list_to_be_continued: 1 }
        : { error: 0, html_json: { 1: row(1, 'a'), 4: row(4, 'c') }, list_to_be_continued: 0 }
    }
  })
  await page.flow.start(START)
  assert.deepEqual(page.state.rows.map(item => item.id), [1])
  await page.flow.loadMore()
  await page.flow.loadMore()
  assert.deepEqual(page.state.rows.map(item => item.id), [1, 4])
  assert.equal(page.asked('do_items_list_in_folder').length, 2)
})

test('the overview follows the displayed folder, and its failure is silent', async () => {
  let release
  const page = await createPage({
    answers: {
      folder_overview: request => request.sent.id === 1
        ? new Promise(resolve => { release = () => resolve({ error: false, health: { score: 1 }, activity: [] }) })
        : {
            error: false,
            health: { score: 67, weak: 1, reused: 0, breached: 0 },
            renewal: { expired: 1, soon: 2 },
            activity: [{ item_id: 10, label: 'a &lt;b>', user_id: 8, name: 'Paul &amp; co', kind: 'password', date: 5 }]
          }
    }
  })
  const settle = () => new Promise(resolve => setImmediate(resolve))
  await page.flow.start({ ...START, folder: 1 })
  assert.equal(page.state.overview, null, 'the list does not wait for it')
  await page.flow.openFolder(2)
  await settle()
  release()
  await settle()
  assert.deepEqual(page.state.overview, {
    folder: 2,
    health: { score: 67, weak: 1, reused: 0, breached: 0 },
    renewal: { expired: 1, soon: 2 },
    activity: [{ item: 10, label: 'a <b>', user: 8, name: 'Paul & co', kind: 'password', date: 5 }]
  })
  await page.flow.search('abc')
  assert.equal(page.state.overview, null)

  const failing = await createPage({ answers: { folder_overview: { error: true, message: 'No' } } })
  await failing.flow.start(START)
  await settle()
  assert.deepEqual([failing.state.overview, failing.state.listError, failing.notices], [null, '', []])
})

test('a late answer never replaces the folder opened after it', async () => {
  let release
  const page = await createPage({
    answers: {
      do_items_list_in_folder: request => request.sent.id === 1
        ? new Promise(resolve => { release = () => resolve({ error: 0, html_json: { 1: row(1, 'late') } }) })
        : { error: 0, html_json: { 9: row(9, 'right') } }
    }
  })
  const starting = page.flow.start({ ...START, folder: 1 })
  await new Promise(resolve => setImmediate(resolve))
  await page.flow.openFolder(2)
  release()
  await starting
  assert.deepEqual(page.state.rows.map(item => item.label), ['right'])
  assert.equal(page.state.listLoading, false)
})

test('a blocked folder shows its subfolders without asking for its items', async () => {
  const page = await createPage({ tree: [node(1, 0, 'Closed', { a_attr: undefined }), node(2, 1, 'Open')] })
  await page.flow.start(START)
  assert.equal(page.state.folderId, 2)
  await page.flow.openFolder(1)
  assert.equal(page.asked('do_items_list_in_folder').length, 1)
  assert.deepEqual([page.state.rows.length, page.state.listError], [0, ''])
})

test('the search starts at two characters and an empty one brings the folder back', async () => {
  const page = await createPage({ answers: { search_for_items: { html_json: [row(30, 'found', { folder: 'A » B', is_favorite: 1 })], total: 1 } } })
  await page.flow.start(START)
  await page.flow.search('f')
  assert.equal(page.asked('search_for_items').length, 0)
  await page.flow.search('fo')
  assert.deepEqual(page.state.rows.map(item => [item.label, item.path, item.favorite]), [['found', 'A » B', true]])
  assert.equal(page.asked('search_for_items')[0].limited, 'false')
  await page.flow.setLimited(true)
  assert.equal(page.asked('search_for_items')[1].limited, 1)
  await page.flow.search('')
  assert.deepEqual(page.state.rows.map(item => item.label), ['a', 'b'])
})

test('an item is asked once, after its rights', async () => {
  const page = await createPage()
  await page.flow.start({ ...START, folder: 1, item: 10, itemFolder: 1 })
  const types = page.requests.map(request => request.type).filter(type => type && !['do_items_list_in_folder', 'folder_overview'].includes(type))
  assert.deepEqual(types, ['check_current_access_rights', 'show_details_item', 'showDetailsStep2', 'load_item_history'])
  assert.equal(page.state.item.label, 'Item 10')
  assert.equal(page.state.item.canEdit, true)
  assert.equal(page.addresses.at(-1).item, 10)
})

test('a link to fix a password opens the form, only for who can edit the item', async () => {
  const link = { ...START, folder: 1, item: 10, itemFolder: 1, action: 'edit' }
  const page = await createPage()
  await page.flow.start(link)
  assert.ok(page.asked('check_current_access_rights').some(request => request.sent.action === 'edit'))
  const reader = await createPage({ answers: { check_current_access_rights: { error: false, access: true, edit: false, delete: false } } })
  await reader.flow.start(link)
  assert.equal(reader.state.item.canEdit, false)
  assert.deepEqual(reader.asked('check_current_access_rights').map(request => request.sent.action), ['show'])
})

test('the panorama of another page opens the form of a new item, or a note to send', async () => {
  const asked = async (action, options) => {
    const page = await createPage(options)
    await page.flow.start({ ...START, action })
    return [page.asked('check_current_access_rights').some(request => request.sent.itemId === 0), page.state.dialog?.type]
  }
  assert.deepEqual(await asked('new'), [true, undefined])
  assert.deepEqual(await asked('new', { config: { user: { id: 7, readOnly: true } } }), [false, undefined])
  assert.deepEqual(await asked('send', { config: { settings: { pageSize: 2, sendNotes: true } } }), [false, 'send'])
  assert.deepEqual(await asked('send'), [false, undefined])
})

test('refused rights show the reason and never ask for the details', async () => {
  const page = await createPage({ answers: { check_current_access_rights: { error: true, message: '<b>No</b>' } } })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  assert.equal(page.state.itemError, 'No')
  assert.equal(page.asked('show_details_item').length, 0)
})

test('a restricted item only tells who can open it', async () => {
  const page = await createPage({ answers: { show_details_item: { show_details: 0, restricted_to: 'paul;lea;' } } })
  await page.flow.start(START)
  await page.flow.openItem(6, 1)
  assert.equal(page.state.item.denied, true)
  assert.deepEqual(page.state.item.restrictedTo, ['paul', 'lea'])
  assert.equal(page.asked('showDetailsStep2').length, 0)
})

test('fields: values decoded, unknown fields left out, nothing while the keys are not ready', async () => {
  const fields = [
    { id: 5, encrypted: 1, value: Buffer.from('é<b>').toString('base64'), masked: 1 },
    { id: 6, encrypted: 0, value: 'not mine' }
  ]
  const page = await createPage({ answers: { show_details_item: request => details(request.sent.id, { fields, item_ready: request.sent.id === 10 }) } })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  assert.deepEqual(page.state.item.fields.map(field => [field.title, field.value, field.masked]), [['Port', 'é<b>', true]])
  await page.flow.openItem(11, 1)
  assert.deepEqual([page.state.item.fields, page.state.item.hasPassword, page.state.item.ready], [[], false, false])
})

test('a shown password hides by itself and never outlives its item', async () => {
  const page = await createPage()
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  await page.flow.showSecret()
  assert.equal(page.state.secret, 's3cret')
  assert.equal(page.asked('get_item_password')[0].action, 'at_password_shown')
  assert.equal(page.timers.at(-1)[1], 4000)
  page.timers.at(-1)[0]()
  assert.equal(page.state.secret, '')
  const showing = page.flow.showSecret()
  const opening = page.flow.openItem(11, 1)
  await Promise.all([showing, opening])
  assert.equal(page.state.secret, '')
})

test('a copied password is logged as a copy and its cleaning is scheduled, a login is not', async () => {
  const page = await createPage()
  await page.flow.start(START)
  assert.equal(await page.flow.copyPassword(10), true)
  assert.equal(page.asked('get_item_password')[0].action, 'at_password_copied')
  await page.flow.copy('me', 'Login')
  assert.deepEqual(page.copies, [['s3cret', 10], ['me', 0]])
})

test('the one-time code is renewed once when it ends, and not asked for a read-only account', async () => {
  const answers = {
    showDetailsStep2: { error: '', otp_for_item_enabled: 1 },
    show_opt_code: { error: false, otp_code: '123456', otp_expires_in: 5, otp_period: 30 }
  }
  const page = await createPage({ answers })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  assert.equal(page.state.otp.left, 5)
  page.time += 6000
  page.flow.tick()
  page.flow.tick()
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(page.asked('show_opt_code').length, 2)
  const reader = await createPage({ answers, config: { user: { id: 7, readOnly: true } } })
  await reader.flow.start(START)
  await reader.flow.openItem(10, 1)
  assert.equal(reader.asked('show_opt_code').length, 0)
  assert.equal(reader.state.otp, null)
})

test('a form with unsaved changes holds the page until the user agrees', async () => {
  const answers = {
    check_current_access_rights: { access: true, edit: true, create: true, edition_lease_id: 3 },
    get_complixity_level: { val: 0, usersList: [], rolesList: [] },
    show_details_item: request => details(request.sent.id, { edition_revision: '1' }),
    handle_item_edition_lock: {}
  }
  const page = await createPage({ answers, stay: true, config: { folderCategories: {} } })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  await page.flow.editItem()
  assert.equal(page.state.form.id, 10)
  page.state.form.values.login = 'typed'
  assert.equal(await page.flow.openFolder(2), false)
  assert.equal(await page.flow.search('x'), false)
  assert.deepEqual([page.questions, page.state.folderId, page.state.form.values.login], [2, 1, 'typed'])
})

test('an account that needs the classic page is told so', async () => {
  const page = await createPage({ answers: { show_details_item: { error: true, error_type: 'private_items_to_encrypt', message: 'x' } } })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  assert.equal(page.state.itemNeedsClassicPage, true)
})

test('a lost session leaves the page once, an unreadable answer does not', async () => {
  const page = await createPage({ answers: { do_items_list_in_folder: '{"error":"ERROR SESSION EXPIRED"' } })
  await page.flow.start(START)
  await page.flow.openFolder(2)
  assert.deepEqual(page.visited, ['index.php?session=expired'])
  assert.equal(page.state.listError, '')
  const broken = await createPage({ answers: { do_items_list_in_folder: '<html>' } })
  await broken.flow.start(START)
  assert.deepEqual([broken.visited, broken.state.listError], [[], 'server_answer_error'])
})

test('the end of the session follows the clock of the server', async () => {
  const page = await createPage()
  await page.flow.start(START)
  assert.equal(page.state.sessionLeft, 3600)
  page.time += 121000
  page.flow.tick()
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(page.state.sessionLeft, 8000 - 121)
  page.time += 8000000
  page.flow.tick()
  assert.deepEqual(page.visited, ['index.php?session=expired'])
})

test('the Back button reopens what the address designates', async () => {
  const page = await createPage()
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  await page.flow.restore({ folder: 2, item: 0, itemFolder: 0, query: '' })
  assert.deepEqual([page.state.folderId, page.state.openId], [2, 0])
  assert.equal(page.remembered, 2)
  await page.flow.restore({ folder: 2, item: 11, itemFolder: 1, query: '' })
  assert.equal(page.state.openId, 11)
})

test('the line breaks of a plain description are kept, and its text never becomes markup', async () => {
  const { withLineBreaks } = await load('description.js')
  assert.equal(withLineBreaks('a & b\r\nc < d'), 'a &amp; b<br>c &lt; d')
  assert.equal(withLineBreaks('<p>a</p>\n<p>b</p>'), '<p>a</p>\n<p>b</p>')
  assert.equal(withLineBreaks('single'), 'single')
})

test('the actions follow the rights, and a deleted item leaves the page', async () => {
  const page = await createPage({ answers: { check_current_access_rights: { error: false, access: true, edit: true, delete: true }, delete_item: {} } })
  await page.flow.start({ ...START, folder: 1, item: 10, itemFolder: 1 })
  const { canCopy, canMove, canDelete } = page.state.item
  assert.deepEqual([canCopy, canMove, canDelete], [true, true, true])
  page.flow.actions.open('delete')
  await page.flow.actions.remove()
  assert.equal(page.state.openId, 0)
  assert.deepEqual(page.state.rows.map(item => item.id), [11])
  assert.equal(page.requests.at(-1).force_refresh, 1)

  const managed = await createPage({
    answers: {
      check_current_access_rights: { error: false, access: true, edit: true, delete: true },
      show_details_item: request => details(request.sent.id, { lapr: { is_managed: true } })
    }
  })
  await managed.flow.start({ ...START, folder: 1, item: 10, itemFolder: 1 })
  assert.deepEqual([managed.state.item.canMove, managed.state.item.canDelete], [true, false])
  const readOnly = await createPage({
    answers: { check_current_access_rights: { error: false, access: true, edit: false, delete: true } },
    config: { user: { id: 7, readOnly: true } }
  })
  await readOnly.flow.start({ ...START, folder: 1, item: 10, itemFolder: 1 })
  assert.deepEqual([readOnly.state.item.canCopy, readOnly.state.item.canMove, readOnly.state.item.canDelete], [false, false, false])
})

test('the list read again after a change keeps its lines, its pages and the selection', async () => {
  let rows = { 1: row(1, 'a'), 2: row(2, 'b') }
  const handlers = {}
  const client = {
    on: (name, handler) => { handlers[name] = handler }, onOpen: () => {}, onClose: () => {}, connect: async () => {}, isConnectedNow: () => false
  }
  const page = await createPage({
    config: { live: { url: '/ws', token: 'T' } },
    env: { connectLive: () => client },
    answers: {
      do_items_list_in_folder: request => request.sent.start === 0
        ? { error: 0, html_json: rows, next_start: 2, list_to_be_continued: 1, access_level: 20 }
        : { error: 0, html_json: { 4: row(4, 'd') }, list_to_be_continued: 0, access_level: 20 }
    }
  })
  await page.flow.start(START)
  await page.flow.loadMore()
  page.flow.setSelecting(true)
  page.flow.toggleRow(1)
  page.flow.toggleRow(4)
  rows = { 2: row(2, 'b'), 3: row(3, 'c', { is_favourited: 1 }) }
  const before = page.asked('do_items_list_in_folder').length
  handlers.item_created({ item_id: 3, folder_id: page.state.folderId })
  page.flow.tick()
  assert.equal(page.state.rows.length, 3)
  await new Promise(resolve => setTimeout(resolve, 20))
  assert.deepEqual(page.state.rows.map(item => item.id), [2, 3, 4])
  assert.deepEqual(page.state.selection, [4])
  assert.deepEqual([page.state.hasMore, page.state.access], [false, 20])
  assert.equal(page.asked('do_items_list_in_folder').length, before + 2)
})

test('a dropped item leaves the list, and the user stays in the folder', async () => {
  let moved = false
  const page = await createPage({
    config: { settings: { pageSize: 2, dragDrop: true } },
    answers: {
      do_items_list_in_folder: () => ({ error: 0, html_json: { ...(moved ? {} : { 10: row(10, 'b', { canMove: 1 }) }), 11: row(11, 'a') }, list_to_be_continued: 0 }),
      get_renewal_preview: { items: [] },
      move_item: () => { moved = true; return { error: '' } }
    }
  })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  assert.equal(page.flow.actions.canDrag(page.state.rows.find(item => item.id === 11)), false)
  await page.flow.actions.drop(page.state.rows.find(item => item.id === 10), 2)
  assert.deepEqual(page.state.rows.map(item => item.id), [11])
  assert.equal(page.state.folderId, 1)
  assert.equal(page.state.openId, 10)
  assert.equal(page.requests.filter(request => request.url.endsWith('tree.php')).at(-1).force_refresh, 1)
})

test('the item view uses the same plain field labels as the form without a second decode', async () => {
  const definition = { title: 'Clé "R&D" &lt;texte&gt;', category: "Équipe O'Brien <SI> &amp;", categoryId: 2 }
  const page = await createPage({
    config: { fields: { 5: definition } },
    answers: { show_details_item: request => details(request.sent.id, { fields: [{ id: 5, value: 'A&amp;B' }] }) }
  })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  const [field] = page.state.item.fields
  assert.equal(field.title, definition.title)
  assert.equal(field.category, definition.category)
  assert.equal(field.value, 'A&amp;B')
})

test('the category chosen as the template is known, and the history is readable', async () => {
  const page = await createPage({
    config: { fields: { 5: { title: 'Port', category: 'Net', categoryId: 2 } } },
    answers: {
      show_details_item: request => details(request.sent.id, { template_id: 2, fields: [{ id: 5, value: '22' }] }),
      load_item_history: { history: [{ action: 'Manual', detail: '<i>Call : &lt;done</i>' }] }
    }
  })
  await page.flow.start(START)
  await page.flow.openItem(10, 1)
  assert.equal(page.state.item.template, 2)
  assert.equal(page.state.item.fields[0].categoryId, 2)
  assert.equal(page.state.history[0].detail, 'Call : <done')
})

test('a password is checked again for leaks when the last result is too old', async () => {
  const now = 5000
  const open = async (extra, status = 'pwned') => {
    const page = await createPage({
      answers: { show_details_item: details(10, extra), check_hibp_password: status instanceof Error ? status : { error: false, status } }
    })
    await page.flow.openItem(10, 1)
    await new Promise(resolve => setImmediate(resolve))
    return [page.requests.filter(request => request.type === 'check_hibp_password').length, page.state.item.breached, page.notices.length]
  }
  assert.deepEqual(await open({ hibp_status: 0 }), [1, true, 0])
  assert.deepEqual(await open({ hibp_status: 1, hibp_checked_at: String(now - 60) }), [0, false, 0])
  assert.deepEqual(await open({ hibp_status: 2, hibp_checked_at: String(now - 8 * 86400) }, 'safe'), [1, false, 0])
  // Unreachable service: the last result stays, nothing is told
  assert.deepEqual(await open({ hibp_status: 2, hibp_checked_at: String(now - 8 * 86400) }, 'error'), [1, true, 0])
  assert.deepEqual(await open({ hibp_status: 0 }, new Error('down')), [1, false, 0])
  assert.deepEqual(await open({ hibp_status: 0, pw_length: 0 }), [0, false, 0])
})

test('only the images a browser displays can be looked at', async () => {
  const file = (id, name, image) => ({ id, filename_b64: Buffer.from(name).toString('base64'), is_image: image, key: 'k' })
  const page = await createPage({
    answers: { showDetailsStep2: { error: '', attachments: [file(1, 'a.PNG', 1), file(2, 'b.TIFF', 1), file(3, 'c.txt', 0)] } }
  })
  await page.flow.openItem(10, 1)
  assert.deepEqual(page.state.item.files.map(one => one.isImage), [true, false, false])
  page.state.preview = { id: 1 }
  page.flow.closeItem()
  assert.equal(page.state.preview, null)
})
