<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Resellers\ResellerService;
use Tests\TestCase;

/** ادمین می‌تواند دسترسی‌های هر نماینده را جدا تعیین کند؛ اگر چیزی تعیین نشده باشد، طبق نقش نماینده است. */
final class ResellerAccessTest extends TestCase
{
    public function test_custom_access_replaces_the_role_for_that_reseller(): void
    {
        $reseller = app(ResellerService::class)->create($this->user());
        $admin = Admin::query()->findOrFail($reseller->admin_id);

        $this->assertTrue($admin->allowed('payments.approve'), 'بدون دسترسی اختصاصی، طبق نقش نماینده است');

        $admin->update(['custom_permissions' => ['users.view']]);
        $admin->refresh();
        $this->assertTrue($admin->allowed('users.view'));
        $this->assertFalse($admin->allowed('payments.approve'));
    }
}
