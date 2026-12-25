<script setup>
import { onUnmounted, watch } from 'vue'
import { sheets } from '../store'
import Icon from './Icon.vue'

const open = defineModel({ type: Boolean, default: false })
defineProps({ title: { type: String, default: '' } })
const close = () => { open.value = false }
const drop = () => { const at = sheets.indexOf(close); at >= 0 && sheets.splice(at, 1) }
watch(open, (on) => { on ? sheets.push(close) : drop(); document.body.style.overflow = on ? 'hidden' : '' }, { immediate: true })
onUnmounted(() => { drop(); document.body.style.overflow = '' })
</script>

<template>
    <Teleport to="body">
        <Transition name="fade"><div v-if="open" class="fixed inset-0 z-40 bg-black/45" @click="close" /></Transition>
        <Transition name="sheet">
            <section v-if="open" role="dialog" aria-modal="true" :aria-label="title" class="fixed inset-x-0 bottom-0 z-50 mx-auto max-h-[88vh] max-w-xl overflow-y-auto rounded-t-[26px] bg-surface pb-[calc(20px+env(safe-area-inset-bottom))]">
                <header class="sticky top-0 z-10 flex items-center justify-between bg-surface px-5 pb-2 pt-4">
                    <h2 class="text-[17px] font-bold">{{ title }}</h2>
                    <button type="button" class="grid size-9 place-items-center rounded-full bg-raised text-soft" aria-label="بستن" @click="close"><Icon name="x" size="16" /></button>
                </header>
                <div class="px-5 pt-1"><slot :close="close" /></div>
            </section>
        </Transition>
    </Teleport>
</template>
