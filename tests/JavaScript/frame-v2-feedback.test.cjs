const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the opinions about the new pages (frontend/src/frame/feedback.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/frame/feedback.js')).href)
const form = entries => ({ url: 'https://forms.example/viewform', version: '4.0.0.1', entries })

test('the form is opened with the opinion, the page and the version, and nothing else', async () => {
  const { feedbackAddress } = await load()
  const url = new URL(feedbackAddress(form({ page: '1', opinion: '2', version: '3' }), 'items', 'bad'))
  assert.deepEqual(Object.fromEntries(url.searchParams), { usp: 'pp_url', 'entry.1': 'items', 'entry.2': 'It gets in my way', 'entry.3': '4.0.0.1' })
})

test('a question that does not exist yet is left out', async () => {
  const { feedbackAddress } = await load()
  assert.equal(feedbackAddress(form({ page: '', opinion: '', version: '' }), 'items', 'good'), 'https://forms.example/viewform')
  assert.equal(new URL(feedbackAddress(form({ page: '1', opinion: '', version: '' }), 'items', 'good')).searchParams.size, 2)
})

test('the tab stays hidden, and a browser that keeps nothing shows it', async () => {
  const { hideTab, isTabHidden } = await load()
  const kept = new Map()
  const storage = { getItem: key => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: key => kept.delete(key) }
  assert.equal(isTabHidden(storage), false)
  hideTab(storage, true)
  assert.equal(isTabHidden(storage), true)
  hideTab(storage, false)
  assert.equal(isTabHidden(storage), false)
  const refused = { getItem () { throw new Error('denied') }, setItem () { throw new Error('denied') } }
  hideTab(refused, true)
  assert.equal(isTabHidden(refused), false)
})
