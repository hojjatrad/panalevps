<script setup>
import { computed, ref } from 'vue'
import Icon from '../Icon.vue'
import TelegramText from '../TelegramText.vue'

const props = defineProps({ modelValue: { type: String, default: '' }, id: { type: String, default: '' }, disabled: Boolean, bad: Boolean, vars: { type: Array, default: () => [] }, rows: { type: Number, default: 7 }, preview: { type: Boolean, default: true } })
const emit = defineEmits(['update:modelValue', 'blur'])
const el = ref(null)
const show = ref(false)
const length = computed(() => (props.modelValue ?? '').replace(/<[^>]+>/g, '').length)
const tools = [['b', 'text-b', 'پررنگ'], ['i', 'text-italic', 'کج'], ['u', 'text-underline', 'زیرخط'], ['s', 'text-strikethrough', 'خط‌خورده'], ['code', 'code', 'کد قابل کپی'], ['blockquote', 'quotes', 'نقل قول'], ['tg-spoiler', 'eye-slash', 'پنهان']]

function wrap(before, after) {
    const area = el.value
    const [from, to] = [area.selectionStart, area.selectionEnd]
    const text = props.modelValue ?? ''
    emit('update:modelValue', text.slice(0, from) + before + text.slice(from, to) + after + text.slice(to))
    requestAnimationFrame(() => { area.focus(); area.setSelectionRange(from + before.length, to + before.length) })
}
const tag = (name) => '{' + name + '}'
function link() {
    const url = prompt('آدرس لینک را وارد کنید (https://…)')
    url && /^(https?|tg):\/\/\S+$/.test(url) && wrap(`<a href="${url.replace(/"/g, '%22')}">`, '</a>')
}
</script>

<template>
    <div class="input !p-0" :class="{ bad }">
        <div class="flex flex-wrap items-center gap-0.5 border-b p-1.5">
            <button v-for="[tag, icon, title] in tools" :key="tag" type="button" class="btn btn-ghost btn-icon !size-8" :title="title" :aria-label="title" :disabled="disabled" @click="wrap(`<${tag}>`, `</${tag}>`)"><Icon :name="icon" size="17" /></button>
            <button type="button" class="btn btn-ghost btn-icon !size-8" title="لینک" aria-label="لینک" :disabled="disabled" @click="link"><Icon name="link" size="17" /></button>
            <button v-for="v in vars" :key="v" type="button" class="badge c-violet ltr" :disabled="disabled" title="افزودن متغیر" @click="wrap(tag(v), '')">{{ tag(v) }}</button>
            <button v-if="preview" type="button" class="btn btn-ghost btn-sm ms-auto" @click="show = !show"><Icon :name="show ? 'pencil-simple' : 'eye'" size="16" />{{ show ? 'ویرایش' : 'پیش‌نمایش' }}</button>
        </div>
        <div v-if="show" class="min-h-28 bg-raised p-4"><TelegramText :html="modelValue ?? ''" /></div>
        <textarea v-else :id="id" ref="el" :value="modelValue" :rows="rows" :disabled="disabled" class="block w-full resize-y bg-transparent px-3 py-2.5 leading-7 outline-none" dir="auto" @input="emit('update:modelValue', $event.target.value)" @blur="emit('blur')" />
        <div class="px-3 pb-1.5 text-[11.5px] text-faint">{{ length.toLocaleString('fa') }} نویسه</div>
    </div>
</template>
