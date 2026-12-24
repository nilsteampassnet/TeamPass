<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref } from 'vue'
import { cleanTags } from './form.js'

const props = defineProps({
  modelValue: { type: Array, required: true },
  // Reads the existing tags that hold a text
  suggest: { type: Function, required: true },
  texts: { type: Object, required: true }
})
const emit = defineEmits(['update:modelValue'])
const { texts: t } = props

const field = ref(null)
const list = ref(null)
const state = reactive({ open: false, term: '', found: [], active: -1 })
let turn = 0
let timer = 0

const typed = computed(() => cleanTags([state.term])[0] ?? '')
const choices = computed(() => {
  const free = state.found.filter(tag => !props.modelValue.includes(tag)).map(tag => ({ tag, isNew: false }))
  const isKnown = state.found.includes(typed.value) || props.modelValue.includes(typed.value)
  return typed.value === '' || isKnown ? free : [...free, { tag: typed.value, isNew: true }]
})
const shown = computed(() => state.open && choices.value.length > 0)
const input = () => field.value?.inputRef

const close = () => {
  turn++
  clearTimeout(timer)
  Object.assign(state, { open: false, found: [], active: -1 })
}

const look = (term, delay = 0) => {
  const mine = ++turn
  clearTimeout(timer)
  Object.assign(state, { open: true, term, active: -1 })
  timer = setTimeout(async () => {
    const found = await props.suggest(term)
    // Late answer to a text that changed since
    if (mine !== turn) return
    Object.assign(state, { found, active: -1 })
    await nextTick()
    list.value?.scrollIntoView({ block: 'nearest' })
  }, delay)
}

const update = tags => {
  emit('update:modelValue', cleanTags(tags))
  if (state.open) look('')
}

const pick = tag => {
  input().value = ''
  update([...props.modelValue, tag])
  input().focus()
}

// The field empties itself after a separator
const onInput = event => look(event.target.value, 150)

const onKeydown = event => {
  if (event.isComposing) return
  const count = choices.value.length
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    if (!shown.value) {
      look(event.target.value)
      return
    }
    const step = event.key === 'ArrowDown' ? 1 : -1
    state.active = state.active < 0 ? (step > 0 ? 0 : count - 1) : (state.active + step + count) % count
    nextTick(() => document.getElementById(`f-tags-${state.active}`)?.scrollIntoView({ block: 'nearest' }))
  } else if (event.key === 'Enter' && shown.value && state.active >= 0) {
    // Prevented: the field does not add the typed text as well
    event.preventDefault()
    pick(choices.value[state.active].tag)
  } else if (event.key === 'Escape' && shown.value) {
    // Closes the list, not the form
    event.preventDefault()
    event.stopPropagation()
    close()
  }
}

onBeforeUnmount(close)
</script>

<template>
  <div class="relative">
    <UInputTags
      id="f-tags" ref="field" :model-value="modelValue" size="xl" class="w-full" add-on-blur add-on-paste :delimiter="/[\s,;]+/"
      :placeholder="t.vault_tags_add" :ui="{ item: 'text-base gap-2 py-1', itemDelete: 'size-8 grid place-items-center' }"
      role="combobox" aria-autocomplete="list" :aria-expanded="shown" :aria-controls="shown ? 'f-tags-list' : undefined"
      :aria-activedescendant="shown && state.active >= 0 ? `f-tags-${state.active}` : undefined"
      @update:model-value="update" @input="onInput" @click="state.open || look($event.target.value ?? '')" @keydown="onKeydown" @blur="close"
    />
    <!-- The pointer must not take the focus: leaving the field adds the typed text -->
    <ul v-if="shown" id="f-tags-list" ref="list" role="listbox" :aria-label="t.tags" class="absolute z-20 inset-x-0 top-full mt-1 max-h-64 overflow-y-auto rounded-lg bg-elevated ring ring-accented shadow-xl p-1" @mousedown.prevent>
      <li
        v-for="(choice, index) in choices" :id="`f-tags-${index}`" :key="(choice.isNew ? '+' : '') + choice.tag" role="option" :aria-selected="index === state.active"
        class="flex items-center gap-3 min-h-11 px-3 rounded-md cursor-pointer text-highlighted hover:bg-accented" :class="index === state.active && 'bg-accented'" @click="pick(choice.tag)"
      >
        <UIcon :name="choice.isNew ? 'i-lucide-plus' : 'i-lucide-tag'" class="size-5 shrink-0 text-muted" />
        <span class="truncate">{{ choice.isNew ? t.vault_tags_create.replace('#tag#', () => choice.tag) : choice.tag }}</span>
      </li>
    </ul>
  </div>
</template>
