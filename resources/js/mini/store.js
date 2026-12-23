import { computed, reactive } from 'vue'
import { config, enter, get } from './api'
import { tg } from './tg'

export const state = reactive({
    phase: 'loading', // loading | ready | gate
    gate: null,
    config: { brand: window.MINI.brand, color: window.MINI.color, wallet: { min: 10000, max: 50000000, transfer: false, gift_sale: false } },
    user: null,
    services: null,
    shop: null,
    shopView: null, // دسته‌ای که کاربر آخرین بار باز کرده بود
    notices: [],
    rewards: [],
    stack: [{ name: 'home', props: {}, key: 0 }],
    forward: true,
    toasts: [],
    question: null,
})

export const TABS = [
    { name: 'home', label: 'سرویس‌ها', icon: 'house' },
    { name: 'shop', label: 'خرید', icon: 'storefront' },
    { name: 'wallet', label: 'کیف پول', icon: 'wallet' },
    { name: 'support', label: 'پشتیبانی', icon: 'chats-circle' },
    { name: 'account', label: 'حساب', icon: 'user-circle' },
]
export const current = computed(() => state.stack.at(-1))
export const tab = computed(() => state.stack[0].name)

let key = 0
export function go(name, props = {}) {
    tg.tap()
    state.forward = true
    state.stack.push({ name, props, key: ++key })
    scrollTo(0, 0)
}
/** صفحه جاری را عوض می‌کند تا دکمه بازگشت دوباره به فرم خرید یا پرداخت تمام‌شده نرسد */
export function replace(name, props = {}) {
    state.forward = true
    state.stack.splice(-1, 1, { name, props, key: ++key })
    scrollTo(0, 0)
}
export function openTab(name) {
    if (state.stack.length === 1 && tab.value === name) return scrollTo({ top: 0, behavior: 'smooth' })
    tg.tap()
    state.forward = true
    state.stack.splice(0, state.stack.length, { name, props: {}, key: ++key })
    scrollTo(0, 0)
}
/** پنجره پایین صفحه زودتر از خود صفحه با دکمه بازگشت بسته می‌شود */
export const sheets = reactive([])
export function back() {
    if (state.question) return answer(false)
    if (sheets.length) return sheets.at(-1)()
    if (state.stack.length > 1) {
        state.forward = false
        state.stack.pop()
        scrollTo(0, 0)
    }
}

let id = 0
export function toast(text, type = 'success') {
    if (!text) return
    tg.buzz(type === 'error' ? 'error' : 'success')
    const item = { id: ++id, text, type }
    state.toasts.splice(0, state.toasts.length, item)
    setTimeout(() => { const at = state.toasts.findIndex((t) => t.id === item.id); at >= 0 && state.toasts.splice(at, 1) }, type === 'error' ? 6000 : 3000)
}
export const ask = (options) => new Promise((resolve) => { state.question = { title: 'مطمئن هستید؟', text: '', yes: 'بله', no: 'انصراف', danger: false, ...options, resolve } })
export function answer(value) { state.question?.resolve(value); state.question = null }

export async function copy(text, note = 'کپی شد') {
    try {
        await navigator.clipboard.writeText(text)
    } catch {
        // وب‌ویوی بعضی گوشی‌ها اجازه Clipboard API نمی‌دهد
        const area = Object.assign(document.createElement('textarea'), { value: text, readOnly: true })
        area.style.cssText = 'position:fixed;opacity:0'
        document.body.append(area)
        area.select()
        document.execCommand('copy')
        area.remove()
    }
    toast(note)
}

/** اجرای یک کار با قفل دکمه و نمایش خطای فارسی */
export async function run(busy, action) {
    if (busy.value) return
    busy.value = true
    try {
        return await action()
    } catch (error) {
        toast(error.message, 'error')
    } finally {
        busy.value = false
    }
}

export const refreshServices = async () => { state.services = (await get('/services')).services }
export const refreshUser = async () => { state.user = (await get('/me')).user }

export async function boot(recheck = false) {
    state.phase = 'loading'
    state.gate = null
    config().then((c) => { state.config = c }).catch(() => {})
    try {
        if (!tg.inside) throw Object.assign(new Error('این صفحه از داخل تلگرام باز می‌شود. ربات را باز کنید و دکمه مینی‌اپ را بزنید.'), { code: 'outside' })
        await enter(recheck)
        await Promise.all([refreshUser(), refreshServices()])
        state.phase = 'ready'
        get('/notices').then((r) => { state.notices = r.notices }).catch(() => {})
        get('/rewards').then((r) => { state.rewards = r.rewards }).catch(() => {})
    } catch (error) {
        state.gate = { code: error.code, message: error.message, channels: error.data?.channels ?? [], url: error.data?.url ?? null }
        state.phase = 'gate'
    }
}
