<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import DescriptionEditor from './DescriptionEditor.vue'
import IconPicker from './IconPicker.vue'
import { folderChoices } from './actions.js'
import { fieldsOfFolder, isDirty } from './form.js'
import { KINDS, LEVELS, MAX_WORDS, SEPARATORS, adviceOf, applyRules, delayOf, isStrong, readOptions, rulesOf, saveOptions } from './generator.js'
import { sizeText } from '../shared/text.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  // Loads the measure of the passwords, then measures
  loadMeasure: { type: Function, required: true },
  measure: { type: Function, required: true }
})
const { config, flow } = props
const { settings } = config
const actions = flow.form
const t = config.texts

const form = computed(() => props.state.form)
const values = computed(() => form.value.values)
const errors = computed(() => form.value.errors)
const dirty = computed(() => isDirty(form.value))
const locked = computed(() => form.value.managed)

// ---- folder
const folders = computed(() => folderChoices(props.state.folders, values.value.folder))

// ---- password
const shown = ref(false)
const measured = ref(false)
props.loadMeasure().then(() => { measured.value = true })
const names = [t.complex_level1, t.complex_level2, t.complex_level3, t.complex_level4, t.complex_level5]
const measures = computed(() => measured.value && values.value.password !== '' ? props.measure(values.value.password) : { score: -1, bits: 0 })
const score = computed(() => measures.value.score)
const needed = computed(() => LEVELS.findLastIndex(level => level <= form.value.level))
const tooWeak = computed(() => score.value >= 0 && score.value < needed.value)

// ---- generator
const tuning = ref(false)
const options = reactive(readOptions(name => window.localStorage.getItem(name), settings.passwordDefault))
const rules = computed(() => rulesOf(form.value.level))
const used = computed(() => applyRules(options, form.value.level, settings.passwordLength))
const kinds = computed(() => {
  const chosen = Object.keys(KINDS).filter(name => used.value[name])
  return [['lower', t.vault_generator_lower], ['upper', t.vault_generator_upper], ['digits', t.vault_generator_digits], ['symbols', t.vault_generator_symbols]]
    .map(([name, label]) => {
      const needed = rules.value.kinds.includes(name)
      return { name, label, needed, fixed: needed || (chosen.length === 1 && chosen[0] === name) }
    })
})
// An empty value is not accepted by the list
const separators = SEPARATORS.map(value => ({
  value: value || 'none', label: value === ' ' ? t.passphrase_separator_space : value || t.passphrase_separator_none
}))
const separator = computed({
  get: () => options.separator || 'none',
  set: value => { options.separator = value === 'none' ? '' : value }
})
const drawn = ref({ password: '', draw: null })
const generate = async () => {
  const draw = await actions.generate(options)
  if (draw !== null) {
    drawn.value = { password: values.value.password, draw }
    shown.value = true
  }
}
// A password typed by hand, or already there, is only replaced by the button
// The sliders say they are released before giving their value
const tuned = () => {
  saveOptions((name, value) => window.localStorage.setItem(name, value), options)
  if (values.value.password !== '' && values.value.password === drawn.value.password) {
    return generate()
  }
}
const set = (name, value) => {
  options[name] = value
  tuned()
}
const delays = [
  t.passphrase_coach_time_instant, t.passphrase_coach_time_seconds, t.passphrase_coach_time_minutes, t.passphrase_coach_time_hours,
  t.passphrase_coach_time_days, t.passphrase_coach_time_months, t.passphrase_coach_time_years, t.passphrase_coach_time_centuries,
  t.passphrase_coach_time_ages
]
const advice = computed(() => {
  const { password, draw } = drawn.value
  const own = draw !== null && password === values.value.password
  if (!own && score.value < 0) {
    return null
  }
  const { bits, more, delay } = own ? adviceOf(draw) : { bits: measures.value.bits, more: 0, delay: 0 }
  const [one, many] = options.phrase
    ? [t.passphrase_coach_add_word_one, t.passphrase_coach_add_word_many]
    : [t.passphrase_coach_add_char_one, t.passphrase_coach_add_char_many]
  return {
    summary: t.passphrase_coach_summary.replace('%bits%', bits).replace('%time%', delays[delayOf(bits)]),
    tip: more > 0
      ? (more === 1 ? one : many).replace('%count%', more).replace('%time%', delays[delay])
      : isStrong(bits) ? t.passphrase_coach_strong : ''
  }
})

