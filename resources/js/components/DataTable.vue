<script setup>
import { Link } from '@inertiajs/vue3'
import Sortable from 'sortablejs'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useResource } from '../lib/resource'
import Cell from './Cell.vue'
import IconAction from './IconAction.vue'
import { toneOf } from '../lib/tones'
import Icon from './Icon.vue'
import Toggle from './Toggle.vue'

const props = defineProps({ schema: { type: Object, required: true }, rows: { type: Array, required: true }, selected: { type: Array, default: null }, sort: { type: String, default: '' }, dir: { type: String, default: '' }, trashed: Boolean, arranging: Boolean })
const emit = defineEmits(['update:selected', 'sort', 'order'])
const r = useResource(props.schema)
const main = computed(() => props.schema.columns[0])
const rest = computed(() => props.schema.columns.slice(1))
const actionsOf = (row) => props.schema.actions.filter((a) => row.actions.includes(a.key))
// همه‌ی عملیات یک ردیف به‌صورت آیکن رنگی: ویرایش، عملیات‌های مخصوص، کپی، تاریخچه و حذف
const rowIcons = (row) => [
    ...(props.schema.can.edit ? [{ key: 'edit', label: 'ویرایش', icon: 'pencil-simple', tone: 'sky', run: () => r.edit(row) }] : []),
    ...actionsOf(row).map((a) => ({ key: a.key, label: a.label, icon: a.icon, tone: toneOf(a.key, a.style), run: () => r.run(a, row) })),
    ...(props.schema.can.duplicate ? [{ key: 'duplicate', label: 'کپی', icon: 'copy', tone: 'violet', run: () => r.duplicate(row) }] : []),
    ...(props.schema.can.history ? [{ key: 'history', label: 'تاریخچه', icon: 'clock-counter-clockwise', tone: 'slate', run: () => r.history(row) }] : []),
    ...(props.schema.can.delete ? [{ key: 'delete', label: 'حذف', icon: 'trash', tone: 'rose', run: () => r.trash(row) }] : []),
]
const allOn = computed(() => props.rows.length > 0 && props.rows.every((row) => props.selected?.includes(row.id)))
const pick = (id) => emit('update:selected', props.selected.includes(id) ? props.selected.filter((x) => x !== id) : [...props.selected, id])
const target = (row) => row.url ?? (props.schema.can.edit ? `${r.base}/${row.id}/edit` : null)

const body = ref(null)
const cards = ref(null)
let sorters = []
watch(() => props.arranging, async (on) => {
    sorters.forEach((s) => s.destroy())
    sorters = []
    if (!on) return
    await nextTick()
    sorters = [body.value, cards.value].filter(Boolean).map((el) => Sortable.create(el, { handle: '.drag', animation: 150, ghostClass: 'opacity-40', dataIdAttr: 'data-id', onEnd: () => emit('order', [...el.children].map((c) => Number(c.dataset.id))) }))
})
onMounted(() => {})
onBeforeUnmount(() => sorters.forEach((s) => s.destroy()))
</script>

