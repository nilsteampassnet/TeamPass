// Data and decisions of the export page: folders to export, format, making of the file.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'

const HANDLER = 'sources/export.queries.php'
const TAG_LENGTH = 20
// The session is extended before a long export is cut by its end
const SESSION_MARGIN = 300

// Formats whose file is encrypted with a password
export const PROTECTED = ['html', 'pdf']
// Strength asked by the administrator, for each score of the measure (TP_PW_STRENGTH_*)
const LEVELS = [0, 20, 38, 48, 60]
const TYPES = { csv: 'text/csv', xml: 'text/xml', html: 'text/html', pdf: 'application/pdf' }

// "electricite" finds "Électricité"
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

/**
 * @param {Array<object>} folders Folders in the order of the tree
 * @param {string} term Every word must be found in the path or the title
 * @returns {Array<object>} The matching ones
 */
export function findFolders (folders, term) {
  const words = fold(term).split(/\s+/).filter(Boolean)
  return words.length === 0
    ? folders
    : folders.filter(folder => {
      const text = fold(`${folder.path} ${folder.title}`)
      return words.every(word => text.includes(word))
    })
}

/**
 * @param {Array<object>} folders Folders in the order of the tree
 * @param {number} id A folder
 * @returns {Array<number>} The folder and everything below it
 */
export function branch (folders, id) {
  const first = folders.findIndex(folder => folder.id === id)
  const ids = [id]
  for (let next = first + 1; next < folders.length && folders[next].depth > folders[first].depth; next++) {
    ids.push(folders[next].id)
  }
  return ids
}

/**
 * @param {object} config Data written by app/core/export_v2.php
 * @returns {object} State of the page, to make reactive
 */
export function createExportState (config) {
  return {
    selected: [],
    term: '',
    format: 'csv',
    password: '',
    name: config.fileName,
    running: false,
    // Percentage of the folders read, for the formats that read them one by one
    progress: 0,
    problem: '',
    // Name of the last file handed to the user
    saved: '',
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createExportState()
 * @param {object} config Data written by app/core/export_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createExportFlow (state, config, env) {
  const { texts, sessionKey } = config
  const client = createClient(state, config, env, HANDLER)

  // A change of what is exported makes the last messages wrong
  const change = values => {
    if (state.running) return
    Object.assign(state, values, { problem: '', saved: '' })
  }

  const toggle = id => {
    const ids = branch(config.folders, id)
    change({
      selected: state.selected.includes(id)
        ? state.selected.filter(other => !ids.includes(other))
        : [...new Set([...state.selected, ...ids])]
    })
  }

  // Both act on the folders on display only
  const selectAll = () => change({ selected: [...new Set([...state.selected, ...findFolders(config.folders, state.term).map(folder => folder.id)])] })
  const selectNone = () => {
    const shown = new Set(findFolders(config.folders, state.term).map(folder => folder.id))
    change({ selected: state.selected.filter(id => !shown.has(id)) })
  }

  const setFormat = format => change({ format, password: PROTECTED.includes(format) ? state.password : '' })

  const exportCsv = async ids => {
    const { csv_content: content } = await client.ask('export_to_csv_format', null, { ids: JSON.stringify(ids) })
    // The names of the columns are always there
    return content.trim().includes('\n') ? content : null
  }

  const exportXml = async ids => {
    const { xml_content: content } = await client.ask('export_to_xml_format', null, { ids: JSON.stringify(ids) })
    const bytes = env.toBytes(content)
    return new TextDecoder().decode(bytes).includes('<Entry>') ? bytes : null
  }

  const exportHtml = async ids => env.toBytes((await client.ask('export_to_html_format', { password: state.password, ids })).html_content)

  // The folders are read one by one into a working table of the server, then put in the file
  const exportPdf = async (ids, name) => {
    const tag = env.randomString(TAG_LENGTH)
    const encode = data => env.codec.encode(data, sessionKey)
    try {
      for (const [index, id] of ids.entries()) {
        if (state.sessionLeft < SESSION_MARGIN) {
          await client.extendSession()
        }
        await client.ask('export_prepare_data', { id, ids: ids.slice(index + 1), export_tag: tag })
        state.progress = Math.round((index + 1) / ids.length * 100)
      }
      const bytes = await client.request(() => env.postForBytes(HANDLER, {
        type: 'finalize_export_pdf', key: sessionKey, data: encode({ pdf_password: state.password, pdf_filename: name, export_tag: tag })
      }))
      const start = new TextDecoder('latin1').decode(bytes.slice(0, 1024))
      if (start.trim() === '') {
        return null
      }
      if (!start.includes('%PDF-')) {
        client.refuse(client.read(new TextDecoder().decode(bytes), text => env.codec.decode(text, sessionKey)))
        throw new Error(texts.server_answer_error)
      }
      return bytes
    } finally {
      // The working table holds the passwords: emptied whatever happened
      env.post(HANDLER, { type: 'clean_export_table', key: sessionKey, data: encode({ export_tag: tag }) }).catch(() => {})
    }
  }

  const check = () => {
    if (state.selected.length === 0) return texts.error_no_selected_folder
    if (!PROTECTED.includes(state.format)) return ''
    if (state.password === '') return texts.password_cannot_be_empty
    return state.format === 'html' && config.settings.htmlLevel > (LEVELS[env.measure(state.password).score] ?? 0)
      ? texts.complexity_level_not_reached
      : ''
  }

  const run = async () => {
    if (state.running) return
    state.saved = ''
    if (state.format === 'html') {
      await env.loadMeasure()
    }
    state.problem = check()
    if (state.problem !== '') return
    state.running = true
    state.progress = 0
    try {
      const { format } = state
      // In the order of the tree, not in the order of the clicks
      const ids = config.folders.map(folder => folder.id).filter(id => state.selected.includes(id))
      const name = `${state.name.trim() || config.fileName}.${format}`
      const content = await { csv: exportCsv, xml: exportXml, html: exportHtml, pdf: exportPdf }[format](ids, name)
      if (content === null) {
        state.problem = texts.export_nothing
      } else {
        env.saveFile(content, name, TYPES[format])
        state.saved = name
        state.password = ''
      }
    } catch (error) {
      if (!client.isOver(error)) {
        state.problem = error.message
      }
    }
    state.running = false
  }

  return {
    start: () => {},
    change,
    toggle,
    selectAll,
    selectNone,
    setFormat,
    run,
    extendSession: client.extendSession,
    tick: client.tick
  }
}
