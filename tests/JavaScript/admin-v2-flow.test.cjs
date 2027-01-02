const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the control centre (frontend/src/admin/flow.js) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/admin/flow.js')).href)
const NOW = 100 * 86400
const step = (id, more) => ({ id, ...more })
const person = change => ({ admin: false, roles: [2], mfa: true, factor: false, away: 1, api: false, apiAllowed: true, prints: 0, ...change })

const createBench = change => ({
  named: false,
  watch: null,
  roles: { 2: 'Infra', 3: 'Finance' },
  faders: [
    { key: 'factor', now: 'now', steps: [step('now', { admins: false, roles: [3] }), step('all', { admins: true, roles: [] })] },
    { key: 'links', now: '7', steps: [7, 3, 1].map(value => step(String(value), { value })) },
    { key: 'shown', now: '4', steps: [30, 8, 4].map(value => step(String(value), { value })) },
    { key: 'away', now: '0', steps: [0, 90].map(value => step(String(value), { value })) },
    { key: 'api', now: 'all', steps: ['all', 'known', 'used', 'off'].map(id => step(id)) },
    { key: 'print', now: 'now', steps: [step('now', { roles: [2, 3] }), step('used', { roles: [3] })] }
  ],
  people: [person(), person({ admin: true, roles: [], mfa: false }), person({ roles: [3, 2], away: 200, prints: 2, api: true, factor: true })],
  links: [
    { person: 0, at: NOW - 5 * 86400, hours: 100, closed: true },
    { person: 0, at: NOW - 2 * 86400, hours: 2, closed: true },
    { person: 2, at: NOW - 86400, hours: null, closed: false }
  ],
  shown: [{ person: 2, at: NOW - 86400, times: 2 }, { person: 0, at: NOW - 86400, times: 1 }],
  ...change
})

const kindsOf = (events, key) => events.filter(event => event.key === key).map(({ person, kind }) => [person, kind])

test('a rule left in place changes nothing', async () => {
  const { inPlace, replay } = await load()
  const bench = createBench()
  assert.deepEqual(replay(bench, NOW, inPlace(bench), inPlace(bench)), [])
})

test('the last days are replayed with other rules', async () => {
  const { inPlace, kindsByPerson, replay } = await load()
  const bench = createBench()
  const from = inPlace(bench)
  const events = replay(bench, NOW, from, { factor: 'all', links: '3', shown: '8', away: '90', api: 'used', print: 'used' })
  assert.deepEqual(kindsOf(events, 'factor'), [[0, 'step'], [1, 'step']])
  assert.deepEqual(kindsOf(events, 'links'), [[0, 'lost']])
  assert.deepEqual(kindsOf(events, 'shown'), [[2, 'eased']])
  assert.deepEqual(kindsOf(events, 'away'), [[2, 'off']])
  assert.deepEqual(kindsOf(events, 'api'), [[0, 'off'], [1, 'off']])
  assert.deepEqual(kindsOf(events, 'print'), [[0, 'off']])
  assert.equal(kindsByPerson(events).get(0), 'lost')
  assert.equal(kindsByPerson(events).get(2), 'eased')
  assert.deepEqual(kindsOf(replay(bench, NOW, from, { ...from, api: 'off' }), 'api'), [[0, 'off'], [1, 'off'], [2, 'lost']])
})

test('an observation only counts what happened since', async () => {
  const { inPlace, replay } = await load()
  const bench = createBench()
  const from = inPlace(bench)
  const read = NOW - 5 * 86400 + 100 * 3600
  assert.equal(replay(bench, NOW, from, { ...from, links: '3' }, read).length, 1)
  assert.equal(replay(bench, NOW, from, { ...from, links: '3' }, read + 1).length, 0)
})

test('the doors left open follow the notches', async () => {
  const { inPlace, openDoors } = await load()
  const bench = createBench()
  const doors = levels => Object.fromEntries(openDoors(bench, NOW, { ...inPlace(bench), ...levels }).map(({ id, value }) => [id, value]))
  assert.deepEqual(doors({}), { factor: 2, links: 1, away: 1, api: 2, print: 2 })
  assert.deepEqual(doors({ factor: 'all', links: '1', away: '90', api: 'used', print: 'used' }), { factor: 0, links: 0, away: 0, api: 0, print: 1 })
})

test('everybody stands in one group, the parts of the map never overlap', async () => {
  const { dayOf, groups, places } = await load()
  assert.deepEqual(groups(createBench()).flatMap(({ people }) => people).sort(), [0, 1, 2])
  const organs = ['people', 'api', 'base', 'crypto', 'syslog', 'cores', 'tasks', 'backup', 'live', 'redis', 'mail', 'linux', 'directory'].map(id => ({ id }))
  for (const small of [false, true]) {
    const spots = Object.values(places(organs, small))
    assert.equal(spots.length, organs.length)
    for (const [index, [x, y]] of spots.entries()) {
      assert.ok(x > 5 && x < 95 && y > 5 && y < 95)
      assert.ok(spots.slice(index + 1).every(([a, b]) => Math.hypot(a - x, b - y) > 8))
    }
  }
  assert.deepEqual([dayOf(0, NOW, 30), dayOf(NOW, NOW, 30), dayOf(NOW - 90 * 86400, NOW, 30)], [1, 30, 1])
})

