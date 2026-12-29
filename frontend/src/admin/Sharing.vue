<script setup>
// What can leave TeamPass. On the right, what the person who receives a link would see with these rules.
import { computed, ref } from 'vue'
import Box from './Box.vue'
import Fields from './Fields.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { changedFields, count, drafted, fieldsOf } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'sharing'
// Only to be looked at
const SAMPLE = 'rV7#mq2Lz!9d'

const data = computed(() => state.pages[VIEW])
const rules = computed(() => drafted(data.value.rules, state.rules[VIEW]))
const opened = ref(false)
const title = computed(() => rules.value.sender.on ? fill(t.pilot_share_from, { who: props.config.user.name }) : t.pilot_share_from_nobody)
const line = computed(() => fill(t.pilot_share_life, { views: rules.value.share.words.views, days: rules.value.share.words.days }))

const changed = computed(() => Object.keys(changedFields(fieldsOf(data.value), state.fields[VIEW])).length > 0)
const save = async () => {
  const answer = await flow.writeFields(VIEW, state.fields[VIEW])
  if (answer) props.done(t.pilot_fields_saved, answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <div class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)] gap-5 items-start">
      <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
      <section class="rounded-2xl bg-(--tp-bar) p-6 @4xl:sticky @4xl:top-0" :aria-label="t.pilot_share_preview">
        <p class="flex items-center gap-2 mb-4 text-white"><UIcon name="i-lucide-eye" class="size-5" />{{ t.pilot_share_preview }}</p>
        <div v-if="rules.share.on" id="share-preview" class="rounded-2xl bg-default p-6 shadow-xl text-center">
          <img :src="data.logo || './assets/images/teampass-logo2-home.png'" alt="" class="mx-auto max-h-16 max-w-[70%] object-contain">
          <p class="mt-2 font-semibold text-highlighted break-words">{{ data.entity || config.toolName }}</p>
          <h2 class="mt-3 text-xl font-bold text-highlighted text-balance break-words">{{ title }}</h2>
          <p class="mt-1">{{ line }}</p>
          <template v-if="opened">
            <p class="mt-4 rounded-lg bg-elevated p-3 font-mono text-lg text-highlighted break-all">{{ SAMPLE }}</p>
            <p v-if="rules.joined.on" class="mt-2 flex items-center justify-center gap-2"><UIcon name="i-lucide-paperclip" class="size-5 text-primary" />{{ t.pilot_share_file }}</p>
          </template>
          <p v-else-if="rules.phrase.on" class="mt-4 flex items-center gap-2 rounded-lg border border-accented px-3 min-h-11 text-start text-muted"><UIcon name="i-lucide-lock" class="size-5" />{{ t.pilot_share_phrase }}</p>
          <UButton id="share-open" size="xl" block class="mt-4" :icon="opened ? 'i-lucide-eye-off' : 'i-lucide-eye'" @click="opened = !opened">{{ opened ? t.pilot_share_again : t.pilot_share_open }}</UButton>
        </div>
        <p v-else id="share-preview" class="rounded-2xl bg-default p-6 text-center text-highlighted">{{ t.pilot_share_none }}</p>
        <p v-if="data.open" class="mt-4 text-white">{{ count(t, 'pilot_share_open_links', data.open) }}</p>
      </section>
    </div>
    <Box :title="t.pilot_share_address" :note="t.pilot_share_address_help">
      <Fields v-model="state.fields[VIEW]" :texts="t" :fields="data.fields.link" />
    </Box>
    <Box :title="t.pilot_share_files" :note="t.pilot_share_files_help">
      <Fields v-model="state.fields[VIEW]" :texts="t" :fields="data.fields.files" :changed="changed" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="state.fields[VIEW] = {}" />
    </Box>
  </div>
</template>
