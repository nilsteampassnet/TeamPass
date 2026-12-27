const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the palette of the control centre (frontend/src/admin/find.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/admin/find.js')).href)
const labels = groups => groups.map(({ id, items }) => [id, items.map(({ label }) => label)])

test('before anything is typed, only the groups meant for it are shown', async () => {
  const { find, findable } = await load()
  const groups = [{ id: 'pages', label: 'Pages', first: true, rows: findable([{ label: 'Accounts' }]) }, { id: 'none', label: 'None', first: true, rows: [] }, { id: 'people', label: 'People', rows: findable([{ label: 'Nora' }]) }]
  assert.deepEqual(labels(find(groups, '  ')), [['pages', ['Accounts']]])
})

test('every word counts, in any order, without case nor accents, wherever it is', async () => {
  const { find, findable } = await load()
  const people = findable([{ label: 'Zoé Blanc', suffix: 'zblanc', description: 'zoe@example.org' }, { label: 'Nora Petit', suffix: 'npetit' }])
  const settings = findable([{ label: 'Lock after 10 tries', words: 'nb_bad_authentication' }])
  const groups = [{ id: 'people', label: 'People', rows: people }, { id: 'settings', label: 'Settings', rows: settings }]
  assert.deepEqual(labels(find(groups, 'BLANC zoe')), [['people', ['Zoé Blanc']]])
  assert.deepEqual(labels(find(groups, 'example.org')), [['people', ['Zoé Blanc']]])
  assert.deepEqual(labels(find(groups, 'bad_auth')), [['settings', ['Lock after 10 tries']]])
  assert.deepEqual(find(groups, 'zoe petit'), [])
})

test('the best answer comes first, and its group with it', async () => {
  const { find, findable } = await load()
  const groups = [
    { id: 'pages', label: 'Pages', rows: findable([{ label: 'Rights', description: 'roles and mail' }]) },
    { id: 'settings', label: 'Settings', rows: findable([{ label: 'Webmail' }, { label: 'Send a mail' }, { label: 'Mail server' }, { label: 'Mail' }]) }
  ]
  assert.deepEqual(labels(find(groups, 'mail')), [['settings', ['Mail', 'Mail server', 'Send a mail', 'Webmail']], ['pages', ['Rights']]])
})

test('a page is found by the name of the one it replaces, before what only mentions it', async () => {
  const { find, findable } = await load()
  const groups = [{ id: 'settings', label: 'Settings', rows: findable([{ label: 'LDAP port' }]) }, { id: 'pages', label: 'Pages', rows: findable([{ label: 'Directories', aka: ['LDAP', 'OAuth'] }]) }]
  assert.deepEqual(labels(find(groups, 'ldap')), [['pages', ['Directories']], ['settings', ['LDAP port']]])
})

test('a long list is cut, and says how many there are', async () => {
  const { MOST, find, findable } = await load()
  const rows = findable(Array.from({ length: MOST + 3 }, (_, index) => ({ label: 'Server ' + index })))
  const [group] = find([{ id: 'folders', label: 'Folders', rows }], 'server')
  assert.equal(group.items.length, MOST)
  assert.equal(group.label, `Folders (${MOST + 3})`)
})

test('what is typed is marked in the text as it is written', async () => {
  const { pieces } = await load()
  assert.deepEqual(pieces('Été à la mer', 'ete MER'), [{ text: 'Été', hit: true }, { text: ' à la ', hit: false }, { text: 'mer', hit: true }])
  assert.deepEqual(pieces('<b>', ''), [{ text: '<b>', hit: false }])
  assert.equal(pieces('🔑 Clé', 'cle').at(-1).text, 'Clé')
})
