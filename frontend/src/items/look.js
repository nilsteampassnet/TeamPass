// Colours and icon of a folder, for every page that draws one.

/** Same names as FOLDER_COLORS of app/sources/folder_list_logic.php: palettes of Tailwind CSS. */
export const FOLDER_COLORS = [
  'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue', 'indigo',
  'violet', 'purple', 'fuchsia', 'pink', 'rose'
]

/**
 * @param {string} color Colour of a folder
 * @returns {object} Attributes that draw a text or an icon with it, none for the usual colour
 */
export const tint = color => FOLDER_COLORS.includes(color)
  ? { class: 'text-(--tint) dark:text-(--tint-dark)', style: { '--tint': `var(--color-${color}-600)`, '--tint-dark': `var(--color-${color}-400)` } }
  : {}

/**
 * @param {string} color Colour of a folder
 * @returns {object} The style of tint(), with the main colour of the page for the usual one
 */
export const tintStyle = color => tint(color).style ?? { '--tint': 'var(--ui-primary)', '--tint-dark': 'var(--ui-primary)' }

// An item has no colour of its own: its number gives it one, always the same. No red: it would tell a problem
const ITEM_COLORS = ['blue', 'violet', 'orange', 'emerald', 'fuchsia', 'cyan', 'amber']

/**
 * @param {number} id Item or user
 * @returns {string} Its colour, for tint()
 */
export const colorOf = id => ITEM_COLORS[id % ITEM_COLORS.length]

/**
 * @param {string} icon Icon of a folder
 * @returns {string} The same, or '' for the default one
 */
export function chosenIcon (icon) {
  return /^(?:fas|fa-solid) fa-folder$/.test(icon) ? '' : icon
}
