const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the dialogs of the new passwords page (frontend/src/items/actions.js).
const load = file => import(pathToFileURL(join(__dirname, '../../frontend/src/items', file)).href)

const FOLDERS = { 1: { readOnly: false }, 2: { readOnly: false }, 3: { readOnly: true }, 9: { readOnly: false, personal: true } }

async function createPage ({ answers = {}, settings = {}, user = {}, item = {} } = {}) {
  const { createItemActions } = await load('actions.js')
  const page = { sent: [], notices: [], saved: [], removed: [], dropped: [], histories: [], reloads: 0, changed: [], reports: [], copies: [] }
  const config = {
    sessionKey: 'KEY',
    address: 'https://tp.test/teampass/',
    user: { readOnly: false, ...user },
    settings: { sendDays: 7, sendViews: 5, sendPassphrase: false, sendMaxFiles: 2, sendNoteFile: 100, sendEmail: true, dragDrop: true, dateFormat: 'd/m/Y', ...settings },
    texts: new Proxy({ vault_copy_name: '#name# (copy)', renewal_notice_effective: '#days# days' }, { get: (target, key) => target[key] ?? String(key) })
  }
  const defaults = {
    delete_item: {}, move_item: { error: '' }, copy_item: { error: false, new_id: '50' }, send_email: {},
    history_entry_add: { error: false }, delete_webauthn_credential: { error: false }, save_notification_status: { error: false },
    image_preview_preparation: { error: false, file_type: 'image/gif', file_content: 'QUJD' }, mass_move_items: {}, mass_delete_items: {},
    get_renewal_preview: { error: false, items: [] },
    list_secure_sends: { error: '', enabled: true, sends: [] },
    generate_OTV_url: { error: '', url: 'https://tp.test/x', otv_id: 8, has_passphrase: 1, description_truncated: false, email_queued: false },
    revoke_secure_send: { error: '', id: 8 }
  }
  const answer = async (type, data, fields = {}) => {
    page.sent.push({ type, data, ...fields })
    const wanted = answers[type] ?? defaults[type]
    assert.ok(wanted !== undefined, 'Unexpected request: ' + type)
    const value = await (typeof wanted === 'function' ? wanted(data, fields) : wanted)
    if (value instanceof Error) throw value
    return value
  }
  page.state = {
    dialog: null,
    selection: null,
    form: null,
    live: { locks: {} },
    item: { id: 10, folder: 1, label: 'Data $& base', hasOtp: true, files: [{ id: 3 }, { id: 4 }, { id: 5 }], passkeys: [], ...item }
  }
  page.actions = createItemActions(page.state, config, {
    decodeEntities: value => String(value ?? '').replaceAll('&amp;', '&'),
    toText: String,
    codec: { encode: JSON.stringify },
    notify: (...notice) => page.notices.push(notice),
    postFile: async (url, body, name, file) => JSON.stringify(await answer(body.type, JSON.parse(body.data), { [name]: file })),
    post: async (url, body) => JSON.stringify(await answer(body.type, body.data ? JSON.parse(body.data) : null))
  }, {
    ask: answer,
    read: (text, parse) => parse(text),
    folder: id => FOLDERS[id],
    copy: async (...values) => { page.copies.push(values); return true },
    report: error => page.reports.push(error.message),
    saved: async place => page.saved.push(place),
    loadHistory: async id => page.histories.push(id),
    reloadItem: async () => { page.reloads++ },
    dropped: async (...place) => page.dropped.push(place),
    removed: async id => page.removed.push(id),
    itemsChanged: async ids => page.changed.push(ids),
    isOver: () => false
  })
  page.asked = type => page.sent.filter(request => request.type === type)
  return page
}

test('only the folders that accept an item are offered, with their path', async () => {
  const { folderChoices } = await load('actions.js')
  const folder = (id, title, children = [], extra = {}) => ({ id, title, children, blocked: false, readOnly: false, ...extra })
  const roots = [
    folder(1, 'One', [folder(2, 'Two'), folder(3, 'Read', [], { readOnly: true })]),
    folder(4, 'Closed', [folder(5, 'Open')], { blocked: true })
  ]
  assert.deepEqual(folderChoices(roots).map(choice => choice.label), ['One', 'One › Two', 'Closed › Open'])
  assert.deepEqual(folderChoices(roots, 3).map(choice => choice.value), [1, 2, 3, 5])
})

