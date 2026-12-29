<script setup>
// The licence of the extension, in one sentence, with what can be done about it. TeamPass asks the licence server, a few
// times an hour at most, and keeps what it answers: nothing is asked again behind the back of the administrator.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import QrCode from '../shared/QrCode.vue'
import Command from './Command.vue'
import Seats from './Seats.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { clock, isMail, isOurs, linkFor, standingOf } from './licence.js'

const props = defineProps({
  config: { type: Object, required: true },
  flow: { type: Object, required: true },
  // Name and key of this server: the licence stands on them
  server: { type: Object, required: true }
})
const t = props.config.texts
const HANDLER = 'sources/admin.queries.php'
const TONES = { success: 'bg-success/12', warning: 'bg-warning/15', error: 'bg-error/12', info: 'bg-(--tint)' }
const language = document.documentElement.lang || undefined

const panel = ref(null)
const failed = ref(false)
const busy = ref('')
// Refusal of the last request, and what was done instead
const trouble = ref('')
const news = ref('')
const mail = ref('')
const now = ref(Date.now())
let read = 0
const keep = data => {
  if (!data) return
  panel.value = data
  read = now.value = Date.now()
  mail.value = data.contact_email_suggestion
}
const ask = async (type, data = null) => {
  if (busy.value) return
  busy.value = type
  trouble.value = news.value = ''
  const answer = await props.flow.read(type, data, HANDLER, {}, error => {
    trouble.value = [error.message, ...(Array.isArray(error.answer?.errors) ? error.answer.errors : [])].join(' ')
    keep(error.answer?.panel)
    failed.value = panel.value === null
  })
  busy.value = ''
  if (!answer) return
  failed.value = false
  keep(answer.panel)
  news.value = answer.message ?? ''
}
const load = () => ask('get_licence_panel')
let timer = 0
onMounted(() => {
  load()
  timer = setInterval(() => { now.value = Date.now() }, 1000)
})
onBeforeUnmount(() => clearInterval(timer))
watch(() => props.server.name + props.server.key, load)

const standing = computed(() => panel.value && standingOf(panel.value))
const day = seconds => new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' })
const hour = seconds => new Date(seconds * 1000).toLocaleTimeString(language, { timeStyle: 'short' })
const checked = computed(() => {
  const at = panel.value.checked_at
  return at ? fill(t.pilot_licence_checked, { at: (day(at) === day(Date.now() / 1000) ? '' : day(at) + ' ') + hour(at) }) : ''
})
const say = key => {
  const { licence } = panel.value
  // The titles that count the seats exist for one and for several
  return fill(t[key] ?? count(t, key, licence.consumed), {
    used: licence.consumed, most: licence.max_users, date: licence.expiration_display || '–', days: panel.value.trial_days,
    mail: panel.value.contact_email || panel.value.offline_link_sent_to, until: panel.value.link_expires_at_display
  })
}
// Seconds before something can be asked again
const left = seconds => Math.max(0, seconds - Math.floor((now.value - read) / 1000))
const waits = computed(() => ({ check: panel.value.budget_exhausted ? left(panel.value.budget_retry_after) : 0, resend: left(panel.value.resend_in) }))

const isAsking = ref(false)
const isRight = computed(() => isMail(mail.value.trim()))
const isForeign = computed(() => isRight.value && !isOurs(mail.value.trim(), panel.value.instance_domain))
const request = async address => {
  isAsking.value = false
  await ask('request_licence_trial', { product: 'extension', contact_email: address })
  // The name of the server may be fixed from now on
  props.flow.refresh()
}
const link = computed(() => linkFor(panel.value?.offline_url, mail.value.trim()))
const isDrawn = ref(false)
const isShown = ref(false)
const isCopied = ref(false)
watch(link, () => { isShown.value = isCopied.value = false })
const copyLink = async () => {
  try {
    await navigator.clipboard.writeText(link.value)
    isCopied.value = true
  } catch {
    isShown.value = true
  }
}
const sendLink = () => ask('send_licence_trial_link', { product: 'extension', contact_email: mail.value.trim(), send_to: mail.value.trim() })
const hasSeats = ref(false)
</script>

