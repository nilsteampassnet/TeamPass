/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const page = fs.readFileSync(path.join(__dirname, '../../app/pages/items.js.php'), 'utf8')
function section(start, finish) {
  const first = page.indexOf(start)
  const last = page.indexOf(finish, first)
  assert.ok(first >= 0 && last > first)
  return page.slice(first, last).replace(/<\?php[\s\S]*?\?>/g, 'translation')
}

const source = [
  section('    function finishingItemsFind(', '    function internalRefreshVisibleFolders('),
  section('    function beginItemListRequest(', '    function sList('),
  section('    function proceed_list_update(', '    function PrepareCopyToClipboard('),
].join('\n')

function harness() {
  const requests = []
  const rows = []
  const errors = []
  const completed = []
  const stored = {teampassApplication: {}, teampassItem: {}, teampassUser: {}}
  const node = {
    addClass() { return this }, removeClass() { return this }, toggleClass() { return this },
    text() { return this }, html() { return this }, remove() { return this }, tooltip() {},
    trigger() {}, val() {},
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
    $, document: {}, debugJavascript: false, screenHeight: 950,
    itemListRequest: null, startedItemsListQuery: false,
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
  })
  vm.runInContext(source, context)
  return {
    select: id => context.ListerItems(id, '', 0),
    search: term => context.finishingItemsFind('search_for_items', false, term, 0, 0, context.beginItemListRequest()),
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
