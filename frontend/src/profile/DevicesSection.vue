<script setup>
import { computed } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import QrCode from '../shared/QrCode.vue'
import EntryRow from './EntryRow.vue'
import PasswordInput from './PasswordInput.vue'
import { isFinished } from './devices.js'
import { when } from './when.js'
import LoadingBones from '../frame/LoadingBones.vue'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.config.texts
const pairing = computed(() => props.state.pairing)
const shown = computed(() => {
  const asked = props.state.search.trim().toLocaleLowerCase()
  return props.state.list.filter(device => (device.label || t.device_pairing_unnamed).toLocaleLowerCase().includes(asked))
})
const left = computed(() => `${Math.floor(pairing.value.left / 60)}:${String(pairing.value.left % 60).padStart(2, '0')}`)
const finished = computed(() => isFinished(pairing.value.step))
const details = device => [
  `${t.extension_token_created}: ${when(device.created_at)}`,
  `${t.extension_token_last_used}: ${when(device.last_used_at) || t.extension_token_never_used}`,
  `${t.device_pairing_valid_until}: ${when(device.expires_at)}`
].join(' · ')
</script>

<template>
  <UCard id="devices" :ui="{ body: 'p-0 sm:p-0' }">
    <template #header>
      <div class="flex flex-wrap items-center gap-2">
        <h2 class="font-semibold text-highlighted">{{ t.device_pairing_mobile_application }}</h2>
        <UBadge color="info" variant="subtle">{{ t.device_pairing_experimental }}</UBadge>
      </div>
      <p class="text-sm text-muted mt-1">{{ t.device_pairing_intro }}</p>
    </template>
    <div class="px-4 sm:px-6 py-4 border-b border-default">
      <UButton v-if="config.devices.allowed" id="device-add" size="xl" icon="i-lucide-qr-code" :disabled="pairing.blocked" @click="flow.start()">{{ t.device_pairing_associate }}</UButton>
      <p v-else id="device-unavailable" class="text-muted">{{ config.devices.reason }}</p>
    </div>
    <div class="px-4 sm:px-6 pt-4 pb-2 space-y-2">
      <div class="flex items-center justify-between gap-2">
        <h3 class="font-medium text-highlighted">{{ t.device_pairing_inventory }}</h3>
        <UButton id="devices-refresh" size="lg" class="min-h-11" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" @click="flow.load()">{{ t.device_pairing_refresh }}</UButton>
      </div>
      <SearchInput v-if="state.list.length" id="devices-search" v-model="state.search" size="xl" class="w-full" :placeholder="t.device_pairing_search" :clear-label="t.vault_clear_search" :aria-label="t.device_pairing_search" />
    </div>
    <ul id="devices-list" class="divide-y divide-default">
      <EntryRow v-for="device in shown" :key="device.id" :details="details(device)">
        <template #title>{{ device.label || t.device_pairing_unnamed }}</template>
        <template #actions>
          <UButton class="device-revoke min-h-11" size="lg" color="error" variant="ghost" icon="i-lucide-ban" @click="flow.revoke(device)">{{ t.device_pairing_revoke }}</UButton>
        </template>
      </EntryRow>
      <li v-if="!state.loaded && !state.failed"><LoadingBones :count="2" :label="t.loading" /></li>
      <li v-else-if="state.loaded && !shown.length" class="px-4 sm:px-6 py-3 text-muted">{{ state.list.length ? t.device_pairing_no_results : t.device_pairing_no_devices }}</li>
    </ul>
    <template #footer><p class="text-sm text-muted">{{ t.device_pairing_revoke_tip }}</p></template>
  </UCard>

  <UModal :open="pairing.open" :description="t.device_pairing_modal_intro" :dismissible="false" :close="false">
    <template #title><DialogTitle icon="i-lucide-smartphone">{{ t.device_pairing_associate }}</DialogTitle></template>
    <template #body>
      <div class="space-y-4">
        <p class="flex gap-2 text-sm text-muted break-all"><UIcon name="i-lucide-server" class="size-5 shrink-0" />{{ config.devices.server }}</p>
        <p v-if="pairing.problem" id="pairing-problem" role="alert" class="text-error">{{ pairing.problem }}</p>
        <QrCode v-if="pairing.qr" :text="pairing.qr" :label="t.device_pairing_qr_label" :size="240" />
        <p id="pairing-message" role="status" class="text-center font-medium text-highlighted">{{ pairing.message }}</p>
        <p v-if="pairing.step && !finished" class="text-center text-sm text-muted">{{ t.device_pairing_expires.replace('#time#', left) }}</p>
        <div v-if="pairing.code && !finished" class="rounded-lg ring ring-default p-4 text-center">
          <p class="font-medium text-highlighted break-words">{{ pairing.device || t.device_pairing_unnamed }}</p>
          <p id="pairing-code" class="my-2 text-3xl font-bold tabular-nums tracking-widest text-highlighted">{{ pairing.code }}</p>
          <p class="text-sm text-muted">{{ t.device_pairing_compare_tip }}</p>
        </div>
        <form v-if="pairing.step === 'awaiting_approval'" id="pairing-form" class="space-y-4" @submit.prevent="flow.decide('approve')">
          <PasswordInput v-if="pairing.askPassword" id="pairing-password" v-model="state.pairing.password" :label="t.device_pairing_password" autocomplete="current-password" :texts="t" />
          <div class="flex flex-wrap gap-2">
            <UButton id="pairing-approve" type="submit" size="xl" icon="i-lucide-check" :loading="pairing.busy" :disabled="pairing.left === 0">{{ t.device_pairing_approve }}</UButton>
            <UButton id="pairing-reject" size="xl" color="error" variant="outline" :disabled="pairing.busy || pairing.left === 0" @click="flow.decide('reject')">{{ t.device_pairing_reject }}</UButton>
          </div>
        </form>
      </div>
    </template>
    <template #footer>
      <UButton id="pairing-close" size="lg" class="min-h-11" color="neutral" variant="outline" @click="flow.close()">{{ finished || !pairing.step ? t.close : t.cancel }}</UButton>
      <UButton v-if="pairing.step !== 'completed' && !pairing.blocked" id="pairing-new" size="lg" class="min-h-11" color="neutral" variant="ghost" :disabled="pairing.busy" @click="flow.start()">{{ t.device_pairing_new }}</UButton>
    </template>
  </UModal>
</template>
