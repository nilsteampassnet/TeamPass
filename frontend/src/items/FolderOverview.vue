<script setup>
// What there is to know about a folder, while no item is opened
import { computed } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import { scoreColor } from '../frame/panorama.js'
import ItemIcon from './ItemIcon.vue'
import { colorOf, tint } from './folders.js'
import { relativeTime } from './panels.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.config.texts
const SHOWN_FAVORITES = 5

const overview = computed(() => props.state.overview)
const health = computed(() => overview.value.health)
const problems = computed(() => [
  [t.vault_overview_breached, health.value.breached],
  [t.vault_overview_weak, health.value.weak],
  [t.vault_overview_reused, health.value.reused]
].filter(([, count]) => count > 0).map(([text, count]) => text.replace('#count#', count)))
const toRenew = computed(() => overview.value.renewal.expired + overview.value.renewal.soon)
const favorites = computed(() => props.config.settings.favorites
  ? props.state.rows.filter(row => row.favorite && !row.denied).slice(0, SHOWN_FAVORITES)
  : [])

const DID = {
  created: [t.vault_did_created, t.vault_you_created],
  modified: [t.vault_did_modified, t.vault_you_modified],
  password: [t.vault_did_password, t.vault_you_password],
  moved: [t.vault_did_moved, t.vault_you_moved],
  copied: [t.vault_did_copied, t.vault_you_copied],
  restored: [t.vault_did_restored, t.vault_you_restored]
}
const activity = computed(() => overview.value.activity.map(line => {
  const [other, own] = DID[line.kind] ?? DID.modified
  // The names are put in after the split: they may hold anything
  const [before, after = ''] = (line.user === props.config.user.id ? own : other).split('#item#')
  return {
    ...line,
    before: before.replace('#name#', () => line.name),
    after,
    initials: line.name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase(),
    when: relativeTime(line.date, Date.now() / 1000, document.documentElement.lang || undefined)
  }
}))
</script>

<template>
  <div id="overview" class="@container p-4 sm:p-6 space-y-4">
    <h2 class="text-xl font-bold text-highlighted">{{ t.vault_overview }}</h2>

    <div class="grid gap-4 @lg:grid-cols-2">
      <div v-if="health" id="overview-health" class="tp-rise card flex items-center gap-4">
        <span class="relative grid place-items-center size-16 shrink-0">
          <svg viewBox="0 0 36 36" class="absolute inset-0 size-full -rotate-90" aria-hidden="true">
            <circle cx="18" cy="18" r="15" fill="none" class="stroke-(--ui-bg-accented)" stroke-width="4" />
            <circle v-if="health.score > 0" cx="18" cy="18" r="15" fill="none" :stroke="scoreColor(health.score)" stroke-width="4" stroke-linecap="round" pathLength="100" :stroke-dasharray="`${health.score} 100`" />
          </svg>
          <span class="relative font-bold text-highlighted">{{ health.score }}</span>
        </span>
        <div class="min-w-0">
          <h3 class="font-semibold text-highlighted">{{ t.vault_overview_health }}</h3>
          <p v-for="problem in problems" :key="problem" class="text-sm text-muted">{{ problem }}</p>
          <p v-if="!problems.length && !overview.renewal.expired" class="text-sm text-muted">{{ t.vault_overview_sound }}</p>
        </div>
      </div>
      <div v-if="toRenew" id="overview-renew" class="tp-rise card flex items-center gap-4">
        <span class="text-4xl font-bold" :class="overview.renewal.expired ? 'text-error' : 'text-warning'">{{ toRenew }}</span>
        <div class="min-w-0">
          <h3 class="font-semibold text-highlighted">{{ t.vault_overview_renew }}</h3>
          <p v-if="overview.renewal.expired" class="text-sm text-muted">{{ t.vault_overview_expired.replace('#count#', overview.renewal.expired) }}</p>
          <p v-if="overview.renewal.soon" class="text-sm text-muted">{{ t.vault_overview_soon.replace('#count#', overview.renewal.soon) }}</p>
        </div>
      </div>
    </div>

    <div v-if="favorites.length" id="overview-favorites" class="tp-rise card">
      <h3 class="font-semibold text-highlighted">{{ t.vault_favorites }}</h3>
      <ul class="mt-2">
        <li v-for="row in favorites" :key="row.id" class="flex items-center gap-1 -mx-2 rounded-lg hover:bg-elevated/60">
          <button type="button" class="flex-1 min-w-0 flex items-center gap-3 p-2 text-start rounded-lg focus-visible:outline-2 focus-visible:outline-primary" @click="flow.openItem(row.id, row.folder)">
            <span class="grid place-items-center size-10 rounded-lg shrink-0 bg-(--tint)/15 text-(--tint) dark:text-(--tint-dark)" :style="tint(colorOf(row.id)).style"><ItemIcon :icon="row.icon" fallback="i-lucide-key-round" /></span>
            <span class="truncate text-highlighted">{{ row.label }}</span>
          </button>
          <CopyButton :copy="() => flow.copyPassword(row.id)" :label="t.vault_copy.replace('#what#', t.index_password)" />
        </li>
      </ul>
    </div>

    <div v-if="activity.length" id="overview-activity" class="tp-rise card">
      <h3 class="font-semibold text-highlighted">{{ t.vault_overview_activity }}</h3>
      <ul class="mt-2">
        <li v-for="(line, index) in activity" :key="index" class="flex items-center gap-3 min-h-11 py-1.5">
          <span class="grid place-items-center size-9 rounded-full shrink-0 text-sm font-semibold bg-(--tint)/15 tp-tint-ink" :style="tint(colorOf(line.user)).style" aria-hidden="true">{{ line.initials }}</span>
          <p class="flex-1 min-w-0 @lg:flex @lg:items-baseline @lg:gap-3">
            <span class="block flex-1 min-w-0 break-words">{{ line.before }}<button type="button" class="font-semibold text-highlighted text-start hover:text-primary hover:underline rounded-sm focus-visible:outline-2 focus-visible:outline-primary" @click="flow.openItem(line.item, overview.folder)">{{ line.label }}</button>{{ line.after }}</span>
            <span class="block shrink-0 text-sm text-muted">{{ line.when }}</span>
          </p>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
@reference "./main.css";

.card {
  @apply rounded-xl border border-default bg-default p-4;
}
</style>
