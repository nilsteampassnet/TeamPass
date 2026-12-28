'use strict'

const test = require('node:test')
const assert = require('node:assert/strict')
const path = require('node:path')

// Run the real logic of the page of the Linux servers (frontend/src/linux/).
const load = name => import(path.join(__dirname, '../../frontend/src/linux', name + '.js'))
// Each text says its own name, then what it was given
const texts = new Proxy({}, {
  get: (_, key) => key === 'linux_why_unheard' ? undefined : `${String(key)}[#n#|#all#|#why#|#date#|#at#|#code#|#name#|#login#|#who#]`,
  has: () => true
})
const names = text => text.replace(/\[[^\]]*\]/g, '')
const clock = { day: seconds => 'day' + seconds, moment: seconds => 'moment' + seconds, now: 1000 }
const decode = value => String(value ?? '').replaceAll('&amp;', '&')
const server = more => ({ id: 1, name: 'web', where: 'web:22', status: 'active', error: '', isKeyChecked: true, isLost: false, ...more })
const account = more => ({ id: 5, server: 1, login: 'root', status: 'active', changed: 500, next: 2000, error: '', tries: 0, most: 3, retry: 0, isSelf: false, ...more })

test('what the server sends is read once, entities included', async () => {
  const { readServer, readAccount } = await load('servers')
  const read = readServer({ id: '3', label: 'R&amp;D', hostname: 'h', port: 2222, status: 'error', last_error: null, hostkey_verified: 0, credential_missing: true }, decode)
  assert.deepEqual([read.id, read.name, read.where, read.error, read.isKeyChecked, read.isLost], [3, 'R&D', 'h:2222', '', false, true])
  const own = readAccount({ id: 1, endpoint_id: '3', username: 'root', item_id: 9, item_label: 'a &amp; b', item_folder: 0, next_rotation_at_ts: 0, is_self_target: true }, decode)
  assert.deepEqual([own.server, own.item.name, own.item.folder, own.next, own.isSelf], [3, 'a & b', 0, 0, true])
})

