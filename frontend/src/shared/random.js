const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'

/**
 * Random alphanumeric string, from the browser's cryptographic generator.
 *
 * @param {number} length Number of characters
 * @returns {string}
 */
export function randomString (length) {
  let result = ''
  while (result.length < length) {
    for (const byte of crypto.getRandomValues(new Uint8Array(length))) {
      // Bytes above the last multiple of the alphabet are dropped: every character is as likely
      if (byte < 248 && result.length < length) {
        result += ALPHABET[byte % ALPHABET.length]
      }
    }
  }
  return result
}
