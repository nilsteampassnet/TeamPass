<script setup>
// The front door as people meet it: each step holds its rules, and shows what one person would live with the draft.
import { computed, onMounted, ref, watch } from 'vue'
import Former from './Former.vue'
import Path from './Path.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { METHODS, askedFactor, changedRules, count, drafted } from './pages.js'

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
// The step that holds the rule asked for
const wish = () => {
  const rule = page.value.rules.find(({ id }) => id === state.wish?.line)
  if (rule) chosen.value = rule.at
  state.wish = null
}
watch(() => state.wish, now => { if (now) wish() })
onMounted(wish)
const who = ref(undefined)
// Somebody with several roles is found by any of them
const options = computed(() => page.value.people.map(person => ({ value: person.id, label: person.name, description: person.admin ? t.pilot_admin : person.roles.map(id => names.value[id]).join(', ') || t.pilot_no_role })))
const person = computed(() => page.value.people.find(({ id }) => id === who.value))

const asked = computed(() => askedFactor(page.value.people, next.value))
const isAsked = computed(() => person.value && asked.value.includes(person.value))
const methods = computed(() => METHODS.filter(id => next.value[id].on).map(id => t['pilot_setting_' + { totp: 'google_authentication', duo: 'duo', yubico: 'yubico_authentication' }[id]]))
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
  ].map(step => ({ state: '', ...step, draft: page.value.rules.some(rule => rule.at === step.id && changed.value[rule.id]) }))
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
      <Rules :view="VIEW" :at="chosen" bare :config="config" :state="state" :flow="flow" :done="done" :told="told" />
    </section>
    <Former page="2fa" :name="t.pilot_former_factor">{{ t.pilot_former_signin }}</Former>
  </div>
</template>
