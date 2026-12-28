<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import PageShell from '../frame/PageShell.vue'
import { PROTECTED, findFolders } from './flow.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  strength: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts

const found = computed(() => findFolders(config.folders, state.term))
const chosen = computed(() => new Set(state.selected))

const formats = [
  { value: 'csv', label: t.csv, icon: 'i-lucide-table' },
  { value: 'xml', label: t.export_format_keepass_xml, icon: 'i-lucide-file-code' },
  ...(config.settings.html ? [{ value: 'html', label: `${t.html.toUpperCase()} (${t.offline})`, icon: 'i-lucide-file-lock' }] : []),
  { value: 'pdf', label: t.pdf, icon: 'i-lucide-file-text' }
]
const isProtected = computed(() => PROTECTED.includes(state.format))

const shown = ref(false)
const measured = ref(false)
const levels = [t.complex_level1, t.complex_level2, t.complex_level3, t.complex_level4, t.complex_level5]
const score = computed(() => measured.value && state.password !== '' ? props.strength.measure(state.password).score : -1)
const loadMeasure = async () => {
  await props.strength.load()
  measured.value = true
}

// The outcome is below the button, maybe out of sight
const outcome = ref(null)
watch(() => state.problem + state.saved, async text => {
  if (text !== '') {
    await nextTick()
    outcome.value?.scrollIntoView({ block: 'nearest' })
  }
})

// A closed tab stops the export
const warn = event => {
  if (state.running) event.preventDefault()
}
onMounted(() => window.addEventListener('beforeunload', warn))
onBeforeUnmount(() => window.removeEventListener('beforeunload', warn))
</script>

