<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Hooks\Hooks;
use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\TxType;
use App\Exceptions\ApiException;
use App\Models\AppAccount;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Orders\Checkout;
use App\Services\Orders\OrderService;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * فروش از راه سایت یا نرم‌افزار دیگر.
 *
 * کلید فروشگاه: سایت پول را از مشتری گرفته و اینجا فقط ثبت و تحویل انجام می‌شود.
 * کلید نماینده: قیمت نماینده از کیف پول خود او کم می‌شود.
 * هر سفارش یک شماره یکتای سایت (ref) دارد؛ تکرار درخواست، سرویس دوم نمی‌سازد.
 */
final class ExternalShop
{
    private const LINK_LENGTH = 24;

    public function __construct(private readonly Checkout $checkout, private readonly OrderService $orders, private readonly WalletService $wallet, private readonly Hooks $hooks) {}

    /**
     * مشتری سایت را پیدا یا ثبت می‌کند.
     *
     * @param  array{id:string, name?:?string, phone?:?string}  $data
     */
    public function customer(ApiContext $api, array $data): User
    {
        $bot = $api->bot();
        $find = fn (): ?User => User::query()->withTrashed()->where('bot_id', $bot->id)->where('external_id', $data['id'])->first();
        $values = array_filter(['first_name' => Str::limit(trim((string) ($data['name'] ?? '')), 110, ''), 'phone' => Str::limit(Fa::en(trim((string) ($data['phone'] ?? ''))), 20, '')], fn (string $v): bool => $v !== '');
        $user = $find();
        if ($user === null) {
            try {
                $user = User::query()->create(['bot_id' => $bot->id, 'external_id' => $data['id'], 'locale' => $bot->locale, ...$values]);
            } catch (UniqueConstraintViolationException) {
                $user = $find() ?? throw ApiException::notFound('این مشتری');
            }
        }
        if ($user->trashed()) {
            $user->restore();
        }
        // مشتری‌ای که به تلگرام وصل شده، نام و تلفن تأییدشده خودش را نگه می‌دارد
        if ($user->telegram_id === null && $values !== []) {
            $user->fill($values)->isDirty() && $user->save();
        }
        if (! $user->is_active) {
            throw new ApiException('این مشتری در پنل مسدود شده است.', 'customer_blocked', 403);
        }

        return $user->setRelation('bot', $bot);
    }

    public function findCustomer(ApiContext $api, string $id): User
    {
        return User::query()->where('bot_id', $api->bot()->id)->where('external_id', $id)->first()?->setRelation('bot', $api->bot()) ?? throw ApiException::notFound('این مشتری');
    }

