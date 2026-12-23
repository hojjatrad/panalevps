<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { del, get, post } from '../api'
import Icon from '../components/Icon.vue'
import Methods from '../components/Methods.vue'
import { money, ORDER } from '../format'
import { ask, back, go, openTab, refreshServices, refreshUser, replace, run, state, toast } from '../store'
import { tg } from '../tg'

const props = defineProps({ id: { type: Number, required: true }, initial: { type: Object, default: null } })
const order = ref(props.initial)
const failed = ref('')
const busy = ref(false)
const method = ref(null)
const code = ref('')
const adding = ref(false)
const born = ref(null) // سرویسی که همین سفارش ساخت
let timer = null

const o = computed(() => order.value)
const open = computed(() => o.value?.status === 'pending')
const waiting = computed(() => ['paid', 'processing'].includes(o.value?.status))
const done = computed(() => o.value?.status === 'completed')
const wallet = computed(() => (open.value ? o.value.total - o.value.due : 0))

const accept = (next) => {
    order.value = next
    if (method.value === null || !next.methods?.some((m) => m.id === method.value)) method.value = next.methods?.[0]?.id ?? null
}
async function load() {
    try { accept((await get(`/orders/${props.id}`)).order); follow() } catch (error) { failed.value = error.message }
}
/** ساخت سرویس در صف انجام می‌شود؛ تا آماده شدن آن چند ثانیه یک بار پرسیده می‌شود */
async function follow() {
    clearTimeout(timer)
    if (waiting.value) timer = setTimeout(load, 2000)
    if (done.value) {
        const before = new Set((state.services ?? []).map((s) => s.id))
        born.value = o.value.service_id
        tg.buzz('success')
        await Promise.all([refreshServices(), refreshUser()]).catch(() => {})
        born.value ??= state.services?.find((s) => !before.has(s.id))?.id ?? null
    }
}
onMounted(() => { props.initial ? accept(props.initial) : load() })
onUnmounted(() => clearTimeout(timer))

const coupon = (value) => run(busy, async () => { accept((await post(`/orders/${props.id}/coupon`, { coupon: value })).order); adding.value = false; code.value = ''; toast(value ? 'تخفیف اعمال شد' : 'کد تخفیف برداشته شد') })
const pay = () => run(busy, async () => {
    const free = o.value.pay_from_wallet || o.value.due === 0
    const r = await post(`/orders/${props.id}/pay`, free ? {} : { method_id: method.value })
    if (r.payment) return replace('payment', { id: r.payment.id, initial: r.payment })
    order.value = { ...order.value, ...r.order }
    follow()
})
async function cancel() {
    if (!(await ask({ title: 'سفارش لغو شود؟', yes: 'لغو سفارش', danger: true }))) return
    run(busy, async () => { await del(`/orders/${props.id}`); toast('سفارش لغو شد'); back() })
}
</script>

