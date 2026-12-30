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
const editor = script.match(/let draftInheritance[\s\S]*?renderInheritanceFolders\);/)[0]

test('rules follow folder IDs through reordering, additions, removal and reselection', () => {
  const title = 'Équipe R&D — O\'Brien "Paris" <site>'
  const selectedOptions = [7, 42].map(id => ({ value: String(id), textContent: '-\u00a0' + title }))
  let rows
  const document = {
    createDocumentFragment: () => ({ nodes: [], appendChild (row) { this.nodes.push(row) } }),
    getElementById: () => ({ selectedOptions, replaceChildren (list) { rows = list.nodes } })
  }
  const handlers = {}
  const $ = (tag, attrs) => ({
    0: {},
    click (handler) { handlers[tag] = handler },
    on (type, ...args) { handlers[tag] = args.at(-1) },
    prop (key, value) { attrs[key] = value; return this },
    text (value) { attrs.text = value; return this },
    appendTo (control) { control[0][tag] = attrs }
  })
  runInNewContext(editor, { document, $ })
  const render = handlers['#form-category-folders']
  const toggle = (value, checked) => handlers['#category-inheritance'].call({ value, checked })
  const enabled = () => rows.filter(row => row['<input>'].checked).map(row => row['<input>'].value)
  toggle('42', true)
  render()
  assert.deepEqual(enabled(), ['42'])
  assert.equal(rows[0]['<label>'].text, title + ' (#7)')
  assert.equal(rows[1]['<label>'].text, title + ' (#42)')
  selectedOptions.reverse()
  selectedOptions.push({ value: '81', textContent: 'New' })
  render()
  assert.deepEqual(enabled(), ['42'])
  const removed = selectedOptions.shift()
  render()
  assert.deepEqual(enabled(), [])
  assert.equal(rows[0]['<label>'].text, title)
  assert.equal(rows[1]['<label>'].text, 'New')
  selectedOptions.push(removed)
  render()
  assert.deepEqual(enabled(), ['42'])
  toggle('42', false)
  render()
  assert.deepEqual(enabled(), [])
})
