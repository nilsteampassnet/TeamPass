/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2027 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { join } = require('node:path')
const { pathToFileURL } = require('node:url')
const { test } = require('node:test')
const { runInNewContext } = require('node:vm')

// Decisions of the page of the backups (frontend/src/admin/backups.js) and the values typed in its rules
const from = name => import(pathToFileURL(join(__dirname, '../../frontend/src/admin', name)).href)
const component = name => readFileSync(join(__dirname, '../../frontend/src/admin', name + '.vue'), 'utf8')

test('Back up now and both shortcuts open the manual form, leaving the scheduled task explicit', () => {
  const page = component('Backups')
  assert.match(page, /id="backup-now"[^>]*@click="byHand = true"/)
  for (const name of ['App', 'Keys']) {
    assert.match(component(name), /'backups', (?:\{\}, )?\{ run: true \}/, name)
  }
  assert.match(page, /if \(state\.wish\.run\) byHand\.value = true/)
  assert.match(page, /<BackupByHand[^>]*v-model:open="byHand"[^>]*@made="files\.refresh\('hand'\)"/)
  assert.match(component('BackupByHand'), /askFormer\('onthefly_backup',/)
  assert.match(page, /id="backup-scheduled"[^>]*start\('scheduled_run_now'\)/)
  assert.match(component('Tasks'), /backup\.value\.start\('scheduled_run_now'\)/)
  assert.match(page, /id="copy-now"[^>]*start\('externalized_run_now'\)/)
})

test('a manual backup waits for a key and the connected users check, preserving the key as entered', async () => {
  const { manualBackupRequest, LISTS } = await from('backups.js')
  const key = '  R&D O\'Brien "key" <test>  '
  assert.equal(manualBackupRequest('   ', '', false, []), null)
  assert.equal(manualBackupRequest(key, '', false, null), null)
  assert.equal(manualBackupRequest(key, '', false, [{ id: 2 }]), null)
  assert.deepEqual(manualBackupRequest(key, 'Before import', true, []), {
    encryptionKey: key, comment: 'Before import', include_documents: 1
  })
  assert.deepEqual(manualBackupRequest('0', '', false, []), { encryptionKey: '0', comment: '', include_documents: 0 })
  assert.equal(LISTS.hand.read, 'onthefly_list_backups')
})

test('the manual form suggests the instance key only for the current opening and respects edits', async () => {
  const { manualBackupRequest } = await from('backups.js')
  const reads = []
  const flow = {
    read: (type, data, url) => new Promise(resolve => reads.push({ type, url, resolve }))
  }
  // Drive the dialog watcher and its cleanup, including replies that arrive out of order.
  let changed, cleanup
  const setup = component('BackupByHand').split('<script setup>')[1].split('</script>')[0]
  const { key, people, request } = runInNewContext(setup.replace(/^import .+$/gm, '') + '\n;({ key, people, request })', {
    ref: value => ({ value }), computed: get => ({ get value () { return get() } }),
    defineProps: () => ({ flow }), defineEmits: () => () => {}, defineModel: () => ({ value: false }),
    watch: (_, callback) => { changed = callback }, manualBackupRequest
  })
  const open = value => {
    cleanup?.()
    return changed(value, !value, fn => { cleanup = fn })
  }
  assert.equal(reads.length, 0)
  const first = open(true)
  assert.equal(reads.length, 1)
  assert.equal(reads[0].type, 'copy_instance_key')
  assert.equal(reads[0].url, 'sources/backups.queries.php')
  people.value = []
  assert.equal(request.value, null)
  reads[0].resolve({ instanceKey: 'first' })
  await first
  assert.equal(request.value.encryptionKey, 'first')
  await open(false)
  assert.equal(key.value, '')

  const stale = open(true)
  await open(false)
  const next = open(true)
  reads[1].resolve({ instanceKey: 'stale' })
  await stale
  reads[2].resolve({ instanceKey: 'current' })
  await next
  assert.equal(key.value, 'current')
  for (const edit of ['my own key', '']) {
    await open(false)
    const loading = open(true)
    key.value = edit
    reads.at(-1).resolve({ instanceKey: 'late' })
    await loading
    assert.equal(key.value, edit)
  }
  await open(false)
  const failed = open(true)
  reads.at(-1).resolve(null)
  await failed
  people.value = []
  assert.equal(request.value, null)
  key.value = 'custom'
  assert.equal(request.value.encryptionKey, 'custom')
})

test('a second click cannot replace a scheduled backup with an external copy while users are checked', async () => {
  const sent = []
  let answer
  const waiting = new Promise(resolve => { answer = resolve })
  const flow = { others: () => waiting, askFormer: async type => { sent.push(type); return true } }
  // Run the exposed action without mounting the slideover.
  const setup = component('StartBackup').split('<script setup>')[1].split('</script>')[0]
  const { start } = runInNewContext(setup.replace(/^import .+$/gm, ''), {
    ref: value => ({ value }), defineProps: () => ({ flow, state: { busy: '' } }),
    defineEmits: () => () => {}, defineExpose: actions => actions
  })
  const first = start('scheduled_run_now')
  const second = start('externalized_run_now')
  answer([])
  await Promise.all([first, second])
  assert.deepEqual(sent, ['scheduled_run_now'])
  await start('externalized_run_now')
  assert.deepEqual(sent, ['scheduled_run_now', 'externalized_run_now'])
})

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
