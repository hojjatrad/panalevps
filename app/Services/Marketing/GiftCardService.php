<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\GiftCard;
use App\Models\GiftCardRedemption;
use App\Models\Order;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** کارت هدیه: ساخت پس از خرید و تبدیل کد به موجودی کیف پول. */
final class GiftCardService
{
    /** بدون حروف و ارقام شبیه هم (O و 0، I و 1) */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly WalletService $wallet) {}

    public function redeem(User $user, string $code): int
    {
        // حدس زدن کد: بعد از ۸ تلاش اشتباه، یک ساعت قفل
        $key = "gift-tries:{$user->id}";
        if (RateLimiter::tooManyAttempts($key, 8)) {
            throw new ShopException('تلاش ناموفق زیاد بود. یک ساعت دیگر دوباره امتحان کنید.');
        }
        $code = mb_strtoupper((string) preg_replace('/[\s\-]/', '', $code));
        $amount = DB::transaction(function () use ($user, $code): int {
            $card = GiftCard::query()->active()->forBot($user->bot_id)->where('code', $code)->lockForUpdate()->first();
            if ($card === null || $card->used_count >= $card->max_uses) {
                return 0;
            }
            if (GiftCardRedemption::query()->where('gift_card_id', $card->id)->where('user_id', $user->id)->exists()) {
                throw new ShopException('شما قبلاً از این کد استفاده کرده‌اید.');
            }
            $card->increment('used_count');
            $card->redemptions()->create(['user_id' => $user->id, 'created_at' => now()]);
            $this->wallet->apply($user, TxType::Gift, $card->amount, 'کارت هدیه '.$card->code, "gift:{$card->id}:{$user->id}", $card);

            return $card->amount;
        });
        if ($amount < 1) {
            RateLimiter::hit($key, 3600);
            throw new ShopException('کد هدیه معتبر نیست یا قبلاً استفاده شده است.');
        }

        return $amount;
    }

    /** کارت خریداری‌شده. تلاش دوباره همان سفارش، کارت دوم نمی‌سازد. */
    public function issue(Order $order): GiftCard
    {
        $existing = GiftCard::query()->find((int) $order->input('gift_card_id'));
        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($order): GiftCard {
            $card = GiftCard::query()->create(['bot_id' => $order->bot_id, 'code' => $this->code(), 'amount' => (int) $order->input('amount'), 'max_uses' => 1, 'purchased_by' => $order->user_id, 'note' => 'سفارش '.$order->code]);
            $order->update(['payload' => [...($order->payload ?? []), 'gift_card_id' => $card->id]]);

            return $card;
        });
    }

    public function code(int $length = 12): string
    {
        do {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (GiftCard::query()->withTrashed()->where('code', $code)->exists());

        return $code;
    }
}
