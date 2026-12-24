<script setup>
import { computed } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import EntryRow from './EntryRow.vue'
import { when } from './when.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  copy: { type: Function, required: true },
  status: { type: String, required: true }
})
const t = props.config.texts
const tokens = computed(() => props.state.access.tokens)
const extension = computed(() => props.state.extension)
</script>

<template>
  <UCard v-if="config.extension.allowed" id="extension-setup">
    <template #header>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-semibold text-highlighted">{{ t.profile_extension_setup_title }}</h2>
        <UBadge v-if="extension.probed" id="extension-status" :color="!extension.detected ? 'neutral' : extension.configured ? 'success' : 'warning'" variant="subtle">{{ status }}</UBadge>
      </div>
      <p class="text-sm text-muted mt-1">{{ t.profile_extension_setup_tip }}</p>
    </template>
    <div class="flex flex-wrap gap-2">
      <UButton id="extension-configure" size="xl" icon="i-lucide-wand-sparkles" :loading="extension.busy" @click="flow.extension.configure()">{{ t.extension_autoconfig_button }}</UButton>
      <UButton v-if="extension.probed && !extension.detected" id="extension-download" size="xl" color="neutral" variant="outline" icon="i-lucide-download" :disabled="extension.busy" @click="flow.extension.download()">{{ t.extension_autoconfig_download }}</UButton>
    </div>
    <UAlert v-if="extension.fileSaved" id="extension-file" class="mt-4" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :description="t.extension_autoconfig_file_warning" />
  </UCard>

  <UCard id="extension-tokens" :ui="{ body: 'p-0 sm:p-0' }">
    <template #header>
      <h2 class="font-semibold text-highlighted">{{ t.profile_extension_access_title }}</h2>
      <p class="text-sm text-muted mt-1">{{ config.extension.tip }}</p>
    </template>
    <div v-if="tokens.created" id="token-created" class="px-4 sm:px-6 py-4 bg-warning/10 border-b border-default space-y-3">
      <p class="flex gap-2 text-highlighted"><UIcon name="i-lucide-triangle-alert" class="size-5 text-warning shrink-0" />{{ t.extension_token_copy_once }}</p>
      <div class="flex items-center gap-2">
        <UInput id="token-value" :model-value="tokens.created" readonly size="xl" class="flex-1" :ui="{ base: 'font-mono text-sm' }" :aria-label="t.extension_tokens" />
        <CopyButton id="token-copy" :copy="() => copy(tokens.created)" :label="t.copy" />
      </div>
      <UButton id="token-close" size="lg" class="min-h-11" color="neutral" variant="outline" @click="tokens.created = ''">{{ t.close }}</UButton>
    </div>
    <ul id="tokens" class="divide-y divide-default">
      <EntryRow v-for="token in tokens.list" :key="token.id" :details="`${t.extension_token_created}: ${when(token.created_at)} · ${t.extension_token_last_used}: ${when(token.last_used_at) || t.extension_token_never_used}`">
        <template #title>{{ token.label || t.profile_section_extension }}</template>
        <template #actions>
          <UButton class="token-revoke min-h-11" size="lg" color="error" variant="ghost" icon="i-lucide-ban" @click="flow.access.revokeToken(token.id)">{{ t.extension_token_revoke }}</UButton>
        </template>
      </EntryRow>
      <li v-if="!tokens.loaded && !tokens.failed"><LoadingBones :count="2" :label="t.loading" /></li>
      <li v-else-if="tokens.loaded && !tokens.list.length" class="px-4 sm:px-6 py-3 text-muted">{{ t.extension_token_none }}</li>
    </ul>
    <template v-if="config.extension.allowed" #footer>
      <UButton id="token-create" size="xl" color="neutral" variant="outline" icon="i-lucide-plus" :loading="tokens.busy" @click="flow.access.createToken()">{{ t.extension_token_generate }}</UButton>
    </template>
  </UCard>
</template>
