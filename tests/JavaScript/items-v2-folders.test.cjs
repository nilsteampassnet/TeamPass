const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the dialogs about folders (frontend/src/items/folders.js).
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/items', file)).href)

const MANAGER = { readOnly: false, managesFolders: true, usesRoot: true, createsAtRoot: false }
const USER = { readOnly: false, managesFolders: false, usesRoot: false, createsAtRoot: false }

const folder = (id, parent, title, extra = {}) => ({
  id, parent, title, icon: 'fas fa-folder', iconOpen: 'fas fa-folder-open', color: '', blocked: false, readOnly: false, personal: false, children: [], ...extra
})
const FOLDERS = [
  folder(1, 0, 'One', { icon: 'fa-solid fa-key', iconOpen: 'fa-solid fa-lock', color: 'teal' }), folder(2, 1, 'Two'), folder(3, 2, 'Three'),
  folder(4, 0, 'Read', { readOnly: true }), folder(5, 77, 'Orphan'),
  folder(8, 0, 'Mine', { personal: true }), folder(9, 8, 'Mine too', { personal: true })
]
const byId = new Map(FOLDERS.map(one => [one.id, one]))
for (const one of FOLDERS) byId.get(one.parent)?.children.push(one)
const ROOTS = FOLDERS.filter(one => !byId.has(one.parent))

async function createPage ({ user = MANAGER, answers = {} } = {}) {
  const { createItemActions } = await load('actions.js')
  const { createFolderActions, parentChoices } = await load('folders.js')
  const page = { sent: [], notices: [], changed: [] }
  const texts = new Proxy({ vault_copy_name: '#name# (copy)' }, { get: (target, key) => target[key] ?? String(key) })
  const config = { sessionKey: 'KEY', user, settings: {}, texts }
  const env = { notify: (...notice) => page.notices.push(notice), decodeEntities: value => value.replaceAll('&amp;', '&'), toText: String }
  const defaults = {
    get_complixity_level: { val: 38, personal: 0, parentId: 1 },
    add_folder: { newId: 50 }, update_folder: {}, copy_folder: { errorItems: [] }, delete_folders: { parent_id: 1 }
  }
  const functions = {
    ask: async (type, data, fields = {}, url) => {
      page.sent.push({ type, data, url, ...fields })
      const wanted = answers[type] ?? defaults[type]
      const value = await (typeof wanted === 'function' ? wanted(fields) : wanted)
      if (value instanceof Error) throw value
      return value
    },
    folder: id => byId.get(id),
    foldersChanged: async (id, otherwise) => page.changed.push(otherwise ? [id, otherwise] : id),
    report: () => {},
    isOver: () => false
  }
  page.state = { dialog: null, folderId: 1 }
  const actions = createItemActions(page.state, config, env, functions)
  page.folders = createFolderActions(page.state, config, env, functions, actions)
  page.choices = () => parentChoices(page.state.dialog, ROOTS, user, texts).map(choice => choice.value)
  page.asked = type => page.sent.filter(request => request.type === type)
  return page
}

test('the actions follow the rights on the folder', async () => {
  const { folderRights } = await load('folders.js')
  const rights = (...values) => Object.entries(folderRights(...values)).filter(entry => entry[1]).map(entry => entry[0]).join()
  assert.equal(rights(byId.get(1), MANAGER, 30), 'add,edit,copy,remove')
  assert.equal(rights(byId.get(1), MANAGER, 20), 'add,edit,copy')
  assert.equal(rights(byId.get(1), MANAGER, 15), 'add')
  assert.equal(rights(byId.get(1), USER, 30), 'copy')
  assert.equal(rights(byId.get(4), MANAGER, 30), '')
  assert.equal(rights(byId.get(8), USER, 30), 'add')
  assert.equal(rights(byId.get(9), USER, 30), 'add,edit,copy,remove')
  assert.equal(rights(byId.get(9), { ...USER, readOnly: true }, 30), '')
  assert.equal(rights(undefined, MANAGER, 30), '')
})

test('a new folder takes the strength asked for by its parent, and is opened', async () => {
  const page = await createPage()
  await page.folders.open('folder-add')
  assert.equal(page.state.dialog.level, 38)
  assert.deepEqual(page.choices(), [1, 2, 3, 5, 8, 9])
  await page.folders.save()
  assert.equal(page.asked('add_folder').length, 0)
  page.state.dialog.label = ' New '
  await page.folders.save()
  const [request] = page.asked('add_folder')
  assert.equal(request.url, 'sources/folders.queries.php')
  assert.deepEqual(request.data, { title: 'New', parentId: 1, complexity: 38, icon: '', iconSelected: '', color: '' })
  assert.deepEqual(page.changed, [50])
  assert.equal(page.state.dialog, null)
})

test('only the personal folders are offered to a user who manages no shared folder', async () => {
  const page = await createPage({ user: USER })
  await page.folders.open('folder-add')
  assert.equal(page.state.dialog.target, null)
  assert.deepEqual(page.choices(), [8, 9])
  await page.folders.open('folder-copy')
  assert.deepEqual(page.choices(), [8, 9])
})

