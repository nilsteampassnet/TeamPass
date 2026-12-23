// Options of the password generator. Same rules and same saved choices as the classic page.

/** Levels of TeamPass (TP_PW_STRENGTH_*), in the order of the scores of zxcvbn. */
export const LEVELS = [0, 20, 38, 48, 60]

const MODE = 'tp_generator_mode'
const PASSWORD = 'tp_pwd_gen_opts'
const PHRASE = 'tp_passphrase_gen_opts'
const SYMBOLS = '!@#$%&*?'

/** Kinds of characters, with the number of characters the server draws from. */
export const KINDS = { lower: 26, upper: 26, digits: 10, symbols: 23 }
export const SEPARATORS = ['-', ' ', '_', '.', '']
export const MAX_WORDS = 8

// What each level of folder asks for. The server enforces the part of the passwords.
const RULES = {
  0: { size: 4, kinds: [], words: 3, capitals: false, suffix: false },
  20: { size: 8, kinds: ['lower', 'digits'], words: 3, capitals: false, suffix: false },
  38: { size: 12, kinds: ['lower', 'upper', 'digits'], words: 3, capitals: true, suffix: false },
  48: { size: 16, kinds: ['lower', 'upper', 'digits'], words: 4, capitals: true, suffix: false },
  60: { size: 16, kinds: ['lower', 'upper', 'digits', 'symbols'], words: 4, capitals: true, suffix: true }
}

// Average time to find the secret, in seconds, up to which each name of delay applies
const DELAYS = [1, 60, 3600, 86400, 2592000, 31536000, 3153600000, 315360000000]
const GUESSES_PER_SECOND = 1e10
const STRONG = 7

/**
 * @param {number} level Level the folder asks for
 * @returns {{size: number, kinds: Array<string>, words: number, capitals: boolean, suffix: boolean}}
 */
export const rulesOf = level => RULES[LEVELS.findLast(value => value <= level) ?? 0]

const between = (value, low, high) => Math.min(Math.max(value, low), high)

/**
 * Choices of the last time, whichever page they were made on.
 *
 * @param {function(string): ?string} read Reads a saved value
 * @param {number} size Length by default
 * @returns {object} Options of the generator
 */
export function readOptions (read, size) {
  const saved = name => {
    try {
      return JSON.parse(read(name)) ?? {}
    } catch (error) {
      return {}
    }
  }
  const options = {
    phrase: false, size, lower: true, upper: true, digits: true, symbols: true, words: 4, separator: '-', capitals: true
  }
  try {
    options.phrase = read(MODE) === 'passphrase'
  } catch (error) {
    // Storage closed by the browser
  }
  const password = saved(PASSWORD)
  options.size = Number.parseInt(password.size, 10) || size
  const kinds = { lower: password.lcl, upper: password.ucl, digits: password.numeric, symbols: password.symbols }
  // Nothing chosen, or "secure" on the classic page: every kind
  if (password.secure !== true && Object.values(kinds).includes(true)) {
    Object.keys(kinds).forEach(kind => { options[kind] = kinds[kind] === true })
  }
  const phrase = saved(PHRASE)
  options.words = between(Number.parseInt(phrase.wordCount, 10) || 4, 3, MAX_WORDS)
  options.separator = SEPARATORS.includes(phrase.separator) ? phrase.separator : '-'
  options.capitals = phrase.capitalize !== false
  return options
}

/**
 * @param {function(string, string): void} write Saves a value
 * @param {object} options Options of the generator
 */
export function saveOptions (write, options) {
  try {
    write(MODE, options.phrase ? 'passphrase' : 'random')
    write(PASSWORD, JSON.stringify({
      size: String(options.size), lcl: options.lower, ucl: options.upper, numeric: options.digits, symbols: options.symbols, secure: false
    }))
    write(PHRASE, JSON.stringify({ wordCount: String(options.words), separator: options.separator, capitalize: options.capitals }))
  } catch (error) {
    // Storage closed by the browser: the choices last as long as the form
  }
}

/**
 * Raise the options to what the folder asks for. The choices themselves are left alone.
 *
 * @param {object} options Options of the generator
 * @param {number} level Level the folder asks for
 * @param {number} longest Longest password of the instance, 0 for no limit
 * @returns {object}
 */
export function applyRules (options, level, longest) {
  const rules = rulesOf(level)
  const raised = {
    ...options,
    size: Math.min(Math.max(options.size, rules.size), longest || Infinity),
    words: Math.max(options.words, rules.words),
    capitals: options.capitals || rules.capitals
  }
  rules.kinds.forEach(kind => { raised[kind] = true })
  return raised
}

/**
 * @param {Array<string>} words Word list
 * @param {object} options Options of the generator, raised to the rules of the folder
 * @param {number} level Level the folder asks for
 * @param {function(number): number} random Unbiased random number below its argument
 * @returns {string} Passphrase
 */
export function makePhrase (words, options, level, random) {
  const picked = Array.from({ length: options.words }, () => words[random(words.length)])
  const phrase = picked.map(word => options.capitals ? word.charAt(0).toUpperCase() + word.slice(1) : word).join(options.separator)
  return rulesOf(level).suffix ? phrase + random(10) + SYMBOLS[random(SYMBOLS.length)] : phrase
}

/**
 * How a generated secret was drawn: the only honest measure of its strength.
 *
 * @param {object} options Options really used
 * @param {number} level Level the folder asks for
 * @param {number} listed Number of words of the list
 * @returns {{count: number, unit: number, extra: number}} Draws, bits of each one, bits added at the end
 */
export function drawOf (options, level, listed) {
  if (options.phrase) {
    return { count: options.words, unit: Math.log2(listed), extra: rulesOf(level).suffix ? Math.log2(10 * SYMBOLS.length) : 0 }
  }
  const characters = Object.keys(KINDS).reduce((sum, kind) => sum + (options[kind] ? KINDS[kind] : 0), 0)
  return { count: options.size, unit: Math.log2(characters || 26), extra: 0 }
}

/**
 * @param {number} bits Strength of a secret
 * @returns {number} Rank of the time it resists: 0 for an instant, 8 for millions of years
 */
export function delayOf (bits) {
  const seconds = 2 ** (bits - 1) / GUESSES_PER_SECOND
  const rank = DELAYS.findIndex(limit => seconds < limit)
  return rank < 0 ? DELAYS.length : rank
}

/**
 * @param {{count: number, unit: number, extra: number}} draw Result of drawOf()
 * @returns {{bits: number, more: number, delay: number}} Strength, words or characters to add to be strong, time then reached
 */
export function adviceOf (draw) {
  const bitsWith = more => (draw.count + more) * draw.unit + draw.extra
  let more = 0
  while (more < 64 && delayOf(bitsWith(more)) < STRONG) {
    more++
  }
  return { bits: Math.round(bitsWith(0)), more, delay: delayOf(bitsWith(more)) }
}

/**
 * @param {number} bits Strength of a secret
 * @returns {boolean} Whether nothing has to be added
 */
export const isStrong = bits => delayOf(bits) >= STRONG
