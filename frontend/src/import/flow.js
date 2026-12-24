// Data and decisions of the import page: source, reading of the file, folders then items, follow-up.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'

const HANDLER = 'sources/import.queries.php'
const MAIN = 'sources/main.queries.php'
const MB = 1048576

// What each source accepts, as on the classic page
export const SOURCES = {
  csv: { types: ['csv'], size: 10 * MB },
  keepass: { types: ['xml'], size: 20 * MB },
  bitwarden: { types: ['json'], size: 20 * MB },
  lastpass: { types: ['csv'], size: 20 * MB },
  '1password': { types: ['csv'], size: 20 * MB },
  keepassxc: { types: ['csv'], size: 20 * MB }
}

const FOLDER_BATCH = 100
// The keys of an item are made for every user: with the background tasks, a request does less
const ITEM_BATCH = { import: 10, tasksHandler: 100 }
const KEEPASS_BATCH = 5
// The session is extended before a long import is cut by its end
const SESSION_MARGIN = 300

const freshOptions = () => ({ folder: undefined, strategy: 'import', editAll: false, editRole: false, complexity: '0', access: '' })

/**
 * @param {object} config Data written by app/core/import_v2.php
 * @returns {object} State of the page, to make reactive
 */
export function createImportState (config) {
  return {
    source: 'csv',
    // 'choose', 'reading', 'ready', 'folders', 'items', 'stopped' or 'done'
    phase: 'choose',
    file: null,
    // What the file holds: { items, folders, canCreateFolders }, null for KeePass, read when the import starts
    found: null,
    options: freshOptions(),
    done: 0,
    total: 0,
    problem: '',
    // Folders the server refused: { path, reason }
    refused: [],
    // { imported, failed, reasons }
    result: null,
    history: [],
    historyReady: false,
    historyFailed: false,
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createImportState()
 * @param {object} config Data written by app/core/import_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createImportFlow (state, config, env) {
  const { texts, sessionKey } = config
  const client = createClient(state, config, env, HANDLER)
  const { ask } = client
  // The operation on the server, and what is left to do when a request fails
  let operation = 0
  let pending = null

  const isBusy = () => ['reading', 'folders', 'items'].includes(state.phase)

  // After a failure already told, the follow-up is refreshed without a second message
  const loadHistory = async (quiet = false) => {
    state.historyFailed = false
    try {
      const { history } = await ask('import_tracking_status', {})
      state.history = history.map(row => ({
        id: Number(row.operation_id),
        format: row.format,
        status: row.status,
        total: Number(row.total_items),
        imported: Number(row.imported_items),
        failed: Number(row.failed_items),
        folders: Number(row.folders_count),
        started: Number(row.started_at)
      }))
      state.historyReady = true
    } catch (error) {
      state.historyFailed = true
      if (!quiet) {
        client.report(error)
      }
    }
  }

  const reset = () => {
    if (isBusy()) return
    operation = 0
    pending = null
    Object.assign(state, { phase: 'choose', file: null, found: null, options: freshOptions(), done: 0, total: 0, problem: '', refused: [], result: null })
  }

  // The choice of a folder answers the message that asked for it
  const setFolder = folder => {
    state.options.folder = folder
    state.problem = ''
  }

  const setSource = source => {
    if (isBusy() || source === state.source) return
    const { options } = state
    reset()
    state.source = source
    state.options = options
  }

  // A failure is told on the page, where the user looks, and the page can be used again
  const fail = (error, phase) => {
    if (client.isOver(error)) return
    state.problem = error.message
    state.phase = phase
  }

  const upload = async file => {
    const answer = await client.request(() => env.post(MAIN, {
      type: 'save_token', type_category: 'action_system', size: 25, capital: true, numeric: true, ambiguous: true, reason: 'import_items_from_csv', duration: 60, key: sessionKey
    }))
    const token = client.read(answer, text => JSON.parse(text)[0].token)
    const sent = await client.request(() => env.sendFile(file, {
      PHPSESSID: sessionKey, type_upload: state.source === 'keepass' ? 'import_items_from_keepass' : 'import_items_from_csv', user_token: token
    }))
    return Number(client.refuse(client.read(sent, text => env.codec.decode(text, sessionKey))).operation_id)
  }

  const chooseFile = async file => {
    if (isBusy()) return
    const { options } = state
    reset()
    state.options = options
    const { types, size } = SOURCES[state.source]
    if (!types.includes(file.name.split('.').pop().toLowerCase()) || file.size > size) {
      state.problem = texts.import_file_accepted.replace('#types#', types.map(type => '.' + type).join(', ')).replace('#size#', env.sizeText(size))
      return
    }
    state.file = { name: file.name, size: file.size }
    state.phase = 'reading'
    try {
      operation = await upload(file)
      // The content of a KeePass file is only read for a folder the user can write in
      if (state.source !== 'keepass') {
        const answer = state.source === 'csv'
          ? await ask('import_file_format_csv', null, { file: operation })
          : await ask('import_file_format_universal', { file: operation, format: state.source })
        state.found = { items: Number(answer.items_number), folders: Number(answer.folders_number), canCreateFolders: Number(answer.userCanManageFolders) === 1 }
        loadHistory()
      }
      state.phase = 'ready'
    } catch (error) {
      state.file = null
      fail(error, 'choose')
    }
  }

  const keepSession = async () => {
    if (state.sessionLeft < SESSION_MARGIN) {
      await client.extendSession()
    }
  }

  const finish = result => {
    state.result = result
    state.phase = 'done'
    pending = null
    loadHistory()
  }

  // ---------------------------------------------------------------- CSV and password managers

  // Every row of the file must be given its folder, not only as many rows as there are folders
  const makeFolders = async () => {
    let map = {}
    state.phase = 'folders'
    state.done = 0
    while (state.done < state.total) {
      await keepSession()
      const answer = await ask('import_csv_folders', {
        csvOperationId: operation,
        folderId: state.options.folder,
        offset: state.done,
        limit: FOLDER_BATCH,
        folderIdMap: map,
        folderPasswordComplexity: state.options.complexity,
        folderAccessRight: state.options.access
      })
      map = answer.folderIdMap
      state.done = Math.min(state.total, state.done + (Number(answer.processedCount) || FOLDER_BATCH))
    }
  }

  const makeItems = async () => {
    const { options } = state
    state.phase = 'items'
    state.done = pending.done
    while (state.done < state.total) {
      await keepSession()
      const limit = ITEM_BATCH[options.strategy]
      const answer = await ask('import_csv_items', {
        csvOperationId: operation,
        folderId: options.folder,
        offset: pending.done,
        limit,
        editAll: options.editAll ? 1 : 0,
        editRole: options.editRole ? 1 : 0,
        keysGenerationWithTasksHandler: options.strategy,
        insertedItems: pending.imported,
        foldersNumber: state.found.folders
      })
      pending.done += limit
      pending.imported = Number(answer.insertedItems) || 0
      pending.failed += answer.failedItems.length
      pending.reasons.push(...answer.failedItems.map(item => env.toText(item.error)))
      state.done = Math.min(state.total, pending.done)
    }
    await ask('import_csv_items_finalization', { csvOperationId: operation })
    finish({ imported: pending.imported, failed: pending.failed, reasons: [...new Set(pending.reasons)] })
  }

  // The refused folders come as JSON in the message
  const readRefusedFolders = error => {
    try {
      return JSON.parse(error.answer.message).map(folder => ({ path: env.decodeEntities(folder.errorPath), reason: env.toText(folder.errorMessage) }))
    } catch (other) {
      return []
    }
  }

  const importRows = async () => {
    state.total = state.found.items
    try {
      if (state.found.canCreateFolders && state.found.folders > 0) {
        await makeFolders()
      }
    } catch (error) {
      if (client.isOver(error)) return
      state.refused = readRefusedFolders(error)
      // No item was created: the import can start again, with the folders already made
      fail(state.refused.length > 0 ? new Error(texts.import_error_folder_creation) : error, 'ready')
      return
    }
    pending = { done: 0, imported: 0, failed: 0, reasons: [] }
    await goOn(makeItems)
  }

  // ---------------------------------------------------------------- KeePass

  const makeKeepassItems = async () => {
    const { options } = state
    state.phase = 'items'
    state.total = pending.items.length
    while (pending.done < pending.items.length) {
      state.done = pending.done
      await keepSession()
      const answer = await ask('keepass_create_items', {
        'edit-all': options.editAll ? 1 : 0,
        'edit-role': options.editRole ? 1 : 0,
        items: pending.items.slice(pending.done, pending.done + KEEPASS_BATCH),
        folders: pending.folders
      })
      pending.done += KEEPASS_BATCH
      pending.imported += answer.items.length
      pending.failed += Number(answer.refusedItems) || 0
      if (answer.message) {
        pending.reasons.push(env.toText(answer.message))
      }
    }
    state.done = state.total
    await ask('keepass_finalize')
    finish({ imported: pending.imported, failed: pending.failed, reasons: [...new Set(pending.reasons)] })
  }

  const importKeepass = async () => {
    const { options } = state
    state.phase = 'folders'
    state.done = 0
    state.total = 0
    try {
      const { data } = await ask('import_file_format_keepass', { file: operation, 'folder-id': options.folder })
      if (data.items.length === 0 && data.folders.length === 0) {
        throw new Error(texts.import_no_items_to_process)
      }
      const { folders } = await ask('keepass_create_folders', {
        'edit-all': options.editAll ? 1 : 0, 'edit-role': options.editRole ? 1 : 0, 'folder-id': options.folder, folders: data.folders
      })
      pending = { items: data.items, folders, done: 0, imported: 0, failed: 0, reasons: [] }
    } catch (error) {
      // The server reads an uploaded file only once
      state.file = null
      fail(error, 'choose')
      return
    }
    await goOn(makeKeepassItems)
  }

  // ----------------------------------------------------------------

  // The items already created must not be created again: an import that fails here only goes on
  const goOn = async make => {
    pending.make = make
    state.problem = ''
    try {
      await make()
    } catch (error) {
      fail(error, 'stopped')
      loadHistory(true)
    }
  }

  const start = async () => {
    if (state.phase !== 'ready') return
    if (!state.options.folder) {
      state.problem = texts.please_select_a_folder
      return
    }
    state.problem = ''
    state.refused = []
    await (state.source === 'keepass' ? importKeepass() : importRows())
  }

  const resume = async () => {
    if (state.phase !== 'stopped') return
    state.phase = 'items'
    if (state.source !== 'keepass') {
      // The answer may have been lost after the server did the work: it knows how far it went
      try {
        const { tracking } = await ask('import_tracking_status', { operationId: operation })
        const treated = Number(tracking.imported_items) + Number(tracking.failed_items)
        if (treated > pending.done) {
          pending.done = treated
          pending.imported = Number(tracking.imported_items)
          pending.failed = Number(tracking.failed_items)
        }
      } catch (error) {
        fail(error, 'stopped')
        return
      }
    }
    await goOn(pending.make)
  }

  return {
    start: () => loadHistory(),
    loadHistory: () => loadHistory(),
    setFolder,
    reset,
    setSource,
    chooseFile,
    run: start,
    resume,
    isBusy,
    extendSession: client.extendSession,
    tick: client.tick
  }
}
