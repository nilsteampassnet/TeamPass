/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const vm = require('node:vm')
const { test } = require('node:test')

const source = readFileSync(join(__dirname, '../../app/pages/kb.js.php'), 'utf8').replace(/\r\n/g, '\n')
function section(name) {
  const start = source.indexOf('    function ' + name + '(')
  const end = source.indexOf('\n    }', start)
  assert.ok(start >= 0 && end > start, 'Missing production function: ' + name)
  return source.slice(start, end + 6)
}

// The browser's text/HTML boundary is mocked; date selection, markup, list data and
// viewer transitions execute the production functions unchanged.
const escape = text => String(text ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;')
const decode = text => String(text).replace(/&(?:amp|lt|gt|quot|apos|#(?:x[\da-f]+|\d+));/gi, entity => {
  const named = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&apos;': "'" }
  return named[entity.toLowerCase()] ?? String.fromCodePoint(entity[2].toLowerCase() === 'x' ? parseInt(entity.slice(3), 16) : parseInt(entity.slice(2), 10))
})

function harness() {
  const nodes = new Map()
  const requests = []
  let editorContent = ''
  function $(selector) {
    if (selector === '<div>') {
      let text = ''
      return { text(value) { text = value; return this }, html() { return escape(text) } }
    }
    if (!nodes.has(selector)) {
      const state = { value: '', classes: new Set(), data: {}, properties: {}, children: [] }
      const adapter = {
        text(value) { state.value = value; return this }, html(value) { state.value = value; return this },
        val(value) { if (value === undefined) return state.value; state.value = value; return this },
        prop(key, value) { state.properties[key] = value; return this },
        is() { return state.properties.checked === true }, trigger() { return this },
        empty() { state.value = ''; return this },
        append(child) { state.children.push(child); return this },
        data(key, value) { if (value === undefined) return state.data[key]; state.data[key] = value; return this },
        addClass(name) { state.classes.add(name); return this }, removeClass(name) { state.classes.delete(name); return this },
        toggleClass(name, present) { if (present) state.classes.add(name); else state.classes.delete(name); return this }
      }
      nodes.set(selector, { state, adapter })
    }
    return nodes.get(selector).adapter
  }
  $.post = (url, payload) => { requests.push(payload); return { fail() {} } }
  const context = vm.createContext({ $, window: {},
    newBadges: { html: expiresAt => expiresAt ? '<span data-new-badge-expires-at="' + expiresAt + '"></span>' : '' },
    Option: class { constructor(text, value) { this.text = text; this.value = value } },
    document: { createElement() { return { set innerHTML(value) { this.value = decode(value) } } } },
    DOMPurify: { sanitize: text => text },
    kbTranslations: { kb_created_on: 'Created on %s', kb_modified_on: 'Modified on %s',
      kb_created_by: 'Created by', kb_empty_description: 'Empty', kb_comments: 'Comments' },
    kbRenderAssociatedItems() {}, kbRenderViewerAttachments() {}, kbRenderComments() {}, kbStopConsultationPresence() {},
    kbSetEditorContent(html) { editorContent = html }, kbRefreshAttachmentsHelp() {},
    kbInitDescriptionEditor(html) { editorContent = html }, kbGetEditorContent() { return editorContent },
    kbRenderEditorAttachments() {}, kbFormatPlainText(text) { return text },
    kbByteLength(text) { return Buffer.byteLength(text) }, kbHasPendingAttachments() { return false },
    kbEditorOptions: { maxDescriptionBytes: 4194304 }, kbSessionKey: 'test-session', kbEncodePayload: value => value,
    kbEditionLockLostId: 0, kbEditionLockInterval: null, kbEditionVersion: null, kbActiveEditionLeaseId: 0
  })
  vm.runInContext(['kbEscapeHtml', 'kbDecodeHtmlEntities', 'kbArticleDateHtml', 'kbBuildListEntry', 'kbBuildListCategory', 'kbRenderViewer', 'kbHideViewer', 'kbResetForm', 'kbFillEditor', 'kbSaveEntry'].map(section).join('\n'), context)
  return { context, requests, node: selector => nodes.get(selector).state,
    list: entry => context.kbBuildListEntry(entry), view: entry => context.kbRenderViewer(entry) }
}

const dates = { created_at: 100, created_at_label: '10/10/2026 09:15', created_date_label: '10/10/2026', created_at_iso: '2026-10-10T07:15:00Z',
  updated_at: 200, updated_at_label: '16/10/2026 14:32', updated_date_label: '16/10/2026', updated_at_iso: '2026-10-16T12:32:00Z' }

test('KB page exit releases just its lease and a cached draft reports the release', () => {
  const handlers = new Map()
  const sent = []
  const lost = []
  const context = vm.createContext({
    window: { addEventListener: (event, handler) => handlers.set(event, handler) },
    kbActiveEditionLockId: 42, kbActiveEditionLeaseId: 17, kbEditorRequest: 0, cachedKbEditionId: 0,
    kbSessionKey: 'fixture-key', kbEncodePayload: JSON.stringify,
    kbStopEditionLockHeartbeat() {}, kbClearLocalEditionLock() {}, kbStopConsultationPresence() {},
    kbMarkEditionLockLost: id => lost.push(id),
    URLSearchParams, CSRFP: { CSRFP_TOKEN: 'csrf-header', _getAuthKey: () => 'fixture-csrf' },
    fetch: async (url, options) => sent.push({ url, options })
  })
  const start = source.indexOf("window.addEventListener('pagehide'")
  const end = source.indexOf('\n    });\n\n    function kbDeleteAttachment', start)
  assert.ok(start >= 0 && end > start)
  const functions = ['kbSendEditionLockRelease', 'kbReleaseEditionLock'].map(section).join('\n')
  vm.runInContext(functions + '\n' + source.slice(start, end), context)
  handlers.get('pagehide')({ persisted: true })
  handlers.get('pageshow')({ persisted: true })
  handlers.get('pagehide')({ persisted: false })
  assert.equal(sent.length, 1)
  assert.equal(sent[0].options.keepalive, true)
  assert.equal(sent[0].options.headers['csrf-header'], 'fixture-csrf')
  assert.deepEqual(JSON.parse(sent[0].options.body.get('data')), { kb_id: 42, action: 'release_lock', edition_lease_id: 17 })
  assert.deepEqual(lost, [42])
})

test('opening and saving an encoded title/category repeatedly preserves the stored values', () => {
  const h = harness()
  // Model the HTML text serialization used by the sanitizer at the transport boundary.
  h.context.DOMPurify.sanitize = text => String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
  const entry = { id: 1, label: 'R&amp;D O\'Brien "VPN" &lt; 5 &gt; 1', category: 'R&amp;D &lt; 5 &gt; 1',
    description_html: '<p>Unchanged body</p>', associated_items: [], edition_version: 'fixture-version' }
  for (let round = 0; round < 3; round++) {
    h.context.kbFillEditor(entry)
    assert.equal(h.node('#kb-label').value, 'R&D O\'Brien "VPN" < 5 > 1')
    assert.equal(h.node('#kb-category').value, 'R&D < 5 > 1')
    h.context.kbSaveEntry()
    const saved = h.requests.at(-1).data
    assert.equal(saved.label, entry.label)
    assert.equal(saved.category, entry.category)
    assert.equal(saved.description, entry.description_html)
    assert.equal(saved.edition_version, entry.edition_version)
  }
})

test('viewer categories and selected associated items decode one storage layer as text', () => {
  const h = harness()
  const entry = { id: 1, label: 'Title', category: 'R&amp;D O&apos;Brien &quot;Ops&quot; &lt;Guide&gt;',
    associated_items: [{ id: 7, label: 'R&amp;D &lt;img src=x onerror=alert(1)&gt;' }] }
  h.view(entry)
  assert.equal(h.node('#kb-viewer-category').value, 'R&D O\'Brien "Ops" <Guide>')
  h.context.kbFillEditor(entry)
  assert.equal(h.node('#kb-associated-items').children[0].text, 'R&D <img src=x onerror=alert(1)>')
  h.view({ ...entry, category: '&amp;lt;literal&amp;gt;' })
  assert.equal(h.node('#kb-viewer-category').value, '&lt;literal&gt;')
})

test('category display, sort and search share the decoded and safely escaped label', () => {
  const h = harness()
  const cell = h.context.kbBuildListCategory({ category: 'R&amp;D O&apos;Brien &quot;Ops&quot; &lt;Guide&gt;' })
  assert.equal(cell.sort, 'R&D O\'Brien "Ops" <Guide>')
  assert.ok(cell.display.includes('R&amp;D O&#39;Brien &quot;Ops&quot; &lt;Guide&gt;'))
  assert.equal(decode(cell.filter), cell.sort, 'DataTables decodes one layer for its search cache')
  assert.ok(!cell.sort.includes('apos') && !cell.sort.includes('quot'))
  const markup = h.context.kbBuildListCategory({ category: '&lt;img src=x onerror=alert(1)&gt;' })
  assert.ok(markup.display.includes('&lt;img'))
  assert.ok(!markup.display.includes('<img'))
})

test('list prefers the last modification, falls back to creation, and hides unknown dates', () => {
  const h = harness()
  const updated = h.list({ id: 1, label: 'Article', ...dates }).display
  assert.match(updated, />Modified on 16\/10\/2026<\/time>/)
  assert.match(updated, /title="Modified on 16\/10\/2026 14:32"/)
  assert.match(updated, /aria-label="Modified on 16\/10\/2026 14:32"/)
  assert.ok(!updated.includes('Created on'))
  const created = h.list({ id: 1, label: 'Article', ...dates, updated_at: null }).display
  assert.match(created, />Created on 10\/10\/2026<\/time>/)
  for (const entry of [{ id: 1 }, { id: 1, created_at: 0, created_date_label: '1970-01-01' }]) {
    const html = h.list(entry).display
    assert.ok(!html.includes('<time') && !html.includes('tp-kb-list-entry-date'))
    assert.ok(!html.includes('tp-kb-list-entry-meta'))
  }
})

test('viewer shows both known dates and clears the previous article modification', () => {
  const h = harness()
  h.view({ id: 1, label: 'R&amp;D', ...dates })
  assert.equal(h.node('#kb-viewer-title').value, 'R&D')
  assert.match(h.node('#kb-viewer-created').value, /Created on 10\/10\/2026 09:15/)
  assert.match(h.node('#kb-viewer-updated').value, /Modified on 16\/10\/2026 14:32/)
  assert.equal(h.node('#kb-viewer-updated').classes.has('hidden'), false)
  h.view({ id: 2, ...dates, updated_at: null })
  assert.equal(h.node('#kb-viewer-updated').value, '')
  assert.equal(h.node('#kb-viewer-updated').classes.has('hidden'), true)
  h.view({ id: 3 })
  assert.equal(h.node('#kb-viewer-created').value, '')
  assert.equal(h.node('#kb-viewer-created').classes.has('hidden'), true)
  h.context.kbHideViewer()
  assert.equal(h.node('#kb-viewer-created').value, '')
  assert.equal(h.node('#kb-viewer-updated').value, '')
})

test('same-second edits and edits with unknown creation dates remain visible', () => {
  const h = harness()
  h.view({ id: 1, ...dates, updated_at: dates.created_at })
  assert.equal(h.node('#kb-viewer-updated').classes.has('hidden'), false)
  h.view({ id: 2, ...dates, created_at: null })
  assert.equal(h.node('#kb-viewer-created').value, '')
  assert.equal(h.node('#kb-viewer-created').classes.has('hidden'), true)
  assert.equal(h.node('#kb-viewer-updated').classes.has('hidden'), false)
})

test('formatted dates and translations cannot inject markup or tooltip attributes', () => {
  const h = harness()
  h.context.kbTranslations.kb_modified_on = 'O\'Brien "%s" <img onerror=alert(1)>'
  const html = h.list({ id: 1, ...dates, updated_at_label: '"><svg onload=alert(1)>', updated_date_label: '<script>x</script>', updated_at_iso: '" onmouseover="alert(1)' }).display
  assert.ok(!html.includes('<script>') && !html.includes('<img') && !html.includes('<svg'))
  assert.ok(!html.includes('datetime="" onmouseover='))
  assert.match(html, /&lt;script&gt;/)
})

test('date metadata never changes title sorting or searches on displayed encoded names', () => {
  const h = harness()
  const entry = { id: 1, label: 'R&amp;D O&#039;Brien &quot;VPN&quot; &lt;Guide&gt;', description_excerpt: 'Read this procedure', comments_count: 2 }
  const first = h.list({ ...entry, ...dates })
  const second = h.list({ ...entry, ...dates, updated_date_label: '01/01/2000', new_badge_expires_at: 86500 })
  const expected = 'R&D O\'Brien "VPN" <Guide>'
  assert.equal(first.sort, expected)
  assert.equal(first.sort, second.sort)
  assert.equal(first.filter, second.filter)
  assert.match(second.display, /data-new-badge-expires-at="86500"/)
  const searchCache = decode(first.filter)
  for (const term of ['R&D', "O'Brien", '"VPN"', '<Guide>', 'Read this']) assert.ok(searchCache.includes(term))
  for (const fragment of ['amp', 'quot', '039', '16/10/2026']) assert.ok(!searchCache.includes(fragment))
  assert.ok(!first.display.includes('<Guide>'))
  assert.match(first.display, /&lt;Guide&gt;/)
})
