// آیکون‌هایی که در کد استفاده شده‌اند از مجموعه Phosphor (سبک Duotone) جدا و در یک فایل کوچک جمع می‌شوند.
import { readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const root = new URL('..', import.meta.url).pathname
const source = join(root, 'node_modules/@phosphor-icons/core/assets/duotone')
const known = new Set(readdirSync(source).map((file) => file.replace('-duotone.svg', '')))
const walk = (dir, used, skip = '') => {
    for (const entry of readdirSync(join(root, dir), { withFileTypes: true })) {
        const path = join(dir, entry.name)
        if (entry.isDirectory()) {
            path !== skip && walk(path, used, skip)
        } else if (/\.(php|vue|js|json|blade\.php)$/.test(entry.name) && entry.name !== 'icons.json') {
            for (const [, name] of readFileSync(join(root, path), 'utf8').matchAll(/['"`]([a-z][a-z0-9-]*)['"`]/g)) {
                known.has(name) && used.add(name)
            }
        }
    }
}
// نشانه‌های ریز (ضربدر، تیک، فلش) در سبک Duotone یک مربع خاکستری پشتشان دارند؛ برای آن‌ها سبک Bold همان مجموعه خواناتر است
const glyphs = /^(x|check|plus|minus|list|swap|code|link|link-break|caret-.+|dots-.+|arrow-.+|arrows-.+|sort-.+|download-simple|upload-simple|sign-out|trend-.+|text-.+|percent)$/
const read = (name) => (glyphs.test(name) ? readFileSync(join(source, `../bold/${name}-bold.svg`), 'utf8') : readFileSync(join(source, `${name}-duotone.svg`), 'utf8'))
const pack = (dirs, target, skip) => {
    const used = new Set()
    dirs.forEach((dir) => walk(dir, used, skip))
    const json = JSON.stringify(Object.fromEntries([...used].sort().map((name) => [name, read(name).replace(/^<svg[^>]*>|<\/svg>\s*$/g, '')])))
    writeFileSync(join(root, target), json)
    console.log(`${target}: ${used.size} icons, ${Math.round(json.length / 1024)} KB`)
}
pack(['app', 'modules', 'resources/js'], 'resources/js/icons.json', 'resources/js/mini')
// مینی‌اپ روی اینترنت موبایل باز می‌شود؛ فقط آیکون‌های خودش را می‌گیرد
pack(['resources/js/mini'], 'resources/js/mini/icons.json')
