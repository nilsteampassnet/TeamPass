/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const page = fs.readFileSync(path.join(__dirname, '../../app/pages/items.js.php'), 'utf8').replace(/\r\n/g, '\n')
function section(start, finish) {
  const first = page.indexOf(start)
  const last = page.indexOf(finish, first)
  assert.ok(first >= 0 && last > first)
  return page.slice(first, last).replace(/<\?php[\s\S]*?\?>/g, 'translation')
}

const source = [
  section("    $('#teampass_items_list').on('pointerdown'", "    $(document)\n        .on('click', '.list-item-clicktoshow'"),
  section('    function finishingItemsFind(', '    function internalRefreshVisibleFolders('),
  section('    function beginItemListRequest(', '    function sList('),
  section('    function proceed_list_update(', '    function PrepareCopyToClipboard('),
].join('\n')

function harness() {
  const requests = []
  const rows = []
  const errors = []
  const completed = []
  const timers = []
  const events = new Map()
  const stored = {teampassApplication: {}, teampassItem: {}, teampassUser: {}}
  const node = {
    addClass() { return this }, removeClass() { return this }, toggleClass() { return this },
    text() { return this }, html() { return this }, remove() { return this }, tooltip() {},
    trigger() {}, val() {},
    on(name, selector, handler) { events.set(name, handler || selector) },
  }
  const $ = () => node
  const request = (url, args, respond) => {
    const pending = {
      args, respond, aborted: false,
      fail(reject) { this.reject = reject; return this },
      abort() { this.aborted = true; this.reject() },
    }
    requests.push(pending)
    return pending
  }
  $.post = request
  $.get = request
  $.parseJSON = JSON.parse
  const context = vm.createContext({
    $, document: {}, window: {}, debugJavascript: false, screenHeight: 950,
    itemListRequest: null, itemListPress: null, startedItemsListQuery: false,
    decodeQueryReturn: value => value,
    prepareExchangedData: value => JSON.parse(value),
    tpFolderProgress: {start() {}, update() {}, done() {}},
    tpRenewal: {beginFolder: () => () => {}},
    toastr: {remove() {}, info() {}, error: message => errors.push(message)},
    itemDetailsServerError: 'Server error',
    store: {get: key => stored[key], update: (key, write) => write(stored[key])},
    syncPassphraseOptionsWithComplexity() {}, syncRandomOptionsWithComplexity() {},
    sList: items => rows.push(...items),
    updateFolderTreeCounter() {}, refreshFoldersInfo: folderId => completed.push(folderId),
    prepareFolderDragNDrop() {}, PrepareCopyToClipboard() {}, htmlEncode: value => value,
    setTimeout: run => timers.push(run),
  })
  vm.runInContext(source, context)
  return {
    expire: () => { context.window.tpWsSessionExpired = true },
    select: id => context.ListerItems(id, '', 0),
    refresh: (...args) => context.refreshVisibleItems(...args),
    search: term => context.finishingItemsFind('search_for_items', false, term, 0, 0, context.beginItemListRequest()),
    press: id => events.get('pointerdown')({originalEvent: {pointerId: id, isPrimary: true, button: 0}}),
    release: (id, type = 'pointerup') => events.get('pointerup pointercancel blur')({type, originalEvent: {pointerId: id}}),
    flushTimers: () => { for (const run of timers.splice(0)) run() },
    requests, rows, errors, completed,
  }
}

function batch(item, next = null) {
  return {
    html_json: [item],
    list_to_be_continued: next !== null,
    next_start: next,
    access_level: 70,
  }
}

test('a disconnected socket cannot blank or truncate a refresh already started over HTTP', async () => {
  const ui = harness()
  ui.select(10)
  ui.requests[0].respond(batch('initial'))
  let connected = true
  await ui.refresh(() => connected, 10)
  connected = false
  await ui.requests[1].respond(batch('first', 18))
  await ui.requests[2].respond(batch('second'))
  assert.deepEqual(ui.rows, ['initial', 'first', 'second'])
  assert.deepEqual(ui.completed, [10, 10])
  await ui.refresh(() => connected, 10)
  assert.equal(ui.requests.length, 3)
})

test('an expired session discards the pending response and stops pagination', async () => {
  const ui = harness()
  ui.select(10)
  ui.requests[0].respond(batch('initial'))
  await ui.refresh(() => true, 10)
  ui.expire()
  await ui.requests[1].respond(batch('obsolete', 18))
  assert.equal(ui.requests.length, 2)
  assert.deepEqual(ui.rows, ['initial'])
})

test('a refresh cannot replace a search or target another folder', async () => {
  const ui = harness()
  ui.select(10)
  ui.requests[0].respond(batch('initial'))
  await ui.refresh(() => true, 11)
  assert.equal(ui.requests.length, 1)
  await ui.refresh(() => true, 10)
  ui.requests[1].respond(batch('fresh'))
  await ui.refresh(() => true, 10)
  ui.search('R&D')
  ui.requests[2].respond(batch('obsolete'))
  await ui.refresh(() => true, 10)
  assert.equal(ui.requests.length, 4)
  assert.deepEqual(ui.rows, ['initial', 'fresh'])
})

