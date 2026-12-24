<script setup>
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { imageData, isFormatted, linkAddress, readContent, renderContent } from './content.js'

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

// ---- where the cursor is
const at = reactive({ block: 'p', marks: [], table: false })
let range = null
const MARKS = ['bold', 'italic', 'underline', 'strikeThrough', 'insertUnorderedList', 'insertOrderedList']
const near = selector => {
  const node = range?.startContainer
  const element = node?.nodeType === Node.TEXT_NODE ? node.parentElement : node
  const found = element?.closest(selector)
  return box.value.contains(found) && found !== box.value ? found : null
}
const follow = () => {
  const selection = document.getSelection()
  if (selection.rangeCount === 0 || !box.value?.contains(selection.anchorNode)) {
    return
  }
  range = selection.getRangeAt(0).cloneRange()
  at.block = near('h2, h3, h4, blockquote, pre')?.localName ?? 'p'
  at.marks = MARKS.filter(mark => document.queryCommandState(mark))
  at.table = near('td, th') !== null
}
onMounted(() => {
  box.value.replaceChildren(renderContent(props.html, purifier))
  document.addEventListener('selectionchange', follow)
})
onBeforeUnmount(() => document.removeEventListener('selectionchange', follow))

// The buttons, the lists and the field of the link take the cursor away
const comeBack = () => {
  box.value.focus()
  if (range !== null) {
    const selection = document.getSelection()
    selection.removeAllRanges()
    selection.addRange(range)
  }
}

// ---- commands. execCommand is what the editor of the classic page relies on too: it fires `input`
// and keeps the undo history.
const run = (command, value) => {
  comeBack()
  document.execCommand('defaultParagraphSeparator', false, 'p')
  document.execCommand(command, false, value)
  follow()
}
const insert = html => run('insertHTML', html)
const toHtml = node => {
  const holder = document.createElement('div')
  holder.append(node)
  return readContent(holder, purifier)
}
const buttons = [
  { command: 'bold', icon: 'i-lucide-bold', label: t.vault_editor_bold },
  { command: 'italic', icon: 'i-lucide-italic', label: t.vault_editor_italic },
  { command: 'underline', icon: 'i-lucide-underline', label: t.kb_underline },
  { command: 'strikeThrough', icon: 'i-lucide-strikethrough', label: t.kb_strikethrough },
  { command: 'insertUnorderedList', icon: 'i-lucide-list', label: t.vault_editor_list },
  { command: 'insertOrderedList', icon: 'i-lucide-list-ordered', label: t.vault_editor_numbers }
]
const styles = [
  { value: 'p', label: t.kb_style_paragraph },
  { value: 'h2', label: t.kb_style_title },
  { value: 'h3', label: t.kb_style_subtitle },
  { value: 'h4', label: t.kb_style_small_title },
  { value: 'blockquote', label: t.kb_style_quote },
  { value: 'pre', label: t.kb_style_code }
]
const setStyle = style => {
  comeBack()
  // A quote can hold several paragraphs: it is left before anything else
  if (near('blockquote') && style !== 'blockquote') {
    document.execCommand('outdent')
    follow()
  }
  run('formatBlock', style)
}

// ---- link
const link = ref(null)
const openLink = () => {
  const present = near('a[href]')
  if (present !== null) {
    range.selectNodeContents(present)
  }
  link.value = link.value === null ? { address: present?.getAttribute('href') ?? '', present: present !== null, wrong: false } : null
}
const setLink = () => {
  const { address: typed, present } = link.value
  const address = linkAddress(typed)
  if (typed.trim() !== '' && address === '') {
    link.value.wrong = true
    return
  }
  link.value = null
  if (address === '') {
    if (present) run('unlink')
  } else if (range === null || range.collapsed) {
    const element = document.createElement('a')
    element.href = address
    element.textContent = typed.trim()
    insert(toHtml(element))
  } else {
    run('createLink', address)
  }
}

// ---- images
const picker = ref(null)
const isImage = file => /^image\/(?:png|jpeg|gif|webp)$/.test(file.type)
const insertImages = async files => {
  for (const file of files.filter(isImage)) {
    try {
      const image = document.createElement('img')
      image.src = await imageData(file, props.limits)
      image.alt = file.name
      insert(toHtml(image))
    } catch (error) {
      props.notify('error', file.name, t.kb_image_failed)
    }
  }
}
const choose = event => {
  insertImages([...event.target.files])
  event.target.value = ''
}
const drop = event => {
  if (event.dataTransfer.files.length > 0) {
    event.preventDefault()
    insertImages([...event.dataTransfer.files])
  }
}

