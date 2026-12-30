<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { fitMenu } from '../lib/fit'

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
    style.value = fitMenu(r, p, { align: props.align, width: p.width })
}
const close = (event) => { if (open.value && !root.value?.contains(event.target) && !panel.value?.contains(event.target)) open.value = false }
const key = (event) => event.key === 'Escape' && (open.value = false)
const scroll = (event) => { if (open.value && !panel.value?.contains(event.target)) open.value = false }
const resize = () => open.value && place()
onMounted(() => { document.addEventListener('mousedown', close); document.addEventListener('keydown', key); addEventListener('scroll', scroll, true); addEventListener('resize', resize) })
onBeforeUnmount(() => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', key); removeEventListener('scroll', scroll, true); removeEventListener('resize', resize) })
defineExpose({ close: () => (open.value = false) })
</script>

<template>
    <span ref="root" class="inline-flex">
        <slot name="trigger" :toggle="toggle" :open="open" />
        <Teleport to="body">
            <Transition name="pop">
                <div v-if="open" ref="panel" class="menu fixed z-[60] max-w-[calc(100vw-16px)] overflow-y-auto overscroll-contain" :style="{ ...style, width }" role="menu" @click="open = false"><slot /></div>
            </Transition>
        </Teleport>
    </span>
</template>
