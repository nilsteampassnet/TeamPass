// Decisions of the pages that settle something: rules written as sentences, accounts, rights on the folders.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { fill, isAsked } from './flow.js'

/** Pages that bring their own data, with the address each one takes and its icon. Without a former page, the address names the view. */
export const PAGES = {
  accounts: { topic: 'people', page: 'users', icon: 'i-lucide-users' },
  rights: { topic: 'people', page: 'roles', icon: 'i-lucide-grid-3x3' },
  directories: { topic: 'people', page: 'ldap', icon: 'i-lucide-book-user' },
  signin: { topic: 'security', page: '2fa', icon: 'i-lucide-door-open' },
  blocks: { topic: 'security', page: 'admin', icon: 'i-lucide-ban' },
  secrets: { topic: 'security', page: 'admin', icon: 'i-lucide-key-round' },
  api: { topic: 'security', page: 'api', icon: 'i-lucide-puzzle' },
  health: { topic: 'server', page: 'utilities.health', icon: 'i-lucide-heart-pulse' },
  keys: { topic: 'server', page: 'tools', icon: 'i-lucide-wrench' },
  tasks: { topic: 'server', page: 'tasks', icon: 'i-lucide-list-checks' },
  backups: { topic: 'server', page: 'backups', icon: 'i-lucide-archive' },
  emails: { topic: 'server', page: 'emails', icon: 'i-lucide-mail' },
  linux: { topic: 'server', page: 'admin_lapr', icon: 'i-lucide-server-cog' },
  reviews: { topic: 'proof', page: 'reviews', icon: 'i-lucide-clipboard-check' },
  reports: { topic: 'proof', page: 'reports', icon: 'i-lucide-file-chart-column' },
  usage: { topic: 'proof', page: 'statistics', icon: 'i-lucide-chart-no-axes-column' },
  logs: { topic: 'proof', page: 'utilities.logs', icon: 'i-lucide-scroll-text' },
  trash: { topic: 'proof', page: 'utilities.deletion', icon: 'i-lucide-trash-2' },
  sharing: { topic: 'shape', page: 'uploads', icon: 'i-lucide-send' },
  fields: { topic: 'shape', page: 'fields', icon: 'i-lucide-text-cursor-input' },
  identity: { topic: 'shape', page: 'admin', icon: 'i-lucide-image' },
  import: { topic: 'shape', page: 'admin', icon: 'i-lucide-file-input' },
  settings: { topic: 'shape', page: 'options', icon: 'i-lucide-settings' }
}

/** Former page => page of the control centre that takes its place. */
export const REPLACED = { users: 'accounts', roles: 'rights', folders: 'rights', ldap: 'directories', oauth: 'directories', '2fa': 'signin', api: 'api', 'utilities.health': 'health', 'utilities.database': 'health', tools: 'keys', tasks: 'tasks', backups: 'backups', emails: 'emails', emails_templates: 'emails', admin_lapr: 'linux', reviews: 'reviews', reports: 'reports', statistics: 'usage', 'utilities.logs': 'logs', 'utilities.deletion': 'trash', uploads: 'sharing', fields: 'fields', import: 'import', options: 'settings' }

/** @param {string} text @returns {string} Without case nor accents, to compare what is typed */
export const plain = text => String(text).normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

/**
 * @param {object} texts Texts of the page
 * @param {string} key Key without its end: the texts hold <key>_one and <key>_many
 * @param {number} n How many
 * @param {object} more Other values of the text
 * @returns {string}
 */
export const count = (texts, key, n, more = {}) => fill(texts[`${key}_${n === 1 ? 'one' : 'many'}`], { n, ...more })

// ---- rules

/**
 * @param {string} text Sentence holding the names of its knobs, such as #days#
 * @returns {Array<{text: string}|{knob: string}>}
 */
