const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new import page (frontend/src/import/flow.js) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/import/flow.js')).href)

// The server of the CSV import: `cut` loses the answer of a batch of items, before or after its work
async function createPage ({ items = 25, folders = 0, canCreateFolders = 1, cut = null, answers = {} } = {}) {
  const { createImportFlow, createImportState } = await load()
  const page = { sent: [], uploads: [], notices: [], created: [], batches: 0 }
  const config = { sessionKey: 'KEY', serverTime: 1000, sessionEnd: 4600, user: { id: 7 }, folders: [], texts: new Proxy({}, { get: (target, key) => String(key) }) }
  const server = {
    save_token: () => [{ token: 'TOKEN' }],
    import_tracking_status: ({ operationId }) => operationId
      ? { error: false, tracking: { imported_items: page.created.length, failed_items: 0 } }
      : { error: false, history: [{ operation_id: 5, format: 'csv', status: 'ready', total_items: items, imported_items: page.created.length, failed_items: 0, folders_count: folders, started_at: 900 }] },
    import_file_format_csv: () => ({ error: false, items_number: items, folders_number: folders, userCanManageFolders: canCreateFolders }),
    import_csv_folders: ({ offset, limit, folderIdMap }) => ({ error: false, folderIdMap: { ...folderIdMap, [offset]: 1 }, processedCount: Math.min(limit, items - offset) }),
    import_csv_items: ({ offset, limit, insertedItems }) => {
      const batch = ++page.batches
      if (cut?.batch === batch && cut.when === 'before') throw new Error('network')
      const added = Array.from({ length: Math.min(limit, items - offset) }, (_, index) => offset + index)
      page.created.push(...added)
      if (cut?.batch === batch) throw new Error('network')
      return { error: false, insertedItems: insertedItems + added.length, failedItems: [] }
    },
    import_csv_items_finalization: () => ({ error: false }),
    ...answers
  }
  page.state = createImportState(config)
  page.flow = createImportFlow(page.state, config, {
    post: async (url, { type, key, data, ...fields }) => {
      const sent = { ...(data ? JSON.parse(data) : {}), ...fields }
      page.sent.push([type, sent])
      return JSON.stringify(server[type](sent))
    },
    sendFile: async (file, fields) => {
      page.uploads.push(fields.type_upload)
      return JSON.stringify({ error: false, operation_id: 5 })
    },
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? ''),
    decodeEntities: value => String(value ?? '').replaceAll('&eacute;', 'é'),
    sizeText: String,
    notify: (...notice) => page.notices.push(notice),
    navigate: () => {},
    now: () => 1000000
  })
  page.asked = type => page.sent.filter(([sent]) => sent === type).map(([, fields]) => fields)
  page.prepare = async (name = 'list.csv') => {
    await page.flow.chooseFile({ name, size: 500 })
    page.flow.setFolder(9)
  }
  return page
}
const range = length => Array.from({ length }, (_, index) => index)

test('a file of another type or too big is refused before it is sent', async () => {
  const page = await createPage()
  await page.flow.chooseFile({ name: 'list.exe', size: 5 })
  assert.deepEqual([page.state.problem, page.state.phase], ['import_file_accepted', 'choose'])
  await page.flow.chooseFile({ name: 'list.csv', size: 11 * 1048576 })
  assert.deepEqual([page.state.problem, page.uploads.length], ['import_file_accepted', 0])
  await page.flow.chooseFile({ name: 'LIST.CSV', size: 5 })
  assert.deepEqual([page.state.problem, page.state.phase, page.state.found.items], ['', 'ready', 25])
})

test('a folder must be chosen, and choosing it removes the message', async () => {
  const page = await createPage()
  await page.flow.chooseFile({ name: 'list.csv', size: 5 })
  await page.flow.run()
  assert.deepEqual([page.state.problem, page.created.length], ['please_select_a_folder', 0])
  page.flow.setFolder(9)
  assert.equal(page.state.problem, '')
})

