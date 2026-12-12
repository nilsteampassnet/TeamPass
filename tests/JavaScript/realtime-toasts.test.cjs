/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/teampass-websocket-init.js'), 'utf8')

function initialize(lang = {}) {
  const handlers = new Map()
  const toasts = []
  const refreshed = []
  const taskEvents = []
  let viewedItem
  const client = {
    onOpen() { return this },
    onClose() { return this },
    onReconnecting() { return this },
    onError() { return this },
    on(event, handler) { handlers.set(event, handler) },
    connect: async () => {},
    isConnectedNow: () => true,
    subscribeToFolder: async () => {}
  }
  const document = {
    readyState: 'complete',
    createElement(tag) {
      assert.equal(tag, 'template')
      let value = ''
      return {
        set innerHTML(markup) {
          const entity = markup.match(/^<span data-entity="(&[\w#]+;)"><\/span>$/)?.[1]
          assert.ok(entity)
          value = ({ '&amp;': '&', '&mdash;': '—', '&#039;': "'", '&quot;': '"', '&lt;': '<', '&gt;': '>' })[entity] ?? entity
        },
        content: { firstElementChild: { getAttribute: () => value } }
      }
    }
  }
  const escape = value => String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
  function jQuery(selector) {
    if (selector === '<span>') return { text: value => ({ html: () => escape(value) }) }
    if (selector === '.form-item') return { hasClass: () => false }
    return { length: 0, on() {}, trigger(event, [payload] = []) {
      if (event === 'teampass:task:completed') taskEvents.push(payload)
    } }
  }
  const window = {
    location: { protocol: 'https:', host: 'dev.invalid' },
    addEventListener() {},
    TeamPassWebSocketEnabled: true,
    TeamPassWebSocketToken: 'test-token',
    TeamPassWsLang: {
      new_item: 'Nouvel élément', item_created_by: 'créé par',
      folder_updated: 'Dossier modifié', folder_has_been_updated: 'a été modifié',
      item_encryption: 'Chiffrement d’élément',
      item_encryption_completed: 'Clés générées', item_encryption_failed: 'Échec du chiffrement',
      ...lang
    },
    refreshItemDetails: id => refreshed.push(id)
  }
  const toastr = Object.fromEntries(['success', 'info', 'warning', 'error'].map(type => [
    type, (message, title) => toasts.push({ type, message, title })
  ]))
  toastr.remove = () => {}
  vm.runInNewContext(source, {
    URL, document, window, jQuery, toastr, debugJavascript: false,
    TeamPassWebSocket: function() { return client },
    store: { get: () => viewedItem }
  })
  window.tpWsSubscribeToFolder(7)
  return { handlers, toasts, refreshed, taskEvents, view: id => { viewedItem = { id } } }
}

test('item and folder toasts decode storage entities once and render labels as text', () => {
  const { handlers, toasts } = initialize()
  const label = 'R&amp;D &mdash; O&#039;Brien &quot;équipe&quot; &lt;QA&gt; &amp;mdash; &notit;'
  handlers.get('item_created')({ label, item_id: 1, folder_id: 7, created_by: 'A & B' })
  handlers.get('item_updated')({ label, item_id: 1, folder_id: 7, updated_by: 'A & B' })
  handlers.get('folder_updated')({ title: label })

  assert.deepEqual(toasts, [
    { type: 'success', title: 'Nouvel élément', message: `"R&amp;D — O'Brien "équipe" &lt;QA&gt; &amp;mdash; &amp;notit;" créé par A &amp; B` },
    { type: 'info', title: 'Dossier modifié', message: `"R&amp;D — O'Brien "équipe" &lt;QA&gt; &amp;mdash; &amp;notit;" a été modifié` }
  ])
})

test('item encryption localizes both results and refreshes only the viewed item on success', () => {
  const { handlers, toasts, refreshed, taskEvents, view } = initialize()
  const complete = handlers.get('task_completed')
  const success = { task_type: 'Item encryption', status: 'completed', item_id: 25, message: 'Legacy message' }
  const failure = { ...success, status: 'failed' }
  const other = { task_type: 'Other', status: 'completed', item_id: 25, message: 'Other completed' }

  complete(success)
  view('25')
  complete(failure)
  complete(other)
  complete(success)

  assert.deepEqual(toasts, [
    { type: 'success', title: 'Chiffrement d’élément', message: 'Clés générées' },
    { type: 'error', title: 'Chiffrement d’élément', message: 'Échec du chiffrement' },
    { type: 'success', title: 'Other', message: 'Other completed' },
    { type: 'success', title: 'Chiffrement d’élément', message: 'Clés générées' }
  ])
  assert.deepEqual(refreshed, [25])
  assert.deepEqual(taskEvents, [success, failure, other, success])
})

test('edit conflict warning names the author, even when a translation lost the token', () => {
  for (const [template, expected] of [
    ['Modifié par {USER}.', 'Modifié par A &amp; B.'],
    ['Modifié ailleurs.', 'Modifié ailleurs. (A &amp; B)']
  ]) {
    const { handlers, toasts, view } = initialize({ conflict_warning: 'Conflit', item_modified_while_editing: template })
    view('3')
    handlers.get('item_updated')({ label: 'L', item_id: 3, folder_id: 7, updated_by: 'A & B' })
    assert.deepEqual(toasts.at(-1), { type: 'warning', title: 'Conflit', message: expected })
  }
})
