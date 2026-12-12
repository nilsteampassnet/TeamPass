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

  return { client: new window.TeamPassWebSocket(options), sockets, timeouts, intervals, logs }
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