export const sentence = text => text.split(/(#[a-z]+#)/).filter(Boolean).map(part => /^#[a-z]+#$/.test(part) ? { knob: part.slice(1, -1) } : { text: part })

/**
 * @param {object} rule Rule from the server
 * @returns {{on: boolean|null, knobs: Object<string, string>}} What is applied
 */
export const applied = rule => ({ on: rule.on, knobs: Object.fromEntries(Object.entries(rule.knobs).map(([name, { value }]) => [name, value])) })

/**
 * @param {object} rule Rule from the server
 * @param {{knobs: Object<string, string>}} value What is chosen
 * @param {string} name One of its knobs
 * @returns {boolean} It is said in the sentence: the day of the month is not, for a backup of every day
 */
export const isSaid = (rule, value, name) => Object.entries(rule.knobs[name]?.with ?? {}).every(([other, wanted]) => value.knobs[other] === wanted)

const same = (one, other) => one.on === other.on && Object.keys(one.knobs).every(name => one.knobs[name] === other.knobs[name])

/**
 * @param {Array<object>} rules Rules from the server
 * @param {Object<string, object>} draft Rules touched
 * @returns {Object<string, object>} Only the ones that differ from what is applied
 */
export const changedRules = (rules, draft) => Object.fromEntries(rules.filter(rule => draft[rule.id] && !same(draft[rule.id], applied(rule))).map(({ id }) => [id, draft[id]]))

/**
 * @param {Array<object>} rules Rules from the server
 * @param {Object<string, object>} draft Rules touched
 * @returns {Object<string, {on: boolean|null, knobs: Object<string, string>, words: Object<string, string>}>} What each rule would be, `words` being the values as they are read
 */
export const drafted = (rules, draft) => Object.fromEntries(rules.map(rule => {
  const value = draft[rule.id] ?? applied(rule)
  return [rule.id, { ...value, words: Object.fromEntries(Object.entries(rule.knobs).map(([name, { choices }]) => [name, choices.find(({ id }) => id === value.knobs[name])?.name ?? ''])) }]
}))

/**
 * @param {string} list Roles held by a rule, separated by commas
 * @returns {Array<number>} Empty for every role
 */
export const rolesOf = list => list.split(',').filter(Boolean).map(Number)

// ---- fields

/**
 * @param {Array<object>} fields Fields from the server
 * @param {Object<string, string>} draft Setting => what is typed
 * @returns {Object<string, string>} Only what differs from what is stored. A secret left empty keeps the one stored
 */
export const changedFields = (fields, draft) => Object.fromEntries(fields.filter(({ id, value }) => draft[id] !== undefined && draft[id] !== value).map(({ id }) => [id, draft[id]]))

/**
 * @param {Object<string, string>} changed Setting => new value
 * @param {Object<string, {text: string, only: ?string, except: Array<string>}>} sure What the server says of some of them
 * @returns {Array<string>} What to ask before they are saved
 */
export const questionsOf = (changed, sure) => Object.entries(sure ?? {})
  .filter(([id, { only, except }]) => changed[id] !== undefined && (only === null || changed[id] === only) && !except.includes(changed[id].trim().toLowerCase()))
  .map(([, { text }]) => text)

/**
 * @param {object} data Data of a page
 * @returns {Array<object>} All its fields, whatever their step
 */
export const fieldsOf = data => {
  const steps = data?.fields ?? {}
  return Object.values(steps).flatMap(part => Array.isArray(part) ? part : Object.values(part).flat())
}

// ---- sign-in

/** Rules of the methods a second factor can be asked with. */
export const METHODS = ['totp', 'duo', 'yubico']

/**
 * Who is asked for a second factor with these rules. The set of the roles of somebody counts, not one of them.
 *
 * @param {Array<object>} people People
 * @param {object} rules From drafted()
 * @returns {Array<object>}
 */
export function askedFactor (people, rules) {
  if (!METHODS.some(id => rules[id].on)) return []
  const step = { admins: rules.admins.on, roles: rolesOf(rules.asked.knobs.roles) }
  return people.filter(person => isAsked(person, step))
}

// ---- addresses

/**
 * @param {string} text What is typed
 * @returns {boolean} It is an IPv4 address, or a range of them
 */
export function isAddress (text) {
  const match = text.trim().match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:\/(\d{1,2}))?$/)
  return match !== null && match.slice(1, 5).every(part => Number(part) < 256) && Number(match[5] ?? 32) <= 32
}

// ---- API

