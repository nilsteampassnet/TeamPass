// Description of an item: HTML written by a user, sanitized as on the classic page.

// Room of the description in the items table (TEXT)
export const DESCRIPTION_BYTES = 65535

const RULES = {
  USE_PROFILES: { html: true },
  FORBID_TAGS: ['form', 'input', 'button', 'select', 'textarea', 'style'],
  FORBID_ATTR: ['id', 'class', 'name']
}
const ESCAPES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }

/**
 * Descriptions imported or written through the API are plain text: keep their line breaks.
 *
 * @param {string} text Decoded description
 * @returns {string} HTML, not sanitized yet
 */
export function withLineBreaks (text) {
  if (/<\/?[a-z][^>]*>/i.test(text) || !/[\r\n]/.test(text)) {
    return text
  }
  return text.trim().replace(/[&<>"]/g, character => ESCAPES[character]).replace(/\r\n|\r|\n/g, '<br>')
}

/**
 * @param {string} text Decoded description
 * @param {object} purifier DOMPurify
 * @returns {DocumentFragment} Safe content
 */
export function renderDescription (text, purifier) {
  const content = purifier.sanitize(withLineBreaks(text), { ...RULES, RETURN_DOM_FRAGMENT: true })
  for (const link of content.querySelectorAll('a[href]')) {
    link.target = '_blank'
    link.rel = 'noopener noreferrer'
  }
  return content
}

/**
 * What the user wrote in the editor.
 *
 * @param {DocumentFragment} content
 * @param {object} purifier DOMPurify
 * @returns {string} HTML, '' when there is nothing to see
 */
export function readDescription (content, purifier) {
  if (content.textContent.trim() === '' && content.querySelector('img, hr, table') === null) {
    return ''
  }
  return purifier.sanitize(content, RULES)
}
