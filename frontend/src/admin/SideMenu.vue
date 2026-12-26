<script setup>
// The menu says how each subject is before it is opened: its worst indicator, and what waits.
import { computed, nextTick, ref, watch } from 'vue'
import { STATES, TOPICS, fill, figureOf, nameOf, worstOf } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts

const today = computed(() => {
  const first = flow.waiting().slice(0, 3)
  const values = { n: first.length, minutes: first.reduce((sum, { minutes }) => sum + minutes, 0) }
  return fill(values.n === 0 ? t.pilot_menu_none : values.n === 1 ? t.pilot_menu_first_one : t.pilot_menu_first_many, values)
})
const about = id => {
  const gauges = state.page.gauges.filter(({ topic }) => topic === id)
  const worst = worstOf(gauges)
  if (worst.state === 'good') return { state: 'good', line: t.pilot_menu_good }
  const value = worst.value === null ? worst.trend : `${figureOf(worst.value)} ${worst.of !== null ? '/ ' + figureOf(worst.of) : worst.unit}`
  return { state: worst.state, line: value ? fill(t.pilot_menu_worst, { name: worst.short, value }) : worst.short }
}
const lines = computed(() => [
  { id: 'today', icon: 'i-lucide-sun', line: today.value, count: flow.waiting().length },
  ...TOPICS.map(({ id, icon }) => ({ id, icon, count: flow.waiting(id).length, ...about(id) })),
  { id: 'rules', icon: 'i-lucide-sliders-vertical', line: t.pilot_topic_rules_about, count: flow.waiting('rules').length }
])
// On a narrow page the menu scrolls sideways: the line chosen stays in sight
const list = ref(null)
watch(() => state.view, async () => {
  await nextTick()
  list.value.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'center' })
})
const told = count => fill(count === 1 ? t.pilot_menu_count_one : t.pilot_menu_count_many, { n: count })
</script>

<template>
  <nav :aria-label="t.pilot_menu" class="max-lg:-mx-4 max-lg:sm:-mx-6 max-lg:px-4 max-lg:sm:px-6 max-lg:pb-1 max-lg:mb-4 max-lg:overflow-x-auto lg:sticky lg:top-0">
    <ul ref="list" class="flex lg:flex-col gap-1.5 lg:gap-1 max-lg:w-max">
      <li v-for="entry in lines" :key="entry.id" :class="entry.id === 'rules' && 'lg:mt-3 lg:pt-3 lg:border-t border-default'">
        <button :id="'menu-' + entry.id" type="button" class="w-full flex items-center gap-3 rounded-xl px-3 min-h-12 lg:min-h-15 lg:py-1.5 text-start cursor-pointer" :class="state.view === entry.id ? 'bg-primary text-inverted' : 'max-lg:bg-default hover:bg-elevated'" :aria-current="state.view === entry.id ? 'page' : undefined" @click="flow.go(entry.id)">
          <UIcon :name="entry.icon" class="size-6 shrink-0" :class="state.view !== entry.id && 'text-primary'" />
          <span class="flex-1 min-w-0">
            <span class="block font-semibold whitespace-nowrap" :class="state.view !== entry.id && 'text-highlighted'">{{ nameOf(t, entry.id) }}</span>
            <span class="max-lg:hidden flex items-center gap-1.5 text-sm leading-snug" :class="state.view !== entry.id && 'text-muted'"><span v-if="entry.state" class="size-2.5 rounded-full shrink-0 ring-2" :class="[STATES[entry.state].dot, state.view === entry.id ? 'ring-(--ui-bg)' : 'ring-transparent']" />{{ entry.line }}</span>
          </span>
          <span v-if="entry.count" class="min-w-6 px-1.5 rounded-full text-sm font-bold leading-6 text-center" :class="state.view === entry.id ? 'bg-default text-primary' : 'bg-(--tint) text-primary'"><span aria-hidden="true">{{ entry.count }}</span><span class="sr-only">{{ told(entry.count) }}</span></span>
        </button>
      </li>
    </ul>
  </nav>
</template>
