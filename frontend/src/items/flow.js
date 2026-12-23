// Data and decisions of the passwords page: folders, list, search, opened item. The form is in form.js.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createItemActions } from './actions.js'
import { createFolderActions } from './folders.js'
import { createItemForm } from './form.js'
import { createRotations, readLapr } from './lapr.js'
import { createLive } from './live.js'
import { createPanels } from './panels.js'
import { createCards, createCardsState } from './cards.js'

const ITEMS = 'sources/items.queries.php'
const SEARCH_PAGE = 50
const EXPIRED = /For security reason, you have been disconnected|ERROR NOT ALLOWED|ERROR SESSION EXPIRED/

/** The session ended on the server: the page is already leaving, nothing to tell the user. */
class SessionOver extends Error {}

/**
 * Turn the jsTree nodes of sources/tree.php into folders.
 *
 * @param {Array<object>} nodes Nodes, parents first
 * @param {object} options
 * @param {function(string): string} options.decode Entity decoder
 * @param {function(string): string} options.toText Text of a piece of markup
 * @param {boolean} options.readOnlyAccount Whether the account can only read shared folders
 * @returns {{roots: Array<object>, byId: Map<number, object>}}
 */
export function buildFolders (nodes, { decode, toText, readOnlyAccount }) {
  const number = value => Number(String(value ?? '').replace(/^li_/, '')) || 0
  const byId = new Map()
  for (const node of nodes) {
    const html = String(node.text ?? '')
    const link = node.a_attr
    const personal = Number(node.is_pf) === 1
    byId.set(number(node.id), {
      id: number(node.id),
      parent: number(node.parent),
      title: link ? decode(link['data-title']) : toText(html),
      icon: decode((/data-folder="([^"]*)"/.exec(html) || [])[1]),
      iconOpen: decode((/data-folder-selected="([^"]*)"/.exec(html) || [])[1]),
      // A folder without a link only leads to its subfolders
      blocked: !link,
      restricted: (/^ListerItems\(\d+, (\d+)/.exec(link?.onclick ?? '') || [])[1] ?? '',
      readOnly: link?.class === 'folder_not_droppable' || (readOnlyAccount && !personal),
      personal,
      count: Number((/items_count"[^>]*>(\d+)/.exec(html) || [])[1] ?? 0),
      children: []
    })
  }
  const roots = []
  for (const folder of byId.values()) {
    // An ancestor the user must not know about is not sent: its folders move up to the top
    const parent = byId.get(folder.parent)
    ;(parent && parent !== folder ? parent.children : roots).push(folder)
  }
  return { roots, byId }
}

/**
 * Folders from the top down to the given one.
 *
 * @param {Map<number, object>} byId Folders
 * @param {number} id Folder
 * @returns {Array<object>}
 */
export function folderPath (byId, id) {
  const path = []
  for (let folder = byId.get(id); folder && !path.includes(folder); folder = byId.get(folder.parent)) {
    path.unshift(folder)
  }
  return path
}

/**
 * Address a link may open. The browser would run a "javascript:" one: only web and file transfer
 * addresses are links, the rest stays a text to copy.
 *
 * @param {string} url Stored address
 * @returns {string} The address, or ''
 */
export function openableUrl (url) {
  return /^(?:https?|ftps?|sftp):\/\/[^\s]+$/i.test(url) ? url : ''
}

/**
 * @param {object} raw Row of do_items_list_in_folder or search_for_items
 * @param {function(string): string} decode Entity decoder
 * @param {number} now Seconds
 * @returns {object} Row of the list
 */
export function readRow (raw, decode, now) {
  const rights = Number(raw.rights) || 0
  const renewal = ['soon', 'expired'].includes(raw.renewal?.state) ? raw.renewal : null
  return {
    id: Number(raw.item_id),
    folder: Number(raw.tree_id),
    label: decode(raw.label),
    login: decode(raw.login),
    url: decode(raw.link),
    icon: decode(raw.fa_icon),
    path: decode(raw.folder),
    rights,
    denied: rights <= 10,
    canMove: Number(raw.canMove) === 1,
    favorite: Number(raw.is_favourited ?? raw.is_favorite) === 1,
    isNew: Number(raw.new_badge_expires_at) > now,
    passkey: Number(raw.webauthn_count) > 0,
    lapr: readLapr(raw.lapr, decode),
    renewal: renewal ? { state: renewal.state, date: String(renewal.due_date ?? '') } : null,
    overdue: Number(raw.expired) === 1,
    corrupted: Number(raw.is_corrupted) === 1 ? decode(raw.corruption_reason_label) : ''
  }
}

/**
 * @param {object} config Data written by app/core/items_v2.php
 * @returns {object} Initial state of the page
 */
export function createItemsState (config) {
  return {
    folders: [],
    foldersReady: false,
    foldersError: '',
    folderId: 0,
    // Level of access of the user to the folder (roleAccessListScore), 0 until the list is there
    access: 0,
    rows: [],
    // Ids of the chosen rows, null outside of the selection of several items
    selection: null,
    listLoading: false,
    listError: '',
    hasMore: false,
    nextStart: 0,
    query: '',
    searching: false,
    limited: config.settings.limitedSearch === true,
    openId: 0,
    item: null,
    itemLoading: false,
    itemError: '',
    itemNeedsClassicPage: false,
    secret: '',
    otp: null,
    history: [],
    oldPasswords: [],
    form: null,
    dialog: null,
    // Image being looked at: { id, name, source }
    preview: null,
    // Ids of the items whose password is being changed on their server
    rotating: [],
    bell: { unread: 0, rows: [] },
    quick: { open: false, scope: 'recent', rows: [], loading: false, problem: '' },
    cards: createCardsState(),
    // Who modifies or reads an item of the followed folders, by item
    live: { lost: false, failed: false, locks: {}, viewers: {} },
    sessionLeft: config.sessionEnd > 0 ? config.sessionEnd - config.serverTime : 0
  }
}

/**
 * @param {object} state Reactive state, from createItemsState()
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createItemsFlow (state, config, env) {
  const { texts, sessionKey } = config
  const decode = env.decodeEntities
  let byId = new Map()
  let sessionEnd = env.now() + state.sessionLeft * 1000
  let lastSync = env.now()
  let leaving = false
  let listRequest = 0
  let itemRequest = 0
  let secretTimer = null

  // ---------------------------------------------------------------- server

  const sessionIsOver = () => {
    if (!leaving) {
      leaving = true
      env.navigate('index.php?session=expired')
    }
    throw new SessionOver()
  }

  const read = (answer, parse) => {
    try {
      return parse(answer)
    } catch (error) {
      if (EXPIRED.test(answer)) {
        sessionIsOver()
      }
      throw new Error(texts.server_answer_error)
    }
  }

  const request = async send => {
    try {
      return await send()
    } catch (error) {
      throw new Error(texts.server_answer_error)
    }
  }

  // A refusal carries a message, sometimes with markup
  const refuse = answer => {
    if (answer.error !== undefined && answer.error !== false && answer.error !== '' && answer.error !== 0) {
      const error = new Error(env.toText(answer.message) || texts.error_not_allowed_to)
      error.answer = answer
      throw error
    }
    return answer
  }

  const ask = async (type, data = null, fields = {}, url = ITEMS) => {
    const body = { type, key: sessionKey, ...fields }
    if (data !== null) {
      body.data = env.codec.encode(data, sessionKey)
    }
    const answer = await request(() => env.post(url, body))
    return refuse(read(answer, text => env.codec.decode(text, sessionKey)))
  }

  const report = error => {
    if (!(error instanceof SessionOver)) {
      env.notify('error', error.message)
    }
  }

  // ---------------------------------------------------------------- folders

  const loadFolders = async (refresh = 0) => {
    state.foldersError = ''
    try {
      const answer = read(
        await request(() => env.get('sources/tree.php', { force_refresh: refresh })),
        text => JSON.parse(text)
      )
      if (!Array.isArray(answer.tree)) {
        throw new Error(texts.server_answer_error)
      }
      const folders = buildFolders(answer.tree, {
        decode, toText: env.toText, readOnlyAccount: config.user.readOnly
      })
      for (const folder of folders.byId.values()) {
        if (folder.personal && folder.parent === 0) {
          folder.title = texts.vault_personal_folder
        }
      }
      byId = folders.byId
      state.folders = folders.roots
    } catch (error) {
      if (!(error instanceof SessionOver)) {
        state.foldersError = error.message
      }
    }
    state.foldersReady = true
  }

  // state.folders is read for the page: byId does not tell it that the folders were loaded again
  const folder = id => state.folders && byId.get(id)
  const path = id => state.folders && folderPath(byId, id)

  // ---------------------------------------------------------------- list

  const addRows = (before, raw) => {
    const now = env.now() / 1000
    const rows = [...before]
    const known = new Set(rows.map(row => row.id))
    for (const value of Object.values(raw ?? {})) {
      const row = readRow(value, decode, now)
      // Same rule as the classic list: what the user may not even see is not a line
      if (row.id > 0 && !known.has(row.id) && row.rights > 0 && value.user_restriction_allowed_for_user !== false) {
        rows.push(row)
      }
    }
    // The server sorts the stored labels, entities included
    return rows.sort((a, b) => env.compare(a.label, b.label))
  }

  const readPage = async start => {
    if (state.searching) {
      const answer = read(
        await request(() => env.get('sources/find.queries.php', {
          type: 'search_for_items',
          limited: state.limited && state.folderId > 0 ? state.folderId : 'false',
          search: state.query.trim(),
          start,
          length: SEARCH_PAGE,
          totalItems: 0
        })),
        text => env.codec.decode(text, sessionKey)
      )
      refuse(answer)
      const next = start + SEARCH_PAGE
      // `total` counts an item once per custom field: it only tells whether a page is left
      return { raw: answer.html_json, next, more: Number(answer.total) > next, access: 0 }
    }
    const answer = await ask('do_items_list_in_folder', {
      id: state.folderId,
      restricted: folder(state.folderId)?.restricted ?? '',
      start,
      nb_items_to_display_once: config.settings.pageSize
    })
    return {
      raw: answer.html_json,
      next: Number(answer.next_start) || 0,
      more: Number(answer.list_to_be_continued) === 1,
      access: Number(answer.access_level) || 0
    }
  }

  const showPage = (rows, page) => {
    state.rows = rows
    state.nextStart = page.next
    state.hasMore = page.more
    state.access = page.access
  }

  const load = async start => {
    const turn = ++listRequest
    state.listError = ''
    if (start === 0) {
      state.rows = []
      state.hasMore = false
      state.selection = null
      state.access = 0
    }
    // Nothing to ask for: no folder, or one that only leads to its subfolders
    if (!state.searching && (state.folderId === 0 || folder(state.folderId)?.blocked !== false)) {
      state.listLoading = false
      return
    }
    state.listLoading = true
    try {
      const page = await readPage(start)
      if (turn === listRequest) {
        showPage(addRows(state.rows, page.raw), page)
      }
    } catch (error) {
      if (turn === listRequest && !(error instanceof SessionOver)) {
        state.listError = error.message
        state.hasMore = false
      }
    }
    if (turn === listRequest) {
      state.listLoading = false
    }
  }

  // The same lines read again, without emptying the list nor losing the selection
  const refreshList = async () => {
    if (!state.searching && folder(state.folderId)?.blocked !== false) {
      return
    }
    const turn = ++listRequest
    const count = state.rows.length
    let rows = []
    let page = { next: 0 }
    let start
    do {
      start = page.next
      page = await readPage(start)
      if (turn !== listRequest) {
        return
      }
      rows = addRows(rows, page.raw)
    } while (page.more && page.next > start && rows.length < count)
    state.listError = ''
    showPage(rows, page)
    state.selection = state.selection?.filter(id => rows.some(row => row.id === id)) ?? null
    const opened = rows.find(row => row.id === state.item?.id)
    if (opened) {
      state.item.favorite = opened.favorite
    }
  }

  const loadMore = () => state.hasMore && !state.listLoading ? load(state.nextStart) : Promise.resolve()

  // Address of the page, so that a link, a reload and the Back button find the same thing
  const address = push => env.setAddress({
    folder: state.folderId, item: state.openId, itemFolder: state.item?.folder ?? 0, query: state.query
  }, push)

  const openFolder = async (id, { remember = true } = {}) => {
    if (!folder(id)) {
      state.listError = texts.error_not_allowed_to
      return
    }
    clearItem()
    state.folderId = id
    state.query = ''
    state.searching = false
    if (remember) {
      env.rememberFolder(id)
      address(true)
    }
    await load(0)
  }

  const search = async value => {
    const found = value.trim().length >= 2
    state.query = value
    if (!found && !state.searching) {
      return
    }
    clearItem()
    state.searching = found
    address(false)
    await load(0)
  }

  const setLimited = value => {
    state.limited = value
    return state.searching ? load(0) : Promise.resolve()
  }

  // ---------------------------------------------------------------- selection of several items

  const setSelecting = value => {
    state.selection = value ? [] : null
  }

  const toggleRow = id => {
    state.selection = state.selection.includes(id) ? state.selection.filter(other => other !== id) : [...state.selection, id]
  }

  const selectAll = value => {
    state.selection = value ? state.rows.filter(row => !row.denied).map(row => row.id) : []
  }

  // ---------------------------------------------------------------- opened item

  const hideSecret = () => {
    env.clearTimeout(secretTimer)
    state.secret = ''
  }

  function clearItem () {
    itemRequest++
    hideSecret()
    state.openId = 0
    state.item = null
    state.itemLoading = false
    state.itemError = ''
    state.itemNeedsClassicPage = false
    state.otp = null
    state.history = []
    state.oldPasswords = []
    state.dialog = null
    state.preview = null
  }

  const readFields = data => {
    // The values wait for the keys of the item: until then they are not readable
    if (data.item_ready === false) {
      return []
    }
    return (data.fields ?? []).flatMap(raw => {
      const definition = config.fields[raw.id]
      if (!definition) {
        return []
      }
      return [{
        id: Number(raw.id),
        title: decode(definition.title),
        category: decode(definition.category),
        categoryId: definition.categoryId,
        value: Number(raw.encrypted) === 1 ? env.fromBase64(raw.value) : String(raw.value ?? ''),
        long: raw.type === 'textarea',
        masked: Number(raw.masked) === 1,
        unreadable: String(raw.error ?? '') !== ''
      }]
    }).filter(field => field.unreadable || field.value !== '')
  }

  const namesOf = (people, ids) => {
    const wanted = (ids ?? []).map(Number)
    return (people ?? []).filter(one => wanted.includes(Number(one.id))).map(one => decode(one.name ?? one.title))
  }

  const readItem = (data, rights) => {
    const health = data.pw_health ?? {}
    const state = data.renewal?.state
    const canModify = Number(data.user_can_modify) === 1 && !config.user.readOnly
    return {
      id: Number(data.id),
      revision: data.edition_revision,
      folder: Number(data.folder),
      label: decode(data.label),
      icon: decode(data.fa_icon),
      login: decode(data.login),
      email: decode(data.email),
      url: decode(data.url),
      description: decode(data.description),
      tags: (data.tags ?? []).map(decode).filter(tag => tag !== ''),
      articles: (data.links_to_kbs ?? []).map(link => ({ id: Number(link.id), label: decode(link.label) })),
      fields: readFields(data),
      template: Number(data.template_id) || 0,
      hasPassword: Number(data.pw_length) > 0 && data.item_ready !== false,
      passwordIsPasskey: data.pw_replaced_by_passkey === true,
      ready: data.item_ready !== false && data.pw_decrypt_info !== 'error_no_sharekey_yet',
      passwordProblem: data.pwd_encryption_error ? env.toText(data.pwd_encryption_error_message) : '',
      fieldsProblem: (data.decryption_errors ?? []).length > 0,
      weak: Number(health.weak) === 1,
      unassessed: Number(health.unassessed) === 1,
      reused: Number(health.reused) === 1,
      breached: config.settings.breachCheck && Number(data.hibp_status) === 2,
      renewal: state && state !== 'none' ? { state, date: String(data.renewal.due_date ?? '') } : null,
      lapr: readLapr(data.lapr, decode),
      corrupted: data.corruption_notice?.display === true ? env.toText(data.corruption_notice.message) : '',
      canEdit: rights.edit === true && canModify,
      canCopy: canModify,
      canMove: rights.delete === true && canModify,
      canDelete: rights.delete === true && canModify && data.lapr?.is_managed !== true && data.lapr?.is_credential !== true,
      restrictedNames: [],
      author: decode(data.author),
      views: Number(data.viewed_no) || 0,
      favorite: false,
      followed: data.notification_status === true,
      hasOtp: false,
      files: [],
      passkeys: []
    }
  }

  const readFile = file => ({
    id: Number(file.id),
    name: env.fromBase64(file.filename_b64),
    size: String(file.size ?? ''),
    // The browsers do not display this format
    isImage: Number(file.is_image) === 1 && !/\.tiff$/i.test(env.fromBase64(file.filename_b64)),
    url: 'sources/downloadFile.php?' + new URLSearchParams({ fileid: file.id, key: sessionKey, key_tmp: file.key })
  })

  const askDetails = (id, folderId) => ask('show_details_item', {
    id,
    folder_id: folderId,
    salt_key_required: 0,
    expired_item: '',
    restricted: '',
    folder_access_level: '',
    page: 'items',
    rights: state.rows.find(row => row.id === id)?.rights ?? 10
  })

  // The known result is too old: the server asks again, the card does not wait for it
  const checkBreach = async data => {
    const { breachCheck, breachDays } = config.settings
    const { item } = state
    const age = env.now() / 1000 - (Number(data.hibp_checked_at) || 0)
    if (!breachCheck || !item.hasPassword || (Number(data.hibp_status) > 0 && age <= breachDays * 86400)) {
      return
    }
    try {
      const { status } = await ask('check_hibp_password', null, { id: item.id })
      if (['pwned', 'safe'].includes(status)) {
        item.breached = status === 'pwned'
      }
    } catch (error) {
      // Asked again at the next opening
    }
  }

  const loadItem = async (id, folderId, turn) => {
    const current = () => turn === itemRequest
    const rights = await ask('check_current_access_rights', { itemId: id, treeId: folderId, action: 'show' })
    if (!current()) return
    const data = await askDetails(id, folderId)
    if (!current()) return
    if (Number(data.show_details) !== 1) {
      state.item = {
        id,
        folder: folderId,
        denied: true,
        label: state.rows.find(row => row.id === id)?.label ?? '',
        restrictedTo: decode(data.restricted_to).split(';').filter(Boolean)
      }
      return
    }
    state.item = readItem(data, rights)
    checkBreach(data)
    address(null)
    // The card is readable: a failure of what follows only leaves its sections out
    const more = await ask('showDetailsStep2', null, { id })
    if (!current()) return
    Object.assign(state.item, {
      favorite: Number(more.favourite) === 1,
      hasOtp: Number(more.otp_for_item_enabled) === 1,
      files: (more.attachments ?? []).map(readFile),
      restrictedNames: [
        ...namesOf(more.users_list, data.id_restricted_to),
        ...namesOf(more.roles_list, data.id_restricted_to_roles)
      ],
      passkeys: (more.webauthn ?? []).map(key => ({
        id: Number(key.id),
        site: decode(key.rp_name) || decode(key.rp_id),
        user: decode(key.user_name),
        created: String(key.created_at ?? ''),
        used: String(key.last_used_at ?? '')
      }))
    })
    // The server refuses the codes to a read-only account
    if (state.item.hasOtp && !config.user.readOnly) {
      await loadOtp(id, turn)
    }
    await loadHistory(id, turn)
  }

  const loadHistory = async (id, turn = itemRequest) => {
    const log = await ask('load_item_history', null, { item_id: id })
    if (turn !== itemRequest) return
    state.history = (log.history ?? []).map(entry => ({
      action: decode(entry.action),
      who: decode(entry.name).trim() || decode(entry.login),
      date: String(entry.date ?? ''),
      // Markup around stored texts, which hold their own entities
      detail: entry.attachment_name_b64 ? env.fromBase64(entry.attachment_name_b64) : decode(env.toText(entry.detail)).replace(/^at_\w+$/, ''),
      api: entry.is_api === true
    }))
    state.oldPasswords = (log.previous_passwords ?? [])
      .map(old => ({ value: decode(old.password), date: String(old.date ?? '') }))
      .filter(old => old.value !== '')
  }

  const openItem = async (id, folderId, { remember = true } = {}) => {
    clearItem()
    const turn = itemRequest
    state.openId = id
    state.itemLoading = true
    if (remember) {
      env.setAddress({ folder: state.folderId, item: id, itemFolder: folderId, query: state.query }, true)
    }
    try {
      await loadItem(id, folderId, turn)
    } catch (error) {
      if (turn === itemRequest && !(error instanceof SessionOver)) {
        if (state.item === null) {
          state.itemError = error.message
          // The keys of the account need an action that only the classic page offers
          state.itemNeedsClassicPage = ['private_items_to_encrypt', 'user_should_reencrypt_private_key']
            .includes(error.answer?.error_type)
        } else {
          report(error)
        }
      }
    }
    if (turn === itemRequest) {
      state.itemLoading = false
    }
  }

  // Changed by someone else: the card stays on screen while it is read again
  const reloadItem = async () => {
    const turn = ++itemRequest
    const { id, folder: folderId } = state.item
    hideSecret()
    state.otp = null
    state.itemLoading = true
    try {
      await loadItem(id, folderId, turn)
    } catch (error) {
      if (turn === itemRequest) {
        report(error)
      }
    }
    if (turn === itemRequest) {
      state.itemLoading = false
    }
  }

  const closeItem = () => {
    clearItem()
    address(null)
  }

  const step = offset => {
    const next = state.rows[state.rows.findIndex(row => row.id === state.openId) + offset]
    return next ? openItem(next.id, next.folder) : Promise.resolve()
  }

  // ---------------------------------------------------------------- secrets

  // Each call is written in the log of the item by the server, as a copy or as a display
  const askPassword = async (id, action, origin = '') => {
    const answer = await ask('get_item_password', null, { item_id: id, action, ...(origin && { origin }) })
    if (answer.password_error) {
      throw new Error(env.toText(answer.password_error))
    }
    return env.fromBase64(answer.password)
  }

  const showSecret = async () => {
    const turn = itemRequest
    try {
      const secret = await askPassword(state.openId, 'at_password_shown')
      if (turn === itemRequest) {
        hideSecret()
        state.secret = secret
        secretTimer = env.setTimeout(hideSecret, config.settings.showDelay * 1000)
      }
    } catch (error) {
      report(error)
    }
  }

  const copy = async (value, label, secret = false) => {
    const clearAfter = secret ? config.settings.clipboardDelay : 0
    const copied = await env.copy(value, clearAfter)
    env.notify(
      copied ? 'success' : 'error',
      copied ? texts.vault_copied.replace('#what#', label) : texts.clipboard_error,
      copied && clearAfter > 0 ? texts.clipboard_will_be_cleared : ''
    )
    return copied
  }

  // The quick access tells where it comes from: such a copy counts as a use of the item
  const copyPassword = async (id, origin = '') => {
    try {
      const secret = await askPassword(id, 'at_password_copied', origin)
      if (secret === '') {
        env.notify('info', texts.password_is_empty)
        return false
      }
      return await copy(secret, texts.index_password, true)
    } catch (error) {
      report(error)
      return false
    }
  }

  async function loadOtp (id, turn) {
    const answer = await ask('show_opt_code', null, { id })
    if (turn === itemRequest) {
      state.otp = answer.otp_code
        ? {
            code: String(answer.otp_code),
            period: Number(answer.otp_period) || 30,
            until: env.now() + Number(answer.otp_expires_in) * 1000,
            left: Number(answer.otp_expires_in)
          }
        : null
    }
  }

  // ---------------------------------------------------------------- actions without a form

  const toggleFavorite = async () => {
    const item = state.item
    const favorite = !item.favorite
    try {
      await ask('action_on_quick_icon', { item_id: item.id, action: favorite ? 0 : 1 })
      item.favorite = favorite
      const row = state.rows.find(other => other.id === item.id)
      if (row) {
        row.favorite = favorite
      }
    } catch (error) {
      report(error)
    }
  }

  const requestAccess = async () => {
    try {
      await ask('send_request_access', { id: state.item.id })
      env.notify('success', texts.vault_request_sent)
      return true
    } catch (error) {
      report(error)
      return false
    }
  }

  // ---------------------------------------------------------------- form

  // The keys of a shared item are written in the background: the server holds the item meanwhile
  const waitForKeys = async (id, folderId, turn) => {
    for (let tries = 0; tries < 8 && turn === itemRequest; tries++) {
      const rights = await ask('check_current_access_rights', { itemId: id, treeId: folderId, action: 'show' })
      if (rights.edit === true) {
        return
      }
      await env.wait(1000)
    }
  }

  const saved = async ({ id, folder: folderId, moved, preparing }) => {
    if (moved) {
      // The counts of the folders changed
      await loadFolders(1)
    }
    const list = moved && folder(folderId) ? openFolder(folderId) : load(0)
    clearItem()
    const turn = itemRequest
    state.openId = id
    state.itemLoading = true
    if (preparing) {
      try {
        await waitForKeys(id, folderId, turn)
      } catch (error) {
        // Opening the item tells what is wrong
      }
    }
    if (turn === itemRequest) {
      await openItem(id, folderId)
    }
    await list
  }

  const removed = async id => {
    state.rows = state.rows.filter(row => row.id !== id)
    state.selection = state.selection?.filter(other => other !== id) ?? null
    if (state.openId === id) {
      closeItem()
    }
    await loadFolders(1)
  }

  const itemsChanged = async ids => {
    if (ids.includes(state.openId)) {
      closeItem()
    }
    await Promise.all([loadFolders(1), load(0)])
  }

  // Moved by a drop: the user stays where they are
  const dropped = async (id, folderId) => {
    const opened = state.openId === id && openItem(id, folderId, { remember: false })
    try {
      await Promise.all([loadFolders(1), refreshList(), opened])
    } catch (error) {
      report(error)
    }
  }

  const refreshFolders = async () => {
    await loadFolders(1)
    // The displayed folder is gone, or the first one has just been given
    if (state.form === null && !folder(state.folderId)) {
      await foldersChanged()
    }
  }

  const foldersChanged = async (wanted = 0) => {
    await loadFolders(1)
    const next = [wanted, state.folderId].find(id => folder(id)) ?? firstFolder()
    if (next === undefined) {
      clearItem()
      state.folderId = 0
      await load(0)
    } else if (next !== state.folderId || state.searching) {
      await openFolder(next)
    }
  }

  // An item out of the displayed list, with its folder behind it
  const goTo = async (id, folderId) => {
    const list = folder(folderId) && (folderId !== state.folderId || state.searching) ? openFolder(folderId) : null
    await openItem(id, folderId)
    await list
  }

  const isOver = error => error instanceof SessionOver
  const actions = createItemActions(state, config, env, {
    ask, report, read, folder, copy, saved, dropped, loadHistory, reloadItem, removed, itemsChanged, isOver
  })
  const folders = createFolderActions(state, config, env, { ask, folder, foldersChanged, isOver }, actions)
  const rotations = createRotations(state, config, env, { ask, report, reloadItem, isOver }, actions)
  const panels = createPanels(state, config, env, { ask, report, read, isOver })
  const cards = createCards(state, config, env)
  const form = createItemForm(state, config, env, {
    ask, report, read, readFile, askDetails, askPassword, saved, isOver
  })

  // Whatever replaces the form asks first: false when the user stays on it
  const leavingForm = action => async (...values) => {
    if (!await form.leave()) {
      return false
    }
    await action(...values)
    return true
  }

  // ---------------------------------------------------------------- session

  const extendSession = async () => {
    try {
      const answer = read(
        await request(() => env.post('sources/main.queries.php', {
          type: 'increase_session_time', type_category: 'action_user', duration: 3600, key: sessionKey
        })),
        text => JSON.parse(text)
      )
      const end = Number(answer?.[0]?.new_value)
      if (!end) {
        sessionIsOver()
      }
      setSessionEnd(end)
      env.notify('success', texts.vault_session_extended)
    } catch (error) {
      report(error)
    }
  }

  // The clock of the browser may be wrong: only its difference with the server's is used
  const offset = env.now() - config.serverTime * 1000
  const setSessionEnd = end => {
    sessionEnd = end * 1000 + offset
    state.sessionLeft = Math.floor((sessionEnd - env.now()) / 1000)
  }

  // The session can be extended or shortened from another tab
  const syncSession = async () => {
    lastSync = env.now()
    try {
      const answer = await ask(
        'user_get_session_time', { user_id: config.user.id }, { type_category: 'action_user' }, 'sources/main.queries.php'
      )
      if (Number(answer.timestamp) > 0) {
        setSessionEnd(Number(answer.timestamp))
      }
    } catch (error) {
      // Asked again two minutes later
    }
  }

  const live = createLive(state, config, env, {
    ask, folder, closeItem, reloadItem, refreshList, refreshFolders, syncSession, loadBell: panels.loadBell
  })

  const tick = () => {
    if (leaving) {
      return
    }
    state.sessionLeft = Math.floor((sessionEnd - env.now()) / 1000)
    if (state.sessionLeft <= 0) {
      leaving = true
      env.navigate('index.php?session=expired')
      return
    }
    form.tick()
    live.tick()
    if (env.now() - lastSync > 120000) {
      syncSession()
      panels.loadBell()
    }
    if (state.otp !== null) {
      const left = Math.ceil((state.otp.until - env.now()) / 1000)
      state.otp.left = Math.max(0, left)
      if (left <= 0 && !state.otp.renewing) {
        state.otp.renewing = true
        const turn = itemRequest
        loadOtp(state.openId, turn).catch(() => {
          if (turn === itemRequest) {
            state.otp = null
          }
        })
      }
    }
  }

  // ---------------------------------------------------------------- start and Back button

  // What the address designates: { folder, item, itemFolder, query }
  const restore = async place => {
    if (!await form.leave()) {
      address(true)
      return
    }
    const query = place.query ?? ''
    if (query !== state.query || (query === '' && place.folder !== state.folderId)) {
      clearItem()
      if (folder(place.folder)) {
        state.folderId = place.folder
      }
      state.query = query
      state.searching = query.trim().length >= 2
      await load(0)
    }
    if (place.item > 0 && place.item !== state.openId) {
      await openItem(place.item, place.itemFolder || place.folder, { remember: false })
    } else if (!place.item && state.openId > 0) {
      clearItem()
    }
  }

  const firstFolder = () => [...byId.values()].find(candidate => !candidate.blocked)?.id

  let firstPlace = null
  const start = async place => {
    firstPlace = place
    await loadFolders()
    if (leaving) {
      return
    }
    panels.loadBell()
    live.start()
    const first = [place.folder, env.rememberedFolder()].find(id => folder(id) && !folder(id).blocked)
      ?? firstFolder()
    if (first === undefined) {
      return
    }
    state.folderId = first
    const list = load(0)
    if (!(place.item > 0 && place.folder > 0)) {
      address(null)
    }
    // An item can be shared outside the folders of the user: the server decides
    if (place.item > 0 && place.folder > 0) {
      await openItem(place.item, place.folder, { remember: false })
    } else if (place.folder > 0 && !folder(place.folder)) {
      env.notify('error', texts.error_not_allowed_to)
    }
    await list
  }

  return {
    start,
    restore,
    tick,
    folder,
    path,
    retry: () => start(firstPlace),
    openFolder: leavingForm(openFolder),
    search: leavingForm(search),
    setLimited,
    loadMore,
    reload: () => load(0),
    openItem: leavingForm(openItem),
    goTo: leavingForm(goTo),
    closeItem,
    step,
    createItem: leavingForm(() => form.create(state.folderId)),
    editItem: () => form.edit(state.item.id, state.item.folder),
    form,
    actions,
    rotations,
    panels,
    cards,
    folders: { ...folders, open: leavingForm(folders.open) },
    setSelecting,
    toggleRow,
    selectAll,
    openMany: leavingForm(actions.openMany),
    showSecret,
    hideSecret,
    copy,
    copyPassword,
    toggleFavorite,
    requestAccess,
    extendSession
  }
}
