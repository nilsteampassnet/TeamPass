<script setup>
// Where the copies leave to. A secret stored never comes back from the server: only that there is one.
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { PLACES, keptSecrets, placeForm, placeRequest } from './backups.js'

const props = defineProps({ texts: { type: Object, required: true }, state: { type: Object, required: true }, flow: { type: Object, required: true } })
const isOpen = defineModel('open', { type: Boolean, default: false })
const emit = defineEmits(['saved'])
const t = props.texts
const HANDLER = 'sources/backups.queries.php'
const settings = ref(null)
const form = ref(null)
const tried = ref(false)
const kept = computed(() => keptSecrets(settings.value))
const hint = name => kept.value.includes(name) ? t.pilot_field_kept : ''
const isWeb = computed(() => ['webdav', 's3'].includes(form.value.destination_type))

watch(isOpen, async open => {
  settings.value = form.value = null
  tried.value = false
  if (!open) return
  const answer = await props.flow.read('externalized_get_settings', null, HANDLER)
  if (!answer) { isOpen.value = false; return }
  settings.value = answer.settings
  form.value = placeForm(answer.settings)
})
watch(form, () => { tried.value = false }, { deep: true })
// The folder of a place means nothing for another one
const choose = type => {
  if (type === form.value.destination_type) return
  form.value.destination_type = type
  form.value.target_dir = type === settings.value.destination_type ? settings.value.target_dir : ''
}
const test = async () => {
  tried.value = await props.flow.askFormer('externalized_test_destination', placeRequest(settings.value, form.value, true), {}, HANDLER) !== null
}
const save = async () => {
  if (await props.flow.askFormer('externalized_save_settings', placeRequest(settings.value, form.value, true), {}, HANDLER)) {
    isOpen.value = false
    emit('saved')
  }
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="t.pilot_place_help" :ui="{ content: 'max-w-xl' }">
    <template #title><DialogTitle icon="i-lucide-cloud-upload">{{ t.pilot_place }}</DialogTitle></template>
    <template #body>
      <LoadingBones v-if="!form" shape="form" :count="5" :label="t.loading" />
      <form v-else id="place" class="space-y-4" autocomplete="off" @submit.prevent="save">
        <div class="grid grid-cols-2 gap-2" role="group" :aria-label="t.pilot_place_kind">
          <button v-for="(icon, type) in PLACES" :id="'place-' + type" :key="type" type="button" class="min-h-11 rounded-lg border px-3 py-2 flex items-center gap-2 text-start font-medium cursor-pointer" :class="form.destination_type === type ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="form.destination_type === type" @click="choose(type)"><UIcon :name="icon" class="size-5 shrink-0" />{{ t['pilot_place_' + type] }}</button>
        </div>
        <template v-if="form.destination_type === 'sftp'">
          <div class="grid grid-cols-[1fr_7rem] gap-3">
            <UFormField :label="t.pilot_place_server"><UInput id="sftp-host" v-model="form.sftp_host" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
            <UFormField :label="t.pilot_place_port"><UInput id="sftp-port" v-model="form.sftp_port" inputmode="numeric" size="xl" class="w-full" /></UFormField>
          </div>
          <UFormField :label="t.pilot_place_print" :help="t.pilot_place_print_help"><UInput id="sftp-print" v-model="form.sftp_host_key_sha256" placeholder="SHA256:…" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
          <UFormField :label="t.pilot_place_user"><UInput id="sftp-user" v-model="form.sftp_username" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
          <UFormField :label="t.pilot_place_with"><USelect id="sftp-with" v-model="form.sftp_auth_type" value-key="id" label-key="name" :items="[{ id: 'password', name: t.pilot_place_with_password }, { id: 'private_key', name: t.pilot_place_with_key }]" size="xl" class="w-full" /></UFormField>
          <UFormField v-if="form.sftp_auth_type === 'password'" :label="t.pilot_place_password"><UInput id="sftp-password" v-model="form.sftp_password" type="password" :placeholder="hint('sftp_password')" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          <template v-else>
            <UFormField :label="t.pilot_place_key"><UTextarea id="sftp-key" v-model="form.sftp_private_key" :rows="4" :placeholder="hint('sftp_private_key')" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
            <UFormField :label="t.pilot_place_key_phrase"><UInput id="sftp-phrase" v-model="form.sftp_private_key_passphrase" type="password" :placeholder="hint('sftp_private_key_passphrase')" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          </template>
        </template>
        <UFormField v-if="form.destination_type === 'webdav'" :label="t.pilot_place_webdav_address"><UInput id="webdav-url" v-model="form.webdav_url" placeholder="https://" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
        <UFormField v-if="form.destination_type === 's3'" :label="t.pilot_place_s3_address" :help="t.pilot_place_s3_address_help"><UInput id="s3-endpoint" v-model="form.s3_endpoint" placeholder="https://" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
        <UCheckbox v-if="isWeb" id="place-http" v-model="form.allow_http" size="xl" :label="t.pilot_place_http" :description="t.pilot_place_http_help" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" />
        <div v-if="form.destination_type === 'webdav'" class="grid grid-cols-2 gap-3">
          <UFormField :label="t.pilot_place_user"><UInput id="webdav-user" v-model="form.webdav_username" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
          <UFormField :label="t.pilot_place_password"><UInput id="webdav-password" v-model="form.webdav_password" type="password" :placeholder="hint('webdav_password')" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
        </div>
        <template v-if="form.destination_type === 's3'">
          <div class="grid grid-cols-2 gap-3">
            <UFormField :label="t.pilot_place_region"><UInput id="s3-region" v-model="form.s3_region" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
            <UFormField :label="t.pilot_place_bucket"><UInput id="s3-bucket" v-model="form.s3_bucket" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
            <UFormField :label="t.pilot_place_access"><UInput id="s3-access" v-model="form.s3_access_key" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
            <UFormField :label="t.pilot_place_secret"><UInput id="s3-secret" v-model="form.s3_secret_key" type="password" :placeholder="hint('s3_secret_key')" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          </div>
          <UFormField :label="t.pilot_place_style"><USelect id="s3-style" v-model="form.s3_path_style" value-key="id" label-key="name" :items="[{ id: '1', name: t.pilot_place_style_path }, { id: '0', name: t.pilot_place_style_host }]" size="xl" class="w-full" /></UFormField>
        </template>
        <UFormField :label="form.destination_type === 's3' ? t.pilot_place_prefix : t.pilot_place_folder" :help="{ local_directory: t.pilot_place_folder_local, s3: '' }[form.destination_type] ?? t.pilot_place_folder_far"><UInput id="place-folder" v-model="form.target_dir" size="xl" class="w-full" autocapitalize="off" spellcheck="false" /></UFormField>
        <p v-if="tried" id="place-fine" class="flex items-center gap-2 text-success" role="status"><UIcon name="i-lucide-check" class="size-5 shrink-0" />{{ t.pilot_place_fine }}</p>
      </form>
    </template>
    <template #footer>
      <UButton id="place-save" type="submit" form="place" size="xl" icon="i-lucide-check" :disabled="!form || state.busy !== ''" :loading="state.busy === 'externalized_save_settings'">{{ t.pilot_fields_save }}</UButton>
      <UButton id="place-test" size="xl" color="neutral" variant="outline" icon="i-lucide-activity" :disabled="!form || state.busy !== ''" :loading="state.busy === 'externalized_test_destination'" @click="test">{{ t.pilot_try_go }}</UButton>
    </template>
  </USlideover>
</template>
