<script setup>
// A subject: its 4 indicators, what waits about it, and the pages where its details are set.
import { computed } from 'vue'
import Decision from './Decision.vue'
import Living from './Living.vue'
import Tile from './Tile.vue'
import { fill, nameOf } from './flow.js'
import { PAGES, REPLACED } from './pages.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts

const gauges = computed(() => state.page.gauges.filter(({ topic }) => topic === state.view))
// The pages redone open here, the others where they were
const own = computed(() => Object.entries(PAGES).filter(([, { topic }]) => topic === state.view).map(([id, { icon }]) => ({ id, icon })))
const pages = computed(() => state.page.topics.find(({ id }) => id === state.view).pages.filter(({ page }) => !own.value.length || REPLACED[page] === undefined))
const reached = computed(() => fill(t.pilot_goals_reached, { n: gauges.value.filter(entry => entry.state === 'good').length, all: gauges.value.length }))
</script>

<template>
  <ul v-if="!gauges.length" id="topic-pages" class="grid grid-cols-1 @xl:grid-cols-2 gap-4">
    <li v-for="{ id, icon } in own" :key="id"><button :id="'open-' + id" type="button" class="w-full h-full min-h-28 flex items-start gap-4 rounded-2xl border border-default bg-default p-5 text-start cursor-pointer hover:border-primary" @click="flow.go(id)"><UIcon :name="icon" class="size-8 text-primary shrink-0" /><span><b class="block text-lg text-highlighted">{{ nameOf(t, id) }}</b><span class="text-muted">{{ t[`pilot_topic_${id}_about`] }}</span></span></button></li>
  </ul>
  <div v-else class="grid gap-6">
    <div id="gauges" class="grid grid-cols-1 @lg:grid-cols-2 @5xl:grid-cols-4 gap-3 @max-lg:order-2">
      <Tile v-for="entry in gauges" :key="entry.id" :texts="t" :gauge="entry" @open="id => { state.gauge = id }" />
    </div>
    <div class="contents @lg:grid @4xl:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] gap-6 items-start">
      <Decision :config="config" :state="state" :flow="flow" :settle="settle" :list="flow.waiting(state.view)" class="@max-lg:order-1" />
      <section class="rounded-2xl border border-default bg-default p-5 @max-lg:order-3">
        <h2 class="font-semibold text-highlighted">{{ t.pilot_details_title }}</h2>
        <ul id="topic-pages" class="mt-2 grid grid-cols-2 gap-1">
          <li v-for="{ id, icon } in own" :key="id"><button :id="'open-' + id" type="button" class="w-full flex items-center gap-2 min-h-11 -mx-2 px-2 rounded-lg text-start font-medium text-highlighted cursor-pointer hover:bg-elevated" @click="flow.go(id)"><UIcon :name="icon" class="size-5 text-primary shrink-0" />{{ nameOf(t, id) }}</button></li>
          <li v-for="entry in pages" :key="entry.page"><a :href="pageAddress(entry.page)" class="flex items-center gap-2 min-h-11 -mx-2 px-2 rounded-lg text-highlighted hover:bg-elevated"><UIcon name="i-lucide-arrow-up-right" class="size-5 text-primary shrink-0" />{{ entry.label }}</a></li>
        </ul>
        <p class="mt-3 pt-3 border-t border-default text-sm text-muted">{{ reached }}</p>
      </section>
    </div>
    <div v-if="state.view === 'server'" class="mt-2 @max-lg:order-4"><Living :config="config" :state="state" :flow="flow" :settle="settle" /></div>
  </div>
</template>
