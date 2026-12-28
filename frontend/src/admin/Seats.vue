<script setup>
// Seats of the extension, day by day, and who was refused. What TeamPass kept of the last answer of the licence server.
import { computed, onMounted, ref } from 'vue'
import { fill } from './flow.js'
import { seatsOf } from './seats.js'
import { count } from './pages.js'

const props = defineProps({
  texts: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const t = props.texts
const language = document.documentElement.lang || undefined
const dateOf = day => new Date(day + 'T12:00').toLocaleDateString(language, { dateStyle: 'medium' })
const seats = ref(null)
onMounted(async () => { seats.value = await props.flow.read('get_extension_licence_info', null, 'sources/admin.queries.php') })
const drawn = computed(() => seatsOf(seats.value.history.points))
const spot = ref(-1)
const told = computed(() => {
  const bar = drawn.value.bars[spot.value]
  return !bar ? t.extension_seats_history_legend_seats : dateOf(bar.date) + ' : ' + (bar.used ?? t.extension_seats_history_no_snapshot)
})
</script>

<template>
  <div v-if="seats" id="seats" class="rounded-xl bg-default p-4">
    <p id="seats-refused" :class="seats.refused && 'font-medium'">{{ seats.refused ? count(t, 'pilot_seats_refused', seats.refused) : t.pilot_seats_no_refused }}</p>
    <p v-if="seats.refused" class="text-sm">{{ t.extension_seats_refused_tip }}</p>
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
  </div>
</template>
