<script setup>
// Where the accounts come from: the way of a sign-in, step by step, and somebody who tries it for real.
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Fields from './Fields.vue'
import Path from './Path.vue'
import PinnedList from './PinnedList.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { changedFields, count, plain } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'directories'
const ICONS = {
  host: 'i-lucide-server', bind: 'i-lucide-key-round', find: 'i-lucide-user-search', door: 'i-lucide-door-open', role: 'i-lucide-id-card',
  app: 'i-lucide-app-window', login: 'i-lucide-log-in', claim: 'i-lucide-user-search', join: 'i-lucide-user-plus'
}

const page = computed(() => state.pages[VIEW])
const isOn = id => page.value.rules.find(rule => rule.id === id).on
// The one that no longer works is opened first
const isDown = id => isOn(id) && state.page?.directories?.[id]?.state === 'down'
const walked = ref(null)
const kind = ref(new URLSearchParams(window.location.search).get('page') === 'oauth' || (isOn('oauth') && !isOn('ldap')) || (isDown('oauth') && !isDown('ldap')) ? 'oauth' : 'ldap')
// What each directory said when it was last asked. Its settings changed, it is asked again
const health = computed(() => isOn(kind.value) ? state.page?.directories?.[kind.value] : undefined)
const isUnasked = computed(() => ['ldap', 'oauth'].some(id => isOn(id) && !state.page?.directories?.[id]))
onMounted(() => flow.askDirectories({ from: VIEW }))
watch(isUnasked, is => { if (is && !state.checking) flow.askDirectories({ from: VIEW }) })
const clock = seconds => new Date(seconds * 1000).toLocaleTimeString(document.documentElement.lang || undefined, { timeStyle: 'short' })
// Step of the way where it is repaired
const blamed = computed(() => health.value?.state !== 'down' || walked.value ? '' : kind.value === 'ldap' ? (health.value.why === 'refused' ? 'bind' : 'host') : (health.value.why === 'silent' ? 'login' : 'app'))
const steps = computed(() => page.value.fields[kind.value])
const chosen = ref(Object.keys(steps.value)[0])
watch(kind, () => { chosen.value = Object.keys(steps.value)[0] })

// ---- what is typed
const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const all = computed(() => Object.values(page.value.fields).flatMap(part => Object.values(part).flat()))
const changed = computed(() => changedFields(all.value, draft.value))
const save = async () => {
  const answer = await flow.writeFields(VIEW, changed.value)
  if (answer) props.done(t.pilot_fields_saved, answer.batch)
}

// ---- each step says what it holds
const value = (step, index) => { const field = steps.value[step][index]; return field.choices.find(({ id }) => id === field.value)?.name ?? field.value }
const LINES = {
  host: () => value('host', 1), bind: () => value('bind', 0), find: () => value('find', 0),
  door: () => value('door', 0) || t.pilot_path_open,
  role: () => count(t, 'pilot_path_groups', page.value.groups.length),
  app: () => value('app', 0) || value('app', 1), login: () => value('login', 1), claim: () => value('claim', 0),
  join: () => value('join', 0) || t.pilot_path_joined_none
}
watch(kind, () => { walked.value = null })
// The steps of the test that share a step of the way: the worst one is told
const told = step => {
  const list = (walked.value?.steps ?? []).filter(({ at }) => at === step)
  const failed = list.find(({ status }) => status === 'ko') ?? list.find(({ status }) => status === 'warning')
  const passed = list.findLast(({ status }) => status === 'ok')
  if (failed) return { state: failed.status === 'ko' ? 'act' : 'watch', line: failed.name }
  return passed ? { state: 'good', line: passed.name } : {}
}
const path = computed(() => Object.keys(steps.value).map(id => ({
  id, icon: ICONS[id], name: t['pilot_path_' + id], line: LINES[id]() || t.pilot_path_empty, state: '',
  draft: steps.value[id].some(field => changed.value[field.id] !== undefined), ...(id === blamed.value ? { state: 'act' } : told(id))
})))

