<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Repositories\CatalogRepository;
use Illuminate\Database\Eloquent\Collection;

/** ویترین فروشگاه از دید یک مشتری. ربات، مینی‌اپ و API همه از همین‌جا می‌خوانند تا چیزی که دیده می‌شود یکی باشد. */
final class Storefront
{
    public function __construct(private readonly CatalogRepository $catalog, private readonly PricingService $pricing) {}

    /** @return Collection<int, Brand> */
    public function brands(User $user): Collection
    {
        return $this->catalog->brands($user->bot_id);
    }

    public function brand(User $user, int $id): ?Brand
    {
        return $this->catalog->brand($user->bot_id, $id);
    }

    /** @return Collection<int, Category> */
    public function categories(User $user, ?int $brandId, ?int $parentId = null): Collection
    {
        return $this->catalog->categories($user->bot_id, $brandId, $parentId);
    }

    public function category(User $user, int $id): ?Category
    {
        return $this->catalog->category($user->bot_id, $id);
    }

    /** @return Collection<int, Product> */
    public function products(User $user, int $categoryId): Collection
    {
        return $this->catalog->inCategory($user->bot_id, $categoryId, $this->isReseller($user));
    }

    /** @return Collection<int, Product> */
    public function all(User $user): Collection
    {
        return $this->catalog->all($user->bot_id, $this->isReseller($user));
    }

    /** @return Collection<int, Product> */
    public function tests(User $user): Collection
    {
        return $this->catalog->tests($user->bot_id, $this->isReseller($user));
    }

    public function product(User $user, int $id): ?Product
    {
        return $this->catalog->product($user->bot_id, $id, $this->isReseller($user));
    }

    /** @return Collection<int, Product> */
    public function renewalPlans(User $user, Service $service): Collection
    {
        return $this->catalog->renewalPlans($service, $this->isReseller($user));
    }

    private function isReseller(User $user): bool
    {
        return $this->pricing->resellerOf($user) !== null;
    }
}