// ---- one-time code
const profile = ref(false)
const algorithms = [{ label: 'SHA-1', value: 'sha1' }, { label: 'SHA-256', value: 'sha256' }, { label: 'SHA-512', value: 'sha512' }]

// ---- custom fields
const fields = computed(() => fieldsOfFolder(config, values.value.folder))
const categories = computed(() => [...new Set(fields.value.map(field => field.categoryId))].map(id => {
  const own = fields.value.filter(field => field.categoryId === id)
  return { id, name: own[0].category, fields: own }
}))
const revealed = ref({})
const kind = field => field.masked && !revealed.value[field.id] ? 'password' : field.type === 'password' ? 'text' : field.type

// ---- attachments
const picker = ref(null)
const over = ref(false)
const choose = event => {
  actions.addFiles([...event.target.files])
  event.target.value = ''
}
const drop = event => {
  over.value = false
  actions.addFiles([...event.dataTransfer.files])
}

// ---- access
const people = computed(() => {
  const list = [
    ...form.value.people.map(person => ({ label: person.name, value: 'u' + person.id })),
    ...form.value.roles.map(role => ({ label: t.vault_role.replace('#name#', role.name), value: 'r' + role.id }))
  ]
  // Someone who cannot open the folder any more stays on the list until removed on purpose
  const missing = values.value.restricted.filter(one => !list.some(other => other.value === one))
  return [...list, ...missing.map(one => ({ label: '#' + one.slice(1), value: one }))]
})
const mails = computed(() => form.value.people.filter(person => person.email !== '').map(person => ({ label: person.name, value: person.email })))
const deletions = [
  { label: t.vault_deletion_never, value: 'never' },
  { label: t.vault_deletion_views, value: 'views' },
  { label: t.vault_deletion_date, value: 'date' }
]
const more = ref(false)
watch(() => form.value?.loading, loading => {
  if (loading === false) {
    const { restricted, renews, deletion } = values.value
    more.value = restricted.length > 0 || renews || deletion !== 'never'
  }
}, { immediate: true })

