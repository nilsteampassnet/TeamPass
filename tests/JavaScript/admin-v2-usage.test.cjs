const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the page that tells what the vault is used for (frontend/src/admin/usage.js).
const load = name => import(pathToFileURL(join(__dirname, `../../frontend/src/admin/${name}.js`)).href)
const TODAY = '2026-12-27'

test('the period before has the same length, or nothing is compared', async () => {
  const { beforeOf } = await load('usage')
  assert.equal(beforeOf({ from: '2026-12-21', to: TODAY }, TODAY, '2022-02-17'), '2026-12-14')
  assert.equal(beforeOf({ from: '2026-12-21', to: TODAY }, TODAY, '2026-12-15'), '')
})

test('a change is a percentage, unless there was nothing before', async () => {
  const { changeOf, shareOf, totalOf } = await load('usage')
  assert.equal(changeOf(150, 100), 50)
  assert.equal(changeOf(0, 8), -100)
  assert.equal(changeOf(5, 0), null)
  assert.equal(shareOf(0, 0), 0)
  assert.equal(shareOf(1, 3), 33)
  assert.equal(totalOf([{ open: 2 }, { open: 3 }], 'open'), 5)
})

test('the file holds the bars chosen, then the ranks', async () => {
  const { linesOf } = await load('usage')
  const zero = { open: 0, copy: 0, show: 0, make: 0 }
  const usage = { bars: [{ ...zero, open: 4 }, { ...zero, copy: 2 }], who: [{ name: 'Support', more: '9 people', n: 4 }], items: [{ name: 'Router', more: 'Network', n: 3 }] }
  const drawn = [{ from: '2026-12-26', to: '2026-12-26' }, { from: TODAY, to: TODAY }]
  const names = { kinds: { open: 'Opened', copy: 'Copied', show: 'Displayed', make: 'Created' }, period: 'Period', who: 'Roles', items: 'Items' }
  assert.equal(linesOf(usage, drawn, { from: '', to: '' }, 'open', names).length, 10)
  const lines = linesOf(usage, drawn, drawn[1], 'open', names)
  assert.deepEqual(lines[1], ['Period', TODAY, TODAY, 'Copied', 2])
  assert.deepEqual(lines.slice(4), [['Roles', 'Support', '9 people', 'Opened', 4], ['Items', 'Router', 'Network', 'Opened', 3]])
})

test('the former page of the statistics opens the new one', async () => {
  const { FORMER, PAGES, REPLACED } = await load('pages')
  assert.equal(REPLACED.statistics, 'usage')
  assert.equal(REPLACED['utilities.database'], 'health')
  assert.equal(PAGES.usage.topic, 'proof')
  assert.equal(Object.values(FORMER).flat().includes('statistics'), false)
})
