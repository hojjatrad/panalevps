<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * پنل نماینده: بخش «محتوای ربات» حذف می‌شود و نماینده می‌تواند کاربران خود را حذف کند.
 * نقش نماینده و دسترسی‌های اختصاصی نمایندگان موجود هم به‌روز می‌شوند.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const CONTENT = ['content.*', 'content.view', 'content.edit', 'content.delete'];

    public function up(): void
    {
        $roleIds = [];
        foreach (DB::table('roles')->where('slug', 'reseller')->get() as $role) {
            $roleIds[] = $role->id;
            $permissions = $this->update(json_decode((string) $role->permissions, true) ?: []);
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE)]);
        }

        if ($roleIds === []) {
            return;
        }
        foreach (DB::table('admins')->whereIn('role_id', $roleIds)->whereNotNull('custom_permissions')->get() as $admin) {
            $permissions = $this->update(json_decode((string) $admin->custom_permissions, true) ?: []);
            DB::table('admins')->where('id', $admin->id)->update(['custom_permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        // دسترسی «محتوای ربات» برای نماینده برنمی‌گردد؛ برگرداندن دستی از پنل مدیر انجام می‌شود.
    }

    /**
     * @param  array<int,mixed>  $permissions
     * @return list<string>
     */
    private function update(array $permissions): array
    {
        $permissions = array_values(array_filter(array_diff($permissions, self::CONTENT), 'is_string'));
        if (in_array('users.edit', $permissions, true) && ! in_array('users.delete', $permissions, true)) {
            $permissions[] = 'users.delete';
        }

        return array_values(array_unique($permissions));
    }
};
