<script setup>
// Rules as sentences: what can be changed is underlined. Nothing applies before the bar at the bottom says so.
import { computed } from 'vue'
import DraftBar from './DraftBar.vue'
import { applied, changedRules, count, isSaid, rolesOf, sentence } from './pages.js'
import Knob from './Knob.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // One of PAGES
  view: { type: String, required: true },
  // Rule => what it would change, in words
  told: { type: Object, default: () => ({}) },
  // Only the rules of this step
  at: { type: String, default: null },
  // They stand at the end of the box of the page, without a title
  bare: Boolean,
  // The bar at the bottom only speaks of the rules shown here: other ones stand elsewhere on the page
  own: Boolean,
  // Rules that mean nothing with what is chosen
  hide: { type: Array, default: () => [] },
  // Rules that each have a box of their own, after the other ones. What a box holds more is given in the slot in-<rule>
  boxes: { type: Array, default: () => [] },
  boxesTitle: { type: String, default: '' }
})
const { state, flow } = props
const t = props.config.texts

const rules = computed(() => state.pages[props.view].rules.filter(({ id, at }) => (props.at === null || at === props.at) && !props.hide.includes(id)).map(rule => {
  const now = applied(rule)
  const value = state.rules[props.view][rule.id] ?? now
  return { ...rule, now, value, active: value.on !== false && !rule.idle, parts: sentence(rule.text).filter(({ knob }) => !knob || isSaid(rule, value, knob)) }
}))
const groups = computed(() => [false, true].map(boxed => ({ boxed, rules: rules.value.filter(({ id }) => props.boxes.includes(id) === boxed) })).filter(({ boxed, rules }) => !boxed || rules.length))
const only = computed(() => props.own ? rules.value.map(({ id }) => id) : null)
const changed = computed(() => changedRules(props.own ? rules.value : state.pages[props.view].rules, state.rules[props.view]))
const cancel = () => { for (const id of Object.keys(changed.value)) delete state.rules[props.view][id] }
// What is typed is brought back between its bounds. The place shows it even when nothing changes
const type = (rule, knob, input) => {
  const { typed, least, most } = rule.knobs[knob]
  const value = typed === 'number' && input.value !== '' ? String(Math.min(most, Math.max(least, Math.round(Number(input.value))))) : input.value
  if (value !== '') set(rule, knob, value)
  input.value = value || rule.value.knobs[knob]
}
const turn = ({ id, value }, on) => { state.rules[props.view][id] = { ...value, on } }
const set = ({ id, value }, name, choice) => { state.rules[props.view][id] = { ...value, knobs: { ...value.knobs, [name]: choice } } }
const word = (rule, knob) => rule.knobs[knob]?.roles
  ? rolesOf(rule.value.knobs[knob]).map(id => state.pages[props.view].roles.find(role => role.id === id)?.name ?? '#' + id).join(', ') || (rule.knobs[knob].nobody ? t.pilot_seen_by_none : t.pilot_all_roles)
  : rule.knobs[knob]?.typed ? rule.value.knobs[knob] : rule.knobs[knob]?.choices.find(({ id }) => id === rule.value.knobs[knob])?.name ?? ''
const read = rule => rule.parts.map(({ text, knob }) => text ?? word(rule, knob)).join('').replace(/ {2,}/g, ' ')
// Several roles can be chosen: none of them means everybody, or nobody
const turnRole = (rule, knob, role, on) => {
  const held = rolesOf(rule.value.knobs[knob]).filter(id => id !== role)
  set(rule, knob, (on ? [...held, role] : held).sort((one, other) => one - other).join(','))
}
const number = computed(() => Object.keys(changed.value).length)
const apply = async () => {
  const n = number.value
  const answer = await flow.applyRules(props.view, only.value)
  if (answer) props.done(count(t, 'pilot_rules_changed', n), answer.batch)
}
</script>

