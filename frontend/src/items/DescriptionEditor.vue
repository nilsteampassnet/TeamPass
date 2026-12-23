<script setup>
import { onMounted, ref } from 'vue'
import { readDescription, renderDescription } from './description.js'

const props = defineProps({ texts: { type: Object, required: true }, labelledby: { type: String, required: true } })
// Only written once the user types: an untouched description is saved exactly as it was
const description = defineModel({ type: String, required: true })
const t = props.texts
const box = ref(null)

onMounted(() => box.value.replaceChildren(renderDescription(description.value, window.DOMPurify)))

const changed = () => { description.value = readDescription(box.value, window.DOMPurify) }

// execCommand is what the editor of the classic page relies on too. It fires `input`.
const tools = [
  { command: 'bold', icon: 'i-lucide-bold', label: t.vault_editor_bold },
  { command: 'italic', icon: 'i-lucide-italic', label: t.vault_editor_italic },
  { command: 'insertUnorderedList', icon: 'i-lucide-list', label: t.vault_editor_list },
  { command: 'insertOrderedList', icon: 'i-lucide-list-ordered', label: t.vault_editor_numbers },
  { command: 'removeFormat', icon: 'i-lucide-remove-formatting', label: t.vault_editor_clear }
]
const run = command => {
  box.value.focus()
  document.execCommand(command)
}
// The formatting of another site has no place here
const paste = event => document.execCommand('insertText', false, event.clipboardData.getData('text/plain'))
</script>

<template>
  <div class="rounded-md ring ring-inset ring-accented focus-within:ring-2 focus-within:ring-primary">
    <div class="flex flex-wrap border-b border-default" role="toolbar" :aria-labelledby="labelledby">
      <UButton v-for="tool in tools" :key="tool.command" :icon="tool.icon" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="tool.label" :title="tool.label" @mousedown.prevent @click="run(tool.command)" />
    </div>
    <div id="f-description" ref="box" class="description min-h-28 max-h-[60vh] overflow-y-auto px-3 py-2 text-base text-highlighted outline-none" contenteditable="true" role="textbox" aria-multiline="true" :aria-labelledby="labelledby" @input="changed" @paste.prevent="paste" />
  </div>
</template>
