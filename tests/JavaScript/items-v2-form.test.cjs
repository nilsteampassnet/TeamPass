const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the form of the new passwords page (frontend/src/items/form.js).
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/items', file)).href)
const base64 = text => Buffer.from(text).toString('base64')

const FIELDS = {
  5: { title: 'Port', category: 'Net', categoryId: 2, order: 2, type: 'text', masked: false, mandatory: true, regex: '^\\d+$' },
  6: { title: 'Key', category: 'Net', categoryId: 2, order: 1, type: 'text', masked: true, mandatory: false, regex: '' },
  7: { title: 'Other', category: 'Else', categoryId: 3, order: 1, type: 'text', masked: false, mandatory: true, regex: '' }
}
const ITEM = {
  show_details: 1, item_ready: true, pw_decrypt_info: '', edition_revision: '12', folder: 1, label: 'A &amp; B', login: 'me', url: '', email: '',
  description: '<p>x</p>', pw_length: 6, tags: ['one'], id_restricted_to: ['9'], id_restricted_to_roles: ['4'], anyone_can_modify: 0,
  renewal_period: 0, to_be_deleted: '', fields: [{ id: 6, encrypted: 1, value: base64('kéy') }, { id: 5, encrypted: 0, value: '22' }]
}

async function createForm ({ answers = {}, settings = {}, stay = false } = {}) {
  const { createItemForm } = await load('form.js')
  const page = { sent: [], notices: [], reports: [], saved: [], last: [], time: 0, uploads: [], questions: 0 }
  const config = {
    sessionKey: 'KEY',
    user: { id: 7 },
    settings: {
      everyoneEdits: false, everyoneEditsByDefault: false, automaticDeletion: true, emptyPassword: false, passwordLength: 0,
      dateFormat: 'd/m/Y', fileSize: 100, fileTypes: ['txt'], ...settings
    },
    fields: FIELDS,
    folderCategories: { 1: [2], 2: [3] },
    words: ['ab', 'cd', 'ef'],
    texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  const defaults = {
    check_current_access_rights: { access: true, edit: true, create: true, edition_lease_id: 31 },
    get_complixity_level: { val: 38, personal: 0, usersList: [{ id: 9, name: 'Al', email: 'al@x' }], rolesList: [{ id: 4, title: 'Ops' }], setting_restricted_to_roles: 1 },
    showDetailsStep2: { attachments: [{ id: 3, name: 'a.txt', size: '1' }], otp_for_item_enabled: 0 },
    handle_item_edition_lock: {},
    delete_uploaded_files_but_not_saved: {},
    new_item: { item_id: 50 },
    update_item: {}
  }
  const state = { form: null }
  const form = createItemForm(state, config, {
    decodeEntities: value => String(value ?? '').replaceAll('&amp;', '&'),
    fromBase64: value => Buffer.from(value, 'base64').toString(),
    toBase64: base64,
    toText: String,
    random: below => below - 1,
    measure: () => ({ score: 3, bits: 50 }),
    now: () => page.time,
    confirmLeave: async () => { page.questions++; return !stay },
    sendLast: (...request) => page.last.push(request),
    notify: (...notice) => page.notices.push(notice),
    post: async () => '[{"token":"tok"}]',
    get: async (url, fields) => {
      page.read = { url, fields }
      if (answers.tags === undefined) throw new Error('offline')
      return answers.tags
    },
    upload: async (file, fields) => { page.uploads.push(fields); return JSON.stringify(answers.upload ?? { id: 80, previous_edition_revision: '12', edition_revision: '13' }) }
  }, {
    ask: async (type, data, fields) => {
      page.sent.push({ type, data: data ?? fields })
      const answer = answers[type] ?? defaults[type]
      assert.ok(answer !== undefined, 'Unexpected request: ' + type)
      const value = typeof answer === 'function' ? answer(data) : answer
      if (value instanceof Error) throw value
      return value
    },
    askDetails: async () => ({ ...ITEM, ...answers.details }),
    askPassword: async () => 'pä<&>',
    read: (text, decode) => decode(text),
    readFile: file => ({ id: file.id, name: file.name, size: file.size, url: '' }),
    report: error => page.reports.push(error.message),
    isOver: () => false,
    saved: async result => { page.saved.push(result) }
  })
  page.asked = type => page.sent.filter(request => request.type === type).map(request => request.data)
  return { state, form, page, config }
}

test('dates follow the format of the instance, both ways', async () => {
  const { formatDate, parseDate } = await load('form.js')
  for (const format of ['d/m/Y', 'Y-m-d', 'd M Y', 'm/d/y']) {
    assert.equal(parseDate(formatDate('2030-05-07', format), format), '2030-05-07', format)
  }
  assert.equal(parseDate('nothing', 'd/m/Y'), '')
  assert.equal(formatDate('', 'd/m/Y'), '')
})

test('an otpauth address fills the profile, anything else leaves it', async () => {
  const { readOtpAddress } = await load('form.js')
  assert.deepEqual(readOtpAddress('otpauth://totp/x?secret=A&algorithm=SHA256&digits=8&period=60'), { otpAlgorithm: 'sha256', otpDigits: 8, otpPeriod: 60 })
  assert.deepEqual(readOtpAddress('JBSWY3DP'), {})
})

test('tags are stored in lower case, once each', async () => {
  const { cleanTags } = await load('form.js')
  assert.deepEqual(cleanTags(['Prod  db', 'prod', '', 'x'.repeat(40)]), ['prod', 'db', 'x'.repeat(30)])
})

test('a new item is refused on the spot when something is missing, then sent', async () => {
  const { state, form, page } = await createForm()
  await form.create(1)
  assert.equal(state.form.level, 38)
  await form.save()
  assert.deepEqual(Object.keys(state.form.errors).sort(), ['field5', 'label', 'password'])
  Object.assign(state.form.values, { label: ' New ', password: 'é&', url: 'https://x/?a&b', tags: ['a!b'] })
  state.form.values.fields[5] = 'abc'
  await form.save()
  assert.deepEqual(Object.keys(state.form.errors).sort(), ['field5', 'tags'])
  state.form.values.fields[5] = '22'
  state.form.values.tags = ['ok']
  await form.save()
  const [sent] = page.asked('new_item')
  assert.deepEqual([sent.label, sent.pw, sent.pw_is_b64, sent.url, sent.complexity_level], ['New', base64('é&'), 1, 'https://x/?a&amp;b', 48])
  assert.deepEqual(sent.fields, [{ id: 6, value: '' }, { id: 5, value: '22' }])
  assert.equal('edition_lease_id' in sent, false)
  assert.deepEqual(page.saved, [{ id: 50, folder: 1, moved: true, preparing: false }])
  assert.equal(state.form, null)
})

test('an item saved after one change keeps everything else', async () => {
  const { state, form, page } = await createForm()
  await form.edit(10, 1)
  const { values } = state.form
  assert.deepEqual([values.label, values.password, values.fields[6]], ['A & B', 'pä<&>', 'kéy'])
  values.login = 'you'
  await form.save()
  const [sent] = page.asked('update_item')
  assert.deepEqual([sent.edition_revision, sent.edition_lease_id, sent.login], ['12', 31, 'you'])
  // The author of a restriction keeps the item
  assert.deepEqual([sent.restricted_to, sent.restricted_to_roles], [['9', '7'], ['4']])
  assert.equal('otp_secret' in sent, false)
  assert.equal(page.asked('handle_item_edition_lock').length, 0)
})

test('nothing changed means nothing sent, and the lock is given back', async () => {
  const { state, form, page } = await createForm()
  await form.edit(10, 1)
  await form.save()
  assert.equal(page.asked('update_item').length, 0)
  assert.deepEqual(page.asked('handle_item_edition_lock'), [{ item_id: 10, action: 'release_lock', edition_lease_id: 31 }])
  assert.equal(state.form, null)
})

test('an item held by someone else or still being encrypted does not open', async () => {
  const locked = await createForm({ answers: { check_current_access_rights: { access: true, edit: true, edition_locked: true, edition_locked_delay: 40 } } })
  await locked.form.edit(10, 1)
  assert.equal(locked.state.form, null)
  assert.match(locked.page.reports[0], /^error_item_currently_being_updated\n.*40/)
  const preparing = await createForm({ answers: { details: { item_ready: false } } })
  await preparing.form.edit(10, 1)
  assert.deepEqual([preparing.state.form, preparing.page.reports], [null, ['vault_not_ready']])
  assert.equal(preparing.page.asked('handle_item_edition_lock').length, 1)
})

test('what could not be read is never overwritten by accident', async () => {
  const { state, form, page } = await createForm({
    answers: {
      details: { fields: [{ id: 5, value: '22' }, { id: 6, error: 'x', value: '' }] },
      showDetailsStep2: { otp_for_item_enabled: 1, otp_secret: '', otp_secret_unreadable: true }
    }
  })
  await form.edit(10, 1)
  Object.assign(state.form.values, { login: 'you', otpDigits: 8 })
  await form.save()
  const [sent] = page.asked('update_item')
  assert.deepEqual(sent.fields, [{ id: 5, value: '22' }])
  assert.equal('otp_secret' in sent, false)
})

test('the lock is renewed, and losing it stops the form without losing the text', async () => {
  const { state, form, page } = await createForm({
    answers: { handle_item_edition_lock: () => Object.assign(new Error('lost'), { answer: { edition_lock_lost: true } }) }
  })
  await form.edit(10, 1)
  state.form.values.login = 'typed'
  form.tick()
  assert.equal(page.asked('handle_item_edition_lock').length, 0)
  page.time = 30000
  form.tick()
  await new Promise(resolve => setImmediate(resolve))
  assert.deepEqual([state.form.lockLost, state.form.leaseId, state.form.values.login], [true, 0, 'typed'])
})

test('a refused save keeps the form open with the reason', async () => {
  const { state, form, page } = await createForm({ answers: { update_item: new Error('too weak') } })
  await form.edit(10, 1)
  state.form.values.login = 'you'
  await form.save()
  assert.deepEqual([state.form.problem, state.form.saving, page.saved.length], ['too weak', false, 0])
})

test('leaving asks first when something was typed', async () => {
  const stays = await createForm({ stay: true })
  await stays.form.edit(10, 1)
  stays.state.form.values.login = 'you'
  assert.equal(await stays.form.leave(), false)
  assert.equal(stays.state.form.values.login, 'you')
  const leaves = await createForm()
  await leaves.form.edit(10, 1)
  assert.equal(await leaves.form.leave(), true)
  assert.equal(leaves.page.questions, 0)
  await leaves.form.edit(10, 1)
  leaves.form.abandon()
  assert.deepEqual(leaves.page.last, [['handle_item_edition_lock', { item_id: 10, action: 'release_lock', edition_lease_id: 31 }]])
})

test('attachments are checked, sent, then attached by the save or deleted when leaving', async () => {
  const { state, form, page } = await createForm()
  await form.edit(10, 1)
  await form.addFiles([{ name: 'a.exe', size: 5 }, { name: 'b.txt', size: 500 }, { name: 'c.txt', size: 0 }, { name: 'd.TXT', size: 5 }])
  assert.deepEqual(page.notices.map(notice => notice[2]), ['vault_file_type', 'vault_file_size', 'vault_file_empty'])
  assert.deepEqual([page.uploads.length, page.uploads[0].user_upload_token, state.form.revision, state.form.sending], [1, 'tok', '13', 0])
  state.form.files[0].removed = true
  await form.save()
  const [sent] = page.asked('update_item')
  assert.deepEqual([sent.attachment_file_ids, sent.removed_attachment_ids, sent.edition_revision], [[80], [3], '13'])

  const left = await createForm()
  await left.form.create(1)
  await left.form.addFiles([{ name: 'd.txt', size: 5 }])
  const { stagingId } = left.state.form
  assert.ok(stagingId >= 100000000)
  await left.form.leave()
  assert.deepEqual(left.page.asked('delete_uploaded_files_but_not_saved'), [{ item_id: stagingId, file_ids: [80] }])
})

test('the template of an item is kept, and changing it is a change', async () => {
  const { buildPayload, isDirty } = await load('form.js')
  const page = await createForm({ answers: { details: { template_id: 2 } } })
  await page.form.edit(10, 1)
  assert.equal(page.state.form.values.template, 2)
  assert.equal(isDirty(page.state.form), false)
  page.state.form.values.template = 0
  assert.equal(isDirty(page.state.form), true)
  assert.equal(buildPayload(page.state.form, page.config, base64, 0).template_id, 0)
})

test('the generator asks for what the folder needs and keeps the last answer only', async () => {
  const waiting = []
  const { state, form, page } = await createForm({
    answers: { generate_smart_password: () => new Promise(resolve => { waiting.push(resolve) }) }
  })
  await form.create(1)
  const choices = { phrase: false, size: 6, lower: true, upper: false, digits: false, symbols: false, words: 3, separator: ' ', capitals: false }
  const answer = (key, size) => ({ key, effective_options: { size, lowercase: true, capitalize: true, numerals: true, symbols: false } })
  const first = form.generate(choices)
  const second = form.generate(choices)
  await new Promise(resolve => setImmediate(resolve))
  waiting[1](answer('second', 12))
  waiting[0](answer('first', 12))
  assert.equal(await first, null)
  assert.deepEqual(await second, { count: 12, unit: Math.log2(62), extra: 0 })
  assert.equal(state.form.values.password, 'second')
  const [sent] = page.asked('generate_smart_password')
  assert.deepEqual([sent.size, sent.lowercase, sent.capitalize, sent.numerals, sent.symbols, sent.folder_id], [12, true, true, true, false, 1])

  const draw = await form.generate({ ...choices, phrase: true })
  assert.equal(state.form.values.password, 'Ef Ef Ef')
  assert.deepEqual(draw, { count: 3, unit: Math.log2(3), extra: 0 })
})

test('a refusal of the generator leaves the password as it was', async () => {
  const { state, form, page } = await createForm({ answers: { generate_smart_password: new Error('no') } })
  await form.create(1)
  state.form.values.password = 'mine'
  assert.equal(await form.generate({ phrase: false, size: 20 }), null)
  assert.deepEqual([state.form.values.password, page.reports], ['mine', ['no']])
})

test('the existing tags are proposed, the ones starting with the text first', async () => {
  const { form, page } = await createForm({ answers: { tags: '["my-prod","prod","r&amp;d-prod"]' } })
  assert.deepEqual(await form.suggestTags('Prod'), ['prod', 'my-prod', 'r&d-prod'])
  assert.deepEqual(page.read, { url: 'sources/items.queries.php', fields: { type: 'autocomplete_tags', term: 'Prod' } })
})

test('a list of tags that cannot be read proposes nothing', async () => {
  assert.deepEqual(await (await createForm()).form.suggestTags('a'), [])
  assert.deepEqual(await (await createForm({ answers: { tags: '<html>' } })).form.suggestTags('a'), [])
})

test('a description longer than its column is refused before it is sent', async () => {
  const { form, state, page } = await createForm()
  await form.create(1)
  Object.assign(state.form.values, { label: 'a', password: 'b', description: 'é'.repeat(32768) })
  await form.save()
  assert.equal(state.form.errors.description, 'vault_description_too_long')
  assert.equal(page.asked('new_item').length, 0)
  const { findErrors } = await load('form.js')
  assert.equal(findErrors({ ...state.form, values: { ...state.form.values, description: 'é'.repeat(32767) } }, { settings: { emptyPassword: true }, texts: {}, fields: {}, folderCategories: {} }).description, undefined)
})
