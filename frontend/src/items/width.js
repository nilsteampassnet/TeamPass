// Width of the folders, chosen by the user and kept by the browser.

export const USUAL_WIDTH = 272
export const SMALLEST_WIDTH = 200
const LARGEST_WIDTH = 640
const SAVED = 'tpFoldersWidth'

/**
 * @param {number} room Width of the page
 * @returns {number} Largest width that leaves enough for the list and the item
 */
export const largestWidth = room => Math.max(USUAL_WIDTH, Math.min(LARGEST_WIDTH, Math.round(room * 0.4)))

/**
 * @param {*} value Width asked for, or read back
 * @param {number} room Width of the page
 * @returns {number}
 */
export const fitWidth = (value, room) => Number.isFinite(value)
  ? Math.min(largestWidth(room), Math.max(SMALLEST_WIDTH, Math.round(value)))
  : USUAL_WIDTH

/**
 * @returns {number} Width kept by the browser, NaN without one
 */
export const readWidth = () => {
  try {
    return parseInt(window.localStorage.getItem(SAVED), 10)
  } catch (error) {
    return NaN
  }
}

/**
 * @param {number} value Width to keep
 */
export const keepWidth = value => {
  try {
    window.localStorage.setItem(SAVED, String(value))
  } catch (error) {
    // Private browsing: the width lasts as long as the page
  }
}
