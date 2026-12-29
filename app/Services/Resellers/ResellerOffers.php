<?php

declare(strict_types=1);

namespace App\Services\Resellers;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerOffer;

/** قیمت فروش نماینده برای محصول ادمین در ربات خودش. هر دو مسیر (پنل ادمین و ربات نماینده) از همین قواعد استفاده می‌کنند. */
final class ResellerOffers
{
    /** کمترین قیمت فروش مجاز = هزینه‌ی پایه‌ی نماینده برای این محصول. */
    public function minPrice(Reseller $reseller, Product $product): int
    {
        // محصول بدون کلاس (نامحدود/زمانی): هزینه‌ی نماینده همان قیمت ادمین است، بدون تخفیف
        if ($product->product_class_id === null) {
            return (int) $product->price;
        }
        $cost = $product->product_class_id !== null ? $reseller->baseCost((int) $product->volume_bytes, (int) $product->product_class_id) : null;
        if ($cost === null) {
            throw new ShopException('کلاس محصول یا قیمت پایه‌ی هر گیگ این کلاس برای نماینده تعیین نشده است.');
        }

        return $cost;
    }

    public function assertPrice(Reseller $reseller, Bot $bot, Product $product, int $price, ?int $exceptId = null): void
    {
        if ($bot->reseller_id !== $reseller->id) {
            throw new ShopException('این ربات متعلق به این نماینده نیست.');
        }
        if ($product->owner_reseller_id !== null) {
            throw new ShopException('فقط محصول ادمین را می‌توان با قیمت نماینده فعال کرد.');
        }
        if (! $reseller->canSell($product->id)) {
            throw new ShopException('این محصول برای این نماینده مجاز نشده است. اول در فرم نماینده آن را مجاز کنید.');
        }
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

    /** ثبت یا به‌روزرسانی قیمت فروش نماینده در ربات او. */
    public function set(Reseller $reseller, Bot $bot, Product $product, int $price): ResellerOffer
    {
        $offer = ResellerOffer::query()->firstOrNew(['bot_id' => $bot->id, 'product_id' => $product->id]);
        $this->assertPrice($reseller, $bot, $product, $price, $offer->exists ? $offer->getKey() : null);
        $offer->price = $price;
        $offer->is_active = true;
        $offer->save();

        return $offer;
    }
}
