<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import PageShell from '../frame/PageShell.vue'
import { SOURCES } from './flow.js'
import { sizeText } from '../shared/text.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts

const names = { csv: t.csv, keepass: t.keepass, bitwarden: t.import_format_bitwarden, lastpass: t.import_format_lastpass, '1password': t.import_format_1password, keepassxc: t.import_format_keepassxc }
const hints = { csv: t.import_hint_csv, keepass: t.import_hint_keepass, bitwarden: t.import_hint_bitwarden, lastpass: t.import_hint_lastpass, '1password': t.import_hint_1password, keepassxc: t.import_hint_keepassxc }
const statuses = {
  analyzing: { label: t.import_status_analyzing, color: 'neutral' },
  ready: { label: t.import_status_ready, color: 'info' },
  creating_folders: { label: t.import_status_creating_folders, color: 'warning' },
  importing_items: { label: t.import_status_importing_items, color: 'warning' },
  completed: { label: t.import_status_completed, color: 'success' },
  failed: { label: t.import_status_failed, color: 'error' }
}
const strategies = [{ value: 'import', label: t.during_import }, { value: 'tasksHandler', label: t.with_tasks_handler }]
// A select cannot hold an empty value
const accesses = [{ value: 'none', label: t.no_access }, { value: 'R', label: t.read }, { value: 'W', label: t.write }]
const folders = config.folders.map(folder => ({ value: folder.id, label: folder.path ? `${folder.path} › ${folder.title}` : folder.title }))

const accepted = computed(() => {
  const { types, size } = SOURCES[state.source]
  return t.import_file_accepted.replace('#types#', types.map(type => '.' + type).join(', ')).replace('#size#', sizeText(size))
})
const busy = computed(() => flow.isBusy())
const withFolders = computed(() => state.found?.canCreateFolders && state.found.folders > 0)
const running = computed(() => ['folders', 'items'].includes(state.phase))
const moment = seconds => new Date(seconds * 1000).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' })

const picker = ref(null)
const over = ref(false)
const pick = event => {
  const [file] = event.target.files
  event.target.value = ''
  if (file) flow.chooseFile(file)
}
const drop = event => {
  over.value = false
  const [file] = event.dataTransfer.files
  if (file) flow.chooseFile(file)
}

// A closed tab stops the import
const warn = event => {
  if (running.value) event.preventDefault()
}
onMounted(() => window.addEventListener('beforeunload', warn))
onBeforeUnmount(() => window.removeEventListener('beforeunload', warn))
</script>

