<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { call, del, get, post } from '../api'
import CopyBox from '../components/CopyBox.vue'
import Html from '../components/Html.vue'
import Icon from '../components/Icon.vue'
import { fa, group, left, money } from '../format'
import { ask, back, openTab, refreshUser, replace, run, toast } from '../store'
import { tg } from '../tg'

const props = defineProps({ id: { type: Number, required: true }, initial: { type: Object, default: null } })
const payment = ref(props.initial)
const failed = ref('')
const busy = ref(false)
const txid = ref('')
const picker = ref(null)
const now = ref(Date.now())
const clock = setInterval(() => { now.value = Date.now() }, 1000)
let poll = null

const p = computed(() => payment.value)
const a = computed(() => p.value?.action)
const review = computed(() => p.value?.status === 'review')
const over = computed(() => ['failed', 'rejected', 'expired'].includes(p.value?.status))

async function settled() {
    if (p.value.status !== 'paid') return
    clearInterval(poll)
    if (p.value.order_id) return replace('checkout', { id: p.value.order_id })
    await refreshUser().catch(() => {})
    tg.buzz('success')
}
async function load() {
    try { payment.value = (await get(`/payments/${props.id}`)).payment; settled() } catch (error) { if (!p.value) failed.value = error.message }
}
onMounted(() => {
    props.initial ? settled() : load()
    // تا وقتی صفحه دیده می‌شود وضعیت پرسیده می‌شود؛ پرداخت در مرورگر بیرونی انجام می‌شود
    poll = setInterval(() => document.visibilityState === 'visible' && !over.value && p.value?.status !== 'paid' && load(), 4000)
    a.value?.type === 'telegram_invoice' && stars()
})
onUnmounted(() => { clearInterval(poll); clearInterval(clock) })

const stars = () => a.value.url && tg.invoice(a.value.url, (status) => { status === 'paid' ? load() : status === 'failed' && toast('پرداخت ناموفق بود.', 'error') })
const take = (r) => { payment.value = r.payment; r.payment.message && toast(r.payment.message, r.payment.status === 'paid' || r.payment.status === 'review' ? 'success' : 'info'); settled() }
const check = () => run(busy, async () => take(await post(`/payments/${props.id}/check`)))
const sendTxid = () => run(busy, async () => { take(await post(`/payments/${props.id}/txid`, { txid: txid.value.trim() })); txid.value = '' })
const upload = (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file) return
    if (file.size > 8 * 1024 * 1024) return toast('حجم عکس باید کمتر از ۸ مگابایت باشد.', 'error')
    const form = new FormData()
    form.append('file', file)
    run(busy, async () => take(await call(`/payments/${props.id}/receipt`, { method: 'POST', body: form })))
}
async function cancel() {
    if (!(await ask({ title: 'از پرداخت منصرف شدید؟', text: 'اگر پول را واریز کرده‌اید لغو نکنید؛ رسید را بفرستید.', yes: 'لغو پرداخت', no: 'ادامه می‌دهم', danger: true }))) return
    run(busy, async () => { await del(`/payments/${props.id}`); back() })
}
</script>

