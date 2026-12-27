/**
 * Teampass - a collaborative passwords manager.
 * Copyright 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See https://www.gnu.org/licenses/.
 */
const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')

const page = fs.readFileSync('app/pages/emails_templates.js.php', 'utf8')
const script = page.slice(page.indexOf('//<![CDATA['), page.indexOf('//]]>')).replace(/<\?php.*?\?>/gs, 'null')
const helpers = fs.readFileSync('public/assets/js/functions.js', 'utf8')
const encode = helpers.slice(helpers.indexOf('const HTML_ESCAPES'), helpers.indexOf('/* Extend String', helpers.indexOf('function htmlEncode(')))
const local = {customized: true, english_after_reset: false}
const inherited = {customized: false, english_after_reset: true}

function editor() {
    const handlers = {}, requests = [], notices = []
    let confirm
    const reset = {
        disabled: true,
        prop(name, value) {
            if (value === undefined) return this[name]
            this[name] = value
            return this
        }
    }
    const node = {
        on(event, selector, handler) { handlers[selector] = handler },
        val: () => 'french', text: () => node, addClass: () => node, removeClass: () => node,
        html: () => node, empty: () => node, toggleClass: () => node
    }
    function $(selector) {
        if (typeof selector === 'function') { $.ready = selector; return }
        if (selector === '#emails-templates-reset' || selector === reset) return reset
        if (selector === '#emails-templates-language option:selected') return {text: () => 'French'}
        return node
    }
    $.each = (object, fn) => Object.entries(object).forEach(([key, value]) => fn(key, value))
    const ctx = vm.createContext({$, document: {}, DOMPurify: {sanitize: value => value},
        launchConfirmDialog(title, message, callback) { confirm = {message, callback} },
        toastr: {remove() {}, info() { notices.push('info') }, success() { notices.push('success') }}})
    vm.runInContext(encode + '\n' + script, ctx)
    ctx.emailsTemplatesResetLabels = {subject: 'Subject', body: 'Body', english: 'English customization',
        shipped: 'Shipped', shared: 'Shared', otherLanguages: 'Affects other languages',
        inheritedBoth: 'Both', inheritedBody: 'Body only', inheritedSubject: 'Subject only', help: 'Select English'}
    ctx.emailsTemplatesSetBody = () => {}
    ctx.emailsTemplatesPost = (type, data, resolve) => {
        const request = {type, data, resolve}
        requests.push(request)
        return {always(fn) { request.finish = fn }}
    }
    // Register the actual handlers after stubbing the transport.
    $.ready()
    requests.length = 0
    function load(template = 'report') {
        ctx.emailsTemplatesLoad(template)
        const request = requests.at(-1)
        return (fields, extra = {}) => request.resolve({template, language: 'french',
            fields, customized: Object.values(fields).some(field => field.customized), label: 'Report',
            subject_key: fields.subject ? 'subject' : '', tokens: [], shared_subject_with: [], updated_at: '', ...extra})
    }
    return {ctx, requests, reset, notices, load, click() {
        confirm = undefined
        handlers['#emails-templates-reset'].call(reset)
        return confirm
    }}
}

test('English inheritance is per field and does not by itself enable reset', () => {
    const {ctx, load, reset, click} = editor()
    const notice = ctx.emailsTemplatesInheritanceNotice
    assert.equal(notice({subject: local, body: local}), '')
    assert.equal(notice({subject: inherited, body: local}), 'Subject only Select English')
    assert.equal(notice({body: inherited}), 'Body only Select English')
    assert.equal(notice({subject: inherited, body: inherited}), 'Both Select English')
    load()({subject: inherited, body: inherited})
    assert.equal(reset.disabled, true)
    assert.equal(click(), undefined)
})

test('confirmation shows both sources, escapes labels and warns about shared subjects', () => {
    const {load, click} = editor()
    load()({subject: local, body: {...local, english_after_reset: true}},
        {label: 'R&D <Report>', shared_subject_with: ['O\'Brien "Team"']})
    const {message} = click()
    assert.match(message, /Subject.*Shipped.*Body.*English customization/)
    assert.match(message, /R&amp;D &lt;Report&gt;/)
    assert.match(message, /Shared O&#39;Brien &quot;Team&quot;/)
    load('fragment')({body: local}, {language: 'english'})
    assert.doesNotMatch(click().message, /Subject/)
    assert.match(click().message, /Affects other languages/)
})

test('late replies and old confirmations cannot reset or replace another template', () => {
    const {load, click, requests, reset, notices} = editor()
    const late = load('first')
    load('second')({body: local})
    const old = click()
    load('third')({body: local})
    late({body: inherited})
    old.callback()
    assert.equal(requests.length, 3)
    const current = click()
    current.callback()
    current.callback()
    assert.equal(requests.length, 4)
    const pending = requests.at(-1)
    assert.equal(pending.type, 'reset_template')
    assert.equal(pending.data.template, 'third')
    assert.equal(pending.data.language, 'french')
    assert.equal(reset.disabled, true)
    load('fourth')({body: inherited})
    pending.resolve({changed: false, message: 'Already removed'})
    pending.finish()
    assert.deepEqual(notices, ['info'])
    assert.equal(reset.disabled, true)
    assert.equal(requests.at(-1).type, 'load_templates_list')
})

test('a failed reset allows retry, then a confirmed deletion reloads the same language', () => {
    const {load, click, requests, reset, notices} = editor()
    load()({subject: local, body: inherited})
    click().callback()
    requests.at(-1).finish()
    assert.equal(reset.disabled, false)
    assert.deepEqual(notices, [])
    click().callback()
    const retry = requests.at(-1)
    retry.resolve({changed: true, message: 'Done'})
    retry.finish()
    assert.deepEqual(notices, ['success'])
    assert.equal(reset.disabled, true)
    assert.equal(requests.at(-2).type, 'load_templates_list')
    assert.equal(requests.at(-1).type, 'get_template')
    assert.equal(requests.at(-1).data.language, 'french')
    assert.equal(requests.at(-1).data.template, 'report')
})
