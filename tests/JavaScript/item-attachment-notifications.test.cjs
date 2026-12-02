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

for (const path of ['app/includes/js/teampass-websocket-init.js', 'public/assets/js/teampass-websocket-init.js']) {
  test(`Attachment events refresh the current view without replacing unsaved edits in ${path}`, () => {
    let receive
    let activeEdit = true
    const updated = []
    runInNewContext(folderChangeHandler(path), {
      tpWs: { on: (event, handler) => { receive = handler } },
      currentFolderId: 7,
      refreshItemsList: () => updated.push('list'),
      store: { get: () => ({ id: '39' }) },
      $: () => ({ hasClass: () => !activeEdit }),
      window: { refreshItemDetails: id => updated.push(id) }
    })

    receive({ folder_id: 8 })
    assert.deepEqual(updated, [])
    receive({ folder_id: 7 })
    assert.deepEqual(updated, ['list'])
    activeEdit = false
    receive({ folder_id: 7 })
    assert.deepEqual(updated, ['list', 'list', 39])
  })
}