// ---- tables
const row = cell => `<tr>${`<${cell}><br></${cell}>`.repeat(3)}</tr>`
const TABLE = `<table><thead>${row('th')}</thead><tbody>${row('td').repeat(2)}</tbody></table><p><br></p>`
const newCell = tag => {
  const cell = document.createElement(tag)
  cell.append(document.createElement('br'))
  return cell
}
const inTable = change => () => {
  const cell = near('td, th')
  if (cell === null) return
  const line = cell.parentElement
  const table = cell.closest('table')
  change({ cell, line, table })
  if (table.querySelector('td, th') === null) {
    table.remove()
  }
  follow()
  emit('changed')
}
const tableTools = [
  {
    icon: 'i-lucide-between-horizontal-start',
    label: t.kb_table_row_add,
    run: inTable(({ line, table }) => {
      const added = document.createElement('tr')
      added.append(...[...line.cells].map(() => newCell('td')))
      const head = line.closest('thead')
      if (head === null) {
        line.after(added)
      } else {
        (table.tBodies[0] ?? table.createTBody()).prepend(added)
      }
    })
  },
  {
    icon: 'i-lucide-between-vertical-start',
    label: t.kb_table_column_add,
    run: inTable(({ cell, table }) => {
      const index = cell.cellIndex
      for (const line of table.rows) {
        const before = line.cells[Math.min(index, line.cells.length - 1)]
        before.after(newCell(before.localName))
      }
    })
  },
  { icon: 'i-lucide-table-rows-split', label: t.kb_table_row_delete, run: inTable(({ line }) => line.remove()) },
  {
    icon: 'i-lucide-table-columns-split',
    label: t.kb_table_column_delete,
    run: inTable(({ cell, table }) => {
      const index = cell.cellIndex
      for (const line of [...table.rows]) {
        line.cells[index]?.remove()
      }
    })
  }
]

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
  event.preventDefault()
  if (!wantsText && html !== '' && isFormatted(html)) {
    const holder = document.createElement('div')
    holder.append(renderContent(html, purifier))
    insert(readContent(holder, purifier))
  } else if (!wantsText && files.some(isImage)) {
    insertImages(files)
  } else if (!wantsText && tools.looksLikeMarkdown(text)) {
    const holder = document.createElement('div')
    holder.append(renderContent(tools.renderMarkdown(text), purifier))
    insert(readContent(holder, purifier))
    const own = ++offer
    // Only until something else is typed: undoing would remove it
    props.notify('info', t.kb_markdown_paste_applied, t.kb_markdown_paste_keep_raw, () => {
      if (own === offer) {
        run('undo')
        run('insertText', text)
      }
    }, 10000)
  } else {
    run('insertText', text)
  }
}
const typed = () => {
  offer++
  emit('changed')
}

// ---- Markdown view
const markdown = ref(null)
const read = () => {
  const view = markdown.value
  // Untouched: the exact original, since Markdown cannot carry everything
  if (view === null || view.text === view.initial) {
    return readContent(box.value, purifier)
  }
  const holder = document.createElement('div')
  holder.append(renderContent(tools.renderMarkdown(tools.restoreImages(view.text, view.images)), purifier))
  return readContent(holder, purifier)
}
const toggleMarkdown = () => {
  if (markdown.value !== null) {
    if (markdown.value.text !== markdown.value.initial) {
      box.value.replaceChildren(renderContent(read(), purifier))
      range = null
    }
    markdown.value = null
    return
  }
  link.value = null
  const { markdown: text, images, lossy } = tools.htmlToMarkdown(read())
  const names = {
    underline: t.kb_markdown_lossy_underline,
    merged_cells: t.kb_markdown_lossy_merged_cells,
    image_size: t.kb_markdown_lossy_image_size,
    table_header: t.kb_markdown_lossy_table_header
  }
  markdown.value = { text, initial: text, images, lossy: lossy.map(kind => names[kind]).join(', ') }
}
defineExpose({ read })
</script>

