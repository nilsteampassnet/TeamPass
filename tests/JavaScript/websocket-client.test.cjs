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
const initSource = fs.readFileSync(path.join(__dirname, '../../public/assets/js/teampass-websocket-init.js'), 'utf8')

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

  const pageHandlers = new Map()
  const toasts = []
  const clearedToasts = []
  const pageEvents = []
  const indicator = { style: {} }
  const window = {
    location: { protocol: 'https:', host: 'dev.invalid' },
    navigator: { onLine: true },
    addEventListener: (event, handler) => pageHandlers.set(event, handler),
    TeamPassWebSocketEnabled: true,
    TeamPassWebSocketToken: 'test-page-token',
    TeamPassWsLang: {
      realtime_connection_lost: 'lost', reconnecting: 'reconnecting',
      realtime_connected: 'connected', realtime_disconnected: 'disconnected',
      connection_lost: 'offline', unable_to_reconnect: 'failed',
      connection_auth_failed: 'authentication refused', click_to_reload: 'reload'
    }
  }
  const capture = (...args) => logs.push(args)
  const captureToast = type => (message, title, options) => {
    const toast = { type, message, title, options, on(event, selector, handler) {
      this.click = { event, selector, handler }
    } }
    toasts.push(toast)
    return toast
  }
  const context = vm.createContext({
    window, WebSocket: Socket,
    URL, document: { readyState: 'complete', getElementById: () => indicator },
    jQuery: selector => selector === '<span>' ? { text: value => ({ html: () => value }) } : {
      length: 0, on() {}, trigger: event => pageEvents.push(event)
    },
    toastr: { warning: captureToast('warning'), error: captureToast('error'), clear: toast => clearedToasts.push(toast) },
    debugJavascript: false,
    console: { log: capture, warn: capture, error: capture },
    setTimeout: (callback, delay) => registerTimer(timeouts, callback, delay),
    clearTimeout: id => timeouts.delete(id),
    setInterval: (callback, delay) => registerTimer(intervals, callback, delay),
    clearInterval: id => intervals.delete(id)
  })
  vm.runInContext(source, context)
  context.TeamPassWebSocket = window.TeamPassWebSocket

  function initializePage() {
    vm.runInContext(initSource, context)
    return window.tpWebSocket
  }

  return {
    client: new window.TeamPassWebSocket(options), sockets, timeouts, intervals, logs, runTimeout,
    initializePage, pageHandlers, pageEvents, toasts, clearedToasts, indicator, window
  }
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

