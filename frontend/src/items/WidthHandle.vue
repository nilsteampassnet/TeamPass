<script setup>
// Edge of a column, dragged or moved with the keyboard to change its width.
import { ref } from 'vue'
import { fitWidth, keepWidth } from './width.js'

const props = defineProps({ width: Number, limits: Object, label: String })
const emit = defineEmits(['resize'])
const resizing = defineModel('resizing', { type: Boolean })

const held = ref(null)
const resize = (value, keep = true) => {
  const fitted = fitWidth(value, props.limits)
  emit('resize', fitted)
  if (keep) {
    keepWidth(props.limits, fitted)
  }
}
const start = event => {
  if (event.button === 0) {
    event.preventDefault()
    event.target.setPointerCapture(event.pointerId)
    held.value = event.clientX - props.width
    resizing.value = true
  }
}
const move = event => {
  if (held.value !== null) {
    resize(event.clientX - held.value, false)
  }
}
const end = () => {
  if (held.value !== null) {
    held.value = null
    resizing.value = false
    keepWidth(props.limits, props.width)
  }
}
const onKey = event => {
  const value = {
    ArrowLeft: props.width - 16, ArrowRight: props.width + 16, Home: props.limits.smallest, End: props.limits.largest
  }[event.key]
  if (value !== undefined) {
    event.preventDefault()
    resize(value)
  }
}
</script>

<template>
  <div
    role="separator" tabindex="0" aria-orientation="vertical" :aria-label="label" :title="label"
    :aria-valuenow="width" :aria-valuemin="limits.smallest" :aria-valuemax="limits.largest"
    class="max-lg:hidden absolute inset-y-0 w-3 cursor-col-resize touch-none after:absolute after:inset-y-0 after:start-1 after:w-1 after:rounded-full hover:after:bg-primary/40 focus-visible:outline-none focus-visible:after:bg-primary"
    :class="held !== null && 'after:bg-primary!'" @pointerdown="start" @pointermove="move" @pointerup="end" @pointercancel="end" @dblclick="resize(limits.usual)" @keydown="onKey"
  />
</template>
