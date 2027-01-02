<script setup>
// The front door as people meet it: each step holds its rules, and shows what one person would live with the draft.
import { computed, onMounted, ref, watch } from 'vue'
import Fields from './Fields.vue'
import Path from './Path.vue'
import Rules from './Rules.vue'
import Sure from './Sure.vue'
import { fill } from './flow.js'
import { METHODS, askedFactor, changedFields, changedRules, count, drafted, fieldsOf, questionsOf } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'signin'

const page = computed(() => state.pages[VIEW])
const now = computed(() => drafted(page.value.rules, {}))
const next = computed(() => drafted(page.value.rules, state.rules[VIEW]))
const changed = computed(() => changedRules(page.value.rules, state.rules[VIEW]))
const names = computed(() => Object.fromEntries(page.value.roles.map(({ id, name }) => [id, name])))

const chosen = ref('factor')
// Method => its fields were unfolded, or folded, by hand
const unfolded = ref({})
// The step that holds the rule asked for
const wish = () => {
  const line = state.wish?.line
  const part = Object.keys(page.value.fields).find(part => page.value.fields[part].some(({ id }) => id === line))
  const step = page.value.rules.find(({ id }) => id === line)?.at ?? (METHODS.includes(part) ? 'factor' : part)
  if (METHODS.includes(part)) unfolded.value[part] = true
  if (step) chosen.value = step
  state.wish = null
}
watch(() => state.wish, now => { if (now) wish() })
onMounted(wish)

// ---- what is typed
const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const typed = computed(() => changedFields(fieldsOf(page.value), draft.value))
const held = part => page.value.fields[part] ?? []
const isTyped = part => held(part).some(({ id }) => typed.value[id] !== undefined)
// The fields of a method that is off stay folded
const isUnfolded = method => isTyped(method) || (unfolded.value[method] ?? next.value[method].on)
const sure = ref(null)
// Each part is saved alone: what is typed in the other ones keeps waiting
const without = part => Object.fromEntries(Object.entries(draft.value).filter(([id]) => !held(part).some(field => field.id === id)))
const save = async part => {
  const fields = changedFields(held(part), draft.value)
  if (!await sure.value.ask(questionsOf(fields, page.value.sure))) return
  duo.value = null
  const others = without(part)
  const answer = await flow.writeFields(VIEW, fields)
  if (!answer) return
  draft.value = others
  if (METHODS.includes(part)) unfolded.value[part] = true
  props.done(t.pilot_fields_saved, answer.batch)
}
// The keys of Duo stay on the server: it tries the ones it holds
const duo = ref(null)
const canTryDuo = computed(() => !isTyped('duo') && held('duo').every(({ value, kept }) => value || kept))
const tryDuo = async () => {
  duo.value = null
  const host = held('duo').find(({ id }) => id === 'duo_host').value
  let why = ''
  const answer = await flow.read('run_duo_config_check', { duo_host: host }, 'sources/admin.queries.php', {}, error => { why = error.message })
  if (answer || why) duo.value = { fine: answer !== null, why }
}

const who = ref(undefined)
// Somebody with several roles is found by any of them
const options = computed(() => page.value.people.map(person => ({ value: person.id, label: person.name, description: person.admin ? t.pilot_admin : person.roles.map(id => names.value[id]).join(', ') || t.pilot_no_role })))
const person = computed(() => page.value.people.find(({ id }) => id === who.value))

const asked = computed(() => askedFactor(page.value.people, next.value))
const isAsked = computed(() => person.value && asked.value.includes(person.value))
const nameOf = id => t['pilot_setting_' + { totp: 'google_authentication', duo: 'duo', yubico: 'yubico_authentication' }[id]]
const methods = computed(() => METHODS.filter(id => next.value[id].on).map(nameOf))
const passkey = computed(() => next.value.passkey.knobs.passkey)
const where = computed(() => page.value.lists.white ? t.pilot_door_listed : page.value.lists.black ? t.pilot_door_unlisted : t.pilot_door_everywhere)

// A word of a sentence that stands alone
const capital = word => word.charAt(0).toUpperCase() + word.slice(1)
const factorLine = () => {
  if (person.value) return !isAsked.value ? t.pilot_door_not_asked : person.value.factor ? t.pilot_door_asked : t.pilot_door_to_add
  if (methods.value.length === 0) return t.pilot_door_no_method
  return asked.value.length === page.value.people.length ? t.pilot_door_everybody : t.pilot_door_some
}
const steps = computed(() => {
  const it = person.value
  const open = it && !it.locked
  return [
    { id: 'where', icon: 'i-lucide-map-pin', name: t.pilot_door_where, line: where.value },
    { id: 'pass', icon: 'i-lucide-asterisk', name: t.pilot_door_pass, line: it?.locked ? t.pilot_door_locked : it && it.auth !== 'local' ? t.pilot_door_provider : passkey.value === '2' ? t.pilot_door_or_key : capital(next.value.pass.words.change), state: it ? it.locked ? 'act' : 'good' : '' },
    { id: 'factor', icon: 'i-lucide-smartphone', name: t.pilot_door_step_factor, line: it?.locked ? '' : factorLine(), state: open ? isAsked.value && it.factor ? 'good' : 'watch' : '' },
    { id: 'session', icon: 'i-lucide-hourglass', name: t.pilot_door_session, line: next.value.session.words.time, state: open ? 'good' : '' }
  ].map(step => ({ state: '', ...step, draft: page.value.rules.some(rule => rule.at === step.id && changed.value[rule.id]) || (step.id === 'factor' ? METHODS : [step.id]).some(isTyped) }))
})
const story = computed(() => {
  const it = person.value
  if (!it) return ''
  const key = it.locked ? 'locked' : !isAsked.value ? 'alone' : it.factor ? 'factor' : 'add'
  const line = fill(t['pilot_story_' + key], { who: it.name, time: next.value.session.words.time })
  return Object.keys(changed.value).length ? `${line.replace(/\.$/, '')}, ${t.pilot_story_draft}.` : line
})

