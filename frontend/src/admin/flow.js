// Data and decisions of the control centre: indicators, decisions, map of the instance, replay of the last days.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createIconList } from '../items/icons.js'
import { createClient, sessionLeft } from '../shared/client.js'
import { PAGES, changedFields, changedRules, fieldsOf, isWithin } from './pages.js'

const HANDLER = 'sources/pilot.queries.php'
const USERS = 'sources/users.queries.php'
const DAY = 86400
/** Days without a sign-in from which an account sleeps. */
const AWAY = 90

/** Subjects of the menu, in the order of the quarters of the dial. */
export const TOPICS = [
  { id: 'people', icon: 'i-lucide-users' },
  { id: 'security', icon: 'i-lucide-shield-check' },
  { id: 'server', icon: 'i-lucide-server' },
  { id: 'proof', icon: 'i-lucide-clipboard-check' }
]
/** Subjects of the menu. The last one is a matter of taste: it has no indicator. */
export const SUBJECTS = [...TOPICS, { id: 'shape', icon: 'i-lucide-palette' }]
/** How an indicator is, the worst last. */
export const STATES = {
  good: { icon: 'i-lucide-check', text: 'text-success', dot: 'bg-success', stroke: 'var(--ui-success)' },
  watch: { icon: 'i-lucide-arrow-up-right', text: 'text-warning', dot: 'bg-warning', stroke: 'var(--ui-warning)' },
  act: { icon: 'i-lucide-triangle-alert', text: 'text-error', dot: 'bg-error', stroke: 'var(--ui-error)' }
}
/** Effects of a rule on somebody, the worst first. */
export const KINDS = ['lost', 'step', 'eased', 'off']
/** Above this number of accounts, only the ones a rule touches are drawn. */
export const CROWD = 200

/**
 * @param {string} text Text holding marks such as #n#
 * @param {object} values Value of each mark
 * @returns {string}
 */
export const fill = (text, values) => Object.entries(values).reduce((filled, [name, value]) => filled.replaceAll(`#${name}#`, () => String(value)), text)

/**
 * @param {object} texts Texts of the page
 * @param {string} view Page of the control centre
 * @returns {string}
 */
export const nameOf = (texts, view) => texts['pilot_topic_' + view]

// ---- indicators

/**
 * @param {number|null} value Figure of an indicator
 * @returns {string} As it is read, a dash when there is nothing to count
 */
export const figureOf = value => value === null ? '–' : value.toLocaleString(globalThis.document?.documentElement.lang || undefined)

/**
 * @param {Array<object>} gauges Indicators
 * @returns {object} The furthest from its goal
 */
export const worstOf = gauges => {
  const states = Object.keys(STATES)
  return [...gauges].sort((one, other) => states.indexOf(other.state) - states.indexOf(one.state) || one.fill - other.fill)[0]
}

/**
 * @param {Array<number|null>|null} past Last days, the oldest first
 * @returns {string} 'up', 'down' or 'flat'
 */
export function moveOf (past) {
  const known = (past ?? []).filter(value => value !== null)
  const move = known.length > 1 ? Math.round(known.at(-1) - known[0]) : 0
  return move > 0 ? 'up' : move < 0 ? 'down' : 'flat'
}

/**
 * Line of the last days. A single day is not a past: nothing is drawn.
 *
 * @param {object} gauge Indicator
 * @param {number} width Size of the drawing
 * @param {number} height Size of the drawing
 * @returns {{line: string, goal: string, x: Function, y: Function}|null}
 */
export function curve ({ past, line }, width, height) {
  const known = (past ?? []).filter(value => value !== null)
  if (known.length < 2) return null
  const low = Math.min(line, ...known)
  const span = Math.max(line, ...known) - low || 1
  const x = index => (4 + index / (past.length - 1) * (width - 8)).toFixed(1)
  const y = value => (height - 5 - (value - low) / span * (height - 10)).toFixed(1)
  const path = past.map((value, index) => value === null ? '' : `${(past[index - 1] ?? null) === null ? 'M' : 'L'}${x(index)} ${y(value)}`).join('')
  return { line: path, goal: y(line), x, y }
}