// ---- groups of the LDAP directory. They are read there when asked: it may be slow
const read = ref(null)
const term = ref('')
const readGroups = async () => {
  const answer = await flow.askFormer('get_list_of_groups_in_ldap', null, {}, 'sources/roles.queries.php')
  if (answer) read.value = answer.ldap_groups.map(group => ({ id: String(group.ad_group_id), name: String(group.ad_group_title) })).filter(({ id }) => id !== '-1')
}
const groups = computed(() => {
  const linked = new Map(page.value.groups.map(group => [group.id, group]))
  const others = (read.value ?? []).filter(({ id }) => !linked.has(id)).map(group => ({ ...group, role: 0 }))
  return [...others, ...linked.values()].filter(({ name }) => plain(name).includes(plain(term.value))).sort((one, other) => one.name.localeCompare(other.name))
})
const roleItems = computed(() => [{ value: 0, label: t.pilot_groups_opens_nothing }, ...page.value.roles.map(({ id, name }) => ({ value: id, label: name }))])
const link = async (group, role) => {
  if (role === group.role) return
  // Unlinked, it stays in sight: the same press can come back
  if (role === 0 && !read.value?.some(({ id }) => id === group.id)) read.value = [...(read.value ?? []), { id: group.id, name: group.name }]
  const answer = await flow.linkGroup(group, role)
  if (answer) props.done(fill(role === 0 ? t.pilot_group_unlinked : t.pilot_group_linked, { group: group.name }), answer.batch)
}

// ---- a trial
const trying = ref(false)
const login = ref('')
const password = ref('')
const microsoft = ref(null)
const strip = html => new DOMParser().parseFromString(html, 'text/html').body.textContent
const attempt = async () => {
  if (kind.value === 'ldap') {
    walked.value = await flow.tryDirectory(login.value.trim(), password.value)
    password.value = ''
    return
  }
  const groupsField = all.value.find(({ id }) => id === 'oauth_self_register_groups')
  microsoft.value = await flow.askFormer('oauth2_test_user', { login: login.value.trim(), groups: groupsField.value }, {}, 'sources/admin.queries.php')
}
watch([trying, kind], () => { password.value = ''; microsoft.value = null })
const STATUS = { ok: ['i-lucide-check', 'text-success'], warning: ['i-lucide-triangle-alert', 'text-warning'], ko: ['i-lucide-x', 'text-error'], skipped: ['i-lucide-minus', 'text-muted'] }
const statusOf = ({ status }) => STATUS[status] ?? STATUS.skipped

// The groups as they are typed: whether the directory knows them
const checked = ref(null)
const typedGroups = computed(() => draft.value.oauth_self_register_groups ?? all.value.find(({ id }) => id === 'oauth_self_register_groups').value)
const isEntra = computed(() => all.value.find(({ id }) => id === 'oauth2_client_endpoint').value.includes('login.microsoftonline.com'))
const checkGroups = async () => { checked.value = await flow.read('oauth2_check_groups', { groups: typedGroups.value }, 'sources/admin.queries.php') }
watch(typedGroups, () => { checked.value = null })

const copied = ref(false)
const copy = async () => {
  await navigator.clipboard.writeText(page.value.callback)
  copied.value = true
}

