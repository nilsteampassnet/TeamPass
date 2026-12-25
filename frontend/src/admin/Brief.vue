<script setup>
// The dashboard is a text: each underlined word opens what it says, each decision is settled on the spot.
// These words are not <button> elements, which cannot be cut at the end of a line.
import { computed, ref } from 'vue'
import Evidence from './Evidence.vue'
import ProfilePicker from './ProfilePicker.vue'
import { fill } from './flow.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true }
})
const { config, state, flow } = props
const t = config.texts

const waiting = computed(() => flow.waiting())
const first = computed(() => waiting.value.slice(0, 3))
const current = computed(() => waiting.value.find(({ id }) => id === state.open) ?? waiting.value[0])
const rest = computed(() => waiting.value.filter(({ id }) => id !== current.value?.id))
const text = computed(() => state.page.profiles[flow.profile()].text)
const headline = computed(() => {
  const values = { n: waiting.value.length, minutes: first.value.reduce((sum, { minutes }) => sum + minutes, 0) }
  return fill(values.n === 0 ? t.pilot_wait_none : values.n === 1 ? t.pilot_wait_one : t.pilot_wait_many, values)
})
const language = document.documentElement.lang || undefined
const moment = computed(() => new Date(state.page.now * 1000).toLocaleString(language, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }))

const card = ref(null)
const choose = id => {
  state.open = id
  if (window.innerWidth < 1024) card.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
const KINDS = { decide: t.pilot_kind_decide, loosen: t.pilot_kind_loosen, server: t.pilot_kind_server }
const TONES = { error: 'bg-error/12', warning: 'bg-warning/12', success: 'bg-success/12', primary: 'bg-(--tint)' }
const whole = ref(false)
const listed = computed(() => whole.value ? rest.value : rest.value.slice(0, 3))

// ---- last 24 hours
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
  <div class="grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)] gap-6 lg:gap-x-9 items-start lg:grid-rows-[auto_1fr]">
    <section>
      <ProfilePicker :t="t" :state="state" :flow="flow" />
      <h1 class="mt-5 text-3xl sm:text-4xl font-bold text-highlighted leading-tight">{{ fill(t.pilot_hello, { name: config.user.firstName }) }}<br>{{ headline }}</h1>
      <p id="briefing" class="mt-5 text-lg sm:text-xl leading-[1.75]">
        <template v-for="(piece, index) in text" :key="index">
          <span v-if="piece.to" role="button" tabindex="0" class="word" :aria-pressed="current?.id === piece.to" @click="choose(piece.to)" @keydown.enter.space.prevent="choose(piece.to)">{{ piece.text }}</span>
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
      <p class="mt-4 text-sm text-muted"><span class="inline-block first-letter:uppercase">{{ moment }}</span>. {{ t.pilot_words_help }}</p>
      <p id="version" class="mt-1 text-sm text-muted">TeamPass {{ config.version }}<template v-if="state.release">. <a :href="state.release.url" target="_blank" rel="noopener noreferrer" class="font-medium text-primary underline underline-offset-4">{{ fill(t.pilot_release, { version: state.release.version }) }}</a></template></p>
    </section>

    <section ref="card" :aria-label="t.pilot_decisions" class="scroll-mt-4 lg:col-start-2 lg:row-start-1 lg:row-span-2">
      <Transition name="deck" mode="out-in">
        <article v-if="current" :id="'decision-' + current.id" :key="current.id" class="rounded-2xl border border-default bg-default overflow-hidden shadow-lg">
          <header class="p-5 sm:p-6" :class="TONES[current.tone]">
            <p class="flex items-center gap-2 text-sm font-medium"><UIcon :name="current.icon" class="size-5" />{{ KINDS[current.kind] }}</p>
            <h2 class="mt-2 text-xl sm:text-2xl font-bold text-highlighted leading-snug">{{ current.title }}</h2>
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
          <h2 class="mt-3 text-2xl font-bold text-highlighted">{{ t.pilot_all_done }}</h2>
          <p class="mt-2">{{ t.pilot_all_done_help }}</p>
        </article>
      </Transition>

      <ul v-if="rest.length" id="next" class="mt-4 divide-y divide-default rounded-2xl border border-default bg-default overflow-hidden">
        <li v-for="entry in listed" :key="entry.id">
          <button :id="'next-' + entry.id" type="button" class="w-full min-h-13 flex items-center gap-3 px-5 py-2.5 text-start cursor-pointer hover:bg-elevated" @click="choose(entry.id)">
            <UIcon :name="entry.icon" class="size-5 shrink-0 text-primary" /><span class="flex-1">{{ entry.title }}</span><UIcon name="i-lucide-chevron-right" class="size-5 shrink-0 text-muted" />
          </button>
        </li>
        <li v-if="rest.length > 3"><button id="see-all" type="button" class="w-full min-h-13 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" :aria-expanded="whole" @click="whole = !whole">{{ whole ? t.pilot_see_less : fill(t.pilot_see_all, { n: rest.length - 3 }) }}</button></li>
      </ul>
      <UButton v-if="state.page.later" id="recall" class="mt-2" size="lg" color="neutral" variant="ghost" icon="i-lucide-clock" @click="flow.recall()">{{ fill(state.page.later === 1 ? t.pilot_recall_one : t.pilot_recall_many, { n: state.page.later }) }}</UButton>
    </section>

    <section class="lg:col-start-1 rounded-2xl border border-default bg-default p-5">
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
  </div>
</template>
