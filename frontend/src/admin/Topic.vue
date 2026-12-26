<script setup>
// A subject: its 4 indicators, what waits about it, and the pages where its details are set.
import { computed } from 'vue'
import Decision from './Decision.vue'
import Living from './Living.vue'
import Tile from './Tile.vue'
import { fill } from './flow.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true }
})
const { state } = props
const t = props.config.texts

const gauges = computed(() => state.page.gauges.filter(({ topic }) => topic === state.view))
const pages = computed(() => state.page.topics.find(({ id }) => id === state.view).pages)
const reached = computed(() => fill(t.pilot_goals_reached, { n: gauges.value.filter(entry => entry.state === 'good').length, all: gauges.value.length }))
</script>

<template>
  <div class="grid gap-6">
    <div id="gauges" class="grid grid-cols-1 @lg:grid-cols-2 @5xl:grid-cols-4 gap-3 @max-lg:order-2">
      <Tile v-for="entry in gauges" :key="entry.id" :texts="t" :gauge="entry" @open="id => { state.gauge = id }" />
    </div>
    <div class="contents @lg:grid @4xl:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] gap-6 items-start">
      <Decision :config="config" :state="state" :flow="flow" :settle="settle" :list="flow.waiting(state.view)" class="@max-lg:order-1" />
      <section class="rounded-2xl border border-default bg-default p-5 @max-lg:order-3">
        <h2 class="font-semibold text-highlighted">{{ t.pilot_details_title }}</h2>
        <ul id="topic-pages" class="mt-2 grid grid-cols-2 gap-1">
          <li v-for="entry in pages" :key="entry.page"><a :href="pageAddress(entry.page)" class="flex items-center gap-2 min-h-11 -mx-2 px-2 rounded-lg text-highlighted hover:bg-elevated"><UIcon name="i-lucide-arrow-up-right" class="size-5 text-primary shrink-0" />{{ entry.label }}</a></li>
        </ul>
        <p class="mt-3 pt-3 border-t border-default text-sm text-muted">{{ reached }}</p>
      </section>
    </div>
    <div v-if="state.view === 'server'" class="mt-2 @max-lg:order-4"><Living :config="config" :state="state" :flow="flow" :settle="settle" /></div>
  </div>
</template>
