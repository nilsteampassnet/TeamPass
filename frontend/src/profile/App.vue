<script setup>
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import AppBar from '../frame/AppBar.vue'
import AdvancedSection from './AdvancedSection.vue'
import ShortcutsCard from '../frame/ShortcutsCard.vue'
import DevicesSection from './DevicesSection.vue'
import ExtensionSection from './ExtensionSection.vue'
import PasskeysCard from './PasskeysCard.vue'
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
  devices: 'i-lucide-smartphone',
  advanced: 'i-lucide-wrench'
}
const ACTIVITY_ICONS = {
  connection: 'i-lucide-log-in',
  disconnect: 'i-lucide-log-out',
  passkey: 'i-lucide-fingerprint',
  request: 'i-lucide-key-round',
  view: 'i-lucide-eye',
  create: 'i-lucide-plus',
  edit: 'i-lucide-pencil',
  device: 'i-lucide-smartphone',
  extension: 'i-lucide-puzzle',
  security: 'i-lucide-shield',
  alert: 'i-lucide-triangle-alert',
  activity: 'i-lucide-info'
}
const activityColor = kind => {
  if (kind === 'connection' || kind === 'passkey') return 'text-success'
  return kind === 'alert' ? 'text-warning' : 'text-muted'
}
const NAMES = {
  overview: t.profile_section_overview,
  security: t.profile_section_security,
  settings: t.profile_section_preferences,
  timeline: t.profile_section_activity,
  extension: t.profile_section_extension,
  devices: t.device_pairing_mobile_application,
  advanced: t.profile_section_advanced
}

const picker = ref(null)
const measured = ref(false)

const menu = computed(() => [config.sections.map(section => ({
  label: NAMES[section], icon: ICONS[section], active: state.section === section, onSelect: () => flow.open(section)
}))])

const extensionStatus = computed(() => !state.extension.probed || !config.extension?.allowed
  ? ''
  : !state.extension.detected
      ? t.profile_extension_status_absent
      : state.extension.configured ? t.profile_extension_status_ready : t.profile_extension_status_todo)
const passkeyNames = computed(() => state.passkeys.list.map(passkey => passkey.label).join(', '))
const glance = computed(() => [
  config.rights.password && ['password', 'security', 'i-lucide-lock', t.password, state.passwordSummary || t.index_change_pw],
  config.passkeys && ['passkeys', 'security', 'i-lucide-fingerprint', t.webauthn_login_passkeys, passkeyNames.value || (state.passkeys.loaded ? t.webauthn_login_none : '')],
  config.extension && ['extension', 'extension', 'i-lucide-puzzle', t.profile_section_extension, extensionStatus.value || t.profile_section_extension_tip],
  config.devices && ['devices', 'devices', 'i-lucide-smartphone', t.device_pairing_mobile_application, t.device_pairing_section_tip]
].filter(Boolean))

const fullName = computed(() => `${state.saved.name} ${state.saved.lastname}`.trim() || config.user.login)
const initials = computed(() => fullName.value.split(/\s+/).map(word => word[0]).slice(0, 2).join('').toUpperCase())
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
const copy = async value => {
  const copied = await window.tpClipboardCopy(value)
  if (!copied) {
    props.shell.toast.add({ title: t.clipboard_error, color: 'error' })
  }
  return copied
}
const picked = event => {
  flow.sendPicture(event.target.files[0])
  // The same file can be chosen again
  event.target.value = ''
}
const dialogIcon = computed(() => ({ password: 'i-lucide-lock-keyhole', text: 'i-lucide-pencil' })[state.dialog.kind] ??
  (state.dialog.color === 'error' ? 'i-lucide-triangle-alert' : 'i-lucide-circle-help'))
</script>

