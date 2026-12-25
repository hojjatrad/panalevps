<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Http\Controllers\Api\Client\FileController;
use App\Models\Category;
use App\Models\Faq;
use App\Models\Location;
use App\Models\Notice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\Tutorial;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Orders\Checkout;
use App\Services\Orders\InvoicePdf;
use App\Services\Orders\PricingService;
use App\Services\Vpn\SelfCare;
use App\Services\Vpn\ServerPicker;
use App\Services\Vpn\ServiceManager;
use App\Vpn\Support\ConfigInfo;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * شکل پاسخ‌های Client API. فقط فیلدهایی که اینجا نوشته شده بیرون می‌رود؛ پس ستون تازه یک جدول ناخواسته فاش نمی‌شود.
 * مبلغ‌ها تومان، حجم‌ها بایت و زمان‌ها ISO-8601 هستند.
 */
final class ClientPresenter
{
    public function __construct(private readonly PricingService $pricing, private readonly SelfCare $care, private readonly ServiceManager $services, private readonly ServerPicker $picker, private readonly Checkout $checkout) {}

    /** @return array<string,mixed> */
    public function user(User $user): array
    {
        return [
            'id' => $user->uuid, 'name' => $user->displayName(), 'username' => $user->username, 'telegram_id' => $user->telegram_id !== null ? (string) $user->telegram_id : null, 'phone' => $user->phone,
            'balance' => $user->balance, 'credit' => $user->credit_limit, 'points' => $user->points, 'reseller' => $this->pricing->resellerOf($user) !== null, 'joined_at' => self::time($user->created_at),
        ];
    }

