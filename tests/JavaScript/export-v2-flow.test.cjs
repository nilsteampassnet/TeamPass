const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new export page (frontend/src/export/flow.js) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/export/flow.js')).href)
const settle = () => new Promise(resolve => setImmediate(resolve))
const bytes = text => new TextEncoder().encode(text)
const FOLDERS = [
  { id: 1, title: 'Équipe', path: '', depth: 0 }, { id: 2, title: 'Serveurs', path: 'Équipe', depth: 1 },
  { id: 3, title: 'Linux', path: 'Équipe › Serveurs', depth: 2 }, { id: 4, title: 'Achats', path: '', depth: 0 }
]

async function createPage ({ answers = {}, pdf = '%PDF-1.7 content', score = 4, htmlLevel = 0, sessionEnd = 4600 } = {}) {
  const { createExportFlow, createExportState } = await load()
  const page = { sent: [], saved: [], visited: [] }
  const config = {
    sessionKey: 'KEY', serverTime: 1000, sessionEnd, user: { id: 7 }, folders: FOLDERS, fileName: 'export', settings: { html: true, htmlLevel }, texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  const note = ({ type, key, data, ...fields }) => page.sent.push([type, { ...(data ? JSON.parse(data) : {}), ...fields }])
  page.state = createExportState(config)
  page.flow = createExportFlow(page.state, config, {
    post: async (url, fields) => {
      note(fields)
      const answer = answers[fields.type] ?? { error: false }
      return typeof answer === 'string' ? answer : JSON.stringify(answer)
    },
    postForBytes: async (url, fields) => {
      note(fields)
      return bytes(pdf)
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? ''),
    toBytes: value => new Uint8Array(Buffer.from(value, 'base64')),
    randomString: length => 'x'.repeat(length),
    loadMeasure: async () => {},
    measure: () => ({ score }),
    saveFile: (...file) => page.saved.push(file),
    notify: () => {},
    navigate: url => page.visited.push(url),
    now: () => 1000000
  })
  page.types = () => page.sent.map(([type]) => type)
  return page
}

test('folders are found whatever the accents and the case, by their path too', async () => {
  const { findFolders } = await load()
  const found = term => findFolders(FOLDERS, term).map(folder => folder.id)
  assert.deepEqual([found(''), found('equipe'), found('LIN equ'), found('zz')], [[1, 2, 3, 4], [1, 2, 3], [3], []])
})

test('a folder is ticked with everything below it, and only that', async () => {
  const page = await createPage()
  page.flow.toggle(2)
  assert.deepEqual(page.state.selected, [2, 3])
  page.flow.toggle(1)
  assert.deepEqual([...page.state.selected].sort(), [1, 2, 3])
  page.flow.toggle(3)
  assert.deepEqual([...page.state.selected].sort(), [1, 2])
  page.flow.toggle(1)
  assert.deepEqual(page.state.selected, [])
})

test('all and none act on the folders on display', async () => {
  const page = await createPage()
  page.flow.toggle(4)
  page.flow.change({ term: 'serveurs' })
  page.flow.selectAll()
  assert.deepEqual([...page.state.selected].sort(), [2, 3, 4])
  page.flow.selectNone()
  assert.deepEqual(page.state.selected, [4])
})

test('a CSV file is saved with the folders in the order of the tree', async () => {
  const page = await createPage({ answers: { export_to_csv_format: { error: false, csv_content: 'id,label\n1,a' } } })
  page.flow.change({ selected: [4, 1], name: ' mine ' })
  await page.flow.run()
  assert.equal(page.sent[0][1].ids, '[1,4]')
  assert.deepEqual(page.saved, [['id,label\n1,a', 'mine.csv', 'text/csv']])
  assert.deepEqual([page.state.saved, page.state.running], ['mine.csv', false])
})

test('empty folders give a message and no file', async () => {
  const page = await createPage({ pdf: '', answers: {
    export_to_csv_format: { error: false, csv_content: 'id,label\n' }, export_to_xml_format: { error: false, xml_content: Buffer.from('<Root/>').toString('base64') }
  } })
  page.flow.change({ selected: [4], password: 'p' })
  for (const format of ['csv', 'xml', 'pdf']) {
    page.flow.change({ format, password: 'p' })
    await page.flow.run()
    assert.deepEqual([page.state.problem, page.saved.length], ['export_nothing', 0], format)
  }
})

test('nothing is asked without a folder, without a password, or with a weak one', async () => {
  const page = await createPage({ score: 1, htmlLevel: 48 })
  await page.flow.run()
  assert.equal(page.state.problem, 'error_no_selected_folder')
  page.flow.toggle(4)
  page.flow.setFormat('html')
  await page.flow.run()
  assert.equal(page.state.problem, 'password_cannot_be_empty')
  page.flow.change({ password: 'weak' })
  await page.flow.run()
  assert.deepEqual([page.state.problem, page.sent.length], ['complexity_level_not_reached', 0])
  page.flow.setFormat('csv')
  assert.equal(page.state.password, '')
})

test('a PDF file is made folder by folder, and the working table emptied', async () => {
  const page = await createPage()
  page.flow.setFormat('pdf')
  page.flow.change({ selected: [1, 4], password: 'secret' })
  await page.flow.run()
  await settle()
  assert.deepEqual(page.types(), ['export_prepare_data', 'export_prepare_data', 'finalize_export_pdf', 'clean_export_table'])
  assert.deepEqual(new Set(page.sent.map(([, fields]) => fields.export_tag)), new Set(['x'.repeat(20)]))
  assert.deepEqual([page.saved[0][1], page.state.progress, page.state.password], ['export.pdf', 100, ''])
})

test('the working table is emptied when the export fails, at any step', async () => {
  for (const options of [{ answers: { export_prepare_data: { error: true, message: 'refused' } } }, { pdf: JSON.stringify({ error: true, message: 'refused' }) }]) {
    const page = await createPage(options)
    page.flow.setFormat('pdf')
    page.flow.change({ selected: [4], password: 'secret' })
    await page.flow.run()
    await settle()
    assert.equal(page.types().at(-1), 'clean_export_table')
    assert.deepEqual([page.state.problem, page.saved.length, page.state.running], ['refused', 0, false])
  }
})

test('a session about to end is extended during a PDF export', async () => {
  const page = await createPage({ sessionEnd: 1200, answers: { increase_session_time: [{ new_value: 9000 }] } })
  page.flow.setFormat('pdf')
  page.flow.change({ selected: [1, 4], password: 'secret' })
  await page.flow.run()
  assert.equal(page.types().filter(type => type === 'increase_session_time').length, 1)
  assert.equal(page.saved.length, 1)
})
