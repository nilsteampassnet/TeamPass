// Decisions of the page of the Linux servers: what each server and each account says, and what comes first.
// Nothing here touches the DOM nor the server, so the tests run in Node.

import { fill } from '../admin/flow.js'
import { count, plain } from '../admin/pages.js'

/** Tone of a sentence, the most pressing first. */
const TONES = ['error', 'warning', 'calm']
export const COLOURS = { error: 'text-error', warning: 'text-warning', calm: 'text-muted' }

/** Characters of the passwords, with their name in the handlers. */
export const SETS = ['use_uppercase', 'use_lowercase', 'use_digits', 'use_symbols']

/** @param {object} raw Server given by list_endpoints @param {function(string): string} decode Entity decoder @returns {object} */
export const readServer = (raw, decode) => ({
  id: Number(raw.id),
  name: decode(raw.label),
  where: `${decode(raw.hostname)}:${raw.port}`,
  host: decode(raw.hostname),
  user: decode(raw.ssh_username),
  os: decode(raw.os_name),
  status: raw.status,
  error: raw.last_error ?? '',
  isKeyChecked: Number(raw.hostkey_verified) === 1,
  isLost: raw.credential_missing === true
})

/** @param {object} raw Account given by list_accounts @param {function(string): string} decode Entity decoder @returns {object} */
export const readAccount = (raw, decode) => ({
  id: Number(raw.id),
  server: Number(raw.endpoint_id),
  login: decode(raw.username),
  item: { id: Number(raw.item_id), name: decode(raw.item_label), folder: Number(raw.item_folder) },
  rule: Number(raw.policy_id),
  status: raw.status,
  changed: Number(raw.last_rotation_at_ts) || 0,
  next: Number(raw.next_rotation_at_ts) || 0,
  error: raw.last_rotation_error ?? '',
  tries: Number(raw.retry_count),
  most: Number(raw.max_retries),
  retry: Number(raw.retry_at_ts) || 0,
  isSelf: raw.is_self_target === true
})

/** @param {object} raw Policy given by list_policies @param {function(string): string} decode Entity decoder @returns {object} */
export const readRule = (raw, decode) => ({
  id: Number(raw.id),
  name: decode(raw.label),
  days: Number(raw.frequency_days),
  length: Number(raw.password_length),
  sets: SETS.map(name => Number(raw[name]) === 1),
  first: Number(raw.rotate_on_enroll) === 1,
  isPreset: Number(raw.is_preset) === 1,
  used: Number(raw.in_use)
})

/** @param {object} rule Policy @returns {object} What create_policy, update_policy and preview_password read */
export const writeRule = rule => ({
  id: rule.id,
  label: rule.name.trim(),
  frequency_days: Number(rule.days),
  password_length: Number(rule.length),
  ...Object.fromEntries(SETS.map((name, at) => [name, rule.sets[at] ? 1 : 0])),
  rotate_on_enroll: rule.first ? 1 : 0
})

/** @param {object} rule Policy being written @returns {boolean} The server would take it */
export const isRuleFine = rule => rule.name.trim() !== '' && Number.isInteger(Number(rule.days)) && rule.days >= 1 && rule.days <= 3650 &&
  Number.isInteger(Number(rule.length)) && rule.length >= 8 && rule.length <= 128 && rule.sets.includes(true)

/**
 * @param {string} code Code of the server, such as ERR_TIMEOUT
 * @param {object} texts Texts of the page
 * @returns {string} What happened, in words
 */
export const whyOf = (code, texts) => texts['linux_why_' + String(code).replace(/^ERR_/, '').toLowerCase()] ?? fill(texts.linux_why_other, { code: code || '?' })

const isStopped = account => account.status !== 'active'
const isLate = account => account.status === 'active' && account.tries > 0

/**
 * @param {object} account Account
 * @param {object} server Its server
 * @param {object} texts Texts of the page
 * @param {{day: function(number): string, moment: function(number): string, now: number}} clock Dates in words, and the time in seconds
 * @returns {{tone: string, say: string, stopped: boolean}}
 */
export function accountSays (account, server, texts, clock) {
  if (isStopped(account)) {
    const why = whyOf(account.error, texts)
    return { tone: 'error', stopped: true, say: account.tries > 0 ? count(texts, 'linux_stopped_after', account.tries, { why }) : fill(texts.linux_stopped, { why }) }
  }
  const isHeld = server.status === 'disabled'
  if (isLate(account) && !isHeld) {
    return { tone: 'warning', stopped: false, say: fill(texts.linux_missed, { n: account.tries, all: account.most, why: whyOf(account.error, texts), at: clock.moment(account.retry || account.next) }) }
  }
  const changed = account.changed ? fill(texts.linux_changed, { date: clock.day(account.changed) }) : texts.linux_never_changed
  const next = isHeld
    ? texts.linux_next_held
    : account.isSelf || !account.next ? texts.linux_next_by_hand : account.next <= clock.now ? texts.linux_next_soon : fill(texts.linux_next, { date: clock.day(account.next) })
  return { tone: 'calm', stopped: false, say: `${changed} ${next}` }
}

/**
 * @param {object} server Server
 * @param {Array<object>} accounts Its accounts
 * @param {object} texts Texts of the page
 * @param {{day: function(number): string, now: number}} clock Dates in words, and the time in seconds
 * @returns {{kind: string, tone: string, say: string}} `kind` is lost, key, paused, down or fine
 */
