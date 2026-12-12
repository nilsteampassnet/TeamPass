/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { test } = require('node:test')
const { runInNewContext } = require('node:vm')

const source = readFileSync(join(__dirname, '../../app/pages/utilities.deletion.js.php'), 'utf8').replace(/\r\n/g, '\n')
const shared = readFileSync(join(__dirname, '../../public/assets/js/functions.js'), 'utf8').replace(/\r\n/g, '\n')
const htmlDecoder = shared.match(/^function htmlDecode\(input\) \{[\s\S]*?^\}/m)[0]
const labels = Object.fromEntries([...source.matchAll(/^    '([a-z_]+)',?$/gm)].map(([, key]) => [key, key]))
const script = source.split('<script>')[1].split('</script>')[0]
    .replace(/<\?php echo json_encode\(\$clientMessages, \$jsonFlags\); \?>/, JSON.stringify(labels))
    .replace(/<\?php echo json_encode\(\$session->get\('key'\), \$jsonFlags\); \?>/, '"test-key"')
const tick = () => new Promise(resolve => setImmediate(resolve))

// Model the HTML parser for the entities used by the fixtures.
class TextDOMParser {
    parseFromString(input, type) {
        assert.equal(type, 'text/html')
        const [, text] = input.match(/^<span>([^<]*)<\/span>$/s)
        const entities = {
            amp: '&', lt: '<', gt: '>', quot: '"', '#039': "'",
            eacute: 'é', ocirc: 'ô', '#233': 'é',
        }
        return { documentElement: { textContent: text.replace(/&([^&;]+);/g, (entity, name) => entities[name] ?? entity) } }
    }
}

class Element {
    constructor(tag, id = '') {
        this.tag = tag
        this.id = id
        this.children = []
        this.dataset = {}
        this.attributes = {}
        this.listeners = {}
        this.className = ''
        this.textContent = ''
        this.checked = false
        this.disabled = false
        this.hidden = false
        this.classList = { toggle() {} }
    }

    insertRow() { return this.append(new Element('tr')) }
    insertCell() { return this.append(new Element('td')) }
    get rows() { return this.children }
    append(child) { this.children.push(child); child.parent = this; return child }
    replaceChildren(...children) { this.children = []; children.forEach(child => this.append(child)) }
    setAttribute(name, value) { this.attributes[name] = value }
    focus() { this.focused = true }
    matches(selector) {
        if (selector.startsWith('#')) return this.id === selector.slice(1)
        if (selector.startsWith('.')) return this.className.split(' ').includes(selector.slice(1))
        if (selector === '[data-bin-action]') return this.dataset.binAction !== undefined
        if (selector.startsWith('[')) return Object.hasOwn(this.attributes, selector.slice(1, -1))
        if (selector === 'tbody tr') return this.tag === 'tr' && this.parent.tag === 'tbody'
        return this.tag === selector
    }

    querySelectorAll(selector) {
        return this.children.flatMap(child => [
            ...(child.matches(selector) ? [child] : []),
            ...child.querySelectorAll(selector),
        ])
    }

    querySelector(selector) { return this.querySelectorAll(selector)[0] || null }
    closest(selector) { return this.matches(selector) ? this : this.parent?.closest(selector) || null }
    addEventListener(event, callback) { this.listeners[event] = callback }
}

