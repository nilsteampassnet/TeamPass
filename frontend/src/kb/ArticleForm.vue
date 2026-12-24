<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import ArticleEditor from './ArticleEditor.vue'
import { LIMITS, categoriesOf, isDirty } from './flow.js'
import { sizeText } from '../shared/text.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  notify: { type: Function, required: true }
})
const { config, flow } = props
const t = config.texts
const form = computed(() => props.state.form)
const dirty = computed(() => isDirty(form.value))

const editor = ref(null)
const changed = () => {
  form.value.textChanged = true
  delete form.value.errors.content
}
onMounted(() => { props.shell.readContent = () => editor.value.read() })
onBeforeUnmount(() => { props.shell.readContent = null })

const categories = computed(() => [...new Set([
  ...categoriesOf(props.state.entries).filter(({ id }) => id > 0).map(({ label }) => label), ...form.value.categories
])])

// ---- items
const term = ref('')
const found = ref([])
const searching = ref(false)
let timer = null
let turn = 0
const search = value => {
  term.value = value
  clearTimeout(timer)
  searching.value = true
  timer = setTimeout(async () => {
    const own = ++turn
    const items = await flow.searchItems(value.trim())
    if (own === turn) {
      found.value = items
      searching.value = false
    }
  }, 250)
}
onBeforeUnmount(() => clearTimeout(timer))
// Typing opens the list too: what is typed stays
const opened = open => { if (open) search(term.value) }

// ---- files
const picker = ref(null)
const over = ref(false)
const accept = config.settings.fileTypes?.map(type => '.' + type).join() ?? undefined
const choose = event => {
  flow.addFiles([...event.target.files])
  event.target.value = ''
}
const drop = event => {
  over.value = false
  flow.addFiles([...event.dataTransfer.files])
}
</script>

