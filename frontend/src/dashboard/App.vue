<script setup>
import { computed, nextTick, ref } from 'vue'
import ScorePanel from './ScorePanel.vue'
import { INFORMATIVE, SCORED, SORTS, itemAddress } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true }
})
const { config } = props
const state = props.state
const t = config.texts
props.shell.toast = useToast()

const names = {
  breached: t.security_dashboard_breached,
  reused: t.security_dashboard_reused,
  weak: t.security_dashboard_weak,
  overdue: t.security_dashboard_overdue,
  orphaned: t.security_dashboard_orphaned,
  unassessed: t.security_dashboard_unassessed,
  no_expiry: t.security_dashboard_no_expiry,
  overshared: t.security_dashboard_overshared
}
const icons = {
  breached: 'i-lucide-shield-alert',
  reused: 'i-lucide-copy',
  weak: 'i-lucide-gauge',
  overdue: 'i-lucide-calendar-clock',
  orphaned: 'i-lucide-unlink',
  unassessed: 'i-lucide-circle-help',
  no_expiry: 'i-lucide-infinity',
  overshared: 'i-lucide-users-round'
}
const tones = { breached: 'error', reused: 'warning', weak: 'warning', overdue: 'warning', orphaned: 'neutral', unassessed: 'neutral', no_expiry: 'neutral', overshared: 'neutral' }
const colours = { error: 'text-error', warning: 'text-warning', neutral: 'text-toned' }
const groups = [{ id: 'scored', flags: SCORED }, { id: 'informative', flags: INFORMATIVE, title: t.security_score_calc_not_counted }]
const sortNames = {
  severity: t.security_dashboard_sort_severity,
  oldest: t.security_dashboard_sort_oldest,
  label: t.security_dashboard_sort_label,
  folder: t.security_dashboard_sort_folder
}
const sorts = SORTS.map(value => ({ value, label: sortNames[value] }))
const folders = computed(() => [{ id: 0, path: t.security_dashboard_all_groupings }, ...state.folders])

// The list is below the indicators, out of sight on a phone
const list = ref(null)
const showFlag = async flag => {
  if (state.filters.flag !== flag) {
    props.flow.toggleFlag(flag)
  }
  await nextTick()
  list.value?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
}
const flow = { ...props.flow, showFlag }

const language = document.documentElement.lang || undefined
const day = seconds => new Date(seconds * 1000).toLocaleDateString(language)
const moment = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })
const relative = new Intl.RelativeTimeFormat(language, { numeric: 'auto' })
const midnight = seconds => new Date(seconds * 1000).setHours(0, 0, 0, 0)
const age = seconds => {
  const days = Math.max(0, Math.round((midnight(config.serverTime) - midnight(seconds)) / 86400000))
  if (days < 60) return relative.format(-days, 'day')
  return days < 730 ? relative.format(-Math.floor(days / 30.44), 'month') : relative.format(-Math.floor(days / 365.25), 'year')
}

