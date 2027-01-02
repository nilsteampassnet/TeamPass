<script setup>
// Every file, wherever it is. The place of the copies is only read when it is asked for: it may be slow to answer.
import { computed, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Box from './Box.vue'
import { LISTS, hasPapers, proofOf } from './backups.js'
import { fill } from './flow.js'
import { count } from './pages.js'
import { sizeOf } from './server.js'

const props = defineProps({
  texts: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // A place is set for the copies
  hasAway: Boolean
})
const emit = defineEmits(['restore'])
// List => files, null until they are read
const lists = defineModel({ type: Object, required: true })
const t = props.texts
const HANDLER = 'sources/backups.queries.php'
const language = document.documentElement.lang || undefined
const when = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })

const tab = ref('scheduled')
const reading = ref('')
const files = computed(() => lists.value[tab.value])
const read = async list => {
  reading.value = list
  const answer = await props.flow.read(LISTS[list].read, null, HANDLER)
  if (reading.value === list) reading.value = ''
  lists.value = { ...lists.value, [list]: answer?.files ?? null }
}
const orphans = ref(0)
const countOrphans = async () => { orphans.value = (await props.flow.read('bck_meta_orphans_status', null, HANDLER))?.total ?? 0 }
/** A new manual backup also renews the download links of the other lists. */
const refresh = async (select = null) => {
  if (select) tab.value = select
  await read('scheduled')
  await read('hand')
  if (tab.value === 'away' || lists.value.away) await read('away')
  await countOrphans()
}
onMounted(refresh)
const show = list => {
  tab.value = list
  if (lists.value[list] === null) read(list)
}
watch(() => props.hasAway, on => {
  lists.value = { ...lists.value, away: null }
  if (!on && tab.value === 'away') tab.value = 'scheduled'
})

// File => what its restore verification says, null in the lists that are not verified
const proofs = computed(() => Object.fromEntries((files.value ?? []).map(file => [file.name, proofOf(file, t, when)])))
const content = file => [hasPapers(file) ? t.pilot_file_papers : t.pilot_file_base, file.instance_key && t.pilot_file_own_key].filter(Boolean).join('. ')
const restore = file => emit('restore', { list: tab.value, name: file.name, title: when(file.mtime), lost: '', own: tab.value === 'hand' && !file.instance_key })
const purge = async () => {
  if (await props.flow.askFormer('bck_meta_orphans_purge', null, {}, HANDLER)) await countOrphans()
}

// ---- one file: removed after a question, or its note changed
const leaving = ref(null)
const isLeaving = computed({ get: () => leaving.value !== null, set: value => { if (!value) leaving.value = null } })
/** @param {string} list Key of LISTS @param {object} file File */
const remove = (list, file) => { leaving.value = { list, file } }
const drop = async () => {
  const { list, file } = leaving.value
  if (!await props.flow.askFormer(LISTS[list].drop, { file: file.name }, {}, HANDLER)) return
  leaving.value = null
  props.done(t.pilot_file_gone, null)
  await read(list)
}
const noted = ref(null)
const note = ref('')
const isNoted = computed({ get: () => noted.value !== null, set: value => { if (!value) noted.value = null } })
const write = file => { noted.value = file; note.value = file.comment ?? '' }
const keep = async () => {
  if (!await props.flow.askFormer('onthefly_update_comment', { file: noted.value.name, comment: note.value }, {}, HANDLER)) return
  noted.value = null
  await read('hand')
}
/** Asks the server to verify that a nightly backup could be restored. Nothing is imported. */
const verify = async file => {
  if (!await props.flow.askFormer('scheduled_verify_backup', { file: file.name }, {}, HANDLER)) return
  props.done(t.pilot_verify_queued, null)
  await read('scheduled')
}
defineExpose({ refresh, remove, verify })
</script>

