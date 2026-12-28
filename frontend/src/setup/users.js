// Keys of the users of an instance older than 3.0 (upgrade_run_3.0.0_users.php). The server only
// accepts this order: every account, then for each one its items, logs, fields, suggestions and
// files by batches, then one e-mail each.

const KEYS = { step2: 'items', step3: 'logs', step4: 'fields', step5: 'suggestions', step6: 'files' }
const utf8 = text => unescape(encodeURIComponent(text))

/**
 * @param {object} options
 * @param {function(object): Promise<object|null>} options.send Sends one step; null when it failed
 * @param {{encode: function(string): string, decode: function(string): string}} options.base64
 * @param {number} options.batch Objects treated by one request
 * @param {string} options.info Credentials of the administrator, as the server gave them
 * @param {function(string): void} options.tell Current step, in words
 * @param {function(object[]): void} options.codes Receives the one-time codes, before the e-mails
 * @returns {Promise<boolean>} Every user has been treated
 */
export async function migrateUsers ({ send, base64, batch, info, tell, codes }) {
  const step = (name, number, start, user, created, first) => send({
    step: name,
    number,
    userInfo: base64.encode(utf8(JSON.stringify(user))),
    start,
    count_in_loop: batch,
    info,
    extra: created ? 'all_users_created' : '',
    tp_user_done: first ? 0 : 1
  })

  // 1. A pair of keys for each account that has none
  tell('Creating the keys of the users')
  const users = []
  let answer = await step('step1', '', 0, '', false, true)
  const rest = answer?.rest ? JSON.parse(base64.decode(answer.rest)) : []
  while (answer !== null && answer.finish !== '1' && answer.next === 'step1') {
    if (answer.data !== '') {
      users.push(JSON.parse(base64.decode(answer.data)))
    }
    answer = rest.length > 0
      ? await step('step1', rest.shift(), 0, '', false, false)
      : await step('step1', 'end', 0, '', true, false)
  }
  if (answer === null) {
    return false
  }
  if (answer.finish === '1' || users.length === 0) {
    return true
  }

  // 2. What each one can read, encrypted for its new key
  for (const [index, { id, otp, public_key, private_key, login, name, lastname }] of users.entries()) {
    const user = { id, otp, public_key, private_key, login, name: utf8(String(name)), lastname: utf8(String(lastname)) }
    let current = 'step2'
    let start = 0
    while (current !== 'nextUser') {
      tell(`User ${index + 1} of ${users.length}: ${KEYS[current] ?? current}, from ${start}`)
      answer = await step(current, index, start, user, false, false)
      if (answer === null) {
        return false
      }
      if (answer.finish === '1') {
        return true
      }
      start = answer.next === current ? start + batch : 0
      current = answer.next
    }
  }

  // 3. The codes for the first sign-in
  if (users.length > 1 || users[0].login !== 'TP') {
    codes(users.map(({ login, name, lastname, otp }) => ({ login, name: `${name ?? ''} ${lastname ?? ''}`.trim(), otp })))
  }
  for (const [index, { id, otp }] of users.entries()) {
    tell(`Sending the codes by e-mail: ${index + 1} of ${users.length}`)
    answer = await send({ step: 'send_pwd_by_email', userInfo: base64.encode(JSON.stringify({ id, otp })) })
    if (answer === null || answer.finish !== '1') {
      return false
    }
  }
  return true
}
