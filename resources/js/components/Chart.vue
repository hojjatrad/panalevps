<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { fa, num, short } from '../lib/format'

const props = defineProps({ rows: { type: Array, required: true }, field: { type: String, default: 'sales' }, height: { type: Number, default: 240 }, unit: { type: String, default: 'تومان' }, color: { type: String, default: 'emerald' } })
const box = ref(null)
const width = ref(600)
const hover = ref(null)
const pad = { top: 14, bottom: 26, left: 66, right: 22 }
let watcher
onMounted(() => { watcher = new ResizeObserver(([e]) => (width.value = e.contentRect.width)); watcher.observe(box.value) })
onBeforeUnmount(() => watcher?.disconnect())

const values = computed(() => props.rows.map((r) => r[props.field] ?? 0))
// سقف محور یک عدد گرد است تا خط‌های راهنما خوانا باشند
const top = computed(() => { const max = Math.max(...values.value, 1); const unit = 10 ** Math.floor(Math.log10(max)); return [1, 1.5, 2, 3, 4, 5, 6, 8, 10].map((k) => k * unit).find((v) => v >= max) ?? max })
const inner = computed(() => ({ w: Math.max(10, width.value - pad.left - pad.right), h: props.height - pad.top - pad.bottom }))
// زمان از راست به چپ جلو می‌رود، مثل خواندن فارسی
const points = computed(() => values.value.map((v, i) => [pad.left + inner.value.w - (values.value.length > 1 ? (i / (values.value.length - 1)) * inner.value.w : inner.value.w / 2), pad.top + inner.value.h - (v / top.value) * inner.value.h]))
const line = computed(() => points.value.map(([x, y], i, all) => { if (!i) return `M${x},${y}`; const [px, py] = all[i - 1]; const mid = (px + x) / 2; return `C${mid},${py} ${mid},${y} ${x},${y}` }).join(''))
const area = computed(() => (points.value.length ? `${line.value}L${points.value.at(-1)[0]},${pad.top + inner.value.h}L${points.value[0][0]},${pad.top + inner.value.h}Z` : ''))
const labels = computed(() => { const every = Math.max(1, Math.ceil(props.rows.length / Math.max(2, Math.floor(inner.value.w / 64)))); return props.rows.map((r, i) => ({ text: r.label, x: points.value[i][0], show: i % every === 0 })).filter((l) => l.show) })
function move(e) { const x = e.clientX - box.value.getBoundingClientRect().left; let best = 0; points.value.forEach(([px], i) => { if (Math.abs(px - x) < Math.abs(points.value[best][0] - x)) best = i }); hover.value = best }
</script>

<template>
    <div ref="box" class="relative" :class="`c-${color}`" @pointermove="move" @pointerleave="hover = null">
        <svg :width="width" :height="height" role="img" :aria-label="`نمودار ${unit}`" class="block">
            <defs><linearGradient :id="`g-${field}`" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="var(--c)" stop-opacity=".24" /><stop offset="1" stop-color="var(--c)" stop-opacity="0" /></linearGradient></defs>
            <g v-for="k in [0, .25, .5, .75, 1]" :key="k"><line :x1="pad.left" :x2="width - pad.right" :y1="pad.top + inner.h * (1 - k)" :y2="pad.top + inner.h * (1 - k)" stroke="var(--line)" :stroke-dasharray="k ? '3 4' : ''" /><text :x="pad.left - 8" :y="pad.top + inner.h * (1 - k) + 4" text-anchor="start" direction="rtl" font-size="11" fill="var(--faint)">{{ short(top * k) }}</text></g>
            <text v-for="l in labels" :key="l.x" :x="l.x" :y="height - 6" text-anchor="middle" font-size="11" fill="var(--faint)">{{ fa(l.text) }}</text>
            <path :d="area" :fill="`url(#g-${field})`" /><path :d="line" fill="none" stroke="var(--c)" stroke-width="2.5" stroke-linecap="round" />
            <g v-if="hover !== null"><line :x1="points[hover][0]" :x2="points[hover][0]" :y1="pad.top" :y2="pad.top + inner.h" stroke="var(--c)" stroke-opacity=".4" /><circle :cx="points[hover][0]" :cy="points[hover][1]" r="5" fill="var(--c)" stroke="var(--surface)" stroke-width="2.5" /></g>
        </svg>
        <div v-if="hover !== null" class="menu pointer-events-none absolute top-0 z-10 !px-3 !py-2 text-[12.5px] whitespace-nowrap" :style="{ left: `${Math.min(width - 150, Math.max(0, points[hover][0] - 75))}px` }"><div class="text-faint">{{ fa(rows[hover].label) }}</div><b>{{ num(values[hover]) }} {{ unit }}</b><div v-if="field === 'sales'" class="text-soft">{{ num(rows[hover].orders) }} سفارش</div></div>
    </div>
</template>