/** What each group of people does of its access, the first one that fits. */
export const ACCESS_TESTS = {
  used: person => person.open && person.used,
  idle: person => person.open && !person.used,
  closed: person => !person.open
}

// ---- accounts

/** Days without a sign-in from which an account sleeps. */
const AWAY = 90

/** Lists of the accounts, each one with its test. */
export const ACCOUNT_TESTS = {
  all: person => person.state === 'open',
  locked: person => person.locked,
  asleep: person => person.state === 'open' && person.away > AWAY,
  factor: person => person.state === 'open' && !person.factor,
  norole: person => person.state === 'open' && !person.admin && person.roles.length === 0,
  working: person => person.state === 'open' && person.working,
  off: person => person.state === 'off',
  trash: person => person.state === 'trash'
}

/**
 * @param {object} person Account
 * @param {boolean} hasFactor A second factor can be asked on this server
 * @returns {Array<{id: string, color: string}>} What is worth a word about it, the most urgent first
 */
export function accountSigns (person, hasFactor) {
  if (person.state !== 'open') return [{ id: person.state, color: 'neutral' }]
  return [
    person.locked && { id: 'locked', color: 'error' },
    person.working && { id: 'working', color: 'warning' },
    ACCOUNT_TESTS.asleep(person) && { id: 'asleep', color: 'warning' },
    ACCOUNT_TESTS.norole(person) && { id: 'norole', color: 'warning' },
    hasFactor && !person.factor && { id: 'factor', color: 'warning' }
  ].filter(Boolean)
}

/**
 * @param {Array<object>} people Accounts
 * @param {{test: string, role: number, kind: string, term: string}} wanted List, role (0: any), kind ('': any) and words looked for
 * @param {Object<number, string>} roles Names of the roles
 * @returns {Array<object>} The locked ones first, then by name
 */
export function findAccounts (people, { test, role, kind = '', term }, roles) {
  const words = plain(term).split(/\s+/).filter(Boolean)
  return people.filter(person => {
    if (!ACCOUNT_TESTS[test](person) || (role && !person.roles.includes(role)) || (kind && person.kind !== kind)) return false
    const text = plain([person.name, person.login, person.mail, ...person.roles.map(id => roles[id])].join(' '))
    return words.every(word => text.includes(word))
  }).sort((one, other) => other.locked - one.locked || one.name.localeCompare(other.name))
}

/**
 * Roles of several people at once.
 *
 * @param {Array<object>} people Accounts chosen
 * @param {number} role Role
 * @returns {'all'|'some'|'none'} How many of them hold it by hand
 */
export function heldBy (people, role) {
  const held = people.filter(({ given }) => given.includes(role)).length
  return held === 0 ? 'none' : held === people.length ? 'all' : 'some'
}

/**
 * @param {string} first First name
 * @param {string} last Last name
 * @returns {string} Login proposed: first.last, without accents nor spaces
 */
export const proposeLogin = (first, last) => [first, last].map(part => plain(part).replace(/[^a-z0-9-]+/g, '')).filter(Boolean).join('.')

// ---- rights on the folders

/** Rights of a role on a folder, from the narrowest to the widest. */
export const RIGHTS = [
  { id: '', key: 'none', icon: 'i-lucide-eraser', rank: 0, look: 'bg-transparent text-muted' },
  { id: 'R', key: 'r', icon: 'i-lucide-eye', rank: 1, look: 'bg-primary/15 text-highlighted' },
  { id: 'NDNE', key: 'ndne', icon: 'i-lucide-file-plus', rank: 2, look: 'bg-primary/30 text-highlighted' },
  { id: 'NE', key: 'ne', icon: 'i-lucide-file-x', rank: 3, look: 'bg-primary/45 text-highlighted' },
  { id: 'ND', key: 'nd', icon: 'i-lucide-pencil', rank: 3, look: 'bg-primary/60 text-highlighted' },
  { id: 'W', key: 'w', icon: 'i-lucide-check-check', rank: 4, look: 'bg-primary text-inverted' }
]
/** What each right gives beyond reading. */
const GIVES = { W: ['create', 'edit', 'delete'], ND: ['create', 'edit'], NE: ['create', 'delete'], NDNE: ['create'] }

