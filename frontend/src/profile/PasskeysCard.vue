<script setup>
import EntryRow from './EntryRow.vue'
import { when } from './when.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.config.texts
const secure = window.isSecureContext

const details = passkey => [
  // The name given to the passkey may already say it
  passkey.authenticator !== passkey.label ? passkey.authenticator : '',
  `${t.webauthn_created}: ${when(passkey.created_at)}`,
  `${t.webauthn_last_used}: ${when(passkey.last_used_at) || t.webauthn_never_used}`
].filter(Boolean).join(' · ')
const actions = passkey => [[
  { label: t.webauthn_login_rename, icon: 'i-lucide-pencil', onSelect: () => props.flow.rename(passkey) },
  ...passkey.passwordless
    ? [{ label: t.webauthn_login_passwordless_disable, icon: 'i-lucide-lock', onSelect: () => props.flow.disable(passkey.id) }]
    : props.config.passkeys.mode !== 0 && props.state.canWrap && passkey.usable
      ? [{ label: t.webauthn_login_passwordless_enable, icon: 'i-lucide-lock-open', onSelect: () => props.flow.enable(passkey.id) }]
      : []
], [
  { label: t.webauthn_login_delete, icon: 'i-lucide-trash-2', color: 'error', onSelect: () => props.flow.remove(passkey) }
]]
</script>

<template>
  <UCard id="passkeys" :ui="{ body: 'p-0 sm:p-0' }">
    <template #header>
      <h2 class="font-semibold text-highlighted">{{ t.webauthn_login_passkeys }}</h2>
      <p class="text-sm text-muted mt-1">{{ config.passkeys.tip }}</p>
    </template>
    <ul id="passkeys-list" class="divide-y divide-default">
      <EntryRow v-for="passkey in state.list" :key="passkey.id" :details="details(passkey)">
        <template #title>
          {{ passkey.label }}
          <UBadge v-if="passkey.passwordless" color="success" variant="subtle">{{ t.webauthn_login_passwordless_badge }}</UBadge>
          <UBadge v-if="passkey.synced" color="info" variant="subtle">{{ t.webauthn_login_synced_badge }}</UBadge>
        </template>
        <p v-if="passkey.passwordless && passkey.server_wrap" class="text-sm text-muted">{{ t.webauthn_login_server_wrap_tip }}</p>
        <p v-if="!passkey.usable" class="text-sm text-warning">{{ t.webauthn_login_other_rp.replace('%s', () => passkey.rp_id) }}. {{ t.webauthn_login_other_rp_tip }}</p>
        <template #actions>
          <UDropdownMenu :items="actions(passkey)" size="xl" :content="{ align: 'end' }">
            <UButton class="passkey-menu min-w-11 min-h-11 justify-center" color="neutral" variant="ghost" size="lg" icon="i-lucide-ellipsis-vertical" :disabled="state.busy" :aria-label="`${t.vault_other_actions}: ${passkey.label}`" />
          </UDropdownMenu>
        </template>
      </EntryRow>
      <li v-if="!state.loaded && !state.failed"><LoadingBones :count="2" :label="t.loading" /></li>
      <li v-else-if="state.loaded && !state.list.length" class="px-4 sm:px-6 py-3 text-muted">{{ t.webauthn_login_none }}</li>
    </ul>
    <div v-if="state.notices.length" class="px-4 sm:px-6 pb-4 space-y-2">
      <UAlert v-for="notice in state.notices" :key="notice.name" :color="notice.name === 'not_asked' ? 'warning' : 'info'" variant="subtle" :icon="notice.name === 'not_asked' ? 'i-lucide-triangle-alert' : 'i-lucide-info'" :description="notice.text" />
    </div>
    <template v-if="config.passkeys.mode !== 0" #footer>
      <form v-if="secure" id="passkey-form" class="flex flex-wrap gap-2" @submit.prevent="flow.add()">
        <UInput id="passkey-label" v-model="state.label" size="xl" maxlength="100" class="flex-1 min-w-56" :placeholder="t.webauthn_login_label_placeholder" :aria-label="t.webauthn_login_label_placeholder" autocomplete="off" />
        <UButton id="passkey-add" type="submit" size="xl" icon="i-lucide-plus" :loading="state.busy">{{ t.webauthn_login_add }}</UButton>
      </form>
      <p v-else id="passkey-insecure" class="text-warning">{{ t.webauthn_login_browser_unsupported }}</p>
    </template>
  </UCard>
</template>