test('deleting closes the dialog and removes the item', async () => {
  const page = await createPage()
  page.actions.open('delete')
  await page.actions.remove()
  assert.equal(page.asked('delete_item')[0].data.item_id, 10)
  assert.deepEqual(page.removed, [10])
  assert.equal(page.state.dialog, null)
})

test('a refusal stays in the dialog, and a second click sends nothing', async () => {
  let release
  const page = await createPage({ answers: { delete_item: () => new Promise((resolve, reject) => { release = () => reject(new Error('locked')) }) } })
  page.actions.open('delete')
  const first = page.actions.remove()
  await page.actions.remove()
  page.actions.close()
  assert.notEqual(page.state.dialog, null)
  release()
  await first
  assert.equal(page.asked('delete_item').length, 1)
  assert.equal(page.state.dialog.problem, 'locked')
  assert.deepEqual(page.removed, [])
  page.actions.close()
  assert.equal(page.state.dialog, null)
})

test('moving needs another folder, and tells the renewal that will apply', async () => {
  const page = await createPage({
    answers: { get_renewal_preview: { error: false, items: [{ days: 30, source: 'folder', due_date: '01/02/2026', expired: true }] } }
  })
  page.actions.open('move')
  await page.actions.move()
  page.state.dialog.target = 1
  await page.actions.move()
  assert.equal(page.asked('move_item').length, 0)
  await page.actions.chooseTarget(2)
  assert.deepEqual(page.state.dialog.notice, {
    text: '30 days renewal_notice_source_folder renewal_notice_due renewal_notice_expired', late: true
  })
  assert.equal(page.asked('get_renewal_preview')[0]['item_ids[0]'], 10)
  await page.actions.move()
  assert.deepEqual(page.asked('move_item')[0].data, { item_id: 10, folder_id: 2 })
  assert.deepEqual(page.saved, [{ id: 10, folder: 2, moved: true, preparing: false }])
})

test('a copy starts in the same folder, or without one when it is read-only', async () => {
  const page = await createPage()
  page.actions.open('copy')
  assert.equal(page.state.dialog.target, 1)
  assert.equal(page.state.dialog.label, 'Data $& base (copy)')
  await page.actions.copy()
  assert.deepEqual(page.saved, [{ id: 50, folder: 1, moved: true, preparing: true }])
  page.actions.open('copy')
  page.state.dialog.target = 9
  await page.actions.copy()
  assert.equal(page.saved[1].preparing, false)

  const other = await createPage({ item: { folder: 3 } })
  other.actions.open('copy')
  assert.equal(other.state.dialog.target, 0)
  await other.actions.copy()
  assert.equal(other.asked('copy_item').length, 0)
})

test('the link leads to the item, and the e-mail names it', async () => {
  const page = await createPage()
  await page.actions.copyLink()
  assert.equal(page.copies[0][0], 'https://tp.test/teampass/index.php?page=items&group=1&id=10')
  page.actions.open('share')
  await page.actions.share()
  page.state.dialog.email = ' al@x.test '
  await page.actions.share()
  assert.deepEqual(page.asked('send_email').map(request => request.data), [{ id: 10, receipt: 'al@x.test', cat: 'share_this_item' }])
})

test('a Secure Send holds what was chosen, and shows its link', async () => {
  const page = await createPage()
  page.actions.open('send')
  Object.assign(page.state.dialog, { days: 2, views: 3, passphrase: 'p', includeOtp: true, publicAddress: true, sentFiles: [3] })
  await page.actions.send()
  assert.deepEqual(page.asked('generate_OTV_url')[0].data, {
    send_type: 'item', id: 10, passphrase: 'p', days: 2, views: 3, shared_globaly: 1, include_totp: 1, attachment_ids: [3]
  })
  assert.deepEqual(page.state.dialog.link, { url: 'https://tp.test/x', locked: true, truncated: false, mailed: false })
  page.actions.anotherLink()
  assert.equal(page.state.dialog.link, null)
  assert.equal(page.state.dialog.passphrase, 'p')
})

