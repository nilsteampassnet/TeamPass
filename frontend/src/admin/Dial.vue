<script setup>
// The 16 indicators at a glance: a petal each, a quarter for each subject. A full petal is a goal reached.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { STATES, TOPICS, fill, figureOf, nameOf, petals } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts

const leaves = computed(() => petals(state.page.gauges))
const reached = computed(() => state.page.gauges.filter(entry => entry.state === 'good').length)
const waits = id => {
  const count = flow.waiting(id).length
  return fill(count === 0 ? t.pilot_dial_none : count === 1 ? t.pilot_dial_wait_one : t.pilot_dial_wait_many, { n: count })
}
const CORNERS = ['top-0 end-0 text-end', 'bottom-0 end-0 text-end', 'bottom-0 start-0 text-start', 'top-0 start-0 text-start']

// The names of the petals need room
const board = ref(null)
const named = ref(false)
const watcher = new ResizeObserver(([entry]) => { named.value = entry.contentRect.width >= 520 })
onMounted(() => watcher.observe(board.value))
onBeforeUnmount(() => watcher.disconnect())
const place = ([x, y]) => Math.abs(x) < 80 ? { x: x > 0 ? x - 19 : x + 19, y: y < 0 ? y - 27 : y + 39, 'text-anchor': x > 0 ? 'start' : 'end' } : { x: x > 0 ? x + 26 : x - 26, y: y + 5, 'text-anchor': x > 0 ? 'start' : 'end' }
const tell = entry => [entry.name, [figureOf(entry.value), entry.of !== null ? fill(t.pilot_out_of, { n: figureOf(entry.of) }) : entry.unit].join(' '), t['pilot_state_' + entry.state]].join(', ')
</script>

<template>
  <section id="dial" :aria-label="t.pilot_dial" class="rounded-2xl border border-default bg-default p-4">
    <div ref="board" class="relative mx-auto max-w-[660px]" :class="named ? 'py-2' : 'py-13'">
      <svg :viewBox="named ? '-376 -290 752 580' : '-260 -260 520 520'" class="block w-full" role="group" :aria-label="t.pilot_dial">
        <g v-for="entry in leaves" :id="'petal-' + entry.id" :key="entry.id" role="button" tabindex="0" class="petal" :aria-label="tell(entry)" @click="state.gauge = entry.id" @keydown.enter.space.prevent="state.gauge = entry.id">
          <title>{{ tell(entry) }}</title>
          <path :d="entry.back" class="back" /><path :d="entry.front" :fill="STATES[entry.state].stroke" />
          <circle :cx="entry.at[0]" :cy="entry.at[1]" r="19" class="seat" :stroke="STATES[entry.state].stroke" />
          <foreignObject :x="entry.at[0] - 11" :y="entry.at[1] - 11" width="22" height="22"><UIcon :name="entry.icon" class="block size-[22px]" :style="{ color: STATES[entry.state].stroke }" /></foreignObject>
          <text v-if="named" v-bind="place(entry.at)" class="name">{{ entry.short }}</text>
        </g>
        <circle r="66" fill="var(--tp-bar)" />
        <text id="dial-reached" y="0" text-anchor="middle" fill="#fff" font-size="38" font-weight="700">{{ reached }}/{{ leaves.length }}</text>
        <text y="25" text-anchor="middle" fill="#fff" font-size="19">{{ t.pilot_dial_reached }}</text>
      </svg>
      <button v-for="(entry, index) in TOPICS" :id="'quarter-' + entry.id" :key="entry.id" type="button" class="absolute cursor-pointer rounded-xl px-2.5 py-1 min-h-11 hover:bg-elevated" :class="CORNERS[index]" @click="flow.go(entry.id)">
        <span class="block font-bold text-highlighted leading-tight" :class="named && 'text-lg'">{{ nameOf(t, entry.id) }}</span><span class="block text-sm">{{ waits(entry.id) }}</span>
      </button>
    </div>
    <p class="mt-2 text-center text-sm text-muted">{{ t.pilot_dial_help }}</p>
  </section>
</template>
