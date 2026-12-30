<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Core\Hooks\Hooks;
use App\Core\Settings\Settings;
use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerOffer;
use App\Models\User;
use App\Services\RateService;
use App\Services\Resellers\ResellerOffers;
use Illuminate\Database\Eloquent\Builder;

/** تمام محاسبه قیمت همین‌جاست تا ربات، API و مینی‌اپ همیشه یک عدد بدهند. */
final class PricingService
{
    /** @var array<int, Reseller|false> */
    private array $resellers = [];

    public function __construct(private readonly RateService $rates, private readonly Hooks $hooks, private readonly Settings $settings) {}

    /** @param array{gb?:int|float,days?:int,quantity?:int,coupon?:?string} $input */
    public function product(User $user, Product $product, array $input = []): Quote
    {
        $quantity = max(1, min(100, (int) ($input['quantity'] ?? 1)));
        [$unit, $lines] = $this->unitPrice($user, $product, $input);
        $subtotal = $unit * $quantity;
        if ($quantity > 1) {
            $lines[] = ['label' => 'تعداد '.Fa::digits($quantity), 'amount' => $subtotal];
        }
        $discount = 0;
        $percent = $this->quantityPercent($product, $quantity);
        if ($percent > 0) {
            $discount = intdiv($subtotal * $percent, 100);
            $lines[] = ['label' => 'تخفیف تعداد '.Fa::digits($percent).'٪', 'amount' => -$discount];
        }

        return $this->finish($user, $product, $subtotal, $discount, $lines, $input['coupon'] ?? null, $this->wholesale($user->bot, $product, $input) * $quantity);
    }

    /** قیمت حجم یا زمان اضافه برای سرویس موجود. */
    public function addon(User $user, string $kind, int $units, ?Product $product = null, ?string $coupon = null): Quote
    {
        $setting = $kind === 'volume' ? 'services.gb_price' : 'services.day_price';
        $price = (int) ($product?->option($kind === 'volume' ? 'gb_price' : 'day_price') ?: setting($setting, 0, $user->bot_id));
        if ($price < 1 || $units < 1) {
            throw new ShopException('این گزینه در حال حاضر فعال نیست.');
        }
        $label = $kind === 'volume' ? Fa::digits($units).' گیگابایت حجم اضافه' : Fa::digits($units).' روز زمان اضافه';
        $reseller = $this->resellerOf($user);
        $total = $price * $units;
        $lines = [['label' => $label, 'amount' => $total]];
        $discount = 0;
        if ($reseller !== null && ($percent = (float) $reseller->tier?->discount_percent) > 0) {
            $discount = (int) floor($total * $percent / 100);
            $lines[] = ['label' => 'تخفیف نمایندگی', 'amount' => -$discount];
        }

        return $this->finish($user, $product, $total, $discount, $lines, $coupon, $this->addonCost($user->bot, $setting, $kind === 'volume' ? 'gb_price' : 'day_price', $units, $product));
    }

    /** تغییر لوکیشن با قیمت ربات کاربر؛ هزینه عمده با قیمت مجموعه اصلی. */
    public function location(User $user, string $name): Quote
    {
        $price = (int) setting('services.location_price', 0, $user->bot_id);
        $cost = $user->bot->isReseller() ? $this->wholesaleOf($user->bot, (int) $this->settings->global('services.location_price', 0)) : 0;

        return new Quote($price, 0, $price, [['label' => 'تغییر لوکیشن به '.$name, 'amount' => $price]], null, $cost);
    }

    /**
     * سرویس رایگان از طرف مدیر. در ربات نماینده، هزینه عمده از کیف پول خود نماینده کم می‌شود.
     *
     * @param  array<string,mixed>  $input
     */
    public function gift(User $user, Product $product, string $by, array $input = []): Quote
    {
        return new Quote(0, 0, 0, [['label' => $product->name.' (هدیه '.$by.')', 'amount' => 0]], null, $this->wholesale($user->bot, $product, $input));
    }