const dark = ref(document.documentElement.classList.contains('dark'))
const initials = computed(() => config.user.name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase())
const account = computed(() => [
  [{ label: config.user.name, type: 'label' }],
  [
    { label: t.my_profile, icon: 'i-lucide-user-round', to: 'index.php?page=profile' },
    { label: t.vault_session_left.replace('#minutes#', Math.ceil(state.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => flow.extendSession() },
    { label: t.a11y_toggle_theme, icon: dark.value ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: toggleTheme },
    { label: t.vault_classic_page, icon: 'i-lucide-undo-2', to: 'index.php?page=dashboard&ui=classic' }
  ],
  [{ label: t.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const left = computed(() => `${Math.floor(state.sessionLeft / 60)}:${String(state.sessionLeft % 60).padStart(2, '0')}`)
const sessionEnds = computed(() => state.sessionLeft > 0 && state.sessionLeft <= 120)

// Same cookie as the classic pages
const toggleTheme = () => {
  dark.value = !dark.value
  document.documentElement.classList.toggle('dark', dark.value)
  document.cookie = `teampass_theme=${dark.value ? 'dark' : 'light'};max-age=31536000;secure`
}
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="h-dvh flex flex-col overflow-hidden bg-muted text-default">
      <header class="bg-brand-500 dark:bg-brand-900 text-white flex items-center gap-2 px-2 sm:px-4 h-15 shrink-0">
        <a id="home" href="index.php?page=items" class="flex items-center gap-3 min-h-11 px-2 rounded-lg hover:bg-white/15 focus-visible:outline-2 lg:w-64 shrink-0" :aria-label="t.me_home" :title="t.me_home">
          <UIcon name="i-lucide-arrow-left" class="size-5" />
          <span class="grid place-items-center size-9 rounded-lg bg-white"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
          <span class="text-lg font-bold max-sm:hidden">{{ config.toolName }}</span>
        </a>
        <span class="flex-1" />
        <UDropdownMenu :items="account" :content="{ align: 'end' }" size="xl">
          <button id="account" type="button" class="size-11 grid place-items-center rounded-full cursor-pointer focus-visible:outline-2" :aria-label="t.vault_account.replace('#name#', config.user.name)">
            <span class="grid place-items-center size-9 rounded-full bg-white text-brand-700 font-bold text-sm"><template v-if="initials">{{ initials }}</template><UIcon v-else name="i-lucide-user-round" class="size-5" /></span>
          </button>
        </UDropdownMenu>
      </header>

      <div v-if="sessionEnds" id="session-ends" role="alert" class="flex flex-wrap items-center justify-center gap-3 px-4 py-2 bg-warning/15 text-highlighted border-b border-default">
        <span>{{ t.vault_session_ends.replace('#time#', left) }}</span>
        <UButton size="lg" @click="flow.extendSession()">{{ t.vault_session_extend }}</UButton>
      </div>

      <main class="flex-1 min-h-0 overflow-y-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-5 space-y-5">
          <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
            <div class="flex-1 min-w-60">
              <h1 class="text-2xl font-bold text-highlighted">{{ t.security_dashboard }}</h1>
              <p v-if="state.loaded" id="last-scan" class="text-sm text-muted">{{ t.security_dashboard_last_scan }} : {{ state.lastScan > 0 ? moment(state.lastScan) : t.security_dashboard_never }} · {{ t.security_dashboard_total_items }} : {{ state.itemsCount }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 max-sm:w-full">
              <UCheckbox v-if="config.settings.hibp" id="hibp" v-model="state.scan.hibp" size="lg" class="min-h-11 items-center" :disabled="state.scan.running" :label="t.security_dashboard_scan_hibp" />
              <UButton id="scan" size="lg" class="min-h-11 max-sm:w-full justify-center" icon="i-lucide-scan-search" :loading="state.scan.running" @click="flow.scan()">{{ state.scan.running ? t.security_dashboard_scanning : t.security_dashboard_scan_button }}</UButton>
            </div>
            <div v-if="state.scan.running" id="progress" class="w-full flex items-center gap-3">
              <UProgress v-model="state.scan.percent" class="flex-1" :aria-label="t.security_dashboard_scanning" />
              <span class="text-sm text-muted w-12 text-end">{{ state.scan.percent }} %</span>
            </div>
          </div>

          <div v-if="state.problem" class="px-8 py-14 text-center">
            <p id="problem" class="text-error mb-3">{{ state.problem }}</p>
            <UButton size="lg" color="neutral" variant="outline" @click="flow.start()">{{ t.vault_try_again }}</UButton>
          </div>
          <p v-else-if="!state.loaded" class="py-14 text-center text-muted">{{ t.loading }}</p>
          <template v-else>
            <ScorePanel :texts="t" :state="state" :flow="flow" :names="names" :tones="tones" />

            <div v-for="group in groups" :key="group.id">
              <h2 v-if="group.title" class="mb-2 text-sm text-muted">{{ group.title }}</h2>
              <div class="grid gap-3 grid-cols-2 lg:grid-cols-4">
                <button
                  v-for="flag in group.flags" :key="flag" type="button" :data-flag="flag" :aria-pressed="state.filters.flag === flag" :disabled="!state.counts[flag] && state.filters.flag !== flag" :title="t.security_dashboard_filter"
                  class="rounded-xl border bg-default p-4 text-start flex items-start gap-3 min-h-11 enabled:cursor-pointer enabled:hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary"
                  :class="state.filters.flag === flag ? 'border-primary ring-1 ring-primary' : 'border-default'" @click="flow.toggleFlag(flag)"
                >
                  <span class="flex-1 min-w-0">
                    <span class="block text-2xl font-bold" :class="state.counts[flag] ? 'text-highlighted' : 'text-muted'">{{ state.counts[flag] }}</span>
                    <span class="block text-sm text-toned">{{ names[flag] }}</span>
                  </span>
                  <UIcon :name="icons[flag]" class="size-5 shrink-0" :class="state.counts[flag] ? colours[tones[flag]] : 'text-dimmed'" />
                </button>
              </div>
            </div>

            <section ref="list" class="scroll-mt-4">
              <div class="flex flex-wrap items-baseline gap-x-3 mb-3">
                <h2 class="text-lg font-semibold text-highlighted">{{ t.security_dashboard_flagged_items }}</h2>
                <p id="count" class="text-sm text-muted" aria-live="polite">{{ state.total ? t.security_dashboard_showing.replace('#shown#', state.rows.length).replace('#total#', state.total) : '' }}</p>
              </div>
              <div class="flex flex-wrap gap-2 mb-3">
                <UInput id="search" :model-value="state.term" size="lg" class="w-full sm:flex-1 sm:min-w-60" icon="i-lucide-search" autocomplete="off" maxlength="100" :placeholder="t.security_dashboard_search_placeholder" :aria-label="t.security_dashboard_search_placeholder" :ui="{ base: 'min-h-11 text-base' }" @update:model-value="flow.type" @keydown.enter="flow.applyTerm()" />
                <USelectMenu id="folder" :model-value="state.filters.folder" value-key="id" label-key="path" size="lg" class="min-h-11 w-full sm:w-64" :items="folders" :search-input="{ placeholder: t.vault_search_folder }" :aria-label="t.security_dashboard_location" @update:model-value="folder => flow.setFilters({ folder })" />
                <USelect id="sort" :model-value="state.filters.sort" value-key="value" size="lg" class="min-h-11 w-full sm:w-64" :items="sorts" :aria-label="t.security_dashboard_sort" :title="t.security_dashboard_sort" @update:model-value="sort => flow.setFilters({ sort })" />
              </div>
              <div v-if="flow.isFiltered()" class="flex flex-wrap items-center gap-2 mb-3">
                <UBadge v-if="state.filters.flag" id="active-flag" size="lg" variant="soft" :color="tones[state.filters.flag]">{{ names[state.filters.flag] }}</UBadge>
                <UButton id="clear" size="lg" class="min-h-11" color="neutral" variant="ghost" icon="i-lucide-x" @click="flow.clearFilters()">{{ t.security_dashboard_clear_filter }}</UButton>
              </div>

              <ul v-if="state.rows.length" id="rows" :aria-busy="state.loading" class="rounded-xl border border-default bg-default divide-y divide-default overflow-hidden" :class="state.loading && 'opacity-50'">
                <li v-for="row in state.rows" :key="row.id" :data-item="row.id" class="flex items-center gap-2 ps-4 pe-2 py-2">
                  <div class="flex-1 min-w-0 grid gap-x-4 gap-y-1 md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1.2fr)] md:items-center">
                    <div class="min-w-0">
                      <a :href="itemAddress(row.id, row.folder)" class="inline-flex items-center max-w-full min-h-8 font-medium text-highlighted hover:underline"><span class="truncate" :title="row.label">{{ row.label }}</span></a>
                      <p class="text-sm text-muted truncate" :title="row.path">{{ row.path }}</p>
                    </div>
                    <p class="text-sm text-muted"><span class="block max-md:inline">{{ t.security_dashboard_last_change }}</span>{{ ' ' }}<span class="text-toned" :title="row.changed ? moment(row.changed) : ''">{{ row.changed ? `${day(row.changed)} (${age(row.changed)})` : t.security_dashboard_last_change_unknown }}</span></p>
                    <ul class="flex flex-wrap gap-1.5" :aria-label="t.security_dashboard_issues"><li v-for="flag in row.flags" :key="flag"><UBadge variant="soft" size="lg" :color="tones[flag]">{{ names[flag] }}</UBadge></li></ul>
                  </div>
                  <UButton v-if="row.canFix" data-fix :to="itemAddress(row.id, row.folder, true)" class="size-11 justify-center" icon="i-lucide-pencil" color="neutral" variant="ghost" :aria-label="`${t.vault_edit} : ${row.label}`" :title="t.vault_edit" />
                </li>
              </ul>
              <div v-else id="empty" class="rounded-xl border border-default bg-default px-4 py-12 text-center">
                <UIcon :name="flow.isFiltered() ? 'i-lucide-search-x' : 'i-lucide-shield-check'" class="size-12 mx-auto" :class="flow.isFiltered() ? 'text-dimmed' : 'text-success'" />
                <p class="mt-3 text-muted">{{ flow.isFiltered() ? t.security_dashboard_no_match : t.security_dashboard_no_issues }}</p>
              </div>
              <div v-if="state.rows.length < state.total" class="mt-4 text-center">
                <UButton id="more" size="lg" class="min-h-11" color="neutral" variant="outline" icon="i-lucide-chevron-down" :loading="state.loadingMore" @click="flow.loadMore()">{{ t.security_dashboard_load_more }} ({{ state.total - state.rows.length }})</UButton>
              </div>
            </section>
          </template>
        </div>
      </main>
    </div>
  </UApp>
</template>
