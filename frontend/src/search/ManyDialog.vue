<script setup>
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { folderChoices } from '../items/actions.js'

const props = defineProps({
  texts: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.texts
const { flow } = props

// Kept while the window closes, so that its content does not vanish before it
const dialog = ref(null)
watch(() => props.state.dialog, value => { dialog.value = value ?? dialog.value })

const moving = computed(() => dialog.value?.type === 'move')
const title = computed(() => dialog.value ? (moving.value ? t.vault_many_move : t.vault_many_delete).replace('#count#', dialog.value.items.length) : '')
const folders = computed(() => folderChoices(dialog.value?.folders ?? []))
const target = computed({
  get: () => dialog.value.target || undefined,
  set: value => flow.chooseTarget(value)
})
const audience = computed(() => props.state.dialog ? flow.audience() : '')
const blocked = computed(() => moving.value && (!dialog.value.target || dialog.value.items.every(item => item.folder === dialog.value.target)))
const alert = { title: 'text-base' }
</script>

<template>
  <UModal :open="state.dialog !== null" :description="moving ? '' : t.vault_delete_help" :close="false" :dismissible="!dialog?.busy" :ui="{ footer: 'justify-end flex-wrap', title: 'text-lg', description: 'text-base' }" @update:open="open => { if (!open) flow.closeDialog() }">
    <template #title><DialogTitle :icon="moving ? 'i-lucide-folder-input' : 'i-lucide-trash-2'" :tone="moving ? 'primary' : 'error'">{{ title }}</DialogTitle></template>
    <template #body>
      <div v-if="dialog" class="space-y-4">
        <ul id="d-items" class="max-h-48 overflow-y-auto rounded-lg border border-default divide-y divide-default">
          <li v-for="item in dialog.items" :key="item.id" class="px-4 py-2 break-words">{{ item.label }}</li>
        </ul>
        <UFormField v-if="moving" :label="t.select_destination_folder">
          <USelectMenu id="d-target" v-model="target" value-key="value" size="xl" class="w-full" :items="folders" :loading="!dialog.folders && !dialog.problem" :placeholder="t.vault_search_folder" :search-input="{ placeholder: t.vault_search_folder }" />
        </UFormField>
        <UAlert v-if="audience" id="d-audience" color="warning" variant="subtle" icon="i-lucide-users" :title="audience" :ui="alert" />
        <UAlert v-if="dialog.notice" id="d-renewal" :color="dialog.notice.late ? 'error' : 'info'" variant="subtle" icon="i-lucide-calendar-clock" :title="dialog.notice.text" :ui="alert" />
        <UAlert v-if="dialog.problem" id="d-problem" role="alert" color="error" variant="subtle" icon="i-lucide-circle-alert" :title="dialog.problem" :ui="alert" />
      </div>
    </template>
    <template #footer>
      <UButton id="d-cancel" size="lg" color="neutral" variant="ghost" class="min-h-11" :disabled="dialog?.busy" @click="flow.closeDialog()">{{ t.cancel }}</UButton>
      <UButton id="d-ok" size="lg" class="min-h-11" :color="moving ? 'primary' : 'error'" :disabled="blocked" :loading="dialog?.busy" @click="flow.performMany()">{{ moving ? t.vault_move : t.delete }}</UButton>
    </template>
  </UModal>
</template>
