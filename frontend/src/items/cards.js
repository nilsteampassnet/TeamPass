// Payment cards of the user. They are encrypted by the browser with a recovery code that the server
// never receives: payment-cards.js, the script of the classic page, does it here too, so that a card
// written on one page opens on the other. Like flow.js, this file never touches the DOM.

const CARDS = 'sources/payment_cards.queries.php'

/**
 * Write a card number in groups of four digits while it is typed.
 *
 * @param {string} value Typed text
 * @returns {string}
 */
export function groupDigits (value) {
  return value.replace(/\D/g, '').slice(0, 19).replace(/(\d{4})(?=\d)/g, '$1 ')
}

/**
 * Write an expiry date as MM/YYYY while it is typed.
 *
 * @param {string} value Typed text
 * @returns {string}
 */
export function expiryText (value) {
  const digits = value.replace(/\D/g, '').slice(0, 6)
  return digits.length > 2 ? digits.slice(0, 2) + '/' + digits.slice(2) : digits
}

/**
 * @param {Array<object>} banks Banks of the catalogue
 * @param {string} language Language of the page
 * @returns {Array<{value: string, label: string, name: string, logo: string}>} Sorted by name
 */
export function bankChoices (banks, language) {
  let countries = null
  try {
    countries = new Intl.DisplayNames(language, { type: 'region' })
  } catch (error) {
    // The code of the country is shown instead
  }
  return banks.map(({ id, name, country, logo }) => ({
    value: id,
    name,
    label: `${name} · ${countries?.of(country) || country}`,
    logo: logo?.png ? 'data:image/png;base64,' + logo.png : ''
  })).sort((one, other) => one.label.localeCompare(other.label, language))
}

/**
 * @returns {object} Initial state of the panel
 */
export function createCardsState () {
  return {
    open: false,
    // list, new, edit, unlock or delete
    view: 'list',
    rows: [],
    // Network and bank of each card, known once the vault is unlocked: { revision, network, bank }
    marks: {},
    canWrite: false,
    hasPasskey: false,
    // Whether a first card already chose the recovery code
    hasVault: false,
    unlocked: false,
    form: null,
    // The card being deleted
    chosen: null,
    busy: false,
    message: '',
    failed: false,
    banks: null,
    banksFailed: false
  }
}

/**
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server; env.cards is null without payment cards
 * @returns {object} Actions of the panel
 */
