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

test('the rows of a report are narrowed, sorted and written as they are read', async () => {
  const { csvOf, facetsOf, narrow, sorted } = await load()
  const rows = [{ name: 'Zoé', days_overdue: 9, date: '2026-12-02 10:00:00' }, { name: 'ada', days_overdue: 10, date: '2026-12-01 10:00:00' }, { name: 'Bob', days_overdue: 9, date: '2025-12-03 10:00:00' }]
  const cell = (column, row) => String(row[column])
  assert.deepEqual(facetsOf(['name', 'none'], rows.map(row => ({ ...row, none: 'x' })), cell), [{ id: 'name', values: ['ada', 'Bob', 'Zoé'] }])
  assert.deepEqual(narrow(rows, ['name', 'days_overdue'], 'zoe 9', {}, cell), [rows[0]])
  assert.deepEqual(narrow(rows, ['name'], '', { days_overdue: '9', name: undefined }, cell), [rows[0], rows[2]])
  const order = (by, down) => sorted(rows, { by, down }, cell).map(({ name }) => name[0])
  assert.deepEqual([order('', true), order('name', false), order('days_overdue', true), order('date', false)], [['Z', 'a', 'B'], ['a', 'B', 'Z'], ['a', 'Z', 'B'], ['B', 'a', 'Z']])
  assert.equal(csvOf([['a', 'b'], ['=1+1', 'x "y", z']]), 'a,b\r\n\'=1+1,"x ""y"", z"\r\n')
})

test('events are told by day, folders with the ones they stand in', async () => {
  const { byDay, eventsOf, folderItems } = await load()
  assert.deepEqual(byDay([{ id: 1, day: 'b' }, { id: 2, day: 'b' }, { id: 3, day: 'a' }]).map(({ day, lines }) => [day, lines.length]), [['b', 2], ['a', 1]])
  assert.deepEqual([eventsOf({ seen: 2, admin: 1 }, ''), eventsOf({ seen: 2, admin: 1 }, 'admin')], [3, 1])
  const tree = [['A', 0], ['B', 1], ['C', 2], ['D', 1], ['E', 0]].map(([name, depth], id) => ({ id, name, depth }))
  assert.deepEqual(folderItems(tree).map(({ description }) => description), [undefined, 'A', 'A / B', 'A', undefined])
})
