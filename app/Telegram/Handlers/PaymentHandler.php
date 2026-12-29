<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\PaymentStatus;
use App\Exceptions\ShopException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Payments\PaymentStart;
use App\Repositories\OrderRepository;
use App\Repositories\PaymentRepository;
use App\Services\Media\QrRenderer;
use App\Services\Notify\Notifier;
use App\Services\Orders\Checkout;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentService;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\HtmlString;

/** پرداخت سفارش یا شارژ کیف پول با هر درگاه. */
final class PaymentHandler
{
    public function __construct(private readonly PaymentService $payments, private readonly OrderService $orders, private readonly QrRenderer $qr, private readonly Notifier $notifier, private readonly OrderRepository $orderRows, private readonly PaymentRepository $paymentRows) {}

    /** pm:روش:سفارش */
    public function payOrder(Ctx $ctx): void
    {
        $order = $this->orderRows->pending($ctx->user, $ctx->arg(1)) ?? throw new ShopException(bt('order.closed'));
        $due = $this->orders->due($order);
        if ($due < 1) {
            app(ShopHandler::class)->invoice($ctx, $order);

            return;
        }
        $this->begin($ctx, $this->allowed($ctx, $ctx->arg(0), $due, $order->product_id), $due, $order);
    }

    /** tm:روش:مبلغ */
    public function topUp(Ctx $ctx): void
    {
        $this->topUpWith($ctx, []);
    }

    /** شارژ کیف پول با هدف مشخص؛ مثلاً شارژ کیف فروش نماینده. @param array<string,mixed> $meta */
    public function topUpWith(Ctx $ctx, array $meta): void
    {
        $amount = $ctx->arg(1);
        Checkout::assertAmount($amount);
        $this->begin($ctx, $this->allowed($ctx, $ctx->arg(0), $amount), $amount, null, $meta);
    }

    private function allowed(Ctx $ctx, int $methodId, int $amount, ?int $productId = null): PaymentMethod
    {
        return $this->payments->methodsFor($ctx->user, $amount, $productId)->firstWhere('id', $methodId) ?? throw new ShopException(bt('payment.method_gone'));
    }

    /** @param array<string,mixed> $meta */
    private function begin(Ctx $ctx, PaymentMethod $method, int $amount, ?Order $order = null, array $meta = []): void
    {
        [$payment, $start] = $this->payments->start($ctx->user, $method, $amount, $order, $meta);
        $this->instructions($ctx, $payment, $method, $start);
    }

    private function instructions(Ctx $ctx, Payment $payment, PaymentMethod $method, PaymentStart $start): void
    {
        $vars = ['amount' => Fa::money($payment->payableToman()), 'fee' => new HtmlString($payment->fee > 0 ? "\n".bt('payment.fee', ['fee' => Fa::money($payment->fee)]) : ''), 'until' => Jalali::format($payment->expires_at, 'H:i'), 'note' => new HtmlString(trim((string) $method->instructions) !== '' ? "\n\n".e((string) $method->instructions) : '')];
        $check = Btn::cb(bt('payment.check'), 'pc:'.$payment->id);
        $cancel = Btn::cb(bt('common.cancel'), 'px:'.$payment->id, 'danger');
        if ($start->type === 'invoice') {
            $ctx->tg->call('sendInvoice', ['chat_id' => $ctx->user->telegram_id, ...$start->data]);

            return;
        }
        if ($start->type === 'redirect' || $start->type === 'form') {
            // فرم‌های POST بانک از صفحه واسط خودمان ارسال می‌شوند
            $url = $start->type === 'form' ? route('payment.go', ['payment' => $payment->uuid]) : $start->url;
            $ctx->show(Screen::make(bt('payment.gateway', $vars))->row(Btn::url(bt('payment.open'), $url, 'success'))->row($check, $cancel));

            return;
        }
        if ($start->type === 'card') {
            $ctx->ask('receipt', ['payment' => $payment->id]);
            $ctx->show(Screen::make(bt('payment.card', [...$vars, 'card' => (string) preg_replace('/\D/', '', (string) $start->data['number']), // بدون خط تیره تا با یک لمس درست کپی شود
                'holder' => (string) $start->data['holder'], 'bank' => (string) ($start->data['bank'] ?? ''), 'rial' => Fa::number($payment->payable_rial)]))
                ->row(Btn::copy(bt('payment.copy_card'), (string) preg_replace('/\D/', '', (string) $start->data['number'])), Btn::copy(bt('payment.copy_amount'), (string) $payment->payable_rial))->row($cancel));

            return;
        }
        $data = $start->data;
        if (! empty($data['ask_txid'])) {
            $ctx->ask('txid', ['payment' => $payment->id]);
        }
        $screen = Screen::make(bt('payment.crypto', [...$vars, 'address' => (string) $data['address'], 'crypto' => (string) $data['amount'], 'currency' => (string) $data['currency'], 'network' => (string) $data['network'], 'memo' => new HtmlString(! empty($data['memo']) ? "\n".bt('payment.memo', ['memo' => (string) $data['memo']]) : ''), 'txid' => new HtmlString(bt(! empty($data['ask_txid']) ? 'payment.ask_txid' : 'payment.auto_confirm'))]))
            ->row(Btn::copy(bt('payment.copy_address'), (string) $data['address']), Btn::copy(bt('payment.copy_amount'), (string) $data['amount']));
        if (! empty($data['memo'])) {
            $screen->row(Btn::copy(bt('payment.copy_memo'), (string) $data['memo']));
        }
        if (! empty($data['url'])) {
            $screen->row(Btn::url(bt('payment.open'), (string) $data['url'], 'success'));
        }
        $ctx->show($screen->photo($this->qr->plain((string) ($data['qr'] ?? $data['address'])))->row($check, $cancel));
    }

