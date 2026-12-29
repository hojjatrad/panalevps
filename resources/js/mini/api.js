import { tg } from './tg'

// آدرس API مینی‌اپ از صفحه‌ی شل می‌آید؛ پیش‌فرض همان مسیر عمومی Client API است
const BASE = window.MINI?.api ?? '/api/client/v1'
let token = null
let entering = null

export class ApiError extends Error {
    constructor(message, code, status, data = {}) {
        super(message)
        Object.assign(this, { code, status, data })
    }
}

async function send(path, { method = 'GET', body, auth = true } = {}) {
    const headers = { Accept: 'application/json' }
    if (auth && token) headers.Authorization = `Bearer ${token}`
    let payload = body
    if (body && !(body instanceof FormData)) {
        headers['Content-Type'] = 'application/json'
        payload = JSON.stringify(body)
    }
    let response
    try {
        response = await fetch(BASE + path, { method, headers, body: payload, credentials: 'omit' })
    } catch {
        throw new ApiError('ارتباط با سرور قطع است. اینترنت خود را بررسی کنید.', 'offline', 0)
    }
    const data = await response.json().catch(() => ({}))
    if (!response.ok) {
        const first = data.errors ? Object.values(data.errors)[0]?.[0] : null
        throw new ApiError(first || data.message || `خطای سرور (${response.status})`, data.error ?? 'error', response.status, data)
    }
    return data
}

/** ورود با امضای تلگرام؛ چند درخواست همزمان فقط یک بار وارد می‌شوند */
export function enter(recheck = false) {
    entering ??= send('/auth/telegram', { method: 'POST', auth: false, body: { bot: window.MINI.bot, init_data: tg.data, recheck } })
        .then((r) => { token = r.access_token })
        .finally(() => { entering = null })
    return entering
}

export async function call(path, options = {}) {
    try {
        return await send(path, options)
    } catch (error) {
        // توکن مینی‌اپ دو ساعت اعتبار دارد؛ اگر برنامه باز مانده باشد بی‌صدا دوباره وارد می‌شود
        if (error.status !== 401 || error.code === 'bad_init_data') throw error
        await enter()
        return send(path, options)
    }
}

export const get = (path) => call(path)
export const post = (path, body) => call(path, { method: 'POST', body })
export const put = (path, body) => call(path, { method: 'PUT', body })
export const del = (path) => call(path, { method: 'DELETE' })
export const config = () => send(`/config?bot=${window.MINI.bot}`, { auth: false })
