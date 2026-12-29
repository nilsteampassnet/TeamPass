// Decisions of the strip that chooses a period: its bars, and the ones chosen.
// A moment is written as the server writes it, 2026-12-26 for a day and 2026-12-26T14 for an hour: the time zone of
// the browser never moves an event to another day. Nothing here touches the DOM nor the server, so the tests run in Node.

/** Periods offered: days up to today, or since the first event. */
export const PERIODS = ['1', '7', '30', '90', '365', 'all']
/** No bar chosen. */
export const NONE = { from: '', to: '' }

/** Pixels each part of the strip gives up when it is folded. The words about the bars go, but not the chosen days. */
export const FOLDS = { edge: 12, gap: 12, bars: 104, days: 23, help: 52 }
/** @param {boolean} isDrawn Whether there are bars @param {boolean} isChosen Whether some are chosen @returns {number} */
export const foldsOf = (isDrawn, isChosen) => FOLDS.edge * 2 + (isDrawn ? FOLDS.gap + FOLDS.bars + FOLDS.days + (isChosen ? 0 : FOLDS.help) : 0)

const DAY = 86400000
const timeOf = day => Date.UTC(day.slice(0, 4), day.slice(5, 7) - 1, day.slice(8, 10))
const dayAt = time => new Date(time).toISOString().slice(0, 10)

/** @param {string} day Day @param {number} n Days after it, before it when negative @returns {string} */
export const shiftDay = (day, n) => dayAt(timeOf(day) + n * DAY)

/** @param {{from: string, to: string}} period Days @returns {number} How many, both ends included */
export const lengthOf = ({ from, to }) => Math.round((timeOf(to) - timeOf(from)) / DAY) + 1

/**
 * @param {string} id One of PERIODS
 * @param {string} today Day of the server
 * @param {string} oldest First day that holds something
 * @returns {{id: string, from: string, to: string}}
 */
export const periodOf = (id, today, oldest) => ({ id, from: id === 'all' ? (oldest < today ? oldest : today) : shiftDay(today, 1 - Number(id)), to: today })

/**
 * Two days written by hand, in any order.
 *
 * @param {string} from Day
 * @param {string} to Day
 * @returns {{id: string, from: string, to: string}|null} Null while one of them is missing
 */
export function between (from, to) {
  const isDay = day => /^[12]\d{3}-\d{2}-\d{2}$/.test(day)
  return isDay(from) && isDay(to) ? { id: '', from: from < to ? from : to, to: from < to ? to : from } : null
}

/**
 * Same length, just before or just after.
 *
 * @param {{from: string, to: string}} period Days
 * @param {number} way -1 or 1
 * @param {string} today Nothing is later
 * @returns {{id: string, from: string, to: string}}
 */
export function slide (period, way, today) {
  const n = lengthOf(period)
  const to = shiftDay(period.to, way * n)
  const last = to > today ? today : to
  return { id: '', from: shiftDay(last, 1 - n), to: last }
}

/** @param {{from: string, to: string}} period Days @returns {'hour'|'day'|'week'|'month'|'year'} What a bar stands for: never too many of them */
export function grainOf (period) {
  const n = lengthOf(period)
  return n <= 2 ? 'hour' : n <= 62 ? 'day' : n <= 370 ? 'week' : n <= 2200 ? 'month' : 'year'
}

/**
 * Bars of a period. The first and the last ones stop where it does.
 *
 * @param {{from: string, to: string}} period Days
 * @returns {Array<{from: string, to: string}>} First and last moment of each bar
 */
export function barsOf (period) {
  const grain = grainOf(period)
  const bars = []
  for (let from = period.from; from <= period.to; from = shiftDay(bars.at(-1).to.slice(0, 10), 1)) {
    if (grain === 'hour') {
      for (let hour = 0; hour < 24; hour++) bars.push({ from: `${from}T${String(hour).padStart(2, '0')}`, to: `${from}T${String(hour).padStart(2, '0')}` })
      continue
    }
    const to = {
      day: () => from,
      // A week starts on Monday
      week: () => shiftDay(from, (7 - new Date(timeOf(from)).getUTCDay()) % 7),
      month: () => dayAt(Date.UTC(from.slice(0, 4), Number(from.slice(5, 7)), 0)),
      year: () => from.slice(0, 4) + '-12-31'
    }[grain]()
    bars.push({ from, to: to < period.to ? to : period.to })
  }
  return bars
}

/** @param {string} moment Day and hour, 2026-12-26 14:05 @param {{from: string, to: string}} span First and last moment, '' for no limit @returns {boolean} */
export function isIn (moment, { from, to }) {
  if (from === '') return true
  const key = moment.replace(' ', 'T')
  return moment !== '' && key.slice(0, from.length) >= from && key.slice(0, to.length) <= to
}

/** @param {Array<{from: string, to: string}>} bars Bars @param {Array<string>} moments When things happened @returns {Array<{n: number}>} How many in each bar */
export function countIn (bars, moments) {
  const counts = bars.map(() => ({ n: 0 }))
  for (const moment of moments) {
    const at = bars.findIndex(bar => isIn(moment, bar))
    if (at >= 0) counts[at].n++
  }
  return counts
}

/** @param {{from: string, to: string}} bar Bar @param {{from: string, to: string}} span Bars chosen @returns {boolean} It is one of them */
export const isChosen = (bar, span) => span.from !== '' && bar.from >= span.from && bar.to <= span.to

/** @param {Array<{from: string, to: string}>} bars Bars @param {number} one Rank @param {number} other Rank @returns {{from: string, to: string}} From one to the other */
export const stretch = (bars, one, other) => ({ from: bars[Math.min(one, other)].from, to: bars[Math.max(one, other)].to })

/**
 * A period or a bar, as it is read.
 *
 * @param {object} texts Texts of the page
 * @param {{from: string, to: string}} span First and last moment
 * @param {string} [language] Language of the page
 * @returns {string}
 */
export function tell (texts, { from, to }, language) {
  const read = (moment, options) => new Date(timeOf(moment)).toLocaleDateString(language, { timeZone: 'UTC', ...options })
  const day = moment => read(moment, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' })
  const ends = (one, other) => texts.pilot_logs_from_to.replace('#from#', () => one).replace('#to#', () => other)
  if (from.length > 10) {
    const next = String(Number(to.slice(11)) + 1).padStart(2, '0') + ':00'
    return from.slice(0, 10) === to.slice(0, 10) ? `${day(from)}, ${from.slice(11)}:00 – ${next}` : ends(`${day(from)}, ${from.slice(11)}:00`, `${day(to)}, ${next}`)
  }
  if (from === to) return day(from)
  const isMonth = from.endsWith('-01') && from.slice(0, 7) === to.slice(0, 7) && shiftDay(to, 1).endsWith('-01')
  return isMonth ? read(from, { month: 'long', year: 'numeric' }) : ends(...[from, to].map(moment => read(moment, { day: 'numeric', month: 'short', year: 'numeric' })))
}

/** @param {{from: string}} bar Bar @param {string} grain What it stands for @param {string} [language] Language @returns {string} Its name under the strip */
export const shortOf = ({ from }, grain, language) => grain === 'hour'
  ? from.slice(11) + ':00'
  : new Date(timeOf(from)).toLocaleDateString(language, { timeZone: 'UTC', ...{ month: { month: 'short', year: '2-digit' }, year: { year: 'numeric' } }[grain] ?? { day: 'numeric', month: 'short' } })
