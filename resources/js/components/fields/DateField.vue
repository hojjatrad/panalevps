<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { fa, fromParts, jalali, MONTHS, monthDays, parts, toGregorian } from '../../lib/format'
import Icon from '../Icon.vue'

const props = defineProps({ modelValue: { type: String, default: null }, id: { type: String, default: '' }, disabled: Boolean, bad: Boolean, time: { type: Boolean, default: true } })
const emit = defineEmits(['update:modelValue', 'blur'])
const open = ref(false)
const root = ref(null)
const panel = ref(null)
const place = ref({})
const view = ref({ jy: 1405, jm: 1 })
const today = parts(new Date())
const value = computed(() => (props.modelValue ? parts(new Date(props.modelValue)) : null))
const days = computed(() => {
    const [gy, gm, gd] = toGregorian(view.value.jy, view.value.jm, 1)
    const offset = (new Date(Date.UTC(gy, gm - 1, gd)).getUTCDay() + 1) % 7 // هفته از شنبه
    return [...Array(offset).fill(0), ...Array.from({ length: monthDays(view.value.jy, view.value.jm) }, (_, i) => i + 1)]
})
async function show() {
    if (props.disabled) return
    const base = value.value ?? today
    view.value = { jy: base.jy, jm: base.jm }
    open.value = !open.value
    await nextTick()
    const r = root.value.getBoundingClientRect()
    const up = innerHeight - r.bottom < 380 && r.top > 380
    place.value = { left: `${Math.max(8, Math.min(innerWidth - 308, r.right - 300))}px`, ...(up ? { bottom: `${innerHeight - r.top + 6}px` } : { top: `${r.bottom + 6}px` }) }
}
function move(step) {
    let { jy, jm } = view.value
    jm += step
    if (jm < 1) { jm = 12; jy-- }
    if (jm > 12) { jm = 1; jy++ }
    view.value = { jy, jm }
}
const set = (next) => emit('update:modelValue', fromParts(next).toISOString())
const pick = (jd) => { set({ h: 0, i: 0, ...(value.value ?? {}), ...view.value, jd }); props.time || (open.value = false) }
const clock = (key, raw) => value.value && set({ ...value.value, [key]: Number(raw) })
const quick = (n) => { const base = parts(new Date(Date.now() + n * 864e5)); set(n === 0 ? base : { ...base, h: value.value?.h ?? base.h, i: value.value?.i ?? base.i }); view.value = { jy: base.jy, jm: base.jm } }
const outside = (event) => { if (open.value && !root.value?.contains(event.target) && !panel.value?.contains(event.target)) { open.value = false; emit('blur') } }
onMounted(() => document.addEventListener('mousedown', outside))
onBeforeUnmount(() => document.removeEventListener('mousedown', outside))
</script>

<template>
    <div ref="root">
        <button :id="id" type="button" :disabled="disabled" class="input flex items-center gap-2 text-start" :class="{ bad }" @click="show">
            <Icon name="calendar-dots" size="18" class="text-faint" /><span class="grow" :class="modelValue ? '' : 'text-faint'">{{ modelValue ? jalali(modelValue, time) : 'انتخاب تاریخ' }}</span>
            <span v-if="modelValue" role="button" aria-label="پاک کردن" class="text-faint hover:text-ink" @click.stop="emit('update:modelValue', null)"><Icon name="x" size="16" /></span>
        </button>
        <Teleport to="body">
            <Transition name="pop">
                <div v-if="open" ref="panel" class="menu fixed z-[70] w-[300px] !p-3" :style="place">
                    <div class="mb-2 flex items-center justify-between">
                        <button type="button" class="btn btn-ghost btn-icon" aria-label="ماه قبل" @click="move(-1)"><Icon name="caret-right" size="18" /></button>
                        <b>{{ MONTHS[view.jm - 1] }} {{ fa(view.jy) }}</b>
                        <button type="button" class="btn btn-ghost btn-icon" aria-label="ماه بعد" @click="move(1)"><Icon name="caret-left" size="18" /></button>
                    </div>
                    <div class="grid grid-cols-7 gap-0.5 text-center text-[13px]">
                        <span v-for="d in ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج']" :key="d" class="py-1 text-[12px] text-faint">{{ d }}</span>
                        <template v-for="(d, i) in days" :key="i">
                            <span v-if="!d" />
                            <button v-else type="button" class="h-8 rounded-lg hover:bg-raised" :class="[value && value.jy === view.jy && value.jm === view.jm && value.jd === d ? '!bg-primary font-bold text-white' : today.jy === view.jy && today.jm === view.jm && today.jd === d ? 'text-primary font-bold' : i % 7 === 6 ? 'text-rose-500' : '']" @click="pick(d)">{{ fa(d) }}</button>
                        </template>
                    </div>
                    <div class="mt-3 flex items-center gap-1.5 border-t pt-3">
                        <button v-for="[label, n] in [['الان', 0], ['۷ روز', 7], ['۳۰ روز', 30]]" :key="n" type="button" class="btn btn-ghost btn-sm !px-2" @click="quick(n)">{{ label }}</button>
                        <div v-if="time && value" class="ms-auto flex items-center gap-1 ltr">
                            <select class="rounded-lg border bg-surface px-1 py-1" aria-label="ساعت" :value="value.h" @change="clock('h', $event.target.value)"><option v-for="h in 24" :key="h" :value="h - 1">{{ fa(String(h - 1).padStart(2, '0')) }}</option></select>:<select class="rounded-lg border bg-surface px-1 py-1" aria-label="دقیقه" :value="value.i" @change="clock('i', $event.target.value)"><option v-for="m in 60" :key="m" :value="m - 1">{{ fa(String(m - 1).padStart(2, '0')) }}</option></select>
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>