<template>
  <Box id="files" :title="t.pilot_files">
    <template #tools><UButton id="restore-own" size="lg" color="neutral" variant="outline" icon="i-lucide-upload" @click="emit('restore', { list: '', name: '', title: '', lost: '', own: false })">{{ t.pilot_restore_own }}</UButton></template>
    <div class="flex flex-wrap gap-2 mb-3" role="group" :aria-label="t.pilot_files">
      <button v-for="(entry, list) in LISTS" v-show="list !== 'away' || hasAway" :id="'files-' + list" :key="list" type="button" class="min-h-11 rounded-full border px-4 font-medium cursor-pointer" :class="tab === list ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="tab === list" @click="show(list)">{{ t['pilot_files_' + list] }}<span v-if="lists[list]" class="ms-1.5" :class="tab !== list && 'text-muted'">{{ lists[list].length }}</span></button>
    </div>
    <LoadingBones v-if="reading === tab && !files" shape="lines" :count="3" :label="t.loading" />
    <div v-else-if="!files" class="py-3"><UButton id="files-again" size="lg" color="neutral" variant="outline" icon="i-lucide-refresh-cw" @click="read(tab)">{{ t.pilot_look_again }}</UButton></div>
    <p v-else-if="!files.length" class="py-3 text-muted">{{ t.pilot_files_none }}</p>
    <div v-else class="overflow-auto max-h-120">
      <table class="w-full min-w-160 text-start">
        <thead class="sticky top-0 bg-default z-10"><tr class="text-sm text-muted"><th v-for="name in [t.pilot_file_date, t.pilot_file_size, t.pilot_file_version, t.pilot_file_content]" :key="name" scope="col" class="py-2 pe-4 text-start font-medium">{{ name }}</th><th scope="col"><span class="sr-only">{{ t.pilot_file_do }}</span></th></tr></thead>
        <tbody>
          <tr v-for="file in files" :key="file.name" class="border-t border-default">
            <th scope="row" class="py-1.5 pe-4 text-start font-medium text-highlighted whitespace-nowrap">{{ when(file.mtime) }}</th>
            <td class="pe-4 whitespace-nowrap tabular-nums">{{ sizeOf(file.size_bytes) }}</td>
            <td class="pe-4 whitespace-nowrap">{{ file.tp_files_version ?? '–' }}</td>
            <td class="pe-4"><span class="block">{{ content(file) }}</span><span v-if="file.comment" class="block text-sm text-muted break-words whitespace-pre-line">{{ file.comment }}</span><span v-if="proofs[file.name]" class="flex items-start gap-1.5 text-sm"><UIcon :name="proofs[file.name].icon" class="size-4 mt-0.5 shrink-0" :class="[proofs[file.name].tone, proofs[file.name].state === 'pending' && 'animate-spin']" /><span class="min-w-0 break-words">{{ proofs[file.name].line }}</span></span></td>
            <td class="whitespace-nowrap text-end">
              <UButton v-if="tab === 'hand'" size="lg" color="neutral" variant="ghost" icon="i-lucide-pencil" :aria-label="t.pilot_file_note" :title="t.pilot_file_note" @click="write(file)" />
              <UButton v-if="tab === 'scheduled'" size="lg" color="neutral" variant="ghost" icon="i-lucide-shield-check" :disabled="file.verification?.state === 'pending'" :aria-label="t.pilot_verify_go" :title="t.pilot_verify_go" @click="verify(file)" />
              <UButton size="lg" color="neutral" variant="ghost" icon="i-lucide-download" :to="file.download" external :aria-label="t.pilot_file_download" :title="t.pilot_file_download" />
              <UButton size="lg" color="neutral" variant="ghost" icon="i-lucide-trash-2" :aria-label="t.pilot_file_drop" :title="t.pilot_file_drop" @click="remove(tab, file)" />
              <UButton size="lg" color="neutral" variant="ghost" icon="i-lucide-history" :disabled="!file.restore_supported" :aria-label="t.pilot_restore_this" :title="t.pilot_restore_this" @click="restore(file)" />
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="mt-3 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-muted">
      <p class="flex-1 basis-60">{{ t['pilot_files_' + tab + '_help'] }}</p>
      <p v-if="orphans" id="orphans" class="flex items-center gap-2">{{ count(t, 'pilot_orphans', orphans) }}<UButton id="orphans-go" size="lg" color="neutral" variant="ghost" icon="i-lucide-eraser" :loading="state.busy === 'bck_meta_orphans_purge'" @click="purge">{{ t.pilot_orphans_go }}</UButton></p>
    </div>

    <UModal v-model:open="isLeaving" :description="t.pilot_file_drop_help">
      <template #title><DialogTitle icon="i-lucide-trash-2" tone="error">{{ t.pilot_file_drop }}</DialogTitle></template>
      <template #body><p v-if="leaving" class="text-highlighted">{{ fill(t.pilot_file_drop_what, { at: when(leaving.file.mtime), size: sizeOf(leaving.file.size_bytes) }) }}</p></template>
      <template #footer><UButton id="drop-go" size="xl" color="error" icon="i-lucide-trash-2" :loading="state.busy.endsWith('_delete_backup')" @click="drop">{{ t.pilot_file_drop_go }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="leaving = null">{{ t.pilot_draft_cancel }}</UButton></template>
    </UModal>
    <UModal v-model:open="isNoted" :description="noted ? when(noted.mtime) : ''">
      <template #title><DialogTitle icon="i-lucide-pencil">{{ t.pilot_file_note }}</DialogTitle></template>
      <template #body><form id="noting" @submit.prevent="keep"><UTextarea id="note-text" v-model="note" :rows="4" :maxlength="2000" size="xl" class="w-full" autofocus :aria-label="t.pilot_file_note" /></form></template>
      <template #footer><UButton id="note-save" type="submit" form="noting" size="xl" icon="i-lucide-check" :loading="state.busy === 'onthefly_update_comment'">{{ t.pilot_fields_save }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="noted = null">{{ t.pilot_draft_cancel }}</UButton></template>
    </UModal>
  </Box>
</template>
