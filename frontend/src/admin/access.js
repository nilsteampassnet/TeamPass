// What an account can do through the API.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { fill } from './flow.js'

/** What an account can do through the API, in the order the server writes it (PILOT_API_RIGHTS). The last one is not a right: it asks for a PIN. */
export const API_RIGHTS = ['read', 'create', 'update', 'delete', 'pin']

/**
 * @param {object} texts Texts of the page
 * @param {{open: boolean, rights: string|null}} person Somebody
 * @param {string|undefined} language Language of the page
 * @returns {string} What somebody can do through the API
 */
export function sayAccess (texts, { open, rights }, language) {
  if (rights === null) return texts.pilot_may_not_yet
  if (!open) return texts.pilot_may_not
  const words = API_RIGHTS.slice(0, -1).filter((right, at) => rights[at] === '1').map(right => texts['pilot_may_' + right])
  const said = words.length ? fill(texts.pilot_may, { what: new Intl.ListFormat(language).format(words) }) : texts.pilot_may_do_nothing
  return said + (rights.at(-1) === '1' ? texts.pilot_may_with_pin : '')
}
