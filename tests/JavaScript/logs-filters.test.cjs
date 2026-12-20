/*
 * This file is part of TeamPass.
 * Copyright (C) 2009-2026 TeamPass.net
 * Licensed under the GNU General Public License v3.0 or later.
 * See LICENSE.md for details.
 */

const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')

test('the deferred log filter focus follows the open picker and ignores a closed one', () => {
  const script = readFileSync(join(__dirname, '../../app/pages/utilities.logs.js.php'), 'utf8')
  const start = script.indexOf('const facetSelect2 =')
  const end = script.indexOf("facetSelect2('#logs-user'", start)
  assert.ok(start >= 0 && end > start)
  const events = {}
  const timers = []
  let open = false
  let focused = 0
  const picker = {
    select2() { return this },
    on(name, callback) { events[name] = callback },
    next() { return { hasClass: () => open } }
  }
  const context = {
    $: () => picker,
    logsDataUrl: '',
    window: { setTimeout: fn => timers.push(fn) },
    document: { querySelector: () => ({ focus() { focused++ } }) }
  }
  vm.runInNewContext(script.slice(start, end) + "\nfacetSelect2('#logs-user', 'user_options', 'User')", context)
  events['select2:open'].call(picker)
  assert.equal(focused, 0)
  open = true
  timers.shift()()
  assert.equal(focused, 1)

  events['select2:open'].call(picker)
  open = false
  timers.shift()()
  assert.equal(focused, 1)
})
