<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps({ align: { type: String, default: 'end' }, width: { type: String, default: '220px' } })
const open = ref(false)
const root = ref(null)
const panel = ref(null)
const style = ref({})

async function toggle() {
    open.value = !open.value
    if (!open.value) return
    await nextTick()
    place()
}
// جای منو طوری حساب می‌شود که از صفحه بیرون نزند و داخل جدول هم بریده نشود
function place() {
    const r = root.value?.getBoundingClientRect()
    const p = panel.value?.getBoundingClientRect()
    if (!r || !p) return
    const below = innerHeight - r.bottom > p.height + 12 || r.top < p.height + 12
    const left = props.align === 'end' ? r.left : r.right - p.width
    style.value = { top: `${below ? r.bottom + 6 : r.top - p.height - 6}px`, left: `${Math.max(8, Math.min(innerWidth - p.width - 8, left))}px` }
}
const close = (event) => { if (open.value && !root.value?.contains(event.target) && !panel.value?.contains(event.target)) open.value = false }
const key = (event) => event.key === 'Escape' && (open.value = false)
const scroll = (event) => { if (open.value && !panel.value?.contains(event.target)) open.value = false }
onMounted(() => { document.addEventListener('mousedown', close); document.addEventListener('keydown', key); addEventListener('scroll', scroll, true) })
onBeforeUnmount(() => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', key); removeEventListener('scroll', scroll, true) })
defineExpose({ close: () => (open.value = false) })
</script>

<template>
    <span ref="root" class="inline-flex">
        <slot name="trigger" :toggle="toggle" :open="open" />
        <Teleport to="body">
            <Transition name="pop">
                <div v-if="open" ref="panel" class="menu fixed z-[60] max-h-[70vh] overflow-y-auto" :style="{ ...style, width }" role="menu" @click="open = false"><slot /></div>
            </Transition>
        </Teleport>
    </span>
</template>
