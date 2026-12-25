<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read User $user
 * @property-read Bot $bot
 */
class Payment extends BaseModel
{
    use BelongsToBot, HasUuid;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['fee' => 0, 'currency' => 'IRR'];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class, 'amount' => 'integer', 'fee' => 'integer', 'payable_rial' => 'integer', 'crypto_amount' => 'decimal:8', 'rate' => 'float', 'meta' => 'array',
            'expires_at' => 'datetime', 'checked_at' => 'datetime', 'paid_at' => 'datetime',
        ];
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

    /** @return BelongsTo<PaymentMethod, $this> */
    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id')->withTrashed();
    }

    /** @return BelongsTo<BankCard, $this> */
    public function bankCard(): BelongsTo
    {
        return $this->belongsTo(BankCard::class)->withTrashed();
    }

    public function callbackUrl(): string
    {
        return route('payment.callback', ['payment' => $this->uuid]);
    }

    /** آدرس وب‌هوک سرور به سرور (IPN) درگاه‌های ارزی. */
    public function notifyUrl(): string
    {
        return route('payment.notify', ['payment' => $this->uuid]);
    }

    /** مبلغ قابل پرداخت به تومان، با کارمزد. */
    public function payableToman(): int
    {
        return $this->amount + $this->fee;
    }

    /** @param array<string,mixed> $values */
    public function remember(array $values): void
    {
        $this->update(['meta' => [...($this->meta ?? []), ...$values]]);
    }
}
