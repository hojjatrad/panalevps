<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../../lib/api'
import { latin } from '../../lib/format'
import Icon from '../Icon.vue'
import { fitMenu } from '../../lib/fit'

const props = defineProps({ modelValue: { type: [String, Number, Array, Boolean], default: null }, options: { type: Array, default: () => [] }, multiple: Boolean, clearable: Boolean, placeholder: { type: String, default: 'انتخاب کنید' }, remote: { type: String, default: '' }, id: { type: String, default: '' }, disabled: Boolean, bad: Boolean, groups: { type: Object, default: null } })
const emit = defineEmits(['update:modelValue', 'blur'])
const open = ref(false)
const query = ref('')
const at = ref(0)
const root = ref(null)
const panel = ref(null)
const field = ref(null)
const place = ref({})
const found = ref([])
const known = ref({})
const loading = ref(false)

const all = computed(() => (props.remote ? found.value : props.options))
const normal = (text) => String(text ?? '').replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/\u200c/g, ' ').toLowerCase()
const shown = computed(() => (props.remote || !query.value ? all.value : all.value.filter((o) => normal(o.label).includes(normal(query.value)))))
const picked = computed(() => (props.multiple ? (props.modelValue ?? []) : props.modelValue === null || props.modelValue === undefined ? [] : [props.modelValue]).map(String))
const label = (value) => props.options.find((o) => String(o.value) === String(value))?.label ?? known.value[value] ?? value
const empty = computed(() => picked.value.length === 0 || (!props.multiple && picked.value[0] === '' && !props.options.some((o) => o.value === '')))

let timer
let abort
async function search() {
    if (!props.remote) return
    abort?.abort()
    abort = new AbortController()
    loading.value = true
    try {
        found.value = await api(`${props.remote}?q=${encodeURIComponent(query.value)}`, { signal: abort.signal })
        found.value.forEach((o) => (known.value[o.value] = o.label))
    } catch { /* جستجوی قبلی لغو شد */ } finally { loading.value = false }
}
watch(query, () => { at.value = 0; clearTimeout(timer); timer = setTimeout(search, 250) })

async function show() {
    if (props.disabled) return
    open.value = true
    query.value = ''
    at.value = Math.max(0, shown.value.findIndex((o) => picked.value.includes(String(o.value))))
    props.remote && search()
    await nextTick()
    position()
    field.value?.focus()
}
function position() {
    const r = root.value?.getBoundingClientRect()
    if (!r) return
    const width = Math.min(Math.max(r.width, 200), innerWidth - 16)
    const p = panel.value?.getBoundingClientRect() ?? { height: 320, width }
    place.value = { ...fitMenu(r, { ...p, height: Math.min(p.height || 320, 320) }, { align: 'start', width }) }
}
function hide() { if (open.value) { open.value = false; emit('blur') } }
function pick(option) {
    if (props.multiple) {
        const list = [...(props.modelValue ?? [])]
        const index = list.findIndex((v) => String(v) === String(option.value))
        index >= 0 ? list.splice(index, 1) : list.push(option.value)
        emit('update:modelValue', list)
        return
    }
    emit('update:modelValue', option.value)
    hide()
    root.value?.querySelector('button')?.focus()
}
function key(event) {
    if (event.key === 'ArrowDown') { event.preventDefault(); at.value = Math.min(shown.value.length - 1, at.value + 1) }
    else if (event.key === 'ArrowUp') { event.preventDefault(); at.value = Math.max(0, at.value - 1) }
    else if (event.key === 'Enter') { event.preventDefault(); shown.value[at.value] && pick(shown.value[at.value]) }
    else if (event.key === 'Escape') { event.stopPropagation(); hide() }
    else return
    nextTick(() => panel.value?.querySelector('.on')?.scrollIntoView({ block: 'nearest' }))
}
const outside = (event) => { if (!root.value?.contains(event.target) && !panel.value?.contains(event.target)) hide() }
const moved = (event) => { if (open.value && !panel.value?.contains(event.target)) position() }
onMounted(async () => {
    document.addEventListener('mousedown', outside)
    addEventListener('scroll', moved, true)
    if (props.remote && picked.value.length) (await api(`${props.remote}?ids=${picked.value.join(',')}`).catch(() => [])).forEach((o) => (known.value[o.value] = o.label))
})
onBeforeUnmount(() => { document.removeEventListener('mousedown', outside); removeEventListener('scroll', moved, true) })
</script>

<template>
    <div ref="root">
        <button :id="id" type="button" :disabled="disabled" class="input flex items-center gap-2 text-start" :class="{ bad }" aria-haspopup="listbox" :aria-expanded="open" @click="open ? hide() : show()" @keydown.down.prevent="show">
            <span v-if="multiple && picked.length" class="flex grow flex-wrap gap-1.5">
                <span v-for="value in picked" :key="value" class="badge c-primary !py-0.5">{{ label(value) }}<Icon name="x" size="13" class="cursor-pointer" @click.stop="pick({ value })" /></span>
            </span>
            <span v-else class="grow truncate" :class="empty ? 'text-faint' : latin(label(picked[0]))">{{ empty ? placeholder : label(picked[0]) }}</span>
            <span v-if="clearable && !empty && !multiple" role="button" aria-label="پاک کردن" class="text-faint hover:text-ink" @click.stop="emit('update:modelValue', null)"><Icon name="x" size="16" /></span>
            <Icon name="caret-down" size="16" class="text-faint" />
        </button>
        <Teleport to="body">
            <Transition name="pop">
                <div v-if="open" ref="panel" class="menu fixed z-[70] max-w-[calc(100vw-16px)] overflow-y-auto overscroll-contain" :style="place">
                    <div v-if="remote || options.length > 7" class="mb-1 flex items-center gap-2 border-b px-2 pb-1.5">
                        <Icon name="magnifying-glass" size="16" class="text-faint" /><input ref="field" v-model="query" class="h-8 w-full bg-transparent text-[13.5px] outline-none" placeholder="جستجو…" @keydown="key">
                    </div>
                    <button v-else ref="field" type="button" class="sr-only" @keydown="key">گزینه‌ها</button>
                    <ul role="listbox" class="max-h-64 overflow-y-auto">
                        <li v-for="(option, i) in shown" :key="option.value" role="option" :aria-selected="picked.includes(String(option.value))">
                            <div v-if="groups && groups[option.value] !== groups[shown[i - 1]?.value]" class="px-3 pt-2 pb-1 text-[11.5px] font-bold text-faint">{{ groups[option.value] }}</div>
                            <button type="button" class="menu-item" :class="{ on: i === at }" @mousemove="at = i" @click="pick(option)"><span class="grow">{{ option.label }}</span><Icon v-if="picked.includes(String(option.value))" name="check" size="16" class="text-primary" /></button>
                        </li>
                        <li v-if="!shown.length" class="px-3 py-4 text-center text-[13px] text-faint">{{ loading ? 'در حال جستجو…' : 'موردی پیدا نشد.' }}</li>
                    </ul>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>
