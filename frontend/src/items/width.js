// Widths of the folders and of the list, chosen by the user and kept by the browser.

const FOLDERS = { saved: 'tpFoldersWidth', usual: 272, smallest: 200 }
const LARGEST_FOLDERS = 640
const LIST = { saved: 'tpListWidth', usual: 384, smallest: 304 }
const SMALLEST_DETAIL = 360

/**
 * @param {number} room Width of the page
 * @returns {{saved: string, usual: number, smallest: number, largest: number}}
 */
export const foldersLimits = room => ({
  ...FOLDERS, largest: Math.max(FOLDERS.usual, Math.min(LARGEST_FOLDERS, Math.round(room * 0.4)))
})

/**
 * @param {number} room Width of the page
 * @param {number} folders Width of the folders
 * @returns {{saved: string, usual: number, smallest: number, largest: number}} The item keeps enough room
 */
export const listLimits = (room, folders) => ({
  ...LIST, largest: Math.max(LIST.smallest, room - folders - SMALLEST_DETAIL)
})

/**
 * @param {*} value Width asked for, or read back
 * @param {{usual: number, smallest: number, largest: number}} limits
 * @returns {number}
 */
export const fitWidth = (value, { usual, smallest, largest }) =>
  Math.min(largest, Math.max(smallest, Number.isFinite(value) ? Math.round(value) : usual))

/**
 * @param {{saved: string}} limits
 * @returns {number} Width kept by the browser, NaN without one
 */
export const readWidth = ({ saved }) => {
  try {
    return parseInt(window.localStorage.getItem(saved), 10)
  } catch (error) {
    return NaN
  }
}

/**
 * @param {{saved: string}} limits
 * @param {number} value Width to keep
 */
export const keepWidth = ({ saved }, value) => {
  try {
    window.localStorage.setItem(saved, String(value))
  } catch (error) {
    // Private browsing: the width lasts as long as the page
  }
}
