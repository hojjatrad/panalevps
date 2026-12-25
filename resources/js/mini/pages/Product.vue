<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { get, post } from '../api'
import Html from '../components/Html.vue'
import Icon from '../components/Icon.vue'
import { days, fa, left, money, place, volume } from '../format'
import { go, run, state } from '../store'

const props = defineProps({ id: { type: Number, required: true } })
const p = ref(null)
const failed = ref('')
const busy = ref(false)
const quantity = ref(1)
const location = ref(null)
const gb = ref(0)
const time = ref(0)
const name = ref('')
const quote = ref(null)
const now = ref(Date.now())
const clock = setInterval(() => { now.value = Date.now() }, 1000)
onUnmounted(() => clearInterval(clock))

const custom = computed(() => p.value?.type === 'custom')
const test = computed(() => p.value?.type === 'test')
const single = computed(() => custom.value || test.value)
const max = computed(() => Math.min(50, p.value?.stock ?? 50))
const deals = computed(() => [...(p.value?.quantity_discounts ?? [])].filter((d) => d.percent > 0).sort((a, b) => a.min - b.min))
const deal = computed(() => deals.value.filter((d) => quantity.value >= d.min).at(-1)?.min)
const total = computed(() => quote.value?.total ?? (custom.value ? null : p.value.price * quantity.value))

onMounted(async () => {
    try {
        p.value = (await get(`/products/${props.id}`)).product
        const c = p.value.custom
        if (c) { gb.value = Math.min(c.max_gb, Math.max(c.min_gb, 50)); time.value = Math.min(c.max_days, Math.max(c.min_days, 30)) }
        if (p.value.locations?.length === 1) location.value = p.value.locations[0].id
    } catch (error) { failed.value = error.message }
})
// قیمت را همیشه سرور حساب می‌کند تا تخفیف تعداد و قیمت نماینده درست باشد
let timer = null
watch([quantity, gb, time, p], () => {
    if (!p.value || test.value || (!custom.value && quantity.value === 1)) { quote.value = null; return }
    clearTimeout(timer)
    timer = setTimeout(async () => { quote.value = await get(`/products/${props.id}/quote?` + new URLSearchParams(custom.value ? { gb: gb.value, days: time.value } : { quantity: quantity.value })).catch(() => null) }, 250)
})
const order = () => run(busy, async () => {
    const body = { type: 'new', product_id: props.id, ...(custom.value ? { gb: gb.value, days: time.value } : { quantity: quantity.value }), ...(location.value ? { location_id: location.value } : {}), ...(name.value.trim() ? { name: name.value.trim() } : {}) }
    const { order: made } = await post('/orders', body)
    go('checkout', { id: made.id, initial: made })
})
</script>

