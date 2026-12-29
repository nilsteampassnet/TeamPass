// Decisions of the pages that hold the evidence: the questions of the reports, the days of the logs.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { fill } from './flow.js'
import { RIGHTS, count, plain } from './pages.js'

/**
 * A report is a question. `needs` is the rule it lacks an answer without, `columns` what its table shows,
 * each one being a field of the rows. `dated`: the server is asked for a period. `when` is the date its rows are drawn
 * by, `facets` the columns they can be narrowed by. `fixed`: its rows only make sense together, in their order.
 */
export const REPORTS = [
  { id: 'access_matrix', icon: 'i-lucide-grid-3x3', columns: ['name', 'role', 'folder', 'access'], facets: ['name', 'role', 'folder', 'access'] },
  { id: 'access_changes', icon: 'i-lucide-git-compare', dated: true, when: 'date', columns: ['date', 'action', 'target', 'author'], facets: ['action', 'target', 'author'] },
  { id: 'posture_summary', icon: 'i-lucide-shield-check', fixed: true, columns: ['issue', 'items', 'percent', 'as_of'] },
  { id: 'rotation_evidence', icon: 'i-lucide-log-out', when: 'flagged_at', columns: ['label', 'folder', 'leaver', 'flagged_at', 'status'], facets: ['status', 'leaver', 'folder'] },
  { id: 'rotation_overdue', icon: 'i-lucide-calendar-clock', needs: 'rhythm', columns: ['label', 'folder', 'sla_days', 'due_at', 'days_overdue'], facets: ['folder', 'sla_days'] },
  { id: 'rotation_sla', icon: 'i-lucide-gauge', needs: 'rhythm', columns: ['folder', 'sla_days', 'items', 'covered_items', 'effective_overdue'], facets: ['sla_days'] },
  { id: 'classification', icon: 'i-lucide-tags', needs: 'labels', fixed: true, columns: ['level', 'items', 'percent'] },
  { id: 'secure_send', icon: 'i-lucide-send', dated: true, fixed: true, columns: ['indicator', 'value'] }
]
/** Rows drawn at once. */
export const ROWS = 50

