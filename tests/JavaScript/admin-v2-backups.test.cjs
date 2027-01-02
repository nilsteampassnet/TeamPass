const assert = require('node:assert/strict')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')

// Decisions of the page of the backups (frontend/src/admin/backups.js) and the values typed in its rules
const from = name => import(pathToFileURL(join(__dirname, '../../frontend/src/admin', name)).href)
const settings = {
  enabled: 1, run_after_scheduled: 1, schedule_enabled: 0, schedule_frequency: 'daily', schedule_time: '02:00', schedule_dow: 1, schedule_dom: 1,
  destination_type: 'sftp', target_dir: '/copies', backup_format: 'tpbackup', include_documents: 1, retention_days: 30, retention_count: 10, retry_attempts: 3, retry_delay_seconds: 5,
  sftp: { host: 'far', port: 2222, host_key_sha256: 'SHA256:x', username: 'me', auth_type: 'private_key', has_password: false, has_private_key: true, has_private_key_passphrase: false },
  webdav: { url: '', username: '', has_password: false, allow_http: 0 },
  s3: { endpoint: '', region: '', bucket: '', access_key: '', has_secret_key: false, path_style: 1 }
}

test('saving the place keeps the rest, and never invents a secret', async () => {
  const { keptSecrets, placeForm, placeRequest } = await from('backups.js')
  const sent = placeRequest(settings, placeForm(settings), true)
  assert.equal(sent.retention_count, 10)
  assert.equal(sent.run_after_scheduled, 1)
  assert.equal(sent.sftp_port, '2222')
  assert.equal(sent.sftp_private_key, '')
  assert.equal(sent.enabled, 1)
  assert.equal(placeRequest(settings, placeForm(settings), false).enabled, 0)
  assert.deepEqual(keptSecrets(settings), ['sftp_private_key'])
})

test('a file sent keeps the level of its database, and nothing else of its name', async () => {
  const { sentName } = await from('backups.js')
  assert.equal(sentName('scheduled-1798347481-abc-sl1798122107.sql', 'r'), 'r-sl1798122107.sql')
  assert.equal(sentName('../my backup.TPBACKUP', 'r'), 'r.tpbackup')
  assert.equal(sentName('photo.png', 'r'), null)
  assert.equal(sentName('sql', 'r'), null)
})

test('each source of a restore sends its key where the server reads it', async () => {
  const { copyOf, restoreRequest } = await from('backups.js')
  assert.deepEqual(restoreRequest({ list: 'scheduled', name: 'a' }, ''), { serverScope: 'scheduled', serverFile: 'a', overrideKey: '' })
  assert.deepEqual(restoreRequest({ list: 'hand', name: 'a' }, 'k'), { serverScope: '', serverFile: 'a', encryptionKey: 'k' })
  assert.deepEqual(restoreRequest({ list: '', name: '', operation: 7 }, 'k'), { operation_id: 7, encryptionKey: 'k' })
  assert.equal(copyOf('scheduled-1-scheduled-2'), 'externalized-1-scheduled-2')
})

test('a backup says what its restore verification found, and the other lists say nothing', async () => {
  const { proofOf } = await from('backups.js')
  const texts = { pilot_verify_ok: 'Verified on #at#', pilot_verify_failed: 'Failed on #at#. #why#', pilot_verify_pending: 'Running', pilot_verify_none: 'Not verified' }
  const when = seconds => 'day ' + seconds
  assert.equal(proofOf({ name: 'by-hand.sql' }, texts, when), null)
  assert.deepEqual(proofOf({ verification: { state: 'ok', at: 5, why: '' } }, texts, when), { state: 'ok', icon: 'i-lucide-shield-check', tone: 'text-success', line: 'Verified on day 5' })
  assert.equal(proofOf({ verification: { state: 'failed', at: 5, why: 'Tables are missing.' } }, texts, when).line, 'Failed on day 5. Tables are missing.')
  assert.equal(proofOf({ verification: { state: 'pending', at: 0 } }, texts, when).line, 'Running')
  // A state this page does not know is never shown as a success
  assert.equal(proofOf({ verification: { state: 'later', at: 5 } }, texts, when).state, 'none')
})

test('a day is only said with the rhythm it belongs to', async () => {
  const { isSaid } = await from('pages.js')
  const rule = { knobs: { often: {}, dow: { with: { often: 'weekly' } } } }
  assert.equal(isSaid(rule, { knobs: { often: 'weekly' } }, 'dow'), true)
  assert.equal(isSaid(rule, { knobs: { often: 'daily' } }, 'dow'), false)
  assert.equal(isSaid(rule, { knobs: { often: 'daily' } }, 'often'), true)
})
