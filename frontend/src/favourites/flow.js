// Data and decisions of the favourites page: list, filter, order, copies, removal.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'

const FAVOURITES = 'sources/favourites.queries.php'
const ITEMS = 'sources/items.queries.php'
const UNDO_DELAY = 8000

export const SORTS = ['recent', 'label', 'folder', 'used']

const compare = (a, b) => a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true })
const ORDERS = {
  recent: (a, b) => b.added - a.added,
  label: (a, b) => compare(a.label, b.label),
  folder: (a, b) => compare(a.folder, b.folder) || compare(a.label, b.label),
  used: (a, b) => b.used - a.used || b.views - a.views
}
// "electricite" finds "Électricité"
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

/**
 * @param {Array<object>} items Favourites that can be opened
 * @param {string} term Every word must be found
 * @param {string} sort One of SORTS
 * @returns {Array<object>} The matching ones, in order
 */
export function arrange (items, term, sort) {
  const words = fold(term).split(/\s+/).filter(Boolean)
  return items
    .filter(item => {
      const text = fold([item.label, item.login, item.url, item.description, item.folder, ...item.tags].join(' '))
      return words.every(word => text.includes(word))
    })
    .sort(ORDERS[sort])
}

/**
 * @param {Array<object>} items In order
 * @returns {Array<{id: number, title: string, items: Array<object>}>} One group for each folder, in the order they appear
 */
export function groupByFolder (items) {
  const groups = new Map()
  for (const item of items) {
    if (!groups.has(item.folderId)) {
      groups.set(item.folderId, { id: item.folderId, title: item.folder, items: [] })
    }
    groups.get(item.folderId).items.push(item)
  }
  return [...groups.values()]
}

const readItem = raw => ({
  id: Number(raw.id),
  label: raw.label,
  description: raw.description,
  login: raw.login,
  url: raw.url,
  folderId: Number(raw.folder_id),
  folder: raw.folder,
  icon: raw.icon,
  personal: Number(raw.perso) === 1,
  tags: raw.tags,
  expired: Number(raw.expired) === 1,
  added: Number(raw.added_at),
  used: Number(raw.last_used),
  views: Number(raw.views)
})

/**
 * @param {object} config Data written by app/core/favourites_v2.php
 * @param {object} saved Display kept by the browser, shared with the classic page
 * @returns {object} State of the page, to make reactive
 */
export function createFavouritesState (config, saved = {}) {
  return {
    term: '',
    sort: SORTS.includes(saved.sort) ? saved.sort : SORTS[0],
    view: saved.view === 'list' ? 'list' : 'grid',
    grouped: saved.group === '1',
    loaded: false,
    problem: '',
    items: [],
    // Deleted items, or items the user can no longer read: only their id and their date are known
    unavailable: [],
    showUnavailable: false,
    cleaning: false,
    // The only password on display, hidden again after a while
    secret: { id: 0, value: '' },
    busy: [],
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createFavouritesState()
 * @param {object} config Data written by app/core/favourites_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createFavouritesFlow (state, config, env) {
  const { texts, sessionKey } = config
  const client = createClient(state, config, env, ITEMS)
  const { ask, read, refuse, request, report, isOver } = client
  let loadTurn = 0
  let secretTurn = 0
  let secretTimer = null

  // This handler answers in plain JSON
  const askFavourites = async (type, fields = {}) => refuse(read(
    await request(() => env.post(FAVOURITES, { type, key: sessionKey, ...fields })),
    text => {
      const answer = JSON.parse(text)
      if (answer === null || typeof answer !== 'object') {
        throw new Error('unexpected answer')
      }
      return answer
    }
  ))

  const load = async () => {
    const turn = ++loadTurn
    state.problem = ''
    try {
      const answer = await askFavourites('get_favorites')
      if (turn !== loadTurn) return
      state.items = answer.items.map(readItem)
      state.unavailable = answer.unavailable_items.map(({ id, added_at: added }) => ({ id: Number(id), added: Number(added) }))
      state.showUnavailable = state.showUnavailable && state.unavailable.length > 0
      state.loaded = true
    } catch (error) {
      if (turn !== loadTurn || isOver(error)) return
      if (state.loaded) {
        report(error)
      } else {
        state.problem = error.message
      }
    }
  }

  const setDisplay = change => {
    Object.assign(state, change)
    env.remember({ sort: state.sort, view: state.view, group: state.grouped ? '1' : '0' })
  }

  const hideSecret = () => {
    secretTurn++
    env.clearTimeout(secretTimer)
    state.secret = { id: 0, value: '' }
  }

  // Each call is written in the log of the item by the server, as a copy or as a display.
  // An empty password is told to the user.
  const askPassword = async (id, action) => {
    const answer = await ask('get_item_password', null, { item_id: id, action })
    if (answer.password_error) {
      throw new Error(env.toText(answer.password_error))
    }
    const secret = env.fromBase64(answer.password)
    if (secret === '') {
      env.notify('info', texts.password_is_empty)
    }
    return secret
  }

  const toggleSecret = async id => {
    const shown = state.secret.id === id
    hideSecret()
    if (shown) return
    const turn = secretTurn
    try {
      const value = await askPassword(id, 'at_password_shown')
      if (turn === secretTurn && value !== '') {
        state.secret = { id, value }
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
      return secret !== '' && await copy(secret, texts.index_password, true)
    } catch (error) {
      report(error)
      return false
    }
  }

  // One change at a time for an item
  const change = async (id, action) => {
    if (state.busy.includes(id)) return
    state.busy.push(id)
    try {
      await action()
    } catch (error) {
      report(error)
    }
    state.busy = state.busy.filter(other => other !== id)
  }

  const restore = id => change(id, async () => {
    await askFavourites('add_fav', { id })
    env.notify('success', texts.favorites_restored)
    await load()
  })

  const remove = id => change(id, async () => {
    await askFavourites('del_fav', { id })
    // A list asked before the removal still holds the item
    loadTurn++
    if (state.secret.id === id) hideSecret()
    const readable = state.items.some(item => item.id === id)
    state.items = state.items.filter(item => item.id !== id)
    state.unavailable = state.unavailable.filter(item => item.id !== id)
    state.showUnavailable = state.showUnavailable && state.unavailable.length > 0
    // The server refuses to add an item that cannot be read
    if (readable) {
      env.notify('info', texts.favorites_removed, texts.favorites_undo, () => restore(id), UNDO_DELAY)
    } else {
      env.notify('info', texts.favorites_removed)
    }
  })

  const cleanUp = async () => {
    if (state.cleaning) return
    state.cleaning = true
    try {
      await askFavourites('cleanup_unavailable')
      loadTurn++
      state.unavailable = []
      state.showUnavailable = false
      env.notify('success', texts.favorites_cleanup_done)
    } catch (error) {
      report(error)
    }
    state.cleaning = false
  }

  return {
    load,
    setDisplay,
    toggleSecret,
    copy,
    copyPassword,
    remove,
    restore,
    cleanUp,
    extendSession: client.extendSession,
    tick: client.tick
  }
}