    /** هزینه عمده حجم و زمان اضافه از قیمت مجموعه اصلی حساب می‌شود، نه قیمتی که نماینده در ربات خودش گذاشته است. */
    private function addonCost(Bot $bot, string $setting, string $option, int $units, ?Product $product): int
    {
        if (! $bot->isReseller()) {
            return 0;
        }
        $base = (int) ($product?->option($option) ?: $this->settings->global($setting, 0));
        if ($base < 1) {
            throw new ShopException('این گزینه در حال حاضر فعال نیست.');
        }

        return $this->wholesaleOf($bot, $base * $units);
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{0:int,1:list<array{label:string,amount:int}>}
     */
    public function unitPrice(User $user, Product $product, array $input = []): array
    {
        $reseller = $this->resellerOf($user);
        // قیمت فروش نماینده‌ی صاحب ربات؛ محصول ادمین بدون قیمت در این ربات قابل خرید نیست
        $botReseller = $this->botReseller($user->bot_id);
        $offer = $this->offerPrice($user->bot_id, $botReseller, $product);
        if ($botReseller !== null && $product->owner_reseller_id === null && $offer === null) {
            throw new ShopException('این محصول در این ربات قیمت ندارد.');
        }
        $base = $offer ?? $this->basePrice($product, $input, $user->bot_id, $reseller?->tier_id);
        $lines = [['label' => $product->name, 'amount' => $base['price']]];
        $price = $base['price'];
        if ($product->type !== 'custom' && $product->onSale() && ! $base['override']) {
            $lines[] = ['label' => 'تخفیف ویژه', 'amount' => $product->sale_price - $price];
            $price = (int) $product->sale_price;
        }
        // محصول نماینده را خود نماینده قیمت‌گذاری می‌کند؛ تخفیف سطح مدیر روی آن اعمال نمی‌شود
        if ($reseller !== null && ! $base['tier'] && $product->owner_reseller_id === null && ($percent = (float) $reseller->tier?->discount_percent) > 0) {
            $cut = (int) floor($price * $percent / 100);
            $lines[] = ['label' => 'تخفیف نمایندگی '.Fa::digits(rtrim(rtrim(number_format($percent, 2), '0'), '.')).'٪', 'amount' => -$cut];
            $price -= $cut;
        }
        $price = (int) $this->hooks->filter('price.unit', $price, $user, $product);

        return [max(0, $price), $lines];
    }

    public function checkCoupon(User $user, string $code, int $amount, ?Product $product): Coupon
    {
        $coupon = Coupon::query()->active()->forBot($user->bot_id)->where('code', mb_strtoupper(trim($code)))->orderByDesc('bot_id')->first() ?? throw new ShopException('کد تخفیف معتبر نیست یا زمان آن گذشته است.');
        if ($coupon->user_id !== null && $coupon->user_id !== $user->id) {
            throw new ShopException('این کد تخفیف برای حساب شما نیست.');
        }
        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            throw new ShopException('ظرفیت این کد تخفیف تمام شده است.');
        }
        if ($coupon->per_user_limit > 0 && $coupon->usages()->where('user_id', $user->id)->count() >= $coupon->per_user_limit) {
            throw new ShopException('شما قبلاً از این کد استفاده کرده‌اید.');
        }
        if ($amount < $coupon->min_order) {
            throw new ShopException('این کد برای خرید بالای '.Fa::money($coupon->min_order).' است.');
        }
        if (! empty($coupon->product_ids) && ! in_array($product?->id, array_map('intval', $coupon->product_ids), true)) {
            throw new ShopException('این کد برای این محصول نیست.');
        }
        if ($coupon->first_purchase_only && Order::query()->where('user_id', $user->id)->whereIn('status', [OrderStatus::Paid, OrderStatus::Processing, OrderStatus::Completed])->where('total', '>', 0)->exists()) {
            throw new ShopException('این کد فقط برای اولین خرید است.');
        }
        $isReseller = $this->resellerOf($user) !== null;
        if (($coupon->audience === 'reseller' && ! $isReseller) || ($coupon->audience === 'user' && $isReseller)) {
            throw new ShopException('این کد برای نوع حساب شما نیست.');
        }

        return $coupon;
    }

    public function resellerOf(User $user): ?Reseller
    {
        $this->resellers[$user->id] ??= Reseller::query()->with('tier')->active()->where('user_id', $user->id)->first() ?? false;

        return $this->resellers[$user->id] ?: null;
    }

    /**
     * هزینه عمده‌ای که صاحب ربات نمایندگی بابت این فروش می‌پردازد.
     *
     * @param  array<string,mixed>  $input
     */
    public function wholesale(Bot $bot, Product $product, array $input = []): int
    {
        if (! $bot->isReseller() || $bot->reseller_id === null) {
            return $product->cost;
        }
        // محصول خود نماینده: کیف پولش با قیمت پایه‌ای کم می‌شود که مدیر تعیین کرده
        if ($product->owner_reseller_id !== null && $product->owner_reseller_id === $bot->reseller_id) {
            return (int) $product->cost;
        }
        $reseller = Reseller::query()->find($bot->reseller_id);
        // محصول کلاس‌دار: کیف پول نماینده با قیمت پایه‌ی کلاس او (حجم × هر گیگ) کم می‌شود
        if ($product->product_class_id !== null) {
            $volume = $product->type === 'custom' ? (int) round((float) ($input['gb'] ?? 0) * 1024 ** 3) : (int) $product->volume_bytes;
            $cost = $reseller?->baseCost($volume, (int) $product->product_class_id);
            if ($cost === null) {
                throw new ShopException('قیمت پایه‌ی این محصول برای نماینده تعیین نشده است.');
            }

            return $cost;
        }
        // کیف پول نماینده با قیمت پایه محصول کم می‌شود؛ تخفیف سطح فقط روی قیمت فروش خود نماینده اثر دارد
        return $this->basePrice($product, $input, null, $reseller?->tier_id)['price'];
    }

