<script setup>
// The menu says how each subject is before it is opened: its worst indicator, and what waits.
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { pageAddress } from '../frame/panorama.js'
import { STATES, SUBJECTS, fill, figureOf, nameOf, worstOf } from './flow.js'
import { FORMER, PAGES } from './pages.js'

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
  if (!gauges.length) return { line: t[`pilot_topic_${id}_about`] }
  const worst = worstOf(gauges)
  if (worst.state === 'good') return { state: 'good', line: t.pilot_menu_good }
  const value = worst.value === null ? worst.trend : `${figureOf(worst.value)} ${worst.of !== null ? '/ ' + figureOf(worst.of) : worst.unit}`
  return { state: worst.state, line: value ? fill(t.pilot_menu_worst, { name: worst.short, value }) : worst.short }
}
const lines = computed(() => [
  { id: 'today', icon: 'i-lucide-sun', line: today.value, count: flow.waiting().length },
  ...SUBJECTS.map(({ id, icon }) => ({ id, icon, count: flow.waiting(id).length, ...about(id) })),
  { id: 'rules', icon: 'i-lucide-sliders-vertical', line: t.pilot_topic_rules_about, count: flow.waiting('rules').length }
])
// Under the subject opened, its pages. The former ones leave the control centre: their sign says so
const subject = computed(() => PAGES[state.view]?.topic ?? state.view)
const labels = computed(() => Object.fromEntries(props.config.pages.flatMap(({ pages }) => pages.map(({ page, label }) => [page, label]))))
const inside = id => [
  ...Object.entries(PAGES).filter(([, { topic }]) => topic === id).map(([view, { icon }]) => ({ id: view, icon, name: nameOf(t, view), draft: isDraft(view), down: downOf(view) })),
  ...(id === subject.value ? FORMER[id] ?? [] : []).map(page => ({ id: page, icon: 'i-lucide-arrow-up-right', name: labels.value[page], href: pageAddress(page) }))
]
// A page whose part of the instance is broken says so, wherever one stands
const PARTS = { directories: 'directory', tasks: 'tasks', backups: 'backup' }
const downOf = view => {
  const part = state.page.organs.find(({ id, state: is }) => id === PARTS[view] && is === 'down')
  return part ? `${part.name}: ${part.value}` : ''
}
const isDraft = view => Object.keys(state.rules[view]).length > 0 || Object.keys(state.fields[view]).length > 0 || (view === 'rights' && Object.keys(state.painted).length > 0)
// On a narrow page the menu scrolls sideways: the line chosen stays in sight
const list = ref(null)
const follow = async () => {
  await nextTick()
  list.value.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'center' })
}
watch(() => state.view, follow)
onMounted(follow)
const told = count => fill(count === 1 ? t.pilot_menu_count_one : t.pilot_menu_count_many, { n: count })
</script>

<template>
  <nav :aria-label="t.pilot_menu" class="max-lg:relative max-lg:-mx-4 max-lg:sm:-mx-6 max-lg:px-4 max-lg:sm:px-6 max-lg:pb-1 max-lg:mb-4 max-lg:overflow-x-auto lg:sticky lg:top-0 lg:max-h-[calc(100dvh-5rem)] lg:overflow-y-auto">
    <ul ref="list" class="flex lg:flex-col gap-1.5 lg:gap-1 max-lg:w-max">
      <li v-for="entry in lines" :key="entry.id" class="max-lg:flex max-lg:gap-1.5" :class="entry.id === 'rules' && 'lg:mt-3 lg:pt-3 lg:border-t border-default'">
        <button :id="'menu-' + entry.id" type="button" class="w-full flex items-center gap-3 rounded-xl px-3 min-h-12 lg:min-h-15 lg:py-1.5 text-start cursor-pointer" :class="state.view === entry.id ? 'bg-primary text-inverted' : 'max-lg:bg-default hover:bg-elevated'" :aria-current="state.view === entry.id ? 'page' : undefined" @click="flow.go(entry.id)">
          <UIcon :name="entry.icon" class="size-6 shrink-0" :class="state.view !== entry.id && 'text-primary'" />
          <span class="flex-1 min-w-0">
            <span class="block font-semibold whitespace-nowrap" :class="state.view !== entry.id && 'text-highlighted'">{{ nameOf(t, entry.id) }}</span>
            <span class="max-lg:hidden flex items-center gap-1.5 text-sm leading-snug" :class="state.view !== entry.id && 'text-muted'"><span v-if="entry.state" class="size-2.5 rounded-full shrink-0 ring-2" :class="[STATES[entry.state].dot, state.view === entry.id ? 'ring-(--ui-bg)' : 'ring-transparent']" />{{ entry.line }}</span>
          </span>
          <span v-if="entry.count" class="min-w-6 px-1.5 rounded-full text-sm font-bold leading-6 text-center" :class="state.view === entry.id ? 'bg-default text-primary' : 'bg-(--tint) text-primary'"><span aria-hidden="true">{{ entry.count }}</span><span class="sr-only">{{ told(entry.count) }}</span></span>
        </button>
        <ul v-if="inside(entry.id).length" :id="'inside-' + entry.id" class="flex lg:flex-col gap-1.5 lg:gap-0.5 lg:mt-0.5 lg:ms-6 lg:ps-3 lg:border-s border-default">
          <li v-for="page in inside(entry.id)" :key="page.id" :class="page.href && 'max-lg:hidden'">
            <component :is="page.href ? 'a' : 'button'" :id="'menu-' + page.id" :type="page.href ? undefined : 'button'" :href="page.href" class="w-full flex items-center gap-2.5 rounded-lg px-3 min-h-12 lg:min-h-10 text-start whitespace-nowrap cursor-pointer" :class="state.view === page.id ? 'bg-primary text-inverted font-semibold' : page.href ? 'text-muted hover:bg-elevated' : 'max-lg:bg-default text-highlighted hover:bg-elevated'" :aria-current="state.view === page.id ? 'page' : undefined" @click="page.href || flow.go(page.id)">
              <UIcon :name="page.icon" class="size-5 shrink-0" :class="state.view !== page.id && !page.href && 'text-primary'" /><span class="flex-1 truncate">{{ page.name }}</span><UIcon v-if="page.down" name="i-lucide-triangle-alert" class="size-5 shrink-0" :class="state.view !== page.id && 'text-error'" role="img" :aria-label="page.down" :title="page.down" /><span v-if="page.draft" class="size-2.5 rounded-full bg-warning ring-2 ring-(--ui-bg)" role="img" :aria-label="t.pilot_draft_waits" :title="t.pilot_draft_waits" />
            </component>
          </li>
        </ul>
      </li>
    </ul>
  </nav>
</template>
