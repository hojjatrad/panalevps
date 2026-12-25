<?php

declare(strict_types=1);

namespace App\Payments;

use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Panel\Field;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * قرارداد درگاه پرداخت. هیچ درگاهی خودش پول به حساب نمی‌نشاند؛ فقط نتیجه را برمی‌گرداند
 * و PaymentService یک بار (idempotent) آن را اعمال می‌کند.
 */
abstract class Gateway
{
    final public function __construct(protected readonly PaymentMethod $method) {}

    abstract public static function key(): string;

    abstract public static function label(): string;

    public static function group(): string
    {
        return 'ریالی';
    }

    public static function emoji(): string
    {
        return '💳';
    }

    /** @return list<Field> */
    abstract public static function fields(): array;

    /** هشداری که در پنل کنار درگاه نشان داده می‌شود. */
    public static function warning(): ?string
    {
        return null;
    }

    abstract public function start(Payment $payment): PaymentStart;

    /** بررسی نهایی با خود درگاه. داده بازگشتی مرورگر هرگز به‌تنهایی ملاک نیست. */
    abstract public function verify(Payment $payment, ?Request $request = null): PaymentResult;

    /** درگاه‌هایی که بدون بازگشت کاربر هم قابل پیگیری‌اند (کران پرداخت‌های معلق). */
    public function canPoll(): bool
    {
        return true;
    }

    /** پاسخ وب‌هوک سرور به سرور (IPN)؛ null یعنی امضا نامعتبر. */
    public function webhook(Payment $payment, Request $request): ?PaymentResult
    {
        return $this->verify($payment, $request);
    }

    /** متنی که درگاه پس از وب‌هوک انتظار دارد. */
    public function webhookReply(Payment $payment): string
    {
        return 'OK';
    }

    protected function config(string $key, string $default = ''): string
    {
        return trim((string) $this->method->setting($key, $default));
    }

    protected function sandbox(): bool
    {
        return (bool) $this->method->setting('sandbox', false);
    }

    protected function http(): PendingRequest
    {
        return Http::connectTimeout(8)->timeout(25)->acceptJson();
    }

    /**
     * @param  callable():Response  $call
     * @return array<mixed>
     */
    protected function json(callable $call): array
    {
        try {
            return (array) $call()->json();
        } catch (ConnectionException $e) {
            throw new GatewayException('ارتباط با درگاه برقرار نشد. چند دقیقه دیگر دوباره تلاش کنید.', $e->getMessage());
        }
    }

    protected function description(Payment $payment): string
    {
        return $payment->order !== null ? 'سفارش '.$payment->order->code : 'شارژ کیف پول';
    }

    /**
     * درخواست JSON با مدیریت خطای شبکه.
     *
     * @param  array<string,mixed>  $data
     * @param  array<string,string>  $headers
     * @return array<mixed>
     */
    protected function post(string $url, array $data, array $headers = []): array
    {
        return $this->json(fn (): Response => $this->http()->withHeaders($headers)->post($url, array_filter($data, fn ($v): bool => $v !== null)));
    }

    /** شناسه پرداخت در درگاه همان لحظه ذخیره می‌شود؛ تأیید نهایی فقط با همین شناسه انجام می‌شود، نه مقداری که مرورگر آورده است. */
    protected function remember(Payment $payment, string|int|null $authority): string
    {
        $authority = (string) $authority;
        if ($authority === '') {
            throw new GatewayException('درگاه پاسخ کاملی نداد. دوباره تلاش کنید.', 'empty authority');
        }
        $payment->update(['authority' => $authority]);

        return $authority;
    }

    protected function authority(Payment $payment): string
    {
        return $payment->authority ?? throw new GatewayException('این پرداخت هنوز در درگاه شروع نشده است.', 'missing authority');
    }

    /** شماره سفارش عددی و یکتا برای بانک‌ها؛ حتی پس از بازگردانی بکاپ هم تکرار نمی‌شود. */
    protected function orderNumber(Payment $payment): string
    {
        $known = (string) ($payment->meta['bank_order'] ?? '');
        if ($known === '') {
            $known = time().str_pad((string) ($payment->id % 100000), 5, '0', STR_PAD_LEFT);
            $payment->remember(['bank_order' => $known]);
        }

        return $known;
    }

    protected function mobile(Payment $payment): ?string
    {
        $phone = (string) preg_replace('/\D/', '', (string) $payment->user->phone);

        return preg_match('/(9\d{9})$/', $phone, $m) === 1 ? '0'.$m[1] : null;
    }

    /** مبلغ بازگشتی درگاه باید دقیقاً با مبلغ فاکتور یکی باشد. */
    protected function assertAmount(Payment $payment, int|string|null $rial): void
    {
        if ((int) $rial !== $payment->payable_rial) {
            throw new GatewayException('مبلغ پرداخت‌شده با فاکتور یکی نیست.', "expected {$payment->payable_rial} got {$rial}");
        }
    }
}
