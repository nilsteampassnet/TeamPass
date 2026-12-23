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