// Opens the directory, then the step, that hold a setting
const openLine = async line => {
  const { fields, rules } = page.value
  const way = rules.find(({ id }) => id === line)?.at ?? Object.keys(fields).find(id => Object.values(fields[id]).flat().some(field => field.id === line))
  if (!way) return
  kind.value = way
  await nextTick()
  chosen.value = Object.keys(fields[way]).find(step => fields[way][step].some(({ id }) => id === line)) ?? chosen.value
}
const wish = () => {
  const asked = state.wish
  if (!asked) return
  state.wish = null
  if (asked.kind) kind.value = asked.kind
  if (asked.test) trying.value = true
  if (asked.line) openLine(asked.line)
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-wrap gap-2" role="group" :aria-label="t.pilot_topic_directories">
      <button v-for="id in ['ldap', 'oauth']" :id="'kind-' + id" :key="id" type="button" class="min-h-11 rounded-full border px-4 flex items-center gap-2 font-medium cursor-pointer" :class="kind === id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="kind === id" @click="kind = id">{{ t['pilot_kind_' + id] }}<span v-if="isDown(id)" class="flex items-center gap-1" :class="kind !== id && 'text-error'"><UIcon name="i-lucide-triangle-alert" class="size-4" />{{ t.pilot_directory_broken }}</span><span v-else :class="kind !== id && 'text-muted'">{{ isOn(id) ? t.pilot_is_on : t.pilot_is_off }}</span></button>
    </div>

    <div v-if="health" id="health" class="rounded-2xl px-5 flex flex-wrap items-center gap-3" :class="health.state === 'down' ? 'bg-error/10 py-4' : 'border border-default bg-default py-2'" role="status">
      <UIcon :name="{ down: 'i-lucide-triangle-alert', ok: 'i-lucide-check' }[health.state] ?? 'i-lucide-info'" class="size-6 shrink-0" :class="{ down: 'text-error', ok: 'text-success' }[health.state] ?? 'text-muted'" />
      <div class="flex-1 basis-72 min-w-0">
        <template v-if="health.state === 'down'">
          <p class="font-semibold text-highlighted">{{ fill(t.pilot_directory_down, { name: kind === 'ldap' ? 'LDAP' : 'OAuth2' }) }}</p>
          <p class="text-highlighted">{{ t['pilot_directory_why_' + health.why] }}</p>
          <p v-if="health.detail" class="mt-1 text-sm text-muted break-words">{{ health.detail }}</p>
          <p class="mt-1 text-sm text-muted">{{ fill(t.pilot_directory_checked, { when: clock(health.at) }) }}</p>
        </template>
        <p v-else>{{ health.state === 'ok' ? fill(t.pilot_directory_answers, { when: clock(health.at) }) : t.pilot_directory_unsure }}</p>
      </div>
      <UButton id="check-directory" size="lg" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :loading="state.checking" @click="flow.askDirectories({ now: true })">{{ t.pilot_directory_check }}</UButton>
    </div>

    <section class="rounded-2xl border border-default bg-default p-5">
      <div class="flex flex-wrap items-center gap-3 mb-4">
        <h2 class="text-lg font-semibold text-highlighted flex-1">{{ t.pilot_path }}</h2>
        <UButton id="try-open" size="lg" icon="i-lucide-play" @click="trying = true">{{ t.pilot_try }}</UButton>
      </div>
      <Path v-model="chosen" :steps="path" :label="t.pilot_path" :draft-label="t.pilot_draft_waits" />

      <div class="mt-2 pt-5 border-t border-default space-y-4">
        <Fields v-if="steps[chosen].length || Object.keys(changed).length" v-model="draft" :texts="t" :fields="steps[chosen]" :changed="Object.keys(changed).length > 0" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="draft = {}" />
        <div v-if="chosen === 'login'">
          <p class="font-medium text-highlighted">{{ t.pilot_callback }}</p>
          <div class="flex flex-wrap items-center gap-3"><code id="callback" class="break-all">{{ page.callback }}</code><UButton id="copy-callback" size="lg" color="neutral" variant="outline" :icon="copied ? 'i-lucide-check' : 'i-lucide-copy'" @click="copy">{{ copied ? t.pilot_copied : t.pilot_copy }}</UButton></div>
        </div>
        <div v-if="chosen === 'join' && isEntra" class="space-y-3">
          <UButton id="check-groups" size="lg" color="neutral" variant="outline" icon="i-lucide-users" loading-auto :disabled="!typedGroups.trim() || state.busy !== ''" @click="checkGroups">{{ t.pilot_check_groups }}</UButton>
          <div v-if="checked" id="groups-checked" class="space-y-2" role="status">
            <p v-if="checked.notice">{{ strip(checked.notice) }}</p>
            <p v-for="group in checked.groups" :key="group.entry" class="flex gap-2"><UIcon :name="!group.found ? 'i-lucide-x' : group.message ? 'i-lucide-triangle-alert' : 'i-lucide-check'" class="size-5 mt-0.5 shrink-0" :class="!group.found ? 'text-error' : group.message ? 'text-warning' : 'text-success'" /><span class="min-w-0 break-words"><b class="font-medium text-highlighted">{{ group.entry }}</b><template v-if="group.matches.length">: {{ group.matches.map(({ name, id }) => name ? `${name} (${id})` : id).join(', ') }}</template><span v-if="group.message" class="block text-sm text-muted">{{ strip(group.message) }}</span></span></p>
          </div>
        </div>
        <template v-if="chosen === 'role'">
          <p>{{ t.pilot_groups_help }}</p>
          <PinnedList :asked="term" bar-class="bg-default -mx-5 px-5 py-3">
            <template #bar>
              <div class="flex flex-wrap gap-3">
                <SearchInput v-if="groups.length > 8 || term" id="page-search" v-model="term" size="lg" class="flex-1 min-w-52" :placeholder="t.pilot_find_group" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_group" />
                <UButton id="read-groups" size="lg" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :loading="state.busy === 'get_list_of_groups_in_ldap'" @click="readGroups">{{ t.pilot_read_groups }}</UButton>
              </div>
            </template>
            <p v-if="!groups.length && !term" class="text-muted">{{ t.pilot_groups_none }}</p>
            <ul id="groups" class="grid grid-cols-1 @4xl:grid-cols-2 gap-x-8">
              <li v-for="group in groups" :key="group.id" class="py-2 flex items-center gap-3 border-b border-default">
                <span class="flex-1 min-w-0 font-medium text-highlighted break-words">{{ group.name }}</span>
                <UIcon name="i-lucide-arrow-right" class="size-5 text-muted shrink-0" />
                <USelectMenu :model-value="group.role" value-key="value" :items="roleItems" size="lg" class="w-44 shrink-0" :color="group.role === 0 ? 'warning' : 'primary'" :disabled="state.busy !== ''" :aria-label="fill(t.pilot_group_role, { group: group.name })" :search-input="{ placeholder: t.pilot_find_role }" @update:model-value="role => link(group, role)" />
              </li>
            </ul>
          </PinnedList>
        </template>
        <ul v-if="kind === 'ldap' && page.findings.length" id="findings" class="space-y-2">
          <li v-for="finding in page.findings" :key="finding.text" class="flex gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0" :class="finding.serious ? 'text-error' : 'text-warning'" /><span>{{ finding.text }}<b v-if="finding.advice" class="block font-medium text-highlighted">{{ fill(t.pilot_advice, { value: finding.advice }) }}</b></span></li>
        </ul>
      </div>
    </section>

    <Rules :key="kind" :view="VIEW" :at="kind" :config="config" :state="state" :flow="flow" :done="done" />

    <UModal v-model:open="trying" :description="kind === 'ldap' ? t.pilot_try_help : t.pilot_try_entra_help">
      <template #title><DialogTitle icon="i-lucide-play">{{ t.pilot_try }}</DialogTitle></template>
      <template #body>
        <form class="space-y-4" autocomplete="off" @submit.prevent="attempt">
          <UFormField :label="t.pilot_try_login"><UInput id="try-login" v-model="login" size="xl" class="w-full" autofocus autocomplete="off" spellcheck="false" autocapitalize="off" /></UFormField>
          <UFormField v-if="kind === 'ldap'" :label="t.pilot_try_password"><UInput id="try-password" v-model="password" type="password" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          <UButton id="try-go" type="submit" size="xl" icon="i-lucide-play" :loading="state.busy !== ''" :disabled="!login.trim() || (kind === 'ldap' && !password)">{{ t.pilot_try_go }}</UButton>
        </form>
        <div v-if="kind === 'ldap' && walked" id="try-result" class="mt-5 pt-5 border-t border-default space-y-3" role="status">
          <p class="text-lg font-semibold" :class="walked.refused ? 'text-error' : 'text-success'">{{ walked.refused ? t.pilot_try_out : t.pilot_try_in }}</p>
          <p v-if="walked.message && walked.refused">{{ walked.message }}</p>
          <ol class="space-y-2"><li v-for="(step, index) in walked.steps" :key="index" class="flex gap-2"><UIcon :name="statusOf(step)[0]" class="size-5 mt-0.5 shrink-0" :class="statusOf(step)[1]" /><span class="min-w-0"><span class="block text-highlighted">{{ step.name }}</span><span v-if="step.detail" class="block text-sm text-muted break-words">{{ step.detail }}</span></span></li></ol>
        </div>
        <div v-if="kind === 'oauth' && microsoft" id="try-result" class="mt-5 pt-5 border-t border-default space-y-4" role="status">
          <p v-if="microsoft.notice">{{ strip(microsoft.notice) }}</p>
          <div v-for="person in microsoft.users" :key="person.userPrincipalName" class="space-y-1">
            <p class="text-lg font-semibold" :class="person.accepted ? 'text-success' : 'text-error'">{{ person.accepted ? t.pilot_try_in : t.pilot_try_out }}</p>
            <p class="text-highlighted">{{ person.displayName }}, {{ person.userPrincipalName }}</p>
            <p>{{ strip(person.outcome) }}</p>
            <p v-if="person.roles?.length">{{ fill(t.pilot_try_roles, { roles: person.roles.join(', ') }) }}</p>
            <p v-if="person.groups.length" class="text-sm text-muted">{{ fill(t.pilot_try_groups, { groups: person.groups.map(({ name, id }) => name || id).join(', ') }) }}</p>
          </div>
        </div>
      </template>
    </UModal>
  </div>
</template>
