<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** خواندن سرویس‌ها از دید صاحبشان. */
final class ServiceRepository
{
    /** @return array{0:Collection<int, Service>, 1:int} یک صفحه و تعداد کل؛ سرویس‌های زنده اول */
    public function page(User $user, int $page, int $perPage): array
    {
        $query = $this->of($user);
        $total = (clone $query)->count();

        return [$this->ordered($query)->skip((max(1, $page) - 1) * $perPage)->take($perPage)->get(), $total];
    }

    /** @return Collection<int, Service> */
    public function recent(User $user, int $limit): Collection
    {
        return $this->of($user)->orderByDesc('id')->limit($limit)->get();
    }

    public function own(User $user, int $id): ?Service
    {
        return $this->of($user)->with('server.location', 'product')->find($id)?->setRelation('user', $user);
    }

    public function byToken(string $token): ?Service
    {
        return Service::query()->with('server', 'bot', 'user')->where('sub_token', $token)->first();
    }

    /**
     * @param  Builder<Service>  $query
     * @return Builder<Service>
     */
    public function ordered(Builder $query): Builder
    {
        return $query->orderByRaw("case when status in ('active','on_hold','pending') then 0 else 1 end")->orderByDesc('id');
    }

    /** @return Builder<Service> */
    private function of(User $user): Builder
    {
        return Service::query()->where('user_id', $user->id);
    }
}
