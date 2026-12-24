// Data and decisions of the search page: results, opened item, selection of several items.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { manyRenewalNotice } from '../items/actions.js'
import { buildFolders } from '../items/flow.js'
import { createClient, sessionLeft } from '../shared/client.js'
import { hasCriteria, noFilters, restoreFilters, searchPayload, withoutFilter } from './filters.js'

const SEARCH = 'sources/search.queries.php'
const ITEMS = 'sources/items.queries.php'
const FAVOURITES = 'sources/favourites.queries.php'
const PAGE = 50

/** Column of searchSortColumnMap() for each way to sort. */
export const SORTS = { label: 1, login: 2, tags: 4, url: 5, path: 6 }

/**
 * @param {object} config Data written by app/core/search_v2.php
 * @param {object|null} saved What the browser kept of the last search
 * @returns {object} State of the page, to make reactive
 */
export function createSearchState (config, saved = null) {
  return {
    term: typeof saved?.term === 'string' ? saved.term : '',
    filters: restoreFilters(saved?.filters),
    sort: { by: Object.hasOwn(SORTS, saved?.sort?.by) ? saved.sort.by : 'label', reverse: saved?.sort?.reverse === true },
    // Whether something is searched, and what came back
    searching: false,
    loading: false,
    problem: '',
    rows: [],
    total: 0,
    read: 0,
    folders: [],
    moreFolders: false,
    options: { tags: [], customFields: [], folders: [], loading: false },
    // Ids of the chosen rows, null outside of the selection of several items
    selection: null,
    openId: 0,
    item: null,
    itemProblem: '',
    secret: '',
    starring: [],
    dialog: null,
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createSearchState()
 * @param {object} config Data written by app/core/search_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createSearchFlow (state, config, env) {
  const { texts, sessionKey } = config
  const decode = env.decodeEntities
  const client = createClient(state, config, env, ITEMS)
  const { ask, read, refuse, request, report, isOver } = client
  let searchTurn = 0
  let folderTurn = 0
  let itemTurn = 0
  let noticeTurn = 0
  let secretTimer = null
  let typing = null
  let tree = null
  let searched = ''

  // These handlers answer in plain JSON
  const askJson = async (url, type, fields = {}) => read(
    await request(() => env.post(url, { type, key: sessionKey, ...fields })),
    text => {
      const answer = JSON.parse(text)
      if (answer === null || typeof answer !== 'object') {
        throw new Error('unexpected answer')
      }
      return answer
    }
  )

  // ---------------------------------------------------------------- results

  const readPage = start => askJson(SEARCH, 'search', {
    format: 'rows',
    draw: 1,
    start,
    length: PAGE,
    'order[0][column]': SORTS[state.sort.by],
    'order[0][dir]': state.sort.reverse ? 'desc' : 'asc',
    filters: JSON.stringify(searchPayload(state.term, state.filters))
  })

  const load = async start => {
    const turn = ++searchTurn
    state.problem = ''
    state.loading = true
    try {
      const answer = await readPage(start)
      if (turn !== searchTurn) return
      const known = new Set(start === 0 ? [] : state.rows.map(row => row.id))
      const rows = answer.data.filter(row => !known.has(row.id))
      state.rows = start === 0 ? rows : [...state.rows, ...rows]
      state.total = Number(answer.recordsFiltered) || 0
      state.read = start + answer.data.length
      state.folders = answer.folders ?? []
      state.moreFolders = answer.folders_truncated === true
      state.selection = state.selection?.filter(id => state.rows.some(row => row.id === id)) ?? null
    } catch (error) {
      if (turn === searchTurn && !isOver(error)) {
        state.problem = error.message
      }
    }
    if (turn === searchTurn) {
      state.loading = false
    }
  }

  const search = async () => {
    env.clearTimeout(typing)
    searched = JSON.stringify([state.term, state.filters])
    env.remember({ term: state.term, filters: state.filters, sort: state.sort })
    closeItem()
    state.searching = hasCriteria(searchPayload(state.term, state.filters))
    if (state.searching) {
      state.selection = state.selection && []
      await load(0)
      return
    }
    searchTurn++
    Object.assign(state, {
      loading: false, problem: '', rows: [], total: 0, read: 0, folders: [], moreFolders: false, selection: null
    })
  }

  // While the user is typing, one search is enough
  const searchSoon = () => {
    env.clearTimeout(typing)
    if (JSON.stringify([state.term, state.filters]) !== searched) {
      typing = env.setTimeout(search, 300)
    }
  }

  const hasMore = () => state.read > 0 && state.read < state.total
  const loadMore = () => hasMore() && !state.loading ? load(state.read) : Promise.resolve()

  const setSort = change => {
    Object.assign(state.sort, change)
    return search()
  }
  const removeFilter = entry => {
    state.filters = withoutFilter(state.filters, entry)
    return search()
  }
  const reset = () => {
    state.term = ''
    state.filters = noFilters()
    return search()
  }

  // ---------------------------------------------------------------- choices of the filters

  const loadOptions = async () => {
    try {
      const { folder } = state.filters
      const answer = await askJson(SEARCH, 'filter_options', { selected_folder: folder?.value ?? '' })
      state.options.tags = answer.tags ?? []
      state.options.customFields = (answer.custom_fields ?? []).map(field => ({ value: Number(field.id), label: decode(field.title) }))
      // Renamed since, or no longer open to the user
      if (folder && state.filters.folder?.value === folder.value && answer.folder?.text !== folder.label) {
        state.filters.folder = answer.folder ? { value: folder.value, label: answer.folder.text } : null
        await search()
      }
    } catch (error) {
      report(error)
    }
  }

  // The server searches the folders: a large tree is never sent whole
  const findFolders = async term => {
    const turn = ++folderTurn
    state.options.loading = true
    try {
      const answer = await askJson(SEARCH, 'folder_options', { term, page: 1 })
      if (turn === folderTurn) {
        state.options.folders = (answer.results ?? []).map(folder => ({ value: Number(folder.id), label: folder.text }))
      }
    } catch (error) {
      if (turn === folderTurn) report(error)
    }
    if (turn === folderTurn) {
      state.options.loading = false
    }
  }

  // ---------------------------------------------------------------- opened item

  const hideSecret = () => {
    env.clearTimeout(secretTimer)
    state.secret = ''
  }

  function closeItem () {
    itemTurn++
    hideSecret()
    state.openId = 0
    state.item = null
    state.itemProblem = ''
  }

  const openItem = async row => {
    closeItem()
    const turn = itemTurn
    state.openId = row.id
    try {
      const data = await ask('show_details_item', {
        id: row.id,
        folder_id: row.folder,
        salt_key_required: 0,
        expired_item: row.overdue ? 1 : 0,
        restricted: '',
        page: 'find',
        rights: row.selectable ? 0 : 10
      })
      if (turn !== itemTurn) return
      if (Number(data.show_details) !== 1) {
        state.itemProblem = env.toText(data.message) || texts.not_allowed_to_see_pw
      } else if (Number(data.show_detail_option) !== 0) {
        // Its automatic deletion has just been done
        state.itemProblem = texts.not_allowed_to_see_pw_is_expired
      } else {
        state.item = {
          id: row.id,
          login: decode(data.login),
          url: decode(data.url),
          description: decode(data.description),
          tags: (data.tags ?? []).map(decode).filter(tag => tag !== ''),
          hasPassword: Number(data.pw_length) > 0 && data.item_ready !== false,
          passwordProblem: data.pwd_encryption_error ? env.toText(data.pwd_encryption_error_message) : ''
        }
      }
    } catch (error) {
      if (turn === itemTurn && !isOver(error)) {
        state.itemProblem = error.message
      }
    }
  }

  // Each call is written in the log of the item by the server, as a copy or as a display
  const askPassword = async (id, action) => {
    const answer = await ask('get_item_password', null, { item_id: id, action })
    if (answer.password_error) {
      throw new Error(env.toText(answer.password_error))
    }
    return env.fromBase64(answer.password)
  }

  const showSecret = async () => {
    const turn = itemTurn
    try {
      const secret = await askPassword(state.openId, 'at_password_shown')
      if (turn === itemTurn) {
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
      copied ? texts.vault_copied.replace('#what#', () => label) : texts.clipboard_error,
      copied && clearAfter > 0 ? texts.clipboard_will_be_cleared : ''
    )
    return copied
  }

  const copyPassword = async id => {
    try {
      const secret = await askPassword(id, 'at_password_copied')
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

  const toggleFavourite = async row => {
    if (state.starring.includes(row.id)) {
      return
    }
    state.starring.push(row.id)
    const favourite = !row.favourite
    try {
      refuse(await askJson(FAVOURITES, favourite ? 'add_fav' : 'del_fav', { id: row.id }))
      row.favourite = favourite
    } catch (error) {
      report(error)
    }
    state.starring = state.starring.filter(id => id !== row.id)
  }

  // ---------------------------------------------------------------- several items

  const setSelecting = value => {
    closeItem()
    state.selection = value ? [] : null
  }
  const toggleRow = id => {
    state.selection = state.selection.includes(id) ? state.selection.filter(other => other !== id) : [...state.selection, id]
  }
  const selectAll = value => {
    state.selection = value ? state.rows.filter(row => row.selectable).map(row => row.id) : []
  }

  const openMany = async type => {
    const items = state.rows.filter(row => state.selection?.includes(row.id))
      .map(({ id, folder, label }) => ({ id, folder, label }))
    if (items.length === 0) {
      return
    }
    state.dialog = { type, items, busy: false, problem: '', target: 0, notice: null, folders: null }
    if (type !== 'move') {
      return
    }
    const { dialog } = state
    try {
      const answer = read(await request(() => env.get('sources/tree.php', { force_refresh: 0 })), text => JSON.parse(text))
      if (!Array.isArray(answer.tree)) {
        throw new Error(texts.server_answer_error)
      }
      tree = buildFolders(answer.tree, { decode, toText: env.toText, readOnlyAccount: config.user.readOnly })
      for (const folder of tree.byId.values()) {
        if (folder.personal && folder.parent === 0) {
          folder.title = texts.vault_personal_folder
        }
      }
      dialog.folders = tree.roots
    } catch (error) {
      if (!isOver(error)) {
        dialog.problem = error.message
      }
    }
  }

  const isPersonal = id => tree?.byId.get(id)?.personal === true
  // What the move changes to who can read the items
  const audience = () => {
    const { target, items } = state.dialog
    if (!(target > 0)) return ''
    if (isPersonal(target)) return items.some(item => !isPersonal(item.folder)) ? texts.vault_personal_alone : ''
    return items.some(item => isPersonal(item.folder)) ? texts.vault_personal_shared : ''
  }

  const chooseTarget = async id => {
    const turn = ++noticeTurn
    const { dialog } = state
    Object.assign(dialog, { target: id, problem: '', notice: null })
    let notice
    try {
      notice = manyRenewalNotice(await ask('get_renewal_preview', null, {
        folder_id: id,
        ...Object.fromEntries(dialog.items.map((item, index) => [`item_ids[${index}]`, item.id])),
        context: ''
      }), texts)
    } catch (error) {
      notice = isOver(error) ? null : { text: texts.renewal_notice_unavailable, late: false }
    }
    if (turn === noticeTurn) {
      dialog.notice = notice
    }
  }

  // An action under way has an answer to show
  const closeDialog = () => {
    if (state.dialog?.busy !== true) {
      state.dialog = null
    }
  }

  const performMany = async () => {
    const { dialog } = state
    const moving = dialog.type === 'move'
    const ids = dialog.items.filter(item => !moving || item.folder !== dialog.target).map(item => item.id)
    if (dialog.busy || ids.length === 0 || (moving && !(dialog.target > 0))) {
      return
    }
    dialog.busy = true
    dialog.problem = ''
    try {
      await ask(moving ? 'mass_move_items' : 'mass_delete_items', {
        item_ids: ids.join(';'), ...(moving && { folder_id: dialog.target })
      })
      env.notify('success', moving ? texts.vault_moved : texts.vault_deleted)
    } catch (error) {
      if (isOver(error)) {
        return
      }
      if (!error.answer) {
        dialog.problem = error.message
        dialog.busy = false
        return
      }
      // The server does what it can, then answers with an error that counts the items left out
      report(error)
    }
    state.dialog = null
    await search()
    state.selection = null
  }

  return {
    start: () => {
      loadOptions()
      return search()
    },
    search,
    searchSoon,
    hasMore,
    loadMore,
    retry: () => load(state.rows.length > 0 ? state.read : 0),
    setSort,
    removeFilter,
    reset,
    findFolders,
    openItem,
    closeItem,
    showSecret,
    hideSecret,
    copy,
    copyPassword,
    toggleFavourite,
    setSelecting,
    toggleRow,
    selectAll,
    openMany,
    audience,
    chooseTarget,
    closeDialog,
    performMany,
    extendSession: client.extendSession,
    tick: client.tick
  }
}
