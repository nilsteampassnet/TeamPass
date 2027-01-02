<script setup>
// Record of somebody: who it is, what the account opens, how it comes in, what it did, and its departure.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DraftBar from './DraftBar.vue'
import RecordAccess from './RecordAccess.vue'
import RecordActivity from './RecordActivity.vue'
import RecordLeave from './RecordLeave.vue'
import RecordSignIn from './RecordSignIn.vue'
import { fill } from './flow.js'
import { accountSigns, count } from './pages.js'
import { cardOf, changedCard, openedBy } from './people.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  page: { type: Object, required: true },
  person: { type: Object, required: true },
  names: { type: Object, required: true },
  // Folders and rights, null until they are read
  access: { type: Object, default: null },
  // When it was last seen, in words
  seen: { type: String, required: true },
  initials: { type: String, required: true },
  change: { type: Function, required: true },
  done: { type: Function, required: true }
})
const emit = defineEmits(['back'])
const { state, flow } = props
const t = props.config.texts
const language = document.documentElement.lang || undefined

const isMe = computed(() => props.person.id === props.config.user.id)
const tab = defineModel('tab', { type: String, default: 'access' })
const tabs = computed(() => ['access', 'signin', 'activity', 'leave'].filter(id => (id !== 'leave' || !isMe.value) && (!props.page.readOnly || ['access', 'activity'].includes(id))).map(id => ({ id, name: t['pilot_tab_' + id] })))
if (!tabs.value.some(({ id }) => id === tab.value)) tab.value = 'access'

const sheet = ref(null)
const read = async () => { sheet.value = await flow.readAccount(props.person.id) ?? sheet.value }
onMounted(read)
// The keys are prepared by the background tasks
const watching = window.setInterval(() => { if (props.person.working) { read(); if (!state.writing) flow.refresh() } }, 10000)

// ---- what is written, and not applied yet
const draft = ref(cardOf(props.person))
const changes = computed(() => changedCard(props.person, draft.value))
const isIdentity = ref(false)
watch(() => changes.value.count, n => { state.writing = n > 0 })
// Changed elsewhere meanwhile, the record starts again from what is there; what the sheet
// says of the account (may it be shared?) follows its kind
watch(() => JSON.stringify(cardOf(props.person)), () => { draft.value = cardOf(props.person); read() })
onBeforeUnmount(() => {
  window.clearInterval(watching)
  state.writing = false
})
const opened = computed(() => props.access ? openedBy(props.access, props.person, draft.value) : [])
const effect = computed(() => {
  const moved = opened.value.filter(({ was, right }) => was !== right)
  const opens = moved.filter(({ was }) => !was).length
  const closes = moved.filter(({ right }) => !right).length
  const others = moved.length - opens - closes
  return [opens && count(t, 'pilot_effect_opens', opens), closes && count(t, 'pilot_effect_closes', closes), others && count(t, 'pilot_effect_changes', others)].filter(Boolean).join(', ') || t.pilot_effect_none
})
const cancel = () => {
  draft.value = cardOf(props.person)
  isIdentity.value = false
}
const save = async () => {
  const { card, roles } = changes.value
  const { id, name } = props.person
  const answer = await flow.changePeople([id], { card, roles })
  if (!answer) return
  isIdentity.value = false
  // In the new state of the page, unless the account left the list
  draft.value = cardOf(props.page.people.find(person => person.id === id) ?? props.person)
  props.done(fill(t.pilot_did_card, { who: name }), answer.batch, answer.batch ? undefined : '')
}
const fields = [['first', t.pilot_first_name, 'text'], ['last', t.pilot_last_name, 'text'], ['login', t.pilot_login, 'text'], ['mail', t.pilot_mail, 'email']]
const valid = computed(() => draft.value.login.trim() !== '' && /^\S+@\S+$/.test(draft.value.mail.trim()))
const canSave = computed(() => valid.value || !['login', 'mail'].some(name => name in changes.value.card))
const hour = seconds => new Date(seconds * 1000).toLocaleTimeString(language, { timeStyle: 'short' })
</script>