<template>
  <UApp :toaster="{ position: 'bottom-center' }">
    <div class="min-h-dvh bg-muted text-default">
      <AppBar :config="config" :session-left="state.sessionLeft" :extend-session="flow.extendSession" page="profile" :title="t.my_profile" class="sticky top-0 z-20" :classic="{ tab: state.section }" :name="fullName" :picture="state.picture.url" />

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
          </UDropdownMenu>
          <nav id="sections" :aria-label="t.my_profile" class="max-lg:hidden">
            <UNavigationMenu orientation="vertical" :items="menu" :ui="{ link: 'min-h-11 text-base' }" />
          </nav>
        </div>

        <main class="space-y-4 min-w-0">
          <template v-if="state.section === 'overview'">
            <UCard v-if="glance.length" :ui="{ body: 'p-0 sm:p-0' }">
              <template #header><h2 class="font-semibold text-highlighted">{{ t.profile_glance_title }}</h2></template>
              <ul class="divide-y divide-default">
                <li v-for="[name, section, icon, title, text] in glance" :key="name">
                  <button :id="'glance-' + name" type="button" class="w-full flex items-center gap-4 px-4 sm:px-6 py-3 text-start cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click="flow.open(section)">
                    <UIcon :name="icon" class="size-5 text-primary shrink-0" />
                    <span class="flex-1 min-w-0"><span class="block font-medium text-highlighted">{{ title }}</span><span class="block text-sm text-muted break-words">{{ text }}</span></span>
                    <UIcon name="i-lucide-chevron-right" class="size-5 text-dimmed" />
                  </button>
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
            <PasskeysCard v-if="config.passkeys" :config="config" :state="state.passkeys" :flow="flow.passkeys" />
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
                <USwitch id="s-subfolders" v-model="state.values.subfolders" size="lg" :label="t.show_subfolders_in_main_view" />
                <p v-if="config.newItemsPage" class="text-sm text-muted">{{ t.me_classic_only }}</p>
              </div>
            </UCard>
            <ShortcutsCard v-if="config.frame.menu" :config="config" />
            <div class="flex gap-2 sticky bottom-0 bg-muted py-3">
              <UButton id="s-save" type="submit" size="xl" :loading="state.saving" :disabled="!dirty">{{ t.save }}</UButton>
              <UButton v-if="dirty" id="s-undo" size="xl" color="neutral" variant="ghost" @click="flow.undo()">{{ t.cancel }}</UButton>
            </div>
          </form>

          <ExtensionSection v-else-if="state.section === 'extension'" :config="config" :state="state" :flow="flow" :copy="copy" :status="extensionStatus" />
          <DevicesSection v-else-if="state.section === 'devices'" :config="config" :state="state.devices" :flow="flow.devices" />
          <AdvancedSection v-else-if="state.section === 'advanced'" :config="config" :state="state.access" :flow="flow.access" :copy="copy" />

          <UCard v-else :ui="{ body: 'p-0 sm:p-0' }">
            <template #header>
              <h2 class="font-semibold text-highlighted">{{ t.profile_section_activity }}</h2>
              <p class="text-sm text-muted">{{ t.profile_activity_tip }}</p>
              <nav class="grid grid-cols-2 md:grid-cols-4 gap-2 mt-3" :aria-label="t.profile_section_activity">
                <UButton v-for="link in config.activityLinks" :key="link.href" :href="link.href"
                  class="justify-center text-center whitespace-normal break-words"
                  :variant="link.active ? 'solid' : 'outline'" :aria-current="link.active ? 'page' : undefined">
                  {{ link.label }}
                </UButton>
              </nav>
            </template>
            <div id="timeline">
              <section v-for="group in config.timeline" :key="group.day">
                <h3 class="flex items-center gap-2 px-4 sm:px-6 py-2.5 bg-muted text-sm font-semibold text-toned">
                  <UIcon name="i-lucide-calendar" class="size-4 text-muted" aria-hidden="true" />
                  <time :datetime="group.day">{{ group.date }}</time>
                </h3>
                <ul class="divide-y divide-default">
                  <li v-for="(line, index) in group.entries" :key="index" class="flex items-start gap-3 px-4 sm:px-6 py-3">
                    <UIcon :name="ACTIVITY_ICONS[line.kind]" class="size-5 shrink-0 mt-0.5" :class="activityColor(line.kind)" aria-hidden="true" />
                    <div class="flex-1 min-w-0 sm:flex gap-3">
                      <span class="block shrink-0 min-w-20 text-muted text-sm tabular-nums sm:leading-6">{{ line.time }}</span>
                      <div class="min-w-0 break-words">
                        {{ line.text }}
                        <strong v-if="line.item" class="block font-medium text-highlighted">{{ line.item }}</strong>
                      </div>
                    </div>
                    <UBadge v-if="line.channel" :color="line.channel === 'api' ? 'primary' : 'neutral'" variant="subtle" class="rounded-full">
                      {{ line.channel === 'api' ? t.api : t.logs_channel_web }}
                    </UBadge>
                  </li>
                </ul>
              </section>
              <p v-if="!config.timeline.length" class="px-4 sm:px-6 py-3 text-muted">{{ t.no_recent_activity }}</p>
            </div>
          </UCard>
        </main>
      </div>
    </div>

    <UModal v-model:open="state.picture.asked" :description="t.delete_current_avatar_confirm" :close="false">
      <template #title><DialogTitle icon="i-lucide-trash-2" tone="error">{{ t.delete_current_avatar }}</DialogTitle></template>
      <template #footer>
        <UButton id="d-cancel" size="lg" class="min-h-11" color="neutral" variant="outline" autofocus @click="state.picture.asked = false">{{ t.cancel }}</UButton>
        <UButton id="d-ok" size="lg" class="min-h-11" color="error" :loading="state.picture.busy" @click="flow.removePicture()">{{ t.delete }}</UButton>
      </template>
    </UModal>

    <UModal :open="state.dialog.open" :description="state.dialog.text" :close="false" @update:open="value => value || flow.giveUp()">
      <template #title><DialogTitle :icon="dialogIcon" :tone="state.dialog.color === 'error' ? 'error' : 'primary'">{{ state.dialog.title }}</DialogTitle></template>
      <template v-if="state.dialog.subject || state.dialog.kind" #body>
        <p v-if="state.dialog.subject" class="font-medium text-highlighted break-words">{{ state.dialog.subject }}</p>
        <form v-if="state.dialog.kind" id="dialog-form" class="space-y-3" @submit.prevent="flow.confirm()">
          <input v-if="state.dialog.kind === 'password'" type="text" name="username" autocomplete="username" :value="config.user.login" class="hidden" readonly>
          <PasswordInput v-if="state.dialog.kind === 'password'" id="dialog-password" v-model="state.dialog.value" :label="t.current_password" autocomplete="current-password" :texts="t" />
          <UInput v-else id="dialog-text" v-model="state.dialog.value" size="xl" maxlength="100" class="w-full" :aria-label="state.dialog.title" autocomplete="off" />
          <p v-if="state.dialog.problem" id="dialog-problem" role="alert" class="text-error">{{ state.dialog.problem }}</p>
        </form>
      </template>
      <template #footer>
        <UButton id="dialog-cancel" size="lg" class="min-h-11" color="neutral" variant="outline" @click="flow.giveUp()">{{ t.cancel }}</UButton>
        <UButton id="dialog-ok" size="lg" class="min-h-11" :color="state.dialog.color" v-bind="state.dialog.kind ? { type: 'submit', form: 'dialog-form' } : { onClick: () => flow.confirm() }">{{ state.dialog.action }}</UButton>
      </template>
    </UModal>
  </UApp>
</template>
