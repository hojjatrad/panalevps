<script setup>
import { latin } from '../lib/format'
import { copy } from '../lib/ui'
import Icon from './Icon.vue'
defineProps({ cell: { type: Object, required: true }, type: { type: String, default: 'text' } })
</script>

<template>
    <span v-if="type === 'badge'" class="badge" :class="`c-${cell.c || 'slate'}`"><span class="size-1.5 rounded-full bg-(--c)" />{{ cell.t }}</span>
    <button v-else-if="type === 'code' && cell.t !== '—'" type="button" class="code group inline-flex items-center gap-1.5 hover:text-primary" title="کپی" @click.stop="copy(cell.t)">{{ cell.t }}<Icon name="copy" size="13" class="opacity-0 group-hover:opacity-100" /></button>
    <span v-else-if="type === 'progress' && cell.v !== undefined" class="flex min-w-24 items-center gap-2"><span class="h-1.5 grow overflow-hidden rounded-full bg-raised"><span class="block h-full rounded-full" :class="cell.v >= 90 ? 'bg-rose-500' : cell.v >= 70 ? 'bg-amber-500' : 'bg-emerald-500'" :style="{ width: `${cell.v}%` }" /></span><span class="text-[12px] text-soft">{{ cell.t }}</span></span>
    <span v-else-if="type === 'color' && cell.v" class="inline-flex items-center gap-2"><span class="size-4 rounded" :style="{ background: cell.v }" /><span class="code">{{ cell.t }}</span></span>
    <span v-else :class="[latin(cell.t), cell.c ? `c-${cell.c} text-(--c)` : '', ['money', 'number', 'bytes', 'date'].includes(type) ? 'whitespace-nowrap' : '', cell.t === '—' ? 'text-faint' : '']">{{ cell.t }}</span>
</template>
