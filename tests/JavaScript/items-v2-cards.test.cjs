const assert = require('node:assert/strict')
const { webcrypto } = require('node:crypto')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')
const tools = require('../../public/assets/js/payment-cards.js')

// Run the real logic of the payment cards (frontend/src/items/cards.js) with the encryption of the
// classic page and a server kept in memory.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/items/cards.js')).href)
const texts = new Proxy({}, { get: (target, key) => String(key) })
const CARD = { label: 'Company', holder: 'Ann Martin', number: '4000 0000 0000 0002', expires: '10/2030', bank: 'absa' }

async function createPage ({ list = {}, supported = true, refuse = {}, signs = async () => ({ credential: {} }), copies = true } = {}) {
  const { createCards, createCardsState } = await load()
  const page = { sent: [], locks: [], store: new Map(), tokens: 0, timers: [], cleared: [], copied: null }
  const handle = async data => {
    page.sent.push(data)
    const name = data.type === 'apply' ? data.action : data.type
    if (refuse[name]) {
      const wanted = typeof refuse[name] === 'function' ? await refuse[name]() : refuse[name]
      if (wanted) return { reason: wanted }
    }
    const cards = [...page.store.values()]
    switch (name) {
      case 'list': return {
        cards: cards.map(({ card_id, envelope, revision }) => ({ card_id, revision, label: envelope.label, last_four: envelope.last_four })),
        key_tag: cards[0]?.envelope.key_tag ?? null, can_write: true, has_passkey: true, passkeys_enabled: true, ...list
      }
      case 'challenge': return { options: { challenge: 'x' } }
      case 'create': case 'update':
        page.store.set(data.card_id, { card_id: data.card_id, revision: data.revision + 1, envelope: data.envelope })
        return {}
      case 'delete': page.store.delete(data.card_id); return {}
      case 'unlock': return {
        read_token: 'token' + ++page.tokens, read_seconds: 120,
        logos: cards.map(({ card_id, revision, envelope }) => ({ card_id, revision, logo_preview: envelope.logo_preview }))
      }
      case 'read': return { envelope: page.store.get(data.card_id).envelope }
    }
  }
  page.state = { cards: createCardsState() }
  page.cards = page.state.cards
  page.actions = createCards(page.state, {
    sessionKey: 'KEY', user: { id: 12 }, settings: { clipboardDelay: 30 }, cards: { banks: 'banks.json' }, texts
  }, {
    language: 'en',
    get: async () => JSON.stringify({ version: 1, banks: [{ id: 'absa', country: 'ZA', name: 'Absa Bank' }] }),
    post: async (url, body) => {
      assert.deepEqual([url, body.key], ['sources/payment_cards.queries.php', 'KEY'])
      const answer = await handle(JSON.parse(body.data))
      if (answer.reason) throw Object.assign(new Error('HTTP 403'), { answer: JSON.stringify(answer) })
      return JSON.stringify({ ok: true, ...answer })
    },
    setTimeout: (callback, delay) => { page.timers.push({ callback, delay }); return page.timers.length },
    clearTimeout: timer => page.cleared.push(timer),
    cards: {
      tools,
      crypto: webcrypto,
      passkeys: { supported: () => supported, assert: signs },
      lock: data => page.locks.push(data),
      copy: async value => {
        try { page.copied = await value } catch (error) { return false }
        return copies
      }
    }
  })
  return page
}

// Saves a first card and unlocks the vault with the code given to the user
async function createVault (options) {
  const page = await createPage(options)
  await page.actions.open()
  page.actions.add()
  page.code = page.cards.form.issued
  Object.assign(page.cards.form, CARD, { saved: true })
  await page.actions.save()
  page.actions.toggleVault()
  page.cards.form.code = page.code
  await page.actions.unlock()
  return page
}

