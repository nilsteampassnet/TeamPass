<script setup>
import { computed } from 'vue'
import Command from './Command.vue'
import Frame from './Frame.vue'
import PasswordInput from './PasswordInput.vue'
import Rows from './Rows.vue'
import { RECOVERY_STEPS, recoveryError, recoveryRows, recoveryView } from './recovery.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const DOCS = 'https://documentation.teampass.net/#'

const view = computed(() => state.job ? recoveryView(state.job, config, state) : null)
const screen = computed(() => state.screen === 'job' ? view.value.screen : state.screen)
const rows = computed(() => recoveryRows(state.job))
const failure = computed(() => state.job.error ? recoveryError(state.job.error) : null)
const restore = computed(() => {
  const { status } = state.job
  if (status === 'failed') {
    return { title: 'The restoration has stopped', say: 'Nothing was published. Correct the cause, then start again with another empty database.' }
  }
  if (status === 'verifying' && state.job.error) {
    return { title: 'The check of the encryption has stopped', say: 'What was checked is kept. Run the same command again: the database is not imported twice.' }
  }
  return status === 'prepared'
    ? { title: 'Put the data back', say: 'The files are good and the database is empty. This command imports the database, upgrades it if needed, and checks the encryption.' }
    : { title: 'Restoration in progress', say: 'Let the command finish in the terminal. This page follows it.' }
})
const publish = computed(() => view.value.cleaning
  ? { title: 'One thing is left to clean', say: 'The instance is published, but its temporary files could not all be removed. Correct what the terminal says, then run this command again.' }
  : state.job.status === 'activating'
    ? { title: 'Publication in progress', say: 'If the command has stopped, correct what the terminal says, then run it again. The database is not imported twice.' }
    : { title: 'Publish the instance', say: 'The database is verified. This command puts the documents, the configuration and the original key in place. TeamPass stays closed until the last step.' })
const pick = (source, event) => { source.file = event.target.files[0] ?? null }
const reload = () => window.location.reload()
</script>

