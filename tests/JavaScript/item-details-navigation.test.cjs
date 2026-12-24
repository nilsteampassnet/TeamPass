/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const page = fs.readFileSync(path.join(__dirname, '../../app/pages/items.js.php'), 'utf8').replace(/\r\n/g, '\n')
const detailsStart = page.indexOf('    const itemDetailsServerError =')
const source = page.slice(detailsStart, page.indexOf('    function renderItemAttachmentCards('))
  .replace(/<\?php echo json_encode\(\$lang->get\('server_answer_error'\)[\s\S]*?\?>/, "'Server error'")
  .replace(/<\?php echo json_encode\(\$lang->get\('error_not_allowed_to'\)[\s\S]*?\?>/, "'Delete denied'")
  .replace(/<\?php echo \$session->get\('user-id'\); \?>/g, '42')
  .replace(/<\?php[\s\S]*?\?>/g, 'translated')

function harness(deepLink = null) {
  const requests = []
  const errors = []
  const errorOptions = []
  const modals = []
  let closed = 0
  let primaryAnswers = 0
  let selectedFolder = 8
  const $ = value => ({
    addClass() {},
    removeClass() {},
    summernote() {},
    data: key => value[key],
  })
  $.when = value => Promise.resolve(value)
  $.post = (url, data, respond) => {
    const request = {type: data.type, data: data.data, respond}
    requests.push(request)
    return {fail: reject => { request.reject = reject }}
  }
  const context = vm.createContext({
    $, window: {}, debugJavascript: false,
    showItemOnPageLoad: deepLink?.itemId !== undefined,
    itemIdToShow: deepLink?.itemId,
    itemActionOnLoad: deepLink?.action,
    store: {
      get: key => key === 'teampassApplication' ? {selectedFolder}
        : {id: 10, folderId: 8, user_can_modify: 1},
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
    getPrivilegesOnItem: async () => ({}),
    editionLockItemId: 0,
    editionLeaseId: 0,
    startEditionLockHeartbeat() {},
    releaseOpenItemEditor() {},
    getItemPassword: async () => '',
    resetItemOtpForm: (itemId, loading) => (context.itemDetailsState = {itemId, loading}),
    closeItemDetailsCard() { closed++; context.itemDetailsState = null },
    itemDetailsState: null,
    itemIdToDelete: 11,
    selectedFolderId: 8,
    showItemDeleteModal: (...args) => modals.push(args),
  })
  if (deepLink === null) {
    vm.runInContext(source, context)
  } else {
    const start = page.lastIndexOf('\n    if (showItemOnPageLoad === true) {')
    const end = page.indexOf('\n    }', start)
    assert.ok(start >= 0 && end > start)
    const openFromUrl = page.slice(start, end + '\n    }'.length)
    // Keep the page's actual execution order, including any early access to its details state.
    vm.runInContext(start < detailsStart ? openFromUrl + '\n' + source : source + '\n' + openFromUrl, context)
  }
  const flush = () => new Promise(resolve => setImmediate(resolve))
  return {
    open: id => context.Details(id, 'show', true),
    changeFolder: id => { selectedFolder = id },
    refresh: current => context.Details(10, 'show', true, current),
    expire: () => { context.window.tpWsSessionExpired = true },
    checkDeleteFrom: entry => {
      const start = page.lastIndexOf('            $.when(', page.indexOf(entry))
      const end = page.indexOf('\n            });', start)
      assert.ok(start >= 0 && end > start)
      const handler = page.slice(start, end + '\n            });'.length)
        .replace(/<\?php echo \$session->get\('user-id'\); \?>/g, '42')
        .replace(/<\?php[\s\S]*?\?>/g, 'translated')
      return vm.runInContext(entry.includes('itemIdToDelete')
        ? '(function() {' + handler + '}).call({"item-tree-id": 8})'
        : handler, context)
    },
    close: context.closeItemDetailsCard,
    state: () => context.itemDetailsState,
    closed: () => closed,
    answers: () => primaryAnswers,
    allow: async (request, edit = false) => {
      request.respond({error: false, access: true, edit, delete: false})
      await flush()
    },
    flush, requests, errors, errorOptions, modals,
  }
}

for (const action of ['show', 'edit']) {
  test(`an item deep link checks access on startup in ${action} mode`, async () => {
    const ui = harness({itemId: '10', action})
    assert.equal(ui.requests.length, 1)
    assert.equal(ui.requests[0].type, 'check_current_access_rights')
    assert.deepEqual(JSON.parse(ui.requests[0].data), {
      itemId: 10, treeId: 8, userId: 42, action, ...(action === 'edit' ? {edition_lease_id: 0} : {})
    })
    await ui.allow(ui.requests[0], action === 'edit')
    assert.equal(ui.requests[1].type, 'show_details_item')
  })
}

test('a read-only user cannot open an item through an edit deep link', async () => {
  const ui = harness({itemId: '10', action: 'edit'})
  await ui.allow(ui.requests[0])
  assert.equal(ui.requests.length, 1)
  assert.equal(ui.state(), null)
  assert.equal(ui.errors.length, 1)
})

test('opening a folder without an item leaves the details closed', () => {
  const ui = harness({})
  assert.deepEqual(ui.requests, [])
  assert.equal(ui.state(), null)
})

test('a socket drop does not strand a pending card refresh, but expiry discards the response', async () => {
  for (const expired of [false, true]) {
    const ui = harness()
    let connected = true
    ui.refresh(() => connected)
    connected = false
    await ui.allow(ui.requests[0])
    assert.equal(ui.requests[1].type, 'show_details_item')
    if (expired) ui.expire()
    ui.requests[1].respond(null)
    assert.equal(ui.closed(), expired ? 0 : 1)
    assert.equal(ui.errors.length, expired ? 0 : 1)
  }
})

test('leaving the folder invalidates both stages of an automatic card reload', async () => {
  for (const stage of ['access', 'details']) {
    const ui = harness()
    ui.refresh(() => true)
    if (stage === 'details') await ui.allow(ui.requests[0])
    ui.changeFolder(9)
    if (stage === 'access') await ui.allow(ui.requests[0])
    else ui.requests[1].respond({kind: 'details'})
    assert.equal(ui.requests.length, stage === 'access' ? 1 : 2)
    assert.equal(ui.answers(), 0)
    assert.equal(ui.state(), null)
    assert.deepEqual(ui.errors, [])
  }
})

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

for (const [view, entry, itemId] of [
  ['card', "checkAccess(store.get('teampassItem').id, store.get('teampassItem').folderId", 10],
  ['list', 'checkAccess(itemIdToDelete,', 11],
]) {
  test(`deleting from the ${view} requires an explicit grant and surfaces access check failures`, async () => {
    const ui = harness()

    ui.checkDeleteFrom(entry)
    ui.requests.at(-1).reject()
    await ui.flush()

    ui.checkDeleteFrom(entry)
    ui.requests.at(-1).respond('invalid')
    await ui.flush()

    ui.checkDeleteFrom(entry)
    ui.requests.at(-1).respond({error: false, access: true, delete: false})
    await ui.flush()

    assert.deepEqual(ui.errors, ['Server error', 'Server error', 'Delete denied'])
    assert.deepEqual(ui.modals, [])

    ui.checkDeleteFrom(entry)
    ui.requests.at(-1).respond({error: false, access: true, delete: true})
    await ui.flush()
    assert.equal(ui.modals.length, 1)
    assert.equal(ui.modals[0][0], itemId)
  })
}

test('filling the restriction and announce lists never flags the item form as modified', () => {
  // These updates can run after the details finished loading: a plain change event would reach the unsaved changes handler.
  const updates = page.split('\n').filter(line => /^\s*\$\('#form-item-restrictedto[^']*'\)\.(val\(\w|empty\()/.test(line))
  assert.equal(updates.length, 3)
  for (const line of updates) {
    assert.match(line, /\.trigger\('change\.select2'\)/)
    assert.doesNotMatch(line, /\.change\(|\.trigger\('change'\)/)
  }
})
