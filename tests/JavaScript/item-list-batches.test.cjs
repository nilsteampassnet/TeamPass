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
const source = page.slice(page.indexOf('    function insertItemListRows('), page.indexOf('    let healthBadgeRequestGeneration'))
const context = vm.createContext()
vm.runInContext(source, context)

function item(id, label) {
  return {
    id,
    querySelector(selector) {
      assert.equal(selector, '.list-item-row-description')
      return {textContent: label}
    },
  }
}

test('batches preserve displayed label order and keep existing rows attached', () => {
  const first = item(1, 'R&D')
  const last = item(2, 'Zebra')
  const tbody = {
    rows: [first, last],
    insertBefore(row, anchor) {
      assert.ok(!this.rows.includes(row), 'An existing row was moved')
      const position = anchor === null ? this.rows.length : this.rows.indexOf(anchor)
      assert.ok(position >= 0)
      this.rows.splice(position, 0, row)
    },
  }
  const quote = item(3, '"Tools"')
  const apostrophe = item(4, "O'Brien")
  const duplicate = item(5, 'r&d')
  const brackets = item(6, '<Group>')
  const anotherDuplicate = item(7, 'R&D')

  context.insertItemListRows(tbody, [duplicate, brackets, quote, apostrophe, anotherDuplicate])
  assert.deepEqual(tbody.rows, [quote, brackets, apostrophe, first, duplicate, anotherDuplicate, last])

  const after = item(8, 'Zulu')
  context.insertItemListRows(tbody, [after])
  context.insertItemListRows(tbody, [])
  assert.deepEqual(tbody.rows.map(row => row.id), [3, 6, 4, 1, 5, 7, 2, 8])
})
