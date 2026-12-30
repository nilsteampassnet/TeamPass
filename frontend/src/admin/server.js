// Decisions of the pages that hold the server: when each task starts, the way of an email, its text.
// Nothing here touches the DOM nor the server, so the tests run in Node.

/** Minutes between two tasks under which they start together. */
export const TOO_NEAR = 45
/** Last start of the day offered, and the step of a move, in minutes. */
export const LAST_START = 1410
const STEP = 30

/** @param {string} time HH:MM @returns {number} Minutes since midnight */
export const minutesOf = time => Number(time.slice(0, 2)) * 60 + Number(time.slice(3))

/** @param {number} minutes Minutes since midnight @returns {string} HH:MM */
export const timeOf = minutes => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`

/** @param {number} part Place on the line of the day, from 0 to 1 @returns {string} Nearest start */
export const timeAt = part => timeOf(Math.max(0, Math.min(LAST_START, Math.round(part * 1440 / STEP) * STEP)))

/** @param {string} time HH:MM @param {number} way -1 or 1 @returns {string} Next start on that side */
export const nextTime = (time, way) => {
  const minutes = minutesOf(time)
  return timeOf(Math.max(0, Math.min(LAST_START, way > 0 ? Math.floor(minutes / STEP + 1) * STEP : Math.ceil(minutes / STEP - 1) * STEP)))
}

const isPlaced = ({ every }) => every !== 'off' && every !== 'hourly'
// Two different days of the week never meet
const meets = (one, other) => ['daily', 'monthly'].some(every => one.every === every || other.every === every) || one.every === other.every

/**
 * @param {object} plan Task
 * @param {Array<object>} plans All of them
 * @returns {boolean} Another one starts with it
 */
export const isClashing = (plan, plans) => isPlaced(plan) && plans.some(other => other.id !== plan.id && isPlaced(other) && meets(plan, other) && Math.abs(minutesOf(plan.at) - minutesOf(other.at)) < TOO_NEAR)

/**
 * Moves the tasks that start together, the first ones staying where they are.
 *
 * @param {Array<object>} plans Tasks
 * @returns {Object<string, string>} Task => new start, only for the ones that move
 */
export function spread (plans) {
  const placed = []
  const moved = {}
  for (const plan of plans.filter(isPlaced).sort((one, other) => minutesOf(one.at) - minutesOf(other.at))) {
    let at = minutesOf(plan.at)
    while (at < LAST_START && isClashing({ ...plan, at: timeOf(at) }, placed)) at = Math.min(LAST_START, Math.floor(at / STEP + 1) * STEP)
    placed.push({ ...plan, at: timeOf(at) })
    if (timeOf(at) !== plan.at) moved[plan.id] = timeOf(at)
  }
  return moved
}

/**
 * Fields of the way of an email that count, for what is chosen.
 *
 * @param {Array<object>} fields Fields of a step
 * @param {string} transport smtp, microsoft_graph or gmail_api
 * @param {string} mode none, password or microsoft_oauth
 * @returns {Array<object>}
 */
export function mailFields (fields, transport, mode) {
  const uses = { smtp: transport === 'smtp' && mode !== 'microsoft_oauth', mode: transport === 'smtp', password: transport === 'smtp' && mode === 'password', microsoft: transport === 'microsoft_graph' || (transport === 'smtp' && mode === 'microsoft_oauth'), google: transport === 'gmail_api' }
  return fields.filter(field => field.for === '' || uses[field.for])
}

/**
 * Profile sent to the server: everything but the secrets, which are only sent when they are typed.
 *
 * @param {Array<object>} fields All the fields
 * @param {Object<string, string>} draft Setting => what is typed
 * @returns {object}
 */
export function mailProfile (fields, draft) {
  const secrets = fields.filter(({ id, kind }) => kind === 'secret' && draft[id])
  return {
    ...Object.fromEntries(fields.filter(({ kind }) => kind !== 'secret').map(({ id, value }) => [id, draft[id] ?? value])),
    ...Object.fromEntries(secrets.map(({ id }) => [id, draft[id]])),
    secret_actions: Object.fromEntries(secrets.map(({ id }) => [id, 'replace']))
  }
}

// A paragraph or a list ends its line: that one is only for the eyes, and leaves again
const BLOCK_END = '(?:</p>|</li>|</h[1-6]>|</?[uo]l>)'

/** @param {string} html Text of an email as stored @returns {string} With real lines, to be written in */
export const toLines = html => html.replace(/<br\s*\/?>/gi, '\n').replace(new RegExp(BLOCK_END + '(?!$)', 'gi'), '$&\n')

/** @param {string} text Text written in lines @returns {string} As stored */
export const toStored = text => text.replace(/\r\n/g, '\n').replace(new RegExp(`(${BLOCK_END})\\n`, 'gi'), '$1').replace(/\n/g, '<br />')

/** @param {string} text Text of an email @param {Array<string>} tokens Marks it must hold @returns {Array<string>} The ones it lacks */
export const missingTokens = (text, tokens) => tokens.filter(token => !text.includes(token))

/**
 * A local customization can hide an English one until removal. A fragment has no subject.
 *
 * @param {object} text Template returned by get_template
 * @param {object} t Texts of the page
 * @returns {object} Current inheritance and the effect of removing this language's customization
 */
export function templateReset (text, t) {
  const { subject, body } = text.fields
  const inherited = field => field?.english_after_reset && !field.customized
  const source = field => field.english_after_reset ? t.emails_templates_english_source : t.emails_templates_shipped_source
  let notice = ''
  if (inherited(subject)) notice = inherited(body) ? t.emails_templates_inherited_from_english : t.emails_templates_inherited_subject
  else if (inherited(body)) notice = t.emails_templates_inherited_body
  return {
    notice,
    subject: subject ? source(subject) : null,
    body: source(body),
    shared: subject?.customized ? text.shared_subject_with : []
  }
}

/** @param {Array<object>} nights Nights, the oldest first @returns {number} The last one that has a backup, -1 for none */
export const lastBackup = nights => nights.findLastIndex(({ file }) => file !== null)

/** @param {number} bytes Size @returns {string} */
export const sizeOf = bytes => {
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const rank = Math.min(units.length - 1, Math.floor(Math.log2(Math.max(1, bytes)) / 10))
  return `${(bytes / 1024 ** rank).toLocaleString(globalThis.document?.documentElement.lang || undefined, { maximumFractionDigits: rank > 2 ? 1 : 0 })} ${units[rank]}`
}
