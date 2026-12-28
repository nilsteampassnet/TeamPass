const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the figures that came from the former statistics (frontend/src/admin/seats.js, proof.js).
const load = name => import(pathToFileURL(join(__dirname, `../../frontend/src/admin/${name}.js`)).href)
const texts = new Proxy({}, { get: (_, key) => String(key) })

test('the seats are drawn against the last quota known', async () => {
  const { seatsOf } = await load('seats')
  const point = (date, used, quota) => ({ date, seats_used: used, seats_quota: quota })
  assert.deepEqual(seatsOf([]), { bars: [], quota: null })
  assert.deepEqual(seatsOf([point('2026-12-01', null, 10)]), { bars: [], quota: null })
  const { bars, quota } = seatsOf([point('2026-12-01', 5, 5), point('2026-12-02', null, null), point('2026-12-03', 10, 10)])
  assert.deepEqual(bars.map(({ used }) => used), [5, null, 10])
  assert.equal(bars[2].height, quota)
  assert.equal(bars[1].height, 0)
  assert.ok(quota < 100)
})

test('the strength and the leaks are told in percent, the unknown apart', async () => {
  const { solidityOf } = await load('proof')
  const strength = [{ id: '0', name: 'Weak', n: 1 }, { id: 'unknown', name: '', n: 3 }]
  const leaks = { breached: 0, safe: 0, unknown: 4, stale: 0 }
  const [only, ...others] = solidityOf(texts, { strength, leaks, leaks_checked: false }, 'en')
  assert.deepEqual(others, [])
  assert.deepEqual(only.lines, [{ id: '0', name: 'Weak', n: 1, more: '25 %' }, { id: 0, name: 'pilot_issue_unassessed', n: 3, more: '75 %' }])
  const [, found] = solidityOf(texts, { strength, leaks: { breached: 1, safe: 1, unknown: 2, stale: 2 }, leaks_checked: false }, 'en')
  assert.deepEqual(found.lines.map(({ n }) => n), [1, 1, 2])
  assert.equal(found.note, 'pilot_solid_stale_many pilot_solid_unchecked')
  assert.deepEqual(solidityOf(texts, { strength: [{ id: '0', name: 'Weak', n: 0 }], leaks, leaks_checked: true }), [])
})
