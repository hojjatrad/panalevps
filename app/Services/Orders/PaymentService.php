<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Core\Hooks\Hooks;
use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Payments\GatewayException;
use App\Payments\GatewayRegistry;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use App\Repositories\PaymentRepository;
use App\Services\WalletService;
use finfo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** چرخه پرداخت. پول همیشه اول به کیف پول می‌نشیند و بعد سفارش از کیف پول پرداخت می‌شود؛ پس هیچ مبلغی گم نمی‌شود. */
final class PaymentService
{
    public function __construct(private readonly GatewayRegistry $gateways, private readonly WalletService $wallet, private readonly OrderService $orders, private readonly PricingService $pricing, private readonly Hooks $hooks, private readonly PaymentRepository $rows) {}

    /** @return Collection<int, PaymentMethod> */
    public function methodsFor(User $user, int $amount, ?int $productId = null): Collection
    {
        $isReseller = $this->pricing->resellerOf($user) !== null;
        $query = PaymentMethod::query()->active()->orderBy('sort');
        // نماینده‌ای که درگاه خودش را ثبت کرده، پول مشتری‌اش به درگاه خودش می‌رود
        $user->bot->isReseller() ? $query->where('bot_id', $user->bot_id) : $query->forBot($user->bot_id);

        return $query->get()->filter(fn (PaymentMethod $m): bool => $this->gateways->has($m->gateway) && $m->accepts($amount)
            && ($m->audience === 'all' || ($m->audience === 'reseller') === $isReseller)
            && (empty($m->product_ids) || ($productId !== null && in_array($productId, array_map('intval', $m->product_ids), true))))->values();
    }

    /** @return array{0:Payment,1:PaymentStart} */
    /** @param array<string,mixed> $meta هدف پرداخت، مثلاً ['purpose' => 'reseller_sales'] */
    public function start(User $user, PaymentMethod $method, int $amount, ?Order $order = null, array $meta = []): array
    {
        if ($amount < 1 || ! $method->accepts($amount)) {
            throw new ShopException('این مبلغ با این روش قابل پرداخت نیست.');
        }
        if ($user->payments()->where('status', PaymentStatus::Pending)->where('created_at', '>', now()->subMinutes(10))->count() >= 15) {
            throw new ShopException('تعداد پرداخت‌های ناتمام شما زیاد است. چند دقیقه دیگر دوباره تلاش کنید.');
        }
        $gateway = $this->gateways->for($method);
        $fee = $method->feeFor($amount);
        $payment = Payment::query()->create([
            'bot_id' => $user->bot_id, 'user_id' => $user->id, 'order_id' => $order?->id, 'payment_method_id' => $method->id, 'gateway' => $method->gateway, 'status' => PaymentStatus::Pending,
            'amount' => $amount, 'fee' => $fee, 'payable_rial' => ($amount + $fee) * 10, 'expires_at' => now()->addMinutes(max(5, (int) setting('payments.ttl', 30, $user->bot_id))), 'meta' => $meta ?: null,
        ]);
        $payment->setRelation('user', $user)->setRelation('order', $order)->setRelation('method', $method);
        try {
            $start = $gateway->start($payment);
        } catch (GatewayException $e) {
            Log::warning('gateway start failed', ['gateway' => $method->gateway, 'payment' => $payment->id, 'detail' => $e->detail ?: $e->getMessage()]);
            $payment->update(['status' => PaymentStatus::Failed, 'error' => Str::limit($e->detail ?: $e->getMessage(), 480)]);
            throw new ShopException($e->getMessage());
        }

        $payment->remember(['start' => ['type' => $start->type, 'url' => $start->url, 'data' => $start->data]]);

        return [$payment, $start];
    }

