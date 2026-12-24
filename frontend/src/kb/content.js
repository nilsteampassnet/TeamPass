// Content of an article: HTML written by a user. The server purifies it when it is saved and when it
// is read; the same rules are applied here, so that the editor never shows what would be lost.

import { ALIGNED } from '../editor/content.js'

const RULES = {
  ALLOWED_TAGS: [
    'a', 'br', 'p', 'div', 'ul', 'ol', 'li', 'blockquote', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'h4',
    'pre', 'code', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'img'
  ],
  ALLOWED_ATTR: ['href', 'src', 'alt', 'width', 'height', 'colspan', 'rowspan', 'align'],
  // Not addresses: the rule on the addresses would drop them
  ADD_URI_SAFE_ATTR: ['width', 'height', 'colspan', 'rowspan', 'align'],
  ADD_DATA_URI_TAGS: ['img'],
  ALLOW_DATA_ATTR: false,
  ALLOWED_URI_REGEXP: /^(?:(?:https?|mailto):|\/|\.\.?\/|#|\?|data:image\/(?:png|jpe?g|gif|webp);base64,)/i
}
const IMAGE = /^(?:data:image\/(?:png|jpe?g|gif|webp);base64,|https?:\/\/)/i
// Outside of the rules, but with an equivalent
const RENAMED = { H1: 'h2', H5: 'h4', H6: 'h4', STRIKE: 's', DEL: 's' }

const clean = (root, purifier) => {
  for (const element of root.querySelectorAll(Object.keys(RENAMED).join())) {
    const other = root.ownerDocument.createElement(RENAMED[element.nodeName])
    other.append(...element.childNodes)
    element.replaceWith(other)
  }
  // Pasted text: only the alignment of its styles is kept
  for (const element of root.querySelectorAll('[style*="text-align"]')) {
    if (ALIGNED.includes(element.style.textAlign)) {
      element.setAttribute('align', element.style.textAlign)
    }
  }
  const content = purifier.sanitize(root, { ...RULES, RETURN_DOM_FRAGMENT: true })
  for (const element of content.querySelectorAll('[align]')) {
    if (!element.matches('p, div, h2, h3, h4')) {
      element.removeAttribute('align')
    }
  }
  for (const image of content.querySelectorAll('img')) {
    if (!IMAGE.test(image.getAttribute('src') ?? '')) {
      image.remove()
    }
  }
  return content
}

// The parsed document is inert: no script runs, no image is loaded
const parse = html => new DOMParser().parseFromString(html, 'text/html')

/**
 * @param {string} html Content sent by the server, pasted or converted
 * @param {object} purifier DOMPurify
 * @returns {DocumentFragment} Safe content
 */
export function renderContent (html, purifier) {
  const content = clean(parse(html).body, purifier)
  for (const link of content.querySelectorAll('a[href]')) {
    link.target = '_blank'
    link.rel = 'noopener noreferrer'
  }
  return content
}

/**
 * @param {DocumentFragment} content Content of the editor
 * @param {object} purifier DOMPurify
 * @returns {string} HTML to save, '' when there is nothing to see
 */
export function readContent (content, purifier) {
  const root = parse('').body
  root.append(...content.childNodes)
  const safe = clean(root, purifier)
  if (safe.textContent.trim() === '' && safe.querySelector('img, hr, table') === null) {
    return ''
  }
  return purifier.sanitize(safe, RULES)
}

/**
 * @param {string} html Pasted content
 * @returns {boolean} Whether its formatting is worth keeping
 */
export const isFormatted = html => parse(html).body
  .querySelector('strong, b, em, i, u, s, h1, h2, h3, h4, h5, h6, ul, ol, table, a[href], blockquote, img, pre') !== null
