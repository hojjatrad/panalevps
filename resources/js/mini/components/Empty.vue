<script setup>
import Icon from './Icon.vue'
defineProps({ icon: { type: String, required: true }, title: { type: String, required: true }, text: { type: String, default: '' } })
</script>

<template>
    <div class="flex flex-col items-center px-6 py-10 text-center">
        <span class="tile c-primary mb-4 size-16 rounded-[22px]"><Icon :name="icon" size="34" /></span>
        <h3 class="text-[16px] font-bold">{{ title }}</h3>
        <p v-if="text" class="mt-1 max-w-xs text-[13.5px] leading-6 text-soft">{{ text }}</p>
        <div v-if="$slots.default" class="mt-5 flex w-full max-w-xs flex-col gap-2"><slot /></div>
    </div>
</template>
