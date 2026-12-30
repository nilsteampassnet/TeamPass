const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the pages that hold the server (frontend/src/admin/server.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/admin/server.js')).href)
const plan = (id, every, at) => ({ id, every, at, day: 1 })

test('a task moves by half hours, and stays in the day', async () => {
  const { nextTime, timeAt } = await load()
  assert.deepEqual([0, 0.5, 0.0834, 1, -1].map(timeAt), ['00:00', '12:00', '02:00', '23:30', '00:00'])
  assert.deepEqual([nextTime('02:00', 1), nextTime('02:10', 1), nextTime('02:10', -1), nextTime('00:00', -1), nextTime('23:30', 1)], ['02:30', '02:30', '02:00', '00:00', '23:30'])
})

test('two tasks clash when they can start the same day, almost together', async () => {
  const { isClashing } = await load()
  const clash = (one, other) => isClashing(one, [one, other])
  assert.equal(clash(plan('a', 'daily', '02:00'), plan('b', 'sunday', '02:30')), true)
  assert.equal(clash(plan('a', 'daily', '02:00'), plan('b', 'daily', '02:45')), false)
  assert.equal(clash(plan('a', 'monday', '02:00'), plan('b', 'sunday', '02:00')), false)
  assert.equal(clash(plan('a', 'monthly', '02:00'), plan('b', 'sunday', '02:00')), true)
  assert.equal(clash(plan('a', 'daily', '02:00'), plan('b', 'hourly', '02:00')), false)
  assert.equal(clash(plan('a', 'daily', '02:00'), plan('b', 'off', '02:00')), false)
})

test('spreading only moves the tasks that clash, and leaves none', async () => {
  const { isClashing, spread } = await load()
  const plans = [plan('a', 'daily', '02:00'), plan('b', 'daily', '02:00'), plan('c', 'sunday', '02:15'), plan('d', 'daily', '09:00'), plan('e', 'off', '02:00')]
  const moved = spread(plans)
  assert.deepEqual(moved, { b: '03:00', c: '04:00' })
  const after = plans.map(entry => ({ ...entry, at: moved[entry.id] ?? entry.at }))
  assert.equal(after.some(entry => isClashing(entry, after)), false)
  assert.deepEqual(spread(after), {})
})

test('only the fields of the chosen way are shown', async () => {
  const { mailFields } = await load()
  const fields = ['', 'smtp', 'mode', 'password', 'microsoft', 'google'].map(use => ({ id: use, for: use }))
  const shown = (transport, mode) => mailFields(fields, transport, mode).map(({ id }) => id).join()
  assert.equal(shown('smtp', 'none'), ',smtp,mode')
  assert.equal(shown('smtp', 'password'), ',smtp,mode,password')
  assert.equal(shown('smtp', 'microsoft_oauth'), ',mode,microsoft')
  assert.equal(shown('microsoft_graph', 'password'), ',microsoft')
  assert.equal(shown('gmail_api', 'none'), ',google')
})

test('a secret is only sent when it is typed', async () => {
  const { mailProfile } = await load()
  const fields = [{ id: 'from', kind: 'text', value: 'a' }, { id: 'pwd', kind: 'secret', value: '' }]
  assert.deepEqual(mailProfile(fields, {}), { from: 'a', secret_actions: {} })
  assert.deepEqual(mailProfile(fields, { from: '', pwd: 'x' }), { from: '', pwd: 'x', secret_actions: { pwd: 'replace' } })
})

test('a text is written in lines, and goes back as it was', async () => {
  const { missingTokens, toLines, toStored } = await load()
  assert.equal(toLines('Hello,<br><br />Bye'), 'Hello,\n\nBye')
  assert.equal(toLines('<p>Hello</p><ul><li>One</li></ul>'), '<p>Hello</p>\n<ul>\n<li>One</li>\n</ul>')
  for (const text of ['Hello,<br /><br />Bye', '<p>A</p><ul><li>B</li></ul><p>C</p>', '<p>A</p><br />B', '']) assert.equal(toStored(toLines(text)), text)
  assert.deepEqual(missingTokens('Hello #login#', ['#login#', '#password#']), ['#password#'])
})

const labels = {
  emails_templates_english_source: 'English',
  emails_templates_shipped_source: 'Shipped',
  emails_templates_inherited_subject: 'Subject',
  emails_templates_inherited_body: 'Body',
  emails_templates_inherited_from_english: 'Both'
}

test('removing a local email can reveal English for just one field', async () => {
  const { templateReset } = await load()
  const subject = { customized: true, english_after_reset: false }
  const body = { customized: true, english_after_reset: true }
  const text = { fields: { subject, body }, shared_subject_with: ['Other email'] }
  assert.deepEqual(templateReset(text, labels), { notice: '', subject: 'Shipped', body: 'English', shared: ['Other email'] })
  subject.customized = false
  body.customized = false
  assert.deepEqual(templateReset(text, labels), { notice: 'Body', subject: 'Shipped', body: 'English', shared: [] })
  subject.english_after_reset = true
  assert.equal(templateReset(text, labels).notice, 'Both')
  body.customized = true
  assert.equal(templateReset(text, labels).notice, 'Subject')
})

test('an email fragment has only a body and inherits nothing when customizations are off', async () => {
  const { templateReset } = await load()
  const body = { customized: false, english_after_reset: true }
  const text = { fields: { body }, shared_subject_with: [] }
  assert.deepEqual(templateReset(text, labels), { notice: 'Body', subject: null, body: 'English', shared: [] })
  body.english_after_reset = false
  assert.deepEqual(templateReset(text, labels), { notice: '', subject: null, body: 'Shipped', shared: [] })
})

test('the last night that has a backup, and sizes in words', async () => {
  const { lastBackup, sizeOf } = await load()
  assert.deepEqual([lastBackup([{ file: null }, { file: {} }, { file: null }]), lastBackup([{ file: null }])], [1, -1])
  assert.deepEqual([sizeOf(0), sizeOf(2048), sizeOf(5 * 1024 ** 2)], ['0 B', '2 KB', '5 MB'])
})
