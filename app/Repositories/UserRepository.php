<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\TxType;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** خواندن مشتری‌ها. هر مشتری فقط عضو یک ربات است. */
final class UserRepository
{
    public function active(int $botId, int $id): ?User
    {
        return User::query()->active()->where('bot_id', $botId)->find($id);
    }

    public function byTelegram(int $botId, int $telegramId): ?User
    {
        return User::query()->where('bot_id', $botId)->where('telegram_id', $telegramId)->first();
    }

    /** گیرنده انتقال، با آیدی عددی یا نام کاربری. خود فرستنده برگردانده نمی‌شود. */
    public function receiver(User $sender, string $text): ?User
    {
        $needle = ltrim(Fa::normalize($text), '@');

        return $needle === '' ? null : User::query()->active()->where('bot_id', $sender->bot_id)->whereKeyNot($sender->id)
            ->where(fn (Builder $q) => ctype_digit($needle) ? $q->where('telegram_id', (int) $needle) : $q->where('username', $needle))->first();
    }

    /**
     * جستجوی مدیر: نام، نام کاربری، آیدی، تلفن یا نام سرویس.
     *
     * @param  list<int>  $botIds  خالی یعنی همه ربات‌ها
     * @return Collection<int, User>
     */
    public function search(string $text, array $botIds, int $limit = 10): Collection
    {
        $needle = ltrim(Fa::normalize($text), '@');
        $like = '%'.addcslashes($needle, '%_\\').'%';

        return $this->inBots($botIds)->where(fn (Builder $q) => $q->where('username', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('phone', 'like', $like)
            ->when(ctype_digit($needle) && strlen($needle) < 19, fn (Builder $q) => $q->orWhere('telegram_id', (int) $needle)->orWhere('id', (int) $needle))
            ->orWhereHas('services', fn (Builder $s) => $s->where('panel_username', 'like', $like)))->orderByDesc('last_seen_at')->limit($limit)->get();
    }

    /**
     * @param  list<int>  $botIds
     * @return Builder<User>
     */
    public function inBots(array $botIds): Builder
    {
        return User::query()->when($botIds !== [], fn (Builder $q) => $q->whereIn('bot_id', $botIds));
    }

    /** @return Collection<int, WalletTransaction> یک مورد بیشتر از صفحه خوانده می‌شود تا وجود صفحه بعد معلوم شود */
    public function transactions(User $user, int $page, int $perPage): Collection
    {
        return WalletTransaction::query()->where('user_id', $user->id)->orderByDesc('id')->skip((max(1, $page) - 1) * $perPage)->take($perPage + 1)->get();
    }

    /** @return array{invited:int, buyers:int, earned:int} */
    public function referralStats(User $user): array
    {
        return [
            'invited' => $user->referrals()->count(),
            'buyers' => User::query()->where('referrer_id', $user->id)->whereHas('orders', fn (Builder $q) => $q->where('status', OrderStatus::Completed)->where('total', '>', 0))->count(),
            'earned' => (int) WalletTransaction::query()->where('user_id', $user->id)->where('type', TxType::Commission)->sum('amount'),
        ];
    }

    /** @return array{services:int, orders:int, spent:int} */
    public function totals(User $user): array
    {
        $completed = $user->orders()->where('status', OrderStatus::Completed);

        return ['services' => $user->services()->count(), 'orders' => (clone $completed)->count(), 'spent' => (int) $completed->sum('total')];
    }
}
