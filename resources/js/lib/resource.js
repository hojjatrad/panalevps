import { router, usePage } from '@inertiajs/vue3'
import { reactive } from 'vue'
import { ask } from './ui'

/** پنجره‌های مشترک عملیات که در چیدمان اصلی رسم می‌شوند. */
export const dialogs = reactive({ action: null, history: null, importing: null })

/** عملیات مشترک روی رکوردهای هر بخش. */
export function useResource(schema) {
    const base = `${usePage().props.app.base}/r/${schema.key}`
    const visit = { preserveScroll: true, preserveState: true }
    return {
        base,
        edit: (row) => router.visit(`${base}/${row.id}/edit`),
        open: (row) => router.visit(row.url ?? `${base}/${row.id}/edit`),
        toggle: (row, active) => router.post(`${base}/${row.id}/toggle`, { active }, visit),
        duplicate: (row) => router.post(`${base}/${row.id}/duplicate`),
        async trash(row) {
            if (await ask({ title: `حذف «${row.title}»؟`, text: schema.can.trash ? 'به سطل زباله می‌رود و می‌توانید برگردانید.' : 'این کار برگشت‌پذیر نیست.', yes: 'حذف کن', danger: true })) router.delete(`${base}/${row.id}`, visit)
        },
        restore: (row) => router.post(`${base}/${row.id}/restore`, {}, visit),
        async destroy(row) {
            if (await ask({ title: `حذف همیشگی «${row.title}»؟`, text: 'این مورد و سابقه‌اش برای همیشه پاک می‌شود و هیچ راه برگشتی ندارد.', yes: 'برای همیشه حذف کن', danger: true })) router.delete(`${base}/${row.id}/force`, visit)
        },
        async run(action, rows) {
            const bulk = Array.isArray(rows)
            const list = bulk ? rows : [rows]
            if (action.fields?.length) {
                dialogs.action = { schema, action, rows: list, bulk, base }
                return
            }
            if (action.confirm && !(await ask({ title: action.label, text: action.confirm, yes: 'انجام بده', danger: action.style === 'danger' }))) return
            bulk ? router.post(`${base}/bulk`, { action: action.key, ids: list.map((r) => r.id) }, visit) : router.post(`${base}/${list[0].id}/action/${action.key}`, {}, visit)
        },
        history: (row) => (dialogs.history = { base, row, schema }),
    }
}