test('the number and the date are written while they are typed', async () => {
  const { bankChoices, expiryText, groupDigits } = await load()
  assert.equal(groupDigits('4000-0000 00000002'), '4000 0000 0000 0002')
  assert.equal(groupDigits('40001'), '4000 1')
  assert.equal(groupDigits('4000'), '4000')
  assert.equal(groupDigits('1'.repeat(25)).replaceAll(' ', '').length, 19)
  assert.deepEqual(['1', '12', '123', '12/2030', '12/20305'].map(expiryText), ['1', '12', '12/3', '12/2030', '12/2030'])
  const banks = bankChoices([{ id: 'b', name: 'Zed', country: 'FR' }, { id: 'a', name: 'Absa', country: 'ZA', logo: { png: 'QQ==' } }], 'en')
  assert.deepEqual(banks.map(bank => [bank.value, bank.label, bank.logo]), [
    ['a', 'Absa · South Africa', 'data:image/png;base64,QQ=='], ['b', 'Zed · France', '']
  ])
})

test('the first card is only saved once the recovery code is said to be kept', async () => {
  const page = await createPage()
  await page.actions.open()
  assert.equal(page.cards.banks.length, 1)
  page.actions.add()
  assert.match(page.cards.form.issued, /^[A-Za-z0-9_-]{43}$/)
  Object.assign(page.cards.form, CARD)
  await page.actions.save()
  assert.deepEqual([page.cards.message, page.cards.failed, page.store.size], ['payment_cards_key_not_saved', true, 0])
  page.cards.form.saved = true
  await page.actions.save()
  assert.deepEqual([page.cards.view, page.cards.message, page.cards.unlocked], ['list', 'payment_cards_saved_locked', false])
  const sent = JSON.stringify(page.sent)
  for (const secret of ['4000000000000002', CARD.number, CARD.holder, CARD.expires]) {
    assert.ok(!sent.includes(secret), secret + ' was sent')
  }
  // Another card needs the vault to be unlocked with that code
  page.actions.add()
  assert.equal(page.cards.view, 'list')
})

test('an unlocked vault shows, copies, changes and deletes a card', async () => {
  const page = await createVault()
  const [card] = page.cards.rows
  assert.deepEqual([page.cards.unlocked, page.timers[0].delay], [true, 120000])
  assert.deepEqual(page.cards.marks[card.id], { revision: 1, network: 'visa', bank: 'absa' })
  assert.equal(await page.actions.copyNumber(card), true)
  assert.deepEqual([page.copied, page.cards.message], ['4000000000000002', 'payment_cards_number_copied_clearing'])
  await page.actions.reveal(card)
  assert.deepEqual([page.cards.view, page.cards.form.number, page.cards.form.holder, page.cards.form.bank], ['edit', CARD.number, CARD.holder, 'absa'])
  Object.assign(page.cards.form, { number: '5100 0000 0000 0008', bank: '' })
  await page.actions.save()
  assert.deepEqual([page.cards.rows[0].lastFour, page.cards.rows[0].revision, page.cards.message], ['0008', 2, 'vault_saved'])
  assert.deepEqual(page.cards.marks[card.id], { revision: 2, network: 'mastercard', bank: '' })
  page.actions.askDelete(page.cards.rows[0])
  await page.actions.remove()
  assert.deepEqual([page.cards.rows.length, page.cards.unlocked, page.cards.message], [0, false, 'vault_deleted'])
  assert.ok(!JSON.stringify(page.sent).includes(page.code))
})

test('a wrong code asks for no passkey, and a cancelled passkey changes nothing', async () => {
  let cancelled = false
  const page = await createVault({ signs: async () => { if (cancelled) throw new Error('NotAllowedError'); return { credential: {} } } })
  page.actions.toggleVault()
  assert.deepEqual([page.cards.unlocked, page.cards.marks, page.locks.length], [false, {}, 1])
  page.actions.toggleVault()
  page.sent.length = 0
  page.cards.form.code = tools.recoveryCode(webcrypto.getRandomValues(new Uint8Array(32)))
  await page.actions.unlock()
  assert.deepEqual([page.cards.message, page.sent.length, page.cards.view], ['payment_cards_wrong_key', 0, 'unlock'])
  cancelled = true
  page.cards.form.code = page.code
  await page.actions.unlock()
  assert.deepEqual([page.cards.message, page.cards.unlocked, page.cards.busy], ['payment_cards_passkey_failed', false, false])
})

