<script setup>
import { computed, ref, watch } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import ColorPicker from './ColorPicker.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import IconPicker from './IconPicker.vue'
import { folderChoices } from './actions.js'
import { parentChoices } from './folders.js'
import { LEVELS } from './generator.js'
import { sizeText } from '../shared/text.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const { settings } = config
const actions = flow.actions
const t = config.texts

// Kept while the window closes, so that its content does not vanish before it
const dialog = ref(null)
watch(() => props.state.dialog, value => { dialog.value = value ?? dialog.value }, { immediate: true })

const type = computed(() => dialog.value?.type ?? '')
const name = text => text.replace('#name#', () => dialog.value.item?.label ?? dialog.value.folder.title)
const passkeyHelp = () => t.webauthn_delete_confirm.replace(/<\/?b>/g, '').replace('#site#', () => dialog.value.item.passkey.site)
const many = text => text.replace('#count#', dialog.value.items.length)
const heading = computed(() => {
  switch (type.value) {
    case 'delete': return { title: name(t.vault_delete_question), help: t.vault_delete_help, action: t.delete, run: actions.remove }
    case 'move': return { title: t.vault_move, help: dialog.value.item.label, action: t.vault_move, run: actions.move }
    case 'copy': return { title: t.vault_copy_item, help: dialog.value.item.label, action: t.vault_copy_item, run: actions.copy }
    case 'rotate': return { title: t.lapr_rotate_now, help: dialog.value.item.label, action: t.lapr_rotate_now, run: flow.rotations.rotate }
    case 'history': return { title: t.history_insert_entry, help: dialog.value.item.label, action: t.save, run: actions.addHistory }
    case 'passkey': return { title: t.webauthn_delete, help: passkeyHelp(), action: t.delete, run: actions.removePasskey }
    case 'share': return { title: t.vault_share, help: name(t.vault_share_help), action: t.secure_send_send, run: actions.share }
    case 'send': return {
      title: t.secure_send_send_a_secret,
      help: dialog.value.note ? t.secure_send_intro : name(t.vault_send_help),
      action: dialog.value.link ? t.vault_new_link : dialog.value.recipient.trim() !== '' ? t.secure_send_email_create : t.secure_send_generate_link,
      run: dialog.value.link ? actions.anotherLink : actions.send
    }
    case 'many-delete': return { title: many(t.vault_many_delete), help: t.vault_delete_help, action: t.delete, run: actions.removeMany }
    case 'many-move': return { title: many(t.vault_many_move), help: '', action: t.vault_move, run: actions.moveMany }
    case 'folder-add': return { title: t.vault_folder_new, help: '', action: t.vault_folder_create, run: flow.folders.save }
    case 'folder-edit': return { title: t.vault_folder_edit, help: dialog.value.folder.title, action: t.save, run: flow.folders.save }
    case 'folder-copy': return { title: t.vault_folder_copy, help: dialog.value.folder.title, action: t.copy, run: flow.folders.copy }
    case 'folder-delete': return { title: name(t.vault_delete_question), help: t.vault_folder_delete_help, action: t.delete, run: flow.folders.remove }
    default: return { title: '', help: '', action: '', run: () => {} }
  }
})
const ICONS = {
  move: 'i-lucide-folder-input', copy: 'i-lucide-copy', rotate: 'i-lucide-refresh-cw', history: 'i-lucide-history',
  passkey: 'i-lucide-fingerprint', share: 'i-lucide-mail', send: 'i-lucide-send', 'many-move': 'i-lucide-folder-input',
  'folder-add': 'i-lucide-folder-plus', 'folder-edit': 'i-lucide-folder-pen', 'folder-copy': 'i-lucide-copy'
}
const blocked = computed(() => {
  const { target, item, items, label, email, confirmed } = dialog.value ?? {}
  if (['folder-add', 'folder-edit', 'folder-copy'].includes(type.value)) {
    return !flow.folders.isReady(dialog.value)
  }
  return {
    move: !target || target === item?.folder,
    copy: !target || label?.trim() === '',
    'many-move': !target || items?.every(one => one.folder === target),
    'folder-delete': !confirmed,
    history: !dialog.value?.entry?.trim() || !dialog.value.when,
    share: !/^\S+@\S+$/.test(email?.trim() ?? '')
  }[type.value] === true
})
const submit = () => {
  if (!blocked.value) {
    heading.value.run()
  }
}
const folders = computed(() => folderChoices(props.state.folders))
const target = computed({
  get: () => dialog.value.target || undefined,
  set: value => actions.chooseTarget(value)
})
const parents = computed(() => parentChoices(dialog.value, props.state.folders, config.user, t))
const parent = computed({
  get: () => dialog.value.target ?? undefined,
  set: value => flow.folders.chooseParent(value)
})
const levels = [t.complex_level1, t.complex_level2, t.complex_level3, t.complex_level4, t.complex_level5]
  .map((label, index) => ({ label, value: LEVELS[index] }))
