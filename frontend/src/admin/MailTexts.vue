<script setup>
// What each email says, with what somebody would receive beside it.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Box from './Box.vue'
import { fill } from './flow.js'
import { missingTokens, templateReset, toLines, toStored } from './server.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // Text to open: {id}, null for the first one
  first: { type: Object, default: null }
})
const { state, flow } = props
const t = props.config.texts
const toast = useToast()
const HANDLER = 'sources/emails_templates.queries.php'

const list = ref(null)
const language = ref('')
const text = ref(null)
const subject = ref('')
const body = ref('')
const preview = ref(null)
const removing = ref(false)
const reset = computed(() => text.value && templateReset(text.value, t))
const isChanged = computed(() => text.value !== null && (subject.value !== text.value.subject || body.value !== toLines(text.value.body)))
const missing = computed(() => text.value === null ? [] : missingTokens(body.value, text.value.required_tokens))
const isOff = computed(() => !state.pages.emails.rules.find(({ id }) => id === 'custom').on)
const sent = () => ({ template: text.value.template, language: text.value.language, subject: subject.value, body: toStored(body.value) })

let listed = 0
const load = async () => {
  const turn = ++listed
  const answer = await flow.read('load_templates_list', { language: language.value }, HANDLER)
  if (!answer || turn !== listed) return
  list.value = answer
  language.value = answer.language
}
// An answer that comes late never covers a newer one
let asked = 0
const look = async () => {
  if (text.value === null || (body.value === '' && subject.value === '')) return
  const turn = ++asked
  const answer = await flow.read('preview_template', sent(), HANDLER)
  if (answer && turn === asked) preview.value = answer
}
let timer
watch([text, subject, body], () => {
  ++asked
  window.clearTimeout(timer)
  if (text.value) timer = window.setTimeout(look, 400)
})
onBeforeUnmount(() => window.clearTimeout(timer))
// What to do once the text that is not saved is given up
const next = ref(null)
const isAsking = computed({ get: () => next.value !== null, set: value => { if (!value) next.value = null } })
const leaveFor = action => { if (isChanged.value) next.value = action; else action() }
const giveUp = () => { const action = next.value; next.value = null; action() }
let selected
let opened = 0
const open = async id => {
  const turn = ++opened
  selected = id
  removing.value = false
  // The same email read again stays on screen meanwhile
  if (text.value?.template !== id || text.value.language !== language.value) {
    text.value = null
    preview.value = null
  }
  const answer = await flow.read('get_template', { template: id, language: language.value }, HANDLER)
  if (!answer || turn !== opened) return
  text.value = answer
  subject.value = answer.subject
  body.value = toLines(answer.body)
}
const choose = id => leaveFor(() => open(id))
const languages = computed(() => (list.value?.languages ?? []).map(entry => typeof entry === 'string' ? { value: entry, label: entry } : { value: entry.name, label: entry.label ?? entry.name }))
const languageLabel = computed(() => languages.value.find(entry => entry.value === language.value)?.label ?? language.value)
const speak = name => leaveFor(() => {
  language.value = name
  load()
  if (selected) open(selected)
})

const area = ref(null)
const insert = async token => {
  const input = area.value.textareaRef
  const at = input.selectionStart
  body.value = body.value.slice(0, at) + token + body.value.slice(input.selectionEnd)
  await nextTick()
  input.focus()
  input.setSelectionRange(at + token.length, at + token.length)
}
// A late save or removal must not reopen an email the administrator has left.
const refresh = current => {
  if (current.language === language.value) load()
  if (current === text.value) open(current.template)
}
const save = async () => {
  const current = text.value
  if (!await flow.askFormer('save_template', sent(), {}, HANDLER)) return
  props.done(fill(t.pilot_saved, { name: current.label }), null)
  refresh(current)
}
const restore = async () => {
  const current = text.value
  if (!removing.value || !current?.customized || isChanged.value) return
  const answer = await flow.askFormer('reset_template', { template: current.template, language: current.language }, {}, HANDLER)
  if (!answer) return
  if (answer.changed) props.done(answer.message, null)
  else toast.add({ title: answer.message, icon: 'i-lucide-info' })
  refresh(current)
}
const sendMe = async () => {
  const answer = await flow.askFormer('send_test_template', sent(), {}, HANDLER)
  if (answer) props.done(fill(t.pilot_mail_tried, { mail: answer.recipient }), null)
}
const cancel = () => { subject.value = text.value.subject; body.value = toLines(text.value.body) }

onMounted(async () => {
  await load()
  const first = props.first ?? Object.values(list.value?.groups ?? {})[0]?.[0]
  if (first) await open(first.id)
})
watch(() => props.first, first => { if (first) choose(first.id) })
</script>

