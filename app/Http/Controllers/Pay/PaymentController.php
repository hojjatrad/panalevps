<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pay;

use App\Core\Support\Fa;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Payments\GatewayRegistry;
use App\Services\Orders\PaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** صفحه‌های پرداخت: ارسال فرم به بانک، بازگشت از درگاه و وب‌هوک سرور به سرور. */
final class PaymentController
{
    public function __construct(private readonly PaymentService $payments) {}

    /** بانک‌هایی که فقط فرم POST می‌پذیرند از این صفحه واسط باز می‌شوند. */
    public function go(Payment $payment): View|Response
    {
        $start = $payment->meta['start'] ?? [];
        if ($payment->status !== PaymentStatus::Pending || ($start['type'] ?? '') !== 'form' || $payment->expires_at?->isPast()) {
            return response()->view('pay.result', $this->result($payment, 'این پرداخت دیگر باز نیست. به ربات برگردید و دوباره تلاش کنید.'), 410);
        }

        return view('pay.go', ['url' => $start['url'], 'fields' => $start['data']]);
    }

    public function callback(Request $request, Payment $payment): View
    {
        $payment->loadMissing('user.bot', 'method', 'order');
        $result = $payment->status === PaymentStatus::Paid ? null : $this->payments->check($payment, $request);
        $payment->refresh();

        return view('pay.result', $this->result($payment, $result->message ?? ''));
    }

    public function notify(Request $request, Payment $payment, GatewayRegistry $gateways): Response
    {
        $payment->loadMissing('user.bot', 'method', 'order');
        $result = $this->payments->check($payment, $request, true);
        if ($payment->method === null || ! $gateways->has($payment->gateway) || $result->message === 'امضای درخواست معتبر نیست.') {
            return response('invalid', 403);
        }

        return response($gateways->for($payment->method)->webhookReply($payment), 200, ['Content-Type' => 'text/plain']);
    }

    /** @return array<string,mixed> */
    private function result(Payment $payment, string $message): array
    {
        $payment->loadMissing('user.bot');
        $state = match ($payment->status) {
            PaymentStatus::Paid => 'success', PaymentStatus::Pending, PaymentStatus::Review => 'pending', default => 'failed',
        };

        return [
            'state' => $state, 'message' => $state === 'success' ? '' : $message, 'amount' => Fa::money($payment->amount), 'reference' => $payment->reference, 'bot' => $payment->user?->bot?->link(), 'brand' => (string) setting('general.brand', '', $payment->bot_id), 'color' => $payment->user?->bot->color ?? '#6366f1',
        ];
    }
}
