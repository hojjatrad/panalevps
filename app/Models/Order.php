<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read User $user
 * @property-read Bot $bot
 */
class Order extends BaseModel
{
    use Auditable, BelongsToBot;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['quantity' => 1, 'discount' => 0, 'cost' => 0, 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'type' => OrderType::class, 'status' => OrderStatus::class, 'quantity' => 'integer', 'subtotal' => 'integer', 'discount' => 'integer', 'total' => 'integer', 'cost' => 'integer', 'payload' => 'array', 'lines' => 'array',
            'attempts' => 'integer', 'expires_at' => 'datetime', 'paid_at' => 'datetime', 'completed_at' => 'datetime', 'reminded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // بدون حروف و عددهای شبیه به هم تا کاربر راحت برای پشتیبانی بخواند
        static::creating(function (self $order): void {
            $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
            $code = '';
            for ($i = 0; $i < 9; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $order->code = $order->code ?: $code;
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return data_get($this->payload, $key, $default);
    }

    public function title(): string
    {
        $name = $this->product->name ?? $this->service->name ?? '';

        return trim($this->type->label().' '.$name);
    }
}
