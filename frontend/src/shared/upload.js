// Sending of a file, in pieces like the classic pages do.

const PIECE = 512 * 1024
const RESIZED = ['image/jpeg', 'image/png']

/**
 * @param {function(string, FormData): Promise<string>} send Request to the server
 * @param {Blob} file Content
 * @param {string} name File name
 * @param {object} fields Form fields repeated with every piece
 * @param {function(number): void} progress Called with the percentage sent
 * @param {function(): boolean} wanted Whether to go on
 * @param {string} url Handler that receives the file
 * @returns {Promise<string>} Answer to the last piece
 */
export async function sendFile (send, file, name, fields, progress, wanted, url = 'sources/upload.attachments.php') {
  const chunks = Math.max(1, Math.ceil(file.size / PIECE))
  const uploadId = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
  let answer = ''
  for (let chunk = 0; chunk < chunks; chunk++) {
    if (!wanted()) {
      throw new Error('stopped')
    }
    const form = new FormData()
    for (const [key, value] of Object.entries({ ...fields, name, upload_id: uploadId, file_size: file.size, chunk, chunks })) {
      form.append(key, value)
    }
    form.append('file', file.slice(chunk * PIECE, (chunk + 1) * PIECE), name)
    answer = await send(url, form)
    progress(Math.round((chunk + 1) / chunks * 100))
  }
  return answer
}

/**
 * Reduce a photo to the size chosen by the administrator, as the classic page does.
 *
 * @param {File} file File chosen by the user
 * @param {object|null} limits Largest width and height, and quality; null to send files as they are
 * @returns {Promise<Blob>} The file itself when there is nothing to reduce
 */
export async function reduceImage (file, limits) {
  if (limits === null || !RESIZED.includes(file.type)) {
    return file
  }
  try {
    const image = await createImageBitmap(file)
    const scale = Math.min(limits.width / image.width, limits.height / image.height)
    if (!(scale > 0 && scale < 1)) {
      return file
    }
    const canvas = document.createElement('canvas')
    canvas.width = Math.round(image.width * scale)
    canvas.height = Math.round(image.height * scale)
    canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height)
    return await new Promise(resolve => canvas.toBlob(blob => resolve(blob ?? file), file.type, limits.quality / 100))
  } catch (error) {
    // Not an image the browser can read: the server takes it as it is
    return file
  }
}
