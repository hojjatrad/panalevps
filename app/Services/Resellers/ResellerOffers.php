<?php

declare(strict_types=1);

namespace App\Services\Resellers;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerOffer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * قیمت فروش نماینده برای محصول ادمین در ربات خودش.
 * هر دو مسیر (پنل ادمین و ربات نماینده) و فروشگاه از همین قواعد استفاده می‌کنند.
 *
 * هزینه‌ی پایه (کف قیمت و مبلغ کسرشده از کیف پول):
 *  - محصول کلاس‌دار با حجم: حجم (گیگ) × قیمت پایه‌ی کلاس نماینده
 *  - محصول بدون کلاس (نامحدود/زمانی): همان قیمت ادمین
 *
 * قیمت فروش نماینده به یکی از این دو صورت است:
 *  - درصد سود: هزینه‌ی پایه × (۱ + درصد) — با تغییر نرخ، خودکار به‌روز می‌شود
 *  - قیمت ثابت: مبلغی که نماینده خودش وارد می‌کند
 * اگر قیمتی کمتر از هزینه‌ی پایه شود، محصول خودکار پنهان است.
 */
final class ResellerOffers
{
    /** هزینه‌ی پایه‌ی نماینده برای این محصول؛ null یعنی محصول برای این نماینده قابل قیمت‌گذاری نیست. */
    public function cost(Reseller $reseller, Product $product): ?int
    {
        if ($product->product_class_id === null) {
            return (int) $product->price;
        }

        return $reseller->baseCost((int) $product->volume_bytes, (int) $product->product_class_id);
    }

    public function minPrice(Reseller $reseller, Product $product): int
    {
        return $this->cost($reseller, $product) ?? throw new ShopException('کلاس محصول یا قیمت پایه‌ی هر گیگ این کلاس برای نماینده تعیین نشده است.');
    }

    /** قیمت فروش فعلی محصول در ربات نماینده؛ null یعنی فروخته نمی‌شود. */
    public function priceFor(Reseller $reseller, ?ResellerOffer $offer, Product $product): ?int
    {
        $cost = $this->cost($reseller, $product);
        if ($cost === null) {
            return null;
        }
        if ($offer !== null) {
            if (! $offer->is_active) {
                return null;
            }
            $price = $offer->markup_percent !== null ? $this->withMarkup($cost, (int) $offer->markup_percent) : (int) $offer->price;

            return $price < $cost ? null : $price;
        }

        return $reseller->markup_percent !== null ? $this->withMarkup($cost, (int) $reseller->markup_percent) : null;
    }

    /** همه‌ی محصول‌های ادمینی که این نماینده مجاز به دیدن و قیمت‌گذاری آن‌هاست (بدون توجه به سرور و ربات). */
    public function catalog(Reseller $reseller): Builder
    {
        return Product::query()->active()->whereNull('owner_reseller_id')->where('type', '!=', 'custom')
            ->when(! $reseller->mirror_catalog, fn (Builder $q) => $q->whereIn('id', array_map('intval', (array) ($reseller->granted_product_ids ?? []))));
    }

