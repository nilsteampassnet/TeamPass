const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the pages that hold the evidence (frontend/src/admin/proof.js).
const root = join(__dirname, '../..')
const load = () => import(pathToFileURL(join(root, 'frontend/src/admin/proof.js')).href)
// A text answers with its key and its marks
const texts = new Proxy({}, { get: (_, key) => key.endsWith('_weird') ? undefined : `${String(key).replace('pilot_', '')}(#n#,#all#,#people#,#folders#,#days#)` })
const read = text => text.replace(/#[a-z]+#/g, '').replace(/,+\)/, ')').replace(/\(,+/, '(')

test('each report asks a question the server knows, and its texts exist', async () => {
  const { REPORTS } = await load()
  const server = readFileSync(join(root, 'app/sources/reports.queries.php'), 'utf8')
  const passed = readFileSync(join(root, 'app/core/admin_v2.php'), 'utf8')
  for (const { id, needs, columns } of REPORTS) {
    assert.ok(server.includes(`case 'report_${id}':`), id)
    assert.ok(passed.includes(`'pilot_report_${id}'`), id)
    if (needs) assert.ok(passed.includes(`'pilot_lacks_${needs}'`), needs)
    for (const column of columns) assert.ok(passed.includes(`'pilot_col_${column}'`), column)
  }
})

test('an answer counts what matters, and says what was never measured', async () => {
  const { answerOf } = await load()
  const people = [{ login: 'a', folder_id: 1 }, { login: 'a', folder_id: 2 }, { login: 'b', folder_id: 2 }]
  assert.match(answerOf(texts, 'access_matrix', { rows: people }), /people_many\(2,.*answer_folders_many\(2,/)
  const health = (weak, unassessed) => ({ total_items: 20, rows: [{ issue: 'unassessed', items: unassessed }, { issue: 'weak', items: weak }] })
  assert.match(read(answerOf(texts, 'posture_summary', health(1, 0))), /^answer_weak_one\(1,20\)$/)
  assert.match(answerOf(texts, 'posture_summary', health(0, 4)), /answer_weak_many\(0,20.*answer_unmeasured_many\(4/)
  assert.match(answerOf(texts, 'rotation_overdue', { rows: [{ days_overdue: 3 }, { days_overdue: 0 }] }), /late_one\(1/)
  assert.match(answerOf(texts, 'rotation_evidence', { rows: [] }), /no_leaver/)
  assert.match(answerOf(texts, 'rotation_evidence', { rows: [{ status: 'resolved' }] }), /leavers_many\(0/)
})

test('a cell is read in words', async () => {
  const { cellOf } = await load()
  const cell = (column, row) => cellOf(texts, '', column, row, 'en')
  assert.equal(cell('name', { name: '', login: 'ada' }), 'ada')
  assert.match(cell('access', { access: 'NDNE' }), /right_ndne/)
  assert.match(cell('access', { access: '?' }), /right_none/)
  assert.equal(cell('due_at', { due_at: '2026-12-26' }), 'Dec 26, 2026')
  assert.equal(cell('date', { date: '2026-12-26 23:59:00' }), 'Dec 26, 2026')
  assert.equal(cell('sla_days', { sla_days: 0 }), '–')
  assert.match(cell('as_of', { source: 'scan', as_of: 0 }), /as_of_never/)
})

test('a period holds today', async () => {
  const { periodOf } = await load()
  const { start, end, start_date: from, end_date: to } = periodOf(30, new Date(2026, 11, 26, 15))
  assert.deepEqual([from, to], ['2026-11-27', '2026-12-26'])
  assert.equal(new Date(start * 1000).getHours(), 0)
  assert.ok(end > start)
})

test('days are picked one by one or as a stretch, and freed', async () => {
  const { daysIn, eventsOf, pickDay } = await load()
  const none = { from: '', to: '' }
  const one = pickDay(none, '2026-12-08', true)
  assert.deepEqual(one, { from: '2026-12-08', to: '2026-12-08' })
  assert.deepEqual(pickDay(one, '2026-12-05', true), { from: '2026-12-05', to: '2026-12-08' })
  assert.deepEqual(pickDay(one, '2026-12-10', true), { from: '2026-12-08', to: '2026-12-10' })
  assert.deepEqual(pickDay(one, '2026-12-08', false), none)
  const days = ['2026-12-07', '2026-12-08', '2026-12-09'].map(day => ({ day }))
  assert.equal(daysIn(days, none).length, 3)
  assert.deepEqual(daysIn(days, one), [{ day: '2026-12-08' }])
  assert.deepEqual([eventsOf({ seen: 2, admin: 1 }, ''), eventsOf({ seen: 2, admin: 1 }, 'admin')], [3, 1])
})
