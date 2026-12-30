const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the pages that customise TeamPass (frontend/src/admin/shape.js).
const root = join(__dirname, '../..')
const load = () => import(pathToFileURL(join(root, 'frontend/src/admin/shape.js')).href)

test('every source of the import has its name and its help', async () => {
  const { SOURCES } = await load()
  const { SOURCES: read } = await import(pathToFileURL(join(root, 'frontend/src/import/flow.js')).href)
  assert.deepEqual([...SOURCES].sort(), Object.keys(read).sort())
  const passed = readFileSync(join(root, 'app/core/admin_v2.php'), 'utf8')
  for (const id of SOURCES) assert.ok(passed.includes(`'import_hint_${id}'`), id)
})

test('an image is found by its name, or by an address the browser can open', async () => {
  const { imageOf } = await load()
  const images = [{ name: 'logo.png', url: './assets/custom/logo.png' }]
  assert.equal(imageOf('logo.png', images), './assets/custom/logo.png')
  assert.equal(imageOf('https://a.example/l.png', images), 'https://a.example/l.png')
  assert.equal(imageOf('gone.png', images), '')
  assert.equal(imageOf('javascript:alert(1)', images), '')
  assert.equal(imageOf('', images), '')
})

test('an image is only ever made smaller', async () => {
  const { fitted } = await load()
  assert.deepEqual(fitted(1800, 600, 640), { width: 640, height: 213 })
  assert.deepEqual(fitted(100, 50, 640), { width: 100, height: 50 })
  assert.deepEqual(fitted(9000, 1, 640), { width: 640, height: 1 })
})

test('a field moves to its new rank, and stays in the list', async () => {
  const { moved } = await load()
  assert.deepEqual(moved([1, 2, 3], 3, 0), [3, 1, 2])
  assert.deepEqual(moved([1, 2, 3], 1, 9), [2, 3, 1])
  assert.deepEqual(moved([1, 2, 3], 1, -1), [1, 2, 3])
})

test('a field is saved only when something differs', async () => {
  const { isSameField, newField } = await load()
  const field = { ...newField(), roles: [4, 7] }
  assert.ok(isSameField(field, { ...field, roles: [7, 4] }))
  assert.ok(!isSameField(field, { ...field, roles: [4] }))
  assert.ok(!isSameField(field, { ...field, hidden: true }))
  assert.ok(!isSameField({ ...newField(), nobody: true }, newField()))
})

test('a pattern the browsers cannot read is told', async () => {
  const { isPattern } = await load()
  assert.ok(isPattern(''))
  assert.ok(isPattern('^[A-Z]{2}-\\d+$'))
  assert.ok(!isPattern('^[A-Z'))
})

test('a folder brings the ones below it, and no other', async () => {
  const { branchOf } = await load()
  const folders = [[1, 1], [2, 2], [3, 3], [4, 2], [5, 1]].map(([id, depth]) => ({ id, depth }))
  assert.deepEqual(branchOf(folders, 1), [1, 2, 3, 4])
  assert.deepEqual(branchOf(folders, 2), [2, 3])
  assert.deepEqual(branchOf(folders, 5), [5])
  assert.deepEqual(branchOf(folders, 9), [])
})

test('a group keeps draft switches when a branch is reselected but sends only selected roots', async () => {
  const { groupDraft, groupChange } = await load()
  const group = { id: 8, name: 'R&D', folders: [1, 2, 3], inheritFolders: [1, 3] }
  const draft = groupDraft(group)
  draft.folders.delete(3)
  draft.inheritFolders.add(2)
  assert.deepEqual(groupChange(draft), {
    do: 'group', id: 8, name: 'R&D', originalFolders: [1, 2, 3], folders: [1, 2], inheritFolders: [1, 2]
  })
  draft.folders.add(3)
  draft.inheritFolders.delete(1)
  assert.deepEqual(groupChange(draft).inheritFolders.sort(), [2, 3])
  assert.deepEqual(groupChange(groupDraft(group)).inheritFolders, [1, 3])
  assert.deepEqual(groupChange(groupDraft(null)).inheritFolders, [])
})

test('a setting is found by any of its words, whatever the accents', async () => {
  const { findSettings } = await load()
  const list = [{ text: 'Durée de la session' }, { text: 'Fuseau horaire timezone' }]
  assert.deepEqual(findSettings(list, 'SESSION duree'), [list[0]])
  assert.deepEqual(findSettings(list, ' timez '), [list[1]])
  assert.equal(findSettings(list, '').length, 2)
  assert.equal(findSettings(list, 'session horaire').length, 0)
})
