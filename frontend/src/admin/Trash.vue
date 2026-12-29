<script setup>
// What was deleted, and can still come back
import { computed, onMounted, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Chips from './Chips.vue'
import Facets from './Facets.vue'
import PinnedList from './PinnedList.vue'
import Timeline from './Timeline.vue'
import { fill } from './flow.js'
import { count, plain } from './pages.js'
import { NONE, barsOf, countIn, foldsOf, isIn, periodOf } from './timeline.js'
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
const ARTICLES = 'sources/kb.queries.php'
const STEP = 50

// Only the managers are told: an administrator changes everything
const isReader = computed(() => state.pages.trash.readOnly === true)
const things = ref(null)
// What the server kept, because it holds something its reader does not see
const left = ref([])
const failed = ref(false)
const read = async () => {
  const hasArticles = state.pages.trash.articles
  const [answer, articles] = await Promise.all([flow.read('recycled_bin_elements', null, SOURCE), hasArticles ? flow.read('load_deleted_kbs', null, ARTICLES) : { entries: [] }])
  failed.value = answer === null || articles === null
  if (failed.value) return
  const shape = (kind, thing) => ({ ...thing, key: kind + thing.id, kind, where: (kind === 'item' ? thing.folder_path : thing.path.split(' / ').slice(0, -1).join(' / ')), who: thing.name || thing.login })
  things.value = [...answer.folders.map(folder => shape('folder', folder)), ...answer.items.map(item => shape('item', item)), ...articles.entries.map(article => ({ ...article, id: article.trash_id, key: 'article' + article.trash_id, kind: 'article', where: article.category, who: article.deleted_by }))]
  picked.value = picked.value.filter(key => things.value.some(thing => thing.key === key))
  if (period.value.id === 'all') period.value = periodOf('all', today, oldest.value)
}
onMounted(read)

const kind = ref('')
const term = ref('')
const most = ref(STEP)
const picked = ref([])
const today = state.pages.trash.today
const oldest = computed(() => (things.value ?? []).map(({ moment }) => moment.slice(0, 10)).filter(Boolean).sort()[0] ?? today)
const period = ref(periodOf('all', today, today))
const span = ref(NONE)
const narrowed = ref({})
const facets = computed(() => [['who', t.pilot_trash_who], ['where', t.pilot_folder]].map(([id, name]) => ({
  id, name, items: [...new Set(things.value.map(thing => thing[id]).filter(Boolean))].sort((one, other) => one.localeCompare(other, undefined, { numeric: true })).map(value => ({ value, label: value }))
})).filter(({ items }) => items.length > 1))
const ORDERS = {
  recent: (one, other) => other.moment.localeCompare(one.moment),
  // Without a date, nothing says it is old
  old: (one, other) => (one.moment === '') - (other.moment === '') || one.moment.localeCompare(other.moment),
  name: (one, other) => one.label.localeCompare(other.label, undefined, { numeric: true, sensitivity: 'base' })
}
const order = ref('recent')
const orders = Object.keys(ORDERS).map(value => ({ value, label: t['pilot_trash_sort_' + value] }))
// Each filter counts what the others leave
const found = computed(() => things.value.filter(thing => Object.entries(narrowed.value).every(([id, value]) => value === undefined || thing[id] === value) && plain(`${thing.label} ${thing.where} ${thing.who}`).includes(plain(term.value.trim()))))
const isKind = thing => kind.value === '' || thing.kind === kind.value
// What has no date only shows while nothing is asked about the dates
const inTime = computed(() => found.value.filter(({ moment }) => isIn(moment, span.value.from ? span.value : period.value.id === 'all' ? NONE : period.value)))
const counts = computed(() => countIn(barsOf(period.value), found.value.filter(isKind).map(({ moment }) => moment)))
const kinds = computed(() => [['', t.pilot_everything], ['item', t.pilot_trash_items], ['folder', t.pilot_trash_folders], ...(things.value.some(thing => thing.kind === 'article') ? [['article', t.pilot_trash_articles]] : [])].map(([id, name]) => ({ id, name, count: inTime.value.filter(thing => id === '' || thing.kind === id).length })))
const list = computed(() => inTime.value.filter(isKind).sort(ORDERS[order.value]))
// Only what is seen can be picked
const chosen = computed(() => list.value.filter(({ key }) => picked.value.includes(key)))
const isAll = computed(() => list.value.length > 0 && chosen.value.length === list.value.length)
const pick = (key, on) => { picked.value = on ? [...picked.value, key] : picked.value.filter(one => one !== key) }
const about = thing => [
  thing.kind === 'article' ? fill(t.pilot_trash_category, { place: thing.where }) : thing.where ? fill(t.pilot_trash_was_in, { place: thing.where }) : t.pilot_trash_was_root,
  thing.who && thing.date ? fill(t.pilot_trash_by_on, { who: thing.who, date: thing.date }) : thing.date ? fill(t.pilot_trash_on, { date: thing.date }) : '',
  thing.kind === 'folder' ? (thing.items_count ? count(t, 'pilot_trash_holds', thing.items_count) : t.pilot_trash_holds_none) : ''
].filter(Boolean).join(', ')

const send = async (type, gone, one, many) => {
  left.value = []
  const ids = what => gone.filter(thing => thing.kind === what).map(({ id }) => id)
  const [folders, items, articles] = ['folder', 'item', 'article'].map(ids)
  if (folders.length + items.length && !await flow.askFormer(type, { folders, items }, {}, SOURCE)) return
  // The articles have their own handler. Refused, they stay picked, and what went before them is still told
  const refused = articles.length > 0 && !await flow.askFormer(type === 'restore_selected_objects' ? 'restore_deleted_kbs' : 'purge_deleted_kbs', { ids: articles }, {}, ARTICLES)
  const isRefused = ({ kind: what }) => refused && what === 'article'
  picked.value = gone.filter(isRefused).map(({ key }) => key)
  if (!refused) erasing.value = false
  await read()
  if (!failed.value) left.value = gone.filter(thing => !isRefused(thing) && things.value.some(({ key }) => key === thing.key))
  const went = gone.filter(thing => !isRefused(thing) && !left.value.includes(thing))
  if (went.length) props.done(went.length === 1 ? fill(one, { name: went[0].label }) : fill(many, { n: went.length }), null)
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
      <div v-if="left.length" id="trash-left" role="alert" class="rounded-2xl bg-warning/12 p-4 flex items-start gap-3">
        <UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-warning" />
        <p class="flex-1 min-w-0 break-words"><b class="block text-highlighted">{{ left.length === 1 ? fill(t.pilot_trash_left_one, { name: left[0].label }) : fill(t.pilot_trash_left_many, { n: left.length }) }}</b>{{ t.pilot_trash_left_help }}</p>
        <UButton id="trash-left-close" size="lg" color="neutral" variant="ghost" icon="i-lucide-x" :aria-label="t.close" @click="left = []" />
      </div>
      <PinnedList :folds="things.length ? foldsOf(true, span.from !== '') : 0" :asked="[kind, term, period, span, narrowed, order]" :bar-class="things.length ? 'bg-muted pb-4 space-y-4' : ''">
        <template #bar>
          <Timeline v-if="things.length" v-model:period="period" v-model:span="span" :texts="t" :title="t.pilot_topic_trash" :today="today" :oldest="oldest" :counts="counts" :say="n => count(t, 'pilot_trash_gone', n)" />
          <div v-if="things.length" class="flex flex-wrap items-center gap-3">
            <Chips v-model="kind" :items="kinds" :label="t.pilot_logs_kind" prefix="trash" />
            <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_trash_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_trash_find" class="flex-1 min-w-64" />
            <Facets v-model="narrowed" :texts="t" :facets="facets" />
            <USelect id="trash-order" v-model="order" :items="orders" size="xl" icon="i-lucide-arrow-down-up" class="w-64" :aria-label="t.pilot_sort" />
          </div>
        </template>
        <section class="rounded-2xl border border-default bg-default overflow-clip" :aria-label="t.pilot_topic_trash">
          <div v-if="list.length && !isReader" class="sticky top-(--pinned) z-10 border-b border-default px-3 py-2 min-h-14 flex flex-wrap items-center gap-2" :class="chosen.length ? 'bg-[color-mix(in_oklab,var(--ui-primary)_12%,var(--ui-bg))]' : 'bg-default'">
            <UCheckbox id="pick-all" :model-value="isAll ? true : chosen.length ? 'indeterminate' : false" size="xl" class="p-2 me-2" :label="chosen.length ? count(t, 'pilot_trash_picked', chosen.length) : t.pilot_trash_pick_all" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => { picked = on === true ? list.map(({ key }) => key) : [] }" />
            <template v-if="chosen.length">
              <UButton id="restore-many" size="lg" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="restore(chosen)">{{ t.pilot_trash_restore_many }}</UButton>
              <UButton id="erase-many" size="lg" color="error" variant="outline" icon="i-lucide-trash-2" :disabled="state.busy !== ''" @click="erasing = true">{{ t.pilot_trash_erase }}</UButton>
            </template>
          </div>
          <ul id="things" class="divide-y divide-default">
            <li v-for="thing in list.slice(0, most)" :key="thing.key" class="group flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2" :class="picked.includes(thing.key) ? 'bg-(--tint)' : 'hover:bg-elevated'">
              <UCheckbox v-if="!isReader" :id="'pick-' + thing.key" :model-value="picked.includes(thing.key)" size="xl" class="p-2" :aria-label="fill(t.pilot_pick, { who: thing.label })" :ui="{ base: 'cursor-pointer' }" @update:model-value="on => pick(thing.key, on === true)" />
              <UIcon :name="{ item: 'i-lucide-key-square', folder: 'i-lucide-folder', article: 'i-lucide-book-open' }[thing.kind]" class="size-6 shrink-0 text-primary" />
              <span class="flex-1 min-w-48"><b class="text-highlighted break-words">{{ thing.label }}</b><span class="block text-sm text-muted break-words">{{ about(thing) }}</span></span>
              <UButton v-if="!isReader" :id="'restore-' + thing.key" size="lg" color="neutral" variant="outline" icon="i-lucide-undo-2" class="pointer-fine:opacity-0 group-hover:opacity-100 group-focus-within:opacity-100" :disabled="state.busy !== ''" @click="restore([thing])">{{ t.pilot_trash_restore }}</UButton>
            </li>
            <li v-if="!list.length" class="p-10 text-center text-muted">{{ things.length ? t.pilot_trash_not_found : t.pilot_trash_empty }}</li>
            <li v-if="list.length > most"><button id="more-things" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: list.length - most }) }}</button></li>
          </ul>
        </section>
      </PinnedList>
    </template>

    <UModal v-model:open="erasing" :description="t.pilot_trash_erase_help">
      <template #title><DialogTitle icon="i-lucide-trash-2">{{ t.pilot_trash_erase }}</DialogTitle></template>
      <template #body>
        <p class="text-lg text-highlighted">{{ count(t, 'pilot_trash_erase_what', chosen.length) }}</p>
        <ul class="mt-2 list-disc ps-5"><li v-for="thing in chosen.slice(0, 6)" :key="thing.key" class="break-words">{{ thing.label }}</li><li v-if="chosen.length > 6">{{ fill(t.pilot_and_others, { n: chosen.length - 6 }) }}</li></ul>
        <div class="mt-5 flex gap-3"><UButton id="erase-go" size="xl" color="error" icon="i-lucide-trash-2" :loading="['delete_selected_objects', 'purge_deleted_kbs'].includes(state.busy)" @click="erase">{{ t.pilot_trash_erase }}</UButton><UButton id="erase-no" size="xl" color="neutral" variant="ghost" @click="erasing = false">{{ t.pilot_trash_keep }}</UButton></div>
      </template>
    </UModal>
  </div>
</template>
