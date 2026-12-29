<script setup>
import { computed } from 'vue'
import Checks from './Checks.vue'
import Command from './Command.vue'
import Finish from './Finish.vue'
import Frame from './Frame.vue'
import PasswordInput from './PasswordInput.vue'
import Progress from './Progress.vue'
import { INSTALL_STEPS, installPlan, installProgress, passwordRules } from './install.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const DOCS = 'https://documentation.teampass.net/#'

const checksTitle = computed(() => {
  const count = state.checks?.blocking.length ?? 0
  return state.checks === null ? state.busy ? 'Checking the server' : 'The server is not checked yet' : count === 0 ? 'The server is ready' : count === 1 ? 'One thing to correct' : `${count} things to correct`
})
const rules = computed(() => passwordRules(state.admin))
const plan = config.actions ? installPlan(config.actions) : []
const bar = computed(() => installProgress(plan, state))
const runTitle = computed(() => state.stopped ? 'The installation has stopped' : state.finished ? 'TeamPass is installed' : 'Installation in progress')
const runText = computed(() => state.stopped
  ? 'What was finished is kept. Correct the cause, then try again: the installation goes on from there.'
  : state.finished ? 'Read what follows before you go on.' : 'Keep this page open until the end.')
</script>

<template>
  <Frame name="Installation" :version="config.version" :steps="INSTALL_STEPS" :screen="state.screen" :busy="state.busy || state.running">
    <Finish v-if="state.screen === 'finish'" :config="config" flow="install" />

    <template v-else-if="state.screen === 'closed'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">TeamPass is already installed here</h1>
        <p class="mt-2">The installation assistant is closed to protect your data: a new encryption key would make it unreadable.</p>
      </header>
      <UCard as="section">
        <ul class="space-y-3">
          <li><strong class="text-highlighted">To use TeamPass</strong>: open the sign-in page.</li>
          <li><strong class="text-highlighted">To upgrade it</strong>: use the <ULink href="upgrade.php" class="underline text-primary">upgrade assistant</ULink>.</li>
          <li><strong class="text-highlighted">To move it from another server</strong>: follow the <ULink :href="`${DOCS}/misc/troubleshooting?id=migrating-teampass-to-another-environment`" target="_blank" class="underline text-primary">migration guide</ULink>.</li>
          <li><strong class="text-highlighted">To install it again from scratch</strong>: remove <code>app/config/settings.php</code> first, then load this page again. The present data will be lost.</li>
        </ul>
        <UButton id="open-teampass" size="xl" class="mt-5 min-h-11" to="../index.php" target="_self">Open TeamPass</UButton>
      </UCard>
    </template>

    <template v-else-if="state.screen === 'home'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">Welcome to TeamPass</h1>
        <p class="mt-2">There is no installation on this server yet. What do you want to do?</p>
      </header>
      <div class="grid sm:grid-cols-2 gap-4">
        <button id="install" type="button" class="flex flex-col gap-2 rounded-lg bg-primary text-inverted p-5 text-start cursor-pointer hover:bg-primary/90 focus-visible:outline-2 outline-offset-2 outline-primary" @click="flow.begin()">
          <UIcon name="i-lucide-server" class="size-6" /><strong class="text-lg">Install TeamPass</strong><span>Create a new instance, with its administrator.</span>
        </button>
        <a id="restore" href="recovery.php" class="flex flex-col gap-2 rounded-lg bg-default ring ring-default p-5 hover:bg-elevated focus-visible:outline-2 outline-offset-2 outline-primary">
          <UIcon name="i-lucide-archive-restore" class="size-6 text-primary" /><strong class="text-lg text-highlighted">Restore a backup</strong><span>Get an instance back from its full backup and its Recovery Package.</span>
        </a>
      </div>
      <UCard as="section">
        <h2 class="text-lg font-semibold text-highlighted">What you need</h2>
        <ul class="mt-2 list-disc ps-5 space-y-1">
          <li>all the files of the release on the server;</li>
          <li>an empty database, on MySQL {{ config.minMysql }} or MariaDB {{ config.minMariadb }} at least, and its account;</li>
          <li>a terminal on the server, to set the permissions of the files.</li>
        </ul>
      </UCard>
      <p class="text-sm text-muted">TeamPass is distributed under the <ULink href="https://spdx.org/licenses/GPL-3.0-only.html#licenseText" target="_blank" class="underline text-primary">GNU General Public License version 3</ULink>.</p>
      <UButton id="former-design" variant="link" color="neutral" class="px-0" icon="i-lucide-undo-2" to="install.php?ui=classic" target="_self">Use the former assistant</UButton>
    </template>

    <template v-else-if="state.screen === 'check'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">{{ checksTitle }}</h1>
        <p v-if="state.checks" class="mt-2">{{ state.checks.blocking.length > 0 ? 'Only what needs your attention is shown.' : 'Everything TeamPass needs is in place.' }}</p>
      </header>
      <Checks :checks="state.checks" :busy="state.busy" :error="state.error" :next-php="config.nextPhp" work="installation" @check="flow.readServer()" />
      <UCard as="section">
        <h2 class="text-lg font-semibold text-highlighted">Address of TeamPass</h2>
        <UFormField class="mt-3" label="Web address" name="url" help="Detected from your browser, and used for every link TeamPass writes. Change it if your users will have another address.">
          <UInput id="url" v-model="state.url" type="url" size="xl" class="w-full" icon="i-lucide-globe" spellcheck="false" />
        </UFormField>
        <UFormField class="mt-4" label="Public folder" name="path" help="The folder served by the web server. It ends with /public.">
          <UInput id="path" v-model="state.path" size="xl" class="w-full" icon="i-lucide-folder" spellcheck="false" />
        </UFormField>
        <p class="mt-3 text-sm text-muted">The encryption key will be kept in <code class="break-all">{{ config.secrets }}</code>, out of the web.</p>
      </UCard>
      <div class="flex flex-wrap gap-3">
        <UButton id="continue" size="xl" class="min-h-11" :disabled="state.checks === null || state.checks.blocking.length > 0 || state.busy || state.url === '' || state.path === ''" @click="flow.leaveServer()">Continue</UButton>
        <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :disabled="state.busy" @click="flow.goTo('home')">Back</UButton>
      </div>
    </template>

    <template v-else-if="state.screen === 'base'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">Where should the data go?</h1>
        <p class="mt-2">Give an empty database. The connection is tried before you go on.</p>
      </header>
      <form class="space-y-6" novalidate @submit.prevent="flow.tryBase()">
        <UCard as="section">
          <div class="grid sm:grid-cols-2 gap-5">
            <UFormField label="Server" name="db_host"><UInput id="db_host" v-model="state.base.host" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Port" name="db_port"><UInput id="db_port" v-model="state.base.port" size="xl" class="w-full" inputmode="numeric" autocomplete="off" :readonly="state.busy" /></UFormField>
            <UFormField label="Name of the database" name="db_name"><UInput id="db_name" v-model="state.base.name" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Prefix of the tables" name="db_prefix"><UInput id="db_prefix" v-model="state.base.prefix" size="xl" class="w-full" autocomplete="off" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Login" name="db_login"><UInput id="db_login" v-model="state.base.login" size="xl" class="w-full" autocomplete="off" autocapitalize="none" spellcheck="false" :readonly="state.busy" /></UFormField>
            <UFormField label="Password" name="db_pw"><PasswordInput id="db_pw" v-model="state.base.pw" autocomplete="off" :readonly="state.busy" /></UFormField>
          </div>
          <UAlert v-if="state.error" class="mt-5" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.excerpt || undefined" :ui="{ title: 'whitespace-pre-line' }" />
        </UCard>
        <div class="flex flex-wrap gap-3">
          <UButton id="continue" type="submit" size="xl" class="min-h-11" :loading="state.busy">Try it and continue</UButton>
          <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :disabled="state.busy" @click="flow.goTo('check')">Back</UButton>
        </div>
      </form>
    </template>

    <template v-else-if="state.screen === 'admin'">
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">Your administrator account</h1>
        <p class="mt-2">Its login is <strong class="text-highlighted">admin</strong>. The installation starts as soon as you confirm.</p>
      </header>
      <form class="space-y-6" novalidate @submit.prevent="flow.install()">
        <UCard as="section">
          <div class="grid sm:grid-cols-2 gap-5">
            <UFormField label="First name" name="admin_name"><UInput id="admin_name" v-model="state.admin.name" size="xl" class="w-full" autocomplete="given-name" :readonly="state.busy" /></UFormField>
            <UFormField label="Last name" name="admin_lastname"><UInput id="admin_lastname" v-model="state.admin.lastname" size="xl" class="w-full" autocomplete="family-name" :readonly="state.busy" /></UFormField>
            <UFormField label="E-mail" name="admin_email" class="sm:col-span-2"><UInput id="admin_email" v-model="state.admin.email" type="email" size="xl" class="w-full" icon="i-lucide-mail" autocomplete="email" :readonly="state.busy" /></UFormField>
            <UFormField label="Password" name="admin_pw"><PasswordInput id="admin_pw" v-model="state.admin.pw" autocomplete="new-password" :readonly="state.busy" /></UFormField>
            <UFormField label="Same password again" name="admin_confirm" :error="state.admin.confirm !== '' && !state.admin.pw.startsWith(state.admin.confirm) ? 'The two passwords are not the same.' : undefined"><PasswordInput id="admin_confirm" v-model="state.admin.confirm" autocomplete="new-password" :readonly="state.busy" /></UFormField>
          </div>
          <ul id="rules" class="mt-4 space-y-1 text-sm" aria-label="Rules of the password">
            <li v-for="rule in rules" :key="rule.text" class="flex gap-2"><UIcon :name="rule.good ? 'i-lucide-circle-check' : 'i-lucide-circle'" class="size-5 shrink-0" :class="rule.good ? 'text-success' : 'text-dimmed'" /><span>{{ rule.text }}<span class="sr-only">{{ rule.good ? ': yes' : ': not yet' }}</span></span></li>
          </ul>
          <UAlert v-if="state.error" class="mt-5" color="error" variant="subtle" icon="i-lucide-circle-alert" role="alert" :title="state.error.text" :description="state.error.excerpt || undefined" :ui="{ title: 'whitespace-pre-line' }" />
        </UCard>
        <div class="flex flex-wrap gap-3">
          <UButton id="continue" type="submit" size="xl" class="min-h-11" :loading="state.busy">Install TeamPass</UButton>
          <UButton size="xl" color="neutral" variant="ghost" class="min-h-11" :disabled="state.busy" @click="flow.goTo('base')">Back</UButton>
        </div>
      </form>
    </template>

    <template v-else>
      <header>
        <h1 class="text-3xl font-bold text-highlighted text-balance">{{ runTitle }}</h1>
        <p class="mt-2">{{ runText }}</p>
      </header>
      <Progress :bar="bar" name="Progress of the installation" :stopped="state.stopped !== null" :doing="state.doing">
        <UCard v-if="state.stopped" as="section" role="alert" variant="subtle" :ui="{ root: 'bg-error/10 ring-error/30' }">
          <h2 class="text-lg font-semibold text-highlighted">An operation failed: {{ state.stopped.action }}</h2>
          <p class="mt-1 mb-4 text-highlighted whitespace-pre-line break-words">{{ state.stopped.text }}</p>
          <Command v-if="state.stopped.excerpt" id="copy-error" :text="state.stopped.excerpt"><UButton id="retry" size="xl" class="min-h-11" @click="flow.retry()">Try again</UButton></Command>
          <UButton v-else id="retry" size="xl" class="min-h-11" @click="flow.retry()">Try again</UButton>
          <UButton v-if="flow.canChangeBase()" id="back-to-base" color="neutral" variant="link" class="mt-3 px-0 min-h-11" @click="flow.goTo('base')">Back to the database</UButton>
        </UCard>
        <UAlert v-for="skipped in state.skipped" :key="skipped.action" color="warning" variant="subtle" icon="i-lucide-triangle-alert" title="The background tasks are not scheduled" :ui="{ description: 'text-default opacity-100' }">
          <template #description>
            <p class="break-words">{{ skipped.text }}</p>
            <p class="mt-2">TeamPass needs them. Add this line to the crontab of the account that runs PHP, with the path of your PHP:</p>
            <Command id="copy-cron" class="mt-2" :text="`* * * * * php ${config.root}/app/sources/scheduler.php`" />
          </template>
        </UAlert>
        <div v-if="state.finished && !state.running"><UButton id="finish" size="xl" class="min-h-11" @click="flow.finish()">Continue</UButton></div>
      </Progress>
    </template>
  </Frame>
</template>
