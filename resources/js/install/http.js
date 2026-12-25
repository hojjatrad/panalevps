const token = window.INSTALL?.token ?? ''

/** همه درخواست‌های نصب؛ خطاها همیشه متن فارسی قابل نمایش دارند. */
export async function call(path, options = {}) {
    let response
    try {
        response = await fetch(`/install/${path}`, { credentials: 'same-origin', ...options, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Install-Token': token } })
    } catch {
        throw new Error('ارتباط با سرور قطع شد. دوباره امتحان کنید.')
    }
    const data = await response.json().catch(() => null)
    if (!response.ok || data === null) throw new Error(data?.message ?? `سرور پاسخ درستی نداد (کد ${response.status}). اگر تکرار شد، فایل storage/logs را بررسی کنید.`)
    return data
}
export const post = (path, body) => call(path, { method: 'POST', body: JSON.stringify(body) })
