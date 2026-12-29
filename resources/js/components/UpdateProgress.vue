<script setup>
import { computed } from 'vue'
import { fa } from '../lib/format'

const props = defineProps({ state: { type: Object, required: true } })

// زمان از روی شروع ثبت‌شده محاسبه می‌شود؛ هر بار که وضعیت تازه برسد به‌روز می‌شود
const minutes = computed(() => (props.state.started_at ? Math.max(0, Math.floor((Date.now() / 1000 - props.state.started_at) / 60)) : 0))
const count = computed(() => props.state.steps?.length ?? 0)
</script>

<template>
    <div class="space-y-3" role="status" aria-live="polite">
        <div class="flex items-center justify-between gap-3 text-[14px]">
            <span class="font-bold">{{ state.label }}</span>
            <span class="font-extrabold tabular-nums">{{ fa(state.percent) }}٪</span>
        </div>
        <div class="h-2.5 overflow-hidden rounded-full bg-raised" role="progressbar" :aria-valuenow="state.percent" aria-valuemin="0" aria-valuemax="100">
            <span class="block h-full rounded-full bg-primary transition-[width] duration-500" :style="{ width: `${state.percent}%` }" />
        </div>
        <div class="flex flex-wrap justify-between gap-2 text-[12.5px] text-soft">
            <span v-if="state.status !== 'queued'">مرحله {{ fa(state.step + 1) }} از {{ fa(count) }}<template v-if="state.detail"> • {{ state.detail }}</template></span>
            <span>{{ minutes > 0 ? `${fa(minutes)} دقیقه از شروع گذشته` : 'تازه شروع شد' }}</span>
        </div>
        <p v-if="state.status === 'stale'" class="rounded-xl bg-amber-50 p-3 text-[12.5px] leading-7 text-amber-800">
            چند دقیقه است پیشرفتی ثبت نشده. مراحل بکاپ و مایگریشن می‌توانند طول بکشند؛ اگر بعد از مدتی هم تغییری نبود، صفحه را بازخوانی کنید و بخش سابقه را ببینید.
        </p>
    </div>
</template>
