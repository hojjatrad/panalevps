<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/** خواندن سفارش‌ها از دید مشتری. */
final class OrderRepository
{
    public function own(User $user, int $id): ?Order
    {
        return Order::query()->with('product', 'service')->where('user_id', $user->id)->find($id)?->setRelation('user', $user);
    }

    /** سفارشی که هنوز پرداخت نشده و قابل تغییر است. */
    public function pending(User $user, int $id): ?Order
    {
        $order = $this->own($user, $id);

        return $order !== null && $order->status === OrderStatus::Pending ? $order : null;
    }

    /**
     * یک صفحه از سفارش‌ها به‌علاوه یک ردیف اضافه، تا معلوم شود صفحه بعد هم هست.
     *
     * @return Collection<int, Order>
     */
    public function page(User $user, int $page, int $size): Collection
    {
        return Order::query()->with('product', 'service')->where('user_id', $user->id)->orderByDesc('id')->offset(($page - 1) * $size)->limit($size + 1)->get();
    }

    /** @return Collection<int, Order> */
    public function recent(User $user, int $limit = 20): Collection
    {
        return Order::query()->with('product', 'service')->where('user_id', $user->id)->orderByDesc('id')->limit($limit)->get();
    }
}
