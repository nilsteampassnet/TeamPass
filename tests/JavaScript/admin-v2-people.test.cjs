const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the page of the accounts (frontend/src/admin/people.js, flow.js and people/flow.js).
const load = name => import(pathToFileURL(join(__dirname, '../../frontend/src/' + name)).href)
const account = change => ({
  id: 1, first: 'Nora', last: 'Petit', name: 'Nora Petit', login: 'nora.petit', mail: 'nora@example.org', kind: 'user', by: 0, root: false, own: true,
  direct: [], denied: [], roles: [2], given: [2], admin: false, state: 'open', auth: 'ldap', came: true, away: 1, ...change
})
const ACCESS = { folders: [{ id: 10, name: 'Servers', depth: 0 }, { id: 11, name: 'Bank', depth: 0 }], rights: { '2:10': 'W', '3:10': 'R', '3:11': 'W' }, mode: 'restrictive' }

test('only what differs on a record is sent, whatever the order of the lists', async () => {
  const { cardOf, changedCard } = await load('admin/people.js')
  const person = account({ direct: [10, 11] })
  assert.deepEqual(changedCard(person, { ...cardOf(person), direct: [11, 10] }), { card: {}, roles: {}, count: 0 })
  const draft = { ...cardOf(person), kind: 'reader', direct: [11], roles: [3] }
  assert.deepEqual(changedCard(person, draft), { card: { kind: 'reader', direct: [11] }, roles: { add: [3], remove: [2] }, count: 4 })
  draft.direct.push(12)
  assert.deepEqual(person.direct, [10, 11], 'the draft shares nothing with the account')
})

test('a draft tells what it opens, closes and changes', async () => {
  const { cardOf, openedBy } = await load('admin/people.js')
  const person = account()
  const seen = change => openedBy(ACCESS, person, { ...cardOf(person), ...change }).map(({ id, was, right, by }) => [id, was, right, by])
  assert.deepEqual(seen({}), [[10, 'W', 'W', [2]]])
  assert.deepEqual(seen({ roles: [2, 3] }), [[10, 'W', 'R', [2, 3]], [11, '', 'W', [3]]])
  assert.deepEqual(seen({ denied: [10] }), [[10, 'W', '', [2]]])
  assert.deepEqual(seen({ direct: [11] })[1], [11, '', 'W', 'direct'])
  assert.deepEqual(seen({ kind: 'reader' }), [[10, 'W', 'R', [2]]])
  assert.deepEqual(seen({ kind: 'admin' }), [])
  // A role of the directory is not in the hands of the page
  const outside = account({ given: [] })
  assert.deepEqual(openedBy(ACCESS, outside, cardOf(outside)).map(({ right }) => right), ['W'])
})

test('rights are copied within what the reader may give, and the identity never is', async () => {
  const { copied, rightsOf } = await load('admin/people.js')
  const from = account({ kind: 'manager', root: true, given: [3], roles: [3, 4], denied: [11] })
  const all = rightsOf(from, { kinds: ['admin', 'manager', 'user'], root: true })
  assert.deepEqual(Object.keys(all.card).sort(), ['by', 'denied', 'direct', 'kind', 'own', 'root'])
  assert.deepEqual(all.roles, { set: [3] })
  assert.deepEqual(Object.keys(rightsOf(from, { kinds: ['user'], root: false }).card).sort(), ['by', 'denied', 'direct', 'own'])
  assert.deepEqual(copied(account(), all).map(({ name }) => name).sort(), ['denied', 'kind', 'roles', 'root'])
  assert.deepEqual(copied(from, all), [])
  // The role is already held through the directory
  assert.deepEqual(copied(account({ given: [], roles: [3] }), { card: {}, roles: { set: [3] } }), [])
})

