const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Run the real options of the password generator of the new passwords page (frontend/src/items/generator.js).
const root = join(__dirname, '../..')
const load = () => import(pathToFileURL(join(root, 'frontend/src/items/generator.js')).href)
const store = saved => name => saved[name] === undefined ? null : typeof saved[name] === 'string' ? saved[name] : JSON.stringify(saved[name])

test('the choices of the classic page are read back, and written the way it reads them', async () => {
  const { readOptions, saveOptions } = await load()
  const saved = {
    tp_generator_mode: 'passphrase',
    tp_pwd_gen_opts: { size: '24', lcl: true, ucl: false, numeric: true, symbols: false, secure: false },
    tp_passphrase_gen_opts: { wordCount: '6', separator: '', capitalize: false }
  }
  const options = readOptions(store(saved), 14)
  assert.deepEqual(options, {
    phrase: true, size: 24, lower: true, upper: false, digits: true, symbols: false, words: 6, separator: '', capitals: false
  })
  const written = {}
  saveOptions((name, value) => { written[name] = value }, options)
  assert.deepEqual(readOptions(store(written), 14), options)
  assert.deepEqual(JSON.parse(written.tp_pwd_gen_opts), saved.tp_pwd_gen_opts)
  assert.deepEqual(JSON.parse(written.tp_passphrase_gen_opts), saved.tp_passphrase_gen_opts)
})

test('without a usable choice, the generator starts with everything on', async () => {
  const { readOptions, saveOptions } = await load()
  const start = { phrase: false, size: 14, lower: true, upper: true, digits: true, symbols: true, words: 4, separator: '-', capitals: true }
  assert.deepEqual(readOptions(() => null, 14), start)
  assert.deepEqual(readOptions(() => { throw new Error('closed') }, 14), start)
  assert.deepEqual(readOptions(store({ tp_pwd_gen_opts: '{', tp_passphrase_gen_opts: { wordCount: 'x', separator: '<', capitalize: true } }), 14), start)
  // "Secure" and "nothing ticked" both mean every kind on the classic page
  for (const secure of [true, false]) {
    assert.deepEqual(readOptions(store({ tp_pwd_gen_opts: { size: '14', lcl: false, ucl: false, numeric: false, symbols: false, secure } }), 14), start)
  }
  assert.doesNotThrow(() => saveOptions(() => { throw new Error('closed') }, start))
})

test('the folder raises the options, the choices stay as they were', async () => {
  const { applyRules } = await load()
  const choices = Object.freeze({
    phrase: false, size: 5, lower: true, upper: false, digits: false, symbols: false, words: 3, separator: '-', capitals: false
  })
  assert.deepEqual(applyRules(choices, 0, 0), choices)
  assert.deepEqual(applyRules(choices, 60, 0), {
    ...choices, size: 16, upper: true, digits: true, symbols: true, words: 4, capitals: true
  })
  assert.equal(applyRules({ ...choices, size: 90 }, 0, 40).size, 40)
})

test('the levels ask for the same thing as the server and the classic page', async () => {
  const { LEVELS, rulesOf } = await load()
  const names = { lowercase: 'lower', uppercase: 'upper', numbers: 'digits', symbols: 'symbols' }
  const service = readFileSync(join(root, 'app/vendor/teampassclasses/passwordgeneratorservice/src/PasswordGeneratorService.php'), 'utf8')
  const classic = readFileSync(join(root, 'app/pages/items.js.php'), 'utf8')
  for (const level of LEVELS) {
    const preset = new RegExp(`\\n\\s+${level}\\s+=> \\['min_length' => (\\d+),(.*)\\],`).exec(service)
    const kinds = Object.keys(names).filter(name => new RegExp(`'${name}' => true`).test(preset[2])).map(name => names[name])
    const phrase = new RegExp(`\\n\\s+${level}:\\s+\\{ minWords: (\\d+), capitalize: (\\w+),\\s+appendSuffix: (\\w+)`).exec(classic)
    assert.deepEqual(rulesOf(level), {
      size: Number(preset[1]), kinds, words: Number(phrase[1]), capitals: phrase[2] === 'true', suffix: phrase[3] === 'true'
    }, String(level))
  }
  assert.equal(rulesOf(50), rulesOf(48))
})

test('a passphrase follows the separator, the capitals and the ending of the folder', async () => {
  const { makePhrase } = await load()
  const options = { words: 3, separator: '-', capitals: false }
  assert.equal(makePhrase(['ab', 'cd'], options, 0, () => 0), 'ab-ab-ab')
  assert.equal(makePhrase(['ab', 'cd'], { ...options, separator: '', capitals: true }, 0, () => 1), 'CdCdCd')
  assert.equal(makePhrase(['ab', 'cd'], { ...options, separator: ' ' }, 60, () => 1), 'cd cd cd1@')
})

test('the strength comes from the draw, with what to add to be strong', async () => {
  const { adviceOf, delayOf, drawOf, isStrong } = await load()
  const password = { phrase: false, size: 8, lower: true, upper: true, digits: true, symbols: false }
  // 62 characters: 48 bits, a few hours
  assert.equal(delayOf(adviceOf(drawOf(password, 0, 2048)).bits), 3)
  const { more, delay } = adviceOf(drawOf(password, 0, 2048))
  assert.deepEqual([more, delay], [4, 7])
  assert.equal(adviceOf(drawOf({ ...password, size: 8 + more }, 0, 2048)).more, 0)
  assert.equal(adviceOf(drawOf({ ...password, size: 7 + more }, 0, 2048)).more, 1)
  // 4 words of 11 bits, then a digit and a symbol
  assert.equal(adviceOf(drawOf({ phrase: true, words: 4 }, 0, 2048)).bits, 44)
  assert.equal(adviceOf(drawOf({ phrase: true, words: 4 }, 60, 2048)).bits, 50)
  assert.deepEqual([delayOf(1), delayOf(200), isStrong(50), isStrong(80)], [0, 8, false, true])
})
