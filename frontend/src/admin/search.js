// Decisions of the searches an administrator builds. The server holds what can be looked for and answers.
// Nothing here touches the DOM nor the server, so the tests run in Node.

/** Ways to compare a field, by kind, the first one being offered first. Same list as PILOT_SEARCH_WAYS, pilot_search_logic.php. */
export const WAYS = {
  text: ['has', 'hasnot', 'is'],
  choice: ['is', 'isnot'],
  number: ['least', 'most'],
  date: ['last', 'older', 'next', 'from', 'until', 'never']
}
export const SUBJECTS = { items: 'i-lucide-key-square', accounts: 'i-lucide-users', rights: 'i-lucide-grid-3x3' }
/** Conditions of a search, at most. */
export const MOST = 12

/** Searches to start from: what they are called is pilot_begin_<id>. */
export const BEGINNINGS = [
  { id: 'old', subject: 'items', conditions: [{ field: 'strength', way: 'is', value: 'weak' }, { field: 'changed', way: 'older', value: '365' }], sort: 'changed' },
  { id: 'unused', subject: 'items', any: true, conditions: [{ field: 'opened', way: 'older', value: '365' }, { field: 'opened', way: 'never', value: '' }], columns: ['label', 'folder', 'readers', 'opened'], sort: 'opened' },
  { id: 'wide', subject: 'items', conditions: [{ field: 'readers', way: 'least', value: '10' }], sort: 'readers', down: true },
  { id: 'never', subject: 'accounts', conditions: [{ field: 'state', way: 'is', value: 'open' }, { field: 'seen', way: 'never', value: '' }], columns: ['name', 'mail', 'roles', 'created'] },
  { id: 'bare', subject: 'accounts', conditions: [{ field: 'state', way: 'is', value: 'open' }, { field: 'factor', way: 'is', value: 'no' }] }
]

/** @param {string} way Way to compare @returns {'number'|'day'|'none'|''} What is typed beside it, '' for what the field itself expects */
export const typedFor = way => ['least', 'most', 'last', 'older', 'next'].includes(way) ? 'number' : ['from', 'until'].includes(way) ? 'day' : way === 'never' ? 'none' : ''

/**
 * @param {{kind: string, choices: Array<{id: string}>}} field Field
 * @param {string} way Way to compare
 * @returns {string} Value to start with
 */
export const firstValue = (field, way) => typedFor(way) === 'number' ? (field.kind === 'date' ? '30' : '1') : field.kind === 'choice' ? field.choices[0].id : ''

/**
 * A condition whose field or way changes keeps its value when it still means something.
 *
 * @param {{field: string, way: string, value: string}} condition Condition
 * @param {{field?: string, way?: string}} change What changes
 * @param {Array<object>} fields Fields of the subject
 * @returns {{field: string, way: string, value: string}}
 */
export function changeCondition (condition, change, fields) {
  const kindOf = id => fields.find(field => field.id === id)
  const field = kindOf(change.field ?? condition.field)
  if (change.field !== undefined && change.field !== condition.field) {
    const isSame = kindOf(condition.field)?.kind === field.kind && field.kind !== 'choice'
    const way = isSame ? condition.way : WAYS[field.kind][0]
    return { field: field.id, way, value: isSame ? condition.value : firstValue(field, way) }
  }
  const way = change.way ?? condition.way
  return { ...condition, way, value: typedFor(way) === typedFor(condition.way) ? condition.value : firstValue(field, way) }
}

/** @param {{way: string, value: string}} condition Condition @returns {boolean} It can be asked: nothing is left to type */
export const isWhole = ({ way, value }) => typedFor(way) === 'none' || (typedFor(way) === 'number' ? /^\d{1,5}$/.test(value) : typedFor(way) === 'day' ? /^[12]\d{3}-\d{2}-\d{2}$/.test(value) : String(value).trim() !== '')

/**
 * A search ready to be changed.
 *
 * @param {object} search Beginning, or search kept
 * @param {Array<{id: string, shown: Array<string>, fields: Array<object>}>} subjects What can be looked for
 * @returns {object}
 */
export function searchOf (search, subjects) {
  const { id: subject, shown } = subjects.find(({ id }) => id === search.subject)
  const columns = search.columns ?? shown
  return {
    subject,
    any: search.any ?? false,
    conditions: (search.conditions ?? []).map(({ field, way, value }) => ({ field, way, value: String(value) })),
    columns: [...columns],
    sort: columns.includes(search.sort) ? search.sort : columns[0],
    down: search.down ?? false
  }
}

/** @param {object} search Search @returns {object} What the server is asked: a condition still being written waits */
export const askedOf = search => ({ ...search, conditions: search.conditions.filter(isWhole) })
