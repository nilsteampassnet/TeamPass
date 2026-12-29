<script setup>
// The last 24 hours: who came in, who was refused, what the server did.
import { computed, ref } from 'vue'
import { fill } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true }
})
const { state } = props
const t = props.config.texts

const hours = computed(() => state.page.hours)
const highest = computed(() => Math.max(1, ...hours.value.map(({ ok }) => ok)))
const worst = computed(() => Math.max(1, ...hours.value.map(({ refused }) => refused)))
const clock = hour => String(hour).padStart(2, '0') + ':00'
const tell = ({ hour, ok, refused, events }) => [
  clock(hour),
  fill(ok === 1 ? t.pilot_signed_one : t.pilot_signed_many, { n: ok }),
  refused > 0 && fill(refused === 1 ? t.pilot_refused_one : t.pilot_refused_many, { n: refused }),
  ...events.map(event => event.text)
].filter(Boolean).join(', ')
const picked = ref(23)
</script>

<template>
  <section class="rounded-2xl border border-default bg-default p-5">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
      <h2 class="text-lg font-semibold text-highlighted">{{ t.pilot_last_hours }}</h2>
      <p id="hour-told" aria-live="polite">{{ tell(hours[picked]) }}</p>
    </div>
    <div class="mt-4 flex items-end h-40 gap-px sm:gap-1">
      <button v-for="(entry, index) in hours" :key="index" type="button" class="flex-1 min-w-0 h-full flex flex-col justify-end rounded-md cursor-pointer" :class="picked === index ? 'bg-elevated' : 'hover:bg-elevated'" :aria-label="tell(entry)" :aria-pressed="picked === index" @click="picked = index" @mouseenter="picked = index">
        <UIcon v-for="event in entry.events.slice(0, 2)" :key="event.text" :name="event.icon" class="size-4 sm:size-5 mx-auto mb-1 text-primary shrink-0" />
        <span class="flex items-end justify-center gap-px h-20 px-px">
          <span v-if="entry.ok" class="flex-1 max-w-5 min-h-0.5 rounded-t-sm bg-primary" :style="{ height: entry.ok / highest * 100 + '%' }" />
          <span v-if="entry.refused" class="flex-1 max-w-5 min-h-0.5 rounded-t-sm bg-error" :style="{ height: entry.refused / Math.max(highest, worst) * 100 + '%' }" />
        </span>
        <span class="relative z-1 pt-1 text-sm text-muted border-t border-default h-7 whitespace-nowrap flex justify-center">{{ entry.hour % 4 === 0 ? clock(entry.hour) : '' }}</span>
      </button>
    </div>
    <p class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm">
      <span class="flex items-center gap-2"><span class="size-3 rounded-sm bg-primary" />{{ fill(t.pilot_legend_signed, { n: Math.max(...hours.map(({ ok }) => ok)) }) }}</span>
      <span class="flex items-center gap-2"><span class="size-3 rounded-sm bg-error" />{{ fill(t.pilot_legend_refused, { n: Math.max(...hours.map(({ refused }) => refused)) }) }}</span>
    </p>
  </section>
</template>