<template>
  <section id="licence" aria-live="polite" class="rounded-2xl p-5 @2xl:p-6 text-highlighted" :class="standing ? TONES[standing.tone] : 'bg-muted'" :aria-busy="busy !== ''">
    <p v-if="!panel && !failed" class="flex items-center gap-2"><UIcon name="i-lucide-loader-circle" class="size-5 animate-spin" />{{ t.pilot_licence_reading }}</p>
    <div v-else-if="failed" class="flex flex-wrap items-center gap-3"><p class="flex-1 basis-60">{{ trouble }}</p><UButton id="licence-again" size="lg" color="neutral" variant="outline" :loading="busy !== ''" @click="load">{{ t.vault_try_again }}</UButton></div>
    <template v-else>
      <h2 id="licence-title" class="text-2xl font-bold leading-tight text-balance">{{ say(standing.title) }}</h2>
      <p id="licence-help" class="mt-2 max-w-3xl">{{ say(standing.help) }}<template v-if="standing.write">{{ ' ' + t[standing.write] }} <a :href="panel.contact_url" class="font-medium text-primary underline underline-offset-4">{{ panel.contact_email_support }}</a></template></p>
      <p v-if="standing.act === 'seats' && !panel.server_online" id="licence-old" class="mt-2 text-sm">{{ t.pilot_seats_old }}</p>
      <p v-if="panel.panel === 'pending' && panel.fqdn_changed_since_request" id="licence-moved" class="mt-3 flex gap-2 font-medium"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-error" />{{ t.licence_trial_fqdn_changed }}</p>
      <p v-if="trouble" id="licence-trouble" role="alert" class="mt-3 flex gap-2 font-medium"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-error" />{{ trouble }}</p>
      <p v-else-if="news" id="licence-news" class="mt-3 flex gap-2 font-medium"><UIcon name="i-lucide-check" class="size-5 mt-0.5 shrink-0 text-success" />{{ news }}</p>

      <template v-if="standing.act === 'ask' || standing.act === 'carry'">
        <div class="mt-4 flex flex-wrap items-end gap-3">
          <UFormField :label="t.licence_trial_contact_email" class="flex-1 basis-72 max-w-md"><UInput id="licence-mail" v-model="mail" type="email" size="xl" maxlength="255" class="w-full" @update:model-value="isAsking = false" /></UFormField>
          <UButton v-if="standing.act === 'ask'" id="licence-ask" size="xl" :disabled="!isRight || busy !== ''" @click="isAsking = true">{{ t.licence_trial_request_button }}</UButton>
          <template v-else>
            <UButton id="licence-send" size="xl" icon="i-lucide-mail" :disabled="!link" :loading="busy === 'send_licence_trial_link'" @click="sendLink">{{ t.licence_trial_offline_send_button }}</UButton>
            <UButton id="licence-copy" size="xl" color="neutral" variant="outline" :icon="isCopied ? 'i-lucide-check' : 'i-lucide-copy'" :disabled="!link" @click="copyLink">{{ isCopied ? t.pilot_copied : t.licence_trial_offline_copy_button }}</UButton>
            <UButton id="licence-qr" size="xl" color="neutral" variant="outline" icon="i-lucide-qr-code" :disabled="!link" :aria-expanded="isDrawn" @click="isDrawn = !isDrawn">{{ t.pilot_licence_qr }}</UButton>
          </template>
        </div>
        <p id="licence-domain" class="mt-2 text-sm" :class="isForeign && 'font-medium'">{{ isForeign ? t.licence_trial_email_domain_warning : fill(t.pilot_licence_domain, { domain: panel.instance_domain }) }}<template v-if="standing.act === 'ask'">{{ ' ' + t.pilot_licence_told }}</template></p>
      </template>
      <div v-if="isAsking && standing.act === 'ask'" id="licence-sure" class="mt-4 rounded-xl border border-warning bg-default p-4">
        <b>{{ fill(t.pilot_licence_sure, { name: panel.fqdn }) }}</b>
        <p class="mt-1">{{ fill(t.pilot_licence_sure_help, { mail: mail.trim() }) }}</p>
        <div class="mt-3 flex flex-wrap gap-2"><UButton id="licence-go" size="xl" :loading="busy !== ''" @click="request(mail.trim())">{{ t.licence_trial_request_button }}</UButton><UButton id="licence-no" size="xl" color="neutral" variant="ghost" @click="isAsking = false">{{ t.pilot_draft_cancel }}</UButton></div>
      </div>
      <template v-if="standing.act === 'carry'">
        <Command v-if="isShown && link" id="licence-link" class="mt-4" :texts="t" :text="link" />
        <div v-if="isDrawn && link" class="mt-4 flex flex-wrap items-center gap-4"><QrCode class="!mx-0" :text="link" :label="t.licence_trial_offline_qr_tip" /><p class="flex-1 basis-52">{{ t.licence_trial_offline_qr_tip }}</p></div>
        <p class="mt-4 max-w-3xl"><b>{{ t.pilot_licence_link_secret }}</b> {{ t.pilot_licence_link_secret_help }}</p>
        <p class="mt-1 max-w-3xl">{{ t.pilot_licence_link_blind }}</p>
      </template>
      <template v-if="standing.act === 'confirm'">
        <div class="mt-4 flex flex-wrap gap-2">
          <UButton id="licence-check" size="xl" icon="i-lucide-refresh-cw" :disabled="waits.check > 0 || busy !== ''" :loading="busy === 'refresh_licence_status'" @click="ask('refresh_licence_status')">{{ t.licence_trial_check_button }}<span v-if="waits.check" class="tabular-nums">({{ clock(waits.check) }})</span></UButton>
          <UButton id="licence-resend" size="xl" color="neutral" variant="outline" icon="i-lucide-mail" :disabled="waits.resend > 0 || busy !== ''" @click="request(panel.contact_email)">{{ t.licence_trial_resend_button }}<span v-if="waits.resend" class="tabular-nums">({{ clock(waits.resend) }})</span></UButton>
        </div>
        <p class="mt-2 text-sm">{{ t.pilot_licence_last_mail }}</p>
      </template>
      <div v-else-if="standing.act !== 'ask' && standing.title !== 'licence_trial_identity_unusable'" class="mt-4 flex flex-wrap items-center gap-2">
        <UButton v-if="standing.act === 'seats'" id="licence-seats" size="lg" color="neutral" variant="outline" icon="i-lucide-chart-no-axes-column" :aria-expanded="hasSeats" @click="hasSeats = !hasSeats">{{ hasSeats ? t.pilot_seats_hide : t.pilot_seats_show }}</UButton>
        <UButton id="licence-refresh" size="lg" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" :disabled="waits.check > 0 || busy !== ''" :loading="busy === 'refresh_licence_status'" @click="ask('refresh_licence_status')">{{ t.pilot_licence_refresh }}<span v-if="waits.check" class="tabular-nums">({{ clock(waits.check) }})</span></UButton>
        <span id="licence-checked" class="text-sm">{{ checked }}</span>
      </div>
      <Seats v-if="hasSeats && standing.act === 'seats'" :key="panel.checked_at" class="mt-4" :texts="t" :flow="flow" />
    </template>
  </section>
</template>
