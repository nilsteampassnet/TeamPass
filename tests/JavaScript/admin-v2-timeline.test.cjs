const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the strip that chooses a period and of the searches (frontend/src/admin/timeline.js, search.js).
const root = join(__dirname, '../..')
const load = name => import(pathToFileURL(join(root, `frontend/src/admin/${name}.js`)).href)
const TODAY = '2026-12-27'

test('a period holds today, and everything starts with the first event', async () => {
  const { between, lengthOf, periodOf } = await load('timeline')
  assert.deepEqual(periodOf('30', TODAY, '2022-02-17'), { id: '30', from: '2026-11-28', to: TODAY })
  assert.equal(lengthOf(periodOf('30', TODAY, '')), 30)
  assert.equal(periodOf('1', TODAY, '').from, TODAY)
  assert.equal(periodOf('all', TODAY, '2022-02-17').from, '2022-02-17')
  assert.equal(periodOf('all', TODAY, '2027-01-01').from, TODAY)
  assert.deepEqual(between('2026-12-10', '2026-12-01'), { id: '', from: '2026-12-01', to: '2026-12-10' })
  assert.equal(between('2026-12-10', ''), null)
})

test('the period before keeps its length, the one after stops today', async () => {
  const { slide } = await load('timeline')
  const week = { from: '2026-12-21', to: TODAY }
  assert.deepEqual(slide(week, -1, TODAY), { id: '', from: '2026-12-14', to: '2026-12-20' })
  assert.deepEqual(slide({ from: '2026-12-16', to: '2026-12-22' }, 1, TODAY), { id: '', ...week })
})

test('the bars cover the whole period, without a hole nor a day counted twice', async () => {
  const { barsOf, grainOf, lengthOf, shiftDay } = await load('timeline')
  for (const [from, grain] of [['2026-12-26', 'hour'], ['2026-11-01', 'day'], ['2026-01-01', 'week'], ['2024-02-10', 'month'], ['1970-01-01', 'year']]) {
    const period = { from, to: TODAY }
    const bars = barsOf(period)
    assert.equal(grainOf(period), grain)
    assert.ok(bars.length <= 100, `${bars.length} bars`)
    assert.equal(bars[0].from.slice(0, 10), from)
    assert.equal(bars.at(-1).to.slice(0, 10), TODAY)
    if (grain === 'hour') { assert.equal(bars.length, 48); continue }
    bars.slice(1).forEach((bar, index) => assert.equal(bar.from, shiftDay(bars[index].to, 1)))
    assert.equal(bars.reduce((sum, bar) => sum + lengthOf(bar), 0), lengthOf(period))
  }
  assert.equal(new Date(barsOf({ from: '2026-01-01', to: TODAY })[1].from).getUTCDay(), 1)
  // The server refuses more bars than this
  assert.match(readFileSync(join(root, 'app/sources/pilot_proof_logic.php'), 'utf8'), /PILOT_LOG_BARS = 100;/)
})

test('a moment falls in its bar, whatever the time zone of the browser', async () => {
  const { NONE, barsOf, countIn, isChosen, isIn, stretch } = await load('timeline')
  const day = barsOf({ from: TODAY, to: TODAY })
  assert.equal(countIn(day, ['2026-12-27 23:59', '2026-12-27 00:00', '2026-12-26 23:59', ''])[23].n, 1)
  assert.deepEqual([isIn('2026-12-27 14:59', { from: '2026-12-27T14', to: '2026-12-27T14' }), isIn('2026-12-27 15:00', { from: '2026-12-27T14', to: '2026-12-27T14' })], [true, false])
  assert.deepEqual([isIn('', NONE), isIn('', { from: TODAY, to: TODAY })], [true, false])
  const days = barsOf({ from: '2026-12-01', to: TODAY })
  const span = stretch(days, 5, 2)
  assert.deepEqual(span, { from: '2026-12-03', to: '2026-12-06' })
  assert.equal(days.filter(bar => isChosen(bar, span)).length, 4)
  assert.equal(isChosen(days[0], NONE), false)
})

