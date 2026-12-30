<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import Icon from './Icon.vue'

// آیکن کوچک رنگی برای یک عملیات؛ با نشانه‌گیری موس (یا فوکوس با صفحه‌کلید) نام عملیات نشان داده می‌شود.
const props = defineProps({
    label: { type: String, required: true },
    icon: { type: String, required: true },
    tone: { type: String, default: 'primary' },
    href: { type: String, default: '' },
})
const emit = defineEmits(['click'])
const el = ref(null)
const tip = ref(null)

function show() {
    const r = el.value?.getBoundingClientRect()
    if (r) tip.value = { x: r.left + r.width / 2, y: r.top - 8 }
}
const hide = () => (tip.value = null)
const press = (event) => { if (!props.href) emit('click', event) }

onMounted(() => addEventListener('scroll', hide, true))
onBeforeUnmount(() => removeEventListener('scroll', hide, true))
</script>

<template>
    <component
        :is="href ? 'a' : 'button'"
        ref="el"
        :href="href || undefined"
        :type="href ? undefined : 'button'"
        :aria-label="label"
        class="tile size-8 shrink-0 ring-1 ring-current/10 transition duration-150 hover:-translate-y-0.5 hover:shadow-md hover:brightness-95 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current"
        :class="`c-${tone}`"
        @click="press"
        @mouseenter="show"
        @mouseleave="hide"
        @focus="show"
        @blur="hide"
    >
        <Icon :name="icon" size="17" />
        <Teleport to="body">
            <span
                v-if="tip"
                role="tooltip"
                class="pointer-events-none fixed z-[80] -translate-x-1/2 -translate-y-full whitespace-nowrap rounded-lg bg-slate-900 px-2.5 py-1 text-xs font-semibold text-white shadow-lg"
                :style="{ left: `${tip.x}px`, top: `${tip.y}px` }"
            >{{ label }}</span>
        </Teleport>
    </component>
</template>