<template>
    <div v-if="failed" class="p-4"><p class="card p-6 text-center text-soft">{{ failed }}</p></div>
    <div v-else-if="!o" class="space-y-4 p-4"><div class="skeleton h-44 !rounded-[22px]" /><div class="skeleton h-52 !rounded-[22px]" /></div>
    <div v-else-if="done" class="grid min-h-[80dvh] place-items-center p-6 text-center">
        <div class="w-full max-w-sm">
            <span class="celebrate mx-auto grid size-24 place-items-center rounded-full bg-emerald-500 text-white"><Icon name="check" size="46" /></span>
            <h1 class="mt-6 text-[21px] font-extrabold">{{ o.type === 'gift_card' ? 'کارت هدیه آماده است' : o.type === 'new' ? 'سرویس شما آماده است' : 'انجام شد' }}</h1>
            <p class="mt-2 text-[14.5px] leading-7 text-soft">{{ o.type === 'gift_card' ? 'کد هدیه در گفتگوی ربات برای شما فرستاده شد.' : o.title }}</p>
            <div class="mt-7 flex flex-col gap-2.5"><button v-if="born" type="button" class="big big-primary" @click="openTab('home'); go('service', { id: born })">{{ o.type === 'new' ? 'اتصال به سرویس' : 'دیدن سرویس' }}</button><button type="button" class="big big-plain" @click="openTab('home')">سرویس‌های من</button></div>
        </div>
    </div>
    <div v-else-if="waiting" class="grid min-h-[80dvh] place-items-center p-6 text-center">
        <div><Icon name="spinner-gap" size="54" class="mx-auto animate-spin text-primary" /><h1 class="mt-5 text-[19px] font-bold">در حال آماده‌سازی سرویس…</h1><p class="mt-2 text-[14px] leading-7 text-soft">پرداخت شما ثبت شد. معمولاً چند ثانیه طول می‌کشد؛ می‌توانید این صفحه را ببندید، نتیجه در ربات هم فرستاده می‌شود.</p></div>
    </div>
    <div v-else class="space-y-4 p-4">
        <header class="flex items-center justify-between px-1"><h1 class="text-[20px] font-bold">{{ open ? 'پرداخت' : 'سفارش' }}</h1><span v-if="!open" class="badge" :class="'c-' + ORDER[o.status]">{{ o.status_label }}</span><span v-else class="ltr text-[13px] text-faint">{{ o.code }}</span></header>
        <section class="card p-4">
            <h2 class="text-[15.5px] font-bold">{{ o.title }}</h2>
            <dl class="mt-3 space-y-2 text-[14px]">
                <div v-for="(l, i) in o.lines" :key="i" class="flex justify-between gap-3"><dt class="text-soft">{{ l.label }}</dt><dd class="font-medium" :class="l.amount < 0 ? 'text-emerald-600' : ''">{{ money(l.amount) }}</dd></div>
                <div v-if="wallet > 0" class="flex justify-between gap-3"><dt class="text-soft">از کیف پول</dt><dd class="font-medium text-emerald-600">{{ money(-wallet) }}</dd></div>
                <div class="flex items-center justify-between gap-3 border-t border-line pt-3"><dt class="font-bold">{{ open ? 'قابل پرداخت' : 'مبلغ' }}</dt><dd class="text-[18px] font-extrabold">{{ money(open ? o.due : o.total) }}</dd></div>
            </dl>
        </section>
        <template v-if="open">
            <section v-if="o.accepts_coupon && o.total + o.discount > 0">
                <div v-if="o.coupon" class="card flex items-center gap-3 p-3.5"><Icon name="tag" size="21" class="text-emerald-500" /><span class="min-w-0 flex-1 text-[14px]">کد <b class="ltr">{{ o.coupon }}</b> فعال است</span><button type="button" class="px-2 text-[13.5px] font-medium text-rose-500" :disabled="busy" @click="coupon('')">حذف</button></div>
                <form v-else-if="adding" class="flex gap-2" @submit.prevent="coupon(code.trim())"><input v-model="code" type="text" class="input ltr h-13 flex-1 text-[15.5px]" placeholder="OFF20" aria-label="کد تخفیف" autocomplete="off" autocapitalize="characters"><button type="submit" class="big big-plain !w-auto px-6" :disabled="busy || !code.trim()">اعمال</button></form>
                <button v-else type="button" class="flex items-center gap-2 px-1 text-[14px] font-medium text-primary" @click="adding = true"><Icon name="tag" size="19" /> کد تخفیف دارم</button>
            </section>
            <section v-if="o.due > 0">
                <h2 class="mb-2 px-1 text-[14.5px] font-bold">روش پرداخت</h2>
                <Methods v-if="o.methods.length" v-model="method" :methods="o.methods" />
                <p v-else class="card p-5 text-center text-[14px] leading-7 text-soft">برای این مبلغ روش پرداختی فعال نیست. کیف پول را شارژ کنید یا از پشتیبانی بپرسید.</p>
            </section>
            <p v-else-if="o.total > 0" class="flex items-center gap-2.5 rounded-2xl bg-emerald-500/10 p-4 text-[14px] font-medium text-emerald-600"><Icon name="wallet" size="22" /> موجودی کیف پول برای این خرید کافی است.</p>
            <div class="action-bar">
                <button type="button" class="big big-primary" :disabled="busy || (o.due > 0 && !method)" @click="pay"><Icon v-if="busy" name="spinner-gap" size="20" class="animate-spin" />{{ o.total === 0 ? 'دریافت رایگان' : o.due === 0 ? 'پرداخت از کیف پول' : `پرداخت ${money(o.due)}` }}</button>
                <button type="button" class="mt-1 w-full py-2 text-[13.5px] text-faint" :disabled="busy" @click="cancel">انصراف از خرید</button>
            </div>
        </template>
        <div v-else class="space-y-2.5"><p v-if="['failed', 'refunded'].includes(o.status)" class="rounded-2xl bg-raised p-4 text-[14px] leading-7 text-soft">سرویس ساخته نشد و مبلغ به کیف پول شما برگشت. می‌توانید دوباره امتحان کنید.</p><button type="button" class="big big-plain" @click="openTab('shop')">بازگشت به فروشگاه</button></div>
    </div>
</template>
