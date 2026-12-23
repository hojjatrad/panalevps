<script setup>
import { computed } from 'vue'

const props = defineProps({ percent: { type: Number, default: 0 }, size: { type: Number, default: 64 }, width: { type: Number, default: 7 }, unlimited: Boolean })
const radius = computed(() => (props.size - props.width) / 2)
const around = computed(() => 2 * Math.PI * radius.value)
const used = computed(() => Math.min(100, Math.max(0, props.percent)))
const color = computed(() => (props.unlimited || used.value < 75 ? 'var(--primary)' : used.value < 92 ? '#f59e0b' : '#f43f5e'))
</script>

<template>
    <div class="relative grid shrink-0 place-items-center" :style="{ width: size + 'px', height: size + 'px' }">
        <svg :width="size" :height="size" class="absolute inset-0 -rotate-90" aria-hidden="true">
            <circle :cx="size / 2" :cy="size / 2" :r="radius" fill="none" stroke="var(--raised)" :stroke-width="width" />
            <circle :cx="size / 2" :cy="size / 2" :r="radius" fill="none" :stroke="color" :stroke-width="width" stroke-linecap="round" :stroke-dasharray="around" :stroke-dashoffset="around * (1 - (unlimited ? 1 : Math.max(used, used > 0 ? 2 : 0) / 100))" class="transition-[stroke-dashoffset] duration-700" />
        </svg>
        <div class="relative text-center leading-tight"><slot /></div>
    </div>
</template>
