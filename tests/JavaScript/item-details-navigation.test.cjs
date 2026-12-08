/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const page = fs.readFileSync(path.join(__dirname, '../../app/pages/items.js.php'), 'utf8')
const source = page.slice(page.indexOf('    const itemDetailsServerError ='), page.indexOf('    function renderItemAttachmentCards('))
  .replace(/<\?php echo json_encode\(\$lang->get\('server_answer_error'\)[\s\S]*?\?>/, "'Server error'")
  .replace(/<\?php echo \$session->get\('user-id'\); \?>/g, '42')
  .replace(/<\?php[\s\S]*?\?>/g, 'translated')

function harness() {
  const requests = []
  const errors = []
  const errorOptions = []
  let closed = 0
  let primaryAnswers = 0
  const $ = value => ({
    addClass() {},
    removeClass() {},
    summernote() {},
    data: key => value[key],
  })
  $.when = value => Promise.resolve(value)
  $.post = (url, data, respond) => {
    const request = {type: data.type, respond}
    requests.push(request)
    return {fail: reject => { request.reject = reject }}
  }
  const context = vm.createContext({
    $, debugJavascript: false,
    store: {
      get: key => key === 'teampassApplication' ? {selectedFolder: 8} : {},
      update() {},
    },
    prepareExchangedData(value, operation) {
      if (operation === 'encode') return value
      primaryAnswers += Number(value?.kind === 'details')
      return value
    },
    toastr: {
      remove() {},
      error(message, title, options) {
        errors.push(message)
        errorOptions.push(options)
      },
    },
    savePreviousView() {},
    clearPendingItemDetailsFallback() {},
    refreshItemFormUnsavedBadge() {},
    resetItemOtpForm: (itemId, loading) => (context.itemDetailsState = {itemId, loading}),
    closeItemDetailsCard() { closed++; context.itemDetailsState = null },
    itemDetailsState: null,
  })
  vm.runInContext(source, context)
  const flush = () => new Promise(resolve => setImmediate(resolve))
  return {
    open: id => context.Details(id, 'show', true),
    close: context.closeItemDetailsCard,
    state: () => context.itemDetailsState,
    closed: () => closed,
    answers: () => primaryAnswers,
    allow: async request => { request.respond({error: false, access: true, edit: false, delete: false}); await flush() },
    flush, requests, errors, errorOptions,
  }
}

test('closing while checking access prevents the details request', async () => {
  const ui = harness()
  ui.open(10)
  assert.equal(ui.requests[0].type, 'check_current_access_rights')
  ui.close()
  await ui.allow(ui.requests[0])
  assert.equal(ui.requests.length, 1)
  assert.equal(ui.state(), null)
})

test('reopening the same item discards the original response and failure', async () => {
  const ui = harness()
  ui.open(10)
  await ui.allow(ui.requests[0])
  assert.equal(ui.requests[1].type, 'show_details_item')
  ui.close()
  ui.open(10)
  await ui.allow(ui.requests[2])
  assert.equal(ui.requests[3].type, 'show_details_item')
  ui.requests[1].respond({kind: 'details'})
  ui.requests[1].reject()
  assert.equal(ui.answers(), 0)
  assert.equal(ui.state().itemId, 10)
  assert.equal(ui.state().loading, true)
  assert.deepEqual(ui.errors, [])
})

test('a current transport failure returns to the list and allows another request', async () => {
  const ui = harness()
  for (const stage of ['check_current_access_rights', 'show_details_item']) {
    ui.open(10)
    if (stage === 'show_details_item') await ui.allow(ui.requests.at(-1))
    assert.equal(ui.requests.at(-1).type, stage)
    ui.requests.at(-1).reject()
    await ui.flush()
    assert.equal(ui.state(), null)
  }
  assert.equal(ui.closed(), 2)
  assert.deepEqual(ui.errors, ['Server error', 'Server error'])
  assert.ok(ui.errorOptions.every(options => options.preventDuplicates === false))
  ui.open(11)
  assert.equal(ui.state().itemId, 11)
})
