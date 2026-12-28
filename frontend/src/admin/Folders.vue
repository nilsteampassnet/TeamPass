<script setup>
// The shared folders, with what is asked of their passwords.
import { computed, ref, watch } from 'vue'
import SearchInput from '../frame/SearchInput.vue'
import ItemIcon from '../items/ItemIcon.vue'
import { chosenIcon, tint } from '../items/look.js'
import DropFolders from './DropFolders.vue'
import FoldAll from './FoldAll.vue'
import PinnedList from './PinnedList.vue'
import { fill } from './flow.js'
import { count, foldersFound } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const emit = defineEmits(['open'])
const t = props.config.texts
const MOST = 60
const ANY = -1

const page = computed(() => props.state.pages.rights)
const levels = computed(() => new Map(page.value.levels.map(({ id, name }) => [id, name])))
const term = ref('')
const level = ref(ANY)
const depth = ref(ANY)
const most = ref(MOST)
watch([term, level, depth], () => { most.value = MOST })
const levelItems = [{ value: ANY, label: t.pilot_folders_any_level }, ...page.value.levels.map(({ id, name }) => ({ value: id, label: name }))]
const deepest = computed(() => Math.max(0, ...page.value.folders.map(folder => folder.depth)))
const depthItems = computed(() => [{ value: ANY, label: t.pilot_folders_any_depth }, { value: 0, label: t.pilot_folders_root_only }, ...Array.from({ length: Math.max(0, deepest.value - 1) }, (_, at) => ({ value: at + 1, label: fill(t.pilot_folders_depth, { n: at + 2 }) }))])

const parents = computed(() => new Set(page.value.folders.map(({ parent }) => parent)))
const holders = computed(() => page.value.folders.filter(({ id }) => parents.value.has(id)).map(({ id }) => id))
const opened = ref(new Set(page.value.folders.length <= 40 ? page.value.folders.map(({ id }) => id) : []))
const isTree = computed(() => term.value.trim() === '' && level.value === ANY && depth.value === ANY)
const found = computed(() => foldersFound(page.value.folders, opened.value, { term: term.value, level: level.value === ANY ? null : level.value, depth: depth.value === ANY ? null : depth.value }))
const shown = computed(() => found.value.slice(0, most.value))
const unfold = id => {
  const next = new Set(opened.value)
  if (!next.delete(id)) next.add(id)
  opened.value = next
}
const say = ({ items, level: asked, renew }) => [
  count(t, 'pilot_folder_items', items),
  ...(levels.value.has(asked) ? [fill(t.pilot_folder_least, { level: levels.value.get(asked) })] : []),
  renew > 0 ? count(t, 'pilot_folder_renewed', renew) : t.pilot_folder_not_renewed
].join(' · ')

const picked = ref([])
const dropping = ref(false)
// What is gone, or no longer theirs, is no longer chosen
watch(page, ({ folders }) => { picked.value = picked.value.filter(id => folders.some(folder => folder.id === id && !folder.locked)) })
const pick = (id, on) => {
  dropping.value = false
  picked.value = on ? [...picked.value, id] : picked.value.filter(one => one !== id)
}
const unpick = () => {
  picked.value = []
  dropping.value = false
}
</script>

