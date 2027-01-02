<script setup>
// Record of somebody: how they come in. Each thing stands beside what can be done about it, and is done at once.
import { computed, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { fill } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  page: { type: Object, required: true },
  person: { type: Object, required: true },
  // Passkeys, null until they are read
  sheet: { type: Object, default: null },
  change: { type: Function, required: true },
  done: { type: Function, required: true },
  isMe: Boolean
})
const emit = defineEmits(['read'])
const { state, flow } = props
const t = props.config.texts
const [USERS, MAIN] = ['sources/users.queries.php', 'sources/main.queries.php']
const language = document.documentElement.lang || undefined
const when = seconds => seconds ? new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' }) : t.pilot_never

const origins = computed(() => ['local', props.page.directory.ldap && 'ldap', props.page.directory.oauth && 'oauth2', props.person.auth].filter(Boolean).filter((id, index, all) => all.indexOf(id) === index).map(id => ({ value: id, label: t['pilot_origin_' + id] ?? id })))
const isLocal = computed(() => props.person.auth === 'local')

// ---- what is asked twice, because somebody else feels it
const asked = ref(null)
const secret = ref('')
const showIt = ref(false)
const QUESTIONS = {
  password: { icon: 'i-lucide-key-round', title: t.pilot_password_change, text: t.pilot_password_sure, act: () => keys('email_body_user_config_3') },
  keys: { icon: 'i-lucide-shield-check', title: t.pilot_keys_new, text: t.pilot_keys_sure, act: () => keys('email_body_user_config_2') },
  code: { icon: 'i-lucide-mail', title: t.pilot_code_send, text: t.pilot_code_sure, act: () => send() },
  unlink: { icon: 'i-lucide-unlink', title: t.pilot_unlink, text: t.pilot_unlink_sure, act: () => origin('oauth2', t.pilot_did_unlink) },
  origin: { icon: 'i-lucide-book-user', title: t.pilot_origin_change, text: t.pilot_origin_sure, act: ({ to }) => origin(to, t.pilot_did_origin) },
  passkey: { icon: 'i-lucide-fingerprint', title: t.pilot_passkey_drop, text: t.pilot_passkey_sure, act: ({ id }) => dropKey(id) },
  session: { icon: 'i-lucide-log-out', title: t.pilot_session_close, text: t.pilot_session_close_sure, act: ({ id }) => closeSession(id) }
}
const question = computed(() => asked.value ? QUESTIONS[asked.value.what] : null)
const isAsked = computed({ get: () => asked.value !== null, set: on => { if (!on) asked.value = null } })
const ask = (what, more = {}) => { asked.value = { what, ...more } }
const answer = async () => {
  if (await question.value.act(asked.value)) {
    asked.value = null
    emit('read')
  }
}
const who = () => ({ who: props.person.name })

// Same requests as the former page, app/core/load.js.php
const keys = async body => {
  const forPassword = body === 'email_body_user_config_3'
  const made = await flow.askFormer('user_new_keys_generation', {
    user_id: props.person.id, user_pwd: '', encryption_key: '', delete_existing_keys: true, send_email_to_user: true, encrypt_with_user_pwd: true,
    generate_user_new_password: true, email_body: body, ...(forPassword ? { user_self_change: false } : { user_has_to_encrypt_personal_items_after: true })
  }, { type_category: 'action_key' }, MAIN)
  if (!made) return false
  if ((showIt.value || props.page.noMail) && made.user_password) secret.value = made.user_password
  showIt.value = false
  props.done(fill(forPassword ? t.pilot_did_password : t.pilot_did_keys, who()), null, '')
  return true
}
const send = async () => {
  const sent = await flow.askFormer('ga_generate_qr', { user_id: props.person.id, send_email: 1 }, { type_category: 'action_user' }, MAIN)
  if (sent) props.done(fill(t.pilot_did_code, who()), null, '')
  return sent !== null
}
const origin = async (value, text) => {
  const moved = await flow.askFormer('save_user_change', { user_id: props.person.id, field: 'auth_type', value, context: '' }, {}, USERS)
  if (moved) props.done(fill(text, who()), null, '')
  return moved !== null
}
const dropKey = async id => {
  const dropped = await flow.askFormer('webauthn_login_admin_delete', { user_id: props.person.id, id }, {}, USERS)
  if (dropped) props.done(t.pilot_did_passkey, null, '')
  return dropped !== null
}

