<script setup>
// Somebody arrives: a name, an address, and the roles of a colleague to start from.
import { computed, reactive, ref } from 'vue'
import AccountSentence from './AccountSentence.vue'
import FolderExceptions from './FolderExceptions.vue'
import { fill } from './flow.js'
import { proposeLogin } from './pages.js'
import { rightsOf } from './people.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  // Folders and rights, null until they are read
  access: { type: Object, default: null },
  done: { type: Function, required: true }
})
const emit = defineEmits(['close', 'directory'])
const { state, flow } = props
const t = props.config.texts
const MAIN = 'sources/main.queries.php'

const page = computed(() => state.pages.accounts)
const form = reactive({ first: '', last: '', mail: '', login: '', like: undefined, roles: [], factor: page.value.hasFactor, domain: false })
// Somebody who manages a team keeps the people added in it
const card = ref({ kind: 'user', by: page.value.can.everyone ? 0 : page.value.bosses[0] ?? 0, root: false, own: page.value.ownFolder, direct: [], denied: [] })
// The login follows the name until somebody writes another one
const ownLogin = ref(false)
const propose = () => { if (!ownLogin.value) form.login = proposeLogin(form.first, form.last) }
const colleagues = computed(() => page.value.people.filter(({ state: is, admin }) => is === 'open' && !admin).map(person => ({
  value: person.id, label: person.name, description: person.roles.map(id => page.value.roles.find(role => role.id === id)?.name).filter(Boolean).join(', ')
})).sort((one, other) => one.label.localeCompare(other.label)))
const roles = computed(() => page.value.roles.filter(({ id }) => page.value.givable.includes(id)).map(({ id, name }) => ({ value: id, label: name })))
const like = id => {
  const rights = rightsOf(page.value.people.find(person => person.id === id), page.value.can)
  card.value = { ...card.value, ...rights.card }
  form.roles = rights.roles.set.filter(role => page.value.givable.includes(role))
}

// ---- first person of a company: a folder and a role with the name of its domain
const domain = computed(() => (form.mail.trim().split('@')[1] ?? '').toLowerCase())
const isFree = ref(false)
const askDomain = async () => {
  const asked = domain.value
  form.domain = false
  isFree.value = false
  if (!page.value.can.root || !/^[^\s@]+\.[^\s@]+$/.test(asked)) return
  const answer = await flow.isDomainFree(asked)
  if (asked === domain.value) isFree.value = answer
}
const ready = computed(() => form.first.trim() && form.last.trim() && form.login.trim() && /^\S+@\S+$/.test(form.mail.trim()))

// Kept only to be handed over when no e-mail could leave
const secret = ref('')
const flags = () => Object.fromEntries(Object.entries({ admin: 'admin', manager: 'manager', hr: 'hr', read_only: 'reader' }).map(([field, kind]) => [field, card.value.kind === kind ? 1 : 0]))
const add = async () => {
  const [login, mail] = [form.login.trim(), form.mail.trim()]
  const answer = await flow.askFormer('add_new_user', {
    login, email: mail, name: form.first.trim(), lastname: form.last.trim(), ...flags(),
    personal_folder: page.value.ownFolder && card.value.own ? 1 : 0, new_folder_role_domain: form.domain ? 1 : 0, domain: form.domain ? domain.value : '', isAdministratedByRole: card.value.by,
    groups: form.roles, allowed_flds: card.value.direct, forbidden_flds: card.value.denied, 'form-create-root-folder': card.value.root ? 1 : 0, mfa_enabled: form.factor ? 1 : 0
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
    <UButton v-if="page.can.origin && (page.directory.ldap || page.directory.oauth)" id="from-directory" size="xl" color="neutral" variant="outline" icon="i-lucide-book-user" @click="emit('directory')">{{ t.pilot_add_from_directory }}</UButton>
    <div class="grid sm:grid-cols-2 gap-4">
      <UFormField :label="t.pilot_first_name"><UInput id="new-first" v-model="form.first" size="xl" class="w-full" autofocus autocomplete="off" @update:model-value="propose" /></UFormField>
      <UFormField :label="t.pilot_last_name"><UInput id="new-last" v-model="form.last" size="xl" class="w-full" autocomplete="off" @update:model-value="propose" /></UFormField>
    </div>
    <UFormField :label="t.pilot_mail"><UInput id="new-mail" v-model="form.mail" type="email" size="xl" class="w-full" autocomplete="off" @change="askDomain" /></UFormField>
    <UFormField :label="t.pilot_login"><UInput id="new-login" v-model="form.login" size="xl" class="w-full" autocomplete="off" @update:model-value="ownLogin = true" /></UFormField>
    <UFormField :label="t.pilot_like"><USelectMenu id="new-like" v-model="form.like" value-key="value" :items="colleagues" size="xl" class="w-full" :placeholder="t.pilot_like_nobody" :search-input="{ placeholder: t.pilot_find_person }" @update:model-value="like" /></UFormField>
    <UFormField :label="t.pilot_roles" :help="t.pilot_roles_help"><USelectMenu id="new-roles" v-model="form.roles" value-key="value" :items="roles" multiple size="xl" class="w-full" :placeholder="t.pilot_no_role" :search-input="{ placeholder: t.pilot_find_role }" /></UFormField>
    <div class="rounded-xl border border-default px-4 py-3"><AccountSentence id="new" v-model="card" :texts="t" :page="page" /></div>
    <UCheckbox v-if="page.hasFactor" id="new-factor" v-model="form.factor" size="xl" :label="t.pilot_ask_factor" />
    <UCheckbox v-if="isFree" id="new-domain" v-model="form.domain" size="xl" :label="fill(t.pilot_domain_add, { domain })" :description="t.pilot_domain_help" />
    <UCollapsible v-if="access && card.kind !== 'admin'">
      <UButton id="new-exceptions" size="lg" color="neutral" variant="ghost" trailing-icon="i-lucide-chevron-down" class="-ms-3">{{ t.pilot_exceptions }}</UButton>
      <template #content><p class="text-sm text-muted">{{ t.pilot_exceptions_help }}</p><FolderExceptions id="new" v-model="card" :texts="t" :folders="access.folders" /></template>
    </UCollapsible>
    <p class="rounded-xl bg-(--tint) p-4 text-highlighted">{{ t.pilot_add_next }}</p>
    <UButton id="create-person" type="submit" size="xl" icon="i-lucide-check" :disabled="!ready" :loading="state.busy !== ''">{{ t.pilot_add_do }}</UButton>
  </form>
</template>