const polar = (radius, angle) => [radius * Math.sin(angle), -radius * Math.cos(angle)]
const wedge = (from, to, start, end) => {
  const [a, b, c, d] = [polar(from, start), polar(to, start), polar(to, end), polar(from, end)].map(point => point.map(value => value.toFixed(1)).join(' '))
  return `M${a}L${b}A${to} ${to} 0 0 1 ${c}L${d}A${from} ${from} 0 0 0 ${a}Z`
}

/**
 * Petals of the dial, a quarter for each subject, clockwise from the top.
 *
 * @param {Array<object>} gauges Indicators
 * @returns {Array<object>} Each indicator with its shapes and the place of its icon
 */
export function petals (gauges) {
  const [near, far, seat] = [74, 212, 236]
  return TOPICS.flatMap(({ id }, quarter) => {
    const list = gauges.filter(({ topic }) => topic === id)
    const size = (Math.PI / 2 - 0.1) / list.length
    return list.map((entry, index) => {
      const start = quarter * Math.PI / 2 + 0.05 + index * size + 0.014
      const end = start + size - 0.028
      return { ...entry, back: wedge(near, far, start, end), front: wedge(near, near + (far - near) * entry.fill, start, end), at: polar(seat, (start + end) / 2) }
    })
  })
}

// ---- map of the instance

// Neighbours on the map share a trade, whatever this server has
const ROUND = ['people', 'directory', 'api', 'redis', 'base', 'crypto', 'syslog', 'cores', 'tasks', 'backup', 'mail', 'linux', 'live']

/**
 * @param {Array<object>} organs Parts of the instance
 * @param {boolean} small The map is as narrow as a phone
 * @returns {Object<string, [number, number]>} Place of each part, in percent
 */
export function places (organs, small) {
  const round = ROUND.filter(id => organs.some(organ => organ.id === id))
  const start = -145 * Math.PI / 180
  return Object.fromEntries(round.map((id, index) => {
    const angle = start + index * 2 * Math.PI / round.length
    // One in two is nearer: the names have room, and it looks alive
    const near = !small && index % 2 === 1 ? 0.8 : 1
    return [id, [50 + Math.cos(angle) * (small ? 35 : 40) * near, 48 + Math.sin(angle) * 40 * near]]
  }))
}

/**
 * @param {[number, number]} place Place of a part
 * @returns {string} Path from the middle, slightly bent so that it reads as a vessel and not as a diagram
 */
export const wire = ([x, y]) => `M50 48 Q${(50 + x) / 2 + (y - 48) * 0.13} ${(48 + y) / 2 - (x - 50) * 0.13} ${x} ${y}`

// ---- test bench

/**
 * @param {object} bench Rules and use, from the server
 * @returns {Object<string, string>} Notch in place of each rule that can be moved
 */
export const inPlace = bench => Object.fromEntries(bench.faders.filter(({ locked }) => !locked).map(({ key, now }) => [key, now]))

const stepOf = (bench, key, levels) => bench.faders.find(fader => fader.key === key)?.steps.find(({ id }) => id === levels[key])

// Same rules as pilotFactorIsAsked() and pilotDisplaysNeeded(), pilot_logic.php
/** @param {object} person Somebody @param {{admins: boolean, roles: Array<number>}} step Whom it is asked to @returns {boolean} */
export const isAsked = (person, step) => person.admin ? step.admins : person.mfa && (step.roles.length === 0 || step.roles.some(role => person.roles.includes(role)))
const displays = (times, seconds, longer) => Math.max(1, Math.ceil(times * seconds / Math.max(1, longer)))
const isClosed = (person, days) => days > 0 && !person.admin && person.away > days
const canPrint = (person, step) => !person.admin && step.roles.some(role => person.roles.includes(role))

/**
 * What the last days would have been with other rules. An effect without a date holds from the first day.
 *
 * @param {object} bench Rules and use, from the server
 * @param {number} now Seconds
 * @param {Object<string, string>} from Notches in place
 * @param {Object<string, string>} to Notches tried
 * @param {number} since Only what happened from then on, in seconds
 * @returns {Array<{person: number, at: number, kind: string, key: string, what: string, value: number}>}
 */