<template>
  <section class="rounded-2xl border border-default bg-default overflow-clip">
    <PinnedList :asked="[term, level, depth]" bar-class="bg-default">
      <template #bar>
        <div class="p-4 flex flex-wrap gap-3 border-b border-default">
          <SearchInput id="page-search" v-model="term" size="lg" class="flex-1 min-w-52" :placeholder="t.pilot_find_folder" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_folder" />
          <USelect id="folders-level" v-model="level" :items="levelItems" size="lg" class="w-48 max-sm:flex-1" :aria-label="t.pilot_folders_level" />
          <USelect v-if="deepest > 0" id="folders-depth" v-model="depth" :items="depthItems" size="lg" class="w-48 max-sm:flex-1" :aria-label="t.pilot_folders_depth_label" />
          <FoldAll v-if="holders.length && isTree" v-model:opened="opened" :texts="t" :parents="holders" />
        </div>
        <div v-if="picked.length" class="p-4 space-y-3 bg-(--tint) border-b border-default">
          <div class="flex flex-wrap items-center gap-3">
            <p id="folders-picked" class="flex-1 font-semibold text-highlighted" role="status">{{ count(t, 'pilot_folders_picked', picked.length) }}</p>
            <UButton v-if="!dropping" id="folders-drop" size="lg" color="error" variant="outline" icon="i-lucide-trash-2" @click="dropping = true">{{ t.delete }}</UButton>
            <UButton id="folders-unpick" size="lg" color="neutral" variant="ghost" @click="unpick">{{ t.pilot_folders_unpick }}</UButton>
          </div>
          <DropFolders v-if="dropping" :config="config" :state="state" :flow="flow" :done="done" :picked="picked" @keep="dropping = false" @gone="unpick" />
        </div>
      </template>
      <ul id="folders" class="p-2">
        <li v-for="folder in shown" :key="folder.id" class="group/line flex items-center gap-2 rounded-lg pe-2 min-h-13" :class="picked.includes(folder.id) ? 'bg-(--tint)' : 'hover:bg-elevated/60'">
          <span v-if="!page.readOnly" class="size-11 shrink-0 grid place-items-center"><UCheckbox v-if="!folder.locked" :id="'pick-' + folder.id" :model-value="picked.includes(folder.id)" size="xl" :aria-label="fill(t.pilot_pick, { who: folder.name })" @update:model-value="pick(folder.id, $event)" /></span>
          <span class="flex-1 min-w-0 flex items-center" :style="{ paddingInlineStart: Math.min(folder.depth, 6) * 20 + 'px' }">
            <button v-if="parents.has(folder.id) && isTree" :id="'unfold-' + folder.id" type="button" class="size-9 shrink-0 grid place-items-center rounded-lg cursor-pointer hover:bg-accented" :aria-expanded="opened.has(folder.id)" :aria-label="fill(t.pilot_fold, { folder: folder.name })" @click="unfold(folder.id)"><UIcon name="i-lucide-chevron-right" class="size-5 text-muted transition-transform" :class="opened.has(folder.id) && 'rotate-90'" /></button>
            <span v-else class="w-9 shrink-0" />
            <button :id="'open-' + folder.id" type="button" class="flex-1 min-w-0 min-h-13 py-1.5 flex items-center gap-3 text-start cursor-pointer" @click="emit('open', folder)">
              <span class="w-5 shrink-0 grid place-items-center" :class="!folder.color && 'text-primary'"><ItemIcon :icon="chosenIcon(folder.icon)" fallback="i-lucide-folder" v-bind="tint(folder.color)" /></span>
              <span class="flex-1 min-w-0 sm:flex sm:items-center sm:gap-4">
                <span class="block sm:flex-1 min-w-0 font-medium text-highlighted break-words">{{ folder.name }}<UIcon v-if="folder.safe" name="i-lucide-shield-check" class="inline-block ms-1.5 size-4 align-middle text-primary" :title="t.pilot_folder_protected" /><UIcon v-if="folder.locked" name="i-lucide-eye" class="inline-block ms-1.5 size-4 align-middle text-muted" :title="t.pilot_folder_locked" /></span>
                <span class="block sm:w-1/2 lg:w-104 sm:shrink-0 text-sm text-muted">{{ say(folder) }}</span>
              </span>
              <UIcon v-if="!page.readOnly" name="i-lucide-pencil" :class="folder.locked && 'invisible'" class="size-4 shrink-0 text-muted max-sm:hidden opacity-0 group-hover/line:opacity-100 group-focus-within/line:opacity-100" />
            </button>
          </span>
        </li>
      </ul>
      <p v-if="!page.folders.length" class="p-8 text-center text-muted">{{ t.pilot_folders_none }}</p>
      <p v-else-if="!shown.length" class="p-8 text-center text-muted">{{ t.pilot_folders_not_found }}</p>
      <button v-if="found.length > most" id="more-folders" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += MOST">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button>
    </PinnedList>
  </section>
</template>