    /** بازگشت از درگاه، وب‌هوک یا دکمه «پرداخت کردم». نتیجه همیشه با خود درگاه بررسی می‌شود. */
    public function check(Payment $payment, ?Request $request = null, bool $webhook = false): PaymentResult
    {
        $lock = Cache::lock("payment:{$payment->id}", 60);
        if (! $lock->get()) {
            return PaymentResult::pending('پرداخت در حال بررسی است.');
        }
        try {
            $payment->refresh();
            if ($payment->status === PaymentStatus::Paid) {
                return PaymentResult::paid($payment->reference);
            }
            if ($payment->status === PaymentStatus::Rejected || $payment->method === null) {
                return PaymentResult::failed('این پرداخت رد شده است.');
            }
            $payment->update(['checked_at' => now()]);
            $gateway = $this->gateways->for($payment->method);
            $result = $webhook && $request !== null ? $gateway->webhook($payment, $request) : $gateway->verify($payment, $request);
            if ($result === null) {
                return PaymentResult::failed('امضای درخواست معتبر نیست.');
            }
            if ($result->status === 'paid') {
                $this->settle($payment, $result);
            } elseif ($result->status === 'review' && $payment->status === PaymentStatus::Pending) {
                $payment->update(['status' => PaymentStatus::Review, 'error' => Str::limit($result->message, 480)]);
                $this->hooks->fire('payment.receipt', $payment, false);
            } elseif ($result->status === 'failed' && $payment->status === PaymentStatus::Pending) {
                $payment->update(['status' => PaymentStatus::Failed, 'error' => Str::limit($result->message, 480)]);
            }

            return $result;
        } catch (GatewayException $e) {
            Log::warning('gateway verify failed', ['payment' => $payment->id, 'detail' => $e->detail ?: $e->getMessage()]);
            $payment->update(['error' => Str::limit($e->detail ?: $e->getMessage(), 480)]);

            return PaymentResult::pending($e->getMessage());
        } finally {
            $lock->release();
        }
    }

