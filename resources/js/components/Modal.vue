<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Icon from './Icon.vue'

const props = defineProps({ open: Boolean, title: { type: String, default: '' }, wide: Boolean, icon: { type: String, default: '' }, color: { type: String, default: 'primary' } })
const emit = defineEmits(['close'])
const box = ref(null)
let previous = null
// با پنهان شدن نوار اسکرول، صفحه پشت پنجره نباید جابه‌جا شود
function lock(on) {
    const gap = innerWidth - document.documentElement.clientWidth
    document.body.style.paddingRight = on && gap > 0 ? `${gap}px` : ''
    document.documentElement.style.overflow = on ? 'hidden' : ''
}

watch(() => props.open, async (open) => {
    lock(open)
    if (open) {
        previous = document.activeElement
        await nextTick()
        ;(box.value?.querySelector('[autofocus], input:not([type=hidden]):not([disabled]), textarea, select') ?? box.value)?.focus({ preventScroll: true })
    } else previous?.focus?.({ preventScroll: true })
}, { immediate: true })

// فوکوس صفحه‌کلید داخل پنجره می‌ماند
function trap(event) {
    if (!props.open) return
    if (event.key === 'Escape') return emit('close')
    if (event.key !== 'Tab' || !box.value) return
    const items = [...box.value.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex="0"]')].filter((el) => el.offsetParent)
    if (!items.length) return
    const [first, last] = [items[0], items.at(-1)]
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus() }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}
onMounted(() => document.addEventListener('keydown', trap))
onBeforeUnmount(() => { document.removeEventListener('keydown', trap); lock(false) })
</script>

<template>
    <Teleport to="body">
        <Transition name="fade">
            <div v-if="open" class="fixed inset-0 z-50 grid items-end sm:place-items-center overflow-y-auto bg-black/45 p-0 sm:p-6 backdrop-blur-[2px]" @mousedown.self="emit('close')">
                <Transition name="pop" appear>
                    <div ref="box" tabindex="-1" role="dialog" aria-modal="true" :aria-label="title" class="card w-full rounded-b-none sm:rounded-b-[18px] outline-none shadow-2xl" :class="wide ? 'sm:max-w-3xl' : 'sm:max-w-lg'">
                        <header v-if="title" class="flex items-center gap-3 px-5 pt-5">
                            <span v-if="icon" class="tile size-10" :class="`c-${color}`"><Icon :name="icon" size="22" /></span>
                            <h2 class="grow text-[17px] font-bold">{{ title }}</h2>
                            <button type="button" class="btn btn-ghost btn-icon" aria-label="بستن" @click="emit('close')"><Icon name="x" /></button>
                        </header>
                        <div class="max-h-[78vh] overflow-y-auto px-5 py-4"><slot /></div>
                        <footer v-if="$slots.footer" class="flex flex-wrap justify-end gap-2 border-t px-5 py-4"><slot name="footer" /></footer>
                    </div>
                </Transition>
            </div>
        </Transition>
    </Teleport>
</template>
