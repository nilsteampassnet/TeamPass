'use strict'

// This file is part of TeamPass, distributed under the GPL-3.0 license.

const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { test } = require('node:test')
const { runInNewContext } = require('node:vm')

test('a folder refresh checks access and revision without opening unrelated items or replacing drafts', () => {
  const source = readFileSync(join(__dirname, '../../app/pages/items.js.php'), 'utf8')
  const start = source.indexOf('window.refreshOpenFolderItem = function')
  const end = source.indexOf('// WebSocket: Expose refresh function', start)
  assert.ok(start >= 0 && end > start)
  const callbacks = []
  const updates = []
  let editing = false
  let current = true
  let cardOpen = true
  const $ = selector => ({ hasClass: () => selector === '.form-item' ? !editing : !cardOpen })
  $.post = (_url, request, reply) => {
    assert.equal(request.type, 'refreshItemAttachments')
    assert.equal(request.id, 7)
    callbacks.push(reply)
  }
  const state = {
    window: { refreshItemDetails: id => updates.push(['reload', id]) },
    itemDetailsState: null, $, fixture: 'message',
    store: { get: () => ({ edition_revision: '12' }) },
    decodeQueryReturn: value => value,
    renderItemAttachmentCards: (id, cards) => updates.push(['attachments', id, cards.length]),
    refreshItemViewJumps() {},
    toastr: { warning: () => updates.push(['warning']) },
    closeItemDetailsCard: revoked => updates.push(['close', revoked])
  }
  runInNewContext(source.slice(start, end).replace(/<\?php.*?\?>/g, 'fixture'), state)
  const refresh = (folder = 3) => state.window.refreshOpenFolderItem(folder, () => current)
  refresh()
  state.itemDetailsState = { itemId: 7, folderId: 3, revision: '11' }
  refresh(4)
  // Cancelling a pencil edit can leave the last revision in memory.
  cardOpen = false
  refresh()
  assert.equal(callbacks.length, 0)
  editing = true
  refresh()
  editing = false
  callbacks.shift()({ item_revision: '12' })
  assert.deepEqual(updates, [])
  cardOpen = true
  refresh()
  callbacks.shift()({ item_revision: '11', attachments: [{}] })
  refresh()
  callbacks.shift()({ item_revision: '12' })
  refresh()
  editing = true
  callbacks.shift()({ item_revision: '12' })
  refresh()
  callbacks.shift()({ item_revision: '13' })
  refresh()
  callbacks.shift()({ error: true })
  assert.deepEqual(updates, [['attachments', 7, 1], ['reload', 7], ['warning']])
  updates.length = 0
  refresh()
  current = false
  callbacks.shift()({ error: true, view_unavailable: true })
  current = true
  refresh()
  callbacks.shift()({ error: true, view_unavailable: true })
  refresh()
  state.itemDetailsState = null
  callbacks.shift()({ error: true, view_unavailable: true })
  assert.deepEqual(updates, [['close', true], ['warning']])
})

for (const path of ['app/includes/js/teampass-websocket-init.js', 'public/assets/js/teampass-websocket-init.js']) {
  test('folder invalidations are scoped, anonymous and coalesced in ' + path, () => {
    const source = readFileSync(join(__dirname, '../..', path), 'utf8').replace(/\r\n/g, '\n')
    const handler = source.match(/    tpWs\.on\('folder_items_changed', function\(data\) \{[\s\S]*?\n    \}\)/)
    assert.ok(handler)
    let receive
    let scheduled
    let isCurrent
    const calls = []
    const state = {
      tpWs: { on: (event, handler) => { receive = handler } },
      currentFolderId: 7, folderSubscription: {},
      folderRefreshTimer: null, folderRefreshSequence: 0,
      setTimeout: fn => { scheduled = fn; return 1 },
      clearTimeout: () => { scheduled = undefined },
      L: { folder_items_changed: 'Changed' }, escapeHtml: text => text,
      showNotification: (type, title, text) => calls.push(text),
      refreshItemsList: (current, folder) => calls.push(folder),
      window: { refreshOpenFolderItem: (folder, current) => { isCurrent = current } }
    }
    runInNewContext(handler[0], state)
    receive({ folder_id: 8 })
    assert.equal(scheduled, undefined)
    receive({ folder_id: 7 })
    receive({ folder_id: 7, label: 'ignored' })
    scheduled()
    assert.deepEqual(calls, ['Changed', 7])
    assert.equal(isCurrent(), true)
    receive({ folder_id: 7 })
    assert.equal(isCurrent(), false)
    state.folderSubscription = {}
    scheduled()
    assert.deepEqual(calls, ['Changed', 7])
  })
}
