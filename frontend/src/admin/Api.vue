<script setup>
// The other ways in: who may use them, the extension on the computers, the phones paired.
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import ApiAccess from './ApiAccess.vue'
import ApiExtension from './ApiExtension.vue'
import ApiPhones from './ApiPhones.vue'
import Fields from './Fields.vue'
import Rules from './Rules.vue'
import { count, changedFields } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'api'
const TABS = ['access', 'extension', 'phones']

const page = computed(() => state.pages[VIEW])
const tab = ref('access')
// Group of people the first part opens on
const group = ref('')
const goTo = (id, use = '') => {
  tab.value = id
  group.value = use
}

// ---- origins, typed among the rules
const origins = computed(() => page.value.fields.access.origins)
const listed = computed(() => origins.value[0].value.split(',').filter(Boolean).length)
const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const typed = computed(() => changedFields(origins.value, draft.value))
const isTyping = ref(false)
const cancel = () => {
  delete state.fields[VIEW].api_cors_origins
  isTyping.value = false
}
const save = async () => {
  const answer = await flow.writeFields(VIEW, typed.value)
  if (!answer) return
  isTyping.value = false
  props.done(t.pilot_fields_saved, answer.batch)
}

// The part that holds the setting asked for
const wish = () => {
  const line = state.wish?.line
  state.wish = null
  const { rules, fields } = page.value
  const step = rules.find(({ id }) => id === line)?.at ?? Object.keys(fields).find(id => Object.values(fields[id]).flat().some(field => field.id === line))
  if (step) tab.value = step
  if (line === 'api_cors_origins') isTyping.value = true
}
watch(() => state.wish, now => { if (now) wish() })
onMounted(wish)

const step = async (event, by) => {
  tab.value = TABS[(TABS.indexOf(tab.value) + by + TABS.length) % TABS.length]
  await nextTick()
  document.getElementById('api-tab-' + tab.value)?.focus()
}
</script>

<template>
  <div class="space-y-5">
    <p v-if="!page.on" id="api-off" class="rounded-xl bg-warning/15 p-4 text-highlighted flex gap-3"><UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-warning" />{{ t.pilot_api_is_off }}</p>
    <div role="tablist" :aria-label="t.pilot_topic_api" class="flex gap-1 overflow-x-auto border-b border-default" @keydown.right.prevent="step($event, 1)" @keydown.left.prevent="step($event, -1)">
      <button v-for="id in TABS" :id="'api-tab-' + id" :key="id" type="button" role="tab" :aria-selected="tab === id" :tabindex="tab === id ? 0 : -1" aria-controls="api-panel" class="min-h-12 px-3 border-b-3 font-semibold whitespace-nowrap cursor-pointer" :class="tab === id ? 'border-primary text-primary' : 'border-transparent text-muted hover:text-highlighted'" @click="goTo(id)">{{ t['pilot_api_tab_' + id] }}</button>
    </div>
    <div id="api-panel" role="tabpanel" :aria-labelledby="'api-tab-' + tab" class="space-y-5">
      <ApiAccess v-if="tab === 'access'" :key="group" :config="config" :state="state" :flow="flow" :done="done" :group="group" />
      <ApiExtension v-else-if="tab === 'extension'" :config="config" :state="state" :flow="flow" :done="done" @go="goTo" />
      <ApiPhones v-else :config="config" :state="state" :flow="flow" :done="done" />
      <Rules :key="tab" own :view="VIEW" :at="tab" :config="config" :state="state" :flow="flow" :done="done">
        <template v-if="tab === 'access'" #more>
          <li id="rule-origins" class="py-3 flex items-start gap-3">
            <UIcon name="i-lucide-globe" class="size-5 mt-1.5 shrink-0" :class="page.on ? 'text-primary' : 'text-dimmed'" />
            <div class="flex-1 min-w-0">
              <p class="leading-8 text-highlighted">{{ t.pilot_origins }} <button id="origins" type="button" class="knob text-start leading-6" :aria-expanded="isTyping" @click="isTyping = !isTyping">{{ listed ? count(t, 'pilot_origins_some', listed) : t.pilot_origins_all }}</button></p>
              <p class="text-sm text-muted">{{ t.pilot_origins_help }}</p>
              <Fields v-if="isTyping" v-model="draft" class="mt-3" :texts="t" :fields="origins" :changed="Object.keys(typed).length > 0" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="cancel" />
            </div>
          </li>
        </template>
      </Rules>
    </div>
  </div>
</template>
