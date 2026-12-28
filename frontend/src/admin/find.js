// What the palette finds, and in which order.
// Nothing here touches the DOM nor the server, so the tests run in Node.
import { plain } from './pages.js'

/** Lines shown at most in a group: beyond, one more word finds better than a longer list. */
export const MOST = 8

const wordsOf = term => plain(term).split(/\s+/).filter(Boolean)

/**
 * Prepares lines once, so that each key pressed only compares.
 *
 * @param {Array<{label: string, suffix?: string, description?: string, words?: string, aka?: Array<string>}>} rows Lines. Not shown: `words` only finds them, `aka` are other names, as good as the label
 * @returns {Array<object>}
 */
export const findable = rows => rows.map(row => ({
  row, name: plain(row.label), others: [row.suffix, ...(row.aka ?? [])].filter(Boolean).map(plain), text: plain([row.label, row.suffix, row.description, row.words, ...(row.aka ?? [])].filter(Boolean).join(' '))
}))

/** How well a line answers, 0 for the best. Null when a word is missing. */
const rankOf = ({ name, others, text }, words, whole) => {
  if (!words.every(word => text.includes(word))) return null
  if (name === whole || others.includes(whole)) return 0
  if (name.startsWith(whole)) return 1
  const starts = name.split(/[^\p{L}\p{N}]+/u)
  if (others.some(other => other.startsWith(whole)) || words.every(word => starts.some(start => start.startsWith(word)))) return 2
  return words.every(word => name.includes(word)) ? 3 : 4
}

/**
 * Lines that answer what is typed. The group of the best answer comes first.
 *
 * @param {Array<{id: string, label: string, first?: boolean, rows: Array<object>}>} groups Groups, their lines from findable(). `first`: shown before anything is typed
 * @param {string} term What is typed
 * @returns {Array<{id: string, label: string, items: Array<object>}>}
 */
export function find (groups, term) {
  const words = wordsOf(term)
  if (words.length === 0) return groups.filter(({ first, rows }) => first && rows.length).map(({ id, label, rows }) => ({ id, label, items: rows.map(({ row }) => row) }))
  const whole = words.join(' ')
  return groups.map(({ id, label, rows }) => {
    const found = rows.map(entry => ({ row: entry.row, rank: rankOf(entry, words, whole) })).filter(({ rank }) => rank !== null).sort((one, other) => one.rank - other.rank)
    // How many there are is told when they are not all shown
    return { id, best: found[0]?.rank, label: found.length > MOST ? `${label} (${found.length})` : label, items: found.slice(0, MOST).map(({ row }) => row) }
  }).filter(({ items }) => items.length).sort((one, other) => one.best - other.best).map(({ id, label, items }) => ({ id, label, items }))
}

/**
 * Cuts a text around the words typed, whatever their case and accents.
 *
 * @param {string} text Text shown
 * @param {string} term What is typed
 * @returns {Array<{text: string, hit: boolean}>}
 */
export function pieces (text, term) {
  const letters = [...text]
  let flat = ''
  const from = []
  letters.forEach((letter, index) => { for (const unit of plain(letter).split('')) { flat += unit; from.push(index) } })
  const hits = new Set()
  for (const word of wordsOf(term)) {
    for (let at = flat.indexOf(word); at >= 0; at = flat.indexOf(word, at + word.length)) {
      for (let index = at; index < at + word.length; index++) hits.add(from[index])
    }
  }
  const parts = []
  letters.forEach((letter, index) => {
    const hit = hits.has(index)
    if (parts.at(-1)?.hit === hit) parts.at(-1).text += letter
    else parts.push({ text: letter, hit })
  })
  return parts
}
