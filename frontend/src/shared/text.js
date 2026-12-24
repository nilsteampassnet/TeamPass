/**
 * Plain text of a TeamPass message. Language strings and server answers may hold HTML (<br>, <b>,
 * entities): the new interface only ever renders text, so nothing a server answer carries can
 * become markup. The parsed document is inert: no script runs, no image is loaded.
 *
 * @param {*} value Message, possibly with markup
 * @returns {string}
 */
export function toText (value) {
  const source = String(value ?? '').replace(/<br\s*\/?>/gi, '\n')
  const body = new DOMParser().parseFromString(source, 'text/html').body
  return (body.textContent || '').trim()
}

/**
 * Decode the entities of a stored value, once, without dropping anything that looks like a tag.
 * Only complete entities are decoded: the "&copy=1" of a URL is not one.
 *
 * @param {*} value Stored value, possibly entity-encoded
 * @returns {string} Text to render as text, never as markup
 */
export function decodeEntities (value) {
  return String(value ?? '').replace(/&(?:#\d+|#x[\da-f]+|[a-z][a-z\d]*);/gi, entity =>
    new DOMParser().parseFromString(entity, 'text/html').documentElement.textContent || entity)
}

/**
 * @param {number} bytes Size of a file
 * @returns {string} Such as "1.5 MB", written in the language of the page
 */
export function sizeText (bytes) {
  return new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 1 })
    .format(bytes < 1048576 ? bytes / 1024 : bytes / 1048576) + (bytes < 1048576 ? ' KB' : ' MB')
}

/**
 * @param {*} value Text sent as base64
 * @returns {string}
 */
export const fromBase64 = value => {
  const bytes = Uint8Array.from(atob(String(value ?? '')), character => character.charCodeAt(0))
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes)
  } catch (error) {
    // Values written before the Unicode versions of TeamPass
    return new TextDecoder('windows-1252').decode(bytes)
  }
}

/**
 * @param {string} text Text to compare
 * @returns {string} The same, without its accents and its capitals
 */
export const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