<template>
  <section :class="bare ? '-mx-5 -mb-5 rounded-b-2xl overflow-clip' : 'rounded-2xl border border-default bg-default overflow-clip'">
    <div class="px-5" :class="bare ? 'pb-3' : 'py-5'">
      <h2 v-if="!bare" class="text-lg font-semibold text-highlighted">{{ t.pilot_rules }}</h2>
      <template v-for="group in groups" :key="group.boxed">
        <h3 v-if="group.boxed && boxesTitle" class="mt-3 font-semibold text-highlighted">{{ boxesTitle }}</h3>
        <ul :class="group.boxed ? 'mt-3 mb-2 space-y-3' : 'mt-1 divide-y divide-default'">
          <li v-for="rule in group.rules" :id="'rule-' + rule.id" :key="rule.id" class="flex items-start gap-3" :class="[group.boxed ? 'rounded-xl border border-default p-4' : 'py-3 -mx-3 px-3', changed[rule.id] && 'bg-(--tint)']">
            <UIcon :name="rule.icon" class="size-5 mt-1.5 shrink-0" :class="rule.active ? 'text-primary' : 'text-dimmed'" />
            <div class="flex-1 min-w-0">
              <p class="leading-8" :class="rule.active ? 'text-highlighted' : 'text-muted'">
                <template v-for="(part, index) in rule.parts" :key="index">
                  <UPopover v-if="rule.knobs[part.knob]?.roles">
                    <button :id="`${rule.id}-${part.knob}`" type="button" class="knob text-start leading-6" :class="rule.value.knobs[part.knob] !== rule.now.knobs[part.knob] && 'new'" :disabled="!rule.active">{{ word(rule, part.knob) }}</button>
                    <template #content>
                      <ul :id="`${rule.id}-${part.knob}-list`" class="p-3 w-80 max-h-80 overflow-y-auto">
                        <li v-if="!rule.knobs[part.knob].nobody"><UCheckbox :id="`${rule.id}-${part.knob}-all`" :model-value="rule.value.knobs[part.knob] === ''" size="xl" class="py-2" :label="t.pilot_every_role" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="set(rule, part.knob, '')" /></li>
                        <li v-for="role in state.pages[view].roles" :key="role.id"><UCheckbox :id="`${rule.id}-${part.knob}-${role.id}`" :model-value="rolesOf(rule.value.knobs[part.knob]).includes(role.id)" size="xl" class="py-2" :label="role.name" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => turnRole(rule, part.knob, role.id, on === true)" /></li>
                      </ul>
                    </template>
                  </UPopover>
                  <input v-else-if="rule.knobs[part.knob]?.typed" :id="`${rule.id}-${part.knob}`" :type="rule.knobs[part.knob].typed" :min="rule.knobs[part.knob].least" :max="rule.knobs[part.knob].most" :value="rule.value.knobs[part.knob]" class="knob tabular-nums h-7.5 py-0" :class="rule.value.knobs[part.knob] !== rule.now.knobs[part.knob] && 'new'" :disabled="!rule.active" :aria-label="read(rule)" required @change="type(rule, part.knob, $event.target)">
                  <Knob v-else-if="part.knob" :id="`${rule.id}-${part.knob}`" :model-value="rule.value.knobs[part.knob]" :texts="t" :label="read(rule)" :choices="rule.knobs[part.knob].choices" :is-new="rule.value.knobs[part.knob] !== rule.now.knobs[part.knob]" :disabled="!rule.active" @update:model-value="value => set(rule, part.knob, value)" />
                  <template v-else>{{ part.text }}</template>
                </template>
              </p>
              <p class="text-sm" :class="told[rule.id] && changed[rule.id] ? 'text-highlighted' : 'text-muted'">{{ rule.idle || (changed[rule.id] && told[rule.id]) || rule.help }}</p>
              <slot :name="'in-' + rule.id" />
            </div>
            <USwitch v-if="rule.on !== null" :id="rule.id + '-on'" :model-value="rule.value.on" class="mt-1.5" size="lg" :disabled="rule.idle !== '' && !rule.now.on" :aria-label="read(rule)" @update:model-value="on => turn(rule, on)" />
          </li>
          <slot v-if="!group.boxed" name="more" />
        </ul>
      </template>
    </div>
    <DraftBar v-if="number" :id="'rules-' + (at || view)" :texts="t" :title="count(t, 'pilot_rules_changed', number)" :busy="state.busy === 'pilot_sentences'" @cancel="cancel" @apply="apply" />
  </section>
</template>
