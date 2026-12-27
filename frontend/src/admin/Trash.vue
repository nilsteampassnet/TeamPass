<script setup>
// What was deleted, and can still come back
import { computed, onMounted, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Chips from './Chips.vue'
import Former from './Former.vue'
import { fill } from './flow.js'
import { count, plain } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const SOURCE = 'sources/utilities.queries.php'
const STEP = 50

const things = ref(null)
const failed = ref(false)
const read = async () => {
  const answer = await flow.read('recycled_bin_elements', null, SOURCE)
  failed.value = answer === null
  if (answer === null) return
  const shape = (kind, thing) => ({ ...thing, key: kind + thing.id, kind, where: (kind === 'item' ? thing.folder_path : thing.path.split(' / ').slice(0, -1).join(' / ')), who: thing.name || thing.login })
  things.value = [...answer.folders.map(folder => shape('folder', folder)), ...answer.items.map(item => shape('item', item))]
  picked.value = picked.value.filter(key => things.value.some(thing => thing.key === key))
}
onMounted(read)

const kind = ref('')
const term = ref('')
const most = ref(STEP)
const picked = ref([])
const kinds = computed(() => [['', t.pilot_everything], ['item', t.pilot_trash_items], ['folder', t.pilot_trash_folders]].map(([id, name]) => ({ id, name, count: things.value.filter(thing => id === '' || thing.kind === id).length })))
const list = computed(() => things.value.filter(thing => (kind.value === '' || thing.kind === kind.value) && plain(`${thing.label} ${thing.where} ${thing.who}`).includes(plain(term.value.trim()))))
// Only what is seen can be picked
const chosen = computed(() => list.value.filter(({ key }) => picked.value.includes(key)))
const isAll = computed(() => list.value.length > 0 && chosen.value.length === list.value.length)
const pick = (key, on) => { picked.value = on ? [...picked.value, key] : picked.value.filter(one => one !== key) }
const about = thing => [
  thing.where ? fill(t.pilot_trash_was_in, { place: thing.where }) : t.pilot_trash_was_root,
  thing.who && thing.date ? fill(t.pilot_trash_by_on, { who: thing.who, date: thing.date }) : thing.date ? fill(t.pilot_trash_on, { date: thing.date }) : '',
  thing.kind === 'folder' ? (thing.items_count ? count(t, 'pilot_trash_holds', thing.items_count) : t.pilot_trash_holds_none) : ''
].filter(Boolean).join(', ')

const send = async (type, gone, one, many) => {
  const ids = what => gone.filter(thing => thing.kind === what).map(({ id }) => id)
  if (!await flow.askFormer(type, { folders: ids('folder'), items: ids('item') }, {}, SOURCE)) return
  props.done(gone.length === 1 ? fill(one, { name: gone[0].label }) : fill(many, { n: gone.length }), null)
  picked.value = []
  erasing.value = false
  await read()
}
const restore = gone => send('restore_selected_objects', gone, t.pilot_trash_back_one, t.pilot_trash_back_many)
const erasing = ref(false)
const erase = () => send('delete_selected_objects', chosen.value, t.pilot_trash_erased_one, t.pilot_trash_erased_many)
</script>

<template>
  <div class="space-y-5">
    <div v-if="failed" class="p-8 text-center"><UButton size="lg" color="neutral" variant="outline" @click="read">{{ t.vault_try_again }}</UButton></div>
    <LoadingBones v-else-if="!things" shape="posture" :label="t.loading" />
    <template v-else>
      <div class="flex flex-wrap items-center gap-3">
        <Chips v-model="kind" :items="kinds" :label="t.pilot_logs_kind" prefix="trash" />
        <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_trash_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_trash_find" class="flex-1 min-w-64" />
      </div>
      <section class="rounded-2xl border border-default bg-default overflow-clip" :aria-label="t.pilot_topic_trash">
        <div v-if="list.length" class="sticky top-0 z-10 border-b border-default px-3 py-2 min-h-14 flex flex-wrap items-center gap-2" :class="chosen.length ? 'bg-[color-mix(in_oklab,var(--ui-primary)_12%,var(--ui-bg))]' : 'bg-default'">
          <UCheckbox id="pick-all" :model-value="isAll ? true : chosen.length ? 'indeterminate' : false" size="xl" class="p-2 me-2" :label="chosen.length ? count(t, 'pilot_trash_picked', chosen.length) : t.pilot_trash_pick_all" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => { picked = on === true ? list.map(({ key }) => key) : [] }" />
          <template v-if="chosen.length">
            <UButton id="restore-many" size="lg" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="restore(chosen)">{{ t.pilot_trash_restore_many }}</UButton>
            <UButton id="erase-many" size="lg" color="error" variant="outline" icon="i-lucide-trash-2" :disabled="state.busy !== ''" @click="erasing = true">{{ t.pilot_trash_erase }}</UButton>
          </template>
        </div>
        <ul id="things" class="divide-y divide-default">
          <li v-for="thing in list.slice(0, most)" :key="thing.key" class="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2" :class="picked.includes(thing.key) ? 'bg-(--tint)' : 'hover:bg-elevated'">
            <UCheckbox :id="'pick-' + thing.key" :model-value="picked.includes(thing.key)" size="xl" class="p-2" :aria-label="fill(t.pilot_pick, { who: thing.label })" :ui="{ base: 'cursor-pointer' }" @update:model-value="on => pick(thing.key, on === true)" />
            <UIcon :name="thing.kind === 'item' ? 'i-lucide-key-square' : 'i-lucide-folder'" class="size-6 shrink-0 text-primary" />
            <span class="flex-1 min-w-48"><b class="text-highlighted break-words">{{ thing.label }}</b><span class="block text-sm text-muted break-words">{{ about(thing) }}</span></span>
            <UButton :id="'restore-' + thing.key" size="lg" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="restore([thing])">{{ t.pilot_trash_restore }}</UButton>
          </li>
          <li v-if="!list.length" class="p-10 text-center text-muted">{{ things.length ? t.pilot_trash_not_found : t.pilot_trash_empty }}</li>
          <li v-if="list.length > most"><button id="more-things" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: list.length - most }) }}</button></li>
        </ul>
      </section>
    </template>
    <Former page="utilities.deletion" :name="t.pilot_former_trash">{{ t.pilot_former_trash_help }}</Former>

    <UModal v-model:open="erasing" :description="t.pilot_trash_erase_help">
      <template #title><DialogTitle icon="i-lucide-trash-2">{{ t.pilot_trash_erase }}</DialogTitle></template>
      <template #body>
        <p class="text-lg text-highlighted">{{ count(t, 'pilot_trash_erase_what', chosen.length) }}</p>
        <ul class="mt-2 list-disc ps-5"><li v-for="thing in chosen.slice(0, 6)" :key="thing.key" class="break-words">{{ thing.label }}</li><li v-if="chosen.length > 6">{{ fill(t.pilot_and_others, { n: chosen.length - 6 }) }}</li></ul>
        <div class="mt-5 flex gap-3"><UButton id="erase-go" size="xl" color="error" icon="i-lucide-trash-2" :loading="state.busy === 'delete_selected_objects'" @click="erase">{{ t.pilot_trash_erase }}</UButton><UButton id="erase-no" size="xl" color="neutral" variant="ghost" @click="erasing = false">{{ t.pilot_trash_keep }}</UButton></div>
      </template>
    </UModal>
  </div>
</template>
