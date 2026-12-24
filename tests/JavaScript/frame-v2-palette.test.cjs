const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the palette and of the shortcuts of the new pages (frontend/src/frame/) with a fake server.
const load = name => import(pathToFileURL(join(__dirname, '../../frontend/src/frame', name)).href)
const texts = new Proxy({}, { get: (target, key) => String(key) })
const found = {
  error: false,
  items: [{ id: '4', label: 'A &amp; B', login: 'root', folder_id: '3', path: 'IT &amp; co' }],
  folders: [{ id: '3', title: 'IT &amp; co', path: '' }],
  kb: [{ id: '9', label: 'VPN', excerpt: '', category: 'Net' }]
}

async function createPage (answer) {
  const { createPalette, createPaletteState } = await load('palette.js')
  const page = { sent: [], notices: [], timers: [], state: createPaletteState() }
  const menu = [[{ page: 'items', label: 'Mots de passe' }], [{ page: 'dashboard', label: 'Posture de sécurité' }]]
  page.palette = createPalette(page.state, { sessionKey: 'KEY', user: { id: 7 }, texts, frame: { texts, menu, settings: {} } }, {
    post: async (url, fields) => {
      page.sent.push([url, fields])
      return JSON.stringify(await answer(fields))
    },
    codec: { encode: data => JSON.stringify(data), decode: text => JSON.parse(text) },
    toText: String,
    decodeEntities: value => String(value ?? '').replaceAll('&amp;', '&'),
    notify: (...notice) => page.notices.push(notice),
    navigate: () => {},
    now: () => 5000000,
    setTimeout: callback => page.timers.push(callback),
    clearTimeout: timer => { if (timer) page.timers[timer - 1] = null }
  })
  page.search = async term => {
    page.palette.type(term)
    await page.timers.at(-1)?.()
  }
  page.names = () => page.state.groups.map(group => group.name)
  return page
}

test('the pages are offered before anything is typed', async () => {
  const page = await createPage(() => found)
  page.palette.open()
  assert.equal(page.state.open, true)
  assert.deepEqual(page.state.groups.map(group => [group.name, group.rows.map(row => row.label)]), [['palette_pages', ['Mots de passe', 'Posture de sécurité']]])
  page.palette.type('p')
  assert.deepEqual([page.timers.length, page.sent.length, page.state.searching], [0, 0, false], 'one letter asks nothing')
})

test('items, folders, articles and pages answer the same field', async () => {
  const page = await createPage(() => found)
  page.palette.open()
  await page.search(' posture ')
  assert.deepEqual(page.sent.map(([url, fields]) => [url, fields.type, fields.term, fields.key]), [['sources/palette.queries.php', 'palette_search', 'posture', 'KEY']])
  assert.deepEqual(page.names(), ['items', 'folders', 'kb_menu', 'palette_pages'])
  const rows = page.state.groups.flatMap(group => group.rows)
  assert.deepEqual(rows.map(row => row.index), [0, 1, 2, 3])
  assert.deepEqual([rows[0].label, rows[0].detail, rows[0].local], ['A & B', 'root · IT & co', ['openItem', { id: 4, folder: 3 }]])
  assert.match(rows[0].address, /page=items&group=3&id=4$/)
  assert.deepEqual([rows[1].label, rows[1].local], ['IT & co', ['openFolder', 3]])
  assert.match(rows[2].address, /page=kb&id=9$/)
  assert.equal(rows[2].detail, 'Net')
})

test('the arrows go round the results', async () => {
  const page = await createPage(() => found)
  page.palette.open()
  page.palette.move(-1)
  assert.equal(page.state.chosen, 1)
  page.palette.move(1)
  assert.equal(page.state.chosen, 0)
  await page.search('zzz')
  page.state.groups = []
  page.palette.move(1)
  assert.equal(page.state.chosen, 0)
})

test('a late answer is dropped', async () => {
  const release = []
  const page = await createPage(() => new Promise(resolve => release.push(resolve)))
  page.palette.open()
  const first = page.search('one')
  const second = page.search('two')
  release[1]({ ...found, items: [], kb: [] })
  await second
  release[0](found)
  await first
  assert.deepEqual([page.names(), page.state.searching], [['folders'], false])
  const last = page.search('three')
  page.palette.close()
  release[2](found)
  await last
  assert.deepEqual([page.names(), page.state.open], [[], false])
})

test('a refusal is told, and the pages stay', async () => {
  const page = await createPage(() => ({ error: true, message: 'refused' }))
  page.palette.open()
  await page.search('passe')
  assert.deepEqual([page.names(), page.state.searching, page.notices.length], [['palette_pages'], false, 1])
})

test('a shortcut is Alt with a letter or a digit, or a free function key', async () => {
  const { USUAL_KEYS, isCommand, keysOf, restoreKeys } = await load('keys.js')
  const press = (key, more = {}) => ({ key, code: '', altKey: false, shiftKey: false, ctrlKey: false, metaKey: false, getModifierState: () => false, ...more })
  assert.deepEqual([
    press('p', { altKey: true }), press('P', { altKey: true, shiftKey: true }), press('π', { altKey: true, code: 'KeyP' }), press('F2'),
    press('p'), press('p', { altKey: true, ctrlKey: true }), press('p', { altKey: true, getModifierState: name => name === 'AltGraph' }),
    press('F5'), press('F4', { altKey: true }), press('ArrowLeft', { altKey: true, code: 'ArrowLeft' })
  ].map(keysOf), ['Alt+P', 'Alt+Shift+P', 'Alt+P', 'F2', '', '', '', '', '', ''])
  assert.deepEqual(['Alt+Shift+9', 'F9', 'F5', 'Ctrl+W', '', null].map(restoreKeys), ['Alt+Shift+9', 'F9', USUAL_KEYS, USUAL_KEYS, USUAL_KEYS, USUAL_KEYS])

  assert.equal(isCommand(press('K', { ctrlKey: true }), 'k', 'Win32'), true)
  assert.equal(isCommand(press('k', { ctrlKey: true }), 'k', 'MacIntel'), false)
  assert.equal(isCommand(press('k', { metaKey: true }), 'k', 'MacIntel'), true)
  assert.equal(isCommand(press('k', { ctrlKey: true, shiftKey: true }), 'k', 'Win32'), false)
})