    public function check(Ctx $ctx): void
    {
        $payment = $this->own($ctx, $ctx->arg(0));
        $result = $this->notifier->quietly($ctx->user, fn () => $this->payments->check($payment));
        $payment->refresh();
        $this->resume($ctx, $payment);
        if ($payment->status === PaymentStatus::Paid) {
            $this->paidScreen($ctx, $payment);

            return;
        }
        $ctx->toast($payment->status === PaymentStatus::Review ? bt('payment.in_review') : ($result->message ?: bt('payment.pending')), true);
    }

    /** زدن دکمه، مرحله گفتگو را پاک می‌کند؛ پرداخت باز باید همچنان رسید یا شناسه تراکنش را بپذیرد. */
    private function resume(Ctx $ctx, Payment $payment): void
    {
        $start = $payment->meta['start'] ?? [];
        if ($payment->status->isOpen()) {
            ($start['type'] ?? '') === 'card' && $ctx->ask('receipt', ['payment' => $payment->id]);
            ! empty($start['data']['ask_txid']) && $ctx->ask('txid', ['payment' => $payment->id]);
        }
    }

    public function paidScreen(Ctx $ctx, Payment $payment): void
    {
        $ctx->clearState();
        $ctx->show(Screen::make(bt('payment.success', ['amount' => Fa::money($payment->amount), 'reference' => $payment->reference ?: $payment->txid ?: '—']))->row(Btn::cb(bt($payment->order_id !== null ? 'common.my_services' : 'wallet.open'), $payment->order_id !== null ? 's' : 'w'), Btn::cb(bt('common.home'), 'menu')));
    }

    public function cancel(Ctx $ctx): void
    {
        $payment = $this->own($ctx, $ctx->arg(0));
        $this->payments->cancel($payment);
        $ctx->show(Screen::make(bt('payment.cancelled'))->back());
    }

    /** عکس رسید کارت‌به‌کارت. */
    public function receipt(Ctx $ctx): void
    {
        $payment = $this->own($ctx, (int) $ctx->stateData('payment'));
        $media = $ctx->media();
        if ($media === null || ! in_array($media['type'], ['photo', 'document'], true)) {
            $ctx->say(Screen::make(bt('payment.need_photo'))->row(Btn::cb(bt('common.cancel'), 'px:'.$payment->id, 'danger')));

            return;
        }
        $payment->remember(['receipt_file_id' => $media['id'], 'receipt_type' => $media['type']]);
        $this->payments->storeReceipt($payment, $ctx->tg->download($media['id'], 8_388_608));
        $ctx->clearState();
        $ctx->say(Screen::make(bt('payment.receipt_sent'))->row(Btn::cb(bt('common.home'), 'menu')));
    }

    /** شناسه تراکنش رمزارز (TXID) که کاربر فرستاده است. */
    public function txid(Ctx $ctx): void
    {
        $payment = $this->own($ctx, (int) $ctx->stateData('payment'));
        $result = $this->notifier->quietly($ctx->user, fn () => $this->payments->submitTxid($payment, $ctx->text()));
        $payment->refresh();
        if ($payment->status === PaymentStatus::Paid) {
            $this->paidScreen($ctx, $payment);

            return;
        }
        $ctx->say(Screen::make($result->message !== '' ? '⏳ '.e($result->message) : bt('payment.pending'))->row(Btn::cb(bt('payment.check'), 'pc:'.$payment->id), Btn::cb(bt('common.cancel'), 'px:'.$payment->id, 'danger')));
    }

    /** پرداخت با ستاره تلگرام: تأیید پیش از پرداخت و ثبت پس از آن. */
    public function stars(Ctx $ctx): void
    {
        if (($pre = $ctx->update['pre_checkout_query'] ?? null) !== null) {
            $payment = $this->paymentRows->ownByUuid($ctx->user, (string) $pre['invoice_payload']);
            $ok = $payment !== null && $payment->status === PaymentStatus::Pending && (int) $pre['total_amount'] === (int) ($payment->meta['stars'] ?? 0);
            $ctx->tg->call('answerPreCheckoutQuery', ['pre_checkout_query_id' => $pre['id'], 'ok' => $ok, 'error_message' => $ok ? null : bt('payment.invoice_expired')]);

            return;
        }
        $paid = $ctx->update['message']['successful_payment'] ?? null;
        if ($paid === null) {
            $ctx->toast(bt('common.expired_button'), true); // کلاینت دستکاری‌شده بدون پرداخت این دکمه را ساخته است

            return;
        }
        $payment = $this->paymentRows->ownByUuid($ctx->user, (string) $paid['invoice_payload']);
        if ($payment === null) {
            throw new ShopException(bt('payment.unknown'));
        }
        // این پیام را فقط خود تلگرام می‌فرستد و وب‌هوک با کلید مخفی محافظت شده است
        $payment->remember(['stars_charge' => (string) $paid['telegram_payment_charge_id'], 'stars_paid' => (int) $paid['total_amount']]);
        $this->notifier->quietly($ctx->user, fn () => $this->payments->check($payment));
        $this->paidScreen($ctx, $payment->refresh());
    }

    private function own(Ctx $ctx, int $id): Payment
    {
        return $this->paymentRows->own($ctx->user, $id) ?? throw new ShopException(bt('payment.unknown'));
    }
}
