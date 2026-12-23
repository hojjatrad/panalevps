<script setup>
import { computed } from 'vue'
import { en, fa, group } from '../format'

/** ورودی مبلغ با جداکننده هزارگان؛ مقدار بیرونی همیشه عدد است */
const value = defineModel({ type: Number, default: 0 })
defineProps({ placeholder: { type: String, default: '' }, suffix: { type: String, default: 'تومان' } })
const text = computed({ get: () => (value.value ? fa(group(value.value)) : ''), set: (v) => { value.value = Number(en(v).replace(/\D/g, '').slice(0, 12)) || 0 } })
</script>

<template>
    <label class="input flex h-14 items-center gap-2 px-4">
        <input v-model="text" type="text" inputmode="numeric" autocomplete="off" class="min-w-0 flex-1 bg-transparent text-[19px] font-bold outline-none" :placeholder="placeholder">
        <span class="text-[13px] text-faint">{{ suffix }}</span>
    </label>
</template>
