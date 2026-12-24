/* global Encryption, XMLHttpRequest */

function send (method, url, body, timeout, bytes = false) {
  return new Promise((resolve, reject) => {
    const request = new XMLHttpRequest()
    // `true` spelled out: the open() of csrfprotector.js makes it synchronous otherwise
    request.open(method, url, true)
    if (bytes) {
      request.responseType = 'arraybuffer'
    }
    request.timeout = timeout
    if (typeof body === 'string') {
      request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8')
    }
    request.setRequestHeader('X-Requested-With', 'XMLHttpRequest')
    request.onload = () => {
      if (request.status >= 200 && request.status < 300) {
        resolve(bytes ? new Uint8Array(request.response) : request.responseText)
      } else {
        reject(Object.assign(new Error('HTTP ' + request.status), {
          status: request.status,
          answer: bytes ? '' : request.responseText,
          retryAfter: Number(request.getResponseHeader('Retry-After')) || 0
        }))
      }
    }
    request.onerror = () => reject(new Error('network'))
    request.ontimeout = () => reject(new Error('timeout'))
    request.send(body)
  })
}

/**
 * POST a form. XMLHttpRequest on purpose: csrfprotector.js adds the CSRF token to it, not to fetch.
 *
 * @param {string} url Handler, relative to the page
 * @param {object} fields Form fields
 * @param {number} timeout Milliseconds, 0 for none
 * @returns {Promise<string>} Raw answer
 */
export function post (url, fields, timeout = 0) {
  return send('POST', url, new URLSearchParams(fields).toString(), timeout)
}

/**
 * POST a form answered by a file.
 *
 * @param {string} url Handler, relative to the page
 * @param {object} fields Form fields
 * @returns {Promise<Uint8Array>} Raw answer
 */
export function postForBytes (url, fields) {
  return send('POST', url, new URLSearchParams(fields).toString(), 0, true)
}

/**
 * POST a form that holds a file.
 *
 * @param {string} url Handler, relative to the page
 * @param {FormData} form Form
 * @returns {Promise<string>} Raw answer
 */
export function postForm (url, form) {
  return send('POST', url, form, 0)
}

/**
 * GET a handler that only reads.
 *
 * @param {string} url Handler, relative to the page
 * @param {object} fields Query parameters
 * @param {number} timeout Milliseconds, 0 for none
 * @returns {Promise<string>} Raw answer
 */
export function get (url, fields, timeout = 0) {
  return send('GET', url + '?' + new URLSearchParams(fields).toString(), null, timeout)
}

/**
 * The exchanged data format of TeamPass: JSON, encrypted with the session key unless the
 * administrator turned the client-server encryption off (prepareExchangedData() on both sides).
 *
 * @param {boolean} encrypted Whether the exchange is encrypted
 * @returns {{encode: function(object, string): string, decode: function(string, string): object}}
 */
export function createCodec (encrypted) {
  return {
    encode: (data, key) => {
      const json = JSON.stringify(data)
      return encrypted ? new Encryption().encrypt(json, key) : json
    },
    // Throws when the answer cannot be read, with a stale key for instance
    decode: (answer, key) => {
      const data = JSON.parse(encrypted ? new Encryption().decrypt(answer, key) : answer)
      if (data === null || typeof data !== 'object') {
        throw new Error('unexpected answer')
      }
      return data
    }
  }
}
