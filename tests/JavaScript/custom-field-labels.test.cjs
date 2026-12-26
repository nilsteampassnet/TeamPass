/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { test } = require('node:test')
const vm = require('node:vm')

const page = readFileSync(require.resolve('../../app/pages/fields.js.php'), 'utf8')
const helpers = readFileSync(require.resolve('../../public/assets/js/functions.js'), 'utf8').replace(/\r\n/g, '\n')

function section (source, start, end) {
  const first = source.indexOf(start)
  const last = source.indexOf(end, first + start.length)
  assert.ok(first >= 0 && last > first, start)
  return source.slice(first, last).replace(/<\?php.*?\?>/g, 'translation')
}

test('saving a definition protects literal entities without treating the label as markup', () => {
  const context = vm.createContext({
    fieldsSessionKey: 'key',
    prepareExchangedData (payload, mode, key, file, action, purify) {
      assert.equal(mode, 'encode')
      assert.equal(purify, false)
      return JSON.parse(payload)
    }
  })
  vm.runInContext(section(page, 'function encodeFieldDefinition(', '\n    }') + '\n}', context)
  const data = { label: 'Équipe R&D <site> &lt;texte&gt;', regex: 'A&B', roles: ['7'] }
  assert.deepEqual(context.encodeFieldDefinition(data), { ...data, label: 'Équipe R&amp;D <site> &amp;lt;texte&amp;gt;' })
})

test('the admin table, badges and ordering options escape plain labels exactly once', () => {
  const title = 'Clé d\'O\'Brien "R&D" <site> &lt;'
  const escaped = 'Clé d&#39;O&#39;Brien &quot;R&amp;D&quot; &lt;site&gt; &amp;lt;'
  const rows = [
    { id: 1, title, category: true, folders: [{ id: '2', title }] },
    { id: 3, title, category: false, regex: 'a"b', roles: [{ id: '7', title }] }
  ]
  const output = {}
  const $ = target => ({
    each: fn => target.forEach((value, i) => fn(i, value)),
    addClass () {}, removeClass () {}, tooltip () {},
    find () { return this }, remove () { return this }, end () { return this },
    html (markup) { output[target] = markup },
    append (markup) { output[target] = markup }
  })
  $.post = (url, data, callback) => callback({ error: false, array: rows })
  const context = vm.createContext({
    $, fieldsSessionKey: 'key', toastr: { remove () {}, info () {}, success () {} },
    purifyServerData: value => value,
    prepareExchangedData (payload, mode, key, file, action, purify) {
      assert.equal(mode, 'decode')
      assert.equal(purify, false)
      return payload
    }
  })
  vm.runInContext(section(helpers, 'const HTML_ESCAPES =', '\n}\n') + '\n}', context)
  vm.runInContext(section(page, 'function loadFieldsList()', '</script>'), context)
  context.loadFieldsList()
  assert.equal(output['#table-fields > tbody'].split(escaped).length - 1, 4)
  assert.ok(output['#table-fields > tbody'].includes('data-regex="a&quot;b"'))
  assert.ok(output['#form-category-list'].includes(escaped + '</option>'))
})
