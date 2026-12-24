// Panorama: every page the user can open, with what deserves attention on each of them.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient } from '../shared/client.js'
import { fold } from '../shared/text.js'

const MAIN = 'sources/main.queries.php'
const ITEMS = 'sources/items.queries.php'
const RENEWAL = 'sources/expired.datatables.php'
const DASHBOARD = 'sources/dashboard.queries.php'
const KB = 'sources/kb.queries.php'
const SEARCH = 'sources/search.queries.php'
const DAY = 86400
const COUNT_LIFE = 600000
const TYPING = 300
const SHORTEST_TERM = 2
const FOUND = 8

/** Pages drawn as tiles, in their order. The others are links under them. */
export const TILES = ['items', 'utilities.renewal', 'dashboard', 'favourites', 'kb', 'search', 'import', 'export']

export const ICONS = {
  items: 'i-lucide-key-round',
  profile: 'i-lucide-user-round',
  search: 'i-lucide-search',
  favourites: 'i-lucide-star',
  'utilities.renewal': 'i-lucide-calendar-clock',
  kb: 'i-lucide-book-open',
  suggestion: 'i-lucide-lightbulb',
  dashboard: 'i-lucide-shield-check',
  import: 'i-lucide-upload',
  export: 'i-lucide-download',
  lapr_endpoints: 'i-lucide-server',
  lapr_accounts: 'i-lucide-server-cog',
  lapr_policies: 'i-lucide-refresh-cw',
  users: 'i-lucide-users',
  roles: 'i-lucide-id-card',
  folders: 'i-lucide-folder-cog',
  reviews: 'i-lucide-clipboard-check',
  'utilities.database': 'i-lucide-database',
  'utilities.deletion': 'i-lucide-trash-2',
  'utilities.logs': 'i-lucide-scroll-text'
}

/**
 * @param {string} name Page
 * @param {object} more Other parameters of the address
 * @returns {string}
 */
export const pageAddress = (name, more = {}) => 'index.php?' + new URLSearchParams({ page: name, ...more })

/**
 * @param {Array<{page: string, label: string}>} pages Pages of the user
 * @param {string} term What is typed
 * @returns {Array<{page: string, label: string}>} Those whose name holds every word
 */
export function findPages (pages, term) {
  const parts = fold(term).split(/\s+/).filter(Boolean)
  return parts.length === 0 ? [] : pages.filter(({ label }) => parts.every(word => fold(label).includes(word)))
}

/**
 * @param {number} score Security score, from 0 to 100
 * @returns {string} From red to green
 */
export const scoreColor = score => `hsl(${Math.round(score * 1.2)} 80% 38%)`

/**
 * @returns {object} State of a closed panorama
 */
export const createPanoramaState = () => ({
  open: false,
  term: '',
  found: [],
  searching: false,
  generating: false,
  // Passwords to renew now, shown next to the name of the page
  expired: 0,
  // What the tiles show, once read: a tile without it is a plain link
  recent: null,
  favourites: null,
  renewal: null,
  score: null,
  article: null,
  // Names of those being read
  reading: []
})

/**
 * @param {object} state Reactive state, from createPanoramaState()
 * @param {object} config Data written by the server, with its `frame` (uiV2Frame())
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the panorama
 */
