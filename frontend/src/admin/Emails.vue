<script setup>
// The way of an email, step by step, and what it says.
import { computed, onMounted, ref, watch } from 'vue'
import Box from './Box.vue'
import Fields from './Fields.vue'
import MailTexts from './MailTexts.vue'
import Path from './Path.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { changedFields, count, fieldsOf } from './pages.js'
import { mailFields, mailProfile } from './server.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'emails'
const ICONS = { queue: 'i-lucide-inbox', server: 'i-lucide-server', login: 'i-lucide-key-round', box: 'i-lucide-mail-check' }
const language = document.documentElement.lang || undefined
const when = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'short', timeStyle: 'short' })

const page = computed(() => state.pages[VIEW])
const tab = ref(new URLSearchParams(window.location.search).get('page') === 'emails_templates' ? 'texts' : 'send')
const chosen = ref(page.value.isSet ? 'queue' : 'server')
// What the return from Google left is told once by the server: kept while the page is open
const told = ref(page.value.told)

// ---- what is typed
const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const all = computed(() => fieldsOf(page.value))
const changed = computed(() => changedFields(all.value, draft.value))
const isChanged = computed(() => Object.keys(changed.value).length > 0)
const value = id => draft.value[id] ?? all.value.find(field => field.id === id).value
const shown = step => mailFields(page.value.fields[step], value('email_transport'), value('email_smtp_auth_mode'))
const save = async () => {
  const answer = await flow.askFormer('save', { revision: page.value.revision, profile: mailProfile(all.value, draft.value) }, {}, 'sources/emails_transport.queries.php')
  if (!answer) return
  draft.value = {}
  // Google asks for its own consent, then comes back here
  if (answer.authorization_url) window.location.assign(answer.authorization_url)
  else props.done(t.pilot_mail_saved, null)
}

// ---- around the emails: settings of their own, saved apart
const around = ref({})
const aroundChanged = computed(() => changedFields(page.value.around, around.value))
const saveAround = async () => {
  const kept = draft.value
  const answer = await flow.writeFields(VIEW, aroundChanged.value)
  if (!answer) return
  around.value = {}
  // What is typed on the way of the emails still waits
  draft.value = kept
  props.done(t.pilot_fields_saved, answer.batch)
}

// ---- a trial: the server answers for the whole way at once
const tried = ref(null)
const test = async () => {
  tab.value = 'send'
  tried.value = null
  if (isChanged.value) return
  tried.value = await flow.tryMail()
}
watch(changed, () => { tried.value = null })
const name = id => { const field = all.value.find(entry => entry.id === id); return field.choices.find(choice => choice.id === field.value)?.name ?? field.value }
const LINES = {
  queue: () => page.value.waiting === 0 ? t.pilot_mail_queue_empty : count(t, 'pilot_mail_queue', page.value.waiting),
  server: () => all.value.find(({ id }) => id === 'email_transport').value === 'smtp' ? name('email_smtp_server') : name('email_transport'),
  login: () => all.value.find(({ id }) => id === 'email_transport').value === 'smtp' ? name('email_auth_username') || name('email_smtp_auth_mode') : name('email_microsoft_client_id') || name('email_google_client_id'),
  box: () => name('email_from')
}
const steps = computed(() => Object.keys(ICONS).map(id => ({
  id, icon: ICONS[id], name: t['pilot_mail_' + id], line: LINES[id]() || t.pilot_path_empty,
  state: tried.value?.fine ? 'good' : tried.value && id === 'server' ? 'act' : id === 'queue' && page.value.stuck.length ? 'watch' : '',
  draft: id !== 'queue' && page.value.fields[id].some(field => changed.value[field.id] !== undefined)
})))
const forget = async mail => {
  if (await flow.askFormer('task_delete', null, { id: mail.id }, 'sources/utilities.queries.php')) props.done(t.pilot_mail_forgotten, null)
}