<template>
  <div class="rounded-md border bg-default" :class="invalid ? 'border-error' : 'border-accented focus-within:border-primary'">
    <div class="sticky top-0 z-10 rounded-t-md border-b border-default bg-default">
      <div class="flex flex-wrap items-center" role="toolbar" :aria-labelledby="labelledby">
        <template v-if="markdown === null">
          <USelect id="f-style" :model-value="at.block" value-key="value" :items="styles" variant="ghost" size="lg" class="w-40 min-h-11" :aria-label="t.kb_text_style" :title="t.kb_text_style" @update:model-value="setStyle" />
          <UButton v-for="tool in buttons" :key="tool.command" :data-command="tool.command" :icon="tool.icon" :color="at.marks.includes(tool.command) ? 'primary' : 'neutral'" :variant="at.marks.includes(tool.command) ? 'soft' : 'ghost'" :aria-pressed="at.marks.includes(tool.command)" class="size-11 justify-center" :aria-label="tool.label" :title="tool.label" @mousedown.prevent @click="run(tool.command)" />
          <UButton id="f-link" icon="i-lucide-link" color="neutral" :variant="link ? 'soft' : 'ghost'" :aria-expanded="link !== null" class="size-11 justify-center" :aria-label="t.kb_link" :title="t.kb_link" @mousedown.prevent @click="openLink" />
          <UButton icon="i-lucide-image" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.kb_image" :title="t.kb_image" @mousedown.prevent @click="picker.click()" />
          <UButton id="f-table" icon="i-lucide-table" color="neutral" variant="ghost" class="size-11 justify-center" :disabled="at.table" :aria-label="t.kb_table" :title="t.kb_table" @mousedown.prevent @click="insert(TABLE)" />
          <UButton data-command="insertHorizontalRule" icon="i-lucide-minus" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.kb_rule" :title="t.kb_rule" @mousedown.prevent @click="run('insertHorizontalRule')" />
          <UButton data-command="removeFormat" icon="i-lucide-remove-formatting" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_editor_clear" :title="t.vault_editor_clear" @mousedown.prevent @click="run('removeFormat')" />
        </template>
        <UButton id="f-markdown" icon="i-lucide-file-code" size="lg" :color="markdown ? 'primary' : 'neutral'" :variant="markdown ? 'soft' : 'ghost'" :aria-pressed="markdown !== null" class="min-h-11 min-w-11 justify-center ms-auto" :aria-label="t.kb_markdown_view_tooltip" :title="t.kb_markdown_view_tooltip" @click="toggleMarkdown"><span class="max-sm:hidden">Markdown</span></UButton>
        <input id="f-images" ref="picker" type="file" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden :aria-label="t.kb_image" @change="choose">
      </div>
      <div v-if="link" id="f-link-form" class="flex flex-wrap items-center gap-2 border-t border-default p-2" @keydown.enter.prevent="setLink">
        <UInput id="f-address" v-model="link.address" size="lg" class="flex-1 min-w-48" autofocus autocomplete="off" inputmode="url" placeholder="https://" :aria-label="t.kb_link_address" :color="link.wrong ? 'error' : 'primary'" :aria-invalid="link.wrong" @keydown.esc="link = null" />
        <UButton id="f-link-ok" size="lg" class="min-h-11" @click="setLink">{{ link.present && !link.address.trim() ? t.delete : t.kb_link }}</UButton>
        <p v-if="link.wrong" role="alert" class="w-full text-sm text-error">{{ t.kb_link_wrong }}</p>
      </div>
      <div v-if="at.table && markdown === null" id="f-table-tools" class="flex border-t border-default" role="toolbar" :aria-label="t.kb_table">
        <UButton v-for="tool in tableTools" :key="tool.icon" :icon="tool.icon" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="tool.label" :title="tool.label" @mousedown.prevent @click="tool.run()" />
      </div>
      <p v-if="markdown?.lossy" id="f-lossy" class="border-t border-default px-3 py-2 text-sm text-muted">{{ t.kb_markdown_view_lossy.replace('#elements#', () => markdown.lossy) }}</p>
    </div>
    <div v-show="markdown === null" id="f-content" ref="box" class="description article min-h-72 px-3 py-3 text-base text-default outline-none" contenteditable="true" role="textbox" aria-multiline="true" :aria-labelledby="labelledby" :aria-invalid="invalid" @input="typed" @keydown="keyDown" @paste="paste" @drop="drop" />
    <textarea v-if="markdown" id="f-source" v-model="markdown.text" class="block w-full min-h-96 px-3 py-3 bg-transparent font-mono text-sm text-default outline-none resize-y" spellcheck="false" :aria-labelledby="labelledby" @input="emit('changed')" />
  </div>
</template>
