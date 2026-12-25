<script setup>
import { computed, onMounted, watch } from 'vue'
import Icon from './components/Icon.vue'
import Account from './pages/Account.vue'
import Checkout from './pages/Checkout.vue'
import Gate from './pages/Gate.vue'
import Help from './pages/Help.vue'
import Home from './pages/Home.vue'
import Orders from './pages/Orders.vue'
import Payment from './pages/Payment.vue'
import Product from './pages/Product.vue'
import Referral from './pages/Referral.vue'
import Renew from './pages/Renew.vue'
import Service from './pages/Service.vue'
import Shop from './pages/Shop.vue'
import Support from './pages/Support.vue'
import Ticket from './pages/Ticket.vue'
import TopUp from './pages/TopUp.vue'
import Wallet from './pages/Wallet.vue'
import Wheel from './pages/Wheel.vue'
import { answer, back, boot, current, openTab, sheets, state, tab, TABS } from './store'
import { tg } from './tg'

const pages = { home: Home, shop: Shop, wallet: Wallet, support: Support, account: Account, service: Service, renew: Renew, product: Product, checkout: Checkout, payment: Payment, topup: TopUp, ticket: Ticket, help: Help, orders: Orders, referral: Referral, wheel: Wheel }
const deep = computed(() => state.stack.length > 1)
const icons = { success: 'check-circle', error: 'warning-circle', info: 'info' }

watch(() => deep.value || sheets.length > 0 || state.question !== null, (on) => tg.back(on, back), { immediate: true })
onMounted(() => { tg.start(); boot() })
</script>

<template>
    <div class="mx-auto min-h-dvh max-w-xl" :style="{ '--brand': state.config.color }">
        <div v-if="state.phase === 'loading'" class="space-y-4 p-4" aria-busy="true" aria-label="در حال بارگذاری">
            <div class="skeleton h-40 !rounded-[26px]" /><div v-for="i in 3" :key="i" class="skeleton h-24 !rounded-[22px]" />
        </div>
        <Gate v-else-if="state.phase === 'gate'" />
        <template v-else>
            <main :class="deep ? 'pb-4' : 'pb-[calc(84px+env(safe-area-inset-bottom))]'">
                <button v-if="deep && !tg.nativeBack" type="button" class="flex items-center gap-1.5 px-4 pt-3 text-[14px] font-medium text-primary" @click="back"><Icon name="arrow-right" size="17" /> بازگشت</button>
                <Transition :name="state.forward ? 'push' : 'pop-back'" mode="out-in">
                    <component :is="pages[current.name]" :key="current.key" v-bind="current.props" />
                </Transition>
            </main>
            <nav v-if="!deep" class="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-surface/95 pb-[env(safe-area-inset-bottom)] backdrop-blur" aria-label="بخش‌ها">
                <div class="mx-auto grid max-w-xl grid-cols-5">
                    <button v-for="t in TABS" :key="t.name" type="button" class="flex h-[62px] flex-col items-center justify-center gap-0.5 text-[11.5px] font-medium transition-colors" :class="tab === t.name ? 'text-primary' : 'text-faint'" :aria-current="tab === t.name ? 'page' : undefined" @click="openTab(t.name)">
                        <span class="grid h-[30px] w-[52px] place-items-center rounded-full transition-colors" :class="tab === t.name ? 'bg-primary-soft' : ''"><Icon :name="t.icon" size="23" /></span>{{ t.label }}
                    </button>
                </div>
            </nav>
        </template>

        <TransitionGroup name="toast" tag="div" class="pointer-events-none fixed inset-x-0 top-0 z-[60] mx-auto flex max-w-xl flex-col gap-2 p-3" aria-live="polite">
            <div v-for="t in state.toasts" :key="t.id" class="flex items-center gap-2.5 rounded-2xl bg-ink px-4 py-3 text-[14px] font-medium text-surface shadow-lg">
                <Icon :name="icons[t.type]" size="21" :class="t.type === 'error' ? 'text-rose-400' : 'text-emerald-400'" /><span class="min-w-0 flex-1">{{ t.text }}</span>
            </div>
        </TransitionGroup>

        <Transition name="fade">
            <div v-if="state.question" class="fixed inset-0 z-[70] grid place-items-center bg-black/50 p-6" @click.self="answer(false)">
                <div role="alertdialog" aria-modal="true" :aria-label="state.question.title" class="w-full max-w-sm rounded-[24px] bg-surface p-5 text-center">
                    <h2 class="text-[17px] font-bold">{{ state.question.title }}</h2>
                    <p v-if="state.question.text" class="mt-2 text-[14px] leading-6 text-soft">{{ state.question.text }}</p>
                    <div class="mt-5 grid grid-cols-2 gap-2.5">
                        <button type="button" class="big big-plain" @click="answer(false)">{{ state.question.no }}</button>
                        <button type="button" class="big" :class="state.question.danger ? 'big-danger' : 'big-primary'" @click="answer(true)">{{ state.question.yes }}</button>
                    </div>
                </div>
            </div>
        </Transition>
    </div>
</template>
