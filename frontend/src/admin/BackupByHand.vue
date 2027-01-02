<script setup>
// A backup with a key of one's own, to take away or to keep apart
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { randomString } from '../shared/random.js'
import { manualBackupRequest } from './backups.js'
import OthersHere from './OthersHere.vue'

const props = defineProps({ texts: { type: Object, required: true }, state: { type: Object, required: true }, flow: { type: Object, required: true } })
const isOpen = defineModel('open', { type: Boolean, default: false })
const emit = defineEmits(['made'])
const t = props.texts
const key = ref('')
const note = ref('')
const papers = ref(false)
const people = ref(null)
const link = ref('')
const request = computed(() => manualBackupRequest(key.value, note.value, papers.value, people.value))
watch(isOpen, () => { key.value = note.value = link.value = ''; papers.value = false; people.value = null })
const make = async () => {
  if (!request.value) return
  const answer = await props.flow.askFormer('onthefly_backup', request.value, {}, 'sources/backups.queries.php')
  if (!answer?.download) return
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
          <div class="flex gap-2"><UInput id="hand-key" v-model="key" size="xl" class="flex-1" :maxlength="1000" autocomplete="off" autocapitalize="off" spellcheck="false" /><UButton id="hand-draw" size="xl" color="neutral" variant="outline" icon="i-lucide-dices" @click="key = randomString(32)">{{ t.pilot_hand_draw }}</UButton></div>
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
