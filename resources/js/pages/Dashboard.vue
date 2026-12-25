<script setup>
import { Deferred, Link, router, usePage } from '@inertiajs/vue3'
import Sortable from 'sortablejs'
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import BarList from '../components/BarList.vue'
import Chart from '../components/Chart.vue'
import SelectField from '../components/fields/SelectField.vue'
import Head from '../components/Head.vue'
import Icon from '../components/Icon.vue'
import Stat from '../components/Stat.vue'
import { fa, money, num, short } from '../lib/format'

const props = defineProps({ bot: { type: Number, default: null }, period: { type: String, required: true }, bots: { type: [Object, Array], default: () => ({}) }, layout: { type: Object, default: null }, now: { type: Object, required: true }, today: { type: Object, default: null }, yesterday: { type: Object, default: null }, chart: { type: Array, default: null }, products: { type: Array, default: null }, gateways: { type: Array, default: null }, orders: { type: Array, default: null }, servers: { type: Array, default: null }, steps: { type: [Array, Object], default: () => [] }, date: { type: String, default: '' } })
const page = usePage()
const base = page.props.app.base
const field = ref('sales')
const go = (extra) => router.get(base, { ...(props.bot ? { bot: props.bot } : {}), period: props.period, ...extra }, { preserveScroll: true, preserveState: true })
const botOptions = computed(() => Object.entries(props.bots).map(([value, label]) => ({ value: Number(value), label })))
const steps = computed(() => Object.values(props.steps))

const WIDGETS = { chart: ['روند فروش', 'finance'], orders: ['آخرین سفارش‌ها', 'orders'], products: ['پرفروش‌ها', 'finance'], gateways: ['روش‌های پرداخت', 'finance'], servers: ['سرورها', 'servers'] }
const available = computed(() => Object.keys(WIDGETS).filter((k) => (['chart', 'products', 'gateways'].includes(k) ? props.today : page.props.nav.some((g) => g.items.some((i) => i.key === WIDGETS[k][1])) && !(k === 'servers' && page.props.auth.limited))))
const order = ref([...(props.layout?.order ?? []).filter((k) => WIDGETS[k]), ...Object.keys(WIDGETS).filter((k) => !props.layout?.order?.includes(k))])
const hidden = ref(props.layout?.hidden ?? [])
const shown = computed(() => order.value.filter((k) => available.value.includes(k) && (editing.value || !hidden.value.includes(k))))
const editing = ref(false)
const grid = ref(null)
let sorter
const store = () => router.post(`${base}/layout`, { order: order.value, hidden: hidden.value }, { preserveScroll: true, preserveState: true, only: ['layout'] })
async function edit() {
    editing.value = !editing.value
    sorter?.destroy()
    sorter = null
    if (!editing.value) return store()
    await nextTick()
    sorter = Sortable.create(grid.value, { handle: '.drag', animation: 160, ghostClass: 'opacity-40', onEnd: () => { const now = [...grid.value.children].map((c) => c.dataset.key); order.value = [...now, ...order.value.filter((k) => !now.includes(k))] } })
}
onBeforeUnmount(() => sorter?.destroy())
const hide = (key) => (hidden.value = hidden.value.includes(key) ? hidden.value.filter((k) => k !== key) : [...hidden.value, key])
</script>