export function replay (bench, now, from, to, since = 0) {
  const events = []
  const add = (key, kind, what, person, value = 0, at = 0) => {
    if (at === 0 || at >= since) events.push({ key, kind, what, person, value, at })
  }
  const moved = key => from[key] !== undefined && to[key] !== undefined && from[key] !== to[key] && [stepOf(bench, key, from), stepOf(bench, key, to)]

  const factor = moved('factor')
  const away = moved('away')
  const api = moved('api')
  const print = moved('print')
  bench.people.forEach((person, index) => {
    if (factor && !person.factor) {
      const [before, after] = factor.map(step => isAsked(person, step))
      if (after && !before) add('factor', 'step', 'factor', index)
      if (before && !after) add('factor', 'eased', 'factor', index)
    }
    if (away && isClosed(person, away[1].value) && !isClosed(person, away[0].value)) add('away', 'off', 'away', index, person.away)
    if (api && person.apiAllowed) {
      if (to.api === 'off') add('api', person.api ? 'lost' : 'off', 'api', index)
      else if (to.api === 'used' && !person.api) add('api', 'off', 'api', index)
    }
    if (print && canPrint(person, print[0]) && !canPrint(person, print[1])) add('print', person.prints > 0 ? 'lost' : 'off', 'print', index, person.prints)
  })

  const links = moved('links')
  if (links) {
    const [before, after] = links.map(({ value }) => value * 24)
    for (const { person, at, hours } of bench.links) {
      if (hours === null) continue
      const read = at + hours * 3600
      if (hours > after && hours <= before) add('links', 'lost', 'links', person, hours, read)
      if (hours > before && hours <= after) add('links', 'eased', 'links', person, hours, read)
    }
  }
  const shown = moved('shown')
  if (shown) {
    const [before, after] = shown.map(({ value }) => value)
    for (const { person, at, times } of bench.shown) {
      // How long somebody needed is unknown when once was enough: only that it lasts less is certain
      if (after < before) add('shown', 'step', 'shown', person, 1, at)
      else if (displays(times, before, after) < times) add('shown', 'eased', 'shown', person, times - displays(times, before, after), at)
    }
  }
  return events.sort((one, other) => one.at - other.at)
}

/**
 * @param {number} at Seconds, 0 for the first day
 * @param {number} now Seconds
 * @param {number} days Days replayed
 * @returns {number} Day of the replay, from 1
 */
export const dayOf = (at, now, days) => at === 0 ? 1 : Math.min(days, Math.max(1, days - Math.floor((now - at) / DAY)))

/**
 * Worst effect on each person.
 *
 * @param {Array<object>} events From replay()
 * @returns {Map<number, string>} Person to one of KINDS
 */
export function kindsByPerson (events) {
  const kinds = new Map()
  for (const { person, kind } of events) {
    if (!kinds.has(person) || KINDS.indexOf(kind) < KINDS.indexOf(kinds.get(person))) kinds.set(person, kind)
  }
  return kinds
}

/**
 * What stays open without being needed. A door nobody can open is not listed.
 *
 * @param {object} bench Rules and use, from the server
 * @param {number} now Seconds
 * @param {Object<string, string>} levels Notches
 * @returns {Array<{id: string, value: number}>}
 */
export function openDoors (bench, now, levels) {
  const step = key => stepOf(bench, key, levels)
  const count = test => bench.people.filter(test).length
  const days = step('away')?.value ?? 0
  const factor = step('factor')
  const doors = [{ id: 'factor', value: count(person => !person.factor && !(factor && isAsked(person, factor)) && !isClosed(person, days)) }]
  const links = step('links')
  if (links) doors.push({ id: 'links', value: bench.links.filter(({ at, hours, closed }) => hours === null && !closed && now - at < links.value * DAY).length })
  doors.push({ id: 'away', value: count(person => !person.admin && person.away > AWAY && !isClosed(person, days)) })
  if (step('api')) doors.push({ id: 'api', value: ['used', 'off'].includes(levels.api) ? 0 : count(person => person.apiAllowed && !person.api) })
  const print = step('print')
  if (print) doors.push({ id: 'print', value: count(person => canPrint(person, print)) })
  return doors
}

/**
 * People by role. Somebody who holds several roles stands with the first one only.
 *
 * @param {object} bench Rules and use, from the server
 * @returns {Array<{role: number|string, people: Array<number>}>} `role`: its id, 'admin' or 'none'
 */
