<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Core\Support\Fa;
use App\Enums\OrderType;
use App\Exceptions\ShopException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Payments\PaymentStart;
use App\Services\Vpn\SelfCare;
use App\Services\Vpn\ServiceManager;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** ثبت و پرداخت سفارش مشتری با همان قانون‌های ربات؛ برای مینی‌اپ، نرم‌افزار اختصاصی و API. */
final class Checkout
{
    public function __construct(private readonly OrderService $orders, private readonly PaymentService $payments, private readonly PricingService $pricing, private readonly Storefront $shop, private readonly SelfCare $care, private readonly ServiceManager $services) {}

    /** @param array<string,mixed> $input product_id، location_id، quantity، gb، days، coupon */
    public function buy(User $user, array $input): Order
    {
        [$product, $clean] = $this->selection($user, $input);

        return $this->orders->buy($user, $product, $clean);
    }

    /**
     * قیمت انتخاب کاربر پیش از ثبت سفارش؛ با همان قانون‌های سفارش واقعی.
     *
     * @param  array<string,mixed>  $input
     */
    public function quote(User $user, array $input): Quote
    {
        [$product, $clean] = $this->selection($user, $input);

        return $this->pricing->product($user, $product, $clean);
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{0:Product, 1:array<string,mixed>}
     */
    private function selection(User $user, array $input): array
    {
        $product = $this->shop->product($user, (int) ($input['product_id'] ?? 0)) ?? throw new ShopException(bt('shop.product_gone'));
        $clean = array_filter([
            'quantity' => in_array($product->type, ['custom', 'test'], true) ? 1 : max(1, min(50, (int) ($input['quantity'] ?? 1))),
            'location_id' => (int) ($input['location_id'] ?? 0), 'coupon' => $this->code($input), 'name' => trim(Str::limit((string) ($input['name'] ?? ''), 40, '')),
        ]);

        return [$product, $clean + ($product->type === 'custom' ? $this->custom($product->custom ?? [], $input) : [])];
    }

    /** @param array<string,mixed> $input */
    public function renew(User $user, Service $service, array $input): Order
    {
        $this->care->abilities($service)['renew'] || throw new ShopException(bt('service.not_allowed'));
        $product = $this->shop->renewalPlans($user, $service)->firstWhere('id', (int) ($input['product_id'] ?? $service->product_id)) ?? throw new ShopException(bt('service.no_plan'));

        return $this->orders->renew($user, $service, $product, array_filter(['coupon' => $this->code($input)]));
    }

    /** @param array<string,mixed> $input */
    public function addon(User $user, Service $service, string $kind, array $input): Order
    {
        $units = (int) ($input['units'] ?? 0);
        if ($units < 1 || $units > ($kind === 'volume' ? 5000 : 3650)) {
            throw new ShopException(bt('service.bad_units'));
        }
        $this->care->abilities($service)[$kind === 'volume' ? 'volume' : 'days'] || throw new ShopException(bt('service.not_allowed'));

        return $this->orders->addon($user, $service, $kind, $units, $this->code($input));
    }

    public function move(User $user, Service $service, int $serverId): Order
    {
        $this->care->abilities($service)['location'] || throw new ShopException(bt('service.not_allowed'));
        $server = $this->services->serverFor($service, $serverId);
        if ($server->id === $service->server_id) {
            throw new ShopException(bt('service.no_location'));
        }

        return $this->orders->create($user, OrderType::Location, $this->pricing->location($user, $server->location->name ?? $server->name), ['server_id' => $server->id], $service->product, $service);
    }

    /** مبلغی که باید از درگاه پرداخت شود. وقتی کیف پول در دسترس نیست (ورود با حساب یک سرویس)، کل مبلغ است. */
    public function due(Order $order, bool $wallet = true): int
    {
        return $wallet ? $this->orders->due($order) : $order->total;
    }

    /** @return Collection<int, PaymentMethod> */
    public function methods(Order $order, bool $wallet = true): Collection
    {
        $due = $this->due($order, $wallet);

        return $due > 0 ? $this->payments->methodsFor($order->user, $due, $order->product_id) : collect();
    }

    public function payFromWallet(Order $order): Order
    {
        if ($this->orders->due($order) > 0) {
            throw new ShopException(bt('order.not_enough'));
        }

        return $this->orders->pay($order);
    }

    /** @return array{0:Payment, 1:PaymentStart} */
    public function payWith(Order $order, int $methodId, bool $wallet = true): array
    {
        $method = $this->methods($order, $wallet)->firstWhere('id', $methodId) ?? throw new ShopException(bt('payment.method_gone'));

        return $this->begin($order->user, $method, $this->due($order, $wallet), $order);
    }

    /** @return array{0:Payment, 1:PaymentStart} */
    public function topUp(User $user, int $amount, int $methodId): array
    {
        self::assertAmount($amount);
        $method = $this->payments->methodsFor($user, $amount)->firstWhere('id', $methodId) ?? throw new ShopException(bt('payment.method_gone'));

        return $this->begin($user, $method, $amount);
    }

    /** @return array{0:Payment, 1:PaymentStart} */
    private function begin(User $user, PaymentMethod $method, int $amount, ?Order $order = null): array
    {
        [$payment, $start] = $this->payments->start($user, $method, $amount, $order);
        if ($start->type === 'invoice') {
            // پرداخت با ستاره بیرون از چت ربات فقط با لینک فاکتور تلگرام ممکن است
            try {
                $payment->remember(['invoice_link' => (string) TelegramClient::for($user->bot)->call('createInvoiceLink', $start->data)]);
            } catch (TelegramException $e) {
                report($e);
                throw new ShopException('پرداخت با ستاره الان در دسترس نیست. روش دیگری را انتخاب کنید.');
            }
        }

        return [$payment, $start];
    }

    public static function assertAmount(int $amount): void
    {
        [$min, $max] = [(int) setting('wallet.min', 10000), (int) setting('wallet.max', 50000000)];
        if ($amount < $min || $amount > $max) {
            throw new ShopException(bt('wallet.bad_amount', ['min' => Fa::money($min), 'max' => Fa::money($max)]));
        }
    }

    /**
     * @param  array<string,mixed>  $limits
     * @param  array<string,mixed>  $input
     * @return array{gb:int, days:int}
     */
    private function custom(array $limits, array $input): array
    {
        [$gb, $days] = [(int) ($input['gb'] ?? 0), (int) ($input['days'] ?? 0)];
        if ($gb < max(1, (int) ($limits['min_gb'] ?? 1)) || $gb > (int) ($limits['max_gb'] ?? 500)) {
            throw new ShopException(bt('shop.bad_gb'));
        }
        if ($days < max(1, (int) ($limits['min_days'] ?? 30)) || $days > (int) ($limits['max_days'] ?? 365)) {
            throw new ShopException(bt('shop.bad_days'));
        }

        return ['gb' => $gb, 'days' => $days];
    }

    /** @param array<string,mixed> $input */
    private function code(array $input): ?string
    {
        $code = Fa::normalize((string) ($input['coupon'] ?? ''));

        return $code !== '' ? $code : null;
    }
}
