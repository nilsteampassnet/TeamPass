<script setup>
// The period is chosen here, and seen: shortcuts, two dates, or the bars themselves, one or as far as the finger goes.
import { computed, ref, watch } from 'vue'
import { FOLDS, NONE, PERIODS, barsOf, between, grainOf, isChosen, lengthOf, periodOf, shortOf, slide, stretch, tell } from './timeline.js'

const props = defineProps({
  texts: { type: Object, required: true },
  title: { type: String, required: true },
  // Day of the server, and first day that holds something
  today: { type: String, required: true },
  oldest: { type: String, required: true },
  // Of each bar: {n, bad}. Null when nothing is drawn
  counts: { type: Array, default: null },
  // number => what is counted, in words
  say: { type: Function, default: String },
  busy: Boolean
})
/** {id, from, to}: days drawn */
const period = defineModel('period', { type: Object, required: true })
/** {from, to}: bars chosen among them, '' for all */
const span = defineModel('span', { type: Object, default: () => ({ from: '', to: '' }) })
const t = props.texts
const language = document.documentElement.lang || undefined

const bars = computed(() => barsOf(period.value).map((bar, index) => ({ ...bar, n: 0, bad: 0, ...props.counts?.[index] })))
const grain = computed(() => grainOf(period.value))
const top = computed(() => Math.max(1, ...bars.value.map(({ n }) => n)))
const every = computed(() => Math.ceil(bars.value.length / 8))
const read = value => tell(t, value, language)
const sum = list => list.reduce((all, { n }) => all + n, 0)

const set = value => { span.value = NONE; period.value = value }
const names = { 1: t.pilot_logs_today, all: t.pilot_everything }
const shortcuts = PERIODS.map(id => ({ id, name: names[id] ?? (id === '365' ? t.pilot_time_year : t.pilot_time_days.replace('#n#', id)) }))
const isLast = computed(() => period.value.to >= props.today)
const isFirst = computed(() => period.value.from <= props.oldest)

const writing = ref(false)
const dates = ref({ from: '', to: '' })
watch(writing, on => { if (on) dates.value = { from: period.value.from, to: period.value.to } })
const written = computed(() => between(dates.value.from, dates.value.to))
const write = () => { if (written.value) { set(written.value); writing.value = false } }

// ---- the finger, or the arrows
const strip = ref(null)
const spot = ref(-1)
const hold = ref(null)
const drawn = computed(() => hold.value ? stretch(bars.value, hold.value.from, hold.value.to) : span.value)
const rankAt = event => {
  const box = strip.value.getBoundingClientRect()
  return Math.max(0, Math.min(bars.value.length - 1, Math.floor((event.clientX - box.left) / box.width * bars.value.length)))
}
const choose = (one, other) => {
  const next = stretch(bars.value, one, other)
  // The same bar twice frees them all
  span.value = one === other && next.from === span.value.from && next.to === span.value.to ? NONE : next
}
const anchor = ref(0)
const down = event => {
  if (event.button !== 0) return
  const rank = rankAt(event)
  if (event.shiftKey && span.value.from) { choose(anchor.value, rank); return }
  anchor.value = rank
  hold.value = { from: rank, to: rank }
  strip.value.setPointerCapture(event.pointerId)
}
const move = event => {
  spot.value = rankAt(event)
  if (hold.value) hold.value = { ...hold.value, to: spot.value }
}
const up = () => {
  if (!hold.value) return
  const { from, to } = hold.value
  hold.value = null
  choose(from, to)
}
const onKey = event => {
  const last = bars.value.length - 1
  const at = spot.value < 0 ? last : spot.value
  const to = { ArrowLeft: at - 1, ArrowRight: at + 1, Home: 0, End: last }[event.key]
  if (to !== undefined) {
    event.preventDefault()
    spot.value = Math.max(0, Math.min(last, to))
    if (event.shiftKey) span.value = stretch(bars.value, anchor.value, spot.value)
    else anchor.value = spot.value
  } else if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    anchor.value = at
    choose(at, at)
  } else if (event.key === 'Escape' && span.value.from) {
    span.value = NONE
  }
}
watch(period, () => { spot.value = -1; hold.value = null })
// In a bar that stays above its list, the strip shrinks as the list scrolls
const less = (size, part) => `calc(${size}px - ${FOLDS[part]}px * var(--folded, 0))`
const zoom = () => set({ id: '', from: span.value.from, to: span.value.to })
const canZoom = computed(() => span.value.from !== '' && grain.value !== 'hour' && lengthOf(span.value) < lengthOf(period.value))

const pointed = computed(() => bars.value[spot.value])
// What is pointed at, else what is chosen, else everything
const told = computed(() => {
  const list = hold.value ? bars.value.filter(bar => isChosen(bar, drawn.value)) : pointed.value ? [pointed.value] : drawn.value.from ? bars.value.filter(bar => isChosen(bar, drawn.value)) : bars.value
  return { name: read(hold.value ? drawn.value : pointed.value ?? (drawn.value.from ? drawn.value : period.value)), what: props.say(sum(list)) }
})
</script>

