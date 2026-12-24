const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the look of the new pages (frontend/src/shared/theme.js) with a fake browser.
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/shared/theme.js')).href)

async function createLook (saved = null, mode = 'system', night = false) {
  const { createTheme } = await load()
  const look = { colors: {}, painted: [], saved: [], modes: [], night, system: null }
  look.theme = createTheme({}, look.colors, {
    prefersDark: () => look.night,
    onSystemChange: callback => { look.system = callback },
    paint: state => look.painted.push({ ...state }),
    read: () => saved,
    write: value => look.saved.push(value),
    readMode: () => mode,
    writeMode: value => look.modes.push(value)
  })
  return look
}

test('without a choice, the page keeps the blue of TeamPass and follows the system', async () => {
  const look = await createLook(null, 'system', true)
  assert.deepEqual(look.colors, { primary: 'brand', neutral: 'zinc' })
  assert.deepEqual([look.theme.state.dark, look.theme.isDefault()], [true, true])
  look.night = false
  look.system()
  assert.equal(look.painted.at(-1).dark, false)
  assert.deepEqual([look.saved, look.modes], [[], []], 'nothing is written before a choice')
})

test('a value the browser kept is only used when it is known', async () => {
  const { restoreLook, DEFAULTS } = await load()
  assert.deepEqual(restoreLook({ color: 'url(x)', neutral: 3, radius: '9' }), DEFAULTS)
  assert.deepEqual(restoreLook({ color: 'teal', neutral: 'slate', radius: 0 }), { color: 'teal', neutral: 'slate', radius: 0 })
  assert.equal((await createLook(null, 'purple')).theme.state.mode, 'system')
})

test('a choice is applied at once and kept', async () => {
  const look = await createLook()
  look.theme.change({ color: 'rose', neutral: 'stone', radius: 0.5 })
  assert.deepEqual(look.colors, { primary: 'rose', neutral: 'stone' })
  assert.deepEqual(look.saved, [{ color: 'rose', neutral: 'stone', radius: 0.5 }])
  assert.deepEqual(look.modes, [], 'the mode shared with the classic pages is left alone')
  look.theme.change({ color: 'black' })
  assert.deepEqual(look.colors, { primary: 'stone', neutral: 'stone' }, 'black has no palette')
})

test('the dark mode is toggled from what is seen, and the reset gives everything back', async () => {
  const look = await createLook({ color: 'lime' }, 'system', true)
  look.theme.toggle()
  assert.deepEqual([look.theme.state.mode, look.theme.state.dark, look.modes.at(-1)], ['light', false, 'light'])
  look.theme.toggle()
  assert.equal(look.modes.at(-1), 'dark')
  look.theme.reset()
  assert.deepEqual([look.theme.isDefault(), look.modes.at(-1), look.colors.primary], [true, 'system', 'brand'])
})
