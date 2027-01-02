<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { toText } from '../shared/text.js'
import { createTheme, themeBrowser } from '../shared/theme.js'
import BrandPanel from './BrandPanel.vue'
import QrCode from '../shared/QrCode.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts
// Look chosen on the other pages
createTheme(reactive({}), useAppConfig().ui.colors, themeBrowser())

const showPassword = ref(false)
const editDuration = ref(false)
const newYubikey = ref(false)

const isTemporaryCode = computed(() => state.codeKind === 'temporary')
const locked = computed(() => state.busy || state.leaving)
const isSecondFactor = computed(() => ['webauthn', 'google', 'yubico', 'duo'].includes(state.screen))
const title = computed(() => ({
  credentials: toText(config.title) || t.index_get_identified,
  webauthn: t.login_passkey_title,
  google: state.codeKind === 'setup' ? t.login_code_setup_title : state.qrText !== '' ? t.login_qr_title : t.login_code_title,
  yubico: t.login_yubikey_title,
  duo: 'Duo Security',
  wait: t.please_wait,
  refresh: t.login_page_refresh_needed
}[state.screen]))
const otherMethods = computed(() => [
  { value: 'webauthn', label: t.webauthn_login_2fa_label, icon: 'i-lucide-fingerprint' },
  { value: 'google', label: t.login_method_code, icon: 'i-lucide-smartphone' },
  { value: 'yubico', label: 'YubiKey', icon: 'i-lucide-usb' },
  { value: 'duo', label: 'Duo Security', icon: 'i-lucide-bell-ring' }
].filter(method => state.methods.includes(method.value) && method.value !== state.screen))
const noticeIcon = computed(() => ({
  error: 'i-lucide-circle-alert',
  warning: 'i-lucide-triangle-alert',
  success: 'i-lucide-circle-check',
  info: 'i-lucide-info'
}[state.notice?.color]))
const durationSummary = computed(() => t.login_duration_summary.replace('#minutes#', state.duration))
const countdownText = computed(() => t.login_page_refresh_countdown.replace('#seconds#', state.countdown))
// Passkeys only run in a secure context (HTTPS or localhost): elsewhere the button could only fail
const showPasswordless = config.passwordless === true && window.isSecureContext === true
const passwordError = computed(() => state.missing && state.pw === '')
const loginError = computed(() => state.missing && state.login === '')

const digits = computed({
  get: () => state.code.split('').map(Number),
  set: value => { state.code = value.filter(digit => digit !== undefined && digit !== null && digit !== '').join('') }
})

const chooseMethod = method => {
  flow.chooseMethod(method)
  if (method === 'duo') {
    flow.submit()
  }
}
const setCodeKind = kind => {
  state.codeKind = kind
  state.code = ''
  state.badCode = false
  focusField()
}

// Each screen starts on the field to fill in
const focusField = async () => {
  await nextTick()
  const ids = {
    credentials: state.login === '' ? 'login' : 'pw',
    google: state.codeKind === 'setup' ? 'start-totp' : isTemporaryCode.value ? 'ga_code' : 'totp',
    yubico: 'yubico_key',
    webauthn: 'webauthn-2fa-button'
  }
  const field = document.getElementById(ids[state.screen] ?? '')
  if (field !== null) {
    (field.matches('input, button') ? field : field.querySelector('input'))?.focus()
  }
}
onMounted(focusField)
watch(() => [state.screen, state.codeKind, state.qrText, state.badCode, state.busy], () => {
  if (state.busy !== true) {
    focusField()
  }
})
watch(() => state.screen, () => { showPassword.value = false })
</script>