const isDeletion = computed(() => ['delete', 'passkey', 'many-delete', 'folder-delete'].includes(type.value))
const alone = computed(() => {
  const { target, item, items } = dialog.value
  if (items) {
    return flow.folder(target)?.personal === true && items.some(one => flow.folder(one.folder)?.personal !== true)
  }
  return flow.folder(target)?.personal === true && (type.value === 'copy' || flow.folder(item.folder)?.personal !== true)
})
// Out of a personal folder: the others will see it
const visible = computed(() => {
  const { target, item, items } = dialog.value
  return target > 0 && flow.folder(target)?.personal !== true && (items ?? [item]).some(one => flow.folder(one.folder)?.personal === true)
})
const chooseFile = (id, chosen) => {
  dialog.value.sentFiles = chosen ? [...dialog.value.sentFiles, id] : dialog.value.sentFiles.filter(other => other !== id)
}
const picker = ref(null)
const over = ref(false)
const attach = files => {
  if (files.length > 0) {
    actions.attachFile([...files])
  }
}
const choose = event => {
  attach(event.target.files)
  event.target.value = ''
}
const drop = event => {
  over.value = false
  attach(event.dataTransfer.files)
}
// A click beside the window must not lose what was typed
const dismissible = computed(() => dialog.value?.busy !== true && (!dialog.value?.note || dialog.value.link !== null))
const alert = { title: 'text-highlighted', description: 'text-default opacity-100' }
</script>