<template>
    <div v-if="failed" class="p-4"><p class="card p-6 text-center text-soft">{{ failed }}</p></div>
    <div v-else-if="!p" class="p-4"><div class="skeleton h-72 !rounded-[22px]" /></div>
    <div v-else-if="p.status === 'paid'" class="grid min-h-[80dvh] place-items-center p-6 text-center">
        <div class="w-full max-w-sm"><span class="celebrate mx-auto grid size-24 place-items-center rounded-full bg-emerald-500 text-white"><Icon name="check" size="46" /></span><h1 class="mt-6 text-[21px] font-extrabold">پرداخت موفق بود</h1><p class="mt-2 text-[14.5px] text-soft">{{ money(p.amount) }} به کیف پول اضافه شد.</p><p v-if="p.reference" class="mt-1 text-[13px] text-faint">کد پیگیری: <span class="ltr">{{ p.reference }}</span></p><button type="button" class="big big-primary mt-7" @click="openTab('wallet')">کیف پول</button></div>
    </div>
    <div v-else-if="over" class="grid min-h-[70dvh] place-items-center p-6 text-center">
        <div class="w-full max-w-sm"><span class="mx-auto grid size-20 place-items-center rounded-full bg-rose-500/12 text-rose-500"><Icon name="x" size="36" /></span><h1 class="mt-5 text-[19px] font-bold">{{ p.status_label }}</h1><p class="mt-2 text-[14px] leading-7 text-soft">{{ p.message || (p.status === 'expired' ? 'مهلت پرداخت تمام شد. اگر واریز کرده‌اید، از بخش پشتیبانی رسید را بفرستید.' : 'اگر پول از حساب شما کم شده، معمولاً تا ۷۲ ساعت برمی‌گردد.') }}</p><div class="mt-6 flex flex-col gap-2.5"><button v-if="p.order_id" type="button" class="big big-primary" @click="replace('checkout', { id: p.order_id })">پرداخت دوباره</button><button type="button" class="big big-plain" @click="openTab('support')">پشتیبانی</button></div></div>
    </div>
    <div v-else-if="review || a?.receipt_sent" class="grid min-h-[70dvh] place-items-center p-6 text-center">
        <div class="w-full max-w-sm"><span class="mx-auto grid size-20 place-items-center rounded-full bg-sky-500/12 text-sky-500"><Icon name="hourglass" size="40" /></span><h1 class="mt-5 text-[19px] font-bold">در انتظار تأیید</h1><p class="mt-2 text-[14px] leading-7 text-soft">پرداخت {{ money(p.amount) }} برای بررسی ثبت شد. نتیجه همین‌جا و در ربات اعلام می‌شود؛ لازم نیست منتظر بمانید.</p><button type="button" class="big big-plain mt-6" @click="openTab('home')">بازگشت به خانه</button></div>
    </div>
    <div v-else class="space-y-4 p-4">
        <header class="flex items-center justify-between px-1"><h1 class="text-[20px] font-bold">{{ p.title }}</h1><span v-if="p.expires_at" class="badge c-amber text-[13px]"><Icon name="hourglass" size="15" /> {{ left(p.expires_at, now) }}</span></header>

        <section v-if="a?.type === 'card'" class="space-y-3">
            <div class="bank-card">
                <p class="text-[13px] opacity-80">{{ a.bank || 'کارت بانکی' }}</p>
                <p class="ltr my-5 text-center text-[21px] font-bold tracking-wider">{{ a.number.replace(/\D/g, '').replace(/(\d{4})(?=\d)/g, '$1 ') }}</p>
                <p class="text-[14.5px] font-medium">{{ a.holder }}</p>
            </div>
            <CopyBox label="مبلغ دقیق" :value="String(p.payable_rial)" :show="`${fa(group(p.payable_rial))} ریال`" :latin="false" copied="مبلغ کپی شد" />
            <CopyBox label="شماره کارت" :value="a.number.replace(/\D/g, '')" />
            <p class="flex gap-2.5 rounded-2xl bg-amber-500/12 p-3.5 text-[13.5px] leading-6"><Icon name="warning" size="21" class="text-amber-500" /><span>مبلغ را رند نکنید؛ رقم‌های آخر برای شناسایی واریز شماست.</span></p>
            <input ref="picker" type="file" accept="image/*,application/pdf" class="hidden" @change="upload">
            <div class="action-bar"><button type="button" class="big big-primary" :disabled="busy" @click="picker.click()"><Icon :name="busy ? 'spinner-gap' : 'image'" size="21" :class="busy ? 'animate-spin' : ''" /> {{ busy ? 'در حال فرستادن…' : 'واریز کردم، فرستادن رسید' }}</button><button type="button" class="mt-1 w-full py-2 text-[13.5px] text-faint" :disabled="busy" @click="cancel">انصراف</button></div>
        </section>

        <section v-else-if="a?.type === 'crypto'" class="space-y-3">
            <div class="card p-5 text-center"><p class="text-[13px] text-faint">دقیقاً این مقدار را بفرستید</p><p class="ltr mt-1 text-center text-[25px] font-extrabold">{{ a.amount }} {{ a.currency }}</p><p class="mt-1 text-[13px] text-soft">شبکه <b class="ltr">{{ a.network }}</b></p></div>
            <CopyBox label="مقدار" :value="a.amount" /><CopyBox label="آدرس کیف پول" :value="a.address" wrap /><CopyBox v-if="a.memo" label="Memo (حتماً وارد کنید)" :value="a.memo" copied="Memo کپی شد" />
            <p class="flex gap-2.5 rounded-2xl bg-amber-500/12 p-3.5 text-[13.5px] leading-6"><Icon name="warning" size="21" class="text-amber-500" /><span>فقط روی شبکه {{ a.network }} بفرستید؛ واریز روی شبکه دیگر برنمی‌گردد.</span></p>
            <form v-if="a.needs_txid" class="card space-y-3 p-4" @submit.prevent="sendTxid"><label for="txid" class="text-[14px] font-medium">شناسه تراکنش (TXID)</label><input id="txid" v-model="txid" type="text" class="input ltr h-13" placeholder="0x…" autocomplete="off"><button type="submit" class="big big-primary" :disabled="busy || txid.trim().length < 10">ثبت و بررسی</button></form>
            <div class="action-bar"><button v-if="!a.needs_txid" type="button" class="big big-primary" :disabled="busy" @click="check"><Icon v-if="busy" name="spinner-gap" size="20" class="animate-spin" /> فرستادم، بررسی کن</button><button type="button" class="mt-1 w-full py-2 text-[13.5px] text-faint" :disabled="busy" @click="cancel">انصراف</button></div>
        </section>

        <section v-else class="space-y-3">
            <div class="card p-6 text-center"><span class="tile c-emerald mx-auto size-16 rounded-[22px]"><Icon :name="a?.type === 'telegram_invoice' ? 'star' : 'bank'" size="34" /></span><p class="mt-4 text-[13px] text-faint">مبلغ پرداخت</p><p class="text-[22px] font-extrabold">{{ money(p.amount + p.fee) }}</p><p class="mt-2 text-[13.5px] leading-6 text-soft">{{ a?.type === 'telegram_invoice' ? 'پرداخت با استار داخل خود تلگرام انجام می‌شود.' : 'صفحه پرداخت در مرورگر باز می‌شود. بعد از پرداخت به همین‌جا برگردید؛ نتیجه خودکار نشان داده می‌شود.' }}</p></div>
            <div class="action-bar"><button v-if="a?.url" type="button" class="big big-primary" @click="a.type === 'telegram_invoice' ? stars() : tg.open(a.url)">{{ a.type === 'telegram_invoice' ? 'پرداخت با استار' : 'رفتن به صفحه پرداخت' }}</button><button type="button" class="big big-plain mt-2.5" :disabled="busy" @click="check"><Icon v-if="busy" name="spinner-gap" size="20" class="animate-spin" /> پرداخت کردم</button><button type="button" class="mt-1 w-full py-2 text-[13.5px] text-faint" :disabled="busy" @click="cancel">انصراف</button></div>
        </section>
        <Html v-if="p.instructions" :html="p.instructions" class="card p-4 text-[13.5px] leading-7 text-soft" />
    </div>
</template>
