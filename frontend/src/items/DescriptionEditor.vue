<script setup>
import { ref, watch } from 'vue'
import EditorBar from '../editor/EditorBar.vue'
import { useCommands } from '../editor/commands.js'
import { bytesOf, imageData } from '../editor/content.js'
import { DESCRIPTION_BYTES, readDescription, renderDescription } from './description.js'

const props = defineProps({
  texts: { type: Object, required: true },
  labelledby: { type: String, required: true },
  error: { type: String, default: '' }
})
// Only written once the user types: an untouched description is saved exactly as it was
const description = defineModel({ type: String, required: true })
const t = props.texts
const box = ref(null)
const refused = ref('')

// The description of an item is short in the database, and read with the list of the folder
const IMAGE = { width: 900, height: 900, quality: 75 }
const attributes = () => ({
  id: 'f-description',
  class: 'description article min-h-28 max-h-[60vh] overflow-y-auto px-3 py-2 text-base text-default outline-none',
  role: 'textbox',
  'aria-multiline': 'true',
  'aria-labelledby': props.labelledby,
  'aria-invalid': String(props.error !== '')
})
const receive = data => {
  const files = [...data.files].filter(commands.isImage)
  if (files.length > 0) commands.insertImages(files)
  return files.length > 0
}
const commands = useCommands(box, {
  content: () => renderDescription(description.value, window.DOMPurify),
  toHtml: content => readDescription(content, window.DOMPurify),
  imageAddress: file => imageData(file, IMAGE, DESCRIPTION_BYTES - 1000 - bytesOf(description.value)),
  imageFailed: file => { refused.value = t.vault_editor_no_room.replace('#name#', () => file.name) },
  changed: () => {
    refused.value = ''
    description.value = commands.read()
  },
  attributes: attributes(),
  events: {
    handlePaste: (view, event) => {
      const { clipboardData: data } = event
      if (receive(data)) return true
      // The formatting of another site has no place here, the one of this text does
      if (data.getData('text/html').includes('data-pm-slice')) return false
      commands.insertText(data.getData('text/plain'))
      return true
    },
    handleDrop: (view, event, slice, moved) => !moved && receive(event.dataTransfer)
  }
})
watch(() => props.error, () => commands.setAttributes(attributes()))
</script>

<template>
  <div class="rounded-md ring ring-inset focus-within:ring-2" :class="error ? 'ring-error' : 'ring-accented focus-within:ring-primary'">
    <div class="border-b border-default">
      <EditorBar :texts="t" :commands="commands" :labelledby="labelledby" />
    </div>
    <div ref="box" />
  </div>
  <p v-if="error || refused" id="f-description-error" role="alert" class="mt-2 text-sm text-error">{{ error || refused }}</p>
</template>