/**
 * Whether a right gives nothing more than another one. Same rule as roleAccessIsWithin(), role_access_logic.php.
 *
 * @param {string} type Right to give, '' for none
 * @param {string|undefined} own Right of the reader in the folder, undefined for an administrator: they give any
 * @returns {boolean}
 */
export const isWithin = (type, own) => own === undefined || (GIVES[type] ?? []).every(gift => (GIVES[own] ?? []).includes(gift))

const RANK = Object.fromEntries(RIGHTS.map(({ id, rank }) => [id, rank]))

/**
 * Right of somebody who holds several roles. Same rule as roleAccessResolveTypes(), role_access_logic.php:
 * it depends on the set of the rights, never on their order.
 *
 * @param {Array<string>} types Rights the roles give, '' for none
 * @param {string} mode 'restrictive' or 'permissive'
 * @returns {string} '' when no role opens the folder
 */
export function resolve (types, mode) {
  const present = new Set(types.filter(Boolean))
  if (present.has('ND') && present.has('NE')) {
    present.delete('ND')
    present.delete('NE')
    present.add('NDNE')
  }
  const order = mode === 'permissive' ? ['W', 'ND', 'NE', 'NDNE', 'R'] : ['R', 'NDNE', 'ND', 'NE', 'W']
  return order.find(type => present.has(type)) ?? ''
}

/**
 * What somebody can do in a folder, all roles together.
 *
 * @param {object} person {roles, direct, denied, readOnly}
 * @param {number} folder Folder
 * @param {Function} right (role, folder) => right
 * @param {string} mode 'restrictive' or 'permissive'
 * @returns {string}
 */
export function rightOf (person, folder, right, mode) {
  if (person.denied.includes(folder)) return ''
  const type = person.direct.includes(folder) ? 'W' : resolve(person.roles.map(role => right(role, folder)), mode)
  return type !== '' && person.readOnly ? 'R' : type
}

/**
 * Who gains and who loses something. Somebody may do both, on two folders.
 *
 * @param {Array<object>} people People
 * @param {Iterable<number>} folders Folders touched
 * @param {{right: Function, mode: string}} before Rights in place
 * @param {{right: Function, mode: string}} after Rights tried
 * @returns {{gain: Array<object>, lose: Array<object>}}
 */
export function effect (people, folders, before, after) {
  const touched = [...folders]
  const gain = []
  const lose = []
  for (const person of people) {
    const moves = touched.map(folder => {
      const [from, to] = [before, after].map(({ right, mode }) => rightOf(person, folder, right, mode))
      // Adding without editing and editing without deleting are not one above the other
      return from === to ? 0 : RANK[to] - RANK[from] || -1
    })
    if (moves.some(move => move > 0)) gain.push(person)
    if (moves.some(move => move < 0)) lose.push(person)
  }
  return { gain, lose }
}

/**
 * Folders found, with the ones that hold them. Without any filter, the tree as it is unfolded.
 *
 * @param {Array<object>} folders Folders in the order of the tree
 * @param {Set<number>} opened Folders unfolded
 * @param {{term: string, level: number|null, depth: number|null}} asked Words, strength asked, deepest level shown
 * @returns {Array<object>}
 */
export function foldersFound (folders, opened, { term, level, depth }) {
  const words = plain(term).trim()
  if (words === '' && level === null && depth === null) return visibleFolders(folders, opened, term)
  const kept = new Set()
  const known = new Map(folders.map(folder => [folder.id, folder]))
  // The words are looked for in the whole path: what a folder holds is found with it
  const paths = new Map()
  for (const folder of folders) {
    paths.set(folder.id, (paths.has(folder.parent) ? paths.get(folder.parent) + ' / ' : '') + plain(folder.name))
    if ((level !== null && folder.level !== level) || (depth !== null && folder.depth > depth) || !paths.get(folder.id).includes(words)) continue
    for (let up = folder; up; up = known.get(up.parent)) kept.add(up.id)
  }
  return folders.filter(({ id }) => kept.has(id))
}

