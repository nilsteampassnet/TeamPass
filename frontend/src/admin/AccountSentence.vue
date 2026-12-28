<script setup>
// What an account is, as a sentence: its kind, who manages it, and what it may keep for itself.
import { computed } from 'vue'
import Knob from './Knob.vue'
import { sentence } from './pages.js'

const props = defineProps({
  texts: { type: Object, required: true },
  // Data of the page of the accounts
  page: { type: Object, required: true },
  id: { type: String, required: true },
  // Somebody does not change what they are themselves
  isMe: Boolean
})
const card = defineModel({ type: Object, required: true })
const t = props.texts

const kinds = computed(() => {
  const { kinds: given } = props.page.can
  return (given.includes(card.value.kind) ? given : [card.value.kind, ...given]).map(id => ({ id, name: t['pilot_kind_' + id] }))
})
const bosses = computed(() => {
  const { can, bosses: ids, roles } = props.page
  const named = id => ({ id, name: id === 0 ? t.pilot_by_admins : roles.find(role => role.id === id)?.name ?? '#' + id })
  const list = [...(can.everyone ? [0] : []), ...ids]
  return (list.includes(card.value.by) ? list : [card.value.by, ...list]).map(named)
})
const yesNo = name => [{ id: true, name: t[`pilot_card_${name}_yes`] }, { id: false, name: t[`pilot_card_${name}_no`] }]
const knobs = computed(() => ({
  kind: { label: t.pilot_kind, choices: kinds.value, locked: props.isMe },
  by: { label: t.pilot_by, choices: bosses.value },
  root: { label: t.pilot_root, choices: yesNo('root') },
  own: { label: t.pilot_own, choices: yesNo('own') }
}))
const parts = computed(() => [
  t.pilot_card_is, props.page.can.root && card.value.kind !== 'admin' && t.pilot_card_root, props.page.ownFolder && card.value.kind !== 'admin' && t.pilot_card_own
].filter(Boolean).flatMap((text, index) => sentence((index ? ' ' : '') + text)))
const set = (name, value) => { card.value = { ...card.value, [name]: value } }
</script>

<template>
  <p class="text-lg leading-10 text-highlighted">
    <template v-for="(part, index) in parts" :key="index">
      <template v-if="part.text">{{ part.text }}</template>
      <Knob v-else :id="`${id}-${part.knob}`" :model-value="card[part.knob]" :texts="t" :label="knobs[part.knob].label" :choices="knobs[part.knob].choices" :disabled="knobs[part.knob].locked" @update:model-value="value => set(part.knob, value)" />
    </template>
  </p>
</template>
