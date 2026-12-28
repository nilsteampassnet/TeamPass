// Requests to the scripts of public/install. Each one answers [{"error": "...", ...}].

/**
 * @param {*} parsed Decoded answer
 * @returns {object|null} The first element of the envelope
 */
export const envelope = parsed => Array.isArray(parsed) && parsed.length === 1 && parsed[0] !== null
  && typeof parsed[0] === 'object' && !Array.isArray(parsed[0])
  ? parsed[0]
  : null

/**
 * @param {object} env Access to the browser: fetch, setTimeout, clearTimeout
 * @param {object} options
 * @param {function(*): object|null} options.read Finds the answer in the decoded text
 * @param {object} options.headers Sent with each request
 * @returns {function(string, object, number=): Promise<{kind: string, status: number, body: object|null, text: string}>}
 *   kind: ok, http (refused), parse (not an answer of TeamPass), network, timeout
 */
export const createPost = (env, { read = envelope, headers = {} } = {}) => async (file, data, timeout = 0) => {
  const controller = new AbortController()
  const timer = timeout > 0 ? env.setTimeout(() => controller.abort(), timeout) : null
  try {
    const response = await env.fetch(file, { method: 'POST', headers, body: data instanceof FormData ? data : new URLSearchParams(data), credentials: 'same-origin', signal: controller.signal })
    const text = await response.text()
    let body = null
    try {
      body = read(JSON.parse(text))
    } catch {
      // PHP stopped before its answer: the text says why
    }
    return { kind: response.ok ? body === null ? 'parse' : 'ok' : 'http', status: response.status, body, text }
  } catch {
    return { kind: controller.signal.aborted ? 'timeout' : 'network', status: 0, body: null, text: '' }
  } finally {
    if (timer !== null) {
      env.clearTimeout(timer)
    }
  }
}

const SECRETS = /<\?php|-----BEGIN .*PRIVATE KEY-----|\b(?:authorization|password|db_passwd|upgrade_csrf|session_salt|secret|token)\s*[:=]/i

/**
 * What went wrong, for the administrator: a sentence, and what the server printed when it shows no secret.
 *
 * @param {{kind: string, status: number, body: object|null, text: string}} answer
 * @returns {{text: string, excerpt: string}}
 */
export function explain (answer) {
  if (answer.body?.code === 'csrf_configuration') {
    return { text: 'TeamPass could not refresh its CSRF configuration. Check that PHP can read the configuration and write to its folder.', excerpt: '' }
  }
  const text = {
    timeout: 'The request timed out.',
    network: 'The server did not answer.',
    parse: 'The server did not send a valid answer.',
    ok: 'TeamPass reported an error.'
  }[answer.kind] ?? `The server refused the request (HTTP ${answer.status}).`
  const said = answer.body !== null
    ? typeof answer.body.diagnostic === 'string' ? answer.body.diagnostic : answer.body.error
    // Stray output or an error page, without any answer that follows
    : answer.text.split(/\r?\n\s*Stack trace:|\[\s*\{|^\s*\{/i, 1)[0]
  const excerpt = typeof said === 'string' && !SECRETS.test(said)
    ? said.replace(/[a-z0-9+/=_.-]{48,}/gi, '[redacted]').trim().slice(0, 400)
    : ''
  return { text, excerpt }
}
