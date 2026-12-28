const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the pages of the control centre (frontend/src/admin/pages.js and flow.js).
const load = name => import(pathToFileURL(join(__dirname, '../../frontend/src/admin/' + name)).href)
const account = change => ({ id: 1, name: 'Nora Petit', login: 'nora.petit', mail: 'nora@example.org', state: 'open', locked: false, admin: false, roles: [2], given: [2], factor: true, away: 1, ...change })
const person = change => ({ id: 1, roles: [1], direct: [], denied: [], readOnly: false, ...change })
const FOLDERS = [
  { id: 10, parent: 0, depth: 0, name: 'Servers' }, { id: 11, parent: 10, depth: 1, name: 'Linux' }, { id: 12, parent: 11, depth: 2, name: 'Été' },
  { id: 13, parent: 0, depth: 0, name: 'Bank' }
]
const rule = change => ({ id: 'asleep', text: 'After #days#, close.', on: false, idle: '', knobs: { days: { value: '90', choices: [{ id: '30', name: '30 days' }, { id: '90', name: '90 days' }] } }, ...change })

test('a sentence is cut around its knobs, and only what differs is a change', async () => {
  const { applied, changedRules, sentence } = await load('pages.js')
  assert.deepEqual(sentence('After #days#, close.'), [{ text: 'After ' }, { knob: 'days' }, { text: ', close.' }])
  const rules = [rule()]
  assert.deepEqual(applied(rules[0]), { on: false, knobs: { days: '90' } })
  assert.deepEqual(changedRules(rules, { asleep: { on: false, knobs: { days: '90' } } }), {})
  assert.deepEqual(Object.keys(changedRules(rules, { asleep: { on: false, knobs: { days: '30' } }, gone: { on: true, knobs: {} } })), ['asleep'])
})

test('a change nothing brings back is asked about, the others are not', async () => {
  const { questionsOf } = await load('pages.js')
  const sure = {
    webauthn_rp_id: { text: 'Domain?', only: null, except: ['vault.example.org', ''] },
    webauthn_login_require_prf: { text: 'Copies?', only: '1', except: [] }
  }
  assert.deepEqual(questionsOf({ webauthn_rp_id: 'example.org', webauthn_login_require_prf: '1' }, sure), ['Domain?', 'Copies?'])
  assert.deepEqual(questionsOf({ webauthn_rp_id: ' Vault.example.org ', webauthn_login_require_prf: '0' }, sure), [])
  assert.deepEqual(questionsOf({ webauthn_rp_id: '' }, sure), [])
  assert.deepEqual(questionsOf({ duo_host: 'x' }, undefined), [])
})

test('accounts are found by role, without accents, the locked ones first', async () => {
  const { accountSigns, findAccounts, heldBy, proposeLogin } = await load('pages.js')
  const people = [account(), account({ id: 2, name: 'Zoé Blanc', roles: [2, 3], locked: true }), account({ id: 3, name: 'Old', state: 'trash' })]
  const find = change => findAccounts(people, { test: 'all', role: 0, term: '', ...change }, { 2: 'Finance', 3: 'Support' }).map(({ id }) => id)
  assert.deepEqual(find(), [2, 1])
  assert.deepEqual(find({ role: 3 }), [2])
  assert.deepEqual(find({ term: 'zoe SUPPORT' }), [2])
  assert.deepEqual(find({ test: 'trash' }), [3])
  assert.deepEqual(accountSigns(account({ factor: false, away: 91, locked: true, roles: [] }), true).map(({ id }) => id), ['locked', 'asleep', 'norole', 'factor'])
  assert.deepEqual(accountSigns(account({ factor: false }), false), [])
  assert.equal(heldBy([account(), account({ given: [3] })], 2), 'some')
  assert.equal(heldBy([account()], 3), 'none')
  assert.equal(proposeLogin('Zoé', "Le Goff-D'Or"), 'zoe.legoff-dor')
})

// The same cases as tests/Unit/RoleAccessLogicTest.php: both sides must agree
test('several roles are resolved as the server does', async () => {
  const { resolve, rightOf } = await load('pages.js')
  assert.equal(resolve(['W', 'R'], 'restrictive'), 'R')
  assert.equal(resolve(['W', 'R'], 'permissive'), 'W')
  assert.equal(resolve(['', 'R'], 'restrictive'), 'R')
  for (const mode of ['restrictive', 'permissive']) {
    assert.equal(resolve(['ND', 'NE'], mode), 'NDNE')
    assert.equal(resolve([], mode), '')
  }
  assert.equal(resolve(['ND', 'NE', 'W'], 'permissive'), 'W')
  const right = role => role === 1 ? 'R' : 'W'
  assert.equal(rightOf(person({ roles: [1, 2] }), 10, right, 'restrictive'), 'R')
  assert.equal(rightOf(person({ direct: [10] }), 10, right, 'restrictive'), 'W')
  assert.equal(rightOf(person({ direct: [10], denied: [10] }), 10, right, 'restrictive'), '')
  assert.equal(rightOf(person({ roles: [2], readOnly: true }), 10, right, 'restrictive'), 'R')
})

