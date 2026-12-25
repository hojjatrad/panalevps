<script setup>
import { computed, onMounted, ref } from 'vue'
import { get, post } from '../api'
import Amount from '../components/Amount.vue'
import Empty from '../components/Empty.vue'
import Icon from '../components/Icon.vue'
import Row from '../components/Row.vue'
import Sheet from '../components/Sheet.vue'
import { ago, fa, money, num } from '../format'
import { ask, go, refreshUser, run, state, toast } from '../store'

const wallet = ref(null)
const rows = ref([])
const page = ref(1)
const more = ref(false)
const busy = ref(false)
const sheet = ref('')
const gift = computed({ get: () => sheet.value === 'gift', set: () => { sheet.value = '' } })
const send = computed({ get: () => sheet.value === 'send', set: () => { sheet.value = '' } })
const sell = computed({ get: () => sheet.value === 'sell', set: () => { sheet.value = '' } })
const code = ref('')
const to = ref('')
const amount = ref(0)
const settings = computed(() => state.config.wallet)
const points = computed(() => wallet.value?.points)

async function load(next = 1) {
    const r = await get(`/wallet/transactions?page=${next}`)
    rows.value = next === 1 ? r.transactions : [...rows.value, ...r.transactions]
    page.value = next
    more.value = r.more
}
const reload = async () => { wallet.value = await get('/wallet'); if (state.user) state.user.balance = wallet.value.balance; await load() }
onMounted(() => reload().catch((e) => toast(e.message, 'error')))

const redeem = () => run(busy, async () => { const r = await post('/wallet/gift', { code: code.value.trim() }); sheet.value = ''; code.value = ''; toast(`${money(r.amount)} به کیف پول اضافه شد`); await reload() })
const convert = () => run(busy, async () => { const r = await post('/wallet/points'); toast(`${money(r.amount)} از امتیازها به کیف پول اضافه شد`); await reload(); refreshUser() })
const transfer = () => run(busy, async () => {
    sheet.value = ''
    if (!(await ask({ title: 'انتقال موجودی', text: `${money(amount.value)} به ${to.value} فرستاده می‌شود و قابل برگشت نیست.`, yes: 'انتقال', danger: true }))) return
    // کلید یکتا جلوی دو بار کم شدن پول در اینترنت ضعیف را می‌گیرد
    const r = await post('/wallet/transfer', { to: to.value.trim(), amount: amount.value, key: crypto.randomUUID() })
    toast(`انتقال به ${r.to} انجام شد`)
    await reload()
})
const buyCard = () => run(busy, async () => { const { order } = await post('/orders', { type: 'gift_card', amount: amount.value }); sheet.value = ''; go('checkout', { id: order.id, initial: order }) })
const icons = { deposit: ['plus', 'green'], purchase: ['shopping-cart', 'orange'], refund: ['arrow-counter-clockwise', 'sky'], commission: ['users-three', 'teal'], transfer_in: ['arrows-left-right', 'green'], transfer_out: ['arrows-left-right', 'rose'], gift: ['gift', 'violet'] }
const icon = (t) => icons[t.type] ?? (t.amount >= 0 ? ['plus', 'green'] : ['minus', 'rose'])
</script>