<template>
    <Head :title="`سلام ${page.props.auth.name} 👋`" :text="date">
        <SelectField v-if="botOptions.length > 1" class="w-44" :model-value="bot" :options="botOptions" placeholder="همه ربات‌ها" clearable @update:model-value="router.get(base, { ...($event ? { bot: $event } : {}), period }, { preserveScroll: true })" />
        <button type="button" class="btn" :class="editing ? 'btn-primary' : 'btn-ghost'" @click="edit"><Icon :name="editing ? 'check' : 'squares-four'" size="18" />{{ editing ? 'ذخیره چیدمان' : 'چیدمان' }}</button>
    </Head>

    <section v-if="steps.length" class="card mb-5 overflow-hidden">
        <div class="flex items-center gap-3 border-b px-5 py-4"><Icon name="rocket-launch" size="26" class="text-primary" /><div><h2 class="font-bold">راه‌اندازی فروشگاه</h2><p class="text-[13px] text-soft">{{ fa(steps.filter((s) => s.done).length) }} از {{ fa(steps.length) }} گام انجام شده است.</p></div></div>
        <ol class="grid divide-y sm:grid-cols-2 sm:divide-y-0 lg:grid-cols-4"><li v-for="(s, i) in steps" :key="s.key" class="sm:border-e last:border-0"><Link :href="s.url" class="flex h-full items-start gap-3 p-4 hover:bg-raised"><span class="tile size-9 !rounded-full font-bold" :class="s.done ? 'c-emerald' : 'c-primary'"><Icon v-if="s.done" name="check" size="18" /><template v-else>{{ fa(i + 1) }}</template></span><span><b :class="s.done ? 'text-faint line-through' : ''">{{ s.title }}</b><span class="block text-[12.5px] text-soft">{{ s.text }}</span></span></Link></li></ol>
    </section>

    <section class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <template v-if="today"><Stat label="فروش امروز" :value="money(today.sales)" icon="shopping-cart" color="emerald" :now="today.sales" :before="yesterday.sales" note="نسبت به دیروز" :href="`${base}/reports?period=today`" /><Stat label="سود امروز" :value="money(today.profit)" icon="chart-line-up" color="blue" :now="today.profit" :before="yesterday.profit" note="نسبت به دیروز" :href="`${base}/reports?period=today`" /></template>
        <Stat label="سرویس فعال" :value="num(now.services)" icon="broadcast" color="teal" :note="now.expiring ? `${num(now.expiring)} مورد تا ۳ روز دیگر تمام می‌شود` : 'هیچ‌کدام رو به پایان نیست'" :href="`${base}/r/services`" />
        <Stat label="کاربران" :value="num(now.users)" icon="users" color="violet" :note="today ? `${num(today.users)} نفر امروز` : ''" :href="`${base}/r/users`" />
    </section>

    <section v-if="now.receipts || now.tickets || now.failed_orders || now.servers_down" class="mb-5 flex flex-wrap gap-2">
        <Link v-if="now.receipts" :href="`${base}/r/payments?filters[status]=review`" class="btn btn-tint c-amber"><Icon name="receipt" size="18" />{{ num(now.receipts) }} رسید در انتظار بررسی</Link><Link v-if="now.tickets" :href="`${base}/tickets`" class="btn btn-tint c-rose"><Icon name="chats-circle" size="18" />{{ num(now.tickets) }} تیکت بی‌پاسخ</Link>
        <Link v-if="now.failed_orders" :href="`${base}/r/orders?filters[status]=failed`" class="btn btn-tint c-red"><Icon name="warning" size="18" />{{ num(now.failed_orders) }} سفارش ناموفق</Link><Link v-if="now.servers_down" :href="`${base}/r/servers`" class="btn btn-tint c-red"><Icon name="plugs" size="18" />{{ num(now.servers_down) }} سرور قطع</Link>
    </section>

    <div ref="grid" class="grid grid-flow-dense items-start gap-4 lg:grid-cols-3">
        <section v-for="key in shown" :key="key" :data-key="key" class="card p-5" :class="[['chart', 'orders'].includes(key) ? 'lg:col-span-2' : '', hidden.includes(key) ? 'opacity-45' : '']">
            <header class="mb-4 flex flex-wrap items-center gap-2"><span v-if="editing" class="drag cursor-grab text-faint"><Icon name="dots-six-vertical" /></span><h2 class="grow font-bold">{{ WIDGETS[key][0] }}</h2>
                <button v-if="editing" type="button" class="btn btn-ghost btn-sm" @click="hide(key)"><Icon :name="hidden.includes(key) ? 'eye' : 'eye-slash'" size="16" />{{ hidden.includes(key) ? 'نمایش' : 'پنهان' }}</button>
                <template v-else-if="key === 'chart'"><div class="flex rounded-xl bg-raised p-0.5"><button v-for="[f, l] in [['sales', 'فروش'], ['orders', 'سفارش'], ['users', 'کاربر']]" :key="f" type="button" class="rounded-lg px-3 py-1 text-[12.5px]" :class="field === f ? 'bg-surface font-bold shadow-sm' : 'text-soft'" @click="field = f">{{ l }}</button></div><div class="flex rounded-xl bg-raised p-0.5"><button v-for="[p, l] in [['week', '۷ روز'], ['month', '۳۰ روز'], ['quarter', '۹۰ روز']]" :key="p" type="button" class="rounded-lg px-3 py-1 text-[12.5px]" :class="period === p ? 'bg-surface font-bold shadow-sm' : 'text-soft'" @click="go({ period: p })">{{ l }}</button></div></template>
                <Link v-else-if="key === 'orders'" :href="`${base}/r/orders`" class="btn btn-ghost btn-sm">همه</Link></header>

            <Deferred v-if="key === 'chart'" data="chart"><template #fallback><div class="skeleton h-60" /></template><Chart :rows="chart" :field="field" :unit="{ sales: 'تومان', orders: 'سفارش', users: 'کاربر' }[field]" :color="{ sales: 'emerald', orders: 'blue', users: 'violet' }[field]" /></Deferred>
            <Deferred v-else-if="key === 'products'" data="products"><template #fallback><div class="space-y-4"><div v-for="i in 4" :key="i" class="skeleton h-8" /></div></template><BarList :rows="products" /></Deferred>
            <Deferred v-else-if="key === 'gateways'" data="gateways"><template #fallback><div class="space-y-4"><div v-for="i in 3" :key="i" class="skeleton h-8" /></div></template><BarList :rows="gateways" color="emerald" /></Deferred>
            <Deferred v-else-if="key === 'orders'" data="orders"><template #fallback><div class="space-y-3"><div v-for="i in 5" :key="i" class="skeleton h-10" /></div></template>
                <p v-if="!orders?.length" class="py-10 text-center text-soft">هنوز سفارشی ثبت نشده است.</p>
                <ul v-else class="-mx-2 divide-y"><li v-for="o in orders" :key="o.id"><Link :href="`${base}/r/orders?search=${o.id}`" class="flex items-center gap-3 rounded-lg px-2 py-2.5 hover:bg-raised"><div class="min-w-0 grow"><p class="truncate font-semibold">{{ o.title }}</p><p class="truncate text-[12.5px] text-soft">{{ o.user }} • {{ o.date }}</p></div><b class="whitespace-nowrap">{{ o.amount }}</b><span class="badge" :class="`c-${o.color}`">{{ o.status }}</span></Link></li></ul></Deferred>
            <Deferred v-else data="servers"><template #fallback><div class="space-y-3"><div v-for="i in 3" :key="i" class="skeleton h-10" /></div></template>
                <p v-if="!servers?.length" class="py-10 text-center text-soft">هنوز سروری وصل نشده است.</p>
                <ul v-else class="space-y-2.5"><li v-for="s in servers" :key="s.id"><Link :href="`${base}/servers/${s.id}`" class="flex items-center gap-3 rounded-xl border p-3 hover:bg-raised"><span class="size-2.5 rounded-full" :class="s.status === 'up' ? 'bg-emerald-500' : s.status === 'down' ? 'bg-rose-500' : 'bg-faint'" /><div class="min-w-0 grow"><p class="truncate font-semibold">{{ s.name }}</p><p class="text-[12px] text-soft">{{ s.location ?? 'بدون لوکیشن' }}</p></div><div class="text-end text-[12.5px]"><p>{{ num(s.live) }}{{ s.capacity ? ` از ${num(s.capacity)}` : '' }} سرویس</p><p v-if="s.ping" class="text-faint">{{ num(s.ping) }} ms</p></div></Link></li></ul></Deferred>
        </section>
    </div>
</template>
