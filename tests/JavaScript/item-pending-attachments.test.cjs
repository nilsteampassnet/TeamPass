/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * ---
 * @file      item-pending-attachments.test.cjs
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const source = fs.readFileSync(path.join(__dirname, '../../app/pages/items.js.php'), 'utf8')
const start = source.indexOf('let attachmentUploadBatch = null;')
const end = source.indexOf('var uploader_attachments', start)
assert.ok(start !== -1 && end > start)
const code = source.slice(start, end)
  .replace(/<\?php echo \$session->get\('key'\); \?>/g, 'test-key')
  .replace(/<\?php echo json_encode\(\$lang->get\('([^']+)'\),.*?\); \?>/g, (_, key) => JSON.stringify(key))

function openForm(fileIds, post) {
  let cards = fileIds.map(id => ({ id }))
  const requests = []
  const notices = []
  const $ = (selector) => {
    if (selector === '#form-item-attachments') return { on() {} }
    if (typeof selector === 'object') return { data: () => selector.id }
    assert.equal(selector, '#form-item-attachments .is-pending')
    return {
      map: callback => ({ get: () => cards.map(card => callback.call(card)) }),
      filter: callback => ({
        remove() {
          cards = cards.filter(card => !callback.call(card))
        }
      })
    }
  }
  $.post = (url, request) => {
    requests.push({ url, ...request, data: JSON.parse(request.data) })
    return post()
  }
  const state = vm.createContext({
    $,
    toastr: { error: message => notices.push(message), info() {} },
    prepareExchangedData: value => value,
    decodeQueryReturn: value => value,
    htmlEncode: value => value,
    userUploadedFile: true,
    userDidAChange: true,
    refreshItemFormUnsavedBadge() {}
  })
  vm.runInContext(code + '\nitemAttachmentTargetId = 42;', state)
  return { state, requests, notices, fileIds: () => cards.map(card => card.id) }
}

test('A pending removal blocks save and keeps the remaining files and field changes', async () => {
  let finish
  const form = openForm([101, 102], () => new Promise(resolve => { finish = resolve }))
  const removal = form.state.discardItemFormAttachments([101])
  assert.equal(form.state.itemAttachmentOperationInProgress(), true)
  assert.deepEqual(form.requests[0].data, { item_id: 42, file_ids: [101] })
  assert.deepEqual(form.fileIds(), [101, 102])

  finish({ error: false })
  assert.equal(await removal, true)
  assert.equal(form.state.itemAttachmentOperationInProgress(), false)
  assert.deepEqual(form.fileIds(), [102])
  assert.equal(form.state.userUploadedFile, true)
  assert.equal(form.state.userDidAChange, true)
})

test('A failed removal leaves the file visible and can be retried', async () => {
  const form = openForm([101], () => {
    return form.requests.length === 1 ? Promise.reject(new Error('offline')) : Promise.resolve({ error: false })
  })
  assert.equal(await form.state.discardItemFormAttachments([101]), false)
  assert.deepEqual(form.fileIds(), [101])
  assert.deepEqual(form.notices, ['server_answer_error'])
  assert.equal(form.state.userUploadedFile, true)

  assert.equal(await form.state.discardItemFormAttachments([101]), true)
  assert.deepEqual(form.fileIds(), [])
  assert.equal(form.state.userUploadedFile, false)
  assert.equal(form.state.userDidAChange, true)
})

test('A confirmed file removal is an unsaved change and can be undone without a request', () => {
  const changesStart = source.indexOf('function itemFormHasUnsavedChanges()')
  const changesEnd = source.indexOf('/**', changesStart)
  const handlerStart = source.indexOf('// Keep confirmed-file removals in the editor until the item is saved.')
  const handlerEnd = source.indexOf('// Password line of a passkey item', handlerStart)
  assert.ok(changesStart >= 0 && changesEnd > changesStart && handlerStart >= 0 && handlerEnd > handlerStart)

  let click
  const marked = new Map()
  const state = vm.createContext({
    $(selector) {
      if (selector === '#form-item-attachments') {
        return { on(event, target, handler) { click = handler } }
      }
      return { data: () => selector.id, id: selector.id }
    },
    itemFormSaving: false,
    requestRunning: false,
    itemDetailsState: null,
    userDidAChange: false,
    userUploadedFile: false,
    renderItemAttachmentRemoval(button, removing) { marked.set(button.id, removing) },
    refreshItemFormAttachmentCount() {},
    refreshItemFormUnsavedBadge() {}
  })
  vm.runInContext(
    'const attachmentsMarkedForRemoval = new Set();\n'
    + source.slice(changesStart, changesEnd) + source.slice(handlerStart, handlerEnd),
    state
  )

  click.call({ id: 21 })
  assert.equal(state.itemFormHasUnsavedChanges(), true)
  assert.deepEqual(Array.from(vm.runInContext('attachmentsMarkedForRemoval', state)), [21])
  assert.equal(marked.get(21), true)

  state.itemFormSaving = true
  click.call({ id: 22 })
  assert.equal(marked.has(22), false)
  state.itemFormSaving = false
  click.call({ id: 22 })
  click.call({ id: 21 })
  assert.deepEqual(Array.from(vm.runInContext('attachmentsMarkedForRemoval', state)), [22])
  assert.equal(state.itemFormHasUnsavedChanges(), true)
  click.call({ id: 22 })
  assert.equal(state.itemFormHasUnsavedChanges(), false)
  assert.equal(marked.get(21), false)
  assert.equal(marked.get(22), false)
})
