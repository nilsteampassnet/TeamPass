<script setup>
import { computed, ref, watch } from 'vue'
import PasswordInput from './PasswordInput.vue'
import { followsRule } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  shell: { type: Object, required: true },
  strength: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts
props.shell.toast = useToast()

const ICONS = {
  overview: 'i-lucide-layout-dashboard',
  security: 'i-lucide-shield-check',
  settings: 'i-lucide-sliders-horizontal',
  timeline: 'i-lucide-history',
  extension: 'i-lucide-puzzle',
  devices: 'i-lucide-laptop',
  advanced: 'i-lucide-wrench'
}
const NAMES = {
  overview: t.profile_section_overview,
  security: t.profile_section_security,
  settings: t.profile_section_preferences,
  timeline: t.profile_section_activity,
  extension: t.profile_section_extension,
  devices: t.device_pairing_title,
  advanced: t.profile_section_advanced
}

const dark = ref(document.documentElement.classList.contains('dark'))
const picker = ref(null)
const measured = ref(false)

const classicUrl = (section, ui) => 'index.php?' + new URLSearchParams({ page: 'profile', tab: section, ui })
const own = computed(() => config.sections.map(section => ({
  label: NAMES[section], icon: ICONS[section], active: state.section === section, onSelect: () => flow.open(section)
})))
// Not on the new page yet: each one opens the classic page
const others = config.classicSections.map(section => ({
  label: NAMES[section], icon: ICONS[section], to: classicUrl(section, 'classic-once'), trailingIcon: 'i-lucide-external-link'
}))
const menu = computed(() => others.length > 0 ? [own.value, others] : [own.value])

const fullName = computed(() => `${state.saved.name} ${state.saved.lastname}`.trim() || config.user.login)
const initials = computed(() => fullName.value.split(/\s+/).map(word => word[0]).slice(0, 2).join('').toUpperCase())
const account = computed(() => [
  [{ label: fullName.value, type: 'label' }],
  [
    { label: t.vault_session_left.replace('#minutes#', Math.ceil(state.sessionLeft / 60)), icon: 'i-lucide-clock', onSelect: () => flow.extendSession() },
    { label: t.a11y_toggle_theme, icon: dark.value ? 'i-lucide-sun' : 'i-lucide-moon', onSelect: toggleTheme },
    { label: t.vault_classic_page, icon: 'i-lucide-undo-2', to: classicUrl(state.section, 'classic') }
  ],
  [{ label: t.disconnect, icon: 'i-lucide-log-out', to: './includes/core/logout.php?token=' + encodeURIComponent(config.sessionKey) }]
])
const left = computed(() => `${Math.floor(state.sessionLeft / 60)}:${String(state.sessionLeft % 60).padStart(2, '0')}`)
const sessionEnds = computed(() => state.sessionLeft > 0 && state.sessionLeft <= 120)
const dirty = computed(() => flow.isDirty())

const counters = [
  [config.activity.created, t.created_items],
  [config.activity.modified, t.modification_performed],
  [config.activity.opened, t.items_opened],
  [config.activity.seen, t.passwords_seen]
]
const number = new Intl.NumberFormat(document.documentElement.lang || undefined)

const levels = [t.complex_level1, t.complex_level2, t.complex_level3, t.complex_level4, t.complex_level5]
const score = computed(() => measured.value && state.password.next !== '' ? props.strength.measure(state.password.next).score : -1)
watch(() => state.password.next, async () => {
  if (!measured.value) {
    await props.strength.load()
    measured.value = true
  }
})

