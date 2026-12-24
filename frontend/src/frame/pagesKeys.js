import { ref } from 'vue'
import { isMac, readKeys } from './keys.js'

/** Shortcut in use, shared by the bar and by the card that changes it. */
export const pagesKeys = ref(readKeys())

const mac = isMac(navigator.platform)

/**
 * @param {string} letter Letter
 * @returns {string} Such as "Ctrl F", or "⌘ F" on a Mac
 */
export const commandText = letter => `${mac ? '⌘' : 'Ctrl'} ${letter}`