<template>
  <div id="record" class="min-w-0 space-y-5">
    <header class="rounded-2xl border border-default bg-default px-5 pt-5 space-y-4">
      <UButton id="back-list" icon="i-lucide-chevron-left" size="lg" color="neutral" variant="ghost" class="-ms-3 @4xl:hidden" @click="emit('back')">{{ t.pilot_all_accounts }}</UButton>
      <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
        <span class="grid place-items-center size-16 shrink-0 rounded-full bg-(--tint) text-primary font-bold text-xl" aria-hidden="true">{{ initials }}</span>
        <div class="flex-1 basis-60 min-w-0">
          <div class="flex flex-wrap items-center gap-2"><h2 id="record-name" class="text-2xl font-bold text-highlighted break-words outline-none" tabindex="-1">{{ person.name }}</h2><UBadge v-for="sign in accountSigns(person, page.hasFactor)" :key="sign.id" :color="sign.color" variant="soft" size="lg">{{ sign.id === 'asleep' ? count(t, 'pilot_sign_asleep', person.away) : t['pilot_sign_' + sign.id] }}</UBadge></div>
          <p class="text-muted break-words">{{ [person.login, person.mail, seen].filter(Boolean).join(', ') }}</p>
        </div>
        <UButton v-if="!page.readOnly" id="edit-identity" size="xl" color="neutral" variant="outline" icon="i-lucide-pencil" :aria-expanded="isIdentity" @click="isIdentity = !isIdentity">{{ t.pilot_identity_edit }}</UButton>
        <UButton v-if="!isMe && person.state === 'off' && page.can.close" id="reopen" size="xl" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="change([person], 'open')">{{ t.pilot_turn_on }}</UButton>
      </div>
      <div v-if="isIdentity" id="identity" class="grid sm:grid-cols-2 gap-4">
        <UFormField v-for="[name, label, type] in fields" :key="name" :label="label"><UInput :id="'edit-' + name" v-model="draft[name]" :type="type" size="xl" class="w-full" autocomplete="off" /></UFormField>
        <p v-if="person.auth !== 'local'" class="sm:col-span-2 text-sm">{{ t.pilot_identity_directory }}</p>
      </div>
      <div v-if="person.locked && !page.readOnly" class="flex flex-wrap items-center gap-3 rounded-xl bg-error/12 px-4 py-3"><p class="flex-1 basis-60 text-highlighted">{{ person.opensAt ? fill(t.pilot_locked_until, { when: hour(person.opensAt) }) : t.pilot_locked_help }}</p><UButton id="unlock" size="xl" icon="i-lucide-lock-open" :loading="state.busy !== ''" @click="change([person], 'unlock')">{{ t.pilot_unlock }}</UButton></div>
      <div v-if="person.working" class="flex items-center gap-3 rounded-xl bg-warning/12 px-4 py-3 text-highlighted" role="status"><UIcon name="i-lucide-clock" class="size-5" /><p>{{ sheet?.keys ? fill(t.pilot_working_steps, { done: sheet.keys.done, steps: sheet.keys.steps }) : t.pilot_working }}</p></div>
      <div role="tablist" :aria-label="person.name" class="flex gap-1 overflow-x-auto -mx-2">
        <button v-for="entry in tabs" :id="'tab-' + entry.id" :key="entry.id" type="button" role="tab" :aria-selected="tab === entry.id" aria-controls="record-panel" class="min-h-12 px-3 border-b-3 font-semibold whitespace-nowrap cursor-pointer" :class="tab === entry.id ? 'border-primary text-primary' : 'border-transparent text-muted hover:text-highlighted'" @click="tab = entry.id">{{ entry.name }}</button>
      </div>
    </header>
    <div id="record-panel" role="tabpanel" :aria-labelledby="'tab-' + tab">
      <fieldset v-if="tab === 'access'" :disabled="page.readOnly"><RecordAccess v-model="draft" :config="config" :page="page" :person="person" :names="names" :access="access" :opened="opened" :is-me="isMe" @eyes="flow.go('rights', { eyes: person.id })" /></fieldset>
      <RecordSignIn v-else-if="tab === 'signin'" :config="config" :state="state" :flow="flow" :page="page" :person="person" :sheet="sheet" :change="change" :done="done" :is-me="isMe" @read="read" />
      <RecordActivity v-else-if="tab === 'activity'" :config="config" :flow="flow" :person="person" />
      <RecordLeave v-else :config="config" :state="state" :flow="flow" :page="page" :person="person" :access="access" :change="change" :done="done" />
    </div>
    <DraftBar v-if="changes.count" id="record" class="rounded-2xl border" :texts="t" :title="count(t, 'pilot_changes', changes.count)" :busy="state.busy !== ''" @cancel="cancel" @apply="canSave && save()">{{ canSave ? effect : t.pilot_identity_missing }}</DraftBar>
  </div>
</template>