    /** @return Builder<Service> فقط سرویس‌هایی که به این کلید مربوط‌اند */
    public function services(ApiContext $api, ?string $customer = null): Builder
    {
        $reseller = $api->reseller();

        return Service::query()->with('server.location', 'product', 'user.bot')->where('bot_id', $api->bot()->id)
            ->when($reseller !== null, fn (Builder $q) => $q->where('user_id', $reseller?->id), fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $customer !== null ? $u->where('external_id', $customer) : $u->whereNotNull('external_id')));
    }

    public function service(ApiContext $api, int $id): Service
    {
        return $this->services($api)->find($id) ?? throw ApiException::notFound('این سرویس');
    }

    public function order(ApiContext $api, string $ref): ?Order
    {
        return Order::query()->with('user.bot', 'product', 'service', 'coupon')->where('bot_id', $api->bot()->id)->where('external_ref', $this->stored($api, $ref))->first();
    }

    /** شماره سفارش سایت بدون پیشوند داخلی. */
    public static function ref(Order $order): ?string
    {
        return $order->external_ref !== null ? (string) preg_replace('/^u\d+:/', '', $order->external_ref) : null;
    }

    /**
     * ثبت، پرداخت و تحویل. اگر همین شماره قبلاً ثبت شده باشد، همان سفارش ادامه داده می‌شود.
     *
     * @param  array<string,mixed>  $input  ref، type، product_id، service_id، customer، amount و گزینه‌های سفارش
     * @return array{0:Order, 1:bool} سفارش و اینکه همین حالا ساخته شد یا از قبل بود
     */
    public function place(ApiContext $api, array $input): array
    {
        $reseller = $api->reseller();
        $order = $this->order($api, (string) $input['ref']);
        $refunded = 0;
        if ($order !== null && $this->canRetry($order)) {
            // سفارش قبلی با همین شماره انجام نشده و پولش برنگشته یا برگشته؛ همان شماره به سفارش تازه داده می‌شود
            $refunded = $order->status === OrderStatus::Refunded ? $order->total : 0;
            $order->update(['external_ref' => null, 'payload' => [...($order->payload ?? []), 'replaced_ref' => $order->external_ref]]);
            $order = null;
        }
        $created = $order === null;
        if ($order === null) {
            $user = $reseller ?? $this->buyer($api, $input);
            try {
                $order = DB::transaction(function () use ($api, $user, $input): Order {
                    $order = $this->make($api, $user, $input)->setRelation('user', $user);
                    $order->update(['external_ref' => $this->stored($api, (string) $input['ref'])]);

                    return $order;
                });
            } catch (UniqueConstraintViolationException) {
                $created = false; // دو درخواست همزمان با یک شماره
                $order = $this->order($api, (string) $input['ref']) ?? throw ApiException::notFound('این سفارش');
            }
        }
        if ($order->status === OrderStatus::Pending) {
            $reseller !== null ? $this->payFromWallet($order) : $this->collect($order, isset($input['amount']) ? (int) $input['amount'] : null, $refunded);
        }

        return [$order->refresh()->load('user.bot', 'product', 'service', 'coupon'), $created];
    }

    /**
     * سرویس همین حالا ساخته می‌شود تا لینک در همان پاسخ برسد. اگر کارگر صف زودتر شروع کرده باشد،
     * کمی منتظر نتیجه‌اش می‌مانیم؛ خطای پنل هم با تلاش‌های بعدی صف جبران می‌شود.
     */
    public function deliver(Order $order, int $wait): Order
    {
        $deadline = microtime(true) + $wait;
        for ($first = true; in_array($order->status, [OrderStatus::Paid, OrderStatus::Processing], true); $first = false) {
            if (! $first && (microtime(true) >= $deadline || $order->error !== null)) {
                break;
            }
            try {
                $first ? $this->orders->fulfil($order) : usleep(400000);
            } catch (Throwable $e) {
                report($e);
            }
            $order->refresh();
        }

        return $order->load('user.bot', 'product', 'service', 'coupon');
    }

    /** لینکی که مشتری سایت با آن وارد ربات می‌شود و همه سرویس‌هایش را همان‌جا می‌بیند. */
    public static function botLink(User $user): ?string
    {
        return $user->telegram_id === null && $user->external_id !== null ? $user->bot->link('web_'.$user->id.'_'.self::signature($user)) : null;
    }

    /** حساب سایت را به حساب تلگرام وصل می‌کند؛ سرویس‌ها، سفارش‌ها و موجودی یکی می‌شوند. */
    public function claim(User $user, string $code): bool
    {
        [$id, $signature] = array_pad(explode('_', $code, 2), 2, '');
        $web = User::query()->where('bot_id', $user->bot_id)->whereNull('telegram_id')->whereNotNull('external_id')->find((int) $id);
        if ($web === null || ! $web->is_active || $web->id === $user->id || ! hash_equals(self::signature($web), $signature)) {
            return false;
        }
        if ($user->external_id !== null) {
            throw new ApiException('این حساب تلگرام قبلاً به یک حساب دیگر سایت وصل شده است.', 'already_linked');
        }
        DB::transaction(function () use ($user, $web): void {
            User::query()->whereKey([$user->id, $web->id])->orderBy('id')->lockForUpdate()->get();
            $web->refresh();
            foreach ([Service::class, Order::class, Payment::class, AppAccount::class, Ticket::class, CouponUsage::class] as $model) {
                $model::query()->where('user_id', $web->id)->toBase()->update(['user_id' => $user->id]);
            }
            if ($web->balance > 0) {
                $this->wallet->apply($web, TxType::TransferOut, -$web->balance, 'اتصال به حساب تلگرام', "link:{$web->id}:out", $user);
                $this->wallet->apply($user, TxType::TransferIn, abs((int) $web->transactions()->where('idempotency_key', "link:{$web->id}:out")->value('amount')), 'موجودی حساب سایت', "link:{$web->id}:in", $web);
            }
            $external = $web->external_id;
            $web->forceFill(['external_id' => null])->save();
            $web->delete();
            $user->forceFill(['external_id' => $external, 'phone' => $user->phone ?? $web->phone, 'test_used_at' => $user->test_used_at ?? $web->test_used_at])->save();
        });

        return true;
    }

    /** @param array<string,mixed> $input */
    private function buyer(ApiContext $api, array $input): User
    {
        if (! empty($input['customer'])) {
            return $this->customer($api, $input['customer']);
        }
        if (! empty($input['service_id'])) {
            return $this->service($api, (int) $input['service_id'])->user;
        }
        throw new ApiException('شناسه مشتری سایت را در customer.id بفرستید.', 'customer_required');
    }

    /** @param array<string,mixed> $input */
    private function make(ApiContext $api, User $user, array $input): Order
    {
        $type = OrderType::from((string) ($input['type'] ?? 'new'));
        if ($type === OrderType::New) {
            return $this->checkout->buy($user, $input);
        }
        $service = $this->service($api, (int) $input['service_id']);
        if ($service->user_id !== $user->id) {
            throw ApiException::notFound('این سرویس برای این مشتری');
        }

        return $type === OrderType::Renew ? $this->checkout->renew($user, $service, $input) : $this->checkout->addon($user, $service, $type->value, $input);
    }

    private function payFromWallet(Order $order): void
    {
        $due = $this->orders->due($order);
        if ($due > 0) {
            // سفارش باز می‌ماند؛ بعد از شارژ، تکرار همین درخواست آن را کامل می‌کند
            throw new ApiException('موجودی کیف پول نمایندگی کافی نیست. '.Fa::money($due).' کم دارید.', 'insufficient_balance', 402, ['missing' => $due, 'balance' => $order->user->balance]);
        }
        $this->orders->pay($order);
    }

    /** پولی که سایت گرفته، مثل هر پرداخت دیگری ثبت می‌شود تا گزارش‌ها و دفتر کل کامل بمانند. */
    private function collect(Order $order, ?int $amount, int $refunded): void
    {
        if ($amount !== null && $amount !== $order->total) {
            $order->update(['subtotal' => max($order->subtotal, $amount), 'discount' => max(0, $order->subtotal - $amount), 'total' => $amount, 'lines' => [['label' => 'قیمت سایت', 'amount' => $amount]]]);
        }
        // پولی که از تلاش ناموفق قبلیِ همین شماره در کیف پول مشتری مانده، دوباره دریافت حساب نمی‌شود
        $due = max(0, $order->total - min($refunded, max(0, (int) $order->user->fresh()?->balance)));
        $payment = DB::transaction(function () use ($order, $due): ?Payment {
            $payment = null;
            if ($due > 0) {
                $payment = Payment::query()->create(['bot_id' => $order->bot_id, 'user_id' => $order->user_id, 'order_id' => $order->id, 'gateway' => 'api', 'status' => PaymentStatus::Paid, 'amount' => $due, 'fee' => 0, 'payable_rial' => $due * 10, 'reference' => Str::limit((string) self::ref($order), 95, ''), 'paid_at' => now()]);
                $this->wallet->apply($order->user, TxType::Deposit, $due, 'پرداخت در سایت، سفارش '.self::ref($order), "payment:{$payment->id}", $payment);
            }
            $this->orders->pay($order);

            return $payment;
        });
        $payment !== null && $this->hooks->fire('payment.paid', $payment);
    }

    private function canRetry(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Expired, OrderStatus::Cancelled], true) || ($order->status === OrderStatus::Refunded && $order->completed_at === null);
    }

    /** نمایندگان یک ربات شماره‌های یکدیگر را نمی‌بینند و با هم تداخل ندارند. */
    private function stored(ApiContext $api, string $ref): string
    {
        return ($api->key->user_id !== null ? 'u'.$api->key->user_id.':' : '').$ref;
    }

    private static function signature(User $user): string
    {
        return substr(hash_hmac('sha256', 'web-link:'.$user->id.':'.$user->external_id, (string) config('app.key')), 0, self::LINK_LENGTH);
    }
}
