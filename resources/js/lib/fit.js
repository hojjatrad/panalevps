// جای یک منوی شناور را طوری حساب می‌کند که داخل صفحه‌ی قابل‌دیدِ گوشی بماند:
// کنار افقی در محدوده‌ی صفحه می‌ماند، سمت باز شدن (بالا یا پایین) همان‌جایی انتخاب می‌شود که فضای بیشتری دارد،
// و بلندی منو به فضای همان سمت محدود می‌شود تا بالا یا پایین صفحه بریده نشود.
export function fitMenu(trigger, menu, { align = 'end', width = menu.width, gap = 6, edge = 8 } = {}) {
    const vw = document.documentElement.clientWidth || innerWidth
    const vh = innerHeight
    const spaceBelow = vh - trigger.bottom - gap - edge
    const spaceAbove = trigger.top - gap - edge
    const below = spaceBelow >= menu.height || spaceBelow >= spaceAbove
    const room = Math.max(120, below ? spaceBelow : spaceAbove)
    const left = align === 'end' ? trigger.left : trigger.right - width
    const style = {
        left: `${Math.max(edge, Math.min(vw - width - edge, left))}px`,
        maxHeight: `${room}px`,
    }
    if (below) style.top = `${trigger.bottom + gap}px`
    else style.bottom = `${vh - trigger.top + gap}px`
    return style
}
