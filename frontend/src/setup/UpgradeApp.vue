<script setup>
import { computed } from 'vue'
import { STEPS, isAddress, progress } from './flow.js'
import DialogTitle from '../frame/DialogTitle.vue'
import Checks from './Checks.vue'
import Command from './Command.vue'
import Finish from './Finish.vue'
import Frame from './Frame.vue'
import PasswordInput from './PasswordInput.vue'
import Progress from './Progress.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state

const DOCS = 'https://documentation.teampass.net/#/install'
const checksTitle = computed(() => {
  const count = state.checks?.blocking.length ?? 0
  return state.checks === null ? 'Checking the server' : count === 0 ? 'The server is ready' : count === 1 ? 'One thing to correct' : `${count} things to correct`
})
const bar = computed(() => progress(config.plan, state))
const runTitle = computed(() => state.stopped !== null ? 'The upgrade has stopped' : state.already ? 'This upgrade is already done' : state.done ? 'The database is up to date' : 'Upgrade in progress')
const runText = computed(() => {
  if (state.stopped !== null) {
    return `What was finished is kept.${state.maintenance ? ' TeamPass stays closed to the users.' : ''}`
  }
  if (state.already) {
    return 'The database is up to date. Go on to put TeamPass back in service.'
  }
  return state.done ? 'Read what follows before you go on.' : 'It can take several minutes, depending on the volume of data. ' + (config.legacy.codes
    ? 'Keep this page open until the end: it is the only one that receives the one-time codes of the users.'
    : 'If this page is closed, open it again and sign in: the upgrade goes on from where it stopped.')
})
</script>

