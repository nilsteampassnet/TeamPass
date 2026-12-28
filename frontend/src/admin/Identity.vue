<script setup>
// The name, the words and the images of the organisation. The sign-in page is drawn beside them.
import { computed, ref } from 'vue'
import Box from './Box.vue'
import Rules from './Rules.vue'
import { changedFields, fieldsOf } from './pages.js'
import { SIDES, fitted, imageOf } from './shape.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'identity'
const IMAGES = [
  { kind: 'logo', id: 'custom_logo', icon: 'i-lucide-image' },
  { kind: 'background', id: 'custom_login_background', icon: 'i-lucide-wallpaper' }
]

const data = computed(() => state.pages[VIEW])
const fields = computed(() => Object.fromEntries(fieldsOf(data.value).map(field => [field.id, field])))
const value = id => state.fields[VIEW][id] ?? fields.value[id].value
const set = (id, text) => { state.fields[VIEW] = { ...state.fields[VIEW], [id]: text } }
const changed = computed(() => Object.keys(changedFields(fieldsOf(data.value), state.fields[VIEW])).length > 0)
const save = async () => {
  const answer = await flow.writeFields(VIEW, changedFields(fieldsOf(data.value), state.fields[VIEW]))
  if (answer) props.done(t.pilot_identity_saved, answer.batch)
}

const logo = computed(() => imageOf(value('custom_logo'), data.value.images))
const background = computed(() => imageOf(value('custom_login_background'), data.value.images))
const back = computed(() => background.value ? { backgroundImage: `url(${JSON.stringify(background.value)})` } : undefined)

// ---- an image is made smaller here: what leaves the browser is light, and holds nothing but its pixels
const reading = ref('')
const problem = ref('')
const read = async (event, { kind, id }) => {
  const [file] = event.target.files
  event.target.value = ''
  if (!file) return
  reading.value = kind
  problem.value = ''
  try {
    const picture = await createImageBitmap(file)
    const { width, height } = fitted(picture.width, picture.height, SIDES[kind])
    const canvas = Object.assign(document.createElement('canvas'), { width, height })
    canvas.getContext('2d').drawImage(picture, 0, 0, width, height)
    const answer = await flow.keepImage(kind, canvas.toDataURL(kind === 'logo' ? 'image/png' : 'image/jpeg', 0.88).split(',')[1])
    if (answer) set(id, answer.name)
  } catch {
    problem.value = t.pilot_image_unknown
  } finally {
    reading.value = ''
  }
}
</script>

