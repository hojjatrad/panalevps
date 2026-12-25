<script setup>
import { computed, onMounted } from 'vue'
import Empty from '../components/Empty.vue'
import Icon from '../components/Icon.vue'
import Ring from '../components/Ring.vue'
import { bytes, fa, money, place, STATUS } from '../format'
import { go, openTab, refreshServices, refreshUser, state } from '../store'

const user = computed(() => state.user)
const wheel = computed(() => state.rewards.find((r) => r.type === 'wheel' && r.can_claim) ?? state.rewards.find((r) => r.can_claim))
const tone = { info: 'sky', success: 'green', warning: 'amber', danger: 'red' }
const remain = (s) => (s.usage.total > 0 ? `${bytes(s.usage.remaining)} مانده` : 'حجم نامحدود')
const time = (s) => (s.status === 'on_hold' ? 'شروع با اولین اتصال' : s.time.days_left === null ? 'بدون انقضا' : s.time.days_left > 0 ? `${fa(s.time.days_left)} روز مانده` : 'امروز تمام می‌شود')
onMounted(() => { Promise.all([refreshServices(), refreshUser()]).catch(() => {}) }) // برگشت از خرید یا صفحه سرویس
</script>

<template>
    <div class="space-y-4 p-4">
        <section class="hero">
            <div class="flex items-center gap-3">
                <img v-if="state.config.logo" :src="state.config.logo" alt="" class="size-11 rounded-2xl object-cover">
                <div class="min-w-0 flex-1"><p class="text-[13px] opacity-80">{{ state.config.brand }}</p><h1 class="truncate text-[19px] font-bold">سلام {{ user.name }} 👋</h1></div>
            </div>
            <div class="mt-5 flex items-end justify-between gap-3">
                <button type="button" class="text-start" @click="openTab('wallet')"><span class="block text-[12.5px] opacity-80">موجودی کیف پول</span><span class="text-[22px] font-extrabold leading-8">{{ money(user.balance) }}</span></button>
                <button type="button" class="flex h-11 items-center gap-2 rounded-2xl bg-white px-5 text-[14.5px] font-bold text-slate-900 active:opacity-80" @click="openTab('shop')"><Icon name="plus" size="16" /> خرید سرویس</button>
            </div>
        </section>

        <article v-for="n in state.notices" :key="n.id" class="flex gap-3 rounded-[20px] p-4" :class="'c-' + (tone[n.level] ?? 'sky')" style="background: color-mix(in oklab, var(--c) 12%, var(--surface))">
            <Icon name="megaphone-simple" size="22" style="color: var(--c)" />
            <div class="min-w-0"><h3 class="text-[14.5px] font-bold">{{ n.title }}</h3><p v-if="n.body" class="whitespace-pre-line text-[13.5px] leading-6 text-soft">{{ n.body }}</p></div>
        </article>

        <button v-if="wheel" type="button" class="flex w-full items-center gap-3 rounded-[20px] bg-gradient-to-l from-amber-400 to-rose-500 p-4 text-start text-white active:opacity-90" @click="go('wheel', { id: wheel.id })">
            <span class="text-[28px]">🎁</span><span class="min-w-0 flex-1"><span class="block text-[15px] font-bold">{{ wheel.name }}</span><span class="block text-[13px] opacity-90">یک شانس دارید؛ همین حالا امتحان کنید</span></span><Icon name="caret-left" size="16" />
        </button>

        <section>
            <h2 v-if="state.services?.length" class="mb-2.5 px-1 text-[15px] font-bold">سرویس‌های من <span class="font-normal text-faint">({{ fa(state.services.length) }})</span></h2>
            <div class="space-y-3">
                <button v-for="s in state.services" :key="s.id" type="button" class="card flex w-full items-center gap-4 p-4 text-start active:bg-raised" :class="['active', 'on_hold'].includes(s.status) ? '' : 'opacity-75'" @click="go('service', { id: s.id })">
                    <Ring :percent="s.usage.percent" :unlimited="s.usage.total === 0" :size="62"><span class="text-[13px] font-bold">{{ s.usage.total ? fa(Math.round(s.usage.percent)) + '٪' : '∞' }}</span></Ring>
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-2"><span class="truncate text-[15.5px] font-bold">{{ s.name }}</span><span v-if="s.online" class="size-2 shrink-0 rounded-full bg-emerald-500" title="آنلاین" /></span>
                        <span class="mt-0.5 block truncate text-[13px] text-soft">{{ remain(s) }}</span>
                        <span class="mt-0.5 flex items-center gap-1.5 truncate text-[12.5px] text-faint"><Icon name="hourglass" size="14" />{{ time(s) }}<template v-if="s.location"> · {{ place(s.location) }}</template></span>
                    </span>
                    <span class="flex shrink-0 flex-col items-end gap-2"><span class="badge" :class="'c-' + STATUS[s.status]">{{ s.status_label }}</span><Icon name="caret-left" size="14" class="text-faint" /></span>
                </button>
            </div>
            <div v-if="state.services && !state.services.length" class="card">
                <Empty icon="rocket-launch" title="هنوز سرویسی ندارید" text="یک پلن انتخاب کنید؛ سرویس چند ثانیه بعد از پرداخت آماده می‌شود.">
                    <button type="button" class="big big-primary" @click="openTab('shop')">دیدن پلن‌ها</button>
                    <button type="button" class="big big-plain" @click="go('help')">راهنمای اتصال</button>
                </Empty>
            </div>
        </section>
    </div>
</template>
