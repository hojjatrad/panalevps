<script setup>
import icons from '../icons.json'
defineProps({ name: { type: String, required: true }, size: { type: [Number, String], default: 20 } })
</script>

<template>
    <svg :width="size" :height="size" viewBox="0 0 256 256" fill="currentColor" aria-hidden="true" class="shrink-0" v-html="icons[name] ?? icons['circle'] ?? ''" />
</template>
