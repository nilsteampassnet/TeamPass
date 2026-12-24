<script setup>
import { ref, watch } from 'vue'
import EditorBar from '../editor/EditorBar.vue'
import { useCommands } from '../editor/commands.js'
import { imageData } from '../editor/content.js'
import { isFormatted, readContent, renderContent } from './content.js'

const props = defineProps({
  texts: { type: Object, required: true },
  labelledby: { type: String, required: true },
  // Content at the opening
  html: { type: String, required: true },
  // Largest size of an image
  limits: { type: Object, required: true },
  invalid: { type: Boolean, default: false },
  notify: { type: Function, required: true }
})
const emit = defineEmits(['changed'])
const t = props.texts
const purifier = window.DOMPurify
const box = ref(null)

// kb-markdown.js, shared with the classic page
const tools = window.createKbMarkdown({
  markdownit: window.markdownit,
  TurndownService: window.TurndownService,
  turndownPluginGfm: window.turndownPluginGfm,
  parseHtml: html => new DOMParser().parseFromString(html, 'text/html')
})

const attributes = () => ({
  id: 'f-content',
  class: 'description article min-h-72 px-3 py-3 text-base text-default outline-none',
  role: 'textbox',
  'aria-multiline': 'true',
  'aria-labelledby': props.labelledby,
  'aria-invalid': String(props.invalid)
})

// ---- paste
let plain = false
let offer = 0
const keyDown = event => {
  plain = (event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === 'v'
}
const paste = event => {
  const { clipboardData: data } = event
  const wantsText = plain
  plain = false
  const files = [...data.files]
  const text = data.getData('text/plain')
  const html = data.getData('text/html')
  if (!wantsText && html.includes('data-pm-slice')) {
    return false
  }
  if (!wantsText && html !== '' && isFormatted(html)) {
    commands.insert(renderContent(html, purifier))
  } else if (!wantsText && files.some(commands.isImage)) {
    commands.insertImages(files)
  } else if (!wantsText && tools.looksLikeMarkdown(text)) {
    commands.insert(renderContent(tools.renderMarkdown(text), purifier))
    const own = ++offer
    // Only until something else is typed: undoing would remove it
    props.notify('info', t.kb_markdown_paste_applied, t.kb_markdown_paste_keep_raw, () => {
      if (own === offer) {
        commands.run('undo')
        commands.insertText(text)
      }
    }, 10000)
  } else {
    commands.insertText(text)
  }
  return true
}
const drop = event => {
  const { files } = event.dataTransfer
  if (files.length > 0) {
    event.preventDefault()
    commands.insertImages([...files])
  }
  return files.length > 0
}

const commands = useCommands(box, {
  content: () => renderContent(props.html, purifier),
  toHtml: content => readContent(content, purifier),
  imageAddress: file => imageData(file, props.limits),
  imageFailed: file => props.notify('error', file.name, t.kb_image_failed),
  changed: () => {
    offer++
    emit('changed')
  },
  attributes: attributes(),
  events: {
    handleKeyDown: (view, event) => { keyDown(event) },
    handlePaste: (view, event) => paste(event),
    handleDrop: (view, event, slice, moved) => !moved && drop(event)
  }
})
const { at, run } = commands
watch(() => props.invalid, () => commands.setAttributes(attributes()))

// ---- tables
const tableTools = [
  { command: 'addRow', icon: 'i-lucide-between-horizontal-start', label: t.kb_table_row_add },
  { command: 'addColumn', icon: 'i-lucide-between-vertical-start', label: t.kb_table_column_add },
  { command: 'deleteRow', icon: 'i-lucide-table-rows-split', label: t.kb_table_row_delete },
  { command: 'deleteColumn', icon: 'i-lucide-table-columns-split', label: t.kb_table_column_delete }
]

// ---- Markdown view
const markdown = ref(null)
const read = () => {
  const view = markdown.value
  // Untouched: the exact original, since Markdown cannot carry everything
  if (view === null || view.text === view.initial) {
    return commands.read()
  }
  return readContent(renderContent(tools.renderMarkdown(tools.restoreImages(view.text, view.images)), purifier), purifier)
}
const toggleMarkdown = () => {
  if (markdown.value !== null) {
    if (markdown.value.text !== markdown.value.initial) {
      commands.replaceAll(renderContent(read(), purifier))
    }
    markdown.value = null
    return
  }
  const { markdown: text, images, lossy } = tools.htmlToMarkdown(read())
  const names = {
    underline: t.kb_markdown_lossy_underline,
    merged_cells: t.kb_markdown_lossy_merged_cells,
    image_size: t.kb_markdown_lossy_image_size,
    table_header: t.kb_markdown_lossy_table_header,
    alignment: t.kb_markdown_lossy_alignment
  }
  markdown.value = { text, initial: text, images, lossy: lossy.map(kind => names[kind]).join(', ') }
}
defineExpose({ read })
</script>

<template>
  <div class="rounded-md border bg-default" :class="invalid ? 'border-error' : 'border-accented focus-within:border-primary'">
    <div class="sticky top-0 z-10 rounded-t-md border-b border-default bg-default">
      <EditorBar :texts="t" :commands="commands" :labelledby="labelledby" :active="markdown === null">
        <UButton id="f-table" icon="i-lucide-table" color="neutral" variant="ghost" class="size-11 md:size-9 shrink-0 justify-center" :disabled="at.table" :aria-label="t.kb_table" :title="t.kb_table" @mousedown.prevent @click="run('table')" />
        <UButton data-command="rule" icon="i-lucide-minus" color="neutral" variant="ghost" class="size-11 md:size-9 shrink-0 justify-center" :aria-label="t.kb_rule" :title="t.kb_rule" @mousedown.prevent @click="run('rule')" />
        <template #end>
          <UButton id="f-markdown" icon="i-lucide-file-code" size="lg" :color="markdown ? 'primary' : 'neutral'" :variant="markdown ? 'soft' : 'ghost'" :aria-pressed="markdown !== null" class="m-1 min-h-11 min-w-11 md:min-h-9 justify-center shrink-0" :aria-label="t.kb_markdown_view_tooltip" :title="t.kb_markdown_view_tooltip" @click="toggleMarkdown"><span class="max-sm:hidden">Markdown</span></UButton>
        </template>
      </EditorBar>
      <div v-if="at.table && markdown === null" id="f-table-tools" class="flex border-t border-default" role="toolbar" :aria-label="t.kb_table">
        <UButton v-for="tool in tableTools" :key="tool.command" :data-command="tool.command" :icon="tool.icon" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="tool.label" :title="tool.label" @mousedown.prevent @click="run(tool.command)" />
      </div>
      <p v-if="markdown?.lossy" id="f-lossy" class="border-t border-default px-3 py-2 text-sm text-muted">{{ t.kb_markdown_view_lossy.replace('#elements#', () => markdown.lossy) }}</p>
    </div>
    <div v-show="markdown === null" ref="box" />
    <textarea v-if="markdown" id="f-source" v-model="markdown.text" class="block w-full min-h-96 px-3 py-3 bg-transparent font-mono text-sm text-default outline-none resize-y" spellcheck="false" :aria-labelledby="labelledby" @input="emit('changed')" />
  </div>
</template>
