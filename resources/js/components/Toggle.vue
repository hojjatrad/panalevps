<script setup>
defineProps({ modelValue: Boolean, disabled: Boolean, label: { type: String, default: '' }, busy: Boolean })
defineEmits(['update:modelValue'])
</script>

<template>
    <button type="button" role="switch" :aria-checked="modelValue" :aria-label="label" :disabled="disabled || busy" class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors disabled:opacity-50" :class="modelValue ? 'bg-emerald-500' : 'bg-faint/40'" @click.stop="$emit('update:modelValue', !modelValue)">
        <span class="absolute size-[18px] rounded-full bg-white shadow transition-all" :class="modelValue ? 'right-[23px]' : 'right-[3px]'" />
    </button>
</template>
