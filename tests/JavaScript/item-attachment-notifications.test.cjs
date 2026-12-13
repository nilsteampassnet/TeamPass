'use strict'

// This file is part of TeamPass, distributed under the GPL-3.0 license.

const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { test } = require('node:test')
const { runInNewContext } = require('node:vm')

function folderChangeHandler(path) {
  const source = readFileSync(join(__dirname, '../..', path), 'utf8').replace(/\r\n/g, '\n')
  const handler = source.match(/    tpWs\.on\('folder_items_changed', function\(data\) \{[\s\S]*?\n    \}\)/)
  assert.ok(handler, `Missing folder refresh handler in ${path}`)
  return handler[0]
}

test('recovery reloads an open item card only for a changed authorized revision', () => {
  const source = readFileSync(join(__dirname, '../../app/pages/items.js.php'), 'utf8')
  const start = source.indexOf('window.refreshViewedItemAttachments = function')
  const end = source.indexOf('// WebSocket: Expose refresh function', start)
  assert.ok(start >= 0 && end > start)
  const callbacks = []
  const updates = []
  const state = {
    window: { refreshItemDetails: id => updates.push(['reload', id]) },
    itemDetailsState: { itemId: 7, revision: '11' },
    $: { post: (_url, _request, reply) => callbacks.push(reply) },
    decodeQueryReturn: value => value,
    renderItemAttachmentCards: (id, cards) => updates.push(['attachments', id, cards.length]),
    refreshItemViewJumps() {},
    closeItemDetailsCard: () => updates.push(['close'])
  }
  runInNewContext(source.slice(start, end).replace(/<\?php.*?\?>/g, 'fixture-key'), state)
  const refresh = state.window.refreshViewedItemAttachments
  refresh(7, () => true, true)
  callbacks.shift()({ item_revision: '11', attachments: [] })
  refresh(7, () => true, true)
  callbacks.shift()({ item_revision: '12', attachments: [] })
  refresh(7, () => true)
  callbacks.shift()({ item_revision: '12', attachments: [] })
  refresh(7, () => true, true)
  state.itemDetailsState = { itemId: 8, revision: '9' }
  callbacks.shift()({ item_revision: '13' })
  refresh(8, () => true, true)
  callbacks.shift()({ error: true, view_unavailable: true })
  assert.deepEqual(updates, [['attachments', 7, 0], ['reload', 7], ['attachments', 7, 0], ['close']])
})

for (const path of ['app/includes/js/teampass-websocket-init.js', 'public/assets/js/teampass-websocket-init.js']) {
  test(`Attachment events refresh only the viewed attachment cards in ${path}`, () => {
    let receive
    let activeEdit = true
    let scheduled
    const updated = []
    const state = {
      tpWs: { on: (event, handler) => { receive = handler } },
      currentFolderId: 7,
      activeItemView: { itemId: 39, folderId: 7 },
      attachmentRefreshTimer: null,
      attachmentRefreshSequence: 0,
      setTimeout: fn => { scheduled = fn; return 1 },
      clearTimeout: () => { scheduled = undefined },
      $: () => ({ hasClass: () => !activeEdit }),
      window: { refreshViewedItemAttachments: (id, current) => updated.push({ id, current }) }
    }
    function flush() {
      const callback = scheduled
      scheduled = undefined
      callback?.()
    }
    runInNewContext(folderChangeHandler(path), state)

    receive({ folder_id: 8 })
    assert.equal(scheduled, undefined)
    receive({ folder_id: 7 })
    flush()
    assert.deepEqual(updated, [])

    activeEdit = false
    receive({ folder_id: 7 })
    receive({ folder_id: 7 })
    flush()
    assert.deepEqual(updated.map(entry => entry.id), [39])
    assert.equal(updated[0].current(), true)
    state.activeItemView = { itemId: 40, folderId: 7 }
    assert.equal(updated[0].current(), false)
    state.activeItemView = null
    receive({ folder_id: 7 })
    assert.equal(scheduled, undefined)
  })
}