<template>
    <!-- دسکتاپ -->
    <div class="hidden overflow-x-auto md:block">
        <table class="w-full text-start">
            <thead>
                <tr class="border-b text-[12.5px] text-soft">
                    <th v-if="arranging" class="w-10" />
                    <th v-if="selected && !arranging" class="w-11 ps-4"><input type="checkbox" class="size-4 align-middle accent-(--primary)" aria-label="انتخاب همه" :checked="allOn" @change="emit('update:selected', allOn ? [] : rows.map((x) => x.id))"></th>
                    <th v-for="c in schema.columns" :key="c.name" class="px-3 py-3 text-start font-semibold whitespace-nowrap" :class="c.secondary ? 'hidden xl:table-cell' : ''" :aria-sort="sort === c.name ? (dir === 'asc' ? 'ascending' : 'descending') : undefined">
                        <button v-if="c.sortable" type="button" class="inline-flex items-center gap-1 hover:text-ink" @click="emit('sort', c.name)">{{ c.label }}<Icon :name="sort === c.name ? (dir === 'asc' ? 'sort-ascending' : 'sort-descending') : 'arrows-down-up'" size="14" :class="sort === c.name ? 'text-primary' : 'opacity-40'" /></button><template v-else>{{ c.label }}</template>
                    </th>
                    <th class="w-32" />
                </tr>
            </thead>
            <tbody ref="body">
                <tr v-for="row in rows" :key="row.id" :data-id="row.id" class="border-b transition-colors last:border-0 hover:bg-raised/60" :class="selected?.includes(row.id) ? 'bg-primary-soft' : ''">
                    <td v-if="arranging" class="drag cursor-grab ps-3 text-faint"><Icon name="dots-six-vertical" /></td>
                    <td v-if="selected && !arranging" class="ps-4"><input type="checkbox" class="size-4 align-middle accent-(--primary)" :aria-label="`انتخاب ${row.title}`" :checked="selected.includes(row.id)" @change="pick(row.id)"></td>
                    <td v-for="(c, i) in schema.columns" :key="c.name" class="px-3 py-2.5" :class="[c.secondary ? 'hidden xl:table-cell' : '', schema.can.toggle && !row.active ? 'opacity-55' : '']">
                        <Link v-if="i === 0 && target(row) && !trashed" :href="target(row)" class="font-semibold hover:text-primary"><Cell :cell="row.cells[c.name]" /></Link><Cell v-else :cell="row.cells[c.name]" :type="c.type" :class="i === 0 ? 'font-semibold' : ''" />
                        <span v-if="i === 0 && row.scheduled" class="badge c-amber ms-2 !text-[11px]" title="به‌خاطر زمان‌بندی الان دیده نمی‌شود">زمان‌بندی</span>
                    </td>
                    <td class="px-3 py-2">
                        <div class="flex items-center justify-end gap-1">
                            <template v-if="trashed"><button type="button" class="btn btn-ghost btn-sm" @click="r.restore(row)"><Icon name="arrow-counter-clockwise" size="16" />بازگردانی</button><button v-if="schema.can.destroy" type="button" class="btn btn-ghost btn-icon hover:!text-rose-600" aria-label="حذف همیشگی" @click="r.destroy(row)"><Icon name="trash" size="18" /></button></template>
                            <template v-else>
                                <Toggle v-if="schema.can.toggle" :model-value="row.active" :label="`${row.active ? 'خاموش' : 'روشن'} کردن ${row.title}`" class="me-1.5" @update:model-value="r.toggle(row, $event)" />
                                
                                <div class="flex items-center justify-end gap-1.5"><IconAction v-for="ic in rowIcons(row)" :key="ic.key" :label="ic.label" :icon="ic.icon" :tone="ic.tone" @click="ic.run()" /></div>
                            </template>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- موبایل: هر ردیف یک کارت -->
    <div ref="cards" class="divide-y md:hidden">
        <div v-for="row in rows" :key="row.id" :data-id="row.id" class="p-4" :class="selected?.includes(row.id) ? 'bg-primary-soft' : ''">
            <div class="flex items-center gap-3">
                <span v-if="arranging" class="drag text-faint"><Icon name="dots-six-vertical" /></span>
                <input v-else-if="selected" type="checkbox" class="size-4 accent-(--primary)" :aria-label="`انتخاب ${row.title}`" :checked="selected.includes(row.id)" @change="pick(row.id)">
                <component :is="target(row) && !trashed ? Link : 'span'" :href="target(row)" class="min-w-0 grow truncate font-bold"><Cell :cell="row.cells[main.name]" /></component>
                <button v-if="trashed" type="button" class="btn btn-ghost btn-sm" @click="r.restore(row)">بازگردانی</button>
                <template v-else><Toggle v-if="schema.can.toggle" :model-value="row.active" :label="row.title" @update:model-value="r.toggle(row, $event)" />
                    </template>
            </div>
            <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1.5 text-[13px]" :class="schema.can.toggle && !row.active ? 'opacity-60' : ''"><div v-for="c in rest.filter((x) => !x.secondary)" :key="c.name" class="flex min-w-0 items-center gap-1.5"><dt class="shrink-0 text-faint">{{ c.label }}:</dt><dd class="min-w-0 truncate"><Cell :cell="row.cells[c.name]" :type="c.type" /></dd></div></dl>
            <div v-if="!trashed" class="mt-2.5 flex flex-wrap items-center gap-1.5"><IconAction v-for="ic in rowIcons(row)" :key="ic.key" :label="ic.label" :icon="ic.icon" :tone="ic.tone" @click="ic.run()" /></div>
        </div>
    </div>
</template>
