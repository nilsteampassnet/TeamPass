// Decisions of the page of the accounts: what is written on a record, what it opens, what a directory says.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { plain, rightOf } from './pages.js'

/** What is written on the record of somebody, and sent as its card. */
const CARD = ['first', 'last', 'login', 'mail', 'kind', 'by', 'root', 'own', 'direct', 'denied']
/** What is given with the rights of somebody else: everything but who they are. */
const GIVEN = ['kind', 'by', 'root', 'own', 'direct', 'denied']

const sorted = list => [...list].sort((one, other) => one - other)
const same = (one, other) => Array.isArray(one) ? String(sorted(one)) === String(sorted(other)) : one === other

/**
 * @param {object} person Account from the server
 * @returns {object} What can be written, as it is
 */
export const cardOf = person => ({ ...Object.fromEntries(CARD.map(name => [name, Array.isArray(person[name]) ? [...person[name]] : person[name]])), roles: [...person.given] })

/**
 * @param {object} person Account from the server
 * @param {object} draft From cardOf(), changed
 * @returns {{card: object, roles: object, count: number}} Only what differs, and how many changes it makes
 */
export function changedCard (person, draft) {
  const card = Object.fromEntries(CARD.filter(name => !same(person[name], draft[name])).map(name => [name, draft[name]]))
  const add = draft.roles.filter(id => !person.given.includes(id))
  const remove = person.given.filter(id => !draft.roles.includes(id))
  const moved = (one, other) => one.filter(id => !other.includes(id)).length + other.filter(id => !one.includes(id)).length
  const count = Object.keys(card).reduce((sum, name) => sum + (Array.isArray(card[name]) ? moved(person[name], draft[name]) : 1), add.length + remove.length)
  return { card, roles: add.length + remove.length ? { add, remove } : {}, count }
}

/**
 * @param {object} from Person whose rights are given
 * @param {{kinds: Array<string>, root: boolean}} can What the reader may give
 * @returns {{card: object, roles: {set: Array<number>}}} The same for everybody who receives them
 */
export function rightsOf (from, can) {
  const names = GIVEN.filter(name => (name !== 'root' || can.root) && (name !== 'kind' || can.kinds.includes(from.kind)))
  return { card: Object.fromEntries(names.map(name => [name, from[name]])), roles: { set: [...from.given] } }
}

/**
 * @param {object} to Person who receives the rights
 * @param {{card: object, roles: {set: Array<number>}}} rights From rightsOf()
 * @param {Set<number>} beyond Folders the reader cannot open to somebody: one already opened stays
 * @returns {Array<{name: string, old: *, now: *}>} What changes for this person, empty when nothing does
 */
export const copied = (to, { card, roles }, beyond = new Set()) => [
  // A role given by the directory is not given a second time
  { name: 'roles', old: to.given, now: roles.set.filter(id => to.given.includes(id) || !to.roles.includes(id)) },
  ...Object.entries(card).map(([name, now]) => ({ name, old: to[name], now: name === 'direct' ? now.filter(id => !beyond.has(id) || to.direct.includes(id)) : now }))
].filter(({ old, now }) => !same(old, now))

/**
 * What an account opens, and what a draft would change.
 *
 * @param {{folders: Array<object>, rights: Object<string, string>, mode: string}} access From the server
 * @param {object} person Account from the server
 * @param {object} draft From cardOf()
 * @returns {Array<object>} Folders opened now or then: {id, name, depth, was, right, by} where `by` is 'direct' or the roles that open it
 */
export function openedBy (access, person, draft) {
  if (draft.kind === 'admin') return []
  const right = (role, folder) => access.rights[`${role}:${folder}`] ?? ''
  const outside = person.roles.filter(id => !person.given.includes(id))
  const before = { roles: person.roles, direct: person.direct, denied: person.denied, readOnly: person.kind === 'reader' }
  const after = { roles: [...new Set([...outside, ...draft.roles])], direct: draft.direct, denied: draft.denied, readOnly: draft.kind === 'reader' }
  return access.folders.map(({ id, name, depth }) => {
    const [was, now] = [before, after].map(somebody => rightOf(somebody, id, right, access.mode))
    const holder = now ? after : before
    return { id, name, depth, was: person.kind === 'admin' ? '' : was, right: now, by: holder.direct.includes(id) ? 'direct' : holder.roles.filter(role => right(role, id)) }
  }).filter(({ was, right: now }) => was || now)
}

/**
 * @param {object} person Account
 * @param {string} since Days without a sign-in, or 'never'
 * @returns {boolean} It has not been used for that long
 */
export const isAsleep = (person, since) => person.state === 'open' && (since === 'never' ? !person.came : person.away > Number(since))

/**
 * @param {object} person Account in the trash
 * @param {number} now Current time, in seconds
 * @returns {number} Days since it was put there
 */
export const daysInTrash = (person, now) => Math.max(0, Math.floor((now - person.left) / 86400))

