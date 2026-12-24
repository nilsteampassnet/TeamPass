<script setup>
// Buttons of an editor, the same ones for a description and for an article.
import { computed, ref } from 'vue'
import { linkAddress } from './content.js'

const props = defineProps({
  texts: { type: Object, required: true },
  commands: { type: Object, required: true },
  labelledby: { type: String, required: true },
  // Off while the text is shown in another way
  active: { type: Boolean, default: true }
})
const t = props.texts
const { at, run, linkUnderCursor, setLink, insertImages } = props.commands
const BUTTON = 'size-11 md:size-9 shrink-0 justify-center'
const look = pressed => ({ color: pressed ? 'primary' : 'neutral', variant: pressed ? 'soft' : 'ghost' })

const marks = [
  { command: 'bold', icon: 'i-lucide-bold', label: t.vault_editor_bold },
  { command: 'italic', icon: 'i-lucide-italic', label: t.vault_editor_italic },
  { command: 'underline', icon: 'i-lucide-underline', label: t.kb_underline },
  { command: 'strike', icon: 'i-lucide-strikethrough', label: t.kb_strikethrough }
]
const styles = [
  { value: 'p', icon: 'i-lucide-pilcrow', label: t.kb_style_paragraph },
  { value: 'h2', icon: 'i-lucide-heading-1', label: t.kb_style_title },
  { value: 'h3', icon: 'i-lucide-heading-2', label: t.kb_style_subtitle },
  { value: 'h4', icon: 'i-lucide-heading-3', label: t.kb_style_small_title }
]
const lists = [
  { value: 'bulletList', icon: 'i-lucide-list', label: t.vault_editor_list },
  { value: 'orderedList', icon: 'i-lucide-list-ordered', label: t.vault_editor_numbers }
]
const alignments = [
  { value: 'left', icon: 'i-lucide-text-align-start', label: t.vault_editor_align_left },
  { value: 'center', icon: 'i-lucide-text-align-center', label: t.vault_editor_align_center },
  { value: 'right', icon: 'i-lucide-text-align-end', label: t.vault_editor_align_right },
  { value: 'justify', icon: 'i-lucide-text-align-justify', label: t.vault_editor_align_justify }
]
const style = computed(() => styles.find(one => one.value === at.block && one.value !== 'p'))
const list = computed(() => lists.find(one => at.list === one.value))
const align = computed(() => alignments.find(one => one.value === at.align))

// A menu gives the focus back to its button when it closes: the command waits until then
let chosen = null
const menu = (choices, current, choose) => choices.map(choice => ({
  label: choice.label, icon: choice.icon, type: 'checkbox', checked: choice.value === current, onSelect: () => { chosen = () => choose(choice.value) }
}))
const closed = {
  onCloseAutoFocus: event => {
    if (chosen === null) return
    event.preventDefault()
    chosen()
    chosen = null
  }
}

// ---- link
const link = ref(null)
const toggleLink = () => {
  if (link.value !== null) {
    link.value = null
    return
  }
  const address = linkUnderCursor()
  link.value = { address: address ?? '', present: address !== null, wrong: false }
}
const saveLink = () => {
  const { address: typed, present } = link.value
  const address = linkAddress(typed)
  if (typed.trim() !== '' && address === '') {
    link.value.wrong = true
    return
  }
  link.value = null
  if (address !== '') {
    setLink(address, typed.trim())
  } else if (present) {
    run('unlink')
  }
}

// ---- images
const picker = ref(null)
const choose = event => {
  insertImages([...event.target.files])
  event.target.value = ''
}
</script>

