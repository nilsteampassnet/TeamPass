/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { test } = require('node:test')
const vm = require('node:vm')

const source = readFileSync(join(__dirname, '../../public/assets/js/new-badges.js'), 'utf8')

test('badges expire in the open list and stay expired when the table reuses cached markup', () => {
  const displayed = new Set()
  const events = new Map()
  let browserTime = 5000
  let timer
  const context = vm.createContext({
    Date: { now: () => browserTime },
    document: {
      querySelectorAll: () => displayed,
      addEventListener: (event, callback) => events.set(event, callback)
    },
    window: { addEventListener: (event, callback) => events.set(event, callback) },
    clearTimeout: () => { timer = undefined },
    setTimeout: (callback, delay) => { timer = { callback, delay }; return timer }
  })
  vm.runInContext(source, context)
  const badges = context.createNewBadges('Nouveau', 80000)

  const addBadge = expiresAt => {
    const node = { dataset: { newBadgeExpiresAt: String(expiresAt) }, textContent: '',
      remove() { displayed.delete(this) } }
    displayed.add(node)
    return node
  }
  const first = addBadge(81)
  const second = addBadge(85)
  assert.equal(badges.html(81), '<span data-new-badge-expires-at="81"></span>')
  assert.equal(badges.html(null), '')
  badges.refresh()
  assert.equal(first.textContent, 'Nouveau')
  assert.equal(timer.delay, 1000)

  browserTime += 1000
  timer.callback()
  assert.deepEqual([...displayed], [second])
  assert.equal(timer.delay, 4000)
  assert.equal(badges.html(81), '')

  addBadge(81)
  events.get('visibilitychange')()
  assert.deepEqual([...displayed], [second])
  browserTime += 4100
  events.get('pageshow')()
  assert.equal(displayed.size, 0)
  assert.equal(timer, undefined)
})
