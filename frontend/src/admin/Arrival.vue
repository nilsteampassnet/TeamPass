<script setup>
// Somebody arrives: a name, an address, and the roles of a colleague to start from.
import { computed, reactive, ref } from 'vue'
import { fill } from './flow.js'
import { proposeLogin } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const emit = defineEmits(['close'])
const { state, flow } = props
const t = props.config.texts
const MAIN = 'sources/main.queries.php'

const page = computed(() => state.pages.accounts)
const form = reactive({ first: '', last: '', mail: '', login: '', like: undefined, roles: [] })
// The login follows the name until somebody writes another one
const ownLogin = ref(false)
const propose = () => { if (!ownLogin.value) form.login = proposeLogin(form.first, form.last) }
const colleagues = computed(() => page.value.people.filter(({ state: is, admin }) => is === 'open' && !admin).map(person => ({
  value: person.id, label: person.name, description: person.roles.map(id => page.value.roles.find(role => role.id === id)?.name).filter(Boolean).join(', ')
})).sort((one, other) => one.label.localeCompare(other.label)))
const roles = computed(() => page.value.roles.map(({ id, name }) => ({ value: id, label: name })))
const like = id => { form.roles = [...(page.value.people.find(person => person.id === id)?.roles ?? [])] }
const ready = computed(() => form.first.trim() && form.last.trim() && form.login.trim() && /^\S+@\S+$/.test(form.mail.trim()))

// Kept only to be handed over when no e-mail could leave
const secret = ref('')
const add = async () => {
  const [login, mail] = [form.login.trim(), form.mail.trim()]
  const answer = await flow.askFormer('add_new_user', {
    login, email: mail, name: form.first.trim(), lastname: form.last.trim(), admin: 0, manager: 0, hr: 0, read_only: 0,
    personal_folder: page.value.ownFolder ? 1 : 0, new_folder_role_domain: 0, domain: '', isAdministratedByRole: 0,
    groups: form.roles, allowed_flds: [], forbidden_flds: [], 'form-create-root-folder': 0, mfa_enabled: page.value.hasFactor ? 1 : 0
  }, {}, 'sources/users.queries.php')
  if (!answer) return
  const written = await flow.askFormer('mail_me', {
    receipt: mail, template: 'new_user_credentials', pre_replace: { '#login#': login, '#password#': answer.user_password }
  }, { type_category: 'action_mail' }, MAIN)
  await flow.askFormer('user_is_ready', { user_id: answer.user_id }, { type_category: 'action_user' }, MAIN)
  props.done(fill(t.pilot_added, { who: `${form.first.trim()} ${form.last.trim()}` }), null, written ? fill(t.pilot_added_mail, { mail }) : t.pilot_added_no_mail)
  if (written) emit('close')
  else secret.value = answer.user_password
}
</script>

<template>
  <div v-if="secret" class="space-y-4">
    <p class="text-highlighted">{{ t.pilot_added_secret }}</p>
    <p id="new-secret" class="rounded-xl bg-muted p-4 font-mono text-lg text-highlighted break-all select-all">{{ secret }}</p>
    <UButton id="secret-read" size="xl" icon="i-lucide-check" @click="emit('close')">{{ t.pilot_added_read }}</UButton>
  </div>
  <form v-else id="arrival" class="space-y-4" @submit.prevent="add">
    <div class="grid sm:grid-cols-2 gap-4">
      <UFormField :label="t.pilot_first_name"><UInput id="new-first" v-model="form.first" size="xl" class="w-full" autofocus autocomplete="off" @update:model-value="propose" /></UFormField>
      <UFormField :label="t.pilot_last_name"><UInput id="new-last" v-model="form.last" size="xl" class="w-full" autocomplete="off" @update:model-value="propose" /></UFormField>
    </div>
    <UFormField :label="t.pilot_mail"><UInput id="new-mail" v-model="form.mail" type="email" size="xl" class="w-full" autocomplete="off" /></UFormField>
    <UFormField :label="t.pilot_login"><UInput id="new-login" v-model="form.login" size="xl" class="w-full" autocomplete="off" @update:model-value="ownLogin = true" /></UFormField>
    <UFormField :label="t.pilot_like"><USelectMenu id="new-like" v-model="form.like" value-key="value" :items="colleagues" size="xl" class="w-full" :placeholder="t.pilot_like_nobody" :search-input="{ placeholder: t.pilot_find_person }" @update:model-value="like" /></UFormField>
    <UFormField :label="t.pilot_roles" :help="t.pilot_roles_help"><USelectMenu id="new-roles" v-model="form.roles" value-key="value" :items="roles" multiple size="xl" class="w-full" :placeholder="t.pilot_no_role" :search-input="{ placeholder: t.pilot_find_role }" /></UFormField>
    <p class="rounded-xl bg-(--tint) p-4 text-highlighted">{{ t.pilot_add_next }}</p>
    <UButton id="create-person" type="submit" size="xl" icon="i-lucide-check" :disabled="!ready" :loading="state.busy !== ''">{{ t.pilot_add_do }}</UButton>
  </form>
</template>
