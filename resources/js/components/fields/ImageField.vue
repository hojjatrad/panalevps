<script setup>
import { usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { api } from '../../lib/api'
import { toast } from '../../lib/ui'
import Icon from '../Icon.vue'
import Modal from '../Modal.vue'

const props = defineProps({ modelValue: { type: String, default: null }, id: { type: String, default: '' }, disabled: Boolean, bad: Boolean, square: Boolean })
const emit = defineEmits(['update:modelValue'])
const base = usePage().props.app.base
const input = ref(null)
const busy = ref(false)
const over = ref(false)
const url = computed(() => (props.modelValue?.startsWith('uploads/') ? `/media/${props.modelValue.slice(8)}` : props.modelValue?.startsWith('https://') ? props.modelValue : null))
const isImage = computed(() => /\.(jpe?g|png|webp|gif)$/i.test(url.value ?? ''))

// برش تصویر: مربع قابل جابه‌جایی و بزرگ‌نمایی، بدون کتابخانه جدا
const crop = ref(null)
const canvas = ref(null)
const box = ref({ x: 0, y: 0, zoom: 1 })
let picture = null
let drag = null

function choose(file) {
    if (!file) return
    if (props.square && /^image\/(jpeg|png|webp)$/.test(file.type)) {
        picture = new Image()
        picture.onload = () => { box.value = { x: 0, y: 0, zoom: 1 }; crop.value = file; requestAnimationFrame(draw) }
        picture.src = URL.createObjectURL(file)
    } else upload(file)
}
function draw() {
    const ctx = canvas.value?.getContext('2d')
    if (!ctx) return
    const side = 512
    const scale = Math.max(side / picture.width, side / picture.height) * box.value.zoom
    const [w, h] = [picture.width * scale, picture.height * scale]
    box.value.x = Math.min((w - side) / 2, Math.max((side - w) / 2, box.value.x))
    box.value.y = Math.min((h - side) / 2, Math.max((side - h) / 2, box.value.y))
    ctx.clearRect(0, 0, side, side)
    ctx.drawImage(picture, (side - w) / 2 + box.value.x, (side - h) / 2 + box.value.y, w, h)
}
const down = (e) => { drag = [e.clientX, e.clientY, box.value.x, box.value.y]; e.target.setPointerCapture(e.pointerId) }
const moveTo = (e) => { if (drag) { const k = 512 / canvas.value.clientWidth; box.value.x = drag[2] + (e.clientX - drag[0]) * k; box.value.y = drag[3] + (e.clientY - drag[1]) * k; draw() } }
const save = () => canvas.value.toBlob((blob) => { crop.value = null; upload(new File([blob], 'image.png', { type: 'image/png' })) }, 'image/png')

async function upload(file) {
    busy.value = true
    const body = new FormData()
    body.append('file', file)
    try {
        emit('update:modelValue', (await api(`${base}/upload`, { method: 'POST', body })).path)
    } catch (error) { toast(error.message, 'error') } finally { busy.value = false; input.value && (input.value.value = '') }
}
</script>

<template>
    <div class="flex items-center gap-3 rounded-xl border border-dashed p-3 transition-colors" :class="[over ? 'border-primary bg-primary-soft' : '', bad ? '!border-rose-500' : '']" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="over = false; choose($event.dataTransfer.files[0])">
        <span class="grid size-16 shrink-0 place-items-center overflow-hidden rounded-xl bg-raised text-faint">
            <span v-if="busy" class="skeleton size-full" /><img v-else-if="isImage" :src="url" alt="" class="size-full object-cover"><Icon v-else :name="modelValue ? 'file' : 'image'" size="28" />
        </span>
        <div class="min-w-0 grow">
            <button :id="id" type="button" class="btn btn-plain btn-sm" :disabled="disabled || busy" @click="input.click()"><Icon name="upload-simple" size="16" />{{ busy ? 'در حال آپلود…' : modelValue ? 'تغییر فایل' : 'انتخاب فایل' }}</button>
            <button v-if="modelValue" type="button" class="btn btn-ghost btn-sm" :disabled="disabled" @click="emit('update:modelValue', null)">حذف</button>
            <p class="mt-1 truncate text-[12px] text-faint">{{ modelValue && !url ? 'فایل ذخیره‌شده در تلگرام' : 'فایل را اینجا رها کنید یا انتخاب کنید' }}</p>
        </div>
        <input ref="input" type="file" class="hidden" accept="image/*,video/mp4,application/pdf,.zip,.apk" @change="choose($event.target.files[0])">
        <Modal :open="!!crop" title="برش تصویر" icon="crop" @close="crop = null">
            <canvas ref="canvas" width="512" height="512" class="mx-auto aspect-square w-full max-w-72 cursor-grab touch-none rounded-2xl bg-raised active:cursor-grabbing" @pointerdown="down" @pointermove="moveTo" @pointerup="drag = null" />
            <label class="mt-4 flex items-center gap-3 text-[13px] text-soft">بزرگ‌نمایی<input v-model.number="box.zoom" type="range" min="1" max="4" step="0.05" class="grow accent-(--primary)" @input="draw"></label>
            <template #footer><button type="button" class="btn btn-plain" @click="crop = null">انصراف</button><button type="button" class="btn btn-primary" @click="save">برش و آپلود</button></template>
        </Modal>
    </div>
</template>
