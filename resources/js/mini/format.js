import { fa, jalali } from '../lib/format'

export * from '../lib/format'

export function bytes(value) {
    if (value === null || value === undefined) return ''
    const units = ['بایت', 'کیلوبایت', 'مگابایت', 'گیگابایت', 'ترابایت']
    let n = Math.max(0, value)
    let i = 0
    while (n >= 1024 && i < 4) { n /= 1024; i++ }
    const text = n >= 100 || i === 0 ? Math.round(n) : Math.round(n * 10) / 10
    return `${fa(String(text).replace('.', '٫'))} ${units[i]}`
}
export const flag = (code) => (/^[a-z]{2}$/i.test(code ?? '') ? String.fromCodePoint(...[...code.toUpperCase()].map((c) => 127397 + c.charCodeAt(0))) : '')
export const volume = (value) => (value > 0 ? bytes(value) : 'حجم نامحدود')
export const days = (value) => (value > 0 ? `${fa(value)} روزه` : 'بدون محدودیت زمان')
export const place = (location) => (location ? `${flag(location.country)} ${location.name}`.trim() : '')

export function ago(iso) {
    if (!iso) return ''
    const minutes = Math.round((Date.now() - new Date(iso)) / 60000)
    if (minutes < 1) return 'همین حالا'
    if (minutes < 60) return `${fa(minutes)} دقیقه پیش`
    if (minutes < 1440) return `${fa(Math.round(minutes / 60))} ساعت پیش`
    if (minutes < 10080) return `${fa(Math.round(minutes / 1440))} روز پیش`
    return jalali(iso, false)
}
/** زمان باقی‌مانده تا یک لحظه: ۰۹:۴۱ یا ۱:۰۲:۱۰ */
export function left(iso, now) {
    const s = Math.max(0, Math.floor((new Date(iso) - now) / 1000))
    const pad = (n) => String(n).padStart(2, '0')
    const [h, m] = [Math.floor(s / 3600), Math.floor((s % 3600) / 60)]
    return fa(h > 0 ? `${h}:${pad(m)}:${pad(s % 60)}` : `${pad(m)}:${pad(s % 60)}`)
}

export const STATUS = { active: 'green', on_hold: 'sky', pending: 'amber', limited: 'orange', expired: 'red', disabled: 'gray', deleted: 'gray' }
export const ORDER = { pending: 'amber', paid: 'sky', processing: 'sky', completed: 'green', failed: 'red', cancelled: 'gray', expired: 'gray', refunded: 'violet' }
