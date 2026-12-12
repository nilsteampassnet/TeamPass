/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/teampass-websocket.js'), 'utf8')

function fixture(options = {}) {
  const sockets = []
  const timeouts = new Map()
  const intervals = new Map()
  const logs = []
  let nextTimer = 0

  class Socket {
    static CONNECTING = 0
    static OPEN = 1
    static CLOSED = 3

    constructor(url) {
      this.url = url
      this.readyState = Socket.CONNECTING
      this.sent = []
      sockets.push(this)
    }

    open() {
      this.readyState = Socket.OPEN
      this.onopen?.()
    }

    close(code = 1000, reason = '') {
      this.readyState = Socket.CLOSED
      this.onclose({ code, reason, wasClean: code !== 1006 })
    }

    receive(message) {
      this.onmessage({ data: JSON.stringify(message) })
    }

    send(data) {
      this.sent.push(JSON.parse(data))
    }
  }

  function registerTimer(timers, callback, delay) {
    const timerId = ++nextTimer
    timers.set(timerId, { callback, delay })
    return timerId
  }

  function runTimeout() {
    assert.equal(timeouts.size, 1)
    const [id, timer] = timeouts.entries().next().value
    timeouts.delete(id)
    timer.callback()
    return timer.delay
  }

  const window = { location: { protocol: 'https:', host: 'dev.invalid' } }
  const capture = (...args) => logs.push(args)
  vm.runInNewContext(source, {
    window, WebSocket: Socket,
    console: { log: capture, warn: capture, error: capture },
    setTimeout: (callback, delay) => registerTimer(timeouts, callback, delay),
    clearTimeout: id => timeouts.delete(id),
    setInterval: (callback, delay) => registerTimer(intervals, callback, delay),
    clearInterval: id => intervals.delete(id)
  })

  return { client: new window.TeamPassWebSocket(options), sockets, timeouts, intervals, logs, runTimeout }
}

test('debug logs omit credentials, raw frames and transport objects', async () => {
  const { client, sockets, logs } = fixture({ debug: true, token: 'test-page-token' })
  const connecting = client.connect()
  const socket = sockets[0]
  assert.ok(socket.url.includes('test-page-token'))
  socket.open()
  socket.receive({ type: 'connected', reconnect_token: 'test-reconnect-token' })
  await connecting
  const pending = client.send({ action: 'example', data: 'test-outbound-data' })
  socket.receive({ type: 'response', request_id: socket.sent[0].request_id })
  await pending
  socket.receive({ type: 'error', message: 'test-server-error' })
  socket.onmessage({ data: 'test-invalid-frame' })
  socket.onerror({ target: socket, details: 'test-transport-error' })
  socket.close(1000, 'test-close-details')

  const output = JSON.stringify(logs)
  assert.match(output, /Invalid JSON received/)
  assert.doesNotMatch(output, /test-(?:page|reconnect|outbound|server|invalid|transport|close)/)
})

test('one connection promise covers transport opening and application authentication', async () => {
  const { client, sockets, timeouts, intervals } = fixture()
  let opened = 0
  client.onOpen(() => { opened++ })
  const connecting = client.connect()
  assert.equal(client.connect(), connecting)
  assert.equal(sockets.length, 1)
  sockets[0].open()
  assert.equal(client.connect(), connecting)
  assert.equal(client.isConnectedNow(), false)
  assert.equal(intervals.size, 0)
  await assert.rejects(client.getStatus(), /Not connected/)
  sockets[0].receive({ type: 'connected', reconnect_token: 'fixture-reconnect' })
  await connecting
  assert.equal(opened, 1)
  assert.equal(client.isConnectedNow(), true)
  assert.equal(intervals.size, 1)
  assert.equal(timeouts.size, 0)
  assert.equal(client.token, 'fixture-reconnect')
})

test('close before authentication rejects the attempt and keeps one retry', async () => {
  const { client, sockets, timeouts, intervals } = fixture()
  const connecting = client.connect()
  sockets[0].onerror({})
  sockets[0].close(1006)
  await assert.rejects(connecting, /before authentication/)
  assert.equal(intervals.size, 0)
  assert.equal(timeouts.size, 1)
})

test('the authentication deadline settles an open transport that never confirms', async () => {
  const { client, sockets, runTimeout } = fixture({ connectionTimeout: 1234 })
  const connecting = client.connect()
  sockets[0].open()
  assert.equal(runTimeout(), 1234)
  await assert.rejects(connecting, /Authentication timed out/)
  assert.equal(sockets[0].readyState, sockets[0].constructor.CLOSED)
  assert.equal(client.isConnectedNow(), false)
  assert.ok(runTimeout() >= 2400)
  assert.equal(sockets.length, 2)
  client.disconnect()
})

test('application refusals stop or delay automatic recovery according to their cause', async () => {
  for (const reason of ['auth_failed', 'max_connections', 'rate_limited']) {
    const { client, sockets, timeouts } = fixture()
    const failures = []
    client.on('reconnect_failed', failure => failures.push(failure.reason))
    const connecting = client.connect()
    sockets[0].open()
    sockets[0].receive({ type: 'error', error_code: reason })
    sockets[0].close(1000)
    await assert.rejects(connecting, new RegExp(reason))
    if (reason === 'rate_limited') {
      assert.equal(timeouts.size, 1)
      assert.ok(timeouts.values().next().value.delay >= 60000)
      assert.deepEqual(failures, [])
    } else {
      assert.deepEqual(failures, [reason])
      assert.equal(timeouts.size, 0)
    }
  }
})

test('transport opens without confirmation consume the bounded retry budget', async () => {
  const { client, sockets, timeouts, runTimeout } = fixture({ maxReconnectAttempts: 2 })
  const failures = []
  client.on('reconnect_failed', failure => failures.push(failure.attempts))
  const connecting = client.connect()
  sockets[0].open()
  sockets[0].close(1000)
  await assert.rejects(connecting, /before authentication/)
  for (let attempt = 1; attempt <= 2; attempt++) {
    runTimeout()
    sockets[attempt].open()
    sockets[attempt].close(1000)
  }
  assert.deepEqual(failures, [2])
  assert.equal(timeouts.size, 0)
  assert.equal(sockets.length, 3)
})

test('intentional close cancels a retry and obsolete socket callbacks cannot affect a new connection', async () => {
  const { client, sockets, timeouts, intervals } = fixture({ token: 'initial' })
  const first = client.connect()
  sockets[0].open()
  sockets[0].receive({ type: 'connected' })
  await first
  sockets[0].close(1006)
  const obsoleteTimer = timeouts.values().next().value.callback
  client.disconnect()
  assert.equal(timeouts.size, 0)

  const second = client.connect()
  sockets[1].open()
  sockets[1].receive({ type: 'connected', reconnect_token: 'current' })
  await second
  const pending = client.getStatus()
  obsoleteTimer()
  sockets[0].receive({ type: 'connected', reconnect_token: 'obsolete' })
  sockets[0].close(1006)
  assert.equal(client.token, 'current')
  assert.equal(client.isConnectedNow(), true)
  assert.equal(intervals.size, 1)
  assert.equal(sockets.length, 2)
  sockets[1].receive({ type: 'response', request_id: sockets[1].sent[0].request_id })
  await pending
  client.disconnect()
  assert.equal(timeouts.size, 0)
  assert.equal(intervals.size, 0)
})