test('an account is asleep for as long as asked', async () => {
  const { daysInTrash, isAsleep } = await load('admin/people.js')
  assert.equal(isAsleep(account({ away: 91 }), '90'), true)
  assert.equal(isAsleep(account({ away: 90 }), '90'), false)
  assert.equal(isAsleep(account({ came: false }), 'never'), true)
  assert.equal(isAsleep(account({ away: 400, state: 'off' }), '90'), false)
  assert.equal(daysInTrash({ left: 1000 }, 1000 + 86400 * 3 + 5), 3)
})

test('the directory is compared, and only the differences are kept', async () => {
  const { compareDirectory, groupsWithoutRole, readDirectory } = await load('admin/people.js')
  const roles = [{ id: 2, name: 'Finance' }, { id: 3, name: 'Support' }]
  const entry = (login, here, change = {}) => ({ samaccountname: { 0: login, count: 1 }, givenname: ['A'], sn: 'B', mail: ['a@b.org'], userInTeampass: here, ldapAccountDisabled: 0, ldap_user_groups: ['Finance', 'Else'], ...change })
  const answer = {
    entries: [entry('New', 0), entry('newoff', 0, { ldapAccountDisabled: 1 }), entry('NORA.petit', 1, { ldap_user_groups: ['Support'] }), entry('local', 5), entry('closed', 6, { ldapAccountDisabled: 1 }), entry('boss', 7), { sn: ['No login'] }],
    ldap_groups: ['Finance', 'Else']
  }
  const directory = readDirectory('ldap', answer, 'samaccountname')
  assert.equal(directory.length, 6)
  const people = [account(), account({ id: 5, login: 'local', auth: 'local' }), account({ id: 6, login: 'closed' }), account({ id: 7, login: 'boss', admin: true, roles: [] }), account({ id: 8, login: 'left' }), account({ id: 9, login: 'new', state: 'trash' })]
  const { fresh, late, apart, closed } = compareDirectory('ldap', directory, people, roles, [8, 5])
  assert.deepEqual(fresh.map(({ login, roles: given }) => [login, given]), [['New', [2]]])
  assert.deepEqual(late.map(({ person, roles: given }) => [person.id, given]), [[1, [3]]])
  assert.deepEqual(apart.map(({ person }) => person.id), [5])
  assert.deepEqual(closed.map(({ person, why }) => [person.id, why]), [[6, 'off'], [8, 'gone']])
  assert.deepEqual(groupsWithoutRole('ldap', answer, roles), ['Else'])

  const [user] = readDirectory('oauth2', { ad_users: [{ login: 'x@b.org', displayName: 'X', mail: 'x@b.org', userInTeampass: 0, groups: [{ id: '3', name: 'Support' }, { id: 'abc', name: 'Else' }] }] }, '')
  assert.equal(user.name, 'X')
  assert.deepEqual(compareDirectory('oauth2', [user], [], roles).fresh[0].roles, [3])
})

test('the page of the managers opens on the view the server names, and on no other', async () => {
  const { createPeopleState } = await load('people/flow.js')
  const viewOf = view => createPeopleState({ sessionKey: 'k', sessionEnd: 0, serverTime: 0, texts: {}, view }).view
  assert.deepEqual(['accounts', 'reviews', 'trash', 'now', 'logs', 'health', undefined].map(viewOf), ['accounts', 'reviews', 'trash', 'now', 'logs', 'accounts', 'accounts'])
})

test('the connections are read, and read again once somebody is disconnected', async () => {
  const { createPeopleFlow, createPeopleState } = await load('people/flow.js')
  const { PAGES } = await load('admin/pages.js')
  assert.equal(PAGES.now, undefined)
  const config = { sessionKey: 'k', sessionEnd: 0, serverTime: 0, texts: {}, view: 'now' }
  const asked = []
  let here = [{ id: 1 }, { id: 2 }]
  const env = {
    now: () => 0, codec: { encode: JSON.stringify, decode: JSON.parse }, toText: text => text, notify: () => {}, navigate: () => {},
    post: async (url, { type, data }) => { asked.push([type, JSON.parse(data).view]); return JSON.stringify({ error: false, view: { here, held: [], readOnly: false } }) }
  }
  const state = createPeopleState(config)
  const flow = createPeopleFlow(state, config, env)
  await flow.start()
  assert.equal(state.pages.now.here.length, 2)
  here = [{ id: 1 }]
  await flow.disconnect(2)
  await flow.refresh()
  assert.deepEqual(asked, [['pilot_view', 'now'], ['pilot_leave', 'now'], ['pilot_view', 'now']])
  assert.equal(state.pages.now.here.length, 1)
})