test('every row is given its folder, even with less folders than rows in a batch', async () => {
  const page = await createPage({ items: 230, folders: 7 })
  await page.prepare()
  page.state.options.strategy = 'tasksHandler'
  await page.flow.run()
  assert.deepEqual(page.asked('import_csv_folders').map(({ offset, folderIdMap }) => [offset, Object.keys(folderIdMap).length]), [[0, 0], [100, 1], [200, 2]])
  assert.deepEqual(page.asked('import_csv_items').map(({ offset }) => offset), [0, 100, 200])
  assert.deepEqual([page.created, page.state.phase, page.state.result], [range(230), 'done', { imported: 230, failed: 0, reasons: [] }])
})

test('an account that cannot create folders imports everything in the chosen one', async () => {
  const page = await createPage({ folders: 7, canCreateFolders: 0 })
  await page.prepare()
  await page.flow.run()
  assert.deepEqual([page.asked('import_csv_folders').length, page.state.result.imported], [0, 25])
})

test('an interrupted import goes on without creating an item twice', async () => {
  for (const when of ['before', 'after']) {
    const page = await createPage({ cut: { batch: 2, when } })
    await page.prepare()
    await page.flow.run()
    assert.deepEqual([page.state.phase, page.state.problem], ['stopped', 'server_answer_error'], when)
    await page.flow.resume()
    assert.deepEqual([page.created, page.state.phase, page.state.result.imported], [range(25), 'done', 25], when)
    assert.equal(page.asked('import_csv_items_finalization').length, 1)
  }
})

test('the follow-up is refreshed after a stop, without a second message', async () => {
  const page = await createPage({ cut: { batch: 2, when: 'before' } })
  await page.prepare()
  await page.flow.run()
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual([page.state.history[0].imported, page.notices], [10, []])
})

test('refused folders are listed, and no item is created', async () => {
  const page = await createPage({ folders: 2, answers: {
    import_csv_folders: () => ({ error: true, message: JSON.stringify([{ errorPath: 'Donn&eacute;es', errorMessage: 'too weak' }]) })
  } })
  await page.prepare()
  await page.flow.run()
  assert.deepEqual([page.state.phase, page.state.problem, page.created.length], ['ready', 'import_error_folder_creation', 0])
  assert.deepEqual(page.state.refused, [{ path: 'Données', reason: 'too weak' }])
})

test('a KeePass file creates its folders, then its items by small groups', async () => {
  const items = range(11).map(id => ({ id }))
  const page = await createPage({ answers: {
    import_file_format_keepass: () => ({ error: false, data: { items, folders: [{ id: 'a' }] } }),
    keepass_create_folders: () => ({ error: false, folders: { a: 12 } }),
    keepass_create_items: sent => ({ error: false, items: sent.items, refusedItems: 0, message: '' }),
    keepass_finalize: () => ({ error: false })
  } })
  page.flow.setSource('keepass')
  await page.prepare('base.xml')
  assert.deepEqual([page.uploads, page.asked('import_file_format_csv').length], [['import_items_from_keepass'], 0])
  await page.flow.run()
  const sent = page.asked('keepass_create_items')
  assert.deepEqual(sent.map(batch => batch.items.length), [5, 5, 1])
  assert.deepEqual(sent[0].folders, { a: 12 })
  assert.equal(page.state.result.imported, 11)
})

test('the choices are kept with another source, not with another import', async () => {
  const page = await createPage()
  await page.prepare()
  page.flow.setSource('lastpass')
  assert.deepEqual([page.state.options.folder, page.state.phase, page.state.file], [9, 'choose', null])
  page.flow.reset()
  assert.equal(page.state.options.folder, undefined)
})

test('the follow-up is no longer awaited once it could not be read', async () => {
  let answers = false
  const page = await createPage({ answers: { import_tracking_status: () => answers ? { error: false, history: [] } : { error: true, message: 'No' } } })
  await page.flow.loadHistory()
  assert.deepEqual([page.state.historyReady, page.state.historyFailed], [false, true])
  answers = true
  await page.flow.loadHistory()
  assert.deepEqual([page.state.historyReady, page.state.historyFailed], [true, false])
})
