/**
 * Teampass - a collaborative passwords manager.
 * This file is part of the TeamPass project, distributed under the GNU GPL-3.0.
 * Copyright 2009-2026 Teampass.net. See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict')
const { test } = require('node:test')
const { readFileSync } = require('node:fs')
const vm = require('node:vm')

const source = readFileSync(require.resolve('../../app/core/load.js.php'), 'utf8')
const begin = source.indexOf('(function installFavoriteRefresh()')
const end = source.indexOf('}());', begin)
assert.ok(begin > 0 && end > begin)
const refresh = source.slice(begin, end + 5).replace(/<\?php.*?\?>/g, '7')

function fixture() {
  const events = {}
  const requests = []
  const changes = []
  const window = {}
  const document = { hidden: false, querySelector: () => true }
  const user = { user_id: 7 }
  let timer
  const $ = () => ({
    on(names, callback) {
      for (const name of names.split(' ')) events[name] = callback
    },
    trigger(name, [ids]) {
      assert.equal(name, 'teampass:favorites:changed')
      changes.push([...ids])
    }
  })
  $.ajax = options => {
    assert.equal(options.global, false)
    assert.equal(options.data.type, 'favorite_ids')
    assert.deepEqual(Object.keys(options.data).sort(), ['key', 'type'])
    return { done: callback => requests.push(callback) }
  }
  vm.runInNewContext(refresh, {
    document, window, $, store: { get: () => user },
    setInterval(callback) { events.poll = callback },
    setTimeout(callback) { timer = callback },
    clearTimeout() { timer = undefined }
  })
  return { document, window, events, user, requests, changes, invalidate: window.tpRefreshFavorites,
    flush() { timer?.(); timer = undefined } }
}

test('coalesces invalidations, discards late responses and recovers a missed change without a socket', () => {
  const app = fixture()
  app.events.pageshow()
  app.flush()
  app.invalidate(true)
  app.invalidate(true)
  app.flush()
  assert.equal(app.requests.length, 2)
  app.requests[1]({ error: false, ids: [17], total: 1 })
  app.requests[0]({ error: false, ids: [], total: 0 })
  app.events.poll()
  app.flush()
  app.requests[2]({ error: false, ids: [17], total: 1 })
  assert.deepEqual(app.changes, [[17]])
  app.events.poll()
  app.flush()
  app.requests[3]({ error: false, ids: [], total: 1 })
  app.events.online()
  app.flush()
  app.requests[4]({ error: false, ids: [], total: 0 })
  assert.deepEqual(app.changes, [[17], [], []])
})

test('polling follows the current socket without suppressing invalidations or resume events', () => {
  const app = fixture()
  let connected = true
  app.window.tpWebSocket = { isConnectedNow: () => connected }
  app.events.poll()
  app.flush()
  assert.equal(app.requests.length, 0)

  app.invalidate(true)
  app.events.poll()
  app.flush()
  app.requests[0]({ error: false, ids: [17], total: 1 })
  assert.deepEqual(app.changes, [[17]])

  connected = false
  app.events.poll()
  app.flush()
  assert.equal(app.requests.length, 2)
  connected = true
  app.invalidate() // The connected handler reconciles even after a short outage.
  app.flush()
  app.requests[2]({ error: false, ids: [23], total: 1 })
  app.requests[1]({ error: false, ids: [], total: 0 })
  assert.deepEqual(app.changes, [[17], [23]])
  app.events.poll()
  app.flush()
  assert.equal(app.requests.length, 3)

  for (const event of ['focus', 'online', 'visibilitychange', 'pageshow']) {
    app.events[event]()
    app.flush()
  }
  assert.equal(app.requests.length, 7)
})

test('background tabs pause and a late response cannot update a different account', () => {
  const app = fixture()
  app.document.hidden = true
  app.events.poll()
  app.invalidate(true)
  app.flush()
  assert.equal(app.requests.length, 0)
  app.document.hidden = false
  app.events.visibilitychange()
  app.flush()
  app.user.user_id = 9
  app.requests[0]({ error: false, ids: [1], total: 1 })
  app.events.focus()
  app.flush()
  assert.equal(app.requests.length, 1)
  assert.deepEqual(app.changes, [])
})