<template>
  <p v-if="isOff" id="texts-off" class="rounded-xl bg-warning/15 p-4 text-highlighted flex gap-3"><UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-warning" />{{ t.pilot_texts_off }}</p>
  <div v-if="list" class="grid grid-cols-1 @4xl:grid-cols-[17rem_minmax(0,1fr)] gap-5 items-start">
    <div class="space-y-3 min-w-0">
      <USelect id="texts-language" :model-value="language" value-key="value" :items="languages" size="xl" class="w-full" :aria-label="t.language" @update:model-value="speak" />
      <nav id="texts" class="@4xl:max-h-[70dvh] @max-4xl:max-h-60 overflow-y-auto rounded-2xl border border-default bg-default p-2" :aria-label="t.pilot_mail_tab_texts">
        <div v-for="(entries, group) in list.groups" :key="group" class="mb-2">
          <h3 class="px-3 pt-2 text-sm font-medium text-muted">{{ t['emails_templates_group_' + group] ?? group }}</h3>
          <ul><li v-for="entry in entries" :key="entry.id"><button :id="'text-' + entry.id" type="button" class="w-full min-h-11 px-3 py-1.5 rounded-lg text-start cursor-pointer" :class="text?.template === entry.id ? 'bg-primary text-inverted font-semibold' : 'hover:bg-elevated text-highlighted'" :aria-pressed="text?.template === entry.id" @click="choose(entry.id)">{{ entry.label }}<span v-if="entry.customized" class="block text-sm font-normal">{{ t.pilot_text_own }}</span></button></li></ul>
        </div>
      </nav>
    </div>
    <div v-if="text" class="min-w-0 grid grid-cols-1 @5xl:grid-cols-2 gap-5 items-start">
      <Box :title="text.label">
        <p class="text-sm text-muted">{{ text.description }}</p>
        <p v-if="reset.notice" id="text-inherited" role="status" class="mt-4 rounded-xl bg-elevated p-4 text-highlighted">{{ reset.notice }} {{ t.emails_templates_inherited_help }}</p>
        <form class="mt-4 space-y-4" @submit.prevent="save">
          <UFormField v-if="text.subject_key" :label="t.pilot_text_subject" :help="text.shared_subject_with.length ? t.pilot_text_shared : ''"><UInput id="mail-subject" v-model="subject" size="xl" class="w-full" /></UFormField>
          <UFormField :label="t.pilot_text_body" :help="t.pilot_text_tags"><UTextarea id="mail-body" ref="area" v-model="body" size="xl" :rows="9" autoresize :maxrows="22" class="w-full" /></UFormField>
          <div v-if="text.tokens.length" class="flex flex-wrap gap-2"><UButton v-for="token in text.tokens" :key="token" size="lg" color="neutral" variant="soft" icon="i-lucide-plus" :aria-label="fill(t.pilot_text_insert, { token })" @click="insert(token)">{{ token.replaceAll('#', '') }}</UButton></div>
          <p v-if="missing.length" id="text-missing" class="text-error">{{ fill(t.pilot_text_missing, { tokens: missing.join(', ') }) }}</p>
          <div class="flex flex-wrap gap-2">
            <UButton id="save-text" type="submit" size="xl" icon="i-lucide-check" :disabled="!isChanged || missing.length > 0" :loading="state.busy === 'save_template'">{{ t.pilot_save }}</UButton>
            <UButton v-if="isChanged" id="cancel-text" size="xl" color="neutral" variant="ghost" @click="cancel">{{ t.pilot_draft_cancel }}</UButton>
            <UButton v-else-if="text.customized" id="reset-text" size="xl" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="removing = true">{{ t.emails_templates_reset }}</UButton>
            <UButton id="send-text" size="xl" color="neutral" variant="outline" icon="i-lucide-send" :disabled="state.busy !== '' || !state.pages.emails.isSet || !state.pages.emails.me" @click="sendMe">{{ t.pilot_text_send }}</UButton>
          </div>
        </form>
      </Box>
      <section v-if="preview" id="preview" :aria-label="t.pilot_text_preview" class="rounded-2xl bg-elevated p-4 sm:p-6">
        <p class="text-sm text-muted mb-3">{{ t.pilot_text_preview }}</p>
        <article class="rounded-xl bg-default p-5 shadow-md">
          <h3 v-if="preview.subject" class="font-bold text-lg text-highlighted break-words">{{ preview.subject }}</h3>
          <!-- Written by hand: nothing runs in it, and nothing leaves it -->
          <iframe class="mt-3 w-full h-96 rounded-lg bg-white" sandbox="" :srcdoc="`<base target=_blank><body style='font:16px/1.5 sans-serif;color:#222;margin:12px;overflow-wrap:anywhere'>${preview.body}`" :title="t.pilot_text_preview" />
        </article>
      </section>
    </div>
    <UModal v-if="text" v-model:open="removing" :description="t.emails_templates_reset_confirm">
      <template #title><DialogTitle icon="i-lucide-undo-2" tone="warning">{{ t.emails_templates_reset }}</DialogTitle></template>
      <template #body>
        <div class="space-y-3">
          <p class="font-semibold text-highlighted">{{ text.label }} — {{ languageLabel }}</p>
          <p>{{ t.emails_templates_after_reset }}</p>
          <ul>
            <li v-if="reset.subject"><strong>{{ t.pilot_text_subject }}</strong> — {{ reset.subject }}</li>
            <li><strong>{{ t.pilot_text_body }}</strong> — {{ reset.body }}</li>
          </ul>
          <p v-if="text.language === 'english'" class="text-warning">{{ t.emails_templates_reset_english }}</p>
          <p v-if="reset.shared.length" class="text-warning">{{ t.emails_templates_shared_subject }} {{ reset.shared.join(', ') }}</p>
        </div>
      </template>
      <template #footer>
        <UButton id="reset-confirm" size="xl" color="error" :loading="state.busy === 'reset_template'" @click="restore">{{ t.emails_templates_reset }}</UButton>
        <UButton size="xl" color="neutral" variant="outline" @click="removing = false">{{ t.pilot_draft_cancel }}</UButton>
      </template>
    </UModal>
    <UModal v-model:open="isAsking" :description="t.pilot_text_lose">
      <template #title><DialogTitle icon="i-lucide-file-pen-line" tone="warning">{{ t.pilot_text_unsaved }}</DialogTitle></template>
      <template #footer><UButton id="give-up" size="xl" @click="giveUp">{{ t.pilot_text_leave }}</UButton><UButton size="xl" color="neutral" variant="outline" @click="isAsking = false">{{ t.pilot_text_stay }}</UButton></template>
    </UModal>
  </div>
</template>
