<script setup>
import { money } from '../format'
import Icon from './Icon.vue'

const picked = defineModel({ type: Number, default: null })
defineProps({ methods: { type: Array, required: true } })
const icons = { card: 'credit-card', stars: 'star' }
const icon = (m) => icons[m.gateway] ?? (/usdt|trc20|bep20|ton|crypto|nowpay|plisio|oxapay|heleket|coin/.test(m.gateway) ? 'currency-btc' : 'bank')
</script>

<template>
    <div class="card divide-y divide-line overflow-hidden" role="radiogroup" aria-label="روش پرداخت">
        <button v-for="m in methods" :key="m.id" type="button" role="radio" :aria-checked="picked === m.id" class="flex min-h-[60px] w-full items-center gap-3 px-4 py-2.5 text-start active:bg-raised" @click="picked = m.id">
            <span class="tile c-emerald size-10 text-[19px]"><span v-if="m.emoji">{{ m.emoji }}</span><Icon v-else :name="icon(m)" size="22" /></span>
            <span class="min-w-0 flex-1"><span class="block text-[15px] font-medium">{{ m.title }}</span><span v-if="m.fee" class="block text-[12.5px] text-faint">کارمزد {{ money(m.fee) }}</span></span>
            <span class="grid size-[22px] place-items-center rounded-full border-2" :class="picked === m.id ? 'border-primary' : 'border-line'"><span v-if="picked === m.id" class="size-3 rounded-full bg-primary" /></span>
        </button>
    </div>
</template>
