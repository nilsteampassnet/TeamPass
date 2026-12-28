const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the page that repairs the keys (frontend/src/admin/keys.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/admin/keys.js')).href)
const shared = (more = {}) => ({ objects: 0, missing_pairs: 0, stuck_pairs: 0, unrecoverable: 0, lost: 0, ...more })
const own = (more = {}) => ({ objects: 0, repairable: 0, needs_owner: 0, unrecoverable: 0, ...more })

test('what is missing is split by what can be done about it', async () => {
  const { foundOf } = await load()
  const found = foundOf({
    analysis: { items: shared({ objects: 10, missing_pairs: 9, stuck_pairs: 5, unrecoverable: 3, lost: 1 }), files: shared({ objects: 2, missing_pairs: 1 }) },
    personal_analysis: { items: own({ objects: 4, repairable: 1, needs_owner: 2, unrecoverable: 1 }) }
  })
  assert.deepEqual(found, { all: 16, missing: 14, here: 6, other: 2, owner: 2, lost: 2, sizes: { items: 10, fields: 0, files: 2, webauthn: 0 } })
})

test('an element says who can open it, a personal one only its owner', async () => {
  const { listsOf } = await load()
  const sources = [{ id: 0, name: 'Me', login: 'admin' }, { id: 5, name: 'Ana', login: 'ana' }]
  const object = (id, names) => ({ id, label: 'L' + id, extra: '', key_holders: names, key_holders_count: names === '' ? 0 : names.split(', ').length })
  const lists = listsOf({
    details: { items: { total: 4, objects: [object(1, 'gone, ana'), object(2, ''), object(3, 'admin'), object(4, 'gone')] } },
    personal_details: { items: { total: 5, objects: [{ label: 'Secret', owner_login: 'ana', owner_can_read: 1 }, { label: 'Secret', owner_login: 'ana', owner_can_read: 1 }, { label: 'Secret', owner_login: '', owner_can_read: 0 }] } }
  }, sources, 0)
  assert.deepEqual(lists.other.map(({ name, holders, use }) => [name, holders, use]), [['L1', ['gone', 'Ana'], 5], ['L4', ['gone'], null]])
  assert.deepEqual(lists.owner, [{ key: 'own-ana', owner: 'ana', name: 'Ana', n: 2 }])
  assert.deepEqual(lists.lost.map(({ name }) => name), ['L2', ''])
  assert.equal(JSON.stringify(lists).includes('Secret'), false)
  assert.equal(lists.cut, true)
})

test('the progress follows the kinds of elements', async () => {
  const { partOf } = await load()
  const sizes = { items: 50, fields: 0, files: 50, webauthn: 0 }
  assert.equal(partOf(sizes, 'items', 25), 25)
  assert.equal(partOf(sizes, 'items', Infinity), 50)
  assert.equal(partOf(sizes, 'webauthn', Infinity), 100)
  assert.equal(partOf({ items: 0, fields: 0, files: 0, webauthn: 0 }, 'items', 0), 100)
})