export function serverSays (server, accounts, texts, clock) {
  if (server.isLost) return { kind: 'lost', tone: 'error', say: texts.linux_lost }
  if (server.error === 'ERR_HOSTKEY_MISMATCH') return { kind: 'key', tone: 'error', say: texts.linux_key_changed }
  if (server.status === 'disabled') return { kind: 'paused', tone: 'calm', say: texts.linux_paused }
  if (server.status !== 'active') return { kind: 'down', tone: 'warning', say: whyOf(server.error, texts) }
  const unchecked = server.isKeyChecked ? '' : ' ' + texts.linux_unchecked
  if (accounts.length === 0) return { kind: 'fine', tone: 'calm', say: texts.linux_no_account + unchecked }
  const stopped = accounts.filter(isStopped).length
  const late = accounts.filter(isLate).length
  if (stopped + late > 0) {
    return { kind: 'fine', tone: 'warning', say: count(texts, stopped ? 'linux_need_you' : 'linux_late', stopped || late, { all: accounts.length }) + unchecked }
  }
  const next = Math.min(...accounts.filter(account => account.next && !account.isSelf).map(account => account.next))
  const when = !Number.isFinite(next) ? '' : ' ' + (next <= clock.now ? texts.linux_first_soon : fill(texts.linux_first, { date: clock.day(next) }))
  return { kind: 'fine', tone: 'calm', say: count(texts, 'linux_accounts', accounts.length) + when + unchecked }
}

/** @param {{tone: string, kind: string}} says From serverSays() @param {string} use Tile: all, see or paused @returns {boolean} */
export const isIn = (says, use) => use === 'all' || (use === 'see' ? says.tone !== 'calm' : says.kind === 'paused')

/**
 * @param {Array<object>} servers Servers
 * @param {Array<object>} accounts Accounts of all of them
 * @param {object} texts Texts of the page
 * @param {object} clock Dates in words
 * @returns {Array<object>} Servers with their accounts and what they say, trouble first
 */
export const drawServers = (servers, accounts, texts, clock) => servers.map(server => {
  const own = accounts.filter(account => account.server === server.id)
  return { ...server, accounts: own.map(account => ({ ...account, ...accountSays(account, server, texts, clock) })), says: serverSays(server, own, texts, clock) }
}).sort((one, other) => TONES.indexOf(one.says.tone) - TONES.indexOf(other.says.tone) || one.name.localeCompare(other.name))

/** @param {object} server Server from drawServers() @param {string} term What is typed @returns {boolean} */
export const matches = (server, term) => plain([server.name, server.where, ...server.accounts.map(({ login }) => login)].join(' ')).includes(plain(term.trim()))

/**
 * Accounts of a server that TeamPass does not manage yet, with the items that have the same login.
 *
 * @param {Array<{username: string, uid: number, shell: string}>} found Accounts read on the server
 * @param {Array<{id: number, label: string, login: string}>} items Items that can be managed
 * @param {Array<object>} managed Accounts of this server already managed
 * @returns {Array<{login: string, about: string, items: Array<{value: number, label: string}>, item: number|undefined}>} `item` is chosen when there is only one
 */
export const offered = (found, items, managed) => found.filter(({ username }) => !managed.some(({ login }) => login === username)).map(({ username, uid, shell }) => {
  const own = items.filter(({ login }) => login === username).map(({ id, label }) => ({ value: id, label }))
  return { login: username, about: [uid, shell].filter(part => part !== undefined && part !== '').join(', '), items: own, item: own.length === 1 ? own[0].value : undefined }
})

/**
 * @param {object} row Line of the history of an account
 * @param {object} texts Texts of the page
 * @returns {{tone: string, say: string}}
 */
export function pastSays (row, texts) {
  const why = row.error ? whyOf(row.error, texts) : ''
  const who = row.user_login || texts.linux_someone
  const failed = row.result === 'failure'
  if (row.action_type === 'rotation') {
    if (failed) return { tone: 'error', say: fill(texts.linux_past_missed, { why }) }
    return { tone: 'calm', say: row.trigger === 'manual' && !row.is_system ? fill(texts.linux_past_by_hand, { who }) : texts.linux_past_alone }
  }
  if (row.action_type === 'rotation_retry_scheduled') return { tone: 'warning', say: fill(texts.linux_past_retry, { why }) }
  if (row.action_type === 'rotation_suspended') return { tone: 'error', say: fill(texts.linux_past_suspended, { why }) }
  if (row.action_type === 'hostkey_mismatch') return { tone: 'error', say: texts.linux_key_changed }
  if (row.action_type === 'account_add') return { tone: 'calm', say: fill(texts.linux_past_added, { who }) }
  if (row.action_type === 'account_reset') return { tone: 'calm', say: fill(texts.linux_past_resumed, { who }) }
  if (row.action_type === 'ssh_credential_sync') return failed ? { tone: 'error', say: fill(texts.linux_past_missed, { why }) } : { tone: 'calm', say: texts.linux_past_synced }
  return { tone: failed ? 'error' : 'calm', say: row.action_type }
}

/** @param {string} text Fingerprint @returns {string} The same in groups of four, easier to read out */
export const spaced = text => text.replace(/^SHA256:/, '').replace(/(.{4})(?=.)/g, '$1 ')
