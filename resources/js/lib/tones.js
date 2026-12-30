// رنگ هر عملیات: کلیدهای شناخته‌شده رنگ ثابت دارند، بقیه با یک رنگ ثابت از روی نامشان انتخاب می‌شوند.
const FIXED = {
    edit: 'sky',
    duplicate: 'violet',
    copy: 'violet',
    history: 'slate',
    delete: 'rose',
    trash: 'rose',
    balance: 'emerald',
    message: 'indigo',
    resend: 'indigo',
    grant: 'amber',
    reseller: 'teal',
    to_reseller: 'teal',
    reset_test: 'orange',
    migrate: 'orange',
    add_volume: 'cyan',
    add_days: 'green',
    reserve: 'purple',
    sync: 'blue',
    reset: 'yellow',
    revoke: 'pink',
}
const PALETTE = ['sky', 'violet', 'emerald', 'amber', 'teal', 'indigo', 'orange', 'cyan', 'green', 'purple', 'pink', 'blue', 'yellow']

export function toneOf(key, style = '') {
    if (style === 'danger') return 'rose'
    if (FIXED[key]) return FIXED[key]
    let hash = 0
    for (const ch of String(key)) hash = (hash * 31 + ch.charCodeAt(0)) >>> 0
    return PALETTE[hash % PALETTE.length]
}
