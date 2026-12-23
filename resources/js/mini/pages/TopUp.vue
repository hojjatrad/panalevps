<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { get, post } from '../api'
import Amount from '../components/Amount.vue'
import Methods from '../components/Methods.vue'
import { fa, money, short } from '../format'
import { replace, run, state } from '../store'

const limits = computed(() => state.config.wallet)
const amount = ref(0)
const methods = ref(null)
const method = ref(null)
const busy = ref(false)
const presets = computed(() => [50000, 100000, 200000, 500000, 1000000].filter((n) => n >= limits.value.min && n <= limits.value.max))
const valid = computed(() => amount.value >= limits.value.min && amount.value <= limits.value.max)
onMounted(() => { amount.value = presets.value[1] ?? presets.value[0] ?? limits.value.min })
let timer = null
watch(amount, () => {
    clearTimeout(timer)
    if (!valid.value) { methods.value = null; return }
    // بعضی درگاه‌ها حداقل و حداکثر مبلغ دارند، پس فهرست به مبلغ بستگی دارد
    timer = setTimeout(async () => {
        methods.value = (await get(`/wallet/methods?amount=${amount.value}`).catch(() => ({ methods: [] }))).methods
        if (!methods.value.some((m) => m.id === method.value)) method.value = methods.value[0]?.id ?? null
    }, 300)
})
const pay = () => run(busy, async () => { const { payment } = await post('/wallet/top-up', { amount: amount.value, method_id: method.value }); replace('payment', { id: payment.id, initial: payment }) })
</script>

<template>
    <div class="space-y-4 p-4">
        <h1 class="px-1 text-[20px] font-bold">شارژ کیف پول</h1>
        <section class="card p-4">
            <Amount v-model="amount" placeholder="مبلغ" />
            <div class="mt-3 flex flex-wrap gap-2"><button v-for="n in presets" :key="n" type="button" class="chip chip-sm" :class="amount === n ? 'on' : ''" @click="amount = n">{{ short(n) }}</button></div>
            <p v-if="amount && !valid" class="mt-3 text-[13px] text-rose-500">مبلغ باید بین {{ money(limits.min) }} و {{ money(limits.max) }} باشد.</p>
        </section>
        <section v-if="valid">
            <h2 class="mb-2 px-1 text-[14.5px] font-bold">روش پرداخت</h2>
            <div v-if="!methods" class="skeleton h-28 !rounded-[20px]" />
            <Methods v-else-if="methods.length" v-model="method" :methods="methods" />
            <p v-else class="card p-5 text-center text-[14px] leading-7 text-soft">برای این مبلغ روش پرداختی فعال نیست؛ مبلغ دیگری امتحان کنید.</p>
        </section>
        <div class="action-bar"><button type="button" class="big big-primary" :disabled="busy || !valid || !method" @click="pay">پرداخت {{ valid ? money(amount) : '' }}</button></div>
    </div>
</template>
