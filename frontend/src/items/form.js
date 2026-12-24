// Creation and modification of an item. As in flow.js, nothing here touches the DOM.
// The server decides everything (rights, strength, lengths): the checks below only save a round trip.
import { LEVELS, applyRules, drawOf, makePhrase } from './generator.js'

import { bytesOf } from '../editor/content.js'
import { DESCRIPTION_BYTES } from './description.js'

const MAIN = 'sources/main.queries.php'
const ITEMS = 'sources/items.queries.php'
const RENEW_LEASE = 30000
const FORBIDDEN_IN_TAGS = /[.|,;:!=+*/#"'&]/
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/**
 * Write a date the way the server reads it back (setting date_format).
 *
 * @param {string} iso Date of a date input, YYYY-MM-DD
 * @param {string} format PHP format made of d, m, M, y and Y
 * @returns {string}
 */
export function formatDate (iso, format) {
  const [year, month, day] = iso.split('-')
  if (!day) {
    return ''
  }
  const parts = { d: day, m: month, M: MONTHS[Number(month) - 1], Y: year, y: year.slice(-2) }
  return format.replace(/[dmMyY]/g, letter => parts[letter])
}

/**
 * @param {string} text Date written by the server
 * @param {string} format PHP format made of d, m, M, y and Y
 * @returns {string} YYYY-MM-DD, or '' when it is not a date
 */
export function parseDate (text, format) {
  const letters = []
  const shapes = { d: '(\\d{1,2})', m: '(\\d{1,2})', M: '([A-Za-z]{3})', y: '(\\d{2})', Y: '(\\d{4})' }
  const pattern = format.replace(/[dmMyY]/g, letter => {
    letters.push(letter)
    return shapes[letter]
  })
  const found = new RegExp(`^${pattern}$`).exec(text)
  if (!found) {
    return ''
  }
  const values = Object.fromEntries(letters.map((letter, index) => [letter, found[index + 1]]))
  const month = values.m ?? String(MONTHS.indexOf(values.M) + 1)
  return [values.Y ?? '20' + values.y, month.padStart(2, '0'), values.d.padStart(2, '0')].join('-')
}

/**
 * Tags as the server stores them: lower case, 30 characters, separated by spaces.
 *
 * @param {Array<string>} entries What was typed
 * @returns {Array<string>}
 */
export function cleanTags (entries) {
  return [...new Set(entries.join(' ').toLowerCase().split(/[\s,;]+/).map(tag => tag.slice(0, 30)).filter(Boolean))]
}

/**
 * Profile carried by an otpauth:// address. The server reads the address again when saving.
 *
 * @param {string} secret Secret or address
 * @returns {object} Recognised values only
 */
export function readOtpAddress (secret) {
  const found = {}
  if (!/^otpauth:\/\/totp\//i.test(secret.trim())) {
    return found
  }
  const query = new URLSearchParams(secret.split('?')[1] ?? '')
  const algorithm = (query.get('algorithm') ?? 'sha1').toLowerCase()
  if (['sha1', 'sha256', 'sha512'].includes(algorithm)) {
    found.otpAlgorithm = algorithm
  }
  const digits = Number(query.get('digits') ?? 6)
  if ([6, 8].includes(digits)) {
    found.otpDigits = digits
  }
  const period = Number(query.get('period') ?? 30)
  if (Number.isInteger(period) && period > 0) {
    found.otpPeriod = period
  }
  return found
}

const emptyValues = (config, folder) => ({
  label: '',
  icon: '',
  folder,
  login: '',
  password: '',
  url: '',
  email: '',
  description: '',
  tags: [],
  fields: {},
  // Category shown in place of the login and the password, 0 for none
  template: 0,
  otpOn: false,
  otpSecret: '',
  otpAlgorithm: 'sha1',
  otpDigits: 6,
  otpPeriod: 30,
  otpPhone: '',
  otpRemove: false,
  restricted: [],
  notified: [],
  everyoneEdits: config.settings.everyoneEdits && config.settings.everyoneEditsByDefault,
  renews: false,
  renewalDays: 90,
  deletion: 'never',
  deletionViews: 1,
  deletionDate: ''
})

/**
 * Custom fields of the folder chosen in the form, in the order set by the administrator.
 *
 * @param {object} config Data written by app/core/items_v2.php
 * @param {number} folder Folder
 * @returns {Array<object>}
 */
export function fieldsOfFolder (config, folder) {
  const categories = (config.folderCategories[folder] ?? []).map(Number)
  return Object.entries(config.fields)
    .map(([id, field]) => ({ ...field, id: Number(id) }))
    .filter(field => categories.includes(field.categoryId))
    .sort((a, b) => a.order - b.order)
}

/**
 * @param {object} form Open form
 * @param {object} config Data written by app/core/items_v2.php
 * @returns {object} Errors by field; empty when the form can be sent
 */
export function findErrors (form, config) {
  const { values } = form
  const { texts } = config
  const errors = {}
  if (values.label.trim() === '') {
    errors.label = texts.error_label
  }
  if (values.password === '' && !config.settings.emptyPassword) {
    errors.password = texts.password_cannot_be_empty
  }
  if (bytesOf(values.description) > DESCRIPTION_BYTES) {
    errors.description = texts.vault_description_too_long
  }
  if (cleanTags(values.tags).some(tag => FORBIDDEN_IN_TAGS.test(tag))) {
    errors.tags = texts.error_tags
  }
  if (values.renews && !(Number.isInteger(values.renewalDays) && values.renewalDays >= 1 && values.renewalDays <= 36500)) {
    errors.renewal = texts.renewal_period_invalid
  }
  if (values.deletion === 'date' && values.deletionDate === '') {
    errors.deletion = texts.vault_deletion_date_missing
  }
  for (const field of fieldsOfFolder(config, values.folder)) {
    const value = values.fields[field.id] ?? ''
    if (form.unreadableFields.includes(field.id) && value === '') {
      continue
    }
    if (field.mandatory && value === '') {
      errors['field' + field.id] = texts.vault_field_mandatory
    } else if (value !== '' && field.regex !== '') {
      try {
        if (!new RegExp(field.regex).test(value)) {
          errors['field' + field.id] = texts.vault_field_format
        }
      } catch (error) {
        // An expression the browser cannot read must not lock the item
      }
    }
  }
  return errors
}

// The server decodes the entities of these values once: an ampersand is protected so that the
// value stored is the value typed
const protect = value => value.replaceAll('&', '&amp;')

/**
 * @param {object} form Open form
 * @param {object} config Data written by app/core/items_v2.php
 * @param {function(string): string} toBase64 UTF-8 text to base64
 * @param {number} level Strength of the password, one of LEVELS
 * @returns {object} Data of new_item or update_item
 */
export function buildPayload (form, config, toBase64, level) {
  const { values, isNew } = form
  const start = JSON.parse(form.initial)
  const ids = kind => values.restricted.filter(one => one.startsWith(kind)).map(one => one.slice(1))
  const users = ids('u')
  // Whoever restricts an item keeps it
  if (users.length > 0 && !users.includes(String(config.user.id))) {
    users.push(String(config.user.id))
  }
  const people = form.people.filter(person => person.email !== '' && values.notified.includes(person.email))
  const automatic = config.settings.automaticDeletion ? values.deletion : 'never'
  const payload = {
    id: form.id,
    label: values.label.trim(),
    fa_icon: values.icon,
    folder: values.folder,
    login: values.login,
    pw: toBase64(values.password),
    pw_is_b64: 1,
    complexity_level: level,
    url: protect(values.url.trim()),
    email: protect(values.email.trim()),
    description: values.description,
    tags: cleanTags(values.tags).join(' '),
    // A field left out keeps its value: one of another folder, or one that could not be read
    fields: fieldsOfFolder(config, values.folder)
      .map(field => ({ id: field.id, value: protect(values.fields[field.id] ?? '') }))
      .filter(field => field.value !== '' || !form.unreadableFields.includes(field.id)),
    restricted_to: users,
    restricted_to_roles: ids('r'),
    diffusion_list: people.map(person => person.email),
    diffusion_list_names: people.map(person => person.name),
    anyone_can_modify: values.everyoneEdits ? 1 : 0,
    renewal_period: values.renews ? values.renewalDays : 0,
    to_be_deleted_after_x_views: automatic === 'views' ? values.deletionViews : '',
    to_be_deleted_after_date: automatic === 'date' ? formatDate(values.deletionDate, config.settings.dateFormat) : '',
    template_id: values.template,
    user_id: config.user.id,
    uploaded_file_id: form.stagingId || '',
    attachment_file_ids: form.uploads.filter(file => file.id > 0).map(file => file.id),
    removed_attachment_ids: form.files.filter(file => file.removed).map(file => file.id)
  }
  const otp = ['otpOn', 'otpSecret', 'otpAlgorithm', 'otpDigits', 'otpPeriod', 'otpPhone', 'otpRemove']
  // Untouched, the code is left out: another user may have changed it since the item was read
  if (isNew || otp.some(name => values[name] !== start[name])) {
    const secret = values.otpRemove ? '' : values.otpSecret.trim()
    // An unreadable secret is only replaced or removed on purpose
    if (!form.otpUnreadable || secret !== '' || values.otpRemove) {
      Object.assign(payload, {
        otp_is_enabled: values.otpOn ? 1 : 0,
        otp_secret: secret,
        otp_algorithm: values.otpAlgorithm,
        otp_digits: values.otpDigits,
        otp_period: values.otpPeriod,
        otp_phone_number: values.otpPhone
      })
    }
  }
  if (!isNew) {
    payload.edition_revision = form.revision
    payload.edition_lease_id = form.leaseId
  }
  return payload
}

/**
 * @param {object|null} form Open form
 * @returns {boolean} Whether closing it would lose something
 */
export function isDirty (form) {
  return form !== null && !form.loading && (
    JSON.stringify(form.values) !== form.initial || form.uploads.length > 0 || form.files.some(file => file.removed)
  )
}

/**
 * @param {object} state State of the page: the open form is state.form
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page From flow.js: ask, report, readFile, isOver, saved
 * @returns {object} Actions of the form
 */
export function createItemForm (state, config, env, page) {
  const { texts } = config
  const { ask, report } = page
  const decode = env.decodeEntities
  let queue = Promise.resolve()
  let folderTurn = 0
  let renewAt = 0

  const isOpen = form => state.form === form

  const open = (id, folder) => {
    state.form = {
      id,
      isNew: id === 0,
      loading: true,
      saving: false,
      sending: 0,
      problem: '',
      lockLost: false,
      changed: '',
      errors: {},
      values: emptyValues(config, folder),
      initial: '',
      level: 0,
      personal: false,
      people: [],
      roles: [],
      files: [],
      uploads: [],
      unreadableFields: [],
      otpUnreadable: false,
      managed: false,
      credential: false,
      revision: '',
      leaseId: 0,
      stagingId: 0
    }
    // The reactive version, the one the template follows
    return state.form
  }

  const ready = form => {
    form.initial = JSON.stringify(form.values)
    form.loading = false
  }

  // ---------------------------------------------------------------- lock

  const leaseRequest = (form, action) => ({ item_id: form.id, action, edition_lease_id: form.leaseId })

  const release = form => {
    if (form.leaseId > 0) {
      const lease = leaseRequest(form, 'release_lock')
      form.leaseId = 0
      // Left alone, the lock ends by itself a few minutes later
      ask('handle_item_edition_lock', lease).catch(() => {})
    }
  }

  const loseLock = form => {
    form.lockLost = true
    form.leaseId = 0
  }

  const tick = () => {
    const form = state.form
    if (form === null || form.leaseId === 0 || form.saving || env.now() < renewAt) {
      return
    }
    renewAt = env.now() + RENEW_LEASE
    ask('handle_item_edition_lock', leaseRequest(form, 'renew_lock')).catch(error => {
      if (isOpen(form) && error.answer?.edition_lock_lost === true) {
        loseLock(form)
      }
    })
  }

  // The page is being left: only a request that outlives it can free the item
  const abandon = () => {
    const form = state.form
    if (form !== null && form.leaseId > 0) {
      env.sendLast('handle_item_edition_lock', leaseRequest(form, 'release_lock'))
      loseLock(form)
    }
  }

  // ---------------------------------------------------------------- opening

  const loadFolder = async (form, context) => {
    const turn = ++folderTurn
    const answer = await ask('get_complixity_level', null, { folder_id: form.values.folder, item_id: form.id || '', context })
    if (!isOpen(form) || turn !== folderTurn) {
      return
    }
    form.level = Number(answer.val) || 0
    form.personal = Number(answer.personal) === 1
    form.people = (answer.usersList ?? []).map(person => ({
      id: Number(person.id), name: decode(person.name).trim() || decode(person.login), email: decode(person.email)
    }))
    form.roles = Number(answer.setting_restricted_to_roles) === 1
      ? (answer.rolesList ?? []).map(role => ({ id: Number(role.id), name: decode(role.title) }))
      : []
  }

  const allowed = (rights, right) => {
    if (rights.edition_locked === true) {
      const delay = Number(rights.edition_locked_delay) || 0
      throw new Error(texts.error_item_currently_being_updated +
        (delay > 0 ? `\n${texts.remaining_lock_time} : ${delay} ${texts.seconds}` : ''))
    }
    if (rights.access !== true || rights[right] !== true) {
      throw new Error(texts.error_not_allowed_to)
    }
  }

  const giveUp = (form, error) => {
    if (isOpen(form)) {
      release(form)
      state.form = null
      report(error)
    }
  }

  const create = async folder => {
    const form = open(0, folder)
    try {
      allowed(await ask('check_current_access_rights', { itemId: 0, treeId: folder, action: 'edit' }), 'create')
      await loadFolder(form, 'create_item')
      if (isOpen(form)) {
        ready(form)
      }
    } catch (error) {
      giveUp(form, error)
    }
  }

  const readDeletion = data => {
    const type = Number(data.to_be_deleted_type) || 0
    if (type === 1) {
      return { deletion: 'views', deletionViews: Math.max(1, Number(data.to_be_deleted) || 1) }
    }
    const date = type === 2 ? parseDate(String(data.to_be_deleted), config.settings.dateFormat) : ''
    return date === '' ? {} : { deletion: 'date', deletionDate: date }
  }

  const fill = (form, data, more, password) => {
    const fields = {}
    for (const raw of data.fields ?? []) {
      if (String(raw.error ?? '') !== '') {
        form.unreadableFields.push(Number(raw.id))
      } else {
        fields[raw.id] = Number(raw.encrypted) === 1 ? env.fromBase64(raw.value) : String(raw.value ?? '')
      }
    }
    const period = Number(data.renewal_period) || 0
    const restrictions = (list, kind) => (list ?? []).map(Number).filter(one => one > 0).map(one => kind + one)
    Object.assign(form.values, {
      label: decode(data.label),
      icon: decode(data.fa_icon),
      folder: Number(data.folder),
      login: decode(data.login),
      password,
      url: decode(data.url),
      email: decode(data.email),
      description: decode(data.description),
      tags: (data.tags ?? []).map(decode).filter(tag => tag !== ''),
      fields,
      template: Number(data.template_id) || 0,
      otpOn: Number(more.otp_for_item_enabled) === 1,
      otpSecret: String(more.otp_secret ?? ''),
      otpAlgorithm: more.otp_algorithm || 'sha1',
      otpDigits: Number(more.otp_digits) || 6,
      otpPeriod: Number(more.otp_period) || 30,
      otpPhone: String(more.otp_phone_number ?? ''),
      restricted: [...restrictions(data.id_restricted_to, 'u'), ...restrictions(data.id_restricted_to_roles, 'r')],
      everyoneEdits: Number(data.anyone_can_modify) === 1,
      renews: period > 0,
      ...(period > 0 ? { renewalDays: period } : {}),
      ...readDeletion(data)
    })
    form.otpUnreadable = more.otp_secret_unreadable === true
    form.files = (more.attachments ?? []).map(file => ({ ...page.readFile(file), removed: false }))
    form.managed = data.lapr?.is_managed === true
    form.credential = data.lapr?.is_credential === true
    form.revision = data.edition_revision
  }

  const edit = async (id, folder) => {
    const form = open(id, folder)
    try {
      const rights = await ask('check_current_access_rights', { itemId: id, treeId: folder, action: 'edit', edition_lease_id: 0 })
      form.leaseId = Number(rights.edition_lease_id) || 0
      renewAt = env.now() + RENEW_LEASE
      if (!isOpen(form)) {
        release(form)
        return
      }
      allowed(rights, 'edit')
      const data = await page.askDetails(id, folder)
      if (Number(data.show_details) !== 1 || typeof data.edition_revision !== 'string') {
        throw new Error(texts.error_not_allowed_to)
      }
      // Saving would replace what could not be read
      if (data.item_ready === false || data.pw_decrypt_info === 'error_no_sharekey_yet') {
        throw new Error(texts.vault_not_ready)
      }
      const more = await ask('showDetailsStep2', null, { id })
      const password = Number(data.pw_length) > 0 ? await page.askPassword(id, 'at_password_shown_edit_form') : ''
      if (!isOpen(form)) {
        return
      }
      fill(form, data, more, password)
      await loadFolder(form, 'item_edit_current_folder')
      if (isOpen(form)) {
        ready(form)
      }
    } catch (error) {
      giveUp(form, error)
    }
  }

  const changeFolder = async folder => {
    const form = state.form
    form.values.folder = folder
    try {
      await loadFolder(form, form.isNew ? 'create_item' : 'edit_item')
    } catch (error) {
      if (isOpen(form)) {
        report(error)
      }
    }
  }

  // ---------------------------------------------------------------- password and code

  let draws = 0
  /**
   * Fill the password of the form.
   *
   * @param {object} choices Options of the generator
   * @returns {Promise<?object>} How the password was drawn, null when it was not
   */
  const generate = async choices => {
    const form = state.form
    const turn = ++draws
    const options = applyRules(choices, form.level, config.settings.passwordLength)
    if (options.phrase) {
      form.values.password = makePhrase(config.words, options, form.level, env.random)
      return drawOf(options, form.level, config.words.length)
    }
    try {
      const answer = await ask('generate_smart_password', null, {
        type_category: 'action_user',
        folder_id: form.values.folder,
        size: options.size,
        lowercase: options.lower,
        capitalize: options.upper,
        numerals: options.digits,
        symbols: options.symbols,
        secure_pwd: false
      }, MAIN)
      // Only the last request counts
      if (!isOpen(form) || turn !== draws) {
        return null
      }
      form.values.password = String(answer.key ?? '')
      const { size, lowercase, capitalize, numerals, symbols } = answer.effective_options
      return drawOf({ size: Number(size), lower: lowercase, upper: capitalize, digits: numerals, symbols }, form.level, 0)
    } catch (error) {
      report(error)
      return null
    }
  }

  const setOtpSecret = secret => {
    Object.assign(state.form.values, { otpSecret: secret, ...readOtpAddress(secret) })
  }

  /**
   * Existing tags of the items the user can read, the ones starting with the text first.
   *
   * @param {string} term Text typed so far
   * @returns {Promise<Array<string>>} Empty when they cannot be read: any tag can still be typed
   */
  const suggestTags = async term => {
    try {
      const found = JSON.parse(await env.get(ITEMS, { type: 'autocomplete_tags', term }))
      const start = term.toLowerCase()
      const tags = found.map(decode).filter(tag => tag !== '')
      return [...tags.filter(tag => tag.startsWith(start)), ...tags.filter(tag => !tag.startsWith(start))]
    } catch {
      return []
    }
  }

  // ---------------------------------------------------------------- attachments

  const refusal = file => {
    const { fileSize, fileTypes, emptyFiles } = config.settings
    const type = /\.([^.]+)$/.exec(file.name)?.[1].toLowerCase() ?? ''
    if (fileTypes !== null && !fileTypes.includes(type)) return texts.vault_file_type
    if (fileSize > 0 && file.size > fileSize) return texts.vault_file_size
    // The server refuses an empty file, whatever the setting
    if (file.size === 0) return texts.vault_file_empty
    return ''
  }

  const discard = (form, files) => {
    const target = form.stagingId || form.id
    return ask('delete_uploaded_files_but_not_saved', { item_id: target, file_ids: files.map(file => file.id) })
  }

  const send = async (form, upload, file) => {
    const wanted = () => isOpen(form) && form.uploads.includes(upload)
    try {
      if (!wanted()) return
      const token = page.read(
        await env.post(MAIN, {
          type: 'save_token',
          type_category: 'action_system',
          size: 25,
          capital: true,
          numeric: true,
          reason: 'item_attachments',
          duration: 60,
          key: config.sessionKey
        }),
        text => JSON.parse(text)
      )?.[0]?.token
      const answer = page.read(await env.upload(file, {
        PHPSESSID: config.user.id,
        type_upload: 'item_attachments',
        itemId: form.isNew ? '' : form.id,
        isNewItem: form.isNew ? 1 : 0,
        randomId: form.stagingId || '',
        isPersonal: form.personal ? 1 : 0,
        user_upload_token: token,
        files_number: 1
      }, percent => { upload.percent = percent }, wanted), text => JSON.parse(text))
      const id = Number(answer.id)
      if (answer.error || !(id > 0)) {
        throw Object.assign(new Error('refused'), { reason: answer.error?.message })
      }
      upload.id = id
      if (!wanted()) {
        await discard(form, [upload])
        return
      }
      // Only follow a change that comes right after the version being edited
      if (!form.isNew && answer.previous_edition_revision === form.revision) {
        form.revision = answer.edition_revision
      }
    } catch (error) {
      if (wanted() && !page.isOver(error)) {
        upload.failed = env.toText(error.reason ?? '') || texts.vault_file_failed
      }
    }
  }

  const addFiles = files => {
    const form = state.form
    for (const file of files) {
      const problem = refusal(file)
      if (problem !== '') {
        env.notify('error', file.name, problem)
        continue
      }
      if (form.isNew && form.stagingId === 0) {
        // Must not be the number of an item: the server checks it
        form.stagingId = 100000000 + env.random(900000000)
      }
      form.uploads.push({ name: file.name, size: file.size, percent: 0, id: 0, failed: '' })
      const upload = form.uploads.at(-1)
      form.sending++
      // One at a time: the server follows one file by session
      queue = queue.then(() => send(form, upload, file)).finally(() => { form.sending-- })
    }
    return queue
  }

  const removeUpload = async upload => {
    const form = state.form
    form.uploads.splice(form.uploads.indexOf(upload), 1)
    if (upload.id > 0) {
      try {
        await discard(form, [upload])
      } catch (error) {
        report(error)
      }
    }
  }

  // ---------------------------------------------------------------- end

  const close = () => {
    const form = state.form
    if (form === null) {
      return
    }
    state.form = null
    const sent = form.uploads.filter(file => file.id > 0)
    if (sent.length > 0) {
      discard(form, sent).catch(() => {}).finally(() => release(form))
    } else {
      release(form)
    }
  }

  /** @returns {Promise<boolean>} Whether the form is closed: the user may prefer to stay */
  const leave = async () => {
    const form = state.form
    if (form === null) {
      return true
    }
    if (form.saving || (isDirty(form) && !await env.confirmLeave())) {
      return false
    }
    // Saved or closed while the question was asked
    if (isOpen(form)) {
      close()
    }
    return true
  }

  const save = async () => {
    const form = state.form
    if (form.loading || form.saving || form.sending > 0) {
      return
    }
    if (!form.isNew && !isDirty(form)) {
      close()
      return
    }
    form.errors = findErrors(form, config)
    form.problem = ''
    if (Object.keys(form.errors).length > 0) {
      return
    }
    form.saving = true
    let answer
    try {
      const level = form.values.password === '' ? 0 : LEVELS[Math.max(0, env.measure(form.values.password).score)]
      answer = await ask(form.isNew ? 'new_item' : 'update_item', buildPayload(form, config, env.toBase64, level))
    } catch (error) {
      answer = error.answer
      // The item may be saved without its attachments
      if (answer?.item_saved !== true) {
        form.saving = false
        if (answer?.edition_lock_lost === true) {
          loseLock(form)
        } else if (!page.isOver(error)) {
          form.problem = error.message
        }
        return
      }
      env.notify('warning', error.message)
    }
    if ((answer.preserved_fields ?? []).length > 0) {
      env.notify('warning', texts.custom_fields_preserved_undecryptable)
    }
    // The lock ended with the save
    const start = JSON.parse(form.initial)
    state.form = null
    env.notify('success', texts.vault_saved)
    await page.saved({
      id: form.isNew ? Number(answer.item_id) : form.id,
      folder: form.values.folder,
      moved: form.isNew || start.folder !== form.values.folder,
      preparing: answer.encryption_task_created === true
    })
  }

  return {
    create, edit, changeFolder, generate, setOtpSecret, suggestTags, addFiles, removeUpload, close, leave, save, tick, abandon
  }
}