export function groups (bench) {
  const known = new Map([['admin', []], ...Object.keys(bench.roles).map(id => [Number(id), []]), ['none', []]])
  bench.people.forEach(({ admin, roles }, index) => known.get(admin ? 'admin' : roles[0] ?? 'none').push(index))
  return [...known].filter(([, people]) => people.length > 0).map(([role, people]) => ({ role, people })).sort((one, other) => other.people.length - one.people.length)
}

// ---- page

/**
 * @param {object} config Data written by app/core/admin_v2.php
 * @returns {object} State of the page, to make reactive
 */
export function createPilotState (config) {
  return {
    // Everything the page shows, null until the first answer
    page: null,
    problem: '',
    // Name of the action in progress
    busy: '',
    confirmMfa: null,
    // Page of the control centre: 'today', a subject, one of PAGES, or 'rules'
    view: config.view || 'today',
    // Indicator opened
    gauge: '',
    // Decision on top of the pile, chosen by the administrator
    open: '',
    draft: {},
    // Data of the pages that settle something, null until they are opened
    pages: Object.fromEntries(Object.keys(PAGES).map(id => [id, null])),
    // Rules touched on each of them, and rights painted: kept while another page is open
    rules: Object.fromEntries(Object.keys(PAGES).map(id => [id, {}])),
    painted: {},
    // Something is written on the record of an account, and not applied
    writing: false,
    // Fields typed and not saved
    fields: Object.fromEntries(Object.keys(PAGES).map(id => [id, {}])),
    // What a page opens on: { filter, person, add, leave }
    wish: null,
    // The bench replays an observation from this moment, in seconds
    since: 0,
    named: false,
    // The directories are being asked whether they work
    checking: false,
    // Newer version of TeamPass, null when there is none
    release: null,
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createPilotState()
 * @param {object} config Data written by app/core/admin_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createPilotFlow (state, config, env) {
  const { texts } = config
  const client = createClient(state, config, env, config.handler ?? HANDLER)

  /** @param {string} topic Only the decisions of this subject */
  const waiting = topic => (state.page?.decisions ?? []).filter(decision => topic === undefined || decision.topic === topic)

  const isPage = view => state.pages[view] !== undefined

  const keepPage = (view, data) => {
    state.pages[view] = data
    // What was applied meanwhile, here or elsewhere, is no longer a draft
    state.rules[view] = changedRules(data.rules ?? [], state.rules[view])
    state.fields[view] = changedFields(fieldsOf(data), state.fields[view])
    if (view === 'rights') {
      // A role or a folder that is gone, or no longer in the hands of the reader, takes what was painted for it
      const roles = new Set(data.roles.map(({ id }) => id))
      const folders = new Map(data.folders.map(folder => [folder.id, folder]))
      state.painted = Object.fromEntries(Object.entries(state.painted).filter(([key, type]) => {
        const [role, id] = key.split(':').map(Number)
        const folder = folders.get(id)
        return roles.has(role) && folder !== undefined && !folder.locked && isWithin(type, folder.own)
      }))
    }
  }

  // Opened again, a page shows what it had until the server answers
  const openPage = async (view, report = client.report) => {
    try {
      keepPage(view, (await client.ask('pilot_view', { view })).view)
      isDown = false
    } catch (error) {
      report(error)
    }
  }
  // Pages read themselves again every few seconds: a server that does not answer is told once
  let isDown = false
  const reportOnce = error => {
    if (!isDown) client.report(error)
    isDown = true
  }

  const go = (view, wish = null) => {
    state.view = view
    state.open = ''
    state.gauge = ''
    state.wish = wish
    return isPage(view) ? openPage(view) : undefined
  }

  const show = page => {
    const first = state.page === null
    state.page = page
    state.named = page.bench.named
    if (first && !config.view) state.view = page.start
    // A notch may have gone with what was settled
    const now = inPlace(page.bench)
    state.draft = Object.fromEntries(Object.entries(now).map(([key, id]) => {
      const kept = page.bench.faders.find(fader => fader.key === key).steps.some(step => step.id === state.draft[key])
      return [key, first || !kept ? id : state.draft[key]]
    }))
    if (!page.bench.watch) state.since = 0
  }

  const run = async (type, data = {}) => {
    if (state.busy !== '') return null
    state.busy = type
    try {
      const { view } = state
      const payload = { names: state.named, ...(isPage(view) ? { view } : {}), ...data }
      let answer
      try {
        answer = await client.ask(type, payload)
      } catch (error) {
        // Only an explicit MFA warning can be acknowledged. The server checks the whole change again.
        if (error.answer?.confirm_mfa !== true || !state.confirmMfa) throw error
        if (!await state.confirmMfa(error.message)) return null
        answer = await client.ask(type, { ...payload, confirm_mfa: true })
      }
      if (answer.page) show(answer.page)
      if (answer.view) keepPage(data.view ?? view, answer.view)
      return answer
    } catch (error) {
      // Nothing to show yet, neither the control centre nor a page alone
      if (state.page === null && !state.pages[state.view]) {
        if (!client.isOver(error)) state.problem = error.message
      } else {
        client.report(error)
      }
      return null
    } finally {
      state.busy = ''
    }
  }

  const load = async () => {
    state.problem = ''
    await run('pilot_get')
    // The page the control centre opens on was not known yet
    if (state.page !== null && isPage(state.view) && state.pages[state.view] === null) await openPage(state.view)
  }

  // The server asks GitHub, twice a day at most
  const askRelease = async () => {
    try {
      const answer = await client.ask('get_teampass_latest_release', null, {}, 'sources/admin.queries.php')
      if (answer.has_update === true && /^https:\/\/github\.com\//.test(answer.release_url)) {
        state.release = { version: answer.latest_version, url: answer.release_url }
      }
    } catch (error) {
      // A server without access to the Internet knows nothing newer
    }
  }

  /**
   * Asks the directories whether they still accept TeamPass. The server asks each one once an hour at most, unless
   * it is wanted now. What they say goes to the menu, the map and their page.
   *
   * @param {{now?: boolean, from?: string}} asked
   */
  let asking = null
  const askDirectories = async (asked = {}) => {
    // One question at a time: the answer on its way is enough, unless it is wanted now
    if (asking) {
      await asking
      if (!asked.now) return
    }
    state.checking = true
    asking = client.ask('pilot_directories', { names: state.named, ...asked }).then(answer => {
      if (answer.page) show(answer.page)
    }).catch(error => {
      if (client.isOver(error) || asked.now) client.report(error)
    }).finally(() => {
      state.checking = false
      asking = null
    })
    await asking
  }

  /** Puts the bench on some notches, the others where they are. */
  const prepare = (chosen, since = 0) => {
    state.draft = { ...inPlace(state.page.bench) }
    for (const [key, id] of Object.entries(chosen)) {
      if (state.page.bench.faders.find(fader => fader.key === key)?.steps.some(step => step.id === id)) state.draft[key] = id
    }
    state.since = since
    go('rules')
  }

  // Reads something the page shows beside its data
  const quietly = async (type, data = {}) => {
    try {
      return await client.ask(type, data)
    } catch (error) {
      client.report(error)
      return null
    }
  }

  const undo = async batch => {
    if (await run('pilot_undo', { batch })) {
      state.draft = inPlace(state.page.bench)
      env.notify('success', texts.pilot_undone_done)
    }
  }

  return {
    // Every icon a folder can have
    icons: createIconList(env, config.sessionKey),
    start: async () => {
      await load()
      if (state.page !== null) await Promise.all([askRelease(), askDirectories()])
    },
    load,
    waiting,
    go,
    prepare,
    undo,

    /** Settles a decision. @returns {Promise<string>} Batch to undo it, '' when nothing was done */
    settle: async ({ id, fader, step, title }) => {
      const { open } = state
      const answer = await run('pilot_settle', { id, title, step: step ?? '' })
      if (!answer) return ''
      // Another decision may have been opened meanwhile
      if (state.open === open) state.open = ''
      if (fader) state.draft[fader] = inPlace(state.page.bench)[fader]
      return answer.batch
    },
    later: async ({ id }) => {
      const { open } = state
      const done = await run('pilot_later', { id }) !== null
      if (done && state.open === open) state.open = ''
      return done
    },
    recall: () => run('pilot_later_forget'),
    /** Opens the control centre on this page from now on. */
    pin: () => run('pilot_start', { view: state.view }),
    moved: () => {
      const now = inPlace(state.page.bench)
      return Object.keys(now).filter(key => state.draft[key] !== now[key])
    },
    /** @param {string} how 'apply' or 'watch' */
    send: async how => {
      const answer = await run('pilot_bench', { how, chosen: { ...state.draft } })
      if (!answer) return null
      state.draft = inPlace(state.page.bench)
      state.since = 0
      return answer
    },
    stopWatch: async () => {
      if (await run('pilot_watch_stop')) state.since = 0
    },
    // ---- pages that settle something

    /** @returns {Promise<object|null>} Everything the palette finds by its name */
    readFindable: async () => (await quietly('pilot_find'))?.findable ?? null,
    /** @param {number} id Account @returns {Promise<object|null>} Its passkeys, and the keys being prepared */
    readAccount: async id => (await quietly('pilot_account', { id }))?.sheet ?? null,
    /** @returns {Promise<object|null>} Folders, and rights of the roles on them */
    readAccess: async () => (await quietly('pilot_access'))?.access ?? null,
    /** @param {number} id Person who leaves @returns {Promise<object|null>} `known`: shared passwords it can read, null when the rule that lists them is off */
    readKnown: id => quietly('pilot_known', { id }),
    /** Card and roles of some accounts, together. @param {Array<number>} ids @param {{card: object, roles: object}} change */
    changePeople: (ids, change) => run('pilot_people', { ids, ...change }),
    /**
     * What somebody did.
     *
     * @param {number} id Account
     * @param {object} asked {period, from, to, activity, channel, term, start}
     * @returns {Promise<{lines: Array<object>, total: number}|null>}
     */
    readActivity: async (id, { period, from, to, activity, channel, term, start }) => {
      try {
        const answer = await client.request(() => env.post('sources/users.logs.datatable.php', {
          userId: id, start, length: 50, period, activity, channel, 'search[value]': term, ...(period === 'custom' ? { date_from: from, date_to: to } : {})
        }))
        const { aaData, iTotalDisplayRecords } = client.read(answer, text => JSON.parse(text))
        return {
          total: Number(iTotalDisplayRecords),
          lines: aaData.map(([at, what, on, by, , from]) => ({ at: env.decodeEntities(at), what: env.decodeEntities(what), on: env.decodeEntities(on), api: by === 'api', from: env.decodeEntities(from ?? '') }))
        }
      } catch (error) {
        client.report(error)
        return null
      }
    },
    /** @param {string} domain Domain of an address @returns {Promise<boolean>} No folder nor role has its name */
    isDomainFree: async domain => {
      try {
        const answer = await client.request(() => env.post(USERS, { type: 'check_domain', domain }))
        const { folder, role } = client.read(answer, text => JSON.parse(text))
        return folder === 'not_exists' && role === 'not_exists'
      } catch (error) {
        client.report(error)
        return false
      }
    },
    /**
     * Gives an account to people of the directory, one after the other.
     *
     * @param {string} authType 'ldap' or 'oauth2'
     * @param {Array<object>} people {login, first, last, mail, roles}
     * @returns {Promise<{added: number, refused: Array<string>}|null>}
     */
    addFromDirectory: async (authType, people) => {
      if (state.busy !== '') return null
      state.busy = 'add_user_from_ad'
      const refused = []
      try {
        for (const { login, first, last, mail, roles, name } of people) {
          try {
            const answer = await client.ask('add_user_from_ad', { login, name: first, lastname: last, email: mail, roles, authType }, {}, USERS)
            // The keys of an OAuth2 account are already being prepared
            if (answer.user_code) await client.ask('create_new_user_tasks', { user_id: answer.user_id, user_code: answer.user_code }, {}, USERS)
          } catch (error) {
            if (client.isOver(error)) return null
            refused.push(`${name}: ${error.message}`)
          }
        }
        await openPage('accounts')
        return { added: people.length - refused.length, refused }
      } finally {
        state.busy = ''
      }
    },
    /** @param {Array<number>} ids Accounts @param {string} act What to do @param {object} more Details of it */
    changeAccounts: (ids, act, more = {}) => run('pilot_accounts', { ids, do: act, ...more }),
    /** @param {string} view Page @param {object} fields Setting => value */
    writeFields: async (view, fields) => {
      const answer = await run('pilot_fields', { view, fields })
      if (answer) state.fields[view] = {}
      return answer
    },
    /** @param {{list: string, ip: string, note: string, keep: boolean}} address Address to put in a list, or to take out */
    changeAddress: address => run('pilot_address', address),
    free: ({ source, value }) => run('pilot_free', { source, value }),
    /** @param {{id: string, name: string}} group Group of the directory @param {number} role Role it gives, 0 for none */
    linkGroup: ({ id, name }, role) => run('pilot_group', { group: id, name, role }),
    /** Signs somebody in to the directory, for nothing else than seeing it. @returns {Promise<object|null>} */
    tryDirectory: async (login, password) => {
      if (state.busy !== '') return null
      state.busy = 'pilot_try'
      try {
        return (await client.ask('pilot_try', { login, password })).walk
      } catch (error) {
        client.report(error)
        return null
      } finally {
        state.busy = ''
      }
    },
    /** @param {Object<string, {every: string, at: string, day: number}>} plans Task => when it starts */
    plan: plans => run('pilot_plan', { plans }),
    disconnect: id => run('pilot_leave', { id }),
    /** Signs out one of the people signed in with a shared account. @param {number} id Account @param {number} session Its session */
    closeSession: (id, session) => run('pilot_session_close', { id, session }),
    /** Devices paired, thirty at a time. @param {string} term @param {number} from @returns {Promise<{devices: Array<object>, has_more: boolean}|null>} */
    readDevices: (term, from) => quietly('pilot_devices', { term, from }),
    /** Closes the access of a device. @param {number} person Its owner @param {number} id */
    removeDevice: (person, id) => run('pilot_device_remove', { person, id }),
    /** Key of the server, only read when it is asked for. @param {boolean} make Make it: there is none @returns {Promise<string>} */
    serverKey: async make => (await (make ? run : quietly)('pilot_server_key', { make }))?.key ?? '',
    /** Lets an item be modified again: what its editor is typing cannot be saved any more. */
    freeItem: id => run('pilot_free_item', { id }),
    /** @returns {Promise<Array<object>|null>} Everybody else who is connected, null when it is not known */
    others: async () => {
      try {
        return (await client.ask('pilot_here')).here
      } catch (error) {
        client.report(error)
        return null
      }
    },
    /** Signs everybody else out. @returns {Promise<boolean>} */
    disconnectOthers: async () => {
      if (state.busy !== '') return false
      state.busy = 'pilot_leave'
      try {
        await client.ask('disconnect_users_logged_in', null, {}, 'sources/users.queries.php')
        return true
      } catch (error) {
        client.report(error)
        return false
      } finally {
        state.busy = ''
      }
    },
    /** Sends a backup kept on the computer. @param {File} file @param {string} name Name it is sent with @returns {Promise<number|null>} Operation to restore it */
    sendBackup: async (file, name) => {
      if (state.busy !== '') return null
      state.busy = 'restore_db'
      try {
        const given = await client.request(() => env.post('sources/main.queries.php', {
          type: 'save_token', type_category: 'action_system', size: 25, capital: true, numeric: true, ambiguous: true, reason: 'restore_db', duration: 60, key: config.sessionKey
        }))
        const token = client.read(given, text => JSON.parse(text)[0].token)
        const sent = await client.request(() => env.sendFile(file, name, { PHPSESSID: config.sessionKey, type_upload: 'restore_db', user_token: token }))
        return Number(client.refuse(client.read(sent, text => env.codec.decode(text, config.sessionKey))).operation_id)
      } catch (error) {
        client.report(error)
        return null
      } finally {
        state.busy = ''
      }
    },
    /** Reads the page again, for what the background tasks do meanwhile. */
    refresh: () => state.busy === '' && isPage(state.view) ? openPage(state.view, reportOnce) : undefined,
    /** Reads something from a handler of the former pages, without touching the page. @returns {Promise<object|null>} */
    read: async (type, data, url, fields = {}, onError = client.report) => {
      try {
        return await client.ask(type, data, fields, url)
      } catch (error) {
        if (client.isOver(error)) client.report(error)
        else onError(error)
        return null
      }
    },
    askDirectories,
    /** Sends an email to the administrator. A refusal is the answer looked for. @returns {Promise<object|null>} */
    tryMail: async () => {
      if (state.busy !== '') return null
      state.busy = 'admin_email_test_configuration'
      try {
        const { email, debug } = await client.ask(state.busy, null, {}, 'sources/admin.queries.php')
        return { fine: true, mail: email, why: '', trace: debug ?? '' }
      } catch (error) {
        if (!error.answer) client.report(error)
        return error.answer ? { fine: false, mail: '', why: error.message, trace: error.answer.debug ?? '' } : null
      } finally {
        state.busy = ''
      }
    },
    /** Events of the last days. @param {{from: string, to: string, kind: string, term: string, most: number, write: boolean}} asked @returns {Promise<object|null>} */
    readLog: async asked => {
      try {
        return await client.ask('pilot_log', asked)
      } catch (error) {
        client.report(error)
        return null
      }
    },
    /** Counts the events asked, or erases them. @param {object} asked Period and filters, with `erase` and the `at` of the count @returns {Promise<object|null>} */
    cleanLog: async asked => {
      if (state.busy !== '') return null
      state.busy = 'pilot_log_clean'
      try {
        return await client.ask('pilot_log_clean', asked)
      } catch (error) {
        client.report(error)
        return null
      } finally {
        state.busy = ''
      }
    },
    /** Use of a period. @param {object} asked Period, bars and filters @returns {Promise<object|null>} */
    readUsage: async asked => {
      try {
        return (await client.ask('pilot_usage', asked)).usage
      } catch (error) {
        client.report(error)
        return null
      }
    },
    /** Changes of the Linux passwords. @param {object} asked Days, bars @returns {Promise<object|null>} */
    readRotations: async asked => {
      try {
        return (await client.ask('pilot_rotations', asked)).rotations
      } catch (error) {
        client.report(error)
        return null
      }
    },
    /** Answers a search. @param {object} asked Search, `write` for the file @returns {Promise<{total: number, rows: Array<object>, csv: string}|null>} */
    search: async asked => {
      try {
        return (await client.ask('pilot_search', asked)).found
      } catch (error) {
        client.report(error)
        return null
      }
    },
    /** Keeps a search, or forgets it. @param {object} search Search with its name, its id once kept, `forget` */
    keepSearch: search => run('pilot_search_keep', search),
    /** Turns a rule on, without waiting for the bar at the bottom. */
    turnOn: (view, id) => run('pilot_sentences', { view, rules: { [id]: { on: true, knobs: {} } } }),
    /** Changes the fields of the items: a group, a field, their order. @param {{do: string}} change */
    shape: change => run('pilot_shape', change),
    /** Keeps an image of the organisation. @param {string} kind 'logo' or 'background' @param {string} image Content, in base 64 */
    keepImage: (kind, image) => run('pilot_image', { kind, image }),
    /** @param {number} id Person who leaves @param {Array<number>} items The passwords to mark */
    markLeaver: (id, items) => run('pilot_leaver', { id, items }),
    paint: async cells => {
      const answer = await run('pilot_rights', { cells })
      if (answer) state.painted = {}
      return answer
    },
    /** @param {string} view Page @param {Array<string>|null} only The only rules to apply, null for all of them */
    applyRules: async (view, only = null) => {
      const rules = changedRules(state.pages[view].rules.filter(({ id }) => only === null || only.includes(id)), state.rules[view])
      const answer = await run('pilot_sentences', { view, rules })
      if (answer) state.rules[view] = only === null ? {} : Object.fromEntries(Object.entries(state.rules[view]).filter(([id]) => !rules[id]))
      return answer
    },
    /** Gives a new role the rights of another. What is painted and not applied stays. @returns {Promise<object|null>} */
    giveRights: cells => run('pilot_rights', { cells }),
    /**
     * Asks a handler of the former pages, then shows the page as it became. `told` says better some refusals: reason => text.
     *
     * @returns {Promise<object|null>}
     */
    askFormer: async (type, data, fields, url, told = {}) => {
      if (state.busy !== '') return null
      state.busy = type
      try {
        const answer = await client.ask(type, data, fields, url)
        if (isPage(state.view)) await openPage(state.view)
        return answer
      } catch (error) {
        const text = told[error.answer?.reason]
        if (text) error.message = text
        client.report(error)
        return null
      } finally {
        state.busy = ''
      }
    },
    showNames: () => run('pilot_get', { names: !state.named }),
    extendSession: client.extendSession,
    tick: client.tick
  }
}
