<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * رزرو سرویس: سفارش پرداخت‌شده‌ای که سرویسش بعد از پایان سرویس دیگر مشتری ساخته و فعال می‌شود.
 *
 * @property string $status
 */
class Reservation extends BaseModel
{
    public const WAITING = 'waiting';

    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    protected $attributes = ['status' => self::WAITING, 'attempts' => 0, 'reminders' => 0];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'reminders' => 'integer', 'activated_at' => 'datetime', 'last_reminded_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<Service, $this> */
    public function afterService(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'after_service_id')->withTrashed();
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }
}
