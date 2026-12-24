const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the panorama of the new pages (frontend/src/frame/panorama.js) with a fake server.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/frame/panorama.js')).href)
const settle = () => new Promise(resolve => setImmediate(resolve))
const names = { items: 'Mots de passe', search: 'Rechercher', 'utilities.renewal': 'Renouvellement', favourites: 'Favoris', kb: 'Base de connaissance', dashboard: 'Posture de sécurité', users: 'Utilisateurs' }
const texts = new Proxy({}, { get: (target, key) => key === 'vault_copied' ? '#what# copied' : String(key) })
const DAY = 86400

async function createPage (answer, { pages = Object.keys(names), settings = {}, remembered = null } = {}) {
  const { createPanorama, createPanoramaState } = await load()
  const page = { sent: [], notices: [], copied: [], timers: [], counts: [], left: [], now: 5000000 }
  const config = {
    sessionKey: 'KEY',
    serverTime: 2000000,
    sessionEnd: 0,
    user: { id: 7 },
    texts,
    frame: {
      texts,
      menu: [pages.map(name => ({ page: name, label: names[name] }))],
      settings: { recent: true, soonDays: 14, clipboardDelay: 0, passwordLength: 20, ...settings }
    }
  }
  page.state = createPanoramaState()
  page.panorama = createPanorama(page.state, config, {
    post: async (url, fields) => {
      page.sent.push([url, fields])
      return JSON.stringify(await answer(fields, url))
    },
    codec: { encode: data => JSON.stringify(data), decode: text => JSON.parse(text) },
    toText: String,
    decodeEntities: value => value.replace('&amp;', '&'),
    fromBase64: value => Buffer.from(value, 'base64').toString(),
    copy: async (...copied) => { page.copied.push(copied); return true },
    notify: (...notice) => page.notices.push(notice),
    navigate: url => page.left.push(url),
    rememberedCount: () => remembered,
    rememberCount: count => page.counts.push(count),
    now: () => page.now,
    setTimeout: callback => page.timers.push(callback),
    clearTimeout: timer => { if (timer) page.timers[timer - 1] = null }
  })
  return page
}

const server = (fields, url) => {
  if (url.includes('expired')) return { recordsFiltered: fields.dateCriteria / 1000 > 2000000 ? 5 : 2, data: [] }
  if (url.includes('kb')) return { entries: [{ id: 1, label: 'Old', updated_at: 5 }, { id: 2, label: 'A &amp; B', updated_at: null, created_at: 9 }] }
  if (fields.type === 'get_score') return { score: 86 }
  const { scope } = JSON.parse(fields.data)
  return { error: '', scope, html_json: [{ id: '4', tree_id: '3', label: scope }] }
}

test('the tiles show what each page holds', async () => {
  const page = await createPage(server)
  await page.panorama.open()
  const { state } = page
  assert.equal(state.open, true)
  assert.deepEqual([state.recent, state.favourites], [[{ id: 4, folder: 3, label: 'recent' }], [{ id: 4, folder: 3, label: 'starred' }]])
  assert.deepEqual(state.renewal, { expired: 2, soon: 3 })
  assert.deepEqual([state.score, state.article], [86, { id: 2, label: 'A & B', date: 9 }])
  // The handler adds a day less one second to the date it is given
  const [now, soon] = page.sent.filter(([url]) => url.includes('expired')).map(([, fields]) => fields.dateCriteria / 1000 + DAY - 1)
  assert.deepEqual([now, soon], [2000000, 2000000 + 14 * DAY])
  assert.deepEqual(page.counts.at(-1), { user: 7, at: 5000000, count: 2, score: 86 }, 'only numbers are kept by the browser')
})

test('each tile is outlined until its own answer, or its failure', async () => {
  let release
  const page = await createPage(async (fields, url) => {
    if (url.includes('kb')) throw new Error('down')
    if (fields.type === 'get_score') await new Promise(resolve => { release = resolve })
    return server(fields, url)
  })
  const opened = page.panorama.open()
  assert.deepEqual([...page.state.reading].sort(), ['article', 'favourites', 'recent', 'renewal', 'score'])
  for (let turn = 0; turn < 5; turn++) await settle()
  assert.deepEqual(page.state.reading, ['score'])
  assert.equal(page.state.article, null)
  release()
  await opened
  assert.deepEqual(page.state.reading, [])
})

test('nothing is asked for a page the user cannot open', async () => {
  const page = await createPage(server, { pages: ['items', 'search'], settings: { recent: false } })
  await page.panorama.open()
  await page.panorama.count()
  assert.deepEqual(page.sent, [])
})

test('a tile without an answer stays a link', async () => {
  const page = await createPage((fields, url) => url.includes('kb') ? { error: true, message: 'no' } : server(fields, url))
  await page.panorama.open()
  assert.deepEqual([page.state.article, page.state.score, page.notices], [null, 86, []])
})