function fixture(withKb = true) {
    const root = new Element('div', 'recycled-bin')
    const selectAll = root.append(new Element('input', 'recycled-bin-select-all'))
    const panel = root.append(new Element('section', 'recycled-bin-confirm'))
    panel.hidden = true
    for (const id of ['recycled-bin-confirm-title', 'recycled-bin-confirm-message', 'recycled-bin-selected-count', 'recycled-bin-operation-status']) {
        panel.append(new Element('span', id))
    }
    const sections = {}
    for (const name of withKb ? ['folders', 'items', 'kbs'] : ['folders', 'items']) {
        const section = root.append(new Element('section', 'recycled-' + name))
        section.append(new Element('span')).setAttribute('data-bin-count', '')
        section.append(new Element('p')).setAttribute('data-bin-status', '')
        const wrapper = section.append(new Element('div'))
        wrapper.setAttribute('data-bin-table', '')
        wrapper.append(new Element('table')).append(new Element('tbody'))
        sections[name] = section
    }
    const buttons = {}
    for (const action of ['restore', 'delete', 'refresh', 'cancel', 'submit', 'preview']) {
        buttons[action] = root.append(new Element('button'))
        buttons[action].dataset.binAction = action
    }

    const requests = []
    const notices = []
    const $ = callback => callback()
    $.ajax = options => new Promise((resolve, reject) => requests.push({...options, resolve, reject}))
    const recordNotice = type => (message, title, options) => notices.push([type, message, title, {...options}])
    runInNewContext(htmlDecoder + '\n' + script, {
        $,
        DOMParser: TextDOMParser,
        document: { getElementById: () => root, createElement: tag => new Element(tag) },
        prepareExchangedData: data => data,
        htmlEncode: value => String(value).replaceAll('<', '&lt;').replaceAll('>', '&gt;'),
        toastr: {success: recordNotice('success'), error: recordNotice('error')},
    })
    return {
        selectAll, panel, sections, buttons, requests, notices,
        count: () => panel.querySelector('#recycled-bin-selected-count').textContent,
        operationStatus: () => panel.querySelector('#recycled-bin-operation-status').textContent,
        sectionCount: name => sections[name].querySelector('[data-bin-count]'),
        status: name => sections[name].querySelector('[data-bin-status]').textContent,
        entries: name => sections[name].querySelectorAll('.recycled-bin-select'),
        click(action) { root.listeners.click({target: buttons[action]}) },
        check(input, checked) {
            assert.equal(input.disabled, false)
            input.checked = checked
            root.listeners.change({target: input})
        },
    }
}

test('a mixed bin loads independently and preserves stored labels as text', async () => {
    const bin = fixture()
    assert.ok(bin.requests.every(request => !Object.hasOwn(request, 'timeout')))
    bin.requests[0].resolve({error: false, folders: [], items: [
        {id: 20, label: 'R&amp;D O&#039;Brien &quot;draft&quot; &lt;QA&gt;', path: 'Root / label', folder_path: 'Root &amp; tests'},
    ]})
    bin.requests[1].resolve({error: true, message: 'KB unavailable'})
    await tick()

    assert.equal(bin.status('folders'), 'empty_list')
    assert.equal(bin.sectionCount('folders').textContent, '0')
    assert.equal(bin.sectionCount('items').textContent, '1')
    assert.equal(bin.sectionCount('kbs').hidden, true)
    const [item] = bin.entries('items')
    assert.equal(item.attributes['aria-label'], 'R&D O\'Brien "draft" <QA>')
    assert.equal(item.closest('tr').children[1].textContent, 'R&D O\'Brien "draft" <QA>')
    assert.equal(item.closest('tr').children[2].textContent, 'Root & tests')
    assert.equal(bin.status('kbs'), 'KB unavailable')
    assert.equal(bin.selectAll.disabled, false)
})

test('all recycle bin row types render labels and metadata as literal text', async () => {
    const bin = fixture()
    bin.requests[0].resolve({error: false, folders: [
        {id: 10, path: 'Root / &lt;Folder&gt;', date: '<date>', name: '<Name>', login: '&quot;login&quot;'},
    ], items: [
        {id: 20, label: '<Item>', folder_path: 'Root / &lt;Parent&gt;', date: '<date>', name: '<Name>', login: '&quot;login&quot;'},
    ]})
    bin.requests[1].resolve({error: false, entries: [
        {trash_id: 21, label: '<Article>', category: 'R&amp;D &lt;Category&gt;', date: '<date>', deleted_by: '<Author>'},
    ]})
    await tick()

    for (const [section, label, expected] of [
        ['folders', 'Root / <Folder>', ['Root / <Folder>', '<date>', '<Name> ["login"]']],
        ['items', '<Item>', ['<Item>', 'Root / <Parent>', '<date>', '<Name> ["login"]']],
        ['kbs', '<Article>', ['<Article>', 'R&D <Category>', '<date>', '<Author>']],
    ]) {
        const [input] = bin.entries(section)
        const cells = input.closest('tr').children.slice(1)
        assert.equal(input.attributes['aria-label'], label)
        assert.deepEqual(cells.map(cell => cell.textContent), expected)
        assert.ok(cells.every(cell => cell.children.length === 0))
    }
})

