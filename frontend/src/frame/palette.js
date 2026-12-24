// Palette: one field that searches the pages, the items, the folders and the knowledge base.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient } from '../shared/client.js'
import { ICONS, findPages, pageAddress } from './panorama.js'

const PALETTE = 'sources/palette.queries.php'
const TYPING = 200
const SHORTEST_TERM = 2

/**
 * @returns {object} State of a closed palette
 */
export const createPaletteState = () => ({ open: false, term: '', groups: [], chosen: 0, searching: false })

/**
 * @param {object} state Reactive state, from createPaletteState()
 * @param {object} config Data written by the server, with its `frame` (uiV2Frame())
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the palette
 */
export function createPalette (state, config, env) {
  const { texts: words, menu } = config.frame
  const pages = (menu ?? []).flat()
  const { ask, report } = createClient({ sessionLeft: 0 }, config, env, PALETTE)
  const text = value => env.decodeEntities(value)
  let typing = null
  let turn = 0

  const show = (answer = {}) => {
    const term = state.term.trim()
    const groups = [
      {
        name: words.items,
        rows: (answer.items ?? []).map(row => ({
          icon: 'i-lucide-key-round',
          label: text(row.label),
          detail: [text(row.login), text(row.path)].filter(Boolean).join(' · '),
          address: pageAddress('items', { group: row.folder_id, id: row.id }),
          local: ['openItem', { id: Number(row.id), folder: Number(row.folder_id) }]
        }))
      },
      {
        name: words.folders,
        rows: (answer.folders ?? []).map(row => ({
          icon: 'i-lucide-folder',
          label: text(row.title),
          detail: text(row.path),
          address: pageAddress('items', { group: row.id }),
          local: ['openFolder', Number(row.id)]
        }))
      },
      {
        name: words.kb_menu,
        rows: (answer.kb ?? []).map(row => ({
          icon: 'i-lucide-book-open', label: text(row.label), detail: row.excerpt || text(row.category), address: pageAddress('kb', { id: row.id })
        }))
      },
      {
        name: words.palette_pages,
        // Every page while nothing is typed
        rows: (term === '' ? pages : findPages(pages, term)).map(({ page, label }) => ({ icon: ICONS[page], label, detail: '', address: pageAddress(page) }))
      }
    ].filter(group => group.rows.length > 0)
    let index = 0
    state.groups = groups.map(group => ({ ...group, rows: group.rows.map(row => ({ ...row, index: index++ })) }))
    state.chosen = 0
  }

  const search = async mine => {
    try {
      const answer = await ask('palette_search', null, { term: state.term.trim() })
      if (mine !== turn) return
      show(answer)
    } catch (error) {
      if (mine !== turn) return
      show()
      report(error)
    }
    state.searching = false
  }

  const type = term => {
    state.term = term
    env.clearTimeout(typing)
    const mine = ++turn
    // The pages are known already
    show()
    state.searching = term.trim().length >= SHORTEST_TERM
    if (state.searching) {
      typing = env.setTimeout(() => search(mine), TYPING)
    }
  }

  const rows = () => state.groups.flatMap(group => group.rows)

  const move = step => {
    const { length } = rows()
    if (length > 0) {
      state.chosen = (state.chosen + step + length) % length
    }
  }

  return {
    type,
    move,
    open: () => {
      type('')
      state.open = true
    },
    // What is being searched is no longer awaited
    close: () => {
      env.clearTimeout(typing)
      turn++
      state.searching = false
      state.open = false
    }
  }
}