test('application refusals have reason-specific delays and share a bounded retry budget', async () => {
  for (const [reason, delay] of Object.entries({ auth_failed: 5000, max_connections: 90000, rate_limited: 60000, auth_unavailable: 0 })) {
    const { client, sockets, timeouts, runTimeout } = fixture({ maxReconnectAttempts: 1 })
    const failures = []
    client.on('reconnect_failed', failure => failures.push(failure.reason))
    const connecting = client.connect()
    sockets[0].open()
    sockets[0].receive({ type: 'error', error_code: reason })
    sockets[0].close(1000)
    await assert.rejects(connecting, new RegExp(reason))
    assert.ok(runTimeout() >= delay)
    assert.deepEqual(failures, [])
    sockets[1].receive({ type: 'error', error_code: reason })
    sockets[1].close(1000)
    assert.deepEqual(failures, [reason])
    assert.equal(timeouts.size, 0)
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

test('brief interruption does not show a toast and BFCache restoration reconnects cleanly', () => {
  const { initializePage, sockets, timeouts, pageHandlers, toasts, indicator } = fixture()
  initializePage()
  sockets[0].open()
  sockets[0].receive({ type: 'connected' })
  assert.equal(indicator.title, 'connected')
  pageHandlers.get('pagehide')({ persisted: true })
  assert.equal(timeouts.size, 0)
  assert.equal(indicator.title, 'disconnected')
  pageHandlers.get('pageshow')({ persisted: true })
  sockets[1].open()
  sockets[1].receive({ type: 'connected' })
  sockets[1].close(1000)
  assert.equal(timeouts.size, 2)
  const retry = [...timeouts.entries()].find(([, timer]) => timer.delay < 5000)
  timeouts.delete(retry[0])
  retry[1].callback()
  sockets[2].open()
  sockets[2].receive({ type: 'connected' })
  assert.deepEqual(toasts, [])
  assert.equal(timeouts.size, 0)
})

test('slow recovery clears its own warning and a terminal refusal replaces it', () => {
  const { initializePage, sockets, timeouts, toasts, clearedToasts, pageHandlers } = fixture()
  const client = initializePage()
  sockets[0].open()
  sockets[0].receive({ type: 'connected' })
  sockets[0].close(1006)
  const notice = [...timeouts.entries()].find(([, timer]) => timer.delay === 5000)
  timeouts.delete(notice[0])
  notice[1].callback()
  assert.equal(toasts[0].type, 'warning')
  client.connect().catch(() => {})
  sockets[1].open()
  sockets[1].receive({ type: 'connected' })
  assert.deepEqual(clearedToasts, [toasts[0]])
  sockets[1].close(1000)
  client.connect().catch(() => {})
  sockets[2].open()
  sockets[2].receive({ type: 'error', error_code: 'auth_failed' })
  sockets[2].close(1000)
  const retry = [...timeouts.entries()].find(([, timer]) => timer.delay > 5000)
  timeouts.delete(retry[0])
  retry[1].callback()
  sockets[3].receive({ type: 'error', error_code: 'auth_failed' })
  sockets[3].close(1000)
  assert.equal(timeouts.size, 0)
  assert.equal(toasts[1].type, 'error')
  assert.match(toasts[1].message, /authentication refused/)
  assert.match(toasts[1].message, /<button /)
  assert.equal(toasts[1].options.onclick, undefined)
  assert.equal(toasts[1].click.selector, 'button.btn-light')
  pageHandlers.get('pagehide')({ persisted: true })
  pageHandlers.get('pageshow')({ persisted: true })
  assert.equal(toasts[2].type, 'error')
  assert.equal(toasts[2].options.preventDuplicates, false)
  assert.equal(sockets.length, 4)
})

test('online renews the retry budget and honors the server connection-limit delay', () => {
  const { initializePage, sockets, timeouts, pageHandlers } = fixture()
  const client = initializePage()
  client.maxReconnectAttempts = 1
  sockets[0].close(1006)
  const first = [...timeouts.entries()].find(([, timer]) => timer.delay < 5000)
  timeouts.delete(first[0])
  first[1].callback()
  sockets[1].close(1006)
  pageHandlers.get('online')()
  sockets[2].receive({ type: 'error', error_code: 'max_connections' })
  sockets[2].close(1000)
  const delayed = [...timeouts.entries()].find(([, timer]) => timer.delay >= 90000)
  assert.ok(delayed)
  pageHandlers.get('online')()
  assert.equal(sockets.length, 3)
  assert.ok(timeouts.has(delayed[0]))
  timeouts.delete(delayed[0])
  delayed[1].callback()
  sockets[3].open()
  sockets[3].receive({ type: 'connected' })
  assert.equal(client.isConnectedNow(), true)
})

test('credential refresh does not fire a second connection lifecycle', async () => {
  const { client, sockets } = fixture()
  let opened = 0
  client.onOpen(() => opened++)
  const connecting = client.connect()
  sockets[0].open()
  sockets[0].receive({ type: 'connected', reconnect_token: 'initial' })
  await connecting
  sockets[0].receive({ type: 'connected', reconnect_token: 'extended' })
  assert.equal(client.token, 'extended')
  assert.equal(opened, 1)
  client.disconnect()
})

test('connection and private invalidations refresh favorites without any folder subscription', () => {
  const { initializePage, sockets, window } = fixture()
  const refreshes = []
  window.tpRefreshFavorites = force => refreshes.push(Boolean(force))
  const client = initializePage()
  sockets[0].open()
  sockets[0].receive({ type: 'connected', user_id: 7 })
  sockets[0].receive({ type: 'event', event: 'user_favorites_changed', data: [] })
  assert.deepEqual(refreshes, [false, true])
  client.disconnect()
})

test('a temporary authorization failure retries only the current folder and KB on the same socket', async () => {
  const { initializePage, sockets, timeouts, window, indicator } = fixture()
  const client = initializePage()
  const socket = sockets[0]
  socket.open()
  socket.receive({ type: 'connected' })
  window.tpWsSubscribeToFolder(7)
  window.tpWsSubscribeToKb()
  const [oldFolder, kb] = socket.sent.slice()
  for (const request of [oldFolder, kb]) {
    socket.receive({ type: 'error', error_code: 'auth_unavailable', request_id: request.request_id })
  }
  await new Promise(resolve => setImmediate(resolve))
  window.tpWsSubscribeToFolder(8)
  const [unsubscribe, currentFolder] = socket.sent.slice(2)
  socket.receive({ type: 'response', request_id: unsubscribe.request_id })
  socket.receive({ type: 'error', error_code: 'auth_unavailable', request_id: currentFolder.request_id })
  await new Promise(resolve => setImmediate(resolve))
  const retryTimers = [...timeouts.entries()].filter(([, timer]) => timer.delay === 1000)
  assert.equal(retryTimers.length, 3)
  for (const [id, timer] of retryTimers) {
    timeouts.delete(id)
    timer.callback()
  }
  await new Promise(resolve => setImmediate(resolve))
  const replays = socket.sent.slice(4)
  assert.deepEqual(replays.map(message => [message.channel, message.data.folder_id]), [
    ['kb', undefined], ['folder', 8]
  ])
  for (const request of replays) socket.receive({ type: 'response', request_id: request.request_id })
  assert.equal(indicator.title, 'connected')
  assert.equal(sockets.length, 1)
  client.disconnect()
})

test('a long authorization outage keeps one bounded retry for the current subscription', async () => {
  const { initializePage, sockets, timeouts, runTimeout, window } = fixture()
  const client = initializePage()
  const socket = sockets[0]
  socket.open()
  socket.receive({ type: 'connected' })
  window.tpWsSubscribeToFolder(7)
  for (let failure = 0; failure < 12; failure++) {
    socket.receive({ type: 'error', error_code: 'auth_unavailable', request_id: socket.sent.at(-1).request_id })
    await new Promise(resolve => setImmediate(resolve))
    assert.equal(runTimeout(), Math.min(30000, 1000 * 2 ** failure))
    await new Promise(resolve => setImmediate(resolve))
  }
  assert.equal(sockets.length, 1)
  assert.equal(socket.sent.length, 13)
  assert.equal(socket.sent.at(-1).data.folder_id, 7)
  socket.receive({ type: 'response', request_id: socket.sent.at(-1).request_id })
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(timeouts.size, 0)
  client.disconnect()
})

test('recovery subscribes once to the folder selected offline and the KB', async () => {
  const { initializePage, sockets, window, pageEvents } = fixture()
  const client = initializePage()
  let listRefreshes = 0
  window.refreshVisibleItems = () => listRefreshes++
  window.refreshItemDetails = () => assert.fail('Recovery must not record a new item view')
  let verifyCard
  window.refreshOpenFolderItem = (folderId, current) => {
    verifyCard = { folderId, current }
  }
  sockets[0].open()
  sockets[0].receive({ type: 'connected' })
  window.tpWsSubscribeToFolder(7)
  window.tpWsSubscribeToKb()
  sockets[0].close(1006)
  window.tpWsSubscribeToFolder(8)
  window.tpWsStartItemView(55, 8)
  window.tpWsStartKbView(9)
  const connection = client.connect()
  const socket = sockets[1]
  socket.open()
  socket.receive({ type: 'connected' })
  await connection

  const subscriptions = socket.sent.slice()
  assert.deepEqual(subscriptions.map(message => [message.channel, message.data.folder_id]), [
    ['folder', 8], ['kb', undefined]
  ])
  assert.deepEqual(pageEvents, ['teampass:realtime:restored'])
  for (const subscription of subscriptions) {
    socket.receive({ type: 'response', request_id: subscription.request_id })
  }
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual(socket.sent.slice(2).map(message => message.action), ['start_item_view', 'start_kb_view'])
  assert.ok(pageEvents.includes('teampass:kb:refresh'))
  assert.equal(listRefreshes, 1)
  assert.equal(verifyCard.folderId, 8)
  assert.equal(verifyCard.current(), true)
  window.tpWsStartKbView(9)
  window.tpWsSubscribeToFolder('8')
  window.tpWsSubscribeToFolder('8')
  assert.equal(socket.sent.length, 5)
  assert.equal(socket.sent[4].action, 'subscribe')
  assert.equal(verifyCard.current(), false)
  client.disconnect()
})

test('a late folder snapshot cannot replace the active selection', async () => {
  const { initializePage, sockets, window } = fixture()
  initializePage()
  const socket = sockets[0]
  socket.open()
  socket.receive({ type: 'connected' })
  window.tpWsSubscribeToFolder(7)
  window.tpWsSubscribeToFolder(8)
  const [stale, , current] = socket.sent
  socket.receive({ type: 'response', request_id: current.request_id, locked_items: [] })
  socket.receive({ type: 'response', request_id: stale.request_id, locked_items: [{ item_id: 66 }] })
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual(Object.keys(window.tpLockedItems), [])
})
