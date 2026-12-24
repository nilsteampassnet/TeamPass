/**
 * Hand a file made by the page to the user.
 *
 * @param {string|Uint8Array} content Content of the file
 * @param {string} name File name
 * @param {string} type Media type
 */
export function saveFile (content, name, type) {
  const url = URL.createObjectURL(new Blob([content], { type }))
  const link = document.createElement('a')
  link.href = url
  link.download = name
  document.body.append(link)
  link.click()
  link.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 10000)
}
