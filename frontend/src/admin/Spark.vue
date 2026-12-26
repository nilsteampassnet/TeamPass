<script setup>
// The last days of an indicator, its goal as a dashed line. A day nobody recorded leaves a gap.
import { computed, ref } from 'vue'
import { STATES, curve, fill } from './flow.js'

const props = defineProps({
  texts: { type: Object, required: true },
  gauge: { type: Object, required: true },
  tall: Boolean
})
const t = props.texts
const height = computed(() => props.tall ? 150 : 40)
const width = computed(() => props.tall ? 420 : 120)
const drawn = computed(() => curve(props.gauge, width.value, height.value))
const color = computed(() => STATES[props.gauge.state].stroke)
const last = computed(() => props.gauge.past.length - 1)
const picked = ref(-1)
const at = computed(() => picked.value < 0 ? last.value : picked.value)
const move = event => {
  if (!props.tall) return
  const box = event.currentTarget.getBoundingClientRect()
  picked.value = Math.max(0, Math.min(last.value, Math.round((event.clientX - box.left) / box.width * last.value)))
}
const day = computed(() => {
  const ago = last.value - at.value
  return ago === 0 ? t.pilot_past_today : ago === 1 ? t.pilot_past_yesterday : fill(t.pilot_past_days, { n: ago })
})
const language = document.documentElement.lang || undefined
const value = computed(() => props.gauge.past[at.value]?.toLocaleString(language) ?? t.pilot_past_unknown)
</script>

<template>
  <figure v-if="drawn" :class="tall && 'select-none'">
    <figcaption v-if="tall" class="flex justify-between gap-3 text-sm"><span class="text-muted">{{ day }}</span><span id="past-value" class="font-semibold text-highlighted">{{ value }}</span></figcaption>
    <svg :viewBox="`0 0 ${width} ${height}`" class="block w-full" :class="tall ? 'mt-2 h-40' : 'h-10'" preserveAspectRatio="none" aria-hidden="true" @pointermove="move" @pointerdown="move" @pointerleave="picked = -1">
      <path :d="`M0 ${drawn.goal}H${width}`" stroke="var(--ui-text-muted)" stroke-width="1.5" stroke-dasharray="4 5" vector-effect="non-scaling-stroke" />
      <path :d="drawn.line" fill="none" :stroke="color" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
      <path v-if="tall" :d="`M${drawn.x(at)} 0V${height}`" :stroke="color" stroke-width="1.5" vector-effect="non-scaling-stroke" />
      <path v-if="gauge.past[at] !== null" :d="`M${drawn.x(at)} ${drawn.y(gauge.past[at])}h.01`" :stroke="color" :stroke-width="tall ? 12 : 8" stroke-linecap="round" vector-effect="non-scaling-stroke" />
    </svg>
  </figure>
</template>
