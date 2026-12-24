<script setup>
// The page steps back and every other one appears.
import { computed, nextTick, onMounted, ref } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import LoadingBones from './LoadingBones.vue'
import { ICONS, TILES, findPages, pageAddress, scoreColor } from './panorama.js'

const props = defineProps({
  words: { type: Object, required: true },
  settings: { type: Object, required: true },
  state: { type: Object, required: true },
  panorama: { type: Object, required: true },
  // Page the user comes from
  page: { type: String, required: true },
  // What the page does by itself, without being loaded again: newItem, sendSecret, openItem
  local: { type: Object, required: true },
  top: { type: Number, required: true }
})
// `gone`: another page is being opened, unless the user stays to save something
const emit = defineEmits(['close', 'gone'])
const w = props.words
const state = props.state
const { pages } = props.panorama

const tiles = TILES.map(name => pages.find(entry => entry.page === name)).filter(Boolean)
const others = pages.filter(entry => !TILES.includes(entry.page))
const foundPages = computed(() => findPages(pages, state.term))
const nothing = computed(() => !state.searching && foundPages.value.length + state.found.length === 0)
const itemAddress = item => pageAddress('items', { group: item.folder, id: item.id })
const LARGE = { items: 'col-span-2 row-span-2', search: 'sm:col-span-2' }
const SLIM = ['search', 'import', 'export']
const HELP = { search: w.frame_search_help, import: 'CSV, KeePass, Bitwarden…', export: 'CSV, XML, PDF' }
// What each tile waits for
const SOURCE = { items: 'recent', favourites: 'favourites', 'utilities.renewal': 'renewal', dashboard: 'score', kb: 'article' }
const waits = page => state.reading.includes(SOURCE[page]) && state[SOURCE[page]] === null
const lists = computed(() => ({ items: state.recent?.slice(0, 5) ?? [], favourites: state.favourites?.slice(0, 2) ?? [] }))
const day = seconds => new Date(seconds * 1000).toLocaleDateString(document.documentElement.lang || undefined, { dateStyle: 'medium' })
const copyLabel = item => w.frame_copy_password.replace('#name#', () => item.label)

