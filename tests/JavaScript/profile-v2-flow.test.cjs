const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the new profile page (frontend/src/profile/flow.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/profile/flow.js')).href)

const VALUES = { name: 'Ann', lastname: 'O\'Hara', email: 'ann@example.test', timezone: 'UTC', language: 'english', splitView: false, subfolders: true }

async function createPage ({ answers = {}, rights = {} } = {}) {
  const { createProfileFlow, createProfileState } = await load()
  const page = { sent: [], files: [], notices: [], visited: [], remembered: [], reloads: 0, clock: 1000000 }
  const config = {
    sessionKey: 'KEY',
    serverTime: 1000,
    sessionEnd: 4600,
    section: 'overview',
    user: { id: 7 },
    rights: { timezone: true, ...rights },
    values: VALUES,
    picture: { url: '', own: false },
    passwordSummary: 'Long ago',
    texts: new Proxy({}, { get: (target, key) => String(key) })
  }
  const answer = async (type, data) => {
    const value = typeof answers[type] === 'function' ? await answers[type](data) : answers[type]
    if (value instanceof Error) throw value
    return typeof value === 'string' ? value : JSON.stringify(value ?? { error: false })
  }
  page.state = createProfileState(config)
  page.flow = createProfileFlow(page.state, config, {
    post: (url, body) => {
      page.sent.push([url, body.type, body.data === undefined ? body : JSON.parse(body.data)])
      return answer(body.type, body.data && JSON.parse(body.data))
    },
    postFile: (url, fields, name, file, fileName) => {
      page.files.push([url, fields, name, file, fileName])
      return answer('picture')
    },
    reducePicture: async file => ({ ...file, reduced: true }),
    codec: { encode: JSON.stringify, decode: JSON.parse },
    toText: value => String(value ?? '').replace(/<[^>]+>/g, ''),
    decodeEntities: value => String(value ?? '').replaceAll('&#039;', '\'').replaceAll('&amp;', '&'),
    notify: (kind, text) => page.notices.push([kind, text]),
    navigate: url => page.visited.push(url),
    reload: () => { page.reloads++ },
    setSection: section => page.visited.push(section),
    bridge: { listen () {} },
    remember: value => page.remembered.push(value.language),
    passwordChanged: () => page.remembered.push('password'),
    now: () => page.clock
  })
  return page
}
const stored = change => sent => ({ error: false, ...sent, ...change })

test('the preferences are sent like the classic page does, and read back from the server', async () => {
  const page = await createPage({ answers: { user_profile_update: stored({ lastname: 'O&#039;Hara &amp; Co' }) } })
  assert.equal(page.flow.isDirty(), false)
  page.state.values.lastname = ' O\'Hara & Co '
  page.state.values.splitView = true
  assert.equal(page.flow.isDirty(), true)
  await page.flow.save()
  assert.deepEqual(page.sent, [['sources/users.queries.php', 'user_profile_update', {
    name: 'Ann', lastname: 'O\'Hara & Co', email: 'ann@example.test', timezone: 'UTC', language: 'english', split_view_mode: '1', show_subfolders: '1'
  }]])
  assert.equal(page.state.values.lastname, 'O\'Hara & Co')
  assert.equal(page.flow.isDirty(), false)
  assert.deepEqual([page.notices, page.reloads], [[['success', 'vault_saved']], 0])
})

test('another language reloads the page, unless something was typed meanwhile', async () => {
  const page = await createPage({ answers: { user_profile_update: stored() } })
  page.state.values.language = 'french'
  await page.flow.save()
  assert.deepEqual([page.reloads, page.remembered, page.flow.mustAsk()], [1, ['french'], false])

  const typing = await createPage({ answers: { user_profile_update: sent => { typing.state.values.name = 'Anna'; return stored()(sent) } } })
  typing.state.values.language = 'french'
  await typing.flow.save()
  assert.deepEqual([typing.reloads, typing.state.values.name, typing.flow.isDirty()], [0, 'Anna', true])
  typing.flow.undo()
  assert.equal(typing.state.values.name, 'Ann')
})

test('a value the administrator locked never leaves the form unsaved', async () => {
  const page = await createPage({ rights: { timezone: false }, answers: { user_profile_update: stored({ timezone: 'not_defined' }) } })
  page.state.values.subfolders = false
  await page.flow.save()
  assert.equal(page.flow.isDirty(), false)
})

test('a refused save keeps what was typed', async () => {
  const page = await createPage({ answers: { user_profile_update: { error: true, message: '<b>No</b>' } } })
  page.state.values.name = 'Anna'
  await page.flow.save()
  assert.deepEqual([page.notices, page.state.values.name, page.state.saving], [[['error', 'No']], 'Anna', false])
})

test('the password is only sent when it can be accepted', async () => {
  const page = await createPage()
  const problem = async values => {
    Object.assign(page.state.password, values)
    await page.flow.changePassword()
    return page.state.password.problem
  }
  assert.equal(await problem({ next: 'Abcdefg1' }), 'password_cannot_be_empty')
  assert.equal(await problem({ current: 'old' }), 'index_pw_error_identical')
  assert.equal(await problem({ next: 'abcdefg1', confirmation: 'abcdefg1' }), 'password_policy_not_met')
  assert.equal(page.sent.length, 0)
  assert.equal(await problem({ next: 'Abcdefg1', confirmation: 'Abcdefg1' }), '')
  assert.deepEqual(page.sent, [['sources/main.queries.php', 'change_user_auth_password', {
    old_password: 'old', new_password: 'Abcdefg1', new_password_confirm: 'Abcdefg1'
  }]])
  assert.deepEqual(page.state.password, { current: '', next: '', confirmation: '', problem: '', busy: false })
  assert.equal(page.state.passwordSummary, 'me_password_changed_today')
})

test('a refused password stays in the form with the reason', async () => {
  const page = await createPage({ answers: { change_user_auth_password: { error: true, message: 'Bad password' } } })
  Object.assign(page.state.password, { current: 'x', next: 'Abcdefg1', confirmation: 'Abcdefg1' })
  assert.equal(page.flow.mustAsk(), true)
  await page.flow.changePassword()
  assert.deepEqual([page.state.password.problem, page.state.password.next, page.state.password.busy], ['Bad password', 'Abcdefg1', false])
  assert.equal(page.state.passwordSummary, 'Long ago')
})

test('a picture is reduced, sent with a token, and shown', async () => {
  const page = await createPage({ answers: { save_token: '[{"token" : "T0K"}]', picture: { error: false, filename: 'a b.png' } } })
  await page.flow.sendPicture({ type: 'image/gif', size: 10 })
  await page.flow.sendPicture({ type: 'image/png', size: 11 * 1024 * 1024 })
  assert.deepEqual([page.sent.length, page.notices.length], [0, 2])
  await page.flow.sendPicture({ type: 'image/png', size: 10 })
  const [url, fields, name, file, fileName] = page.files[0]
  assert.deepEqual([url, name, fileName, file.reduced], ['sources/upload.files.php', 'file', 'avatar.png', true])
  assert.deepEqual(fields, { PHPSESSID: 'KEY', type_upload: 'upload_profile_photo', user_upload_token: 'T0K', name: 'avatar.png' })
  assert.deepEqual(page.state.picture, { url: './assets/avatars/a%20b.png', own: true, busy: false, asked: false })

  page.state.picture.asked = true
  await page.flow.removePicture()
  assert.deepEqual(page.state.picture, { url: '', own: false, busy: false, asked: false })
})

test('the end of the session leaves the page once, without asking', async () => {
  const page = await createPage({ answers: { user_profile_update: 'ERROR SESSION EXPIRED' } })
  page.state.values.name = 'Anna'
  assert.equal(page.flow.mustAsk(), true)
  await page.flow.save()
  page.clock += 5000000
  page.flow.tick()
  assert.deepEqual([page.visited, page.notices, page.flow.mustAsk()], [['index.php?session=expired'], [], false])
})
