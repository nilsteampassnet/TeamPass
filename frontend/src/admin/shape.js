// Decisions of the pages that make an instance look like the organisation it belongs to.
// Nothing here touches the DOM nor the server, so the tests run in Node.
import { plain } from './pages.js'

/** Files that can be imported, as frontend/src/import names them. */
export const SOURCES = ['csv', 'keepass', 'bitwarden', 'lastpass', '1password', 'keepassxc']

/** Longest side of an image once sent, in pixels. */
export const SIDES = { logo: 640, background: 2200 }

/**
 * @param {string} value Name of an image of the folder, or an address
 * @param {Array<{name: string, url: string}>} images Images of the folder
 * @returns {string} Address to draw, '' when there is none
 */
export const imageOf = (value, images) => value === '' ? '' : images.find(({ name }) => name === value)?.url ?? (/^(https?:\/\/|\.{0,2}\/)/i.test(value) ? value : '')

/**
 * @param {number} width Pixels
 * @param {number} height Pixels
 * @param {number} most Longest side
 * @returns {{width: number, height: number}} Never larger than the image
 */
export const fitted = (width, height, most) => {
  const scale = Math.min(1, most / Math.max(width, height, 1))
  return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) }
}

/**
 * @param {Array<number>} ids Ids in order
 * @param {number} id The one moved
 * @param {number} to Its new rank
 * @returns {Array<number>}
 */
export const moved = (ids, id, to) => {
  const others = ids.filter(one => one !== id)
  others.splice(Math.max(0, Math.min(others.length, to)), 0, id)
  return others
}

/** A field before anything is chosen. */
export const newField = () => ({ id: 0, name: '', kind: 'text', must: false, hidden: false, sealed: true, roles: [], nobody: false, pattern: '', items: 0 })

/**
 * @param {object} field Field as it is stored
 * @param {object} draft The same, changed
 * @returns {boolean}
 */
export const isSameField = (field, draft) => ['name', 'kind', 'must', 'hidden', 'sealed', 'nobody', 'pattern'].every(key => field[key] === draft[key]) &&
  field.roles.length === draft.roles.length && field.roles.every(id => draft.roles.includes(id))

/**
 * @param {string} pattern Regular expression
 * @returns {boolean} The browsers can read it: they are the ones that check the field
 */
export const isPattern = pattern => {
  try {
    return Boolean(new RegExp(pattern))
  } catch {
    return false
  }
}

/**
 * @param {Array<{id: number, depth: number}>} folders All of them, in the order of the tree
 * @param {number} id A folder
 * @returns {Array<number>} This folder and the ones below it
 */
export const branchOf = (folders, id) => {
  const at = folders.findIndex(folder => folder.id === id)
  if (at < 0) return []
  const end = folders.findIndex((folder, index) => index > at && folder.depth <= folders[at].depth)
  return folders.slice(at, end < 0 ? undefined : end).map(folder => folder.id)
}

/** Keep the initial selection for concurrent edits and each switch for the lifetime of the draft. */
export const groupDraft = group => ({
  id: group?.id ?? 0,
  name: group?.name ?? '',
  originalFolders: group?.folders ?? [],
  folders: new Set(group?.folders),
  inheritFolders: new Set(group?.inheritFolders)
})

/** Only an explicitly selected folder can keep a rule on save. */
export const groupChange = ({ id, name, originalFolders, folders, inheritFolders }) => ({
  do: 'group', id, name, originalFolders, folders: [...folders],
  inheritFolders: [...inheritFolders].filter(folder => folders.has(folder))
})

/**
 * Settings that answer what is typed: every word has to be found, in any order.
 *
 * @param {Array<{text: string}>} list Settings, `text` being what is searched
 * @param {string} term What is typed
 * @returns {Array<object>}
 */
export const findSettings = (list, term) => {
  const words = plain(term).split(/\s+/).filter(Boolean)
  return list.filter(({ text }) => words.every(word => plain(text).includes(word)))
}
