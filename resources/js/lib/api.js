/** درخواست JSON به پنل با توکن CSRF. خطاها پیام فارسی قابل نمایش دارند. */
export async function api(url, { method = 'GET', body, signal } = {}) {
    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    if (method !== 'GET') headers['X-XSRF-TOKEN'] = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '')
    let payload = body
    if (body && !(body instanceof FormData)) {
        headers['Content-Type'] = 'application/json'
        payload = JSON.stringify(body)
    }
    let response
    try {
        response = await fetch(url, { method, headers, body: payload, signal, credentials: 'same-origin' })
    } catch (error) {
        if (error.name === 'AbortError') throw error
        throw new Error('ارتباط با سرور قطع است. اینترنت را بررسی کنید.')
    }
    const data = await response.json().catch(() => ({}))
    if (!response.ok) {
        const first = data.errors ? Object.values(data.errors)[0]?.[0] : null
        throw Object.assign(new Error(first || data.message || `خطای سرور (${response.status})`), { status: response.status, errors: data.errors ?? {} })
    }
    return data
}