test('the vault locks itself, and says what was lost', async () => {
  const page = await createVault()
  await page.actions.reveal(page.cards.rows[0])
  page.timers.at(-1).callback()
  assert.deepEqual([page.cards.view, page.cards.form, page.cards.unlocked, page.cards.message, page.cards.failed],
    ['list', null, false, 'payment_cards_locked', false])
  assert.deepEqual(page.locks, [{ type: 'lock', read_token: 'token1' }])

  const other = await createVault()
  await other.actions.reveal(other.cards.rows[0])
  other.cards.form.holder = 'Someone else'
  other.timers.at(-1).callback()
  assert.deepEqual([other.cards.message, other.cards.failed, other.cards.form], ['payment_cards_expired_edit', true, null])
})

test('a save under way survives the lock of the vault', async () => {
  for (const [signs, message, revision] of [[true, 'payment_cards_saved_locked', 2], [false, 'payment_cards_expired_unsaved', 1]]) {
    let wait = null
    const page = await createVault({ signs: () => wait ?? Promise.resolve({ credential: {} }) })
    await page.actions.reveal(page.cards.rows[0])
    let settle
    let asked
    const reached = new Promise(resolve => { asked = resolve })
    wait = { then: (resolve, reject) => { settle = signs ? () => resolve({ credential: {} }) : () => reject(new Error('no')); asked() } }
    const saved = page.actions.save()
    await reached
    page.timers.at(-1).callback()
    assert.deepEqual([page.cards.message, page.cards.form, page.cards.busy], ['payment_cards_expired_saving', null, true])
    settle()
    await saved
    assert.deepEqual([page.cards.message, [...page.store.values()][0].revision, page.cards.busy], [message, revision, false])
  }
})

test('closing the panel locks the vault, even while it is being unlocked', async () => {
  let settle
  let asked
  const reached = new Promise(resolve => { asked = resolve })
  let slow = false
  const page = await createVault({ refuse: { unlock: () => slow && new Promise(resolve => { settle = resolve; asked() }) } })
  page.actions.close()
  assert.deepEqual([page.cards.open, page.cards.rows, page.cards.unlocked, page.locks.length], [false, [], false, 1])
  await page.actions.open()
  page.actions.toggleVault()
  page.cards.form.code = page.code
  slow = true
  const unlocking = page.actions.unlock()
  await reached
  page.actions.close()
  settle('')
  await unlocking
  assert.deepEqual([page.cards.open, page.cards.unlocked, page.cards.rows], [false, false, []])
  assert.deepEqual(page.locks.at(-1), { type: 'lock', read_token: 'token2' })
})

test('the reasons of the server are explained', async () => {
  const about = async options => {
    const page = await createPage(options)
    await page.actions.open()
    page.actions.add()
    return [page.cards.message, page.cards.view]
  }
  assert.deepEqual(await about({ list: { passkeys_enabled: false, has_passkey: false } }), ['payment_cards_passkeys_disabled', 'list'])
  assert.deepEqual(await about({ list: { has_passkey: false } }), ['payment_cards_passkey_required', 'list'])
  assert.deepEqual(await about({ supported: false }), ['payment_cards_browser', 'list'])
  assert.deepEqual(await about({ refuse: { list: 'unavailable' } }), ['payment_cards_unavailable', 'list'])
  assert.deepEqual(await about({ refuse: { list: 'toString is not a reason' } }), ['payment_cards_server', 'list'])
  assert.deepEqual(await about({ list: { can_write: false } }), ['', 'list'])
})

test('a card number is never accepted as a label', async () => {
  const page = await createPage()
  await page.actions.open()
  page.actions.add()
  for (const label of ['', '  ', 'Card 4000 0000 0000', 'a\nb']) {
    Object.assign(page.cards.form, CARD, { saved: true, label })
    await page.actions.save()
    assert.equal(page.cards.message, 'payment_cards_invalid')
  }
  assert.equal(page.store.size, 0)
})

test('a copy refused by the browser, or by the server, is not announced', async () => {
  const page = await createVault({ copies: false })
  assert.equal(await page.actions.copyNumber(page.cards.rows[0]), false)
  assert.equal(page.cards.message, 'payment_cards_copy_failed')
  const locked = await createVault({ refuse: { read: 'locked' } })
  assert.equal(await locked.actions.copyNumber(locked.cards.rows[0]), false)
  assert.deepEqual([locked.cards.message, locked.cards.unlocked], ['payment_cards_locked', false])
})
