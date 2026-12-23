// Actions on the opened item (delete, move, copy, share by e-mail, Secure Send) and on the selected
// items (move, delete). One dialog at a time, held in state.dialog; the ones about folders are in
// folders.js. Like flow.js, this file never touches the DOM.

import { formatDate } from './form.js'

const ITEMS = 'sources/items.queries.php'

/**
 * Folders an item or a folder can be put in, with their path.
 *
 * @param {Array<object>} roots Tree of folders
 * @param {number} keep Folder listed whatever its rights, 0 for none
 * @param {object} options
 * @param {function(object): boolean} options.accepts Whether a folder that can be written is listed
 * @param {number} options.without Folder left out with its subfolders, 0 for none
 * @returns {Array<{label: string, value: number}>}
 */
export function folderChoices (roots, keep = 0, { accepts = () => true, without = 0 } = {}) {
  const choices = []
  const add = (list, parents) => {
    for (const folder of list) {
      if (folder.id === without) {
        continue
      }
      const path = [...parents, folder.title]
      if ((!folder.blocked && !folder.readOnly && accepts(folder)) || folder.id === keep) {
        choices.push({ label: path.join(' › '), value: folder.id })
      }
      add(folder.children, path)
    }
  }
  add(roots, [])
  return choices
}

/**
 * How many of the selected items will have a password to renew once moved.
 *
 * @param {object} answer Answer of get_renewal_preview
 * @param {object} texts Texts of the page
 * @returns {{text: string, late: boolean}|null} null when there is none
 */
export function manyRenewalNotice (answer, texts) {
  const late = Object.values(answer.items ?? {}).filter(item => item.expired === true).length
  return late > 0 ? { text: texts.vault_many_overdue.replace('#count#', late), late: true } : null
}

/**
 * What the destination changes to the renewal of the password.
 *
 * @param {object} answer Answer of get_renewal_preview
 * @param {object} texts Texts of the page
 * @param {function(string): string} toText Removes the markup
 * @returns {{text: string, late: boolean}|null} null when no renewal applies
 */
export function renewalNotice (answer, texts, toText) {
  const item = Object.values(answer.items ?? {})[0]
  if (!item || item.source === 'none') {
    return null
  }
  if (item.source === 'lapr') {
    return { text: texts.renewal_notice_source_lapr, late: false }
  }
  return {
    text: [
      texts.renewal_notice_effective.replace('#days#', item.days),
      item.source === 'item' ? texts.renewal_notice_source_item : texts.renewal_notice_source_folder,
      item.due_date ? texts.renewal_notice_due.replace('#date#', toText(item.due_date)) : texts.renewal_notice_unknown,
      item.expired ? texts.renewal_notice_expired : ''
    ].filter(Boolean).join(' '),
    late: item.expired === true
  }
}

/**
 * @param {object} state Reactive state of the page
 * @param {object} config Data written by app/core/items_v2.php
 * @param {object} env Access to the browser and to the server
 * @param {object} page Functions of flow.js
 * @returns {object} Actions of the dialogs
 */
