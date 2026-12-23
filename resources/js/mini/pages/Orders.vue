<script setup>
import { onMounted, ref } from 'vue'
import { get } from '../api'
import Empty from '../components/Empty.vue'
import Icon from '../components/Icon.vue'
import { jalali, money, ORDER } from '../format'
import { go, openTab, run, toast } from '../store'
import { tg } from '../tg'

const orders = ref(null)
const busy = ref(false)
onMounted(async () => { orders.value = (await get('/orders').catch((e) => { toast(e.message, 'error'); return { orders: [] } })).orders })
const invoice = (id) => run(busy, async () => tg.open((await get(`/orders/${id}/invoice/link`)).url))
</script>

<template>
    <div class="space-y-3 p-4">
        <h1 class="px-1 text-[20px] font-bold">سفارش‌ها</h1>
        <template v-if="!orders"><div v-for="i in 4" :key="i" class="skeleton h-20 !rounded-[20px]" /></template>
        <div v-else-if="!orders.length" class="card"><Empty icon="receipt" title="هنوز سفارشی ندارید"><button type="button" class="big big-primary" @click="openTab('shop')">دیدن پلن‌ها</button></Empty></div>
        <article v-for="o in orders ?? []" :key="o.id" class="card p-4">
            <div class="flex items-start justify-between gap-3"><div class="min-w-0"><h2 class="truncate text-[15px] font-bold">{{ o.title }}</h2><p class="text-[12.5px] text-faint">{{ jalali(o.created_at) }} · <span class="ltr">{{ o.code }}</span></p></div><span class="badge" :class="'c-' + ORDER[o.status]">{{ o.status_label }}</span></div>
            <div class="mt-3 flex items-center justify-between"><b class="text-[15px]">{{ money(o.total) }}</b><button v-if="o.has_invoice" type="button" class="flex items-center gap-1.5 text-[13.5px] font-medium text-primary" :disabled="busy" @click="invoice(o.id)"><Icon name="file-pdf" size="19" /> فاکتور</button><button v-else-if="o.status === 'pending'" type="button" class="rounded-xl bg-primary px-4 py-1.5 text-[13.5px] font-bold text-on-primary" @click="go('checkout', { id: o.id })">پرداخت</button></div>
        </article>
    </div>
</template>