test('stored accents decode once in labels, paths, categories and authors', async () => {
    const bin = fixture()
    bin.requests[0].resolve({error: false, folders: [
        {id: 10, path: 'R&#233;seau / D&eacute;p&ocirc;t'},
    ], items: [
        {id: 20, label: 'D&eacute;p&ocirc;t l&#039;&eacute;t&eacute; &amp;eacute; <QA>', folder_path: 'R&#233;seau'},
    ]})
    bin.requests[1].resolve({error: false, entries: [
        {trash_id: 21, label: 'D&eacute;p&ocirc;t', category: 'S&eacute;curit&eacute;', deleted_by: 'Ren&eacute;'},
    ]})
    await tick()

    const expected = {
        folders: ['Réseau / Dépôt', '', ''],
        items: ["Dépôt l'été &eacute; <QA>", 'Réseau', '', ''],
        kbs: ['Dépôt', 'Sécurité', '', 'René'],
    }
    for (const [section, cells] of Object.entries(expected)) {
        const [input] = bin.entries(section)
        assert.equal(input.attributes['aria-label'], cells[0])
        assert.deepEqual(input.closest('tr').children.slice(1).map(cell => cell.textContent), cells)
    }
})

test('confirmation counts only entries, switches action and restores the list on cancel', async () => {
    const bin = fixture(false)
    assert.equal(bin.requests.length, 1)
    bin.requests[0].resolve({error: false, folders: [{id: 10, label: 'folder'}], items: [{id: 20, label: 'item'}]})
    await tick()
    const [item] = bin.entries('items')
    const [folder] = bin.entries('folders')
    bin.check(bin.selectAll, true)
    bin.click('delete')
    assert.equal(bin.count(), '2')
    assert.equal(item.disabled, true)
    bin.click('restore')
    assert.equal(bin.buttons.submit.textContent, 'restore')
    bin.click('cancel')
    assert.equal(bin.panel.hidden, true)

    bin.check(folder, false)
    assert.equal(bin.selectAll.indeterminate, true)
    bin.click('restore')
    assert.equal(folder.closest('tr').hidden, true)
    assert.equal(bin.status('folders'), 'recycled_bin_no_selection_in_section')
    bin.click('preview')
    assert.equal(folder.closest('tr').hidden, false)
    assert.equal(bin.status('folders'), '')
    bin.click('preview')
    bin.click('cancel')
    assert.equal(folder.closest('tr').hidden, false)
    assert.equal(item.checked, true)
    assert.equal(bin.requests.length, 1)
})