// ---- an account several people use at once, for administrators
const shared = computed(() => props.sheet?.shared ?? null)
// What keeps it from being shared, '' when nothing does
const sharedWhy = computed(() => !shared.value ? '' : !shared.value.rule ? t.pilot_shared_rule_off : shared.value.refusal ? t['pilot_shared_refused_' + shared.value.refusal] : '')
const sharedText = computed(() => sharedWhy.value || (shared.value?.on ? t.pilot_shared_help_on : t.pilot_shared_help_off))
const caps = computed(() => [...new Set([0, 5, 10, 15, 30, 60, 120, 240, 480].filter(minutes => minutes <= shared.value.max).concat(shared.value.cap))].sort((a, b) => a - b)
  .map(minutes => ({ value: minutes, label: minutes ? fill(t.pilot_session_cap_minutes, { n: minutes }) : t.pilot_session_cap_none })))
const share = async on => {
  await props.change([props.person], 'shared', { on })
  emit('read')
}
const cap = async minutes => {
  await props.change([props.person], 'cap', { minutes })
  emit('read')
}
const closeSession = async id => {
  const closed = await flow.closeSession(props.person.id, id)
  if (closed) props.done(t.pilot_did_session_close, null, '')
  return closed !== null
}
const factorText = computed(() => [props.person.mfa ? t.pilot_factor_asked : t.pilot_factor_not_asked, props.person.factor ? t.pilot_person_factor : t.pilot_factor_missing].join(' '))
</script>

