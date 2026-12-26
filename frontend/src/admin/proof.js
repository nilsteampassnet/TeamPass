// Decisions of the pages that hold the evidence: the questions of the reports, the days of the logs.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { fill } from './flow.js'
import { RIGHTS, count } from './pages.js'

/**
 * A report is a question. `needs` is the rule it lacks an answer without, `columns` what its table shows,
 * each one being a field of the rows.
 */
export const REPORTS = [
  { id: 'access_matrix', icon: 'i-lucide-grid-3x3', columns: ['name', 'role', 'folder', 'access'] },
  { id: 'access_changes', icon: 'i-lucide-git-compare', dated: true, columns: ['date', 'action', 'target', 'author'] },
  { id: 'posture_summary', icon: 'i-lucide-shield-check', columns: ['issue', 'items', 'percent', 'as_of'] },
  { id: 'rotation_evidence', icon: 'i-lucide-log-out', columns: ['label', 'folder', 'leaver', 'flagged_at', 'status'] },
  { id: 'rotation_overdue', icon: 'i-lucide-calendar-clock', needs: 'rhythm', columns: ['label', 'folder', 'sla_days', 'due_at', 'days_overdue'] },
  { id: 'rotation_sla', icon: 'i-lucide-gauge', needs: 'rhythm', columns: ['folder', 'sla_days', 'items', 'covered_items', 'effective_overdue'] },
  { id: 'classification', icon: 'i-lucide-tags', needs: 'labels', columns: ['level', 'items', 'percent'] },
  { id: 'secure_send', icon: 'i-lucide-send', dated: true, columns: ['indicator', 'value'] }
]
/** Days a dated report can go back to. */
export const SPANS = [30, 90, 365]
/** Rows drawn before the file has to be taken. */
export const ROWS = 50

/** @param {Date} date Day @returns {string} Y-m-d, in the time zone of the browser */
export const dayOf = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`

/**
 * @param {number} days Days the report goes back to, today included
 * @param {Date} now Current time
 * @returns {object} The two ways reports.queries.php reads a period
 */
export function periodOf (days, now) {
  const first = new Date(now.getFullYear(), now.getMonth(), now.getDate() - days + 1)
  return { start: Math.floor(first.getTime() / 1000), end: Math.floor(now.getTime() / 1000), start_date: dayOf(first), end_date: dayOf(now) }
}

/**
 * Answer to the question of a report, in a sentence.
 *
 * @param {object} texts Texts of the page
 * @param {string} id Report
 * @param {object} answer From reports.queries.php
 * @param {number} days Days of a dated report
 * @returns {string}
 */
export function answerOf (texts, id, answer, days) {
  const { rows } = answer
  const how = (test, key, more) => count(texts, 'pilot_answer_' + key, rows.filter(test).length, more)
  const different = name => new Set(rows.map(row => row[name])).size
  if (id === 'access_matrix') return fill(texts.pilot_answer_matrix, { people: count(texts, 'pilot_people', different('login')), folders: count(texts, 'pilot_answer_folders', different('folder_id')) })
  if (id === 'access_changes') return how(() => true, 'changes', { days })
  if (id === 'posture_summary') {
    const [weak, unmeasured] = ['weak', 'unassessed'].map(name => rows.find(({ issue }) => issue === name)?.items ?? 0)
    return count(texts, 'pilot_answer_weak', weak, { all: answer.total_items }) + (unmeasured ? ' ' + count(texts, 'pilot_answer_unmeasured', unmeasured) : '')
  }
  if (id === 'rotation_evidence') return rows.length ? how(({ status }) => status === 'pending', 'leavers') : texts.pilot_answer_no_leaver
  if (id === 'rotation_overdue') return how(row => row.days_overdue > 0, 'late')
  if (id === 'rotation_sla') return fill(texts.pilot_answer_sla, { n: answer.folders_with_sla, all: answer.folders_total })
  // The first row counts what has no label, classification.functions.php
  if (id === 'classification') return count(texts, 'pilot_answer_labels', rows[0]?.items ?? 0, { all: answer.total_items })
  return fill(texts.pilot_answer_sent, { days })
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

// ---- logs

/** Kinds of events, in the order they are offered. */
export const LOGS = { seen: 'i-lucide-eye', changed: 'i-lucide-pencil', entry: 'i-lucide-log-in', refused: 'i-lucide-shield-alert', admin: 'i-lucide-settings' }

/** @param {object} counts Kind => number @param {string} kind '' for all of them @returns {number} */
export const eventsOf = (counts, kind) => kind === '' ? Object.values(counts).reduce((sum, n) => sum + n, 0) : counts[kind]

/**
 * Days chosen once one of them is touched. The same day touched twice frees them all.
 *
 * @param {{from: string, to: string}} span Days chosen, '' for none
 * @param {string} day Day touched
 * @param {boolean} more As far as this day
 * @returns {{from: string, to: string}}
 */
export function pickDay ({ from, to }, day, more) {
  if (more && from !== '') return day < from ? { from: day, to } : { from, to: day }
  return from === day && to === day ? { from: '', to: '' } : { from: day, to: day }
}

/** @param {Array<object>} days Days, the oldest first @param {{from: string, to: string}} span Days chosen @returns {Array<object>} The ones it holds */
export const daysIn = (days, { from, to }) => from === '' ? days : days.filter(({ day }) => day >= from && day <= to)

// ---- reviews

/** @param {object} review Review @param {string} what pending, revoked or total @returns {number} Among all its roles */
export const sumOf = (review, what) => review.roles.reduce((sum, role) => sum + role[what], 0)