test('the rules of the administrator are checked before the link is asked for', async () => {
  const page = await createPage({ settings: { sendPassphrase: true, sendEmail: false }, user: { readOnly: true } })
  page.actions.open('send')
  await page.actions.send()
  assert.equal(page.state.dialog.problem, 'secure_send_passphrase_required_error')
  Object.assign(page.state.dialog, { passphrase: 'p', sentFiles: [3, 4, 5] })
  await page.actions.send()
  assert.equal(page.state.dialog.problem, 'secure_send_attachment_count_limit')
  assert.equal(page.asked('generate_OTV_url').length, 0)
  // A read-only account never sends the code, nor an address when e-mails are off
  Object.assign(page.state.dialog, { sentFiles: [], includeOtp: true, recipient: 'al@x.test' })
  await page.actions.send()
  const { include_totp: code, recipient_email: recipient } = page.asked('generate_OTV_url')[0].data
  assert.deepEqual([code, recipient], [0, undefined])
})

test('refusals are explained, and a lost answer does not invite to send the e-mail twice', async () => {
  const refused = await createPage({ answers: { generate_OTV_url: { error: 'cannot_decrypt' } } })
  refused.actions.open('send')
  await refused.actions.send()
  assert.equal(refused.state.dialog.problem, 'secure_send_cannot_decrypt')
  const odd = await createPage({ answers: { generate_OTV_url: [{ error: 'key_not_conform' }] } })
  odd.actions.open('send')
  await odd.actions.send()
  assert.equal(odd.state.dialog.problem, 'server_answer_error')
  const lost = await createPage({ answers: { generate_OTV_url: new Error('network') } })
  lost.actions.open('send')
  lost.state.dialog.recipient = 'al@x.test'
  await lost.actions.send()
  assert.equal(lost.state.dialog.problem, 'secure_send_email_network_unknown')
})

test('a link nobody saw is revoked', async () => {
  let release
  const page = await createPage({
    answers: { generate_OTV_url: () => new Promise(resolve => { release = () => resolve({ error: '', url: 'u', otv_id: 8 }) }) }
  })
  page.actions.open('send')
  const sending = page.actions.send()
  page.state.dialog = null
  release()
  await sending
  assert.deepEqual(page.asked('revoke_secure_send')[0].data, { id: 8 })
})

test('the active links are listed and revoked', async () => {
  const sends = [{ id: 8, label: 'A &amp; B', has_passphrase: 1, remaining_views: 2, expires_label: 'x', email_status: 'queued', suspended: false }]
  const page = await createPage({ answers: { list_secure_sends: () => ({ error: '', sends }), revoke_secure_send: () => { sends.pop(); return { error: '' } } } })
  page.actions.open('send')
  await new Promise(setImmediate)
  assert.deepEqual(page.state.dialog.sends, [{
    id: 8, label: 'A & B', locked: true, suspended: false, pending: false, views: 2, expires: 'x', email: 'secure_send_email_queued'
  }])
  await page.actions.revoke(8)
  assert.deepEqual(page.state.dialog.sends, [])
})

async function createSelection (options = {}) {
  const page = await createPage(options)
  page.state.rows = [{ id: 10, folder: 1, label: 'A' }, { id: 11, folder: 2, label: 'B' }, { id: 12, folder: 1, label: 'C' }]
  page.state.selection = [10, 11]
  return page
}

test('the selected items move together, those already there stay out', async () => {
  const page = await createSelection({
    answers: { get_renewal_preview: { error: false, items: [{ expired: true }, { expired: false }] } }
  })
  page.actions.openMany('many-move')
  assert.deepEqual(page.state.dialog.items.map(item => item.label), ['A', 'B'])
  await page.actions.moveMany()
  assert.equal(page.asked('mass_move_items').length, 0)
  await page.actions.chooseTarget(2)
  assert.equal(page.asked('get_renewal_preview')[0]['item_ids[1]'], 11)
  assert.deepEqual(page.state.dialog.notice, { text: 'vault_many_overdue', late: true })
  await page.actions.moveMany()
  assert.deepEqual(page.asked('mass_move_items')[0].data, { item_ids: '10', folder_id: 2 })
  assert.deepEqual(page.changed, [[10]])
  assert.equal(page.state.dialog, null)
})

test('a deletion done in part is told, and the list is read again', async () => {
  const page = await createSelection({
    answers: { mass_delete_items: Object.assign(new Error('1 item skipped'), { answer: { error: true } }) }
  })
  page.actions.openMany('many-delete')
  await page.actions.removeMany()
  assert.deepEqual(page.asked('mass_delete_items')[0].data, { item_ids: '10;11' })
  assert.deepEqual([page.reports, page.notices, page.changed], [['1 item skipped'], [], [[10, 11]]])
  assert.equal(page.state.dialog, null)
})

