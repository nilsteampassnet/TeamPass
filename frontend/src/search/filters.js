// Filters of the search page: what the user chooses, and how the server expects it.

/** Searched by default: everything but the descriptions, long to go through. */
export const DEFAULT_FIELDS = ['label', 'login', 'url', 'tags', 'folder']
/** Two flags known only once a security scan has run: the server reads them apart. */
const SCANNED = ['reused', 'orphaned']
const SHORTEST_TERM = 2

/**
 * @returns {object} Filters of a search that has not started
 */
export const noFilters = () => ({
  fields: [...DEFAULT_FIELDS],
  classification: [],
  health: [],
  attachment: false,
  attachmentName: '',
  extensions: '',
  createdFrom: '',
  createdTo: '',
  updatedFrom: '',
  updatedTo: '',
  rotationPending: false,
  rotationAuto: false,
  // { value, label } or null
  folder: null,
  tags: [],
  scope: '',
  favourites: false,
  recent: false,
  customField: 0,
  customValue: ''
})

/**
 * Filters kept by the browser, whatever they hold.
 *
 * @param {*} saved Value read back
 * @returns {object}
 */
export function restoreFilters (saved) {
  const filters = noFilters()
  for (const [name, value] of Object.entries(filters)) {
    const other = saved?.[name]
    if (name === 'folder') {
      if (Number(other?.value) > 0) filters.folder = { value: Number(other.value), label: String(other.label) }
    } else if (other !== undefined && typeof other === typeof value && Array.isArray(other) === Array.isArray(value)) {
      filters[name] = other
    }
  }
  return filters
}

// Days of the user: the last one is searched up to its end
const seconds = (day, last) => {
  const [year, month, date] = day.split('-').map(Number)
  const start = new Date(year, month - 1, date + (last ? 1 : 0)).getTime() / 1000
  return last ? start - 1 : start
}

/**
 * @param {string} text Extensions separated by commas or spaces, with or without their dot
 * @returns {Array<string>}
 */
const extensionsOf = text => text.split(/[\s,;]+/).map(extension => extension.replace(/^\./, '')).filter(Boolean)

/**
 * The filters in use, one entry for each thing the user can remove.
 *
 * @param {object} filters From noFilters()
 * @param {function(string, *): string} name Name of a filter: its key, and its value when it holds several
 * @returns {Array<{key: string, value: *, label: string}>}
 */
export function activeFilters (filters, name) {
  return Object.entries(filters).flatMap(([key, value]) => {
    if (key === 'fields' || (key === 'customField' && filters.customValue.trim() === '')) {
      return []
    }
    if (Array.isArray(value)) {
      return value.map(one => ({ key, value: one, label: name(key, one) }))
    }
    const used = typeof value === 'string' ? value.trim() !== '' : Boolean(value)
    return used ? [{ key, value, label: name(key, value) }] : []
  })
}

/**
 * @param {object} filters From noFilters()
 * @param {{key: string, value: *}} entry From activeFilters()
 * @returns {object} The filters without this entry
 */
export function withoutFilter (filters, { key, value }) {
  return { ...filters, [key]: Array.isArray(filters[key]) ? filters[key].filter(one => one !== value) : noFilters()[key] }
}

/**
 * Same payload as the classic page.
 *
 * @param {string} term What is searched
 * @param {object} filters From noFilters()
 * @returns {object} The `filters` field of search.queries.php
 */
export function searchPayload (term, filters) {
  const payload = { term: term.trim(), fields: filters.fields }
  const add = (name, value) => {
    if (Array.isArray(value) ? value.length > 0 : Boolean(value)) {
      payload[name] = value
    }
  }
  add('classification', filters.classification)
  add('health', filters.health.filter(flag => !SCANNED.includes(flag)))
  add('health_scan', filters.health.filter(flag => SCANNED.includes(flag)))
  add('attachment_has', filters.attachment)
  add('attachment_name', filters.attachmentName.trim())
  add('attachment_extensions', extensionsOf(filters.extensions))
  add('created_from', filters.createdFrom && seconds(filters.createdFrom, false))
  add('created_to', filters.createdTo && seconds(filters.createdTo, true))
  add('updated_from', filters.updatedFrom && seconds(filters.updatedFrom, false))
  add('updated_to', filters.updatedTo && seconds(filters.updatedTo, true))
  add('rotation_status', filters.rotationPending ? ['pending'] : [])
  add('rotation_auto', filters.rotationAuto)
  add('folder', filters.folder ? [filters.folder.value] : [])
  add('tags', filters.tags)
  add('scope_perso', filters.scope)
  add('favourites', filters.favourites)
  add('recent', filters.recent)
  if (filters.customValue.trim() !== '') {
    payload.custom_field_value = filters.customValue.trim()
    add('custom_field_id', filters.customField > 0 ? [filters.customField] : [])
  }
  return payload
}

/**
 * Same rule as the server: something must bound the search.
 *
 * @param {object} payload From searchPayload()
 * @returns {boolean}
 */
export function hasCriteria (payload) {
  return payload.term.split(/\s+/).some(word => [...word].length >= SHORTEST_TERM) ||
    Object.keys(payload).some(name => name !== 'term' && name !== 'fields')
}
