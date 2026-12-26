<script setup>
// Somebody: what the account opens, its roles, and what can be done with it.
import { computed, onMounted, reactive, ref } from 'vue'
import RolePicker from './RolePicker.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { pageAddress } from '../frame/panorama.js'
import { fill } from './flow.js'
import { accountSigns, count } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  person: { type: Object, required: true },
  names: { type: Object, required: true },
  // When it was last seen, in words
  seen: { type: String, required: true },
  change: { type: Function, required: true },
  done: { type: Function, required: true }
})
const emit = defineEmits(['close'])
const { state, flow, change } = props
const t = props.config.texts

const isOpen = ref(true)
const page = computed(() => state.pages.accounts)
const isMe = computed(() => props.person.id === props.config.user.id)
const outside = computed(() => props.person.roles.filter(id => !props.person.given.includes(id)))
const sheet = ref(null)
const read = async () => { sheet.value = await flow.readAccount(props.person.id) }
onMounted(read)
const whole = ref(false)
const folders = computed(() => whole.value ? sheet.value.folders : sheet.value.folders.slice(0, 6))
const story = computed(() => {
  const { person } = props
  if (person.admin) return fill(t.pilot_person_admin, { who: person.name })
  const opened = sheet.value ? count(t, 'pilot_person_opens', sheet.value.folders.length, { who: person.name }) : ''
  return [opened, person.factor ? t.pilot_person_factor : t.pilot_person_password, person.api ? t.pilot_person_api : ''].filter(Boolean).join(' ')
})
const act = async (what, more) => {
  await change([props.person], what, more)
  await read()
}

// ---- somebody leaves
const leaving = ref(false)
const plan = reactive({ mark: true, close: true, trash: false })
const known = computed(() => sheet.value?.known ?? 0)
const leave = async () => {
  const { person } = props
  const mark = plan.mark && known.value > 0
  if (plan.close || plan.trash) {
    await change([person], plan.trash ? 'trash' : 'off', { mark })
  } else {
    const answer = await flow.markLeaver(person.id)
    if (answer) props.done(count(t, 'pilot_marked', answer.marked), null, '')
  }
  isOpen.value = false
}
</script>