export function createItemActions (state, config, env, page) {
  const { texts, settings } = config
  let noticeRequest = 0
  let listRequest = 0
  let dropping = false

  const isOpen = dialog => state.dialog === dialog

  const open = type => {
    const { id, folder, label, hasOtp, files, passkeys, lapr } = state.item
    show(type, { id, folder, label, hasOtp, files, passkeys: passkeys.length, lapr })
  }

  // A secret typed here and sent by Secure Send, without any item
  const openNote = () => show('send', null, { title: '', login: '', secret: '', url: '', text: '', file: null })

  const show = (type, item, note = null) => {
    noticeRequest++
    state.dialog = {
      type,
      item,
      note,
      busy: false,
      problem: '',
      // move and copy
      target: type === 'copy' && page.folder(item.folder)?.readOnly === false ? item.folder : 0,
      label: type === 'copy' ? texts.vault_copy_name.replace('#name#', () => item.label) : '',
      notice: null,
      // entry added to the history
      entry: '',
      when: '',
      // share by e-mail
      email: '',
      // Secure Send
      days: settings.sendDays,
      views: 1,
      passphrase: '',
      publicAddress: false,
      includeOtp: false,
      sentFiles: [],
      recipient: '',
      link: null,
      sends: null,
      sendsProblem: '',
      revoking: 0
    }
    if (type === 'copy' && state.dialog.target > 0) {
      preview()
    }
    if (type === 'send') {
      loadSends()
    }
  }

  const openPasskey = passkey => {
    const { id, folder, label } = state.item
    show('passkey', { id, folder, label, passkey })
  }

  const openMany = type => {
    const items = state.rows.filter(row => state.selection?.includes(row.id))
      .map(({ id, folder, label }) => ({ id, folder, label }))
    if (items.length === 0) {
      return
    }
    noticeRequest++
    state.dialog = { type, items, busy: false, problem: '', target: 0, notice: null }
  }

  // An action under way has an answer to show
  const close = () => {
    if (state.dialog?.busy !== true) {
      state.dialog = null
    }
  }

  const perform = async work => {
    const dialog = state.dialog
    if (dialog === null || dialog.busy) {
      return
    }
    dialog.busy = true
    dialog.problem = ''
    try {
      await work(dialog)
    } catch (error) {
      if (!page.isOver(error)) {
        dialog.problem = error.message
        // The dialog went away with the Back button: say it all the same
        if (!isOpen(dialog)) {
          page.report(error)
        }
      }
    }
    dialog.busy = false
  }

  const finish = (dialog, message, kind = 'success') => {
    if (isOpen(dialog)) {
      state.dialog = null
    }
    env.notify(kind, message)
  }

  // ---------------------------------------------------------------- delete, move, copy

  const remove = () => perform(async dialog => {
    const { id, folder } = dialog.item
    await page.ask('delete_item', { item_id: id, item_key: '', folder_id: folder, access_level: '' })
    finish(dialog, texts.vault_deleted)
    await page.removed(id)
  })

  const readNotice = async ({ type, item, items, target }) => {
    try {
      const answer = await page.ask('get_renewal_preview', null, {
        folder_id: target,
        ...Object.fromEntries((items ?? [item]).map((one, index) => [`item_ids[${index}]`, one.id])),
        context: type === 'copy' ? 'copy' : ''
      })
      return items ? manyRenewalNotice(answer, texts) : renewalNotice(answer, texts, env.toText)
    } catch (error) {
      return page.isOver(error) ? null : { text: texts.renewal_notice_unavailable, late: false }
    }
  }

  async function preview () {
    const turn = ++noticeRequest
    const dialog = state.dialog
    dialog.notice = null
    const notice = await readNotice(dialog)
    if (turn === noticeRequest) {
      dialog.notice = notice
    }
  }

  const chooseTarget = folder => {
    state.dialog.target = folder
    state.dialog.problem = ''
    return preview()
  }

  const move = () => perform(async dialog => {
    const { id, folder } = dialog.item
    const { target } = dialog
    if (!(target > 0) || target === folder) {
      return
    }
    await page.ask('move_item', { item_id: id, folder_id: target })
    finish(dialog, texts.vault_moved)
    await (dialog.dropped ? page.dropped(id, target) : page.saved({ id, folder: target, moved: true, preparing: false }))
  })

  // ---------------------------------------------------------------- drag and drop

  const canDrag = row => settings.dragDrop && row.canMove && state.selection === null

  const canDrop = (row, id) => {
    const folder = page.folder(id)
    return folder !== undefined && !folder.blocked && !folder.readOnly && id !== row.folder
  }

  // Moved at once, unless the folder changes something the user must know first
  const drop = async (row, target) => {
    if (dropping || state.dialog !== null || !canDrag(row) || !canDrop(row, target)) {
      return
    }
    if (state.live.locks[row.id] || state.form?.id === row.id) {
      env.notify('error', texts.error_item_currently_being_updated)
      return
    }
    dropping = true
    const { id, folder, label } = row
    const item = { id, folder, label }
    try {
      const notice = await readNotice({ type: 'move', item, target })
      if (notice || (page.folder(folder)?.personal === true) !== (page.folder(target)?.personal === true)) {
        if (state.dialog === null) {
          show('move', item)
          Object.assign(state.dialog, { target, notice, dropped: true })
        }
      } else {
        await page.ask('move_item', { item_id: id, folder_id: target })
        env.notify('success', texts.vault_moved)
        await page.dropped(id, target)
      }
    } catch (error) {
      page.report(error)
    }
    dropping = false
  }

  const copy = () => perform(async dialog => {
    const { id, folder } = dialog.item
    const { target } = dialog
    const label = dialog.label.trim()
    if (!(target > 0) || label === '') {
      return
    }
    const answer = await page.ask('copy_item', { item_id: id, source_id: folder, dest_id: target, new_label: label })
    finish(dialog, texts.vault_item_copied)
    await page.saved({
      id: Number(answer.new_id), folder: target, moved: true, preparing: page.folder(target)?.personal !== true
    })
  })

  // The server does what it can, then answers with an error that counts the items left out
  const runMany = async (dialog, type, data, ids, message) => {
    let refusal = null
    try {
      await page.ask(type, { item_ids: ids.join(';'), ...data })
    } catch (error) {
      if (!error.answer) {
        throw error
      }
      refusal = error
    }
    if (refusal) {
      if (isOpen(dialog)) {
        state.dialog = null
      }
      page.report(refusal)
    } else {
      finish(dialog, message)
    }
    await page.itemsChanged(ids)
  }

  const removeMany = () => perform(dialog =>
    runMany(dialog, 'mass_delete_items', {}, dialog.items.map(item => item.id), texts.vault_deleted))

  const moveMany = () => perform(async dialog => {
    const { target } = dialog
    const ids = dialog.items.filter(item => item.folder !== target).map(item => item.id)
    if (target > 0 && ids.length > 0) {
      await runMany(dialog, 'mass_move_items', { folder_id: target }, ids, texts.vault_moved)
    }
  })

  // ---------------------------------------------------------------- passkey, e-mails, images

  const removePasskey = () => perform(async dialog => {
    const { id, passkey } = dialog.item
    await page.ask('delete_webauthn_credential', { credential_id: passkey.id })
    finish(dialog, texts.vault_deleted)
    // The password may have been replaced by this passkey
    if (state.item?.id === id) {
      await page.reloadItem()
    }
  })

  // An e-mail at each change made by someone else
  const follow = async () => {
    const { item } = state
    const followed = !item.followed
    try {
      await page.ask('save_notification_status', { item_id: item.id, notification_status: followed ? 1 : 0 })
      item.followed = followed
      env.notify('success', followed ? texts.vault_followed : texts.vault_unfollowed)
    } catch (error) {
      page.report(error)
    }
  }

  const seeImage = async ({ id, name }) => {
    state.preview = { id, name, source: '' }
    const { preview } = state
    try {
      const { file_type: type, file_content: content } = await page.ask('image_preview_preparation', null, { id })
      // The type comes from whoever sent the file
      preview.source = `data:${/^image\/[\w.+-]+$/.test(type) ? type : 'image/png'};base64,${content}`
    } catch (error) {
      if (state.preview === preview) {
        state.preview = null
        page.report(error)
      }
    }
  }

  const closeImage = () => { state.preview = null }

  // ---------------------------------------------------------------- history

  const addHistory = () => perform(async dialog => {
    const { id } = dialog.item
    const [date, time] = dialog.when.split('T')
    const label = dialog.entry.trim()
    if (label === '' || !time) {
      return
    }
    await page.ask('history_entry_add', { item_id: id, label, date: formatDate(date, settings.dateFormat), time })
    finish(dialog, texts.vault_saved)
    if (state.item?.id === id) {
      await page.loadHistory(id)
    }
  })

  // ---------------------------------------------------------------- share

  const copyLink = () => {
    const { id, folder } = state.item
    return page.copy(
      config.address.replace(/\/+$/, '') + '/index.php?' + new URLSearchParams({ page: 'items', group: folder, id }), texts.link
    )
  }

  const share = () => perform(async dialog => {
    const receipt = dialog.email.trim()
    if (receipt === '') {
      return
    }
    await page.ask('send_email', { id: dialog.item.id, receipt, cat: 'share_this_item' })
    finish(dialog, texts.vault_share_sent)
  })

  // ---------------------------------------------------------------- Secure Send

  const refusals = {
    email_not_allowed: texts.secure_send_email_not_allowed,
    passphrase_required: texts.secure_send_passphrase_required_error,
    empty_note: texts.secure_send_empty_note_error,
    notes_not_allowed: texts.error_not_allowed_to,
    invalid_attachment: texts.secure_send_invalid_attachment,
    attachment_too_large: texts.secure_send_attachment_too_large,
    attachments_not_allowed: texts.secure_send_attachments_not_allowed,
    invalid_public_url: texts.secure_send_invalid_public_url,
    cannot_decrypt: texts.secure_send_cannot_decrypt,
    totp_unusable: texts.secure_send_totp_unusable,
    invalid_payload: texts.secure_send_invalid_payload,
    not_allowed: texts.error_not_allowed_to,
    invalid_email: texts.secure_send_email_invalid,
    email_rate_limited: texts.secure_send_email_rate_limited,
    email_not_configured: texts.secure_send_email_not_configured,
    email_requires_https: texts.secure_send_email_requires_https
  }

  // These handlers answer in plain JSON, with a code instead of a message
  const askSend = async (type, data, file = null) => {
    const body = { type, key: config.sessionKey }
    if (data) {
      body.data = env.codec.encode(data, config.sessionKey)
    }
    let raw
    try {
      raw = await (file ? env.postFile(ITEMS, body, 'secure_send_file', file) : env.post(ITEMS, body))
    } catch (error) {
      if (file && error.status === 413) {
        throw new Error(refusals.attachment_too_large)
      }
      throw Object.assign(new Error(texts.server_answer_error), { lost: true })
    }
    const answer = page.read(raw, text => JSON.parse(text))
    if (answer?.error !== '') {
      throw new Error(refusals[answer?.error] ?? texts.server_answer_error)
    }
    return answer
  }

  async function loadSends () {
    const turn = ++listRequest
    const dialog = state.dialog
    try {
      const answer = await askSend('list_secure_sends')
      if (turn === listRequest) {
        dialog.sendsProblem = ''
        dialog.sends = answer.sends.map(send => ({
          id: Number(send.id),
          label: env.decodeEntities(send.label),
          locked: Number(send.has_passphrase) === 1,
          suspended: send.suspended === true,
          pending: send.download_pending === true,
          views: Number(send.remaining_views) || 0,
          expires: String(send.expires_label ?? ''),
          email: ({
            not_sent: texts.secure_send_email_not_sent,
            queued: texts.secure_send_email_queued,
            accepted: texts.secure_send_email_accepted,
            failed: texts.secure_send_email_failed,
            unknown: texts.secure_send_email_unknown
          })[send.email_status] ?? ''
        }))
      }
    } catch (error) {
      if (turn === listRequest && !page.isOver(error)) {
        dialog.sendsProblem = texts.secure_send_inventory_unavailable
      }
    }
  }

  const refuseFile = file => {
    if (file.size === 0) return refusals.invalid_attachment
    return file.size > settings.sendNoteFile ? refusals.attachment_too_large : ''
  }

  const attachFile = files => {
    const { dialog } = state
    dialog.problem = files.length > 1 ? texts.secure_send_single_attachment : refuseFile(files[0])
    if (dialog.problem === '') {
      dialog.note.file = files[0]
    }
  }

  const refuseSend = dialog => {
    const { note } = dialog
    if (note && !note.file && note.secret.trim() === '' && note.text.trim() === '') return refusals.empty_note
    if (settings.sendPassphrase && dialog.passphrase.trim() === '') return refusals.passphrase_required
    if (new TextEncoder().encode(dialog.passphrase).length > 1024) return refusals.invalid_payload
    if (dialog.sentFiles.length > settings.sendMaxFiles) {
      return texts.secure_send_attachment_count_limit.replace('#COUNT#', settings.sendMaxFiles)
    }
    return ''
  }

  const send = () => perform(async dialog => {
    const problem = refuseSend(dialog)
    if (problem !== '') {
      throw new Error(problem)
    }
    const { note } = dialog
    const recipient = settings.sendEmail ? dialog.recipient.trim() : ''
    const data = {
      ...(note
        ? { send_type: 'note', payload: { title: note.title, secret: note.secret, note: note.text, login: note.login, url: note.url } }
        : { send_type: 'item', id: dialog.item.id }),
      passphrase: dialog.passphrase,
      days: Number(dialog.days) || settings.sendDays,
      views: Number(dialog.views) || 1,
      shared_globaly: dialog.publicAddress ? 1 : 0,
      include_totp: dialog.item?.hasOtp && dialog.includeOtp && !config.user.readOnly ? 1 : 0
    }
    if (recipient !== '') data.recipient_email = recipient
    if (dialog.sentFiles.length > 0) data.attachment_ids = [...dialog.sentFiles]
    let answer
    try {
      answer = await askSend('generate_OTV_url', data, note?.file)
    } catch (error) {
      if (error.lost && recipient !== '') {
        error.message = texts.secure_send_email_network_unknown
      }
      throw error
    }
    if (!isOpen(dialog)) {
      // Nobody saw this link: it must not stay open to whoever finds it
      if (recipient === '') {
        await askSend('revoke_secure_send', { id: Number(answer.otv_id) })
      }
      return
    }
    dialog.link = {
      url: String(answer.url),
      locked: Number(answer.has_passphrase) === 1,
      truncated: answer.description_truncated === true,
      mailed: answer.email_queued === true
    }
    await loadSends()
  })

  const anotherLink = () => Object.assign(state.dialog, { link: null, recipient: '' })

  const revoke = async id => {
    const dialog = state.dialog
    dialog.revoking = 0
    try {
      await askSend('revoke_secure_send', { id })
    } catch (error) {
      if (!page.isOver(error)) {
        env.notify('error', texts.secure_send_revoke_failed)
      }
    }
    if (isOpen(dialog)) {
      await loadSends()
    }
  }

  return {
    open, openNote, openPasskey, removePasskey, follow, seeImage, closeImage, attachFile, openMany, close, perform, finish, remove, chooseTarget, move, canDrag, canDrop, drop, copy, removeMany, moveMany, addHistory, copyLink, share, send, anotherLink, revoke
  }
}