const save = async () => {
  await actions.save()
  if (form.value !== null && Object.keys(errors.value).length > 0) {
    if (errors.value.renewal || errors.value.deletion) {
      more.value = true
    }
    await nextTick()
    document.querySelector('#item-form [aria-invalid="true"]')?.focus()
  }
}
const onKey = event => {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault()
    save()
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <!-- Not submitted by Enter, which also adds a tag: Ctrl+S saves -->
  <form id="item-form" class="@container pb-12" novalidate autocomplete="off" :aria-busy="form.loading || form.saving" @submit.prevent>
    <header class="sticky top-0 z-10 bg-default border-b border-default px-4 sm:px-6 py-2 flex items-center gap-2 min-h-15">
      <h2 class="flex-1 min-w-0 font-semibold text-highlighted text-lg leading-tight truncate">
        {{ form.isNew ? t.vault_new_item : t.vault_edit }}
        <span v-if="dirty" id="unsaved" class="block text-sm font-normal text-muted truncate">{{ t.item_form_unsaved_changes }}</span>
      </h2>
      <UButton id="cancel" color="neutral" variant="ghost" size="lg" class="min-h-11" :disabled="form.saving" @click="actions.leave()">{{ t.cancel }}</UButton>
      <UButton id="save" size="lg" class="min-h-11" :loading="form.saving || form.sending > 0" :disabled="form.loading || form.lockLost" @click="save">{{ t.save }}</UButton>
    </header>

    <LoadingBones v-if="form.loading" id="form-bones" class="px-4 sm:px-6 pt-5" shape="form" :label="t.loading" />
    <div v-else class="px-4 sm:px-6 pt-5 space-y-5">
      <UAlert v-if="form.lockLost" id="lock-lost" role="alert" color="warning" variant="subtle" icon="i-lucide-lock" :title="t.edition_lock_lost" :ui="{ title: 'text-highlighted' }" />
      <UAlert v-if="form.changed" id="form-changed" role="alert" color="warning" variant="subtle" icon="i-lucide-users-round" :title="form.changed" :ui="{ title: 'text-highlighted' }" />
      <UAlert v-if="form.problem" id="form-problem" role="alert" color="error" variant="subtle" icon="i-lucide-circle-alert" :title="form.problem" :ui="{ title: 'text-highlighted whitespace-pre-line' }" />

      <UFormField :label="t.label" :error="errors.label" required>
        <div class="flex gap-2">
          <IconPicker id="pick-icon" v-model="values.icon" :texts="t" fallback="i-lucide-key-round" />
          <UInput id="f-label" v-model="values.label" size="xl" class="flex-1" :autofocus="form.isNew" />
        </div>
      </UFormField>

      <UFormField :label="t.folder">
        <USelectMenu id="f-folder" :model-value="values.folder" value-key="value" :items="folders" size="xl" class="w-full" :search-input="{ placeholder: t.vault_search_folder }" @update:model-value="actions.changeFolder" />
      </UFormField>

      <UAlert v-if="locked" color="info" variant="subtle" icon="i-lucide-refresh-cw" :title="t.vault_managed_fields" :ui="{ title: 'text-highlighted' }" />
      <UAlert v-if="form.credential" id="f-credential" color="warning" variant="subtle" icon="i-lucide-server" :title="t.lapr_item_credential_notice" :ui="{ title: 'text-highlighted' }" />
      <UFormField :label="t.vault_login">
        <UInput id="f-login" v-model="values.login" size="xl" class="w-full" autocomplete="off" :disabled="locked" />
      </UFormField>

      <div>
        <UFormField :label="t.index_password" :error="errors.password">
          <UInput id="f-password" v-model="values.password" size="xl" class="w-full" :type="shown ? 'text' : 'password'" autocomplete="new-password" spellcheck="false" autocapitalize="off" :disabled="locked" :maxlength="settings.passwordLength || undefined" :ui="{ base: 'font-mono pe-13', trailing: 'pe-1' }">
            <template #trailing>
              <UButton id="f-password-show" :icon="shown ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="(shown ? t.vault_hide : t.vault_show).replace('#what#', t.index_password)" @click="shown = !shown" />
            </template>
          </UInput>
        </UFormField>
        <template v-if="!locked">
          <div v-if="score >= 0" class="flex items-center gap-3 mt-2">
            <UProgress :model-value="score + 1" :max="5" :color="tooWeak || score === 0 ? 'error' : score === 1 ? 'warning' : 'success'" class="flex-1" :aria-label="t.vault_strength" />
            <span id="f-strength" class="text-sm text-muted">{{ names[score] }}</span>
          </div>
          <p v-if="needed > 0 && !form.personal" id="f-needed" class="text-sm mt-1" :class="tooWeak ? 'text-warning' : 'text-muted'">{{ t.vault_level_needed.replace('#level#', names[needed]) }}</p>
          <p v-if="advice" id="f-advice" class="text-sm text-muted mt-1">{{ advice.summary }} {{ advice.tip }}</p>
          <div class="flex gap-2 mt-2">
            <UButton id="generate" icon="i-lucide-sparkles" color="neutral" variant="outline" size="lg" class="min-h-11" loading-auto @click="generate">{{ t.generate }}</UButton>
            <UButton id="generate-options" color="neutral" variant="ghost" size="lg" class="min-h-11" :trailing-icon="tuning ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" :aria-expanded="tuning" @click="tuning = !tuning">{{ t.vault_generator_options }}</UButton>
          </div>
          <div v-if="tuning" class="mt-3 rounded-lg bg-muted p-4 space-y-4">
            <USwitch id="f-phrase" :model-value="options.phrase" size="lg" :label="t.vault_generator_phrase" @update:model-value="set('phrase', $event)" />
            <template v-if="options.phrase">
              <UFormField :label="t.vault_generator_words.replace('#size#', used.words)"><USlider id="g-words" :model-value="used.words" :min="rules.words" :max="MAX_WORDS" class="py-3" @update:model-value="options.words = $event" @change="nextTick(tuned)" /></UFormField>
              <UFormField :label="t.passphrase_separator"><USelect id="g-separator" v-model="separator" :items="separators" size="xl" class="w-full" @update:model-value="tuned" /></UFormField>
              <USwitch id="g-capitals" :model-value="used.capitals" size="lg" :label="t.passphrase_capitalize" :disabled="rules.capitals" :description="rules.capitals ? t.vault_generator_needed : undefined" @update:model-value="set('capitals', $event)" />
            </template>
            <template v-else>
              <UFormField :label="t.vault_generator_length.replace('#size#', used.size)"><USlider id="g-size" :model-value="used.size" :min="rules.size" :max="Math.max(rules.size, settings.passwordLength || 64)" class="py-3" @update:model-value="options.size = $event" @change="nextTick(tuned)" /></UFormField>
              <USwitch v-for="item in kinds" :id="'g-' + item.name" :key="item.name" :model-value="used[item.name]" size="lg" :label="item.label" :disabled="item.fixed" :description="item.needed ? t.vault_generator_needed : undefined" @update:model-value="set(item.name, $event)" />
            </template>
          </div>
        </template>
      </div>

      <div class="grid @xl:grid-cols-2 gap-5">
        <UFormField :label="t.vault_web_address"><UInput id="f-url" v-model="values.url" size="xl" class="w-full" inputmode="url" autocapitalize="off" /></UFormField>
        <UFormField :label="t.email"><UInput id="f-email" v-model="values.email" size="xl" class="w-full" inputmode="email" autocapitalize="off" /></UFormField>
      </div>

      <div class="space-y-3">
        <USwitch id="f-otp" v-model="values.otpOn" size="lg" :label="t.enabled_otp_for_item" :description="t.vault_otp_help" />
        <template v-if="values.otpOn || form.otpUnreadable">
          <p v-if="form.otpUnreadable" class="text-warning">{{ t.otp_secret_unreadable }}</p>
          <UFormField :label="t.vault_otp_secret">
            <UInput id="f-otp-secret" :model-value="values.otpSecret" size="xl" class="w-full" :type="shown ? 'text' : 'password'" autocomplete="off" spellcheck="false" :ui="{ base: 'font-mono' }" @update:model-value="actions.setOtpSecret" />
          </UFormField>
          <USwitch v-if="form.otpUnreadable" v-model="values.otpRemove" size="lg" :label="t.otp_remove_unreadable_secret" />
          <UButton color="neutral" variant="ghost" size="lg" class="min-h-11" :trailing-icon="profile ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" :aria-expanded="profile" @click="profile = !profile">{{ t.vault_generator_options }}</UButton>
          <div v-if="profile" class="rounded-lg bg-muted p-4 grid @xl:grid-cols-2 gap-4">
            <UFormField :label="t.otp_algorithm"><USelect v-model="values.otpAlgorithm" :items="algorithms" size="xl" class="w-full" /></UFormField>
            <UFormField :label="t.otp_digits"><USelect v-model="values.otpDigits" :items="[6, 8]" size="xl" class="w-full" /></UFormField>
            <UFormField :label="t.otp_period"><UInputNumber v-model="values.otpPeriod" :min="1" :max="settings.otpMaxPeriod" size="xl" class="w-full" /></UFormField>
            <UFormField :label="t.phone_number"><UInput v-model="values.otpPhone" size="xl" class="w-full" type="tel" /></UFormField>
          </div>
        </template>
      </div>

      <div>
        <span id="f-description-label" class="block font-medium text-default mb-1">{{ t.description }}</span>
        <DescriptionEditor v-model="values.description" :texts="t" labelledby="f-description-label" />
      </div>

      <UFormField :label="t.tags" :error="errors.tags">
        <UInputTags id="f-tags" v-model="values.tags" size="xl" class="w-full" add-on-blur add-on-paste :delimiter="/[\s,;]+/" :placeholder="t.vault_tags_add" :ui="{ item: 'text-base gap-2 py-1', itemDelete: 'size-8 grid place-items-center' }" />
      </UFormField>

      <section v-for="category in categories" :key="category.id">
        <h3 class="font-semibold text-highlighted mb-3">{{ category.name || t.fields }}</h3>
        <div class="grid @xl:grid-cols-2 gap-5">
          <UFormField
            v-for="field in category.fields" :key="field.id" :label="field.title" :required="field.mandatory" :error="errors['field' + field.id]"
            :help="form.unreadableFields.includes(field.id) ? t.vault_field_unreadable : undefined" :class="field.type === 'textarea' && '@xl:col-span-2'"
          >
            <UTextarea v-if="field.type === 'textarea'" :id="'f-field-' + field.id" v-model="values.fields[field.id]" size="xl" class="w-full" :rows="2" autoresize />
            <UInput v-else :id="'f-field-' + field.id" :model-value="values.fields[field.id]" size="xl" class="w-full" :type="kind(field)" autocomplete="off" :ui="{ trailing: 'pe-1' }" @update:model-value="value => { values.fields[field.id] = String(value ?? '') }">
              <template v-if="field.masked" #trailing>
                <UButton :icon="revealed[field.id] ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="(revealed[field.id] ? t.vault_hide : t.vault_show).replace('#what#', field.title)" @click="revealed[field.id] = !revealed[field.id]" />
              </template>
            </UInput>
          </UFormField>
        </div>
        <USwitch
          v-if="settings.templates" :id="'f-template-' + category.id" class="mt-4" size="lg" :label="t.main_template" :description="t.vault_template_help"
          :model-value="values.template === category.id" @update:model-value="chosen => { values.template = chosen ? category.id : 0 }"
        />
      </section>

      <section>
        <h3 id="f-files-label" class="font-semibold text-highlighted mb-3">{{ t.attachments }}</h3>
        <ul v-if="form.files.length + form.uploads.length > 0" id="f-files" class="space-y-2 mb-3">
          <li v-for="file in form.files" :key="file.id" class="flex items-center gap-3 rounded-lg border border-default ps-3 py-1">
            <UIcon name="i-lucide-file-text" class="size-5 text-muted shrink-0" />
            <span class="flex-1 min-w-0"><span class="block truncate" :class="file.removed && 'line-through text-muted'" :title="file.name">{{ file.name }}</span><span class="text-sm" :class="file.removed ? 'text-warning' : 'text-muted'">{{ file.removed ? t.item_attachments_removed_pending_save : file.size }}</span></span>
            <UButton v-if="file.isImage" icon="i-lucide-eye" color="neutral" variant="ghost" class="see-image size-11 justify-center" :aria-label="`${t.see} : ${file.name}`" @click="flow.actions.seeImage(file)" />
            <UButton :icon="file.removed ? 'i-lucide-undo-2' : 'i-lucide-x'" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="`${file.removed ? t.item_attachments_undo_removal : t.item_attachments_remove_pending} : ${file.name}`" @click="file.removed = !file.removed" />
          </li>
          <li v-for="(file, index) in form.uploads" :key="'new' + index" class="flex items-center gap-3 rounded-lg border border-default ps-3 py-1">
            <UIcon :name="file.failed ? 'i-lucide-circle-alert' : 'i-lucide-file-up'" class="size-5 shrink-0" :class="file.failed ? 'text-error' : 'text-muted'" />
            <span class="flex-1 min-w-0" aria-live="polite">
              <span class="block truncate" :title="file.name">{{ file.name }}</span>
              <span class="text-sm" :class="file.failed ? 'text-error' : 'text-muted'">{{ file.failed || (file.id > 0 ? t.item_attachments_uploaded_pending_save : `${file.percent} %, ${sizeText(file.size)}`) }}</span>
              <UProgress v-if="!file.failed && file.id === 0" :model-value="file.percent" size="sm" class="my-1" :aria-label="file.name" />
            </span>
            <UButton icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="`${t.item_attachments_remove_pending} : ${file.name}`" @click="actions.removeUpload(file)" />
          </li>
        </ul>
        <button
          id="f-drop" type="button" class="w-full rounded-lg border border-dashed p-5 text-center text-muted cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary"
          :class="over ? 'border-primary bg-primary/10' : 'border-accented'" @click="picker.click()" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop"
        >
          <UIcon name="i-lucide-upload" class="size-6 mx-auto" />
          <span class="block">{{ t.item_attachments_drop_hint }}</span>
          <span v-if="settings.fileSize > 0" class="block text-sm">{{ t.item_attachments_max_size.replace('%s', sizeText(settings.fileSize)) }}</span>
        </button>
        <input id="f-picker" ref="picker" type="file" multiple hidden aria-labelledby="f-files-label" @change="choose">
      </section>

      <section class="rounded-lg border border-default">
        <h3>
          <button id="f-more" type="button" class="w-full flex items-center gap-2 px-4 min-h-12 py-2 font-semibold text-highlighted text-start cursor-pointer" :aria-expanded="more" @click="more = !more">
            <span class="flex-1">{{ t.vault_form_more }}</span><UIcon :name="more ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'" class="size-5 text-muted" />
          </button>
        </h3>
        <div v-if="more" class="px-4 pb-4 space-y-5">
          <UFormField v-if="!form.personal" :label="t.vault_restricted" :help="t.vault_restricted_help">
            <USelectMenu id="f-restricted" v-model="values.restricted" multiple value-key="value" :items="people" size="xl" class="w-full"><template #empty>{{ t.vault_no_choice }}</template></USelectMenu>
          </UFormField>
          <USwitch v-if="settings.everyoneEdits && !form.personal" id="f-everyone" v-model="values.everyoneEdits" size="lg" :label="t.anyone_can_modify" />
          <UFormField v-if="!form.personal" :label="t.anounce_item_by_email">
            <USelectMenu id="f-notified" v-model="values.notified" multiple value-key="value" :items="mails" size="xl" class="w-full"><template #empty>{{ t.vault_no_choice }}</template></USelectMenu>
          </UFormField>
          <USwitch id="f-renews" v-model="values.renews" size="lg" :label="t.item_renewal_enable" :description="t.item_renewal_help" :disabled="locked || form.credential" />
          <UFormField v-if="values.renews" :label="t.item_renewal_period" :error="errors.renewal"><UInputNumber id="f-renewal" v-model="values.renewalDays" :min="1" :max="36500" size="xl" class="w-full max-w-60" :disabled="locked || form.credential" /></UFormField>
          <template v-if="settings.automaticDeletion">
            <UFormField :label="t.vault_auto_deletion"><USelect id="f-deletion" v-model="values.deletion" :items="deletions" size="xl" class="w-full" /></UFormField>
            <UFormField v-if="values.deletion === 'views'" :label="t.vault_deletion_views_count"><UInputNumber v-model="values.deletionViews" :min="1" size="xl" class="w-full max-w-60" /></UFormField>
            <UFormField v-if="values.deletion === 'date'" :label="t.vault_deletion_date" :error="errors.deletion"><UInput id="f-deletion-date" v-model="values.deletionDate" type="date" size="xl" class="w-full max-w-60" /></UFormField>
          </template>
        </div>
      </section>
    </div>
  </form>
</template>