test('switching folders aborts the old batch and ignores its late success and failure', () => {
  const ui = harness()
  ui.select(10)
  ui.requests[0].respond(batch('A1', 18))
  const old = ui.requests[1]
  assert.equal(old.args.data.id, 10)
  assert.equal(old.args.data.start, 18)
  ui.select(20)
  assert.equal(old.aborted, true)
  old.respond(batch('A2', 36))
  old.reject()
  assert.equal(ui.requests.length, 3)
  assert.equal(ui.requests[2].args.data.id, 20)
  assert.equal(ui.requests[2].args.data.start, 0)
  ui.requests[2].respond(batch('B1'))
  assert.deepEqual(ui.rows, ['A1', 'B1'])
  assert.deepEqual(ui.completed, [20])
  assert.deepEqual(ui.errors, [])
})

test('a search replaces the folder load and a folder click replaces the search', () => {
  const ui = harness()
  ui.select(10)
  ui.search("R&D O'Brien")
  assert.equal(ui.requests[0].aborted, true)
  ui.requests[0].respond(batch('Folder 10', 18))
  ui.requests[1].respond({html_json: ['Search 1'], start: 10, total: 20, totalItems: 1})
  const more = ui.requests[2]
  assert.equal(more.args.search, "R&D O'Brien")
  assert.equal(more.args.totalItems, 1)
  ui.select(20)
  assert.equal(more.aborted, true)
  more.respond({html_json: ['Search 2'], start: -1})
  ui.requests[3].respond(batch('Folder 20'))
  assert.deepEqual(ui.rows, ['Search 1', 'Folder 20'])
  assert.deepEqual(ui.errors, [])
})

test('a failed batch releases the selection so the same folder can start again', () => {
  const ui = harness()
  ui.select(10)
  ui.requests[0].reject()
  ui.select(10)
  ui.requests[1].respond(batch('Retry'))
  assert.deepEqual(ui.rows, ['Retry'])
  assert.deepEqual(ui.errors, ['Server error'])
})

test('a batch cannot move a clicked row until the pointer gesture and click have finished', async () => {
  for (const release of ['pointerup', 'pointercancel', 'blur']) {
    const ui = harness()
    ui.select(10)
    ui.requests[0].respond(batch('Zebra', 18))
    ui.press(1)
    const pending = ui.requests[1].respond(batch('Alpha'))
    ui.release(2)
    ui.flushTimers()
    assert.deepEqual(ui.rows, ['Zebra'])
    ui.release(1, release)
    assert.deepEqual(ui.rows, ['Zebra'])
    ui.flushTimers()
    await pending
    assert.deepEqual(ui.rows, ['Zebra', 'Alpha'])
  }
})

test('a deferred batch is ignored if the user switches folders before letting go', async () => {
  const ui = harness()
  ui.select(10)
  ui.press(1)
  const old = ui.requests[0].respond(batch('Old folder', 18))
  ui.select(20)
  const current = ui.requests[1].respond(batch('New folder'))
  ui.release(1)
  ui.flushTimers()
  await Promise.all([old, current])
  assert.deepEqual(ui.rows, ['New folder'])
  assert.equal(ui.requests.length, 2)
})

test('real-time notifications during pagination produce one refresh after the last batch', async () => {
  const ui = harness()
  ui.select(10)
  await ui.requests[0].respond(batch('A1', 18))
  const refreshes = [ui.refresh(), ui.refresh(), ui.refresh()]

  assert.equal(ui.requests.length, 2)
  assert.equal(ui.requests[1].aborted, false)
  assert.deepEqual(ui.rows, ['A1'])

  await ui.requests[1].respond(batch('A2'))
  await Promise.all(refreshes)
  assert.deepEqual(ui.completed, [10])
  assert.deepEqual(ui.rows, ['A1', 'A2'])
  assert.equal(ui.requests.length, 3)
  assert.equal(ui.requests[2].args.data.start, 0)
  assert.equal(ui.requests[2].args.data.id, 10)
})

test('real-time refresh waits for a pending item click even when pagination has finished', async () => {
  const ui = harness()
  ui.select(10)
  await ui.requests[0].respond(batch('A1'))
  ui.press(1)
  const refresh = ui.refresh()
  await Promise.resolve()
  assert.equal(ui.requests.length, 1)

  ui.release(1)
  assert.equal(ui.requests.length, 1)
  ui.flushTimers()
  await refresh
  assert.equal(ui.requests.length, 2)
})

test('a queued real-time refresh cannot supersede a folder or search selected by the user', async () => {
  for (const [view, navigate] of [
    ['folder', ui => ui.select(20)],
    ['search', ui => ui.search('new search')],
  ]) {
    const ui = harness()
    ui.select(10)
    const refresh = ui.refresh()
    navigate(ui)
    await refresh
    if (view === 'search') await ui.refresh()
    assert.equal(ui.requests.length, 2)
  }
})

test('a failed last batch still lets a queued real-time refresh retry the folder', async () => {
  const ui = harness()
  ui.select(10)
  const refresh = ui.refresh()
  ui.requests[0].reject()
  await refresh
  assert.deepEqual(ui.errors, ['Server error'])
  assert.equal(ui.requests.length, 2)
  assert.equal(ui.requests[1].args.data.start, 0)
  assert.equal(ui.requests[1].args.data.id, 10)
})