test('long folder paths, item labels and knowledge-base entries remain complete and can wrap', async () => {
    const bin = fixture()
    const longTitle = 'Documentation des accès, certificats et connexions aux environnements de préproduction'
    const unbrokenName = 'IdentifiantEnvironnement'.repeat(4)
    const parent = 'Infrastructure / Applications métiers / Archives des procédures de renouvellement'
    const path = [parent, longTitle, unbrokenName].join(' / ')
    const itemLabel = 'Compte de validation des sauvegardes et accès techniques aux environnements de préproduction – ' +
        'rotation des certificats et des identifiants de service'
    const articleTitle = 'Procédure de renouvellement des certificats de préproduction pour les applications métier et les comptes de service ' +
        'en cas de changement planifié de l’autorité et de reprise du service en maintenance'
    const category = 'Infrastructure et sécurité des applications métier'
    bin.requests[0].resolve({error: false, folders: [
        {id: 10, label: longTitle, path: parent + ' / ' + longTitle},
        {id: 11, label: unbrokenName, path, date: '12 December 2026'},
    ], items: [{id: 20, label: itemLabel, folder_path: path, date: '12 December 2026'}]})
    bin.requests[1].resolve({error: false, entries: [
        {trash_id: 21, label: articleTitle, category, date: '2026-12-12 15:10:05', deleted_by: 'Équipe documentation [documentation]'},
    ]})
    await tick()

    const [folder, deepFolder] = bin.entries('folders')
    const [item] = bin.entries('items')
    const [article] = bin.entries('kbs')
    const articleCells = article.closest('tr').children
    assert.equal(folder.closest('tr').children[1].textContent, parent + ' / ' + longTitle)
    assert.equal(deepFolder.closest('tr').children[1].textContent, path)
    assert.equal(deepFolder.attributes['aria-label'], path)
    assert.equal(item.closest('tr').children[1].textContent, itemLabel)
    assert.equal(item.attributes['aria-label'], itemLabel)
    assert.equal(item.closest('tr').children[2].textContent, path)
    assert.equal(article.attributes['aria-label'], articleTitle)
    assert.equal(articleCells[1].textContent, articleTitle)
    assert.equal(articleCells[2].textContent, category)
    assert.equal(articleCells[3].textContent, '2026-12-12 15:10:05')
    for (const cell of [deepFolder.closest('tr').children[1], ...item.closest('tr').children.slice(1, 3), ...articleCells.slice(1, 3)]) {
        assert.ok(cell.matches('.text-break'))
    }
    for (const date of [deepFolder.closest('tr').children[2], item.closest('tr').children[3], articleCells[3]]) {
        assert.ok(date.matches('.text-break'))
        assert.ok(date.matches('.text-right'))
    }
})

test('restore freezes the submitted selection and reloads the empty state', async () => {
    const bin = fixture(false)
    bin.requests[0].resolve({error: false, folders: [], items: [{id: 20, label: 'item'}]})
    await tick()
    bin.check(bin.selectAll, true)
    bin.click('restore')
    bin.click('submit')
    bin.click('submit')
    assert.equal(bin.operationStatus(), 'in_progress')
    assert.equal(bin.requests.length, 2)
    assert.equal(bin.entries('items')[0].disabled, true)
    assert.equal(bin.requests[1].data.type, 'restore_selected_objects')
    assert.deepEqual(JSON.parse(bin.requests[1].data.data), {folders: [], items: [20]})
    bin.requests[1].resolve({error: false})
    await tick()
    assert.equal(bin.operationStatus(), '')
    bin.requests[2].resolve({error: false, folders: [], items: []})
    await tick()
    assert.equal(bin.status('items'), 'empty_list')
    assert.equal(bin.sectionCount('items').textContent, '0')
    assert.equal(bin.panel.hidden, true)
    assert.equal(bin.selectAll.checked, false)
    assert.equal(bin.selectAll.disabled, true)
    assert.deepEqual(bin.notices, [['success', 'done', '', {timeOut: 5000, extendedTimeOut: 1000, progressBar: true}]])
})

test('a partially successful delete reloads both lists after a lost response', async () => {
    const bin = fixture()
    bin.requests[0].resolve({error: false, folders: [], items: [{id: 20, label: 'item'}]})
    bin.requests[1].resolve({error: false, entries: [{trash_id: 21, label: 'article'}]})
    await tick()
    bin.check(bin.selectAll, true)
    bin.click('delete')
    bin.click('submit')
    assert.equal(bin.operationStatus(), 'purging_in_progress')
    assert.equal(bin.requests[2].data.type, 'delete_selected_objects')
    assert.equal(bin.requests[3].data.type, 'purge_deleted_kbs')
    assert.deepEqual(JSON.parse(bin.requests[3].data.data), {ids: [21]})
    bin.requests[2].reject(new Error('response lost'))
    bin.requests[3].resolve({error: false})
    await tick()
    assert.equal(bin.operationStatus(), '')
    bin.requests[4].resolve({error: false, folders: [], items: [{id: 20, label: 'item'}]})
    bin.requests[5].resolve({error: false, entries: []})
    await tick()
    assert.equal(bin.entries('items').length, 1)
    assert.equal(bin.entries('items')[0].checked, false)
    assert.equal(bin.status('kbs'), 'empty_list')
    assert.deepEqual(bin.notices, [['error', 'server_answer_error', 'recycled_bin_partial_result', {timeOut: 5000, extendedTimeOut: 1000, progressBar: true}]])
})