    /** @return list<int> */
    public function catalogIds(Reseller $reseller): array
    {
        return $this->catalog($reseller)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** محصول‌های ادمینی که این نماینده در ربات خودش می‌تواند بفروشد؛ محصول بدون سرور مجاز غیرقابل فروش است. */
    public function candidates(Reseller $reseller, int $botId): Collection
    {
        $serverIds = array_map('intval', (array) ($reseller->server_ids ?? []));

        return $this->catalog($reseller)->forBot($botId)
            ->whereHas('servers', fn ($s) => $s->whereIn('servers.id', $serverIds))
            ->orderBy('sort')->orderBy('id')->get();
    }

    /** @return list<int> شناسه‌های محصول‌های ادمینی که الان در ربات این نماینده قابل خریدن‌اند */
    public function sellableIds(Reseller $reseller, int $botId): array
    {
        $offers = ResellerOffer::query()->where('bot_id', $botId)->get()->keyBy('product_id');

        return $this->candidates($reseller, $botId)
            ->filter(fn (Product $p): bool => $this->priceFor($reseller, $offers->get($p->id), $p) !== null)
            ->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /** قیمت ثابت که نماینده وارد می‌کند؛ نباید از هزینه‌ی پایه کمتر باشد. */
    public function setPrice(Reseller $reseller, Bot $bot, Product $product, int $price): ResellerOffer
    {
        $offer = $this->prepare($reseller, $bot, $product);
        $min = $this->minPrice($reseller, $product);
        if ($price <= $min) {
            throw new ShopException('قیمت فروش باید بالاتر از قیمت پایه‌ی شما ('.Fa::money($min).') باشد.');
        }
        $offer->price = $price;
        $offer->markup_percent = null;
        $offer->is_active = true;
        $offer->save();

        return $offer;
    }

    /** درصد سود نسبت به هزینه‌ی پایه؛ قیمت با تغییر نرخ خودکار به‌روز می‌شود. */
    public function setPercent(Reseller $reseller, Bot $bot, Product $product, int $percent): ResellerOffer
    {
        if ($percent <= 0 || $percent > 1000) {
            throw new ShopException('درصد سود باید بیشتر از ۰ و حداکثر ۱۰۰۰ باشد.');
        }
        $offer = $this->prepare($reseller, $bot, $product);
        $cost = $this->minPrice($reseller, $product);
        $offer->markup_percent = $percent;
        $offer->price = $this->withMarkup($cost, $percent);
        $offer->is_active = true;
        $offer->save();

        return $offer;
    }

    /** روشن/خاموش کردن محصول در ربات نماینده. */
    public function toggle(Reseller $reseller, Bot $bot, Product $product): ResellerOffer
    {
        $this->assertOwnership($reseller, $bot, $product);
        $offer = ResellerOffer::query()->where('bot_id', $bot->id)->where('product_id', $product->id)->first();
        if ($offer === null) {
            // بدون ردیف قبلی، محصول فقط با درصد سود پیش‌فرض فعال است؛ خاموش کردنش ردیف خاموش می‌سازد
            if ($reseller->markup_percent === null) {
                throw new ShopException('اول قیمت فروش این محصول را ثبت کنید.');
            }
            $offer = new ResellerOffer(['bot_id' => $bot->id, 'product_id' => $product->id, 'price' => $this->minPrice($reseller, $product), 'is_active' => false]);
        } else {
            $offer->is_active = ! $offer->is_active;
        }
        if ($offer->is_active && $this->priceFor($reseller, $offer, $product) === null) {
            throw new ShopException('قیمت این محصول معتبر نیست؛ اول قیمت فروش را تنظیم کنید.');
        }
        $offer->save();

        return $offer;
    }

    private function prepare(Reseller $reseller, Bot $bot, Product $product): ResellerOffer
    {
        $this->assertOwnership($reseller, $bot, $product);

        return ResellerOffer::query()->firstOrNew(['bot_id' => $bot->id, 'product_id' => $product->id]);
    }

    private function assertOwnership(Reseller $reseller, Bot $bot, Product $product): void
    {
        if ($bot->reseller_id !== $reseller->id) {
            throw new ShopException('این ربات متعلق به این نماینده نیست.');
        }
        if ($product->owner_reseller_id !== null) {
            throw new ShopException('فقط محصول ادمین را می‌توان با قیمت نماینده فعال کرد.');
        }
        if (! $reseller->canSell($product->id)) {
            throw new ShopException('این محصول برای این نماینده مجاز نشده است. اول در فرم نماینده آن را مجاز کنید یا کاتالوگ کامل را روشن کنید.');
        }
    }

    /** اعتبارسنجی قیمت ثابت در پنل ادمین (ردیف قیمت نماینده). */
    public function assertPrice(Reseller $reseller, Bot $bot, Product $product, int $price, ?int $exceptId = null): void
    {
        $this->assertOwnership($reseller, $bot, $product);
        $min = $this->minPrice($reseller, $product);
        if ($price < $min) {
            throw new ShopException('قیمت فروش نمی‌تواند کمتر از قیمت پایه‌ی شما ('.Fa::money($min).') باشد.');
        }
        $duplicate = ResellerOffer::query()->where('bot_id', $bot->id)->where('product_id', $product->id)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))->exists();
        if ($duplicate) {
            throw new ShopException('این محصول قبلاً در این ربات تنظیم شده است.');
        }
    }

    private function withMarkup(int $cost, int $percent): int
    {
        return (int) round($cost * (1 + $percent / 100));
    }
}