// Text to open among the others
const first = ref(null)
const wish = () => {
  if (!state.wish) return
  if (state.wish.test) test()
  const { line, text } = state.wish
  if (state.wish.texts || text) tab.value = 'texts'
  if (text) first.value = { id: text }
  if (line) {
    tab.value = 'send'
    chosen.value = Object.keys(page.value.fields).find(step => page.value.fields[step].some(({ id }) => id === line)) ?? chosen.value
  }
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-wrap gap-2" role="group" :aria-label="t.pilot_topic_emails">
      <button v-for="id in ['send', 'texts']" :id="'mail-' + id" :key="id" type="button" class="min-h-11 rounded-full border px-4 font-medium cursor-pointer" :class="tab === id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="tab === id" @click="tab = id">{{ t['pilot_mail_tab_' + id] }}</button>
    </div>
    <template v-if="tab === 'send'">
      <p v-if="told" id="mail-told" class="rounded-xl p-4 flex gap-3 text-highlighted" :class="told === 'success' ? 'bg-success/12' : 'bg-error/10'" role="status"><UIcon :name="told === 'success' ? 'i-lucide-check' : 'i-lucide-triangle-alert'" class="size-6 shrink-0" :class="told === 'success' ? 'text-success' : 'text-error'" />{{ told === 'success' ? t.email_google_authorized : t.email_profile_save_failed }}</p>
      <Box :title="t.pilot_mail_way" :note="count(t, 'pilot_mail_sent', page.sent)">
        <template #tools><UButton id="mail-test" size="lg" icon="i-lucide-send" :loading="state.busy === 'admin_email_test_configuration'" :disabled="!page.isSet || isChanged || !page.me" :title="fill(t.pilot_mail_test_to, { mail: page.me })" @click="test">{{ t.pilot_mail_test }}</UButton></template>
        <Path v-model="chosen" :steps="steps" :label="t.pilot_mail_way" :draft-label="t.pilot_draft_waits" />
        <div v-if="tried" id="mail-tried" class="mb-4 rounded-xl p-4" :class="tried.fine ? 'bg-success/12' : 'bg-error/10'" role="status">
          <p class="font-semibold text-highlighted">{{ tried.fine ? fill(t.pilot_mail_tried, { mail: tried.mail }) : t.pilot_mail_refused }}</p>
          <p v-if="tried.why" class="break-words">{{ tried.why }}</p>
          <details v-if="tried.trace" class="mt-2"><summary class="cursor-pointer font-medium">{{ t.pilot_mail_trace }}</summary><pre class="mt-2 text-sm whitespace-pre-wrap break-all max-h-72 overflow-y-auto">{{ tried.trace }}</pre></details>
        </div>
        <div class="mt-2 pt-5 border-t border-default space-y-4">
          <template v-if="chosen === 'queue'">
            <p v-if="!page.stuck.length">{{ t.pilot_mail_queue_help }}</p>
            <ul v-else id="stuck" class="divide-y divide-default">
              <li v-for="mail in page.stuck" :key="mail.id" class="py-2 flex items-start gap-3"><UIcon :name="mail.failed ? 'i-lucide-x' : 'i-lucide-hourglass'" class="size-5 mt-0.5 shrink-0" :class="mail.failed ? 'text-error' : 'text-warning'" /><span class="flex-1 min-w-0"><span class="block text-highlighted">{{ when(mail.at) }}, {{ mail.failed ? t.pilot_mail_given_up : t.pilot_mail_tried_again }}</span><span class="block text-sm text-muted break-words">{{ mail.why }}</span></span><UButton size="lg" color="neutral" variant="ghost" icon="i-lucide-trash-2" :disabled="state.busy !== ''" :aria-label="t.pilot_mail_forget" :title="t.pilot_mail_forget" @click="forget(mail)" /></li>
            </ul>
          </template>
          <Fields v-if="chosen !== 'queue' || isChanged" v-model="draft" :texts="t" :fields="chosen === 'queue' ? [] : shown(chosen)" :changed="isChanged" :busy="state.busy === 'save'" @save="save" @cancel="draft = {}" />
          <div v-if="chosen === 'login' && value('email_transport') === 'gmail_api' && page.callback"><p class="font-medium text-highlighted">{{ t.pilot_callback }}</p><code class="break-all">{{ page.callback }}</code><p class="mt-1 text-sm text-muted">{{ t.pilot_mail_google }}</p></div>
        </div>
      </Box>
      <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
      <Box :title="t.pilot_mail_around"><Fields v-model="around" :texts="t" :fields="page.around" :changed="Object.keys(aroundChanged).length > 0" :busy="state.busy === 'pilot_fields'" @save="saveAround" @cancel="around = {}" /></Box>
    </template>
    <MailTexts v-else :first="first" :config="config" :state="state" :flow="flow" :done="done" />
  </div>
</template>
