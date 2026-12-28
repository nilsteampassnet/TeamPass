<script setup>
// Who sends the most by a link. The people are named on demand only.
import { computed, ref } from 'vue'
import { decodeEntities } from '../shared/text.js'
import Box from './Box.vue'
import Ranks from './Ranks.vue'
import { fill } from './flow.js'

const props = defineProps({
  texts: { type: Object, required: true },
  flow: { type: Object, required: true },
  period: { type: Object, required: true }
})
const t = props.texts
const senders = ref(null)
const reading = ref(false)
const ask = async () => {
  reading.value = true
  const answer = await props.flow.read('report_secure_send', null, 'sources/reports.queries.php', { start_date: props.period.from, end_date: props.period.to, senders: '1' })
  reading.value = false
  if (answer) senders.value = answer.senders
}
const STATES = { disabled: 'pilot_senders_disabled', deleted: 'pilot_senders_gone', missing: 'pilot_senders_gone' }
const lines = computed(() => senders.value.map(({ id, name, login, account_state: state, created, revealed, reveal_failed: failed }) => ({
  id,
  name: decodeEntities(name || login) || '#' + id,
  more: [t[STATES[state]], fill(t.pilot_senders_opened, { n: revealed }), failed ? fill(t.pilot_senders_failed, { n: failed }) : ''].filter(Boolean).join(', '),
  n: created,
  open: state === 'active' || state === 'disabled'
})))
</script>

<template>
  <Box :title="t.pilot_senders" :note="t.pilot_senders_help">
    <UButton v-if="!senders" id="see-senders" size="lg" color="neutral" variant="outline" icon="i-lucide-users" :loading="reading" @click="ask">{{ t.pilot_usage_see_people }}</UButton>
    <Ranks v-else :texts="t" :lines="lines" :goes="t.pilot_usage_open_person" prefix="senders" @open="({ id }) => flow.go('accounts', { person: id })" />
  </Box>
</template>