// Same cookie as the classic pages
const toggleTheme = () => {
  dark.value = !dark.value
  document.documentElement.classList.toggle('dark', dark.value)
  document.cookie = `teampass_theme=${dark.value ? 'dark' : 'light'};max-age=31536000;secure`
}
const picked = event => {
  flow.sendPicture(event.target.files[0])
  // The same file can be chosen again
  event.target.value = ''
}
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="min-h-dvh bg-muted text-default">
      <header class="bg-brand-500 dark:bg-brand-900 text-white flex items-center gap-2 px-2 sm:px-4 h-15 sticky top-0 z-20">
        <a id="home" href="index.php?page=items" class="flex items-center gap-3 min-h-11 px-2 rounded-lg hover:bg-white/15 focus-visible:outline-2" :aria-label="t.me_home" :title="t.me_home">
          <UIcon name="i-lucide-arrow-left" class="size-5" />
          <span class="grid place-items-center size-9 rounded-lg bg-white"><img :src="'./assets/images/teampass-logo2-home.png'" alt="" class="size-6 object-contain"></span>
          <span class="text-lg font-bold max-sm:hidden">{{ config.toolName }}</span>
        </a>
        <span class="flex-1" />
        <UDropdownMenu :items="account" :content="{ align: 'end' }" size="xl">
          <button id="account" type="button" class="size-11 grid place-items-center rounded-full cursor-pointer focus-visible:outline-2" :aria-label="t.vault_account.replace('#name#', fullName)">
            <img v-if="state.picture.url" :src="state.picture.url" alt="" class="size-9 rounded-full object-cover bg-white">
            <span v-else class="grid place-items-center size-9 rounded-full bg-white text-brand-700 font-bold text-sm">{{ initials }}</span>
          </button>
        </UDropdownMenu>
      </header>

      <div v-if="sessionEnds" id="session-ends" role="alert" class="flex flex-wrap items-center justify-center gap-3 px-4 py-2 bg-warning/15 text-highlighted border-b border-default">
        <span>{{ t.vault_session_ends.replace('#time#', left) }}</span>
        <UButton size="lg" @click="flow.extendSession()">{{ t.vault_session_extend }}</UButton>
      </div>

      <div class="max-w-5xl mx-auto p-4 lg:py-8 lg:grid lg:grid-cols-[17rem_minmax(0,1fr)] lg:gap-8">
        <div>
          <div class="flex lg:flex-col items-center gap-4 lg:gap-2 lg:text-center mb-4 lg:mb-6">
            <span class="grid place-items-center size-16 lg:size-28 rounded-full bg-accented overflow-hidden text-toned font-bold text-xl lg:text-3xl shrink-0 ring-1 ring-default">
              <img v-if="state.picture.url" id="picture" :src="state.picture.url" alt="" class="size-full object-cover">
              <template v-else>{{ initials }}</template>
            </span>
            <div class="min-w-0">
              <h1 id="full-name" class="text-xl font-bold text-highlighted break-words">{{ fullName }}</h1>
              <p class="text-muted break-words">{{ state.saved.email }}</p>
              <p class="text-sm text-muted">{{ config.user.role }}</p>
            </div>
          </div>

          <UDropdownMenu :items="menu" size="xl" :content="{ align: 'start' }" :ui="{ content: 'w-(--reka-dropdown-menu-trigger-width)' }">
            <UButton id="sections-menu" block size="xl" color="neutral" variant="outline" class="lg:hidden justify-start mb-4" :icon="ICONS[state.section]" trailing-icon="i-lucide-chevron-down" :ui="{ trailingIcon: 'ms-auto' }">{{ NAMES[state.section] }}</UButton>
            <template #item-trailing="{ item }"><UIcon v-if="item.to" name="i-lucide-external-link" class="size-5 text-dimmed" /></template>
          </UDropdownMenu>
          <nav id="sections" :aria-label="t.my_profile" class="max-lg:hidden">
            <UNavigationMenu orientation="vertical" :items="menu" :ui="{ link: 'min-h-11 text-base' }" />
          </nav>
        </div>

        <main class="space-y-4 min-w-0">
          <template v-if="state.section === 'overview'">
            <UCard v-if="config.glance.length" :ui="{ body: 'p-0 sm:p-0' }">
              <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_glance_title }}</h2></template>
              <ul class="divide-y divide-default">
                <li v-if="config.glance.includes('password')">
                  <button id="glance-password" type="button" class="w-full flex items-center gap-4 px-4 sm:px-6 py-3 text-start cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click="flow.open('security')">
                    <UIcon name="i-lucide-lock" class="size-5 text-primary shrink-0" />
                    <span class="flex-1 min-w-0"><span class="block font-medium text-highlighted">{{ t.password }}</span><span class="block text-sm text-muted">{{ state.passwordSummary || t.index_change_pw }}</span></span>
                    <UIcon name="i-lucide-chevron-right" class="size-5 text-dimmed" />
                  </button>
                </li>
                <li v-for="entry in [['passkeys', 'security', 'i-lucide-fingerprint', t.webauthn_login_passkeys, t.me_passkeys_manage], ['extension', 'extension', 'i-lucide-puzzle', t.profile_section_extension, t.profile_section_extension_tip]].filter(row => config.glance.includes(row[0]))" :key="entry[0]">
                  <a :id="'glance-' + entry[0]" :href="classicUrl(entry[1], 'classic-once')" class="flex items-center gap-4 px-4 sm:px-6 py-3 hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary">
                    <UIcon :name="entry[2]" class="size-5 text-primary shrink-0" />
                    <span class="flex-1 min-w-0"><span class="block font-medium text-highlighted">{{ entry[3] }}</span><span class="block text-sm text-muted">{{ entry[4] }}</span></span>
                    <UIcon name="i-lucide-external-link" class="size-5 text-dimmed" />
                  </a>
                </li>
              </ul>
            </UCard>
            <UCard>
              <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_my_account }}</h2></template>
              <dl class="grid sm:grid-cols-[12rem_1fr] gap-x-4 gap-y-1 sm:gap-y-3">
                <dt class="text-muted">{{ t.vault_login }}</dt><dd class="max-sm:mb-2 text-highlighted break-words">{{ config.user.login }}</dd>
                <dt class="text-muted">{{ t.me_roles }}</dt><dd id="roles" class="max-sm:mb-2 text-highlighted break-words">{{ config.user.roles.join(', ') || t.me_none }}</dd>
                <dt class="text-muted">{{ t.me_last_sign_in }}</dt><dd class="text-highlighted">{{ config.user.lastSignIn }}</dd>
              </dl>
            </UCard>
            <UCard>
              <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_my_activity }}</h2></template>
              <dl id="counters" class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-center">
                <div v-for="[count, label] in counters" :key="label" class="flex flex-col-reverse justify-end">
                  <dt class="text-sm text-muted">{{ label }}</dt>
                  <dd class="text-2xl font-bold text-highlighted">{{ number.format(count) }}</dd>
                </div>
              </dl>
            </UCard>
          </template>

          <template v-else-if="state.section === 'security'">
            <UCard v-if="config.rights.password">
              <template #header><h2 class="font-semibold text-highlighted">{{ t.password }}</h2></template>
              <p v-if="state.passwordSummary" id="password-summary" class="text-muted mb-4">{{ state.passwordSummary }}</p>
              <form id="password-form" class="space-y-4 max-w-lg" @submit.prevent="flow.changePassword()">
                <input type="text" name="username" autocomplete="username" :value="config.user.login" class="hidden" readonly>
                <PasswordInput id="p-current" v-model="state.password.current" :label="t.current_password" autocomplete="current-password" :texts="t" />
                <div>
                  <PasswordInput id="p-new" v-model="state.password.next" :label="t.index_new_pw" autocomplete="new-password" :texts="t" />
                  <div v-if="score >= 0" class="flex items-center gap-3 mt-2">
                    <UProgress :model-value="score + 1" :max="5" :color="score === 0 ? 'error' : score === 1 ? 'warning' : 'success'" class="flex-1" :aria-label="t.vault_strength" />
                    <span id="p-strength" class="text-sm text-muted">{{ levels[score] }}</span>
                  </div>
                  <p class="flex gap-2 text-sm text-muted mt-2"><UIcon v-if="followsRule(state.password.next)" name="i-lucide-check" class="size-5 text-success shrink-0" />{{ t.me_password_rule }}</p>
                </div>
                <PasswordInput id="p-confirm" v-model="state.password.confirmation" :label="t.me_password_again" autocomplete="new-password" :texts="t" />
                <p v-if="state.password.problem" id="p-problem" role="alert" class="text-error">{{ state.password.problem }}</p>
                <UButton id="p-save" type="submit" size="xl" :loading="state.password.busy">{{ t.index_change_pw }}</UButton>
              </form>
            </UCard>
            <UCard v-if="config.glance.includes('passkeys')">
              <template #header><h2 class="font-semibold text-highlighted">{{ t.webauthn_login_passkeys }}</h2></template>
              <UButton id="passkeys" :to="classicUrl('security', 'classic-once')" size="xl" color="neutral" variant="outline" icon="i-lucide-fingerprint" trailing-icon="i-lucide-external-link">{{ t.me_passkeys_manage }}</UButton>
            </UCard>
          </template>

          <form v-else-if="state.section === 'settings'" id="settings-form" class="space-y-4" @submit.prevent="flow.save()">
            <UCard>
              <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_preferences_identity }}</h2></template>
              <p v-if="!config.rights.identity" id="identity-managed" class="text-muted">{{ t.me_identity_managed }}</p>
              <div v-else class="space-y-4">
                <div class="grid sm:grid-cols-2 gap-4">
                  <UFormField :label="t.name"><UInput id="s-name" v-model="state.values.name" size="xl" class="w-full" autocomplete="given-name" /></UFormField>
                  <UFormField :label="t.lastname"><UInput id="s-lastname" v-model="state.values.lastname" size="xl" class="w-full" autocomplete="family-name" /></UFormField>
                </div>
                <UFormField :label="t.email"><UInput id="s-email" v-model="state.values.email" type="email" size="xl" class="w-full" autocomplete="email" /></UFormField>
                <UFormField :label="t.profile_picture" :help="t.avatar_upload_hint">
                  <div class="flex flex-wrap gap-2">
                    <input id="s-picker" ref="picker" type="file" accept="image/png,image/jpeg" class="hidden" :aria-label="t.profile_picture" @change="picked">
                    <UButton id="s-picture" size="xl" color="neutral" variant="outline" icon="i-lucide-image-up" :loading="state.picture.busy" @click="picker.click()">{{ t.me_picture_choose }}</UButton>
                    <UButton v-if="state.picture.own" id="s-picture-delete" size="xl" color="error" variant="ghost" icon="i-lucide-trash-2" @click="state.picture.asked = true">{{ t.delete }}</UButton>
                  </div>
                </UFormField>
              </div>
            </UCard>
            <UCard>
              <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_preferences_display }}</h2></template>
              <div class="space-y-4">
                <div class="grid sm:grid-cols-2 gap-4">
                  <UFormField v-if="config.rights.language" :label="t.language"><USelectMenu id="s-language" v-model="state.values.language" value-key="value" :items="config.languages" size="xl" class="w-full" :search-input="{ placeholder: t.me_search }" /></UFormField>
                  <UFormField v-if="config.rights.timezone" :label="t.timezone_selection"><USelectMenu id="s-timezone" v-model="state.values.timezone" value-key="value" :items="config.timezones" virtualize size="xl" class="w-full" :search-input="{ placeholder: t.me_search }" /></UFormField>
                </div>
                <USwitch id="s-split" v-model="state.values.splitView" size="lg" :label="t.items_page_split_view_mode" />
                <USwitch id="s-subfolders" v-model="state.values.subfolders" size="lg" :label="t.show_subfolders_in_main_view" />
                <p v-if="config.newItemsPage" class="text-sm text-muted">{{ t.me_classic_only }}</p>
              </div>
            </UCard>
            <div class="flex gap-2 sticky bottom-0 bg-muted py-3">
              <UButton id="s-save" type="submit" size="xl" :loading="state.saving" :disabled="!dirty">{{ t.save }}</UButton>
              <UButton v-if="dirty" id="s-undo" size="xl" color="neutral" variant="ghost" @click="flow.undo()">{{ t.cancel }}</UButton>
            </div>
          </form>

          <UCard v-else :ui="{ body: 'p-0 sm:p-0' }">
            <template #header>
              <h2 class="font-semibold text-highlighted">{{ t.profile_section_activity }}</h2>
              <p class="text-sm text-muted">{{ t.profile_activity_tip }}</p>
            </template>
            <ul id="timeline" class="divide-y divide-default">
              <li v-for="(line, index) in config.timeline" :key="index" class="px-4 sm:px-6 py-3 sm:flex gap-4">
                <span class="block shrink-0 sm:w-44 text-sm text-muted sm:leading-6">{{ line.date }}</span>
                <span class="break-words min-w-0">{{ line.text }}<template v-if="line.item"> <strong class="font-medium text-highlighted">{{ line.item }}</strong></template></span>
              </li>
              <li v-if="!config.timeline.length" class="px-4 sm:px-6 py-3 text-muted">{{ t.me_none }}</li>
            </ul>
          </UCard>
        </main>
      </div>
    </div>

    <UModal v-model:open="state.picture.asked" :title="t.delete_current_avatar" :description="t.delete_current_avatar_confirm" :close="false">
      <template #footer>
        <UButton id="d-cancel" size="lg" class="min-h-11" color="neutral" variant="outline" autofocus @click="state.picture.asked = false">{{ t.cancel }}</UButton>
        <UButton id="d-ok" size="lg" class="min-h-11" color="error" :loading="state.picture.busy" @click="flow.removePicture()">{{ t.delete }}</UButton>
      </template>
    </UModal>
  </UApp>
</template>
