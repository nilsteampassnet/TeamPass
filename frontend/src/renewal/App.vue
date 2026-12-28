<script setup>
import PageShell from '../frame/PageShell.vue'
import { SORTS, urgency } from './flow.js'
import LoadingBones from '../frame/LoadingBones.vue'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts

const names = { date: t.renewal_sort_nearest, latest: t.renewal_sort_furthest, label: t.security_dashboard_sort_label, folder: t.security_dashboard_sort_folder }
const sorts = SORTS.map(value => ({ value, label: names[value] }))
const badges = {
  expired: { label: t.renewal_badge_expired, color: 'error' },
  soon: { label: t.renewal_badge_soon, color: 'warning' }
}

const language = document.documentElement.lang || undefined
// The clock of the browser may be wrong: only the time spent on the page is read from it
const opened = Date.now()
const now = () => config.serverTime + (Date.now() - opened) / 1000
const level = deadline => urgency(deadline, now(), config.settings.soonDays)
const day = seconds => new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' })
const moment = seconds => new Date(seconds * 1000).toLocaleString(language)
const relative = new Intl.RelativeTimeFormat(language, { numeric: 'auto' })
const midnight = seconds => new Date(seconds * 1000).setHours(0, 0, 0, 0)
const distance = seconds => {
  const days = Math.round((midnight(seconds) - midnight(now())) / 86400000)
  const [unit, size] = Math.abs(days) < 60 ? ['day', 1] : Math.abs(days) < 730 ? ['month', 30.44] : ['year', 365.25]
  return relative.format(Math.round(days / size), unit)
}
</script>

<template>
  <PageShell :config="config" :state="state" :flow="flow" :shell="shell" page="utilities.renewal" :title="t.renewal">
    <p class="text-muted mb-4">{{ t.renewal_page_info }}</p>

    <div class="flex flex-wrap items-end gap-2 mb-3">
      <SearchInput id="search" :model-value="state.term" size="lg" class="w-full sm:flex-1 sm:min-w-60" maxlength="100" :placeholder="t.renewal_search" :clear-label="t.vault_clear_search" :aria-label="t.renewal_search" :ui="{ base: 'min-h-11 text-base' }" @update:model-value="flow.type" @keydown.enter="flow.load()" />
      <UFormField :label="t.select_date_showing_items_expiration" class="max-sm:flex-1 max-sm:min-w-36">
        <UInput id="until" type="date" :model-value="state.until" size="lg" class="w-full sm:w-44" :ui="{ base: 'min-h-11 text-base' }" @update:model-value="until => flow.setFilters({ until })" />
      </UFormField>
      <USelect id="sort" :model-value="state.sort" value-key="value" size="lg" class="min-h-11 max-sm:flex-1 max-sm:min-w-36 sm:w-52" :items="sorts" :aria-label="t.security_dashboard_sort" :title="t.security_dashboard_sort" @update:model-value="sort => flow.setFilters({ sort })" />
    </div>

    <div class="flex flex-wrap items-center gap-x-3 min-h-11 mb-1">
      <p id="count" class="text-sm text-muted" aria-live="polite">{{ !state.loaded ? t.loading : state.total ? t.security_dashboard_showing.replace('#shown#', state.rows.length).replace('#total#', state.total) : '' }}</p>
      <UButton v-if="flow.isFiltered()" id="clear" size="lg" class="min-h-11" color="neutral" variant="ghost" icon="i-lucide-x" @click="flow.clearFilters()">{{ t.renewal_all_deadlines }}</UButton>
    </div>

    <div v-if="state.problem" class="px-8 py-14 text-center">
      <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
      <UButton size="lg" color="neutral" variant="outline" @click="flow.load()">{{ t.vault_try_again }}</UButton>
    </div>
    <ul v-else-if="state.rows.length" id="rows" :aria-busy="state.loading" class="rounded-xl border border-default bg-default divide-y divide-default overflow-hidden" :class="state.loading && 'opacity-50'">
      <li v-for="row in state.rows" :key="row.id" :data-item="row.id">
        <a :href="`index.php?page=items&group=${row.folder}&id=${row.id}`" class="flex items-center gap-3 px-4 py-3 hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary">
          <span class="flex-1 min-w-0">
            <span class="block font-medium text-highlighted truncate" :title="row.label">{{ row.label }}</span>
            <span class="block text-sm text-muted truncate" :title="row.path">{{ row.path }}</span>
          </span>
          <span class="shrink-0 text-end" :title="moment(row.expires)">
            <span class="block text-toned">{{ day(row.expires) }}</span>
            <span class="block text-sm" :class="level(row.expires) === 'expired' ? 'text-error' : 'text-muted'">{{ distance(row.expires) }}</span>
          </span>
          <span class="w-28 shrink-0 max-md:hidden"><UBadge v-if="badges[level(row.expires)]" variant="soft" size="lg" :color="badges[level(row.expires)].color">{{ badges[level(row.expires)].label }}</UBadge></span>
          <UIcon name="i-lucide-chevron-right" class="size-5 shrink-0 text-dimmed" />
        </a>
      </li>
    </ul>
    <LoadingBones v-else-if="!state.loaded" id="bones" class="rounded-xl border border-default bg-default overflow-hidden" />
    <div v-else id="empty" class="rounded-xl border border-default bg-default px-4 py-12 text-center">
      <UIcon :name="flow.isFiltered() ? 'i-lucide-search-x' : 'i-lucide-calendar-check'" class="size-12 mx-auto" :class="flow.isFiltered() ? 'text-dimmed' : 'text-success'" />
      <p class="mt-3 text-muted">{{ flow.isFiltered() ? t.security_dashboard_no_match : t.renewal_none }}</p>
    </div>
    <div v-if="!state.problem && state.rows.length < state.total" class="mt-4 text-center">
      <UButton id="more" size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-chevron-down" :loading="state.loadingMore" @click="flow.loadMore()">{{ t.security_dashboard_load_more }} ({{ state.total - state.rows.length }})</UButton>
    </div>
  </PageShell>
</template>