    /** @return array<string,mixed> */
    public function service(Service $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'status' => $s->status->value, 'status_label' => $s->status->label(), 'is_active' => $s->is_active, 'is_test' => $s->is_test, 'auto_renew' => $s->auto_renew, 'username' => $s->panel_username,
            'disabled_by_support' => $s->disabled_by === 'admin', 'product' => $s->product !== null ? ['id' => $s->product->id, 'name' => $s->product->name] : null, 'location' => self::location($s->server?->location),
            'usage' => ['used' => $s->used_bytes, 'total' => $s->volume_bytes, 'remaining' => $s->remainingBytes(), 'percent' => $s->usagePercent()],
            'time' => ['days' => $s->days, 'starts_at' => self::time($s->starts_at), 'expires_at' => self::time($s->expires_at), 'days_left' => $s->daysLeft(), 'percent' => $s->timePercent()],
            'device_limit' => $s->device_limit, 'online' => $s->online_at?->gt(now()->subMinutes(3)) ?? false, 'online_at' => self::time($s->online_at), 'synced_at' => self::time($s->synced_at),
        ];
    }

    /** @return array<string,mixed> */
    public function serviceDetail(Service $s): array
    {
        $live = in_array($s->status->value, ['active', 'on_hold'], true);

        return [...$this->service($s), 'subscription_url' => $live ? $this->services->publicLink($s) : null, 'can' => $this->care->abilities($s)];
    }

    /** @return list<array<string,mixed>> */
    public function configs(Service $s): array
    {
        return array_values(array_map(function (string $config): array {
            $info = ConfigInfo::of($config);

            return ['type' => $info['type'], 'name' => $info['name'], 'config' => $config, 'host' => $info['host'], 'port' => $info['port'], 'is_file' => str_contains($config, "\n")];
        }, $s->links ?? []));
    }

    /** @return array<string,mixed> */
    public function product(User $user, Product $p, bool $withLocations = false): array
    {
        [$price] = $p->type === 'custom' ? [0] : $this->pricing->unitPrice($user, $p);
        $c = $p->custom ?? [];

        return [
            'id' => $p->id, 'category_id' => $p->category_id, 'type' => $p->type, 'name' => $p->name, 'description' => $p->description, 'volume' => $p->volume_bytes, 'days' => $p->days, 'device_limit' => $p->device_limit,
            'price' => $price, 'old_price' => $p->type !== 'custom' && $price < $p->price ? $p->price : null, 'sale_ends_at' => $p->type !== 'custom' && $p->onSale() ? self::time($p->sale_until) : null, 'stock' => $p->stock,
            'custom' => $p->type === 'custom' ? ['gb_price' => (int) ($c['gb_price'] ?? 0), 'day_price' => (int) ($c['day_price'] ?? 0), 'min_gb' => max(1, (int) ($c['min_gb'] ?? 1)), 'max_gb' => (int) ($c['max_gb'] ?? 500), 'min_days' => max(1, (int) ($c['min_days'] ?? 30)), 'max_days' => (int) ($c['max_days'] ?? 365)] : null,
            'quantity_discounts' => array_values(array_map(fn (array $d): array => ['min' => (int) ($d['min'] ?? 0), 'percent' => (int) ($d['percent'] ?? 0)], (array) ($p->quantity_discounts ?? []))),
        ] + ($withLocations ? ['locations' => setting('shop.choose_location', true) ? $this->picker->locations($p, $user->bot)->map(fn (Location $l): array => ['id' => $l->id, ...(array) self::location($l)])->all() : []] : []);
    }

    /** @return array<string,mixed> */
    public function category(Category $c): array
    {
        return ['id' => $c->id, 'parent_id' => $c->parent_id, 'brand_id' => $c->brand_id, 'name' => $c->name, 'emoji' => $c->emoji, 'description' => $c->description];
    }

    /** @return array<string,mixed> */
    public function order(Order $o): array
    {
        return [
            'id' => $o->id, 'code' => $o->code, 'type' => $o->type->value, 'title' => $o->title(), 'status' => $o->status->value, 'status_label' => $o->status->label(), 'quantity' => $o->quantity,
            'subtotal' => $o->subtotal, 'discount' => $o->discount, 'total' => $o->total, 'lines' => $o->lines ?? [], 'coupon' => $o->coupon_id !== null ? $o->coupon?->code : null, 'accepts_coupon' => $o->type->acceptsCoupon(),
            'service_id' => $o->service_id, 'has_invoice' => app(InvoicePdf::class)->available($o), 'created_at' => self::time($o->created_at), 'expires_at' => self::time($o->expires_at), 'paid_at' => self::time($o->paid_at),
        ];
    }

    /**
     * سفارش همراه مبلغ قابل پرداخت و روش‌هایی که همین حالا برای آن کار می‌کنند.
     *
     * @return array<string,mixed>
     */
    public function checkout(Order $o, bool $wallet): array
    {
        $open = $o->status->value === 'pending';
        $due = $open ? $this->checkout->due($o, $wallet) : 0;

        return [...$this->order($o), 'due' => $due, 'pay_from_wallet' => $open && $wallet && $due === 0, 'methods' => $open ? $this->checkout->methods($o, $wallet)->map(fn (PaymentMethod $m): array => self::method($m, $due))->all() : []];
    }

    /** @return array<string,mixed> */
    public static function method(PaymentMethod $m, int $amount): array
    {
        return ['id' => $m->id, 'gateway' => $m->gateway, 'title' => $m->title, 'emoji' => $m->emoji, 'fee' => $m->feeFor($amount), 'min' => $m->min_amount, 'max' => $m->max_amount];
    }

    /** @return array<string,mixed> */
    public function payment(Payment $p, ?string $message = null): array
    {
        return [
            'id' => $p->id, 'order_id' => $p->order_id, 'gateway' => $p->gateway, 'title' => $p->method->title ?? $p->gateway, 'status' => $p->status->value, 'status_label' => $p->status->label(), 'amount' => $p->amount, 'fee' => $p->fee, 'payable_rial' => $p->payable_rial,
            'reference' => $p->reference ?? $p->txid, 'message' => $message, 'instructions' => $p->method?->instructions, 'expires_at' => self::time($p->expires_at), 'paid_at' => self::time($p->paid_at), 'created_at' => self::time($p->created_at),
            'action' => $p->status->isOpen() ? self::action($p) : null,
        ];
    }

    /**
     * کاری که کاربر برای پرداخت باید انجام دهد؛ کلیدهای داخلی درگاه به برنامه داده نمی‌شود.
     *
     * @return array<string,mixed>
     */
    private static function action(Payment $p): array
    {
        $start = $p->meta['start'] ?? [];
        $data = (array) ($start['data'] ?? []);

        return match ((string) ($start['type'] ?? '')) {
            'card' => ['type' => 'card', 'number' => (string) $data['number'], 'holder' => (string) $data['holder'], 'bank' => $data['bank'] ?? null, 'receipt_sent' => $p->receipt !== null],
            'crypto' => ['type' => 'crypto', 'address' => (string) $data['address'], 'amount' => (string) $data['amount'], 'currency' => (string) $data['currency'], 'network' => (string) $data['network'], 'memo' => $data['memo'] ?? null, 'needs_txid' => ! empty($data['ask_txid'])],
            // فرم‌های POST بانک از صفحه واسط خودمان ارسال می‌شوند
            'form' => ['type' => 'redirect', 'url' => route('payment.go', ['payment' => $p->uuid])],
            'invoice' => ['type' => 'telegram_invoice', 'url' => $p->meta['invoice_link'] ?? null],
            default => ['type' => 'redirect', 'url' => (string) ($start['url'] ?? '')],
        };
    }

    /** @return array<string,mixed> */
    public static function transaction(WalletTransaction $t): array
    {
        return ['id' => $t->id, 'type' => $t->type->value, 'type_label' => $t->type->label(), 'amount' => $t->amount, 'balance_after' => $t->balance_after, 'description' => $t->description, 'created_at' => self::time($t->created_at)];
    }

    /** @return array<string,mixed> */
    public static function ticket(Ticket $t): array
    {
        return ['id' => $t->id, 'subject' => $t->subject, 'status' => $t->status, 'status_label' => Ticket::STATUSES[$t->status], 'department' => $t->department?->name, 'rating' => $t->rating, 'updated_at' => self::time($t->last_reply_at), 'created_at' => self::time($t->created_at)];
    }

    /** @return array<string,mixed> */
    public static function message(TicketMessage $m): array
    {
        return ['id' => $m->id, 'from' => $m->sender === 'admin' ? 'support' : 'user', 'body' => $m->body, 'file' => $m->file_id !== null || $m->file_path !== null ? ['type' => $m->file_type, 'url' => FileController::link('attachment', $m->id)] : null, 'created_at' => self::time($m->created_at)];
    }

    /** @return array<string,mixed> */
    public static function notice(Notice $n): array
    {
        return ['id' => $n->id, 'title' => $n->title, 'body' => $n->body, 'level' => $n->level, 'created_at' => self::time($n->active_from ?? $n->created_at)];
    }

    /** @return array<string,mixed> */
    public static function tutorial(Tutorial $t): array
    {
        $media = (string) $t->media;

        return ['id' => $t->id, 'os' => $t->os, 'title' => $t->title, 'html' => $t->body, 'links' => array_values(array_filter((array) $t->links, fn ($l): bool => is_array($l) && ! empty($l['url']))), 'media' => str_starts_with($media, 'uploads/') ? ['type' => $t->media_type, 'url' => route('media', ['path' => substr($media, 8)])] : null];
    }

    /** @return array<string,mixed> */
    public static function faq(Faq $f): array
    {
        return ['id' => $f->id, 'question' => $f->question, 'html' => $f->answer];
    }

    /** @return array{name:string, country:?string}|null */
    public static function location(?Location $l): ?array
    {
        return $l !== null ? ['name' => $l->name, 'country' => $l->country] : null;
    }

    public static function time(?DateTimeInterface $date): ?string
    {
        return $date !== null ? CarbonImmutable::instance($date)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