test('without an answer the dialog of the selection stays open', async () => {
  const page = await createSelection({ answers: { mass_delete_items: new Error('network') } })
  page.actions.openMany('many-delete')
  await page.actions.removeMany()
  assert.equal(page.state.dialog.problem, 'network')
  assert.deepEqual(page.changed, [])
  page.actions.close()
  page.state.selection = []
  page.actions.openMany('many-delete')
  assert.equal(page.state.dialog, null)
})

test('a note is sent without any item', async () => {
  const page = await createPage()
  page.state.item = null
  page.actions.openNote()
  await page.actions.send()
  assert.equal(page.state.dialog.problem, 'secure_send_empty_note_error')
  assert.equal(page.asked('generate_OTV_url').length, 0)
  Object.assign(page.state.dialog.note, { title: 'Wi-Fi', secret: ' <a&b> ', login: 'guest' })
  await page.actions.send()
  const { data } = page.asked('generate_OTV_url')[0]
  assert.deepEqual(data.payload, { title: 'Wi-Fi', secret: ' <a&b> ', note: '', login: 'guest', url: '' })
  assert.deepEqual([data.send_type, data.include_totp, 'id' in data], ['note', 0, false])
  assert.equal(page.state.dialog.link.url, 'https://tp.test/x')
  // The same note, for someone else
  page.actions.anotherLink()
  assert.equal(page.state.dialog.note.secret, ' <a&b> ')
})

test('a note may only hold a file, within the limits', async () => {
  const page = await createPage()
  page.actions.openNote()
  page.actions.attachFile([{ size: 101 }])
  assert.equal(page.state.dialog.problem, 'secure_send_attachment_too_large')
  page.actions.attachFile([{ size: 0 }])
  assert.equal(page.state.dialog.problem, 'secure_send_invalid_attachment')
  page.actions.attachFile([{ size: 1 }, { size: 1 }])
  assert.equal(page.state.dialog.problem, 'secure_send_single_attachment')
  assert.equal(page.state.dialog.note.file, null)
  const file = { size: 100 }
  page.actions.attachFile([file])
  await page.actions.send()
  assert.equal(page.asked('generate_OTV_url')[0].secure_send_file, file)
})

test('a file refused by the web server is said to be too large', async () => {
  const page = await createPage({ answers: { generate_OTV_url: () => Object.assign(new Error('HTTP 413'), { status: 413 }) } })
  page.actions.openNote()
  page.actions.attachFile([{ size: 100 }])
  await page.actions.send()
  assert.equal(page.state.dialog.problem, 'secure_send_attachment_too_large')
})

const ROW = { id: 20, folder: 1, label: 'Dragged', canMove: true }

test('an item dropped on a folder moves at once, and the user stays where they are', async () => {
  const page = await createPage()
  await page.actions.drop(ROW, 2)
  assert.deepEqual(page.asked('move_item')[0].data, { item_id: 20, folder_id: 2 })
  assert.deepEqual(page.dropped, [[20, 2]])
  assert.deepEqual(page.saved, [])
  assert.equal(page.state.dialog, null)
})

test('a drop that changes more than the folder asks first', async () => {
  for (const [row, target, answers] of [
    [ROW, 2, { get_renewal_preview: { items: [{ days: 30, source: 'folder' }] } }],
    [ROW, 2, { get_renewal_preview: new Error('lost') }],
    [ROW, 9, {}],
    [{ ...ROW, folder: 9 }, 1, {}]
  ]) {
    const page = await createPage({ answers })
    await page.actions.drop(row, target)
    assert.equal(page.asked('move_item').length, 0)
    assert.equal(page.state.dialog.type, 'move')
    assert.equal(page.state.dialog.target, target)
    await page.actions.move()
    assert.equal(page.asked('move_item').length, 1)
    assert.deepEqual(page.dropped, [[20, target]])
    assert.deepEqual(page.saved, [])
  }
})