<template>
  <div class="flex items-start">
    <!-- One line to scroll on a phone, where the text needs the height -->
    <div class="flex-1 min-w-0 flex items-center p-1 max-sm:overflow-x-auto sm:flex-wrap" role="toolbar" :aria-labelledby="labelledby">
      <template v-if="active">
        <UButton data-command="undo" icon="i-lucide-undo" color="neutral" variant="ghost" :class="BUTTON" :disabled="!at.undo" :aria-label="t.vault_editor_undo" :title="t.vault_editor_undo" @mousedown.prevent @click="run('undo')" />
        <UButton data-command="redo" icon="i-lucide-redo" color="neutral" variant="ghost" :class="BUTTON" :disabled="!at.redo" :aria-label="t.vault_editor_redo" :title="t.vault_editor_redo" @mousedown.prevent @click="run('redo')" />
        <span class="w-px h-6 mx-1 shrink-0 bg-accented" aria-hidden="true" />
        <UDropdownMenu :items="menu(styles, at.block, value => run('style', value))" :content="{ align: 'start', ...closed }" size="xl">
          <UButton id="f-style" :icon="style?.icon ?? 'i-lucide-heading'" v-bind="look(style !== undefined)" :class="BUTTON" :aria-label="t.kb_text_style" :title="t.kb_text_style" />
        </UDropdownMenu>
        <UDropdownMenu :items="menu(lists, at.list, value => run(value))" :content="{ align: 'start', ...closed }" size="xl">
          <UButton id="f-list" :icon="list?.icon ?? 'i-lucide-list'" v-bind="look(list !== undefined)" :class="BUTTON" :aria-label="t.vault_editor_lists" :title="t.vault_editor_lists" />
        </UDropdownMenu>
        <UButton data-command="blockquote" icon="i-lucide-text-quote" v-bind="look(at.quote)" :aria-pressed="at.quote" :class="BUTTON" :aria-label="t.kb_style_quote" :title="t.kb_style_quote" @mousedown.prevent @click="run('blockquote')" />
        <UButton data-command="pre" icon="i-lucide-square-code" v-bind="look(at.block === 'pre')" :aria-pressed="at.block === 'pre'" :class="BUTTON" :aria-label="t.vault_editor_code_block" :title="t.vault_editor_code_block" @mousedown.prevent @click="run('pre')" />
        <span class="w-px h-6 mx-1 shrink-0 bg-accented" aria-hidden="true" />
        <UButton v-for="mark in marks" :key="mark.command" :data-command="mark.command" :icon="mark.icon" v-bind="look(at.marks.includes(mark.command))" :aria-pressed="at.marks.includes(mark.command)" :class="BUTTON" :aria-label="mark.label" :title="mark.label" @mousedown.prevent @click="run(mark.command)" />
        <UButton data-command="code" icon="i-lucide-code" v-bind="look(at.marks.includes('code'))" :aria-pressed="at.marks.includes('code')" :disabled="at.block === 'pre'" :class="BUTTON" :aria-label="t.vault_editor_code" :title="t.vault_editor_code" @mousedown.prevent @click="run('code')" />
        <span class="w-px h-6 mx-1 shrink-0 bg-accented" aria-hidden="true" />
        <UButton id="f-link" icon="i-lucide-link" v-bind="look(link !== null)" :aria-expanded="link !== null" :class="BUTTON" :aria-label="t.kb_link" :title="t.kb_link" @mousedown.prevent @click="toggleLink" />
        <UButton data-command="image" icon="i-lucide-image" color="neutral" variant="ghost" :class="BUTTON" :aria-label="t.kb_image" :title="t.kb_image" @mousedown.prevent @click="picker.click()" />
        <span class="w-px h-6 mx-1 shrink-0 bg-accented" aria-hidden="true" />
        <UDropdownMenu :items="menu(alignments, at.align, value => run('align', value))" :content="{ align: 'start', ...closed }" size="xl" :disabled="at.block === 'pre'">
          <UButton id="f-align" :icon="align.icon" v-bind="look(at.align !== 'left')" :disabled="at.block === 'pre'" :class="BUTTON" :aria-label="t.vault_editor_align" :title="t.vault_editor_align" />
        </UDropdownMenu>
        <UButton data-command="clear" icon="i-lucide-remove-formatting" color="neutral" variant="ghost" :class="BUTTON" :aria-label="t.vault_editor_clear" :title="t.vault_editor_clear" @mousedown.prevent @click="run('clear')" />
        <slot />
      </template>
      <input id="f-images" ref="picker" type="file" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden :aria-label="t.kb_image" @change="choose">
    </div>
    <slot name="end" />
  </div>
  <div v-if="link && active" id="f-link-form" class="flex flex-wrap items-center gap-2 border-t border-default p-2" @keydown.enter.prevent="saveLink">
    <UInput id="f-address" v-model="link.address" size="lg" class="flex-1 min-w-48" autofocus autocomplete="off" inputmode="url" placeholder="https://" :aria-label="t.kb_link_address" :color="link.wrong ? 'error' : 'primary'" :aria-invalid="link.wrong" @keydown.esc.stop="link = null" />
    <UButton id="f-link-ok" size="lg" class="min-h-11" @click="saveLink">{{ link.present && !link.address.trim() ? t.delete : t.kb_link }}</UButton>
    <p v-if="link.wrong" role="alert" class="w-full text-sm text-error">{{ t.kb_link_wrong }}</p>
  </div>
</template>
