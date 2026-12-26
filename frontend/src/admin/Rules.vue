<script setup>
// Rules as sentences: what can be changed is underlined. Nothing applies before the bar at the bottom says so.
import { computed } from 'vue'
import DraftBar from './DraftBar.vue'
import { applied, changedRules, count, sentence } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // One of PAGES
  view: { type: String, required: true },
  // Rule => what it would change, in words
  told: { type: Object, default: () => ({}) }
})
const { state, flow } = props
const t = props.config.texts

const rules = computed(() => state.pages[props.view].rules.map(rule => {
  const now = applied(rule)
  const value = state.rules[props.view][rule.id] ?? now
  return { ...rule, now, value, active: value.on !== false && !rule.idle, parts: sentence(rule.text) }
}))
const changed = computed(() => changedRules(state.pages[props.view].rules, state.rules[props.view]))
const turn = ({ id, value }, on) => { state.rules[props.view][id] = { ...value, on } }
const set = ({ id, value }, name, choice) => { state.rules[props.view][id] = { ...value, knobs: { ...value.knobs, [name]: choice } } }
const read = rule => rule.parts.map(({ text, knob }) => text ?? rule.knobs[knob]?.choices.find(({ id }) => id === rule.value.knobs[knob])?.name ?? '').join('')
const number = computed(() => Object.keys(changed.value).length)
const apply = async () => {
  const n = number.value
  const answer = await flow.applyRules(props.view)
  if (answer) props.done(count(t, 'pilot_rules_changed', n), answer.batch)
}
</script>

<template>
  <section class="rounded-2xl border border-default bg-default overflow-clip">
    <div class="p-5">
      <h2 class="text-lg font-semibold text-highlighted">{{ t.pilot_rules }}</h2>
      <ul class="mt-1 divide-y divide-default">
        <li v-for="rule in rules" :id="'rule-' + rule.id" :key="rule.id" class="py-3 flex items-start gap-3 -mx-3 px-3" :class="changed[rule.id] && 'bg-(--tint)'">
          <UIcon :name="rule.icon" class="size-5 mt-1.5 shrink-0" :class="rule.active ? 'text-primary' : 'text-dimmed'" />
          <div class="flex-1 min-w-0">
            <p class="leading-8" :class="rule.active ? 'text-highlighted' : 'text-muted'">
              <template v-for="(part, index) in rule.parts" :key="index">
                <select v-if="part.knob" :id="`${rule.id}-${part.knob}`" :value="rule.value.knobs[part.knob]" class="knob" :class="rule.value.knobs[part.knob] !== rule.now.knobs[part.knob] && 'new'" :disabled="!rule.active" :aria-label="read(rule)" @change="set(rule, part.knob, $event.target.value)">
                  <option v-for="choice in rule.knobs[part.knob].choices" :key="choice.id" :value="choice.id">{{ choice.name }}</option>
                </select>
                <template v-else>{{ part.text }}</template>
              </template>
            </p>
            <p class="text-sm" :class="told[rule.id] && changed[rule.id] ? 'text-highlighted' : 'text-muted'">{{ rule.idle || (changed[rule.id] && told[rule.id]) || rule.help }}</p>
          </div>
          <USwitch v-if="rule.on !== null" :id="rule.id + '-on'" :model-value="rule.value.on" class="mt-1.5" size="lg" :disabled="rule.idle !== ''" :aria-label="read(rule)" @update:model-value="on => turn(rule, on)" />
        </li>
      </ul>
    </div>
    <DraftBar v-if="number" :id="'rules-' + view" :texts="t" :title="count(t, 'pilot_rules_changed', number)" :busy="state.busy === 'pilot_sentences'" @cancel="state.rules[view] = {}" @apply="apply" />
  </section>
</template>
