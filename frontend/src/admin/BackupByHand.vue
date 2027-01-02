<script setup>
// An on-the-fly backup with the instance key or a key chosen for this file
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { randomString } from '../shared/random.js'
import { manualBackupRequest } from './backups.js'
import OthersHere from './OthersHere.vue'

const props = defineProps({ texts: { type: Object, required: true }, state: { type: Object, required: true }, flow: { type: Object, required: true } })
const isOpen = defineModel('open', { type: Boolean, default: false })
const emit = defineEmits(['made'])
const t = props.texts
const HANDLER = 'sources/backups.queries.php'
const key = ref('')
const revealed = ref(false)
const note = ref('')
const papers = ref(false)
const people = ref(null)
const link = ref('')
const request = computed(() => manualBackupRequest(key.value ?? '', note.value, papers.value, people.value))
watch(isOpen, async (open, _, onCleanup) => {
  note.value = link.value = ''
  revealed.value = papers.value = false
  people.value = null
  // Only an untouched field is null. Typing, clearing or drawing a key wins over a late reply.
  key.value = open ? null : ''
  if (!open) return
  let current = true
  onCleanup(() => { current = false })
  const answer = await props.flow.read('copy_instance_key', {}, HANDLER)
  if (current && key.value === null) key.value = answer?.instanceKey ?? ''
}, { immediate: true })
const draw = () => {
  key.value = randomString(32)
  revealed.value = true
}
const make = async () => {
  if (!request.value) return
  const answer = await props.flow.askFormer('onthefly_backup', request.value, {}, HANDLER)
  if (!answer?.download) return
  key.value = ''
  revealed.value = false
  link.value = answer.download
  emit('made')
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="t.pilot_hand_help" :ui="{ content: 'max-w-lg' }">
    <template #title><DialogTitle icon="i-lucide-key-round">{{ t.pilot_hand }}</DialogTitle></template>
    <template #body>
      <div v-if="link" id="hand-done" class="space-y-4"><p class="text-highlighted">{{ t.pilot_hand_done }}</p><UButton id="hand-download" size="xl" icon="i-lucide-download" :to="link" external>{{ t.pilot_file_download }}</UButton></div>
      <form v-else id="hand" class="space-y-5" autocomplete="off" @submit.prevent="make">
        <UFormField :label="t.pilot_hand_key" :help="t.pilot_hand_key_help">
          <div class="flex gap-2">
            <UInput id="hand-key" :model-value="key ?? ''" :type="revealed ? 'text' : 'password'" size="xl" class="flex-1 min-w-0" :maxlength="1000" autocomplete="new-password" autocapitalize="off" spellcheck="false" :ui="{ trailing: 'pe-1' }" @update:model-value="key = $event">
              <template #trailing>
                <UButton id="hand-reveal" color="neutral" variant="ghost" :icon="revealed ? 'i-lucide-eye-off' : 'i-lucide-eye'" :aria-label="revealed ? t.pilot_hand_hide_key : t.pilot_hand_show_key" :disabled="!key" @click="revealed = !revealed" />
              </template>
            </UInput>
            <UButton id="hand-draw" size="xl" color="neutral" variant="outline" icon="i-lucide-dices" @click="draw">{{ t.pilot_hand_draw }}</UButton>
          </div>
        </UFormField>
        <UFormField :label="t.pilot_hand_note" :help="t.pilot_hand_note_help"><UTextarea id="hand-note" v-model="note" :rows="3" :maxlength="2000" size="xl" class="w-full" /></UFormField>
        <UCheckbox id="hand-papers" v-model="papers" size="xl" :label="t.pilot_hand_papers" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" />
        <OthersHere v-model="people" :texts="t" :state="state" :flow="flow" />
      </form>
    </template>
    <template v-if="!link" #footer>
      <UButton id="hand-go" type="submit" form="hand" size="xl" icon="i-lucide-archive" :disabled="!request" :loading="state.busy === 'onthefly_backup'">{{ t.pilot_hand_go }}</UButton>
      <UButton id="hand-cancel" size="xl" color="neutral" variant="ghost" @click="isOpen = false">{{ t.pilot_draft_cancel }}</UButton>
    </template>
  </USlideover>
</template>
