<?php

declare(strict_types=1);

namespace Modules\GatewayCard;

use App\Enums\PaymentStatus;
use App\Models\BankCard;
use App\Models\Payment;
use App\Panel\Field;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use Illuminate\Http\Request;

/** کارت به کارت با کارت‌های چرخشی و مبلغ یکتا. */
final class CardToCard extends Gateway
{
    public static function key(): string
    {
        return 'card';
    }

    public static function label(): string
    {
        return 'کارت به کارت';
    }

    public static function emoji(): string
    {
        return '💳';
    }

    public static function fields(): array
    {
        return [Field::toggle('unique', 'مبلغ یکتا برای هر واریز')->default(true)->help('چند ریال به مبلغ اضافه می‌شود تا واریز هر کاربر جدا شناخته شود. برای تأیید خودکار با پیامک بانک لازم است.')];
    }

    public function start(Payment $payment): PaymentStart
    {
        $card = $this->pickCard($payment);
        $rial = $payment->payable_rial;
        if ((bool) $this->method->setting('unique', true)) {
            for ($i = 0; $i < 60; $i++) {
                $candidate = $payment->payable_rial + random_int(1, 990) * 10;
                $busy = Payment::query()->where('gateway', self::key())->where('payable_rial', $candidate)->where('created_at', '>', now()->subDay())->whereKeyNot($payment->id)->exists();
                if (! $busy) {
                    $rial = $candidate;
                    break;
                }
            }
        }
        $payment->update(['payable_rial' => $rial, 'bank_card_id' => $card->id]);
        $card->forceFill(['last_used_at' => now()])->saveQuietly();

        return PaymentStart::card(['number' => $card->number, 'holder' => $card->holder, 'bank' => $card->bank]);
    }

    /** تأیید این روش با رسید و مدیر یا پیامک بانک است، نه با استعلام. */
    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        return PaymentResult::pending($payment->receipt !== null ? 'رسید شما در حال بررسی است.' : 'بعد از واریز، عکس رسید را همین‌جا بفرستید.');
    }

    public function canPoll(): bool
    {
        return false;
    }

    /** کارتی که مدت بیشتری نشان داده نشده و سقف روزانه‌اش پر نیست. */
    private function pickCard(Payment $payment): BankCard
    {
        $bot = $payment->user->bot;
        $today = now((string) config('platform.display_timezone'))->startOfDay()->utc();
        $cards = BankCard::query()->active()->orderBy('last_used_at')->orderBy('sort');
        $bot->isReseller() ? $cards->where('bot_id', $bot->id) : $cards->forBot($bot->id);
        foreach ($cards->get() as $card) {
            $received = $card->daily_limit === null ? 0 : (int) Payment::query()->where('bank_card_id', $card->id)->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Review])->where('created_at', '>=', $today)->sum('amount');
            if ($card->daily_limit === null || $received + $payment->amount <= $card->daily_limit) {
                return $card;
            }
        }
        throw new GatewayException('در حال حاضر کارت فعالی برای واریز نیست. روش دیگری را انتخاب کنید.', 'no card available');
    }
}