/** @param {Date} date Day @returns {string} Y-m-d, in the time zone of the browser */
export const dayOf = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`

/**
 * Answer to the question of a report, in a sentence.
 *
 * @param {object} texts Texts of the page
 * @param {string} id Report
 * @param {object} answer From reports.queries.php
 * @param {{from: string, to: string}} period First and last day of a dated report, as they are read
 * @returns {string}
 */
export function answerOf (texts, id, answer, period) {
  const { rows } = answer
  const how = (test, key, more) => count(texts, 'pilot_answer_' + key, rows.filter(test).length, more)
  const different = name => new Set(rows.map(row => row[name])).size
  if (id === 'access_matrix') return fill(texts.pilot_answer_matrix, { people: count(texts, 'pilot_people', different('login')), folders: count(texts, 'pilot_answer_folders', different('folder_id')) })
  if (id === 'access_changes') return how(() => true, 'changes', period)
  if (id === 'posture_summary') {
    const [weak, unmeasured] = ['weak', 'unassessed'].map(name => rows.find(({ issue }) => issue === name)?.items ?? 0)
    return count(texts, 'pilot_answer_weak', weak, { all: answer.total_items }) + (unmeasured ? ' ' + count(texts, 'pilot_answer_unmeasured', unmeasured) : '')
  }
  if (id === 'rotation_evidence') return rows.length ? how(({ status }) => status === 'pending', 'leavers') : texts.pilot_answer_no_leaver
  if (id === 'rotation_overdue') return how(row => row.days_overdue > 0, 'late')
  if (id === 'rotation_sla') return fill(texts.pilot_answer_sla, { n: answer.folders_with_sla, all: answer.folders_total })
  // The first row counts what has no label, classification.functions.php
  if (id === 'classification') return count(texts, 'pilot_answer_labels', rows[0]?.items ?? 0, { all: answer.total_items })
  return fill(texts.pilot_answer_sent, period)
}

/**
 * How strong the passwords are and what is known of the leaks, as ranks.
 *
 * @param {object} texts Texts of the page
 * @param {{strength: Array<{id: string, name: string, n: number}>, leaks: Object<string, number>, leaks_checked: boolean}} solidity From the server
 * @param {string} [language] Language of the page
 * @returns {Array<{id: string, title: string, lines: Array<object>, note: string}>} Without the leaks when nothing ever looked for them
 */
export function solidityOf (texts, { strength, leaks, leaks_checked: isChecked }, language) {
  const all = strength.reduce((sum, { n }) => sum + n, 0)
  if (!all) return []
  // 0 is the line drawn in grey: what is not known
  const line = (id, name, n) => ({ id: id === 'unknown' ? 0 : id, name, n, more: `${(n / all * 100).toLocaleString(language, { maximumFractionDigits: 1 })} %` })
  const parts = [{ id: 'strength', title: texts.pilot_solid_strength, lines: strength.map(({ id, name, n }) => line(id, name || texts.pilot_issue_unassessed, n)), note: texts.pilot_solid_short }]
  if (isChecked || leaks.safe + leaks.breached > 0) {
    parts.push({
      id: 'leaks',
      title: texts.pilot_solid_leaks,
      lines: ['breached', 'safe', 'unknown'].map(id => line(id, texts['pilot_solid_' + id], leaks[id])),
      note: [leaks.stale ? count(texts, 'pilot_solid_stale', leaks.stale) : '', isChecked ? '' : texts.pilot_solid_unchecked].filter(Boolean).join(' ')
    })
  }
  return parts
}

/**
 * A cell as it is read.
 *
 * @param {object} texts Texts of the page
 * @param {string} report Report
 * @param {string} column One of its columns
 * @param {object} row Row from the server
 * @param {string} [language] Language of the page
 * @returns {string}
 */
export function cellOf (texts, report, column, row, language) {
  const value = row[column] ?? ''
  if (column === 'name') return value || row.login
  if (column === 'access') return texts['pilot_right_' + (RIGHTS.find(({ id }) => id !== '' && id === value)?.key ?? 'none')]
  if (column === 'issue') return texts['pilot_issue_' + value] ?? value
  if (column === 'status') return texts['pilot_flag_' + value] ?? value
  if (column === 'percent') return `${Number(value).toLocaleString(language)} %`
  if (column === 'as_of') return row.source !== 'scan' ? texts.pilot_as_of_now : value > 0 ? new Date(value * 1000).toLocaleDateString(language, { dateStyle: 'medium' }) : texts.pilot_as_of_never
  if (['date', 'flagged_at', 'due_at'].includes(column)) return value === '' ? '' : new Date(value.replace(' ', 'T') + (value.includes(' ') ? '' : 'T12:00')).toLocaleDateString(language, { dateStyle: 'medium' })
  if (column === 'sla_days') return Number(value) > 0 ? count(texts, 'pilot_answer_days', Number(value)) : '–'
  return String(value)
}

/** Columns read as numbers. */
export const isNumber = column => ['items', 'percent', 'days_overdue', 'covered_items', 'effective_overdue', 'readers'].includes(column)

/**
 * What the columns of a report can be narrowed to. A column that always says the same thing is left out.
 *
 * @param {Array<string>} columns Columns
 * @param {Array<object>} rows Rows
 * @param {Function} cell (column, row) => cell as it is read
 * @returns {Array<{id: string, values: Array<string>}>}
 */
export const facetsOf = (columns, rows, cell) => columns
  .map(id => ({ id, values: [...new Set(rows.map(row => cell(id, row)))].filter(Boolean).sort((one, other) => one.localeCompare(other, undefined, { numeric: true })) }))
  .filter(({ values }) => values.length > 1)

/**
 * @param {Array<object>} rows Rows
 * @param {Array<string>} columns Columns the words are looked for in
 * @param {string} term What is typed: every word has to be found
 * @param {Object<string, string>} chosen Column => cell wanted
 * @param {Function} cell (column, row) => cell as it is read
 * @returns {Array<object>}
 */
export function narrow (rows, columns, term, chosen, cell) {
  const words = plain(term).split(/\s+/).filter(Boolean)
  const wanted = Object.entries(chosen).filter(([, value]) => value)
  return rows.filter(row => {
    if (!wanted.every(([column, value]) => cell(column, row) === value)) return false
    const text = words.length ? plain(columns.map(column => cell(column, row)).join(' ')) : ''
    return words.every(word => text.includes(word))
  })
}

/**
 * @param {Array<object>} rows Rows
 * @param {{by: string, down: boolean}} sort Column, '' for the order of the server
 * @param {Function} cell (column, row) => cell as it is read
 * @returns {Array<object>} Dates and numbers follow their value, texts the way they are read
 */
export function sorted (rows, { by, down }, cell) {
  if (by === '') return rows
  const isValue = isNumber(by) || by === 'sla_days'
  const order = isValue
    ? (one, other) => Number(one[by]) - Number(other[by])
    : ['date', 'flagged_at', 'due_at'].includes(by)
      ? (one, other) => String(one[by]).localeCompare(String(other[by]))
      : (one, other) => cell(by, one).localeCompare(cell(by, other), undefined, { numeric: true, sensitivity: 'base' })
  return [...rows].sort((one, other) => (down ? -1 : 1) * order(one, other))
}

/**
 * A file with the rows on the page. Same protection as reportsBuildCsv(), reports.functions.php: a spreadsheet must not
 * take a cell for a formula.
 *
 * @param {Array<Array<string>>} lines Lines, the names of the columns first
 * @returns {string}
 */
export const csvOf = lines => lines.map(line => line.map(value => {
  const text = /^[=+\-@]/.test(String(value)) ? "'" + value : String(value)
  return /[",\r\n]/.test(text) ? `"${text.replaceAll('"', '""')}"` : text
}).join(',')).join('\r\n') + '\r\n'