<template>
  <PageShell :config="config" :state="state" :flow="flow" :shell="shell" page="export" :title="t.export_items">
    <form class="mt-4 space-y-5" @submit.prevent="flow.run()">
      <section class="rounded-xl border border-default bg-default p-4 sm:p-5">
        <div class="flex flex-wrap items-baseline gap-x-3 mb-3">
          <h2 class="text-lg font-semibold text-highlighted">{{ t.select_folders_to_export }}</h2>
          <p id="count" class="text-sm text-muted" aria-live="polite">{{ t.export_selected_folders.replace('#count#', state.selected.length) }}</p>
        </div>
        <div class="flex flex-wrap gap-2 mb-3">
          <SearchInput id="search" v-model="state.term" size="lg" class="w-full sm:flex-1" :placeholder="t.vault_search_folder" :clear-label="t.vault_clear_search" :aria-label="t.vault_search_folder" :ui="{ base: 'min-h-11 text-base' }" @keydown.enter.prevent />
          <UButton id="all" size="lg" class="min-h-11 max-sm:flex-1 justify-center" color="neutral" variant="outline" icon="i-lucide-list-checks" :disabled="state.running" @click="flow.selectAll()">{{ t.select_all }}</UButton>
          <UButton id="none" size="lg" class="min-h-11 max-sm:flex-1 justify-center" color="neutral" variant="outline" icon="i-lucide-list-x" :disabled="state.running" @click="flow.selectNone()">{{ t.unselect_all }}</UButton>
        </div>
        <ul v-if="found.length" id="folders" class="max-h-80 overflow-y-auto rounded-lg border border-default py-1">
          <li v-for="folder in found" :key="folder.id">
            <label class="flex items-center gap-3 min-h-11 pe-3 cursor-pointer hover:bg-elevated/60" :style="{ paddingInlineStart: `${0.75 + (state.term ? 0 : Math.min(folder.depth, 6) * 1.25)}rem` }">
              <input type="checkbox" class="size-5 shrink-0 accent-primary" :data-folder="folder.id" :checked="chosen.has(folder.id)" :disabled="state.running" @change="flow.toggle(folder.id)">
              <UIcon :name="folder.personal ? 'i-lucide-user-round' : 'i-lucide-folder'" class="size-5 shrink-0 text-toned" />
              <span class="min-w-0"><span class="block truncate">{{ folder.title }}</span><span v-if="state.term && folder.path" class="block text-sm text-muted truncate">{{ folder.path }}</span></span>
            </label>
          </li>
        </ul>
        <p v-else id="no-folder" class="py-6 text-center text-muted">{{ config.folders.length ? t.vault_folder_not_found : t.vault_no_folder }}</p>
      </section>

      <section class="rounded-xl border border-default bg-default p-4 sm:p-5 space-y-4">
        <h2 id="format-title" class="text-lg font-semibold text-highlighted">{{ t.export_format_type }}</h2>
        <div role="radiogroup" aria-labelledby="format-title" class="grid gap-3 grid-cols-2 lg:grid-cols-4">
          <label
            v-for="format in formats" :key="format.value"
            class="flex items-center gap-3 rounded-lg border p-3 min-h-14 cursor-pointer hover:bg-elevated/60 has-focus-visible:outline-2 has-focus-visible:outline-primary"
            :class="state.format === format.value ? 'border-primary ring-1 ring-primary' : 'border-default'"
          >
            <input type="radio" name="format" class="sr-only" :value="format.value" :checked="state.format === format.value" :disabled="state.running" @change="flow.setFormat(format.value)">
            <UIcon :name="format.icon" class="size-5 shrink-0 text-toned" /><span class="min-w-0">{{ format.label }}</span>
          </label>
        </div>

        <p v-if="!isProtected" id="plain" class="flex gap-3 rounded-lg border border-warning/40 bg-warning/10 p-3 text-highlighted"><UIcon name="i-lucide-triangle-alert" class="size-5 shrink-0 mt-0.5 text-warning" /><span>{{ t.export_plain_text_warning }}</span></p>
        <UFormField v-else :label="t.file_protection_password" :help="t.export_password_hint">
          <UInput id="password" :model-value="state.password" :type="shown ? 'text' : 'password'" size="xl" class="w-full sm:max-w-md" autocomplete="new-password" :disabled="state.running" :ui="{ trailing: 'pe-1' }" @focus="loadMeasure" @update:model-value="password => flow.change({ password })">
            <template #trailing><UButton id="show" :icon="shown ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="(shown ? t.vault_hide : t.vault_show).replace('#what#', t.file_protection_password)" @click="shown = !shown" /></template>
          </UInput>
          <div v-if="score >= 0" class="flex items-center gap-3 mt-2 sm:max-w-md">
            <UProgress :model-value="score + 1" :max="5" :color="score === 0 ? 'error' : score === 1 ? 'warning' : 'success'" class="flex-1" :aria-label="t.vault_strength" />
            <span id="strength" class="text-sm text-muted">{{ levels[score] }}</span>
          </div>
        </UFormField>

        <UFormField :label="t.filename">
          <UInput id="name" :model-value="state.name" size="xl" class="w-full sm:max-w-md" maxlength="150" autocomplete="off" :disabled="state.running" @update:model-value="name => flow.change({ name })"><template #trailing><span class="text-muted">.{{ state.format }}</span></template></UInput>
        </UFormField>
      </section>

      <UButton id="run" type="submit" size="xl" class="min-h-11 max-sm:w-full justify-center" icon="i-lucide-download" :loading="state.running">{{ t.export }}</UButton>
      <div ref="outcome" class="scroll-mb-5 space-y-5">
        <p v-if="state.problem" id="problem" role="alert" class="flex gap-3 rounded-lg border border-error/40 bg-error/10 p-3 text-highlighted"><UIcon name="i-lucide-circle-alert" class="size-5 shrink-0 mt-0.5 text-error" /><span>{{ state.problem }}</span></p>
        <p v-if="state.saved" id="saved" role="status" class="flex gap-3 rounded-lg border border-success/40 bg-success/10 p-3 text-highlighted"><UIcon name="i-lucide-check" class="size-5 shrink-0 mt-0.5 text-success" /><span class="min-w-0 break-words">{{ t.export_saved.replace('#name#', () => state.saved) }}</span></p>
        <div v-if="state.running" id="progress" role="status">
          <p class="mb-2 text-muted">{{ t.exporting_items }}…</p>
          <UProgress :model-value="state.format === 'pdf' && state.progress < 100 ? state.progress : null" :aria-label="t.exporting_items" />
        </div>
      </div>
    </form>
  </PageShell>
</template>
