// What the editors of the descriptions and of the articles have in common, apart from the buttons.

export const ALIGNED = ['center', 'right', 'justify']
const BLOCKS = 'address, article, blockquote, div, dl, h1, h2, h3, h4, h5, h6, hr, ol, p, pre, section, table, ul'

/**
 * Texts written with the former editors, as Tiptap reads them.
 *
 * @param {ParentNode} root Safe content, changed in place
 * @returns {string} HTML
 */
export function toEditor (root) {
  // A line alone on its own: only there to give its height to an empty paragraph
  for (const line of root.querySelectorAll('br:only-child')) {
    if (line.parentNode.textContent === '' && line.parentNode.nodeName !== 'PRE') line.remove()
  }
  for (const line of root.querySelectorAll('pre br')) {
    line.replaceWith('\n')
  }
  for (const block of root.querySelectorAll('div[align]')) {
    if (block.querySelector(BLOCKS) === null) {
      const paragraph = document.createElement('p')
      paragraph.setAttribute('align', block.getAttribute('align'))
      paragraph.append(...block.childNodes)
      block.replaceWith(paragraph)
    }
  }
  const holder = document.createElement('template')
  holder.content.append(...root.childNodes)
  return holder.getHTML()
}

/**
 * What Tiptap writes, in the simpler form of the former editors: the classic pages show it too.
 *
 * @param {ParentNode} root Changed in place
 */
export function fromEditor (root) {
  // One paragraph in a line of a list or in a cell says nothing more than its text
  for (const holder of root.querySelectorAll('li, td, th')) {
    const [first, second] = holder.children
    if (first?.nodeName === 'P' && !first.hasAttribute('align') && (second === undefined || /^[OU]L$/.test(second.nodeName))) {
      first.replaceWith(...first.childNodes)
    }
  }
  for (const paragraph of root.querySelectorAll('p:empty, td:empty, th:empty')) {
    paragraph.append(root.ownerDocument.createElement('br'))
  }
  for (const columns of root.querySelectorAll('colgroup')) {
    columns.remove()
  }
  for (const element of root.querySelectorAll('table[style], [colspan="1"], [rowspan="1"]')) {
    element.removeAttribute('style')
    if (element.getAttribute('colspan') === '1') element.removeAttribute('colspan')
    if (element.getAttribute('rowspan') === '1') element.removeAttribute('rowspan')
  }
  // Several spaces in a row, as they were typed
  const texts = root.ownerDocument.createTreeWalker(root, NodeFilter.SHOW_TEXT)
  while (texts.nextNode()) {
    const { currentNode: text } = texts
    if (text.data.includes('  ') && text.parentElement?.closest('pre') == null) {
      text.data = text.data.replace(/ (?= )/g, '\u00a0')
    }
  }
}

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
 * @param {string} text
 * @returns {number} Room it takes in the database
 */
export const bytesOf = text => new TextEncoder().encode(text).length

/**
 * Image written into the text, reduced so that the text stays under its limit.
 *
 * @param {File} file Image chosen by the user
 * @param {{width: number, height: number, quality: number}} limits Largest size, and quality
 * @param {number} room Longest address accepted: the image is reduced further until it fits
 * @returns {Promise<string>} data: address
 */
export async function imageData (file, limits, room = Infinity) {
  const image = await createImageBitmap(file)
  const canvas = document.createElement('canvas')
  const context = canvas.getContext('2d')
  // Smaller, but not written by every browser
  const types = room === Infinity ? ['image/jpeg'] : ['image/webp', 'image/jpeg']
  for (let scale = Math.min(1, limits.width / image.width, limits.height / image.height); ; scale *= 0.8) {
    canvas.width = Math.max(1, Math.round(image.width * scale))
    canvas.height = Math.max(1, Math.round(image.height * scale))
    // JPEG has no transparency
    context.fillStyle = '#ffffff'
    context.fillRect(0, 0, canvas.width, canvas.height)
    context.drawImage(image, 0, 0, canvas.width, canvas.height)
    const data = types.map(type => canvas.toDataURL(type, limits.quality / 100)).find((address, index) => address.startsWith(`data:${types[index]};`))
    if (data.length <= room) {
      return data
    }
    if (Math.max(canvas.width, canvas.height) < 160) {
      throw new Error('No room left for an image')
    }
  }
}