// ---- logs

/** Kinds of events, in the order they are offered. */
export const LOGS = { seen: 'i-lucide-eye', changed: 'i-lucide-pencil', entry: 'i-lucide-log-in', refused: 'i-lucide-shield-alert', admin: 'i-lucide-settings', error: 'i-lucide-triangle-alert', sent: 'i-lucide-send', card: 'i-lucide-credit-card', article: 'i-lucide-book-open' }
/** Those that many instances never have: they are only offered when there are some. */
export const RARE = ['error', 'sent', 'card', 'article']

/** @param {object} counts Kind => number @param {string} kind '' for all of them @returns {number} */
export const eventsOf = (counts, kind) => kind === '' ? Object.values(counts).reduce((sum, n) => sum + n, 0) : counts[kind] ?? 0

/**
 * @param {Array<{day: string}>} lines Events, the last ones first
 * @returns {Array<{day: string, lines: Array<object>}>} The same, by day
 */
export function byDay (lines) {
  const days = []
  for (const line of lines) {
    if (days.at(-1)?.day !== line.day) days.push({ day: line.day, lines: [] })
    days.at(-1).lines.push(line)
  }
  return days
}

/**
 * Folders with the ones they stand in, to tell apart two of the same name.
 *
 * @param {Array<{id: number, name: string, depth: number}>} folders All of them, in the order of the tree
 * @returns {Array<{value: number, label: string, description: string|undefined}>}
 */
export function folderItems (folders) {
  const above = []
  return folders.map(({ id, name, depth }) => {
    above.length = depth
    const description = above.join(' / ') || undefined
    above[depth] = name
    return { value: id, label: name, description }
  })
}

// ---- reviews

/** @param {object} review Review @param {string} what pending, revoked or total @returns {number} Among all its roles */
export const sumOf = (review, what) => review.roles.reduce((sum, role) => sum + role[what], 0)
