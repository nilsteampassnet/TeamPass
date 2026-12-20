/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict')
const { test } = require('node:test')
const { readFileSync } = require('node:fs')
const vm = require('node:vm')

function loadLogPicker(decodeHtmlEntities) {
  const source = readFileSync(require.resolve('../../app/pages/utilities.logs.js.php'), 'utf8').replace(/\r\n/g, '\n')
  const start = source.indexOf('    const facetSelect2 =')
  const end = source.indexOf("    facetSelect2('#logs-user'", start)
  assert.ok(start >= 0 && end > start)
  let configuration
  const events = {}
  const timers = []
  const picker = {
    open: false,
    focused: 0,
    select2(options) { configuration = options; return this },
    on(name, callback) { events[name] = callback; return this },
    next() { return { hasClass: () => picker.open } }
  }
  const context = vm.createContext({
    $: () => picker,
    logsDataUrl: '/logs',
    decodeHtmlEntities,
    window: { setTimeout: fn => timers.push(fn) },
    document: { querySelector: () => ({ focus() { picker.focused++ } }) }
  })
  vm.runInContext(source.slice(start, end) + '\nfacetSelect2("#test", "folder_options", "Folders")', context)
  return { configuration, picker, events, timers }
}

test('Log facets pass plain displayed text to the default Select2 escaping without changing option identity', () => {
  const decoded = new Map([
    ['R&amp;D O&apos;Brien', "R&D O'Brien"],
    ['&lt;img src=x onerror=alert(1)&gt;', '<img src=x onerror=alert(1)>']
  ])
  const { configuration } = loadLogPicker(value => decoded.get(value))
  const options = Array.from(decoded.keys(), (text, index) => ({ id: index + 7, text }))
  const result = configuration.ajax.processResults({ results: options, pagination: { more: true } }, {})
  assert.deepEqual(Array.from(result.results, option => option.id), [7, 8])
  assert.deepEqual(Array.from(result.results, option => option.text), Array.from(decoded.values()))
  assert.equal(result.pagination.more, true)
  assert.equal(configuration.escapeMarkup, undefined, 'Keep the default text escaping')
  assert.deepEqual(options.map(option => option.text), Array.from(decoded.keys()), 'Do not mutate the transport payload')
})

test('the deferred log filter focus follows the open picker and ignores a closed one', () => {
  const { picker, events, timers } = loadLogPicker()
  events['select2:open'].call(picker)
  assert.equal(picker.focused, 0)
  picker.open = true
  timers.shift()()
  assert.equal(picker.focused, 1)

  events['select2:open'].call(picker)
  picker.open = false
  timers.shift()()
  assert.equal(picker.focused, 1)
})
