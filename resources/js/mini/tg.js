// کتابخانه رسمی تلگرام همراه برنامه بسته‌بندی می‌شود؛ telegram.org در ایران فیلتر است و مشتری تازه هنوز VPN ندارد
import sdk from '@twa-dev/sdk'

const app = sdk?.default ?? sdk ?? window.Telegram.WebApp
const has = (version) => app.isVersionAtLeast(version)

export const tg = {
    app,
    data: app.initData,
    inside: app.initData !== '',
    /** نسخه‌های خیلی قدیمی تلگرام دکمه بازگشت ندارند؛ آن‌وقت دکمه داخل صفحه نشان داده می‌شود */
    nativeBack: app.initData !== '' && has('6.1'),
    start() {
        app.ready()
        app.expand()
        has('7.7') && app.disableVerticalSwipes()
        const paint = () => {
            document.documentElement.classList.toggle('dark', app.colorScheme === 'dark')
            has('6.1') && app.setHeaderColor('secondary_bg_color')
            has('6.1') && app.setBackgroundColor('secondary_bg_color')
            has('7.10') && app.setBottomBarColor?.('bottom_bar_bg_color')
        }
        paint()
        app.onEvent('themeChanged', paint)
    },
    back(visible, handler) {
        if (!tg.nativeBack) return
        app.BackButton.offClick(tg._back)
        tg._back = handler
        app.BackButton.onClick(handler)
        visible ? app.BackButton.show() : app.BackButton.hide()
    },
    _back: () => {},
    tap: () => has('6.1') && app.HapticFeedback.impactOccurred('light'),
    buzz: (type) => has('6.1') && app.HapticFeedback.notificationOccurred(type),
    open(url) {
        if (!url) return
        if (/^https:\/\/t\.me\//.test(url) && tg.inside) app.openTelegramLink(url)
        else if (/^https?:/.test(url) && tg.inside) app.openLink(url)
        else window.open(url, '_blank', 'noopener')
    },
    share: (url, text) => tg.open(`https://t.me/share/url?url=${encodeURIComponent(url)}&text=${encodeURIComponent(text)}`),
    invoice: (url, done) => (has('6.1') && tg.inside ? app.openInvoice(url, done) : tg.open(url)),
    close: () => app.close(),
}
