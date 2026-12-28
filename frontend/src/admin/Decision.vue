<script setup>
// What waits, one at a time: settled on the spot, tried first, or put off.
import { computed, ref } from 'vue'
import Evidence from './Evidence.vue'
import { fill, nameOf } from './flow.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true },
  list: { type: Array, required: true },
  // Decisions of every subject: each one says its own
  mixed: Boolean,
  // Without the ones that come next
  alone: Boolean
})
const { state, flow } = props
const t = props.config.texts

const current = computed(() => props.list.find(({ id }) => id === state.open) ?? props.list[0])
const rest = computed(() => props.list.filter(({ id }) => id !== current.value?.id))
const whole = ref(false)
const listed = computed(() => whole.value ? rest.value : rest.value.slice(0, 3))
const card = ref(null)
const choose = id => {
  state.open = id
  // On a narrow page, the card may be above
  card.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
}
const KINDS = { decide: t.pilot_kind_decide, loosen: t.pilot_kind_loosen, server: t.pilot_kind_server }
const TONES = { error: 'bg-error/12', warning: 'bg-warning/12', success: 'bg-success/12', primary: 'bg-(--tint)' }
</script>

<template>
  <section ref="card" :aria-label="t.pilot_decisions" class="scroll-mt-4 min-w-0">
    <Transition name="deck" mode="out-in">
      <article v-if="current" :id="'decision-' + current.id" :key="current.id" class="rounded-2xl border border-default bg-default overflow-hidden" :class="!alone && 'shadow-lg'">
        <header class="p-5 sm:p-6" :class="TONES[current.tone]">
          <p class="flex items-center gap-2 text-sm font-medium"><UIcon :name="current.icon" class="size-5" />{{ mixed ? nameOf(t, current.topic) : KINDS[current.kind] }}</p>
          <h2 class="mt-2 text-xl font-bold text-highlighted leading-snug">{{ current.title }}</h2>
        </header>
        <div class="p-5 sm:p-6 space-y-5">
          <p class="text-highlighted">{{ current.why }}</p>
          <Evidence v-if="current.chart" :chart="current.chart" />
          <ul v-if="current.list" class="space-y-1.5"><li v-for="line in current.list" :key="line" class="flex gap-2"><UIcon name="i-lucide-dot" class="size-6 shrink-0 text-primary" />{{ line }}</li></ul>
          <div class="flex flex-wrap items-center gap-2 rounded-xl bg-muted p-3">
            <template v-if="current.from && current.to">
              <UBadge color="neutral" variant="outline" size="lg" class="whitespace-normal">{{ current.from }}</UBadge>
              <UIcon name="i-lucide-arrow-right" class="size-5 text-muted" />
              <UBadge size="lg" variant="solid" class="whitespace-normal">{{ current.to }}</UBadge>
            </template>
            <span class="basis-full">{{ current.effect }}<template v-if="current.final">{{ ' ' + t.pilot_final }}</template></span>
          </div>
          <div class="flex flex-wrap gap-2">
            <UButton v-if="current.page" id="open-page" size="xl" icon="i-lucide-arrow-up-right" :to="current.page === 'admin' ? pageAddress('admin', { ui: 'classic-once' }) + '#admin-notices-column' : pageAddress(current.page)">{{ current.action }}</UButton>
            <UButton v-else-if="current.bench" id="open-bench" size="xl" icon="i-lucide-sliders-vertical" @click="flow.prepare(current.bench, state.page.bench.watch.at)">{{ current.action }}</UButton>
            <UButton v-else id="accept" size="xl" icon="i-lucide-check" :loading="state.busy === 'pilot_settle'" @click="settle(current)">{{ current.action }}</UButton>
            <UButton v-if="current.fader" id="try-first" size="xl" color="neutral" variant="outline" icon="i-lucide-sliders-vertical" @click="flow.prepare({ [current.fader]: current.step })">{{ t.pilot_try_first }}</UButton>
            <UButton id="postpone" size="xl" color="neutral" variant="ghost" :title="t.pilot_later_help" :loading="state.busy === 'pilot_later'" @click="flow.later(current)">{{ t.pilot_later }}</UButton>
          </div>
          <p class="text-sm text-muted">{{ fill(t.pilot_deduced, { source: current.source }) }}</p>
        </div>
      </article>
      <article v-else class="rounded-2xl bg-(--tint) p-8 sm:p-12 text-center">
        <UIcon name="i-lucide-coffee" class="block mx-auto size-12 text-primary" />
        <h2 class="mt-3 text-xl font-bold text-highlighted">{{ mixed ? t.pilot_all_done : t.pilot_nothing_here }}</h2>
        <p v-if="mixed" class="mt-2">{{ t.pilot_all_done_help }}</p>
      </article>
    </Transition>

    <ul v-if="rest.length && !alone" id="next" class="mt-4 divide-y divide-default rounded-2xl border border-default bg-default overflow-hidden">
      <li v-for="entry in listed" :key="entry.id">
        <button :id="'next-' + entry.id" type="button" class="w-full min-h-13 flex items-center gap-3 px-5 py-2.5 text-start cursor-pointer hover:bg-elevated" @click="choose(entry.id)">
          <UIcon :name="entry.icon" class="size-5 shrink-0 text-primary" /><span class="flex-1">{{ entry.title }}<span v-if="mixed" class="block text-sm text-muted">{{ nameOf(t, entry.topic) }}</span></span><UIcon name="i-lucide-chevron-right" class="size-5 shrink-0 text-muted" />
        </button>
      </li>
      <li v-if="rest.length > 3"><button id="see-all" type="button" class="w-full min-h-13 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" :aria-expanded="whole" @click="whole = !whole">{{ whole ? t.pilot_see_less : fill(t.pilot_see_all, { n: rest.length - 3 }) }}</button></li>
    </ul>
  </section>
</template>