/** @param {string} text @returns {string} With a capital, when it does not stand in a sentence */
export const capital = text => text.charAt(0).toLocaleUpperCase() + text.slice(1)

// ---- directory

// An LDAP attribute comes as a text, or as a list with its length
const attribute = value => String(typeof value === 'object' && value !== null ? value[0] ?? '' : value ?? '')

/**
 * @param {string} kind 'ldap' or 'oauth2'
 * @param {object} answer What users.queries.php read
 * @param {string} login Attribute that holds the login, in LDAP
 * @returns {Array<object>} People of the directory: {login, first, last, name, mail, groups, here, off}
 */
export function readDirectory (kind, answer, login) {
  const people = kind === 'ldap'
    ? Object.values(answer.entries ?? {}).map(entry => ({
        login: attribute(entry[login]), first: attribute(entry.givenname), last: attribute(entry.sn), shown: attribute(entry.displayname), mail: attribute(entry.mail),
        groups: Object.values(entry.ldap_user_groups ?? {}), here: Number(entry.userInTeampass),
        off: Number(entry.ldapAccountDisabled) === 1 ? 'off' : Number(entry.ldapAccountExpired) === 1 ? 'expired' : ''
      }))
    : Object.values(answer.ad_users ?? {}).map(user => ({
        login: user.login ?? '', first: user.givenName ?? '', last: user.surname ?? '', shown: user.displayName ?? '', mail: user.mail ?? '',
        groups: Object.values(user.groups ?? {}).map(({ id, name }) => ({ id: Number(id), name })), here: Number(user.userInTeampass), off: user.accountEnabled === false ? 'off' : ''
      }))
  return people.filter(({ login: id }) => id !== '').map(person => ({ ...person, name: [person.first, person.last].filter(Boolean).join(' ') || person.shown || person.login }))
}

/**
 * The differences between a directory and the accounts, and nothing else.
 *
 * @param {string} kind 'ldap' or 'oauth2'
 * @param {Array<object>} directory From readDirectory()
 * @param {Array<object>} people Accounts
 * @param {Array<{id: number, name: string}>} roles Roles
 * @param {Array<number>} gone Accounts the directory does not know any more
 * @returns {{fresh: Array<object>, late: Array<object>, apart: Array<object>, closed: Array<object>}}
 */
export function compareDirectory (kind, directory, people, roles, gone = []) {
  const byLogin = new Map(people.filter(({ state }) => state !== 'trash').map(person => [person.login.toLowerCase(), person]))
  const byId = new Map(people.map(person => [person.id, person]))
  const named = new Map(roles.map(role => [role.name, role]))
  const known = new Set(roles.map(({ id }) => id))
  const result = { fresh: [], late: [], apart: [], closed: [] }
  for (const entry of directory) {
    // LDAP gives the names of the groups, the other directories the role already found
    const groups = entry.groups.map(group => typeof group === 'string' ? { name: group, role: named.get(group)?.id ?? 0 } : { name: group.name, role: known.has(group.id) ? group.id : 0 })
    const wanted = [...new Set(groups.map(({ role }) => role).filter(Boolean))]
    const person = byLogin.get(entry.login.toLowerCase()) ?? byId.get(entry.here)
    if (!person) {
      if (!entry.off) result.fresh.push({ ...entry, groups, roles: wanted })
      continue
    }
    if (person.auth !== kind) {
      if (person.state === 'open' && !person.admin && !entry.off) result.apart.push({ person })
      continue
    }
    if (entry.off && person.state === 'open') result.closed.push({ person, why: entry.off })
    const missing = wanted.filter(id => !person.roles.includes(id))
    if (missing.length && !person.admin && person.state === 'open') result.late.push({ person, roles: missing })
  }
  for (const id of gone) {
    const person = byId.get(id)
    if (person?.state === 'open' && person.auth === kind) result.closed.push({ person, why: 'gone' })
  }
  for (const list of Object.values(result)) list.sort((one, other) => (one.person ?? one).name.localeCompare((other.person ?? other).name))
  return result
}

/**
 * @param {string} kind 'ldap' or 'oauth2'
 * @param {object} answer What users.queries.php read
 * @param {Array<{name: string}>} roles Roles
 * @returns {Array<string>} Groups that open nothing, for want of a role of the same name
 */
export const groupsWithoutRole = (kind, answer, roles) => {
  const names = new Set(roles.map(({ name }) => name))
  return Object.values((kind === 'ldap' ? answer.ldap_groups : answer.ad_groups) ?? {}).filter(name => typeof name === 'string' && name !== '' && !names.has(name)).sort((one, other) => one.localeCompare(other))
}

/**
 * @param {Array<object>} list Things with a name
 * @param {string} term What is typed
 * @param {Function} text Text searched
 * @returns {Array<object>}
 */
export function matching (list, term, text = ({ name }) => name) {
  const words = plain(term).split(/\s+/).filter(Boolean)
  return words.length === 0 ? list : list.filter(entry => words.every(word => plain(text(entry)).includes(word)))
}