export function createCards (state, config, env) {
  const { texts } = config
  const { cards } = state
  const { tools, crypto, passkeys } = env.cards ?? {}
  const userId = config.user.id
  const refusals = {
    unavailable: texts.payment_cards_unavailable,
    locked: texts.payment_cards_locked,
    passkeys_disabled: texts.payment_cards_passkeys_disabled,
    passkey_required: texts.payment_cards_passkey_required,
    passkey_failed: texts.payment_cards_passkey_failed,
    wrong_key: texts.payment_cards_wrong_key,
    key_not_saved: texts.payment_cards_key_not_saved,
    invalid: texts.payment_cards_invalid,
    stale: texts.payment_cards_stale,
    limit: texts.payment_cards_limit,
    read_only: texts.payment_cards_read_only,
    copy_failed: texts.payment_cards_copy_failed,
    expired_unsaved: texts.payment_cards_expired_unsaved,
    server: texts.payment_cards_server
  }
  // The key and the token stay out of the state of the page
  let vault = null
  let vaultTimer = null
  let keyTag = null
  let saving = null
  let typed = ''
  // Raised when the panel is emptied: what was under way must not fill it again
  let generation = 0

  const say = (message, failed = false) => Object.assign(cards, { message, failed })

  const request = async data => {
    let raw
    try {
      raw = await env.post(CARDS, { key: config.sessionKey, data: JSON.stringify(data) })
    } catch (error) {
      // A refusal comes with an HTTP error
      raw = error.answer
    }
    let answer = null
    try {
      answer = JSON.parse(raw)
    } catch (error) {
      // Not an answer of TeamPass
    }
    if (answer?.ok !== true) {
      throw new Error(answer?.reason || 'server')
    }
    return answer
  }

  const lockVault = () => {
    env.clearTimeout(vaultTimer)
    if (vault?.token) {
      env.cards.lock({ type: 'lock', read_token: vault.token })
    }
    vault = null
    cards.unlocked = false
    cards.marks = {}
  }

  const showList = () => Object.assign(cards, { view: 'list', form: null, chosen: null })

  const reset = () => {
    generation++
    saving = null
    cards.busy = false
    lockVault()
    showList()
    say('')
  }

  const contents = () => {
    const { label, holder, number, expires, bank } = cards.form
    return JSON.stringify([label, holder, number, expires, bank])
  }

  const expire = () => {
    if (saving) {
      // The card is already encrypted, and its save has its own check of the passkey
      saving.expired = true
      lockVault()
      showList()
      say(texts.payment_cards_expired_saving)
      return
    }
    // A card that was only looked at loses nothing
    const lost = ['new', 'edit'].includes(cards.view) && contents() !== typed
    reset()
    say(lost ? texts.payment_cards_expired_edit : texts.payment_cards_locked, lost)
  }

  const run = async task => {
    if (cards.busy) {
      return
    }
    const turn = generation
    const active = () => turn === generation
    cards.busy = true
    say('')
    try {
      await task(active)
    } catch (error) {
      if (active()) {
        if (error.message === 'unavailable') {
          reset()
          Object.assign(cards, { rows: [], canWrite: false, hasPasskey: false })
        } else if (error.message === 'locked') {
          reset()
        } else if (error.message === 'passkeys_disabled') {
          reset()
          cards.hasPasskey = false
        }
        cards.busy = false
        say(refusals[error.message] ?? refusals.server, true)
      }
    }
    if (active()) {
      cards.busy = false
    }
  }

  const authenticate = async (operation, active, envelope = null) => {
    const challenge = await request({ ...operation, type: 'challenge' })
    if (!active()) {
      return null
    }
    let assertion
    try {
      assertion = await passkeys.assert(challenge.options, '')
    } catch (error) {
      throw new Error('passkey_failed')
    }
    if (!active()) {
      return null
    }
    return request({ ...operation, type: 'apply', assertion: assertion.credential, ...(envelope ? { envelope } : {}) })
  }

  const load = async active => {
    const answer = await request({ type: 'list' })
    if (!active()) {
      return
    }
    const supported = Boolean(crypto?.subtle) && passkeys?.supported() === true
    keyTag = answer.key_tag
    showList()
    Object.assign(cards, {
      rows: answer.cards.map(card => ({ id: card.card_id, label: card.label, lastFour: card.last_four, revision: card.revision })),
      canWrite: answer.can_write,
      hasPasskey: answer.has_passkey && supported,
      hasVault: keyTag !== null
    })
    cards.marks = Object.fromEntries(cards.rows.filter(card => cards.marks[card.id]?.revision === card.revision)
      .map(card => [card.id, cards.marks[card.id]]))
    if (vault && (!cards.hasPasskey || vault.tag !== keyTag)) {
      lockVault()
    }
    if (!answer.passkeys_enabled) {
      say(texts.payment_cards_passkeys_disabled)
    } else if (!answer.has_passkey) {
      say(texts.payment_cards_passkey_required)
    } else if (!supported) {
      say(texts.payment_cards_browser)
    }
  }

  const loadBanks = async () => {
    if (cards.banks) {
      return
    }
    try {
      const catalogue = JSON.parse(await env.get(config.cards.banks, {}))
      cards.banks = bankChoices(catalogue.banks, env.language)
      cards.banksFailed = false
    } catch (error) {
      cards.banksFailed = true
    }
  }

  const open = () => {
    cards.open = true
    loadBanks()
    return run(load)
  }

  const close = () => {
    reset()
    Object.assign(cards, { open: false, rows: [] })
  }

  const back = () => {
    if (!cards.busy) {
      showList()
      say('')
    }
  }

  const showForm = (view, values = {}) => {
    cards.form = {
      id: '', revision: 0, label: '', holder: '', number: '', expires: '', bank: '', code: '', issued: '', saved: false, ...values
    }
    cards.view = view
    typed = contents()
    say('')
  }

  const add = () => {
    if (cards.busy || !cards.canWrite || !cards.hasPasskey || (cards.hasVault && !cards.unlocked)) {
      return
    }
    const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
    showForm('new', { id, issued: cards.hasVault ? '' : tools.recoveryCode(crypto.getRandomValues(new Uint8Array(32))) })
  }

  const toggleVault = () => {
    if (cards.busy) {
      return
    }
    if (cards.unlocked) {
      reset()
    } else {
      showForm('unlock')
    }
  }

  const unlock = () => run(async active => {
    const opened = await tools.readKey(crypto, cards.form.code)
    if (opened.tag !== keyTag) {
      throw new Error('wrong_key')
    }
    const answer = await authenticate({ action: 'unlock' }, active)
    if (!active()) {
      if (answer) {
        env.cards.lock({ type: 'lock', read_token: answer.read_token })
      }
      return
    }
    vault = { ...opened, token: answer.read_token }
    vaultTimer = env.setTimeout(expire, answer.read_seconds * 1000)
    cards.unlocked = true
    cards.form.code = ''
    const marks = await Promise.all(answer.logos.map(async record => {
      try {
        const logos = await tools.decryptLogoPreview(crypto, opened, userId, record)
        return [record.card_id, { revision: record.revision, ...logos }]
      } catch (error) {
        // The card itself stays readable
        return null
      }
    }))
    if (!active()) {
      return
    }
    cards.marks = Object.fromEntries(marks.filter(Boolean))
    // A card may have changed in another tab since the list was read
    await load(active)
  })

  const readCard = async (card, active) => {
    const opened = vault
    if (opened === null) {
      throw new Error('locked')
    }
    const { envelope } = await request({ type: 'read', card_id: card.id, revision: card.revision, read_token: opened.token })
    let values
    try {
      values = await tools.decryptCard(crypto, opened, userId, card.id, card.revision, envelope)
    } catch (error) {
      throw new Error('wrong_key')
    }
    if (!active()) {
      throw new Error('locked')
    }
    return { ...values, label: envelope.label }
  }

  const reveal = card => run(async active => {
    const values = await readCard(card, active)
    showForm('edit', { ...values, id: card.id, revision: card.revision, number: groupDigits(values.number) })
  })

  const copyNumber = async card => {
    let done = false
    await run(async active => {
      const number = readCard(card, active).then(values => values.number)
      // The browser only accepts a copy asked for during the click: it waits for the number itself
      const written = env.cards.copy(number, config.settings.clipboardDelay)
      await number
      if (await written !== true) {
        throw new Error('copy_failed')
      }
      done = true
      say(config.settings.clipboardDelay > 0 ? texts.payment_cards_number_copied_clearing : texts.payment_cards_number_copied)
    })
    return done
  }

  const save = () => run(async active => {
    const { form, view } = cards
    if (form.issued !== '' && !form.saved) {
      throw new Error('key_not_saved')
    }
    const opened = form.issued === '' ? vault : await tools.readKey(crypto, form.issued)
    if (opened === null) {
      throw new Error('locked')
    }
    const label = form.label.trim()
    // The label is stored in clear: it must not hold a card number
    if (label === '' || /[\x00-\x1f\x7f]/.test(label) || /(?:\d[ -]?){8}/.test(label)) {
      throw new Error('invalid')
    }
    const { id, revision, holder, number, expires, bank } = form
    const envelope = await tools.encryptCard(crypto, opened, userId, id, revision + 1, label, { holder, number, expires, bank })
    if (!active()) {
      return
    }
    const own = saving = { expired: false }
    try {
      await authenticate({ action: view === 'new' ? 'create' : 'update', card_id: id, revision }, active, envelope)
      if (!active()) {
        return
      }
      if (vault) {
        cards.marks[id] = { revision: revision + 1, network: tools.cardNetwork(number)?.id ?? '', bank }
      }
      await load(active)
      if (active()) {
        say(vault ? texts.vault_saved : texts.payment_cards_saved_locked)
      }
    } catch (error) {
      // The form is already gone: say that the card must be typed again
      throw own.expired && error.message === 'passkey_failed' ? new Error('expired_unsaved') : error
    } finally {
      if (saving === own) {
        saving = null
      }
    }
  })

  const askDelete = card => {
    if (!cards.busy) {
      Object.assign(cards, { view: 'delete', chosen: card })
      say('')
    }
  }

  const remove = () => run(async active => {
    const { id, revision } = cards.chosen
    await authenticate({ action: 'delete', card_id: id, revision }, active)
    if (!active()) {
      return
    }
    await load(active)
    if (active()) {
      say(texts.vault_deleted)
    }
  })

  return {
    open,
    close,
    back,
    add,
    toggleVault,
    unlock,
    reveal,
    copyNumber,
    save,
    askDelete,
    remove,
    network: number => tools.cardNetwork(number),
    looksWrong: number => tools.cardNumberHasLuhnWarning(number)
  }
}