<template>
  <UModal
    :open="state.dialog !== null" :description="heading.help" :close="false" :dismissible="dismissible"
    :ui="{ header: 'shrink-0', footer: 'justify-end flex-wrap', title: 'text-lg break-words', description: 'text-base break-words' }"
    @update:open="open => { if (!open) actions.close() }"
  >
    <template #title><DialogTitle :icon="ICONS[type] ?? 'i-lucide-trash-2'" :tone="isDeletion ? 'error' : 'primary'">{{ heading.title }}</DialogTitle></template>
    <template v-if="dialog && (!['delete', 'passkey', 'many-delete'].includes(type) || dialog.problem)" #body>
      <form id="dialog" class="space-y-5" novalidate @submit.prevent="submit">
        <template v-if="['move', 'copy', 'many-move'].includes(type)">
          <UFormField v-if="type === 'copy'" :label="t.label">
            <UInput id="d-label" v-model="dialog.label" size="xl" class="w-full" maxlength="250" autocomplete="off" />
          </UFormField>
          <UFormField :label="t.select_destination_folder">
            <USelectMenu id="d-target" v-model="target" value-key="value" :items="folders" size="xl" class="w-full" :placeholder="t.vault_search_folder" :search-input="{ placeholder: t.vault_search_folder }" />
          </UFormField>
          <UAlert v-if="alone" id="d-alone" color="warning" variant="subtle" icon="i-lucide-user-round" :title="t.vault_personal_alone" :ui="alert" />
          <UAlert v-if="visible" id="d-visible" color="warning" variant="subtle" icon="i-lucide-users-round" :title="t.vault_personal_shared" :ui="alert" />
          <UAlert v-if="type === 'copy' && dialog.item.passkeys > 0" id="d-passkeys" color="info" variant="subtle" icon="i-lucide-fingerprint" :title="t.webauthn_copy_not_copied" :ui="alert" />
          <UAlert v-if="dialog.notice" id="d-renewal" :color="dialog.notice.late ? 'error' : 'info'" variant="subtle" icon="i-lucide-calendar-clock" :title="dialog.notice.text" :ui="alert" />
        </template>

        <template v-else-if="type === 'history'">
          <UFormField :label="t.description">
            <UInput id="d-entry" v-model="dialog.entry" size="xl" class="w-full" autocomplete="off" autofocus />
          </UFormField>
          <UFormField :label="t.date">
            <UInput id="d-when" v-model="dialog.when" type="datetime-local" step="1" size="xl" class="w-full max-w-72" />
          </UFormField>
          <UAlert color="info" variant="subtle" icon="i-lucide-info" :title="t.info_about_history_insertion" :ui="alert" />
        </template>

        <template v-else-if="type === 'rotate'">
          <UAlert v-if="dialog.item.lapr.account.teampassHost" id="d-host" color="error" variant="subtle" icon="i-lucide-triangle-alert" :title="t.lapr_self_management_rotation_warning" :ui="alert" />
          <UAlert v-if="dialog.item.lapr.account.paused" id="d-paused" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="t.lapr_endpoint_paused_rotation_warning" :ui="alert" />
          <p>{{ t.lapr_rotate_confirm }}</p>
        </template>

        <template v-else-if="['folder-add', 'folder-edit', 'folder-copy'].includes(type)">
          <UFormField :label="t.vault_folder_name">
            <div class="flex gap-2">
              <IconPicker v-if="type !== 'folder-copy'" id="d-icon" v-model="dialog.icon" :texts="t" :list="flow.icons" :color="dialog.color" fallback="i-lucide-folder" />
              <ColorPicker v-if="type !== 'folder-copy'" id="d-color" v-model="dialog.color" :texts="t" :names="config.frame.texts" />
              <UInput id="d-title" v-model="dialog.label" size="xl" class="flex-1" maxlength="250" autocomplete="off" autofocus />
            </div>
          </UFormField>
          <UFormField :label="t.vault_folder_parent">
            <USelectMenu id="d-parent" v-model="parent" value-key="value" :items="parents" size="xl" class="w-full" :placeholder="dialog.loading ? t.loading : t.vault_search_folder" :search-input="{ placeholder: t.vault_search_folder }" />
          </UFormField>
          <UAlert v-if="type === 'folder-copy' && !dialog.folder.personal && flow.folder(dialog.target)?.personal" id="d-alone" color="warning" variant="subtle" icon="i-lucide-user-round" :title="t.vault_personal_alone" :ui="alert" />
          <template v-if="type === 'folder-copy'">
            <USwitch id="d-subfolders" v-model="dialog.subfolders" size="lg" :label="t.vault_folder_with_subfolders" />
            <USwitch id="d-items" v-model="dialog.withItems" size="lg" :label="t.vault_folder_with_items" :description="t.vault_folder_copy_help" />
          </template>
          <UFormField v-else :label="t.complex_asked">
            <USelect id="d-level" v-model="dialog.level" :items="levels" size="xl" class="w-full" />
          </UFormField>
        </template>

        <UCheckbox v-else-if="type === 'folder-delete'" id="d-confirm" v-model="dialog.confirmed" size="xl" :label="t.vault_folder_delete_confirm" />

        <UFormField v-else-if="type === 'share'" :label="t.email_address">
          <UInput id="d-email" v-model="dialog.email" type="email" size="xl" class="w-full" maxlength="254" autocomplete="off" autofocus />
        </UFormField>

        <template v-else-if="type === 'send'">
          <div v-if="dialog.link" id="d-result" class="space-y-3" role="status">
            <div class="rounded-lg bg-muted ps-4 pe-1 py-1 flex items-center gap-2">
              <span id="d-link" class="flex-1 min-w-0 break-all text-highlighted">{{ dialog.link.url }}</span>
              <CopyButton id="d-copy-link" :copy="() => flow.copy(dialog.link.url, t.link)" :label="t.vault_copy_link" />
            </div>
            <UAlert v-if="dialog.link.mailed" color="success" variant="subtle" icon="i-lucide-mail" :title="t.secure_send_email_queued_help" :ui="alert" />
            <UAlert v-if="dialog.link.locked" color="info" variant="subtle" icon="i-lucide-lock" :title="t.secure_send_passphrase_reminder" :ui="alert" />
            <UAlert v-if="dialog.link.truncated" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="t.secure_send_description_truncated" :ui="alert" />
          </div>
          <template v-else>
            <template v-if="dialog.note">
              <UFormField :label="t.label">
                <UInput id="d-title" v-model="dialog.note.title" size="xl" class="w-full" autocomplete="off" autofocus />
              </UFormField>
              <UFormField :label="t.vault_login">
                <UInput id="d-note-login" v-model="dialog.note.login" size="xl" class="w-full" autocomplete="off" />
              </UFormField>
              <UFormField :label="t.index_password">
                <UInput id="d-note-secret" v-model="dialog.note.secret" size="xl" class="w-full" autocomplete="off" spellcheck="false" />
              </UFormField>
              <UFormField :label="t.vault_web_address">
                <UInput id="d-note-url" v-model="dialog.note.url" size="xl" class="w-full" autocomplete="off" />
              </UFormField>
              <UFormField :label="t.description">
                <UTextarea id="d-note-text" v-model="dialog.note.text" size="xl" class="w-full" :rows="3" autoresize :maxrows="12" />
              </UFormField>
              <div v-if="settings.sendNoteFile > 0">
                <div v-if="dialog.note.file" id="d-note-file" class="rounded-lg border border-default flex items-center gap-3 ps-4 pe-1 py-1">
                  <UIcon name="i-lucide-paperclip" class="size-5 text-muted shrink-0" />
                  <span class="flex-1 min-w-0">
                    <span class="block break-all text-highlighted">{{ dialog.note.file.name }}</span>
                    <span class="text-sm text-muted">{{ sizeText(dialog.note.file.size) }}</span>
                  </span>
                  <UButton id="d-note-file-remove" icon="i-lucide-x" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.secure_send_remove_attachment" :title="t.secure_send_remove_attachment" @click="dialog.note.file = null" />
                </div>
                <button
                  v-else id="d-note-drop" type="button" class="w-full rounded-lg border border-dashed p-4 text-center text-muted cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary"
                  :class="over ? 'border-primary bg-primary/10' : 'border-accented'" @click="picker.click()" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop"
                >
                  <UIcon name="i-lucide-upload" class="size-6 mx-auto" />
                  <span class="block">{{ t.secure_send_choose_attachment }}</span>
                  <span class="block text-sm">{{ t.item_attachments_max_size.replace('%s', sizeText(settings.sendNoteFile)) }}</span>
                </button>
                <input id="d-note-picker" ref="picker" type="file" hidden :aria-label="t.secure_send_choose_attachment" @change="choose">
              </div>
            </template>
            <div class="grid grid-cols-2 gap-4 items-end">
              <UFormField :label="t.number_of_days" :help="t.vault_maximum.replace('#count#', settings.sendDays)">
                <UInputNumber id="d-days" v-model="dialog.days" :min="1" :max="settings.sendDays" size="xl" class="w-full" />
              </UFormField>
              <UFormField :label="t.number_of_times" :help="t.vault_maximum.replace('#count#', settings.sendViews)">
                <UInputNumber id="d-views" v-model="dialog.views" :min="1" :max="settings.sendViews" size="xl" class="w-full" />
              </UFormField>
            </div>
            <UFormField :label="settings.sendPassphrase ? t.secure_send_passphrase_required_label : t.secure_send_passphrase" :help="t.secure_send_passphrase_hint">
              <UInput id="d-passphrase" v-model="dialog.passphrase" size="xl" class="w-full" maxlength="1024" autocomplete="off" />
            </UFormField>
            <USwitch v-if="dialog.item?.hasOtp && !config.user.readOnly" id="d-otp" v-model="dialog.includeOtp" size="lg" :label="t.secure_send_include_totp" :description="t.secure_send_include_totp_hint" />
            <USwitch v-if="settings.sendPublicAddress" id="d-public" v-model="dialog.publicAddress" size="lg" :label="t.secure_send_use_public_url" :description="settings.sendPublicAddress" />
            <fieldset v-if="settings.sendFiles && dialog.item?.files.length" id="d-files" class="space-y-2">
              <legend class="text-sm font-medium mb-1">{{ t.secure_send_attachments }}</legend>
              <UCheckbox v-for="file in dialog.item.files" :key="file.id" size="xl" :model-value="dialog.sentFiles.includes(file.id)" :label="file.name" :description="file.size" :ui="{ label: 'break-all' }" @update:model-value="chosen => chooseFile(file.id, chosen === true)" />
            </fieldset>
            <UFormField v-if="settings.sendEmail" :label="t.secure_send_email_recipient" :help="t.secure_send_email_hint">
              <UInput id="d-recipient" v-model="dialog.recipient" type="email" size="xl" class="w-full" maxlength="254" autocomplete="off" />
            </UFormField>
            <p id="d-identity" class="text-sm text-muted">{{ settings.sendIdentity }}</p>
          </template>
        </template>

        <UAlert v-if="dialog.problem" id="d-problem" role="alert" color="error" variant="subtle" icon="i-lucide-circle-alert" :title="dialog.problem" :ui="alert" />

        <details v-if="type === 'send'" id="d-sends" class="rounded-lg border border-default">
          <summary class="cursor-pointer px-4 py-3 font-semibold text-highlighted">{{ t.secure_send_my_sends }}<template v-if="dialog.sends"> ({{ dialog.sends.length }})</template></summary>
          <p v-if="dialog.sendsProblem" class="px-4 pb-3 text-error">{{ dialog.sendsProblem }}</p>
          <LoadingBones v-else-if="!dialog.sends" :count="2" :label="t.loading" />
          <p v-else-if="!dialog.sends.length" class="px-4 pb-3 text-muted">{{ t.secure_send_no_active }}</p>
          <ul v-else class="divide-y divide-default border-t border-default">
            <li v-for="sent in dialog.sends" :key="sent.id" class="flex flex-wrap items-center gap-2 ps-4 pe-1 py-2">
              <span class="flex-1 min-w-40">
                <span class="text-highlighted break-words">{{ sent.label }} <UIcon v-if="sent.locked" name="i-lucide-lock" class="size-4 align-text-bottom" role="img" :aria-label="t.secure_send_protected" /></span>
                <span class="block text-sm text-muted">{{ sent.pending ? t.secure_send_download_pending : t.secure_send_remaining_views_count.replace('#VIEWS#', sent.views) }}, {{ t.secure_send_expires_on.replace('#DATE#', sent.expires) }}</span>
                <span v-if="sent.suspended" class="block text-sm text-warning">{{ t.secure_send_suspended }}</span>
                <span v-if="sent.email" class="block text-sm text-muted">{{ sent.email }}</span>
                <span v-if="dialog.revoking === sent.id" class="block text-sm text-highlighted" role="alert">{{ t.secure_send_revoke_confirm }}</span>
              </span>
              <template v-if="dialog.revoking === sent.id">
                <UButton color="neutral" variant="ghost" size="lg" class="min-h-11" @click="dialog.revoking = 0">{{ t.cancel }}</UButton>
                <UButton color="error" size="lg" class="min-h-11" data-revoke-yes @click="actions.revoke(sent.id)">{{ t.secure_send_revoke }}</UButton>
              </template>
              <UButton v-else color="error" variant="ghost" size="lg" class="min-h-11" :data-revoke="sent.id" @click="dialog.revoking = sent.id">{{ t.secure_send_revoke }}</UButton>
            </li>
          </ul>
        </details>
      </form>
    </template>
    <template #footer>
      <UButton id="d-cancel" size="lg" color="neutral" variant="ghost" class="min-h-11" :disabled="dialog?.busy" @click="actions.close()">{{ dialog?.link ? t.close : t.cancel }}</UButton>
      <UButton id="d-ok" size="lg" class="min-h-11" :color="isDeletion ? 'error' : 'primary'" :variant="dialog?.link ? 'outline' : 'solid'" :disabled="blocked" :loading="dialog?.busy" @click="submit">{{ heading.action }}</UButton>
    </template>
  </UModal>
</template>
