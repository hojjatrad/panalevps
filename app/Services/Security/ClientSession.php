<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\ApiException;
use App\Models\AppAccount;
use App\Models\AppDevice;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** کسی که با Client API کار می‌کند: نرم‌افزار اختصاصی (نام کاربری و رمز) یا مینی‌اپ تلگرام. */
final class ClientSession
{
    public function __construct(public readonly User $user, public readonly ?AppAccount $account = null, public readonly ?AppDevice $device = null) {}

    /**
     * نام کاربری یک سرویس ممکن است دست فرد دیگری (مثلاً عضو خانواده) باشد؛
     * پس فقط همان سرویس را می‌بیند و به کیف پول و بقیه سرویس‌های صاحب حساب دسترسی ندارد.
     */
    public function isOwner(): bool
    {
        return $this->account === null || $this->account->service_id === null;
    }

    /** @return Builder<Service> */
    public function services(): Builder
    {
        return $this->account?->visibleServices() ?? Service::query()->where('user_id', $this->user->id);
    }

    public function service(int $id): Service
    {
        $service = $this->services()->with('server.location', 'product')->find($id) ?? throw ApiException::notFound('این سرویس');

        return $service->setRelation('user', $this->user)->setRelation('bot', $this->user->bot);
    }
}