<template>
  <Frame name="Restoration" :version="config.version" :steps="RECOVERY_STEPS" :screen="screen" :busy="state.busy && state.screen !== 'job'">
    <template v-if="state.screen === 'closed'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">TeamPass is already installed here</h1>
        <p class="mt-2">A backup is restored on new files, never installed, with an empty database.</p>
      </header>
      <UButton id="open-teampass" size="xl" class="min-h-11" to="../index.php" target="_self">Open TeamPass</UButton>
    </template>

    <template v-else-if="state.gone">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">This restoration no longer exists</h1>
        <p class="mt-2">Its temporary files were removed from the server. Its database was not changed: if the import had begun, start again with another empty one.</p>
      </header>
      <UButton id="start-again" size="xl" class="min-h-11" @click="reload()">Start again</UButton>
    </template>

    <template v-else-if="state.screen === 'code'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">Allow the restoration</h1>
        <p class="mt-2">Only someone who can use the terminal of this server may restore a backup here.</p>
      </header>
      <UAlert v-if="!config.secure" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" title="This connection is not protected" description="Open this page with HTTPS, or through an SSH tunnel to this server: passwords will be sent." />
      <UCard as="section">
        <h2 class="text-lg font-semibold text-highlighted">1. Run this command on the server</h2>
        <p v-if="config.windows" class="mt-1 mb-4">Use PowerShell, with the Windows identity that runs PHP: see the service of Apache, or the application pool of IIS. Another administrator account does not suit.</p>
        <p v-else-if="config.account" class="mt-1 mb-4">Keep <code>sudo -u</code>: PHP runs as <strong class="text-highlighted">{{ config.account }}</strong>, and could not read files created by root.</p>
        <p v-else class="mt-1 mb-4">Replace <code>PHP_SERVICE_ACCOUNT</code> with the account that runs PHP: usually <code>www-data</code> on Debian and Ubuntu, <code>apache</code> on RHEL, Rocky and AlmaLinux, <code>wwwrun</code> on SUSE.</p>
        <Command id="copy-enable" :text="`${config.command} --enable`" />
      </UCard>
      <UCard as="section">
        <h2 class="text-lg font-semibold text-highlighted">2. Enter its code</h2>
        <form class="mt-3 space-y-5" novalidate @submit.prevent="flow.unlock()">
          <UFormField label="Code" name="operator" help="It is valid for one hour."><PasswordInput id="operator" v-model="state.operator" autocomplete="off" :readonly="state.busy" /></UFormField>
          <UAlert v-if="state.error" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.code || undefined" />
          <div class="flex flex-wrap gap-3">
            <UButton id="continue" type="submit" size="xl" class="min-h-11" :disabled="!config.secure" :loading="state.busy">Continue</UButton>
            <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" to="install.php" target="_self">Back</UButton>
          </div>
        </form>
      </UCard>
      <UButton id="former-design" variant="link" color="neutral" class="px-0" icon="i-lucide-undo-2" to="recovery.php?ui=classic" target="_self">Use the former assistant</UButton>
    </template>

    <template v-else-if="state.screen === 'kit'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">The backup and its destination</h1>
        <p class="mt-2">The two files and the database are checked before anything is written.</p>
      </header>
      <form class="space-y-6" novalidate @submit.prevent="flow.prepare()">
        <div class="grid md:grid-cols-2 gap-6">
          <UCard as="section">
            <h2 class="text-lg font-semibold text-highlighted">Full backup</h2>
            <UFormField class="mt-3" label="File .tpbackup" name="backup"><input id="backup" type="file" accept=".tpbackup" class="block w-full min-h-11 rounded-md border border-accented p-2 text-highlighted cursor-pointer disabled:cursor-not-allowed disabled:opacity-75" :disabled="state.busy || state.backup.server !== ''" @change="pick(state.backup, $event)"></UFormField>
            <UFormField class="mt-4" label="Encryption key" name="backup_password" help="Leave it empty to use the key of the Recovery Package."><PasswordInput id="backup_password" v-model="state.backup.password" autocomplete="off" :readonly="state.busy" /></UFormField>
          </UCard>
          <UCard as="section">
            <h2 class="text-lg font-semibold text-highlighted">Recovery Package</h2>
            <UFormField class="mt-3" label="File .tprecovery" name="kit"><input id="kit" type="file" accept=".tprecovery" class="block w-full min-h-11 rounded-md border border-accented p-2 text-highlighted cursor-pointer disabled:cursor-not-allowed disabled:opacity-75" :disabled="state.busy || state.kit.server !== ''" @change="pick(state.kit, $event)"></UFormField>
            <UFormField class="mt-4" label="Passphrase" name="kit_password"><PasswordInput id="kit_password" v-model="state.kit.password" autocomplete="off" :readonly="state.busy" /></UFormField>
          </UCard>
        </div>
        <UCard as="section" :ui="{ body: 'py-1 sm:py-1' }">
          <UAccordion :items="[{ label: 'Files too large for the browser?', value: 'incoming', slot: 'incoming' }]" :unmount-on-hide="false" :ui="{ trigger: 'text-base min-h-11' }">
            <template #incoming>
              <p>Put them in <code>storage/recovery/incoming/</code> on the server, readable by PHP only, then give their names.<template v-if="config.limits.file > 0"> This server accepts files up to {{ Math.floor(config.limits.file / 1048576) }} MB.</template></p>
              <div class="grid sm:grid-cols-2 gap-5 my-4">
                <UFormField label="Name of the backup" name="backup_server"><UInput id="backup_server" v-model="state.backup.server" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
                <UFormField label="Name of the Recovery Package" name="kit_server"><UInput id="kit_server" v-model="state.kit.server" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
              </div>
            </template>
          </UAccordion>
        </UCard>
        <UCard as="section">
          <h2 class="text-lg font-semibold text-highlighted">Empty database to fill</h2>
          <div class="mt-3 grid sm:grid-cols-2 gap-5">
            <UFormField label="Server" name="host"><UInput id="host" v-model="state.target.host" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Port" name="port"><UInput id="port" v-model="state.target.port" size="xl" class="w-full" inputmode="numeric" autocomplete="off" :readonly="state.busy" /></UFormField>
            <UFormField label="Name of the database" name="database" class="sm:col-span-2"><UInput id="database" v-model="state.target.database" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Login" name="user"><UInput id="user" v-model="state.target.user" size="xl" class="w-full" autocomplete="off" autocapitalize="none" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Password" name="password"><PasswordInput id="password" v-model="state.target.password" autocomplete="off" :readonly="state.busy" /></UFormField>
            <UFormField label="Web address of the restored instance" name="url" class="sm:col-span-2" help="It starts with https://."><UInput id="url" v-model="state.target.url" type="url" size="xl" class="w-full" icon="i-lucide-globe" spellcheck="false" :readonly="state.busy" /></UFormField>
          </div>
        </UCard>
        <UAlert v-if="state.error" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.code || undefined" :ui="{ title: 'whitespace-pre-line' }" />
        <div class="flex flex-wrap items-center gap-3">
          <UButton id="continue" type="submit" size="xl" class="min-h-11" :disabled="!config.secure" :loading="state.busy">Check and prepare</UButton>
          <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :disabled="state.busy" @click="flow.back()">Back</UButton>
          <span v-if="state.busy" role="status" class="text-sm text-muted">Sending and checking the files…</span>
        </div>
      </form>
    </template>

    <template v-else>
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">{{ screen === 'restore' ? restore.title : screen === 'publish' ? publish.title : view.final ? 'TeamPass is restored' : 'Put TeamPass back in service' }}</h1>
        <p v-if="screen !== 'finish'" class="mt-2">{{ screen === 'restore' ? restore.say : publish.say }}</p>
        <p v-else-if="view.final" class="mt-2">Three things are left. Keep this page open, without loading it again: the first one removes it from the server.</p>
        <p v-else class="mt-2">The files, the configuration and the original key are in place. TeamPass opens after these two steps.</p>
      </header>

      <UAlert v-if="state.error" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.code || undefined" />
      <UAlert v-if="failure" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="failure.text" :description="failure.code" />

      <!-- Encryption: said before the publication, and again at the end -->
      <UAlert v-if="view.encryption?.missing_tp_sharekeys > 0 && screen !== 'restore'" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="view.encryption.missing_tp_sharekeys === 1 ? 'One password could not be checked' : `${view.encryption.missing_tp_sharekeys} passwords could not be checked`" description="TeamPass has no key of its own to check it, which happens with old personal items. The keys of the users are kept. Once TeamPass is open, look at the repair of the shared keys in Tools, and at the repair of the personal items with their owners." :ui="{ description: 'text-default opacity-100' }" />
      <UAlert v-if="view.badKey" color="warning" variant="subtle" icon="i-lucide-triangle-alert" title="The internal key of TeamPass cannot be used" description="The encryption key is the right one, but no password could be checked with the internal key. The keys of the users are kept, and may still open their passwords. Once TeamPass is open, look at the repair of this key in Tools." :ui="{ description: 'text-default opacity-100' }" />

      <template v-if="screen !== 'finish'">
        <UCard v-if="view.command || view.askKey" as="section">
          <UCheckbox v-if="view.askKey" id="accept-key" v-model="state.acceptKey" size="xl" label="I understand that the passwords could not be checked, and I want to publish this instance" description="Your choice is recorded." />
          <div v-if="view.command" :class="view.askKey && 'mt-5'">
            <p class="mb-3">Run this command on the server. This page goes on by itself when it has finished.</p>
            <Command id="copy-command" :text="view.command"><UButton id="refresh" size="xl" class="min-h-11" @click="flow.refresh()">Refresh</UButton></Command>
            <p v-if="state.job.error === 'RECOVERY_CRYPTO_VERIFICATION_TIMEOUT'" class="mt-3 text-sm text-muted">Add <code>--verification-timeout=3600</code> to give more time to each part.</p>
          </div>
        </UCard>
        <Rows v-if="screen === 'restore'" :rows="rows" />
        <UCard v-if="view.discard && view.stopped" as="section">
          <h2 class="text-lg font-semibold text-highlighted">Give up this restoration</h2>
          <p class="mt-1 mb-4">Until then, its temporary files stay on the server, with the password of the database and the encryption key. This command removes them. It does not empty the database.</p>
          <Command id="copy-discard" :text="view.discard" />
        </UCard>
        <UCollapsible v-else-if="view.discard">
          <UButton id="give-up" color="neutral" variant="link" class="px-0 min-h-11" trailing-icon="i-lucide-chevron-down">Give up this restoration</UButton>
          <template #content>
            <p class="mb-3">Stop the command that is running, if any. This one removes the temporary files, with the password of the database and the encryption key. It does not empty the database.</p>
            <Command id="copy-discard" :text="view.discard" />
          </template>
        </UCollapsible>
      </template>

      <template v-else-if="!view.final">
        <UCard as="section">
          <h2 class="text-lg font-semibold text-highlighted">1. Tighten the permissions of the files</h2>
          <p class="mt-1">PHP needs to read the code, the configuration and the encryption key, and to write only the data of TeamPass.</p>
          <div class="mt-4" role="status">
            <UAlert v-if="state.job.permissions?.status === 'passed'" color="success" variant="subtle" icon="i-lucide-circle-check" title="The permissions are right." />
            <UAlert v-else-if="view.askReview" color="warning" variant="subtle" icon="i-lucide-triangle-alert" title="This server cannot be checked automatically" description="Review the service accounts, the permissions and the access lists yourself. In a container, keep the entry point and the volumes of the image." />
            <UAlert v-else-if="view.phase === 'rights' && (view.issues || view.byHand)" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="`${view.issues} to correct`" />
          </div>
          <UCheckbox v-if="view.askReview" id="reviewed" v-model="state.reviewed" class="mt-4" size="xl" label="I have reviewed the permissions myself" description="This is recorded as your own review, not as a successful check." />
          <p v-if="view.byHand" class="mt-4">No commands can be proposed for this server. Follow the <ULink :href="`${DOCS}/install/file-permissions`" target="_blank" class="underline text-primary">guide of the permissions</ULink>, then check again with this command.</p>
          <div v-if="view.phase === 'rights'" class="mt-4">
            <p v-if="view.issues && !view.byHand" class="mb-3">Run this block on the server, as an administrator. It corrects the permissions, then checks them again. TeamPass shows it and never runs it.</p>
            <p v-else-if="!view.byHand" class="mb-3">The permissions are not checked yet. Run this command on the server.</p>
            <Command id="copy-command" :text="view.command || view.recheck"><UButton id="refresh" size="xl" class="min-h-11" @click="flow.refresh()">Refresh</UButton></Command>
          </div>
        </UCard>
        <UCard as="section">
          <h2 class="text-lg font-semibold text-highlighted">2. Open TeamPass</h2>
          <template v-if="view.phase === 'resume' && view.command">
            <p class="mt-1 mb-4">This command checks the permissions one last time, then ends the maintenance mode. Leave the scheduled tasks stopped for now.</p>
            <Command id="copy-command" :text="view.command"><UButton id="refresh" size="xl" class="min-h-11" @click="flow.refresh()">Refresh</UButton></Command>
          </template>
          <p v-else class="mt-1 text-muted">The command is shown once the permissions are confirmed.</p>
        </UCard>
      </template>

      <template v-else>
        <UAlert v-if="state.job.maintenance_enabled" color="warning" variant="subtle" icon="i-lucide-triangle-alert" title="The maintenance mode is on" description="It was turned on separately, so it was not changed. Look at it in the settings." />
        <UCard as="section">
          <h2 class="text-lg font-semibold text-highlighted">1. Remove the assistant</h2>
          <p class="mt-1 mb-4">An administrator cannot sign in before that.</p>
          <Command v-if="view.cleanup" id="copy-cleanup" :text="view.cleanup" />
          <p v-else>No command can be proposed for this server. Remove <code>public/install</code> yourself.</p>
          <p class="mt-4">Keep the backup and the Recovery Package in a safe place, out of this server. Then remove their copies in <code>storage/recovery/incoming/</code>, and any request file that holds a password.</p>
        </UCard>
        <UCard as="section">
          <h2 class="text-lg font-semibold text-highlighted">2. Check that everything is there</h2>
          <p class="mt-1">Sign in as an administrator, then as a user. Open a password, a personal folder and a document, and look at the rights of a manager and of a read-only user. Try the second factor and the external sign-in, if you use them.</p>
          <UButton id="open-teampass" size="xl" class="mt-4 min-h-11" to="../index.php" target="_blank">Open TeamPass</UButton>
          <p class="mt-4 text-sm text-muted">The browser extensions need a new token, the devices must be paired again, and the offline clients need a full synchronization. The passwords changed on other servers since the backup are not in it.</p>
        </UCard>
        <UCard as="section">
          <h2 class="text-lg font-semibold text-highlighted">3. Schedule the background tasks again</h2>
          <template v-if="config.scheduler.entry">
            <p class="mt-1 mb-3">Open the crontab of the account that runs PHP:</p>
            <Command id="copy-cron-edit" :text="config.scheduler.edit" />
            <p class="mt-5 mb-3">Add this line, only once, and keep the others:</p>
            <Command id="copy-cron-entry" :text="config.scheduler.entry" />
            <template v-if="config.cronService"><p class="mt-5 mb-3">Check that the cron service runs:</p><Command id="copy-cron-service" :text="config.cronService" /></template>
            <p v-else class="mt-4">Check that the cron service of this server runs.</p>
          </template>
          <template v-else-if="config.scheduler.program">
            <p class="mt-1 mb-3">In the Windows Task Scheduler, create one task that runs every minute with the identity of PHP. Its program:</p>
            <Command id="copy-task-program" :text="config.scheduler.program" />
            <p class="mt-5 mb-3">Its arguments:</p>
            <Command id="copy-task-arguments" :text="config.scheduler.arguments" />
          </template>
          <p v-else class="mt-1">Run <code>app/sources/scheduler.php</code> every minute, with the account of PHP.</p>
          <p class="mt-4">The scheduled backups and the rotation of the Linux passwords stay off until you turn them on again. After a minute, look at the last run in the <ULink :href="`${DOCS}/manage/tasks`" target="_blank" class="underline text-primary">tasks page</ULink>.</p>
        </UCard>
      </template>
    </template>
  </Frame>
</template>