    /** قیمت فروش نماینده در ربات او برای محصول ادمین؛ محصول خود نماینده از قیمت خودش استفاده می‌کند. @return array{price:int,override:bool,tier:bool}|null */
    /** نماینده‌ی صاحب ربات؛ null یعنی ربات اصلی است. */
    private function botReseller(?int $botId): ?Reseller
    {
        $resellerId = $botId === null ? null : Bot::query()->whereKey($botId)->value('reseller_id');

        return $resellerId === null ? null : Reseller::query()->find($resellerId);
    }

    /** قیمت فروش نماینده در ربات او برای محصول ادمین؛ null یعنی محصول در این ربات قیمت ندارد. */
    private function offerPrice(?int $botId, ?Reseller $reseller, Product $product): ?array
    {
        if ($botId === null || $reseller === null || $product->owner_reseller_id !== null) {
            return null;
        }
        $offer = ResellerOffer::query()->where('bot_id', $botId)->where('product_id', $product->id)->first();
        $price = app(ResellerOffers::class)->priceFor($reseller, $offer, $product);

        return $price === null ? null : ['price' => $price, 'override' => true, 'tier' => false];
    }

    private function wholesaleOf(Bot $bot, int $amount): int
    {
        if (! $bot->isReseller() || $bot->reseller_id === null) {
            return 0;
        }

        return $amount;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{price:int,override:bool,tier:bool}
     */
    private function basePrice(Product $product, array $input, ?int $botId, ?int $tierId): array
    {
        if ($product->type === 'custom') {
            return ['price' => $this->customPrice($product, (float) ($input['gb'] ?? 0), (int) ($input['days'] ?? 0)), 'override' => false, 'tier' => false];
        }
        // دقیق‌ترین قیمت ثبت‌شده برنده است: ربات و سطح، بعد سطح، بعد ربات
        $overrides = $product->prices()->where(fn (Builder $q) => $q->whereNull('bot_id')->when($botId, fn (Builder $q) => $q->orWhere('bot_id', $botId)))
            ->where(fn (Builder $q) => $q->whereNull('tier_id')->when($tierId, fn (Builder $q) => $q->orWhere('tier_id', $tierId)))->get()
            ->sortByDesc(fn ($p): int => ($p->tier_id !== null ? 2 : 0) + ($p->bot_id !== null ? 1 : 0));
        foreach ($overrides as $row) {
            if ($row->price !== null || $row->price_usd !== null) {
                return ['price' => $row->price_usd !== null ? $this->fromUsd($row->price_usd) : (int) $row->price, 'override' => true, 'tier' => $row->tier_id !== null];
            }
        }

        return ['price' => $product->price_usd !== null && $product->price_usd > 0 ? $this->fromUsd($product->price_usd) : $product->price, 'override' => false, 'tier' => false];
    }

    private function fromUsd(float $usd): int
    {
        $rate = $this->rates->toman('USDT') ?? throw new ShopException('نرخ ارز در دسترس نیست. کمی بعد دوباره تلاش کنید.');

        // گرد به بالا تا هزار تومان؛ round داخلی خطای اعشار شناور را حذف می‌کند تا ۲۷۵٬۰۰۰ به ۲۷۶٬۰۰۰ تبدیل نشود
        return (int) (ceil(round($usd * $rate / 1000, 6)) * 1000);
    }

    private function customPrice(Product $product, float $gb, int $days): int
    {
        $c = $product->custom ?? [];
        [$minGb, $maxGb, $minDays, $maxDays] = [(float) ($c['min_gb'] ?? 1), (float) ($c['max_gb'] ?? 1000), (int) ($c['min_days'] ?? 1), (int) ($c['max_days'] ?? 365)];
        if ($gb < $minGb || $gb > $maxGb) {
            throw new ShopException('حجم باید بین '.Fa::digits($minGb).' تا '.Fa::digits($maxGb).' گیگابایت باشد.');
        }
        if ($days < $minDays || $days > $maxDays) {
            throw new ShopException('زمان باید بین '.Fa::digits($minDays).' تا '.Fa::digits($maxDays).' روز باشد.');
        }

        return (int) round($gb * (int) ($c['gb_price'] ?? 0) + $days * (int) ($c['day_price'] ?? 0)) + $product->price;
    }

    private function quantityPercent(Product $product, int $quantity): int
    {
        $best = 0;
        foreach ($product->quantity_discounts ?? [] as $step) {
            if ($quantity >= (int) ($step['min'] ?? PHP_INT_MAX)) {
                $best = max($best, min(90, (int) ($step['percent'] ?? 0)));
            }
        }

        return $best;
    }

    /** @param list<array{label:string,amount:int}> $lines */
    private function finish(User $user, ?Product $product, int $subtotal, int $discount, array $lines, ?string $code, int $cost): Quote
    {
        $coupon = null;
        if ($code !== null && trim($code) !== '') {
            $coupon = $this->checkCoupon($user, $code, $subtotal - $discount, $product);
            $cut = $coupon->discountFor($subtotal - $discount);
            $discount += $cut;
            $lines[] = ['label' => 'کد '.$coupon->code, 'amount' => -$cut];
        }

        return new Quote($subtotal, $discount, max(0, $subtotal - $discount), $lines, $coupon, $cost);
    }
}
