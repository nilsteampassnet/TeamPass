<script setup>
import { ref } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import EntryRow from './EntryRow.vue'
import { when } from './when.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  copy: { type: Function, required: true }
})
const t = props.config.texts
const shown = ref(false)

const details = session => [
  `${t.extension_token_created}: ${when(session.created_at)}`,
  `${t.extension_token_last_used}: ${when(session.last_used_at) || t.extension_token_never_used}`,
  `${t.expiration_date}: ${when(session.expires_at)}`
].join(' · ')
</script>

<template>
  <UAlert color="info" variant="subtle" icon="i-lucide-info" :description="t.profile_advanced_notice" />

  <UCard v-if="config.personalItems">
    <template #header>
      <h2 class="font-semibold text-highlighted">{{ t.profile_personal_items_check_title }}</h2>
      <p class="text-sm text-muted mt-1">{{ t.profile_personal_items_check_tip }}</p>
    </template>
    <UButton id="items-check" size="xl" icon="i-lucide-wrench" :loading="state.repair.busy" @click="flow.checkItems()">{{ t.profile_personal_items_check_button }}</UButton>
    <p id="items-result" role="status" class="mt-3 empty:hidden" :class="state.repair.failed ? 'text-warning' : 'text-success'">{{ state.repair.result }}</p>
  </UCard>

  <template v-if="config.api">
    <UCard>
      <template #header>
        <h2 class="font-semibold text-highlighted">{{ t.profile_api_key_title }}</h2>
        <p class="text-sm text-muted mt-1">{{ t.profile_api_key_tip }}</p>
      </template>
      <div class="space-y-4">
        <div v-if="state.apiKey.value" class="flex items-center gap-1">
          <UInput id="api-key" :model-value="state.apiKey.value" readonly :type="shown ? 'text' : 'password'" autocomplete="off" size="xl" class="flex-1" :ui="{ base: 'font-mono text-sm' }" :aria-label="t.profile_api_key_title" />
          <UButton id="api-key-show" size="lg" class="min-w-11 min-h-11 justify-center" color="neutral" variant="ghost" :icon="shown ? 'i-lucide-eye-off' : 'i-lucide-eye'" :aria-label="(shown ? t.vault_hide : t.vault_show).replace('#what#', t.profile_api_key_title)" @click="shown = !shown" />
          <CopyButton id="api-key-copy" :copy="() => copy(state.apiKey.value)" :label="t.copy" />
        </div>
        <p v-if="config.api.warning" id="api-warning" class="flex gap-2 text-warning"><UIcon name="i-lucide-triangle-alert" class="size-5 shrink-0" />{{ config.api.warning }}</p>
        <p v-else-if="config.api.tip" class="text-sm text-muted">{{ config.api.tip }}</p>
        <UButton id="api-key-new" size="xl" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :loading="state.apiKey.busy" @click="flow.renewKey()">{{ t.profile_api_key_generate }}</UButton>
      </div>
    </UCard>

    <UCard :ui="{ body: 'p-0 sm:p-0' }">
      <template #header>
        <h2 class="font-semibold text-highlighted">{{ t.profile_api_connections_title }}</h2>
        <p class="text-sm text-muted mt-1">{{ t.profile_api_connections_tip }}</p>
      </template>
      <ul id="api-sessions" class="divide-y divide-default">
        <EntryRow v-for="session in state.sessions.list" :key="session.id" :details="details(session)">
          <template #title><span :title="session.user_agent">{{ session.name || '—' }}</span></template>
          <template #actions>
            <UButton class="session-revoke min-h-11" size="lg" color="error" variant="ghost" icon="i-lucide-ban" @click="flow.revokeSession(session.id)">{{ t.extension_token_revoke }}</UButton>
          </template>
        </EntryRow>
        <li v-if="!state.sessions.loaded && !state.sessions.failed"><LoadingBones :count="2" :label="t.loading" /></li>
      <li v-else-if="state.sessions.loaded && !state.sessions.list.length" class="px-4 sm:px-6 py-3 text-muted">{{ t.profile_api_connections_none }}</li>
      </ul>
    </UCard>
  </template>

  <UCard v-if="config.treeStrategy">
    <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_technical_details }}</h2></template>
    <dl class="grid sm:grid-cols-[1fr_auto] gap-x-4">
      <dt class="text-muted">{{ t.tree_load_strategy }}</dt><dd id="tree-strategy" class="text-highlighted">{{ config.treeStrategy }}</dd>
    </dl>
  </UCard>
</template>