export function createPanorama (state, config, env) {
  const { texts: words, settings, menu } = config.frame
  const pages = (menu ?? []).flat()
  const has = page => pages.some(entry => entry.page === page)
  const client = createClient({ sessionLeft: 0 }, config, env, MAIN)
  const { ask, read, refuse, request, report } = client
  const opened = env.now()
  let typing = null
  let turn = 0

  // The clock of the browser may be wrong: only the time spent on the page is read from it
  const now = () => config.serverTime + Math.floor((env.now() - opened) / 1000)

  // Some handlers answer in plain JSON
  const askPlain = async (url, fields) => refuse(read(await request(() => env.post(url, fields)), text => {
    const answer = JSON.parse(text)
    if (answer === null || typeof answer !== 'object') {
      throw new Error('unexpected answer')
    }
    return answer
  }))

  // ---------------------------------------------------------------- tiles

  const readItems = async scope => {
    const answer = await askPlain(MAIN, {
      type: 'refresh_list_items_seen',
      type_category: 'action_user',
      data: env.codec.encode({ scope }, config.sessionKey),
      key: config.sessionKey
    })
    // Another list is given when the favourites are not available
    return answer.scope === scope
      ? Object.values(answer.html_json ?? {}).map(row => ({ id: Number(row.id), folder: Number(row.tree_id), label: String(row.label) }))
      : []
  }

  // The handler goes to the end of the day it is given
  const countUntil = async time => Number((await askPlain(RENEWAL, {
    format: 'rows', draw: 1, start: 0, length: 0, dateCriteria: (time - DAY + 1) * 1000
  })).recordsFiltered) || 0

  // Kept for the next page once every number of this user is known
  let numbers = {}
  const complete = ({ count, score }) => (!has('utilities.renewal') || Number.isFinite(count)) && (!has('dashboard') || Number.isFinite(score))
  const remember = value => {
    numbers = { ...numbers, ...value }
    if (complete(numbers)) {
      env.rememberCount({ user: config.user.id, at: env.now(), ...numbers })
    }
  }

  const readExpired = async () => {
    state.expired = await countUntil(now())
    remember({ count: state.expired })
    return state.expired
  }

  const readScore = async () => {
    const score = Number((await ask('get_score', null, {}, DASHBOARD)).score) || 0
    remember({ score })
    return score
  }

  const SOURCES = {
    recent: () => settings.recent ? readItems('recent') : null,
    favourites: () => has('favourites') ? readItems('starred') : null,
    renewal: async () => {
      if (!has('utilities.renewal')) return null
      const expired = await readExpired()
      return { expired, soon: Math.max(0, await countUntil(now() + settings.soonDays * DAY) - expired) }
    },
    score: () => has('dashboard') ? readScore() : null,
    article: async () => {
      if (!has('kb')) return null
      const dated = (await ask('list_kbs', {}, {}, KB)).entries
        .map(entry => ({ id: Number(entry.id), label: env.decodeEntities(entry.label), date: Number(entry.updated_at) || Number(entry.created_at) || 0 }))
      return dated.sort((left, right) => right.date - left.date)[0] ?? null
    }
  }

  const load = () => {
    state.reading = Object.keys(SOURCES)
    return Promise.all(Object.entries(SOURCES).map(async ([name, source]) => {
      try {
        state[name] = await source()
      } catch (error) {
        // The tile stays a link to its page, which tells what is wrong
        state[name] = null
      }
      state.reading = state.reading.filter(other => other !== name)
    }))
  }

  /** Numbers shown next to the name of the page: asking them every ten minutes is enough. */
  const count = async () => {
    if (!has('utilities.renewal') && !has('dashboard')) return
    const known = env.rememberedCount()
    if (known?.user === config.user.id && env.now() - known.at < COUNT_LIFE && env.now() >= known.at && complete(known)) {
      state.expired = known.count ?? 0
      state.score = known.score ?? null
      numbers = { count: known.count, score: known.score }
      return
    }
    // What could not be read is not shown
    await Promise.allSettled([
      has('utilities.renewal') && readExpired(),
      has('dashboard') && readScore().then(score => { state.score = score })
    ])
  }

  /** The page of the score knows it first. */
  const setScore = score => {
    state.score = score
    remember({ score })
  }

  // ---------------------------------------------------------------- search

  const search = async () => {
    const mine = ++turn
    try {
      const answer = await askPlain(SEARCH, {
        type: 'search',
        key: config.sessionKey,
        format: 'rows',
        draw: 1,
        start: 0,
        length: FOUND,
        'order[0][column]': 1,
        'order[0][dir]': 'asc',
        filters: JSON.stringify({ term: state.term.trim(), fields: ['label', 'login', 'url', 'tags', 'folder'] })
      })
      if (mine !== turn) return
      state.found = answer.data.map(({ id, folder, label, path }) => ({ id: Number(id), folder: Number(folder), label: String(label), path: String(path) }))
    } catch (error) {
      if (mine !== turn) return
      state.found = []
      report(error)
    }
    state.searching = false
  }

  const type = term => {
    state.term = term
    env.clearTimeout(typing)
    turn++
    state.searching = term.trim().length >= SHORTEST_TERM
    if (state.searching) {
      typing = env.setTimeout(search, TYPING)
    } else {
      state.found = []
    }
  }

  // ---------------------------------------------------------------- open and close

  const open = () => {
    state.open = true
    return load()
  }
  const close = () => {
    type('')
    state.open = false
  }

  // ---------------------------------------------------------------- clipboard

  const copy = async (value, message) => {
    const copied = await env.copy(value, settings.clipboardDelay)
    env.notify(
      copied ? 'success' : 'error',
      copied ? message : words.clipboard_error,
      copied && settings.clipboardDelay > 0 ? words.clipboard_will_be_cleared : ''
    )
    return copied
  }

  // Written in the log of the item by the server, as a copy
  const copyPassword = async id => {
    try {
      const answer = await ask('get_item_password', null, { item_id: id, action: 'at_password_copied' }, ITEMS)
      if (answer.password_error) {
        throw new Error(env.toText(answer.password_error))
      }
      const secret = env.fromBase64(answer.password)
      if (secret === '') {
        env.notify('info', words.password_is_empty)
        return false
      }
      return await copy(secret, words.vault_copied.replace('#what#', () => words.index_password))
    } catch (error) {
      report(error)
      return false
    }
  }

  const generate = async () => {
    if (state.generating) return
    state.generating = true
    try {
      const answer = await ask('generate_password', null, {
        type_category: 'action_user', size: settings.passwordLength, secure_pwd: true
      }, MAIN)
      await copy(String(answer.key), words.frame_generated)
    } catch (error) {
      report(error)
    }
    state.generating = false
  }

  return { pages, has, open, close, count, setScore, type, copyPassword, generate }
}
