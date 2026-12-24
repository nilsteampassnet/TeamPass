// Data and decisions of the knowledge base page: list, reading, comments, editor and its lock.
// Nothing here touches the DOM: the browser is reached through `env`, so the tests run in Node.

import { createClient, sessionLeft } from '../shared/client.js'
import { createLive } from './live.js'

const KB = 'sources/kb.queries.php'
const RENEW_LEASE = 10000
const EXCERPT = 250
const MAX_LABEL = 200
const MAX_CATEGORY = 50
const MAX_COMMENT = 3000
const MAX_CONTENT = 4 * 1024 * 1024

export const LIMITS = { label: MAX_LABEL, category: MAX_CATEGORY, comment: MAX_COMMENT }
export const SORTS = ['label', 'recent']

const compare = (a, b) => a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true })
const ORDERS = {
  label: (a, b) => compare(a.label, b.label),
  recent: (a, b) => b.date - a.date || compare(a.label, b.label)
}
// "procedure" finds "Procédure"
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

/**
 * @param {Array<object>} entries Articles
 * @returns {Array<{id: number, label: string, count: number}>} Categories in use, the articles without one at the end
 */
export function categoriesOf (entries) {
  const categories = new Map()
  for (const { categoryId: id, category: label } of entries) {
    const category = categories.get(id) ?? { id, label, count: 0 }
    category.count++
    categories.set(id, category)
  }
  return [...categories.values()].sort((a, b) => (a.id === 0) - (b.id === 0) || compare(a.label, b.label))
}

/**
 * @param {Array<object>} entries Articles
 * @param {{term: string, category: number|null, sort: string}} choice Every word must be found; null for all the categories
 * @returns {Array<object>} The matching ones, in order
 */
export function arrange (entries, { term, category, sort }) {
  const words = fold(term).split(/\s+/).filter(Boolean)
  return entries
    .filter(entry => (category === null || entry.categoryId === category) && words.every(word => entry.search.includes(word)))
    .sort(ORDERS[sort])
}

/**
 * @param {object|null} form Editor
 * @returns {boolean} Whether closing it would lose something
 */
export const isDirty = form => form !== null && !form.loading &&
  (form.textChanged || form.uploads.length > 0 || JSON.stringify(form.values) !== form.saved)

/**
 * @param {object} config Data written by app/core/kb_v2.php
 * @returns {object} State of the page, to make reactive
 */
export function createKbState (config) {
  return {
    term: '',
    sort: SORTS[0],
    category: null,
    loaded: false,
    problem: '',
    entries: [],
    articleLoading: false,
    // The page was opened on an article, still being read
    opening: false,
    article: null,
    comment: '',
    commenting: false,
    form: null,
    // What is about to be deleted: { type: 'article' | 'comment' | 'file', id, busy }
    dialog: null,
    live: { locks: {}, viewers: {}, lost: false, failed: false },
    // Article whose editor was refused because someone else is writing it
    refusedId: 0,
    sessionLeft: sessionLeft(config)
  }
}

/**
 * @param {object} state Reactive state, from createKbState()
 * @param {object} config Data written by app/core/kb_v2.php
 * @param {object} env Access to the browser and to the server
 * @returns {object} Actions of the page
 */
