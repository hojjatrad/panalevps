<script setup>
import { Deferred, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Chart from '../../components/Chart.vue'
import DateField from '../../components/fields/DateField.vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Stat from '../../components/Stat.vue'
import { en, jalali, money, num } from '../../lib/format'

const props = defineProps({ period: { type: String, required: true }, from: { type: String, default: null }, to: { type: String, default: null }, bot: { type: Number, default: null }, bots: { type: [Object, Array], default: () => ({}) }, whole: Boolean, summary: { type: Object, required: true }, previous: { type: Object, required: true }, chart: { type: Array, default: null }, products: { type: Array, default: null }, gateways: { type: Array, default: null }, by_bot: { type: Array, default: null }, servers: { type: Array, default: null }, resellers: { type: Array, default: null } })
const base = usePage().props.app.base
const PERIODS = { today: 'امروز', yesterday: 'دیروز', week: '۷ روز', month: '۳۰ روز', quarter: '۹۰ روز', year: 'یک سال', custom: 'بازه دلخواه' }
const range = ref({ from: null, to: null })
const custom = ref(props.period === 'custom')
const go = (extra) => router.get(`${base}/reports`, Object.fromEntries(Object.entries({ period: props.period, bot: props.bot, ...(props.period === 'custom' ? { from: props.from, to: props.to } : {}), ...extra }).filter(([, v]) => v)), { preserveScroll: true, preserveState: true })
const day = (iso) => en(jalali(iso, false))
const tables = computed(() => [['products', 'محصولات', 'package', 'orange', ['orders', 'sales', 'profit']], ['gateways', 'روش‌های پرداخت', 'credit-card', 'emerald', ['orders', 'sales']], ...(Object.keys(props.bots).length > 1 ? [['by_bot', 'ربات‌ها', 'robot', 'sky', ['orders', 'sales', 'profit']]] : []), ...(props.whole ? [['servers', 'سرورها', 'hard-drives', 'teal', ['live', 'orders', 'sales', 'profit']], ['resellers', 'نمایندگان', 'handshake', 'amber', ['orders', 'sales', 'debt']]] : [])])
const COLUMNS = { orders: 'تعداد', sales: 'فروش', profit: 'سود', live: 'سرویس فعال', debt: 'بدهی' }
function csv(key) {
    const [, title, , , columns] = tables.value.find((t) => t[0] === key)
    const quote = (v) => `"${String(v).replace(/"/g, '""').replace(/^([=+\-@])/, "'$1")}"`
    const text = '\uFEFF' + [['نام', ...columns.map((c) => COLUMNS[c])], ...props[key].map((r) => [r.name, ...columns.map((c) => r[c])])].map((r) => r.map((v) => (typeof v === 'number' ? v : quote(v))).join(',')).join('\n')
    Object.assign(document.createElement('a'), { href: URL.createObjectURL(new Blob([text], { type: 'text/csv' })), download: `${title}.csv` }).click()
}
</script>

<template>
    <Head title="گزارش مالی" text="سود یعنی فروش منهای هزینه خرید، سرور، پورسانت و هدیه‌ها." icon="chart-line-up" color="emerald"><SelectField v-if="Object.keys(bots).length > 1" class="w-44" :model-value="bot" :options="Object.entries(bots).map(([v, l]) => ({ value: Number(v), label: l }))" placeholder="همه ربات‌ها" clearable @update:model-value="go({ bot: $event })" /></Head>
    <div class="mb-4 flex flex-wrap items-center gap-2"><div class="flex max-w-full overflow-x-auto rounded-xl border bg-surface p-1"><button v-for="(label, key) in PERIODS" :key="key" type="button" class="rounded-lg px-3.5 py-1.5 text-[13px] whitespace-nowrap" :class="(custom ? 'custom' : period) === key ? 'bg-primary font-bold text-white' : 'text-soft hover:text-ink'" @click="key === 'custom' ? (custom = true) : ((custom = false), go({ period: key, from: null, to: null }))">{{ label }}</button></div>
        <template v-if="custom"><DateField v-model="range.from" :time="false" class="w-40" /><span class="text-soft">تا</span><DateField v-model="range.to" :time="false" class="w-40" /><button type="button" class="btn btn-primary" :disabled="!range.from || !range.to" @click="go({ period: 'custom', from: day(range.from), to: day(range.to) })">نمایش</button></template></div>
    <section class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Stat label="فروش" :value="money(summary.sales)" icon="shopping-cart" color="emerald" :now="summary.sales" :before="previous.sales" note="نسبت به بازه قبل" /><Stat label="سود خالص" :value="money(summary.profit)" icon="chart-line-up" color="blue" :now="summary.profit" :before="previous.profit" note="نسبت به بازه قبل" /><Stat label="سفارش موفق" :value="num(summary.orders)" icon="package" color="orange" :now="summary.orders" :before="previous.orders" note="نسبت به بازه قبل" /><Stat label="کاربر تازه" :value="num(summary.users)" icon="user-plus" color="violet" :now="summary.users" :before="previous.users" note="نسبت به بازه قبل" />
    </section>
    <section class="card mb-4 grid divide-y p-2 sm:grid-cols-3 sm:divide-y-0 lg:grid-cols-6"><div v-for="[l, v] in [['واریزی', summary.deposits], ['هزینه خرید و سرور', summary.cost], ['پورسانت', summary.commission], ['هدیه و جایزه', summary.gifts], ['تخفیف داده‌شده', summary.discount], ['بازگشت وجه', summary.refunds]]" :key="l" class="p-3"><p class="text-[12.5px] text-soft">{{ l }}</p><b>{{ money(v) }}</b></div></section>
    <section class="card mb-4 p-5"><h2 class="mb-4 font-bold">روند فروش</h2><Deferred data="chart"><template #fallback><div class="skeleton h-64" /></template><Chart :rows="chart" :height="270" /></Deferred></section>
    <div class="grid items-start gap-4 lg:grid-cols-2"><section v-for="[key, title, icon, color, columns] in tables" :key="key" class="card overflow-hidden"><header class="flex items-center gap-3 border-b px-5 py-3.5"><span class="tile size-8 !rounded-lg" :class="`c-${color}`"><Icon :name="icon" size="18" /></span><h2 class="grow font-bold">{{ title }}</h2><button v-if="$props[key]?.length" type="button" class="btn btn-ghost btn-sm" @click="csv(key)"><Icon name="download-simple" size="16" />CSV</button></header>
        <Deferred :data="key"><template #fallback><div class="space-y-3 p-5"><div v-for="i in 4" :key="i" class="skeleton h-7" /></div></template><p v-if="!$props[key]?.length" class="py-10 text-center text-soft">در این بازه داده‌ای نیست.</p><div v-else class="overflow-x-auto"><table class="w-full"><thead><tr class="text-[12.5px] text-soft"><th class="px-5 py-2.5 text-start">نام</th><th v-for="c in columns" :key="c" class="px-3 text-start">{{ COLUMNS[c] }}</th></tr></thead><tbody><tr v-for="r in $props[key]" :key="r.name" class="border-t"><td class="px-5 py-2.5 font-semibold">{{ r.name }}</td><td v-for="c in columns" :key="c" class="px-3 whitespace-nowrap" :class="c === 'profit' ? (r[c] < 0 ? 'text-rose-600' : 'text-emerald-600') : ''">{{ num(r[c]) }}</td></tr></tbody></table></div></Deferred></section></div>
</template>