    /** ثبت قطعی پرداخت؛ فقط یک بار پول می‌نشیند، حتی اگر کال‌بک، وب‌هوک و کران همزمان برسند. */
    public function settle(Payment $payment, PaymentResult $result): void
    {
        try {
            $fresh = DB::transaction(function () use ($payment, $result): bool {
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === PaymentStatus::Paid) {
                    return false;
                }
                $locked->update(['status' => PaymentStatus::Paid, 'paid_at' => now(), 'reference' => $result->reference ?? $locked->reference, 'txid' => $result->txid ?? $locked->txid, 'error' => null, 'meta' => [...($locked->meta ?? []), ...array_filter(['card' => $result->card])]]);
                // شارژ برای فروش نمایندگی جدا ثبت می‌شود تا در صورت‌حساب نماینده دیده شود
                $sales = ($locked->meta['purpose'] ?? null) === 'reseller_sales';
                $this->wallet->apply($locked->user, TxType::Deposit, $locked->amount, $sales ? 'شارژ کیف فروش نماینده' : 'پرداخت با '.($locked->method->title ?? $locked->gateway), "payment:{$locked->id}", $locked, $sales ? ['purpose' => 'reseller_sales'] : []);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            throw new GatewayException('این تراکنش قبلاً برای پرداخت دیگری ثبت شده است.', 'duplicate txid '.$result->txid);
        }
        $payment->refresh();
        if (! $fresh) {
            return;
        }
        $this->hooks->fire('payment.paid', $payment);
        $order = $payment->order;
        if ($order !== null && $order->status === OrderStatus::Expired) {
            $order->update(['status' => OrderStatus::Pending]); // پول دیر رسیده ولی رسیده است
        }
        if ($order !== null && $order->status === OrderStatus::Pending) {
            try {
                $this->orders->pay($order->load('user.bot'));
            } catch (ShopException $e) {
                $this->hooks->fire('order.payment_left_in_wallet', $order, $payment, $e->getMessage());
            }
        }
    }

    /** عکس یا PDF رسید؛ بیرون از پوشه عمومی نگهداری می‌شود و فقط مدیر آن را می‌بیند. */
    public function storeReceipt(Payment $payment, string $content): void
    {
        if (($payment->meta['start']['type'] ?? '') !== 'card') {
            throw new ShopException('این پرداخت رسید نمی‌خواهد.');
        }
        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][(new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: ''] ?? throw new ShopException(bt('payment.bad_file'));
        $path = 'receipts/'.now()->format('Y-m').'/'.Str::random(40).'.'.$extension;
        Storage::disk('local')->put($path, $content);
        $this->submitReceipt($payment, $path, hash('sha256', $content));
    }

    /** شناسه تراکنش یا لینک مرورگر بلاک‌چین که کاربر فرستاده است. */
    public function submitTxid(Payment $payment, string $text): PaymentResult
    {
        $txid = self::txidIn($text);
        if ($txid === '') {
            throw new ShopException(bt('payment.bad_txid'));
        }
        if ($this->rows->isTxidUsed($txid, $payment)) {
            throw new ShopException(bt('payment.used_txid'));
        }
        $payment->remember(['user_txid' => $txid]);

        return $this->check($payment);
    }

    public static function txidIn(string $text): string
    {
        if (preg_match('/(?<![0-9a-z])(?:0x)?[0-9a-f]{64}(?![0-9a-z])/i', $text, $m) === 1) {
            return $m[0];
        }

        // هش TON گاهی به شکل base64 نوشته می‌شود و خودش / و + دارد
        return preg_match('#(?:^|/(?:tx|transaction)/)([A-Za-z0-9+/_-]{43}=?)(?:[?\#\s].*)?$#', rawurldecode(trim($text)), $m) === 1 ? $m[1] : '';
    }

    public function submitReceipt(Payment $payment, string $path, string $hash): void
    {
        if (! $payment->status->isOpen()) {
            throw new ShopException('این پرداخت دیگر باز نیست.');
        }
        $duplicate = Payment::query()->where('receipt_hash', $hash)->whereKeyNot($payment->id)->exists();
        $payment->update(['status' => PaymentStatus::Review, 'receipt' => $path, 'receipt_hash' => $hash, 'meta' => [...($payment->meta ?? []), 'duplicate_receipt' => $duplicate]]);
        $this->hooks->fire('payment.receipt', $payment, $duplicate);
    }

    /** انصراف کاربر؛ رسیدی که در حال بررسی است لغو نمی‌شود. */
    public function cancel(Payment $payment): void
    {
        if ($payment->status === PaymentStatus::Pending) {
            $payment->update(['status' => PaymentStatus::Expired, 'error' => 'لغو توسط کاربر']);
        }
    }

    public function approve(Payment $payment, ?Admin $by, ?int $amount = null): void
    {
        if ($payment->status === PaymentStatus::Paid) {
            throw new ShopException('این پرداخت قبلاً تأیید شده است.');
        }
        if ($amount !== null && $amount > 0 && $amount !== $payment->amount) {
            $payment->update(['amount' => $amount, 'meta' => [...($payment->meta ?? []), 'original_amount' => $payment->amount]]);
        }
        $payment->update(['reviewed_by' => $by?->id]);
        $this->settle($payment, PaymentResult::paid($payment->reference ?? 'M-'.$payment->id));
    }

    public function reject(Payment $payment, ?Admin $by, string $reason = ''): void
    {
        $updated = Payment::query()->whereKey($payment->id)->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Review])->update(['status' => PaymentStatus::Rejected, 'reviewed_by' => $by?->id, 'error' => Str::limit($reason, 480), 'updated_at' => now()]);
        if ($updated === 0) {
            throw new ShopException('این پرداخت قبلاً بررسی شده است.');
        }
        $payment->refresh();
        $this->hooks->fire('payment.rejected', $payment, $reason);
    }

    /** کران: پیگیری پرداخت‌های معلق و بستن موارد منقضی. */
    public function sweep(): int
    {
        $settled = 0;
        $open = Payment::query()->with('method', 'user.bot', 'order')->where('status', PaymentStatus::Pending)->where('created_at', '>', now()->subDay())
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(2)))->orderBy('checked_at')->limit(60)->get();
        foreach ($open as $payment) {
            try {
                if ($payment->method === null || ! $this->gateways->has($payment->gateway) || ! $this->gateways->for($payment->method)->canPoll()) {
                    continue;
                }
                $settled += $this->check($payment)->status === 'paid' ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }
        // کمی بعد از مهلت بسته می‌شود تا پرداخت‌های لحظه آخری هم دیده شوند
        Payment::query()->where('status', PaymentStatus::Pending)->where('expires_at', '<', now()->subMinutes(20))->update(['status' => PaymentStatus::Expired]);
        Order::query()->where('status', OrderStatus::Pending)->where('expires_at', '<', now()->subMinutes(20))->update(['status' => OrderStatus::Expired]);

        return $settled;
    }

    /** پیامک واریز بانک را با مبلغ یکتای پرداخت کارت‌به‌کارت تطبیق می‌دهد. */
    public function matchDeposit(int $rial, ?string $card = null): ?Payment
    {
        $matches = Payment::query()->where('gateway', 'card')->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Review, PaymentStatus::Expired])->where('payable_rial', $rial)->where('created_at', '>', now()->subHours(6))
            ->when($card, fn ($q) => $q->whereHas('bankCard', fn ($q) => $q->where('number', 'like', '%'.$card)))->with('user.bot', 'order', 'method')->limit(2)->get();
        if ($matches->count() !== 1) {
            return null; // مبهم؛ تصمیم با مدیر است
        }
        $payment = $matches->firstOrFail();
        $this->settle($payment, PaymentResult::paid('پیامک بانک '.Fa::digits(now()->format('H:i'))));

        return $payment;
    }
}