/**
 * Folders chosen, without the ones another chosen folder already holds.
 *
 * @param {Array<object>} folders Folders in the order of the tree
 * @param {Array<number>} picked Folders chosen
 * @returns {{tops: Array<object>, all: Array<object>}} The ones to act on, and everything that goes with them
 */
export function branches (folders, picked) {
  const all = new Set()
  const tops = folders.filter(({ id }) => {
    if (!picked.includes(id) || all.has(id)) return false
    for (const one of [{ id }, ...inside(folders, id)]) all.add(one.id)
    return true
  })
  return { tops, all: folders.filter(({ id }) => all.has(id)) }
}

/**
 * Folders two roles do not open the same way.
 *
 * @param {Array<object>} folders Folders
 * @param {Array<number>} roles The two roles
 * @param {Function} right (role, folder) => right
 * @returns {Set<number>}
 */
export const differing = (folders, [one, two], right) => new Set(folders.filter(({ id }) => right(one, id) !== right(two, id)).map(({ id }) => id))

/**
 * @param {Array<object>} folders Folders in the order of the tree, with their depth
 * @param {number} id Folder
 * @returns {Array<object>} The folders inside it
 */
export function inside (folders, id) {
  const start = folders.findIndex(folder => folder.id === id)
  const end = folders.findIndex((folder, index) => index > start && folder.depth <= folders[start].depth)
  return folders.slice(start + 1, end < 0 ? folders.length : end)
}

/**
 * What a folded folder does not show of its subfolders, for one role.
 *
 * @param {number} folder Folder
 * @param {Array<object>} inner Folders inside it
 * @param {Function} right folder => right with the draft
 * @param {Function} stored folder => right in place
 * @returns {{kind: 'hides'|'replaces', list: Array<{id: number, name: string, right: string}>}|null} The rights that differ, or the ones the draft is about to replace
 */
export function below (folder, inner, right, stored) {
  const told = (list, read) => list.map(({ id, name }) => ({ id, name, right: read(id) }))
  const other = inner.filter(({ id }) => right(id) !== right(folder))
  if (other.length) return { kind: 'hides', list: told(other, right) }
  const lost = inner.filter(({ id }) => stored(id) !== stored(folder) && stored(id) !== right(id))
  return lost.length ? { kind: 'replaces', list: told(lost, stored) } : null
}

/**
 * Roles shown as columns, in their order.
 *
 * @param {string|null} saved Columns kept by the browser, as JSON
 * @param {Array<{id: number, people: number}>} roles Roles
 * @param {number} most How many are shown when nothing is kept
 * @returns {Array<number>}
 */
export function firstColumns (saved, roles, most) {
  try {
    const kept = JSON.parse(saved)
    if (Array.isArray(kept)) {
      const left = [...new Set(kept)].filter(id => roles.some(role => role.id === id))
      if (left.length) return left
    }
  } catch {}
  const largest = new Set([...roles].sort((one, other) => other.people - one.people).slice(0, most).map(({ id }) => id))
  return roles.filter(({ id }) => largest.has(id)).map(({ id }) => id)
}

/**
 * @param {Array<number>} list Columns
 * @param {number} id Column moved
 * @param {number} to Place it takes, brought back inside the list
 * @returns {Array<number>}
 */
export function moveColumn (list, id, to) {
  const others = list.filter(other => other !== id)
  others.splice(Math.max(0, Math.min(others.length, to)), 0, id)
  return others
}

/**
 * Folders shown. A search shows what it finds, with the folders that hold it and the ones inside.
 *
 * @param {Array<object>} folders Folders in the order of the tree
 * @param {Set<number>} opened Folders unfolded
 * @param {string} term Words looked for
 * @returns {Array<object>}
 */
export function visibleFolders (folders, opened, term) {
  const known = new Map(folders.map(folder => [folder.id, folder]))
  const above = folder => {
    const list = []
    for (let up = known.get(folder.parent); up; up = known.get(up.parent)) list.push(up.id)
    return list
  }
  if (plain(term).trim() !== '') return foldersFound(folders, opened, { term, level: null, depth: null })
  return folders.filter(folder => above(folder).every(id => opened.has(id)))
}
