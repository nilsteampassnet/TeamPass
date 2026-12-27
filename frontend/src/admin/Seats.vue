<script setup>
// Seats of the extension: how many are taken, who was refused, until when. Read from the licence server by TeamPass,
// which keeps the answer: the page does not wait for it.
import { computed, onMounted, ref } from 'vue'
import Box from './Box.vue'
import { fill } from './flow.js'
import { seatsOf } from './seats.js'
import { shareOf } from './usage.js'

const props = defineProps({
  texts: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.texts
const language = document.documentElement.lang || undefined
const dateOf = day => new Date(day + 'T12:00').toLocaleDateString(language, { dateStyle: 'medium' })
const seats = ref(null)
const failed = ref(false)
// Without a licence key there is nothing to tell
onMounted(async () => {
  seats.value = await props.flow.read('get_extension_licence_info', null, 'sources/admin.queries.php', {}, error => { failed.value = error.message !== 'no_licence_key' })
})
const isKnown = computed(() => seats.value?.max_users > 0)
const drawn = computed(() => seatsOf(seats.value.history.points))
const today = computed(() => seats.value.history.points.at(-1))
const figures = computed(() => [
  { id: 'taken', name: t.extension_seats_history_legend_seats, value: `${seats.value.consumed} / ${seats.value.max_users}`, more: fill(t.extension_seats_kpi_quota_share, { percent: shareOf(seats.value.consumed, seats.value.max_users) }) },
  { id: 'refused', name: t.extension_seats_kpi_refused, value: seats.value.refused, more: seats.value.refused ? t.extension_seats_refused_tip : '', isBad: seats.value.refused > 0 },
  { id: 'active', name: t.extension_seats_kpi_active_today, value: today.value?.active_users ?? '–', more: '' },
  { id: 'until', name: t.valid_until, value: seats.value.expiration_display || '–', more: seats.value.trial ? t.pilot_seats_trial : '', isBad: seats.value.trial_expiring_soon }
])
const spot = ref(-1)
const told = computed(() => {
  const bar = drawn.value.bars[spot.value]
  return !bar ? t.extension_seats_history_legend_seats : dateOf(bar.date) + ' : ' + (bar.used ?? t.extension_seats_history_no_snapshot)
})
</script>

<template>
  <Box v-if="failed || seats" id="seats" :title="t.pilot_seats">
    <p v-if="failed" class="text-muted">{{ t.pilot_seats_failed }}</p>
    <template v-else>
      <p v-if="!seats.server_online" id="seats-offline" class="mb-3 flex gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 shrink-0 text-warning" />{{ isKnown ? t.pilot_seats_old : t.pilot_seats_failed }}</p>
      <p v-else-if="!isKnown" class="text-muted">{{ t.pilot_seats_none }}</p>
      <template v-if="isKnown">
        <dl id="seats-figures" class="grid grid-cols-2 @4xl:grid-cols-4 gap-x-6 gap-y-4">
          <div v-for="figure in figures" :key="figure.id" class="min-w-0"><dt class="text-sm text-muted">{{ figure.name }}</dt><dd class="text-3xl font-bold tabular-nums" :class="figure.isBad ? 'text-error' : 'text-highlighted'">{{ figure.value }}</dd><dd v-if="figure.more" class="text-sm">{{ figure.more }}</dd></div>
        </dl>
        <template v-if="drawn.bars.length">
          <p id="seats-day" class="mt-5 text-sm">{{ told }}</p>
          <div class="relative mt-1 h-32 flex items-end border-b border-default" role="img" :aria-label="fill(t.extension_seats_history_aria, { used: seats.consumed, quota: seats.max_users })" @pointerleave="spot = -1">
            <span v-for="(bar, at) in drawn.bars" :key="bar.date" class="flex-1 h-full px-px flex items-end" :class="spot === at && 'bg-elevated'" @pointermove="spot = at" @pointerdown="spot = at"><span class="w-full rounded-t-sm bg-primary" :style="{ height: bar.height + '%', minHeight: bar.used ? '4px' : '0' }" /></span>
            <span v-if="drawn.quota !== null" class="absolute inset-x-0 border-t-2 border-dashed border-accented pointer-events-none" :style="{ bottom: drawn.quota + '%' }"><span class="absolute end-0 bottom-0.5 text-xs text-muted">{{ t.extension_seats_history_legend_quota }}</span></span>
          </div>
          <div class="mt-1 flex justify-between text-xs text-muted" aria-hidden="true"><span>{{ dateOf(drawn.bars[0].date) }}</span><span>{{ dateOf(drawn.bars.at(-1).date) }}</span></div>
          <p class="mt-3 text-sm text-muted">{{ t.extension_seats_history_help }}</p>
        </template>
        <p v-else class="mt-4 text-sm text-muted">{{ t.extension_seats_history_unavailable }}</p>
      </template>
    </template>
  </Box>
</template>
