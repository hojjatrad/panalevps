// فایل‌های آماده Swagger UI کنار بقیه فایل‌های ساخته‌شده قرار می‌گیرند تا صفحه مستندات به اینترنت نیاز نداشته باشد.
import { copyFileSync, mkdirSync } from 'node:fs'
import { join } from 'node:path'

const root = new URL('..', import.meta.url).pathname
const target = join(root, 'public/assets/swagger')
mkdirSync(target, { recursive: true })
for (const file of ['swagger-ui.css', 'swagger-ui-bundle.js', 'LICENSE']) copyFileSync(join(root, 'node_modules/swagger-ui-dist', file), join(target, file))
console.log('swagger-ui copied')