test('the effect counts people, not roles', async () => {
  const { effect } = await load('pages.js')
  const people = [person(), person({ id: 2, roles: [1, 2] }), person({ id: 3, roles: [3] })]
  const before = { right: role => role === 2 ? 'W' : '', mode: 'permissive' }
  // Role 1 now reads: the second person already did everything through another role
  const after = { right: role => role === 2 ? 'W' : role === 1 ? 'R' : '', mode: 'permissive' }
  const ids = ({ gain, lose }) => [gain.map(({ id }) => id), lose.map(({ id }) => id)]
  assert.deepEqual(ids(effect(people, [10], before, after)), [[1], []])
  assert.deepEqual(ids(effect(people, [10], { ...before, mode: 'restrictive' }, { ...after, mode: 'restrictive' })), [[1], [2]])
  assert.deepEqual(ids(effect(people, [10], after, after)), [[], []])
})

test('the tree is folded, and a search keeps the folders above', async () => {
  const { inside, visibleFolders } = await load('pages.js')
  const ids = list => list.map(({ id }) => id)
  assert.deepEqual(ids(inside(FOLDERS, 10)), [11, 12])
  assert.deepEqual(ids(inside(FOLDERS, 13)), [])
  assert.deepEqual(ids(visibleFolders(FOLDERS, new Set([11]), '')), [10, 13])
  assert.deepEqual(ids(visibleFolders(FOLDERS, new Set([10]), '')), [10, 11, 13])
  assert.deepEqual(ids(visibleFolders(FOLDERS, new Set(), 'ete')), [10, 11, 12])
})

test('a page opens, keeps its draft while another is shown, and forgets it once applied', async () => {
  const { createPilotFlow, createPilotState } = await load('flow.js')
  const asked = []
  let rules = [rule()]
  const page = { start: 'today', decisions: [], bench: { named: false, watch: null, faders: [], people: [] }, journal: [] }
  const config = { sessionKey: 'k', serverTime: 100, sessionEnd: 4000, view: 'accounts', user: { id: 1 }, texts: {} }
  const state = createPilotState(config)
  const flow = createPilotFlow(state, config, {
    post: async (url, body) => {
      const data = JSON.parse(body.data ?? 'null')
      asked.push([body.type, data?.view])
      if (body.type === 'pilot_sentences') rules = [rule({ on: true })]
      return JSON.stringify({ error: false, batch: 'b', page, ...(data?.view ? { view: { rules, people: [] } } : {}) })
    },
    codec: { encode: value => JSON.stringify(value), decode: value => JSON.parse(value) },
    toText: value => value, notify: (type, message) => { throw new Error(message) }, now: () => 100000, setTimeout: () => 0, clearTimeout: () => {}, navigate: () => {}
  })
  await flow.load()
  assert.equal(state.view, 'accounts')
  assert.equal(state.pages.accounts.rules.length, 1)
  state.rules.accounts = { asleep: { on: true, knobs: { days: '90' } } }
  flow.go('today')
  await flow.go('accounts')
  assert.equal(state.rules.accounts.asleep.on, true)
  assert.equal((await flow.applyRules('accounts')).batch, 'b')
  assert.deepEqual(state.rules.accounts, {})
  assert.equal(state.pages.accounts.rules[0].on, true)
  assert.deepEqual(asked.at(-1), ['pilot_sentences', 'accounts'])
})

test('a second factor is asked by any role of somebody, and never without a method', async () => {
  const { askedFactor, drafted, rolesOf } = await load('pages.js')
  const on = (id, value) => ({ id, on: value, knobs: {} })
  const rules = [on('admins', true), { id: 'asked', on: null, knobs: { roles: { value: '2,3', choices: [], roles: true } } }, on('totp', false), on('duo', false), on('yubico', false)]
  const people = [{ id: 1, admin: true, mfa: false, roles: [] }, { id: 2, admin: false, mfa: true, roles: [1, 3] }, { id: 3, admin: false, mfa: true, roles: [1] }, { id: 4, admin: false, mfa: false, roles: [2] }]
  const asked = draft => askedFactor(people, drafted(rules, draft)).map(({ id }) => id)
  assert.deepEqual(asked({}), [])
  assert.deepEqual(asked({ totp: { on: true, knobs: {} } }), [1, 2])
  assert.deepEqual(asked({ totp: { on: true, knobs: {} }, asked: { on: null, knobs: { roles: '' } } }), [1, 2, 3])
  assert.deepEqual([rolesOf(''), rolesOf('2,10')], [[], [2, 10]])
})

test('a draft reads as words', async () => {
  const { drafted } = await load('pages.js')
  assert.equal(drafted([rule()], {}).asleep.words.days, '90 days')
  assert.deepEqual(drafted([rule()], { asleep: { on: true, knobs: { days: '30' } } }).asleep, { on: true, knobs: { days: '30' }, words: { days: '30 days' } })
})

