/**
 * TeamPass - a collaborative passwords manager.
 * Copyright 2009-2026 Teampass.net
 * Distributed under the GNU General Public License, version 3.
 * https://www.gnu.org/licenses/gpl-3.0.html
 */

const { test } = require('node:test')
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { runInNewContext } = require('node:vm')

const script = readFileSync(join(__dirname, '../../app/pages/fields.js.php'), 'utf8')
const renderer = script.match(/function renderInheritanceFolders\([\s\S]*?\n    }/)[0]

test('rules follow folder IDs through reordering, additions, removal and a new form', () => {
  const title = 'Équipe R&D — O\'Brien "Paris" <site>'
  const selectedOptions = [7, 42].map(id => ({ value: String(id), textContent: '-\u00a0' + title }))
  let rows
  const document = {
    createDocumentFragment: () => ({ nodes: [], appendChild (row) { this.nodes.push(row) } }),
    getElementById: () => ({ selectedOptions, replaceChildren (list) { rows = list.nodes } })
  }
  const $ = (tag, attrs) => ({
    0: {},
    prop (key, value) { attrs[key] = value; return this },
    text (value) { attrs.text = value; return this },
    appendTo (control) { control[0][tag] = attrs }
  })
  const render = runInNewContext('(' + renderer + ')', { document, $ })
  const enabled = () => rows.filter(row => row['<input>'].checked).map(row => row['<input>'].value)
  render([42])
  assert.deepEqual(enabled(), ['42'])
  assert.equal(rows[0]['<label>'].text, title + ' (#7)')
  assert.equal(rows[1]['<label>'].text, title + ' (#42)')
  selectedOptions.reverse()
  selectedOptions.push({ value: '81', textContent: 'New' })
  render(enabled())
  assert.deepEqual(enabled(), ['42'])
  selectedOptions.shift()
  render(enabled())
  assert.deepEqual(enabled(), [])
  assert.equal(rows[0]['<label>'].text, title)
  assert.equal(rows[1]['<label>'].text, 'New')
  render([])
  assert.deepEqual(enabled(), [])
})
