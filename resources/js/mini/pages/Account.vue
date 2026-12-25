<script setup>
import { computed, onMounted, ref } from 'vue'
import { get, put } from '../api'
import Icon from '../components/Icon.vue'
import Row from '../components/Row.vue'
import Sheet from '../components/Sheet.vue'
import Switch from '../components/Switch.vue'
import { fa, jalali, short } from '../format'
import { copy, go, run, state, toast } from '../store'
import { tg } from '../tg'

const user = computed(() => state.user)
const letters = computed(() => user.value.name.replace(/^@/, '').slice(0, 1))
const notices = ref([])
const sheet = ref('')
const alerts = computed({ get: () => sheet.value === 'alerts', set: () => { sheet.value = '' } })
const terms = computed({ get: () => sheet.value === 'terms', set: () => { sheet.value = '' } })
const busy = ref(false)
onMounted(async () => { notices.value = (await get('/notifications').catch(() => ({ notifications: [] }))).notifications })
const flip = (n) => run(busy, async () => { notices.value = (await put('/notifications', { key: n.key, on: !n.on })).notifications; tg.tap() })
const rewards = computed(() => state.rewards.filter((r) => r.type !== 'lottery' || r.tickets > 0 || r.min_order > 0))
</script>

<template>
    <div class="space-y-4 p-4">
        <section class="card p-5">
            <div class="flex items-center gap-4"><span class="grid size-14 place-items-center rounded-full text-[22px] font-bold text-white" :style="{ background: state.config.color }">{{ letters }}</span><div class="min-w-0 flex-1"><h1 class="truncate text-[18px] font-bold">{{ user.name }}</h1><button v-if="user.telegram_id" type="button" class="flex items-center gap-1.5 text-[13px] text-faint" @click="copy(user.telegram_id, 'آیدی عددی کپی شد')"><span class="ltr">{{ user.telegram_id }}</span><Icon name="copy" size="14" /></button></div><span v-if="user.reseller" class="badge c-violet">نماینده</span></div>
            <dl class="mt-5 grid grid-cols-3 divide-x divide-line text-center"><div><dt class="text-[12.5px] text-faint">سرویس</dt><dd class="text-[17px] font-extrabold">{{ fa(user.totals.services) }}</dd></div><div><dt class="text-[12.5px] text-faint">خرید</dt><dd class="text-[17px] font-extrabold">{{ fa(user.totals.orders) }}</dd></div><div><dt class="text-[12.5px] text-faint">مجموع</dt><dd class="text-[17px] font-extrabold">{{ short(user.totals.spent) }}</dd></div></dl>
        </section>
        <section class="card divide-y divide-line overflow-hidden">
            <Row icon="receipt" color="orange" title="سفارش‌ها و فاکتور" @click="go('orders')" />
            <Row icon="users-three" color="teal" title="دعوت از دوستان" note="از خرید دوستانتان درآمد داشته باشید" @click="go('referral')" />
            <Row v-for="r in rewards" :key="r.id" icon="gift" color="pink" :title="r.name" :note="r.can_claim ? 'یک شانس دارید' : ''" @click="go('wheel', { id: r.id })" />
        </section>
        <section class="card divide-y divide-line overflow-hidden">
            <Row icon="bell" color="amber" title="اعلان‌ها" note="چه پیام‌هایی در ربات بیاید" @click="sheet = 'alerts'" />
            <Row v-if="state.config.channel" icon="megaphone-simple" color="sky" title="کانال ما" :note="state.config.channel" @click="tg.open('https://t.me/' + state.config.channel.replace(/^(@|https:\/\/t\.me\/)/, ''))" />
            <Row v-if="state.config.terms" icon="scroll" color="slate" title="قوانین" @click="sheet = 'terms'" />
        </section>
        <p class="text-center text-[12.5px] text-faint">عضویت از {{ jalali(user.joined_at, false) }}</p>
        <Sheet v-model="alerts" title="اعلان‌ها"><div class="card divide-y divide-line overflow-hidden"><Row v-for="n in notices" :key="n.key" :title="n.label" @click="flip(n)"><Switch :on="n.on" /></Row></div></Sheet>
        <Sheet v-model="terms" title="قوانین"><p class="whitespace-pre-line text-[14.5px] leading-8">{{ state.config.terms }}</p></Sheet>
    </div>
</template>