test('only the fields that differ are sent, whatever the shape of the page', async () => {
  const { changedFields, fieldsOf } = await load('pages.js')
  const [host, secret] = [{ id: 'host', value: 'a' }, { id: 'secret', value: '' }]
  assert.deepEqual(fieldsOf({ fields: { ldap: { one: [host], none: [] }, oauth: { two: [secret] } } }), [host, secret])
  assert.deepEqual(fieldsOf({ fields: { proxy: [host] } }), [host])
  assert.deepEqual(fieldsOf({}), [])
  assert.deepEqual(changedFields([host, secret], { host: 'a', secret: 'x', gone: '1' }), { secret: 'x' })
})

test('an address is an IPv4 one, or a range', async () => {
  const { isAddress } = await load('pages.js')
  assert.deepEqual(['10.0.0.1', ' 10.0.0.0/24 ', '10.0.0.256', '10.0.0', '10.0.0.0/33', 'a'].map(isAddress), [true, true, false, false, false, false])
})

test('every page without a former one has its own view in the address, and former pages lead to a page', async () => {
  const { PAGES, REPLACED } = await load('pages.js')
  for (const view of Object.values(REPLACED)) assert.ok(PAGES[view])
  for (const [view, { page }] of Object.entries(PAGES)) if (page !== 'admin') assert.equal(REPLACED[page], view)
})

test('a folded folder tells the other rights of its subfolders, and the ones a draft replaces', async () => {
  const { below } = await load('pages.js')
  const inner = FOLDERS.slice(1, 3)
  const stored = { 10: 'W', 11: 'W', 12: 'R' }
  const look = draft => below(10, inner, id => ({ ...stored, ...draft })[id], id => stored[id])
  assert.deepEqual(look({}), { kind: 'hides', list: [{ id: 12, name: 'Été', right: 'R' }] })
  assert.deepEqual(look({ 10: 'ND', 11: 'ND', 12: 'ND' }), { kind: 'replaces', list: [{ id: 12, name: 'Été', right: 'R' }] })
  assert.equal(below(10, inner, () => 'ND', () => 'W'), null)
})

test('columns come back as they were left, without the roles that are gone', async () => {
  const { firstColumns, moveColumn } = await load('pages.js')
  const roles = [{ id: 1, people: 0 }, { id: 2, people: 5 }, { id: 3, people: 9 }]
  assert.deepEqual(firstColumns('[3,1,9,3]', roles, 2), [3, 1])
  for (const saved of [null, '{', '{}', '[]', '[9]']) assert.deepEqual(firstColumns(saved, roles, 2), [2, 3])
  assert.deepEqual([moveColumn([1, 2, 3], 1, 2), moveColumn([1, 2, 3], 3, 0), moveColumn([1, 2, 3], 1, -1), moveColumn([1, 2, 3], 3, 3)], [[2, 3, 1], [3, 1, 2], [1, 2, 3], [1, 2, 3]])
})

test('folders are found by name, strength and depth, with the ones that hold them', async () => {
  const { branches, differing, foldersFound } = await load('pages.js')
  const tree = [
    { id: 1, parent: 0, depth: 0, name: 'Finance', level: 20 }, { id: 2, parent: 1, depth: 1, name: 'Banks', level: 60 }, { id: 3, parent: 2, depth: 2, name: 'Cards', level: 20 },
    { id: 4, parent: 0, depth: 0, name: 'Suppliers', level: 60 }
  ]
  const found = (asked, opened = []) => foldersFound(tree, new Set(opened), { term: '', level: null, depth: null, ...asked }).map(({ id }) => id)
  assert.deepEqual([found({}), found({}, [1]), found({ depth: 0 }), found({ depth: 1 })], [[1, 4], [1, 2, 4], [1, 4], [1, 2, 4]])
  assert.deepEqual([found({ level: 60 }), found({ level: 20, term: 'car' }), found({ level: 60, term: 'car' }), found({ level: 60, depth: 0 })], [[1, 2, 4], [1, 2, 3], [], [4]])
  // What a folder holds is found with it, by its name or by the path
  assert.deepEqual([found({ term: 'fin' }), found({ term: 'banks / ca' }), found({ term: 'fin', depth: 1 }), found({ term: 'sup' })], [[1, 2, 3], [1, 2, 3], [1, 2], [4]])

  // A subfolder goes with the one that holds it: it is asked once
  const { tops, all } = branches(tree, [3, 1])
  assert.deepEqual([tops.map(({ id }) => id), all.map(({ id }) => id)], [[1], [1, 2, 3]])
  assert.deepEqual(branches(tree, [2, 4]).tops.map(({ id }) => id), [2, 4])

  const rights = { '7:1': 'W', '8:1': 'W', '7:2': 'R' }
  assert.deepEqual([...differing(tree, [7, 8], (role, folder) => rights[role + ':' + folder] ?? '')], [2])
})