<template>
  <PageShell :config="config" :state="state" :flow="flow" :shell="shell" page="import" :title="t.import_new_items">
    <form class="mt-4 space-y-5" @submit.prevent="flow.run()">
      <section class="rounded-xl border border-default bg-default p-4 sm:p-5 space-y-4">
        <h2 id="source-title" class="text-lg font-semibold text-highlighted">{{ t.import_select_source }}</h2>
        <div role="radiogroup" aria-labelledby="source-title" class="grid gap-3 grid-cols-2 sm:grid-cols-3">
          <label
            v-for="(name, source) in names" :key="source"
            class="flex items-center gap-3 rounded-lg border p-3 min-h-14 cursor-pointer hover:bg-elevated/60 has-focus-visible:outline-2 has-focus-visible:outline-primary"
            :class="state.source === source ? 'border-primary ring-1 ring-primary' : 'border-default'"
          >
            <input type="radio" name="source" class="sr-only" :value="source" :checked="state.source === source" :disabled="busy" @change="flow.setSource(source)">
            <UIcon :name="source === 'csv' ? 'i-lucide-table' : 'i-lucide-key-round'" class="size-5 shrink-0 text-toned" /><span class="min-w-0 truncate">{{ name }}</span>
          </label>
        </div>
        <p id="hint" class="flex gap-3 text-toned"><UIcon name="i-lucide-info" class="size-5 shrink-0 mt-0.5 text-primary" /><span>{{ hints[state.source] }} <a :href="config.helpUrl" target="_blank" rel="noopener noreferrer" class="text-primary underline">{{ t.get_tips_about_importation }}</a></span></p>

        <input id="picker" ref="picker" type="file" class="sr-only" tabindex="-1" aria-hidden="true" :accept="SOURCES[state.source].types.map(type => '.' + type).join()" @change="pick">
        <div v-if="state.file" id="file" class="flex flex-wrap items-center gap-3 rounded-lg border border-default px-4 py-3">
          <UIcon :name="state.phase === 'reading' ? 'i-lucide-loader-circle' : 'i-lucide-file-check'" class="size-6 shrink-0" :class="state.phase === 'reading' ? 'animate-spin text-toned' : 'text-success'" />
          <span class="flex-1 min-w-40">
            <span class="block font-medium text-highlighted break-all">{{ state.file.name }}</span>
            <span class="block text-sm text-muted" aria-live="polite">{{ state.phase === 'reading' ? t.reading_file : sizeText(state.file.size) }}<template v-if="state.found"> · {{ t.items }} : {{ state.found.items }}<template v-if="state.found.canCreateFolders"> · {{ t.folders }} : {{ state.found.folders }}</template></template></span>
          </span>
          <UButton v-if="state.phase === 'ready'" id="remove" size="lg" class="min-h-11" color="neutral" variant="ghost" icon="i-lucide-x" @click="flow.reset()">{{ t.cancel }}</UButton>
        </div>
        <button
          v-else id="drop" type="button" class="w-full rounded-lg border-2 border-dashed px-4 py-6 text-center cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary"
          :class="over ? 'border-primary bg-primary/10' : 'border-accented'" @click="picker.click()" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop"
        >
          <UIcon name="i-lucide-upload" class="size-6 text-toned" />
          <span class="block mt-1 font-medium text-highlighted">{{ t.import_choose_file }}</span>
          <span class="block text-sm text-muted">{{ accepted }}</span>
        </button>
      </section>

      <section v-if="state.phase === 'ready'" id="options" class="rounded-xl border border-default bg-default p-4 sm:p-5 space-y-4">
        <h2 class="text-lg font-semibold text-highlighted">{{ t.options }}</h2>
        <UFormField :label="t.where_shall_items_be_created">
          <USelectMenu id="folder" :model-value="state.options.folder" value-key="value" size="xl" class="w-full sm:max-w-xl" :items="folders" virtualize :placeholder="t.please_select_a_folder" :search-input="{ placeholder: t.vault_search_folder }" @update:model-value="flow.setFolder" />
        </UFormField>
        <p v-if="state.found && !state.found.canCreateFolders" id="flat" class="flex gap-3 rounded-lg border border-warning/40 bg-warning/10 p-3 text-highlighted"><UIcon name="i-lucide-triangle-alert" class="size-5 shrink-0 mt-0.5 text-warning" /><span>{{ t.import_flat_in_target_folder }}</span></p>
        <template v-if="withFolders">
          <UFormField :label="t.password_minimal_complexity_target_for_folders"><USelect id="complexity" v-model="state.options.complexity" value-key="value" size="xl" class="w-full sm:max-w-xl" :items="config.complexities" /></UFormField>
          <UFormField :label="t.access_right_for_roles_for_folders"><USelect id="access" :model-value="state.options.access || 'none'" value-key="value" size="xl" class="w-full sm:max-w-xl" :items="accesses" @update:model-value="access => { state.options.access = access === 'none' ? '' : access }" /></UFormField>
        </template>
        <UFormField v-if="state.source !== 'keepass'" :label="t.import_csv_keys_generation_strategy" :help="t.import_csv_keys_generation_strategy_tip"><USelect id="strategy" v-model="state.options.strategy" value-key="value" size="xl" class="w-full sm:max-w-xl" :items="strategies" /></UFormField>
        <UCheckbox id="edit-all" v-model="state.options.editAll" size="xl" :label="t.import_csv_anyone_can_modify_txt" />
        <UCheckbox id="edit-role" v-model="state.options.editRole" size="xl" :label="t.import_csv_anyone_can_modify_in_role_txt" />
      </section>

      <div v-if="state.problem" id="problem" role="alert" class="flex gap-3 rounded-lg border border-error/40 bg-error/10 p-3 text-highlighted">
        <UIcon name="i-lucide-circle-alert" class="size-5 shrink-0 mt-0.5 text-error" />
        <div class="min-w-0">
          <p>{{ state.problem }}</p>
          <p v-if="state.phase === 'stopped'" class="mt-1">{{ t.import_stopped.replace('#done#', state.done).replace('#total#', state.total) }}</p>
          <ul v-if="state.refused.length" id="refused" class="mt-1 list-disc ps-5"><li v-for="folder in state.refused" :key="folder.path"><strong>{{ folder.path }}</strong> : {{ folder.reason }}</li></ul>
        </div>
      </div>

      <div v-if="running" id="progress" role="status" class="rounded-xl border border-default bg-default p-4 sm:p-5">
        <p class="font-medium text-highlighted">{{ state.phase === 'folders' ? t.please_wait_folders_in_construction : t.please_wait_items_in_construction }}<template v-if="state.total"> ({{ state.done }} / {{ state.total }})</template></p>
        <UProgress class="my-3" :model-value="state.total ? state.done : null" :max="state.total || 100" :aria-label="t.progress" />
        <p class="text-sm text-muted">{{ t.import_leave_open }}</p>
      </div>

      <div v-if="state.result" id="result" role="status" class="flex gap-3 rounded-lg border p-3 text-highlighted" :class="state.result.failed ? 'border-warning/40 bg-warning/10' : 'border-success/40 bg-success/10'">
        <UIcon :name="state.result.failed ? 'i-lucide-triangle-alert' : 'i-lucide-check'" class="size-5 shrink-0 mt-0.5" :class="state.result.failed ? 'text-warning' : 'text-success'" />
        <div class="min-w-0">
          <p>{{ t.number_of_items_imported }} : {{ state.result.imported }}</p>
          <p v-if="state.result.failed">{{ t.number_of_items_failed }} : {{ state.result.failed }}</p>
          <ul v-if="state.result.reasons.length" class="list-disc ps-5"><li v-for="reason in state.result.reasons" :key="reason">{{ reason }}</li></ul>
        </div>
      </div>

      <div class="flex flex-wrap gap-2">
        <UButton v-if="state.phase === 'ready'" id="run" type="submit" size="xl" class="min-h-11 max-sm:w-full justify-center" icon="i-lucide-upload">{{ t.import }}</UButton>
        <UButton v-if="state.phase === 'stopped'" id="resume" size="xl" class="min-h-11 max-sm:w-full justify-center" icon="i-lucide-play" @click="flow.resume()">{{ t.import_continue }}</UButton>
        <template v-if="state.phase === 'done'">
          <UButton id="open-folder" size="xl" class="min-h-11 max-sm:w-full justify-center" icon="i-lucide-folder-open" :to="`index.php?page=items&group=${state.options.folder}`">{{ t.import_open_folder }}</UButton>
          <UButton id="another" size="xl" class="min-h-11 max-sm:w-full justify-center" color="neutral" variant="outline" icon="i-lucide-rotate-ccw" @click="flow.reset()">{{ t.import_another_file }}</UButton>
        </template>
      </div>
    </form>

    <section class="mt-8">
      <div class="flex items-center gap-2 mb-2">
        <h2 class="flex-1 text-lg font-semibold text-highlighted">{{ t.import_followup_title }}</h2>
        <UButton id="refresh" class="size-11 justify-center" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" :aria-label="t.refresh" :title="t.refresh" @click="flow.loadHistory()" />
      </div>
      <ul v-if="state.history.length" id="history" class="rounded-xl border border-default bg-default divide-y divide-default overflow-hidden">
        <li v-for="row in state.history" :key="row.id" :data-operation="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
          <span class="flex-1 min-w-40"><span class="block font-medium text-highlighted">{{ names[row.format] ?? row.format }}</span><span class="block text-sm text-muted">{{ moment(row.started) }}</span></span>
          <span class="text-sm text-toned">{{ t.items }} : {{ row.imported }} / {{ row.total }}<template v-if="row.folders"> · {{ t.folders }} : {{ row.folders }}</template><span v-if="row.failed" class="text-error"> · {{ t.import_followup_failed }} : {{ row.failed }}</span></span>
          <UBadge variant="soft" size="lg" :color="statuses[row.status]?.color ?? 'neutral'">{{ statuses[row.status]?.label ?? row.status }}</UBadge>
        </li>
      </ul>
      <LoadingBones v-else-if="!state.historyReady && !state.historyFailed" id="bones" class="rounded-xl border border-default bg-default overflow-hidden" :count="3" :label="t.loading" />
      <p v-else-if="state.historyReady" id="no-history" class="rounded-xl border border-default bg-default px-4 py-8 text-center text-muted">{{ t.import_followup_empty }}</p>
    </section>
  </PageShell>
</template>