<template>
    <div v-if="failed" class="p-4"><p class="card p-6 text-center text-soft">{{ failed }}</p></div>
    <div v-else-if="!p" class="space-y-4 p-4"><div class="skeleton h-44 !rounded-[26px]" /><div class="skeleton h-32 !rounded-[22px]" /></div>
    <div v-else class="space-y-4 p-4">
        <section class="card p-5">
            <h1 class="text-[20px] font-extrabold leading-8">{{ p.name }}</h1>
            <div v-if="!custom" class="mt-4 grid grid-cols-3 gap-2 text-center">
                <div class="rounded-2xl bg-raised px-1 py-3"><Icon name="database" size="22" class="mx-auto text-primary" /><b class="mt-1 block text-[13.5px]">{{ volume(p.volume) }}</b></div>
                <div class="rounded-2xl bg-raised px-1 py-3"><Icon name="calendar-dots" size="22" class="mx-auto text-primary" /><b class="mt-1 block text-[13.5px]">{{ days(p.days) }}</b></div>
                <div class="rounded-2xl bg-raised px-1 py-3"><Icon name="devices" size="22" class="mx-auto text-primary" /><b class="mt-1 block text-[13.5px]">{{ p.device_limit ? `${fa(p.device_limit)} دستگاه` : 'دستگاه نامحدود' }}</b></div>
            </div>
            <Html v-if="p.description" :html="p.description" class="mt-4 text-[14px] leading-7 text-soft" />
            <p v-if="p.sale_ends_at" class="mt-4 flex items-center justify-center gap-2 rounded-2xl bg-rose-500/10 py-2.5 text-[13.5px] font-bold text-rose-500"><Icon name="fire" size="19" /> تخفیف تا {{ left(p.sale_ends_at, now) }} دیگر</p>
        </section>

        <section v-if="custom" class="card space-y-6 p-5">
            <div><div class="flex items-baseline justify-between"><label for="gb" class="text-[14.5px] font-medium">حجم</label><b class="text-[18px]">{{ fa(gb) }} گیگابایت</b></div><input id="gb" v-model.number="gb" type="range" class="range" :min="p.custom.min_gb" :max="p.custom.max_gb" step="1"><div class="flex justify-between text-[12px] text-faint"><span>{{ fa(p.custom.min_gb) }}</span><span>{{ fa(p.custom.max_gb) }}</span></div></div>
            <div><div class="flex items-baseline justify-between"><label for="days" class="text-[14.5px] font-medium">زمان</label><b class="text-[18px]">{{ fa(time) }} روز</b></div><input id="days" v-model.number="time" type="range" class="range" :min="p.custom.min_days" :max="p.custom.max_days" step="1"><div class="flex justify-between text-[12px] text-faint"><span>{{ fa(p.custom.min_days) }}</span><span>{{ fa(p.custom.max_days) }}</span></div></div>
        </section>

        <section v-if="p.locations?.length > 1">
            <h2 class="mb-2 px-1 text-[14.5px] font-bold">لوکیشن</h2>
            <div class="flex flex-wrap gap-2"><button type="button" class="chip" :class="location === null ? 'on' : ''" @click="location = null">بهترین سرور</button><button v-for="l in p.locations" :key="l.id" type="button" class="chip" :class="location === l.id ? 'on' : ''" @click="location = l.id">{{ place(l) }}</button></div>
        </section>

        <section v-if="!single && max > 1" class="card p-4">
            <div class="flex items-center justify-between"><span class="text-[15px] font-medium">تعداد</span>
                <span class="flex items-center gap-1 rounded-2xl bg-raised p-1"><button type="button" class="grid size-10 place-items-center rounded-xl bg-surface disabled:opacity-40" aria-label="بیشتر" :disabled="quantity >= max" @click="quantity++"><Icon name="plus" size="16" /></button><b class="w-10 text-center text-[17px]">{{ fa(quantity) }}</b><button type="button" class="grid size-10 place-items-center rounded-xl bg-surface disabled:opacity-40" aria-label="کمتر" :disabled="quantity <= 1" @click="quantity--"><Icon name="minus" size="16" /></button></span>
            </div>
            <div v-if="deals.length" class="mt-3 flex flex-wrap gap-2 border-t border-line pt-3"><button v-for="d in deals" :key="d.min" type="button" class="chip chip-sm" :class="deal === d.min ? 'on' : ''" @click="quantity = Math.min(max, d.min)">{{ fa(d.min) }} عدد · {{ fa(d.percent) }}٪ تخفیف</button></div>
        </section>
        <label v-if="!test" class="block"><span class="mb-2 block px-1 text-[14.5px] font-bold">نام سرویس <span class="font-normal text-faint">(اختیاری)</span></span><input v-model="name" type="text" maxlength="40" class="input h-13 text-[15.5px]" placeholder="مثلاً گوشی خودم"></label>

        <div class="action-bar">
            <div v-if="!test" class="mb-2.5 flex items-end justify-between px-1"><span class="text-[13.5px] text-soft">مبلغ</span><span class="text-end"><s v-if="p.old_price && quantity === 1" class="me-2 text-[13px] text-faint">{{ money(p.old_price) }}</s><b class="text-[19px]">{{ total === null ? '…' : money(total) }}</b></span></div>
            <button type="button" class="big big-primary" :disabled="busy || p.stock === 0 || (custom && total === null)" @click="order">{{ p.stock === 0 ? 'تمام شد' : test ? 'دریافت سرویس رایگان' : 'ادامه خرید' }}</button>
            <p v-if="!test && total !== null && state.user.balance >= total" class="mt-2 text-center text-[12.5px] text-faint">موجودی کیف پول شما برای این خرید کافی است.</p>
        </div>
    </div>
</template>