test('a period is read in words', async () => {
  const { shortOf, tell } = await load('timeline')
  const texts = { pilot_logs_from_to: '#from# > #to#' }
  assert.equal(tell(texts, { from: '2026-12-01', to: '2026-12-31' }, 'en'), 'December 2026')
  assert.equal(tell(texts, { from: '2026-12-01', to: '2026-12-02' }, 'en'), 'Dec 1, 2026 > Dec 2, 2026')
  assert.match(tell(texts, { from: '2026-12-01', to: '2026-12-01' }, 'en'), /^Tue.*2026$/)
  assert.match(tell(texts, { from: '2026-12-01T09', to: '2026-12-01T11' }, 'en'), /09:00 – 12:00$/)
  assert.deepEqual([shortOf({ from: '2026-12-01T09' }, 'hour', 'en'), shortOf({ from: '2026-12-01' }, 'year', 'en')], ['09:00', '2026'])
})

test('the page and the server compare the same way', async () => {
  const { MOST, WAYS } = await load('search')
  const server = readFileSync(join(root, 'app/sources/pilot_search_logic.php'), 'utf8')
  for (const [kind, ways] of Object.entries(WAYS)) assert.ok(server.includes(`'${kind}' => [${ways.map(way => `'${way}'`).join(', ')}]`), kind)
  assert.ok(server.includes(`PILOT_SEARCH_CONDITIONS = ${MOST};`))
})

test('the searches to start from only ask what the server knows', async () => {
  const { BEGINNINGS, SUBJECTS, WAYS, isWhole } = await load('search')
  const server = readFileSync(join(root, 'app/sources/pilot_search_logic.php'), 'utf8')
  const passed = readFileSync(join(root, 'app/core/admin_v2.php'), 'utf8')
  const table = server.slice(server.indexOf('const PILOT_SEARCHES'), server.indexOf('const PILOT_SEARCH_SHOWN'))
  const kinds = Object.fromEntries(Object.keys(SUBJECTS).map(id => [id, Object.fromEntries([...table.slice(table.indexOf(`'${id}' => [`)).split(']')[0].matchAll(/'(\w+)' => '(\w+)'/g)].map(([, field, kind]) => [field, kind]))]))
  for (const { id, subject, conditions, columns = [], sort } of BEGINNINGS) {
    assert.ok(passed.includes(`'pilot_begin_${id}'`), id)
    for (const condition of conditions) assert.ok(WAYS[kinds[subject][condition.field]].includes(condition.way) && isWhole(condition), id)
    for (const field of [...columns, ...(sort ? [sort] : [])]) assert.ok(kinds[subject][field], field)
  }
  for (const id of Object.keys(SUBJECTS)) assert.ok(passed.includes(`'pilot_subject_${id}'`), id)
  for (const way of Object.values(WAYS).flat()) assert.ok(passed.includes(`'pilot_way_to_${way}'`), way)
})

test('a condition keeps what still means something', async () => {
  const { askedOf, changeCondition, searchOf } = await load('search')
  const fields = [{ id: 'label', kind: 'text' }, { id: 'folder', kind: 'text' }, { id: 'due', kind: 'date' }, { id: 'level', kind: 'choice', choices: [{ id: 'a' }] }]
  const text = { field: 'label', way: 'hasnot', value: 'vpn' }
  assert.deepEqual(changeCondition(text, { field: 'folder' }, fields), { ...text, field: 'folder' })
  assert.deepEqual(changeCondition(text, { field: 'due' }, fields), { field: 'due', way: 'last', value: '30' })
  assert.deepEqual(changeCondition(text, { field: 'level' }, fields), { field: 'level', way: 'is', value: 'a' })
  const date = { field: 'due', way: 'older', value: '90' }
  assert.equal(changeCondition(date, { way: 'last' }, fields).value, '90')
  assert.equal(changeCondition(date, { way: 'from' }, fields).value, '')
  const search = searchOf({ subject: 'items', conditions: [text, { ...text, value: ' ' }], sort: 'gone' }, [{ id: 'items', shown: ['label'], fields }])
  assert.equal(search.sort, 'label')
  assert.deepEqual(askedOf(search).conditions, [text])
})