<template>
  <div class="space-y-5">
    <div class="grid grid-cols-1 @4xl:grid-cols-2 gap-5 items-start">
      <Box :title="t.pilot_identity_house">
        <form class="space-y-5" autocomplete="off" @submit.prevent="changed && save()">
          <UFormField :label="fields.public_entity_name.label" name="public_entity_name" :help="t.pilot_identity_name_help"><UInput id="field-public_entity_name" :model-value="value('public_entity_name')" maxlength="100" size="xl" class="w-full" @update:model-value="text => set('public_entity_name', String(text))" /></UFormField>
          <UFormField :label="fields.custom_login_text.label" name="custom_login_text"><UInput id="field-custom_login_text" :model-value="value('custom_login_text')" maxlength="500" size="xl" class="w-full" :placeholder="t.index_get_identified" @update:model-value="text => set('custom_login_text', String(text))" /></UFormField>
          <div v-for="image in IMAGES" :key="image.kind">
            <UFormField :label="fields[image.id].label" :name="image.id" :help="t.pilot_identity_image_help">
              <div class="flex flex-wrap gap-2">
                <UInput :id="'field-' + image.id" :model-value="value(image.id)" size="xl" class="flex-1 min-w-44" :icon="image.icon" :placeholder="t.pilot_identity_image_none" spellcheck="false" autocapitalize="off" @update:model-value="text => set(image.id, String(text))" />
                <label v-if="data.canKeep" :for="'pick-' + image.kind" class="inline-flex items-center gap-2 min-h-11 rounded-lg border border-accented px-4 font-medium text-highlighted cursor-pointer hover:border-primary has-focus-visible:outline-2 outline-primary"><UIcon :name="reading === image.kind ? 'i-lucide-loader-circle' : 'i-lucide-upload'" class="size-5" :class="reading === image.kind && 'animate-spin'" />{{ t.pilot_identity_pick }}<input :id="'pick-' + image.kind" type="file" accept="image/png,image/jpeg,image/webp,image/gif" class="sr-only" :disabled="state.busy !== ''" @change="event => read(event, image)"></label>
              </div>
            </UFormField>
            <ul v-if="data.images.length" class="mt-2 flex flex-wrap gap-2" :aria-label="fields[image.id].label">
              <li v-for="one in data.images" :key="one.name"><button type="button" class="size-14 rounded-lg border-2 bg-white p-1 cursor-pointer hover:border-primary" :class="value(image.id) === one.name ? 'border-primary' : 'border-default'" :aria-pressed="value(image.id) === one.name" :aria-label="one.name" :title="one.name" @click="set(image.id, value(image.id) === one.name ? '' : one.name)"><img :src="one.url" alt="" class="size-full object-contain"></button></li>
            </ul>
          </div>
          <p v-if="problem" role="alert" class="text-error">{{ problem }}</p>
          <p v-if="!data.canKeep" class="text-sm text-muted">{{ t.pilot_image_no_place }}</p>
          <div v-if="changed" class="flex flex-wrap gap-3">
            <UButton id="save-fields" type="submit" size="xl" icon="i-lucide-check" :loading="state.busy === 'pilot_fields'">{{ t.pilot_fields_save }}</UButton>
            <UButton id="cancel-fields" size="xl" color="neutral" variant="ghost" @click="state.fields[VIEW] = {}">{{ t.pilot_draft_cancel }}</UButton>
          </div>
        </form>
      </Box>
      <section class="@4xl:sticky @4xl:top-0" :aria-label="t.pilot_identity_preview">
        <p class="mb-2 flex items-center gap-2 text-muted"><UIcon name="i-lucide-eye" class="size-5" />{{ t.pilot_identity_preview }}</p>
        <div id="identity-preview" class="grid grid-cols-[minmax(0,5fr)_minmax(0,6fr)] min-h-96 rounded-2xl overflow-hidden border border-default bg-default" aria-hidden="true">
          <div class="bg-(--tp-bar) bg-cover bg-center text-white p-5" :style="back">
            <span v-if="logo" class="inline-block max-w-full rounded-xl bg-white p-2"><img :src="logo" alt="" class="max-h-20 max-w-full object-contain"></span>
            <template v-else>
              <span class="grid place-items-center size-14 rounded-xl bg-white"><img :src="'./assets/images/teampass-logo2-login.png'" alt="" class="size-10 object-contain"></span>
              <p class="mt-3 text-2xl font-bold break-words" :class="back && 'inline-block rounded-lg bg-black/60 px-2'">{{ config.toolName }}</p>
            </template>
          </div>
          <div class="p-5 flex flex-col justify-center gap-3">
            <b class="text-xl text-highlighted break-words">{{ value('custom_login_text') || t.index_get_identified }}</b>
            <span class="min-h-11 rounded-lg border border-accented px-3 flex items-center gap-2 text-muted"><UIcon name="i-lucide-user" class="size-5" />{{ t.index_login }}</span>
            <span class="min-h-11 rounded-lg border border-accented px-3 flex items-center gap-2 text-muted"><UIcon name="i-lucide-lock" class="size-5" />{{ t.index_password }}</span>
            <span class="min-h-11 rounded-lg bg-primary text-inverted grid place-items-center font-medium">{{ t.log_in }}</span>
          </div>
        </div>
      </section>
    </div>
    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
  </div>
</template>
