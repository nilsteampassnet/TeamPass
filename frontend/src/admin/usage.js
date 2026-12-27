// Decisions of the page that tells what the vault is used for.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { isChosen, slide } from './timeline.js'

/** What is counted, the first one being shown first. Same list as PILOT_USAGE_KINDS, pilot_usage_logic.php. */
export const KINDS = [
  { id: 'open', icon: 'i-lucide-eye' },
  { id: 'copy', icon: 'i-lucide-copy' },
  { id: 'show', icon: 'i-lucide-text-cursor' },
  { id: 'make', icon: 'i-lucide-plus' }
]
/** Lines of a rank drawn at first. */
export const FIRST = 6

/**
 * First day of the period before, of the same length.
 *
 * @param {{from: string, to: string}} period Days
 * @param {string} today Day of the server
 * @param {string} oldest First day that holds something
 * @returns {string} '' when the log does not go back that far: a part of it would compare nothing
 */
export function beforeOf (period, today, oldest) {
  const { from } = slide(period, -1, today)
  return from < oldest ? '' : from
}

/** @param {Array<Object<string, number>>} bars Numbers of each bar @param {string} kind One of KINDS @returns {number} */
export const totalOf = (bars, kind) => bars.reduce((sum, bar) => sum + (bar[kind] ?? 0), 0)

/** @param {number} now Number @param {number} before Same, for the period before @returns {number|null} Change in percent, null when it means nothing */
export const changeOf = (now, before) => before > 0 ? Math.round((now - before) / before * 100) : null

/** Times the period before from which a percentage says nothing any more. */
export const MANY = 3

/** @param {number} part Part @param {number} all Whole @returns {number} In percent */
export const shareOf = (part, all) => all > 0 ? Math.round(part / all * 100) : 0

/**
 * What is on the page, as lines of a file.
 *
 * @param {object} usage From the server
 * @param {Array<{from: string, to: string}>} drawn Bars of the period
 * @param {{from: string, to: string}} span Bars chosen, '' for all
 * @param {string} kind What the ranks count
 * @param {{kinds: Object<string, string>, period: string, who: string, items: string}} names Names of the kinds and of the parts
 * @returns {Array<Array<string|number>>} Part, name, detail, what is counted, number
 */
export function linesOf (usage, drawn, span, kind, names) {
  const dates = drawn.flatMap((bar, index) => span.from !== '' && !isChosen(bar, span)
    ? []
    : KINDS.map(({ id }) => [names.period, bar.from.replace('T', ' '), bar.to.replace('T', ' '), names.kinds[id], usage.bars[index]?.[id] ?? 0]))
  const ranks = (part, list) => list.map(({ name, more, n }) => [part, name, more, names.kinds[kind], n])
  return [...dates, ...ranks(names.who, usage.who), ...ranks(names.items, usage.items)]
}
