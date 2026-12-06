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
const source = page.slice(page.indexOf('  function refreshItemOtpSummary()'), page.indexOf('    // BIP-39 wordlist'))
const otp = {
  otp_for_item_enabled: 0,
  otp_phone_number: '001234',
  otp_secret: 'ABCDEFGHIJ',
  otp_secret_unreadable: false,
  otp_algorithm: 'sha512',
  otp_digits: 8,
  otp_period: 45,
}
const fields = {otpPhoneNumber: '001234', otpAlgorithm: 'sha512', otpDigits: '8', otpPeriod: '45'}

function initialize() {
  const elements = new Map()
  const events = new Map()
  const document = {on(type, selector, handler) { events.set(`${type}:${selector}`, handler) }}
  const lookup = selector => {
    if (selector === document) return document
    if (!elements.has(selector)) {
      elements.set(selector, {
        value: '', hidden: false, checked: false,
        prop(name, value) { this[name] = value; return this },
        val(value) { if (arguments.length === 0) return this.value; this.value = value; return this },
        is(predicate) { assert.equal(predicate, ':checked'); return this.checked },
        iCheck(action) { this.checked = action === 'check'; return this },
        addClass() { this.hidden = true },
        toggleClass(name, force) { assert.equal(name, 'hidden'); this.hidden = force },
        text() { return '' },
        trigger(type) { events.get(`${type}:${selector}`)?.call(this) },
      })
    }
    return elements.get(selector)
  }
  const context = vm.createContext({$: lookup, document, applyItemTotpProvisioningUri() {}})
  vm.runInContext(source, context)
  return {
    reset: context.resetItemOtpForm,
    load: context.loadItemOtpForm,
    values: (action, id) => ({...context.itemOtpFormValues(action, id, fields)}),
    field: suffix => lookup(`#form-item-otp${suffix}`),
  }
}

test('saving before details arrive or after an unreadable response omits all OTP fields', () => {
  const form = initialize()
  const request = form.reset(42)
  assert.equal(form.field('-config').disabled, true)
  assert.deepEqual(form.values('update_item', 42), {})
  for (const failedResponse of [false, undefined, {error: true}, {otp_secret: ''}]) {
    form.load(request, failedResponse)
    assert.deepEqual(form.values('update_item', 42), {})
  }
})

test('only the current details response can load the form, including when reopening the same item', () => {
  const form = initialize()
  const old = form.reset(42)
  const current = form.reset(42)
  form.load(old, otp)
  assert.deepEqual(form.values('update_item', 42), {})
  form.load(current, otp)
  assert.equal(form.values('update_item', '42').otp_secret, otp.otp_secret)
  assert.deepEqual(form.values('update_item', 43), {})

  form.reset()
  form.load(current, otp)
  assert.equal(form.values('new_item', '').otp_secret, '')
  form.field('Secret').val('MY')
  assert.equal(form.values('new_item', '').otp_secret, 'MY')
})

test('a loaded readable secret can be cleared even when OTP is disabled', () => {
  const form = initialize()
  form.load(form.reset(42), otp)
  form.field('Secret').val('')
  assert.equal(form.field('-config').disabled, false)
  assert.deepEqual(form.values('update_item', 42), {
    otp_is_enabled: 0, otp_phone_number: '001234', otp_secret: '',
    otp_algorithm: 'sha512', otp_digits: 8, otp_period: 45,
  })
})

test('an unreadable key is only changed by a replacement or explicit removal', () => {
  const form = initialize()
  form.load(form.reset(42), {...otp, otp_for_item_enabled: 1, otp_secret: '', otp_secret_unreadable: true})
  assert.equal(form.field('-unreadable').hidden, false)
  assert.deepEqual(form.values('update_item', 42), {})
  form.field('Secret').val('MY')
  assert.equal(form.values('update_item', 42).otp_secret, 'MY')

  form.field('Secret').val('   ')
  assert.deepEqual(form.values('update_item', 42), {})
  form.field('-remove').checked = true
  form.field('-remove').trigger('change')
  assert.equal(form.values('update_item', 42).otp_secret, '')

  form.field('Secret').val('MZ').trigger('input')
  assert.equal(form.field('-remove').checked, false)
  assert.equal(form.values('update_item', 42).otp_secret, 'MZ')

  form.reset()
  assert.equal(form.field('-unreadable').hidden, true)
  assert.deepEqual(form.values('update_item', 42), {})
})
