<script setup>
import { computed } from 'vue'
import FormField from './FormField.vue'

const props = defineProps({ modelValue: { type: Object, required: true }, fields: { type: Array, required: true }, errors: { type: Object, default: () => ({}) }, disabled: Boolean })
const emit = defineEmits(['update:modelValue'])
// همان شرط نمایش که سرور هم بررسی می‌کند
const same = (a, b) => (typeof b === 'boolean' ? !!a === b : String(a ?? '') === String(b))
const visible = computed(() => props.fields.filter((f) => !f.showIf || f.showIf.values.some((v) => same(props.modelValue[f.showIf.field], v))))
</script>

<template>
    <div class="grid gap-x-5 gap-y-4 sm:grid-cols-2">
        <FormField v-for="f in visible" :key="f.name" :field="f" :model-value="modelValue[f.name]" :error="errors[f.name]" :errors="errors" :disabled="disabled" @update:model-value="emit('update:modelValue', { ...modelValue, [f.name]: $event })"><template #label><slot name="label" :field="f" /></template></FormField>
    </div>
</template>
