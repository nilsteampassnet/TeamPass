<script setup>
import { onMounted, useTemplateRef, watch } from 'vue'

const props = defineProps({ text: { type: String, required: true }, label: { type: String, required: true } })
const canvas = useTemplateRef('canvas')

// Drawn in the browser by qrcode.min.js: the secret is never sent to an external service
const draw = () => {
  canvas.value.textContent = ''
  if (typeof window.QRCode === 'undefined') {
    canvas.value.textContent = props.text
    return
  }
  // eslint-disable-next-line no-new
  new window.QRCode(canvas.value, {
    text: props.text, width: 192, height: 192, correctLevel: window.QRCode.CorrectLevel.M
  })
  // The library puts the secret in the title of its container
  canvas.value.removeAttribute('title')
}
onMounted(draw)
watch(() => props.text, draw)
</script>

<template>
  <div class="mx-auto w-fit rounded-lg bg-white text-black p-4 ring ring-default break-all">
    <div id="totp-qr" ref="canvas" role="img" :aria-label="label" />
  </div>
</template>