test('nothing is dropped where the move is not possible', async () => {
  for (const [row, target, change] of [
    [ROW, 1, {}], [ROW, 3, {}], [ROW, 0, {}], [ROW, 77, {}],
    [{ ...ROW, canMove: false }, 2, {}],
    [ROW, 2, { selection: [] }],
    [ROW, 2, { dialog: { type: 'delete' } }]
  ]) {
    const page = await createPage()
    Object.assign(page.state, change)
    await page.actions.drop(row, target)
    assert.deepEqual(page.sent, [])
  }
  const off = await createPage({ settings: { dragDrop: false } })
  await off.actions.drop(ROW, 2)
  assert.deepEqual(off.sent, [])
})

test('an item being modified is not dropped, and a refusal is told', async () => {
  for (const change of [{ live: { locks: { 20: { name: 'Paul' } } } }, { form: { id: 20 } }]) {
    const page = await createPage()
    Object.assign(page.state, change)
    await page.actions.drop(ROW, 2)
    assert.deepEqual(page.sent, [])
    assert.deepEqual(page.notices, [['error', 'error_item_currently_being_updated']])
  }
  const refused = await createPage({ answers: { move_item: new Error('No') } })
  await refused.actions.drop(ROW, 2)
  assert.deepEqual(refused.reports, ['No'])
  assert.deepEqual(refused.dropped, [])
  await refused.actions.drop(ROW, 2)
  assert.equal(refused.asked('move_item').length, 2)
})

test('an entry is added to the history with the date format of the instance', async () => {
  const page = await createPage()
  page.actions.open('history')
  await page.actions.addHistory()
  assert.deepEqual(page.sent, [])
  Object.assign(page.state.dialog, { entry: ' Call: "done" ', when: '2026-12-23T10:00' })
  await page.actions.addHistory()
  assert.deepEqual(page.asked('history_entry_add')[0].data, { item_id: 10, label: 'Call: "done"', date: '23/12/2026', time: '10:00' })
  assert.deepEqual(page.histories, [10])
  assert.equal(page.state.dialog, null)
})

test('a deleted passkey leaves the item, which is read again', async () => {
  const page = await createPage()
  page.actions.openPasskey({ id: 6, site: 'bank.test' })
  assert.deepEqual([page.state.dialog.type, page.state.dialog.item.passkey.site], ['passkey', 'bank.test'])
  await page.actions.removePasskey()
  assert.deepEqual(page.asked('delete_webauthn_credential')[0].data, { credential_id: 6 })
  assert.deepEqual([page.state.dialog, page.reloads, page.notices], [null, 1, [['success', 'vault_deleted']]])

  const refused = await createPage({ answers: { delete_webauthn_credential: new Error('busy') } })
  refused.actions.openPasskey({ id: 6, site: 'bank.test' })
  await refused.actions.removePasskey()
  assert.deepEqual([refused.state.dialog.problem, refused.reloads], ['busy', 0])
})

test('the e-mails about an item are turned on, then off', async () => {
  const page = await createPage({ item: { followed: false } })
  await page.actions.follow()
  assert.equal(page.state.item.followed, true)
  await page.actions.follow()
  assert.equal(page.state.item.followed, false)
  assert.deepEqual(page.asked('save_notification_status').map(request => request.data.notification_status), [1, 0])
  assert.deepEqual(page.notices.map(notice => notice[1]), ['vault_followed', 'vault_unfollowed'])

  const refused = await createPage({ item: { followed: false }, answers: { save_notification_status: new Error('No') } })
  await refused.actions.follow()
  assert.deepEqual([refused.state.item.followed, refused.reports], [false, ['No']])
})

test('an image is shown with a type of image only, and a refusal closes the window', async () => {
  const page = await createPage()
  await page.actions.seeImage({ id: 3, name: 'a.gif' })
  assert.deepEqual(page.state.preview, { id: 3, name: 'a.gif', source: 'data:image/gif;base64,QUJD' })
  page.actions.closeImage()
  assert.equal(page.state.preview, null)

  const odd = await createPage({ answers: { image_preview_preparation: { error: false, file_type: 'text/html;x', file_content: 'QUJD' } } })
  await odd.actions.seeImage({ id: 3, name: 'a.gif' })
  assert.equal(odd.state.preview.source, 'data:image/png;base64,QUJD')

  const refused = await createPage({ answers: { image_preview_preparation: new Error('No') } })
  await refused.actions.seeImage({ id: 3, name: 'a.gif' })
  assert.deepEqual([refused.state.preview, refused.reports], [null, ['No']])
})