test('the logs of a manager are asked to their own handler, and nothing there asks to erase them', async () => {
  const { createPeopleFlow, createPeopleState } = await load('people/flow.js')
  const { fieldsOf } = await load('admin/pages.js')
  const config = { sessionKey: 'k', sessionEnd: 0, serverTime: 0, texts: {}, view: 'logs' }
  const asked = []
  const env = {
    now: () => 0, codec: { encode: JSON.stringify, decode: JSON.parse }, toText: text => text, notify: () => {}, navigate: () => {},
    // PHP writes an empty list for what it does not give
    post: async (url, { type }) => { asked.push([url, type]); return JSON.stringify(type === 'pilot_view' ? { error: false, view: { fields: [], rules: [], people: [] } } : { error: false, log: { lines: [] } }) }
  }
  const state = createPeopleState(config)
  const flow = createPeopleFlow(state, config, env)
  await flow.start()
  assert.equal(state.pages.logs.fields.syslog, undefined)
  assert.deepEqual(fieldsOf(state.pages.logs), [])
  assert.deepEqual((await flow.readLog({ kind: '' })).log.lines, [])
  assert.deepEqual(asked, [['sources/crew.queries.php', 'pilot_view'], ['sources/crew.queries.php', 'pilot_log']])
})

test('the page of the managers asks its own handler, and says when it cannot be read', async () => {
  const { createPeopleFlow, createPeopleState } = await load('people/flow.js')
  const config = { sessionKey: 'k', sessionEnd: 0, serverTime: 0, texts: { server_answer_error: 'No answer' } }
  const asked = []
  let answer = { error: false, view: { people: [], rules: [] } }
  const env = {
    now: () => 0, codec: { encode: JSON.stringify, decode: JSON.parse }, toText: text => text, notify: () => {}, navigate: () => {},
    post: async (url, fields) => { asked.push([url, fields.type]); return JSON.stringify(answer) }
  }
  const state = createPeopleState(config)
  const flow = createPeopleFlow(state, config, env)
  await flow.start()
  assert.deepEqual(asked, [['sources/crew.queries.php', 'pilot_view']])
  assert.deepEqual(state.pages.accounts.people, [])
  await flow.changePeople([4], { card: { own: true }, roles: {} })
  assert.deepEqual(asked[1], ['sources/crew.queries.php', 'pilot_people'])

  answer = { error: true, message: 'Refused' }
  const other = createPeopleState(config)
  await createPeopleFlow(other, config, env).start()
  assert.equal(other.problem, 'No answer')
})

