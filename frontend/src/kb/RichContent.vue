<script setup>
import { onMounted, ref, watch } from 'vue'
import { renderContent } from './content.js'

const props = defineProps({ html: { type: String, required: true } })
const box = ref(null)
const draw = () => box.value.replaceChildren(renderContent(props.html, window.DOMPurify))
onMounted(draw)
watch(() => props.html, draw)
</script>

<template>
  <div ref="box" class="description article" />
</template>