<template>
  <UApp>
    <div class="min-h-dvh grid lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] grid-rows-[auto_1fr] lg:grid-rows-1 bg-default">
      <BrandPanel :config="config" />

      <main class="flex justify-center lg:items-center px-5 py-8 sm:py-12" :aria-busy="locked">
        <div class="w-full max-w-sm">
          <h1 class="text-2xl font-bold text-highlighted text-balance whitespace-pre-line">{{ title }}</h1>
          <p v-if="isSecondFactor" class="mt-2 text-muted break-words">{{ t.index_login }} <strong class="text-default font-semibold">{{ state.login }}</strong></p>

          <UAlert
            v-if="state.notice"
            id="login-notice"
            class="mt-6"
            :color="state.notice.color"
            variant="subtle"
            :icon="noticeIcon"
            :title="state.notice.title || state.notice.text"
            :description="state.notice.title ? state.notice.text : undefined"
            :role="state.notice.color === 'error' ? 'alert' : 'status'"
            :ui="{ title: 'whitespace-pre-line text-highlighted', description: 'whitespace-pre-line text-default opacity-100' }"
          />

          <form v-if="state.screen === 'credentials'" class="mt-6 space-y-5" novalidate @submit.prevent="flow.submit()">
            <UFormField :label="t.index_login" name="login" :error="loginError">
              <UInput id="login" v-model="state.login" name="login" size="xl" class="w-full" icon="i-lucide-user" autocomplete="username" autocapitalize="none" spellcheck="false" :readonly="locked" @update:model-value="flow.credentialsEdited()" />
            </UFormField>
            <UFormField :label="t.index_password" name="pw" :error="passwordError">
              <UInput id="pw" v-model="state.pw" name="pw" size="xl" class="w-full" icon="i-lucide-lock" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" :readonly="locked" :ui="{ trailing: 'pe-1' }" @update:model-value="flow.credentialsEdited()">
                <template #trailing>
                  <UButton color="neutral" variant="ghost" :icon="showPassword ? 'i-lucide-eye-off' : 'i-lucide-eye'" :aria-label="showPassword ? t.login_hide_password : t.show_password" @click="showPassword = !showPassword" />
                </template>
              </UInput>
            </UFormField>
            <UButton id="but_identify_user" type="submit" size="xl" block class="min-h-12" :loading="locked" :disabled="config.upgradeRequired">{{ t.log_in }}</UButton>
            <div v-if="config.forgotPassword && state.forgotPassword" class="text-center">
              <UButton id="forgot-local-password-link" variant="link" :disabled="locked" @click="flow.forgotLocalPassword()">{{ t.forgot_local_password }}</UButton>
            </div>

            <template v-if="showPasswordless || config.oauth2.enabled">
              <USeparator :label="t.login_or" />
              <div class="space-y-3">
                <UButton v-if="showPasswordless" id="but_login_with_passkey" size="xl" block color="neutral" variant="outline" icon="i-lucide-fingerprint" class="min-h-12" :disabled="locked || config.upgradeRequired" @click="flow.signInWithPasskey()">{{ t.webauthn_login_passwordless_button }}</UButton>
                <UButton v-if="config.oauth2.enabled" id="but_login_with_oauth2" size="xl" block color="neutral" variant="outline" icon="i-lucide-building-2" class="min-h-12" :disabled="locked || config.upgradeRequired" @click="flow.startOauth2()">{{ toText(config.oauth2.label) || 'OAuth2' }}</UButton>
              </div>
            </template>

            <div class="pt-1 text-sm text-muted">
              <div v-if="!editDuration" class="flex items-center justify-between gap-2">
                <span>{{ durationSummary }}</span>
                <UButton id="session-duration-change" variant="link" :disabled="locked" @click="editDuration = true">{{ t.login_duration_change }}</UButton>
              </div>
              <UFormField v-else :label="`${t.index_session_duration} (${t.minutes})`" name="session_duration">
                <UInput id="session_duration" v-model="state.duration" name="session_duration" inputmode="numeric" size="xl" class="w-full" icon="i-lucide-clock" :readonly="locked" />
              </UFormField>
            </div>
            <div class="border-t border-default pt-4 text-center">
              <UButton id="former-design" variant="link" color="neutral" icon="i-lucide-undo-2" to="index.php?ui=classic" target="_self" :disabled="locked">{{ t.ui_classic_design }}</UButton>
            </div>
          </form>

          <template v-else-if="isSecondFactor">
            <form class="mt-6 space-y-5" novalidate @submit.prevent="flow.submit()">
              <template v-if="state.screen === 'webauthn'">
                <p>{{ t.webauthn_login_2fa_prompt }}</p>
                <UButton id="webauthn-2fa-button" type="submit" size="xl" block icon="i-lucide-fingerprint" class="min-h-12" :loading="locked">{{ t.webauthn_login_2fa_button }}</UButton>
              </template>

              <template v-else-if="state.screen === 'google' && state.codeKind === 'setup'">
                <p>{{ t.login_code_setup }}</p>
                <UButton id="start-totp" type="submit" size="xl" block icon="i-lucide-mail" class="min-h-12" :loading="locked">{{ t.login_code_start }}</UButton>
              </template>

              <template v-else-if="state.screen === 'google'">
                <p>{{ state.qrText !== '' ? t.login_qr_help : (isTemporaryCode ? t.login_code_email_help : t.login_code_app_help) }}</p>
                <QrCode v-if="state.qrText !== ''" :text="state.qrText" :label="t.login_qr_title" />
                <UFormField v-if="isTemporaryCode" :label="t.login_code_temporary" name="ga_code" :error="state.badCode">
                  <UInput id="ga_code" v-model="state.code" name="ga_code" size="xl" class="w-full" icon="i-lucide-mail" autocomplete="off" autocapitalize="none" spellcheck="false" :readonly="locked" />
                </UFormField>
                <div v-else id="totp" role="group" :aria-label="t.login_method_code">
                  <UPinInput v-model="digits" :length="6" otp type="number" size="xl" class="w-full" :color="state.badCode ? 'error' : 'primary'" :highlight="state.badCode" :disabled="locked" :ui="{ root: 'flex w-full justify-between', base: 'size-12' }" @complete="nextTick(() => flow.submit())" />
                </div>
                <UButton type="submit" size="xl" block class="min-h-12" :loading="locked">{{ t.login_validate }}</UButton>
                <div v-if="state.qrText === ''" class="flex flex-col items-center">
                  <UButton id="code-kind" variant="link" :disabled="locked" @click="setCodeKind(isTemporaryCode ? 'app' : 'temporary')">{{ isTemporaryCode ? t.login_code_use_app : t.login_code_use_temporary }}</UButton>
                  <UButton id="new-temporary-code" variant="link" icon="i-lucide-mail" :disabled="locked" @click="flow.sendTemporaryCode()">{{ t.login_code_new }}</UButton>
                </div>
              </template>

              <template v-else-if="state.screen === 'yubico'">
                <p>{{ t.login_yubikey_help }}</p>
                <template v-if="newYubikey">
                  <UFormField :label="t.yubico_user_id" name="yubico_user_id"><UInput id="yubico_user_id" v-model="state.yubicoUserId" size="xl" class="w-full" autocomplete="off" :readonly="locked" /></UFormField>
                  <UFormField :label="t.yubico_user_key" name="yubico_user_key"><UInput id="yubico_user_key" v-model="state.yubicoUserKey" size="xl" class="w-full" autocomplete="off" :readonly="locked" /></UFormField>
                </template>
                <!-- The key types its code, then Enter: that submits the form -->
                <UFormField :label="t.press_your_yubico_key" name="yubico_key" :error="state.badCode">
                  <UInput id="yubico_key" v-model="state.yubicoKey" size="xl" class="w-full" icon="i-lucide-usb" autocomplete="off" :readonly="locked" />
                </UFormField>
                <UButton type="submit" size="xl" block class="min-h-12" :loading="locked">{{ t.login_validate }}</UButton>
                <div v-if="!newYubikey" class="text-center"><UButton id="register-yubiko-key" variant="link" :disabled="locked" @click="newYubikey = true">{{ t.register_new_yubiko_key }}</UButton></div>
              </template>

              <template v-else>
                <p>{{ t.login_duo_help }}</p>
                <UButton id="duo-start" type="submit" size="xl" block class="min-h-12" :loading="locked">{{ t.login_duo_start }}</UButton>
              </template>
            </form>

            <div v-if="otherMethods.length > 0" class="mt-8 border-t border-default pt-5">
              <h2 class="text-sm font-semibold text-highlighted">{{ t.login_other_method }}</h2>
              <ul class="mt-2 -mx-3">
                <li v-for="method in otherMethods" :key="method.value">
                  <UButton :id="`method-${method.value}`" color="neutral" variant="ghost" size="xl" block :icon="method.icon" trailing-icon="i-lucide-chevron-right" class="justify-start min-h-11" :ui="{ trailingIcon: 'ms-auto' }" :disabled="locked" @click="chooseMethod(method.value)">{{ method.label }}</UButton>
                </li>
              </ul>
            </div>
            <UButton id="change-account" class="mt-4 -ms-2.5" variant="link" color="neutral" icon="i-lucide-arrow-left" :disabled="locked" @click="flow.changeAccount()">{{ t.login_change_account }}</UButton>
          </template>

          <div v-else-if="state.screen === 'refresh'" class="mt-6 space-y-5" role="status">
            <p>{{ t.login_page_refresh_needed_explanation }}</p>
            <p class="text-muted">{{ countdownText }}</p>
            <UButton size="xl" block icon="i-lucide-refresh-cw" class="min-h-12" @click="flow.refreshNow()">{{ t.login_page_refresh_now }}</UButton>
          </div>

          <div v-else class="mt-6 space-y-5" role="status">
            <p>{{ t.loading_main_page }}</p>
            <UProgress :aria-label="t.in_progress" />
          </div>
        </div>
      </main>
    </div>
  </UApp>
</template>
