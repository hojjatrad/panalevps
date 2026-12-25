<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/** خواندن پرداخت‌ها از دید مشتری. */
final class PaymentRepository
{
    public function own(User $user, int $id): ?Payment
    {
        return Payment::query()->with('method', 'order')->where('user_id', $user->id)->find($id)?->setRelation('user', $user);
    }

    public function ownByUuid(User $user, string $uuid): ?Payment
    {
        return Payment::query()->with('method', 'order')->where('user_id', $user->id)->where('uuid', $uuid)->first()?->setRelation('user', $user);
    }

    /** @return Collection<int, Payment> پرداخت‌های ناتمام یا در انتظار تأیید */
    public function open(User $user, int $limit = 10): Collection
    {
        return Payment::query()->where('user_id', $user->id)->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Review])->orderByDesc('id')->limit($limit)->get();
    }

    /** یک تراکنش بلاک‌چین فقط یک بار قابل استفاده است. */
    public function isTxidUsed(string $txid, Payment $except): bool
    {
        return Payment::query()->where('txid', $txid)->whereKeyNot($except->id)->exists();
    }
}
