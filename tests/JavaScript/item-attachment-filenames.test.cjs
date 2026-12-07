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
 * @file      item-attachment-filenames.test.cjs
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 */

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')
const vm = require('node:vm')

const page = fs.readFileSync(path.join(__dirname, '../../app/pages/items.js.php'), 'utf8')
const helpers = fs.readFileSync(path.join(__dirname, '../../public/assets/js/functions.js'), 'utf8')
const start = page.indexOf('function decodeItemAttachmentFilename(')
const card = page.indexOf('function itemAttachmentCardHtml(', start)
const end = page.indexOf('/**', card)
const encode = helpers.indexOf('const HTML_ESCAPES')
const encodeEnd = helpers.indexOf('/* Extend String object', encode)
assert.ok(start !== -1 && card > start && end > card && encode !== -1 && encodeEnd > encode)
const context = vm.createContext({ atob, TextDecoder, Uint8Array })
vm.runInContext(helpers.slice(encode, encodeEnd) + page.slice(start, end).replace(/<\?php[\s\S]*?\?>/g, ''), context)

test('Attachment cards decode UTF-8 once and escape filenames in text and attributes', () => {
  const name = `Procédure 🙿 R&D O'Brien "A" <B> &eacute;.pdf`
  const filename_b64 = Buffer.from(name, 'utf8').toString('base64')
  assert.equal(context.decodeItemAttachmentFilename(filename_b64), name)

  const html = context.itemAttachmentCardHtml({ filename_b64, extension: 'pdf', id: 21, size: '1 KB', key: 'fixture' }, true)
  const label = `Procédure 🙿 R&amp;D O&#39;Brien &quot;A&quot; &lt;B&gt; &amp;eacute;.pdf`
  assert.ok(html.includes('title="' + label + '">' + label))
  assert.ok(html.includes('data-file-name="' + label + '"'))
  assert.match(html, /downloadFile\.php\?fileid=21&amp;key=/)
  assert.doesNotMatch(html, /downloadFile\.php\?name=|<B>/)
})

test('Each file in an upload batch supplies its own stable multipart ID', () => {
  const start = page.indexOf('BeforeUpload: function(up, file)')
  const end = page.indexOf('UploadProgress: function(', start)
  assert.ok(start !== -1 && end > start)
  const beforeUpload = vm.runInNewContext('({' + page.slice(start, end).replace(/<\?php[\s\S]*?\?>/g, 'fixture') + '}).BeforeUpload', {
    fileId: null,
    attachmentUploadBatch: { itemId: 21, isNewItem: false, isPersonal: false, token: 'batch' },
    itemAttachmentStagingId: 'staging',
    store: { get: key => key === 'teampassApplication' ? { uploadedFileId: 'staging', attachmentToken: 'batch' } : { id: 21 } },
    $: () => ({ val: () => 2 })
  })
  const requests = []
  const uploader = { setOption(option, params) {
    assert.equal(option, 'multipart_params')
    requests.push(params)
  } }
  beforeUpload(uploader, { id: 'one', name: 'rapport.pdf', size: 100 })
  beforeUpload(uploader, { id: 'two', name: 'rapport.pdf', size: 100 })
  assert.deepEqual(requests.map(request => request.user_upload_token), ['batch', 'batch'])
  assert.deepEqual(requests.map(request => request.upload_id), ['one', 'two'])
})
