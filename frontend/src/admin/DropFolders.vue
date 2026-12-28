<script setup>
// Says what goes to the trash with the folders chosen, then throws them away.
import { computed } from 'vue'
import { fill } from './flow.js'
import { branches, count } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  picked: { type: Array, required: true }
})
const emit = defineEmits(['keep', 'gone'])
const t = props.config.texts
const MOST_TOLD = 8

const what = computed(() => branches(props.state.pages.rights.folders, props.picked))
const items = computed(() => what.value.all.reduce((sum, folder) => sum + folder.items, 0))
const names = computed(() => what.value.all.slice(0, MOST_TOLD).map(({ name }) => name).join(', ') + (what.value.all.length > MOST_TOLD ? ' ' + count(t, 'pilot_hides_more', what.value.all.length - MOST_TOLD) : ''))
const drop = async () => {
  const { tops, all } = what.value
  const answer = await props.flow.askFormer('delete_folders', { selectedFolders: tops.map(({ id }) => id) }, {}, 'sources/folders.queries.php', { subfolder_not_allowed: t.pilot_folder_refused_inside })
  if (!answer) return
  props.done(all.length === 1 ? fill(t.pilot_folder_gone, { name: all[0].name }) : count(t, 'pilot_folders_gone', all.length), null, t.pilot_folder_gone_help)
  emit('gone')
}
</script>

<template>
  <div id="folder-drop" class="rounded-xl bg-[color-mix(in_oklab,var(--ui-error)_10%,var(--ui-bg))] p-4" role="alert">
    <p class="font-semibold text-highlighted">{{ count(t, 'pilot_folders_drop', what.all.length) }}</p>
    <p class="mt-1 break-words">{{ names }}. {{ items ? count(t, 'pilot_folders_drop_items', items) : t.pilot_folders_drop_empty }}</p>
    <p class="mb-4">{{ t.pilot_folder_gone_help }}</p>
    <div class="flex flex-wrap gap-3">
      <UButton id="folder-drop-sure" size="lg" color="error" icon="i-lucide-trash-2" :loading="state.busy !== ''" @click="drop">{{ t.pilot_folders_drop_do }}</UButton>
      <UButton id="folder-drop-keep" size="lg" color="neutral" variant="ghost" @click="emit('keep')">{{ t.pilot_trash_keep }}</UButton>
    </div>
  </div>
</template>
