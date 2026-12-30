<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Bot;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerOffer;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** خواندن برند، دسته و محصول برای فروش. فقط چیزی برمی‌گردد که در همان ربات فعال، زمان‌دار و دیده‌شدنی باشد. */
final class CatalogRepository
{
    /** @return Collection<int, Brand> برندهایی که دست‌کم یک دسته دارند */
    public function brands(int $botId): Collection
    {
        return Brand::query()->active()->forBot($botId)->whereHas('categories', fn (Builder $q) => $this->live($q, $botId)->whereNull('categories.parent_id'))->orderBy('sort')->orderBy('id')->get();
    }

    public function brand(int $botId, int $id): ?Brand
    {
        return Brand::query()->active()->forBot($botId)->find($id);
    }

    /** @return Collection<int, Category> زیردسته‌های یک دسته یا دسته‌های اصلی یک برند (برند خالی یعنی بدون برند) */
    public function categories(int $botId, ?int $brandId, ?int $parentId = null): Collection
    {
        return Category::query()->active()->forBot($botId)->when($parentId !== null, fn (Builder $q) => $q->where('parent_id', $parentId), fn (Builder $q) => $q->whereNull('parent_id')->where('brand_id', $brandId))->orderBy('sort')->orderBy('id')->get();
    }

    /** @return Collection<int, Category> */
    public function allCategories(int $botId): Collection
    {
        return Category::query()->active()->forBot($botId)->orderBy('sort')->orderBy('id')->limit(300)->get();
    }

    public function category(int $botId, int $id): ?Category
    {
        return Category::query()->active()->forBot($botId)->find($id);
    }

    /** @return Collection<int, Product> */
    public function inCategory(int $botId, int $categoryId, bool $forReseller): Collection
    {
        return $this->products($botId, $forReseller)->where('category_id', $categoryId)->where('type', '!=', 'test')->orderBy('sort')->orderBy('price')->get();
    }

    /** @return Collection<int, Product> */
    public function tests(int $botId, bool $forReseller): Collection
    {
        return $this->products($botId, $forReseller)->where('type', 'test')->orderBy('sort')->get();
    }

    /** @return Collection<int, Product> همه محصول‌های قابل فروش، برای API و مینی‌اپ */
    public function all(int $botId, bool $forReseller): Collection
    {
        return $this->products($botId, $forReseller)->with('category.brand')->orderBy('category_id')->orderBy('sort')->orderBy('price')->limit(500)->get();
    }

    public function product(int $botId, int $id, bool $forReseller): ?Product
    {
        return $this->products($botId, $forReseller)->find($id);
    }

    /** @return Collection<int, Product> پلن‌هایی که این سرویس با آن‌ها تمدید می‌شود: خود پلن و هم‌دسته‌هایش روی همان سرور */
    public function renewalPlans(Service $service, bool $forReseller): Collection
    {
        return $this->products($service->bot_id, $forReseller)->whereNotIn('type', ['test', 'dedicated'])
            ->where(fn (Builder $q) => $q->whereKey($service->product_id)->orWhere('category_id', $service->product?->category_id))
            ->whereHas('servers', fn (Builder $q) => $q->where('servers.id', $service->server_id))->orderBy('sort')->orderBy('price')->limit(20)->get();
    }

    /** @return Builder<Product> */
    private function products(int $botId, bool $forReseller): Builder
    {
        // ربات نماینده فقط محصول‌های ادمینی را دارد که ادمین مجاز کرده و نماینده در ربات خودش فعال کرده، به‌علاوه محصول‌های خودش
        $resellerId = Bot::query()->whereKey($botId)->value('reseller_id');
        $reseller = $resellerId !== null ? Reseller::query()->whereKey($resellerId)->first() : null;
        $granted = array_map('intval', (array) ($reseller?->granted_product_ids ?? []));
        // محصول خود نماینده فقط وقتی فروخته می‌شود که حداقل یکی از سرورهایش در سرورهای مجاز نماینده باشد
        $serverIds = array_map('intval', (array) ($reseller?->server_ids ?? []));

        return Product::query()->active()->forBot($botId)->when(! $forReseller, fn (Builder $q) => $q->where('audience', '!=', 'reseller'))
            ->when($resellerId !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where(fn (Builder $own) => $own->where('owner_reseller_id', $resellerId)->whereHas('servers', fn (Builder $s) => $s->whereIn('servers.id', $serverIds)))->orWhere(fn (Builder $o) => $o
                ->whereIn('id', ResellerOffer::query()->where('bot_id', $botId)->where('is_active', true)->select('product_id'))
                ->whereIn('id', $granted)
                // محصول بدون سرور مجاز برای این نماینده «غیرقابل فروش» است و در ربات دیده نمی‌شود
                ->whereHas('servers', fn (Builder $s) => $s->whereIn('id', $serverIds)))))
            // نماینده می‌تواند محصولی را در ربات خودش پنهان کند
            ->whereDoesntHave('prices', fn (Builder $q) => $q->where('bot_id', $botId)->where('is_hidden', true));
    }

    /**
     * @param  Builder<Category>  $query
     * @return Builder<Category>
     */
    private function live(Builder $query, int $botId): Builder
    {
        return $query->active()->forBot($botId);
    }
}
