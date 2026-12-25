const FA = '۰۱۲۳۴۵۶۷۸۹'
const AR = '٠١٢٣٤٥٦٧٨٩'

export const fa = (value) => String(value ?? '').replace(/\d/g, (d) => FA[d])
export const en = (value) => String(value ?? '').replace(/[۰-۹]/g, (d) => FA.indexOf(d)).replace(/[٠-٩]/g, (d) => AR.indexOf(d))
export const group = (value) => String(value ?? '').replace(/\B(?=(\d{3})+(?!\d))/g, '٬')
// علامت منفی در متن راست‌به‌چپ بدون این جداکننده‌ها به سمت اشتباه عدد می‌پرد
export const num = (value) => (value < 0 ? `\u2066−${fa(group(Math.abs(Math.round(value))))}\u2069` : fa(group(Math.round(value || 0))))
/** نام فنی مثل 3x-ui یا v2rayNG؛ رقم چسبیده به حرف لاتین، لاتین نمایش داده می‌شود */
export const latin = (text) => (/[A-Za-z]-?\d|\d[A-Za-z]/.test(String(text ?? '')) ? 'latin' : '')
export const money = (value) => `${num(value)} تومان`

/** عدد کوتاه برای نمودار و کارت: ۱٫۲ میلیون */
export function short(value) {
    const abs = Math.abs(value || 0)
    const [unit, label] = abs >= 1e9 ? [1e9, ' میلیارد'] : abs >= 1e6 ? [1e6, ' میلیون'] : abs >= 1e3 ? [1e3, ' هزار'] : [1, '']
    const n = Math.round((value / unit) * 10) / 10
    return fa(String(n).replace('.', '٫')).replace('-', '−') + label
}

const div = (a, b) => ~~(a / b)

export function toJalali(gy, gm, gd) {
    const days = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334]
    const gy2 = gm > 2 ? gy + 1 : gy
    let d = 355666 + 365 * gy + div(gy2 + 3, 4) - div(gy2 + 99, 100) + div(gy2 + 399, 400) + gd + days[gm - 1]
    let jy = -1595 + 33 * div(d, 12053)
    d %= 12053
    jy += 4 * div(d, 1461)
    d %= 1461
    if (d > 365) {
        jy += div(d - 1, 365)
        d = (d - 1) % 365
    }
    return d < 186 ? [jy, 1 + div(d, 31), 1 + (d % 31)] : [jy, 7 + div(d - 186, 30), 1 + ((d - 186) % 30)]
}

export function toGregorian(jy, jm, jd) {
    jy += 1595
    let d = -355668 + 365 * jy + div(jy, 33) * 8 + div((jy % 33) + 3, 4) + jd + (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186)
    let gy = 400 * div(d, 146097)
    d %= 146097
    if (d > 36524) {
        gy += 100 * div(--d, 36524)
        d %= 36524
        if (d >= 365) d++
    }
    gy += 4 * div(d, 1461)
    d %= 1461
    if (d > 365) {
        gy += div(d - 1, 365)
        d = (d - 1) % 365
    }
    let gd = d + 1
    const months = [31, (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0 ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31]
    let gm = 0
    while (gm < 12 && gd > months[gm]) gd -= months[gm++]
    return [gy, gm + 1, gd]
}

export const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند']
export const isLeap = (jy) => { const [a, b, c] = toGregorian(jy, 12, 30); const back = toJalali(a, b, c); return back[1] === 12 && back[2] === 30 }
export const monthDays = (jy, jm) => (jm <= 6 ? 31 : jm <= 11 ? 30 : isLeap(jy) ? 30 : 29)

const ZONE = 'Asia/Tehran'
/** اجزای زمان به وقت ایران، مستقل از ساعت مرورگر مدیر */
export function parts(date) {
    const p = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: ZONE, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', hourCycle: 'h23' }).formatToParts(date).map((x) => [x.type, Number(x.value)]))
    const [jy, jm, jd] = toJalali(p.year, p.month, p.day)
    return { jy, jm, jd, h: p.hour, i: p.minute }
}
export function fromParts({ jy, jm, jd, h = 0, i = 0 }) {
    const [gy, gm, gd] = toGregorian(jy, jm, jd)
    const guess = Date.UTC(gy, gm - 1, gd, h, i)
    const local = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: ZONE, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', hourCycle: 'h23' }).formatToParts(new Date(guess)).map((x) => [x.type, Number(x.value)]))
    return new Date(guess - (Date.UTC(local.year, local.month - 1, local.day, local.hour, local.minute) - guess))
}
export function jalali(iso, time = true) {
    if (!iso) return ''
    const { jy, jm, jd, h, i } = parts(new Date(iso))
    const pad = (n) => String(n).padStart(2, '0')
    return fa(`${jy}/${pad(jm)}/${pad(jd)}${time ? ` ${pad(h)}:${pad(i)}` : ''}`)
}
