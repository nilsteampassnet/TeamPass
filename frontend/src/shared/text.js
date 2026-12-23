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