<template>
    <div class="space-y-4 p-4">
        <section class="hero">
            <p class="text-[13px] opacity-80">موجودی کیف پول</p>
            <p class="mt-1 text-[30px] font-extrabold leading-[42px]">{{ num(state.user.balance) }} <span class="text-[15px] font-medium opacity-85">تومان</span></p>
            <p v-if="state.user.credit" class="text-[13px] opacity-85">سقف خرید اعتباری: {{ money(state.user.credit) }}</p>
            <button type="button" class="mt-5 flex h-12 w-full items-center justify-center gap-2 rounded-2xl bg-white text-[15px] font-bold text-slate-900 active:opacity-80" @click="go('topup')"><Icon name="plus" size="17" /> شارژ کیف پول</button>
        </section>

        <button v-for="p in wallet?.open_payments ?? []" :key="p.id" type="button" class="c-amber flex w-full items-center gap-3 rounded-[20px] p-4 text-start" style="background: color-mix(in oklab, var(--c) 13%, var(--surface))" @click="go('payment', { id: p.id, initial: p })"><Icon name="hourglass" size="23" class="text-amber-500" /><span class="min-w-0 flex-1"><span class="block text-[14.5px] font-bold">{{ p.status === 'review' ? 'در انتظار تأیید' : 'پرداخت ناتمام' }}</span><span class="block text-[13px] text-soft">{{ money(p.amount) }} · {{ p.title }}</span></span><Icon name="caret-left" size="14" class="text-faint" /></button>

        <section class="card divide-y divide-line overflow-hidden">
            <Row icon="gift" color="violet" title="ثبت کد هدیه" @click="sheet = 'gift'" />
            <Row v-if="settings.gift_sale" icon="credit-card" color="pink" title="خرید کارت هدیه" note="برای هدیه دادن به دوستان" @click="amount = 100000; sheet = 'sell'" />
            <Row v-if="settings.transfer" icon="arrows-left-right" color="sky" title="انتقال به کاربر دیگر" @click="amount = 0; to = ''; sheet = 'send'" />
            <Row v-if="points" icon="medal" color="amber" :title="`${fa(points.count)} امتیاز`" :note="points.count >= points.min ? `برابر ${money(points.value)}؛ برای تبدیل بزنید` : `از ${fa(points.min)} امتیاز به بالا قابل تبدیل است`" @click="points.count >= points.min ? convert() : toast('هنوز به حداقل امتیاز نرسیده‌اید.', 'info')" />
        </section>

        <section>
            <h2 class="mb-2 px-1 text-[15px] font-bold">گردش حساب</h2>
            <div v-if="!wallet" class="space-y-2"><div v-for="i in 4" :key="i" class="skeleton h-14 !rounded-[16px]" /></div>
            <div v-else-if="!rows.length" class="card"><Empty icon="receipt" title="هنوز تراکنشی ندارید" /></div>
            <div v-else class="card divide-y divide-line overflow-hidden">
                <div v-for="t in rows" :key="t.id" class="flex items-center gap-3 px-4 py-3">
                    <span class="tile size-9 shrink-0" :class="'c-' + icon(t)[1]"><Icon :name="icon(t)[0]" size="18" /></span>
                    <span class="min-w-0 flex-1"><span class="block truncate text-[14px] font-medium">{{ t.description || t.type_label }}</span><span class="block text-[12px] text-faint">{{ ago(t.created_at) }}</span></span>
                    <b class="ltr shrink-0 text-[14.5px]" :class="t.amount >= 0 ? 'text-emerald-500' : ''">{{ t.amount >= 0 ? '+' : '' }}{{ num(t.amount) }}</b>
                </div>
            </div>
            <button v-if="more" type="button" class="big big-plain mt-3" @click="load(page + 1)">بیشتر</button>
        </section>

        <Sheet v-model="gift" title="ثبت کد هدیه"><form class="space-y-3" @submit.prevent="redeem"><input v-model="code" type="text" class="input ltr h-13 text-center text-[17px] font-bold tracking-widest" placeholder="GIFT-XXXX" aria-label="کد هدیه" autocomplete="off" autocapitalize="characters"><button type="submit" class="big big-primary" :disabled="busy || code.trim().length < 3">ثبت کد</button></form></Sheet>
        <Sheet v-model="sell" title="خرید کارت هدیه"><form class="space-y-3" @submit.prevent="buyCard"><p class="text-[13.5px] leading-6 text-soft">بعد از پرداخت یک کد هدیه می‌گیرید؛ هرکس آن را در ربات ثبت کند، همین مبلغ به کیف پولش می‌رود.</p><Amount v-model="amount" placeholder="مبلغ کارت" /><button type="submit" class="big big-primary" :disabled="busy || !amount">ادامه</button></form></Sheet>
        <Sheet v-model="send" title="انتقال موجودی"><form class="space-y-3" @submit.prevent="transfer"><input v-model="to" type="text" class="input ltr h-13 text-[16px]" placeholder="@username" aria-label="گیرنده" autocomplete="off"><Amount v-model="amount" placeholder="مبلغ" /><p class="text-[12.5px] text-faint">موجودی شما: {{ money(state.user.balance) }}</p><button type="submit" class="big big-primary" :disabled="busy || !to.trim() || !amount">ادامه</button></form></Sheet>
    </div>
</template>
