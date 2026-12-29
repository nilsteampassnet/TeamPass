<script setup>
// A password from its creation to its renewal: the rules below move the line above, before anything is applied.
import { computed } from 'vue'
import Rules from './Rules.vue'
import { drafted } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'secrets'
// Only to be looked at: nothing is generated here
const SAMPLE = 'rV7#mq2Lz!9dKx4@Tw8uB5$nHc3&Yp6e'

const rules = computed(() => drafted(state.pages[VIEW].rules, state.rules[VIEW]))
const part = (id, most) => Math.min(100, Number(rules.value[id].knobs[id]) / most * 100)
const stages = computed(() => {
  const { size, shown, copied, leaks, expire } = rules.value
  const clears = copied.knobs.copied !== '0'
  return [
    { id: 'made', icon: 'i-lucide-sparkles', big: size.words.size, line: SAMPLE.slice(0, Number(size.knobs.size)), code: true },
    { id: 'shown', icon: 'i-lucide-eye', big: shown.words.shown, part: part('shown', 30), line: t.pilot_life_then_hidden },
    { id: 'copied', icon: 'i-lucide-clipboard', big: clears ? copied.words.copied : t.pilot_life_no_limit, part: clears ? part('copied', 60) : 100, line: clears ? t.pilot_life_then_cleared : t.pilot_life_stays, weak: !clears },
    { id: 'watched', icon: 'i-lucide-radar', big: leaks.on ? leaks.words.leaks : t.pilot_life_not_watched, line: leaks.on ? t.pilot_life_leaks : t.pilot_life_blind, weak: !leaks.on },
    { id: 'renewed', icon: 'i-lucide-refresh-cw', big: t.pilot_life_by_folder, line: expire.on ? t.pilot_life_hidden_until : t.pilot_life_still_shown }
  ]
})
</script>

<template>
  <div class="space-y-5">
    <section class="rounded-2xl border border-default bg-default p-5">
      <div class="flex flex-wrap items-center gap-3 mb-4">
        <h2 class="text-lg font-semibold text-highlighted flex-1">{{ t.pilot_life }}</h2>
        <UButton id="to-folders" size="lg" color="neutral" variant="outline" icon="i-lucide-folder" @click="flow.go('rights', { tab: 'folders' })">{{ t.pilot_to_folders }}</UButton>
        <UButton id="to-settings" size="lg" color="neutral" variant="outline" icon="i-lucide-settings" @click="flow.go('settings')">{{ t.pilot_topic_settings }}</UButton>
      </div>
      <ol id="life" class="grid grid-cols-1 @xl:grid-cols-2 @4xl:grid-cols-5 gap-3">
        <li v-for="stage in stages" :key="stage.id" class="rounded-xl p-4 min-w-0" :class="stage.weak ? 'bg-warning/15' : 'bg-(--tint)'">
          <p class="flex items-center gap-2 font-medium text-highlighted"><UIcon :name="stage.icon" class="size-5" :class="stage.weak ? 'text-warning' : 'text-primary'" />{{ t['pilot_life_' + stage.id] }}</p>
          <p class="mt-2 text-xl font-bold text-highlighted leading-tight">{{ stage.big }}</p>
          <span v-if="stage.part" class="block h-2 my-2 rounded-full bg-accented overflow-hidden"><span class="block h-full rounded-full transition-[width] duration-300" :class="stage.weak ? 'bg-warning' : 'bg-primary'" :style="{ width: stage.part + '%' }" /></span>
          <p class="text-sm" :class="stage.code ? 'font-mono mt-2 text-highlighted break-all' : 'break-words'" :aria-hidden="stage.code || undefined">{{ stage.line }}</p>
        </li>
      </ol>
    </section>
    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
  </div>
</template>