<template>
  <div class="space-y-5">
    <ul id="sign-in" class="rounded-2xl border border-default bg-default divide-y divide-default *:flex *:flex-wrap *:items-start *:gap-x-4 *:gap-y-3 *:p-5">
      <li>
        <UIcon name="i-lucide-book-user" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_origin }}</h3><p>{{ t['pilot_origin_' + person.auth + '_help'] }}</p></div>
        <USelect v-if="page.can.origin && origins.length > 1 && !isMe" id="origin" :model-value="person.auth" :items="origins" size="xl" class="w-56" :aria-label="t.pilot_origin" @update:model-value="to => ask('origin', { to })" />
        <span v-else class="font-medium text-highlighted">{{ t['pilot_origin_' + person.auth] ?? person.auth }}</span>
      </li>
      <li v-if="isLocal && !isMe">
        <UIcon name="i-lucide-key-round" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_password }}</h3><p>{{ t.pilot_password_help }}</p></div>
        <UButton id="new-password" size="xl" color="neutral" variant="outline" :disabled="person.working" @click="ask('password')">{{ t.pilot_password_change }}</UButton>
      </li>
      <li v-if="person.auth === 'oauth2' && page.can.origin">
        <UIcon name="i-lucide-link" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_identity }}</h3><p>{{ person.linked ? t.pilot_identity_help : t.pilot_identity_none }}</p></div>
        <UButton v-if="person.linked" id="unlink" size="xl" color="neutral" variant="outline" @click="ask('unlink')">{{ t.pilot_unlink }}</UButton>
      </li>
      <li v-if="page.hasFactor">
        <UIcon name="i-lucide-smartphone" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_factor }}</h3><p>{{ factorText }}</p></div>
        <div class="flex flex-wrap items-center gap-3">
          <UButton v-if="page.hasCode" id="send-code" size="xl" color="neutral" variant="outline" icon="i-lucide-mail" :disabled="page.noMail" @click="ask('code')">{{ t.pilot_code_send }}</UButton>
          <USwitch id="factor" :model-value="person.mfa" size="xl" :aria-label="t.pilot_ask_factor" :disabled="state.busy !== ''" @update:model-value="on => change([person], 'factor', { on })" />
        </div>
      </li>
      <li>
        <UIcon name="i-lucide-fingerprint" class="size-6 text-primary" />
        <div class="flex-1 basis-60">
          <h3 class="font-semibold text-highlighted">{{ t.pilot_passkeys }}</h3>
          <p v-if="!sheet?.passkeys.length">{{ sheet ? t.pilot_passkeys_none : t.loading }}</p>
          <ul v-else id="passkeys" class="divide-y divide-default">
            <li v-for="key in sheet.passkeys" :key="key.id" class="flex flex-wrap items-center gap-3 py-2">
              <span class="flex-1 basis-48"><span class="block text-highlighted break-words">{{ key.label || key.authenticator }}</span><span class="block text-sm text-muted">{{ key.last_used_at ? fill(t.pilot_passkey_used, { when: when(key.last_used_at) }) : t.pilot_passkey_unused }}</span></span>
              <UButton size="lg" color="error" variant="outline" @click="ask('passkey', { id: key.id })">{{ t.pilot_passkey_drop }}</UButton>
            </li>
          </ul>
        </div>
      </li>
      <li v-if="page.can.api && !person.admin">
        <UIcon name="i-lucide-puzzle" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_api_access }}</h3><p>{{ person.api ? t.pilot_person_api : t.pilot_api_not_used }}</p></div>
        <USwitch id="api" :model-value="person.apiAllowed" size="xl" :aria-label="t.pilot_api_access" :disabled="state.busy !== ''" @update:model-value="on => change([person], 'api', { on })" />
      </li>
      <li v-if="shared && !person.admin">
        <UIcon name="i-lucide-users" class="size-6 text-primary" />
        <div class="flex-1 basis-60">
          <h3 class="font-semibold text-highlighted">{{ t.pilot_shared }}</h3>
          <p>{{ sharedText }}</p>
          <template v-if="shared.on && sharedWhy === ''">
            <h4 class="mt-3 font-medium text-highlighted">{{ t.pilot_sessions_open }}</h4>
            <p v-if="!shared.sessions.length">{{ t.pilot_sessions_none }}</p>
            <ul v-else id="open-sessions" class="divide-y divide-default">
              <li v-for="open in shared.sessions" :key="open.id" class="flex flex-wrap items-center gap-3 py-2">
                <span class="flex-1 basis-48"><span class="block text-highlighted break-words">{{ open.where || t.pilot_unknown }}</span><span class="block text-sm text-muted">{{ fill(t.pilot_session_line, { since: when(open.since), ends: when(open.ends) }) }}</span></span>
                <UButton size="lg" color="error" variant="outline" @click="ask('session', { id: open.id })">{{ t.pilot_session_close }}</UButton>
              </li>
            </ul>
          </template>
        </div>
        <USwitch id="shared" :model-value="shared.on" size="xl" :aria-label="t.pilot_shared" :disabled="state.busy !== '' || (!shared.on && sharedWhy !== '')" @update:model-value="share" />
      </li>
      <li v-if="shared">
        <UIcon name="i-lucide-hourglass" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_session_cap }}</h3><p>{{ t.pilot_session_cap_help }}</p></div>
        <USelect id="session-cap" :model-value="shared.cap" :items="caps" size="xl" class="w-56" :aria-label="t.pilot_session_cap" :disabled="state.busy !== ''" @update:model-value="cap" />
      </li>
      <li v-if="!isLocal && !isMe">
        <UIcon name="i-lucide-shield-check" class="size-6 text-primary" />
        <div class="flex-1 basis-60"><h3 class="font-semibold text-highlighted">{{ t.pilot_keys }}</h3><p>{{ t.pilot_keys_help }}</p></div>
        <UButton id="new-keys" size="xl" color="neutral" variant="outline" :disabled="person.working" @click="ask('keys')">{{ t.pilot_keys_new }}</UButton>
      </li>
    </ul>
    <dl class="rounded-2xl border border-default bg-default p-5 grid grid-cols-[repeat(auto-fit,minmax(11rem,1fr))] gap-4">
      <div v-for="[name, value] in [[t.pilot_created, when(person.created)], [t.pilot_last_seen, when(person.seen)], [t.pilot_last_address, person.ip || t.pilot_unknown]]" :key="name"><dt class="text-sm text-muted">{{ name }}</dt><dd class="text-highlighted">{{ value }}</dd></div>
    </dl>

    <UModal v-model:open="isAsked" :description="person.name">
      <template #title><DialogTitle v-if="question" :icon="question.icon">{{ question.title }}</DialogTitle></template>
      <template #body>
        <div v-if="question" class="space-y-5">
          <p class="text-highlighted">{{ question.text }}</p>
          <p v-if="page.noMail && ['password', 'keys'].includes(asked.what)" class="rounded-xl bg-warning/12 p-4 text-highlighted">{{ t.pilot_secret_no_mail }}</p>
          <UCheckbox v-else-if="asked.what === 'password'" id="show-secret" v-model="showIt" size="xl" :label="t.pilot_secret_show" />
          <div class="flex flex-wrap gap-2">
            <UButton id="do-it" size="xl" icon="i-lucide-check" :color="['passkey', 'session'].includes(asked.what) ? 'error' : 'primary'" :loading="state.busy !== ''" @click="answer">{{ question.title }}</UButton>
            <UButton id="not-it" size="xl" color="neutral" variant="ghost" @click="asked = null">{{ t.pilot_draft_cancel }}</UButton>
          </div>
        </div>
      </template>
    </UModal>
    <UModal :open="secret !== ''" :dismissible="false" :description="person.name" @update:open="secret = ''">
      <template #title><DialogTitle icon="i-lucide-key-round">{{ t.pilot_password }}</DialogTitle></template>
      <template #body><div class="space-y-4"><p>{{ t.pilot_secret_once }}</p><p id="new-secret" class="rounded-xl bg-muted p-4 font-mono text-lg text-highlighted break-all select-all">{{ secret }}</p><UButton id="secret-read" size="xl" icon="i-lucide-check" @click="secret = ''">{{ t.pilot_added_read }}</UButton></div></template>
    </UModal>
  </div>
</template>
