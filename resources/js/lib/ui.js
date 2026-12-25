import { reactive, ref } from 'vue'

export const toasts = reactive([])
let id = 0
export function toast(text, type = 'success') {
    if (!text) return
    const item = { id: ++id, text, type }
    toasts.push(item)
    setTimeout(() => dismiss(item.id), type === 'error' ? 9000 : 4500)
}
export const dismiss = (key) => { const at = toasts.findIndex((t) => t.id === key); at >= 0 && toasts.splice(at, 1) }

/** تأیید کار حساس؛ نتیجه یک Promise است: if (await ask({...})) */
export const question = ref(null)
export const ask = (options) => new Promise((resolve) => { question.value = { title: 'مطمئن هستید؟', text: '', yes: 'بله', no: 'انصراف', danger: false, ...options, resolve } })
export function answer(value) { question.value?.resolve(value); question.value = null }

export const palette = ref(false)
export const theme = ref(localStorage.getItem('theme') || 'auto')
export function setTheme(value) {
    theme.value = value
    localStorage.setItem('theme', value)
    document.documentElement.classList.toggle('dark', value === 'dark' || (value === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches))
}
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => theme.value === 'auto' && setTheme('auto'))

export async function copy(text) {
    try {
        if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(text)
        else {
            const area = Object.assign(document.createElement('textarea'), { value: text })
            document.body.append(area)
            area.select()
            document.execCommand('copy')
            area.remove()
        }
        toast('کپی شد.')
    } catch {
        toast('کپی نشد؛ متن را دستی انتخاب کنید.', 'error')
    }
}