<template>
  <USlideover v-model:open="isOpen" :description="[person.login, person.mail].filter(Boolean).join(', ')" :ui="{ content: 'max-w-lg' }" @after:leave="emit('close')">
    <template #title><DialogTitle :icon="leaving ? 'i-lucide-log-out' : 'i-lucide-user'">{{ leaving ? fill(t.pilot_leave_of, { who: person.name }) : person.name }}</DialogTitle></template>
    <template #body>
      <div v-if="!leaving" class="space-y-6">
        <div class="flex flex-wrap items-center gap-1.5"><UBadge v-for="sign in accountSigns(person, page.hasFactor)" :key="sign.id" :color="sign.color" variant="soft" size="lg">{{ sign.id === 'asleep' ? count(t, 'pilot_sign_asleep', person.away) : t['pilot_sign_' + sign.id] }}</UBadge><span class="text-muted first-letter:uppercase">{{ seen }}</span></div>
        <p id="person-story" class="text-lg leading-relaxed text-highlighted">{{ story }}</p>
        <div v-if="person.locked" class="rounded-xl bg-error/12 p-4"><p class="text-highlighted">{{ t.pilot_locked_help }}</p><UButton id="unlock" size="xl" icon="i-lucide-lock-open" class="mt-3" :loading="state.busy !== ''" @click="act('unlock')">{{ t.pilot_unlock }}</UButton></div>

        <section v-if="!person.admin && person.state !== 'trash'">
          <h3 class="font-semibold text-highlighted">{{ t.pilot_roles }}</h3>
          <p class="text-sm text-muted mb-1">{{ t.pilot_roles_help }}</p>
          <RolePicker :texts="t" :roles="page.roles" :people="[person]" :busy="state.busy !== ''" @apply="more => act('roles', more)" />
          <div v-if="outside.length" class="mt-3 flex flex-wrap items-center gap-1.5"><UIcon name="i-lucide-lock" class="size-4 text-muted" /><span class="text-sm text-muted">{{ t.pilot_roles_outside }}</span><UBadge v-for="id in outside" :key="id" color="neutral" variant="soft" size="lg">{{ names[id] }}</UBadge></div>
        </section>

        <section v-if="sheet?.folders.length && !person.admin">
          <h3 class="font-semibold text-highlighted">{{ t.pilot_folders_opened }}</h3>
          <ul id="person-folders" class="mt-1">
            <li v-for="(folder, index) in folders" :key="index" class="flex items-center gap-2 py-1"><UIcon name="i-lucide-folder" class="size-5 text-primary shrink-0" /><span class="flex-1 text-highlighted">{{ folder.name }}</span><span class="text-sm text-muted">{{ t['pilot_right_' + folder.right.toLowerCase()] }}</span></li>
          </ul>
          <button v-if="sheet.folders.length > 6" type="button" class="min-h-11 font-medium text-primary cursor-pointer" @click="whole = !whole">{{ whole ? t.pilot_see_less : fill(t.pilot_see_all, { n: sheet.folders.length - 6 }) }}</button>
          <UButton id="see-rights" size="lg" color="neutral" variant="outline" icon="i-lucide-glasses" class="mt-1 flex w-fit" @click="flow.go('rights', { eyes: person.id })">{{ t.pilot_see_with_eyes }}</UButton>
        </section>

        <div class="grid sm:grid-cols-2 gap-2">
          <UButton v-if="page.hasFactor && person.state === 'open'" id="ask-factor" size="xl" color="neutral" variant="outline" icon="i-lucide-smartphone" :disabled="state.busy !== ''" @click="act('factor', { on: !person.mfa })">{{ person.mfa ? t.pilot_free_factor : t.pilot_ask_factor }}</UButton>
          <template v-if="!isMe">
            <UButton id="toggle-off" size="xl" color="neutral" variant="outline" :icon="person.state === 'open' ? 'i-lucide-moon' : 'i-lucide-undo-2'" :disabled="state.busy !== ''" @click="act(person.state === 'open' ? 'off' : 'open')">{{ person.state === 'open' ? t.pilot_turn_off : person.state === 'off' ? t.pilot_turn_on : t.pilot_restore }}</UButton>
            <UButton v-if="person.state !== 'trash'" id="start-leave" size="xl" color="neutral" variant="outline" icon="i-lucide-log-out" @click="leaving = true">{{ t.pilot_leave }}</UButton>
          </template>
          <UButton id="person-former" size="xl" color="neutral" variant="outline" icon="i-lucide-arrow-up-right" :to="pageAddress('users', { ui: 'classic-once' })" :title="t.pilot_former_users">{{ t.pilot_former }}</UButton>
        </div>
        <p class="text-sm text-muted">{{ t.pilot_former_users }}</p>
      </div>

      <div v-else class="space-y-6">
        <p id="leave-story" class="text-lg leading-relaxed text-highlighted">{{ sheet && sheet.known === null ? fill(t.pilot_leave_unlisted, { who: person.name }) : known ? count(t, 'pilot_leave_knows', known, { who: person.name }) : fill(t.pilot_leave_none, { who: person.name }) }}</p>
        <div class="space-y-4">
          <UCheckbox v-if="known" id="leave-mark" v-model="plan.mark" size="xl" :disabled="page.marksLeavers && !plan.trash" :label="count(t, 'pilot_leave_mark', known)" :description="t.pilot_leave_mark_help" />
          <UCheckbox id="leave-close" v-model="plan.close" size="xl" :label="t.pilot_leave_close" :description="t.pilot_leave_close_help" />
          <UCheckbox id="leave-trash" v-model="plan.trash" size="xl" :label="t.pilot_leave_trash" :description="t.pilot_leave_trash_help" />
        </div>
        <div class="flex flex-wrap gap-2">
          <UButton id="do-leave" size="xl" icon="i-lucide-check" :loading="state.busy !== ''" :disabled="!plan.close && !plan.trash && !(plan.mark && known)" @click="leave">{{ t.pilot_leave_do }}</UButton>
          <UButton id="back-person" size="xl" color="neutral" variant="ghost" @click="leaving = false">{{ t.pilot_leave_back }}</UButton>
        </div>
      </div>
    </template>
  </USlideover>
</template>