const createPageData = change => ({
  start: 'today',
  gauges: [],
  decisions: [{ id: 'away', topic: 'people', title: 'Close' }, { id: 'links', topic: 'security', title: 'Shorten', fader: 'links', step: '3' }],
  bench: createBench(),
  ...change
})

async function createPage (answer) {
  const { createPilotFlow, createPilotState } = await load()
  const page = { sent: [], notices: [] }
  const config = { sessionKey: 'KEY', serverTime: 1000, sessionEnd: 4600, user: { id: 7 }, texts: new Proxy({}, { get: (target, key) => String(key) }) }
  page.state = createPilotState(config)
  page.flow = createPilotFlow(page.state, config, {
    post: async (url, fields) => {
      const data = fields.data ? JSON.parse(fields.data) : {}
      page.sent.push([fields.type, data])
      return JSON.stringify(await answer(fields.type, data))
    },
    codec: { encode: data => JSON.stringify(data), decode: text => JSON.parse(text) },
    toText: message => String(message ?? ''),
    notify: (...notice) => page.notices.push(notice),
    navigate: () => {},
    now: () => NOW * 1000,
    setTimeout: () => 0,
    clearTimeout: () => {}
  })
  await page.flow.start()
  return page
}

test('the page starts where the administrator pinned it, each subject with its decisions', async () => {
  let start = 'server'
  const page = await createPage((type, data) => {
    if (type === 'pilot_start') start = data.view
    return type.startsWith('pilot_') ? { error: false, page: createPageData({ start }) } : { error: true }
  })
  assert.equal(page.state.view, 'server')
  assert.deepEqual(page.flow.waiting().map(({ id }) => id), ['away', 'links'])
  assert.deepEqual(page.flow.waiting('security').map(({ id }) => id), ['links'])
  assert.deepEqual(page.flow.waiting('proof'), [])
  assert.deepEqual(page.flow.moved(), [])
  assert.equal(page.state.release, null)
  Object.assign(page.state, { open: 'links', gauge: 'links' })
  page.flow.go('people')
  assert.deepEqual([page.state.view, page.state.open, page.state.gauge], ['people', '', ''])
  await page.flow.pin()
  assert.deepEqual([page.sent.at(-1)[1].view, page.state.page.start, page.state.view], ['people', 'people', 'people'])
})

const gauge = change => ({ topic: 'people', state: 'good', fill: 1, line: 0, past: null, ...change })

test('the dial holds every indicator, a quarter for each subject', async () => {
  const { TOPICS, petals } = await load()
  const gauges = TOPICS.flatMap(({ id }) => [1, 2, 3, 4].map(rank => gauge({ id: id + rank, topic: id })))
  const leaves = petals(gauges.toReversed())
  assert.equal(leaves.length, 16)
  // Clockwise from the top: right, right, left, left
  assert.deepEqual(leaves.map(({ at }) => at[0] > 0), Array.from({ length: 16 }, (_, index) => index < 8))
  assert.equal(leaves[0].front, leaves[0].back)
  assert.notEqual(petals([gauge({ fill: 0.5 })])[0].front, petals([gauge({ fill: 0.5 })])[0].back)
})

test('the menu shows the indicator the furthest from its goal', async () => {
  const { worstOf } = await load()
  assert.equal(worstOf([gauge({ id: 'a' }), gauge({ id: 'b', state: 'watch', fill: 0.2 }), gauge({ id: 'c', state: 'act', fill: 0.9 })]).id, 'c')
  assert.equal(worstOf([gauge({ id: 'a', state: 'watch', fill: 0.8 }), gauge({ id: 'b', state: 'watch', fill: 0.2 })]).id, 'b')
})

test('a day nobody recorded leaves a gap in the line', async () => {
  const { curve, moveOf } = await load()
  assert.equal(curve(gauge({ past: null }), 120, 40), null)
  assert.equal(curve(gauge({ past: [null, null, 3] }), 120, 40), null)
  assert.equal(curve(gauge({ past: [1, 2, null, 4, 3] }), 120, 40).line.match(/M/g).length, 2)
  // Always the same value, on its goal: no division by zero
  assert.doesNotMatch(curve(gauge({ past: [0, 0] }), 120, 40).line, /NaN|Infinity/)
  assert.deepEqual([moveOf([null, 3, 5]), moveOf([5, 1]), moveOf([2, 9, 2]), moveOf(null)], ['up', 'down', 'flat', 'flat'])
})