test('the number of expired passwords and the score are asked again after ten minutes only, or for another account', async () => {
  const known = { user: 7, at: 5000000 - 60000, count: 4, score: 0 }
  const recent = await createPage(server, { remembered: known })
  await recent.panorama.count()
  assert.deepEqual([recent.state.expired, recent.state.score, recent.sent.length], [4, 0, 0])
  for (const remembered of [{ ...known, at: 5000000 - 600000 }, { ...known, user: 8 }, { ...known, score: undefined }, null]) {
    const page = await createPage(server, { remembered })
    await page.panorama.count()
    assert.deepEqual([page.state.expired, page.state.score, page.sent.length], [2, 86, 2])
  }
})

test('a number that cannot be read does not hide the other, and is asked again on the next page', async () => {
  const page = await createPage((fields, url) => fields.type === 'get_score' ? { error: true, message: 'no' } : server(fields, url))
  await page.panorama.count()
  assert.deepEqual([page.state.expired, page.state.score, page.counts, page.notices], [2, null, [], []])
})

test('the page of the score gives it without hiding the passwords to renew', async () => {
  const page = await createPage(server)
  page.panorama.setScore(40)
  assert.deepEqual([page.state.score, page.counts], [40, []])
  await page.panorama.count()
  page.panorama.setScore(90)
  assert.deepEqual(page.counts.at(-1), { user: 7, at: 5000000, count: 2, score: 90 })
})

test('the colour of the score goes from red to green', async () => {
  const { scoreColor } = await load()
  assert.deepEqual([0, 50, 100].map(scoreColor), ['hsl(0 80% 38%)', 'hsl(60 80% 38%)', 'hsl(120 80% 38%)'])
})

test('a page is found without its accents, word by word', async () => {
  const { findPages } = await load()
  const pages = Object.entries(names).map(([page, label]) => ({ page, label }))
  assert.deepEqual(findPages(pages, 'securite post').map(({ page }) => page), ['dashboard'])
  assert.deepEqual([findPages(pages, '  '), findPages(pages, 'zzz')], [[], []])
})

test('the items are searched once the user stops typing, and a late answer is dropped', async () => {
  const waiting = []
  const page = await createPage(() => new Promise(resolve => waiting.push(resolve)))
  page.panorama.type('p')
  assert.deepEqual([page.state.searching, page.timers.length], [false, 0])
  page.panorama.type('po')
  page.timers.at(-1)()
  await settle()
  page.panorama.type('pos')
  page.timers.at(-1)()
  await settle()
  assert.equal(JSON.parse(page.sent[1][1].filters).term, 'pos')
  waiting[1]({ data: [{ id: 2, folder: 3, label: 'New', path: 'A' }] })
  await settle()
  waiting[0]({ data: [{ id: 1, folder: 3, label: 'Late', path: 'A' }] })
  await settle()
  assert.deepEqual([page.state.found.map(item => item.id), page.state.searching], [[2], false])
  page.panorama.close()
  assert.deepEqual([page.state.open, page.state.term, page.state.found], [false, '', []])
})

test('a password is copied through the handler that writes the log, never kept', async () => {
  const page = await createPage(() => ({ error: false, password: Buffer.from('s3cret').toString('base64'), password_error: '' }), { settings: { clipboardDelay: 30 } })
  assert.equal(await page.panorama.copyPassword(4), true)
  assert.deepEqual([page.sent[0][0], page.sent[0][1].item_id, page.sent[0][1].action], ['sources/items.queries.php', 4, 'at_password_copied'])
  assert.deepEqual(page.copied, [['s3cret', 30]])
  assert.deepEqual(page.notices, [['success', 'index_password copied', 'clipboard_will_be_cleared']])
  assert.equal(JSON.stringify(page.state).includes('s3cret'), false)
})

test('a refused or empty password is told', async () => {
  const refused = await createPage(() => ({ error: false, password: '', password_error: 'No key' }))
  assert.equal(await refused.panorama.copyPassword(4), false)
  assert.deepEqual([refused.copied, refused.notices], [[], [['error', 'No key']]])
  const empty = await createPage(() => ({ error: false, password: '' }))
  assert.equal(await empty.panorama.copyPassword(4), false)
  assert.deepEqual(empty.notices, [['info', 'password_is_empty']])
})

test('a password is generated by the server and copied', async () => {
  const page = await createPage(() => ({ error: '', key: ['Ab1!'] }))
  await page.panorama.generate()
  assert.deepEqual([page.sent[0][1].size, page.sent[0][1].secure_pwd, page.copied[0][0], page.state.generating], [20, true, 'Ab1!', false])
  assert.equal(page.notices[0][1], 'frame_generated')
})
