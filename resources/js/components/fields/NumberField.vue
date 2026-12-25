<script setup>
import { computed, ref } from 'vue'
import { en, fa, group } from '../../lib/format'

const props = defineProps({ modelValue: { type: [Number, String], default: null }, field: { type: Object, required: true }, id: { type: String, default: '' }, disabled: Boolean, bad: Boolean })
const emit = defineEmits(['update:modelValue', 'blur'])
const decimal = computed(() => ['decimal', 'gb'].includes(props.field.type))
const el = ref(null)

const shown = computed(() => {
    if (props.modelValue === null || props.modelValue === undefined || props.modelValue === '') return ''
    const [whole, rest] = String(props.modelValue).split('.')
    // شناسه‌ها (چپ‌چین) جداکننده هزارگان نمی‌خواهند
    return fa((props.field.ltr ? whole : group(whole)) + (rest !== undefined ? `٫${rest}` : ''))
})

function input(event) {
    const caretFromEnd = event.target.value.length - event.target.selectionStart
    let raw = en(event.target.value).replace(/٫|\//g, '.').replace(/[^\d.]/g, '')
    if (!decimal.value) raw = raw.replace(/\./g, '')
    else raw = raw.replace(/(\..*)\./g, '$1')
    emit('update:modelValue', raw === '' ? null : raw)
    requestAnimationFrame(() => {
        if (!el.value) return
        const at = Math.max(0, el.value.value.length - caretFromEnd)
        el.value.setSelectionRange(at, at)
    })
}
</script>

<template>
    <div class="input flex items-center gap-2 !py-0" :class="{ bad }">
        <input :id="id" ref="el" :value="shown" :disabled="disabled" inputmode="decimal" autocomplete="off" class="h-10 w-full min-w-0 bg-transparent outline-none" :class="field.ltr ? 'ltr' : ''" :placeholder="field.placeholder" @input="input" @blur="emit('blur')">
        <span v-if="field.suffix" class="shrink-0 text-[13px] text-faint">{{ field.suffix }}</span>
    </div>
</template>