test('an account says its last and next password, or why it stopped', async () => {
  const { accountSays } = await load('servers')
  const say = (more, on = {}) => { const { tone, stopped, say } = accountSays(account(more), server(on), texts, clock); return [tone, stopped, names(say)] }
  assert.deepEqual(say({}), ['calm', false, 'linux_changed linux_next'])
  assert.deepEqual(say({ next: 900 }), ['calm', false, 'linux_changed linux_next_soon'])
  assert.deepEqual(say({ changed: 0, next: 0 }), ['calm', false, 'linux_never_changed linux_next_by_hand'])
  assert.deepEqual(say({ isSelf: true }), ['calm', false, 'linux_changed linux_next_by_hand'])
  // The last thing known is told while the server is paused, not a retry that will not come
  assert.deepEqual(say({ tries: 1, retry: 1500 }, { status: 'disabled' }), ['calm', false, 'linux_changed linux_next_held'])
  assert.deepEqual(say({ tries: 1, retry: 1500, error: 'ERR_TIMEOUT' }).slice(0, 2), ['warning', false])
  assert.match(accountSays(account({ tries: 1, retry: 1500 }), server(), texts, clock).say, /moment1500/)
  assert.deepEqual(say({ status: 'paused', tries: 3 }).slice(0, 2), ['error', true])
  assert.match(accountSays(account({ status: 'error', error: 'ERR_ITEM_UPDATE_FAILED' }), server(), texts, clock).say, /^linux_stopped\[.*linux_why_item_update_failed/)
})

test('a server says first what needs somebody', async () => {
  const { serverSays } = await load('servers')
  const say = (more, accounts = []) => { const { kind, tone, say } = serverSays(server(more), accounts, texts, clock); return [kind, tone, names(say)] }
  assert.deepEqual(say({ isLost: true, status: 'disabled' }), ['lost', 'error', 'linux_lost'])
  // A pause does not hide a key that changed
  assert.deepEqual(say({ error: 'ERR_HOSTKEY_MISMATCH', status: 'disabled' }), ['key', 'error', 'linux_key_changed'])
  assert.deepEqual(say({ status: 'disabled', error: 'ERR_TIMEOUT' }), ['paused', 'calm', 'linux_paused'])
  assert.deepEqual(say({ status: 'unreachable', error: 'ERR_TIMEOUT' }), ['down', 'warning', 'linux_why_timeout'])
  assert.deepEqual(say({}), ['fine', 'calm', 'linux_no_account'])
  assert.deepEqual(say({}, [account({}), account({ status: 'error' })]), ['fine', 'warning', 'linux_need_you_one'])
  assert.deepEqual(say({}, [account({ tries: 1 }), account({ tries: 2 })]), ['fine', 'warning', 'linux_late_many'])
  assert.deepEqual(say({}, [account({})]), ['fine', 'calm', 'linux_accounts_one linux_first'])
  assert.deepEqual(say({}, [account({ next: 0 })]), ['fine', 'calm', 'linux_accounts_one'])
  assert.deepEqual(say({ isKeyChecked: false }, [account({})]), ['fine', 'calm', 'linux_accounts_one linux_first linux_unchecked'])
})

test('trouble comes first, and is what the tile To look at holds', async () => {
  const { drawServers, isIn, matches } = await load('servers')
  const drawn = drawServers([server({ id: 1, name: 'a' }), server({ id: 2, name: 'b', status: 'unreachable' }), server({ id: 3, name: 'c', isLost: true }), server({ id: 4, name: 'd', status: 'disabled' })], [account({ server: 1, login: 'Déploie' })], texts, clock)
  assert.deepEqual(drawn.map(({ id }) => id), [3, 2, 1, 4])
  const held = use => drawn.filter(({ says }) => isIn(says, use)).map(({ id }) => id)
  assert.deepEqual([held('all').length, held('see'), held('paused')], [4, [3, 2], [4]])
  assert.deepEqual(drawn.filter(one => matches(one, ' deploie ')).map(({ id }) => id), [1])
})

test('an unknown error is told by its code', async () => {
  const { whyOf } = await load('servers')
  assert.match(whyOf('ERR_UNHEARD', texts), /^linux_why_other\[.*ERR_UNHEARD/)
  assert.match(whyOf('ERR_TIMEOUT', texts), /^linux_why_timeout/)
})

test('an account found is offered with the items of the same login only', async () => {
  const { offered } = await load('servers')
  const rows = offered([{ username: 'root', uid: 0, shell: '/bin/bash' }, { username: 'ada', uid: 1001, shell: '' }, { username: 'bob', uid: 1002 }], [
    { id: 1, label: 'one', login: 'ada' }, { id: 2, label: 'Root', login: 'Root' }, { id: 3, label: 'x', login: 'bob' }, { id: 4, label: 'y', login: 'bob' }
  ], [account({ login: 'none' })])
  assert.deepEqual(rows.map(({ login, about, items, item }) => [login, about, items.length, item]), [['root', '0, /bin/bash', 0, undefined], ['ada', '1001', 1, 1], ['bob', '1002', 2, undefined]])
  assert.deepEqual(offered([{ username: 'root' }], [], [account()]), [])
})

test('the history tells who and why', async () => {
  const { pastSays } = await load('servers')
  const say = row => { const { tone, say } = pastSays({ result: 'success', error: null, user_login: 'ada', is_system: false, ...row }, texts); return [tone, names(say)] }
  assert.deepEqual(say({ action_type: 'rotation', trigger: 'scheduler', is_system: true }), ['calm', 'linux_past_alone'])
  assert.deepEqual(say({ action_type: 'rotation', trigger: 'manual' }), ['calm', 'linux_past_by_hand'])
  assert.equal(say({ action_type: 'rotation', result: 'failure', error: 'ERR_TIMEOUT' })[0], 'error')
  assert.deepEqual(say({ action_type: 'something_new' }), ['calm', 'something_new'])
})

test('a policy the server would refuse is not sent', async () => {
  const { isRuleFine, writeRule } = await load('servers')
  const rule = { id: 0, name: ' A ', days: 30, length: 24, sets: [true, false, false, true], first: true }
  assert.equal(isRuleFine(rule), true)
  for (const wrong of [{ name: ' ' }, { days: 0 }, { days: 3651 }, { days: '' }, { length: 7 }, { length: 129 }, { length: 20.5 }, { sets: [false, false, false, false] }]) {
    assert.equal(isRuleFine({ ...rule, ...wrong }), false, JSON.stringify(wrong))
  }
  assert.deepEqual(writeRule(rule), { id: 0, label: 'A', frequency_days: 30, password_length: 24, use_uppercase: 1, use_lowercase: 0, use_digits: 0, use_symbols: 1, rotate_on_enroll: 1 })
})

test('nothing that is typed can enter a command', async () => {
  const { reachCommands, rightCommands } = await load('remedy')
  const reach = reachCommands({ host: 'srv; rm -rf /', port: '22; id', user: "a' ; id" }, 'ERR_TIMEOUT', texts)
  assert.doesNotMatch(reach, /rm -rf|22; id|a'/)
  assert.match(reach, /getent hosts <hostname>\nnc -vz <hostname> 22/)
  assert.doesNotMatch(reachCommands({ host: '-oProxy', port: 22, user: 'a' }, '', texts), /-oProxy/)
  assert.match(reachCommands({ host: 'srv.example', port: 2222, user: 'svc' }, 'ERR_AUTH_FAILED', texts), /nc -vz srv\.example 2222[^]*id svc\nsudo sshd -T/)
  const right = rightCommands('svc', { os_family: 'debian' }, texts)
  assert.match(right, /apt-get install[^]*printf '%s\\n' 'svc ALL=\(root\) NOPASSWD: '"\$CHPASSWD_PATH" \| sudo tee/)
  assert.match(rightCommands("x' ALL", { os_family: 'constructor' }, texts), /'<ssh-user> ALL=/)
  assert.doesNotMatch(rightCommands('root', { is_root: true }, texts), /sudoers/)
})

// ---- what the page asks

const RAW = { id: 1, label: 'web', hostname: 'web.example', port: 22, status: 'active', hostkey_verified: 1, last_error: '' }
async function createPage (answers) {
  const { createLinuxFlow, createLinuxState } = await load('flow')
  const config = { texts, sessionKey: 'k', sessionEnd: 0, serverTime: 0, user: { id: 1 }, tab: 'servers' }
  const page = { sent: [], notices: [], state: createLinuxState(config) }
  const lists = { list_endpoints: { data: [RAW] }, list_accounts: { data: [] }, list_policies: { data: [] } }
  page.flow = createLinuxFlow(page.state, config, {
    post: async (url, { type, data }) => {
      page.sent.push([type, data])
      const queue = answers[type]
      const answer = Array.isArray(queue) ? queue.shift() : queue
      if (answer instanceof Error) throw answer
      return { error: false, ...(answer ?? lists[type] ?? {}) }
    },
    codec: { encode: data => data, decode: answer => answer },
    toText: String, decodeEntities: decode, now: () => 0, navigate: () => {}, wait: async () => {},
    notify: (...notice) => page.notices.push(notice)
  })
  await page.flow.load()
  page.sent = []
  page.types = () => page.sent.map(([type]) => type).filter(type => !type.startsWith('list_'))
  return page
}

test('a new key is shown, then accepted with what the server signed', async () => {
  const hostkey = { known: 'SHA256:a', presented: 'SHA256:b', snapshot: { fingerprint: 'SHA256:b' }, snapshot_sig: 'sig' }
  const page = await createPage({ start_check: { task_id: 7 }, check_status: [{ finished: false }, { finished: true, success: false, hostkey }, { finished: true, success: true }] })
  const [server] = page.state.servers
  await page.flow.check(server)
  assert.deepEqual(page.state.keys[1], hostkey)
  assert.deepEqual(page.state.checking, [])
  // Seeing the key accepts nothing
  assert.deepEqual(page.types(), ['start_check', 'check_status', 'check_status'])
  page.sent = []
  await page.flow.trust(server)
  assert.deepEqual(page.sent[0], ['trust_hostkey', { id: 1, snapshot: hostkey.snapshot, snapshot_sig: 'sig' }])
  assert.deepEqual(page.types(), ['trust_hostkey', 'start_check', 'check_status'])
  assert.equal(page.state.keys[1], undefined)
})

test('a deleted server can be restored from its notice, except without its credential', async () => {
  const page = await createPage({ start_check: { task_id: 7 }, check_status: { finished: true, success: true } })
  const [server] = page.state.servers
  await page.flow.remove(server)
  const [kind,, label, restore] = page.notices.at(-1)
  assert.deepEqual([kind, names(label)], ['success', 'linux_restore'])
  page.sent = []
  await restore()
  assert.deepEqual(page.types(), ['restore_endpoint', 'start_check', 'check_status'])
  await page.flow.remove({ ...server, isLost: true })
  assert.equal(page.notices.at(-1)[3], undefined)
})

test('a lost answer does not end the wait, a refusal does', async () => {
  const page = await createPage({ start_rotation: { task_id: 3 }, rotation_status: [new Error('network'), { finished: true, success: false, message_code: 'MANUAL_RESYNC_REQUIRED', error_code: 'ERR_X' }] })
  await page.flow.change(account(), true)
  assert.deepEqual(page.sent[0], ['start_rotation', { id: 5, confirm_endpoint_paused: 1 }])
  assert.match(page.notices.at(-1)[1], /linux_why_item_update_failed/)
  assert.deepEqual(page.state.changing, [])
  const other = await createPage({ start_rotation: { task_id: 3 }, rotation_status: { error: true, message: 'no' } })
  await other.flow.change(account(), false)
  assert.deepEqual(other.notices, [['error', 'no']])
})

test('only the server that was tried is added', async () => {
  const form = { name: 'web', host: 'web.example', port: 22, user: 'svc', method: 'password', item: 4, isBlind: false, isKnown: false }
  const page = await createPage({ start_test: { task_id: 2 }, test_status: [{ finished: false, step: 'collecting' }, { finished: true, success: true, can_rotate: true, snapshot: { a: 1 }, snapshot_sig: 's', self_target: { is_self: false } }], add_endpoint: { id: 1 }, start_discover: { task_id: 5 }, discover_status: { finished: true, success: true, accounts: [] } })
  await page.flow.test(form)
  assert.equal(page.state.test.phase, 'passed')
  assert.equal(await page.flow.add(form), true)
  assert.deepEqual(page.sent.find(([type]) => type === 'add_endpoint')[1], { label: 'web', skip_hostkey_verification: 0, self_management_ack: 0, snapshot: { a: 1 }, snapshot_sig: 's' })
  assert.equal(page.state.open, 1)

  // Reached, but without the right to change passwords
  const other = await createPage({ start_test: { task_id: 2 }, test_status: { finished: true, success: true, can_rotate: false, os_info: { os_family: 'debian' } } })
  await other.flow.test(form)
  assert.deepEqual([other.state.test.phase, other.state.test.isReached, other.state.test.code], ['failed', true, 'ERR_CANNOT_ROTATE'])
})

test('a test forgotten meanwhile does not come back', async () => {
  const page = await createPage({ start_test: { task_id: 2 }, test_status: { finished: true, success: true, can_rotate: true } })
  const run = page.flow.test({ name: '', host: 'h', port: 22, user: 'u', method: 'key', item: 1 })
  page.flow.forgetTest()
  await run
  assert.equal(page.state.test, null)
})
