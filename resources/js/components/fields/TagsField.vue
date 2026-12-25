<script setup>
import { ref } from 'vue'
import Icon from '../Icon.vue'

const props = defineProps({ modelValue: { type: Array, default: () => [] }, id: { type: String, default: '' }, disabled: Boolean, bad: Boolean, ltr: Boolean, placeholder: { type: String, default: 'بنویسید و Enter بزنید' } })
const emit = defineEmits(['update:modelValue'])
const text = ref('')
function add() {
    const items = text.value.split(/[,،\n]/).map((t) => t.trim()).filter(Boolean)
    items.length && emit('update:modelValue', [...new Set([...(props.modelValue ?? []), ...items])])
    text.value = ''
}
const remove = (i) => emit('update:modelValue', props.modelValue.filter((_, k) => k !== i))
const back = () => { !text.value && props.modelValue?.length && remove(props.modelValue.length - 1) }
</script>

<template>
    <div class="input flex flex-wrap items-center gap-1.5" :class="{ bad }">
        <span v-for="(tag, i) in modelValue ?? []" :key="tag" class="badge c-primary" :class="{ ltr }">{{ tag }}<button type="button" :aria-label="`حذف ${tag}`" :disabled="disabled" @click="remove(i)"><Icon name="x" size="13" /></button></span>
        <input :id="id" v-model="text" :disabled="disabled" :placeholder="modelValue?.length ? '' : placeholder" class="h-6 min-w-32 grow bg-transparent outline-none" :class="{ ltr }" @keydown.enter.prevent="add" @keydown.backspace="back" @blur="add">
    </div>
</template>
