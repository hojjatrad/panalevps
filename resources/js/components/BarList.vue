<script setup>
import { computed } from 'vue'
import { num, short } from '../lib/format'

const props = defineProps({ rows: { type: Array, required: true }, color: { type: String, default: 'orange' } })
const max = computed(() => Math.max(...props.rows.map((r) => r.sales), 1))
</script>

<template>
    <p v-if="!rows.length" class="py-10 text-center text-soft">در این بازه فروشی ثبت نشده است.</p>
    <ul v-else class="space-y-3.5" :class="`c-${color}`"><li v-for="r in rows" :key="r.name"><div class="mb-1 flex items-baseline gap-2 text-[13.5px]"><span class="grow truncate font-semibold">{{ r.name }}</span><span class="text-[12px] text-faint">{{ num(r.orders) }} مورد</span><b class="whitespace-nowrap">{{ short(r.sales) }}</b></div><div class="h-2 overflow-hidden rounded-full bg-raised"><div class="h-full rounded-full bg-(--c)" :style="{ width: `${Math.max(2, (r.sales / max) * 100)}%` }" /></div></li></ul>
</template>