test('a decision is settled with what was shown, and a refusal keeps it', async () => {
  let refuse = true
  const page = await createPage((type, data) => type === 'pilot_settle' && refuse
    ? { error: true, message: 'Changed' }
    : { error: false, batch: 'B1', page: createPageData() })
  page.state.open = 'links'
  const [, links] = page.state.page.decisions
  assert.equal(await page.flow.settle(links), '')
  assert.equal(page.state.open, 'links')
  assert.equal(page.notices.length, 1)
  refuse = false
  assert.equal(await page.flow.settle(links), 'B1')
  assert.equal(page.state.open, '')
  const { id, title, step } = page.sent.at(-1)[1]
  assert.deepEqual([id, title, step], ['links', 'Shorten', '3'])
})

test('cancelling the email warning keeps the rule, accepting retries only that change', async () => {
  const page = await createPage((type, data) => type === 'pilot_sentences' && !data.confirm_mfa
    ? { error: true, message: 'Test your email first', confirm_mfa: true }
    : { error: false, batch: 'B1', page: createPageData() })
  const questions = []
  page.state.confirmMfa = async question => questions.push(question) === 2
  assert.equal(await page.flow.turnOn('signin', 'totp'), null)
  assert.equal(page.state.busy, '')
  assert.equal(page.notices.length, 0)
  assert.equal((await page.flow.turnOn('signin', 'totp')).batch, 'B1')
  const sent = page.sent.filter(([type]) => type === 'pilot_sentences').map(([, data]) => data)
  assert.equal(sent.length, 3)
  assert.deepEqual(sent[0], sent[1])
  assert.deepEqual(sent[2], { ...sent[1], confirm_mfa: true })
  assert.deepEqual(questions, ['Test your email first', 'Test your email first'])
})

test('a refused undo cannot be confirmed, and a new refusal after confirmation stops there', async () => {
  let warn = false
  const page = await createPage(type => type === 'pilot_undo'
    ? { error: true, message: 'Cannot continue', confirm_mfa: warn }
    : { error: false, page: createPageData() })
  let prompts = 0
  page.state.confirmMfa = async () => { prompts++; return true }
  await page.flow.undo('B1')
  assert.equal(prompts, 0)
  warn = true
  await page.flow.undo('B2')
  assert.equal(prompts, 1)
  assert.equal(page.sent.filter(([type]) => type === 'pilot_undo').length, 3)
  assert.equal(page.notices.length, 2)
  assert.equal(page.state.busy, '')
})

test('a try moves the bench only, until it is sent', async () => {
  const page = await createPage(() => ({ error: false, batch: 'B2', page: createPageData() }))
  page.flow.prepare({ links: '3', shown: 'unknown' })
  assert.equal(page.state.view, 'rules')
  assert.deepEqual(page.flow.moved(), ['links'])
  await page.flow.send('watch')
  assert.deepEqual([page.sent.at(-1)[0], page.sent.at(-1)[1].how, page.sent.at(-1)[1].chosen.links], ['pilot_bench', 'watch', '3'])
  assert.deepEqual(page.flow.moved(), [])
})

test('only a release of GitHub is announced', async () => {
  const start = url => createPage(type => type === 'pilot_get' ? { error: false, page: createPageData() } : { error: false, has_update: true, latest_version: '9.9', release_url: url })
  assert.equal((await start('https://github.com/nilsteampassnet/TeamPass/releases/9.9')).state.release.version, '9.9')
  assert.equal((await start('javascript:alert(1)')).state.release, null)
})

test('nothing waits while the first answer is missing', async () => {
  const page = await createPage(() => ({ error: true, message: 'Refused' }))
  assert.equal(page.state.problem, 'Refused')
  assert.deepEqual(page.flow.waiting(), [])
})

test('the directories are asked once at a time, quietly unless it is wanted now', async () => {
  let refuse = false
  const page = await createPage(type => type === 'pilot_directories' && refuse
    ? { error: true, message: 'Broken' }
    : { error: false, page: { ...createPageData(), directories: { oauth: { state: 'down' } } } })
  const asked = () => page.sent.filter(([type]) => type === 'pilot_directories').length
  // The control centre asks as it opens
  assert.equal(asked(), 1)
  await Promise.all([page.flow.askDirectories(), page.flow.askDirectories()])
  assert.equal(asked(), 2)
  assert.equal(page.state.page.directories.oauth.state, 'down')
  await Promise.all([page.flow.askDirectories(), page.flow.askDirectories({ now: true })])
  assert.equal(asked(), 4)
  refuse = true
  await page.flow.askDirectories()
  assert.equal(page.notices.length, 0)
  await page.flow.askDirectories({ now: true })
  assert.deepEqual([page.notices.length, page.state.checking], [1, false])
})
