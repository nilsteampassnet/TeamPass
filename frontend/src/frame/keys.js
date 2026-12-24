// Keyboard shortcuts of the new pages. The one that opens the panorama is chosen by the user and
// kept by the browser: a keyboard belongs to a computer, not to an account.

/** Opens and closes the panorama until the user chooses something else. */
export const USUAL_KEYS = 'Alt+P'
// F5, F11 and F12 belong to the browser, F1 to its help
const FUNCTION_KEYS = ['F2', 'F3', 'F4', 'F6', 'F7', 'F8', 'F9', 'F10']
const SAVED = 'tpPagesKeys'

/**
 * @param {string} platform navigator.platform
 * @returns {boolean} Whether the keyboard has a Command key
 */
export const isMac = platform => /Mac|iPhone|iPad/.test(platform)

/**
 * @param {KeyboardEvent} event Key pressed
 * @param {string} letter Letter
 * @param {string} platform navigator.platform
 * @returns {boolean} Whether it is Ctrl, or Command on a Mac, with this letter alone
 */
export const isCommand = (event, letter, platform) => (isMac(platform) ? event.metaKey && !event.ctrlKey : event.ctrlKey && !event.metaKey) &&
  !event.altKey && !event.shiftKey && event.key?.toLowerCase() === letter

/**
 * @param {KeyboardEvent} event Key pressed
 * @returns {string} Such as "Alt+Shift+P" or "F2", '' for keys that cannot be a shortcut
 */
export function keysOf (event) {
  if (event.ctrlKey || event.metaKey || event.getModifierState?.('AltGraph')) {
    return ''
  }
  if (FUNCTION_KEYS.includes(event.key)) {
    return event.altKey || event.shiftKey ? '' : event.key
  }
  // With Alt, a Mac writes another character: the name of the key is used then
  const letter = /^[a-z0-9]$/i.test(event.key ?? '') ? event.key : /^(?:Key|Digit)([A-Z0-9])$/.exec(event.code ?? '')?.[1]
  return event.altKey && letter ? `Alt+${event.shiftKey ? 'Shift+' : ''}${letter.toUpperCase()}` : ''
}

/**
 * @param {*} saved Value read back, whatever it holds
 * @returns {string}
 */
export const restoreKeys = saved => FUNCTION_KEYS.includes(saved) || /^Alt\+(?:Shift\+)?[A-Z0-9]$/.test(saved ?? '') ? saved : USUAL_KEYS

/**
 * @returns {string} Shortcut kept by the browser, or the usual one
 */
export const readKeys = () => {
  try {
    return restoreKeys(window.localStorage.getItem(SAVED))
  } catch (error) {
    return USUAL_KEYS
  }
}

/**
 * @param {string} keys Shortcut to keep
 */
export const saveKeys = keys => {
  try {
    window.localStorage.setItem(SAVED, keys)
  } catch (error) {
    // Private browsing: the shortcut lasts as long as the page
  }
}
