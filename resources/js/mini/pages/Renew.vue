<script setup>
import { onMounted, ref } from 'vue'
import { get, post } from '../api'
import Icon from '../components/Icon.vue'
import { days, money, volume } from '../format'
import { replace, run, state } from '../store'

const props = defineProps({ id: { type: Number, required: true } })
const plans = ref(null)
const picked = ref(null)
const failed = ref('')
const busy = ref(false)
onMounted(async () => {
    try {
        const r = await get(`/services/${props.id}/plans`)
        plans.value = r.plans
        picked.value = (r.plans.find((p) => p.id === r.current) ?? r.plans[0])?.id ?? null
    } catch (error) { failed.value = error.message }
})
const next = () => run(busy, async () => { const { order } = await post('/orders', { type: 'renew', service_id: props.id, product_id: picked.value }); replace('checkout', { id: order.id, initial: order }) })
</script>

<template>
    <div class="space-y-4 p-4">
        <header class="px-1"><h1 class="text-[20px] font-bold">تمدید سرویس</h1><p class="text-[13.5px] leading-6 text-soft">{{ state.config.renew_mode === 'add' ? 'حجم و زمان پلن به باقی‌مانده شما اضافه می‌شود.' : 'حجم و زمان از نو شروع می‌شود؛ لینک همان می‌ماند.' }}</p></header>
        <p v-if="failed" class="card p-5 text-center text-soft">{{ failed }}</p>
        <div v-else-if="!plans" class="space-y-3"><div v-for="i in 3" :key="i" class="skeleton h-20 !rounded-[20px]" /></div>
        <p v-else-if="!plans.length" class="card p-6 text-center text-[14px] leading-7 text-soft">فعلاً پلنی برای تمدید این سرویس نیست. از پشتیبانی بپرسید.</p>
        <template v-else>
            <div class="space-y-2.5" role="radiogroup" aria-label="پلن تمدید">
                <button v-for="p in plans" :key="p.id" type="button" role="radio" :aria-checked="picked === p.id" class="card flex w-full items-center gap-3 p-4 text-start transition-colors" :class="picked === p.id ? '!border-primary bg-primary-soft' : ''" @click="picked = p.id">
                    <span class="min-w-0 flex-1"><span class="block text-[15.5px] font-bold">{{ p.name }}</span><span class="block text-[13px] text-soft">{{ volume(p.volume) }} · {{ days(p.days) }}</span></span>
                    <span class="text-end"><s v-if="p.old_price" class="block text-[12px] text-faint">{{ money(p.old_price) }}</s><b class="text-[15px]">{{ money(p.price) }}</b></span>
                    <Icon v-if="picked === p.id" name="check-circle" size="24" class="text-primary" /><span v-else class="size-6 rounded-full border-2 border-line" />
                </button>
            </div>
            <div class="action-bar"><button type="button" class="big big-primary" :disabled="busy || !picked" @click="next">ادامه و پرداخت</button></div>
        </template>
    </div>
</template>
