<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\ApiKey;
use App\Models\Bot;
use App\Models\Reseller;
use App\Models\User;

/** کلید API درخواست جاری، دسترسی‌های آن و رباتی که فروش در آن ثبت می‌شود. */
final class ApiContext
{
    public readonly Admin $actor;

    private ?Bot $bot = null;

    public function __construct(public readonly ApiKey $key)
    {
        $this->actor = $key->actor();
    }

    public function bot(): Bot
    {
        return $this->bot ??= $this->key->user->bot ?? $this->key->bot ?? Bot::query()->where('type', 'main')->orderByDesc('is_active')->orderBy('id')->first() ?? throw new ApiException('هنوز رباتی ساخته نشده است.', 'no_bot', 409);
    }

    /** نماینده‌ای که خریدهای این کلید از کیف پول او پرداخت می‌شود؛ برای کلید فروشگاه خالی است. */
    public function reseller(): ?User
    {
        if ($this->key->user_id === null) {
            return null;
        }
        $user = $this->key->user;
        if ($user === null || ! $user->is_active || Reseller::query()->active()->where('user_id', $user->id)->doesntExist()) {
            throw new ApiException('نمایندگی صاحب این کلید فعال نیست.', 'reseller_inactive', 403);
        }

        return $user;
    }
}
