<script setup>
import { ref, useId } from 'vue'
import Icon from '../components/Icon.vue'

defineOptions({ inheritAttrs: false })
defineProps({ label: { type: String, required: true }, hint: { type: String, default: '' }, secret: Boolean, text: Boolean })
const model = defineModel({ type: [String, Number], default: '' })
const id = useId()
const visible = ref(false)
</script>

<template>
    <div :class="$attrs.class">
        <label :for="id" class="mb-1.5 block font-semibold">{{ label }}</label>
        <div class="input flex items-center gap-2 !py-0"><input :id="id" v-model="model" v-bind="{ ...$attrs, class: undefined }" :type="secret && !visible ? 'password' : 'text'" class="h-10 w-full min-w-0 bg-transparent outline-none" :class="{ ltr: !text }" spellcheck="false" autocapitalize="off">
            <button v-if="secret" type="button" class="text-faint hover:text-ink" :aria-label="visible ? 'پنهان کردن' : 'نمایش'" @click="visible = !visible"><Icon :name="visible ? 'eye-slash' : 'eye'" size="18" /></button></div>
        <p v-if="hint" class="mt-1.5 text-[12.5px] break-words text-soft">{{ hint }}</p>
    </div>
</template>
