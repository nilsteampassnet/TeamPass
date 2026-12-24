// Content of an article: HTML written by a user. The server purifies it when it is saved and when it
// is read; the same rules are applied here, so that the editor never shows what would be lost.

const RULES = {
  ALLOWED_TAGS: [
    'a', 'br', 'p', 'div', 'ul', 'ol', 'li', 'blockquote', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'h4',
    'pre', 'code', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'img'
  ],
  ALLOWED_ATTR: ['href', 'src', 'alt', 'width', 'height', 'colspan', 'rowspan'],
  // Not addresses: the rule on the addresses would drop them
  ADD_URI_SAFE_ATTR: ['width', 'height', 'colspan', 'rowspan'],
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
  const content = purifier.sanitize(root, { ...RULES, RETURN_DOM_FRAGMENT: true })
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
 * @param {Node} node Content of the editor, or part of it
 * @param {object} purifier DOMPurify
 * @returns {string} HTML to save, '' when there is nothing to see
 */
export function readContent (node, purifier) {
  const root = parse('').body
  root.append(...node.cloneNode(true).childNodes)
  const content = clean(root, purifier)
  if (content.textContent.trim() === '' && content.querySelector('img, hr, table') === null) {
    return ''
  }
  return purifier.sanitize(content, RULES)
}

/**
 * @param {string} html Pasted content
 * @returns {boolean} Whether its formatting is worth keeping
 */
export const isFormatted = html => parse(html).body
  .querySelector('strong, b, em, i, u, s, h1, h2, h3, h4, h5, h6, ul, ol, table, a[href], blockquote, img, pre') !== null

/**
 * @param {string} text What the user typed as the address of a link
 * @returns {string} Address to use, '' when it is not one
 */
export function linkAddress (text) {
  const address = text.trim()
  if (/^(?:https?:\/\/|mailto:)\S+$/i.test(address)) {
    return address
  }
  if (/^[^\s@/]+@[^\s@/]+\.[^\s@/]+$/.test(address)) {
    return 'mailto:' + address
  }
  return /^[^\s:/]+\.[^\s:/]{2,}(?::\d+)?(?:[/?#]\S*)?$/.test(address) ? 'https://' + address : ''
}

/**
 * Image written into the article, reduced so that the article stays under its limit.
 *
 * @param {File} file Image chosen by the user
 * @param {{width: number, height: number, quality: number}} limits Largest size, and quality
 * @returns {Promise<string>} data: address
 */
export async function imageData (file, limits) {
  const image = await createImageBitmap(file)
  const scale = Math.min(1, limits.width / image.width, limits.height / image.height)
  const canvas = document.createElement('canvas')
  canvas.width = Math.max(1, Math.round(image.width * scale))
  canvas.height = Math.max(1, Math.round(image.height * scale))
  const context = canvas.getContext('2d')
  // JPEG has no transparency
  context.fillStyle = '#ffffff'
  context.fillRect(0, 0, canvas.width, canvas.height)
  context.drawImage(image, 0, 0, canvas.width, canvas.height)
  return canvas.toDataURL('image/jpeg', limits.quality / 100)
}