// ---- what a change would ask, somebody with several roles being counted once
const told = computed(() => {
  const before = askedFactor(page.value.people, now.value)
  const line = list => {
    const more = list.filter(entry => !before.includes(entry))
    const toAdd = more.filter(({ factor }) => !factor).length
    if (more.length === 0) return before.some(entry => !asked.value.includes(entry)) ? t.pilot_asked_no_more : ''
    return toAdd === 0 ? t.pilot_asked_to_add_none : count(t, 'pilot_asked_to_add', toAdd)
  }
  const others = line(asked.value.filter(({ admin }) => !admin))
  return { admins: line(asked.value.filter(({ admin }) => admin)), asked: others, totp: others, duo: others, yubico: others }
})
</script>

<template>
  <div class="space-y-5">
    <section class="rounded-2xl border border-default bg-default p-5">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2 mb-4">
        <h2 class="text-lg font-semibold text-highlighted flex-1">{{ t.pilot_door }}</h2>
        <label for="see-as" class="text-muted">{{ t.pilot_see_as }}</label>
        <USelectMenu id="see-as" v-model="who" value-key="value" :items="options" :filter-fields="['label', 'description']" clear :placeholder="t.pilot_see_as_all" size="lg" class="w-60" :search-input="{ placeholder: t.pilot_find_person }" />
      </div>
      <Path v-model="chosen" :steps="steps" :label="t.pilot_door" :draft-label="t.pilot_draft_waits" />
      <p v-if="story" id="story" class="mt-2 mb-4 rounded-xl bg-(--tint) p-4 text-lg text-highlighted" role="status">{{ story }}</p>
      <div v-if="chosen === 'where'" class="pt-4 pb-2 border-t border-default flex flex-wrap items-center gap-3">
        <p class="flex-1 basis-72">{{ t.pilot_where_help }}</p>
        <UButton id="to-blocks" size="lg" color="neutral" variant="outline" icon="i-lucide-ban" @click="flow.go('blocks')">{{ t.pilot_to_blocks }}</UButton>
      </div>
      <p v-if="chosen === 'factor'" class="pt-4 border-t border-default text-muted">{{ methods.length ? fill(t.pilot_door_methods, { list: methods.join(', ') }) : t.pilot_door_no_method }}</p>
      <div v-else-if="chosen !== 'where'" class="border-t border-default" />
      <Rules :view="VIEW" :at="chosen" bare :boxes="METHODS" :boxes-title="t.pilot_methods" :config="config" :state="state" :flow="flow" :done="done" :told="told">
        <template v-for="method in METHODS.filter(id => held(id).length)" #[`in-${method}`]>
          <UButton :id="'set-' + method" class="mt-1 -ms-2.5" size="lg" color="neutral" variant="ghost" :trailing-icon="isUnfolded(method) ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" :disabled="isTyped(method)" :aria-expanded="isUnfolded(method)" :aria-label="`${t.pilot_method_set} (${nameOf(method)})`" @click="unfolded[method] = !isUnfolded(method)">{{ t.pilot_method_set }}</UButton>
          <UButton v-if="method === 'totp'" icon="i-lucide-mail" color="neutral" variant="link" @click="flow.go('emails')">{{ t.pilot_topic_emails }}</UButton>
          <div v-if="isUnfolded(method)" :id="'fields-' + method" class="mt-3 space-y-4">
            <Fields v-model="draft" :name="method" :texts="t" :fields="held(method)" :changed="isTyped(method)" :busy="state.busy === 'pilot_fields'" @save="save(method)" @cancel="draft = without(method)" />
            <div v-if="method === 'duo'" class="flex flex-wrap items-center gap-3">
              <UButton id="try-duo" size="lg" color="neutral" variant="outline" icon="i-lucide-play" loading-auto :disabled="!canTryDuo || state.busy !== ''" @click="tryDuo">{{ t.pilot_try_duo }}</UButton>
              <p v-if="duo" id="duo-tried" class="flex-1 basis-60 flex gap-2" role="status"><UIcon :name="duo.fine ? 'i-lucide-check' : 'i-lucide-x'" class="size-5 mt-0.5 shrink-0" :class="duo.fine ? 'text-success' : 'text-error'" />{{ duo.fine ? t.pilot_try_duo_fine : duo.why }}</p>
            </div>
          </div>
        </template>
      </Rules>
      <div v-if="chosen !== 'factor' && held(chosen).length" id="door-fields" class="mt-2 pt-5 border-t border-default space-y-4">
        <ul v-if="chosen === 'pass' && page.notes.length" id="passkey-notes" class="space-y-2"><li v-for="note in page.notes" :key="note.text" class="flex gap-2"><UIcon :name="note.serious ? 'i-lucide-triangle-alert' : 'i-lucide-info'" class="size-5 mt-0.5 shrink-0" :class="note.serious ? 'text-warning' : 'text-muted'" /><span>{{ note.text }}</span></li></ul>
        <Fields v-model="draft" :texts="t" :fields="held(chosen)" :changed="isTyped(chosen)" :busy="state.busy === 'pilot_fields'" @save="save(chosen)" @cancel="draft = without(chosen)" />
      </div>
    </section>
    <Sure ref="sure" :texts="t" />
  </div>
</template>
