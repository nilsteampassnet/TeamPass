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

const source = readFileSync(join(__dirname, '../../app/pages/fields.js.php'), 'utf8')
const count = runInNewContext('(' + source.match(/function countAdditionalFolders\([\s\S]*?\n    }/)[0] + ')')

test('preview counts additional folders once across roots, leaves and deselections', () => {
  const tree = { 1: [2, 3], 2: [4], 4: [5], 6: [7] }
  assert.equal(count(tree, [], []), 0)
  assert.equal(count(tree, ['5'], []), 0)
  assert.equal(count(tree, ['1', '2', '6'], []), 4)
  assert.equal(count(tree, ['1', '6'], [1, 2, 4]), 3)
})

test('preview is iterative and tolerates a repeated branch', () => {
  const tree = {}
  for (let id = 1; id <= 5000; id++) tree[id] = [id + 1]
  tree[5001] = [1]
  assert.equal(count(tree, ['1', '3000'], []), 4999)
})
