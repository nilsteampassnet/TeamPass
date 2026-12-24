<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue'
import AppBar from '../frame/AppBar.vue'
import FavouriteEntry from './FavouriteEntry.vue'
import { arrange, groupByFolder } from './flow.js'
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
props.shell.toast = useToast()

const sorts = [
  { value: 'recent', label: t.favorites_sort_recent },
  { value: 'label', label: t.favorites_sort_label },
  { value: 'folder', label: t.favorites_sort_folder },
  { value: 'used', label: t.favorites_sort_used }
]
const views = [
  { value: 'grid', label: t.favorites_view_grid, icon: 'i-lucide-layout-grid' },
  { value: 'list', label: t.favorites_view_list, icon: 'i-lucide-list' }
]
const found = computed(() => arrange(state.items, state.term, state.sort))
const groups = computed(() => state.grouped ? groupByFolder(found.value) : [{ id: 0, title: '', items: found.value }])
const day = seconds => new Date(seconds * 1000).toLocaleDateString(document.documentElement.lang || undefined)


const focusSearch = () => document.getElementById('search')?.focus()
const clear = () => {
  state.term = ''
  focusSearch()
}
const onKey = event => {
  const typing = /^(?:INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName ?? '')
  if (((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') || (event.key === '/' && !typing)) {
    event.preventDefault()
    focusSearch()
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" page="favourites" :title="t.favorites">
        <template #search>
          <UInput id="search" v-model="state.term" class="w-full" size="xl" icon="i-lucide-search" autocomplete="off" :placeholder="t.favorites_search_placeholder" :aria-label="t.favorites_search_placeholder" :ui="{ base: 'text-base', trailing: 'pe-1' }" @keydown.esc="clear">
            <template #trailing>
              <UButton v-if="state.term" id="clear-search" icon="i-lucide-x" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="t.favorites_clear_search" @click="clear" />
              <span v-else class="hidden sm:flex pe-2 text-sm text-muted">Ctrl K</span>
            </template>
          </UInput>
        </template>
      </AppBar>

      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-5">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-3 mb-4">
            <div class="flex-1 min-w-40">
              <h1 class="text-2xl font-bold text-highlighted">{{ t.favorites }}</h1>
              <p id="count" class="text-sm text-muted" aria-live="polite">{{ state.loaded ? t.vault_count.replace('#count#', found.length) : t.loading }}</p>
            </div>
            <div v-if="state.items.length" class="flex items-center gap-2 max-sm:w-full">
              <USelect id="sort" :model-value="state.sort" value-key="value" size="lg" class="min-h-11 max-sm:flex-1 sm:w-52" :items="sorts" :aria-label="t.find_sort" :title="t.find_sort" @update:model-value="sort => flow.setDisplay({ sort })" />
              <UButton id="group" size="lg" class="size-11 justify-center" icon="i-lucide-folder-tree" :color="state.grouped ? 'primary' : 'neutral'" :variant="state.grouped ? 'soft' : 'outline'" :aria-pressed="state.grouped" :aria-label="t.favorites_group_by_folder" :title="t.favorites_group_by_folder" @click="flow.setDisplay({ grouped: !state.grouped })" />
              <div role="group" :aria-label="t.favorites_view_mode" class="flex rounded-md ring ring-inset ring-accented">
                <UButton v-for="view in views" :id="'view-' + view.value" :key="view.value" class="size-11 justify-center" :icon="view.icon" :color="state.view === view.value ? 'primary' : 'neutral'" :variant="state.view === view.value ? 'soft' : 'ghost'" :aria-pressed="state.view === view.value" :aria-label="view.label" :title="view.label" @click="flow.setDisplay({ view: view.value })" />
              </div>
            </div>
          </div>

          <div v-if="state.unavailable.length" id="unavailable" class="mb-5 rounded-lg border border-warning/40 bg-warning/10 p-4">
            <p class="flex gap-3 text-highlighted"><UIcon name="i-lucide-unlink" class="size-5 shrink-0 mt-0.5 text-warning" /><span>{{ t.favorites_unavailable.replace('%d', state.unavailable.length) }}</span></p>
            <div class="flex flex-wrap gap-2 mt-3 sm:ps-8">
              <UButton id="show-unavailable" size="lg" class="min-h-11" color="neutral" variant="outline" :icon="state.showUnavailable ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" :aria-expanded="state.showUnavailable" @click="state.showUnavailable = !state.showUnavailable">{{ t.details }}</UButton>
              <UButton id="clean-up" size="lg" class="min-h-11" color="warning" variant="soft" icon="i-lucide-brush-cleaning" :loading="state.cleaning" @click="flow.cleanUp()">{{ t.favorites_cleanup }}</UButton>
            </div>
            <ul v-if="state.showUnavailable" id="unavailable-list" class="mt-3 sm:ms-8 rounded-lg border border-default bg-default divide-y divide-default">
              <li v-for="item in state.unavailable" :key="item.id" :data-item="item.id" class="flex items-center gap-2 ps-4 pe-1 py-1">
                <span class="flex-1 min-w-0">
                  <span class="block">{{ t.favorites_unavailable_item }} #{{ item.id }}</span>
                  <span class="block text-sm text-muted">{{ t.favorites_added_on }} {{ day(item.added) }}</span>
                </span>
                <UButton data-remove class="size-11 justify-center" icon="i-lucide-x" color="neutral" variant="ghost" :disabled="state.busy.includes(item.id)" :aria-label="t.item_menu_del_from_fav" :title="t.item_menu_del_from_fav" @click="flow.remove(item.id)" />
              </li>
            </ul>
          </div>

          <section v-for="group in groups" :key="group.id" :class="group.title && 'mb-6'">
            <h2 v-if="group.title" class="mb-2 font-semibold"><a :href="'index.php?page=items&group=' + group.id" class="inline-flex items-center gap-2 text-highlighted hover:underline"><UIcon name="i-lucide-folder" class="size-5 text-toned shrink-0" />{{ group.title }}</a></h2>
            <ul v-if="group.items.length" data-entries :class="state.view === 'grid' ? 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3' : 'rounded-xl border border-default bg-default divide-y divide-default overflow-hidden'">
              <FavouriteEntry v-for="item in group.items" :key="item.id" :item="item" :card="state.view === 'grid'" :grouped="state.grouped" :texts="t" :state="state" :flow="flow" />
            </ul>
          </section>

          <div v-if="state.problem" class="px-8 py-14 text-center">
            <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton>
          </div>
          <LoadingBones v-else-if="!state.loaded" id="bones" icon :shape="state.view === 'grid' ? 'cards' : 'rows'" :class="state.view !== 'grid' && 'rounded-xl border border-default bg-default overflow-hidden'" />
          <div v-else-if="!state.items.length" id="empty" class="px-4 py-14 text-center">
            <UIcon name="i-lucide-star" class="size-12 text-dimmed mx-auto" />
            <p class="mt-3 text-lg font-semibold text-highlighted">{{ t.currently_no_favorites }}</p>
            <p class="mt-1 mb-4 text-muted text-balance">{{ t.favorites_empty_help }}</p>
            <UButton to="index.php?page=items" size="lg" class="min-h-11" icon="i-lucide-folder-open">{{ t.favorites_browse_items }}</UButton>
          </div>
          <div v-else-if="!found.length" id="no-match" class="px-4 py-14 text-center">
            <UIcon name="i-lucide-search-x" class="size-12 text-dimmed mx-auto" />
            <p class="mt-3 mb-4 text-muted">{{ t.favorites_no_match }}</p>
            <UButton size="lg" color="neutral" variant="outline" class="min-h-11" @click="clear">{{ t.favorites_clear_search }}</UButton>
          </div>
        </div>
      </main>
    </div>
  </UApp>
</template>