test('a modified folder keeps its icons, its place and its strength', async () => {
  const page = await createPage({ answers: { get_complixity_level: { val: 20, personal: 0, parentId: 0 } } })
  await page.folders.open('folder-edit')
  // Neither itself nor its subfolders, nor the personal ones
  assert.deepEqual(page.choices(), [0, 5])
  page.state.dialog.label = 'Uno'
  await page.folders.save()
  assert.deepEqual(page.asked('update_folder')[0].data, {
    id: 1, title: 'Uno', parentId: 0, complexity: 20, icon: 'fa-solid fa-key', iconSelected: 'fa-solid fa-lock', color: 'teal'
  })

  await page.folders.open('folder-edit')
  page.state.dialog.icon = ''
  await page.folders.save()
  assert.equal(page.asked('update_folder')[1].data.icon, '')
  assert.equal(page.asked('update_folder')[1].data.iconSelected, '')
})

test('the place of a folder comes from the server, even when it is hidden from the user', async () => {
  const page = await createPage({ answers: { get_complixity_level: { val: 0, personal: 0, parentId: 77 } } })
  await page.folders.open('folder-edit', 5)
  assert.equal(page.state.dialog.target, 77)
  assert.equal(page.choices()[0], 77)
  await page.folders.save()
  assert.equal(page.asked('update_folder')[0].data.parentId, 77)
})

test('nothing is saved while the place of the folder is unknown', async () => {
  const page = await createPage({ answers: { get_complixity_level: new Error('refused') } })
  await page.folders.open('folder-edit')
  assert.equal(page.state.dialog.problem, 'refused')
  await page.folders.save()
  assert.equal(page.asked('update_folder').length, 0)
})

test('another parent can only raise the strength', async () => {
  const page = await createPage({ answers: { get_complixity_level: ({ folder_id: id }) => ({ val: id === 2 ? 60 : 38, personal: 0, parentId: 0 }) } })
  await page.folders.open('folder-add')
  await page.folders.chooseParent(2)
  assert.equal(page.state.dialog.level, 60)
  await page.folders.chooseParent(1)
  assert.equal(page.state.dialog.level, 60)
})

test('a copy tells the items it could not take', async () => {
  const page = await createPage({ answers: { copy_folder: { error: '', errorItems: ['R&amp;D'] } } })
  await page.folders.open('folder-copy')
  assert.equal(page.state.dialog.label, 'One (copy)')
  assert.deepEqual(page.choices(), [0, 5, 8, 9])
  await page.folders.chooseParent(0)
  page.state.dialog.subfolders = false
  await page.folders.copy()
  assert.deepEqual(page.asked('copy_folder')[0].data, {
    source_folder_id: 1, target_folder_id: 0, folder_label: 'One (copy)', copy_subdirectories: 0, copy_items: 1
  })
  assert.deepEqual(page.notices.at(-1), ['warning', 'vault_folder_copy_missing', 'R&D'])
})

test('a deletion needs its confirmation, then leads to the folder above', async () => {
  const page = await createPage()
  await page.folders.open('folder-delete', 2)
  await page.folders.remove()
  assert.equal(page.asked('delete_folders').length, 0)
  page.state.dialog.confirmed = true
  await page.folders.remove()
  assert.deepEqual(page.asked('delete_folders')[0].data, { selectedFolders: [2] })
  // The parent is only opened when the displayed folder is gone
  assert.deepEqual(page.changed, [[0, 1]])
})

test('the colour of a folder can be chosen, and only a known one is drawn', async () => {
  const { tint, FOLDER_COLORS } = await load('folders.js')
  const page = await createPage()
  await page.folders.open('folder-edit')
  assert.equal(page.state.dialog.color, 'teal')
  page.state.dialog.color = 'violet'
  await page.folders.save()
  assert.equal(page.asked('update_folder')[0].data.color, 'violet')
  assert.equal(tint('violet').style['--tint'], 'var(--color-violet-600)')
  for (const color of ['', undefined, 'red;x', 'brand']) assert.deepEqual(tint(color), {})
  assert.equal(FOLDER_COLORS.length, 17)
  assert.equal(tint('#0a7f3c').style['--tint'], '#0a7f3c')
  for (const color of ['#0A7F3C', '#fff', '#0a7f3c;x']) assert.deepEqual(tint(color), {})
})

test('the filter keeps the folders whose name matches, and those above them', async () => {
  const { filterFolders } = await load('folders.js')
  const shape = folders => folders.map(one => one.children.length ? [one.title, shape(one.children)] : one.title)
  const seek = text => { const { folders, open } = filterFolders(ROOTS, text); return [shape(folders), open] }
  assert.deepEqual(seek('THRE'), [[['One', [['Two', ['Three']]]]], [2, 1]])
  // What is below a folder found is not kept for that
  assert.deepEqual(seek('two'), [[['One', ['Two']]], [1]])
  assert.deepEqual(seek('too mine'), [[['Mine', ['Mine too']]], [8]])
  assert.deepEqual(seek('nothing'), [[], []])
  assert.equal(filterFolders([folder(1, 0, 'Bases de données')], 'donnees BASE').folders.length, 1)
  assert.equal(byId.get(1).children.length, 1)
})

test('the widths of the folders and of the list leave room for the rest', async () => {
  const { fitWidth, foldersLimits, listLimits } = await load('width.js')
  const folders = foldersLimits(1400)
  assert.deepEqual([NaN, 333.4, 5, 5000].map(value => fitWidth(value, folders)), [272, 333, 200, 560])
  assert.equal(foldersLimits(4000).largest, 640)
  assert.equal(foldersLimits(390).largest, 272)
  const list = listLimits(1400, 272)
  assert.deepEqual([NaN, 500.6, 5, 5000].map(value => fitWidth(value, list)), [384, 501, 304, 768])
  assert.equal(fitWidth(NaN, listLimits(1024, 400)), 304)
  assert.notEqual(list.saved, folders.saved)
})
