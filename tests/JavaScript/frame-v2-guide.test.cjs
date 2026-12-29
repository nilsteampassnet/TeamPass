const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real logic of the setup guide (frontend/src/frame/guide.js).
const load = () => import(pathToFileURL(join(__dirname, '../../frontend/src/frame/guide.js')).href)
const words = new Proxy({}, { get: (_, key) => key })
const ALL = ['folder', 'item', 'send', 'import', 'extension']

test('the steps chosen by the server are shown in their order, each with its button', async () => {
  const { guideSteps } = await load()
  const steps = guideSteps(ALL, { sendSecret: true }, words)
  assert.deepEqual(steps.map(({ name, button, to, local }) => [name, button, to, local]), [
    ['folder', 'folders', 'index.php?page=folders', ''],
    ['item', 'vault_new_item', 'index.php?page=items&action=new', 'newItem'],
    ['send', 'secure_send_send_a_secret', 'index.php?page=items&action=send', 'sendSecret'],
    ['import', 'import', 'index.php?page=import', ''],
    ['extension', 'onboarding_extension_cta', 'index.php?page=profile&tab=extension', '']
  ])
  assert.deepEqual(guideSteps(['import', 'unknown'], {}, words).map(step => step.name), ['import'])
})

test('without the notes, sending a secret is explained but has no button', async () => {
  const { guideSteps } = await load()
  assert.equal(guideSteps(['send'], { sendSecret: false }, words)[0].button, '')
})

test('the guide opens by itself at the first sign-in only, on the passwords page', async () => {
  const { opensByItself } = await load()
  assert.equal(opensByItself({ first: true }, 'items', '?page=items'), true)
  assert.equal(opensByItself({ first: false }, 'items', ''), false)
  assert.equal(opensByItself(null, 'items', ''), false)
  assert.equal(opensByItself({ first: true }, 'profile', ''), false)
  // The user asked for something else
  assert.equal(opensByItself({ first: true }, 'items', '?page=items&action=new'), false)
})