// ---- the page shrinks into its tile, and a tile grows into its page
const scroller = ref(null)
const zoom = (name, out) => {
  const box = scroller.value
  if (box === null || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return Promise.resolve()
  const all = box.getBoundingClientRect()
  const tile = (box.querySelector(`[data-tile="${name}"]`) ?? box.querySelector('[data-tile=others]') ?? box).getBoundingClientRect()
  const x = tile.left - all.left + tile.width / 2
  const y = tile.top - all.top + tile.height / 2
  box.style.transformOrigin = `${x}px ${y}px`
  const far = { transform: `translate(${all.width / 2 - x}px, ${all.height / 2 - y}px) scale(${Math.min(4, all.width / tile.width)})`, opacity: 0 }
  const near = { transform: 'none', opacity: 1 }
  return box.animate(out ? [near, far] : [far, near], { duration: 260, easing: 'cubic-bezier(.3,.7,.2,1)', fill: out ? 'forwards' : 'none' }).finished
}
const leave = () => zoom(props.page, true)
defineExpose({ leave })

onMounted(() => {
  zoom(props.page, false)
  // On a phone the keyboard would hide the tiles
  if (window.matchMedia('(pointer: fine)').matches) {
    nextTick(() => document.getElementById('panorama-search')?.focus())
  }
})

const plain = event => event.button === 0 && !(event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)
// The address is followed meanwhile: a click that opens a tab stays the browser's
const go = (event, name) => {
  if (!plain(event)) return
  if (name === props.page) {
    event.preventDefault()
    emit('close')
  } else {
    zoom(name, true).then(() => emit('gone'))
  }
}
const act = (event, name, ...values) => {
  if (plain(event) && props.local[name]) {
    event.preventDefault()
    props.local[name](...values)
  }
}
const openFirst = () => scroller.value?.querySelector('#panorama-found a')?.click()
</script>

<template>
  <div class="fixed inset-x-0 bottom-0 z-[45] overflow-hidden" :style="{ top: top + 'px' }">
    <div id="panorama" ref="scroller" role="dialog" :aria-label="w.frame_pages" class="h-full overflow-y-auto overscroll-contain bg-muted text-default">
      <div class="max-w-7xl mx-auto px-3 sm:px-6 py-4 sm:py-6">
        <div class="flex flex-wrap items-center gap-2 sm:gap-3">
          <UInput id="panorama-search" :model-value="state.term" class="w-full sm:flex-1 sm:min-w-72 sm:w-auto" size="xl" icon="i-lucide-search" autocomplete="off" maxlength="100" :placeholder="w.frame_go_to" :aria-label="w.frame_go_to" :ui="{ base: 'min-h-12 text-base' }" @update:model-value="panorama.type" @keydown.enter="openFirst" />
          <UButton v-if="settings.newItem" id="go-new-item" size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-plus" :to="pageAddress('items', { action: 'new' })" @click="event => act(event, 'newItem')">{{ w.vault_new_item }}</UButton>
          <UButton v-if="settings.sendSecret" id="go-send-secret" size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-send" :to="pageAddress('items', { action: 'send' })" @click="event => act(event, 'sendSecret')">{{ w.secure_send_send_a_secret }}</UButton>
          <UButton id="go-generate" size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-dices" :loading="state.generating" @click="panorama.generate()">{{ w.frame_generate }}</UButton>
        </div>

        <div v-if="state.term.trim()" id="panorama-found" class="mt-4 p-2 rounded-xl border border-default bg-default" aria-live="polite">
          <a v-for="entry in foundPages" :key="entry.page" :href="pageAddress(entry.page)" :data-page="entry.page" class="flex items-center gap-3 min-h-11 px-3 rounded-lg hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary" @click="event => go(event, entry.page)">
            <UIcon :name="ICONS[entry.page]" class="size-5 shrink-0 text-primary" /><span class="font-medium text-highlighted">{{ entry.label }}</span>
          </a>
          <a v-for="item in state.found" :key="item.id" :href="itemAddress(item)" :data-item="item.id" class="flex items-center gap-3 min-h-11 px-3 py-1.5 rounded-lg hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary" @click="event => act(event, 'openItem', item)">
            <UIcon name="i-lucide-key-round" class="size-5 shrink-0" />
            <span class="flex-1 min-w-0 sm:flex sm:gap-4 sm:justify-between"><span class="block truncate text-highlighted">{{ item.label }}</span><span class="block truncate text-sm text-muted">{{ item.path }}</span></span>
          </a>
          <LoadingBones v-if="state.searching && !state.found.length" shape="lines" :count="3" :label="w.loading" />
          <p v-if="nothing" class="px-3 py-2.5 text-muted">{{ w.frame_nothing }}</p>
        </div>

        <div v-else class="mt-4 grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3.5">
          <section
            v-for="tile in tiles" :key="tile.page" :data-tile="tile.page" :class="[LARGE[tile.page], SLIM.includes(tile.page) ? '' : 'min-h-32 sm:min-h-40', tile.page === page ? 'border-primary ring ring-primary' : 'border-default hover:border-primary']"
            class="relative min-w-0 flex flex-col gap-2 p-3 sm:p-4 rounded-2xl border bg-default transition hover:shadow-lg"
          >
            <h2>
              <a :href="pageAddress(tile.page)" :aria-current="tile.page === page ? 'page' : undefined" class="flex items-start gap-2 sm:text-lg leading-tight font-semibold text-highlighted after:absolute after:inset-0 after:rounded-2xl focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary" @click="event => go(event, tile.page)">
                <UIcon :name="ICONS[tile.page]" class="size-5 shrink-0 text-primary" /><span class="min-w-0 break-words">{{ tile.label }}</span>
              </a>
            </h2>
            <p v-if="tile.page === 'items' && lists.items.length" class="text-sm text-muted">{{ w.frame_last_opened }}</p>
            <div v-if="waits(tile.page)" data-bones class="tp-late mt-1 space-y-4" aria-hidden="true"><USkeleton v-for="index in tile.page === 'items' ? 5 : 2" :key="index" class="bg-accented h-4" :class="index % 2 ? 'w-3/4' : 'w-1/2'" /></div>
            <ul v-else-if="lists[tile.page]?.length" class="mt-auto divide-y divide-default">
              <li v-for="item in lists[tile.page]" :key="item.id" class="relative z-10 flex items-center min-h-11">
                <a :href="itemAddress(item)" :data-item="item.id" class="flex-1 min-w-0 py-2.5 truncate rounded hover:underline focus-visible:outline-2 focus-visible:outline-primary" @click="event => act(event, 'openItem', item)">{{ item.label }}</a>
                <CopyButton :label="copyLabel(item)" :copy="() => panorama.copyPassword(item.id)" />
              </li>
            </ul>
            <template v-else-if="tile.page === 'utilities.renewal' && state.renewal">
              <p id="tile-expired"><span class="text-4xl font-bold" :class="state.renewal.expired ? 'text-error' : 'text-highlighted'">{{ state.renewal.expired }}</span> {{ w.frame_expired }}</p>
              <p class="mt-auto text-sm text-muted">{{ w.frame_soon.replace('#count#', state.renewal.soon).replace('#days#', settings.soonDays) }}</p>
            </template>
            <template v-else-if="tile.page === 'dashboard' && state.score !== null">
              <p id="tile-score"><span class="text-4xl font-bold text-highlighted">{{ state.score }}</span> {{ w.frame_out_of }}</p>
              <div class="mt-auto h-2.5 rounded-full bg-accented overflow-hidden" aria-hidden="true"><div class="h-full rounded-full" :style="{ width: state.score + '%', background: scoreColor(state.score) }" /></div>
            </template>
            <template v-else-if="tile.page === 'kb' && state.article">
              <a id="tile-article" :href="pageAddress('kb', { id: state.article.id })" class="relative z-10 line-clamp-2 break-words rounded hover:underline focus-visible:outline-2 focus-visible:outline-primary">{{ state.article.label }}</a>
              <p v-if="state.article.date" class="mt-auto text-sm text-muted">{{ w.frame_modified.replace('#date#', day(state.article.date)) }}</p>
            </template>
            <p v-else-if="HELP[tile.page]" class="text-sm text-muted">{{ HELP[tile.page] }}</p>
          </section>

          <section v-if="others.length" data-tile="others" class="col-span-full p-3 sm:p-4 rounded-2xl border border-default bg-default">
            <h2 class="sm:text-lg font-semibold text-highlighted mb-1">{{ w.frame_manage }}</h2>
            <ul class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-x-2 -mx-2">
              <li v-for="entry in others" :key="entry.page">
                <a :href="pageAddress(entry.page)" :data-page="entry.page" class="flex items-center gap-2.5 min-h-11 px-2 py-1.5 leading-tight rounded-lg hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary" @click="event => go(event, entry.page)">
                  <UIcon :name="ICONS[entry.page]" class="size-5 shrink-0 text-muted" /><span class="min-w-0 break-words">{{ entry.label }}</span>
                </a>
              </li>
            </ul>
          </section>
        </div>
      </div>
    </div>
  </div>
</template>
