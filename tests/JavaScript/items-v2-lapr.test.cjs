const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the items linked to a server (frontend/src/items/lapr.js).
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/items', file)).href)
const decode = value => String(value ?? '').replaceAll('&amp;', '&')
const RAW = {
  is_managed: true,
  is_credential: false,
  can_manage: true,
  scheduler_enabled: true,
  managed_account: {
    id: 4, username: 'root', status: 'active', endpoint_label: 'Web &amp; mail', hostname: 'srv1', endpoint_status: 'active', is_self_target: false, policy_label: '30 days', next_rotation_at: '2027-01-01 02:00:00'
  },
  credential_endpoints: []
}
const withAccount = change => ({ ...RAW, managed_account: { ...RAW.managed_account, ...change } })

async function createPage ({ raw = RAW, start = { error: false, task_id: 9 }, status = [] } = {}) {
  const { createRotations, readLapr } = await load('lapr.js')
  const page = { sent: [], notices: [], reports: [], reloads: 0, waits: 0 }
  page.state = { rotating: [], form: null, item: { id: 10 }, dialog: { item: { id: 10, lapr: readLapr(raw, decode) } } }
  const texts = new Proxy({}, { get: (target, key) => String(key) })
  const answers = [...status]
  page.rotations = createRotations(page.state, { texts }, {
    toText: String, notify: (...notice) => page.notices.push(notice.slice(0, 2)), wait: async () => { page.waits++ }
  }, {
    ask: async (type, data, fields, url) => {
      page.sent.push({ type, data, url })
      page.during = [...page.state.rotating]
      const answer = type === 'start_rotation' ? start : answers.shift() ?? { finished: false }
      if (answer instanceof Error) throw answer
      return answer
    },
    report: error => page.reports.push(error.message),
    reloadItem: async () => { page.reloads++ },
    isOver: error => error.over === true
  }, {
    perform: async work => { try { await work(page.state.dialog) } catch (error) { page.problem = error.message } },
    finish: (dialog, message, kind) => { page.state.dialog = null; page.notices.push([kind, message]) }
  })
  return page
}

test('the account is only shown to the users who manage it', async () => {
  const { readLapr } = await load('lapr.js')
  assert.deepEqual(readLapr(undefined, decode), { managed: false, credential: false, status: '', servers: [], account: null })
  const hidden = readLapr({ ...RAW, can_manage: false, managed_account: { status: 'error' } }, decode)
  assert.equal(hidden.managed, true)
  assert.equal(hidden.status, 'error')
  assert.equal(hidden.account, null)
  const shown = readLapr(RAW, decode).account
  assert.equal(shown.server, 'Web & mail (srv1)')
  assert.equal(shown.canRotate, true)
  assert.deepEqual(readLapr({ is_credential: true, credential_endpoints: [{ label: 'A', ssh_username: 'adm' }, { label: 'B' }] }, decode).servers, ['A (adm)', 'B'])
})

test('the password can be changed by hand under the conditions of the classic page', async () => {
  const { readLapr } = await load('lapr.js')
  const can = change => readLapr(withAccount(change), decode).account.canRotate
  assert.equal(can({ endpoint_status: 'disabled' }), true)
  assert.equal(can({ endpoint_status: 'unreachable' }), false)
  assert.equal(can({ status: 'paused' }), false)
  assert.equal(can({ status: 'error' }), false)
})

test('a change is followed until its end, then the item is read again', async () => {
  const page = await createPage({ status: [{ finished: false }, new Error('network'), { finished: true, success: true }] })
  await page.rotations.rotate()
  assert.deepEqual(page.sent[0], { type: 'start_rotation', data: { id: 4, confirm_endpoint_paused: 0 }, url: 'sources/lapr_accounts.queries.php' })
  assert.deepEqual(page.sent[1].data, { task_id: 9 })
  assert.equal(page.waits, 3)
  assert.deepEqual(page.during, [10])
  assert.deepEqual(page.state.rotating, [])
  assert.deepEqual(page.notices, [['info', 'lapr_rotation_in_progress'], ['success', 'lapr_rotation_success']])
  assert.equal(page.reloads, 1)
})

test('a paused server is confirmed to the server, which can still refuse', async () => {
  const page = await createPage({ raw: withAccount({ endpoint_status: 'disabled' }), start: new Error('Already running') })
  await page.rotations.rotate()
  assert.equal(page.sent[0].data.confirm_endpoint_paused, 1)
  assert.equal(page.problem, 'Already running')
  assert.equal(page.sent.length, 1)
  assert.deepEqual(page.state.rotating, [])
})

test('each failure has its message', async () => {
  for (const [end, message] of [
    [{ message_code: 'MANUAL_RESYNC_REQUIRED', error_code: 'ERR_X' }, 'lapr_manual_resync_required'],
    [{ error_code: 'ERR_HOSTKEY_MISMATCH' }, 'lapr_hostkey_mismatch_blocked'],
    [{ error_code: 'ERR_ENDPOINT_PAUSED' }, 'lapr_rotation_cancelled_endpoint_paused'],
    [{ error_code: 'ERR_AUTH' }, 'lapr_rotation_failed (ERR_AUTH)'],
    [{}, 'lapr_rotation_failed']
  ]) {
    const page = await createPage({ status: [{ finished: true, success: false, ...end }] })
    await page.rotations.rotate()
    assert.deepEqual(page.notices.at(-1), ['error', message])
  }
})

test('the wait ends on a refusal, or after ten minutes', async () => {
  const refused = await createPage({ status: [Object.assign(new Error('Not found'), { answer: {} })] })
  await refused.rotations.rotate()
  assert.deepEqual(refused.reports, ['Not found'])
  assert.equal(refused.waits, 1)
  const long = await createPage()
  await long.rotations.rotate()
  assert.equal(long.waits, 300)
  assert.deepEqual(long.notices.at(-1), ['warning', 'lapr_rotation_status_timeout'])
})

test('a form or another item opened meanwhile is left alone', async () => {
  for (const change of [{ form: {} }, { item: { id: 11 } }, { item: null }]) {
    const page = await createPage({ status: [{ finished: true, success: true }] })
    Object.assign(page.state, change)
    await page.rotations.rotate()
    assert.equal(page.reloads, 0)
  }
})
