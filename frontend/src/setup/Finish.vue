<script setup>
import { onMounted, reactive } from 'vue'
import Command from './Command.vue'
import { createPermissionsFlow, createPermissionsState } from './permissions.js'

const props = defineProps({
  config: { type: Object, required: true },
  // install or upgrade: also the name given to permissions.php
  flow: { type: String, required: true }
})
const isInstall = props.flow === 'install'
const state = reactive(createPermissionsState())
const review = createPermissionsFlow(state, props.flow, props.config.permissionsCsrf, async (csrf, data) => {
  const response = await fetch('permissions.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: new URLSearchParams(data) })
  return response.json()
})
onMounted(review.check)
</script>

<template>
  <header>
    <h1 class="text-3xl font-bold text-highlighted text-balance">{{ isInstall ? 'TeamPass is installed' : `TeamPass is now ${config.to}` }}</h1>
    <p v-if="isInstall" class="mt-2">Two things are left before you open it. Your login is <strong class="text-highlighted">admin</strong>, with the password you have chosen.</p>
    <p v-else class="mt-2">The database is up to date. Two things are left before you go back to work.</p>
  </header>

  <UCard as="section">
    <h2 class="text-lg font-semibold text-highlighted">1. Tighten the permissions of the files</h2>
    <p class="mt-1">PHP needs to read the code, the configuration and the encryption key, and to write only the data of TeamPass.</p>
    <div role="status" class="mt-4 space-y-4">
      <UProgress v-if="state.busy" aria-label="Checking the permissions" />
      <UAlert v-if="state.error" color="error" variant="subtle" icon="i-lucide-circle-alert" :title="state.error" />
      <UAlert v-if="state.finished" color="success" variant="subtle" icon="i-lucide-circle-check" :title="state.status === 'manual' ? 'Your review is recorded.' : 'The permissions are right, and the check is recorded.'" />
      <UAlert v-else-if="state.status === 'passed'" color="success" variant="subtle" icon="i-lucide-circle-check" title="The permissions are right." />
      <UAlert v-else-if="state.status === 'issues'" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="state.findings.length > 0 ? `${state.findings.length} to correct` : 'Something is left to correct'" />
      <UAlert v-else-if="state.status === 'manual'" color="warning" variant="subtle" icon="i-lucide-triangle-alert" title="This server cannot be checked automatically" description="Review the service accounts, the permissions and the access lists yourself. In a container, keep the entry point and the volumes of the image." />
    </div>

    <template v-if="!state.finished">
      <div v-if="state.commands" class="mt-4">
        <p class="mb-3">Run this block on the server, as an administrator. TeamPass shows it and never runs it.<template v-if="state.account"> PHP runs as <strong class="text-highlighted">{{ state.account }}</strong>.</template></p>
        <Command id="copy-permissions" :text="state.commands" />
      </div>
      <p v-else-if="state.status === 'issues'" class="mt-4">No commands can be proposed for this server. Follow the <ULink href="https://documentation.teampass.net/#/install/file-permissions" target="_blank" class="underline text-primary">guide of the permissions</ULink>, then check again.</p>
      <UCollapsible v-if="state.findings.length > 0" class="mt-3">
        <UButton id="findings" color="neutral" variant="link" class="px-0 min-h-11" trailing-icon="i-lucide-chevron-down">What was found</UButton>
        <template #content>
          <ul class="space-y-2 text-sm">
            <li v-for="(finding, index) in state.findings" :key="index"><code class="break-all text-highlighted">{{ finding.path }}</code><br>{{ finding.text }}</li>
          </ul>
        </template>
      </UCollapsible>
      <UCheckbox v-if="state.status === 'manual'" id="reviewed" v-model="state.reviewed" class="mt-4" size="xl" label="I have reviewed the permissions myself" description="This is recorded as your own review, not as a successful check." />
      <div class="mt-4 flex flex-wrap gap-3">
        <UButton v-if="['passed', 'manual'].includes(state.status)" id="finalize" size="xl" class="min-h-11" :disabled="!review.canFinish()" @click="review.finish()">Confirm</UButton>
        <UButton id="check-permissions" size="xl" class="min-h-11" :color="state.status === 'issues' || state.status === '' ? 'primary' : 'neutral'" :variant="state.status === 'issues' || state.status === '' ? 'solid' : 'outline'" :disabled="state.busy" @click="review.check()">Check again</UButton>
      </div>
    </template>
  </UCard>

  <UCard as="section">
    <h2 class="text-lg font-semibold text-highlighted">2. Remove the assistant</h2>
    <template v-if="state.finished">
      <p class="mt-1 mb-4">It must not stay on a server in use. Keep this page open: the command removes it too.</p>
      <Command v-if="state.cleanup" id="copy-cleanup" :text="state.cleanup" />
      <p v-else>No command can be proposed for this server. Remove or block <code>public/install</code> yourself.</p>
    </template>
    <p v-else class="mt-1 text-muted">The command is shown once the permissions are confirmed.</p>
  </UCard>

  <div>
    <UButton id="open-teampass" size="xl" class="min-h-11" :to="state.finished ? '../index.php' : undefined" target="_blank" :disabled="!state.finished">Open TeamPass</UButton>
  </div>
  <p v-if="!isInstall" class="text-sm text-muted">
    Clear the cache of your browser before you sign in. For the next upgrade, put the assistant and its permissions back first.
    TeamPass is useful to you? <ULink href="https://github.com/nilsteampassnet/TeamPass" target="_blank" class="underline text-primary">A star on GitHub</ULink> or <ULink href="https://alternativeto.net/software/teampass/about/" target="_blank" class="underline text-primary">a review on AlternativeTo</ULink> helps other administrators find it. News are on <ULink href="https://teampass.net" target="_blank" class="underline text-primary">teampass.net</ULink>.
  </p>
</template>
