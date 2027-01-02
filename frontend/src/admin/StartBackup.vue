<script setup>
// A backup signs everybody else out: it says who before it starts
import { ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import OthersHere from './OthersHere.vue'

const props = defineProps({ texts: { type: Object, required: true }, state: { type: Object, required: true }, flow: { type: Object, required: true } })
const emit = defineEmits(['started'])
const t = props.texts
const isOpen = ref(false)
const people = ref(null)
let type = ''
let checking = false
const launch = async () => {
  if (!await props.flow.askFormer(type, null, {}, 'sources/backups.queries.php')) return
  isOpen.value = false
  emit('started', type)
}
/** @param {string} asked scheduled_run_now, or externalized_run_now for a copy elsewhere */
const start = async asked => {
  // The two buttons share this check. Keep the first action until it finishes or needs confirmation.
  if (checking || isOpen.value || props.state.busy !== '') return
  checking = true
  try {
    type = asked
    people.value = await props.flow.others()
    if (people.value?.length === 0) await launch()
    else isOpen.value = true
  } finally {
    checking = false
  }
}
defineExpose({ start })
</script>

<template>
  <USlideover v-model:open="isOpen" :description="t.pilot_before_help" :ui="{ content: 'max-w-lg' }">
    <template #title><DialogTitle icon="i-lucide-archive" tone="warning">{{ t.pilot_before }}</DialogTitle></template>
    <template #body><OthersHere v-model="people" :texts="t" :state="state" :flow="flow" /></template>
    <template #footer>
      <UButton id="before-go" size="xl" icon="i-lucide-check" :disabled="people?.length !== 0" :loading="state.busy.endsWith('_run_now')" @click="launch">{{ t.pilot_before_go }}</UButton>
      <UButton id="before-cancel" size="xl" color="neutral" variant="ghost" @click="isOpen = false">{{ t.pilot_draft_cancel }}</UButton>
    </template>
  </USlideover>
</template>
