<script setup>
import { computed, onMounted, ref } from 'vue'
import { get, post } from '../api'
import Icon from '../components/Icon.vue'
import { fa, money } from '../format'
import { refreshUser, run, state } from '../store'
import { tg } from '../tg'

const props = defineProps({ id: { type: Number, required: true } })
const reward = computed(() => state.rewards.find((r) => r.id === props.id) ?? null)
const busy = ref(false)
const spin = ref(0)
const result = ref(null)
const prizes = computed(() => reward.value?.prizes ?? [])
const angle = computed(() => 360 / Math.max(1, prizes.value.length))
const COLORS = ['#6366f1', '#f59e0b', '#10b981', '#f43f5e', '#0ea5e9', '#a855f7', '#f97316', '#14b8a6']
const point = (deg, r = 100) => [100 + r * Math.sin((deg * Math.PI) / 180), 100 - r * Math.cos((deg * Math.PI) / 180)]
const slice = (i) => { const [a, b] = [point(i * angle.value), point((i + 1) * angle.value)]; return prizes.value.length === 1 ? 'M100 0A100 100 0 1 1 99.9 0Z' : `M100 100L${a.join(' ')}A100 100 0 ${angle.value > 180 ? 1 : 0} 1 ${b.join(' ')}Z` }
onMounted(async () => { state.rewards = (await get('/rewards').catch(() => ({ rewards: state.rewards }))).rewards })

/** جایزه را سرور انتخاب می‌کند؛ گردونه فقط روی همان خانه می‌ایستد */
const play = () => run(busy, async () => {
    result.value = null
    const r = await post(`/rewards/${props.id}/claim`)
    if (reward.value.type === 'wheel') {
        spin.value = spin.value - (spin.value % 360) + 360 * 6 - ((r.index ?? 0) + 0.5) * angle.value
        await new Promise((done) => setTimeout(done, 4300))
    }
    result.value = r
    state.rewards = state.rewards.map((x) => (x.id === props.id ? r.reward : x))
    tg.buzz(r.won ? 'success' : 'warning')
    refreshUser().catch(() => {})
})
</script>

<template>
    <div v-if="reward" class="space-y-5 p-4 text-center">
        <header><h1 class="text-[21px] font-extrabold">{{ reward.name }}</h1><p v-if="reward.description" class="mt-1 text-[14px] leading-7 text-soft">{{ reward.description }}</p></header>
        <template v-if="reward.type === 'wheel'">
            <div class="relative mx-auto aspect-square w-full max-w-[330px]">
                <span class="absolute left-1/2 top-[-6px] z-10 -translate-x-1/2 border-x-[13px] border-t-[24px] border-x-transparent border-t-ink drop-shadow" />
                <svg viewBox="0 0 200 200" class="size-full rounded-full shadow-xl" :style="{ transform: `rotate(${spin}deg)`, transition: 'transform 4.2s cubic-bezier(.12,.72,.08,1)' }" role="img" aria-label="گردونه شانس">
                    <g v-for="(p, i) in prizes" :key="i"><path :d="slice(i)" :fill="COLORS[i % COLORS.length]" stroke="#fff" stroke-width="1" /><text :transform="`rotate(${(i + 0.5) * angle} 100 100) translate(100 45) rotate(90)`" fill="#fff" :font-size="p.length > 14 ? 7.5 : 9.5" font-weight="700" text-anchor="middle" dominant-baseline="middle" direction="rtl">{{ p }}</text></g>
                    <circle cx="100" cy="100" r="15" fill="#fff" />
                </svg>
            </div>
            <Transition name="fade"><div v-if="result" class="card p-5"><p class="text-[36px] leading-none">{{ result.won ? '🎉' : '🙂' }}</p><p class="mt-2 text-[17px] font-bold">{{ result.won ? result.prize : 'این بار نشد؛ دفعه بعد!' }}</p><p v-if="result.won" class="mt-1 text-[13px] text-soft">موجودی کیف پول: {{ money(result.balance) }}</p></div></Transition>
            <button type="button" class="big big-primary" :disabled="busy || !reward.can_claim" @click="play">{{ busy ? 'در حال چرخش…' : reward.can_claim ? 'بچرخان!' : 'فعلاً شانسی ندارید' }}</button>
        </template>
        <template v-else-if="reward.type === 'join_reward'">
            <div class="card p-6"><p class="text-[42px] leading-none">📣</p><p class="mt-3 text-[15px] leading-8">در کانال عضو شوید و <b>{{ money(reward.amount) }}</b> هدیه بگیرید.</p></div>
            <button type="button" class="big big-plain" @click="tg.open(reward.channel_url)">باز کردن کانال</button>
            <button type="button" class="big big-primary" :disabled="busy || !reward.can_claim" @click="play">{{ result?.won || !reward.can_claim ? 'جایزه را گرفته‌اید' : 'عضو شدم، جایزه را بده' }}</button>
        </template>
        <div v-else class="card p-6"><p class="text-[42px] leading-none">🎟</p><p class="mt-3 text-[15px] leading-8">شما <b>{{ fa(reward.tickets) }}</b> شانس در این قرعه‌کشی دارید.<br>با هر خرید بالای {{ money(reward.min_order) }} یک شانس می‌گیرید؛ {{ fa(reward.winners) }} نفر برنده می‌شوند.</p></div>
    </div>
    <p v-else class="p-10 text-center text-soft"><Icon name="gift" size="40" class="mx-auto mb-3" />این جایزه تمام شده است.</p>
</template>