<template>
  <Frame name="Upgrade" :version="config.to" :steps="STEPS" :screen="state.screen" :busy="state.busy || state.running">
    <Finish v-if="state.screen === 'finish'" :config="config" flow="upgrade" />

    <template v-else-if="state.screen === 'move'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">One step is missing before the upgrade</h1>
        <p class="mt-2">Your database is version {{ config.from }} and the files are version {{ config.to }}. Since 3.2.0, TeamPass keeps its files in <code>app/</code>, <code>public/</code> and <code>storage/</code>.</p>
      </header>
      <UCard as="section">
        <p class="mb-4">Move them with this script, on the server. See the <ULink :href="`${DOCS}/upgrade`" target="_blank" class="underline text-primary">upgrade guide</ULink>. If it has already been run, go on.</p>
        <Command id="copy-move" text="php migrate_3.2.x.php">
          <UButton id="moved" size="xl" class="min-h-11" @click="flow.goTo('login')">It is done, continue</UButton>
        </Command>
      </UCard>
    </template>

    <template v-else-if="state.screen === 'login'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">{{ config.from && config.from !== config.to ? `Upgrade from ${config.from} to ${config.to}` : `Upgrade to ${config.to}` }}</h1>
        <p class="mt-2">Confirm that you are an administrator of this instance. Nothing changes before the step “Upgrade”.</p>
      </header>
      <UAlert v-if="config.phpTooOld" color="error" variant="subtle" icon="i-lucide-circle-alert" :title="`PHP ${config.phpTooOld.wanted} or later is required`" :description="`This server runs PHP ${config.phpTooOld.current}. Upgrade PHP first.`" />
      <UCard as="section">
        <form id="sign-in" class="space-y-5" novalidate @submit.prevent="flow.signIn()">
          <UFormField label="Administrator login" name="login">
            <UInput id="login" v-model="state.login" name="login" size="xl" class="w-full" icon="i-lucide-user" autocomplete="username" autocapitalize="none" spellcheck="false" autofocus :readonly="state.busy" />
          </UFormField>
          <UFormField label="Password" name="pw">
            <PasswordInput id="pw" v-model="state.pw" autocomplete="current-password" :readonly="state.busy" />
          </UFormField>
          <UAlert v-if="state.error" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.excerpt || undefined" />
          <div class="flex flex-wrap gap-3">
            <UButton id="continue" type="submit" size="xl" class="min-h-11" :loading="state.busy">Continue</UButton>
            <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :to="`${DOCS}/upgrade`" target="_blank">Read the upgrade guide</UButton>
          </div>
        </form>
      </UCard>
      <UButton id="former-design" variant="link" color="neutral" class="px-0" icon="i-lucide-undo-2" :to="config.classicUrl" target="_self">Use the former assistant</UButton>
    </template>

    <template v-else-if="state.screen === 'check'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">{{ checksTitle }}</h1>
        <p v-if="state.checks" class="mt-2">{{ state.checks.blocking.length > 0 ? 'Only what needs your attention is shown.' : 'Everything the upgrade needs is in place.' }}</p>
      </header>
      <Checks :checks="state.checks" :busy="state.busy" :error="state.error" :next-php="config.nextPhp" work="upgrade" @check="flow.readServer()" />
      <UCard v-if="state.checks" as="section">
        <h2 class="text-lg font-semibold text-highlighted">Address of TeamPass</h2>
        <UFormField class="mt-3" label="Web address" name="url" help="Detected from your browser, and used for every link TeamPass writes. Change it if your users have another address." :error="isAddress(state.url) ? undefined : 'Enter a full address, with https:// or http://.'">
          <UInput id="url" v-model="state.url" type="url" size="xl" class="w-full" icon="i-lucide-globe" spellcheck="false" />
        </UFormField>
        <p class="mt-3 text-sm text-muted">The encryption key is kept in <code class="break-all">{{ state.secrets }}</code>, out of the web.</p>
      </UCard>
      <div class="flex flex-wrap gap-3">
        <UButton id="continue" size="xl" class="min-h-11" :disabled="state.checks === null || state.checks.blocking.length > 0 || state.busy || !isAddress(state.url)" @click="flow.goTo('backup')">Continue</UButton>
        <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :disabled="state.busy" @click="flow.goTo('login')">Back</UButton>
      </div>
    </template>

    <template v-else-if="state.screen === 'backup'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">Something to go back to</h1>
        <p class="mt-2">An upgrade changes the database. Keep a copy of the database and of the files before you start it.</p>
      </header>
      <UCard as="section">
        <h2 class="text-lg font-semibold text-highlighted">Backup of the database</h2>
        <UAlert v-if="state.dump" class="mt-3" color="success" variant="subtle" icon="i-lucide-circle-check" role="status" title="The database is saved" :description="state.dump" :ui="{ description: 'break-all' }" />
        <UButton v-else id="backup" size="xl" color="neutral" variant="outline" icon="i-lucide-database-backup" class="mt-3 min-h-11" :loading="state.busy" @click="flow.backup()">Save the database now</UButton>
        <UAlert v-if="state.error" class="mt-3" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.excerpt || undefined" />
        <p class="mt-4">Copy the TeamPass folder too, with <code>secrets/</code>: without its key, a backup of the database cannot be read.</p>
        <USeparator class="my-5" />
        <UCheckbox id="agreed" v-model="state.agreed" size="xl" label="I understand that TeamPass cannot be held responsible for any loss of data" description="Without a backup, there may be no way back from an upgrade that fails." />
      </UCard>
      <UCard as="section">
        <h2 class="text-lg font-semibold text-highlighted">During the upgrade</h2>
        <USwitch id="maintenance" v-model="state.maintenance" class="mt-3" size="xl" label="Close TeamPass to the users" description="Maintenance mode. It goes back to its present state at the end." />
        <UAlert v-if="!state.maintenance" class="mt-4" color="warning" variant="subtle" icon="i-lucide-triangle-alert" title="Something written at the same time can make the upgrade fail, or damage data." />
      </UCard>
      <UCard v-if="config.legacy.codes || config.legacy.utf8" as="section">
        <h2 class="text-lg font-semibold text-highlighted">Your version is an old one</h2>
        <p v-if="config.legacy.codes" class="mt-2">Every user will receive a <strong class="text-highlighted">one-time code</strong> by e-mail. Check that each account has a valid address.</p>
        <UCheckbox v-if="config.legacy.utf8" id="keep-tables" v-model="state.keepTables" class="mt-4" size="xl" label="Keep the present tables while the database is converted to UTF-8" description="They stay in the database, with the prefix old_." />
      </UCard>
      <div class="flex flex-wrap gap-3">
        <UButton id="start" size="xl" class="min-h-11" :disabled="!state.agreed || state.busy" @click="flow.start()">Start the upgrade</UButton>
        <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :disabled="state.busy" @click="flow.goTo('check')">Back</UButton>
      </div>
    </template>

    <template v-else>
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">{{ runTitle }}</h1>
        <p class="mt-2">{{ runText }}</p>
      </header>
      <Progress :bar="bar" name="Progress of the upgrade" :stopped="state.stopped !== null" :doing="state.running ? state.waiting ? 'The previous request is still running on the server.' : state.doing : ''">
        <UCard v-if="state.stopped" as="section" role="alert" variant="subtle" :ui="{ root: 'bg-error/10 ring-error/30' }">
          <h2 class="text-lg font-semibold text-highlighted">{{ state.stopped.title }}</h2>
          <p class="mt-1 mb-4 text-highlighted">{{ state.stopped.text }}</p>
          <Command v-if="state.stopped.excerpt" id="copy-error" :text="state.stopped.excerpt">
            <UButton id="resume" size="xl" class="min-h-11" @click="flow.resume()">{{ state.stopped.restart ? 'Check again' : 'Continue from where it stopped' }}</UButton>
            <UButton v-if="state.stopped.restart" id="restart" size="xl" color="neutral" variant="outline" class="min-h-11" @click="state.asking = true">Start again from the first script</UButton>
          </Command>
          <div v-else class="flex flex-wrap gap-3">
            <UButton id="resume" size="xl" class="min-h-11" @click="flow.resume()">{{ state.stopped.restart ? 'Check again' : 'Continue from where it stopped' }}</UButton>
            <UButton v-if="state.stopped.restart" id="restart" size="xl" color="neutral" variant="outline" class="min-h-11" @click="state.asking = true">Start again from the first script</UButton>
          </div>
          <div class="mt-3 flex flex-wrap gap-3">
            <UButton id="back-to-backup" color="neutral" variant="link" class="px-0 min-h-11" @click="flow.goTo('backup')">Back to the backup</UButton>
            <UButton id="sign-in-again" color="neutral" variant="link" class="px-0 min-h-11" @click="flow.goTo('login')">Sign in again</UButton>
          </div>
        </UCard>

        <UAlert v-for="(notice, index) in state.notices" :key="index" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="notice" />
        <UCard v-if="state.codes.length > 0" as="section">
          <h2 class="text-lg font-semibold text-highlighted">One-time codes of the users</h2>
          <p class="mt-1 mb-3">They are sent by e-mail. You can also give them yourself. They are shown only once.</p>
          <div class="overflow-x-auto">
            <table class="w-full text-start">
              <thead><tr class="border-b border-default"><th class="py-2 pe-4 text-start">Name</th><th class="py-2 pe-4 text-start">Login</th><th class="py-2 text-start">Code</th></tr></thead>
              <tbody><tr v-for="code in state.codes" :key="code.login" class="border-b border-default last:border-0"><td class="py-2 pe-4">{{ code.name }}</td><td class="py-2 pe-4">{{ code.login }}</td><td class="py-2"><code class="text-highlighted">{{ code.otp }}</code></td></tr></tbody>
            </table>
          </div>
        </UCard>
        <div v-if="state.done && !state.running" class="flex flex-wrap gap-3">
          <UButton id="finish" size="xl" class="min-h-11" @click="flow.finish()">Continue</UButton>
          <UButton v-if="state.already && state.checkpoint?.restartRevision" id="restart" size="xl" color="neutral" variant="outline" class="min-h-11" @click="state.asking = true">Run it again from the first script</UButton>
        </div>
      </Progress>

      <UModal v-model:open="state.asking" title="Start again from the first script?" description="The scripts that have already been run will be run again.">
        <template #title><DialogTitle icon="i-lucide-rotate-ccw" tone="error">Start again from the first script?</DialogTitle></template>
        <template #body>
          <p>If you are not sure of the state of the database, put your backup back first.</p>
        </template>
        <template #footer>
          <UButton id="restart-cancel" size="xl" color="neutral" variant="outline" autofocus @click="state.asking = false">Cancel</UButton>
          <UButton id="restart-confirm" size="xl" color="error" @click="flow.restart()">Start again</UButton>
        </template>
      </UModal>
    </template>
  </Frame>
</template>
