<script setup>
// The opening page: how the day is, what waits, and the 16 indicators at a glance.
// The words of the briefing are not <button> elements, which cannot be cut at the end of a line.
import { computed, ref } from 'vue'
import Decision from './Decision.vue'
import Dial from './Dial.vue'
import Hours from './Hours.vue'
import { fill } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true }
})
const { config, state, flow } = props
const t = config.texts

const waiting = computed(() => flow.waiting())
const headline = computed(() => {
  const values = { n: waiting.value.length, minutes: waiting.value.slice(0, 3).reduce((sum, { minutes }) => sum + minutes, 0) }
  return fill(values.n === 0 ? t.pilot_wait_none : values.n === 1 ? t.pilot_wait_one : t.pilot_wait_many, values)
})
const language = document.documentElement.lang || undefined
const moment = computed(() => new Date(state.page.now * 1000).toLocaleString(language, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }))
const pile = ref(null)
const choose = id => {
  state.open = id
  pile.value?.$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
}
</script>

<template>
  <div class="grid grid-cols-[minmax(0,1fr)] @4xl:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] gap-6 items-start @4xl:grid-rows-[auto_auto_1fr]">
    <section>
      <h2 id="hello" class="text-2xl font-bold text-highlighted leading-tight">{{ fill(t.pilot_hello, { name: config.user.firstName }) }} {{ headline }}</h2>
      <p id="briefing" class="mt-3 text-lg leading-[1.75]">
        <template v-for="(piece, index) in state.page.text" :key="index">
          <span v-if="piece.to" role="button" tabindex="0" class="word" :aria-pressed="state.open === piece.to" @click="choose(piece.to)" @keydown.enter.space.prevent="choose(piece.to)">{{ piece.text }}</span>
          <UPopover v-else-if="piece.detail">
            <span role="button" tabindex="0" class="word" @keydown.enter.space.prevent="$event.currentTarget.click()">{{ piece.text }}</span>
            <template #content>
              <div class="p-4 min-w-64">
                <p class="font-semibold text-highlighted">{{ state.page.details[piece.detail].title }}</p>
                <dl class="mt-2"><div v-for="row in state.page.details[piece.detail].rows" :key="row[0]" class="flex justify-between gap-6 py-1"><dt class="text-muted">{{ row[0] }}</dt><dd class="font-semibold">{{ row[1] }}</dd></div></dl>
              </div>
            </template>
          </UPopover>
          <template v-else>{{ piece.text }}</template>
        </template>
      </p>
      <p class="mt-3 text-sm text-muted"><span class="inline-block first-letter:uppercase">{{ moment }}</span>. {{ t.pilot_words_help }}</p>
    </section>

    <div class="@4xl:col-start-2 @4xl:row-start-1 @4xl:row-span-3 min-w-0">
      <Decision ref="pile" :config="config" :state="state" :flow="flow" :settle="settle" :list="waiting" mixed />
      <UButton v-if="state.page.later" id="recall" class="mt-2" size="lg" color="neutral" variant="ghost" icon="i-lucide-clock" @click="flow.recall()">{{ fill(state.page.later === 1 ? t.pilot_recall_one : t.pilot_recall_many, { n: state.page.later }) }}</UButton>
    </div>
    <Dial :config="config" :state="state" :flow="flow" />
    <div class="min-w-0">
      <Hours :config="config" :state="state" />
      <p id="version" class="mt-4 text-sm text-muted">TeamPass {{ config.version }}<template v-if="state.release">. <a :href="state.release.url" target="_blank" rel="noopener noreferrer" class="font-medium text-primary underline underline-offset-4">{{ fill(t.pilot_release, { version: state.release.version }) }}</a></template></p>
    </div>
  </div>
</template>