<template>
  <section class="rounded-2xl border border-default bg-default px-5" :style="{ paddingBlock: less(20, 'edge') }" :aria-label="title">
    <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
      <div class="flex-1 basis-60 min-w-0">
        <p id="strip-what" class="text-2xl font-bold text-highlighted tabular-nums" aria-live="polite">{{ counts ? told.what : title }}</p>
        <p id="strip-when" class="text-muted">{{ told.name }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-1" role="group" :aria-label="t.pilot_period">
        <button v-for="entry in shortcuts" :id="'period-' + entry.id" :key="entry.id" type="button" class="min-h-11 px-3 rounded-lg font-medium cursor-pointer whitespace-nowrap" :class="period.id === entry.id ? 'bg-primary text-inverted' : 'text-highlighted hover:bg-elevated'" :aria-pressed="period.id === entry.id" @click="set(periodOf(entry.id, today, oldest))">{{ entry.name }}</button>
        <UPopover v-model:open="writing" :content="{ align: 'end' }">
          <button id="period-dates" type="button" class="min-h-11 px-3 rounded-lg font-medium cursor-pointer flex items-center gap-2 whitespace-nowrap" :class="period.id === '' ? 'bg-primary text-inverted' : 'text-highlighted hover:bg-elevated'"><UIcon name="i-lucide-calendar-range" class="size-5" />{{ t.pilot_time_dates }}</button>
          <template #content>
            <form class="p-4 space-y-3" @submit.prevent="write">
              <div class="flex flex-wrap gap-3">
                <UFormField :label="t.pilot_from"><UInput id="period-from" v-model="dates.from" type="date" :max="today" size="xl" /></UFormField>
                <UFormField :label="t.pilot_to"><UInput id="period-to" v-model="dates.to" type="date" :max="today" size="xl" /></UFormField>
              </div>
              <UButton id="period-go" type="submit" size="xl" icon="i-lucide-check" :disabled="!written">{{ t.pilot_time_show }}</UButton>
            </form>
          </template>
        </UPopover>
      </div>
    </div>
    <div v-if="counts" class="flex items-end gap-1" :style="{ marginTop: less(16, 'gap') }">
      <UButton id="period-before" size="lg" color="neutral" variant="ghost" icon="i-lucide-chevron-left" :style="{ marginBottom: less(24, 'days') }" :disabled="isFirst" :aria-label="t.pilot_time_before" :title="t.pilot_time_before" @click="set(slide(period, -1, today))" />
      <div class="flex-1 min-w-0">
        <div
          id="strip" ref="strip" tabindex="0" role="slider" :aria-label="t.pilot_time_strip" aria-valuemin="1" :aria-valuemax="bars.length" :aria-valuenow="(spot < 0 ? bars.length - 1 : spot) + 1" :aria-valuetext="`${told.name} : ${told.what}`"
          class="flex items-end rounded-lg cursor-crosshair select-none touch-pan-y" :class="busy && 'opacity-60'" :style="{ height: less(144, 'bars') }" @pointerdown="down" @pointermove="move" @pointerup="up" @pointercancel="hold = null" @pointerleave="spot = -1" @keydown="onKey"
        >
          <span v-for="(bar, index) in bars" :key="bar.from" class="flex-1 min-w-0 h-full flex flex-col justify-end px-px" :class="[drawn.from && isChosen(bar, drawn) ? 'bg-(--tint)' : spot === index && 'bg-elevated']">
            <span class="w-full rounded-t-sm overflow-hidden flex flex-col" :class="!drawn.from || isChosen(bar, drawn) ? 'bg-primary' : 'bg-accented'" :style="{ height: bar.n / top * 92 + '%', minHeight: bar.n ? '4px' : '1px' }"><span v-if="bar.bad" class="w-full bg-error shrink-0" :style="{ height: bar.bad / bar.n * 100 + '%', minHeight: '3px' }" /></span>
          </span>
        </div>
        <div class="flex overflow-hidden border-t border-default" :style="{ height: less(24, 'days') }" aria-hidden="true"><span v-for="(bar, index) in bars" :key="bar.from" class="flex-1 min-w-0 pt-1 text-xs text-muted whitespace-nowrap"><span v-if="index % every === 0" :class="index % (every * 2) && 'max-sm:hidden'">{{ shortOf(bar, grain, language) }}</span></span></div>
      </div>
      <UButton id="period-after" size="lg" color="neutral" variant="ghost" icon="i-lucide-chevron-right" :style="{ marginBottom: less(24, 'days') }" :disabled="isLast" :aria-label="t.pilot_time_after" :title="t.pilot_time_after" @click="set(slide(period, 1, today))" />
    </div>
    <div v-if="counts && span.from" class="mt-2 min-h-11 flex flex-wrap items-center gap-2">
      <UButton id="all-days" size="lg" color="primary" variant="soft" trailing-icon="i-lucide-x" @click="span = NONE">{{ read(span) }}</UButton>
      <UButton v-if="canZoom" id="zoom-days" size="lg" color="neutral" variant="ghost" icon="i-lucide-zoom-in" @click="zoom">{{ t.pilot_time_zoom }}</UButton>
    </div>
    <p v-else-if="counts" class="flex items-end overflow-hidden text-sm text-muted" :style="{ height: less(52, 'help') }"><span class="min-h-11 flex items-center">{{ t.pilot_logs_days_help }}</span></p>
  </section>
</template>