test('the rights of a manager go to their handler, and what is painted leaves with its role', async () => {
  const { createPeopleFlow, createPeopleState } = await load('people/flow.js')
  const config = { sessionKey: 'k', sessionEnd: 0, serverTime: 0, texts: {}, view: 'rights' }
  const asked = []
  const told = []
  let roles = [{ id: 2 }, { id: 3 }]
  const env = {
    now: () => 0, codec: { encode: JSON.stringify, decode: JSON.parse }, toText: text => text, notify: (kind, text) => told.push(text), navigate: () => {},
    post: async (url, { type }) => {
      asked.push([url, type])
      if (type === 'delete_role') roles = [{ id: 2 }]
      if (type === 'delete_folders') return JSON.stringify({ error: true, message: 'Not allowed', reason: 'subfolder_not_allowed' })
      return JSON.stringify({ error: false, view: { roles, folders: [{ id: 10 }], rules: [] } })
    }
  }
  const state = createPeopleState(config)
  const flow = createPeopleFlow(state, config, env)
  await flow.start()
  state.painted = { '2:10': 'R', '3:10': 'W' }
  await flow.giveRights([{ role: 2, folder: 10, from: '', to: 'R' }])
  assert.deepEqual(state.painted, { '2:10': 'R', '3:10': 'W' })
  await flow.askFormer('delete_role', { roleId: 3 }, {}, 'sources/roles.queries.php')
  assert.deepEqual(state.painted, { '2:10': 'R' })
  await flow.paint([{ role: 2, folder: 10, from: '', to: 'R' }])
  assert.deepEqual(state.painted, {})
  assert.deepEqual(asked.map(([url, type]) => url.slice(8, 12) + ' ' + type), ['crew pilot_view', 'crew pilot_rights', 'role delete_role', 'crew pilot_view', 'crew pilot_rights'])

  assert.equal(await flow.askFormer('delete_folders', {}, {}, 'sources/folders.queries.php', { subfolder_not_allowed: 'One inside is not yours' }), null)
  assert.deepEqual(told, ['One inside is not yours'])
})

test('nobody gives more than their own right, and the page follows the rule of the server', async () => {
  const { isWithin } = await load('admin/pages.js')
  const { copied } = await load('admin/people.js')
  const given = own => ['', 'R', 'NDNE', 'NE', 'ND', 'W'].filter(type => isWithin(type, own))
  assert.deepEqual(given(undefined), ['', 'R', 'NDNE', 'NE', 'ND', 'W'], 'an administrator')
  assert.deepEqual(given('W'), ['', 'R', 'NDNE', 'NE', 'ND', 'W'])
  assert.deepEqual(given('ND'), ['', 'R', 'NDNE', 'ND'])
  assert.deepEqual(given('NE'), ['', 'R', 'NDNE', 'NE'])
  assert.deepEqual(given('NDNE'), ['', 'R', 'NDNE'])
  assert.deepEqual([given('R'), given('')], [['', 'R'], ['', 'R']])
  // A folder they cannot give is not copied to somebody, unless it is already opened
  const rights = { card: { direct: [10, 11], denied: [12] }, roles: { set: [2] } }
  const now = to => copied(account(to), rights, new Set([11, 12])).map(({ name, now: list }) => [name, list])
  assert.deepEqual(now({}), [['direct', [10]], ['denied', [12]]])
  assert.deepEqual(now({ direct: [11], denied: [12] }), [['direct', [10, 11]]])
})

test('what can no longer be given is not painted any more, and a silent server is told once', async () => {
  const { createPeopleFlow, createPeopleState } = await load('people/flow.js')
  const config = { sessionKey: 'k', sessionEnd: 0, serverTime: 0, texts: { server_answer_error: 'No answer' }, view: 'rights' }
  const told = []
  let folders = [{ id: 10, own: 'W' }, { id: 11, own: 'W' }, { id: 12, own: 'W' }]
  let isUp = true
  const env = {
    now: () => 0, codec: { encode: JSON.stringify, decode: JSON.parse }, toText: text => text, notify: (kind, text) => told.push(text), navigate: () => {},
    post: async () => {
      if (!isUp) throw new Error('down')
      return JSON.stringify({ error: false, view: { roles: [{ id: 2 }], folders, rules: [] } })
    }
  }
  const state = createPeopleState(config)
  const flow = createPeopleFlow(state, config, env)
  await flow.start()
  state.painted = { '2:10': 'W', '2:11': 'W', '2:12': 'R' }
  folders = [{ id: 10, own: 'W' }, { id: 11, own: 'ND' }, { id: 12, own: 'R', locked: true }]
  await flow.refresh()
  assert.deepEqual(state.painted, { '2:10': 'W' })

  isUp = false
  await flow.refresh()
  await flow.refresh()
  assert.deepEqual(told, ['No answer'])
  isUp = true
  await flow.refresh()
  isUp = false
  await flow.refresh()
  assert.equal(told.length, 2, 'told again once it had answered')
})