<template>
  <form id="article-form" class="flex-1 min-h-0 flex flex-col" autocomplete="off" novalidate @submit.prevent="flow.save()">
    <div class="shrink-0 border-b border-default bg-default">
      <div class="max-w-5xl mx-auto flex items-center gap-2 px-4 sm:px-6 py-2">
        <h1 class="flex-1 min-w-0 text-lg font-bold text-highlighted leading-tight">
          <span class="block truncate">{{ form.isNew ? t.kb_add_entry : t.kb_edit_entry }}</span>
          <span v-if="dirty" id="unsaved" class="block text-sm font-normal text-muted truncate">{{ t.item_form_unsaved_changes }}</span>
        </h1>
        <UButton id="cancel" color="neutral" variant="ghost" size="lg" class="min-h-11" :disabled="form.saving" @click="flow.leave()">{{ t.cancel }}</UButton>
        <UButton id="save" type="submit" size="lg" class="min-h-11" icon="i-lucide-check" :loading="form.saving" :disabled="form.loading">{{ t.save }}</UButton>
      </div>
    </div>

    <LoadingBones v-if="form.loading" id="form-bones" class="w-full max-w-5xl mx-auto px-4 sm:px-6 py-5" shape="form" :count="3" :label="t.loading" />
    <div v-else class="flex-1 min-h-0 overflow-y-auto">
      <div class="max-w-5xl mx-auto px-4 sm:px-6 py-5 space-y-5">
        <UAlert v-if="form.problem" id="form-problem" role="alert" color="error" variant="subtle" icon="i-lucide-circle-alert" :title="form.problem" :ui="{ title: 'text-highlighted whitespace-pre-line' }" />

        <div class="grid gap-5 sm:grid-cols-[2fr_1fr]">
          <UFormField :label="t.label" :error="form.errors.label" required>
            <UInput id="f-label" v-model="form.values.label" size="xl" class="w-full" :maxlength="LIMITS.label" :autofocus="form.isNew" />
          </UFormField>
          <UFormField :label="t.category" :error="form.errors.category" required>
            <UInputMenu id="f-category" v-model="form.values.category" mode="autocomplete" open-on-focus :items="categories" size="xl" class="w-full" :maxlength="LIMITS.category" :placeholder="t.kb_category_placeholder"><template #empty>{{ t.vault_no_choice }}</template></UInputMenu>
          </UFormField>
        </div>

        <div>
          <p id="f-content-label" class="mb-1 text-sm font-medium text-default">{{ t.description }}<span class="ms-0.5 text-error" aria-hidden="true">*</span></p>
          <ArticleEditor ref="editor" :texts="t" labelledby="f-content-label" :html="form.html" :limits="config.settings.images" :invalid="Boolean(form.errors.content)" :notify="notify" @changed="changed" />
          <p v-if="form.errors.content" id="f-content-error" role="alert" class="mt-2 text-sm text-error">{{ form.errors.content }}</p>
        </div>

        <UFormField :label="t.kb_associated_items">
          <UInputMenu id="f-items" v-model="form.values.items" multiple ignore-filter open-on-click by="id" label-key="label" :items="found" :search-term="term" :loading="searching" size="xl" class="w-full" :placeholder="t.kb_search_items_placeholder" @update:search-term="search" @update:open="opened"><template #empty>{{ searching ? t.loading : t.vault_no_choice }}</template></UInputMenu>
        </UFormField>

        <section class="space-y-2">
          <h2 id="f-files-label" class="text-sm font-medium">{{ t.attached_files }}</h2>
          <ul v-if="form.files.length || form.uploads.length" id="f-files" class="space-y-2">
            <li v-for="file in form.files" :key="file.id" :data-file="file.id" class="flex items-center gap-3 rounded-lg border border-default ps-3 py-1">
              <UIcon name="i-lucide-paperclip" class="size-5 shrink-0 text-muted" />
              <span class="flex-1 min-w-0"><span class="block truncate" :title="file.name">{{ file.name }}</span><span class="text-sm text-muted">{{ sizeText(file.size) }}</span></span>
              <UButton icon="i-lucide-trash-2" color="error" variant="ghost" class="size-11 justify-center" :disabled="form.saving || form.lockLost" :aria-label="`${t.delete} : ${file.name}`" :title="t.delete" @click="flow.askDeletion('file', file.id)" />
            </li>
            <li v-for="(file, index) in form.uploads" :key="'new' + index" data-upload class="flex items-center gap-3 rounded-lg border border-default ps-3 py-1">
              <UIcon :name="file.failed ? 'i-lucide-circle-alert' : 'i-lucide-file-up'" class="size-5 shrink-0" :class="file.failed ? 'text-error' : 'text-muted'" />
              <span class="flex-1 min-w-0" aria-live="polite">
                <span class="block truncate" :title="file.name">{{ file.name }}</span>
                <span class="block text-sm" :class="file.failed ? 'text-error' : 'text-muted'">{{ file.failed || `${sizeText(file.size)}, ${t.kb_file_sent_on_save}` }}</span>
                <UProgress v-if="file.sending" size="sm" class="my-1" :aria-label="file.name" />
              </span>
              <UButton icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :disabled="form.saving" :aria-label="`${t.item_attachments_remove_pending} : ${file.name}`" @click="flow.removeUpload(file)" />
            </li>
          </ul>
          <button
            id="f-drop" type="button" class="w-full rounded-lg border border-dashed p-5 text-center text-muted cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary"
            :class="over ? 'border-primary bg-primary/10' : 'border-accented'" @click="picker.click()" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop"
          >
            <UIcon name="i-lucide-upload" class="size-6 mx-auto" />
            <span class="block">{{ t.item_attachments_drop_hint }}</span>
          </button>
          <input id="f-picker" ref="picker" type="file" multiple hidden :accept="accept" aria-labelledby="f-files-label" @change="choose">
        </section>

        <section class="space-y-4 pb-6">
          <USwitch id="f-everyone" v-model="form.values.everyone" size="lg" :label="t.kb_anyone_can_modify_help" />
          <USwitch id="f-comments" v-model="form.values.comments" size="lg" :label="t.kb_allow_comments" :description="t.kb_allow_comments_help" />
        </section>
      </div>
    </div>
  </form>
</template>