export function createKbFlow (state, config, env) {
  const { texts, sessionKey } = config
  const client = createClient(state, config, env, KB)
  const { ask, read, refuse, request, report, isOver } = client
  const decode = env.decodeEntities
  let listTurn = 0
  let articleTurn = 0
  let renewAt = 0

  const readEntry = raw => {
    const label = decode(raw.label)
    // Same rule as the categories of the classic page
    const categoryId = String(raw.category ?? '').trim() === '' ? 0 : Number(raw.category_id)
    const category = categoryId === 0 ? '' : decode(raw.category)
    return {
      id: Number(raw.id),
      label,
      // As stored: sent back untouched when the user changes nothing
      rawLabel: raw.label,
      rawCategory: raw.category,
      rawContent: raw.description,
      categoryId,
      category,
      html: raw.description_html,
      author: raw.author,
      created: raw.created_at_label,
      updated: raw.updated_at_label,
      createdDay: raw.created_date_label,
      updatedDay: raw.updated_date_label,
      date: Number(raw.updated_at ?? raw.created_at) || 0,
      newUntil: Number(raw.new_badge_expires_at) || 0,
      everyone: Number(raw.anyone_can_modify) === 1,
      comments: Number(raw.allow_comments) === 1,
      itemsCount: Number(raw.items_count),
      commentsCount: Number(raw.comments_count),
      items: raw.associated_items.map(item => ({ id: Number(item.id), label: decode(item.label), folder: Number(item.tree_id) })),
      files: raw.attachments.map(file => ({ id: String(file.id), name: file.name, size: Number(file.size) })),
      thread: raw.comments.map(comment => ({
        id: Number(comment.id),
        author: comment.author,
        date: comment.created_at_label,
        html: comment.content_html,
        canDelete: comment.can_delete === true
      })),
      canComment: raw.can_comment === true,
      canEdit: raw.can_edit === true,
      canDelete: raw.can_delete === true
    }
  }

  const readListed = raw => {
    const entry = readEntry(raw)
    // The excerpt of the server sticks the last word of a paragraph to the next one
    const text = decode(entry.html.replace(/<\/?(?:a|b|strong|em|i|u|s|code)\b[^>]*>/g, '').replace(/<[^>]*>/g, ' ')).replace(/\s+/g, ' ').trim()
    return { ...entry, html: '', rawContent: '', excerpt: text.slice(0, EXCERPT), search: fold([entry.label, entry.category, entry.author, text].join(' ')) }
  }

  // ---------------------------------------------------------------- list

  const load = async () => {
    const turn = ++listTurn
    state.problem = ''
    try {
      const { entries } = await ask('list_kbs', {})
      if (turn !== listTurn) return
      state.entries = entries.map(readListed)
      if (!state.entries.some(entry => entry.categoryId === state.category)) {
        state.category = null
      }
      state.loaded = true
    } catch (error) {
      if (turn !== listTurn || isOver(error)) return
      if (state.loaded) {
        report(error)
      } else {
        state.problem = error.message
      }
    }
  }

  // ---------------------------------------------------------------- article

  const show = (raw, push = null) => {
    const entry = readEntry(raw)
    if (state.article?.id !== entry.id) {
      state.comment = ''
    }
    state.article = entry
    if (push !== null) {
      env.setAddress(entry.id, push)
    }
  }

  const hide = () => {
    articleTurn++
    state.article = null
    state.articleLoading = false
    state.comment = ''
  }

  // push: null when the address is already the one of the article
  const open = async (id, push = true) => {
    const turn = ++articleTurn
    state.articleLoading = true
    try {
      // The reading is written in the log by the server
      const { entry } = await ask('get_kb', { id, log_view: 1 })
      if (turn !== articleTurn) return
      show(entry, push)
    } catch (error) {
      if (turn !== articleTurn) return
      report(error)
      if (push === null) {
        hide()
        env.setAddress(0, false)
      }
    }
    state.articleLoading = false
  }

  // After an event: no new line in the log
  const refreshArticle = async () => {
    const { article } = state
    if (article === null) return
    const turn = ++articleTurn
    try {
      const { entry } = await ask('get_kb', { id: article.id, log_view: 0 })
      if (turn === articleTurn && state.form === null) {
        show(entry)
      }
    } catch (error) {
      // Refused by the server, not a failure of the network: the article is gone
      if (turn === articleTurn && error.answer !== undefined && state.form === null) {
        hide()
        env.setAddress(0, false)
        env.notify('warning', error.message)
      }
    }
  }

  const backToList = () => {
    hide()
    env.setAddress(0, true)
  }

  // ---------------------------------------------------------------- comments

  const addComment = async () => {
    const { article } = state
    const comment = state.comment.trim()
    if (state.commenting) return
    if (comment === '' || comment.length > MAX_COMMENT) {
      env.notify('error', comment === '' ? texts.kb_comment_required : texts.kb_comment_too_long)
      return
    }
    state.commenting = true
    try {
      const { entry } = await ask('add_comment', { kb_id: article.id, comment })
      if (state.article?.id === article.id) {
        articleTurn++
        state.comment = ''
        show(entry)
      }
      env.notify('success', texts.kb_comment_added)
      load()
    } catch (error) {
      report(error)
    }
    state.commenting = false
  }

  // ---------------------------------------------------------------- editor

  const isOpen = form => state.form === form
  const leaseRequest = (form, action) => ({ kb_id: form.id, action, edition_lease_id: form.leaseId })

  const release = form => {
    if (form.leaseId > 0) {
      const lease = leaseRequest(form, 'release_lock')
      form.leaseId = 0
      // The lock ends by itself after a while
      ask('handle_kb_edition_lock', lease).catch(() => {})
    }
  }

  const loseLock = form => {
    form.leaseId = 0
    form.lockLost = true
    form.problem = texts.edition_lock_lost
  }

  const isLocked = answer => {
    const seconds = Number(answer.edition_locked_delay) || 0
    env.notify('error', texts.kb_currently_being_updated, seconds > 0 ? `${texts.remaining_lock_time} : ${seconds} ${texts.seconds}` : '')
  }

  const fill = (form, entry) => {
    Object.assign(form, {
      id: entry.id,
      rawLabel: entry.rawLabel,
      rawCategory: entry.rawCategory,
      rawContent: entry.rawContent,
      html: entry.html,
      files: entry.files,
      textChanged: false,
      values: {
        label: entry.label,
        category: entry.category,
        everyone: entry.everyone,
        comments: entry.comments,
        items: entry.items.map(({ id, label }) => ({ id, label }))
      }
    })
    form.original = { label: entry.label, category: entry.category }
    form.saved = JSON.stringify(form.values)
  }

  const openForm = (id, loading) => {
    state.form = {
      id,
      isNew: id === 0,
      loading,
      saving: false,
      problem: '',
      lockLost: false,
      leaseId: 0,
      version: null,
      html: '',
      rawContent: '',
      textChanged: false,
      files: [],
      // Files to send once the article is saved: { name, size, file, sending, failed }
      uploads: [],
      categories: [],
      original: { label: '', category: '' },
      errors: {},
      values: { label: '', category: '', everyone: false, comments: false, items: [] },
      saved: ''
    }
    state.form.saved = JSON.stringify(state.form.values)
    return state.form
  }

  // Categories without any article are not in the list
  const loadCategories = async form => {
    try {
      const { categories } = await ask('search_categories', { term: '' })
      form.categories = categories.map(decode)
    } catch (error) {
      // The user can still type one
    }
  }

  const create = () => {
    const form = openForm(0, false)
    if (state.category > 0) {
      form.values.category = state.entries.find(entry => entry.categoryId === state.category).category
      form.saved = JSON.stringify(form.values)
    }
    loadCategories(form)
  }

  const edit = async id => {
    articleTurn++
    state.articleLoading = false
    const form = openForm(id, true)
    try {
      const answer = await ask('get_kb', { id, log_view: 0, lock_for_edit: 1, edition_lease_id: 0 })
      form.leaseId = Number(answer.entry?.edition_lease_id) || 0
      renewAt = env.now() + RENEW_LEASE
      if (!isOpen(form)) {
        release(form)
        return
      }
      if (answer.edition_locked === true) {
        state.form = null
        state.refusedId = id
        isLocked(answer)
        return
      }
      form.version = answer.entry.edition_version
      fill(form, readEntry(answer.entry))
      form.loading = false
      loadCategories(form)
    } catch (error) {
      if (isOpen(form)) {
        state.form = null
        report(error)
      }
    }
  }

  const close = () => {
    release(state.form)
    state.form = null
  }

  /** @returns {Promise<boolean>} Whether the editor is closed: the user may prefer to stay */
  const leave = async () => {
    const { form } = state
    if (form === null) {
      return true
    }
    if (form.saving || (isDirty(form) && !await env.confirmLeave())) {
      return false
    }
    if (isOpen(form)) {
      close()
    }
    return true
  }

  const extensionOf = name => name.includes('.') ? name.split('.').pop().toLowerCase() : ''

  const addFiles = files => {
    const { fileTypes, emptyFiles } = config.settings
    for (const file of files) {
      const failed = fileTypes !== null && !fileTypes.includes(extensionOf(file.name))
        ? texts.vault_file_type
        : file.size === 0 && !emptyFiles ? texts.vault_file_empty : ''
      if (failed) {
        env.notify('error', file.name, failed)
      } else {
        state.form.uploads.push({ name: file.name, size: file.size, file: env.raw(file), sending: false, failed: '' })
      }
    }
  }

  const removeUpload = upload => {
    state.form.uploads = state.form.uploads.filter(other => other !== upload)
  }

  const searchItems = async term => {
    try {
      const { results } = await ask('search_items', { term })
      return results.map(item => ({ id: Number(item.id), label: decode(item.text) }))
    } catch (error) {
      report(error)
      return []
    }
  }

  const check = (form, content) => {
    const { label, category } = form.values
    const required = texts.all_fields_are_required
    form.errors = {
      ...(label.trim() === '' && { label: required }),
      ...(category.trim() === '' && { category: required }),
      ...(content === '' && { content: required })
    }
    if (new TextEncoder().encode(content).length > MAX_CONTENT) {
      form.errors.content = `${texts.description} ${texts.exceeds_maximum_length_of} 4 MB`
    }
    return Object.keys(form.errors).length === 0
  }

  // An article or a category known under this name is sent as it is stored
  const storedCategory = form => {
    const category = form.values.category.trim()
    if (category === form.original.category) {
      return form.rawCategory
    }
    return state.entries.find(entry => entry.category === category)?.rawCategory ?? env.cleanText(category)
  }

  // One by one: a refused file does not stop the others
  const sendFiles = async form => {
    for (const upload of [...form.uploads]) {
      upload.sending = true
      upload.failed = ''
      try {
        const answer = await request(() => env.postFile(KB, {
          type: 'upload_attachment', kb_id: form.id, edition_lease_id: form.leaseId, key: sessionKey
        }, 'attachments[]', upload.file))
        const { entry } = refuse(read(answer, text => env.codec.decode(text, sessionKey)))
        form.files = readEntry(entry).files
        form.uploads = form.uploads.filter(other => other !== upload)
        form.last = entry
      } catch (error) {
        if (isOver(error)) throw error
        upload.failed = error.message
        upload.sending = false
      }
    }
    return form.uploads.length === 0
  }

  const finish = (form, entry) => {
    const created = state.article?.id !== form.id
    release(form)
    state.form = null
    show(entry, created)
    load()
  }

  const save = async () => {
    const { form } = state
    if (form.loading || form.saving) return
    if (form.lockLost) {
      env.notify('error', texts.edition_lock_lost)
      return
    }
    if (!form.isNew && !isDirty(form)) {
      close()
      return
    }
    const content = form.textChanged ? env.readContent() : form.rawContent
    if (!check(form, content)) return
    form.problem = ''
    form.saving = true
    try {
      const { entry } = await ask('save_kb', {
        id: form.id,
        edition_version: form.version,
        edition_lease_id: form.leaseId,
        label: form.values.label === form.original.label ? form.rawLabel : env.cleanText(form.values.label.trim()),
        category: storedCategory(form),
        description: content,
        anyone_can_modify: form.values.everyone ? 1 : 0,
        allow_comments: form.values.comments ? 1 : 0,
        associated_items: form.values.items.map(item => item.id),
        keep_lock_after_save: form.uploads.length > 0 ? 1 : 0
      })
      if (form.uploads.length === 0) {
        // The server has released the lock
        form.id = Number(entry.id)
        form.leaseId = 0
        finish(form, entry)
        env.notify('success', texts.kb_saved)
        return
      }
      form.isNew = false
      form.version = entry.edition_version
      form.leaseId = Number(entry.edition_lease_id) || 0
      form.last = entry
      // The text stays in the editor: only what is compared with it changes
      const { html } = form
      fill(form, readEntry(entry))
      form.html = html
      if (await sendFiles(form)) {
        finish(form, form.last)
        env.notify('success', texts.kb_saved)
      } else {
        form.problem = texts.kb_files_failed
        load()
      }
    } catch (error) {
      if (isOver(error)) return
      if (error.answer?.edition_lock_lost === true) {
        loseLock(form)
      } else {
        form.problem = error.message
      }
    } finally {
      form.saving = false
    }
  }

  // ---------------------------------------------------------------- deletions

  const askDeletion = (type, id) => { state.dialog = { type, id, busy: false } }

  const closeDialog = () => {
    if (!state.dialog?.busy) {
      state.dialog = null
    }
  }

  const deletions = {
    article: async id => {
      await ask('delete_kb', { id })
      hide()
      env.setAddress(0, true)
      env.notify('success', texts.kb_deleted)
      await load()
    },
    comment: async id => {
      const { article } = state
      const { entry } = await ask('delete_comment', { comment_id: id, kb_id: article.id })
      if (state.article?.id === article.id) {
        articleTurn++
        show(entry)
      }
      env.notify('success', texts.kb_comment_deleted)
      load()
    },
    file: async id => {
      const { form } = state
      const { entry } = await ask('delete_attachment', { attachment_id: id, kb_id: form.id, edition_lease_id: form.leaseId })
      form.files = readEntry(entry).files
      // Shown again if the editor is closed without saving
      if (state.article?.id === form.id) {
        state.article.files = form.files
      }
      env.notify('success', texts.kb_attachment_deleted)
    }
  }

  const confirmDeletion = async () => {
    const { dialog } = state
    if (dialog.busy) return
    dialog.busy = true
    try {
      await deletions[dialog.type](dialog.id)
    } catch (error) {
      if (error.answer?.edition_locked === true && dialog.type === 'article') {
        state.refusedId = dialog.id
        isLocked(error.answer)
      } else {
        report(error)
      }
    }
    state.dialog = null
  }

  // ---------------------------------------------------------------- page

  // Whatever replaces the editor asks first
  const leavingForm = action => async (...values) => {
    if (await leave()) {
      await action(...values)
    }
  }

  const live = createLive(state, config, env, { load, refreshArticle, syncSession: client.syncSession })

  const tick = () => {
    if (client.tick().over) return
    const { form } = state
    if (form !== null && form.leaseId > 0 && !form.saving && env.now() >= renewAt) {
      renewAt = env.now() + RENEW_LEASE
      ask('handle_kb_edition_lock', leaseRequest(form, 'renew_lock')).catch(error => {
        if (isOpen(form) && error.answer?.edition_lock_lost === true) {
          loseLock(form)
        }
      })
    }
    live.tick()
  }

  // Back and Forward buttons, and the address the page was opened with
  const restore = async id => {
    if (!await leave()) {
      env.setAddress(state.article?.id ?? 0, true)
      return
    }
    if (id > 0 && id !== state.article?.id) {
      await open(id, null)
    } else if (id === 0) {
      hide()
    }
  }

  const start = async id => {
    live.start()
    state.opening = id > 0
    await Promise.all([load(), id > 0 ? open(id, null).finally(() => { state.opening = false }) : null])
  }

  // The page is being left: only a request that outlives it can free the article
  const abandon = () => {
    const { form } = state
    if (form !== null && form.leaseId > 0) {
      env.sendLast('handle_kb_edition_lock', leaseRequest(form, 'release_lock'))
      loseLock(form)
    }
  }

  return {
    start,
    restore,
    load,
    open: leavingForm(open),
    backToList: leavingForm(backToList),
    create: leavingForm(create),
    edit: leavingForm(edit),
    leave,
    save,
    addFiles,
    removeUpload,
    searchItems,
    addComment,
    askDeletion,
    closeDialog,
    confirmDeletion,
    abandon,
    extendSession: client.extendSession,
    tick,
    tickLive: live.tick
  }
}
