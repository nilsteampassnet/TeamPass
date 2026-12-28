'use strict'

const test = require('node:test')
const assert = require('node:assert/strict')
const path = require('node:path')

// Run the real logic of the page of the API (frontend/src/admin/access.js, licence.js).
const load = name => import(path.join(__dirname, '../../frontend/src/admin', name + '.js'))

const panel = more => ({ panel: 'request', state: 'none', status: '', licence: {}, token_valid: true, untrusted: false, key_rotated: false, offline_link_sent_at: 0, ...more })

test('what somebody can do through the API is one sentence', async () => {
  const { sayAccess } = await load('access')
  const texts = {
    pilot_may: 'Can #what#', pilot_may_read: 'read', pilot_may_create: 'create', pilot_may_update: 'modify', pilot_may_delete: 'delete',
    pilot_may_with_pin: ', with a PIN', pilot_may_not: 'No access', pilot_may_not_yet: 'Not yet', pilot_may_do_nothing: 'Nothing'
  }
  const say = (open, rights) => sayAccess(texts, { open, rights }, 'en')
  assert.equal(say(true, '10000'), 'Can read')
  assert.equal(say(true, '11101'), 'Can read, create, and modify, with a PIN')
  assert.equal(say(true, '00000'), 'Nothing')
  assert.equal(say(false, '11111'), 'No access')
  assert.equal(say(false, null), 'Not yet')
})

test('each state of the licence has its sentence and what can be done', async () => {
  const { standingOf } = await load('licence')
  const read = more => { const { title, act, tone } = standingOf(panel(more)); return [title, act, tone] }
  assert.deepEqual(read({}), ['pilot_licence_try', 'ask', 'info'])
  assert.deepEqual(read({ panel: 'pending', state: 'pending' }), ['pilot_licence_pending', 'confirm', 'warning'])
  assert.deepEqual(read({ panel: 'granted', licence: { trial: true, days_left: 3 } }), ['pilot_licence_trial', 'seats', 'success'])
  assert.deepEqual(read({ panel: 'granted', licence: { trial: false, days_left: null } }), ['pilot_licence_active', 'seats', 'success'])
  // A licence that is over is not told as an active one
  assert.deepEqual(read({ panel: 'granted', licence: { trial: false, days_left: -2 } }), ['pilot_licence_over', 'seats', 'warning'])
  assert.deepEqual(read({ panel: 'closed' }), ['pilot_licence_needed', '', 'warning'])
  assert.equal(standingOf(panel({ panel: 'refused', status: 'TRIAL_ALREADY_USED' })).help, 'licence_trial_error_already_used')
  assert.equal(standingOf(panel({ panel: 'refused', status: 'SOMETHING_NEW' })).help, 'licence_trial_error_unexpected')
  assert.equal(standingOf(panel({ panel: 'invalid_fqdn', token_valid: false })).help, 'pilot_licence_no_key')
  assert.equal(standingOf(panel({ panel: 'invalid_fqdn' })).help, 'pilot_licence_no_name')
})

test('the link is only handed out when nothing exists and the answer can be trusted', async () => {
  const { standingOf } = await load('licence')
  const act = more => standingOf(panel({ panel: 'unreachable', ...more })).act
  assert.equal(act({}), 'carry')
  assert.equal(act({ state: 'pending' }), '')
  assert.equal(act({ untrusted: true }), '')
  assert.equal(act({ key_rotated: true }), '')
})

test('the address typed travels in the link', async () => {
  const { linkFor, isOurs, clock } = await load('licence')
  const link = 'https://licence.example/trial-request.php?key=abc&email=old%40example.com'
  const built = new URL(linkFor(link, 'ada+tp@example.com'))
  assert.equal(built.searchParams.get('email'), 'ada+tp@example.com')
  assert.equal(built.searchParams.get('key'), 'abc')
  assert.equal(built.host, 'licence.example')
  assert.equal(linkFor(link, 'ada'), '')
  assert.equal(linkFor('', 'ada@example.com'), '')
  assert.equal(isOurs('ada@mail.example.com', 'example.com'), true)
  assert.equal(isOurs('ada@other.com', 'example.com'), false)
  assert.equal(clock(125), '2:05')
})
